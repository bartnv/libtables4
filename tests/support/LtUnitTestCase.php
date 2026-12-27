<?php

use PHPUnit\Framework\TestCase;

/**
 * Base class for Libtables unit tests.
 *
 * PHPUnit is configured with backupGlobals="false", so each test gets a clean
 * session, tab id and block globals via setUp()/tearDown() instead. The
 * fixture $lt_settings from the harness config are restored after every test.
 */
abstract class LtUnitTestCase extends TestCase
{
    /** @var list<string> diagnostics captured by silenceDiagnostics() */
    private array $suppressedDiagnostics = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        $GLOBALS['tab'] = 'testtab';
        unset($GLOBALS['basename'], $GLOBALS['block_options']);
        $this->suppressedDiagnostics = [];
        $this->clearErrorLog();
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        unset($GLOBALS['basename'], $GLOBALS['block_options']);
        if (isset($GLOBALS['lt_settings_fixture'])) {
            $GLOBALS['lt_settings'] = $GLOBALS['lt_settings_fixture'];
        }
        parent::tearDown();
    }

    /**
     * Run a callable and return everything it printed. Use for the _lt_*
     * renderers and lt_print_block(), which print directly.
     */
    protected function captureOutput(callable $fn): string
    {
        ob_start();
        try {
            $fn();
            return (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    /**
     * Run a callable with PHP diagnostics (warnings, notices, deprecations)
     * silenced, and return its return value.
     *
     * The fail-closed paths under characterisation emit PHP diagnostics of
     * their own while they fail — an undefined array key, an invalid regex,
     * a YAML scan error, … The tests pin the fail-closed return values and
     * the error_log() messages; these PHP diagnostics are expected noise, so
     * they are silenced here rather than left in the test report.
     *
     * Everything captured stays available through suppressedDiagnostics(),
     * so tests can still pin that the expected diagnostic was emitted.
     * PHPUnit's own error handler is restored afterwards; diagnostics raised
     * outside the silenced window behave as before.
     */
    protected function silenceDiagnostics(callable $fn): mixed
    {
        set_error_handler(function (int $errno, string $errstr): bool {
            $this->suppressedDiagnostics[] = $errstr;
            return true;
        });
        try {
            return $fn();
        } finally {
            restore_error_handler();
        }
    }

    /** Diagnostics captured so far by silenceDiagnostics() in this test. */
    protected function suppressedDiagnostics(): array
    {
        return $this->suppressedDiagnostics;
    }

    /** Assert that a suppressed diagnostic matching $needle was emitted. */
    protected function assertSuppressedDiagnostic(string $needle): void
    {
        $this->assertNotEmpty($this->suppressedDiagnostics, 'No diagnostics were suppressed');
        $this->assertStringContainsString($needle, implode("\n", $this->suppressedDiagnostics));
    }

    /**
     * Route error_log() output to tests/tmp/php-error.log so tests can
     * assert on libtables' diagnostics.
     *
     * PHPUnit points error_log at its own temp file after setUp() runs, so
     * this must be called at the start of any test that asserts on logged
     * messages (an ini_set inside the test method sticks for its duration).
     */
    protected function startErrorCapture(): void
    {
        ini_set('error_log', LT_TMP_DIR . '/php-error.log');
        $this->clearErrorLog();
    }

    /** Remove libtables' error_log output from earlier tests. */
    protected function clearErrorLog(): void
    {
        $file = LT_TMP_DIR . '/php-error.log';
        if (is_file($file)) {
            unlink($file);
        }
    }

    protected function errorLogContents(): string
    {
        $file = LT_TMP_DIR . '/php-error.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }
}
