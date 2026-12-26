<?php

namespace App\Services;

use App\Support\GuideFile;
use App\Support\OutboundUrl;

use App\Support\Utf8;

use App\Models\Provider;

/**
 * Xtream Codes importer. Sequential + memory-flat, mirroring the rockmym3u
 * reference: get_live_categories -> groups, get_live_streams -> channels
 * (versioned mark-sweep), then xmltv.php streamed to disk and parsed into the
 * per-provider guide tables via an atomic reload. The XMLTV temp file is
 * downloaded fresh each run and deleted after parsing.
 */
class XtreamImporter
{
    private const SIZE_CAP = 300 * 1024 * 1024; // 300 MB hard cap on the guide download, matching the reference

    /**
     * Cap on a JSON API response. It is held in memory and decoded there, so it must stay well under
     * PHP's memory_limit, or a huge response kills the job with a fatal error instead of an error message.
     */
    private static function apiCap(): int
    {
        return max(1, (int) config('guidearr.feed.api_max_bytes', 134217728));
    }

    /** scheme://host:port derived from the provider's panel URL. */
    public static function baseUrl(Provider $provider): string
    {
        return self::baseUrlFromString((string) $provider->url);
    }

    /** scheme://host:port derived from a raw panel URL string. */
    public static function baseUrlFromString(string $url): string
    {
        $u = parse_url($url);
        $scheme = $u['scheme'] ?? 'http';
        $host   = $u['host'] ?? trim($url);
        $port   = isset($u['port']) ? ':' . $u['port'] : '';

        return rtrim("{$scheme}://{$host}{$port}", '/');
    }

    /** Build the playable Xtream live URL. Single source of truth for the URL shape. */
    public static function xtreamLiveUrl(string $base, string $user, string $pass, string $sid): string
    {
        return "{$base}/live/" . rawurlencode($user) . '/' . rawurlencode($pass) . "/{$sid}.ts";
    }

    /**
     * Fetch just the live-stream IDs for a set of credentials, without writing anything.
     * Used to preview/match channels before applying a credential change.
     *
     * @return string[] stream_id values as strings
     */
    public function fetchLiveStreamIds(string $base, string $user, string $pass): array
    {
        $api = "{$base}/player_api.php?username=" . rawurlencode($user) . '&password=' . rawurlencode($pass);
        $streams = $this->fetchJson($api . '&action=get_live_streams');
        if (! is_array($streams) || count($streams) < 1) {
            throw new \RuntimeException("This doesn't look like an Xtream API (bad streams response).");
        }
        $ids = [];
        foreach ($streams as $s) {
            if (is_array($s) && isset($s['stream_id']) && (string) $s['stream_id'] !== '') {
                $ids[] = (string) $s['stream_id'];
            }
        }

        return $ids;
    }

    /** Map one get_live_streams entry to a channels-table row (existing m3u-shaped columns). */
    public static function mapStreamToChannel(array $s, array $catNameById, string $base, string $user, string $pass): array
    {
        $sid   = (string) ($s['stream_id'] ?? '');
        $catId = (string) ($s['category_id'] ?? '');
        $group = $catNameById[$catId] ?? '[Dummy]';
        if ($group === '') {
            $group = '[Dummy]';
        }
        $name = substr((string) ($s['name'] ?? 'dummy'), 0, 255);
        $epg  = (string) ($s['epg_channel_id'] ?? '');
        if ($epg === '' || strtolower($epg) === 'dummy') {
            $epg = $name;
        }

        return [
            'name'     => $name,
            'tvg_name' => $name,
            'tvg_id'   => Utf8::cut($epg, 125),
            'tvg_logo' => (string) ($s['stream_icon'] ?? ''),
            'group'    => $group,
            'type'     => (string) ($s['stream_type'] ?? 'Live'),
            'url'      => self::xtreamLiveUrl($base, $user, $pass, $sid),
            'ext'      => 'ts',
        ];
    }

