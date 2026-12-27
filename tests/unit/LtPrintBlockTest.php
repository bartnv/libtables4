<?php

/**
 * Characterisation tests for lt_print_block() and lt_block_exists() against
 * the fixture blocks in tests/harness/blocks/ (html, php and missing).
 *
 * YAML block rendering lives in LtYamlBlockTest because it needs the yaml
 * extension and a database.
 */
final class LtPrintBlockTest extends LtUnitTestCase
{
    public function test_html_blocks_are_wrapped_and_included_verbatim(): void
    {
        $out = $this->captureOutput(fn () => lt_print_block('hello'));
        $this->assertSame(
            '<div id="block_hello" class="lt-block">' . "\n" . '<p>hello world</p>' . '</div>' . "\n",
            $out
        );
        // $basename must be restored after the block ran
        $this->assertFalse(isset($GLOBALS['basename']));
    }

    public function test_nowrapper_outputs_only_the_block_content(): void
    {
        $out = $this->captureOutput(fn () => lt_print_block('hello', ['nowrapper' => true]));
        $this->assertSame('<p>hello world</p>', $out);
    }

    public function test_wrapper_classes_come_from_the_class_option(): void
    {
        $out = $this->captureOutput(fn () => lt_print_block('hello', ['class' => 'fancy']));
        $this->assertStringContainsString('class="lt-block fancy"', $out);
    }

    public function test_php_blocks_are_included_and_return_true(): void
    {
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('plain');
        });
        $this->assertTrue($ret);
        $this->assertStringContainsString('<b>php block content</b>', $out);
    }

    public function test_php_blocks_returning_a_string_report_an_error(): void
    {
        $this->startErrorCapture();
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('errblock');
        });
        $this->assertFalse($ret);
        $this->assertStringContainsString('Error: something went wrong', $this->errorLogContents());
    }

    public function test_missing_blocks_fail_closed_but_close_the_wrapper(): void
    {
        $this->startErrorCapture();
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('missing_block');
        });
        $this->assertFalse($ret);
        $this->assertSame(
            '<div id="block_missing_block" class="lt-block">' . "\n" . '</div>' . "\n",
            $out
        );
        $this->assertStringContainsString('not found in blocks_dir', $this->errorLogContents());
    }

    public function test_nested_blocks_restore_the_previous_basename(): void
    {
        $GLOBALS['basename'] = 'outer';
        $this->captureOutput(fn () => lt_print_block('hello'));
        $this->assertSame('outer', $GLOBALS['basename']);
    }

    public function test_block_exists_detects_all_supported_types(): void
    {
        $this->assertTrue(lt_block_exists('hello'));
        $this->assertTrue(lt_block_exists('plain'));
        $this->assertTrue(lt_block_exists('meta'));
        $this->assertFalse(lt_block_exists('missing_block'));
    }

    public function test_yaml_blocks_without_the_extension_print_a_notice(): void
    {
        if (function_exists('yaml_parse_file')) {
            $this->markTestSkipped('yaml extension is installed; the fallback notice no longer applies');
        }
        $ret = null;
        $out = $this->captureOutput(function () use (&$ret) {
            $ret = lt_print_block('meta');
        });
        $this->assertFalse($ret);
        $this->assertSame('YAML block found but the PHP YAML parser is not installed', $out);
    }
}
