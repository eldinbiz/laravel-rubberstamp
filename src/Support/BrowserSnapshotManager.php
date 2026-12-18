<?php

declare(strict_types=1);

namespace Eldinbiz\RubberStamp\Support;

use FilesystemIterator;
use Pest\Browser\Playwright\Playwright;
use Pest\Browser\Support\Screenshot;
use Pest\TestSuite;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;
use Throwable;

final class BrowserSnapshotManager
{
    public static ?object $activeBrowserPage = null;

    public static bool $pestHooksRegistered = false;

    /**
     * @var array<string, string>
     */
    private static array $preTestBaselines = [];

    /**
     * @var array<string, true>
     */
    private static array $ignoredMirrorPaths = [];

    private static int $captureSequence = 0;

    /**
     * Get the categorized snapshot subdirectory name derived from the test class name.
     */
    public static function getBrowserSnapshotSubdirectory(string $className): string
    {
        return AuditMetadataResolver::formatSnapshotSubdirectory($className);
    }

    /**
     * Reset all internal tracking state (primarily for test isolation).
     */
    public static function resetTrackingState(): void
    {
        self::$activeBrowserPage = null;
        self::$preTestBaselines = [];
        self::$ignoredMirrorPaths = [];
        self::$captureSequence = 0;
    }

    /**
     * Record the baseline state of Pest's screenshots directory before a test runs.
     */
    public static function beginTestCapture(?object $testCase = null, ?string $screenshotsDir = null): void
    {
        $resolvedScreenshotsDir = self::resolvePestScreenshotsDir($screenshotsDir);
        self::$preTestBaselines = self::scanSourceBaselines($resolvedScreenshotsDir);
    }

    /**
     * Finalize capture for a test: archive mid-test screenshots, capture end-of-test snapshot, and write manifest.
     *
     * @return array<int, array{
     *     file_name: string,
     *     relative_path: string,
     *     label: string,
     *     kind: string,
     *     sequence: int,
     *     captured_at: float,
     *     source_relative_path: string|null,
     *     source_sha1: string|null,
     * }>
     */
    public static function finalizeTestCapture(
        ?object $testCase = null,
        ?string $screenshotsDir = null,
        ?string $targetDir = null,
    ): array {
        $resolvedTestCase = self::resolveTestCaseObject($testCase);
        $resolvedScreenshotsDir = self::resolvePestScreenshotsDir($screenshotsDir);
        $runBaseDir = self::resolveRunBaseDir($targetDir, $resolvedScreenshotsDir);

        $className = 'BrowserTest';
        $suiteFile = '';
        $testName = 'test scenario';
        $rawTestName = 'test_case';

        if ($resolvedTestCase !== null) {
            $className = method_exists($resolvedTestCase, 'getPrintableTestCaseName')
                ? $resolvedTestCase::getPrintableTestCaseName()
                : get_class($resolvedTestCase);
            $suiteFile = RealTimeProgressTracker::resolveTestFile($resolvedTestCase);
            $testName = RealTimeProgressTracker::resolveTestName($resolvedTestCase);
            $rawTestName = self::extractRawTestName($resolvedTestCase);
        }

        $subDir = AuditMetadataResolver::formatSnapshotSubdirectory($className);
        $testSlug = self::sanitizeSlug($rawTestName);

        if ($testSlug === '') {
            $testSlug = 'test_case';
        }

        $entries = [];

        if (self::shouldEmbedMidTestScreenshots()) {
            $entries = self::collectMidTestScreenshots(
                $resolvedScreenshotsDir,
                $runBaseDir,
                $subDir,
                $testSlug,
                $rawTestName,
            );
        }

        if (self::shouldCaptureEndOfTestSnapshot()) {
            $finalPath = self::captureActiveSnapshot($resolvedTestCase, $targetDir);

            if ($finalPath !== null && is_file($finalPath)) {
                self::$captureSequence++;
                $entries[] = [
                    'file_name' => basename($finalPath),
                    'relative_path' => $subDir.'/'.basename($finalPath),
                    'label' => 'Final Snapshot',
                    'kind' => 'end_of_test',
                    'sequence' => self::$captureSequence,
                    'captured_at' => microtime(true),
                    'source_relative_path' => null,
                    'source_sha1' => null,
                ];
            }
        } else {
            self::resetActiveBrowserPage();
        }

        if ($entries !== []) {
            self::writeCaptureManifest(
                $runBaseDir,
                $suiteFile !== '' ? $suiteFile : $className,
                $className,
                $subDir,
                $testName,
                $testSlug,
                $entries,
            );
        }

        self::$preTestBaselines = self::scanSourceBaselines($resolvedScreenshotsDir);

        return $entries;
    }

