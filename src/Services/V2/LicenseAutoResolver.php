<?php

namespace Xgenious\XgApiClient\Services\V2;

class LicenseAutoResolver
{
    protected UpdateApiClient $apiClient;

    public function __construct(?UpdateApiClient $apiClient = null)
    {
        $this->apiClient = $apiClient ?: new UpdateApiClient();
    }

    /**
     * Resolve the configured product UID from installer or package config.
     */
    public function resolveProductUid(?string $productUid = null): ?string
    {
        if ($productUid === null) {
            $isBundlePack = config('installer.bundle_pack', false);

            $productUid = $isBundlePack
                ? config('installer.bundle_pack_key')
                : config('xgapiclient.has_token');
        }

        return is_string($productUid) && trim($productUid) !== '' ? trim($productUid) : null;
    }

    /**
     * Return the configured license key, or fetch and save the active license
     * bound to this site's domain when the license key is not set yet.
     */
    public function resolve(?string $productUid = null): ?string
    {
        $licenseKey = get_static_option('site_license_key');

        if (is_string($licenseKey) && trim($licenseKey) !== '') {
            return trim($licenseKey);
        }

        $productUid = $this->resolveProductUid($productUid);

        if (!$productUid) {
            return null;
        }

        $result = $this->apiClient->findLicenseByDomain($productUid);

        if (!($result['success'] ?? false)) {
            return null;
        }

        $licenseKey = $result['data']['license_key'] ?? null;

        if (!is_string($licenseKey) || trim($licenseKey) === '') {
            return null;
        }

        $licenseKey = trim($licenseKey);

        if (function_exists('update_static_option')) {
            update_static_option('site_license_key', $licenseKey);
            update_static_option('item_license_status', 'verified');
            update_static_option('item_license_msg', $result['message'] ?? 'License is Activated!');

            if (!empty($result['data']['product_uid'])) {
                update_static_option('license_product_uuid', $result['data']['product_uid']);
            }
        }

        return $licenseKey;
    }
}
