<?php

/**
 * Characterisation tests for schema introspection and option normalisation:
 * lt_col_nullable(), get_selectoptions() and prepare_options().
 */
final class LtSchemaIntrospectionTest extends LtDatabaseTestCase
{
    public function test_col_nullable_reports_column_nullability(): void
    {
        $nullable = lt_col_nullable('account');
        // Stable across engines and fixture shapes: a plain NOT NULL column
        // is required, a plain nullable one is not. (The userlevel/active
        // columns carry defaults, whose treatment differs per engine — those
        // classes are pinned against the dedicated probe table below,
        // because the account table's shape depends on which init script
        // created it.)
        $this->assertFalse($nullable['username']);
        $this->assertFalse($nullable['password']);
        $this->assertTrue($nullable['realname']);
        $this->assertTrue($nullable['lastlogin']);

        $this->dbh->exec('DROP TABLE IF EXISTS lt_probe');
        if ($this->engine === 'mysql') {
            $this->dbh->exec("CREATE TABLE lt_probe (pid INT PRIMARY KEY, req_nodef VARCHAR(64) NOT NULL, req_def VARCHAR(64) NOT NULL DEFAULT 'x', opt_nodef VARCHAR(64), opt_def VARCHAR(64) DEFAULT 'y')");
        } else {
            $this->dbh->exec("CREATE TABLE lt_probe (pid INTEGER PRIMARY KEY, req_nodef TEXT NOT NULL, req_def TEXT NOT NULL DEFAULT 'x', opt_nodef TEXT, opt_def TEXT DEFAULT 'y')");
        }
        try {
            $probe = lt_col_nullable('lt_probe');

            // NOT NULL without a default is required on every engine;
            // nullable columns are never required.
            $this->assertFalse($probe['req_nodef']);
            $this->assertTrue($probe['opt_nodef']);
            $this->assertTrue($probe['opt_def']);

            // Engine divergence in the semantics themselves: the MySQL and
            // PostgreSQL branches treat "has a default" as not required
            // (their real purpose is required-field inference for inserts),
            // while the sqlite branch only looks at the notnull flag and
            // ignores defaults entirely. On sqlite a NOT NULL column with a
            // default is therefore still reported as required.
            if ($this->engine === 'sqlite') {
                $this->assertFalse($probe['req_def']);
            } else {
                $this->assertTrue($probe['req_def']);
            }

            // Engine divergence: sqlite's PRAGMA reports a PRIMARY KEY
            // column as nullable (notnull = 0); PostgreSQL and MySQL report
            // it as NOT NULL.
            if ($this->engine === 'sqlite') {
                $this->assertTrue($probe['pid']);
            } else {
                $this->assertFalse($probe['pid']);
            }
        } finally {
            $this->dbh->exec('DROP TABLE lt_probe');
        }
    }

    public function test_col_nullable_fails_closed_for_unknown_tables(): void
    {
        $this->startErrorCapture();
        // Defect, pinned: on MySQL the unknown-table DESC fails, and
        // lt_col_nullable() logs that failure but does not bail out before
        // iterating over the false result — PHP 8 turns that into a
        // "foreach() argument" warning (silenced and recorded here). The
        // sqlite and pg probes for unknown tables succeed with empty result
        // sets, so the branch is only exposed on MySQL. Either way the
        // function fails closed and returns [].
        $ret = $this->silenceDiagnostics(fn () => lt_col_nullable('nosuchtable'));
        $this->assertSame([], $ret);
        if ($this->engine === 'mysql') {
            $this->assertSuppressedDiagnostic('foreach() argument');
        }
        $this->assertStringContainsString(
            "lt_col_nullable('nosuchtable') failed to produce results",
            $this->errorLogContents()
        );
    }

