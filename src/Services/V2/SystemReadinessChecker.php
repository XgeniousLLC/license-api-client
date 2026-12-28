<?php

namespace Xgenious\XgApiClient\Services\V2;

class SystemReadinessChecker
{
    /**
     * Extensions the V2 chunked update system relies on directly.
     */
    protected const REQUIRED_EXTENSIONS = ['zip', 'curl', 'mbstring', 'openssl', 'fileinfo', 'json'];

    /**
     * Required minimum memory_limit, in bytes, when the value isn't
     * unlimited (-1). Below this, the update is blocked - large-project
     * extraction/merge is at real risk of hitting "Allowed memory size
     * exhausted", so the admin is asked to raise it before proceeding
     * rather than risking a failure partway through.
     */
    protected const RECOMMENDED_MEMORY_LIMIT_BYTES = 256 * 1024 * 1024; // 256M

    /**
     * Required minimum max_execution_time (seconds) when not unlimited (0).
     * Below this, the update is blocked and the admin is asked to raise it
     * first - the merge step writes the whole reassembled ZIP in one
     * request, and a too-short limit can kill that mid-write.
     */
    protected const RECOMMENDED_MAX_EXECUTION_TIME = 300;

    /**
     * Run all readiness checks. $totalSize (bytes) is the update package
     * size if known (from the update-info/initiate response) - when
     * provided, the disk-space check is sized against it rather than using
     * a flat guess.
     *
     * @return array{ready: bool, checks: array}
     */
    public function check(int $totalSize = 0, ?string $phpVersionRequired = null, array $extensionsRequired = []): array
    {
        $checks = [];

        $checks[] = $this->checkPhpVersion($phpVersionRequired);
        $checks[] = $this->checkExtensions($extensionsRequired);
        $checks[] = $this->checkMemoryLimit();
        $checks[] = $this->checkExecutionTime();
        $checks[] = $this->checkDiskSpace($totalSize);
        $checks[] = $this->checkWritable();

        $ready = collect($checks)->doesntContain(fn ($check) => $check['status'] === 'fail');

        return [
            'ready' => $ready,
            'checks' => $checks,
        ];
    }

    protected function checkPhpVersion(?string $required): array
    {
        $current = PHP_VERSION;

        if ($required && version_compare($current, $required, '<')) {
            return $this->result(
                'PHP Version',
                'fail',
                "Running PHP {$current}, but this update requires PHP {$required} or newer.",
                "Ask your hosting provider to upgrade PHP to {$required}+ before updating.",
                [
                    "Switch this site to PHP {$required} or newer in your hosting panel (cPanel → MultiPHP Manager, Laravel Herd → PHP, or your server config).",
                    'Restart PHP-FPM or your web server after changing the PHP version.',
                    'Reload this page and click Try Again.',
                ]
            );
        }

        return $this->result('PHP Version', 'pass', "PHP {$current}");
    }

    protected function checkExtensions(array $required): array
    {
        $needed = array_unique(array_merge(self::REQUIRED_EXTENSIONS, array_filter($required)));
        $missing = array_values(array_filter($needed, fn ($ext) => !$this->hasExtension($ext)));

        if (!empty($missing)) {
            $list = implode(', ', $missing);
            return $this->result(
                'PHP Extensions',
                'fail',
                "Missing required PHP extension(s): {$list}.",
                "Ask your hosting provider to enable: {$list} (usually via php.ini or a control panel PHP extension manager).",
                array_values(array_filter([
                    $this->phpConfigFileHint(),
                    "Enable these PHP extensions: {$list} (for example in cPanel → Select PHP Version → Extensions, or uncomment/add extension=... lines in php.ini).",
                    'Restart PHP-FPM or your web server after enabling extensions.',
                    'Reload this page and click Try Again.',
                ]))
            );
        }

        return $this->result('PHP Extensions', 'pass', 'All required extensions are enabled.');
    }

    /**
     * Check whether a required extension is available.
     *
     * The license server reports the ZIP class name "ZipArchive" in its
     * extensions list, while PHP's extension_loaded() expects the extension
     * name "zip". Accept both so a valid PHP zip setup isn't blocked.
     */
    protected function hasExtension(string $extension): bool
    {
        $name = strtolower(trim($extension));

        if ($name === '') {
            return true;
        }

        if (extension_loaded($name)) {
            return true;
        }

        if ($name === 'ziparchive') {
            return extension_loaded('zip') || class_exists(\ZipArchive::class);
        }

        return false;
    }

