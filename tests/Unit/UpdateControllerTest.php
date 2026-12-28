<?php

use Illuminate\Support\Facades\Http;
use Xgenious\XgApiClient\Http\Controllers\V2\UpdateController;
use Xgenious\XgApiClient\Services\V2\UpdateStatusManager;

beforeEach(function () {
    $GLOBALS['xg_test_static_options'] = [];
    $GLOBALS['xg_test_central_options'] = [];

    config()->set('installer.bundle_pack', true);
    config()->set('installer.bundle_pack_key', 'bundle-product-uid');
    config()->set('xgapiclient.has_token', 'package-product-uid');

    (new UpdateStatusManager())->reset();
});

it('returns a specific license key error when the license key is missing', function () {
    Http::fake(['*/v2/license-by-domain/*' => Http::response(['success' => false, 'message' => 'No verified license found for this domain.'], 404)]);

    $response = (new UpdateController())->checkUpdate();

    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(400)
        ->and($data['success'])->toBeFalse()
        ->and($data['code'])->toBe('LICENSE_KEY_MISSING')
        ->and($data['message'])->toContain('License key is not configured')
        ->and($data['message'])->not->toContain('product UID');
});

it('returns a specific product UID error when only the product UID is missing', function () {
    $GLOBALS['xg_test_static_options']['site_license_key'] = 'valid-license';
    config()->set('installer.bundle_pack_key', '');

    $response = (new UpdateController())->checkUpdate();

    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(400)
        ->and($data['success'])->toBeFalse()
        ->and($data['code'])->toBe('PRODUCT_UID_MISSING')
        ->and($data['message'])->toContain('Product UID is not configured');
});

it('reports both missing values separately', function () {
    config()->set('installer.bundle_pack_key', '');

    $response = (new UpdateController())->checkUpdate();

    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(400)
        ->and($data['code'])->toBe('LICENSE_AND_PRODUCT_UID_MISSING')
        ->and($data['message'])->toContain('License key and product UID are not configured');
});

it('falls back to get_script_version when site_script_version is not set', function () {
    $GLOBALS['xg_test_static_options']['site_license_key'] = 'valid-license';
    $GLOBALS['xg_test_static_options']['get_script_version'] = '4.2.0';

    Http::fake([
        '*' => Http::response(['success' => true, 'data' => ['update_available' => false]], 200),
    ]);

    $response = (new UpdateController())->checkUpdate();

    expect($response->getStatusCode())->toBe(200);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'current_version=4.2.0'));
});

it('shows the license key configuration notice on the update page', function () {
    Http::fake(['*/v2/license-by-domain/*' => Http::response(['success' => false, 'message' => 'No verified license found for this domain.'], 404)]);

    $view = (new UpdateController())->index();
    $data = $view->getData();

    expect($data['configurationError'])->toMatchArray([
        'code' => 'LICENSE_KEY_MISSING',
    ]);
});

it('refuses to initiate an update when the license key is missing', function () {
    Http::fake(['*/v2/license-by-domain/*' => Http::response(['success' => false, 'message' => 'No verified license found for this domain.'], 404)]);

    $request = Illuminate\Http\Request::create('/update/v2/initiate', 'POST', ['version' => '4.3.0']);

    $response = (new UpdateController())->initiate($request);
    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(400)
        ->and($data['code'])->toBe('LICENSE_KEY_MISSING');
});

it('persists the tenant flag when initiating an update', function () {
    $GLOBALS['xg_test_static_options']['site_license_key'] = 'valid-license';
    $GLOBALS['xg_test_static_options']['site_script_version'] = '4.2.0';

    Http::fake([
        '*' => Http::response([
            'success' => true,
            'data' => [
                'total_chunks' => 10,
                'total_size' => 1000,
                'chunk_size' => 100,
                'zip_hash' => 'hash',
                'total_files' => 100,
            ],
        ], 200),
    ]);

    $request = Illuminate\Http\Request::create('/update/v2/initiate', 'POST', [
        'version' => '4.4.0',
        'is_tenant' => true,
    ]);

    $response = (new UpdateController())->initiate($request);
    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($data['success'])->toBeTrue()
        ->and($data['status']['is_tenant'])->toBeTrue()
        ->and($data['status']['version']['target'])->toBe('4.4.0');

    (new UpdateStatusManager())->reset();
});

it('auto-fills and saves the license key when the domain already has a verified license', function () {
    config()->set('installer.bundle_pack', true);
    config()->set('installer.bundle_pack_key', 'bundle-product-uid');

    Http::fake([
        '*/v2/license-by-domain/*' => Http::response([
            'success' => true,
            'message' => 'License found for this domain.',
            'data' => [
                'license_key' => 'AUTO-LICENSE-KEY',
                'product_uid' => 'bundle-product-uid',
            ],
        ], 200),
    ]);

    $licenseKey = xg_auto_resolve_license_key();

    expect($licenseKey)->toBe('AUTO-LICENSE-KEY')
        ->and(get_static_option('site_license_key'))->toBe('AUTO-LICENSE-KEY')
        ->and(get_static_option('item_license_status'))->toBe('verified')
        ->and(get_static_option('license_product_uuid'))->toBe('bundle-product-uid');

    Http::assertSent(function ($request) {
        return str_contains($request->url(), '/v2/license-by-domain/bundle-product-uid')
            && $request['site'] === url('/')
            && $request['has'] === hash_hmac('sha224', 'bundle-product-uid' . url('/'), 'xgenious');
    });
});

it('uses the auto-resolved license key for the update check', function () {
    config()->set('installer.bundle_pack', true);
    config()->set('installer.bundle_pack_key', 'bundle-product-uid');

    Http::fake([
        '*/v2/license-by-domain/*' => Http::response([
            'success' => true,
            'message' => 'License found for this domain.',
            'data' => [
                'license_key' => 'AUTO-LICENSE-KEY',
                'product_uid' => 'bundle-product-uid',
            ],
        ], 200),
        '*/v2/update-info/AUTO-LICENSE-KEY/*' => Http::response([
            'success' => true,
            'message' => 'New version is available!',
            'data' => [
                'update_available' => true,
                'latest_version' => '4.4.0',
            ],
        ], 200),
    ]);

    $response = (new UpdateController())->checkUpdate();
    $data = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($data['success'])->toBeTrue()
        ->and($data['data']['latest_version'])->toBe('4.4.0')
        ->and(get_static_option('site_license_key'))->toBe('AUTO-LICENSE-KEY');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/v2/update-info/AUTO-LICENSE-KEY/bundle-product-uid'));
});

it('does not call the license lookup when a license key is already set', function () {
    $GLOBALS['xg_test_static_options']['site_license_key'] = 'EXISTING-KEY';

    Http::fake();

    expect(xg_auto_resolve_license_key())->toBe('EXISTING-KEY');
    Http::assertNothingSent();
});
