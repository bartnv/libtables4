<?php

/*
 * Child-process entry point for the Libtables API contract tests.
 *
 * libtables-api.php cannot be included in-process: its mode switch runs at
 * file level and error paths exit through fatalerr(). This runner executes
 * one API "request" in a fresh PHP process with fully controlled
 * superglobals, so stdout carries only the API's response.
 *
 * Usage: php api-run.php <request.json>
 *
 * Request shape (JSON):
 *   {
 *     "session_id": "stable id shared across calls of one test",
 *     "get":        {"mode": "gettable", "src": "block:tag", "tab": "tab1"},
 *     "post":       {"crc": "...", "fields": [...]},
 *     "session":    {"userid": 1},                  // merged after start
 *     "settings":   {"access_control": {...}}       // merged into $lt_settings
 *   }
 *
 * Two side channels make state observable from the parent process:
 *   - harness/tmp/session-dump-<sid>.json  final $_SESSION after the call
 *     (written by a shutdown handler, so it also fires on fatalerr/exit)
 *   - harness/tmp/api-error-<sid>.log      error_log() output + PHP warnings
 */

$LT_TMP_DIR = getenv('LT_HARNESS_TMP') ?: (__DIR__ . '/tmp');
if (!is_dir($LT_TMP_DIR)) {
    @mkdir($LT_TMP_DIR, 0777, true);
    @chmod($LT_TMP_DIR, 0777);
}
if (!is_dir($LT_TMP_DIR . '/sessions')) {
    @mkdir($LT_TMP_DIR . '/sessions', 0777, true);
    @chmod($LT_TMP_DIR . '/sessions', 0777);
}
chdir(__DIR__);

$request = json_decode((string) file_get_contents($argv[1]), true) ?: [];
$sid = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($request['session_id'] ?? bin2hex(random_bytes(6))));

putenv('LT_API_REQUEST=' . $argv[1]);
ini_set('error_log', $LT_TMP_DIR . '/api-error-' . $sid . '.log');
ini_set('log_errors', '1');
ini_set('display_errors', 'stderr');
ini_set('session.save_path', $LT_TMP_DIR . '/sessions');

// Make the final session state inspectable, even when the API exits early.
register_shutdown_function(function () use ($sid, $LT_TMP_DIR) {
    @file_put_contents($LT_TMP_DIR . '/session-dump-' . $sid . '.json', json_encode($_SESSION ?: []));
});

session_id($sid);
session_start();
foreach (($request['session'] ?? []) as $key => $value) {
    $_SESSION[$key] = $value;
}

foreach (($request['get'] ?? []) as $key => $value) {
    $_GET[$key] = $value;
}
foreach (($request['post'] ?? []) as $key => $value) {
    $_POST[$key] = $value;
}

// Load the fixture config explicitly and verify it before libtables runs
// (the real application config must never be reachable from tests). The
// call is repeated by libtables.php itself, which is harmless.
require __DIR__ . '/config.php';
if (($lt_settings['blocks_dir'] ?? '') !== __DIR__ . '/blocks/') {
    fwrite(STDERR, "api-run error: the fixture config.php was not loaded; refusing to run\n");
    exit(70);
}

require dirname(__DIR__, 2) . '/libtables-api.php';
