<?php

/**
 * Characterisation tests for lt_bind_params(): named-parameter discovery,
 * value typing and the session-variable fallback.
 *
 * A mocked PDOStatement is used so these run without any PDO driver.
 */
final class LtBindParamsTest extends LtUnitTestCase
{
    private array $bound = [];

    private function statement(): PDOStatement
    {
        $this->bound = [];
        // A stub, not a mock: bindValue() is recorded below and asserted on
        // manually, so PHPUnit must not expect configured expectations.
        $stmt = $this->createStub(PDOStatement::class);
        $stmt->method('bindValue')->willReturnCallback(
            function (string $param, mixed $value, int $type = PDO::PARAM_STR): bool {
                $this->bound[] = [$param, $value, $type];
                return true;
            }
        );
        return $stmt;
    }

    public function test_binds_named_params_from_the_explicit_params_array(): void
    {
        lt_bind_params($this->statement(), 'SELECT * FROM t WHERE a = :alpha AND b = :beta', ['alpha' => 'x', 'beta' => 3]);
        $this->assertSame(
            [[':alpha', 'x', PDO::PARAM_STR], [':beta', 3, PDO::PARAM_INT]],
            $this->bound
        );
    }

    public function test_falls_back_to_session_variables(): void
    {
        lt_setvar('alpha', 'from-session');
        lt_bind_params($this->statement(), 'SELECT * FROM t WHERE a = :alpha');
        $this->assertSame([[':alpha', 'from-session', PDO::PARAM_STR]], $this->bound);
    }

    public function test_explicit_params_take_precedence_over_session_variables(): void
    {
        lt_setvar('alpha', 'session');
        lt_bind_params($this->statement(), 'SELECT * FROM t WHERE a = :alpha', ['alpha' => 'explicit']);
        $this->assertSame([[':alpha', 'explicit', PDO::PARAM_STR]], $this->bound);
    }

    public function test_binds_booleans_and_ints_with_their_pdo_types(): void
    {
        lt_setvar('flag', true);
        lt_bind_params($this->statement(), 'WHERE a = :flag AND b = :n', ['n' => 7]);
        $this->assertSame(
            [
                [':flag', true, PDO::PARAM_BOOL],
                [':n', 7, PDO::PARAM_INT],
            ],
            $this->bound
        );
    }

    public function test_null_params_bind_as_sql_null(): void
    {
        // The PDO::PARAM_NULL branch is reachable for explicit params: the
        // array_key_exists guard accepts null values where isset() used to
        // reject them (the documented "nulls cannot be bound at all" bug).
        lt_bind_params($this->statement(), 'WHERE b = :nothing', ['nothing' => null]);
        $this->assertSame([[':nothing', null, PDO::PARAM_NULL]], $this->bound);
    }

    public function test_an_explicit_null_takes_precedence_over_the_session(): void
    {
        // array_key_exists means a present-but-null entry still wins over
        // the session fallback instead of silently falling through to it.
        lt_setvar('alpha', 'session');
        lt_bind_params($this->statement(), 'WHERE a = :alpha', ['alpha' => null]);
        $this->assertSame([[':alpha', null, PDO::PARAM_NULL]], $this->bound);
    }

    public function test_throws_for_undefined_variables(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage("Undefined libtables variable 'gamma' used in query");
        lt_bind_params($this->statement(), 'WHERE a = :gamma');
    }

    public function test_colons_without_a_delimiter_are_not_recognised(): void
    {
        // The regex requires a space, '(' or ',' before the colon, so a colon
        // at the start of the query is ignored — and does not throw even
        // though no such variable exists.
        lt_bind_params($this->statement(), ':alpha = 1');
        $this->assertSame([], $this->bound);
    }

    public function test_placeholder_names_stop_at_non_lowercase_characters(): void
    {
        // The [a-z_]+ name pattern matches neither digits nor uppercase
        lt_setvar('x', 7);
        lt_bind_params($this->statement(), 'WHERE a = :x1 AND b = :X2');
        $this->assertSame([[':x', 7, PDO::PARAM_INT]], $this->bound);
    }

    public function test_params_inside_parentheses_are_recognised(): void
    {
        lt_setvar('list', 'a');
        lt_bind_params($this->statement(), 'WHERE id IN (:list)');
        $this->assertSame([[':list', 'a', PDO::PARAM_STR]], $this->bound);
    }
}
