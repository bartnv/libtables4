# PHP test suite

Unit tests for `libtables.php` (the server-side general functions). The
runner is the self-contained PHPUnit PHAR in `bin/`; no Composer is needed.

## Running

```sh
tests/run.sh                 # lint + full unit suite (engine: sqlite by default)
tests/run.sh --filter LtConditionTest
LT_TEST_ENGINE=pgsql tests/run.sh          # run against a configured engine
tests/run.sh --matrix                      # sweep sqlite + every configured engine
tests/run.sh --matrix --filter LtApiContractTest
php tests/bin/phpunit.phar -c tests/phpunit.xml   # directly
```

`LT_TEST_ENGINE` selects the database engine for a single run (see the
engine matrix section below). `--matrix` runs the suite once per engine —
sqlite plus every engine configured via `tests/harness/engines.php` or the
`LT_TEST_*_DSN` variables — and reports a per-engine exit summary,
exiting non-zero if any engine fails.

Requirements: PHP CLI with the `pdo_sqlite` and `yaml` extensions
(`sudo apt install php8.3-sqlite3 php8.3-yaml`). Tests that need a missing
extension **skip** instead of failing, so the suite stays green on minimal
installs.

## Engine matrix (PostgreSQL / MySQL)

By default the suite runs against sqlite (in-memory for units, file-backed
for the API contract tests). To exercise the other engines:

