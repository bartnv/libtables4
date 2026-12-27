<?php

/*
 * Bootstrap for the Libtables PHP test suite.
 *
 * Two properties of libtables.php dictate the setup here:
 *
 *   1. It calls require('config.php') relative to the *current working
 *      directory*, so the bootstrap chdir()s into tests/harness/ first and
 *      loads the fixture config from there. This guarantees the real
 *      application config (with live credentials) is never loaded by tests.
 *   2. It starts a PHP session when none is active. The suite starts one
 *      itself with a writable save path, so include behaviour matches a
 *      real request.
 *
 * libtables-api.php cannot be included in-process (its mode switch runs at
 * file level and exits through fatalerr()); API-level coverage arrives with
 * the child-process contract harness. Everything in this suite therefore
 * targets libtables.php.
 */

define('LT_TESTS_ROOT', __DIR__);
define('LT_HARNESS_DIR', LT_TESTS_ROOT . '/harness');
define('LT_TMP_DIR', getenv('LT_TESTS_TMP') ?: (LT_TESTS_ROOT . '/tmp'));

foreach ([LT_TMP_DIR, LT_TMP_DIR . '/sessions', LT_HARNESS_DIR . '/tmp'] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
        @chmod($dir, 0777);
    }
}

// libtables and the tests under test use error_log() for diagnostics; route
// it to a file so test output stays clean and logs become assertable.
ini_set('error_log', LT_TMP_DIR . '/php-error.log');

ini_set('session.save_path', LT_TMP_DIR . '/sessions');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$lt_previous_cwd = getcwd();
chdir(LT_HARNESS_DIR);

// Load the fixture config explicitly and verify it before libtables.php runs:
// if include-path resolution ever picked the real application config, we must
// stop before a database connection is made. config.php holds no functions,
// so libtables.php re-requiring it is harmless.
require LT_HARNESS_DIR . '/config.php';
if (($lt_settings['blocks_dir'] ?? '') !== LT_HARNESS_DIR . '/blocks/') {
    fwrite(STDERR, "Bootstrap error: the fixture tests/harness/config.php was not loaded.\n" .
        "Tests must never run against the real application config or database.\n");
    exit(1);
}
$GLOBALS['lt_settings_fixture'] = $lt_settings;

require_once dirname(LT_TESTS_ROOT) . '/libtables.php';
chdir($lt_previous_cwd);

require_once __DIR__ . '/support/LtUnitTestCase.php';
require_once __DIR__ . '/support/LtDatabaseTestCase.php';
require_once __DIR__ . '/support/LtApiClient.php';
require_once __DIR__ . '/support/LtApiTestCase.php';