    /** @return array{channels:int,groups:int,guide_channels:int,programmes:int,removed:int} */
    public function import(Provider $provider, string $version, callable $log): array
    {
        $base = self::baseUrl($provider);
        $user = (string) $provider->username;
        $pass = (string) $provider->password;
        if ($user === '' || $pass === '') {
            throw new \RuntimeException('Xtream provider needs a username and password.');
        }
        $api = "{$base}/player_api.php?username=" . rawurlencode($user) . '&password=' . rawurlencode($pass);

        // 1) Categories -> groups
        $log('Fetching live categories…');
        $cats = $this->fetchJson($api . '&action=get_live_categories');
        if (! is_array($cats)) {
            throw new \RuntimeException("This doesn't look like an Xtream API (bad categories response).");
        }
        $catNameById = [];
        foreach ($cats as $c) {
            if (isset($c['category_id'])) {
                $catNameById[(string) $c['category_id']] = (string) ($c['category_name'] ?? 'Unknown');
            }
        }

        $store = new ProviderStore($provider->id);
        $store->begin();
        $order = $store->nextGroupOrder();
        foreach ($catNameById as $title) {
            $store->upsertGroup($title !== '' ? $title : 'Unknown', $order, $version);
            $order += 10;
        }
        $store->upsertGroup('[Dummy]', $order, $version);
        $store->commit();

        // 2) Streams -> channels
        $log('Fetching live streams…');
        $streams = $this->fetchJson($api . '&action=get_live_streams');
        if (! is_array($streams) || count($streams) < 1) {
            throw new \RuntimeException("This doesn't look like an Xtream API (bad streams response).");
        }

        $n = 0;
        $store->begin();
        foreach ($streams as $s) {
            if (! is_array($s)) {
                continue;
            }
            $store->upsertChannel(self::mapStreamToChannel($s, $catNameById, $base, $user, $pass), $version);
            if (++$n % 2000 === 0) {
                $store->commit();
                usleep(50000);
                $store->begin();
            }
        }
        $store->commit();

        $removed = $store->sweep($version);
        $counts  = $store->counts();
        $log("Streams: {$n} processed (removed {$removed}); store holds {$counts['channels']} channels in {$counts['groups']} groups.");

        // 3) XMLTV guide -> guide tables (atomic reload)
        $guide = ['guide_channels' => 0, 'programmes' => 0, 'enhanced' => 0];
        $log('Downloading XMLTV guide (this can take a while)…');
        $xmltvUrl = "{$base}/xmltv.php?username=" . rawurlencode($user) . '&password=' . rawurlencode($pass);
        $path     = ProviderStore::xmltvPath($provider->id);
        @unlink($path);

        $bytes  = 0;
        $failed = false;
        try {
            $bytes = $this->downloadXmltv($xmltvUrl, $path);
        } catch (\Throwable $e) {
            // The guide reload below is atomic and only runs on a successful download, so the
            // previously stored guide survives untouched — say so, rather than implying data loss.
            $failed = true;
            $log('Guide download failed: ' . $e->getMessage() . ' — keeping the previously stored guide.');
        }

        // A panel may serve a raw .xml.gz with no Content-Encoding, which curl leaves compressed.
        // Inflate it with a cap on the output, so a small file cannot expand to fill the disk.
        if ($bytes > 0 && is_file($path) && GuideFile::isGzip($path)) {
            $gz = $path . '.gz';
            @rename($path, $gz);
            if ($why = GuideFile::inflate($gz, $path)) {
                $failed = true;
                $bytes = 0;
                $log("Guide file {$why} — keeping the previously stored guide.");
            }
            @unlink($gz);
        }
        if ($bytes > 0 && is_file($path) && ! XmltvParser::looksLikeXml($path)) {
            $failed = true;
            $bytes = 0;
            $log('Guide is not XMLTV (HTML or other content) — keeping the previously stored guide.');
        }

        if ($bytes > 0 && is_file($path)) {
            $minStop = now()->timestamp - 6 * 3600; // keep programmes ending within the last 6h or later
            $store->guideReloadBegin();
            $parsed = XmltvParser::stream(
                $path,
                fn (array $c) => $store->guideChannel($c['tvg_id'], $c['display_name'], $c['icon']),
                fn (array $p) => $store->guideProgramme($p),
                $minStop,
                M3uGuideImporter::horizon(),
            );
            $guide = $store->guideReloadCommit();
            @unlink($path);
            if ($parsed['skipped'] > 0) {
                $log("Skipped {$parsed['skipped']} oversized guide entries (more than " . XmltvParser::MAX_NODES . ' XML nodes each).');
            }
            if ($provider->enhance_guide) {
                $enh = $store->enhanceGuideFromChannelNames();
                $guide['enhanced'] = $enh['added'];
                if ($enh['added'] > 0) {
                    $guide['programmes'] = $store->guideCounts()['programmes']; // filler removed, events inserted
                    $msg = "Guide enhanced: {$enh['added']} event/PPV channels given real guide data from their names";
                    if ($enh['cleared'] > 0) {
                        $msg .= "; replaced {$enh['cleared']} \"No EVENT Today\" filler entries";
                    }
                    $log($msg . '.');
                } elseif ($enh['examined'] > 0) {
                    $log("Guide enhance: {$enh['examined']} event channels found, but their events have already ended — kept existing listings.");
                }
            }
            $log("Guide: {$guide['guide_channels']} channels, {$guide['programmes']} programmes (stop ≥ now-6h).");
        } else {
            @unlink($path);
            if (! $failed) {
                // Only claim the provider has no guide when it genuinely returned zero bytes without
                // erroring — a failed download already logged its own, more specific reason above.
                $log('No XMLTV guide returned (provider may not supply one).');
            }
        }

        return [
            'channels'       => $counts['channels'],
            'groups'         => $counts['groups'],
            'guide_channels' => $guide['guide_channels'],
            'programmes'     => $guide['programmes'],
            'enhanced'       => $guide['enhanced'] ?? 0,
            'removed'        => $removed,
        ];
    }

