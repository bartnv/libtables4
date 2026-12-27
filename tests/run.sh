#!/usr/bin/env bash
# Run the Libtables PHP test suite: lint the shipped PHP files, then unit tests.
#
# Usage:
#   tests/run.sh [phpunit arguments…]     single run on the selected engine
#   tests/run.sh --matrix [phpunit args…] one run per configured engine
#
# The database engine under test comes from the LT_TEST_ENGINE environment
# variable (sqlite by default; set to pgsql or mysql once a connection is
# configured — see tests/harness/engines.php). The web UI's engine dropdown
# passes the same variable to its spawned runs.
#
#   tests/run.sh --filter LtConditionTest
#   LT_TEST_ENGINE=pgsql tests/run.sh
#   tests/run.sh --matrix                     # sweep sqlite + configured engines
#   tests/run.sh --matrix --filter LtApiContractTest
#
# --matrix reports a per-engine exit summary and exits non-zero if any
# engine fails. Note that an engine without a working connection yields
# skips rather than failures — check the per-engine output.
set -euo pipefail
cd "$(dirname "$0")/.."

php -l libtables.php > /dev/null
php -l libtables-api.php > /dev/null

# The repository may live on a network mount (e.g. SSHFS), where loading the
# ~400 classes inside the PHPUnit PHAR costs ~25s per invocation. Keep a
# local copy of the PHAR and refresh it whenever the original is newer.
PHAR="${LT_PHPUNIT_PHAR:-${TMPDIR:-/tmp}/lt4-phpunit.phar}"
if [ ! -f "$PHAR" ] || [ tests/bin/phpunit.phar -nt "$PHAR" ]; then
    cp tests/bin/phpunit.phar "$PHAR"
fi

MATRIX=0
if [ "${1:-}" = "--matrix" ]; then
    MATRIX=1
    shift
fi

if [ "$MATRIX" = "1" ]; then
    # Engines under test: sqlite always, plus every engine configured via
    # tests/harness/engines.php or the LT_TEST_*_DSN environment variables.
    engines="sqlite"
    configured="$(php -r 'echo implode(",", array_keys(array_filter((array) (include $argv[1]))));' tests/harness/engines.php 2>/dev/null || true)"
    for engine in ${configured//,/ }; do
        case "$engine" in pgsql|mysql) engines="$engines $engine";; esac
    done
    [ -n "${LT_TEST_PGSQL_DSN:-}" ] && engines="$engines pgsql"
    [ -n "${LT_TEST_MYSQL_DSN:-}" ] && engines="$engines mysql"
    engines="$(printf '%s\n' $engines | awk '!seen[$0]++' | tr '\n' ' ')"

    echo "=== matrix over engines:$engines"
    overall=0
    summary=""
    for engine in $engines; do
        status=0
        echo
        echo "=== engine: $engine ==="
        LT_TEST_ENGINE="$engine" php "$PHAR" -c tests/phpunit.xml "$@" || status=$?
        if [ "$status" = "0" ]; then
            summary="$summary  $engine:OK"
        else
            summary="$summary  $engine:FAILED(exit $status)"
            overall=1
        fi
    done
    echo
    echo "=== matrix summary:$summary ==="
    exit "$overall"
fi

exec php "$PHAR" -c tests/phpunit.xml "$@"
