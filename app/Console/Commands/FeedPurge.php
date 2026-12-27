<?php

namespace App\Console\Commands;

use App\Models\FeedLog;
use App\Models\PurgeJob;
use App\Support\SharedDownload;
use Illuminate\Console\Command;

class FeedPurge extends Command
{
    protected $signature = 'feed:purge
        {--id= : Process only this purge_queue row id}
        {--prune-done=7 : Delete completed purge rows older than this many days (0 to keep all)}
        {--stale-downloads=24 : Delete M3U download temp files untouched for this many hours (0 to keep)}';

    protected $description = 'Delete leftover data (per-provider SQLite store files) for removed accounts queued in purge_queue';

    public function handle(): int
    {
        $query = PurgeJob::where('state', 'queued');
        if ($id = $this->option('id')) {
            $query->where('id', (int) $id);
        }

        $jobs = $query->orderBy('id')->get();

        foreach ($jobs as $job) {
            try {
                $job->update(['state' => 'running', 'attempts' => $job->attempts + 1]);

                $removed = 0;
                foreach (($job->payload ?? []) as $entry) {
                    $path = $entry['path'] ?? null;
                    if (! $path) {
                        continue;
                    }
                    foreach (['', '-wal', '-shm'] as $suffix) {
                        if (is_file($path . $suffix)) {
                            @unlink($path . $suffix);
                            $removed++;
                        }
                    }
                }

                // Belt-and-suspenders: drop any feed_logs still tied to this user id.
                FeedLog::where('user_id', $job->user_id)->delete();

                $job->update(['state' => 'done', 'error' => null]);
                $this->info("Purged user #{$job->user_id} ({$job->email}): removed {$removed} store file(s).");
            } catch (\Throwable $e) {
                $job->update(['state' => 'error', 'error' => $e->getMessage()]);
                $this->error("Purge #{$job->id} failed: {$e->getMessage()}");
            }
        }

        if ($jobs->isEmpty()) {
            $this->info('feed:purge: nothing queued.');
        }

        // Housekeeping: drop old completed rows so the table stays small.
        $keepDays = (int) $this->option('prune-done');
        if ($keepDays > 0) {
            $pruned = PurgeJob::where('state', 'done')
                ->where('updated_at', '<', now()->subDays($keepDays))
                ->delete();
            if ($pruned) {
                $this->line("feed:purge: pruned {$pruned} completed row(s).");
            }
        }

        $hours = (int) $this->option('stale-downloads');
        if ($hours > 0) {
            $swept = $this->sweepStaleDownloads($hours);
            if ($swept) {
                $this->line("feed:purge: removed {$swept} stale M3U download(s).");
            }
        }

        // Shared downloads of public URLs past any possible reuse (SharedDownload).
        $sharedSwept = SharedDownload::sweep(max(24, 2 * SharedDownload::hours()));
        if ($sharedSwept) {
            $this->line("feed:purge: removed {$sharedSwept} old shared download file(s).");
        }

        return self::SUCCESS;
    }

    /**
     * Remove `dl_*.m3u` temp files a worker left behind.
     *
     * FeedWork deletes its download in a `finally`, but a worker killed mid-import (container
     * recreate, OOM) never reaches it, and nothing else ever looked at these. Keyed on mtime,
     * which a running download keeps bumping, so only a file nobody has written to for
     * `$hours` goes — never one being downloaded or parsed right now. Only this exact
     * pattern: the provider stores beside it are never touched.
     */
    private function sweepStaleDownloads(int $hours): int
    {
        $cutoff = now()->subHours($hours)->getTimestamp();
        $removed = 0;

        foreach (glob(storage_path('app/feeds/dl_*.m3u')) ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
