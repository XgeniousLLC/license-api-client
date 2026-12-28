<?php

namespace Xgenious\XgApiClient\Http\Controllers\V2;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Xgenious\XgApiClient\Http\Controllers\Controller;
use Xgenious\XgApiClient\Services\V2\SystemReadinessChecker;
use Xgenious\XgApiClient\Services\V2\UpdateApiClient;
use Xgenious\XgApiClient\Services\V2\UpdateStatusManager;

class UpdateController extends Controller
{
    protected UpdateStatusManager $statusManager;
    protected UpdateApiClient $apiClient;

    public function __construct()
    {
        $this->statusManager = new UpdateStatusManager();
        $this->apiClient = new UpdateApiClient();
    }

    /**
     * Resolve the product UID from installer or package config.
     */
    protected function resolveProductUid(): ?string
    {
        $isBundlePack = config('installer.bundle_pack', false);

        $productUid = $isBundlePack
            ? config('installer.bundle_pack_key')
            : config('xgapiclient.has_token');

        return is_string($productUid) && trim($productUid) !== '' ? trim($productUid) : null;
    }

    /**
     * Resolve the installed script version across host-app naming conventions.
     */
    protected function resolveCurrentVersion(): ?string
    {
        $version = get_static_option('site_script_version');

        if (empty($version)) {
            $version = get_static_option('get_script_version');
        }

        if (empty($version) && function_exists('get_static_option_central')) {
            $version = get_static_option_central('get_script_version');
        }

        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }

    /**
     * Return the configured license key, auto-resolving it from the license
     * server when this domain already has a verified license.
     */
    protected function resolveLicenseKey(?string $productUid): ?string
    {
        $licenseKey = get_static_option('site_license_key');

        if (is_string($licenseKey) && trim($licenseKey) !== '') {
            return trim($licenseKey);
        }

        if (!$productUid) {
            return null;
        }

        return (new \Xgenious\XgApiClient\Services\V2\LicenseAutoResolver())->resolve($productUid);
    }

    /**
     * Return a specific configuration error when the updater cannot
     * authenticate, instead of one misleading combined message.
     *
     * @return array{code: string, message: string}|null
     */
    protected function configurationError(?string $licenseKey, ?string $productUid): ?array
    {
        $licenseKey = is_string($licenseKey) && trim($licenseKey) !== '' ? trim($licenseKey) : null;

        if ($licenseKey && $productUid) {
            return null;
        }

        if (!$licenseKey && !$productUid) {
            return [
                'code' => 'LICENSE_AND_PRODUCT_UID_MISSING',
                'message' => 'License key and product UID are not configured. Set your license under General Settings → License Settings, then try again.',
            ];
        }

        if (!$licenseKey) {
            return [
                'code' => 'LICENSE_KEY_MISSING',
                'message' => 'License key is not configured. Set it under General Settings → License Settings, then try again.',
            ];
        }

        return [
            'code' => 'PRODUCT_UID_MISSING',
            'message' => 'Product UID is not configured. Set installer.bundle_pack_key or xgapiclient.has_token, then try again.',
        ];
    }

