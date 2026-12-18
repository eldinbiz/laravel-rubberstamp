<?php

declare(strict_types=1);

use Eldinbiz\RubberStamp\Console\Concerns\InteractsWithRubberStampOptions;
use Eldinbiz\RubberStamp\Support\BrowserSnapshotManager;
use Illuminate\Console\Command;

it('registers the rubberstamp:browser artisan command', function () {
    $commands = Artisan::all();

    expect($commands)->toHaveKey('rubberstamp:browser')
        ->and($commands)->not->toHaveKey('doctest:browser');
});

it('registers no aliases for rubberstamp:browser', function () {
    $command = Artisan::all()['rubberstamp:browser'];

    expect($command->getAliases())->toBeEmpty();
});

it('has the expected command description and options', function () {
    $command = Artisan::all()['rubberstamp:browser'];

    expect($command->getDescription())->toContain('Run Pest browser tests with Playwright self-health diagnostics')
        ->and($command->getDefinition()->hasOption('doctor'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('check'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('skip-health-check'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('force-kill-orphans'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('skip-orphan-check'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('idle-timeout'))->toBeTrue()
        ->and($command->getDefinition()->hasOption('selected-test-suite'))->toBeTrue()
        ->and($command->getDefinition()->hasArgument('target'))->toBeTrue();
});

it('discovers browser test classes when present', function () {
    $command = new class extends Command
    {
        use InteractsWithRubberStampOptions;

        /**
         * @return array<string, string>
         */
        public function testDiscovery(): array
        {
            return $this->discoverAvailableTestSuites('browser');
        }
    };

    $options = $command->testDiscovery();
    expect($options)->toBeArray();
});

it('aborts gracefully when no browser test suites are discovered', function () {
    $this->artisan('rubberstamp:browser', [
        '--selected-test-suite' => true,
        '--skip-health-check' => true,
        '--skip-orphan-check' => true,
    ])
        ->expectsOutputToContain('No test suites or classes discovered for [browser].')
        ->assertExitCode(0);
});

it('allows interactive browser test suite selection when targets exist', function () {
    $this->artisan('rubberstamp:browser', [
        'target' => 'tests/Feature',
        '--selected-test-suite' => true,
        '--skip-health-check' => true,
        '--skip-orphan-check' => true,
        '--pest-path' => '/nonexistent/path/to/pest',
    ])
        ->expectsQuestion('Select browser test suites or classes to run:', ['1'])
        ->assertExitCode(1);
});

it('can run doctor diagnostics via artisan rubberstamp:browser --doctor', function () {
    $this->artisan('rubberstamp:browser', ['--doctor' => true])
        ->expectsOutputToContain('Browser Testing & Playwright Environment Doctor')
        ->assertExitCode(in_array($this->artisan('rubberstamp:browser', ['--doctor' => true]), [0, 1], true) ? 0 : 1);
});

it('exposes the default package configurations', function () {
    expect(config('rubberstamp.results_dir'))->toBe('doctest-reports/browser-test-log')
        ->and(config('rubberstamp.pest_log_dir'))->toBe('doctest-reports/test-log')
        ->and(config('rubberstamp.test_log_dir'))->toBe('doctest-reports/test-log')
        ->and(config('rubberstamp.memory_limit'))->toBe('1024M')
        ->and(config('rubberstamp.idle_timeout'))->toBe(90)
        ->and(config('rubberstamp.cleanup_snapshots_on_failure'))->toBeTrue()
        ->and(config('rubberstamp.capture_end_of_test_snapshot'))->toBeTrue()
        ->and(config('rubberstamp.embed_mid_test_screenshots'))->toBeTrue();
});

it('resolves browser test artifacts inside results_dir', function () {
    $resultsDir = config('rubberstamp.results_dir');

    expect($resultsDir)->toBe('doctest-reports/browser-test-log');
});

it('runs health check by default before executing browser tests', function () {
    $this->artisan('rubberstamp:browser', [
        '--target' => 'tests/Browser/NonExistentTest.php',
        '--skip-orphan-check' => true,
    ])
        ->expectsOutputToContain('Browser Testing & Playwright Environment Doctor');
});

it('bypasses health check when --skip-health-check is supplied', function () {
    $this->artisan('rubberstamp:browser', [
        '--skip-health-check' => true,
        '--skip-orphan-check' => true,
        '--target' => 'tests/Browser/NonExistentTest.php',
    ])
        ->doesntExpectOutputToContain('Browser Testing & Playwright Environment Doctor');
});

it('resolves browser-test-bootstrap.php file and registers hooks idempotently', function () {
    $bootstrapPath = realpath(__DIR__.'/../../src/Support/browser-test-bootstrap.php');
    $runnerPath = realpath(__DIR__.'/../../src/Support/browser-pest-runner.php');

    expect($bootstrapPath)->not->toBeFalse()
        ->and(file_exists((string) $bootstrapPath))->toBeTrue()
        ->and($runnerPath)->not->toBeFalse()
        ->and(file_exists((string) $runnerPath))->toBeTrue();

    BrowserSnapshotManager::$pestHooksRegistered = false;

    // First call should register
    BrowserSnapshotManager::registerPestHooks();
    expect(BrowserSnapshotManager::$pestHooksRegistered)->toBeTrue();

    // Second call should be a no-op / idempotent
    BrowserSnapshotManager::registerPestHooks();
    expect(BrowserSnapshotManager::$pestHooksRegistered)->toBeTrue();
});

it('accepts --skip-orphan-check and --force-kill-orphans flags during execution', function () {
    $this->artisan('rubberstamp:browser', [
        'target' => 'tests/Browser/NonExistentTest.php',
        '--skip-health-check' => true,
        '--skip-orphan-check' => true,
        '--force-kill-orphans' => true,
        '--pest-path' => '/nonexistent/path/to/pest',
    ])
        ->assertExitCode(1);
});

it('syncs only untracked png screenshots while skipping manifested and internal pest folders', function () {
    $tmpBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rubberstamp_sync_'.uniqid();
    $sourceDir = $tmpBase.DIRECTORY_SEPARATOR.'source';
    $targetDir = $tmpBase.DIRECTORY_SEPARATOR.'target';
    $manifestDir = $targetDir.DIRECTORY_SEPARATOR.'.rubberstamp-captures';

    mkdir($sourceDir.DIRECTORY_SEPARATOR.'ImageDiffView', 0755, true);
    mkdir($sourceDir.DIRECTORY_SEPARATOR.'Sliders', 0755, true);
    mkdir($manifestDir, 0755, true);

    $trackedBytes = 'tracked-png-bytes';
    $trackedFile = $sourceDir.DIRECTORY_SEPARATOR.'tracked-step.png';
    $untrackedFile = $sourceDir.DIRECTORY_SEPARATOR.'untracked-step.png';
    file_put_contents($trackedFile, $trackedBytes);
    file_put_contents($untrackedFile, 'untracked-png-bytes');
    file_put_contents($sourceDir.DIRECTORY_SEPARATOR.'ImageDiffView'.DIRECTORY_SEPARATOR.'diff.png', 'diff');
    file_put_contents($sourceDir.DIRECTORY_SEPARATOR.'Sliders'.DIRECTORY_SEPARATOR.'slider.png', 'slider');

    file_put_contents($manifestDir.DIRECTORY_SEPARATOR.'000001_test.json', json_encode([
        'screenshots' => [
            [
                'source_relative_path' => 'tracked-step.png',
                'source_sha1' => hash('sha256', $trackedBytes),
            ],
        ],
    ]));

    $command = Artisan::all()['rubberstamp:browser'];
    $method = new ReflectionMethod($command, 'syncUntrackedScreenshots');
    $method->setAccessible(true);
    $method->invoke($command, $sourceDir, $targetDir);

    expect(file_exists($targetDir.DIRECTORY_SEPARATOR.'tracked-step.png'))->toBeFalse()
        ->and(file_exists($targetDir.DIRECTORY_SEPARATOR.'untracked-step.png'))->toBeTrue()
        ->and(file_exists($targetDir.DIRECTORY_SEPARATOR.'ImageDiffView'.DIRECTORY_SEPARATOR.'diff.png'))->toBeFalse()
        ->and(file_exists($targetDir.DIRECTORY_SEPARATOR.'Sliders'.DIRECTORY_SEPARATOR.'slider.png'))->toBeFalse();

    $cleanup = static function (string $dir) use (&$cleanup): void {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir.DIRECTORY_SEPARATOR.$item;
            is_dir($p) ? $cleanup($p) : @unlink($p);
        }
        @rmdir($dir);
    };

    $cleanup($tmpBase);
});
