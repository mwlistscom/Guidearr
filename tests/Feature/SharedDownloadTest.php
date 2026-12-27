<?php

namespace Tests\Feature;

use App\Models\FeedLog;
use App\Models\FeedQueue;
use App\Models\Provider;
use App\Models\User;
use App\Services\M3uDownloader;
use App\Services\ProviderStore;
use App\Support\SharedDownload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A public URL (no credentials in it) is downloaded at most once per shared_hours, and every
 * provider using it in that window gets a copy. Per-account URLs are downloaded as before.
 */
class SharedDownloadTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> URLs the fake downloader was asked for. */
    private array $calls = [];

    private bool $fail = false;

    private string $body = "#EXTM3U\n#EXTINF:-1 tvg-id=\"CNN.us\" group-title=\"NEWS\",US: CNN\nhttp://m/1.ts\n";

    protected function setUp(): void
    {
        parent::setUp();
        config(['guidearr.feed.shared_hours' => 12]);
        $this->freezeSecond();
        foreach (array_merge(glob(storage_path('app/feeds/*.sqlite')) ?: [], glob(SharedDownload::dir().'/*') ?: []) as $f) {
            @unlink($f);
        }
        $test = $this;
        $this->app->instance(M3uDownloader::class, new class($test) extends M3uDownloader
        {
            public function __construct(private SharedDownloadTest $t) {}

            public function download(string $url, string $dest): object
            {
                return $this->t->fakeDownload($url, $dest);
            }
        });
    }

    public function fakeDownload(string $url, string $dest): object
    {
        $this->calls[] = $url;
        if ($this->fail) {
            file_put_contents($dest, '#EXTM3U');   // like the real one: a partial file is left behind

            return (object) ['ok' => false, 'bytes' => 0, 'error' => 'HTTP 503', 'file' => $dest];
        }
        file_put_contents($dest, $this->body);

        return (object) ['ok' => true, 'bytes' => strlen($this->body), 'error' => null, 'file' => $dest];
    }

    private function m3u(string $url, string $type = 'm3u'): Provider
    {
        $u = User::factory()->create(['email_verified_at' => now()]);

        return Provider::create(['user_id' => $u->id, 'name' => 'List', 'type' => $type, 'url' => $url, 'enabled' => true, 'refresh_hour' => 2]);
    }

    private function refresh(Provider ...$ps): void
    {
        foreach ($ps as $p) {
            FeedQueue::enqueue($p);
        }
        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();
    }

    public function test_public_urls_are_told_apart_from_per_account_ones(): void
    {
        foreach (['https://iptv-org.github.io/iptv/index.m3u', 'https://i.mjh.nz/Roku/all.xml.gz', 'http://h/list.m3u?country=us&page=2'] as $u) {
            $this->assertTrue(SharedDownload::isPublic($u), $u);
        }
        foreach ([
            'http://h:8080/get.php?username=a&password=b&type=m3u_plus', 'http://h/get.php', 'http://h/xmltv.php',
            'http://u:p@h/list.m3u', 'http://h/list.m3u?token=abc', 'http://h/l.m3u?API_KEY=1', 'http://h/l.m3u?a=1&sig=x',
            'ftp://h/list.m3u', 'not a url', 'http://h/l.m3u?auth[0]=x',
        ] as $u) {
            $this->assertFalse(SharedDownload::isPublic($u), $u);
        }
    }

    public function test_several_users_of_one_public_url_share_one_download(): void
    {
        $url = 'https://iptv-org.github.io/iptv/index.m3u';
        $a = $this->m3u($url);
        $b = $this->m3u($url);
        $this->refresh($a, $b);
        $this->refresh($a);   // a manual refresh within the window

        $this->assertSame([$url], $this->calls, 'downloaded once');
        foreach ([$a, $b] as $p) {
            $this->assertSame(1, (new ProviderStore($p->id))->counts()['channels'], 'each provider still has its own store');
        }
        $shared = fn () => FeedLog::whereIn('provider_id', [$a->id, $b->id])->where('message', 'like', '%from the shared download of this public URL%')->count();
        $this->assertSame(2, $shared(), 'the second provider and the manual refresh used the shared copy');

        $this->travel(11)->hours();
        $this->freezeSecond();
        $this->refresh($b);
        $this->assertCount(1, $this->calls, 'still within 12 hours');

        $this->travel(2)->hours();
        $this->freezeSecond();
        $this->refresh($b);
        $this->assertCount(2, $this->calls, 'older than 12 hours: downloaded again');
    }

    public function test_per_account_urls_are_downloaded_every_time(): void
    {
        $url = 'http://h/list.m3u?token=secret';
        $a = $this->m3u($url);
        $b = $this->m3u($url);
        $this->refresh($a, $b);
        $this->assertCount(2, $this->calls);
        $this->assertSame([], glob(SharedDownload::dir().'/*.dl') ?: [], 'nothing per-account is kept');
    }

    public function test_a_failed_download_is_never_shared(): void
    {
        $url = 'https://i.mjh.nz/SamsungTVPlus/us.m3u8';
        $a = $this->m3u($url);
        $this->fail = true;
        $this->refresh($a);
        $this->fail = false;
        $b = $this->m3u($url);
        $this->refresh($b);
        $this->assertCount(2, $this->calls, 'the next refresh tries again');
        $this->assertSame([], glob(SharedDownload::dir().'/*.part') ?: [], 'the partial file is removed');
        $this->assertSame(1, (new ProviderStore($b->id))->counts()['channels']);
    }

    public function test_guide_xml_providers_share_too_and_the_setting_turns_it_off(): void
    {
        $this->body = '<?xml version="1.0"?><tv><channel id="CNN.us"><display-name>CNN</display-name></channel>'
            .'<programme start="'.now()->format('YmdHis').' +0000" stop="'.now()->addHour()->format('YmdHis').' +0000" channel="CNN.us"><title>News</title></programme></tv>';
        $url = 'https://i.mjh.nz/Roku/all.xml';
        $a = $this->m3u($url, 'xmltv');
        $b = $this->m3u($url, 'xmltv');
        $this->refresh($a, $b);
        $this->assertCount(1, $this->calls);
        $this->assertSame(1, (new ProviderStore($b->id))->guideCounts()['programmes']);

        $this->travel(1)->minutes();
        $this->freezeSecond();
        config(['guidearr.feed.shared_hours' => 0]);
        $this->refresh($a);
        $this->assertCount(2, $this->calls, '0 = every refresh downloads');
        $this->assertFileDoesNotExist(SharedDownload::dir().'/'.hash('sha256', $url).'.part');
        $c = $this->m3u('https://xmltvfr.fr/xmltv/xmltv.xml', 'xmltv');
        $this->refresh($c);
        $this->assertFileDoesNotExist(SharedDownload::dir().'/'.hash('sha256', 'https://xmltvfr.fr/xmltv/xmltv.xml').'.dl', 'off: nothing is kept');
    }

    public function test_a_cache_file_for_another_url_is_never_used(): void
    {
        $url = 'https://iptv-org.github.io/iptv/index.m3u';
        $dir = SharedDownload::dir();
        @mkdir($dir, 0775, true);
        $key = hash('sha256', $url);
        file_put_contents("{$dir}/{$key}.dl", 'someone else');
        file_put_contents("{$dir}/{$key}.json", json_encode(['url' => 'https://other.example/x.m3u', 'fetched_at' => now()->getTimestamp()]));
        $p = $this->m3u($url);
        $this->refresh($p);
        $this->assertSame([$url], $this->calls);
        $this->assertSame(1, (new ProviderStore($p->id))->counts()['channels']);
    }

    public function test_old_shared_downloads_are_swept(): void
    {
        $this->refresh($this->m3u('https://iptv-org.github.io/iptv/index.m3u'));
        $this->assertCount(1, glob(SharedDownload::dir().'/*.dl'));
        $this->travel(13)->hours();
        $this->artisan('feed:purge')->assertSuccessful();
        $this->assertCount(1, glob(SharedDownload::dir().'/*.dl'), 'kept for a while past reuse');

        foreach (glob(SharedDownload::dir().'/*') as $f) {
            touch($f, now()->subHours(25)->getTimestamp());
        }
        $this->artisan('feed:purge')->assertSuccessful();
        $this->assertSame([], glob(SharedDownload::dir().'/*') ?: []);
    }
}