    /**
     * Capture the active snapshot statically (invoked from test hooks or directly).
     */
    public static function captureActiveSnapshot(?object $testCase = null, ?string $targetDir = null): ?string
    {
        if (self::$activeBrowserPage === null) {
            return null;
        }

        try {
            $testCase = self::resolveTestCaseObject($testCase);

            if (! class_exists('Pest\Browser\Api\PendingAwaitablePage')) {
                return null;
            }

            $pendingPageRef = new ReflectionProperty(self::$activeBrowserPage, 'waitablePage');
            $pendingPageRef->setAccessible(true);
            /** @var object|null $waitablePage */
            $waitablePage = $pendingPageRef->getValue(self::$activeBrowserPage);

            if (! is_object($waitablePage) || ! is_a($waitablePage, 'Pest\Browser\Api\AwaitableWebpage')) {
                return null;
            }

            $awaitableRef = new ReflectionProperty($waitablePage, 'page');
            $awaitableRef->setAccessible(true);
            /** @var object $playwrightPage */
            $playwrightPage = $awaitableRef->getValue($waitablePage);

            $method = new ReflectionMethod($playwrightPage, 'screenshotBinary');
            $method->setAccessible(true);
            $binary = $method->invoke($playwrightPage, true);

            if (! is_string($binary) || $binary === '') {
                return null;
            }

            $className = 'BrowserTest';

            if ($testCase !== null) {
                $className = method_exists($testCase, 'getPrintableTestCaseName')
                    ? $testCase::getPrintableTestCaseName()
                    : get_class($testCase);
            }

            $subDir = AuditMetadataResolver::formatSnapshotSubdirectory($className);
            $defaultSnapshotBase = function_exists('base_path') ? base_path('tests/Browser/Screenshots') : 'tests/Browser/Screenshots';
            $targetBaseDir = $targetDir ?? (getenv('BROWSER_SNAPSHOT_DIR') ?: $defaultSnapshotBase);
            $targetFullDir = str_ends_with(str_replace('\\', '/', $targetBaseDir), '/'.$subDir)
                ? $targetBaseDir
                : rtrim($targetBaseDir, '/\\').DIRECTORY_SEPARATOR.$subDir;

            if (! is_dir($targetFullDir)) {
                @mkdir($targetFullDir, 0755, true);
            }

            $rawTestName = $testCase !== null ? self::extractRawTestName($testCase) : 'test_case';
            $testName = self::sanitizeSlug($rawTestName);

            if ($testName === '') {
                $testName = 'test_case';
            }

            $filePath = rtrim($targetFullDir, '/\\').DIRECTORY_SEPARATOR.$testName.'.png';

            $decoded = (string) base64_decode($binary, true);
            file_put_contents($filePath, $decoded);

            $screenshotsBaseDir = self::resolvePestScreenshotsDir();
            $screenshotsFullDir = rtrim($screenshotsBaseDir, '/\\').DIRECTORY_SEPARATOR.$subDir;

            if (! is_dir($screenshotsFullDir)) {
                @mkdir($screenshotsFullDir, 0755, true);
            }

            $mirrorFile = rtrim($screenshotsFullDir, '/\\').DIRECTORY_SEPARATOR.$testName.'.png';
            file_put_contents($mirrorFile, $decoded);
            self::$ignoredMirrorPaths[$subDir.'/'.$testName.'.png'] = true;

            return $filePath;
        } catch (Throwable) {
            return null;
        } finally {
            self::$activeBrowserPage = null;
        }
    }

