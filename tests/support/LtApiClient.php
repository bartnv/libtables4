<?php

/**
 * Client-side driver for the Libtables API contract tests.
 *
 * Each call spawns a fresh PHP process running tests/harness/api-run.php
 * with a request file that pins $_GET, $_POST, the initial $_SESSION and
 * optional $lt_settings overrides. Because the API exits through fatalerr()
 * on error paths, everything is communicated through process boundaries:
 *
 *   - stdout           the API's JSON (or HTML for mode=getblock)
 *   - exit code        0 for normal responses (including fatalerr JSON),
 *                      255 for uncaught fatals, 124 when the 15s timeout hit
 *   - stderr           PHP fatal/parse error messages
 *   - log              error_log() output of the call (per session id)
 *   - readSession()    final $_SESSION, dumped by the child at shutdown
 *
 * The database is the file-backed sqlite database from the harness config,
 * so state persists across calls within a test; resetDatabase() rebuilds it.
 */
class LtApiClient
{
    private string $sessionId;
    private string $requestFile;

    /** Scratch directory for request files, logs and session dumps. */
    private static function scratchDir(): string
    {
        return getenv('LT_HARNESS_TMP') ?: (LT_HARNESS_DIR . '/tmp');
    }

    private static function databaseFile(): string
    {
        return getenv('LT_API_FIXTURE_DB') ?: (self::scratchDir() . '/fixture.sqlite');
    }

    public function __construct(?string $sessionId = null)
    {
        $this->sessionId = $sessionId ?? 's' . bin2hex(random_bytes(6));
        if (!is_dir(self::scratchDir())) {
            @mkdir(self::scratchDir(), 0777, true);
        }
        $this->requestFile = self::scratchDir() . '/api-request-' . $this->sessionId . '.json';
    }

    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Run one API request. $options may contain 'session' (initial session
     * variables) and 'settings' ($lt_settings overrides for this call).
     */
    public function call(string $mode, array $get = [], array $post = [], array $options = []): array
    {
        $get += ['mode' => $mode, 'tab' => 'testtab'];
        file_put_contents($this->requestFile, json_encode([
            'session_id' => $this->sessionId,
            'get' => $get,
            'post' => $post,
            'session' => $options['session'] ?? [],
            'settings' => $options['settings'] ?? [],
            'errmode_exception' => !empty($options['errmode_exception']),
        ]));

        $cmd = sprintf(
            'timeout 15 %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(LT_HARNESS_DIR . '/api-run.php'),
            escapeshellarg($this->requestFile)
        );

        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, LT_HARNESS_DIR);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $decoded = json_decode($stdout, true);
        return [
            'json' => json_last_error() === JSON_ERROR_NONE ? $decoded : null,
            'raw' => $stdout,
            'stderr' => $stderr,
            'exit' => $exit,
            'log' => $this->errorLog(),
        ];
    }

    /** The final $_SESSION after the last call (shutdown dump of the child). */
    public function readSession(): array
    {
        $file = self::scratchDir() . '/session-dump-' . $this->sessionId . '.json';
        if (!is_file($file)) {
            return [];
        }
        return json_decode((string) file_get_contents($file), true) ?: [];
    }

    /** error_log() output (including PHP warnings) of the calls so far. */
    public function errorLog(): string
    {
        $file = self::scratchDir() . '/api-error-' . $this->sessionId . '.log';
        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** Parent-side connection to the shared fixture database, for seeding
     *  and verification. Fresh handle per call to avoid cross-process locks. */
    public function db(): PDO
    {
        $pdo = new PDO('sqlite:' . self::databaseFile());
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** Rebuild the shared fixture database from the schema.
     *
     *  The schema file starts with DROP TABLE IF EXISTS statements, so it
     *  also re-applies cleanly when the existing file cannot be deleted
     *  (e.g. created by a different user on a shared webroot). */
    public function resetDatabase(): void
    {
        if (!is_dir(self::scratchDir())) {
            @mkdir(self::scratchDir(), 0777, true);
        }
        $file = self::databaseFile();
        if (is_file($file)) {
            @unlink($file);
        }
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec((string) file_get_contents(LT_HARNESS_DIR . '/schema-sqlite.sql'));
        @chmod($file, 0666);

        foreach ([
            self::scratchDir() . '/api-error-' . $this->sessionId . '.log',
            self::scratchDir() . '/session-dump-' . $this->sessionId . '.json',
        ] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
