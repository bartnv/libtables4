/*
 * Interaction flow tests: the client's write paths (doEdit/checkEdit,
 * doInsert, doAction, doSelect, doDelete, doSearch, doNext) wired to the
 * mocked transport. These close the loop with the PHP API contract tests:
 * the client must post exactly what those tests proved the server consumes.
 *
 * window.alert/window.confirm are stubbed with recorders — real dialogs
 * would block the test run; the stubs let us assert on the prompts instead.
 */

let LT_realDialogs = null;
let LT_dialogLog = null;

function stubDialogs(confirmResult) {
    LT_realDialogs = { alert: window.alert, confirm: window.confirm };
    LT_dialogLog = { alert: [], confirm: [] };
    window.alert = msg => LT_dialogLog.alert.push(String(msg));
    window.confirm = msg => { LT_dialogLog.confirm.push(String(msg)); return confirmResult; };
}

function restoreDialogs() {
    if (LT_realDialogs) {
        window.alert = LT_realDialogs.alert;
        window.confirm = LT_realDialogs.confirm;
        LT_realDialogs = null;
        LT_dialogLog = null;
    }
}

/** Render the canned table (optionally with overridden options) in the fixture. */
function interactionFixture(dataOverrides) {
    resetClientState();
    const data = makeTableData(dataOverrides || {});
    installAjaxMock(routeByUrl({ gettable: data }));
    const div = $('<div class="lt-div" data-source="apit:accounts">').appendTo('#qunit-fixture');
    loadTable(div, div.data());
    return {
        div: div,
        table: div.find('table'),
        data: tables['apit:accounts'].data,
        row1cell: i => div.find('tr[data-rowid="1"] td.lt-data').eq(i),
    };
}

QUnit.module('checkEdit()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreDialogs(); restoreNavigatorLanguage(); });

    QUnit.test('posts inlineedit and updates the cache without re-rendering the cell', assert => {
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username' } } } });
        respondWith(routeByUrl({
            inlineedit: { rows: [[1, 'newname', 'A. User', 5]], input: 'newname', querytime: 1 },
        }));
        const cell = f.row1cell(0);
        const input = $('<input type="text">').val('newname');

        checkEdit(cell, input);

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=inlineedit&src=apit:accounts');
        assert.equal(opts.data.col, 1);
        assert.equal(opts.data.row, 1);
        assert.equal(opts.data.val, 'newname');

        // The cache holds the new value and the checksum is invalidated
        assert.equal(f.data.rows[0][1], 'newname');
        assert.equal(f.data.crc, '-');
        assert.equal(cell.text(), 'newname');

        // Characterisation: the success handler runs synchronously BEFORE the
        // epilogue, which re-sets the text and adds lt-notsaved afterwards —
        // so the "unsaved" marker is present even though the save succeeded.
        assert.ok(cell.hasClass('lt-notsaved'));
        // The old row was mutated before updateRow() ran, so the cell node
        // itself is never replaced for the edited column.
        assert.strictEqual(f.div.find('tr[data-rowid="1"] td.lt-data').eq(0)[0], cell[0]);
    });

    QUnit.test('applies server-side changes in other columns', assert => {
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username' } } } });
        respondWith(routeByUrl({
            inlineedit: { rows: [[1, 'newname', 'SERVER CHANGED', 5]], input: 'newname', querytime: 1 },
        }));
        const cell = f.row1cell(0);
        checkEdit(cell, $('<input type="text">').val('newname'));

        assert.equal(f.row1cell(1).text(), 'SERVER CHANGED');
        assert.equal(f.row1cell(1).css('background-color'), 'rgb(0, 128, 0)');
    });

    QUnit.test('a required empty value blocks the request and alerts', assert => {
        stubDialogs();
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username', required: true } } } });
        const callsBefore = ajaxCalls().length;

        const result = checkEdit(f.row1cell(0), $('<input type="text">').val(''));

        assert.false(result);
        assert.equal(ajaxCalls().length, callsBefore); // no request
        assert.equal(LT_dialogLog.alert.length, 1);
        assert.ok(LT_dialogLog.alert[0].includes('Field 1 may not be empty'));
    });

    QUnit.test('an unchanged value does not post', assert => {
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username' } } } });
        const callsBefore = ajaxCalls().length;
        const cell = f.row1cell(0);
        const cellNode = cell[0];

        checkEdit(cell, $('<input type="text">').val('alice'), 'alice');

        assert.equal(ajaxCalls().length, callsBefore);
        assert.equal(cell.text(), 'alice'); // restored
        assert.strictEqual(f.div.find('tr[data-rowid="1"] td.lt-data').eq(0)[0], cellNode);
    });

    QUnit.test('checkbox edits map to the configured true/false values', assert => {
        const f = interactionFixture({
            options: { edit: { 1: { target: 'account.active', type: 'checkbox', truevalue: 'yes', falsevalue: 'no' } } },
        });
        respondWith(routeByUrl({
            inlineedit: { rows: [[1, true, 'A. User', 5]], input: 'yes', querytime: 1 },
        }));

        checkEdit(f.row1cell(0), $('<input type="checkbox">').prop('checked', true));

        assert.equal(ajaxCalls()[1].data.val, 'yes');
        // The response's truevalue echo is normalised to a real boolean
        assert.strictEqual(f.data.rows[0][1], true);
    });
});

