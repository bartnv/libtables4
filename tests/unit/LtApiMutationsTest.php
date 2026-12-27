<?php

/**
 * API contract tests, write side: the modes that mutate database state or
 * session state (inlineedit, insertrow, deleterow, action, select, donext).
 */
final class LtApiMutationsTest extends LtApiTestCase
{
    public function test_inlineedit_updates_the_column(): void
    {
        $result = $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 2, 'row' => 1, 'val' => 'Boss']);

        // The response carries the refreshed row and the submitted input
        $this->assertSame('Boss', $result['json']['input']);
        $this->assertSame([1, 'admin', 'Boss', 10, 1], $result['json']['rows'][0]);

        $this->assertSame('Boss', $this->api->db()->query('SELECT realname FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_inlineedit_empty_value_clears_the_column(): void
    {
        $this->api->db()->exec("UPDATE account SET realname = 'Boss' WHERE id = 1");
        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 2, 'row' => 1, 'val' => '']);

        $this->assertNull($this->api->db()->query('SELECT realname FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_inlineedit_checkbox_edits_accept_their_configured_values(): void
    {
        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 4, 'row' => 1, 'val' => 'no']);
        $this->assertSame(0, (int) $this->api->db()->query('SELECT active FROM account WHERE id = 1')->fetchColumn());

        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 4, 'row' => 1, 'val' => 'yes']);
        $this->assertSame(1, (int) $this->api->db()->query('SELECT active FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_inlineedit_sqlfunction_embeds_the_value_in_sql(): void
    {
        // sqlfunction carries a '?' placeholder for the submitted value
        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 5, 'row' => 1, 'val' => '5']);
        $this->assertSame(15, (int) $this->api->db()->query('SELECT userlevel FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_inlineedit_phpfunction_transforms_the_value(): void
    {
        // Documents a latent bug: the phpfunction branch reads the undefined
        // variable $data (the row lookup is commented out), so #-placeholders
        // cannot work and PHP warnings are emitted — but the eval itself runs.
        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 6, 'row' => 1, 'val' => 'boss']);

        $this->assertSame('BOSS', $this->api->db()->query('SELECT realname FROM account WHERE id = 1')->fetchColumn());
        $this->assertStringContainsString('Undefined variable $data', $this->api->errorLog());
    }

    public function test_inlineedit_reports_no_rows_updated(): void
    {
        $this->assertErrorResponse(
            $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 2, 'row' => 999, 'val' => 'x']),
            'No rows updated'
        );
    }

    public function test_inlineedit_upsert_inserts_when_the_update_misses(): void
    {
        // The prefs fixture table has no other NOT NULL columns, so the
        // upsert insert can actually run.
        $result = $this->api->call('inlineedit', ['src' => 'apiupsert:t'], ['col' => 1, 'row' => 999, 'val' => 'hello']);
        $this->assertSame([[999, 'hello']], $result['json']['rows']);

        $row = $this->api->db()->query('SELECT id, value FROM prefs WHERE id = 999')->fetch(PDO::FETCH_NUM);
        $this->assertEquals([999, 'hello'], $row);
    }

    public function test_row_actions_run_sql_and_return_the_pre_action_row(): void
    {
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'row', 'action' => 0, 'row' => 1]);

        // The row is fetched before the action runs: it reflects the old state
        $this->assertSame('admin', $result['json']['row'][1]);
        $this->assertSame('renamed', $this->api->db()->query('SELECT username FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_row_actions_write_tab_scoped_session_variables(): void
    {
        $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'row', 'action' => 0, 'row' => 1]);

        // setvar names are suffixed with the request tab; values are strings,
        // because they pass through str_replace() of the '#N' placeholders
        $session = $this->api->readSession();
        $this->assertSame('10', $session['level:testtab']);
    }

    public function test_row_action_conditions_are_evaluated_serverside(): void
    {
        // arrayCondition() exists only in libtables.js; the server-side
        // re-check uses lt_condition_array(). Action 1's condition (#3 > 0)
        // holds for account 1 (userlevel 10), so the action runs.
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'row', 'action' => 1, 'row' => 1]);
        $this->assertArrayNotHasKey('usererror', $result['json']);
        $this->assertSame('never', $this->api->db()->query('SELECT username FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_failing_row_action_conditions_return_usererror(): void
    {
        // The action's condition[3] is delivered as the usererror message and
        // the runsql is not executed.
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'row', 'action' => 2, 'row' => 1]);
        $this->assertSame('userlevel too low', $result['json']['usererror']);
        $this->assertSame('admin', $this->api->db()->query('SELECT username FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_row_action_regex_conditions_use_bare_patterns(): void
    {
        // Parity with the clientside arrayCondition(): the pattern is a bare
        // JS-style regex, wrapped (with '/' escaped) before preg_match.
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'row', 'action' => 3, 'row' => 1]);
        $this->assertArrayNotHasKey('usererror', $result['json']);
        $this->assertSame('regex-hit', $this->api->db()->query('SELECT realname FROM account WHERE id = 1')->fetchColumn());
    }

    public function test_table_actions_run_sql_and_return_the_output(): void
    {
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'table']);
        $this->assertSame([], $result['json']['row']);
        $this->assertSame('table-ok', $result['json']['output']);
    }

    public function test_table_action_conditions_evaluate_without_row_data(): void
    {
        // The table action's condition is checked with $ret['row'] = [], so
        // #N placeholders are not expanded — only conditions on constant
        // values behave sensibly without :placeholders. The constant
        // condition in the fixture passes and the action runs.
        $result = $this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'table']);
        $this->assertArrayNotHasKey('usererror', $result['json']);
        $this->assertSame('table-ok', $result['json']['output']);
    }

    public function test_table_action_conditions_substitute_params(): void
    {
        // :lt_paramN comes from the base64 addparam payload, other :names
        // from the session. Both are substituted strictly before the
        // condition is evaluated.
        $result = $this->api->call('action', ['src' => 'apiparam:params'], ['type' => 'table', 'params' => base64_encode(json_encode(['admin']))],
            ['session' => ['userlevel' => 'admin']]);
        $this->assertArrayNotHasKey('usererror', $result['json']);
        $this->assertSame('param-ok', $result['json']['output']);
    }

    public function test_table_action_condition_params_are_strict(): void
    {
        // A mismatching parameter denies the action with the configured
        // condition[3] message, and the runsql does not run.
        $result = $this->api->call('action', ['src' => 'apiparam:params'], ['type' => 'table', 'params' => base64_encode(json_encode(['nope']))],
            ['session' => ['userlevel' => 'admin']]);
        $this->assertSame('parameter does not match', $result['json']['usererror']);
        $this->assertArrayNotHasKey('output', $result['json']);
    }

    public function test_table_action_conditions_fail_closed_without_params(): void
    {
        // Unknown :names become the empty string (strict substitution), so a
        // missing addparam payload denies the action instead of passing.
        $result = $this->api->call('action', ['src' => 'apiparam:params'], ['type' => 'table'],
            ['session' => ['userlevel' => 'admin']]);
        $this->assertSame('parameter does not match', $result['json']['usererror']);
    }

    public function test_select_toggles_a_link_table_entry(): void
    {
        $result = $this->api->call('select', ['src' => 'apisel:linked'], ['id' => 1, 'link' => 'true']);
        $this->assertSame(['status' => 'ok'], $result['json']);
        $this->assertSame(
            1,
            (int) $this->api->db()->query('SELECT COUNT(*) FROM account_group WHERE account_id = 1 AND group_id = 1')->fetchColumn()
        );

        $this->api->call('select', ['src' => 'apisel:linked'], ['id' => 1, 'link' => 'false']);
        $this->assertSame(
            0,
            (int) $this->api->db()->query('SELECT COUNT(*) FROM account_group WHERE account_id = 1 AND group_id = 1')->fetchColumn()
        );
    }

    public function test_select_requires_the_selectany_option(): void
    {
        $this->assertErrorResponse(
            $this->api->call('select', ['src' => 'apit:accounts'], ['id' => 1, 'link' => 'true']),
            'No selectany option found for table apit:accounts'
        );
    }

    public function test_insertrow_creates_rows_and_returns_fresh_table_data(): void
    {
        $result = $this->api->call('insertrow', ['src' => 'apit:accounts'], [
            'account:username' => 'bob',
            'account:realname' => 'Bobby',
            'account:password' => 'x',
        ]);

        $this->assertSame(
            ['id', 'username', 'realname', 'userlevel', 'active'],
            $result['json']['headers']
        );
        $this->assertCount(2, $result['json']['rows']);
        $this->assertSame('bob', $result['json']['rows'][1][1]);
        $this->assertArrayHasKey('crc', $result['json']);

        $row = $this->api->db()->query("SELECT username, realname, userlevel FROM account WHERE username = 'bob'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('Bobby', $row['realname']);
        $this->assertEquals(0, $row['userlevel']);
    }

    public function test_insertrow_onconflict_upserts_on_duplicate_keys(): void
    {
        $result = $this->api->call('insertrow', ['src' => 'apiinsert:t'], [
            'account:username' => 'admin',
            'account:password' => 'newpass',
            'account:active' => '1',
        ]);

        // One row, updated password
        $this->assertSame(1, (int) $this->api->db()->query('SELECT COUNT(*) FROM account')->fetchColumn());
        $this->assertSame('newpass', $this->api->db()->query('SELECT password FROM account WHERE id = 1')->fetchColumn());
        $this->assertSame('newpass', $result['json']['rows'][0][2]);
    }

    public function test_insertrow_hidden_fields_must_match_their_configured_value(): void
    {
        $this->api->call('insertrow', ['src' => 'apiinsert:t'], [
            'account:username' => 'bob',
            'account:password' => 'x',
            'account:active' => '1', // matches the hidden field value
        ]);
        $this->assertSame(1, (int) $this->api->db()->query("SELECT active FROM account WHERE username = 'bob'")->fetchColumn());

        $this->assertErrorResponse(
            $this->api->call('insertrow', ['src' => 'apiinsert:t'], [
                'account:username' => 'eve',
                'account:password' => 'x',
                'account:active' => '9', // tampered
            ]),
            'Illegal hidden value override in mode insertrow for table account column active'
        );
    }

    public function test_deleterow_removes_the_row(): void
    {
        $result = $this->api->call('deleterow', ['src' => 'apit:accounts'], ['id' => 1]);
        $this->assertSame('ok', $result['json']['status']);
        $this->assertArrayHasKey('crc', $result['json']);
        $this->assertSame(0, (int) $this->api->db()->query('SELECT COUNT(*) FROM account')->fetchColumn());
    }

    public function test_deleterow_soft_delete_is_a_silent_no_op(): void
    {
        // Documents a defect: the UPDATE statement is built inside a double
        // quoted string that keeps the surrounding quotes of the intended
        // concatenation literal. sqlite parses the garbage as a string
        // literal comparison ("WHERE 'literal' = ?"), which matches no rows —
        // so the soft delete does nothing yet reports success. (The hard
        // delete path is covered by test_deleterow_removes_the_row.)
        $result = $this->api->call('deleterow', ['src' => 'apidelete:t'], ['id' => 1]);
        $this->assertSame(['status' => 'ok'], array_intersect_key($result['json'], ['status' => 1]));

        $row = $this->api->db()->query('SELECT username, active FROM account WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('admin', $row['username']);
        $this->assertSame(1, (int) $row['active']);
    }

    public function test_donext_stores_fields_and_renders_the_next_block(): void
    {
        // Characterisation: the forward path also requires $_POST['prev'],
        // just with any non-'true' value.
        $result = $this->api->call('donext', ['src' => 'apistep:step'], ['prev' => 'false', 'field_color' => 'red']);
        $this->assertSame(
            '<div id="block_hello" class="lt-block">' . "\n" . '<p>hello world</p>' . '</div>' . "\n",
            $result['json']['replace']
        );

        $session = $this->api->readSession();
        $this->assertSame('red', $session['field_color']);
        $this->assertSame('red', $session['chosen']);
    }

    public function test_donext_verifies_the_step_before_advancing(): void
    {
        // Fields are stored BEFORE verification runs; setvar and next are not
        $result = $this->api->call('donext', ['src' => 'apistepfail:step'], ['prev' => 'false', 'field_color' => 'red']);
        $this->assertSame(['error' => 'Step not complete'], $result['json']);

        $session = $this->api->readSession();
        $this->assertSame('red', $session['field_color']);
        $this->assertArrayNotHasKey('chosen', $session);
    }

    public function test_donext_can_step_back(): void
    {
        // The prev branch renders the block with its wrapper (no nowrapper
        // option is passed, unlike the next branch)
        $result = $this->api->call('donext', ['src' => 'apistep:step'], ['prev' => 'true']);
        $this->assertSame(
            '<div id="block_hello" class="lt-block">' . "\n" . '<p>hello world</p>' . '</div>' . "\n",
            $result['json']['replace']
        );
    }

    public function test_audit_log_records_configured_updates(): void
    {
        $settings = ['audit_log' => [
            'table' => 'audit',
            'fields' => ['mode', 'tbl', 'row', 'col', 'oldval', 'newval'],
        ]];
        $this->api->call('inlineedit', ['src' => 'apit:accounts'], ['col' => 2, 'row' => 1, 'val' => 'Boss'], ['settings' => $settings]);

        $row = $this->api->db()->query('SELECT mode, tbl, row, col, newval FROM audit')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('UPDATE', $row['mode']);
        $this->assertSame('account', $row['tbl']);
        $this->assertEquals('1', $row['row']);
        $this->assertSame('realname', $row['col']);
        $this->assertSame('Boss', $row['newval']);
    }

    public function test_addoption_inserts_the_new_option_value(): void
    {
        $result = $this->api->call('addoption', ['src' => 'apiaddopt:t'], ['col' => 1, 'option' => 'hello-option']);
        $this->assertArrayHasKey('insertid', $result['json']);

        $id = (int) $result['json']['insertid'];
        $this->assertSame(
            'hello-option',
            $this->api->db()->query('SELECT value FROM prefs WHERE id = ' . $id)->fetchColumn()
        );
    }
}
