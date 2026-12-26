<?php

namespace App\Services\SchedulesDirect;

use App\Models\FeedQueue;
use App\Models\Playlist;
use App\Models\Provider;
use App\Services\CombinedGuide\Builder;
use App\Services\M3uGuideImporter;
use App\Services\PlaylistChannels;
use App\Services\ProviderStore;
use App\Services\XmltvParser;
use Carbon\CarbonInterface;
use PDO;

/**
 * Builds a Schedules Direct provider's guide, for the playlists that use it as their guide:
 *
 *  1. refresh the account's lineups (only those Schedules Direct reports as changed);
 *  2. match those playlists' channels to stations (manual choices are never overwritten);
 *  3. fetch schedules only for matched stations, and only the station-days whose md5 changed;
 *     then fetch only programmes that are new or changed;
 *  4. write the guide: matched channels from Schedules Direct, every other channel from its own
 *     provider's guide, so nothing the playlist had is lost.
 *
 * Its working data lives in the provider's own store (sd_* tables). Every step is batched so a
 * decoded batch stays small, whatever the account holds.
 */
class Importer
{
    private const MD5_BATCH = 500;

    private const SCHEDULE_BATCH = 50;

    private const PROGRAM_BATCH = 500;

    private PDO $db;

    private ProviderStore $store;

    public function __construct(private Provider $provider, private ?Client $client = null)
    {
        $this->store = new ProviderStore($provider->id);
        $this->db = $this->store->pdo();
        self::ensureTables($this->db);
        $this->client ??= new Client((string) $provider->username, (string) $provider->password);
    }

    public static function ensureTables(PDO $db): void
    {
        $db->exec('CREATE TABLE IF NOT EXISTS sd_meta (k TEXT PRIMARY KEY, v TEXT)');
        $db->exec('CREATE TABLE IF NOT EXISTS sd_stations (station_id TEXT, lineup TEXT, pos INTEGER, name TEXT, callsign TEXT,
            affiliate TEXT, logo TEXT, channel TEXT, PRIMARY KEY (station_id, lineup))');
        $db->exec('CREATE TABLE IF NOT EXISTS sd_map (tvg_id TEXT PRIMARY KEY, station_id TEXT, tier TEXT, score REAL,
            manual INTEGER NOT NULL DEFAULT 0, name TEXT, grp TEXT)');
        $db->exec('CREATE TABLE IF NOT EXISTS sd_sched_md5 (station_id TEXT, date TEXT, md5 TEXT, PRIMARY KEY (station_id, date))');
        $db->exec('CREATE TABLE IF NOT EXISTS sd_airings (station_id TEXT, start INTEGER, stop INTEGER, pid TEXT, pmd5 TEXT,
            new INTEGER, live INTEGER, premiere INTEGER, PRIMARY KEY (station_id, start))');
        $db->exec('CREATE TABLE IF NOT EXISTS sd_programs (pid TEXT PRIMARY KEY, md5 TEXT, json TEXT)');
    }

    public static function meta(PDO $db, string $k, ?string $default = null): ?string
    {
        $st = $db->prepare('SELECT v FROM sd_meta WHERE k = ?');
        $st->execute([$k]);
        $v = $st->fetchColumn();

        return $v === false ? $default : (string) $v;
    }

