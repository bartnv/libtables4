/*
 * Client-side filter and sort tests: isFiltered() and sortOnColumn().
 *
 * isFiltered() powers the table's column filter box: filters is an object
 * keyed by column index, values are either RegExp objects or strings with a
 * comparison prefix ('>=', '>', '<=', '<', '='). A row is filtered out when
 * ANY filter does not match.
 */

QUnit.module('isFiltered()', () => {
    const row = [1, 'hello', 5, true];

    QUnit.test('regex filters match against strings', assert => {
        assert.false(isFiltered({ 1: /ell/ }, row, {}));
        assert.true(isFiltered({ 1: /xyz/ }, row, {}));
    });

    QUnit.test('regex filters match against numbers via their string form', assert => {
        assert.false(isFiltered({ 2: /5/ }, row, {}));
        assert.true(isFiltered({ 2: /6/ }, row, {}));
    });

    QUnit.test('regex filters never match null cells', assert => {
        assert.true(isFiltered({ 2: /.*/ }, [1, 'x', null], {}));
    });

    QUnit.test('boolean cells match their string form first', assert => {
        assert.false(isFiltered({ 3: /true/ }, row, {}));
        assert.true(isFiltered({ 3: /false/ }, row, {}));
    });

    QUnit.test('boolean cells match the configured checkbox values', assert => {
        const options = { edit: { 3: { truevalue: 'yes', falsevalue: 'no' } } };
        assert.false(isFiltered({ 3: /yes/ }, row, options));
        assert.false(isFiltered({ 3: /no/ }, [1, 'x', 5, false], options));
        assert.true(isFiltered({ 3: /maybe/ }, row, options));
    });

    QUnit.test('comparison-prefixed string filters', assert => {
        assert.false(isFiltered({ 2: '>=5' }, row, {}));
        assert.true(isFiltered({ 2: '>5' }, row, {}));
        assert.false(isFiltered({ 2: '<=5' }, row, {}));
        assert.true(isFiltered({ 2: '<5' }, row, {}));
        assert.false(isFiltered({ 2: '=5' }, row, {}));
        assert.false(isFiltered({ 2: '=5.0' }, row, {})); // loose == against parseFloat
        assert.true(isFiltered({ 2: '=4' }, row, {}));
    });

    QUnit.test('multiple filters must all match (AND)', assert => {
        assert.false(isFiltered({ 1: /ell/, 2: '>4' }, row, {}));
        assert.true(isFiltered({ 1: /ell/, 2: '>5' }, row, {}));
    });
});

QUnit.module('sortOnColumn()', () => {
    QUnit.test('compares the requested column', assert => {
        assert.equal(sortOnColumn([1, 'a'], [2, 'b'], 0), -1);
        assert.equal(sortOnColumn([2, 'b'], [1, 'a'], 0), 1);
        assert.equal(sortOnColumn([1, 'a'], [1, 'b'], 0), 0);
        assert.equal(sortOnColumn([1, 'a'], [2, 'b'], 1), -1);
    });

    QUnit.test('sorts nulls first in either direction', assert => {
        assert.equal(sortOnColumn([null], [1], 0), -1);
        assert.equal(sortOnColumn([1], [null], 0), 1);
    });

    QUnit.test('compares numbers numerically and strings lexicographically', assert => {
        assert.equal(sortOnColumn([10], [9], 0), 1);
        // '10' < '9' as strings — the same input as numbers would sort the
        // other way around
        assert.equal(sortOnColumn(['10'], ['9'], 0), -1);
    });

    QUnit.test('uses strict equality for the tie check', assert => {
        // 1 === '1' is false, so this is not a tie; the relational compare
        // coerces the string, 1 < '1' becomes 1 < 1 → false → returns 1.
        assert.equal(sortOnColumn([1], ['1'], 0), 1);
        assert.equal(sortOnColumn(['1'], [1], 0), 1); // '1' < 1 → false as well
    });
});
