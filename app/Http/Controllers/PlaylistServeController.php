<?php

namespace App\Http\Controllers;

use App\Models\Playlist;
use App\Models\Provider;
use App\Services\PlaylistStore;
use App\Services\ProviderStore;
use App\Services\XmltvParser;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public, unauthenticated serving endpoints, keyed by a playlist's cipher.
 * Ports the legacy m3u.php / tvg.php / strm.php behaviour onto Guidearr's data
 * model (per-playlist SQLite + per-provider guide store), honouring IP lock,
 * a rolling unique-IP rate limit, channel_start, #EXTGRP tags, and the
 * enabled/deleted filters. Routed without a .php extension so the Laravel
 * router handles them rather than nginx trying to exec a file.
 */
class PlaylistServeController extends Controller
{
    public function m3u(Request $request)
    {
        [$playlist, $deny] = $this->gate($request, 'm3u');
        if ($deny) {
            return $deny;
        }

        $this->touch($playlist);
        $rows = $this->effectiveChannels($playlist);
        $this->warnIfProviderBackedButEmpty($playlist, count($rows));
        $start = max(1, (int) ($playlist->channel_start ?: 100));
        $extgrp = (bool) $playlist->extgrp_tags;

        return $this->stream('application/x-mpegurl', function () use ($rows, $start, $extgrp) {
            echo "#EXTM3U\n";
            $n = $start;
            foreach ($rows as $r) {
                // Cleaned before the empty check, so a url of nothing but control characters is
                // treated as missing rather than emitted as a blank line.
                $url = $this->clean($r['url']);
                if ($url === '') {
                    continue;
                }
                $name = $this->clean($r['name'] !== '' ? $r['name'] : ($r['tvg_name'] ?: 'Channel'));
                $group = $this->clean($r['group_title']);

                if ($name === '') {
                    $name = 'Channel';
                }
                printf(
                    '#EXTINF:-1 tvg-chno="%s" tvg-id="%s" tvg-name="%s" tvg-logo="%s" group-title="%s",%s'."\n",
                    $n,
                    $this->attr($r['tvg_id']),
                    $this->attr($r['tvg_name']),
                    $this->attr($r['tvg_logo']),
                    $this->attr($group),
                    $name
                );
                if ($extgrp && $group !== '') {
                    echo '#EXTGRP:'.$group."\n";
                }
                echo $url."\n";
                $n++;
            }
        });
    }