    public static function setMeta(PDO $db, string $k, ?string $v): void
    {
        $db->prepare('INSERT INTO sd_meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
    }

    /** @return array{guide_channels:int, programmes:int, sd_channels:int, fallback_channels:int} */
    public function run(callable $log): array
    {
        // Schedules Direct is contacted at most once per guide day (see downloadDue()). Any other
        // refresh, a manual one or a re-check, re-matches and rebuilds from the data already held.
        $download = $this->downloadDue();
        if ($download) {
            $this->client->login();
            $lineups = $this->refreshLineups($log);
        } else {
            $lineups = (int) $this->db->query('SELECT COUNT(DISTINCT lineup) FROM sd_stations')->fetchColumn();
            $log('Schedules Direct was already downloaded for today (at '.date('Y-m-d H:i', (int) self::meta($this->db, 'last_download_at'))
                .'); the next download is after '.$this->nextSlot()->format('Y-m-d H:i').'. Re-matching and rebuilding from the stored data.');
        }
        $targets = self::targets($this->provider);
        $log(count($targets['channels']).' channels in '.$targets['playlists'].' playlist(s) use this guide.');

        $map = $this->match($targets['channels'], $log);
        // Stations this provider fetches: its own matches plus those chosen in Combined guides.
        $wanted = array_values(array_unique([...array_values($map), ...$this->combinedStations()]));
        $fetched = false;
        if ($download) {
            $this->fetchSchedules($wanted, $log);
            $this->fetchPrograms($log);
            self::setMeta($this->db, 'last_download_at', (string) now()->getTimestamp());
            self::setMeta($this->db, 'last_download_account', $this->accountKey());
            $fetched = true;
        } elseif ($new = $this->neverFetched($wanted)) {
            // A station chosen since today's download is fetched once now, then joins the daily
            // cycle. Each station can trigger this only once: it is marked as tried either way.
            $log(count($new).' newly matched station(s) have never been fetched; fetching just those.');
            $this->client->login();
            $this->fetchSchedules($new, $log);
            $this->markTried($new);
            $this->fetchPrograms($log);
            $fetched = true;
        }
        if ($fetched) {
            foreach (Builder::usingSource($this->provider) as $cg) {
                FeedQueue::enqueue($cg);
                $log("Rebuilding the Combined guide '{$cg->name}' (#{$cg->id}) with the new listings.");
            }
        }

        return $this->compose($targets, $map, $log) + ['lineups' => $lineups, 'downloaded' => $download];
    }

    /** Stations picked from this provider in the owner's Combined guides. */
    private function combinedStations(): array
    {
        $out = [];
        foreach (Builder::usingSource($this->provider) as $cg) {
            $st = (new ProviderStore($cg->id))->pdo()->prepare('SELECT DISTINCT ref FROM cg_map WHERE src = ? AND ref IS NOT NULL');
            $st->execute([$this->provider->id]);
            array_push($out, ...array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)));
        }

