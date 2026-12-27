<?php

/**
 * Characterisation tests for the lt_query*() family against sqlite.
 *
 * Runs only when the sqlite PDO driver is installed (LtDatabaseTestCase
 * skips otherwise). Assertions avoid engine-specific type metadata where it
 * would differ between sqlite/pgsql/mysql.
 */
final class LtQueryFunctionsTest extends LtDatabaseTestCase
{
    public function test_query_returns_headers_rows_types_and_source_tables(): void
    {
        $ret = lt_query('SELECT id, username FROM account ORDER BY id');
        $this->assertSame(['id', 'username'], $ret['headers']);
        $this->assertSame([[1, 'admin']], $ret['rows']);
        $this->assertCount(2, $ret['types']);
        $this->assertSame(['account'], $ret['tables']);
        $this->assertIsInt($ret['querytime']);
    }

    public function test_query_binds_named_params_from_the_params_argument(): void
    {
        $ret = lt_query('SELECT id FROM account WHERE username = :u', 0, ['u' => 'admin']);
        $this->assertSame([[1]], $ret['rows']);
    }

    public function test_query_binds_explicit_null_params_as_sql_null(): void
    {
        // End-to-end pin for the PARAM_NULL branch: an explicit null filters
        // as SQL NULL instead of falling through to the session or throwing.
        $ret = lt_query('SELECT :maybe IS NULL', 0, ['maybe' => null]);
        $this->assertSame([[1]], $ret['rows']);
        $ret = lt_query('SELECT :maybe IS NULL', 0, ['maybe' => 'set']);
        $this->assertSame([[0]], $ret['rows']);
    }

    public function test_query_falls_back_to_session_variables_for_params(): void
    {
        lt_setvar('u', 'admin');
        $ret = lt_query('SELECT id FROM account WHERE username = :u');
        $this->assertSame([[1]], $ret['rows']);
    }

    public function test_query_reports_undefined_params_as_errors(): void
    {
        $ret = lt_query('SELECT id FROM account WHERE username = :u');
        $this->assertSame("Undefined libtables variable 'u' used in query", $ret['error']);
    }

    public function test_query_reports_prepare_failures_as_errors(): void
    {
        $ret = lt_query('SELECT FROM');
        $this->assertArrayHasKey('error', $ret);
    }

    public function test_query_can_look_up_a_single_row_by_id(): void
    {
        $ret = lt_query('SELECT id, username FROM account', 1);
        $this->assertSame([[1, 'admin']], $ret['rows']);
    }

    public function test_query_by_a_missing_id_reports_an_error(): void
    {
        $ret = lt_query('SELECT id, username FROM account', 42);
        $this->assertSame('row id 42 not found', $ret['error']);
    }

    public function test_float_values_come_back_as_numbers(): void
    {
        // lt_query() corrects float columns after fetching because PDO is
        // inconsistent about them; the value must survive as a float either way.
        $ret = lt_query('SELECT price FROM item');
        $this->assertEqualsWithDelta(1.5, $ret['rows'][0][0], 0.0001);
    }

    public function test_query_single_returns_the_first_column(): void
    {
        $this->assertSame('admin', lt_query_single('SELECT username FROM account WHERE id = 1'));
        $this->assertNull(lt_query_single('SELECT username FROM account WHERE id = 999'));
    }

    public function test_query_row_keeps_pdos_default_both_fetch_mode(): void
    {
        // Characterisation: lt_query_row() does not normalise the fetch mode,
        // so rows carry both numeric and string keys.
        $row = lt_query_row('SELECT id, username FROM account WHERE id = 1');
        $this->assertEquals(1, $row[0]);
        $this->assertEquals(1, $row['id']);
        $this->assertSame('admin', $row['username']);
    }

    public function test_query_rows_returns_numerically_indexed_rows(): void
    {
        $this->assertSame([[1, 'admin']], lt_query_rows('SELECT id, username FROM account'));
    }

