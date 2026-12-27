<?php

/**
 * Characterisation tests for lt_condition()/lt_condition_array().
 *
 * Conditions are arrays [left, operator, right, action-on-false]; the array
 * shapes have implicit rules that block rendering and row actions rely on, so
 * current behaviour is pinned here before anything refactors it.
 */
final class LtConditionTest extends LtUnitTestCase
{
    public function test_two_element_conditions_cast_the_first_element_to_boolean(): void
    {
        $this->assertSame([true, LT_SHOW], lt_condition([1, LT_SHOW]));
        $this->assertSame([true, LT_HIDE], lt_condition(['non-empty', LT_HIDE]));
        $this->assertSame([false, LT_DISABLE], lt_condition([0, LT_DISABLE]));
        $this->assertSame([false, LT_SHOW], lt_condition([null, LT_SHOW]));
    }

    public function test_three_element_conditions_default_to_the_hide_action(): void
    {
        // LT_HIDE is appended, turning them into four-element conditions
        $this->assertSame([true, LT_SHOW], lt_condition(['a', '==', 'a']));
        $this->assertSame([false, LT_HIDE], lt_condition(['a', '==', 'b']));
    }

    public function test_four_element_conditions_show_or_apply_the_custom_action(): void
    {
        $this->assertSame([true, LT_SHOW], lt_condition([1, '==', 1, LT_HIDE]));
        $this->assertSame([false, LT_DISABLE], lt_condition([1, '==', 2, LT_DISABLE]));
    }

    public function test_comparison_uses_loose_equality(): void
    {
        $this->assertSame([true, LT_SHOW], lt_condition([1, '==', '1', LT_HIDE]));
        $this->assertSame([false, LT_HIDE], lt_condition([1, '==', 2, LT_HIDE]));
    }

    public function test_unsupported_operators_fail_closed(): void
    {
        $this->startErrorCapture();
        // '===' is not implemented: lt_condition_array() logs an invalid
        // comparison and returns false, so the configured action applies.
        $this->assertSame([false, LT_DISABLE], lt_condition([1, '===', 1, LT_DISABLE]));
        $this->assertStringContainsString('Invalid comparison', $this->errorLogContents());
    }

    public function test_regex_operators(): void
    {
        // Patterns are JS-style bare regexes: lt_condition_array() wraps them
        // in preg delimiters (escaping any '/') so the same pattern works
        // clientside and here. A legacy delimited pattern like '/b/' now
        // matches the literal string '/b/'.
        $this->assertSame([true, LT_SHOW], lt_condition(['abc', 'regex', 'b', LT_HIDE]));
        $this->assertSame([false, LT_HIDE], lt_condition(['abc', '!regex', 'b', LT_HIDE]));
        $this->assertSame([true, LT_SHOW], lt_condition(['abc', '!regex', 'z', LT_HIDE]));

        // Slashes inside the pattern are escaped, not treated as delimiters
        $this->assertSame([true, LT_SHOW], lt_condition(['a/b', 'regex', 'a/b', LT_HIDE]));
        $this->assertSame([true, LT_SHOW], lt_condition(['/b/', 'regex', '/b/', LT_HIDE]));
        $this->assertSame([false, LT_HIDE], lt_condition(['abc', 'regex', '/b/', LT_HIDE]));
    }

    public function test_invalid_regexes_fail_closed(): void
    {
        $this->startErrorCapture();
        // The bare pattern '[' becomes '/[/' and makes preg_match() emit a
        // PHP warning on its way to the fail-closed result; silenced here.
        $ret = $this->silenceDiagnostics(fn () => lt_condition(['abc', 'regex', '[', LT_HIDE]));
        $this->assertSame([false, LT_HIDE], $ret);
        $this->assertSuppressedDiagnostic('preg_match(): Compilation failed');
        $this->assertStringContainsString('Invalid regex', $this->errorLogContents());
    }