1. Configure a connection — either in `tests/harness/engines.php`:

   ```php
   return [
       'pgsql' => ['dsn' => 'pgsql:dbname=libtables_test', 'user' => '…', 'password' => '…'],
       'mysql' => ['dsn' => 'mysql:dbname=libtables_test', 'user' => '…', 'password' => '…'],
   ];
   ```

   or via the environment (`LT_TEST_PGSQL_DSN`, `LT_TEST_MYSQL_DSN`, with
   optional `LT_TEST_*_USER`/`LT_TEST_*_PASSWORD`) — the environment wins,
   so CI can override without touching the file. MySQL credentials must be
   separate: its DSN cannot carry them (PostgreSQL's can).

2. Select the engine with `LT_TEST_ENGINE=pgsql` or `LT_TEST_ENGINE=mysql`
   (CLI: prefix the command; browser UI: the engine dropdown, which only
   offers configured engines). The web UI passes the selection through the
   child process environment.

Point the DSNs at **empty, dedicated test databases**: every connection
re-seeds them from `tests/harness/schema-{engine}.sql` (idempotent
`CREATE TABLE IF NOT EXISTS` + truncate + fixture insert). The API
contract harness currently always uses sqlite. Expect a handful of
engine-divergence findings on first runs against PostgreSQL/MySQL — the
known ones (SELECT `rowCount()`, PK nullability) are already engine-gated
or engine-aware; anything new is worth pinning per engine.

## Browser UI for the PHP suite

`tests/index.php` runs the suite from the browser and renders a graphical
overview: per-class breakdown with pass/failure/error/skip badges, per-test
timings, failure diffs, and skip reasons (taken from the PHPUnit event
stream, since the JUnit log does not contain them). It shells out to the
same PHAR invocation as `tests/run.sh` and caches results under
`tests/tmp/`.

```sh
php -S localhost:8080 -t .        # from the repository root
# PHP suite:  http://localhost:8080/tests/
# JS suite:   http://localhost:8080/tests/js/index.html
```

* `?run=1&filter=...` triggers a run; the full suite takes ~70s because the
  API contract tests spawn a process per call — use a filter for quick runs.
* Results are cached between runs; the page shows the last run's results
  plus PHPUnit's console output, and a diagnostics line with the resolved
  PHP CLI binary and the exact command (useful when the page runs under a
  web-server SAPI, where PHP's built-in PHP_BINARY points at the server
  binary instead of a CLI — the page probes for a real CLI ≥ 8.3 and
  `$phpCliOverride` at the top of the file overrides the choice).
* When served by a web server, the spawned suite uses host-local scratch
  directories (`LT_HARNESS_TMP`, `LT_API_FIXTURE_DB`, `LT_TESTS_TMP`,
  redirecting the fixture database, session files and logs into the web
  user's temp dir). A CLI run and a web run therefore never fight over the
  same scratch files inside the repository — on a shared webroot they run
  as different users and cannot delete or rewrite each other's files.
  `tests/harness/schema-sqlite.sql` additionally starts with
  `DROP TABLE IF EXISTS`, so a stale fixture file re-applies cleanly.
* Development aid only — never deploy publicly (it executes the test suite
  for anyone who can reach the URL).

Note: if the repository lives on a network filesystem (e.g. SSHFS), loading
the PHPUnit PHAR from there costs ~25s per invocation. `run.sh` and the UI
therefore keep a local copy of the PHAR (refreshed automatically whenever
the original is newer); override the cache location with
`LT_PHPUNIT_PHAR=/path/to/phar`.

## Layout

| Path             | Purpose |
|------------------|---------|
| `bootstrap.php`  | chdir's into `harness/` so libtables' `require('config.php')` loads the fixture config, starts the session, routes `error_log()` to `tmp/php-error.log`, loads `libtables.php` |
| `harness/`       | Fixture application: `config.php` (no credentials), `schema-sqlite.sql`, fixture `blocks/`, `api-run.php` (child-process API entry point) |
| `support/`       | `LtUnitTestCase`, `LtDatabaseTestCase` (sqlite in-memory), `LtApiClient` + `LtApiTestCase` (API contract harness) |
| `unit/`          | The tests; `LtApiContractTest` / `LtApiMutationsTest` cover every API mode |
| `bin/phpunit.phar` | PHPUnit 12 runner |

Note: PHPUnit re-points the `error_log` INI to its own temp file after
`setUp()` runs. Tests that assert on libtables' logged diagnostics therefore
call `startErrorCapture()` at their start; the log lands in
`tmp/php-error.log`.

Diagnostics that the fail-closed code paths emit on their way to failing
(undefined array keys, an invalid regex, a YAML scan error, …) are silenced
with `silenceDiagnostics()` — they are recorded, and the affected tests pin
them via `assertSuppressedDiagnostic()`, so the report stays clean without
losing the coverage.

Output hygiene: any libtables output that reaches the console during a run
is a test-side leak. Tests calling the printing renderers (`lt_print_block`,
`_lt_*`) wrap them in `captureOutput()`; tests whose code paths trigger
`error_log()` call `startErrorCapture()` — including tests that merely
expect a failure (a failed prepare is *logged* by `lt_query_check()` and
friends even when the return value is the thing under test).

## Design notes

* **In-process for units, child process for the API.** The unit tests target
  `libtables.php` only. `libtables-api.php` cannot be included safely
  in-process (its mode switch runs at file level and `fatalerr()` exits), so
  `LtApiClient` spawns a fresh PHP process per API call via
  `harness/api-run.php`: the request file pins `$_GET`/`$_POST`/`$_SESSION`
  and optional `$lt_settings` overrides; stdout carries the API's JSON,
  stderr carries fatals, and shutdown handlers dump the final `$_SESSION`
  and `error_log()` output for the parent to assert on. The API shares a
  file-backed sqlite database, so multi-call flows (search → gettable,
  insertrow → gettable) work within one test.
* **Characterisation tests.** The suite pins *current* behaviour, including
  oddities, so refactors cannot silently change the contract. Notable pinned
  behaviours:
  - Hash (`#0`) conditions are returned unchanged for clientside evaluation
    when no row is available.
  - Param names stop at the first digit (`:x1` binds `x` and keeps `1`);
    uppercase names are never replaced.
  - `lt_tables_from_query()` keeps the comma in comma-separated table lists
    and the closing parenthesis of subqueries (`account)`).
  - **Null values bind via explicit `$params` only**: `lt_bind_params()`
    uses `array_key_exists`, so an explicit null reaches the
    `PDO::PARAM_NULL` branch (previously unreachable — `isset()` rejected
    nulls, making nulls unbindable at all). Session variables still cannot
    hold null: `lt_setvar('x', null)` unsets — the library's idiom for
    clearing variables, relied on by the `lt_id`/`lt_val` lifecycle and the
    logout path — so `lt_isvar()`/`lt_getvar()` keep isset() semantics.
  - **`get_selectoptions()` placeholders bind correctly now**: named
    placeholders (session variables and explicit `$params` entries) are bound
    via `lt_bind_params()`, list-shaped `$params` are bound positionally for
    `?` placeholders (the `editsearch` mode), and `execute()` runs without an
    array — previously `execute($params)` was called with an empty array and
    pdo_sqlite discarded the already-bound values, so `:param` queries
    silently returned nothing.
  - **`prepare_options()` marks unresolvable edit targets as required**
    (fail-open when `lt_col_nullable()` cannot resolve the column).
  - `prepare_options()` strips `phpfunction`/`sqlfunction` before options
    reach the client.
  - **`lt_col_nullable()` means "required", not "nullable" — and the engines
    disagree**: the MySQL/PostgreSQL branches treat a NOT NULL column that
    *has a default* as not required (the function feeds required-field
    inference for inserts), while the sqlite branch only reads the notnull
    flag and ignores defaults. Pinned with a dedicated probe table so the
    assertions do not depend on how `account` was created
    (`LtSchemaIntrospectionTest`).
  - `lt_col_nullable()` on MySQL does not bail out after a failed
    `DESC` on an unknown table — it logs the failure and then iterates over
    the false result, triggering a PHP 8 `foreach() argument` warning
    (still fails closed; the sqlite/pg probes for unknown tables succeed
    with empty result sets, so only MySQL is exposed).
  - `lt_query_count()` is called (in `prepare_options` and the
    `refreshtable` mode) but defined nowhere — documented by
    `LtSchemaIntrospectionTest::test_prepare_options_tableaction_sqlcondition_calls_a_missing_helper()`.
  - `error_rewrite` is never applied: `fatalerr()` reads `$lt_settings`
    without declaring it global (`LtApiContractTest`).
  - Row/table action conditions are re-checked server-side with
    `lt_condition_array()` (`LtApiMutationsTest`); table-action conditions are
    evaluated with an empty row (no `#N` expansion), but their operands get
    strict `:placeholder` substitution — including `:lt_paramN` from the
    addparam payload, which the generic `:name` syntax cannot express because
    names stop at the first digit.
  - Soft deletes (`delete.update`) are a silent no-op that reports success:
    the UPDATE statement's PK column reference is never evaluated because
    the concatenation quotes sit inside a double-quoted string
    (`LtApiMutationsTest`).
  - **The API's error contract depends on the PDO error mode.** On this
    machine PDO defaults to `ERRMODE_EXCEPTION` (not the traditional
    SILENT), so SQL errors escape `fatalerr()` and crash the request with
    no JSON body. The harness pins both behaviours: `ERRMODE_SILENT`
    explicitly in the harness config for the normal contract, and an
    `errmode_exception` request flag for the crash path.
  - `donext` requires `$_POST['prev']` even on the forward path (any
    non-`'true'` value), and renders next/prev blocks with their wrapper
    div — the nowrapper logic only applies to action/insert run blocks.
  - `action` setvar values arrive as strings (they pass through
    `str_replace()` of the `#N` placeholders).
  - **Engine divergences**: `lt_col_nullable()` reports an
    `INTEGER PRIMARY KEY` as nullable on sqlite (PostgreSQL disagrees), and
    pdo_sqlite's `rowCount()` returns 0 for a SELECT that matched rows and
    1 for one that matched nothing — which breaks `lt_query_to_string()`
    (and therefore `_lt_text()`) on sqlite. The affected tests are
    engine-gated: they assert the sqlite reality now and run their
    engine-independent variants on MySQL/PostgreSQL once the engine matrix
    phase enables those connections.
* **No real database.** Unit tests use a per-test sqlite in-memory database
  built from `harness/schema-sqlite.sql`; the API contract tests share a
  file-backed copy of the same schema, rebuilt per test.

## JavaScript unit tests (in-browser QUnit)

`tests/js/index.html` runs QUnit against `libtables.js` in a real browser —
the file is loaded exactly as `index.php` loads it (plain script against
global jQuery), so no module emulation or Node toolchain is involved.

```sh
# Either open tests/js/index.html directly (file:// works), or:
php -S localhost:8080 -t .
# then visit http://localhost:8080/tests/js/index.html
```

* jQuery 3.6.0 and QUnit 2.20.1 (the versions index.php and the original
  `libtables-test.html` use) are vendored under `tests/js/vendor/`, so the
  page runs offline.
* QUnit URL parameters work: `?filter=replaceHashes`, `?notrycatch`, …
* `navigator.language` is read-only and machine-dependent, so tests that
  exercise `tr()`/sum labels override it via `setNavigatorLanguage()`
  (helpers.js) and restore it afterwards.
* libtables.js' document-ready auto-init runs against the page's empty
  document — harmless, and it mirrors the production boot path. The 30s
  refresh timer only acts on `.lt-table` elements, which the QUnit fixture
  resets between tests.

Covered so far (`tests/js/unit/`):

* `helpers.js` — `escape`, `tr`, `generateId`, `replaceHashes`/
  `replaceHashesTable`, including cross-language parity checks against the
  PHP pins and documented divergences (the `arrayCondition` right-hand-side
  bug, the `console.err` typo).
* `conditions.js` — `condition`/`arrayCondition` semantics and divergences.
* `filters.js` — `isFiltered` (regex + comparison-prefix filters) and
  `sortOnColumn` (null ordering, strict ties, string vs numeric compare).
* `sums.js` — `calcSums`/`updateSums` against the fixture DOM.
* `render.js` — `renderTbody` (escaping, showid, pagination, mouseover/
  hidden columns, filters, empty placeholder), `renderHeaders` (sort classes
  and their in-place row sort side effect, page navigation, filter inputs),
  `renderTable` (full grid, condition short-circuits incl. the unimplemented
  LT_DISABLE branch, vertical display, hidetableifempty) and the insert form
  (`renderInsert`/`renderField`/`renderOptions`, incl. the falsy `min: 0`
  quirk).
* `transport.js` — `loadTable`/`refreshTable`/`updateTable`/`updateRow`
  against a synchronous `$.ajax`/`$.post` mock that replays the JSON shapes
  pinned by the PHP API contract tests, asserting both directions of the
  client↔server contract: request URLs and payloads, response handling
  (nochange, changed rows, column-count-change reload, autorefresh off,
  in-progress skip, error paths), the embedded-table no-request path and
  the `tables[...]` cache lifecycle.

* `interactions.js` — the write flows against the mocked transport:
  `checkEdit`/`doEdit` (inlineedit posting, cache/checksum invalidation, the
  synchronous-success/epilogue sequencing, required-value blocking with
  alert, checkbox truevalue/falsevalue mapping), `doInsert` (FormData with
  `table:column` keys, validation failure, hidden fields, `noclear`),
  `doAction` (table/row actions incl. the duplicated `tab` parameter,
  base64 addparam, alert output), `doSelect`, `doDelete` (incl. confirm
  stubbing), `doSearch` (field collection, sessionStorage state, target
  refresh, and the colon-in-target selector hazard), and `doNext` (field
  posting, block replacement, error handling).

Discovered hazards worth noting: an insert-shaped block whose `columns:` is
a mapping (not a list) makes `renderInsert()` loop forever on the client
(`data.headers.length` is undefined for the resulting JSON object);
`loadTable()`'s `removeAttr('embedded')` is a no-op, leaving the embedded
payload in the DOM; and `doSearch()` refreshes its target through
`$('#' + target)`, which silently resolves to nothing for the conventional
`block:tag` ids — the search runs, but the target is never refreshed and
nothing indicates the failure (search blocks need a colon-free wrapper id;
all three pinned in the suite).

Planned next: driving this page headlessly via Playwright (hooking
`QUnit.done`) for CI, and engine-matrix runs of the PHP tiers.

## Extending

* Engine matrix: `LtDatabaseTestCase::createEngineConnection()` already
  accepts `pgsql`/`mysql` — set `LT_TEST_PGSQL_DSN` / `LT_TEST_MYSQL_DSN`
  and it connects and loads the repo-root `db-init-*.sql` scripts. The API
  contract harness can be pointed at another engine the same way (its
  database lives in `harness/config.php`).
* The six engine-gated sqlite skips (SELECT `rowCount()` behaviour) run
  their real assertions on MySQL/PostgreSQL.
* Possible next steps: browser E2E scenarios (Playwright) over the same
  fixture app, and extending the conformance blocks (multi-table inserts
  with `keys`, file/image inserts).
