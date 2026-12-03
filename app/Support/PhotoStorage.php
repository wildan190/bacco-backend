<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Single source of truth for where store & visit photos are stored and how
 * their public URLs are built.
 *
 * Photos are always written to a local, web-accessible staging disk first
 * (the "public" disk, served through the /storage symlink). A background queue
 * job then copies them, gradually, to the configured cloud disk (s3). This way
 * an upload never fails just because object storage is temporarily unavailable,
 * and the local copy is removed only after the cloud copy succeeds.
 *
 * The staging disk must never be the private "local" disk (storage/app/private),
 * because that disk is not web accessible.
 */
class PhotoStorage
{
    /** Local disk used to stage photos before they reach the cloud. */
    public const STAGING_DISK = 'public';

    /** Folders (relative to a disk root) that may contain staged photos. */
    public const STAGING_FOLDERS = ['visits', 'stores', 'images'];

    /** Hard cap on staged files kept locally, so the disk never fills up. */
    public const STAGING_MAX_FILES = 1000;

    /** Drop staged files older than this many days (cloud unreachable too long). */
    public const STAGING_MAX_AGE_DAYS = 14;

    /** Maximum staged files deleted per housekeeping run (keeps pruning gradual). */
    public const PRUNE_PER_RUN = 20;

    /**
     * The primary/cloud disk where photos should ultimately live. Never "local".
     */
    public static function disk(): string
    {
        $default = config('filesystems.default');

        if ($default === 's3') {
            return 's3';
        }

        // Any explicitly configured cloud disk other than the local/public ones.
        if ($default && ! in_array($default, ['local', 'public'], true)) {
            return $default;
        }

        return 'public';
    }

    /** The local, web-accessible disk photos are staged on. */
    public static function stagingDisk(): string
    {
        return self::STAGING_DISK;
    }

    /** Whether a separate push from staging to the cloud disk is required. */
    public static function needsCloudPush(): bool
    {
        return self::disk() !== self::stagingDisk();
    }

    /**
     * Write photo contents to the local staging disk.
     *
     * Writes never touch the cloud, so they succeed even when object storage is
     * down. A local write failure (e.g. a full disk) is fatal and raises, since
     * the photo would otherwise be lost entirely.
     *
     * @return string The stored path, for convenient chaining.
     */
    public static function put(string $path, string $contents): string
    {
        $stored = Storage::disk(self::STAGING_DISK)->put($path, $contents, 'public');

        if ($stored === false) {
            Log::error("PhotoStorage: unable to write [{$path}] to staging disk [".self::STAGING_DISK.']. Check local storage permissions/space.');

            throw new \RuntimeException('Gagal menyimpan foto ke penyimpanan lokal.');
        }

        return $path;
    }

    /**
     * Copy a staged photo to the cloud disk, then delete the local copy.
     * Returns true on success (or when there is nothing to push).
     */
    public static function pushToCloud(string $path): bool
    {
        $cloud = self::disk();
        $staging = self::STAGING_DISK;

        if ($cloud === $staging) {
            return true; // Single-disk deployment: nothing to push.
        }

        $stagingDisk = Storage::disk($staging);

        // No local copy: it was already pushed (or never existed). Treat as done
        // so we do not retry a file forever.
        if (! $stagingDisk->exists($path)) {
            return true;
        }

        try {
            $stream = $stagingDisk->readStream($path);
            if ($stream === null) {
                return false;
            }

            $ok = Storage::disk($cloud)->writeStream($path, $stream, ['visibility' => 'public']);

            if (is_resource($stream)) {
                fclose($stream);
            }

            if ($ok === false) {
                Log::warning("PhotoStorage: failed to push [{$path}] to disk [{$cloud}].");

                return false;
            }

            $stagingDisk->delete($path);

            return true;
        } catch (\Throwable $e) {
            Log::warning("PhotoStorage: error pushing [{$path}] to [{$cloud}]: ".$e->getMessage());

            return false;
        }
    }

    /**
     * Attempt to push up to $limit staged photos to the cloud, one by one.
     * Returns the number actually pushed. Attempts (not just successes) are
     * capped, so a cloud outage never triggers a burst of requests.
     */
    public static function pushStagedBatch(int $limit = 5): int
    {
        if (! self::needsCloudPush()) {
            return 0;
        }

        $pushed = 0;
        $attempted = 0;

        foreach (self::stagedFiles() as $path) {
            if ($attempted >= $limit) {
                break;
            }

            $attempted++;

            if (self::pushToCloud($path)) {
                $pushed++;
            }
        }

        return $pushed;
    }

    /**
     * Keep the staging disk bounded: drop files older than the retention age,
     * then trim the oldest remaining files beyond the hard count cap.
     * Returns the number of files deleted.
     */
    public static function pruneStaging(): int
    {
        if (! self::needsCloudPush()) {
            return 0;
        }

        $disk = Storage::disk(self::STAGING_DISK);
        $now = time();
        $maxAge = self::STAGING_MAX_AGE_DAYS * 86400;
        $deleted = 0;
        $kept = [];

        foreach (self::stagedFiles() as $path) {
            $mtime = (int) $disk->lastModified($path);
            $expired = $mtime > 0 && ($now - $mtime) > $maxAge;

            if ($expired) {
                if ($deleted < self::PRUNE_PER_RUN && $disk->delete($path)) {
                    $deleted++;
                    Log::warning("PhotoStorage: pruned expired staged photo [{$path}].");
                }

                continue;
            }

            $kept[] = $path;
        }

        // Trim the oldest remaining files beyond the cap (files are mtime-sorted).
        $excess = count($kept) - self::STAGING_MAX_FILES;
        for ($i = 0; $i < $excess && $deleted < self::PRUNE_PER_RUN; $i++) {
            if ($disk->delete($kept[$i])) {
                $deleted++;
                Log::warning("PhotoStorage: pruned staged photo over cap [{$kept[$i]}].");
            }
        }

        return $deleted;
    }

    /**
     * Build the public URL for a stored photo path.
     */
    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        // Already a fully qualified URL (e.g. legacy/migrated data)
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        $disk = self::disk();

        // While a photo is still on the local staging disk (not yet pushed, or
        // the cloud is down), serve it directly through the /storage symlink.
        if ($disk !== self::STAGING_DISK && Storage::disk(self::STAGING_DISK)->exists($path)) {
            return self::stagingUrl($path);
        }

        if ($disk === 's3') {
            /** @var \Illuminate\Filesystem\FilesystemAdapter $s3 */
            $s3 = Storage::disk('s3');

            return $s3->url($path);
        }

        return self::stagingUrl($path);
    }

    /**
     * Public URL for a file served from the local staging disk.
     */
    protected static function stagingUrl(string $path): string
    {
        if (request()) {
            return request()->schemeAndHttpHost().'/storage/'.ltrim($path, '/');
        }

        /** @var \Illuminate\Filesystem\FilesystemAdapter $staging */
        $staging = Storage::disk(self::STAGING_DISK);

        return $staging->url($path);
    }

    /**
     * All staged files across the known folders, oldest (least recently
     * modified) first, so pushes and pruning are fair.
     *
     * @return list<string>
     */
    protected static function stagedFiles(): array
    {
        $disk = Storage::disk(self::STAGING_DISK);
        $files = [];

        foreach (self::STAGING_FOLDERS as $folder) {
            foreach ($disk->files($folder) as $file) {
                $files[] = $file;
            }
        }

        usort($files, fn ($a, $b) => $disk->lastModified($a) <=> $disk->lastModified($b));

        return $files;
    }
}
