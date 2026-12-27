/*
 * Rendering tests: renderTbody(), renderHeaders(), renderTable() (grid,
 * condition short-circuits, vertical display) and the insert form
 * (renderInsert/renderField/renderOptions). No transport involved — data
 * comes from the canned shapes the API contract tests pinned.
 */

QUnit.module('renderTbody()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => restoreNavigatorLanguage());

    QUnit.test('renders rows with hidden id column and escaped cells', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const rowcount = renderTbody(tbody, makeTableData());

        assert.equal(rowcount, 2);
        const rows = tbody.find('tr.lt-row');
        assert.equal(rows.length, 2);
        assert.equal(rows.eq(0).attr('data-rowid'), '1');

        // id column hidden unless showid; types drive the numeric class
        assert.equal(rows.eq(0).children().length, 3);
        assert.equal(rows.eq(0).children().eq(0).text(), 'alice');
        assert.ok(rows.eq(0).children().eq(2).hasClass('lt-numeric'));
        assert.notOk(rows.eq(0).children().eq(0).hasClass('lt-numeric'));

        // cell content is escaped, null cells render empty. The .html()
        // round-trip goes through innerHTML, whose serializer also escapes
        // '>', although escape() itself leaves it alone (see helpers.js).
        assert.equal(rows.eq(1).children().eq(0).text(), 'bob<b>');
        assert.equal(rows.eq(1).children().eq(0).html(), 'bob&lt;b&gt;');
        assert.equal(rows.eq(1).children().eq(1).text(), '');
    });

    QUnit.test('showid renders the id column', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        renderTbody(tbody, makeTableData({ options: { showid: true } }));
        assert.equal(tbody.find('tr.lt-row').eq(0).children().length, 4);
        assert.equal(tbody.find('tr.lt-row').eq(0).children().eq(0).text(), '1');
    });

    QUnit.test('empty tables show the emptytabletext placeholder', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData({ rows: [], options: { emptytabletext: 'No rows yet' } });
        const rowcount = renderTbody(tbody, data);
        assert.equal(rowcount, 1);
        const placeholder = tbody.find('.lt-empty-placeholder');
        assert.equal(placeholder.length, 1);
        assert.equal(placeholder.text(), 'No rows yet');
        assert.equal(placeholder.attr('colspan'), '4');
    });

    QUnit.test('pagination slices rows but counts them all', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData({ options: { limit: 1, page: 2 } });
        const rowcount = renderTbody(tbody, data);
        assert.equal(rowcount, 2); // total visible rows
        assert.equal(tbody.find('tr.lt-row').length, 1);
        assert.equal(tbody.find('tr.lt-row').eq(0).attr('data-rowid'), '2');
    });

    QUnit.test('hidden and mouse-over columns change the row layout', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData({ options: { mouseover: { 2: true } } });
        renderTbody(tbody, data);

        // column 2 is skipped; its value becomes the title of column 1
        const firstRow = tbody.find('tr.lt-row').eq(0);
        assert.equal(firstRow.children().length, 2);
        assert.equal(firstRow.children().eq(0).attr('title'), 'A. User');
        assert.ok(firstRow.children().eq(0).hasClass('lt-mouseover'));
    });

    QUnit.test('hidden columns are omitted', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        renderTbody(tbody, makeTableData({ options: { hidecolumn: { 2: true } } }));
        assert.equal(tbody.find('tr.lt-row').eq(0).children().length, 2);
    });

    QUnit.test('filters exclude rows from render and count', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData({ filters: { 1: /bob/ } });
        const rowcount = renderTbody(tbody, data);
        assert.equal(rowcount, 1);
        assert.equal(tbody.find('tr.lt-row').length, 1);
        assert.equal(tbody.find('tr.lt-row').eq(0).attr('data-rowid'), '2');
    });
});

QUnit.module('renderHeaders()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => restoreNavigatorLanguage());

    QUnit.test('renders visible headers, hiding the id column', assert => {
        const headers = $(renderHeaders(makeTableData(), 'apit:accounts'));
        const cells = headers.find('td.lt-head');
        assert.equal(cells.length, 3);
        assert.equal(cells.eq(0).text(), 'username');
        assert.equal(cells.eq(2).text(), 'userlevel');
    });

    QUnit.test('sortable headers carry classes and sort the rows in place', assert => {
        const data = makeTableData({
            rows: [[1, 'alice', 'x', 7], [2, 'bob', 'y', 5]],
            options: { sort: true, sortby: 'userlevel', sortdir: 'ascending' },
        });
        const headers = $(renderHeaders(data, 'apit:accounts'));
        const cells = headers.find('td.lt-head');
        assert.ok(cells.eq(0).hasClass('lt-sort'));
        assert.ok(cells.eq(2).hasClass('lt-sorted-asc'));
        assert.notOk(cells.eq(0).hasClass('lt-sorted-asc'));
        // side effect: the rows were sorted by the configured column
        assert.equal(data.rows[0][1], 'bob');
    });

    QUnit.test('pagination adds the page navigation row', assert => {
        const headers = $(renderHeaders(makeTableData({ options: { limit: 10 } }), 'apit:accounts'));
        // .lt-limit is the top-level <tr> of the parsed fragment, so it is
        // matched with filter(), not find()
        assert.equal(headers.filter('tr.lt-limit').length, 1);
        assert.equal(headers.find('input[value="<"]').length, 1);
        assert.equal(headers.find('input[value=">"]').length, 1);
    });

    QUnit.test('filters add a search input per visible column', assert => {
        const headers = $(renderHeaders(makeTableData({ options: { filter: true } }), 'apit:accounts'));
        assert.equal(headers.find('input[type=search]').length, 3);
        assert.equal(headers.find('.lt-filter-clear').length, 1);
    });
});

