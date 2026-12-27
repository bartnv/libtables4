/*
 * Table footer sums: calcSums() renders the sums row, updateSums() refreshes
 * it after row changes. These run against the QUnit fixture DOM, proving the
 * page loads libtables.js against real jQuery.
 *
 * The 'Total' label goes through tr(), so navigator.language is overridden
 * wherever the label is asserted.
 */

QUnit.module('calcSums()', hooks => {
    hooks.beforeEach(() => restoreNavigatorLanguage());
    hooks.afterEach(() => restoreNavigatorLanguage());

    QUnit.test('sums configured columns and labels the first plain column', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount', 'name'],
            rows: [[1, '1.5', 'a'], [2, '2.25', 'b']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);

        const cells = tfoot.find('tr.lt-sums').children();
        assert.equal(cells.length, 2);
        assert.equal(cells.eq(0).html(), '3.75');
        assert.equal(cells.eq(1).html(), 'Total');
    });

    QUnit.test('the label is translated', assert => {
        setNavigatorLanguage('nl-NL');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount', 'name'],
            rows: [[1, '1', 'a']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);

        const cells = tfoot.find('tr.lt-sums').children();
        assert.equal(cells.eq(0).html(), '1');
        assert.equal(cells.eq(1).html(), 'Totaal');
    });

    QUnit.test('a table with only summed columns renders no label cell', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount'],
            rows: [[1, '1']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().length, 1);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '1');
    });

    QUnit.test('rounds to six decimals', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount'],
            rows: [[1, '0.1'], [2, '0.2']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '0.3');
    });

    QUnit.test('skips falsy cells', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount'],
            rows: [[1, '1.5'], [2, ''], [3, 0]],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '1.5');
    });

    QUnit.test('honours a transformation round setting', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount'],
            rows: [[1, '1.5'], [2, '2.25']],
            options: { sum: { 1: true }, transformation: { 1: { round: 1 } } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '3.8');
    });

    QUnit.test('mouse-over columns are not rendered', assert => {
        setNavigatorLanguage('en-US');
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount', 'name'],
            rows: [[1, '1.5', 'a']],
            options: { sum: { 1: true }, mouseover: { 1: true } },
        };

        calcSums(tfoot, data, false);
        // Column 1 is skipped entirely; the label lands in column 2's cell
        const cells = tfoot.find('tr.lt-sums').children();
        assert.equal(cells.length, 1);
        assert.equal(cells.eq(0).html(), 'Total');
    });
});

QUnit.module('updateSums()', () => {
    QUnit.test('refreshes the sums row after row changes', assert => {
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount', 'name'],
            rows: [[1, '1.5', 'a']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '1.5');

        data.rows.push([2, '2.25', 'b']);
        updateSums(tfoot, data);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '3.75');
    });

    QUnit.test('respects column filters while summing', assert => {
        const tfoot = $('<tfoot>').appendTo('#qunit-fixture');
        const data = {
            headers: ['id', 'amount'],
            rows: [[2, '100']],
            options: { sum: { 1: true } },
        };

        calcSums(tfoot, data, false);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '100');

        // A new filtered-out row must not change the sum
        data.rows = [[1, '1.5'], [2, '100']];
        data.filters = { 1: /^100$/ };
        updateSums(tfoot, data);
        assert.equal(tfoot.find('tr.lt-sums').children().eq(0).html(), '100');
    });
});
