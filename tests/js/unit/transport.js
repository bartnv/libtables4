/*
 * Transport/state tests: loadTable(), refreshTable(), updateTable() and
 * updateRow(), driven by a synchronous $.ajax/$.post mock that replays the
 * JSON shapes pinned by the PHP API contract tests.
 *
 * The mock records every call (method, url, data) so the client→server
 * direction of the contract is asserted too. Success callbacks are invoked
 * synchronously, which keeps the tests deterministic; the code under test
 * only uses success/error callbacks, never promises.
 */

let LT_ajaxMock = null;

function installAjaxMock(responder) {
    restoreAjax();
    LT_ajaxMock = { calls: [], responder: responder, realAjax: $.ajax, realPost: $.post };
    const handler = function (opts) {
        LT_ajaxMock.calls.push(opts);
        const response = LT_ajaxMock.responder(opts);
        // jQuery invokes success/error with `this` set to the request's
        // context option (the settings object when none is given); the
        // libtables callbacks rely on this for their DOM access.
        const context = opts.context || opts;
        if (response === undefined) {
            if (opts.error) opts.error.call(context, {}, 'error', null);
            return;
        }
        opts.success.call(context, response, 'success', {});
    };
    $.ajax = handler;
    $.post = handler;
}

function restoreAjax() {
    if (LT_ajaxMock) {
        $.ajax = LT_ajaxMock.realAjax;
        $.post = LT_ajaxMock.realPost;
        LT_ajaxMock = null;
    }
}

function ajaxCalls() {
    return LT_ajaxMock ? LT_ajaxMock.calls : [];
}

function respondWith(responder) {
    LT_ajaxMock.responder = responder;
}

/** Build a responder that routes on the mode= parameter of the URL. */
function routeByUrl(responses) {
    return function (opts) {
        const mode = (opts.url.match(/mode=([a-z]+)/) || [])[1];
        return responses[mode];
    };
}

QUnit.module('loadTable()', hooks => {
    hooks.beforeEach(() => { resetClientState(); installAjaxMock(() => makeTableData()); });
    hooks.afterEach(() => restoreAjax());

    QUnit.test('requests gettable and renders the response', assert => {
        const div = $('<div class="lt-div" data-source="apit:accounts">Loading table accounts...</div>').appendTo('#qunit-fixture');

        loadTable(div, div.data());

        assert.equal(ajaxCalls().length, 1);
        const opts = ajaxCalls()[0];
        assert.equal(opts.method, 'post');
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=gettable&src=apit:accounts');
        assert.equal(opts.dataType, 'json');

        // After the (synchronous) response the table replaced the placeholder
        assert.equal(div.find('table.lt-table').length, 1);
        assert.equal(div.find('.lt-title').text(), 'Accounts');
        assert.equal(div.find('tbody tr.lt-row').length, 2);
        assert.equal(tables['apit:accounts'].data.crc, 12345);
        assert.equal(tables['apit:accounts'].doingajax, false);
    });

    QUnit.test('server errors render a generic message without leaking details', assert => {
        respondWith(() => ({ error: 'SQL boom: near "FROM"' }));
        const div = $('<div class="lt-div" data-source="apit:accounts">').appendTo('#qunit-fixture');

        loadTable(div, div.data());

        assert.ok(div.text().includes('Error from server while loading table'));
        assert.notOk(div.text().includes('SQL boom'));
        assert.equal(tables['apit:accounts'].doingajax, false);
    });

    QUnit.test('embedded tables render without any request', assert => {
        const data = makeTableData();
        const div = $('<div class="lt-div" data-source="apit:accounts">')
            .attr('data-embedded', btoa(JSON.stringify(data)))
            .appendTo('#qunit-fixture');

        loadTable(div, div.data());

        assert.equal(ajaxCalls().length, 0);
        assert.equal(div.find('tbody tr.lt-row').length, 2);
        assert.equal(tables['apit:accounts'].data.crc, 12345);
        // Characterisation: the code intends to drop the embedded attribute
        // with removeAttr('embedded'), but the attribute is data-embedded,
        // so the removal is a no-op and the payload stays in the DOM.
        assert.ok(div.attr('data-embedded'));
    });
});