        return $out;
    }

    private function neverFetched(array $stations): array
    {
        if (! $stations) {
            return [];
        }
        $have = array_flip(array_map('strval', $this->db->query('SELECT DISTINCT station_id FROM sd_sched_md5')->fetchAll(PDO::FETCH_COLUMN)));
        $known = array_flip(array_map('strval', $this->db->query('SELECT DISTINCT station_id FROM sd_stations')->fetchAll(PDO::FETCH_COLUMN)));

        return array_values(array_filter($stations, fn ($s) => ! isset($have[$s]) && isset($known[$s])));
    }

    private function markTried(array $stations): void
    {
        $st = $this->db->prepare("INSERT OR IGNORE INTO sd_sched_md5 (station_id, date, md5) VALUES (?, 'tried', '')");
        foreach ($stations as $s) {
            $st->execute([$s]);
        }
    }

    /**
     * One download per guide day, counted from the provider's daily refresh time: allowed when the
     * last successful download predates the most recent such time. The first run and a change of
     * account may download at once. A failed run records nothing, so its retries (already limited
     * by the queue's backoff and error budget) can still complete the day's download.
     */
    public function downloadDue(): bool
    {
        $last = self::meta($this->db, 'last_download_at');
        if ($last === null || self::meta($this->db, 'last_download_account') !== $this->accountKey()
            || (int) $this->db->query('SELECT COUNT(*) FROM sd_stations')->fetchColumn() === 0) {
            return true;
        }

        return (int) $last < $this->nextSlot()->subDay()->getTimestamp();
    }

    /** The next daily refresh time (app timezone, as feed:due uses). */
    private function nextSlot(): CarbonInterface
    {
        $slot = now()->setTime((int) ($this->provider->refresh_hour ?? 0), (int) ($this->provider->refresh_minute ?? 0), 0);

        return $slot->lessThanOrEqualTo(now()) ? $slot->addDay() : $slot;
    }

    private function accountKey(): string
    {
        return hash('sha256', strtolower(trim((string) $this->provider->username)));
    }

    // ---------------------------------------------------------------- 1. lineups

    private function refreshLineups(callable $log): int
    {
        $status = $this->client->status();
        $exp = (string) ($status['account']['expires'] ?? '');
        $active = [];
        foreach ((array) ($status['lineups'] ?? []) as $pos => $l) {
            $id = (string) ($l['lineup'] ?? '');
            if ($id === '' || ! empty($l['isDeleted'])) {
                continue;
            }
            $active[] = $id;
            $mod = (string) ($l['modified'] ?? '');
            $have = (int) $this->db->query('SELECT COUNT(*) FROM sd_stations WHERE lineup = '.$this->db->quote($id))->fetchColumn();
            if ($have > 0 && self::meta($this->db, 'lineup_modified:'.$id) === $mod) {
                $this->db->prepare('UPDATE sd_stations SET pos = ? WHERE lineup = ?')->execute([$pos, $id]);

                continue;
            }
            $d = $this->client->lineup($id);
            $chan = [];
            foreach ((array) ($d['map'] ?? []) as $m) {
                // A station on several channel numbers keeps the last one listed (matches the tuned matcher).
                $chan[(string) ($m['stationID'] ?? '')] = (string) ($m['channel'] ?? $m['virtualChannel'] ?? '');
            }
            $this->db->beginTransaction();
            $this->db->prepare('DELETE FROM sd_stations WHERE lineup = ?')->execute([$id]);
            $ins = $this->db->prepare('INSERT OR REPLACE INTO sd_stations VALUES (?,?,?,?,?,?,?,?)');
            foreach ((array) ($d['stations'] ?? []) as $s) {
                $sid = (string) ($s['stationID'] ?? '');
                if ($sid === '') {
                    continue;
                }
                $logo = $s['stationLogo'][0]['URL'] ?? $s['logo']['URL'] ?? '';
                $ins->execute([$sid, $id, $pos, mb_substr((string) ($s['name'] ?? ''), 0, 200), mb_substr((string) ($s['callsign'] ?? ''), 0, 32),
                    mb_substr((string) ($s['affiliate'] ?? ''), 0, 64), preg_match('#^https://#', (string) $logo) ? (string) $logo : '', mb_substr($chan[$sid] ?? '', 0, 16)]);
            }
            $this->db->commit();
            self::setMeta($this->db, 'lineup_modified:'.$id, $mod);
        }
        if ($active) {
            $in = implode(',', array_map(fn ($v) => $this->db->quote($v), $active));
            $this->db->exec("DELETE FROM sd_stations WHERE lineup NOT IN ($in)");
        }
        $n = (int) $this->db->query('SELECT COUNT(DISTINCT station_id) FROM sd_stations')->fetchColumn();
        $log('Schedules Direct: '.count($active).' lineup(s), '.number_format($n).' stations'.($exp ? "; account expires {$exp}" : '').'.');

        return count($active);
    }

    // ---------------------------------------------------------------- 2. matching

    /** Channels of this user's playlists whose guide is this provider. */
    public static function targets(Provider $provider): array
    {
        $channels = [];
        $playlists = Playlist::where('guide_provider_id', $provider->id)->where('user_id', $provider->user_id)->get();
        foreach ($playlists as $pl) {
            foreach (PlaylistChannels::effective($pl) as $c) {
                if ($c['tvg_id'] !== '') {
                    $channels[] = $c;
                }
            }
        }

        return ['channels' => $channels, 'playlists' => $playlists->count()];
    }

    public static function excludedGroups(PDO $db): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string) self::meta($db, 'exclude_groups', '')))));
    }

    /** @return array<string,string> tvg_id => station_id, manual choices first */
    private function match(array $channels, callable $log): array
    {
        $stations = $this->db->query('SELECT station_id, lineup, name, callsign, channel FROM sd_stations ORDER BY pos, rowid')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($stations as &$s) {
            $s['country'] = Matcher::lineupCountry($s['lineup']);
        }
        unset($s);
        $auto = (new Matcher($stations))->matchAll($channels, self::excludedGroups($this->db));

        $manual = [];
        foreach ($this->db->query('SELECT tvg_id, station_id FROM sd_map WHERE manual = 1') as $r) {
            $manual[$r['tvg_id']] = $r['station_id'];   // null = "keep this channel's own guide"
        }
        $this->db->beginTransaction();
        $this->db->exec('DELETE FROM sd_map WHERE manual = 0');
        $ins = $this->db->prepare('INSERT INTO sd_map (tvg_id, station_id, tier, score, manual, name, grp) VALUES (?,?,?,?,0,?,?)');
        $tiers = [];
        foreach ($auto as $tvg => $m) {
            if (! array_key_exists($tvg, $manual)) {
                $ins->execute([$tvg, $m['station_id'], $m['tier'], $m['score'], mb_substr($m['name'], 0, 200), mb_substr($m['group'], 0, 128)]);
                $tiers[$m['tier']] = ($tiers[$m['tier']] ?? 0) + 1;
            }
        }
        $this->db->commit();

        $map = [];
        foreach ($this->db->query('SELECT tvg_id, station_id FROM sd_map WHERE station_id IS NOT NULL AND station_id <> \'\'') as $r) {
            $map[$r['tvg_id']] = (string) $r['station_id'];
        }
        $max = max(1, (int) config('guidearr.feed.sd_max_stations', 3000));
        if (count(array_unique($map)) > $max) {
            $keep = array_slice(array_unique(array_values($map)), 0, $max);
            $map = array_filter($map, fn ($s) => in_array($s, $keep, true));
            $log("More than {$max} stations matched; only the first {$max} are fetched.");
        }
        $tierText = implode(', ', array_map(fn ($t, $n) => "{$t} {$n}", array_keys($tiers), $tiers));
        $log('Matched '.count($map).' guide IDs to Schedules Direct ('.($tierText ?: 'none automatic').', manual '.count(array_filter($manual)).').');

        return $map;
    }

    // ---------------------------------------------------------------- 3. schedules and programmes

    private function dates(): array
    {
        $days = min(14, max(1, (int) config('guidearr.feed.sd_days', 7)));
        $out = [];
        for ($i = -1; $i < $days; $i++) {
            $out[] = gmdate('Y-m-d', time() + $i * 86400);
        }

        return $out;
    }

    private function fetchSchedules(array $stations, callable $log): void
    {
        $dates = $this->dates();
        $this->db->exec('DELETE FROM sd_airings WHERE stop < '.(time() - 86400));
        $this->db->exec('DELETE FROM sd_sched_md5 WHERE date < '.$this->db->quote($dates[0]));
        if (! $stations) {
            return;
        }
        $have = [];
        foreach ($this->db->query('SELECT station_id, date, md5 FROM sd_sched_md5') as $r) {
            $have[$r['station_id'].'|'.$r['date']] = $r['md5'];
        }
        $need = [];
        foreach (array_chunk($stations, self::MD5_BATCH) as $chunk) {
            foreach ($this->client->scheduleMd5($chunk) as $sid => $days) {
                foreach ((array) $days as $date => $info) {
                    if (in_array($date, $dates, true) && is_array($info) && (int) ($info['code'] ?? 0) === 0
                        && ($have[$sid.'|'.$date] ?? null) !== ($info['md5'] ?? '')) {
                        $need[(string) $sid][] = (string) $date;
                    }
                }
            }
        }
        $pairs = array_sum(array_map('count', $need));
        $log('Schedules: '.number_format($pairs).' station-days changed of '.number_format(count($stations) * count($dates)).'.');

        $del = $this->db->prepare('DELETE FROM sd_airings WHERE station_id = ? AND start >= ? AND start < ?');
        $ins = $this->db->prepare('INSERT OR REPLACE INTO sd_airings VALUES (?,?,?,?,?,?,?,?)');
        $md5 = $this->db->prepare('INSERT OR REPLACE INTO sd_sched_md5 VALUES (?,?,?)');
        foreach (array_chunk($need, self::SCHEDULE_BATCH, true) as $chunk) {
            $req = [];
            foreach ($chunk as $sid => $ds) {
                $req[] = ['stationID' => (string) $sid, 'date' => array_values($ds)];
            }
            $resp = $this->client->schedules($req);
            $this->db->beginTransaction();
            foreach ($resp as $day) {
                if (! is_array($day) || ! isset($day['programs'], $day['stationID'], $day['metadata']['startDate'])) {
                    continue;
                }
                $sid = (string) $day['stationID'];
                $d0 = strtotime($day['metadata']['startDate'].' 00:00:00 UTC');
                $del->execute([$sid, $d0, $d0 + 86400]);
                foreach ($day['programs'] as $p) {
                    $st = strtotime((string) ($p['airDateTime'] ?? ''));
                    if (! $st || empty($p['programID'])) {
                        continue;
                    }
                    $ins->execute([$sid, $st, $st + (int) ($p['duration'] ?? 0), (string) $p['programID'], (string) ($p['md5'] ?? ''),
                        empty($p['new']) ? 0 : 1, ($p['liveTapeDelay'] ?? '') === 'Live' ? 1 : 0, empty($p['premiere']) ? 0 : 1]);
                }
                $md5->execute([$sid, $day['metadata']['startDate'], (string) ($day['metadata']['md5'] ?? '')]);
            }
            $this->db->commit();
            unset($resp);
        }
    }

    private function fetchPrograms(callable $log): void
    {
        $need = $this->db->query('SELECT DISTINCT a.pid FROM sd_airings a LEFT JOIN sd_programs p ON p.pid = a.pid
            WHERE p.pid IS NULL OR p.md5 <> a.pmd5')->fetchAll(PDO::FETCH_COLUMN);
        $log('Programmes: '.number_format(count($need)).' new or changed.');
        $ins = $this->db->prepare('INSERT OR REPLACE INTO sd_programs VALUES (?,?,?)');
        foreach (array_chunk($need, self::PROGRAM_BATCH) as $chunk) {
            $resp = $this->client->programs($chunk);
            $this->db->beginTransaction();
            foreach ($resp as $p) {
                if (is_array($p) && ! empty($p['programID']) && isset($p['titles'])) {
                    $ins->execute([(string) $p['programID'], (string) ($p['md5'] ?? ''), json_encode(self::slim($p), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                }
            }
            $this->db->commit();
            unset($resp);
        }
        $this->db->exec('DELETE FROM sd_programs WHERE pid NOT IN (SELECT DISTINCT pid FROM sd_airings)');
    }

    /** Keep only what the guide uses (a full programme record is several times larger). */
    private static function slim(array $p): array
    {
        $gn = [];
        foreach ((array) ($p['metadata'] ?? []) as $m) {
            if (isset($m['Gracenote'])) {
                $gn = array_intersect_key((array) $m['Gracenote'], ['season' => 1, 'episode' => 1]);
                break;
            }
        }

        return array_filter([
            't' => (string) ($p['titles'][0]['title120'] ?? ''),
            'ep' => (string) ($p['episodeTitle150'] ?? ''),
            'd' => (string) ($p['descriptions']['description1000'][0]['description'] ?? $p['descriptions']['description100'][0]['description'] ?? ''),
            'g' => array_slice(array_values(array_filter((array) ($p['genres'] ?? []), 'is_string')), 0, 8),
            'gn' => $gn,
            'oad' => (string) ($p['originalAirDate'] ?? ''),
            'y' => (string) ($p['movie']['year'] ?? ''),
            'r' => (string) ($p['contentRating'][0]['code'] ?? ''),
        ]);
    }

    // ---------------------------------------------------------------- 4. the guide

    /** A Schedules Direct airing as a guide row, in the shape XmltvParser produces. */
    public static function row(string $tvg, array $a, array $p): array
    {
        $eps = [];
        $s = (int) ($p['gn']['season'] ?? 0);
        $e = (int) ($p['gn']['episode'] ?? 0);
        if ($s > 0 && $e > 0) {
            $eps['xmltv_ns'] = ($s - 1).'.'.($e - 1).'.';
            $eps['onscreen'] = sprintf('S%02dE%02d', $s, $e);
        }
        $pid = (string) $a['pid'];
        if (strlen($pid) === 14) {
            $eps['dd_progid'] = substr($pid, 0, 10).'.'.substr($pid, 10);
        }
        $oad = preg_replace('/\D/', '', (string) ($p['oad'] ?? ''));
        $flags = [];
        if ((int) $a['new']) {
            $flags['new'] = '1';
        } elseif ($oad !== '') {
            $flags['previously-shown'] = $oad;
        }
        if ((int) $a['premiere']) {
            $flags['premiere'] = '1';
        }
        if ((int) $a['live']) {
            $flags['live'] = '1';
        }
        $genres = (array) ($p['g'] ?? []);

        return [
            'tvg_id' => $tvg, 'start' => (int) $a['start'], 'stop' => (int) $a['stop'], 'timeshift' => '+0000',
            'title' => mb_substr((string) ($p['t'] ?? ''), 0, 512), 'sub_title' => mb_substr((string) ($p['ep'] ?? ''), 0, 512),
            'desc' => (string) ($p['d'] ?? ''), 'category' => (string) ($genres[0] ?? ''),
            'episode_num' => $eps['xmltv_ns'] ?? $eps['dd_progid'] ?? '', 'icon' => '',
            'year' => $oad !== '' ? $oad : (string) ($p['y'] ?? ''), 'rating' => mb_substr((string) ($p['r'] ?? ''), 0, 32),
            'info' => XmltvParser::info($genres, $eps, $flags),
        ];
    }

    private function compose(array $targets, array $map, callable $log): array
    {
        $byTvg = [];
        foreach ($targets['channels'] as $c) {
            $byTvg[$c['tvg_id']] ??= $c;
            $byTvg[$c['tvg_id']]['sources'][$c['provider_id']] = true;
        }
        $stationInfo = [];
        foreach ($this->db->query('SELECT station_id, name, logo FROM sd_stations ORDER BY pos') as $r) {
            $stationInfo[$r['station_id']] ??= $r;
        }
        $minStop = time() - 6 * 3600;
        $horizon = M3uGuideImporter::horizon();

        // Read every Schedules Direct row first, one station at a time, so the guide reload below
        // never holds a read cursor open on the same connection it is writing through.
        $q = $this->db->prepare('SELECT a.start, a.stop, a.pid, a.new, a.live, a.premiere, p.json FROM sd_airings a
            JOIN sd_programs p ON p.pid = a.pid WHERE a.station_id = ? AND a.stop > ? AND a.start <= ? ORDER BY a.start');

        $this->store->guideReloadBegin();
        $sdCh = 0;
        $fallback = [];
        foreach ($byTvg as $tvg => $c) {
            $sid = $map[$tvg] ?? null;
            if ($sid !== null && isset($stationInfo[$sid])) {
                $q->execute([$sid, $minStop, $horizon]);
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
                if ($rows) {
                    $this->store->guideChannel($tvg, $c['name'], $stationInfo[$sid]['logo'] ?: $c['tvg_logo']);
                    foreach ($rows as $a) {
                        $this->store->guideProgramme(self::row($tvg, $a, (array) json_decode($a['json'], true)));
                    }
                    $sdCh++;

                    continue;
                }
            }
            foreach (array_keys($c['sources'] ?? []) as $pid) {
                if ($pid > 0 && $pid !== $this->provider->id) {
                    $fallback[$pid][] = $tvg;
                }
            }
        }

        // Everything else: the channel's own provider guide, as it stands.
        $done = [];
        $fbCh = 0;
        foreach ($fallback as $pid => $tvgs) {
            if (! ProviderStore::exists($pid)) {
                continue;
            }
            $src = new ProviderStore($pid);
            $tvgs = array_values(array_diff(array_unique($tvgs), array_keys($done)));
            foreach ($src->guideChannelsForIds($tvgs) as $gc) {
                $this->store->guideChannel($gc['tvg_id'], $gc['display_name'], $gc['icon']);
                $done[$gc['tvg_id']] = true;
                $fbCh++;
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
        $log("Guide: {$sdCh} channels from Schedules Direct, {$fbCh} from their own provider guides; {$g['programmes']} programmes.");

        return $g + ['sd_channels' => $sdCh, 'fallback_channels' => $fbCh];
    }
}
