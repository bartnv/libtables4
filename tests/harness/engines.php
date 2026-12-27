<?php

/*
 * Connection settings for the engine-matrix tests (PostgreSQL / MySQL).
 *
 * Read by LtDatabaseTestCase. The LT_TEST_PGSQL_DSN / LT_TEST_MYSQL_DSN
 * environment variables (with optional LT_TEST_*_USER / _PASSWORD) take
 * precedence over this file, so CI can override without touching it.
 * Point the DSNs at empty, dedicated test databases: every connection
 * re-seeds them from tests/harness/schema-{engine}.sql.
 *
 * Served over HTTP this file outputs nothing (it only returns data), and
 * the tests directory is protected by .htaccess — keep it that way if you
 * store credentials here.
 *
 * Example:
 *   return [
 *       'pgsql' => ['dsn' => 'pgsql:dbname=libtables_test', 'user' => 'libtables_test', 'password' => '…'],
 *       'mysql' => ['dsn' => 'mysql:dbname=libtables_test', 'user' => 'libtables_test', 'password' => '…'],
 *   ];
 */

return [
    'pgsql' => ['dsn' => 'pgsql:dbname=libtables_test', 'user' => 'libtables_test', 'password' => 'goie5823DNWG'],
    'mysql' => ['dsn' => 'mysql:dbname=libtables_test', 'user' => 'libtables_test', 'password' => 'AnUwLxXrZmr5upej'],
];
