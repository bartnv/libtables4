<?php

/**
 * Characterisation tests for lt_tables_from_query(), used to decide which
 * parts of a page need refreshing after a row edit.
 */
final class LtQueryStringsTest extends LtUnitTestCase
{
    public function test_extracts_tables_from_and_join_clauses(): void
    {
        $this->assertSame(['account'], lt_tables_from_query('SELECT * FROM account'));
        $this->assertSame(
            ['account', 'locatie'],
            lt_tables_from_query('SELECT * FROM account JOIN locatie ON account.locatie_id = locatie.id')
        );
        $this->assertSame(
            ['dozen', 'spullen'],
            lt_tables_from_query('SELECT * FROM dozen LEFT JOIN spullen ON spullen.doos_id = dozen.id')
        );
    }

    public function test_table_names_keep_their_written_case(): void
    {
        $this->assertSame(['Account'], lt_tables_from_query('select * from Account'));
    }

    public function test_repeated_tables_are_deduplicated(): void
    {
        $this->assertSame(
            ['account'],
            lt_tables_from_query('SELECT * FROM account JOIN account ON account.id = account.id')
        );
    }

    public function test_subquery_parentheses_are_not_captured(): void
    {
        // The [^(\s]+ capture stops at '(' so subqueries contribute nothing
        // directly; only their inner FROM clauses do. A closing parenthesis
        // is NOT excluded, so the last column of a subquery keeps its ')'.
        $this->assertSame(['account)'], lt_tables_from_query('SELECT * FROM (SELECT id FROM account) AS tmp'));
    }

    public function test_comma_separated_tables_keep_the_trailing_comma(): void
    {
        // Characterisation: the capture includes the comma separating tables
        $this->assertSame(['account,'], lt_tables_from_query('SELECT * FROM account, item'));
    }

    public function test_queries_without_from_or_join_return_no_tables(): void
    {
        $this->assertSame([], lt_tables_from_query('SELECT 1'));
    }
}
