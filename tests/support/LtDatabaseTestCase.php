<?php

/**
 * Base class for tests that exercise libtables' database behaviour.
 *
 * The engine under test is selected with LT_TEST_ENGINE (sqlite by default).
 * Connection settings for PostgreSQL/MySQL come from the environment first
 * (LT_TEST_{PGSQL,MYSQL}_DSN with optional LT_TEST_*_USER / _PASSWORD —
 * MySQL credentials cannot be carried inside the DSN), then from the
 * optional tests/harness/engines.php file. This makes the same
 * configuration serve the CLI, the browser UI and CI.
 *
 * Each test gets a fresh database: sqlite in-memory, or the dedicated
 * database from the connection settings, re-seeded on every connection from
 * tests/harness/schema-{engine}.sql. Point the DSNs at an empty, dedicated
 * test database — the seed truncates the fixture tables.
 *
 * When no usable driver or connection is available the tests skip with
 * instructions rather than fail.
 */
abstract class LtDatabaseTestCase extends LtUnitTestCase
{
    protected ?PDO $dbh = null;

    /** Engine the current test is running against. */
    protected string $engine = 'sqlite';

    private static ?array $engineConfig = null;

    private static ?string $lastEngineError = null;

    protected function setUp(): void
    {
        parent::setUp();
        $engine = getenv('LT_TEST_ENGINE') ?: 'sqlite';
        if (!in_array($engine, ['sqlite', 'pgsql', 'mysql'], true)) {
            $engine = 'sqlite';
        }
        $this->engine = $engine;
        $this->dbh = $this->createEngineConnection($engine);
        if ($this->dbh === null) {
            $this->markTestSkipped($this->skipReason($engine));
        }
        $GLOBALS['dbh'] = $this->dbh;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['dbh']);
        $this->dbh = null;
        parent::tearDown();
    }

    /** Skip the test on the given engines (e.g. sqlite-only divergences). */
    protected function skipIfEngine(string ...$engines): void
    {
        if (in_array($this->engine, $engines, true)) {
            $this->markTestSkipped("Not applicable for engine '{$this->engine}'");
        }
    }

    /** Run the test only on the given engines. */
    protected function skipUnlessEngine(string ...$engines): void
    {
        if (!in_array($this->engine, $engines, true)) {
            $this->markTestSkipped("Only applicable for engines: " . implode(', ', $engines));
        }
    }

    private function skipReason(string $engine): string
    {
        if (!in_array($engine, PDO::getAvailableDrivers(), true)) {
            $package = ['sqlite' => 'sqlite3', 'pgsql' => 'pgsql', 'mysql' => 'mysql'][$engine];
            return "No PDO {$engine} driver available (sudo apt install php8.3-{$package})";
        }
        if ($engine === 'sqlite') {
            return 'The sqlite in-memory database could not be seeded';
        }
        $settings = $this->engineConnectionSettings($engine);
        if ($settings !== null && self::$lastEngineError !== null) {
            return "The {$engine} connection failed: " . self::$lastEngineError;
        }
        return "No {$engine} connection configured — set LT_TEST_" . strtoupper($engine)
            . "_DSN (with optional _USER/_PASSWORD) or add an entry to tests/harness/engines.php";
    }

    /**
     * Connection settings for an engine: the environment first, then the
     * tests/harness/engines.php file. Returns ['dsn', 'user', 'password']
     * or null when the engine is not configured.
     */
    protected function engineConnectionSettings(string $engine): ?array
    {
        $prefix = 'LT_TEST_' . strtoupper($engine) . '_';
        $dsn = getenv($prefix . 'DSN');
        if ($dsn !== false && $dsn !== '') {
            return [
                'dsn' => $dsn,
                'user' => getenv($prefix . 'USER') ?: '',
                'password' => getenv($prefix . 'PASSWORD') ?: '',
            ];
        }
        if (self::$engineConfig === null) {
            $file = LT_HARNESS_DIR . '/engines.php';
            self::$engineConfig = is_file($file) ? (array) (require $file) : [];
        }
        $entry = self::$engineConfig[$engine] ?? null;
        if (is_string($entry) && $entry !== '') {
            return ['dsn' => $entry, 'user' => '', 'password' => ''];
        }
        if (is_array($entry) && !empty($entry['dsn'])) {
            return [
                'dsn' => (string) $entry['dsn'],
                'user' => (string) ($entry['user'] ?? ''),
                'password' => (string) ($entry['password'] ?? ''),
            ];
        }
        return null;
    }

    protected function createEngineConnection(string $engine): ?PDO
    {
        switch ($engine) {
            case 'sqlite':
                if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
                    return null;
                }
                $pdo = new PDO('sqlite::memory:');
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
                $schema = (string) file_get_contents(LT_HARNESS_DIR . '/schema-sqlite.sql');
                if ($schema !== '' && $pdo->exec($schema) === false) {
                    return null;
                }
                return $pdo;

            case 'pgsql':
            case 'mysql':
                if (!in_array($engine, PDO::getAvailableDrivers(), true)) {
                    return null;
                }
                $settings = $this->engineConnectionSettings($engine);
                if ($settings === null) {
                    return null;
                }
                self::$lastEngineError = null;
                try {
                    $pdo = new PDO($settings['dsn'], $settings['user'], $settings['password']);
                } catch (PDOException $e) {
                    self::$lastEngineError = $e->getMessage();
                    return null; // unreachable or rejected credentials — skip, not fail
                }
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
                $schema = (string) file_get_contents(LT_HARNESS_DIR . '/schema-' . $engine . '.sql');
                if ($schema !== '' && $pdo->exec($schema) === false) {
                    return null;
                }
                return $pdo;
        }
        return null;
    }
}