    public function test_single_element_conditions_show_when_truthy(): void
    {
        // A one-element condition [expr] means "show if truthy, hide
        // otherwise", matching the clientside condition(). Previously LT_HIDE
        // was appended unconditionally, so even a truthy element yielded hide.
        $this->assertSame([true, LT_SHOW], lt_condition([true]));
        $this->assertSame([false, LT_HIDE], lt_condition([false]));
        $this->assertSame([true, LT_SHOW], lt_condition(['non-empty']));
        $this->assertSame([false, LT_HIDE], lt_condition([0]));

        // Params are replaced before the truthiness check
        lt_setvar('userlevel', 5);
        $this->assertSame([true, LT_SHOW], lt_condition([':userlevel']));
        $this->assertSame([false, LT_HIDE], lt_condition([':missing']));

        // Hash conditions without a row are still deferred unchanged
        $this->assertSame(['#0', LT_HIDE], lt_condition(['#0']));
    }

    public function test_malformed_conditions_fail_closed_and_log(): void
    {
        $this->startErrorCapture();
        // The empty condition triggers an "Undefined array key" warning on
        // its way to the fail-closed result — silenced and recorded.
        $this->assertSame(
            [false, LT_HIDE],
            $this->silenceDiagnostics(fn () => lt_condition(['a', '==', 'b', 'c', 'd']))
        );
        $this->assertSame([false, LT_HIDE], $this->silenceDiagnostics(fn () => lt_condition([])));
        $this->assertSuppressedDiagnostic('Undefined array key 0');
        $this->assertStringContainsString('invalid condition', $this->errorLogContents());
    }

    public function test_param_placeholders_are_replaced_with_session_values(): void
    {
        lt_setvar('userlevel', 5);
        $this->assertSame([true, LT_SHOW], lt_condition([':userlevel', '>', '3', LT_HIDE]));
    }

    public function test_unknown_params_are_blanked_out_before_comparison(): void
    {
        // lt_condition() always uses strict param replacement: unknown
        // :params become the empty string rather than staying literal.
        $this->assertSame([false, LT_HIDE], lt_condition([':missing', '==', 'x', LT_HIDE]));
    }

    public function test_hash_conditions_are_deferred_to_the_client_without_a_row(): void
    {
        // '#' placeholders need row data the server may not have; without a
        // row the condition is returned unchanged for clientside evaluation.
        $cond = ['#0', '==', 'admin', LT_HIDE];
        $this->assertSame($cond, lt_condition($cond));

        // Three-element deferred conditions get LT_HIDE appended first
        $this->assertSame(['#0', '==', 'admin', LT_HIDE], lt_condition(['#0', '==', 'admin']));

        // Two-element deferred conditions are returned before the boolean cast
        $this->assertSame(['#0', LT_SHOW], lt_condition(['#0', LT_SHOW]));

        // Hashes in the right-hand side defer as well
        $this->assertSame(['#0', '>', '#2', LT_HIDE], lt_condition(['#0', '>', '#2', LT_HIDE]));
    }

    public function test_hash_conditions_are_evaluated_against_a_row(): void
    {
        $this->assertSame([true, LT_SHOW], lt_condition(['#0', '==', 'admin', LT_HIDE], ['admin', 'extra']));
        $this->assertSame([false, LT_HIDE], lt_condition(['#1', '==', 'admin', LT_HIDE], ['admin', 'other']));
    }

    public function test_condition_array_operators(): void
    {
        $this->assertTrue(lt_condition_array([2, '<=', 3]));
        $this->assertTrue(lt_condition_array([5, '>=', 5]));
        $this->assertFalse(lt_condition_array([5, '<', 3]));
        $this->assertFalse(lt_condition_array([5, '>', 5]));
    }

    public function test_condition_array_replaces_hashes_with_row_values(): void
    {
        $this->assertTrue(lt_condition_array(['#0', '==', 'admin'], ['admin', 'ignored']));
    }
}
