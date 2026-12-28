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

    public function test_prepare_options_leaves_unresolvable_targets_unconstrained(): void
    {
        $this->startErrorCapture();
        // Previously required was inferred from missing data: the failed
        // column lookup left the value unset, and !null marked the field
        // required (with an "Undefined array key" warning on the way). Now
        // the misconfiguration is only logged, on both the edit and insert
        // side.
        $options = prepare_options([
            'edit' => [1 => 'nosuchtable.col'],
            'insert' => [1 => 'nosuchtable.col'],
        ]);
        $this->assertArrayNotHasKey('required', $options['edit'][1]);
        $this->assertArrayNotHasKey('required', $options['insert'][1]);
        $this->assertStringContainsString('not found in nullable query', $this->errorLogContents());
    }

    public function test_prepare_options_leaves_invalid_targets_unconstrained(): void
    {
        // A target without the table.column shape is logged, does not
        // trigger schema introspection for a malformed table name, and does
        // not become required. The list() destructuring of the short
        // explode() emits an "Undefined array key 1" warning on the way —
        // silenced and recorded.
        $this->startErrorCapture();
        $options = $this->silenceDiagnostics(fn () => prepare_options(['edit' => [1 => 'nodot']]));
        $this->assertSame(['target' => 'nodot'], $options['edit'][1]);
        $this->assertSuppressedDiagnostic('Undefined array key 1');
        $this->assertStringContainsString('invalid target specification', $this->errorLogContents());
        $this->assertStringNotContainsString('failed to produce results', $this->errorLogContents());
    }

    public function test_prepare_options_resolves_tableaction_sqlcondition(): void
    {
        $this->startErrorCapture();
        // lt_query_count() wraps the query in SELECT COUNT(*) FROM (...) AS
        // tmp; the option is replaced with a boolean for the client's
        // tableaction button gating.
        $options = prepare_options(['tableaction' => ['sqlcondition' => 'SELECT id FROM account']]);
        $this->assertSame(['sqlcondition' => true], $options['tableaction']);

        // An empty result resolves to false, with no diagnostics
        $options = prepare_options(['tableaction' => ['sqlcondition' => 'SELECT id FROM account WHERE id > 100']]);
        $this->assertSame(['sqlcondition' => false], $options['tableaction']);
        $this->assertSame('', $this->errorLogContents());
    }

    public function test_prepare_options_tableaction_sqlcondition_fails_closed(): void
    {
        $this->startErrorCapture();
        // A broken sqlcondition logs the failure and resolves to false, so
        // the button is hidden instead of the request crashing.
        $options = prepare_options(['tableaction' => ['sqlcondition' => 'SELECT nope']]);
        $this->assertSame(['sqlcondition' => false], $options['tableaction']);
        $this->assertStringContainsString('Libtables error: query ', $this->errorLogContents());
    }
}
