<?php

/**
 * Base class for the API contract tests: one fresh database per test, one
 * API client (and therefore one stable session id) per test.
 */
abstract class LtApiTestCase extends LtUnitTestCase
{
    protected LtApiClient $api;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new LtApiClient();
        $this->api->resetDatabase();
    }

    /** Assert the call produced a fatalerr() JSON response. */
    protected function assertErrorResponse(array $result, ?string $contains = null): void
    {
        $this->assertIsArray($result['json'], 'API response is not JSON: ' . var_export($result['raw'], true));
        $this->assertArrayHasKey('error', $result['json'], 'API response carries no error: ' . var_export($result['json'], true));
        if ($contains !== null) {
            $this->assertStringContainsString($contains, (string) $result['json']['error']);
        }
    }

    /** Assert the call died with an uncaught PHP error (no JSON at all). */
    protected function assertFatalExit(array $result, ?string $stderrContains = null): void
    {
        $this->assertNotSame(0, $result['exit'], 'Expected a fatal exit, got exit code 0 with: ' . var_export($result['raw'], true));
        $this->assertNull($result['json'], 'Expected no JSON response on a fatal exit');
        if ($stderrContains !== null) {
            $this->assertStringContainsString($stderrContains, $result['stderr']);
        }
    }
}