    /**
     * Register Pest browser hooks for snapshot capturing.
     *
     * Directly binds beforeEach and afterEach hooks on TestRepository without modifying host test files.
     */
    public static function registerPestHooks(): void
    {
        if (self::$pestHooksRegistered) {
            return;
        }

        self::$pestHooksRegistered = true;

        if (class_exists(Playwright::class)) {
            $timeout = 10_000;

            if (function_exists('config')) {
                try {
                    $timeout = (int) config('rubberstamp.browser_timeout', 10_000);
                } catch (Throwable) {
                    $timeout = 10_000;
                }
            }
            Playwright::setTimeout($timeout > 0 ? $timeout : 10_000);
        }

        if (class_exists(TestSuite::class)) {
            try {
                $testSuite = TestSuite::getInstance();
                $rootPath = (string) $testSuite->rootPath;
                $browserDirs = self::resolveHookBrowserDirectories($rootPath);

                $testSuite->tests->use(
                    [],
                    [],
                    $browserDirs,
                    [
                        1 => function (): void {
                            /** @var object $this */
                            BrowserSnapshotManager::beginTestCapture($this);
                            RealTimeProgressTracker::emitStart($this);
                        },
                        2 => function (): void {
                            /** @var object $this */
                            BrowserSnapshotManager::finalizeTestCapture($this);
                            BrowserSnapshotManager::resetActiveBrowserPage();
                            RealTimeProgressTracker::emitEnd($this);
                        },
                    ],
                );
            } catch (Throwable) {
                // Gracefully ignore if TestSuite is not yet initialized
            }
        }
    }

    /**
     * Explicitly reset the active browser page reference.
     */
    public static function resetActiveBrowserPage(): void
    {
        self::$activeBrowserPage = null;
    }

    /**
     * Determine whether an automatic end-of-test snapshot should be captured.
     */
    public static function shouldCaptureEndOfTestSnapshot(): bool
    {
        $envValue = getenv('RUBBERSTAMP_CAPTURE_END_OF_TEST');

        if (is_string($envValue) && $envValue !== '') {
            return filter_var($envValue, FILTER_VALIDATE_BOOLEAN);
        }

        if (function_exists('config')) {
            try {
                return (bool) config('rubberstamp.capture_end_of_test_snapshot', true);
            } catch (Throwable) {
                return true;
            }
        }

        return true;
    }

    /**
     * Determine whether mid-test screenshots should be discovered and embedded.
     */
    public static function shouldEmbedMidTestScreenshots(): bool
    {
        $envValue = getenv('RUBBERSTAMP_EMBED_MID_TEST');

        if (is_string($envValue) && $envValue !== '') {
            return filter_var($envValue, FILTER_VALIDATE_BOOLEAN);
        }

        if (function_exists('config')) {
            try {
                return (bool) config('rubberstamp.embed_mid_test_screenshots', true);
            } catch (Throwable) {
                return true;
            }
        }

        return true;
    }

