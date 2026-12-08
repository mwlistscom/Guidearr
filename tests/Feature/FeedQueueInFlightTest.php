<?php

namespace Tests\Feature;

use App\Models\FeedLog;
use App\Models\FeedQueue;
use App\Models\Provider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A refresh, re-enable or admin "run" must never start a second import of a provider that is
 * already being imported.
 *
 * enqueue() used to reset the provider's single queue row to 'queued' whatever its state, so a
 * second worker claimed it while the first was still running. Two imports then wrote one store
 * at once and the second dropped the first's `guide_new` mid-reload. Seen in production on
 * 2026-12-03: provider #3 was re-enabled, then refreshed 12 s later ("no such table: guide_new").
 */
class FeedQueueInFlightTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['email_verified_at' => now()]);
    }

    private function provider(?User $u = null, bool $enabled = true): Provider
    {
        $u ??= $this->user();

        return Provider::create([
            'user_id' => $u->id, 'name' => 'P', 'type' => 'm3u',
            'url' => 'http://h/x.m3u', 'enabled' => $enabled, 'refresh_hour' => 2,
        ]);
    }

    /** Queue the provider and have a worker claim it, as a live import looks. */
    private function running(Provider $p): FeedQueue
    {
        FeedQueue::enqueue($p);
        $job = FeedQueue::claimNext('worker-a');
        $this->assertNotNull($job);

        return $job;
    }

    // ---- enqueue() itself ----

    public function test_enqueue_leaves_a_running_job_alone(): void
    {
        $p = $this->provider();
        $job = $this->running($p);

        $again = FeedQueue::enqueue($p);

        $fresh = $job->fresh();
        $this->assertSame('running', $fresh->state, 'a running job must not be reset to queued');
        $this->assertSame('worker-a', $fresh->processor);
        $this->assertSame($job->msgid, $fresh->msgid, 'the run keeps its msgid');
        $this->assertSame($job->msgid, $again->msgid, 'the caller tails the run already in progress');
        $this->assertNull(FeedQueue::claimNext('worker-b'), 'a second worker must find nothing to claim');
    }

    public function test_the_refused_request_is_logged_on_the_running_job(): void
    {
        $p = $this->provider();
        $job = $this->running($p);

        FeedQueue::enqueue($p);

        $this->assertTrue(
            FeedLog::where('msgid', $job->msgid)->where('message', 'like', '%not starting a second one%')->exists()
        );
    }

    public function test_a_running_job_past_the_orphan_window_can_be_requeued(): void
    {
        config(['guidearr.feed.orphan_minutes' => 60]);
        $p = $this->provider();
        $job = $this->running($p);
        $job->forceFill(['dstart' => now()->subMinutes(90)])->save();

        $again = FeedQueue::enqueue($p);

        $this->assertSame('queued', $again->fresh()->state, "a dead worker's row must not block the provider forever");
        $this->assertNotSame($job->msgid, $again->msgid);
    }

    public function test_finished_and_failed_jobs_are_still_requeued(): void
    {
        $p = $this->provider();
        foreach (['done', 'error', 'queued'] as $state) {
            $job = FeedQueue::enqueue($p);
            $job->forceFill(['state' => $state, 'retry_after' => now()->addHour()])->save();

            $again = FeedQueue::enqueue($p);

            $this->assertSame('queued', $again->fresh()->state, "{$state} → queued");
            $this->assertNull($again->fresh()->retry_after, "{$state}: an explicit enqueue clears the backoff");
        }
    }

    public function test_a_credential_migration_in_progress_is_not_stomped(): void
    {
        $p = $this->provider();
        $mig = FeedQueue::openCredentialMigration($p);

        $again = FeedQueue::enqueue($p);

        $this->assertSame('running', $mig->fresh()->state);
        $this->assertSame($mig->msgid, $again->msgid);
        $this->assertNull(FeedQueue::claimNext('worker-b'), 'no import may start under a running migration');
    }

    public function test_a_stale_credential_migration_does_not_block_forever(): void
    {
        config(['guidearr.feed.orphan_minutes' => 60]);
        $p = $this->provider();
        $mig = FeedQueue::openCredentialMigration($p);
        FeedQueue::whereKey($mig->id)->update(['updated_at' => now()->subMinutes(90)]);

        $this->assertSame('queued', FeedQueue::enqueue($p)->fresh()->state);
    }

    // ---- the HTTP paths that call it ----

    public function test_refresh_during_a_run_joins_it(): void
    {
        $u = $this->user();
        $p = $this->provider($u);
        $job = $this->running($p);

        $this->actingAs($u)->postJson(route('providers.refresh', $p))
            ->assertOk()
            ->assertJson(['msgid' => $job->msgid, 'message' => 'Already refreshing — showing the current run.']);

        $this->assertSame('running', $job->fresh()->state);
        $this->assertNull(FeedQueue::claimNext('worker-b'));
    }

    /** The 2026-12-03 sequence: re-enable (queues + gets claimed), then Refresh while it runs. */
    public function test_re_enable_then_refresh_starts_one_import(): void
    {
        $u = $this->user();
        $p = $this->provider($u, enabled: false);

        $this->actingAs($u)->postJson(route('providers.toggle', $p))->assertOk()->assertJson(['enabled' => true]);
        $this->assertNotNull(FeedQueue::claimNext('worker-a'));

        $this->actingAs($u)->postJson(route('providers.refresh', $p))->assertOk();

        $this->assertNull(FeedQueue::claimNext('worker-b'), 'the refresh must not hand the provider to a second worker');
    }

    public function test_disable_then_enable_during_a_run_starts_no_second_import(): void
    {
        $u = $this->user();
        $p = $this->provider($u);
        $job = $this->running($p);

        $this->actingAs($u)->postJson(route('providers.toggle', $p))->assertJson(['enabled' => false]);
        $this->assertNotNull($job->fresh(), 'the running job is left to finish, not deleted');

        $this->actingAs($u)->postJson(route('providers.toggle', $p))->assertJson(['enabled' => true]);

        $this->assertSame('running', $job->fresh()->state);
        $this->assertNull(FeedQueue::claimNext('worker-b'));
    }

    public function test_disable_still_cancels_a_pending_job(): void
    {
        $u = $this->user();
        $p = $this->provider($u);
        FeedQueue::enqueue($p);

        $this->actingAs($u)->postJson(route('providers.toggle', $p))->assertJson(['enabled' => false]);

        $this->assertNull(FeedQueue::where('provider_id', $p->id)->first());
    }

    // ---- the worker ----

    /** Disabled mid-run, then the run fails: the job is dropped, not put back on the retry ladder. */
    public function test_a_failed_run_of_a_provider_disabled_meanwhile_is_not_retried(): void
    {
        // With a backoff the old code parked the job for a retry; with none it burnt the budget
        // and deleted it anyway, which is why the ladder is configured here.
        config(['guidearr.feed.retry_backoff' => [60, 300, 900], 'guidearr.feed.max_errors' => 4]);
        $p = $this->provider();
        FeedQueue::enqueue($p);
        // Stands in for "disabled while running": the job outlives the disable, as the toggle now allows.
        $p->forceFill(['enabled' => false])->save();

        $this->artisan('feed:work', ['--drain' => true])->assertSuccessful();

        $this->assertNull(FeedQueue::where('provider_id', $p->id)->first(), 'no retry for a disabled provider');
        $this->assertSame('m3u', $p->fresh()->type);
        $this->assertFalse($p->fresh()->enabled);
    }
}
