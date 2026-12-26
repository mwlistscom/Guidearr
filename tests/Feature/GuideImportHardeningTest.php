<?php

namespace Tests\Feature;

use App\Services\ProviderValidator;
use App\Services\XmltvParser;
use App\Support\GuideFile;
use Tests\TestCase;

/**
 * Guide URLs are user-supplied, so a guide file is attacker-controlled. These pin the limits that
 * keep one from filling the disk or exhausting the host's memory.
 */
class GuideImportHardeningTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('app/feeds/hardening-'.bin2hex(random_bytes(4)));
        @mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function gz(string $name, string $content): string
    {
        $path = "{$this->dir}/{$name}";
        file_put_contents($path, gzencode($content, 9));

        return $path;
    }

    private function parse(string $xml, ?int $maxStart = null): array
    {
        $path = "{$this->dir}/g.xml";
        file_put_contents($path, $xml);
        $channels = [];
        $programmes = [];
        $r = XmltvParser::stream(
            $path,
            function (array $c) use (&$channels) {
                $channels[] = $c;
            },
            function (array $p) use (&$programmes) {
                $programmes[] = $p;
            },
            null,
            $maxStart,
        );

        return [$r, $channels, $programmes];
    }

    public function test_inflate_stops_a_gzip_bomb_at_the_cap_and_removes_the_partial_output(): void
    {
        // 8 MB of zeros compresses to a few KB: the shape of a decompression bomb.
        $src = $this->gz('bomb.gz', str_repeat("\0", 8 << 20));
        $this->assertLessThan(64 * 1024, filesize($src));

        $why = GuideFile::inflate($src, "{$this->dir}/bomb.xml", 2 << 20);

        $this->assertNotNull($why);
        $this->assertStringContainsString('expands past', $why);
        $this->assertFileDoesNotExist("{$this->dir}/bomb.xml");
    }

    public function test_inflate_uses_the_configured_cap_by_default(): void
    {
        config(['guidearr.feed.guide_max_bytes' => 1 << 20]);
        $src = $this->gz('big.gz', str_repeat('a', 3 << 20));

        $this->assertNotNull(GuideFile::inflate($src, "{$this->dir}/big.xml"));
        $this->assertFileDoesNotExist("{$this->dir}/big.xml");
    }

    public function test_inflate_passes_a_guide_under_the_cap_through_intact(): void
    {
        $xml = '<?xml version="1.0"?><tv><channel id="a"><display-name>A</display-name></channel></tv>';
        $src = $this->gz('ok.gz', $xml);

        $this->assertNull(GuideFile::inflate($src, "{$this->dir}/ok.xml", 1 << 20));
        $this->assertSame($xml, file_get_contents("{$this->dir}/ok.xml"));
    }

    public function test_parser_refuses_compressed_input_instead_of_inflating_it_unbounded(): void
    {
        // libxml inflates gzip transparently and without any limit, so the parser must never see it.
        $src = $this->gz('g.xml', '<?xml version="1.0"?><tv><channel id="a"/></tv>');

        $this->expectException(\RuntimeException::class);
        XmltvParser::stream($src, fn () => null, fn () => null);
    }

    public function test_an_element_with_too_many_nodes_is_skipped_and_parsing_continues(): void
    {
        $huge = str_repeat('<x/>', XmltvParser::MAX_NODES + 10);
        $xml = '<?xml version="1.0"?><tv>'
            .'<programme start="20261226100000 +0000" stop="20261226110000 +0000" channel="a"><title>Before</title></programme>'
            .'<programme start="20261226110000 +0000" stop="20261226120000 +0000" channel="a"><title>Huge</title>'.$huge.'</programme>'
            .'<programme start="20261226120000 +0000" stop="20261226130000 +0000" channel="a"><title>After</title></programme>'
            .'</tv>';

        [$r, , $programmes] = $this->parse($xml);

        $this->assertSame(['Before', 'After'], array_column($programmes, 'title'));
        $this->assertSame(1, $r['skipped']);
    }

    public function test_text_fields_are_cut_at_the_limit(): void
    {
        $long = str_repeat('d', XmltvParser::MAX_TEXT * 3);
        $xml = '<tv><programme start="20261226100000" stop="20261226110000" channel="a"><title>T</title><desc>'.$long.'</desc></programme></tv>';

        [, , $programmes] = $this->parse($xml);

        $this->assertSame(XmltvParser::MAX_TEXT, strlen($programmes[0]['desc']));
    }

    public function test_programmes_past_the_horizon_are_dropped(): void
    {
        $xml = '<tv>'
            .'<programme start="20261226100000 +0000" stop="20261226110000 +0000" channel="a"><title>Soon</title></programme>'
            .'<programme start="20271226100000 +0000" stop="20271226110000 +0000" channel="a"><title>Next year</title></programme>'
            .'</tv>';

        [, , $programmes] = $this->parse($xml, strtotime('2027-01-09 00:00:00 UTC'));

        $this->assertSame(['Soon'], array_column($programmes, 'title'));
    }

    public function test_every_stored_field_is_read_as_before(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <channel id="news.us"><display-name>News One</display-name><display-name>Second</display-name><icon src="http://logo/n.png"/></channel>
  <channel id="bare.us"/>
  <programme start="20261226100000 -0500" stop="20261226110000 -0500" channel="news.us">
    <title lang="en"><![CDATA[Evening & News]]></title>
    <title>Ignored second title</title>
    <sub-title>Part 1</sub-title>
    <desc>Line one &amp; two</desc>
    <category>News</category><category>Talk</category>
    <episode-num system="xmltv_ns">0.4.</episode-num>
    <icon src="http://img/p.jpg"/>
    <date>2026</date>
    <rating system="VCHIP"><value>TV-PG</value></rating>
  </programme>
</tv>
XML;

        [$r, $channels, $programmes] = $this->parse($xml);

        $this->assertSame(2, $r['channels']);
        $this->assertSame(['tvg_id' => 'news.us', 'display_name' => 'News One', 'icon' => 'http://logo/n.png'], $channels[0]);
        $this->assertSame(['tvg_id' => 'bare.us', 'display_name' => 'bare.us', 'icon' => ''], $channels[1]);

        $p = $programmes[0];
        $this->assertSame('news.us', $p['tvg_id']);
        $this->assertSame(strtotime('2026-12-26 15:00:00 UTC'), $p['start']);
        $this->assertSame(strtotime('2026-12-26 16:00:00 UTC'), $p['stop']);
        $this->assertSame('-0500', $p['timeshift']);
        $this->assertSame('Evening & News', $p['title']);
        $this->assertSame('Part 1', $p['sub_title']);
        $this->assertSame('Line one & two', $p['desc']);
        $this->assertSame('News', $p['category']);
        $this->assertSame('0.4.', $p['episode_num']);
        $this->assertSame('http://img/p.jpg', $p['icon']);
        $this->assertSame('2026', $p['year']);
        $this->assertSame('TV-PG', $p['rating']);
    }

    public function test_xtream_login_check_stops_reading_an_oversized_answer(): void
    {
        // A real server, because Http::fake() never runs Guzzle's progress callback.
        $router = "{$this->dir}/router.php";
        file_put_contents($router, '<?php header("Content-Type: application/json"); '
            .'echo \'{"user_info":{"auth":1,"pad":"\'; for ($i = 0; $i < 80; $i++) { echo str_repeat("a", 65536); flush(); } echo \'"}}\';');
        $port = random_int(20000, 40000);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(100000);
            }
            config(['guidearr.outbound.allow_private' => true]);

            $r = (new ProviderValidator)->validate('xtream', "http://127.0.0.1:{$port}", 'u', 'p');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('oversized', $r['message']);
    }
}
