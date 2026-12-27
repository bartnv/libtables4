/*
 * Shared canned data and client-state reset for the render/transport tests.
 *
 * makeTableData() mirrors the exact JSON shape the API contract tests pinned
 * for mode=gettable on a prepared table (headers/types/rows/options/crc).
 */

function makeTableData(overrides) {
    return Object.assign({
        block: 'apit',
        tag: 'accounts',
        title: 'Accounts',
        headers: ['id', 'username', 'realname', 'userlevel'],
        types: ['integer', 'string', 'string', 'integer'],
        rows: [
            [1, 'alice', 'A. User', 5],
            [2, 'bob<b>', null, 7],
        ],
        options: {},
        crc: 12345,
        querytime: 2,
    }, overrides || {});
}

function resetClientState() {
    tables = {};
    lists = {};
    transl = {};
    lang = 0;
    tab = 'testtab';
    ajaxUrl = 'libtables-api.php';
    sessionStorage.clear();
}
