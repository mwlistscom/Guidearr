<?php

namespace App\Console\Commands;

use App\Models\FeedQueue;
use App\Models\Playlist;
use App\Models\Provider;
use App\Services\CombinedGuide\Builder as CombinedBuilder;
use App\Services\M3uDownloader;
use App\Services\M3uGuideImporter;
use App\Services\M3uParser;
use App\Services\PlaylistStore;
use App\Services\ProviderStore;
use App\Support\SharedDownload;
use App\Services\ProviderValidator;
use App\Services\SchedulesDirect\Importer as SdImporter;
use App\Services\SchedulesDirect\SdAuthException;
use App\Services\XtreamImporter;
use App\Support\SdAccess;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class FeedWork extends Command
{
    protected $signature = 'feed:work
        {--once : Process a single job then exit}
        {--drain : Process jobs back-to-back until the queue is empty, then exit (no idle wait)}
        {--sleep=15 : Seconds to wait between polls when the queue is empty}';

    protected $description = 'Process queued provider feeds: claim a job, download/parse the source into its store, and log under its msgid';

    private string $host = 'worker';

    public function handle(M3uDownloader $downloader, M3uParser $parser, ProviderValidator $validator): int
    {
        $this->host = gethostname() ?: 'worker';
        $sleep = max(1, (int) $this->option('sleep'));
        $this->info("feed:work started on {$this->host}");

        do {
            // Record liveness BEFORE touching the DB, so a DB outage shows up as
            // "worker alive, DB down" (fresh beat + failing db check) rather than
            // "worker dead" (stale beat). health:check / the heartbeat read this.
            $this->beat();

            try {
                $job = FeedQueue::claimNext($this->host);

                if (! $job) {
                    // --once and --drain both exit once nothing is left to claim; --drain
                    // keeps looping while jobs remain. Only the daemon mode sleeps and re-polls.
                    if ($this->option('once') || $this->option('drain')) {
                        $this->line('No queued jobs.');

                        return self::SUCCESS;
                    }
                    sleep($sleep);

                    continue;
                }

                $this->processJob($job, $downloader, $validator);

                // One-line worker.log summary of a successful job (failures are logged in
                // failJob; full per-provider detail lives in feed_logs / Admin → Feeds).
                $done = $job->fresh();
                if ($done && $done->state === 'done') {
                    Log::channel('worker')->info("#{$done->provider_id} — done in {$done->elapsed}s.");
                }
            } catch (Throwable $e) {
                // Infrastructure failure (e.g. the DB went away): a single failed query
                // must NOT kill the daemon. Log it, back off briefly, and keep looping --
                // the loop self-heals the moment the DB is reachable again. This is the
                // difference between a momentary blip and a silent multi-hour outage.
                $this->error('feed:work loop error: '.$e->getMessage());
                report($e);
                if ($this->option('once')) {
                    return self::FAILURE;
                }
                sleep(min(60, $sleep * 2));

                continue;
            }

            if ($this->option('once')) {
                return self::SUCCESS;
            }
        } while (true);
    }

    /** Write a liveness timestamp the health probe can read; never throws. */
    private function beat(): void
    {
        try {
            $dir = storage_path('app/health');
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($dir.'/worker.beat', (string) time());
        } catch (Throwable $e) {
            // a failing heartbeat must never break the work loop
        }
    }

    private function processJob(FeedQueue $job, M3uDownloader $downloader, ProviderValidator $validator): void
    {
        $maxErr = (int) config('guidearr.feed.max_errors', 4);
        $provider = $job->provider;

        if (! $provider) {
            $job->log('error', 'Provider no longer exists — removing job.');
            $job->delete();

            return;
        }

        // Terminal guard: too many accumulated errors (incl. orphan resets) -> disable + drop.
        if ($job->error >= $maxErr) {
            $job->log('error', "Reached {$job->error} errors — disabling provider and removing job.");
            $provider->forceFill(['enabled' => false, 'last_status' => 'failed'])->save();
            $job->delete();

            return;
        }

        $job->log('info', "Claimed by {$this->host} (provider #{$provider->id}, {$provider->type}).");
        Log::channel('worker')->info("#{$provider->id} {$provider->type} '{$provider->name}' — claimed by {$this->host}.");

        try {
            switch ($provider->type) {
                case 'manual':
                    $job->log('info', 'Manual provider — nothing to download.');
                    $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
                    $job->markDone();
                    $job->log('info', 'Done.');

                    return;

                case 'm3u':
                    $this->ingestM3u($job, $provider, $downloader);

                    return;

                case 'xtream':
                    $this->ingestXtream($job, $provider);

                    return;

                case 'xmltv':
                    $this->ingestXmltv($job, $provider);

                    return;

                case 'schedulesdirect':
                    $this->ingestSchedulesDirect($job, $provider);

                    return;

                case 'combined':
                    $this->ingestCombined($job, $provider);

                    return;

                default: // anything unexpected — validate only
                    $job->log('info', strtoupper($provider->type).' validation only.');
                    $check = $validator->validate($provider->type, $provider->url, $provider->username, $provider->password);
                    if (! $check['ok']) {
                        $this->failJob($job, $provider, $check['message']);

                        return;
                    }
                    $updates = ['last_status' => 'ok', 'last_refresh_at' => now()];
                    if (! empty($check['timeshift'])) {
                        $updates['timeshift'] = $check['timeshift'];
                    }
                    $provider->forceFill($updates)->save();
                    $job->log('info', $check['message']);
                    $job->markDone();
                    $job->log('info', 'Done.');

                    return;
            }
        } catch (Throwable $e) {
            $this->failJob($job, $provider, 'Worker error: '.$e->getMessage());
        } finally {
            // A rebuild requested while this run was in progress (FeedQueue::RERUN_TYPES) runs now.
            FeedQueue::runAgainIfRequested($job->id, $provider);
        }
    }

    private function ingestM3u(FeedQueue $job, Provider $provider, M3uDownloader $downloader): void
    {
        if (! $provider->url) {
            $this->failJob($job, $provider, 'No URL set.');

            return;
        }

        $job->log('info', "Downloading M3U: {$provider->url}");
        $tmp = storage_path('app/feeds/dl_'.$provider->id.'_'.$job->msgid.'.m3u');
        @mkdir(dirname($tmp), 0775, true);

        // The download can be hundreds of MB. Remove it on EVERY exit: a parse that throws
        // used to skip the unlink and leave it in storage/app/feeds for good (a 587 MB one sat
        // there from 2026-08-31 to 2026-12-12). A worker killed outright still can't run this;
        // feed:purge sweeps those (FeedPurge::sweepStaleDownloads).
        try {
            $res = SharedDownload::fetch($downloader, $provider->url, $tmp);
            if (! $res->ok) {
                $this->failJob($job, $provider, 'Download failed: '.$res->error);

                return;
            }
            $job->log('info', SharedDownload::describe($res).' Parsing.');

            $handle = @fopen($tmp, 'r');
            if (! $handle) {
                $this->failJob($job, $provider, 'Could not open downloaded file.');

                return;
            }

            $store = new ProviderStore($provider->id);
            $version = substr($job->msgid, 0, 12);

            $n = 0;
            $store->begin();
            $result = M3uParser::stream($handle, function (array $c) use ($store, $version, &$n) {
                $store->upsertChannel($c, $version);
                if (++$n % 2000 === 0) {
                    $store->commit();
                    usleep(50000);
                    $store->begin();
                }
            });
            $store->commit();
            fclose($handle);
        } finally {
            if (isset($handle) && is_resource($handle)) {
                fclose($handle);
            }
            @unlink($tmp);
        }

        if ($result['count'] === 0) {
            $this->failJob($job, $provider, 'No channels found — source did not look like a valid M3U.');

            return;
        }

        $store->begin();
        $order = $store->nextGroupOrder();
        foreach ($result['groups'] as $g) {
            $store->upsertGroup($g, $order, $version);
            $order += 10;
        }
        $store->upsertGroup('[Dummy]', $order, $version);
        $store->commit();

        $removed = $store->sweep($version);
        $added = $store->addedCount();
        $counts = $store->counts();

        $job->log('info', "Parsed {$result['count']} channels (added {$added}, removed {$removed}); store now holds {$counts['channels']} channels in {$counts['groups']} groups.");

        // Optional XMLTV/EPG guide for this m3u provider — never fails the channel ingest.
        if (trim((string) $provider->epg_url) !== '') {
            try {
                (new M3uGuideImporter)->importGuide($provider, $version, fn (string $m) => $job->log('info', $m));
            } catch (Throwable $e) {
                $job->log('warning', 'Guide import error (channels kept): '.$e->getMessage());
            }
        }

        $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
        $job->markDone();
        $this->syncPlaylists($job, $provider);
        $this->rebuildDependentGuides($job, $provider);
        $job->log('info', 'Done.');
    }

    /** XMLTV provider: the URL *is* an XMLTV guide (no channel list) — load it into the guide tables. */
    private function ingestXmltv(FeedQueue $job, Provider $provider): void
    {
        if (! $provider->url) {
            $this->failJob($job, $provider, 'No URL set.');

            return;
        }
        $version = substr($job->msgid, 0, 12);

        try {
            $g = (new M3uGuideImporter)->importUrl(
                $provider, (string) $provider->url, $version, fn (string $m) => $job->log('info', $m)
            );
        } catch (Throwable $e) {
            $this->failJob($job, $provider, 'Guide import failed: '.$e->getMessage());

            return;
        }

        if (isset($g['skipped'])) {
            $this->failJob($job, $provider, 'Guide not ingested: '.$g['skipped']);

            return;
        }

        $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
        $job->markDone();
        $this->rebuildDependentGuides($job, $provider);
        $job->log('info', "Done. {$g['guide_channels']} guide channels, {$g['programmes']} programmes.");
    }

    /** A Combined guide: matching and building from stored data only; it downloads nothing itself. */
    private function ingestCombined(FeedQueue $job, Provider $provider): void
    {
        try {
            $g = (new CombinedBuilder($provider))->run(fn (string $m) => $job->log('info', $m));
        } catch (Throwable $e) {
            $this->failJob($job, $provider, 'Combined guide build failed: '.$e->getMessage());

            return;
        }
        $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
        $job->markDone();
        $job->log('info', "Done. {$g['guide_channels']} guide channels, {$g['programmes']} programmes.");
    }

    /**
     * Schedules Direct, for the one user allowed to use it. A refused login disables the provider
     * before failing the job, so it is never retried: Schedules Direct locks accounts after repeated
     * failed logins.
     */
    private function ingestSchedulesDirect(FeedQueue $job, Provider $provider): void
    {
        if (! SdAccess::allows($provider->user_id) || (string) $provider->password === '') {
            $provider->forceFill(['enabled' => false, 'last_status' => 'disabled'])->save();
            $this->failJob($job, $provider, 'Schedules Direct is not enabled for this account (Admin → Configuration).');

            return;
        }
        try {
            $g = (new SdImporter($provider))->run(fn (string $m) => $job->log('info', $m));
        } catch (SdAuthException $e) {
            $provider->forceFill(['enabled' => false, 'last_status' => 'failed'])->save();
            $this->failJob($job, $provider, $e->getMessage().' — provider disabled so the login is not retried; fix the password and re-enable it.');

            return;
        } catch (Throwable $e) {
            $this->failJob($job, $provider, 'Schedules Direct import failed: '.$e->getMessage());

            return;
        }

        $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
        $job->markDone();
        $job->log('info', "Done. {$g['guide_channels']} guide channels, {$g['programmes']} programmes.");
    }

    /**
     * Guides built from other providers' data: a Schedules Direct or Combined guide copies unmatched
     * channels' listings from the providers that supply them, and a Combined guide also reads its
     * sources. Rebuild them when one of those has new data. A rebuild sends no request to Schedules
     * Direct unless its daily download is due anyway (Importer::downloadDue()).
     */
    private function rebuildDependentGuides(FeedQueue $job, Provider $source): void
    {
        $guides = collect();
        $guideIds = Playlist::where('user_id', $source->user_id)
            ->whereNotNull('guide_provider_id')
            ->whereHas('providers', fn ($q) => $q->whereKey($source->id))
            ->pluck('guide_provider_id')->unique();
        if ($guideIds->isNotEmpty()) {
            $guides = Provider::whereIn('id', $guideIds)->whereIn('type', ['schedulesdirect', 'combined'])
                ->where('enabled', true)->where('user_id', $source->user_id)->get()
                ->filter(fn (Provider $p) => $p->type === 'combined' || SdAccess::allows($p->user_id));
        }
        $guides = $guides->merge(CombinedBuilder::usingSource($source)->where('enabled', true))
            ->merge(CombinedBuilder::builtFor($source)->where('enabled', true))->unique('id');
        foreach ($guides as $p) {
            FeedQueue::enqueue($p);
            $kind = $p->type === 'combined' ? 'Combined' : 'Schedules Direct';
            $job->log('info', "Rebuilding the {$kind} guide '{$p->name}' (#{$p->id}) with this provider's new listings.");
        }
    }

    private function ingestXtream(FeedQueue $job, Provider $provider): void
    {
        if (! $provider->url) {
            $this->failJob($job, $provider, 'No URL set.');

            return;
        }
        if (! $provider->username || ! $provider->password) {
            $this->failJob($job, $provider, 'Xtream provider needs a username and password.');

            return;
        }

        $version = substr($job->msgid, 0, 12);

        try {
            $r = (new XtreamImporter)->import(
                $provider, $version, fn (string $m) => $job->log('info', $m)
            );
        } catch (Throwable $e) {
            $this->failJob($job, $provider, 'Xtream import failed: '.$e->getMessage());

            return;
        }

        if ($r['channels'] === 0) {
            $this->failJob($job, $provider, 'No channels returned — not a valid Xtream API?');

            return;
        }

        $provider->forceFill(['last_status' => 'ok', 'last_refresh_at' => now()])->save();
        $job->markDone();
        $this->syncPlaylists($job, $provider);
        $this->rebuildDependentGuides($job, $provider);
        $job->log('info', "Done. {$r['channels']} channels, {$r['groups']} groups, {$r['guide_channels']} guide channels, {$r['programmes']} programmes.");
    }

    /**
     * After a successful refresh, keep every attached playlist in sync with the provider store:
     *   - ADD any NEW provider channels — each joins the end of its group's block; a brand-new
     *     group (with its channels) is appended at the end.
     *   - REMOVE pointers whose provider channel no longer exists (the store already applied the
     *     >3-miss mark-sweep), which otherwise linger as "(missing channel)" rows in the editor.
     * Existing order, renames and (soft-)deletes are preserved; nothing is duplicated or resurrected.
     * A per-playlist failure is logged and skipped so one bad store never fails the whole feed.
     */
    private function syncPlaylists(FeedQueue $job, Provider $provider): void
    {
        if (! ProviderStore::exists($provider->id)) {
            return;
        }
        $ps = new ProviderStore($provider->id);
        // Never reconcile against an empty refresh — a provider that returned zero channels this run
        // would otherwise blank every attached playlist. Additive sync of an empty store is a no-op.
        $canReconcile = $ps->channelCount() > 0;

        foreach ($provider->playlists as $pl) {
            if (! PlaylistStore::existsFor($pl->id)) {
                continue; // no store on disk yet — a later serve self-heals it from scratch
            }
            try {
                $store = new PlaylistStore($pl->id);
                $r = $store->insertNewFromProvider($provider->id, $ps);
                $removed = $canReconcile ? $store->reconcileProvider($provider->id, $ps) : 0;
                if ($r['channels_added'] > 0 || $r['groups_added'] > 0 || $removed > 0) {
                    $job->log('info', "Playlist #{$pl->id} '{$pl->name}': added {$r['channels_added']} channel(s), {$r['groups_added']} group(s), removed {$removed} missing channel(s).");
                }
            } catch (Throwable $e) {
                $job->log('warning', "Playlist #{$pl->id} sync error (channels kept): ".$e->getMessage());
            }
        }
    }

    /** A recoverable failure: count it, disable+drop at the threshold, otherwise requeue for another attempt. */
    private function failJob(FeedQueue $job, Provider $provider, string $message): void
    {
        $maxErr = (int) config('guidearr.feed.max_errors', 4);
        $job->forceFill(['error' => $job->error + 1])->save();
        $job->log('error', $message." (error #{$job->error})");
        Log::channel('worker')->warning("#{$provider->id} '{$provider->name}' — failed (error #{$job->error}): {$message}");

        // Disabled while this run was in flight (the toggle leaves a running job alone): don't
        // requeue it — a disable means stop, and nothing else would ever clear the retry.
        if (! Provider::whereKey($provider->id)->value('enabled')) {
            $job->log('info', 'Provider was disabled during this run — not retrying.');
            $job->delete();

            return;
        }

        if ($job->error >= $maxErr) {
            $job->log('error', "Reached {$job->error} errors — disabling provider and removing job.");
            Log::channel('worker')->warning("#{$provider->id} '{$provider->name}' — disabled after {$job->error} errors.");
            $provider->forceFill(['enabled' => false, 'last_status' => 'failed'])->save();
            $job->delete();
        } else {
            // Wait before the next attempt. Requeueing with no delay let the drain loop re-claim
            // the job immediately, so a dead upstream produced max_errors failures in about a
            // second and disabled the provider — the budget is meant to span separate attempts.
            $wait = FeedQueue::backoffSeconds($job->error);
            $provider->forceFill(['last_status' => 'failed'])->save();
            $job->forceFill([
                'state' => 'queued',
                'processor' => null,
                'retry_after' => $wait > 0 ? now()->addSeconds($wait) : null,
            ])->save();
            if ($wait > 0) {
                $job->log('info', "Next attempt in {$wait}s.");
                Log::channel('worker')->info("#{$provider->id} '{$provider->name}' — retry #".($job->error + 1)." in {$wait}s.");
            }
        }
    }
}
