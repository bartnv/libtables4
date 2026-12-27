<?php

declare(strict_types=1);

/*
 * Browser UI for the PHPUnit test suite — a development aid, NOT part of the
 * application. Never deploy this publicly: it executes the test suite (which
 * spawns processes and writes files) for anyone who can reach it.
 *
 * Usage:
 *     php -S localhost:8080 -t .        # from the repository root
 *     -> http://localhost:8080/tests/
 *
 * Each run shells out to tests/bin/phpunit.phar with --log-junit (the same
 * invocation tests/run.sh performs), then renders the JUnit XML as HTML.
 * The suite is therefore exercised exactly as from the command line, and
 * results are cached in tests/tmp/junit-last.xml until the next run.
 */

$repoRoot = dirname(__DIR__);
$phpunitPhar = $repoRoot . '/tests/bin/phpunit.phar';
$configFile = $repoRoot . '/tests/phpunit.xml';

// The UI keeps its results in a per-context scratch directory: when served
// by a web server, the files under tests/tmp may belong to a different user
// than the CLI runs (and vice versa) on a shared webroot.
$uiScratch = sys_get_temp_dir() . '/lt4-ui';
if (!is_dir($uiScratch)) {
    @mkdir($uiScratch, 0777, true);
    @chmod($uiScratch, 0777);
}
$logFile = $uiScratch . '/junit-last.xml';
$eventsFile = $uiScratch . '/junit-events.txt';

// Under a web-server SAPI (apache, php-fpm, …) PHP's built-in PHP_BINARY
// points at the server binary, which cannot run the PHPUnit PHAR. The page
// therefore probes for a real CLI binary; set this to a concrete path if
// the auto-detection picks nothing suitable on your host.
$phpCliOverride = null;   // e.g. '/usr/bin/php8.3';

$error = null;
$ran = false;
$duration = 0.0;
$exitCode = null;
$consoleOutput = '';

$filter = isset($_GET['filter']) ? trim((string) $_GET['filter']) : '';
if ($filter !== '' && !preg_match('/^[A-Za-z0-9_:.\\-]+$/', $filter)) {
    $error = 'Invalid filter; allowed characters: letters, digits, _ : . -';
    $filter = '';
}

// Engine matrix: sqlite is always available; PostgreSQL/MySQL appear once
// they are configured (environment first, then tests/harness/engines.php —
// the same precedence the connection layer uses).
$engineChoices = ['sqlite' => 'sqlite (in-memory)'];
$engineConfig = [];
if (is_file($repoRoot . '/tests/harness/engines.php')) {
    $engineConfig = (array) (require $repoRoot . '/tests/harness/engines.php');
}
foreach (['pgsql', 'mysql'] as $engineName) {
    $dsn = getenv('LT_TEST_' . strtoupper($engineName) . '_DSN');
    if ($dsn === false || $dsn === '') {
        $entry = $engineConfig[$engineName] ?? null;
        $dsn = is_string($entry) ? $entry : ($entry['dsn'] ?? null);
    }
    if ($dsn) {
        $engineChoices[$engineName] = $engineName;
    }
}
$engine = 'sqlite';
if (isset($_GET['engine']) && isset($engineChoices[$_GET['engine']])) {
    $engine = (string) $_GET['engine'];
}

// Probe whether a candidate binary is a PHP CLI (>= 8.3, matching the PHAR).
function lt_probe_php_cli(string $candidate): bool
{
    $out = @shell_exec(escapeshellarg($candidate) . ' -r ' . escapeshellarg('echo PHP_SAPI . "|" . PHP_VERSION;') . ' 2>&1');
    if (!is_string($out)) {
        return false;
    }
    $parts = explode('|', trim($out));
    return count($parts) === 2 && $parts[0] === 'cli' && version_compare($parts[1], '8.3.0', '>=');
}

$phpCli = null;
if (isset($_GET['run'])) {
    $candidates = [];
    if ($phpCliOverride !== null && $phpCliOverride !== '') {
        $candidates[] = $phpCliOverride;
    }
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
        $candidates[] = PHP_BINARY;
    }
    // Derive CLI names from the SAPI binary (php-fpm8.3 -> php8.3)
    if (PHP_BINARY) {
        if (preg_match('/^(php[a-z0-9.]*?)(?:fpm|cgi|dbg)?$/', basename(PHP_BINARY), $m)) {
            foreach (['/usr/bin/', '/usr/local/bin/', ''] as $prefix) {
                $candidates[] = $prefix . $m[1];
            }
        }
    }
    foreach (['php', 'php8.4', 'php8.3', '/usr/bin/php', '/usr/local/bin/php', '/usr/bin/php8.3', '/usr/local/bin/php8.3'] as $common) {
        $candidates[] = $common;
    }

    foreach (array_unique($candidates) as $candidate) {
        if ($candidate !== '' && lt_probe_php_cli($candidate)) {
            $phpCli = $candidate;
            break;
        }
    }
}

