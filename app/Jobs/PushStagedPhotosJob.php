<?php

namespace App\Jobs;

use App\Support\PhotoStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Gradually forwards photos staged on the local disk to object storage.
 *
 * Photos are written locally first so uploads survive an object-storage outage.
 * This job runs once a minute (see routes/console.php) and moves only a small
 * batch per run — never everything at once — then deletes the local copy after
 * the cloud copy succeeds. It is a no-op when the app is not configured with a
 * separate cloud disk.
 */
class PushStagedPhotosJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Files moved to object storage per run (≈5 per minute). */
    public const BATCH_SIZE = 5;

    public int $tries = 1;

    public int $timeout = 120;

    public function handle(): void
    {
        if (! PhotoStorage::needsCloudPush()) {
            return;
        }

        // Throttle to roughly one batch per minute even when the queue has a
        // backlog, so we never push everything at once.
        $lastRun = (int) Cache::get('push_staged_photos_last_run', 0);
        if (now()->timestamp - $lastRun < 50) {
            return;
        }
        Cache::put('push_staged_photos_last_run', now()->timestamp, 300);

        $pushed = PhotoStorage::pushStagedBatch(self::BATCH_SIZE);
        $pruned = PhotoStorage::pruneStaging();

        if ($pushed > 0 || $pruned > 0) {
            Log::info("PushStagedPhotosJob: pushed={$pushed}, pruned={$pruned}.");
        }
    }
}
