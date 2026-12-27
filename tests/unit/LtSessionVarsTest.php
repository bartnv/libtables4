<?php

/**
 * Characterisation tests for lt_setvar()/lt_getvar()/lt_isvar(): name
 * validation, tab-scoped vs global lookup precedence and default handling.
 */
final class LtSessionVarsTest extends LtUnitTestCase
{
    public function test_setvar_and_getvar_round_trip(): void
    {
        lt_setvar('username', 'admin');
        $this->assertSame('admin', lt_getvar('username'));
    }

    public function test_getvar_prefers_the_tab_scoped_value(): void
    {
        lt_setvar('mode', 'global');
        $_SESSION['mode:testtab'] = 'scoped';
        $this->assertSame('scoped', lt_getvar('mode'));
    }

    public function test_getvar_falls_back_to_the_global_value(): void
    {
        lt_setvar('mode', 'global');
        $this->assertSame('global', lt_getvar('mode'));
    }

    public function test_getvar_returns_the_explicit_default_when_unset(): void
    {
        $this->assertSame('fallback', lt_getvar('nope', 'fallback'));
        $this->assertSame(0, lt_getvar('nope', 0));
    }

    public function test_getvar_without_default_throws_for_unset_variables(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("undefined libtables variable 'nope' used in block");
        lt_getvar('nope');
    }

    public function test_setvar_with_null_unsets_the_variable(): void
    {
        lt_setvar('username', 'admin');
        lt_setvar('username', null);
        $this->assertFalse(isset($_SESSION['username']));
    }

    public function test_setvar_rejects_invalid_names(): void
    {
        foreach (['9bad', 'bad-name', 'has_underscore', 'sp ace'] as $name) {
            try {
                lt_setvar($name, 'x');
                $this->fail("Expected an exception for variable name '$name'");
            } catch (Exception $e) {
                $this->assertStringStartsWith("invalid variable name '$name'", $e->getMessage());
            }
        }
    }

    public function test_setvar_accepts_an_empty_suffix_after_the_colon(): void
    {
        // The base64-style suffix part may be empty, so 'name:' is valid
        lt_setvar('trailing:', 'x');
        $this->assertSame('x', $_SESSION['trailing:']);
    }

    public function test_setvar_accepts_base64_style_suffixes(): void
    {
        // Names may carry a colon-separated suffix (used for per-tab scoping)
        lt_setvar('userid:AbCd==', 'x');
        $this->assertSame('x', $_SESSION['userid:AbCd==']);
    }

    public function test_underscore_names_are_internal_only(): void
    {
        lt_setvar('lt_id', 5, true);
        $this->assertSame(5, $_SESSION['lt_id']);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage("invalid variable name 'lt_id'");
        lt_setvar('lt_id', 5);
    }

    public function test_isvar_detects_global_and_tab_scoped_variables(): void
    {
        $this->assertFalse(lt_isvar('mode'));
        lt_setvar('mode', 'global');
        $this->assertTrue(lt_isvar('mode'));
        $_SESSION['mode:testtab'] = 'scoped';
        $this->assertTrue(lt_isvar('mode'));
    }

    public function test_session_variables_holding_null_count_as_unset(): void
    {
        // isset() semantics, kept deliberately: lt_setvar('x', null) is the
        // library's idiom for clearing a variable (the lt_id/lt_val lifecycle
        // in the API and the logout path both rely on it), so a null cannot
        // hide in the session. SQL NULL is passed via explicit $params —
        // lt_bind_params() binds those as PDO::PARAM_NULL.
        $_SESSION['ghost'] = null;
        $this->assertFalse(lt_isvar('ghost'));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("undefined libtables variable 'ghost' used in block");
        lt_getvar('ghost');
    }
}
