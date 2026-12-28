<?php

namespace Xgenious\XgApiClient\Services\V2;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class UpdateStatusManager
{
    protected static int $lockDepth = 0;

    protected string $statusDir;
    protected string $statusFile;

    public function __construct()
    {
        $this->statusDir = storage_path('app/xg-update');
        $this->statusFile = $this->statusDir . '/.update-status.json';
    }

    /**
     * Initialize a new update session
     */
    public function initiate(string $targetVersion, array $updateInfo): array
    {
        return $this->withStatusLock(function () use ($targetVersion, $updateInfo) {
            return $this->initiateUnlocked($targetVersion, $updateInfo);
        });
    }

    protected function initiateUnlocked(string $targetVersion, array $updateInfo): array
    {
        $this->ensureDirectoryExists();

        $status = [
            'update_id' => 'upd_' . date('Ymd_His') . '_' . Str::random(6),
            'started_at' => now()->toIso8601String(),
            'last_activity' => now()->toIso8601String(),

            'version' => [
                'current' => $updateInfo['current_version'] ?? 'unknown',
                'target' => $targetVersion,
            ],

            'mode' => 'chunked',
            'phase' => 'initialized',

            'download' => [
                'method' => 'chunked',
                'total_size' => $updateInfo['chunked_download']['total_size'] ?? 0,
                'downloaded_size' => 0,
                'total_chunks' => $updateInfo['chunked_download']['total_chunks'] ?? 0,
                'chunk_size' => $updateInfo['chunked_download']['chunk_size'] ?? 10485760,
                'completed_chunks' => [],
                'current_chunk' => null,
                'chunk_hashes' => [],
                'zip_hash' => $updateInfo['chunked_download']['zip_hash'] ?? '',
                'percent' => 0,
            ],

            'extraction' => [
                'status' => 'pending',
                'total_files' => $updateInfo['chunked_download']['total_files'] ?? 0,
                'extracted_files' => 0,
                'current_batch' => 0,
                'total_batches' => 0,
                'percent' => 0,
            ],

            'replacement' => [
                'status' => 'pending',
                'total_files' => 0,
                'replaced_files' => 0,
                'skipped_files' => 0,
                'current_batch' => 0,
                'total_batches' => 0,
                'percent' => 0,
                'current_file' => null,
            ],

            'migration' => [
                'status' => 'pending',
                'migrations_run' => 0,
                'seeders_run' => 0,
                'tenant_progress' => [
                    'total' => 0,
                    'completed' => 0,
                ],
            ],

            'skip_files' => $updateInfo['skip_files'] ?? '',
            'skip_directories' => $updateInfo['skip_directories'] ?? '',
            'is_tenant' => $updateInfo['is_tenant'] ?? false,

            'maintenance_mode' => false,
            'errors' => [],

            'log' => [
                ['time' => now()->format('H:i:s'), 'message' => 'Update initialized'],
            ],
        ];

        $this->save($status);
        return $status;
    }

    /**
     * Get current status
     */
    public function getStatus(): ?array
    {
        if (!File::exists($this->statusFile)) {
            return null;
        }

        $content = File::get($this->statusFile);
        return json_decode($content, true);
    }

    /**
     * Update status
     */
    public function update(array $data): array
    {
        return $this->withStatusLock(function () use ($data) {
            $status = $this->getStatus() ?? [];
            $status = array_merge($status, $data);
            $status['last_activity'] = now()->toIso8601String();
            $this->save($status);
            return $status;
        });
    }

    /**
     * Update a specific phase
     */
    public function updatePhase(string $phase, array $data): array
    {
        return $this->withStatusLock(function () use ($phase, $data) {
            $status = $this->getStatus() ?? [];
            $status['phase'] = $phase;

            if (isset($status[$phase]) && is_array($status[$phase])) {
                $status[$phase] = array_merge($status[$phase], $data);
            } else {
                $status[$phase] = $data;
            }

            $status['last_activity'] = now()->toIso8601String();
            $this->save($status);
            return $status;
        });
    }

    /**
     * Mark a chunk as completed
     */
    public function markChunkCompleted(int $chunkIndex, string $hash, int $size): array
    {
        return $this->withStatusLock(function () use ($chunkIndex, $hash, $size) {
            $status = $this->getStatus();

            if ($status) {
                if (!in_array($chunkIndex, $status['download']['completed_chunks'])) {
                    $status['download']['completed_chunks'][] = $chunkIndex;
                    sort($status['download']['completed_chunks']);
                }

                $status['download']['chunk_hashes'][$chunkIndex] = $hash;
                $status['download']['downloaded_size'] += $size;
                $status['download']['percent'] = $status['download']['total_chunks'] > 0
                    ? round((count($status['download']['completed_chunks']) / $status['download']['total_chunks']) * 100)
                    : 0;

                $status['last_activity'] = now()->toIso8601String();
                $this->save($status);
            }

            return $status;
        });
    }