    /**
     * Resolve browser test directories to bind hooks against.
     *
     * @return array<int, string>
     */
    private static function resolveHookBrowserDirectories(string $rootPath): array
    {
        $candidates = [];
        $rawBrowserDir = $rootPath.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Browser';
        $candidates[] = realpath($rawBrowserDir) ?: $rawBrowserDir;

        $moduleDirs = glob($rootPath.DIRECTORY_SEPARATOR.'app-modules'.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Browser', GLOB_ONLYDIR);

        if (is_array($moduleDirs)) {
            foreach ($moduleDirs as $modDir) {
                $candidates[] = realpath($modDir) ?: $modDir;
            }
        }

        $browserDirs = [];

        foreach ($candidates as $dir) {
            $browserDirs[] = $dir;

            if ('\\' === DIRECTORY_SEPARATOR) {
                $lc = lcfirst($dir);

                if ($lc !== $dir) {
                    $browserDirs[] = $lc;
                }
            }
        }

        return array_values(array_unique($browserDirs));
    }

    /**
     * Resolve the underlying PHPUnit/Pest test case instance.
     */
    private static function resolveTestCaseObject(?object $testCase = null): ?object
    {
        if ($testCase === null && class_exists(TestSuite::class)) {
            try {
                $testCase = TestSuite::getInstance()->test;
            } catch (Throwable) {
                $testCase = null;
            }
        }

        if ($testCase === null && function_exists('test')) {
            try {
                $testCase = test();
            } catch (Throwable) {
                $testCase = null;
            }
        }

        if (is_object($testCase) && property_exists($testCase, 'target') && is_object($testCase->target)) {
            $testCase = $testCase->target;
        }

        return $testCase;
    }

    /**
     * Extract raw printable or PHPUnit method name from a test case object.
     */
    private static function extractRawTestName(object $testCase): string
    {
        if (method_exists($testCase, 'getPrintableTestCaseMethodName') && $testCase->getPrintableTestCaseMethodName() !== '') {
            return (string) $testCase->getPrintableTestCaseMethodName();
        }

        if (method_exists($testCase, 'name') && $testCase->name() !== '') {
            return (string) $testCase->name();
        }

        return 'test_case';
    }

    /**
     * Sanitize a string into a safe filename slug.
     */
    private static function sanitizeSlug(string $value): string
    {
        $cleaned = str_replace('__pest_evaluable_', '', $value);
        $cleaned = (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $cleaned);

        return trim((string) preg_replace('/_+/', '_', $cleaned), '_');
    }

    /**
     * Resolve Pest's default screenshots directory.
     */
    private static function resolvePestScreenshotsDir(?string $override = null): string
    {
        if (is_string($override) && $override !== '') {
            return rtrim($override, '/\\');
        }

        if (class_exists(Screenshot::class)) {
            try {
                return rtrim(Screenshot::dir(), '/\\');
            } catch (Throwable) {
                // Fall back to base_path() below
            }
        }

        $default = function_exists('base_path') ? base_path('tests/Browser/Screenshots') : 'tests/Browser/Screenshots';

        return rtrim($default, '/\\');
    }

    /**
     * Resolve the base run snapshot directory for archiving captured images and manifests.
     */
    private static function resolveRunBaseDir(?string $targetDir, string $fallbackScreenshotsDir): string
    {
        if (is_string($targetDir) && $targetDir !== '') {
            return rtrim($targetDir, '/\\');
        }

        $envDir = getenv('BROWSER_SNAPSHOT_DIR');

        if (is_string($envDir) && $envDir !== '') {
            return rtrim($envDir, '/\\');
        }

        return $fallbackScreenshotsDir;
    }

    /**
     * Scan source screenshots directory for PNG files and return relativePath => sha1 map.
     *
     * @return array<string, string>
     */
    private static function scanSourceBaselines(string $screenshotsDir): array
    {
        $files = self::scanPngFiles($screenshotsDir);
        $baselines = [];

        foreach ($files as $file) {
            $baselines[$file['relative_path']] = $file['sha1'];
        }

        return $baselines;
    }

    /**
     * Discover and archive mid-test PNGs created or updated during the current test.
     *
     * @return array<int, array{
     *     file_name: string,
     *     relative_path: string,
     *     label: string,
     *     kind: string,
     *     sequence: int,
     *     captured_at: float,
     *     source_relative_path: string|null,
     *     source_sha1: string|null,
     * }>
     */
    private static function collectMidTestScreenshots(
        string $screenshotsDir,
        string $runBaseDir,
        string $subDir,
        string $testSlug,
        string $rawTestName,
    ): array {
        $currentFiles = self::scanPngFiles($screenshotsDir);
        $candidates = [];

        foreach ($currentFiles as $file) {
            $rel = $file['relative_path'];
            $sha1 = $file['sha1'];

            if (! isset(self::$preTestBaselines[$rel]) || self::$preTestBaselines[$rel] !== $sha1) {
                $candidates[] = $file;
            }
        }

        if ($candidates === []) {
            return [];
        }

        usort($candidates, static function (array $a, array $b): int {
            $cmp = $a['mtime'] <=> $b['mtime'];

            if ($cmp !== 0) {
                return $cmp;
            }

            return strnatcasecmp($a['relative_path'], $b['relative_path']);
        });

        $targetFullDir = rtrim($runBaseDir, '/\\').DIRECTORY_SEPARATOR.$subDir;

        if (! is_dir($targetFullDir)) {
            @mkdir($targetFullDir, 0755, true);
        }

        $rawTestClean = str_replace('__pest_evaluable_', '', $rawTestName);
        $entries = [];
        $stepNumber = 0;

        foreach ($candidates as $candidate) {
            $stepNumber++;
            self::$captureSequence++;

            $rawStem = pathinfo($candidate['absolute_path'], PATHINFO_FILENAME);
            $stemSlug = self::sanitizeSlug($rawStem);

            if ($stemSlug === '') {
                $stemSlug = 'snapshot';
            }

            $isDefaultPestName = ($rawStem === $rawTestClean)
                || ($stemSlug === $testSlug)
                || ($rawStem === $testSlug);

            $label = $isDefaultPestName ? 'Mid-Test Snapshot' : $rawStem;
            $archivedFileName = self::buildArchivedStepFilename(
                $testSlug,
                $stepNumber,
                $stemSlug,
                $targetFullDir,
                self::$captureSequence,
            );
            $archivedAbsPath = $targetFullDir.DIRECTORY_SEPARATOR.$archivedFileName;

            if (@copy($candidate['absolute_path'], $archivedAbsPath)) {
                $entries[] = [
                    'file_name' => $archivedFileName,
                    'relative_path' => $subDir.'/'.$archivedFileName,
                    'label' => $label,
                    'kind' => 'mid_test',
                    'sequence' => self::$captureSequence,
                    'captured_at' => (float) $candidate['mtime'],
                    'source_relative_path' => $candidate['relative_path'],
                    'source_sha1' => $candidate['sha1'],
                ];
            }
        }

        return $entries;
    }

    /**
     * Scan PNG files under a directory while ignoring RubberStamp mirrors, diff views, and sliders.
     *
     * @return array<int, array{relative_path: string, absolute_path: string, mtime: int, sha1: string}>
     */
    private static function scanPngFiles(string $rootDir): array
    {
        if (! is_dir($rootDir)) {
            return [];
        }

        $normalizedRoot = rtrim(str_replace('\\', '/', $rootDir), '/');
        $results = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if (! $item->isFile()) {
                continue;
            }

            if (strtolower($item->getExtension()) !== 'png') {
                continue;
            }

            $absPath = $item->getPathname();
            $normalizedPath = str_replace('\\', '/', $absPath);
            $relPath = str_starts_with($normalizedPath, $normalizedRoot.'/')
                ? substr($normalizedPath, strlen($normalizedRoot) + 1)
                : $item->getFilename();

            if (
                str_starts_with($relPath, 'ImageDiffView/')
                || str_starts_with($relPath, 'Sliders/')
                || str_starts_with($relPath, '.rubberstamp-captures/')
            ) {
                continue;
            }

            if (isset(self::$ignoredMirrorPaths[$relPath])) {
                continue;
            }

            $sha1 = @hash_file('sha256', $absPath);

            if (! is_string($sha1) || $sha1 === '') {
                continue;
            }

            $mtime = $item->getMTime();

            $results[] = [
                'relative_path' => $relPath,
                'absolute_path' => $absPath,
                'mtime' => $mtime !== false ? $mtime : time(),
                'sha1' => $sha1,
            ];
        }

        return $results;
    }