if (isset($_GET['run']) && $phpCli === null) {
    $error = 'Could not locate a PHP CLI binary (>= 8.3) on this host. This page runs under PHP SAPI "'
        . PHP_SAPI . '", whose own binary cannot execute the PHPUnit PHAR. '
        . 'Set $phpCliOverride at the top of tests/index.php, or run the suite from the command line via tests/run.sh.';
} elseif (isset($_GET['run']) && !function_exists('proc_open')) {
    $error = 'proc_open() is not available on this host, so this page cannot run the suite. Use tests/run.sh instead.';
} elseif (isset($_GET['run']) && !is_file($phpunitPhar)) {
    $error = 'PHPUnit PHAR not found at tests/bin/phpunit.phar';
} elseif (isset($_GET['run'])) {
    // Like tests/run.sh: use a local PHAR copy when the repository sits
    // on a slow (network) filesystem — loading the PHAR's classes from
    // an SSHFS mount costs ~25s per invocation.
    $pharCache = getenv('LT_PHPUNIT_PHAR') ?: (sys_get_temp_dir() . '/lt4-phpunit.phar');
    $repoMtime = @filemtime($phpunitPhar) ?: 0;
    if (!is_file($pharCache) || @filemtime($pharCache) < $repoMtime) {
        copy($phpunitPhar, $pharCache);
    }

    // The web server's PHP runs as a different user than a CLI run may
    // have; give the spawned suite its own host-local scratch (fixture
    // database, session files, logs) so the two never fight over files
    // inside the repository.
    $webScratch = sys_get_temp_dir() . '/lt4-web-harness';
    foreach ([$webScratch, $webScratch . '/sessions'] as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
            @chmod($dir, 0777);
        }
    }
    $webTestsTmp = sys_get_temp_dir() . '/lt4-tests-tmp';
    if (!is_dir($webTestsTmp)) {
        @mkdir($webTestsTmp, 0777, true);
        @chmod($webTestsTmp, 0777);
    }

    chdir($repoRoot);
    $cmd = escapeshellarg($phpCli) . ' ' . escapeshellarg($pharCache)
        . ' -c ' . escapeshellarg($configFile)
        . ' --no-progress --no-results'
        . ' --log-junit ' . escapeshellarg($logFile)
        . ' --log-events-text ' . escapeshellarg($eventsFile);
    if ($filter !== '') {
        $cmd .= ' --filter ' . escapeshellarg($filter);
    }

    set_time_limit(0); // the full suite (with its API contract tests) takes ~70s
    $start = microtime(true);
    // Pass the engine selection through the child environment, along with
    // the scratch redirections (replacing the environment wholesale, so the
    // PATH needed by the API harness's `timeout` is kept).
    $childEnv = array_merge(getenv() ?: [], [
        'LT_TEST_ENGINE' => $engine,
        'LT_HARNESS_TMP' => $webScratch,
        'LT_API_FIXTURE_DB' => $webScratch . '/api-fixture.sqlite',
        'LT_TESTS_TMP' => $webTestsTmp,
    ]);
    if (!isset($childEnv['PATH'])) {
        $childEnv['PATH'] = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
    }
    $proc = proc_open($cmd . ' 2>&1', [1 => ['pipe', 'w']], $pipes, $repoRoot, $childEnv);
    if (is_resource($proc)) {
        $consoleOutput = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($proc);
    } else {
        $error = 'Failed to start the PHPUnit process';
    }
    $duration = microtime(true) - $start;
    $ran = true;
}

// PHPUnit's JUnit output writes <skipped/> without a message; the skip
// reasons are only available in the event stream, so they are parsed from
// there (lines of the form "Test Skipped (Class::method)" + reason line).
$skipReasons = [];
if (is_file($eventsFile)) {
    $events = (string) file_get_contents($eventsFile);
    if (preg_match_all('/^Test Skipped \(([^)]+)\)\n(.+)$/m', $events, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $skipReasons[trim($match[1])] = trim($match[2]);
        }
    }
}

