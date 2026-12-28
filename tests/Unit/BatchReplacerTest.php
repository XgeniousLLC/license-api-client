<?php

use Xgenious\XgApiClient\Services\V2\BatchReplacer;
use Xgenious\XgApiClient\Services\V2\UpdateStatusManager;

beforeEach(function () {
    (new UpdateStatusManager())->reset();
});

afterEach(function () {
    if (app()->isDownForMaintenance()) {
        $this->artisan('up');
    }
});

it('builds the maintenance bypass url from the same secret used to enable maintenance mode', function () {
    $replacer = new BatchReplacer(new UpdateStatusManager());

    // The client visits this exact URL to acquire Laravel's maintenance
    // bypass cookie right after maintenance mode turns on - if this secret
    // ever drifts from the one passed to `artisan down --secret=...`, the
    // update wizard would start blocking its own requests again.
    expect($replacer->getMaintenanceBypassUrl())->toBe(url('/xg-update-in-progress'));
});

it('caches the replacement file list for the rest of the update run', function () {
    $manager = new UpdateStatusManager();
    $manager->initiate('2.0.0', []);
    $paths = $manager->getPaths();

    @mkdir($paths['extracted'] . '/sub', 0755, true);
    file_put_contents($paths['extracted'] . '/a.txt', 'a');
    file_put_contents($paths['extracted'] . '/sub/b.txt', 'b');

    $build = new ReflectionMethod(BatchReplacer::class, 'buildFileList');
    $build->setAccessible(true);

    $replacer = new BatchReplacer($manager);
    $build->invoke($replacer, $paths['extracted']);

    expect($replacer->getFileList())->toHaveCount(2)
        ->and(is_file($paths['base'] . '/.replacement-file-list.json'))->toBeTrue();

    // A file disappears afterwards: a fresh instance (next batch request)
    // must reuse the cached list instead of rescanning the disk.
    unlink($paths['extracted'] . '/a.txt');

    $nextBatch = new BatchReplacer(new UpdateStatusManager());
    $build->invoke($nextBatch, $paths['extracted']);

    expect($nextBatch->getFileList())->toHaveCount(2);

    // A new update id invalidates the cache and rescans.
    $manager->initiate('3.0.0', []);

    $newUpdate = new BatchReplacer(new UpdateStatusManager());
    $build->invoke($newUpdate, $paths['extracted']);

    expect($newUpdate->getFileList())->toHaveCount(1);
});

it('orders bootstrap-sensitive files last so the app stays bootable between batches', function () {
    $manager = new UpdateStatusManager();
    $manager->initiate('2.0.0', []);
    $paths = $manager->getPaths();

    $files = [
        'Modules/Pos/Providers/RouteServiceProvider.php',
        'Modules/Pos/Providers/PosServiceProvider.php',
        'app/Http/Kernel.php',
        'Modules/Pos/Http/Middleware/PosMiddleware.php',
        'Modules/Pos/Config/config.php',
        'app/Providers/AppServiceProvider.php',
        'Modules/Pos/Routes/api.php',
        'Modules/Pos/Routes/web.php',
        'Modules/Pos/Http/Controllers/PosController.php',
        'app/Http/Middleware/Demo.php',
        'modules_statuses.json',
        'Modules/Pos/module.json',
        'config/app.php',
        'routes/web.php',
    ];

    foreach ($files as $relative) {
        $full = $paths['extracted'] . '/' . $relative;
        @mkdir(dirname($full), 0755, true);
        file_put_contents($full, '<?php');
    }

    $build = new ReflectionMethod(BatchReplacer::class, 'buildFileList');
    $build->setAccessible(true);

    $replacer = new BatchReplacer($manager);
    $build->invoke($replacer, $paths['extracted']);

    $order = array_flip($replacer->getFileList());

    // Ordinary classes first
    expect($order['Modules/Pos/Http/Controllers/PosController.php'])
        ->toBeLessThan($order['Modules/Pos/Routes/api.php']);

    // Routes before providers / kernels
    expect($order['Modules/Pos/Routes/api.php'])
        ->toBeLessThan($order['Modules/Pos/Providers/RouteServiceProvider.php'])
        ->and($order['routes/web.php'])
        ->toBeLessThan($order['app/Providers/AppServiceProvider.php']);

    // Middleware before the HTTP kernel that references it
    expect($order['Modules/Pos/Http/Middleware/PosMiddleware.php'])
        ->toBeLessThan($order['app/Http/Kernel.php'])
        ->and($order['app/Http/Middleware/Demo.php'])
        ->toBeLessThan($order['app/Http/Kernel.php']);

    // Config before providers, manifests after providers
    expect($order['Modules/Pos/Config/config.php'])
        ->toBeLessThan($order['Modules/Pos/Providers/RouteServiceProvider.php'])
        ->and($order['Modules/Pos/Providers/RouteServiceProvider.php'])
        ->toBeLessThan($order['modules_statuses.json'])
        ->and($order['app/Providers/AppServiceProvider.php'])
        ->toBeLessThan($order['Modules/Pos/module.json']);
});

it('detects and invalidates a legacy cached list without safe ordering', function () {
    $manager = new UpdateStatusManager();
    $status = $manager->initiate('2.0.0', []);
    $paths = $manager->getPaths();

    file_put_contents($paths['base'] . '/.replacement-file-list.json', json_encode([
        'update_id' => $status['update_id'],
        'built_at' => date('c'),
        'files' => ['Modules/Pos/Providers/RouteServiceProvider.php', 'Modules/Pos/Routes/api.php'],
    ]));

    $replacer = new BatchReplacer($manager);
    $method = new ReflectionMethod(BatchReplacer::class, 'cachedFileListNeedsOrderMigration');
    $method->setAccessible(true);

    expect($method->invoke($replacer))->toBeTrue();

    $load = new ReflectionMethod(BatchReplacer::class, 'loadCachedFileList');
    $load->setAccessible(true);
    expect($load->invoke($replacer))->toBeFalse();
});
