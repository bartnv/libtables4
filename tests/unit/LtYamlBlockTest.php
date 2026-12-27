<?php

use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Characterisation tests for YAML block rendering (lt_print_block with .yml
 * files). Requires the yaml extension and a database, since text items run
 * queries and table items reference the fixture account table.
 *
 * Fixture layout (multi-document YAML, one item per document, matching the
 * conventions of the application's own blocks): a plain string item printed
 * verbatim, a text item, a SHOW condition that must not abort rendering, and
 * a table item rendering the placeholder div libtables.js fills in.
 */
#[RequiresPhpExtension('yaml')]
final class LtYamlBlockTest extends LtDatabaseTestCase
{
    public function test_yaml_blocks_render_every_item_type(): void
    {
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('meta');
        });
        $this->assertTrue($ret);
        $this->assertStringContainsString('plain string item', $out);
        // The text item's content depends on the engine's SELECT rowCount()
        // support: on sqlite lt_query_to_string() reports "no rows", on
        // MySQL/PostgreSQL it renders the queried string.
        if ($this->engine === 'sqlite') {
            $this->assertStringContainsString('Query for lt_query_to_string() did not return any rows', $out);
        } else {
            $this->assertStringContainsString('Hello from meta block', $out);
        }
        $this->assertStringContainsString('data-source="meta:accounts"', $out);
        $this->assertStringContainsString('Loading table accounts...', $out);
    }

    public function test_show_conditions_do_not_abort_rendering(): void
    {
        // The condition sits between the text and table items in meta.yml;
        // if a SHOW condition wrongly aborted the block, the table div would
        // be missing. (A one-element condition always hides — see
        // LtConditionTest.)
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('meta');
        });
        $this->assertTrue($ret);
        $this->assertStringContainsString('data-source="meta:accounts"', $out);
        $this->assertStringContainsString('Loading table accounts', $out);
    }

    public function test_broken_yaml_blocks_fail_closed(): void
    {
        $this->startErrorCapture();
        // A broken YAML file makes yaml_parse_file() emit a PHP warning, and
        // the parse-failure path then hits an undefined $n — both expected
        // parts of the failure, silenced and recorded. The wrapper div that
        // lt_print_block() prints before parsing is captured like any other
        // rendering output.
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $this->silenceDiagnostics(function () use (&$ret) {
                $ret = lt_print_block('broken');
            });
        });
        $this->assertFalse($ret);
        $this->assertStringContainsString('<div id="block_broken"', $out);
        $this->assertSuppressedDiagnostic('yaml_parse_file(): scanning error');
        $this->assertSuppressedDiagnostic('Undefined variable $n');
        $this->assertStringContainsString('YAML syntax error in block broken', $this->errorLogContents());
    }
}
