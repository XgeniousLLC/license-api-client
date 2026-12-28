<?php

use Xgenious\XgApiClient\Services\V2\SystemReadinessChecker;

it('accepts the ZipArchive class name reported by the license server as the zip extension', function () {
    if (!extension_loaded('zip') && !class_exists(ZipArchive::class)) {
        $this->markTestSkipped('zip extension is not loaded');
    }

    $checker = new SystemReadinessChecker();
    $method = new ReflectionMethod(SystemReadinessChecker::class, 'checkExtensions');
    $method->setAccessible(true);

    $result = $method->invoke($checker, ['BCMath', 'ZipArchive']);

    expect($result['status'])->toBe('pass')
        ->and($result['message'])->toBe('All required extensions are enabled.');
});

it('still fails when an actually missing extension is required', function () {
    $checker = new SystemReadinessChecker();
    $method = new ReflectionMethod(SystemReadinessChecker::class, 'checkExtensions');
    $method->setAccessible(true);

    $result = $method->invoke($checker, ['definitely_missing_xg_extension']);

    expect($result['status'])->toBe('fail')
        ->and($result['message'])->toContain('definitely_missing_xg_extension');
});

it('includes step-by-step fix instructions when max_execution_time is too short', function () {
    $previous = ini_get('max_execution_time');
    ini_set('max_execution_time', '30');

    try {
        $checker = new SystemReadinessChecker();
        $method = new ReflectionMethod(SystemReadinessChecker::class, 'checkExecutionTime');
        $method->setAccessible(true);

        $result = $method->invoke($checker);
        $steps = implode(' ', $result['instructions']);

        expect($result['status'])->toBe('fail')
            ->and($result['instructions'])->toBeArray()->not->toBeEmpty()
            ->and($steps)->toContain('max_execution_time = 300')
            ->and($steps)->toContain('herd restart')
            ->and($steps)->toContain('Reload this page');
    } finally {
        ini_set('max_execution_time', (string) $previous);
    }
});