    /**
     * Add log entry
     */
    public function addLog(string $message): void
    {
        $this->withStatusLock(function () use ($message) {
            $status = $this->getStatus();
            if ($status) {
                $status['log'][] = [
                    'time' => now()->format('H:i:s'),
                    'message' => $message,
                ];

                // Keep only last 100 log entries
                if (count($status['log']) > 100) {
                    $status['log'] = array_slice($status['log'], -100);
                }

                $this->save($status);
            }
        });
    }

    /**
     * Record an error
     *
     * Any recorded error also restores public access: the site must never
     * stay behind a maintenance page just because an update step failed.
     * The restore is best-effort and never throws.
     */
    public function recordError(string $type, string $message, array $context = []): void
    {
        $this->withStatusLock(function () use ($type, $message, $context) {
            $status = $this->getStatus();
            if ($status) {
                $status['errors'][] = [
                    'type' => $type,
                    'message' => $message,
                    'context' => $context,
                    'occurred_at' => now()->toIso8601String(),
                ];
                $status['phase'] = 'error';
                $this->save($status);
            }
        });

        $this->bringSiteUp();
    }

    /**
     * Bring the site back up if it is down for maintenance.
     * Best-effort, never throws - used by every error/cancel/finalize path.
     */
    protected function bringSiteUp(): void
    {
        try {
            if (app()->isDownForMaintenance()) {
                try {
                    Artisan::call('up');
                } catch (\Throwable $ignored) {
                }

                if (app()->isDownForMaintenance()) {
                    $downFile = storage_path('framework/down');
                    if (is_file($downFile)) {
                        @unlink($downFile);
                    }
                }
            }
        } catch (\Throwable $ignored) {
            $downFile = storage_path('framework/down');
            if (is_file($downFile)) {
                @unlink($downFile);
            }
        }

        try {
            $this->withStatusLock(function () {
                $status = $this->getStatus();
                if ($status && ($status['maintenance_mode'] ?? false)) {
                    $status['maintenance_mode'] = false;
                    $this->save($status);
                }
            });
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * Check if update can be resumed
     */
    public function canResume(): bool
    {
        $status = $this->getStatus();

        if (!$status) {
            return false;
        }

        // Can resume if not completed or in error state
        return !in_array($status['phase'], ['completed', 'fatal_error', 'error', 'cancelled']);
    }

    /**
     * Get resume point information
     */
    public function getResumePoint(): ?array
    {
        $status = $this->getStatus();

        if (!$status || !$this->canResume()) {
            return null;
        }

        return [
            'phase' => $status['phase'],
            'update_id' => $status['update_id'],
            'target_version' => $status['version']['target'],
            'download' => [
                'completed_chunks' => $status['download']['completed_chunks'],
                'total_chunks' => $status['download']['total_chunks'],
                'next_chunk' => count($status['download']['completed_chunks']),
                'percent' => $status['download']['percent'],
            ],
            'extraction' => [
                'current_batch' => $status['extraction']['current_batch'],
                'percent' => $status['extraction']['percent'],
            ],
            'replacement' => [
                'current_batch' => $status['replacement']['current_batch'],
                'percent' => $status['replacement']['percent'],
            ],
            'started_at' => $status['started_at'],
            'last_activity' => $status['last_activity'],
        ];
    }

    /**
     * Mark as complete
     */
    public function markComplete(): array
    {
        $status = $this->withStatusLock(function () {
            $status = $this->getStatus();
            if ($status) {
                $status['phase'] = 'completed';
                $status['completed_at'] = now()->toIso8601String();
                $status['last_activity'] = now()->toIso8601String();
                $this->save($status);
            }

            return $status;
        });

        $this->addLog('Update completed successfully');
        return $status;
    }

    /**
     * Reset status (for fresh start)
     *
     * Cancelling or finalizing an update must never leave the public
     * site stuck behind a maintenance page - and a failing `artisan up`
     * must never abort the reset itself.
     */
    public function reset(): void
    {
        $this->withStatusLock(function () {
            $this->bringSiteUp();

            if (File::exists($this->statusFile)) {
                File::delete($this->statusFile);
            }

            // Dotfiles are ignored by cleanDirectory()'s file listing, so
            // remove the replacer's cached file list explicitly.
            $cachedFileList = $this->statusDir . '/.replacement-file-list.json';
            if (is_file($cachedFileList)) {
                @unlink($cachedFileList);
            }

            // Clean up update directory contents but keep directory
            $this->cleanDirectory($this->statusDir);
        });
    }

    /**
     * Whether the status file has the complete structure expected by the
     * V2 update controllers (a partial/corrupted status must produce a
     * clear error instead of undefined-array-key PHP errors).
     */
    public function isCompleteStatus(?array $status): bool
    {
        return is_array($status)
            && isset($status['update_id'], $status['version'], $status['phase'])
            && isset($status['download'], $status['extraction'], $status['replacement'], $status['migration']);
    }

    /**
     * Serialize read-modify-write status operations across concurrent
     * requests. Re-entrant within the same PHP process.
     */
    protected function withStatusLock(callable $callback)
    {
        if (static::$lockDepth > 0) {
            return $callback();
        }

        $this->ensureDirectoryExists();
        $handle = @fopen($this->statusDir . '/.update-status.lock', 'c');

        if ($handle) {
            @flock($handle, LOCK_EX);
        }

        static::$lockDepth++;

        try {
            return $callback();
        } finally {
            static::$lockDepth--;

            if ($handle) {
                @flock($handle, LOCK_UN);
                @fclose($handle);
            }
        }
    }

    /**
     * Save status to file atomically: write a temp file in the same
     * directory then rename over the real status file, so concurrent
     * readers never observe a half-written/empty JSON file.
     */
    protected function save(array $status): void
    {
        $this->ensureDirectoryExists();

        $json = json_encode($status, JSON_PRETTY_PRINT);
        $tmp = $this->statusFile . '.tmp.' . getmypid() . '.' . uniqid('', true);

        if (@file_put_contents($tmp, $json, LOCK_EX) !== false && @rename($tmp, $this->statusFile)) {
            return;
        }

        @unlink($tmp);
        File::put($this->statusFile, $json);
    }

    /**
     * Ensure directory exists
     */
    protected function ensureDirectoryExists(): void
    {
        if (!File::isDirectory($this->statusDir)) {
            File::makeDirectory($this->statusDir, 0755, true);
        }
    }

    /**
     * Clean directory contents
     */
    protected function cleanDirectory(string $directory): void
    {
        if (!File::isDirectory($directory)) {
            return;
        }

        $items = File::files($directory);
        foreach ($items as $item) {
            File::delete($item);
        }

        $directories = File::directories($directory);
        foreach ($directories as $dir) {
            File::deleteDirectory($dir);
        }
    }

    /**
     * Get storage paths used by the update system
     */
    public function getPaths(): array
    {
        return [
            'base' => $this->statusDir,
            'status_file' => $this->statusFile,
            'chunks' => $this->statusDir . '/chunks',
            'extracted' => $this->statusDir . '/extracted',
            'backup' => $this->statusDir . '/backup',
            'zip' => $this->statusDir . '/update.zip',
        ];
    }

    /**
     * Check if an update is currently in progress
     */
    public function isUpdateInProgress(): bool
    {
        $status = $this->getStatus();

        if (!$status) {
            return false;
        }

        return !in_array($status['phase'], ['completed', 'fatal_error', 'cancelled']);
    }

    /**
     * Mark update as cancelled
     */
    public function markCancelled(): void
    {
        $this->withStatusLock(function () {
            $status = $this->getStatus();
            if ($status) {
                $status['phase'] = 'cancelled';
                $status['cancelled_at'] = now()->toIso8601String();
                $this->save($status);
            }
        });

        $this->addLog('Update cancelled by user');
    }
    /**
     * Cleanup temporary files
     */
    public function cleanup(): array
    {
        $paths = $this->getPaths();
        $results = [];

        // Delete chunks directory
        if (File::isDirectory($paths['chunks'])) {
            $results['chunks'] = File::deleteDirectory($paths['chunks']);
        }

        // Delete extracted directory
        if (File::isDirectory($paths['extracted'])) {
            $results['extracted'] = File::deleteDirectory($paths['extracted']);
        }

        // Delete ZIP file
        if (File::exists($paths['zip'])) {
            $results['zip'] = File::delete($paths['zip']);
        }

        // Note: We keep the backup directory for safety until manual cleanup
        // or next update overwrites it

        return $results;
    }
}