QUnit.module('doEdit()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreNavigatorLanguage(); });

    QUnit.test('replaces the cell content with an edit box for the current value', assert => {
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username' } } } });
        const cell = f.row1cell(0);

        doEdit(cell);

        assert.ok(cell.hasClass('lt-editing'));
        const input = cell.find('#editbox');
        assert.equal(input.length, 1);
        assert.equal(input.attr('type'), 'text');
        assert.equal(input.val(), 'alice');
    });

    QUnit.test('full flow: edit, change, blur posts the new value', assert => {
        const f = interactionFixture({ options: { edit: { 1: { target: 'account.username' } } } });
        respondWith(routeByUrl({
            inlineedit: { rows: [[1, 'changed', 'A. User', 5]], input: 'changed', querytime: 1 },
        }));
        const cell = f.row1cell(0);
        doEdit(cell);
        const input = cell.find('#editbox');
        input.val('changed').trigger('blur');

        assert.equal(ajaxCalls()[1].data.val, 'changed');
        assert.equal(cell.text(), 'changed');
        assert.notOk(cell.hasClass('lt-editing')); // cleared after a successful save
    });
});

QUnit.module('doInsert()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreDialogs(); restoreNavigatorLanguage(); });

    function insertFixture(insertOverrides) {
        const options = {
            edit: {
                1: { target: 'account.username', required: true },
                2: { target: 'account.realname' },
            },
            insert: Object.assign({ include: 'edit' }, insertOverrides || {}),
        };
        const f = interactionFixture({ options: options });
        respondWith(routeByUrl({
            insertrow: {
                rows: [[1, 'alice', 'A. User', 5], [2, 'bob<b>', null, 7], [3, 'carol', 'Carol C', 0]],
                crc: 888,
                querytime: 1,
            },
        }));
        f.usernameInput = f.div.find('input[name="account.username"]');
        f.realnameInput = f.div.find('input[name="account.realname"]');
        f.button = f.div.find('.lt-insert-button');
        return f;
    }

    QUnit.test('posts the form as FormData with table:column keys and applies the response', assert => {
        const f = insertFixture();
        f.usernameInput.val('carol');
        f.realnameInput.val('Carol C');

        doInsert(f.button);

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=insertrow&src=apit:accounts');
        assert.ok(opts.data instanceof FormData);
        assert.equal(opts.data.get('account:username'), 'carol');
        assert.equal(opts.data.get('account:realname'), 'Carol C');
        assert.strictEqual(opts.processData, false);
        assert.strictEqual(opts.contentType, false);

        // Response applied: row added, cache updated, form cleared
        assert.equal(f.div.find('tbody tr[data-rowid="3"]').length, 1);
        assert.equal(tables['apit:accounts'].data.crc, 888);
        assert.equal(f.usernameInput.val(), '');
    });

    QUnit.test('an empty required field alerts and posts nothing', assert => {
        stubDialogs();
        const f = insertFixture();
        const callsBefore = ajaxCalls().length;

        doInsert(f.button);

        assert.equal(ajaxCalls().length, callsBefore);
        assert.equal(LT_dialogLog.alert.length, 1);
        assert.ok(LT_dialogLog.alert[0].includes('username may not be empty'));
    });

    QUnit.test('hidden insert fields are appended to the form data', assert => {
        const f = insertFixture({ hidden: [{ target: 'account.active', value: 1 }] });
        f.usernameInput.val('carol');

        doInsert(f.button);

        assert.strictEqual(ajaxCalls()[1].data.get('account:active'), '1');
    });

    QUnit.test('noclear keeps the inputs filled after a successful insert', assert => {
        const f = insertFixture({ noclear: true });
        f.usernameInput.val('carol');

        doInsert(f.button);

        assert.equal(f.usernameInput.val(), 'carol');
    });
});

