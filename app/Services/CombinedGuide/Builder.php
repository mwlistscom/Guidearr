<?php

namespace App\Services\CombinedGuide;

use App\Models\FeedQueue;
use App\Models\Provider;
use App\Services\M3uGuideImporter;
use App\Services\ProviderStore;
use App\Services\SchedulesDirect\Importer as SdImporter;
use App\Services\SchedulesDirect\Matcher;
use App\Support\SdAccess;
use PDO;

/**
 * A Combined guide: one playlist guide built from several sources, in the user's order.
 *
 *  1. sources, first match wins: a Schedules Direct provider (station matching, only for the user
 *     allowed to use it) and/or Guide XML providers (by tvg-id, then by cleaned channel name, each
 *     with an optional group or name-prefix rule);
 *  2. every channel nothing matched keeps its own provider's guide.
 *
 * Manual choices (a source channel, or "own guide") are never overwritten. Building reads only
 * stored data: sources download on their own schedules, and Schedules Direct at most once a day.
 */
class Builder
{
    public const SOURCE_TYPES = ['schedulesdirect', 'xmltv'];

    public const MAX_SOURCES = 10;

    /** Provider types a Combined guide can be built for (they supply the channels). */
    public const BASE_TYPES = ['xtream', 'm3u', 'manual'];

    private PDO $db;

    private ProviderStore $store;

    public function __construct(private Provider $provider)
    {
        $this->store = new ProviderStore($provider->id);
        $this->db = $this->store->pdo();
        self::ensureTables($this->db);
    }

    public static function ensureTables(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS cg_meta (k TEXT PRIMARY KEY, v TEXT)');
        $db->exec('CREATE TABLE IF NOT EXISTS cg_map (tvg_id TEXT PRIMARY KEY, src INTEGER, ref TEXT, tier TEXT, score REAL,
            manual INTEGER NOT NULL DEFAULT 0)');
    }

