# Changelog

All notable changes to `XgApiClient` will be documented in this file.

## 6.10.3 - 2026-December-28

- Fixed: the V2 update status file is now written atomically (temp file + rename) and all read-modify-write operations are serialized with a file lock. Concurrent/rapid status updates can no longer truncate or wipe the status structure, which caused `Undefined array key "extraction"` in `ReplacementController`.
- Fixed: `ReplacementController::replaceBatch()` now validates the status structure and returns a clear `409 Update status is incomplete or corrupted. Please cancel and start a new update.` response instead of a PHP undefined-array-key error.
- Fixed: the maintenance-mode shutdown fallback now only runs on real fatal errors. It previously ran at the normal end of every replacement request and lifted maintenance mode after the first batch.

## 6.10.2 - 2026-December-28

- Fixed: the V2 replacement phase could make the running site unbootable mid-update by copying a new provider/kernel/middleware/manifest before the route and middleware files it references existed (e.g. `Modules/Pos/Providers/RouteServiceProvider.php` required `Modules/Pos/Routes/api.php` before that file was replaced). Replacement now uses a dependency-safe order: ordinary files first, then routes/config/middleware, then kernels/providers, and module manifests last.
- Fixed: if an update is resumed with an old-order cached replacement list, the package now detects it, rebuilds a safely ordered list and restarts replacement from batch 0 (file copies are idempotent).
- Changed: existing backup files are preserved when replacement is restarted, instead of being overwritten with already-updated files.

## 6.10.1 - 2026-December-28

- Changed: server-readiness failures now display structured, step-by-step **"How to fix this"** instructions instead of one long error sentence. Each failed check shows its issue plus numbered fix steps (including the active `php.ini` path, setting `max_execution_time = 300` / `0`, restarting PHP-FPM / `herd restart`, and retrying).
- Added: readiness check results now include `instructions` arrays for PHP version, extensions, memory limit, execution time, disk space, and file permissions.
- Fixed: when a readiness check fails after `/initiate`, the initialized update status is cancelled before showing the error, so retrying runs the readiness check again instead of bypassing it via a resume.

## 6.10.0 - 2026-December-28

- Added: automatic license key resolution for domains that already have an active, verified license on the license server. When `site_license_key` is missing, the updater (and the `xg_auto_resolve_license_key()` helper) asks `GET /api/v2/license-by-domain/{product_uid}` for a license bound to the current site domain, saves it to `site_license_key`, marks the site license verified, and continues normally.
- Added: `UpdateApiClient::findLicenseByDomain()` and `LicenseAutoResolver` service.
- Changed: the V2 update page, update check, update initiation and the admin License Settings page now auto-fill the license key for an already-licensed domain instead of showing "license key not configured".

## 6.9.3 - 2026-December-28

- Fixed: the readiness check treated the license server's `ZipArchive` extension requirement as a missing PHP extension because `extension_loaded()` expects the extension name `zip`. `ZipArchive` is now recognized as the `zip` extension (or `ZipArchive` class), so valid PHP setups are no longer blocked with `Missing required PHP extension(s): ZipArchive`.
- Fixed: the V2 updater now carries the license server's `is_tenant` flag through the browser orchestration and stores it in the update status. Multi-tenant products now run tenant migrations even when the update panel starts without an existing status file.

## 6.9.2 - 2026-December-28

- Fixed: when a stale interrupted update exists for an older version (e.g. `4.1.0`) and the admin starts an update to the current release (`4.4.0`), the V2 updater no longer resumes the obsolete target (whose chunks may have been removed from the license server, causing `HTTP 500 - Chunk file not found on server`). It now cancels the old update and starts fresh with the requested version.
- Fixed: cancel requests now actually reach the server. `cancel()` aborted its controller and then reused the same aborted signal for `POST /update/v2/cancel`, so the request was rejected before being sent and stale update status could not be cleared from the UI.

## 6.9.1 - 2026-December-28

- Fixed: the V2 update check no longer returns the misleading "License key or product UID not configured" message when only the license key is missing. It now returns a specific error `code` and message for a missing license key (`LICENSE_KEY_MISSING`), a missing product UID (`PRODUCT_UID_MISSING`), or both missing (`LICENSE_AND_PRODUCT_UID_MISSING`).
- Changed: the V2 System Update page now shows a clear inline configuration notice with a link to General Settings → License Settings before running the update check when the license key is not configured, instead of making the admin click "Check for Updates" to discover it.
- Fixed: the V2 updater now falls back to `get_script_version` (local or central static option) when `site_script_version` is not set, so update checks send the real current version to the license server.
- Fixed: starting an update now validates the license key and product UID up front instead of calling the license server with empty credentials.