QUnit.module('doAction()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreDialogs(); restoreNavigatorLanguage(); });

    QUnit.test('table actions post type=table and force a refresh', assert => {
        const f = interactionFixture({ options: { tableaction: { text: 'Go' } } });
        respondWith(routeByUrl({ action: {}, refreshtable: { nochange: 1 } }));

        doAction(f.div.find('.lt-tableaction')[0]);

        // Calls: initial loadTable, the action, then the forced refresh
        assert.equal(ajaxCalls().length, 3);
        assert.equal(ajaxCalls()[1].url,
            'libtables-api.php?tab=testtab&mode=action&src=apit:accounts');
        assert.equal(ajaxCalls()[1].data.type, 'table');
        assert.equal(ajaxCalls()[1].data.params, '');
        assert.ok(ajaxCalls()[2].url.includes('mode=refreshtable'));
    });

    QUnit.test('an addparam is base64-encoded into the params field', assert => {
        const f = interactionFixture({ options: { tableaction: { text: 'Go' } } });
        respondWith(routeByUrl({ action: {}, refreshtable: { nochange: 1 } }));

        doAction(f.div.find('.lt-tableaction')[0], 'myparam');

        assert.equal(ajaxCalls()[1].data.params, btoa('[ "myparam" ]'));
    });

    QUnit.test('row actions post the action id and row id (with a duplicated tab parameter)', assert => {
        const f = interactionFixture({ options: { rowaction: [{ text: 'Rename' }] } });
        respondWith(routeByUrl({ action: { row: [1, 'admin', 'A. User', 5] }, refreshtable: { nochange: 1 } }));

        doAction(f.div.find('.lt-rowaction')[0]);

        assert.equal(ajaxCalls()[1].data.type, 'row');
        assert.equal(ajaxCalls()[1].data.action, 0);
        assert.equal(ajaxCalls()[1].data.row, 1);
        // Characterisation: the rowaction URL duplicates the tab parameter
        // (the tableaction branch above has it only once)
        assert.equal(ajaxCalls()[1].url,
            'libtables-api.php?tab=testtab&tab=testtab&mode=action&src=apit:accounts');
        assert.equal(ajaxCalls().length, 3); // followed by the forced refresh
    });

    QUnit.test('alert output reaches the alert() dialog', assert => {
        stubDialogs();
        const f = interactionFixture({ options: { tableaction: { text: 'Go', output: 'alert' } } });
        respondWith(routeByUrl({ action: { output: 'All done' }, refreshtable: { nochange: 1 } }));

        doAction(f.div.find('.lt-tableaction')[0]);

        assert.deepEqual(LT_dialogLog.alert, ['All done']);
    });
});

