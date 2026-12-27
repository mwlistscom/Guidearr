<?php

namespace Tests\Feature;

use App\Models\FeedLog;
use App\Models\FeedQueue;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A rebuild requested while a guide is mid-build used to be dropped (a run in flight is never
 * reset), so the guide missed a source's new data until the next night. Now guide-building types
 * remember it and run once more when the current run ends; downloading types still never do.
 */
class FeedQueueRerunTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (glob(storage_path('app/feeds/*.sqlite')) ?: [] as $f) {
            @unlink($f);
        }
    }

    private function provider(string $type): Provider
    {
        $u = User::factory()->create(['email_verified_at' => now()]);

        return Provider::create(['user_id' => $u->id, 'name' => $type, 'type' => $type, 'url' => $type === 'combined' ? null : 'http://h/x',
            'enabled' => true, 'refresh_hour' => 2]);
    }

    private function running(Provider $p): FeedQueue
    {
        $job = FeedQueue::enqueue($p);
        $job->forceFill(['state' => 'running', 'dstart' => now(), 'processor' => 'w1'])->save();

        return $job;
    }

    public function test_a_guide_rebuild_requested_mid_run_is_remembered_and_runs_after(): void
    {
        $cg = $this->provider('combined');
        $job = $this->running($cg);
        $msgid = $job->msgid;

        FeedQueue::enqueue($cg);
        FeedQueue::enqueue($cg);   // several requests collapse into one re-run

        $job->refresh();
        $this->assertSame('running', $job->state, 'the run in flight is never reset');
        $this->assertSame($msgid, $job->msgid);
        $this->assertTrue((bool) $job->rerun);

        $job->markDone();
        $this->assertTrue(FeedQueue::runAgainIfRequested($job->id, $cg));
        $job->refresh();
        $this->assertSame('queued', $job->state);
        $this->assertFalse((bool) $job->rerun);
        $this->assertNotSame($msgid, $job->msgid, 'a fresh run with its own log');
        $this->assertFalse(FeedQueue::runAgainIfRequested($job->id, $cg), 'once only');
    }

    public function test_downloading_providers_are_never_re_run(): void
    {
        foreach (['xtream', 'm3u', 'xmltv'] as $type) {
            $p = $this->provider($type);
            $job = $this->running($p);
            FeedQueue::enqueue($p);
            $this->assertFalse((bool) $job->fresh()->rerun, "{$type}: a second click must not mean a second download");
            $job->markDone();
            $this->assertFalse(FeedQueue::runAgainIfRequested($job->id, $p));
            $this->assertSame('done', $job->fresh()->state);
        }
    }

    public function test_a_failed_or_disabled_run_is_not_re_run(): void
    {
        $cg = $this->provider('combined');
        $job = $this->running($cg);
        FeedQueue::enqueue($cg);
        $job->forceFill(['state' => 'queued', 'error' => 1, 'retry_after' => now()->addMinute()])->save();   // failJob's retry
        $this->assertFalse(FeedQueue::runAgainIfRequested($job->id, $cg));
        $this->assertNotNull($job->fresh()->retry_after, 'its backoff is left alone');
        $this->assertFalse((bool) $job->fresh()->rerun, 'the request is used up, not left to fire after a later run');

        $job = $this->running($cg);
        FeedQueue::enqueue($cg);
        $job->markDone();
        $cg->forceFill(['enabled' => false])->save();
        $this->assertFalse(FeedQueue::runAgainIfRequested($job->id, $cg));
        $this->assertSame('done', $job->fresh()->state);
    }

    /** The real path: a source asks for a rebuild while the worker is building the guide. */
    public function test_the_worker_runs_the_guide_again_when_asked_mid_build(): void
    {
        $cg = $this->provider('combined');
        $asked = false;
        FeedLog::created(function (FeedLog $l) use ($cg, &$asked) {
            if (! $asked && $l->provider_id === $cg->id && str_contains($l->message, 'using this guide')) {
                $asked = true;
                FeedQueue::enqueue($cg);   // e.g. Schedules Direct finishing on another worker
            }
        });
        FeedQueue::enqueue($cg);

        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();

        $runs = FeedLog::where('provider_id', $cg->id)->where('message', 'like', 'Done.%')->count();
        $this->assertSame(2, $runs, 'built, then built again with the new data');
        $this->assertTrue(FeedLog::where('provider_id', $cg->id)->where('message', 'like', 'Running again:%')->exists());
        $this->assertSame('done', FeedQueue::where('provider_id', $cg->id)->value('state'));
    }
}
