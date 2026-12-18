<?php

declare(strict_types=1);

use Eldinbiz\RubberStamp\Support\BrowserSnapshotManager;

/**
 * Create a tiny valid 1x1 PNG file for snapshot tests.
 */
function writeTestPng(string $path, string $extraSeed = ''): void
{
    $dir = dirname($path);

    if (! is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    // Minimal valid 1x1 transparent PNG + optional trailing comment bytes for distinct SHA-1
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
    file_put_contents($path, (string) $png.$extraSeed);
}

/**
 * Recursively remove a temporary directory.
 */
function removeTempDirectory(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }

    $items = scandir($dir);

    if ($items === false) {
        return;
    }

    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $path = $dir.DIRECTORY_SEPARATOR.$item;

        if (is_dir($path)) {
            removeTempDirectory($path);
        } else {
            @unlink($path);
        }
    }

    @rmdir($dir);
}

beforeEach(function (): void {
    BrowserSnapshotManager::resetTrackingState();
    putenv('RUBBERSTAMP_CAPTURE_END_OF_TEST');
    putenv('RUBBERSTAMP_EMBED_MID_TEST');
});

afterEach(function (): void {
    BrowserSnapshotManager::resetTrackingState();
    putenv('RUBBERSTAMP_CAPTURE_END_OF_TEST');
    putenv('RUBBERSTAMP_EMBED_MID_TEST');
});

test('it detects mid-test screenshots chronologically, archives them, and writes per-test manifests', function (): void {
    $tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rubberstamp_bsm_'.uniqid();
    $screenshotsDir = $tmpBase.DIRECTORY_SEPARATOR.'source';
    $runDir = $tmpBase.DIRECTORY_SEPARATOR.'run';
    mkdir($screenshotsDir, 0755, true);
    mkdir($runDir, 0755, true);

    // Pre-existing file from outside the test should be ignored
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'stale_from_before.png', 'stale');

    $testCase = new class
    {
        public static function getPrintableTestCaseName(): string
        {
            return 'P\Tests\Browser\CheckoutTest';
        }

        public function getPrintableTestCaseMethodName(): string
        {
            return 'completes multi step checkout';
        }
    };

    BrowserSnapshotManager::beginTestCapture($testCase, $screenshotsDir);

    // Simulate mid-test screenshots created during the test
    $firstShot = $screenshotsDir.DIRECTORY_SEPARATOR.'01-cart-summary.png';
    $secondShot = $screenshotsDir.DIRECTORY_SEPARATOR.'02-discount-applied.png';
    writeTestPng($firstShot, 'step1');
    touch($firstShot, time() - 5);
    writeTestPng($secondShot, 'step2');
    touch($secondShot, time() - 1);

    // Excluded Pest internal directories must be ignored
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'ImageDiffView'.DIRECTORY_SEPARATOR.'diff.png', 'diff');
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'Sliders'.DIRECTORY_SEPARATOR.'slider.png', 'slider');

    $entries = BrowserSnapshotManager::finalizeTestCapture($testCase, $screenshotsDir, $runDir);

    expect($entries)->toHaveCount(2)
        ->and($entries[0]['kind'])->toBe('mid_test')
        ->and($entries[0]['label'])->toBe('01-cart-summary')
        ->and($entries[1]['kind'])->toBe('mid_test')
        ->and($entries[1]['label'])->toBe('02-discount-applied')
        ->and($entries[0]['sequence'])->toBeLessThan($entries[1]['sequence']);

    $archivedDir = $runDir.DIRECTORY_SEPARATOR.'Tests-Browser-CheckoutTest';
    expect(is_file($archivedDir.DIRECTORY_SEPARATOR.$entries[0]['file_name']))->toBeTrue()
        ->and(is_file($archivedDir.DIRECTORY_SEPARATOR.$entries[1]['file_name']))->toBeTrue()
        ->and(file_exists($archivedDir.DIRECTORY_SEPARATOR.'stale_from_before.png'))->toBeFalse();

    $manifestFiles = glob($runDir.DIRECTORY_SEPARATOR.'.rubberstamp-captures'.DIRECTORY_SEPARATOR.'*.json');
    expect($manifestFiles)->toBeArray()->toHaveCount(1);

    $manifest = json_decode((string) file_get_contents((string) $manifestFiles[0]), true);
    expect($manifest)->toBeArray()
        ->and($manifest['sub_dir'])->toBe('Tests-Browser-CheckoutTest')
        ->and($manifest['test_case'])->toBe('completes multi step checkout')
        ->and($manifest['screenshots'])->toHaveCount(2);

    removeTempDirectory($tmpBase);
});