QUnit.module('refreshTable()', hooks => {
    hooks.beforeEach(() => { resetClientState(); installAjaxMock(() => makeTableData()); });
    hooks.afterEach(() => restoreAjax());

    function renderedFixture() {
        const div = $('<div class="lt-div" data-source="apit:accounts">').appendTo('#qunit-fixture');
        loadTable(div, div.data());
        return { div: div, table: div.find('table') };
    }

    QUnit.test('posts the current checksum and reacts to nochange', assert => {
        const { table } = renderedFixture();

        respondWith(routeByUrl({ refreshtable: { nochange: 1 } }));
        refreshTable(table, 'apit:accounts');

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=refreshtable&src=apit:accounts');
        assert.equal(opts.data.crc, 12345);
        // Nothing changed: rows stay, the in-progress flag is cleared
        assert.equal(table.find('tbody tr.lt-row').length, 2);
        assert.equal(tables['apit:accounts'].doingajax, false);
    });

    QUnit.test('applies changed rows through updateTable', assert => {
        const { table } = renderedFixture();

        respondWith(routeByUrl({
            refreshtable: {
                headers: ['id', 'username', 'realname', 'userlevel'],
                rows: [[1, 'alice', 'A. User', 6]],
                crc: 999,
                querytime: 1,
                options: {},
            },
        }));
        refreshTable(table, 'apit:accounts');

        // Row 1's changed cell was re-rendered; row 2 is pending removal
        const row1 = table.find('tbody tr[data-rowid="1"]');
        assert.equal(row1.children().eq(2).text(), '6');
        assert.equal(row1.children().eq(2).css('background-color'), 'rgb(0, 128, 0)');
        const row2 = table.find('tbody tr[data-rowid="2"]');
        assert.ok(row2.hasClass('notransition'));
        assert.equal(row2.css('background-color'), 'rgb(255, 0, 0)');

        // Cache state follows the response
        assert.equal(tables['apit:accounts'].data.crc, 999);
        assert.equal(tables['apit:accounts'].data.rows.length, 1);
    });

    QUnit.test('reloads the table when the column count changes', assert => {
        const { div, table } = renderedFixture();

        respondWith(routeByUrl({
            refreshtable: {
                headers: ['id', 'username', 'realname', 'userlevel', 'extra'],
                rows: [[1, 'a', 'b', 1, 'c']],
                crc: 777,
                querytime: 1,
                options: {},
            },
            gettable: makeTableData(),
        }));
        refreshTable(table, 'apit:accounts');

        // Sequence: initial load, the refresh, then the reload issued by the
        // column-count-changed branch. Note that branch first copies the
        // refresh response into the cache, then loadTable() discards it by
        // rebuilding the cache entry from scratch.
        assert.equal(ajaxCalls().length, 3);
        assert.ok(ajaxCalls()[1].url.includes('mode=refreshtable'));
        assert.ok(ajaxCalls()[2].url.includes('mode=gettable'));
        assert.equal(div.find('tbody tr.lt-row').length, 2); // re-rendered from gettable
    });

    QUnit.test('skips when autorefresh is disabled', assert => {
        const { table } = renderedFixture();
        tables['apit:accounts'].data.options.autorefresh = false;

        refreshTable(table, 'apit:accounts');
        assert.equal(ajaxCalls().length, 1); // only the initial loadTable
    });

    QUnit.test('skips while another request is in progress', assert => {
        const { table } = renderedFixture();
        tables['apit:accounts'].doingajax = true;

        refreshTable(table, 'apit:accounts');
        assert.equal(ajaxCalls().length, 1);
        assert.equal(tables['apit:accounts'].doingajax, true); // unchanged
    });

    QUnit.test('reports server errors without touching the DOM', assert => {
        const { table } = renderedFixture();

        respondWith(routeByUrl({ refreshtable: { error: 'SQL boom' } }));
        refreshTable(table, 'apit:accounts');

        assert.equal(table.find('tbody tr.lt-row').length, 2); // unchanged
        assert.equal(tables['apit:accounts'].data.crc, 12345);
        assert.equal(tables['apit:accounts'].doingajax, false);
    });
});

