<?php

/**
 * Characterisation tests for lt_replace_hashes() (row placeholders in block
 * definitions) and lt_replace_params() (session variable placeholders).
 */
final class LtReplaceTest extends LtUnitTestCase
{
    public function test_replace_hashes_substitutes_id_and_indexed_values(): void
    {
        $row = [7, 'alice'];
        $this->assertSame('Row 7: Row 7', lt_replace_hashes('Row #id: Row #0', $row));
        $this->assertSame('alice', lt_replace_hashes('#1', $row));
        $this->assertSame('7 and alice', lt_replace_hashes('#0 and #1', $row));
    }

    public function test_replace_hashes_leaves_unmatched_placeholders_alone(): void
    {
        $this->assertSame('#9', lt_replace_hashes('#9', [1, 'a']));
        $this->assertSame('no hashes here', lt_replace_hashes('no hashes here', [1, 'a']));
    }

    public function test_replace_hashes_returns_input_for_non_string_or_empty_rows(): void
    {
        $this->assertSame(['#0'], lt_replace_hashes(['#0'], []));
        $this->assertSame('#0', lt_replace_hashes('#0', []));
        $this->assertSame('#0', lt_replace_hashes('#0', null));
    }

    public function test_multi_digit_placeholders_survive_a_too_short_row(): void
    {
        // Substitution runs from the highest index down to #0, but '#1' must
        // not fire inside '#10' just because the row ends at 2 columns.
        $this->assertSame('#10', lt_replace_hashes('#10', [7, 'alice']));
        $this->assertSame('x7 #10y', lt_replace_hashes('x#0 #10y', [7, 'alice']));
    }

    public function test_multi_digit_placeholders_resolve_when_the_column_exists(): void
    {
        $row = ['c0', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8', 'c9', 'c10'];
        $this->assertSame('c10', lt_replace_hashes('#10', $row));
        $this->assertSame('c1 c10 c0', lt_replace_hashes('#1 #10 #0', $row));
    }

    public function test_replace_params_substitutes_session_variables(): void
    {
        lt_setvar('username', 'admin');
        $this->assertSame('user admin', lt_replace_params('user :username'));
    }

    public function test_replace_params_replaces_multiple_variables(): void
    {
        lt_setvar('a', '1');
        lt_setvar('b', '2');
        $this->assertSame('1 and 2', lt_replace_params(':a and :b'));
    }

    public function test_replace_params_requires_a_delimiter_before_the_colon(): void
    {
        // The pattern only recognises a colon preceded by a space, '(' or ','
        lt_setvar('username', 'admin');
        $this->assertSame('user=:username', lt_replace_params('user=:username'));
    }

    public function test_replace_params_keeps_unknown_variables_in_non_strict_mode(): void
    {
        // The colon is dropped and the bare name is kept as-is
        $this->assertSame('x = missing', lt_replace_params('x = :missing'));
    }

    public function test_strict_replacement_blanks_unknown_variables(): void
    {
        $this->assertSame('x = ', lt_replace_params('x = :missing', true));
    }

    public function test_param_names_stop_at_the_first_digit(): void
    {
        // The [a-z_]+ name pattern does not match digits, so ':x1' is treated
        // as ':x' followed by a literal '1'.
        lt_setvar('x', 7);
        $this->assertSame('u = 71', lt_replace_params('u = :x1'));
    }

    public function test_param_names_with_uppercase_letters_are_ignored(): void
    {
        lt_setvar('Name', 'admin');
        $this->assertSame('u = :Name', lt_replace_params('u = :Name'));
    }
}