// ---- Parse the JUnit XML into a renderable structure --------------------

$suites = [];       // per test class: name, file, counts, testcases
$totals = null;
$xmlTime = null;

if (is_file($logFile)) {
    $xmlTime = date('Y-m-d H:i:s', (int) filemtime($logFile));
    $xml = @simplexml_load_file($logFile);
    if ($xml !== false) {
        $top = $xml->testsuite[0] ?? null;
        if ($top !== null) {
            $totals = [
                'tests' => (int) $top['tests'],
                'assertions' => (int) $top['assertions'],
                'errors' => (int) $top['errors'],
                'failures' => (int) $top['failures'],
                'warnings' => (int) $top['warnings'],
                'skipped' => (int) $top['skipped'],
                'time' => (float) $top['time'],
            ];
        // JUnit nesting: root (config) -> testsuite ("unit") -> per-class
        // suites -> testcases. Collect every suite that holds testcases,
        // at whatever depth it appears.
        $collectSuites = function (SimpleXMLElement $node) use (&$collectSuites, &$suites, &$skipReasons, $repoRoot): void {
            if (count($node->testcase) > 0) {
                $suite = [
                    'name' => (string) $node['name'],
                    'file' => isset($node['file']) ? (string) $node['file'] : '',
                    'time' => (float) $node['time'],
                    'counts' => ['pass' => 0, 'failure' => 0, 'error' => 0, 'skipped' => 0, 'warning' => 0],
                    'cases' => [],
                ];
                foreach ($node->testcase as $case) {
                    $status = 'pass';
                    $message = null;
                    $type = null;
                    foreach ($case->children() as $child) {
                        $tag = $child->getName();
                        if ($tag === 'failure' || $tag === 'error') {
                            $status = $tag;
                            $type = (string) $child['type'];
                            $message = (string) $child;
                            break;
                        }
                        if ($tag === 'skipped' && $status === 'pass') {
                            $status = 'skipped';
                            $message = trim((string) $child);
                            if ($message === '') {
                                $message = $skipReasons[(string) $node['name'] . '::' . (string) $case['name']] ?? null;
                            }
                        }
                        if ($tag === 'warning' && $status === 'pass') {
                            $status = 'warning';
                            $message = trim((string) $child);
                        }
                    }
                    $suite['cases'][] = [
                        'name' => (string) $case['name'],
                        'time' => (float) $case['time'],
                        'status' => $status,
                        'type' => $type,
                        'message' => $message,
                    ];
                    $suite['counts'][$status]++;
                }
                $suites[] = $suite;
            }
            foreach ($node->testsuite as $child) {
                $collectSuites($child);
            }
        };
        $collectSuites($top);
    }
}
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

$badge = [
    'pass' => ['#e7f6e7', '#1d7a1d', 'pass'],
    'failure' => ['#fde8e8', '#b3261e', 'failure'],
    'error' => ['#fde8e8', '#b3261e', 'error'],
    'skipped' => ['#eef1f6', '#5a6577', 'skipped'],
    'warning' => ['#fff4d6', '#8a6d00', 'warning'],
];
$icon = ['pass' => '✔', 'failure' => '✘', 'error' => '✘', 'skipped' => '⤼', 'warning' => '⚠'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Libtables — PHP test suite</title>
<style>
    body { font-family: system-ui, sans-serif; margin: 2rem auto; max-width: 60rem; color: #222; }
    h1 { font-size: 1.4rem; } h2 { font-size: 1.1rem; margin-top: 2rem; }
    table { border-collapse: collapse; } td, th { text-align: left; padding: .2rem .8rem .2rem 0; }
    .badge { display: inline-block; padding: .1rem .5rem; border-radius: .7rem; font-size: .8rem; }
    .case { font-family: ui-monospace, monospace; font-size: .85rem; padding: .15rem 0; }
    details { margin: .4rem 0; } summary { cursor: pointer; }
    pre { background: #f5f5f5; padding: .6rem; overflow-x: auto; font-size: .8rem; }
    .muted { color: #777; } form { margin: 1rem 0; }
    input[type=text] { padding: .3rem; width: 22rem; }
    button { padding: .3rem 1rem; }
    .error { color: #b3261e; font-weight: bold; }
    .summary td { padding-right: 1.5rem; }
</style>
</head>
<body>

<h1>Libtables — PHP test suite</h1>
<p class="muted">
    Development aid. Runs <code>tests/bin/phpunit.phar</code> (the same invocation as
    <code>tests/run.sh</code>) and renders the JUnit results. Never expose this page publicly.
    JavaScript (QUnit) tests run separately: <a href="js/index.html">tests/js/index.html</a>.
</p>

<form method="get">
    <input type="hidden" name="run" value="1">
    <input type="text" name="filter" value="<?= h($filter) ?>" placeholder="PHPUnit --filter, e.g. LtApiContractTest">
    <select name="engine">
        <?php foreach ($engineChoices as $engineValue => $engineLabel): ?>
            <option value="<?= h($engineValue) ?>" <?= $engine === $engineValue ? 'selected' : '' ?>><?= h($engineLabel) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit">Run tests</button>
    <a href="<?= h('?run=1' . ($engine !== 'sqlite' ? '&engine=' . urlencode($engine) : '')) ?>">run full suite</a>
    <span class="muted">· full run takes ~70s (the API contract tests spawn a process per call);
    use a filter for quick runs</span>
</form>

<?php if ($error !== null): ?>
    <p class="error"><?= h($error) ?></p>
<?php endif; ?>

<?php if ($ran): ?>
    <p class="muted">
        Run finished in <?= number_format($duration, 1) ?>s,
        exit code <?= (int) $exitCode ?><?= $filter !== '' ? ', filter: ' . h($filter) : '' ?>,
        engine: <?= h($engine) ?>.
        <span title="Diagnostics in case the invocation fails on this host">
            SAPI <?= h(PHP_SAPI) ?> · CLI binary: <code><?= h($phpCli ?? '(none)') ?></code> ·
            command: <code><?= h($cmd ?? '') ?></code></span>
    </p>
    <?php if ($consoleOutput !== ''): ?>
        <details><summary class="muted">PHPUnit console output</summary>
        <pre><?= h(preg_replace('/\x1b\[[0-9;]*m/', '', $consoleOutput)) ?></pre></details>
    <?php endif; ?>
<?php elseif ($xmlTime !== null): ?>
    <p class="muted">Showing cached results from <?= h($xmlTime) ?>. Press “Run tests” for a fresh run.</p>
<?php endif; ?>

<?php if ($totals !== null): ?>
    <h2>Summary</h2>
    <table class="summary">
        <tr>
            <th>Tests</th><td><?= $totals['tests'] ?></td>
            <th>Assertions</th><td><?= $totals['assertions'] ?></td>
            <th>Failures</th><td><?= $totals['failures'] ?></td>
            <th>Errors</th><td><?= $totals['errors'] ?></td>
            <th>Warnings</th><td><?= $totals['warnings'] ?></td>
            <th>Skipped</th><td><?= $totals['skipped'] ?></td>
            <th>Time</th><td><?= number_format($totals['time'], 2) ?>s</td>
        </tr>
    </table>

    <?php foreach ($suites as $suite): ?>
        <details <?= ($suite['counts']['failure'] + $suite['counts']['error']) > 0 ? 'open' : '' ?>>
            <summary>
                <strong><?= h($suite['name']) ?></strong>
                <span class="muted"><?= h(str_replace($repoRoot . '/', '', $suite['file'])) ?></span>
                <?php foreach ($suite['counts'] as $status => $count): ?>
                    <?php if ($count > 0): ?>
                        <span class="badge" style="background: <?= $badge[$status][0] ?>; color: <?= $badge[$status][1] ?>;">
                            <?= $count ?> <?= $badge[$status][2] ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <span class="muted"><?= number_format($suite['time'], 2) ?>s</span>
            </summary>
            <?php foreach ($suite['cases'] as $case): ?>
                <div class="case">
                    <?= $icon[$case['status']] ?>
                    <?= h($case['name']) ?>
                    <span class="muted"><?= number_format($case['time'], 3) ?>s</span>
                    <?php if ($case['status'] === 'skipped' && $case['message'] !== null && $case['message'] !== ''): ?>
                        — <span class="muted"><?= h($case['message']) ?></span>
                    <?php endif; ?>
                    <?php if ($case['message'] !== null && in_array($case['status'], ['failure', 'error', 'warning'], true)): ?>
                        <pre><?= h(($case['type'] !== null ? $case['type'] . "\n" : '') . $case['message']) ?></pre>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </details>
    <?php endforeach; ?>

<?php elseif ($ran && $consoleOutput !== ''): ?>
    <p class="error">The run produced no JUnit results — see the console output above.</p>
<?php elseif (!$ran): ?>
    <p class="muted">No results yet — press “Run tests”.</p>
<?php endif; ?>

</body>
</html>
