<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The PHP base image is pinned to a patch release, never a floating tag.
 *
 * A floating tag such as php:8.4-fpm-alpine is only re-fetched with `--pull`, so the
 * documented upgrade (`git pull && docker compose up -d --build`) rebuilt on whatever base
 * the host already had cached — a PHP security release never arrived. A pinned tag the host
 * does not have is always fetched, which makes the PHP version part of what a pull delivers.
 *
 * The floor is the last PHP security release this install must have. Raise it with each one:
 * - 8.4.27: php2shell (CVE-2026-109618 / CVE-2026-109619), unauthenticated RCE through a
 *   crafted multipart body, parsed before any application code runs.
 * - 8.4.28: CVE-2026-129289 (PHP-FPM request smuggling), CVE-2026-115560 (session
 *   serializer), CVE-2026-129496 (timezone cache use-after-free).
 * - 8.4.29: CVE-2026-150690 / CVE-2026-150691 (OPcache and JIT worker crashes), CVE-2024-8928
 *   (aborted requests leave temp files), CVE-2026-150739 (DateTimeZone DoS), CVE-2026-151083
 *   (mysqlnd over-reads), CVE-2026-151070 (gb18030 escaping).
 */
class PhpBaseImageTest extends TestCase
{
    private const MINIMUM = '8.4.29';

    private function baseTag(): string
    {
        $df = (string) file_get_contents(base_path('Dockerfile'));

        $this->assertMatchesRegularExpression('/^FROM php:\S+/m', $df, 'the app stage must build FROM a php image');
        preg_match_all('/^FROM php:(\S+)/m', $df, $m);

        return end($m[1]);
    }

    public function test_the_base_image_is_pinned_to_a_patch_release(): void
    {
        $this->assertMatchesRegularExpression(
            '/^\d+\.\d+\.\d+-fpm-alpine/',
            $this->baseTag(),
            'pin the PHP base to an exact patch (e.g. 8.4.28-fpm-alpine): a floating tag is not re-fetched by --build',
        );
    }

    public function test_the_pinned_php_is_not_older_than_the_last_security_fix(): void
    {
        preg_match('/^(\d+\.\d+\.\d+)/', $this->baseTag(), $m);

        $this->assertTrue(
            version_compare($m[1] ?? '0', self::MINIMUM, '>='),
            "PHP base {$m[1]} is older than ".self::MINIMUM.' (last PHP security release)',
        );
    }
}