    public static function meta(PDO $db, string $k, ?string $default = null): ?string
    {
        $st = $db->prepare('SELECT v FROM cg_meta WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();

        return $v === false ? $default : (string) $v;
    }

    public static function setMeta(PDO $db, string $k, ?string $v): void
    {
        $db->prepare('INSERT INTO cg_meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
    }

    /** @return list<array{id:int, groups:list<string>, prefix:string, by_id:bool}> */
    public static function sources(PDO $db): array
    {
        $list = json_decode((string) self::meta($db, 'sources', '[]'), true);

        return array_values(array_filter(array_map(fn ($s) => is_array($s) && (int) ($s['id'] ?? 0) > 0 ? [
            'id' => (int) $s['id'],
            'groups' => array_values(array_filter(array_map('strval', (array) ($s['groups'] ?? [])))),
            'prefix' => (string) ($s['prefix'] ?? ''),
            'by_id' => (bool) ($s['by_id'] ?? true),
        ] : null, is_array($list) ? $list : [])));
    }

    public static function excludedGroups(PDO $db): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) self::meta($db, 'exclude_groups', '')))));
    }

    /** The provider this guide is built for, if it is still the owner's and supplies channels. */
    public static function base(Provider $cg, PDO $db): ?Provider
    {
        $id = (int) self::meta($db, 'base_provider_id', '0');
        $p = $id > 0 ? Provider::find($id) : null;

        return $p && $p->user_id === $cg->user_id && in_array($p->type, self::BASE_TYPES, true) && ProviderStore::exists($p->id) ? $p : null;
    }

    /**
     * The channels to build for: every channel of the base provider, plus any channel of a playlist
     * using this guide that the base doesn't cover (another provider, or a playlist's own tvg-id).
     *
     * @return array{channels:list<array>, playlists:int}
     */
    public static function targets(Provider $cg): array
    {
        $db = (new ProviderStore($cg->id))->pdo();
        self::ensureTables($db);
        $fromPlaylists = SdImporter::targets($cg);
        $base = self::base($cg, $db);
        if (! $base) {
            return $fromPlaylists;
        }
        $channels = [];
        $seen = [];
        (new ProviderStore($base->id))->streamForSeed(function (array $r) use (&$channels, &$seen, $base) {
            $tvg = trim((string) $r['tvg_id']);
            if ($tvg === '') {
                return;
            }
            $channels[] = ['tvg_id' => $tvg, 'name' => (string) $r['name'], 'group_title' => (string) $r['group_title'],
                'tvg_logo' => (string) $r['tvg_logo'], 'provider_id' => $base->id];
            $seen[$tvg] = true;
        });
        foreach ($fromPlaylists['channels'] as $c) {
            if (! isset($seen[$c['tvg_id']])) {
                $channels[] = $c;
            }
        }

        return ['channels' => $channels, 'playlists' => $fromPlaylists['playlists']];
    }

    /** The base provider's groups, in its group order, with channel counts. @return list<array{name:string,count:int}> */
    public static function baseGroups(Provider $cg): array
    {
        $db = (new ProviderStore($cg->id))->pdo();
        self::ensureTables($db);
        $base = self::base($cg, $db);
        if (! $base) {
            return [];
        }
        $out = [];
        (new ProviderStore($base->id))->streamForSeed(function (array $r) use (&$out) {
            $g = trim((string) $r['group_title']);
            if ($g !== '') {
                $out[$g] = ($out[$g] ?? 0) + 1;
            }
        });

        return array_map(fn ($name, $n) => ['name' => (string) $name, 'count' => $n], array_keys($out), $out);
    }

    /** Combined guides built for $base (same owner). @return \Illuminate\Support\Collection<int, Provider> */
    public static function builtFor(Provider $base)
    {
        return Provider::where('type', 'combined')->where('user_id', $base->user_id)->get()
            ->filter(function (Provider $cg) use ($base) {
                if (! ProviderStore::exists($cg->id)) {
                    return false;
                }
                $db = (new ProviderStore($cg->id))->pdo();
                self::ensureTables($db);

                return (int) self::meta($db, 'base_provider_id', '0') === $base->id;
            })->values();
    }

    /** Combined guides that list $source as a source (same owner). @return \Illuminate\Support\Collection<int, Provider> */
    public static function usingSource(Provider $source)
    {
        return Provider::where('type', 'combined')->where('user_id', $source->user_id)->get()
            ->filter(function (Provider $cg) use ($source) {
                if (! ProviderStore::exists($cg->id)) {
                    return false;
                }
                $db = (new ProviderStore($cg->id))->pdo();
                self::ensureTables($db);

                return in_array($source->id, array_column(self::sources($db), 'id'), true);
            })->values();
    }

    /** The sources this guide may use right now: present, same owner, right type, SD only while allowed. */
    private function liveSources(): array
    {
        $out = [];
        foreach (self::sources($this->db) as $s) {
            $p = Provider::find($s['id']);
            if (! $p || $p->user_id !== $this->provider->user_id || ! in_array($p->type, self::SOURCE_TYPES, true)
                || ! ProviderStore::exists($p->id)) {
                continue;
            }
            if ($p->type === 'schedulesdirect' && ! SdAccess::allows($p->user_id)) {
                continue;
            }
            $out[] = $s + ['provider' => $p];
        }

        return $out;
    }

    /** @return array{guide_channels:int, programmes:int, counts:array<string,int>} */
    public function run(callable $log): array
    {
        $targets = self::targets($this->provider);
        $base = self::base($this->provider, $this->db);
        $log(count($targets['channels']).' channels'.($base ? " from '{$base->name}' and" : ' in').' '.$targets['playlists'].' playlist(s) using this guide.');
        $sources = $this->liveSources();

        $auto = $this->match($targets['channels'], $sources);
        $manual = [];
        foreach ($this->db->query('SELECT tvg_id, src, ref FROM cg_map WHERE manual = 1') as $r) {
            $manual[$r['tvg_id']] = $r['src'] ? ['src' => (int) $r['src'], 'ref' => (string) $r['ref']] : null;
        }
        $this->db->beginTransaction();
        $this->db->exec('DELETE FROM cg_map WHERE manual = 0');
        $ins = $this->db->prepare('INSERT INTO cg_map (tvg_id, src, ref, tier, score, manual) VALUES (?,?,?,?,?,0)');
        foreach ($auto as $tvg => $m) {
            if (! array_key_exists($tvg, $manual)) {
                $ins->execute([$tvg, $m['src'], $m['ref'], $m['tier'], $m['score']]);
            }
        }
        $this->db->commit();

        $choice = [];
        foreach ($auto as $tvg => $m) {
            $choice[$tvg] = ['src' => $m['src'], 'ref' => $m['ref']];
        }
        foreach ($manual as $tvg => $m) {
            $choice[$tvg] = $m;   // null = the channel's own guide
        }
        $this->requestMissingSdStations($sources, $choice, $log);

        return $this->compose($targets['channels'], array_filter($choice), $sources, $log);
    }

    // ---------------------------------------------------------------- matching

    /** @return array<string, array{src:int, ref:string, tier:string, score:float}> */
    private function match(array $channels, array $sources): array
    {
        $exclude = array_flip(array_map('strtoupper', self::excludedGroups($this->db)));
        $placeholders = array_flip(Matcher::placeholders($channels));
        $eligible = array_values(array_filter($channels, fn ($c) => $c['tvg_id'] !== ''
            && ! isset($placeholders[$c['tvg_id']]) && ! isset($exclude[strtoupper(trim($c['group_title']))])));

        $out = [];
        foreach ($sources as $s) {
            $rest = array_values(array_filter($eligible, fn ($c) => ! isset($out[$c['tvg_id']]) && $this->ruleAllows($s, $c)));
            if (! $rest) {
                continue;
            }
            $sdb = (new ProviderStore($s['id']))->pdo();
            if ($s['provider']->type === 'schedulesdirect') {
                SdImporter::ensureTables($sdb);
                $stations = $sdb->query('SELECT station_id, lineup, name, callsign, channel FROM sd_stations ORDER BY pos, rowid')->fetchAll(PDO::FETCH_ASSOC);
                foreach ($stations as &$st) {
                    $st['country'] = Matcher::lineupCountry($st['lineup']);
                }
                unset($st);
                foreach ((new Matcher($stations))->matchAll($rest) as $tvg => $m) {
                    $out[$tvg] = ['src' => $s['id'], 'ref' => $m['station_id'], 'tier' => $m['tier'], 'score' => $m['score']];
                }

                continue;
            }
            [$byId, $byName] = self::xmltvIndex($sdb);
            foreach ($rest as $c) {
                if (isset($out[$c['tvg_id']])) {
                    continue;
                }
                $ref = $s['by_id'] ? ($byId[strtolower($c['tvg_id'])] ?? null) : null;
                $tier = 'id';
                if ($ref === null) {
                    $k = Matcher::norm(Matcher::clean($c['name']));
                    $ref = strlen($k) >= 3 ? ($byName[$k] ?? null) : null;
                    $tier = 'name';
                }
                if ($ref !== null) {
                    $out[$c['tvg_id']] = ['src' => $s['id'], 'ref' => $ref, 'tier' => $tier, 'score' => 1.0];
                }
            }
        }

        return $out;
    }

    private function ruleAllows(array $s, array $c): bool
    {
        if ($s['groups'] && ! in_array(strtoupper(trim($c['group_title'])), array_map('strtoupper', $s['groups']), true)) {
            return false;
        }

        return $s['prefix'] === '' || str_starts_with(strtoupper(ltrim($c['name'])), strtoupper($s['prefix']));
    }

    /** A Guide XML source's channels that have current listings: [lower(id) => id, norm(name) => id]. */
    public static function xmltvIndex(PDO $sdb): array
    {
        $live = [];
        try {
            $st = $sdb->prepare('SELECT DISTINCT tvg_id FROM guide WHERE stop >= ?');
            $st->execute([time()]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $live[(string) $id] = true;
            }
            $chans = $sdb->query('SELECT tvg_id, display_name FROM guide_channels')->fetchAll(PDO::FETCH_ASSOC);
        } catch (\PDOException) {
            return [[], []];
        }
        $byId = $byName = [];
        foreach ($chans as $ch) {
            $id = (string) $ch['tvg_id'];
            if (! isset($live[$id])) {
                continue;
            }
            $byId[strtolower($id)] ??= $id;
            $k = Matcher::norm((string) $ch['display_name']);
            if ($k !== '') {
                $byName[$k] ??= $id;
            }
        }

        return [$byId, $byName];
    }

    /**
     * A station newly chosen here has no schedules yet: ask its Schedules Direct provider to fetch
     * it. That provider fetches each such station once, then keeps it on its daily cycle.
     */
    private function requestMissingSdStations(array $sources, array $choice, callable $log): void
    {
        foreach ($sources as $s) {
            if ($s['provider']->type !== 'schedulesdirect') {
                continue;
            }
            $want = array_unique(array_map(fn ($c) => $c['ref'], array_filter($choice, fn ($c) => $c && $c['src'] === $s['id'])));
            if (! $want || ! $s['provider']->enabled || (string) $s['provider']->password === '') {
                continue;
            }
            $sdb = (new ProviderStore($s['id']))->pdo();
            SdImporter::ensureTables($sdb);
            $have = array_flip($sdb->query('SELECT DISTINCT station_id FROM sd_sched_md5')->fetchAll(PDO::FETCH_COLUMN));
            $missing = array_diff($want, array_keys($have));
            if ($missing) {
                FeedQueue::enqueue($s['provider']);
                $log(count($missing)." newly matched Schedules Direct station(s) have no listings yet; asked '{$s['provider']->name}' to fetch them.");
            }
        }
    }

    // ---------------------------------------------------------------- building

    private function compose(array $channels, array $choice, array $sources, callable $log): array
    {
        $byTvg = [];
        foreach ($channels as $c) {
            $byTvg[$c['tvg_id']] ??= $c;
            $byTvg[$c['tvg_id']]['sources'][$c['provider_id']] = true;
        }
        $srcById = [];
        foreach ($sources as $s) {
            $srcById[$s['id']] = $s;
        }
        $minStop = time() - 6 * 3600;
        $horizon = M3uGuideImporter::horizon();
        $counts = [];

        // Which picks actually have listings; the rest fall back to the channel's own guide.
        $xml = [];            // src => ref => [tvg]
        $sd = [];             // src => [tvg => station]
        foreach ($choice as $tvg => $c) {
            if (! isset($byTvg[$tvg], $srcById[$c['src']])) {
                continue;
            }
            if ($srcById[$c['src']]['provider']->type === 'schedulesdirect') {
                $sd[$c['src']][$tvg] = $c['ref'];
            } else {
                $xml[$c['src']][$c['ref']][] = $tvg;
            }
        }
        $xmlLive = [];
        foreach ($xml as $src => $refs) {
            $sdb = (new ProviderStore($src))->pdo();
            foreach (array_chunk(array_keys($refs), 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $st = $sdb->prepare("SELECT DISTINCT tvg_id FROM guide WHERE tvg_id IN ($in) AND stop >= ?");
                $st->execute([...array_map('strval', $chunk), $minStop]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $xmlLive[$src][(string) $id] = true;
                }
            }
        }

        $this->store->guideReloadBegin();
        $done = [];
        $hasSd = false;

        // Schedules Direct picks.
        foreach ($sd as $src => $picks) {
            $sdb = (new ProviderStore($src))->pdo();
            $info = [];
            foreach ($sdb->query('SELECT station_id, logo FROM sd_stations ORDER BY pos') as $r) {
                $info[$r['station_id']] ??= $r['logo'];
            }
            $q = $sdb->prepare('SELECT a.start, a.stop, a.pid, a.new, a.live, a.premiere, p.json FROM sd_airings a
                JOIN sd_programs p ON p.pid = a.pid WHERE a.station_id = ? AND a.stop > ? AND a.start <= ? ORDER BY a.start');
            foreach ($picks as $tvg => $station) {
                $q->execute([$station, $minStop, $horizon]);
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
                if (! $rows) {
                    continue;
                }
                $c = $byTvg[$tvg];
                $this->store->guideChannel($tvg, $c['name'], ($info[$station] ?? '') ?: $c['tvg_logo']);
                foreach ($rows as $a) {
                    $this->store->guideProgramme(SdImporter::row($tvg, $a, (array) json_decode($a['json'], true)));
                }
                $done[$tvg] = true;
                $hasSd = true;
                $counts[$srcById[$src]['provider']->name] = ($counts[$srcById[$src]['provider']->name] ?? 0) + 1;
            }
        }

        // Guide XML picks: copy the source channel's listings under the playlist's tvg-id.
        foreach ($xml as $src => $refs) {
            $refs = array_intersect_key($refs, $xmlLive[$src] ?? []);
            if (! $refs) {
                continue;
            }
            $sstore = new ProviderStore($src);
            $icons = [];
            foreach ($sstore->guideChannelsForIds(array_keys($refs)) as $gc) {
                $icons[$gc['tvg_id']] = $gc['icon'];
            }
            foreach ($refs as $ref => $tvgs) {
                foreach ($tvgs as $tvg) {
                    $this->store->guideChannel($tvg, $byTvg[$tvg]['name'], ($icons[$ref] ?? '') ?: $byTvg[$tvg]['tvg_logo']);
                    $done[$tvg] = true;
                    $counts[$srcById[$src]['provider']->name] = ($counts[$srcById[$src]['provider']->name] ?? 0) + 1;
                }
            }
            $sstore->streamGuideProgrammesForIds(array_map('strval', array_keys($refs)), $minStop, function (array $r) use ($refs, $horizon) {
                if ((int) $r['start'] > $horizon) {
                    return;
                }
                $r['desc'] = $r['descr'] ?? '';
                $r['timeshift'] = '+0000';
                foreach ($refs[$r['tvg_id']] ?? [] as $tvg) {
                    $this->store->guideProgramme(['tvg_id' => $tvg] + $r);
                }
            });
        }

        // Everything else: the channel's own provider guide.
        $fallback = [];
        foreach ($byTvg as $tvg => $c) {
            if (isset($done[$tvg])) {
                continue;
            }
            foreach (array_keys($c['sources'] ?? []) as $pid) {
                if ($pid > 0 && $pid !== $this->provider->id) {
                    $fallback[$pid][] = $tvg;
                }
            }
        }
        $own = 0;
        foreach ($fallback as $pid => $tvgs) {
            if (! ProviderStore::exists($pid)) {
                continue;
            }
            $src = new ProviderStore($pid);
            $tvgs = array_values(array_diff(array_unique($tvgs), array_keys($done)));
            foreach ($src->guideChannelsForIds($tvgs) as $gc) {
                $this->store->guideChannel($gc['tvg_id'], $gc['display_name'], $gc['icon']);
                $done[$gc['tvg_id']] = true;
                $own++;
            }
            $src->streamGuideProgrammesForIds($tvgs, $minStop, function (array $r) use ($horizon) {
                if ((int) $r['start'] <= $horizon) {
                    $r['desc'] = $r['descr'] ?? '';
                    $r['timeshift'] = '+0000';
                    $this->store->guideProgramme($r);
                }
            });
        }
        $g = $this->store->guideReloadCommit();
        self::setMeta($this->db, 'has_sd', $hasSd ? '1' : '0');

        $parts = array_map(fn ($n, $k) => "{$k} {$n}", $counts, array_keys($counts));
        $log('Guide: '.($parts ? implode(', ', $parts).', ' : '')."own provider guides {$own}; {$g['programmes']} programmes.");

        return $g + ['counts' => $counts, 'own' => $own];
    }
}
