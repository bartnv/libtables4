<?php

/*
 * Fixture config.php for the test suite.
 *
 * libtables.php does require('config.php') relative to the current working
 * directory; the test bootstrap (and the API contract runner) chdir() into
 * this directory first. Never put real credentials here — tests never touch
 * a live database.
 *
 * Database-backed tests either manage their own connections through
 * tests/support/LtDatabaseTestCase.php (sqlite in-memory) or, for the API
 * contract tests, share the file-backed database below so state survives
 * between API calls. LT_API_REQUEST is only set by the API runner.
 */

$dbh = null;
if (in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    // The API contract tests share a file-backed sqlite database; its
    // location can be redirected (LT_API_FIXTURE_DB) so that a web server's
    // PHP user does not have to fight over one file with CLI runs.
    $fixtureDb = getenv('LT_API_FIXTURE_DB') ?: (__DIR__ . '/tmp/fixture.sqlite');
    if (!is_dir(dirname($fixtureDb))) {
        @mkdir(dirname($fixtureDb), 0777, true);
    }
    $dbh = new PDO('sqlite:' . $fixtureDb);
    // ERRMODE_SILENT is the mode libtables' own error handling (fatalerr()
    // paths) is written for. On PHP builds where the PDO default is
    // EXCEPTION (as on this machine), SQL errors would crash the API with an
    // uncaught PDOException instead — that divergence is covered by a
    // contract test using the 'errmode_exception' request flag below.
    $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    if (getenv('LT_API_REQUEST')) {
        $request = json_decode((string) file_get_contents((string) getenv('LT_API_REQUEST')), true);
        if (!empty($request['errmode_exception'])) {
            $dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
    }
}

$lt_settings = [
    'blocks_dir' => __DIR__ . '/blocks/',
];

// The API contract runner can inject $lt_settings overrides per request
// (access_control, audit_log, error_rewrite, …) via the request file.
if (getenv('LT_API_REQUEST')) {
    $request = json_decode((string) file_get_contents((string) getenv('LT_API_REQUEST')), true);
    if (!empty($request['settings']) && is_array($request['settings'])) {
        $lt_settings = array_merge($lt_settings, $request['settings']);
    }
}