QUnit.module('doSelect()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreNavigatorLanguage(); });

    QUnit.test('posts the row id and the checked state', assert => {
        const f = interactionFixture({
            options: { selectany: { linktable: 'account_group', id: 1, fields: ['account_id', 'group_id'] } },
        });
        respondWith(routeByUrl({ select: { status: 'ok' } }));
        const checkbox = f.div.find('tr[data-rowid="1"] input[type=checkbox]');
        checkbox.prop('checked', true);

        doSelect(checkbox[0]);

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=select&src=apit:accounts');
        assert.strictEqual(opts.data.id, 1);
        assert.strictEqual(opts.data.link, true);
    });
});

QUnit.module('doDelete()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreDialogs(); restoreNavigatorLanguage(); });

    QUnit.test('posts the row id and applies the removal', assert => {
        const f = interactionFixture({ options: { delete: { table: 'account' } } });
        respondWith(routeByUrl({ deleterow: { status: 'ok', crc: 555 } }));

        doDelete(f.div.find('tr[data-rowid="2"] .lt-delete')[0]);

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=deleterow&src=apit:accounts');
        assert.equal(opts.data.id, 2);

        // The row animates out; the cache is updated immediately
        assert.ok(f.div.find('tr[data-rowid="2"]').hasClass('notransition'));
        assert.equal(tables['apit:accounts'].data.rows.length, 1);
        assert.equal(tables['apit:accounts'].data.crc, 555);
    });

    QUnit.test('a declined confirmation blocks the request', assert => {
        stubDialogs(false);
        const f = interactionFixture({ options: { delete: { table: 'account', confirm: 'Delete #0?' } } });
        const callsBefore = ajaxCalls().length;

        doDelete(f.div.find('tr[data-rowid="2"] .lt-delete')[0]);

        assert.equal(ajaxCalls().length, callsBefore);
        assert.deepEqual(LT_dialogLog.confirm, ['Delete 2?']);
    });

    QUnit.test('an accepted confirmation lets the delete proceed', assert => {
        stubDialogs(true);
        const f = interactionFixture({ options: { delete: { table: 'account', confirm: 'Delete #0?' } } });
        respondWith(routeByUrl({ deleterow: { status: 'ok', crc: 555 } }));

        doDelete(f.div.find('tr[data-rowid="2"] .lt-delete')[0]);

        assert.equal(ajaxCalls()[1].data.id, 2);
        assert.deepEqual(LT_dialogLog.confirm, ['Delete 2?']);
    });
});

