<?php

/**
 * API contract tests, read side: every $_GET['mode'] of libtables-api.php
 * that serves data, plus input validation and $lt_settings features.
 *
 * Each call runs libtables-api.php in a child process (see
 * tests/harness/api-run.php) against the shared sqlite fixture database, so
 * the assertions target the exact JSON that libtables.js consumes.
 */
final class LtApiContractTest extends LtApiTestCase
{
    public function test_getblock_returns_the_block_content(): void
    {
        // Characterisation: getblock needs the block name in 'block' but the
        // generic source check still demands a well-formed 'src'.
        $result = $this->api->call('getblock', ['block' => 'hello', 'src' => 'hello:x']);
        $this->assertSame(0, $result['exit']);
        $this->assertNull($result['json']); // HTML, not JSON
        $this->assertSame('<p>hello world</p>', $result['raw']);
    }

    public function test_getblock_rejects_path_traversal(): void
    {
        $this->assertErrorResponse(
            $this->api->call('getblock', ['block' => '../libtables', 'src' => 'hello:x']),
            'Invalid blockname in mode getblock'
        );
    }

    public function test_getblock_fails_silently_for_missing_blocks(): void
    {
        // Characterisation: a missing block returns an empty 0-exit body,
        // leaving libtables.js to discover the div never appeared.
        $result = $this->api->call('getblock', ['block' => 'no_such_block', 'src' => 'hello:x']);
        $this->assertSame(0, $result['exit']);
        $this->assertSame('', $result['raw']);
    }

