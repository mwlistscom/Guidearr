<?php

namespace App\Support;

use App\Services\M3uDownloader;

/**
 * One download of a public URL, shared by every provider that uses it.
 *
 * Free sources (iptv-org lists, i.mjh.nz guides, xmltvfr…) are often added by many users. Each
 * refresh used to download its own copy, so a popular URL was fetched many times a day from this
 * host. Now a public URL is downloaded at most once per `guidearr.feed.shared_hours` (default 12),
 * and every refresh in that window gets a copy of that download. Each provider still loads the
 * copy into its own store, so playlists, channel ids, URL changes and deletion are unaffected.
 *
 * The cache is keyed on the exact URL, so a user only ever receives the bytes of a URL they gave
 * themselves. URLs that carry credentials (userinfo, credential-like query keys, Xtream endpoints)
 * are never cached: they are per-account and downloaded as before.
 */
final class SharedDownload
{
    /** Query keys that mark a URL as per-account. Matched against the whole key, case ignored. */
    private const CREDENTIAL_KEYS = '/^(user|username|login|pass|password|passwd|pwd|token|access_token|auth|authorization|key|apikey|api_key|secret|sig|signature|session|sessionid|sid|mac|hash|code)$/i';

    /** Xtream-style endpoints are always one account's, whatever the query looks like. */
    private const ACCOUNT_PATHS = '~/(get|player_api|panel_api|xmltv)\.php$~i';

    public static function isPublic(string $url): bool
    {
        $p = parse_url(trim($url));
        if (! is_array($p) || empty($p['host']) || ! in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) {
            return false;
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if (preg_match(self::ACCOUNT_PATHS, $p['path'] ?? '')) {
            return false;
        }
        if (isset($p['query'])) {
            foreach (explode('&', $p['query']) as $pair) {
                $k = urldecode(explode('=', $pair, 2)[0]);
                if (preg_match(self::CREDENTIAL_KEYS, preg_replace('/\[.*$/', '', $k))) {
                    return false;
                }
            }
        }

        return true;
    }

    public static function hours(): int
    {
        return max(0, (int) config('guidearr.feed.shared_hours', 12));
    }

    public static function dir(): string
    {
        return storage_path('app/shared-downloads');
    }

    /**
     * Download $url to $dest, or copy the shared download of it if one is fresh enough.
     * Same result as M3uDownloader::download(), plus `shared` (null: not shareable, 'reused': a
     * copy of an earlier download, 'downloaded': this call downloaded it for sharing) and, when
     * reused, `shared_age` in seconds.
     *
     * @return object{ok:bool, bytes:int, error:?string, file:string, shared:?string, shared_age:int}
     */
    public static function fetch(M3uDownloader $downloader, string $url, string $dest): object
    {
        $url = trim($url);
        $hours = self::hours();
        if ($hours === 0 || ! self::isPublic($url)) {
            $res = $downloader->download($url, $dest);
            $res->shared = null;
            $res->shared_age = 0;

            return $res;
        }

        $dir = self::dir();
        @mkdir($dir, 0775, true);
        $key = hash('sha256', $url);
        $file = "{$dir}/{$key}.dl";
        $meta = "{$dir}/{$key}.json";

        // One worker downloads; another refreshing the same URL meanwhile waits, then copies.
        @touch("{$dir}/{$key}.lock");   // fresh mtime, so sweep() never removes a lock in use
        $lock = @fopen("{$dir}/{$key}.lock", 'c');
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $m = is_file($meta) ? json_decode((string) @file_get_contents($meta), true) : null;
            $at = is_array($m) && ($m['url'] ?? null) === $url ? (int) ($m['fetched_at'] ?? 0) : 0;
            if ($at > now()->subHours($hours)->getTimestamp() && is_file($file) && self::place($file, $dest)) {
                $bytes = (int) filesize($dest);

                return (object) ['ok' => true, 'bytes' => $bytes, 'error' => null, 'file' => $dest,
                    'shared' => 'reused', 'shared_age' => max(0, now()->getTimestamp() - $at)];
            }

            $part = "{$file}.part";
            $res = $downloader->download($url, $part);
            $res->file = $dest;
            $res->shared = 'downloaded';
            $res->shared_age = 0;
            if (! $res->ok) {
                @unlink($part);   // a failure is never shared: the next refresh tries again

                return $res;
            }
            @rename($part, $file);
            @file_put_contents($meta, json_encode(['url' => $url, 'bytes' => $res->bytes, 'fetched_at' => now()->getTimestamp()]));
            if (! self::place($file, $dest)) {
                $res->ok = false;
                $res->error = 'Could not copy the download.';
            }

            return $res;
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /** Remove shared downloads older than $hours (they can no longer be reused). */
    public static function sweep(int $hours): int
    {
        $cutoff = now()->subHours($hours)->getTimestamp();
        $removed = 0;
        foreach (glob(self::dir().'/*') ?: [] as $f) {   // no GLOB_BRACE: musl (Alpine) lacks it
            $mtime = @filemtime($f);
            if ($mtime !== false && $mtime < $cutoff && @unlink($f)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** The log line for a fetch() result. */
    public static function describe(object $res): string
    {
        if ($res->shared !== 'reused') {
            return number_format($res->bytes).' bytes downloaded'.($res->shared === 'downloaded' ? ' (public URL: shared for '.self::hours().' h)' : '').'.';
        }
        $age = $res->shared_age < 3600 ? max(1, intdiv($res->shared_age, 60)).' min' : round($res->shared_age / 3600, 1).' h';

        return number_format($res->bytes)." bytes from the shared download of this public URL ({$age} old; public URLs are downloaded at most every ".self::hours().' h).';
    }

    /** A copy, never a link: the caller may rename or delete its file, and must not touch ours. */
    private static function place(string $src, string $dest): bool
    {
        @unlink($dest);

        return @copy($src, $dest);
    }
}
