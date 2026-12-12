<?php

namespace Tests\Feature;

use App\Console\Commands\FeedWork;
use App\Models\FeedQueue;
use App\Models\Provider;
use App\Models\User;
use App\Services\M3uDownloader;
use App\Services\ProviderStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * M3U refreshes download the whole list to storage/app/feeds/dl_<provider>_<msgid>.m3u before
 * parsing it. The file was only removed on the paths that returned normally, so anything that
 * threw left it there for good — a 587 MB one sat on weba from 2026-08-31 to 2026-12-12, for a
 * provider that had long since been deleted. FeedWork now removes it in a `finally`, and
 * feed:purge sweeps the ones a killed worker leaves behind.
 */
class FeedDownloadCleanupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        @mkdir(storage_path('app/feeds'), 0775, true);
        foreach (glob(storage_path('app/feeds/*')) ?: [] as $f) {
            @unlink($f);
        }
    }

    private function m3uProvider(): Provider
    {
        $u = User::factory()->create(['email_verified_at' => now()]);

        return Provider::create([
            'user_id' => $u->id, 'name' => 'List', 'type' => 'm3u',
            'url' => 'http://list.example/get.m3u', 'enabled' => true, 'refresh_hour' => 2,
        ]);
    }

    /** A downloader that writes $body to the destination, then either succeeds or throws. */
    private function downloader(string $body, bool $throw): M3uDownloader
    {
        return new class($body, $throw) extends M3uDownloader
        {
            public function __construct(private string $body, private bool $throw) {}

            public function download(string $url, string $dest): object
            {
                file_put_contents($dest, $this->body);
                if ($this->throw) {
                    throw new RuntimeException('connection reset mid-download');
                }

                return (object) ['ok' => true, 'bytes' => strlen($this->body), 'error' => null];
            }
        };
    }

    private function ingest(Provider $p, M3uDownloader $d): void
    {
        $m = new ReflectionMethod(FeedWork::class, 'ingestM3u');
        $m->setAccessible(true);
        $m->invoke(new FeedWork, FeedQueue::enqueue($p), $p, $d);
    }

    private function downloads(): array
    {
        return glob(storage_path('app/feeds/dl_*.m3u')) ?: [];
    }

    public function test_a_download_that_throws_leaves_no_temp_file(): void
    {
        $p = $this->m3uProvider();

        try {
            $this->ingest($p, $this->downloader(str_repeat('x', 4096), throw: true));
            $this->fail('the downloader exception should propagate to the worker');
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->downloads());
    }

    public function test_a_successful_import_leaves_no_temp_file(): void
    {
        $p = $this->m3uProvider();
        $body = "#EXTM3U\n#EXTINF:-1 group-title=\"News\",One\nhttp://s.example/1.ts\n";

        $this->ingest($p, $this->downloader($body, throw: false));

        $this->assertSame([], $this->downloads());
        $this->assertSame(1, (new ProviderStore($p->id))->counts()['channels']);
    }

    public function test_feed_purge_sweeps_only_stale_downloads(): void
    {
        $dir = storage_path('app/feeds');
        $stale = "{$dir}/dl_53_old.m3u";
        $fresh = "{$dir}/dl_54_running.m3u";
        $store = "{$dir}/provider_53.sqlite";
        foreach ([$stale, $fresh, $store] as $f) {
            file_put_contents($f, 'x');
        }
        touch($stale, now()->subHours(25)->getTimestamp());
        touch($store, now()->subDays(30)->getTimestamp());
        touch($fresh, now()->subHour()->getTimestamp());

        $this->artisan('feed:purge')->assertSuccessful();

        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($fresh, 'a download written to within the window may still be in progress');
        $this->assertFileExists($store, 'provider stores are never part of the sweep');
    }

    public function test_the_sweep_can_be_switched_off(): void
    {
        $stale = storage_path('app/feeds/dl_53_old.m3u');
        file_put_contents($stale, 'x');
        touch($stale, now()->subDays(3)->getTimestamp());

        $this->artisan('feed:purge', ['--stale-downloads' => 0])->assertSuccessful();

        $this->assertFileExists($stale);
    }
}
