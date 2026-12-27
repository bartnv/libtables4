<?php

/**
 * Pins the constants shared with libtables.js and the legacy no-op entry
 * points. libtables.js exposes the same values as window.LT_SHOW etc.; the
 * client and server must stay in agreement for conditions to work.
 */
final class LtConstantsTest extends LtUnitTestCase
{
    public function test_show_hide_disable_match_the_clientside_contract(): void
    {
        $this->assertSame(0, LT_SHOW);
        $this->assertSame(1, LT_HIDE);
        $this->assertSame(2, LT_DISABLE);
    }

    public function test_legacy_entrypoints_print_a_migration_notice(): void
    {
        $this->assertSame(
            'Calling lt_table() directly is no longer valid in Libtables 4',
            $this->captureOutput(fn () => lt_table())
        );
        $this->assertSame(
            'Calling lt_control() directly is no longer valid in Libtables 4',
            $this->captureOutput(fn () => lt_control())
        );
        $this->assertSame(
            'Calling lt_text() directly is no longer valid in Libtables 4',
            $this->captureOutput(fn () => lt_text())
        );
        $this->assertSame(
            'Calling lt_insert() directly is no longer valid in Libtables 4',
            $this->captureOutput(fn () => lt_insert())
        );
    }
}