    public function test_get_selectoptions_returns_items_and_a_checksum(): void
    {
        $ret = get_selectoptions('SELECT id, username FROM account ORDER BY id');
        $this->assertSame([[1, 'admin']], $ret['items']);
        $this->assertSame(
            crc32(json_encode($ret['items'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)),
            $ret['crc']
        );
    }

    public function test_get_selectoptions_reports_query_errors(): void
    {
        $this->assertArrayHasKey('error', get_selectoptions('SELECT nope'));
    }

    public function test_get_selectoptions_binds_session_variables(): void
    {
        // Previously lost: lt_bind_params() bound the session variable, but
        // execute($params) was called with an empty array, and drivers
        // discard previously bound values when execute() receives one.
        lt_setvar('u', 'admin');
        $ret = get_selectoptions('SELECT id FROM account WHERE username = :u');
        $this->assertSame([[1]], $ret['items']);
    }

    public function test_get_selectoptions_binds_explicit_named_params(): void
    {
        // Explicit named params work too, and take precedence over session
        // variables (lt_bind_params() is given the full $params array).
        lt_setvar('u', 'other');
        $ret = get_selectoptions('SELECT id FROM account WHERE username = :u', ['u' => 'admin']);
        $this->assertSame([[1]], $ret['items']);
    }

    public function test_get_selectoptions_binds_positional_params(): void
    {
        // The editsearch mode passes a single positional value for a ?
        // placeholder; it is bound at index 1 and execute() runs without an
        // array so the binding survives.
        $ret = get_selectoptions('SELECT id FROM account WHERE username LIKE ?', ['%dmi%']);
        $this->assertSame([[1]], $ret['items']);
    }

    public function test_get_selectoptions_reports_undefined_named_params(): void
    {
        // Fail-closed: a named placeholder without a session variable (and
        // without an explicit param) still reports an error instead of
        // returning silently empty results.
        $ret = get_selectoptions('SELECT id FROM account WHERE username = :u');
        $this->assertArrayHasKey('error', $ret);
        $this->assertArrayNotHasKey('items', $ret);
    }

    public function test_prepare_options_normalises_edit_targets(): void
    {
        $options = prepare_options([
            'edit' => [
                1 => 'account.username',
                2 => ['target' => 'account.realname', 'phpfunction' => 'strtoupper(?)'],
                3 => ['target' => 'account.userlevel', 'query' => "SELECT 0 AS id, 'zero' AS name"],
            ],
        ]);

        // String shorthand becomes a target array; username is NOT NULL so it
        // is inferred as required
        $this->assertSame(['target' => 'account.username', 'required' => true], $options['edit'][1]);

        // phpfunction/sqlfunction keys are stripped so they never reach the client
        $edit2 = $options['edit'][2];
        $this->assertSame('account.realname', $edit2['target']);
        $this->assertArrayNotHasKey('phpfunction', $edit2);
        $this->assertArrayNotHasKey('required', $edit2); // realname is nullable

        // Query-backed edits get their options fetched and embedded as 'list'
        $this->assertArrayHasKey('list', $options['edit'][3]);
        $this->assertEquals([[0, 'zero']], $options['edit'][3]['list']['items']);
    }

    public function test_prepare_options_keeps_boolean_insert_negations(): void
    {
        $options = prepare_options([
            'insert' => [
                1 => false, // negates an edit setting included elsewhere
                2 => 'account.realname',
            ],
        ]);
        $this->assertFalse($options['insert'][1]);
        $this->assertSame(['target' => 'account.realname'], $options['insert'][2]);
    }

    public function test_prepare_options_marks_unknown_targets_as_required(): void
    {
        $this->startErrorCapture();
        // The failed column lookup also emits an "Undefined array key"
        // warning mid-way — silenced while the fail-open outcome is pinned.
        $options = $this->silenceDiagnostics(fn () => prepare_options(['edit' => [1 => 'nosuchtable.col']]));
        $this->assertTrue($options['edit'][1]['required']);
        $this->assertSuppressedDiagnostic('Undefined array key "col"');
        $this->assertStringContainsString('not found in nullable query', $this->errorLogContents());
    }

    public function test_prepare_options_tableaction_sqlcondition_calls_a_missing_helper(): void
    {
        // Documents a defect: lt_query_count() is called here (and in the
        // refreshtable API mode) but is not defined anywhere in the codebase.
        $this->expectException(Error::class);
        $this->expectExceptionMessage('lt_query_count');
        prepare_options(['tableaction' => ['sqlcondition' => 'SELECT 1']]);
    }
}