    protected function checkMemoryLimit(): array
    {
        $limit = $this->parseIniBytes((string) ini_get('memory_limit'));

        if ($limit === -1) {
            return $this->result('Memory Limit', 'pass', 'memory_limit is unlimited (-1).');
        }

        if ($limit < self::RECOMMENDED_MEMORY_LIMIT_BYTES) {
            $current = ini_get('memory_limit');
            return $this->result(
                'Memory Limit',
                'fail',
                "memory_limit is {$current}, which is too low to safely complete this update.",
                'Increase memory_limit to at least 256M (php.ini, .htaccess, or your hosting control panel), then try the update again.',
                array_values(array_filter([
                    $this->phpConfigFileHint(),
                    'Set memory_limit = 256M (or higher) in php.ini, .htaccess, or your hosting panel PHP settings.',
                    'Restart PHP-FPM or your web server after saving the change.',
                    'Reload this page and click Try Again.',
                ]))
            );
        }

        return $this->result('Memory Limit', 'pass', 'memory_limit: ' . ini_get('memory_limit'));
    }

    protected function checkExecutionTime(): array
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit === 0) {
            return $this->result('Execution Time Limit', 'pass', 'max_execution_time is unlimited (0).');
        }

        if ($limit < self::RECOMMENDED_MAX_EXECUTION_TIME) {
            return $this->result(
                'Execution Time Limit',
                'fail',
                "max_execution_time is {$limit}s, which is too short to safely complete the merge/extraction steps on this update.",
                'Increase max_execution_time to at least 300 (or 0 for unlimited) in php.ini, then try the update again.',
                array_values(array_filter([
                    $this->phpConfigFileHint(),
                    'Change max_execution_time = 300 (or max_execution_time = 0 for unlimited).',
                    'Restart PHP-FPM or your web server. On Laravel Herd, run: herd restart (or use Herd → Restart).',
                    'Reload this page, then click Try Again.',
                ]))
            );
        }

        return $this->result('Execution Time Limit', 'pass', "max_execution_time: {$limit}s");
    }

    protected function checkDiskSpace(int $totalSize): array
    {
        $path = storage_path();
        $free = @disk_free_space($path);

        if ($free === false) {
            return $this->result(
                'Disk Space',
                'warning',
                'Could not determine free disk space.',
                'Manually verify there is enough free space (several times the update size) before proceeding.'
            );
        }

        // Rough but deliberately generous: the downloaded/merged ZIP, its
        // extracted (uncompressed, typically larger) contents, and a backup
        // copy of replaced files if backups are enabled - covered by a flat
        // 4x multiplier on the known package size.
        $required = $totalSize > 0 ? $totalSize * 4 : 1024 * 1024 * 1024; // 1GB fallback guess if size unknown

        if ($free < $required) {
            return $this->result(
                'Disk Space',
                'fail',
                sprintf(
                    'Only %s free, but this update needs roughly %s (package + extraction + backup headroom).',
                    $this->formatBytes((int) $free),
                    $this->formatBytes($required)
                ),
                'Free up disk space (old logs, backups, unused files) before starting the update.',
                [
                    'Free at least ' . $this->formatBytes($required) . ' on the server disk that stores this application.',
                    'Clear old update archives, logs, backups, or unused files if needed.',
                    'Reload this page and click Try Again.',
                ]
            );
        }

        return $this->result('Disk Space', 'pass', $this->formatBytes((int) $free) . ' free');
    }

    protected function checkWritable(): array
    {
        $paths = [
            storage_path('app/xg-update'),
            base_path(),
        ];

        $notWritable = [];
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                @mkdir($path, 0755, true);
            }
            if (!is_writable($path)) {
                $notWritable[] = $path;
            }
        }

        if (!empty($notWritable)) {
            $list = implode(', ', $notWritable);
            return $this->result(
                'File Permissions',
                'fail',
                "Not writable: {$list}",
                'Fix ownership/permissions on these paths (typically the web server user needs write access) before updating.',
                [
                    'Give the web server user (for example www-data, nginx, or your Herd user) write permission to: ' . $list,
                    'On Linux/macOS: run chown -R <web-user>:<web-group> on those paths, or chmod g+w where appropriate.',
                    'Reload this page and click Try Again.',
                ]
            );
        }

        return $this->result('File Permissions', 'pass', 'Required directories are writable.');
    }

    protected function result(string $name, string $status, string $message, ?string $suggestion = null, array $instructions = []): array
    {
        return [
            'name' => $name,
            'status' => $status, // pass|warning|fail
            'message' => $message,
            'suggestion' => $suggestion,
            'instructions' => $instructions,
        ];
    }

    /**
     * Tell the admin which php.ini file the web server is actually using.
     */
    protected function phpConfigFileHint(): ?string
    {
        $file = php_ini_loaded_file();

        if (is_string($file) && $file !== '') {
            return "Open the PHP configuration file used by this site: {$file}";
        }

        return 'Open the php.ini file used by your web server / PHP-FPM.';
    }

    /**
     * Parse a php.ini-style size value ("256M", "1G", "-1") into bytes.
     */
    protected function parseIniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    protected function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $value = $bytes;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }
        return round($value, 2) . ' ' . $units[$i];
    }
}
