<?php

/**
 * Characterisation tests for the _lt_* server-side renderers. These print the
 * placeholder HTML that libtables.js discovers and fills in via data-*
 * attributes, so their exact markup is the server/client contract.
 *
 * $basename is normally set by lt_print_block(); the tests set it directly.
 */
final class LtBlockRenderTest extends LtDatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['basename'] = 'b1';
    }

    public function test_control_renders_base64_encoded_options(): void
    {
        $out = $this->captureOutput(fn () => _lt_control('ctl', ['text' => 'Go']));
        $expected = ' <div id="block_b1_ctl" class="lt-control" data-source="b1:ctl" data-options="'
            . base64_encode('{"text":"Go"}') . '"></div>';
        $this->assertSame($expected, $out);
    }

    public function test_search_renders_the_encoded_target_option(): void
    {
        $out = $this->captureOutput(fn () => _lt_search('s1', ['target' => 't1']));
        $expected = ' <div id="block_b1_s1" class="lt-search" data-source="b1:s1" data-options="'
            . base64_encode('{"target":"t1"}') . '"></div>';
        $this->assertSame($expected, $out);
    }

    public function test_search_without_a_target_logs_and_renders_nothing(): void
    {
        $this->startErrorCapture();
        $out = $this->captureOutput(fn () => _lt_search('s1', []));
        $this->assertSame('', $out);
        $this->assertStringContainsString('has no target defined', $this->errorLogContents());
    }

    public function test_text_renders_query_results(): void
    {
        // _lt_text() output goes through lt_query_to_string(), which needs
        // engine rowCount() support that pdo_sqlite lacks (see
        // LtQueryFunctionsTest); content assertions run on the matrix engines.
        $this->skipIfEngine('sqlite');
        $out = $this->captureOutput(fn () => _lt_text('txt', 'SELECT username FROM account WHERE id = 1', '#0'));
        $this->assertSame(
            '<div id="block_b1_txt" class="lt-div-text" data-source="b1:txt">admin</div>' . "\n",
            $out
        );
    }

    public function test_text_escapes_html_by_default(): void
    {
        $this->skipIfEngine('sqlite');
        $out = $this->captureOutput(fn () => _lt_text('txt', "SELECT '<b>bold</b>'", '#0'));
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $out);
    }

    public function test_text_with_allowhtml_renders_raw_output(): void
    {
        $this->skipIfEngine('sqlite');
        $out = $this->captureOutput(fn () => _lt_text('txt', "SELECT '<b>bold</b>'", '#0', ['allowhtml' => true]));
        $this->assertStringContainsString('<b>bold</b>', $out);
    }

    public function test_text_on_sqlite_renders_the_no_rows_message(): void
    {
        // sqlite divergence: the div still renders, but its content is the
        // lt_query_to_string() rowCount() failure message instead of data.
        $this->skipUnlessEngine('sqlite');
        $out = $this->captureOutput(fn () => _lt_text('txt', 'SELECT username FROM account WHERE id = 1', '#0'));
        $this->assertStringContainsString('Query for lt_query_to_string() did not return any rows', $out);
    }

    public function test_table_renders_a_loading_placeholder_div(): void
    {
        $out = $this->captureOutput(fn () => _lt_table('t1', 'Title', 'SELECT id FROM account'));
        $this->assertSame(
            ' <div id="block_b1_t1" class="lt-div" data-source="b1:t1">Loading table t1...</div>' . "\n",
            $out
        );
    }

    public function test_table_honours_class_and_active_options(): void
    {
        $GLOBALS['block_options'] = ['active' => 'yes'];
        $out = $this->captureOutput(fn () => _lt_table('t1', 'Title', 'SELECT id FROM account', ['class' => ['div' => 'wider']]));
        $this->assertStringContainsString('class="lt-div wider"', $out);
        $this->assertStringContainsString('data-active="yes"', $out);
    }

    public function test_embedded_tables_inline_the_prepared_table_data(): void
    {
        $out = $this->captureOutput(fn () => _lt_table('t1', 'Title', 'SELECT id FROM account', ['embed' => true]));
        $this->assertStringContainsString('data-embedded="', $out);

        // The payload must decode back into a prepared table
        preg_match('/data-embedded="\n([^"]+)"/', $out, $m);
        $data = json_decode(base64_decode($m[1]), true);
        $this->assertSame('b1', $data['block']);
        $this->assertSame('t1', $data['tag']);
        $this->assertSame([[1]], $data['rows']);
    }
}
