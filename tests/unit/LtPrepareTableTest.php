<?php

/**
 * Characterisation tests for prepare_table(), the shared server-side
 * pre-processing behind mode=gettable, embedded tables and the initial page
 * render. It decides what libtables.js receives for a table div.
 */
final class LtPrepareTableTest extends LtDatabaseTestCase
{
    private function table(array $overrides = []): array
    {
        return array_merge([
            'block' => 'b1',
            'tag' => 't1',
            'title' => 'Accounts',
            'query' => 'SELECT id, username FROM account ORDER BY id',
            'options' => [],
        ], $overrides);
    }

    public function test_plain_query_tables_carry_rows_title_and_checksum(): void
    {
        $ret = prepare_table($this->table());
        $this->assertSame([[1, 'admin']], $ret['rows']);
        $this->assertSame('b1', $ret['block']);
        $this->assertSame('t1', $ret['tag']);
        $this->assertSame('Accounts', $ret['title']);
        $this->assertSame(
            crc32(json_encode($ret['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            $ret['crc']
        );
        $this->assertSame([], $ret['options']);
    }

    public function test_insert_shaped_tables_expose_the_column_definitions(): void
    {
        // An array 'query' marks an insert form: the columns become the headers
        $ret = prepare_table($this->table([
            'query' => ['account.username' => 'text', 'account.realname' => 'text'],
        ]));
        $this->assertSame(['account.username' => 'text', 'account.realname' => 'text'], $ret['headers']);
        $this->assertSame(-1, $ret['rowcount']);
    }

    public function test_query_errors_are_wrapped_with_title_and_block(): void
    {
        $ret = prepare_table($this->table(['query' => 'SELECT FROM']));
        $this->assertStringStartsWith('Query for table Accounts in block b1 returned error:', $ret['error']);
    }

    public function test_hidden_conditions_report_rowcount_minus_one(): void
    {
        $ret = prepare_table($this->table(['condition' => [false]]));
        $this->assertSame([false, LT_HIDE], $ret['condition']);
        $this->assertSame(-1, $ret['rowcount']);
    }

    public function test_titlequeries_replace_the_static_title(): void
    {
        $ret = prepare_table($this->table(['options' => ['titlequery' => 'SELECT COUNT(*) FROM account']]));
        $this->assertEquals(1, $ret['title']);
    }

    public function test_titles_have_session_params_replaced(): void
    {
        lt_setvar('username', 'admin');
        $ret = prepare_table($this->table(['title' => 'Accounts of :username']));
        $this->assertSame('Accounts of admin', $ret['title']);
    }

    public function test_where_false_tables_use_the_stored_search_filter(): void
    {
        // Search blocks ship a WHERE FALSE query and store the assembled
        // filter in the session under search_<block>_<tag>_where
        $_SESSION['search_b1_t1_where'] = 'active = true';
        $_SESSION['search_b1_t1_values'] = [];
        $ret = prepare_table($this->table(['query' => 'SELECT id FROM account WHERE FALSE']));
        $this->assertSame([[1]], $ret['rows']);
    }

    public function test_where_false_tables_report_the_total_when_limited(): void
    {
        $_SESSION['search_b1_t1_where'] = 'active = true';
        $_SESSION['search_b1_t1_values'] = [];
        $_SESSION['search_b1_limit'] = 1;
        $ret = prepare_table($this->table(['query' => 'SELECT id FROM account WHERE FALSE']));
        $this->assertCount(1, $ret['rows']);
        $this->assertEquals(1, $ret['total']);
    }

    public function test_where_false_tables_fall_back_to_the_plain_query(): void
    {
        // Without stored search state the raw query runs as-is
        $ret = prepare_table($this->table(['query' => 'SELECT id FROM account WHERE FALSE']));
        $this->assertSame([], $ret['rows']);
    }

    public function test_export_nopreview_returns_headers_with_a_rowcount(): void
    {
        // Export previews fetch zero rows but still report the total count
        $ret = prepare_table($this->table(['options' => ['export' => ['nopreview' => true]]]));
        $this->assertSame(['id', 'username'], $ret['headers']);
        $this->assertSame([], $ret['rows']);
        $this->assertEquals(1, $ret['rowcount']);
    }
}