    /**
     * Build the standardized configuration error response.
     *
     * @param array{code: string, message: string} $error
     */
    protected function configurationErrorResponse(array $error): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => $error['code'],
            'message' => $error['message'],
        ], 400);
    }

    /**
     * Show the V2 update page
     */
    public function index()
    {
        $productUid = $this->resolveProductUid();
        $licenseKey = $this->resolveLicenseKey($productUid);
        $currentVersion = $this->resolveCurrentVersion();
        $configurationError = $this->configurationError($licenseKey, $productUid);

        // Check for existing update status (for resume capability)
        $existingStatus = $this->statusManager->getStatus();
        $canResume = $this->statusManager->canResume();

        return view('XgApiClient::v2.update', compact(
            'licenseKey',
            'currentVersion',
            'productUid',
            'configurationError',
            'existingStatus',
            'canResume'
        ));
    }

    /**
     * Check for available updates
     */
    public function checkUpdate(): JsonResponse
    {
        $productUid = $this->resolveProductUid();
        $licenseKey = $this->resolveLicenseKey($productUid);
        $currentVersion = $this->resolveCurrentVersion() ?? '';

        if ($error = $this->configurationError($licenseKey, $productUid)) {
            return $this->configurationErrorResponse($error);
        }

        $this->apiClient->setCredentials(trim($licenseKey), $productUid);
        $result = $this->apiClient->checkForUpdate($currentVersion);

        return response()->json($result);
    }

    /**
     * Initialize update process
     */
    public function initiate(Request $request): JsonResponse
    {
        $targetVersion = $request->input('version');
        $productUid = $this->resolveProductUid();
        $licenseKey = $this->resolveLicenseKey($productUid);

        if ($error = $this->configurationError($licenseKey, $productUid)) {
            return $this->configurationErrorResponse($error);
        }

        if (!$targetVersion) {
            return response()->json([
                'success' => false,
                'message' => 'Target version is required',
            ], 400);
        }

        $this->apiClient->setCredentials(trim($licenseKey), $productUid);

        // Get chunks info from server
        $chunksInfo = $this->apiClient->getChunks($targetVersion);

        // Log the response for debugging
        \Illuminate\Support\Facades\Log::info('Update initiate - chunks info response', [
            'success' => $chunksInfo['success'] ?? false,
            'data' => $chunksInfo['data'] ?? null,
            'message' => $chunksInfo['message'] ?? null,
        ]);

        if (!($chunksInfo['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $chunksInfo['message'] ?? 'Failed to get chunk information',
            ], 400);
        }

        // Initialize status
        $result = $this->statusManager->initiate($targetVersion, [
            'current_version' => $this->resolveCurrentVersion(),
            'is_tenant' => $request->boolean('is_tenant'),
            'chunked_download' => [
                'total_chunks' => $chunksInfo['data']['total_chunks'] ?? 0,
                'total_size' => $chunksInfo['data']['total_size'] ?? 0,
                'chunk_size' => $chunksInfo['data']['chunk_size'] ?? 0,
                'zip_hash' => $chunksInfo['data']['zip_hash'] ?? '',
                'total_files' => $chunksInfo['data']['total_files'] ?? 0,
            ],
        ]);


        return response()->json([
            'success' => true,
            'status' => $result,
        ]);

    }

    /**
     * Check whether this server environment is actually ready to complete an
     * update of the given size/requirements - PHP version, extensions,
     * memory_limit, max_execution_time, free disk space, and directory
     * permissions. Called client-side right after /initiate, before any
     * chunk is downloaded, so problems surface before time/bandwidth is spent.
     */
    public function systemCheck(Request $request): JsonResponse
    {
        $totalSize = (int) $request->input('total_size', 0);
        $phpVersionRequired = $request->input('php_version_required');
        $extensionsRaw = $request->input('extensions_required');

        $extensionsRequired = [];
        if (is_array($extensionsRaw)) {
            $extensionsRequired = $extensionsRaw;
        } elseif (is_string($extensionsRaw) && $extensionsRaw !== '') {
            $decoded = json_decode($extensionsRaw, true);
            $extensionsRequired = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $extensionsRaw)));
        }

        $result = (new SystemReadinessChecker())->check($totalSize, $phpVersionRequired, $extensionsRequired);

        return response()->json(array_merge(['success' => true], $result));
    }

    /**
     * Get current update status
     */
    public function status(): JsonResponse
    {
        $status = $this->statusManager->getStatus();

        if (!$status) {
            return response()->json([
                'success' => true,
                'active' => false,
                'message' => 'No active update',
            ]);
        }

        return response()->json([
            'success' => true,
            'active' => true,
            'status' => $status,
            'can_resume' => $this->statusManager->canResume(),
            'resume_point' => $this->statusManager->getResumePoint(),
        ]);
    }

    /**
     * Cancel/reset update process
     */
    public function cancel(): JsonResponse
    {
        $result = $this->statusManager->reset();

        return response()->json([
            'success' => true,
            'message' => 'Update cancelled and cleaned up',
            'cleaned' => $result,
        ]);
    }

    /**
     * Get resume information for interrupted update
     */
    public function resumeInfo(): JsonResponse
    {
        if (!$this->statusManager->canResume()) {
            return response()->json([
                'success' => false,
                'can_resume' => false,
                'message' => 'No update to resume',
            ]);
        }

        $resumePoint = $this->statusManager->getResumePoint();

        return response()->json([
            'success' => true,
            'can_resume' => true,
            'resume_point' => $resumePoint,
        ]);
    }

    /**
     * Get update logs
     */
    public function logs(): JsonResponse
    {
        $status = $this->statusManager->getStatus();

        return response()->json([
            'success' => true,
            'logs' => $status['logs'] ?? [],
        ]);
    }
}