QUnit.module('updateTable()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });

    function renderedTbody() {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData();
        renderTbody(tbody, data);
        return { tbody: tbody, data: data };
    }

    QUnit.test('updates changed rows in place', assert => {
        const { tbody, data } = renderedTbody();
        updateTable(tbody, data, [[1, 'alice', 'Changed', 5], [2, 'bob<b>', null, 7]]);
        assert.equal(tbody.find('tr[data-rowid="1"]').children().eq(1).text(), 'Changed');
        assert.equal(tbody.find('tr[data-rowid="1"]').children().eq(1).css('background-color'), 'rgb(0, 128, 0)');
        assert.equal(tbody.find('tr[data-rowid="2"]').children().eq(0).text(), 'bob<b>'); // untouched
    });

    QUnit.test('appends added rows and marks removed rows for deletion', assert => {
        const { tbody, data } = renderedTbody();
        updateTable(tbody, data, [[1, 'alice', 'A. User', 5], [3, 'carol', 'C. User', 1]]);

        const added = tbody.find('tr[data-rowid="3"]');
        assert.equal(added.length, 1);
        assert.equal(added.children().eq(0).text(), 'carol');

        const removed = tbody.find('tr[data-rowid="2"]');
        assert.equal(removed.length, 1); // removal is animated asynchronously
        assert.ok(removed.hasClass('notransition'));
        assert.equal(removed.css('background-color'), 'rgb(255, 0, 0)');
    });

    QUnit.test('shows the empty placeholder when all rows disappear', assert => {
        const { tbody, data } = renderedTbody();
        data.options.emptytabletext = 'Nothing here';
        updateTable(tbody, data, []);
        assert.equal(tbody.find('.lt-empty-placeholder').length, 1);
    });
});

QUnit.module('updateRow()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });

    QUnit.test('replaces only the cells that changed', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData();
        renderTbody(tbody, data);

        updateRow(data, tbody, [1, 'alice', 'A. User', 5], [1, 'alice', 'Changed', 5]);

        const row = tbody.find('tr[data-rowid="1"]');
        assert.equal(row.children().eq(0).text(), 'alice');  // untouched
        assert.equal(row.children().eq(1).text(), 'Changed');
        assert.equal(row.children().eq(1).css('background-color'), 'rgb(0, 128, 0)');
        assert.equal(row.children().eq(2).text(), '5');      // untouched
    });

    QUnit.test('does nothing when nothing changed', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData();
        renderTbody(tbody, data);

        // Node identity: an unchanged row must not be re-rendered
        const cell = tbody.find('tr[data-rowid="1"]').children().eq(1)[0];
        updateRow(data, tbody, [1, 'alice', 'A. User', 5], [1, 'alice', 'A. User', 5]);
        assert.strictEqual(tbody.find('tr[data-rowid="1"]').children().eq(1)[0], cell);
    });

    QUnit.test('updates the document title from the pagetitle option', assert => {
        const tbody = $('<tbody>').appendTo('#qunit-fixture');
        const data = makeTableData({ options: { pagetitle: 'User #1' } });
        renderTbody(tbody, data);

        const previousTitle = document.title;
        try {
            updateRow(data, tbody, [1, 'alice', 'A. User', 5], [1, 'alice', 'Changed', 5]);
            assert.equal(document.title, 'User alice');
        } finally {
            document.title = previousTitle;
        }
    });
});