## 6.8.0 - 2026-October-08

- Added: Smart retry logic for update downloads - the package now handles HTTP 202 responses when update chunks aren't ready yet, implementing exponential backoff with configurable retry attempts (default: 5 retries)
- Added: Clear error handling for different update states - HTTP 202 (update not ready), HTTP 200 (ready to download), HTTP 422 (generation failed), with user-friendly messages for each scenario
- Changed: `chunkedDownload()` method now checks response status codes before attempting to download the ZIP file, preventing parse errors when chunks aren't ready
- Fixed: Update process now properly handles `retry_after` headers from the license server, implementing intelligent wait times between retry attempts
- Changed: Error responses now include specific error codes (`CHUNKS_NOT_GENERATED`, `CHUNKS_PROCESSING`, `CHUNKS_NOT_READY`) for better debugging and user communication
- Added: Comprehensive logging for all update stages - initialization, retry attempts, failures, and successful downloads for better troubleshooting
- Improved: User experience with clearer messages when update files are still being generated or if generation failed

## 6.6.3 - 2026-September-29

- Fixed: a mid-replacement failure ("Failed to fetch" with nothing in the log - the batch request is killed by the host's timeout, so PHP never logs) no longer kills the update - batch requests in `UpdateManager.js` now retry transient network failures (5 attempts with backoff), and resume continues from the last completed batch instead of redoing the whole Replace phase from batch 0
- Fixed: every replacement batch request re-scanned all ~30k extracted files from disk, stacking seconds of fixed overhead onto each request and pushing batches past shared-hosting timeouts - the file list is now built once per update run and cached (`storage/app/xg-update/.replacement-file-list.json`, keyed by `update_id`)
- Fixed: remaining paths that could leave the site stuck in maintenance mode - `BatchReplacer`/`ReplacementController`/`MigrationController` now catch `\Throwable` (not just `\Exception`), `recordError()` restores public access, `disableMaintenanceMode()` falls back to removing the `down` file if `artisan up` fails, a shutdown fallback covers fatal errors mid-replacement, and the legacy V1 `downloadAndRunUpdateProcess()` wraps `down`/`up` in `try/finally`
- Changed: non-JSON error responses (e.g. a 503 HTML page when update routes aren't exempted from maintenance mode) now report the HTTP status with a hint instead of a cryptic JSON parse error
- Added: regression tests - `recordError()` brings a maintenance-stuck site back up, and the replacement file list is cached per update run and invalidated by a new `update_id`

## 6.6.2 - 2026-September-08

- Changed: the V2 System Update page's error banner now shows a direct hint - "Set it under General Settings → License Settings, then try again" (linked to the `license.activation` route) - when the failure is the "License key or product UID not configured" error, instead of leaving the admin to guess where to fix it
- Fixed: the error banner had no top margin, so it sat flush against the "Check for Updates"/"Update Now" button above it
- Changed: links on the page now use the theme's accent color instead of the browser-default blue, which clashed with the warm palette
- Changed: footer note now reads "Powered by Xgenious.com" (linked) instead of the internal "XgApiClient V2 Chunked Update System" label

## 6.6.1 - 2026-September-07

- Fixed: `composer test` was non-functional - `phpunit.xml` had no `<testsuites>` block, and the one existing test's data provider wasn't `static`, which PHPUnit 11 requires
- Added: `tests/TestCase.php` (Orchestra Testbench, boots the package's service provider) and `tests/Pest.php` so `tests/Unit/*` runs as Pest tests against a real Laravel app
- Added: `tests/Unit/UpdateStatusManagerTest.php` and `tests/Unit/BatchReplacerTest.php` - cover the 6.6.0 maintenance-mode fix directly (status init/resume/error tracking, and that `reset()` brings a maintenance-mode-stuck site back up, but leaves it alone when it wasn't down)

## 6.6.0 - 2026-September-07

- Fixed: a failure during the Replace phase of a V2 update could leave the live site stuck behind a maintenance page indefinitely, with no automatic recovery - any failure, cancel, or finalize now restores public access automatically (`BatchReplacer`, `UpdateStatusManager::reset()`)
- Fixed: the update wizard's own requests could get blocked by the maintenance mode it had just enabled, breaking any update over ~50 files (the default batch size) from the inside - the client now acquires Laravel's maintenance-mode bypass cookie right after maintenance mode turns on, before making its next request
- Changed: redesigned the V2 System Update page (`resources/views/v2/update.blade.php`) - warm color palette, plain-language status copy, technical detail (log console, phase stats, Composer analysis) moved behind an optional "Show technical details" disclosure, and dedicated Interrupted/Error states replacing the old `alert()`-based error handling
- Removed: the permanently-hidden, non-functional Pause button and its broken `pause()`/`isPaused` handling in `UpdateManager.js`; the unused `chunkConcurrency` option; the unused `getStatus()`/`getLogs()` client methods

## 6.5.3 - 2026-September-07

- Changed: `base_api_url` is no longer read from `XG_LICENSE_API_URL` in `.env` - there is only ever one xgenious license server, so it's now a fixed value (`https://license.xgenious.com`) in `config/xgapiclient.php`, same rationale as the update-tuning knobs fixed in 6.5.2. `XG_PRODUCT_TOKEN` remains the only supported `.env` override
- Docs: README and V2 guides updated - `.env` setup now shows only `XG_PRODUCT_TOKEN`; the README's config file example was also brought back in sync with 6.5.2's changes (it still showed the old `env()`-wrapped values)

## 6.5.2 - 2026-September-07

- Fixed: extraction/replacement batch size, chunk size, download timeout, retry count, backup, and smart-vendor-replacement are no longer read from `.env` - they're fixed internal defaults in `config/xgapiclient.php` now. A malformed override (e.g. `XG_UPDATE_EXTRACTION_BATCH` pasted as `"100       # Files per extraction batch"`, which some hosting-panel env editors produce by storing everything after `=` literally, comment included) was hitting PHP's "A non-numeric value encountered" warning in batch-count arithmetic, promoted by Laravel's error handler into a fatal `ErrorException` on the very first extraction batch. `XG_LICENSE_API_URL` and `XG_PRODUCT_TOKEN` are unaffected and remain the only supported `.env` overrides
- Hardened: `BatchExtractor` and `BatchReplacer` also cast the batch size to `int` via a shared `resolveBatchSize()` guard as defense in depth, in case a future config value isn't a clean positive integer
- Docs: README and V2 guides no longer document the removed `.env` variables; existing sites with them still set can leave them in place (now silently ignored) or remove them

## 6.5.1 - 2026-September-07

- Changed: the `Memory Limit` and `Execution Time Limit` readiness checks now block the update (status `fail`) instead of only warning - an admin is required to raise `memory_limit`/`max_execution_time` before the update proceeds, rather than being allowed to continue on a setting likely to fail partway through

## 6.5.0 - 2026-September-07

- Added: `SystemReadinessChecker` service + `POST /update/v2/system-check` endpoint - verifies PHP version, required extensions (zip, curl, mbstring, openssl, fileinfo, json), memory_limit, max_execution_time, free disk space (sized against the actual update package size), and directory write permissions before a chunked update proceeds
- The check now runs automatically right after `/initiate` succeeds, before any chunk is downloaded - a blocking failure (e.g. missing extension, insufficient disk space) aborts the update immediately with the specific problem and suggested fix, instead of failing partway through download/extraction with no clear cause

## 6.4.2 - 2026-September-06

- Fixed: `BatchExtractor::extractBatch()` now catches `\Throwable` instead of only `\Exception`, so a `TypeError`/`Error` during extraction returns a clean JSON error instead of crashing to a raw 500
- Added: extraction failures now log the exception class, file, line, and full trace (previously only the message), so reports like "A non-numeric value encountered" are actually debuggable from `storage/logs/laravel.log` or the update status file instead of needing to be reproduced blind

## 6.4.1 - 2026-September-06

- Fixed: `UpdateApiClient::checkForUpdate()` now safely handles a non-JSON/non-array error body instead of only trusting `message` on an array
- Added: when an in-browser V2 update fails, the log now suggests downloading the update file manually from My Account → Downloads or opening a support ticket

## 6.3.0 - 2026-April-10

- Added Laravel 13+ support
- Updated PHP requirement to ^8.2 || ^8.3

## 1.0.0 - 202X-XX-XX

- initial release