    public function test_query_check_returns_whether_any_row_was_found(): void
    {
        // lt_query_check() error_logs() prepare failures; route them to the
        // test log instead of the console.
        $this->startErrorCapture();
        $this->assertTrue(lt_query_check('SELECT id FROM account WHERE id = 1'));
        $this->assertFalse(lt_query_check('SELECT id FROM account WHERE id = 999'));
        $this->assertFalse(lt_query_check('SELECT FROM'));
    }

    public function test_update_count_returns_the_number_of_affected_rows(): void
    {
        $this->startErrorCapture();
        $this->assertEquals(1, lt_update_count('UPDATE account SET realname = :rn', ['rn' => 'chief']));
        $this->assertEquals(1, lt_query_single('SELECT COUNT(*) FROM account WHERE realname = :rn', ['rn' => 'chief']));
    }

    public function test_update_count_returns_minus_one_on_failure(): void
    {
        $this->startErrorCapture();
        $this->assertEquals(-1, lt_update_count('UPDATE nosuchtable SET x = 1'));
    }

    public function test_query_foreach_row_calls_the_callback_for_every_row(): void
    {
        $names = [];
        lt_query_foreach_row(
            'SELECT username FROM account ORDER BY id',
            function (array $row) use (&$names) {
                $names[] = $row[0];
            }
        );
        $this->assertSame(['admin'], $names);
    }

    public function test_query_to_string_substitutes_row_placeholders(): void
    {
        // lt_query_to_string() gates on rowCount() for SELECTs, which
        // pdo_sqlite does not support (see the divergence test below); the
        // positive paths need MySQL/PostgreSQL from the engine matrix phase.
        $this->skipIfEngine('sqlite');
        $this->assertSame('admin', lt_query_to_string('SELECT username FROM account WHERE id = 1', '#0'));
        $this->assertSame('User 1: admin', lt_query_to_string('SELECT id, username FROM account WHERE id = 1', 'User #id: #1'));
    }

    public function test_query_to_string_formats_every_row_and_counts_them(): void
    {
        $this->skipIfEngine('sqlite');
        $this->dbh->exec("INSERT INTO account (username, password) VALUES ('bob', 'x')");
        // '##' is the row counter; '#1' the second column ('#0' would show
        // the id). '#id' behaves like '#0'.
        $this->assertSame('1:admin;2:bob;', lt_query_to_string('SELECT id, username FROM account ORDER BY id', '##:#1;'));
        $this->assertSame('admin|bob|', lt_query_to_string('SELECT username FROM account ORDER BY id', '#0|'));
    }

    public function test_query_to_string_resolves_session_variables(): void
    {
        $this->skipIfEngine('sqlite');
        lt_setvar('wanted', 'admin');
        $this->assertSame(
            'admin',
            lt_query_to_string('SELECT username FROM account WHERE username = :wanted', '#0')
        );
    }

    public function test_query_to_string_on_sqlite_is_broken_by_the_rowcount_quirk(): void
    {
        // Engine divergence, pinned: pdo_sqlite rowCount() returns 0 for a
        // SELECT that matched rows and 1 for one that matched nothing.
        // lt_query_to_string() trusts rowCount(), so on sqlite a matching
        // query reports "no rows" while an empty query falls through the
        // guard and returns the empty string. On MySQL/PostgreSQL the first
        // query returns 'admin'.
        $this->skipUnlessEngine('sqlite');
        $this->assertSame(
            'Query for lt_query_to_string() did not return any rows',
            lt_query_to_string('SELECT username FROM account WHERE id = 1', '#0')
        );
        $this->assertSame('', lt_query_to_string('SELECT username FROM account WHERE id = 999', '#0'));
    }

    public function test_query_to_string_reports_empty_results(): void
    {
        $this->skipIfEngine('sqlite');
        $this->assertSame(
            'Query for lt_query_to_string() did not return any rows',
            lt_query_to_string('SELECT username FROM account WHERE id = 999', '#0')
        );
    }

    public function test_query_to_string_reports_sql_errors(): void
    {
        $this->assertStringStartsWith('SQL-error:', lt_query_to_string('SELECT FROM', '#0'));
    }
}