    /** GET an Xtream JSON endpoint (gzip, lax TLS, size-capped) and decode it. */
    private function fetchJson(string $url): mixed
    {
        OutboundUrl::assertAllowed($url);

        $ch = curl_init();
        $bytes = 0;
        $buf = '';
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_ENCODING => 'gzip,deflate',
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_CONNECTTIMEOUT => (int) config('guidearr.feed.connect_timeout', 30),
            CURLOPT_TIMEOUT => (int) config('guidearr.feed.timeout', 1200),
            CURLOPT_LOW_SPEED_LIMIT => (int) config('guidearr.feed.low_speed_limit', 1024),
            CURLOPT_LOW_SPEED_TIME => (int) config('guidearr.feed.low_speed_time', 60),
            CURLOPT_HTTPHEADER => ['Accept: application/json, */*;q=0.8', 'User-Agent: Guidearr/1.x'],
            CURLOPT_WRITEFUNCTION => function ($c, $data) use (&$bytes, &$buf) {
                $bytes += strlen($data);
                if ($bytes > self::apiCap()) {
                    return -1; // abort: exceeds cap
                }
                $buf .= $data;

                return strlen($data);
            },
        ] + OutboundUrl::curlOptions());

        // Each redirect hop is re-checked; the buffer resets so a 3xx body never merges in.
        $http = OutboundUrl::execFollowing($ch, $url, function () use (&$bytes, &$buf) {
            $bytes = 0;
            $buf = '';
        });
        $err  = curl_errno($ch);
        curl_close($ch);

        if ($err === CURLE_WRITE_ERROR && $bytes > self::apiCap()) {
            throw new \RuntimeException('API response is larger than ' . GuideFile::mb(self::apiCap()) . '.');
        }
        if ($err && $err !== CURLE_WRITE_ERROR) {
            throw new \RuntimeException('HTTP error fetching API: ' . curl_strerror($err));
        }
        if ($http >= 400) {
            throw new \RuntimeException("API returned HTTP {$http}.");
        }

        return json_decode($buf, true);
    }

    /** Stream the XMLTV guide straight to disk (gzip-decoded, size-capped). Returns bytes written. */
    private function downloadXmltv(string $url, string $path): int
    {
        OutboundUrl::assertAllowed($url);

        @mkdir(dirname($path), 0777, true);
        $fo = @fopen($path, 'wb');
        if (! $fo) {
            throw new \RuntimeException('Could not open guide temp file for writing.');
        }

        $ch = curl_init();
        $bytes = 0;
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_ENCODING => 'gzip',
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_CONNECTTIMEOUT => (int) config('guidearr.feed.connect_timeout', 30),
            CURLOPT_TIMEOUT => (int) config('guidearr.feed.timeout', 1200),
            CURLOPT_LOW_SPEED_LIMIT => (int) config('guidearr.feed.low_speed_limit', 1024),
            CURLOPT_LOW_SPEED_TIME => (int) config('guidearr.feed.low_speed_time', 60),
            CURLOPT_HTTPHEADER => ['Accept: application/xml, text/xml, */*;q=0.8', 'User-Agent: Guidearr/1.x'],
            CURLOPT_WRITEFUNCTION => function ($c, $data) use (&$bytes, $fo) {
                // A redirect body is discarded rather than written into the guide file.
                $code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
                if ($code >= 300 && $code < 400) {
                    return strlen($data);
                }
                $len = strlen($data);
                $bytes += $len;
                if ($bytes > self::SIZE_CAP) {
                    return -1;
                }

                return fwrite($fo, $data) === false ? 0 : $len;
            },
        ] + OutboundUrl::curlOptions());

        // Each redirect hop is re-checked before it is followed.
        $http = OutboundUrl::execFollowing($ch, $url, function () use (&$bytes, $fo) {
            $bytes = 0;
            ftruncate($fo, 0);
            rewind($fo);
        });
        $err = curl_errno($ch);
        fclose($fo);
        curl_close($ch);

        if ($err && $err !== CURLE_WRITE_ERROR) {
            throw new \RuntimeException('HTTP error downloading guide: ' . curl_strerror($err));
        }
        if ($http >= 400) {
            throw new \RuntimeException("Guide endpoint returned HTTP {$http}.");
        }

        @chmod($path, 0666);

        return $bytes;
    }
}