QUnit.module('renderTable()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => restoreNavigatorLanguage());

    function fixture() {
        const target = $('<div class="lt-div">').appendTo('#qunit-fixture');
        const table = $('<table id="apit:accounts" class="lt-table">').appendTo(target);
        tables['apit:accounts'] = { table: table };
        return { target: target, table: table };
    }

    QUnit.test('builds the full grid with title, headers, rows and checksum', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData(), target);

        assert.equal(target.find('table.lt-table').length, 1);
        assert.equal(target.find('.lt-title').text(), 'Accounts');
        assert.equal(target.find('thead td.lt-head').length, 3);
        assert.equal(target.find('tbody tr.lt-row').length, 2);
        assert.equal(target.data('crc'), 12345);
    });

    QUnit.test('boolean false conditions hide the table', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ condition: [false, LT_HIDE] }), target);
        assert.equal(target.children().length, 0);
    });

    QUnit.test('string conditions replace the table with the message', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ condition: [false, 'No access'] }), target);
        assert.equal(target.text(), 'No access');
    });

    QUnit.test('LT_DISABLE conditions are not implemented and leave the target alone', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ condition: [false, LT_DISABLE] }), target);
        assert.equal(target.find('table.lt-table').length, 1); // previous content untouched
    });

    QUnit.test('non-boolean and array conditions are not implemented', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ condition: [true] }), target);
        assert.equal(target.find('table.lt-table').length, 1); // nothing rendered, nothing destroyed
    });

    QUnit.test('vertical display renders label/value pairs of the first row', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ options: { display: 'vertical' } }), target);
        const labels = target.find('td.lt-head');
        assert.equal(labels.length, 3);
        assert.equal(labels.eq(0).text(), 'username');
        assert.equal(target.find('td.lt-cell').eq(0).text(), 'alice');
    });

    QUnit.test('vertical display honours skipemptyfields', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({
            rows: [[2, 'bob<b>', null, 7]],
            options: { display: 'vertical', skipemptyfields: true },
        }), target);
        assert.equal(target.find('td.lt-head').length, 2); // null realname skipped
    });

    QUnit.test('hidetableifempty hides empty tables', assert => {
        const { target, table } = fixture();
        renderTable(table, makeTableData({ rows: [], options: { hidetableifempty: true } }), target);
        assert.ok(table.hasClass('lt-table') && !table.is(':visible'));
        assert.equal(target.data('crc'), 12345);
    });
});

QUnit.module('renderInsert()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => restoreNavigatorLanguage());

    function insertData() {
        return makeTableData({
            options: {
                edit: {
                    1: { target: 'account.username', required: true },
                    2: { target: 'account.realname', label: 'Name' },
                },
                insert: { include: 'edit', submit: { label: 'Add' } },
            },
        });
    }

    QUnit.test('renders header and input rows from the merged edit/insert options', assert => {
        const rows = renderInsert(insertData());
        assert.equal(rows.length, 2);

        const headerCells = rows[0].find('td');
        assert.equal(headerCells.eq(0).text(), 'username');
        assert.equal(headerCells.eq(1).text(), 'Name'); // label wins over the header name
        assert.equal(headerCells.eq(2).text(), '');     // userlevel has no insert field

        const inputRow = rows[1];
        const inputs = inputRow.find('input.lt-insert-input');
        assert.equal(inputs.length, 2);
        assert.equal(inputs.eq(0).attr('name'), 'account.username');
        assert.ok(inputs.eq(0).prop('required'));
        assert.equal(inputRow.find('td.lt-input-required').length, 1);
        assert.equal(inputRow.find('input.lt-insert-button').val(), 'Add');
    });

    QUnit.test('renders field types and placeholders', assert => {
        const data = insertData();
        data.options.edit[2] = { target: 'account.realname', type: 'checkbox' };
        const input = renderField(data.options.edit[2], data, 2);
        assert.equal(input.attr('type'), 'checkbox');
        assert.equal(input.attr('name'), 'account.realname');

        data.options.edit[2] = { target: 'account.userlevel', type: 'number', min: 1, max: 10 };
        const number = renderField(data.options.edit[2], data, 2);
        assert.equal(number.attr('type'), 'number');
        assert.equal(number.attr('min'), '1');
        assert.equal(number.attr('max'), '10');
    });

    QUnit.test('a min of 0 is dropped by a falsy check (characterisation)', assert => {
        const data = insertData();
        data.options.edit[2] = { target: 'account.userlevel', type: 'number', min: 0 };
        const number = renderField(data.options.edit[2], data, 2);
        assert.equal(number.attr('type'), 'number');
        assert.strictEqual(number.attr('min'), undefined); // should have been '0'
    });

    QUnit.test('query-backed fields render a select from the provided list', assert => {
        const data = insertData();
        const field = {
            target: 'account.userlevel',
            query: 'SELECT 0 AS id, \'standard\' AS name UNION ALL SELECT 10, \'admin\'',
            list: { items: [[0, 'standard'], [10, 'admin']] },
        };
        const select = renderField(field, data, 3);
        assert.equal(select.prop('nodeName'), 'SELECT');
        // optional select gets an empty leading option and selects nothing
        assert.equal(select.find('option').length, 3);
        assert.equal(select.prop('selectedIndex'), -1);
        assert.ok(lists[field.query]);
    });

    QUnit.test('required selects omit the empty option', assert => {
        const data = insertData();
        const field = {
            target: 'account.userlevel',
            required: true,
            query: 'SELECT 0 AS id',
            list: { items: [[0, 'standard']] },
        };
        const select = renderField(field, data, 3);
        assert.equal(select.find('option').length, 1);
        assert.ok(select.prop('required'));
    });
});