QUnit.module('doSearch()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreNavigatorLanguage(); });

    function searchFixture(searchOptionsOverrides) {
        const f = interactionFixture();
        respondWith(routeByUrl({ search: { status: 'ok' }, refreshtable: { nochange: 1 } }));
        const searchOptions = Object.assign({
            target: 'result',
            fields: [{ name: 'username', label: 'Username' }, { name: 'realname', label: 'Realname' }],
        }, searchOptionsOverrides || {});
        const searchDiv = $('<div class="lt-search" data-source="apisearch:find">')
            .attr('data-options', btoa(JSON.stringify(searchOptions)))
            .appendTo('#qunit-fixture');
        const form = $('<div class="lt-search-form">').appendTo(searchDiv);
        form.append('<input name="username" value="admin">');
        form.append('<input name="realname" value="">');
        if (searchOptions.controls) form.append('<input class="lt-search-limit" value="5">');
        const submit = $('<input type="button" class="lt-search-form-submit">').appendTo(form);
        f.submit = submit[0];
        return f;
    }

    QUnit.test('collects the filled fields, stores state and refreshes the target', assert => {
        const f = searchFixture();
        f.div.attr('id', 'result'); // the refresh target is the rendered table's wrapper

        doSearch.call(f.submit);

        const opts = ajaxCalls()[1];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=search&src=apisearch:find');
        assert.deepEqual(opts.data.fields, [{ name: 'username', value: 'admin' }]); // empty field skipped

        const state = JSON.parse(sessionStorage.getItem('lt_search:apisearch:find'));
        assert.deepEqual(state.fields, [{ name: 'username', value: 'admin' }]);

        // The target table is force-refreshed after a successful search
        assert.equal(ajaxCalls().length, 3);
        assert.ok(ajaxCalls()[2].url.includes('mode=refreshtable&src=apit:accounts'));
    });

    QUnit.test('a configured limit control is included', assert => {
        const f = searchFixture({ controls: { limit: true } });
        f.div.attr('id', 'result');

        doSearch.call(f.submit);

        assert.equal(ajaxCalls()[1].data.limit, '5');
        const state = JSON.parse(sessionStorage.getItem('lt_search:apisearch:find'));
        assert.equal(state.limit, '5');
    });

    QUnit.test('targets containing a colon are silently not refreshed (characterisation)', assert => {
        // doSearch refreshes via $('#' + options.target). Table targets are
        // of the form block:tag, and jQuery resolves such an id selector to
        // an EMPTY collection without throwing — the success handler runs to
        // completion, but the target is never refreshed and nothing indicates
        // the failure. Search blocks must use a colon-free wrapper id.
        const f = searchFixture({ target: 'apit:accounts' });
        const callsBefore = ajaxCalls().length;

        doSearch.call(f.submit);

        assert.equal($('#apit:accounts').length, 0); // the selector matches nothing
        assert.equal(ajaxCalls().length, callsBefore + 1); // the search posted, no refresh
        assert.ok(sessionStorage.getItem('lt_search:apisearch:find')); // state was stored
    });
});

QUnit.module('doNext()', hooks => {
    hooks.beforeEach(() => { restoreNavigatorLanguage(); resetClientState(); setNavigatorLanguage('en-US'); });
    hooks.afterEach(() => { restoreAjax(); restoreDialogs(); restoreNavigatorLanguage(); });

    function stepFixture() {
        resetClientState();
        tables['apistep:step'] = { options: { fields: [['color', 'Colour']], next: 'hello' } };
        const block = $('<div id="block_apistep" class="lt-block">').appendTo('#qunit-fixture');
        const control = $('<div class="lt-control" data-source="apistep:step">').appendTo(block);
        control.append('<input class="lt-control-field" name="color" value="red">');
        const button = $('<input type="button" class="lt-control-button">').appendTo(control);
        return { block: block, button: button[0] };
    }

    QUnit.test('posts the control fields and replaces the block on replace', assert => {
        const f = stepFixture();
        installAjaxMock(routeByUrl({ donext: { replace: '<p>hello world</p>' } }));

        doNext(f.button);

        const opts = ajaxCalls()[0];
        assert.equal(opts.url, 'libtables-api.php?tab=testtab&mode=donext&src=apistep:step');
        assert.strictEqual(opts.data.prev, false);
        assert.equal(opts.data.field_color, 'red');

        // The block element was replaced by the returned HTML
        assert.equal($('#block_apistep').length, 0);
        assert.equal($('#qunit-fixture p').text(), 'hello world');
    });

    QUnit.test('an error response alerts and leaves the block intact', assert => {
        stubDialogs();
        const f = stepFixture();
        installAjaxMock(routeByUrl({ donext: { error: 'Step not complete' } }));

        doNext(f.button);

        assert.deepEqual(LT_dialogLog.alert, ['Error: Step not complete']);
        assert.equal($('#block_apistep').length, 1);
    });

    QUnit.test('stepping back posts prev=true', assert => {
        const f = stepFixture();
        installAjaxMock(routeByUrl({ donext: { replace: '<p>hello world</p>' } }));

        doNext(f.button, true);

        assert.strictEqual(ajaxCalls()[0].data.prev, true);
    });
});