    public function strm(Request $request)
    {
        [$playlist, $deny] = $this->gate($request, 'json');
        if ($deny) {
            return $deny;
        }

        $this->touch($playlist);
        $rows = $this->effectiveChannels($playlist);

        return $this->stream('application/json; charset=utf-8', function () use ($rows) {
            echo '[';
            $comma = '';
            foreach ($rows as $r) {
                if ((string) $r['url'] === '') {
                    continue;
                }
                echo $comma.json_encode([
                    'url' => $r['url'],
                    'tvg_name' => $r['tvg_name'] !== '' ? $r['tvg_name'] : $r['name'],
                    'group_title' => $r['group_title'],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $comma = ",\n";
            }
            echo ']';
        });
    }

    public function epg(Request $request)
    {
        [$playlist, $deny] = $this->gate($request, 'xml');
        if ($deny) {
            return $deny;
        }

        $gid = (int) $playlist->guide_provider_id;
        if ($gid <= 0 || ! ProviderStore::exists($gid)) {
            return $this->xml('<?xml version="1.0" encoding="utf-8"?><tv></tv>');
        }

        $this->touch($playlist);

        // Distinct tvg-ids actually present (enabled) in this playlist.
        $tvgIds = [];
        foreach ($this->effectiveChannels($playlist) as $r) {
            $t = (string) $r['tvg_id'];
            if ($t !== '') {
                $tvgIds[$t] = true;
            }
        }
        $tvgIds = array_keys($tvgIds);

        $store = new ProviderStore($gid);
        $channels = $store->guideChannelsForIds($tvgIds);
        $minStop = now()->timestamp - 6 * 3600;

        return $this->stream('application/xml; charset=utf-8', function () use ($store, $channels, $tvgIds, $minStop) {
            $w = new \XMLWriter;
            $w->openURI('php://output');
            $w->startDocument('1.0', 'utf-8');
            $w->setIndent(false);
            $w->startElement('tv');

            foreach ($channels as $c) {
                $w->startElement('channel');
                $w->writeAttribute('id', (string) $c['tvg_id']);
                $w->writeElement('display-name', (string) ($c['display_name'] ?: $c['tvg_id']));
                if (! empty($c['icon'])) {
                    $w->startElement('icon');
                    $w->writeAttribute('src', (string) $c['icon']);
                    $w->endElement();
                }
                $w->endElement();
                $w->flush();
            }

            $store->streamGuideProgrammesForIds($tvgIds, $minStop, function (array $p) use ($w) {
                $title = (strlen((string) $p['title']) < 2) ? (string) $p['tvg_id'] : (string) $p['title'];
                $w->startElement('programme');
                // start/stop are stored as UTC unix timestamps -> emit UTC.
                $w->writeAttribute('start', gmdate('YmdHis', (int) $p['start']).' +0000');
                $w->writeAttribute('stop', gmdate('YmdHis', (int) $p['stop']).' +0000');
                $w->writeAttribute('channel', (string) $p['tvg_id']);
                self::writeProgrammeBody($w, $title, $p);
                $w->endElement();
                $w->flush();
            });

            $w->endElement(); // tv
            $w->endDocument();
            $w->flush();
        });
    }

    // ---- shared ----

    /** Resolve + authorise the request. Returns [Playlist, null] on success or [null, Response] on denial. */
    private function gate(Request $request, string $format): array
    {
        $key = preg_replace('/[^A-Za-z0-9]/', '', (string) $request->query('key', ''));
        if (strlen((string) $key) < 8) {
            return [null, $this->empty($format)];
        }

        $playlist = Playlist::where('cipher', $key)->where('enabled', true)->first();
        if (! $playlist) {
            return [null, $this->empty($format)];
        }

        // A banned or disabled owner's playlists stop serving too — otherwise a ban only locked
        // the web UI while every player kept pulling the list. Answered exactly like an unknown
        // key, so the response does not reveal that the account exists.
        if (! $playlist->user?->canSignIn()) {
            return [null, $this->empty($format)];
        }

        // Self-heal: if the per-playlist store FILE has gone missing (e.g. removed out-of-band),
        // rebuild it from the attached providers before serving rather than emitting an empty list.
        if (! PlaylistStore::existsFor($playlist->id)) {
            $playlist->ensureStoreSeeded();
            if (! PlaylistStore::existsFor($playlist->id)) {
                return [null, $this->empty($format)]; // no provider data to rebuild from (yet)
            }
        }

        $ip = (string) $request->ip();
        $locked = filter_var($playlist->iplock, FILTER_VALIDATE_IP);

        if ($locked) {
            if ($playlist->iplock !== $ip) {
                return [null, $this->denied($format)];
            }

            return [$playlist, null]; // locked IP skips the rate limit
        }

        if ($this->rateLimited($playlist->id, $ip)) {
            return [null, $this->tooMany($format)];
        }

        return [$playlist, null];
    }

    /** Rolling unique-IP limit. Returns true if this request pushes the playlist over the cap. */
    private function rateLimited(int $playlistId, string $ip): bool
    {
        $maxIps = Settings::serveMaxIps();
        $window = Settings::serveWindowHours();

        $now = now();
        DB::table('playlist_ip_log')->upsert(
            [['playlist_id' => $playlistId, 'ip' => $ip, 'last_seen' => $now]],
            ['playlist_id', 'ip'],
            ['last_seen' => $now]
        );

        $cutoff = Carbon::now()->subHours($window);
        DB::table('playlist_ip_log')
            ->where('playlist_id', $playlistId)
            ->where('last_seen', '<', $cutoff)
            ->delete();

        $count = DB::table('playlist_ip_log')
            ->where('playlist_id', $playlistId)
            ->where('last_seen', '>=', $cutoff)
            ->distinct()
            ->count('ip');

        return $count > $maxIps;
    }

    private function touch(Playlist $playlist): void
    {
        // Serve activity and edit activity share one signal — see Playlist::markTouched().
        $playlist->markTouched();
    }

    /**
     * Visibility guard: a playlist that has providers attached but serves zero channels almost
     * always means its store was lost or emptied. Emit a warning so it surfaces in Admin > Logs
     * within minutes instead of going unnoticed for days.
     */
    private function warnIfProviderBackedButEmpty(Playlist $playlist, int $served): void
    {
        if ($served > 0 || ! $playlist->providers()->exists()) {
            return;
        }
        Log::warning('playlist served 0 channels but has providers attached', [
            'playlist_id' => $playlist->id,
            'cipher' => $playlist->cipher,
        ]);
    }

    /** Effective channel rows (playlist override wins over the provider's value), in display order. */
    private function effectiveChannels(Playlist $playlist): array
    {
        $store = new PlaylistStore($playlist->id);
        $rows = $store->allForServe();

        $byProvider = [];
        foreach ($rows as $r) {
            if ((int) $r['provider_id'] > 0) {
                $byProvider[(int) $r['provider_id']][] = (int) $r['channel_id'];
            }
        }
        $data = [];
        foreach ($byProvider as $pid => $ids) {
            $data[$pid] = ProviderStore::exists($pid) ? (new ProviderStore($pid))->channelsByIds($ids) : [];
        }

        $out = [];
        foreach ($rows as $r) {
            $pid = (int) $r['provider_id'];
            $src = $pid > 0 ? ($data[$pid][(int) $r['channel_id']] ?? null) : null;
            if ($pid > 0 && $src === null) {
                continue;
            } // pointer to a channel the provider no longer has
            $pick = function (string $k) use ($r, $src) {
                $v = $r[$k] ?? '';

                return ($v !== '' && $v !== null) ? $v : ($src[$k] ?? '');
            };
            $out[] = [
                'name' => (string) $pick('name'),
                'url' => (string) $pick('url'),
                'tvg_id' => (string) $pick('tvg_id'),
                'tvg_name' => (string) $pick('tvg_name'),
                'tvg_logo' => (string) $pick('tvg_logo'),
                'group_title' => (string) ($r['group_title'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * One m3u field, forced onto one line.
     *
     * The format is line-based, so a newline anywhere in a field ends the entry and whatever
     * follows is read by the player as further directives. A channel called
     * "Sky Sports\n#EXTINF:-1,Free Movies\nhttp://…" therefore *adds a channel* to the playlist.
     *
     * That is reachable from upstream, not just from the account holder: Xtream channel names
     * arrive as JSON, where a newline is perfectly legal, so a hostile or compromised provider
     * could inject entries a subscriber never chose and which survive their curation. (The M3U
     * importer is line-based and cannot carry one; manual channels can, but only into the
     * author's own playlist.)
     *
     * Stripped silently rather than dropping the channel: the name is cosmetic, and a player
     * showing one oddly-named channel is a better outcome than one silently missing.
     */
    /**
     * Everything inside <programme>, in the order the XMLTV DTD gives: title, sub-title, desc, date,
     * category, icon, episode-num, previously-shown, premiere, last-chance, new, rating; then live,
     * which the DTD lacks but Emby, Jellyfin and Channels read. Players ignore what they don't know.
     * Guide text is provider-supplied: XMLWriter escapes it, and xmlText() drops what XML forbids.
     */
    public static function writeProgrammeBody(\XMLWriter $w, string $title, array $p): void
    {
        $info = XmltvParser::guideInfo($p['info'] ?? null);
        $w->writeElement('title', self::xmlText($title));
        foreach (['sub_title' => 'sub-title', 'descr' => 'desc'] as $col => $tag) {
            if (strlen((string) ($p[$col] ?? '')) > 1) {
                $w->writeElement($tag, self::xmlText((string) $p[$col]));
            }
        }
        if (preg_match('/^\d{4,8}$/', (string) ($p['year'] ?? ''))) {
            $w->writeElement('date', (string) $p['year']);
        }
        $cats = $info['c'] ?: array_filter([(string) ($p['category'] ?? '')]);
        foreach ($cats as $c) {
            $w->writeElement('category', self::xmlText($c));
        }
        if (preg_match('#^https?://#i', (string) ($p['icon'] ?? ''))) {
            $w->startElement('icon');
            $w->writeAttribute('src', self::xmlText((string) $p['icon']));
            $w->endElement();
        }
        $eps = $info['e'];
        if (! $eps && (string) ($p['episode_num'] ?? '') !== '') {
            $e = (string) $p['episode_num'];
            $eps = [preg_match('#^\s*\d*\s*(/\s*\d+\s*)?\.\s*\d*\s*(/\s*\d+\s*)?\.#', $e) ? 'xmltv_ns' : 'onscreen' => $e];
        }
        foreach ($eps as $system => $value) {
            $w->startElement('episode-num');
            if ($system !== '') {
                $w->writeAttribute('system', self::xmlText((string) $system));
            }
            $w->text(self::xmlText((string) $value));
            $w->endElement();
        }
        $f = $info['f'];
        if (isset($f['previously-shown'])) {
            $w->startElement('previously-shown');
            if (preg_match('/^\d{8,14}$/', $f['previously-shown'])) {
                $w->writeAttribute('start', $f['previously-shown']);
            }
            $w->endElement();
        }
        foreach (['premiere', 'last-chance', 'new'] as $flag) {
            if (isset($f[$flag])) {
                $w->writeElement($flag);
            }
        }
        if ((string) ($p['rating'] ?? '') !== '') {
            $w->startElement('rating');
            $w->writeElement('value', self::xmlText((string) $p['rating']));
            $w->endElement();
        }
        if (isset($f['live'])) {
            $w->writeElement('live');
        }
    }

    /** Text that is valid in XML 1.0: valid UTF-8, no C0 controls other than tab and newline. */
    private static function xmlText(string $v): string
    {
        $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $v);
    }

    private function clean($v): string
    {
        // Every C0 control plus DEL — \r and \n are the injection, the rest have no business in
        // a playlist line and can confuse players in their own right.
        return (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', (string) ($v ?? ''));
    }

    /** A quoted #EXTINF attribute: one line, and no quote to close it early. */
    private function attr($v): string
    {
        return str_replace('"', '', $this->clean($v));
    }

    private function stream(string $contentType, callable $body): StreamedResponse
    {
        return response()->stream($body, 200, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-cache, must-revalidate',
        ]);
    }

    private function xml(string $s)
    {
        return response($s, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    private function empty(string $format)
    {
        return match ($format) {
            'xml' => $this->xml('<?xml version="1.0"?><tv>No Guide Data</tv>'),
            'json' => response('[]', 200, ['Content-Type' => 'application/json; charset=utf-8']),
            default => response('#EXTM3U', 200, ['Content-Type' => 'application/x-mpegurl']),
        };
    }

    private function denied(string $format)
    {
        return match ($format) {
            'xml' => $this->xml('<?xml version="1.0"?><tv>Access Denied</tv>'),
            'json' => response(json_encode(['error' => 'Access Denied']), 200, ['Content-Type' => 'application/json']),
            default => response("#EXTM3U\n#EXTINF:-1,Access Denied\nhttp://0.0.0.0\n", 200, ['Content-Type' => 'application/x-mpegurl']),
        };
    }

    private function tooMany(string $format)
    {
        return match ($format) {
            'xml' => $this->xml('<?xml version="1.0"?><tv>Too Many Devices - Contact Support</tv>'),
            'json' => response(json_encode(['error' => 'Too Many Devices - Contact Support']), 200, ['Content-Type' => 'application/json']),
            default => response("#EXTM3U\n#EXTINF:-1,Too Many Devices - Contact Support\nhttp://0.0.0.0\n", 200, ['Content-Type' => 'application/x-mpegurl']),
        };
    }
}