    public function test_gettable_returns_the_prepared_table(): void
    {
        $result = $this->api->call('gettable', ['src' => 'apit:accounts']);
        $json = $result['json'];

        $this->assertSame('apit', $json['block']);
        $this->assertSame('accounts', $json['tag']);
        $this->assertSame('Accounts', $json['title']);
        $this->assertSame(['id', 'username', 'realname', 'userlevel', 'active'], $json['headers']);
        $this->assertSame([[1, 'admin', null, 10, 1]], $json['rows']);
        $this->assertSame(
            crc32(json_encode($json['rows'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            $json['crc']
        );

        // Options are normalised server-side: string shorthand becomes a
        // target with required inferred from column nullability, and
        // query-backed edits carry their fetched option list.
        $this->assertSame(['target' => 'account.username', 'required' => true], $json['options']['edit'][1]);
        $this->assertEquals([[0, 'standard'], [10, 'admin']], $json['options']['edit'][3]['list']['items']);
    }

    public function test_gettable_validates_the_source(): void
    {
        $this->assertErrorResponse($this->api->call('gettable', ['src' => 'apit']), 'Invalid source specified');
        $this->assertErrorResponse(
            $this->api->call('gettable', ['src' => 'apit:no_such_tag']),
            'Table no_such_tag not found in block apit'
        );
    }

    public function test_table_modes_only_support_yaml_blocks(): void
    {
        // lt_find_table() only scans .yml files; html/php blocks exist solely
        // for getblock/rendering.
        $this->assertErrorResponse($this->api->call('gettable', ['src' => 'hello:x']), 'Source hello:x not found');
    }

    public function test_refreshtable_reports_nochange_for_a_matching_checksum(): void
    {
        $crc = $this->api->call('gettable', ['src' => 'apit:accounts'])['json']['crc'];
        $result = $this->api->call('refreshtable', ['src' => 'apit:accounts'], ['crc' => $crc]);
        $this->assertSame(['nochange' => 1], $result['json']);
    }

    public function test_refreshtable_returns_fresh_data_for_a_stale_checksum(): void
    {
        $result = $this->api->call('refreshtable', ['src' => 'apit:accounts'], ['crc' => 12345]);
        $this->assertSame([[1, 'admin', null, 10, 1]], $result['json']['rows']);
        $this->assertArrayHasKey('crc', $result['json']);
        $this->assertArrayNotHasKey('nochange', $result['json']);
    }

    public function test_refreshtable_resolves_the_tableaction_sqlcondition(): void
    {
        // lt_query_count() wraps the sqlcondition query in SELECT COUNT(*) ;
        // the option ships as a boolean for the client's button gating.
        $result = $this->api->call('refreshtable', ['src' => 'apisqlcond:t'], ['crc' => 12345]);
        $this->assertSame(
            ['tableaction' => ['sqlcondition' => true]],
            $result['json']['options']
        );
    }

    public function test_refreshtext_returns_the_formatted_query_text(): void
    {
        // sqlite divergence: lt_query_to_string() relies on SELECT rowCount()
        // which pdo_sqlite does not support, so the text is the failure
        // message instead of 'Hello from API text' (see LtQueryFunctionsTest).
        $result = $this->api->call('refreshtext', ['src' => 'apitext:intro']);
        $this->assertSame(
            ['text' => 'Query for lt_query_to_string() did not return any rows'],
            $result['json']
        );
    }

    public function test_selectbox_returns_query_backed_options(): void
    {
        $result = $this->api->call('selectbox', ['src' => 'apit:accounts'], ['col' => 3]);
        $json = $result['json'];
        $this->assertEquals([[0, 'standard'], [10, 'admin']], $json['items']);
        $this->assertArrayHasKey('crc', $json);

        $nochange = $this->api->call('selectbox', ['src' => 'apit:accounts'], ['col' => 3, 'crc' => $json['crc']]);
        $this->assertSame(['nochange' => 1], $nochange['json']);
    }

    public function test_selectbox_reports_missing_edit_options(): void
    {
        $this->assertErrorResponse(
            $this->api->call('selectbox', ['src' => 'apit:accounts'], ['col' => 9]),
            'No edit option found for column 9 in table apit:accounts'
        );
    }

    public function test_selectbox_binds_session_variables_in_the_query(): void
    {
        // End-to-end pin for the get_selectoptions() placeholder fix: named
        // placeholders in select-option queries bind from the session
        // instead of silently returning nothing.
        $result = $this->api->call('selectbox', ['src' => 'apieditsearch:t'], ['col' => 2],
            ['session' => ['searchvar' => 'admin']]);
        $this->assertEquals([[1, 'admin']], $result['json']['items']);
    }

    public function test_editsearch_returns_matching_options(): void
    {
        $result = $this->api->call('editsearch', ['src' => 'apieditsearch:t'], ['col' => 1, 'value' => 'admin']);
        $this->assertEquals([[1, 'admin']], $result['json']['items']);
    }

    public function test_editsearch_reports_too_many_matches(): void
    {
        // LIMIT 26 is fetched; 26 hits are reported as "toomany"
        $db = $this->api->db();
        for ($i = 1; $i <= 26; $i++) {
            $db->exec("INSERT INTO account (username, password) VALUES ('user$i', 'x')");
        }
        $result = $this->api->call('editsearch', ['src' => 'apieditsearch:t'], ['col' => 1, 'value' => 'user']);
        $this->assertSame(['toomany' => 1], $result['json']);
    }

    public function test_getsearch_returns_the_options_of_a_search_field(): void
    {
        $result = $this->api->call('getsearch', ['src' => 'apisearch:find'], ['name' => 'levelchoice', 'param_lvl' => '10']);
        $this->assertEquals([[10, 'admin']], $result['json']['options']);
    }

    public function test_getsearch_fails_silently_for_unknown_fields(): void
    {
        $result = $this->api->call('getsearch', ['src' => 'apisearch:find'], ['name' => 'no_such_field']);
        $this->assertSame([], $result['json']);
    }

    public function test_search_stores_the_filter_and_the_target_table_applies_it(): void
    {
        $search = $this->api->call('search', ['src' => 'apisearch:find'], [
            'fields' => [['name' => 'username', 'value' => 'admin']],
        ]);
        $this->assertSame(['status' => 'ok', 'where' => 'username = :username'], $search['json']);

        // The filter lives in the session and is spliced into the WHERE FALSE
        // query by a subsequent gettable — a cross-request flow.
        $result = $this->api->call('gettable', ['src' => 'apisearch:result']);
        $this->assertSame([[1, 'admin']], $result['json']['rows']);

        $session = $this->api->readSession();
        $this->assertSame('username = :username', $session['search_apisearch_result_where']);
        $this->assertSame(['username' => 'admin'], $session['search_apisearch_result_values']);
    }

    public function test_search_without_fields_clears_the_stored_filter(): void
    {
        $this->api->call('search', ['src' => 'apisearch:find'], [
            'fields' => [['name' => 'username', 'value' => 'admin']],
        ]);
        $result = $this->api->call('search', ['src' => 'apisearch:find'], []);
        $this->assertSame(['status' => 'ok'], $result['json']);

        $cleared = $this->api->call('gettable', ['src' => 'apisearch:result']);
        $this->assertSame([], $cleared['json']['rows']);
        $this->assertArrayNotHasKey('search_apisearch_result_where', $this->api->readSession());
    }

    public function test_search_with_a_limit_reports_the_unfiltered_total(): void
    {
        $this->api->call('search', ['src' => 'apisearch:find'], [
            'fields' => [['name' => 'level', 'value' => '10']],
            'limit' => '1',
        ]);
        $result = $this->api->call('gettable', ['src' => 'apisearch:result']);
        $this->assertSame([[1, 'admin']], $result['json']['rows']);
        $this->assertEquals(1, $result['json']['total']);
    }

    public function test_default_search_fields_are_postgres_only(): void
    {
        // Characterisation: fields without a type keyword build an ILIKE
        // filter, which sqlite (and MySQL) cannot prepare.
        $this->api->db()->exec("UPDATE account SET realname = 'The Boss'");
        $this->api->call('search', ['src' => 'apisearch:find'], [
            'fields' => [['name' => 'realname', 'value' => 'boss']],
        ]);
        $this->assertErrorResponse(
            $this->api->call('gettable', ['src' => 'apisearch:result']),
            'ilike'
        );
    }

    public function test_access_control_gates_every_mode(): void
    {
        $settings = ['access_control' => ['lt_var' => 'userid']];
        $this->assertErrorResponse(
            $this->api->call('gettable', ['src' => 'apit:accounts'], [], ['settings' => $settings]),
            'You are not logged in'
        );

        $result = $this->api->call('gettable', ['src' => 'apit:accounts'], [], [
            'settings' => $settings,
            'session' => ['userid' => 1],
        ]);
        $this->assertSame([[1, 'admin', null, 10, 1]], $result['json']['rows']);
    }

    public function test_sql_errors_crash_the_api_under_exception_errmode(): void
    {
        // Divergence worth pinning: on PHP builds where PDO defaults to
        // ERRMODE_EXCEPTION (as on this machine), SQL errors escape the
        // fatalerr() machinery and crash the request with no JSON body.
        $result = $this->api->call('insertrow', ['src' => 'apit:accounts'], [
            'account:username' => 'admin',
            'account:realname' => 'x',
            'account:password' => 'x',
        ], ['errmode_exception' => true]);

        $this->assertFatalExit($result, 'UNIQUE constraint failed');
    }

    public function test_error_rewrite_is_never_applied(): void
    {
        // Documents a defect: fatalerr() reads $lt_settings without declaring
        // it global, so error_rewrite silently never applies. A duplicate
        // username insert (the block has no onconflict) triggers the raw
        // UNIQUE violation.
        $settings = ['error_rewrite' => ['UNIQUE constraint failed' => 'That name is taken']];
        $result = $this->api->call('insertrow', ['src' => 'apit:accounts'], [
            'account:username' => 'admin',
            'account:realname' => 'x',
            'account:password' => 'x',
        ], ['settings' => $settings]);

        $this->assertErrorResponse($result, 'UNIQUE constraint failed');
        $this->assertStringNotContainsString('That name is taken', (string) $result['json']['error']);
        $this->assertArrayNotHasKey('details', $result['json']);
    }

    public function test_excelexport_requires_the_vendored_xlsxwriter(): void
    {
        if (is_file(dirname(LT_TESTS_ROOT) . '/3rdparty/xlsxwriter.class.php')) {
            $this->markTestSkipped('XLSXWriter is present; a real export test is warranted');
        }
        // Characterisation: without the vendored library the mode dies with
        // an uncaught "Class not found" error.
        $this->assertFatalExit($this->api->call('excelexport', ['src' => 'apit:accounts']));
    }

    public function test_invalid_requests_fail_closed_with_clear_errors(): void
    {
        $this->assertErrorResponse($this->api->call('', [], []), 'No mode specified');
        $this->assertErrorResponse($this->api->call('bogus', ['src' => 'apit:accounts']), 'Invalid mode specified');
        $this->assertErrorResponse($this->api->call('inlineedit', ['src' => 'apit:accounts']), 'Invalid column id in mode inlineedit');
        $this->assertErrorResponse($this->api->call('deleterow', ['src' => 'apit:accounts']), 'Invalid delete id in mode deleterow');
        $this->assertErrorResponse($this->api->call('action', ['src' => 'apit:accounts'], ['type' => 'nonsense']), 'Invalid type in mode action');
        $this->assertErrorResponse($this->api->call('insertrow', ['src' => 'apit:accounts']), 'No data entered');
    }
}
