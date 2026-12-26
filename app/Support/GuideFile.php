<?php

namespace App\Support;

/**
 * Guide files come from URLs users choose, so their size is attacker-controlled. Downloads are
 * already capped as they arrive; this caps what a compressed download may expand into. Without
 * it a small gzip "bomb" inflates into hundreds of gigabytes and fills the disk under MySQL.
 */
class GuideFile
{
    /** True when the file starts with the gzip magic bytes. */
    public static function isGzip(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if (! $h) {
            return false;
        }
        $magic = (string) fread($h, 2);
        fclose($h);

        return strlen($magic) === 2 && ord($magic[0]) === 0x1F && ord($magic[1]) === 0x8B;
    }

    /** The most a decompressed guide may be, in bytes. */
    public static function maxBytes(): int
    {
        return max(1, (int) config('guidearr.feed.guide_max_bytes', 1288490188));
    }

    /**
     * Stream-decompress $src into $dst, one megabyte at a time, stopping once the output passes
     * $maxBytes. Returns null on success, or why it failed; on failure $dst is removed.
     */
    public static function inflate(string $src, string $dst, ?int $maxBytes = null): ?string
    {
        $maxBytes ??= self::maxBytes();

        $in = @gzopen($src, 'rb');
        if (! $in) {
            return 'could not be opened as gzip';
        }
        $out = @fopen($dst, 'wb');
        if (! $out) {
            gzclose($in);

            return 'could not write the decompressed file';
        }

        $written = 0;
        $error = null;
        while (! gzeof($in)) {
            $buf = gzread($in, 1 << 20);
            if ($buf === false) {
                $error = 'is corrupt';
                break;
            }
            $written += strlen($buf);
            if ($written > $maxBytes) {
                $error = 'expands past '.self::mb($maxBytes).' when decompressed';
                break;
            }
            if (fwrite($out, $buf) === false) {
                $error = 'could not write the decompressed file';
                break;
            }
        }
        gzclose($in);
        fclose($out);

        if ($error !== null) {
            @unlink($dst);

            return $error;
        }
        @chmod($dst, 0666);

        return null;
    }

    public static function mb(int $bytes): string
    {
        return number_format($bytes / 1048576).' MB';
    }
}