    /**
     * Build a collision-safe, path-length-safe filename for an archived mid-test screenshot.
     */
    private static function buildArchivedStepFilename(
        string $testSlug,
        int $stepNumber,
        string $stemSlug,
        string $targetFullDir,
        int $sequence,
    ): string {
        $safeTest = self::truncateSlugWithHash($testSlug, 60);
        $safeStem = self::truncateSlugWithHash($stemSlug, 60);
        $stepToken = sprintf('step_%02d', $stepNumber);

        $baseName = "{$safeTest}__{$stepToken}_{$safeStem}";
        $candidate = "{$baseName}.png";

        if (file_exists($targetFullDir.DIRECTORY_SEPARATOR.$candidate)) {
            $candidate = "{$baseName}_{$sequence}.png";
        }

        return $candidate;
    }

    /**
     * Truncate a slug cleanly while appending a short hash to preserve uniqueness.
     */
    private static function truncateSlugWithHash(string $slug, int $maxLength): string
    {
        if (strlen($slug) <= $maxLength) {
            return $slug;
        }

        $hash = substr(hash('sha256', $slug), 0, 6);

        return rtrim(substr($slug, 0, max(1, $maxLength - 7)), '_').'_'.$hash;
    }

    /**
     * Persist per-test screenshot capture metadata into .rubberstamp-captures/.
     *
     * @param  array<int, array{
     *     file_name: string,
     *     relative_path: string,
     *     label: string,
     *     kind: string,
     *     sequence: int,
     *     captured_at: float,
     *     source_relative_path: string|null,
     *     source_sha1: string|null,
     * }>  $entries
     */
    private static function writeCaptureManifest(
        string $runBaseDir,
        string $suite,
        string $suiteClass,
        string $subDir,
        string $testCase,
        string $testSlug,
        array $entries,
    ): void {
        $manifestDir = rtrim($runBaseDir, '/\\').DIRECTORY_SEPARATOR.'.rubberstamp-captures';

        if (! is_dir($manifestDir)) {
            @mkdir($manifestDir, 0755, true);
        }

        $payload = json_encode([
            'suite' => $suite,
            'suite_class' => $suiteClass,
            'sub_dir' => $subDir,
            'test_case' => $testCase,
            'test_slug' => $testSlug,
            'screenshots' => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (! is_string($payload)) {
            return;
        }

        $token = bin2hex(random_bytes(8));
        $manifestFile = $manifestDir.DIRECTORY_SEPARATOR.sprintf('%06d_%s.json', self::$captureSequence, $token);
        @file_put_contents($manifestFile, $payload);
    }
}