test('it isolates reused mid-test filenames across consecutive tests without overwriting', function (): void {
    $tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rubberstamp_collision_'.uniqid();
    $screenshotsDir = $tmpBase.DIRECTORY_SEPARATOR.'source';
    $runDir = $tmpBase.DIRECTORY_SEPARATOR.'run';
    mkdir($screenshotsDir, 0755, true);
    mkdir($runDir, 0755, true);

    $firstTest = new class
    {
        public static function getPrintableTestCaseName(): string
        {
            return 'P\Tests\Browser\AuthTest';
        }

        public function getPrintableTestCaseMethodName(): string
        {
            return 'user logs in';
        }
    };

    $secondTest = new class
    {
        public static function getPrintableTestCaseName(): string
        {
            return 'P\Tests\Browser\AuthTest';
        }

        public function getPrintableTestCaseMethodName(): string
        {
            return 'user resets password';
        }
    };

    BrowserSnapshotManager::beginTestCapture($firstTest, $screenshotsDir);
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'step-1.png', 'first-test-bytes');
    $firstEntries = BrowserSnapshotManager::finalizeTestCapture($firstTest, $screenshotsDir, $runDir);

    BrowserSnapshotManager::beginTestCapture($secondTest, $screenshotsDir);
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'step-1.png', 'second-test-bytes');
    $secondEntries = BrowserSnapshotManager::finalizeTestCapture($secondTest, $screenshotsDir, $runDir);

    expect($firstEntries)->toHaveCount(1)
        ->and($secondEntries)->toHaveCount(1)
        ->and($firstEntries[0]['file_name'])->not->toBe($secondEntries[0]['file_name']);

    $subDir = $runDir.DIRECTORY_SEPARATOR.'Tests-Browser-AuthTest';
    expect(file_get_contents($subDir.DIRECTORY_SEPARATOR.$firstEntries[0]['file_name']))->toContain('first-test-bytes')
        ->and(file_get_contents($subDir.DIRECTORY_SEPARATOR.$secondEntries[0]['file_name']))->toContain('second-test-bytes');

    removeTempDirectory($tmpBase);
});

test('it labels unnamed default pest mid-test screenshots cleanly', function (): void {
    $tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rubberstamp_default_label_'.uniqid();
    $screenshotsDir = $tmpBase.DIRECTORY_SEPARATOR.'source';
    $runDir = $tmpBase.DIRECTORY_SEPARATOR.'run';
    mkdir($screenshotsDir, 0755, true);
    mkdir($runDir, 0755, true);

    $testCase = new class
    {
        public static function getPrintableTestCaseName(): string
        {
            return 'P\Tests\Browser\DashboardTest';
        }

        public function getPrintableTestCaseMethodName(): string
        {
            return 'it renders dashboard widgets';
        }
    };

    BrowserSnapshotManager::beginTestCapture($testCase, $screenshotsDir);
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'it renders dashboard widgets.png', 'default');
    $entries = BrowserSnapshotManager::finalizeTestCapture($testCase, $screenshotsDir, $runDir);

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['label'])->toBe('Mid-Test Snapshot');

    removeTempDirectory($tmpBase);
});

test('it respects capture_end_of_test_snapshot and embed_mid_test_screenshots config toggles', function (): void {
    config([
        'rubberstamp.capture_end_of_test_snapshot' => false,
        'rubberstamp.embed_mid_test_screenshots' => false,
    ]);

    expect(BrowserSnapshotManager::shouldCaptureEndOfTestSnapshot())->toBeFalse()
        ->and(BrowserSnapshotManager::shouldEmbedMidTestScreenshots())->toBeFalse();

    $tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rubberstamp_toggle_'.uniqid();
    $screenshotsDir = $tmpBase.DIRECTORY_SEPARATOR.'source';
    $runDir = $tmpBase.DIRECTORY_SEPARATOR.'run';
    mkdir($screenshotsDir, 0755, true);
    mkdir($runDir, 0755, true);

    $testCase = new class
    {
        public static function getPrintableTestCaseName(): string
        {
            return 'P\Tests\Browser\ToggleTest';
        }

        public function getPrintableTestCaseMethodName(): string
        {
            return 'ignores mid test when disabled';
        }
    };

    BrowserSnapshotManager::beginTestCapture($testCase, $screenshotsDir);
    writeTestPng($screenshotsDir.DIRECTORY_SEPARATOR.'mid-step.png', 'ignored');
    $entries = BrowserSnapshotManager::finalizeTestCapture($testCase, $screenshotsDir, $runDir);

    expect($entries)->toBeEmpty()
        ->and(is_dir($runDir.DIRECTORY_SEPARATOR.'.rubberstamp-captures'))->toBeFalse();

    putenv('RUBBERSTAMP_CAPTURE_END_OF_TEST=1');
    putenv('RUBBERSTAMP_EMBED_MID_TEST=1');

    expect(BrowserSnapshotManager::shouldCaptureEndOfTestSnapshot())->toBeTrue()
        ->and(BrowserSnapshotManager::shouldEmbedMidTestScreenshots())->toBeTrue();

    removeTempDirectory($tmpBase);
});
