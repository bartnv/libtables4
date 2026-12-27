/*
 * Condition tests: condition() and arrayCondition().
 *
 * These pin the clientside evaluation semantics and their divergences from
 * the PHP lt_condition()/lt_condition_array(), which the API-side tests in
 * tests/unit/LtConditionTest.php pin. LT_SHOW/LT_HIDE/LT_DISABLE come from
 * libtables.js itself and are already pinned against the PHP constants.
 */

QUnit.module('condition()', () => {
    QUnit.test('two-element conditions show on truth, hide on the action', assert => {
        // Truthy: LT_SHOW regardless of the configured action. PHP returns
        // [TRUE, action] instead, but the effective outcome is the same.
        assert.equal(condition([1, LT_DISABLE]), LT_SHOW);
        assert.equal(condition(['non-empty', LT_HIDE]), LT_SHOW);
        assert.equal(condition([0, LT_DISABLE]), LT_DISABLE);
        assert.equal(condition(['', LT_SHOW]), LT_SHOW);
    });

    QUnit.test('three-element conditions default to hide (parity with PHP)', assert => {
        assert.equal(condition(['a', '==', 'a']), LT_SHOW);
        assert.equal(condition(['a', '==', 'b']), LT_HIDE);
    });

    QUnit.test('four-element conditions show or apply the custom action', assert => {
        assert.equal(condition([1, '==', 1, LT_HIDE]), LT_SHOW);
        assert.equal(condition([1, '==', 2, LT_DISABLE]), LT_DISABLE);
    });

    QUnit.test('single-element conditions diverge from PHP (characterisation)', assert => {
        // PHP: a one-element condition ALWAYS yields hide, even when truthy.
        // JS: the truthy case returns LT_SHOW. The same block configuration
        // therefore behaves differently depending on where it is evaluated.
        assert.equal(condition([true]), LT_SHOW);
        assert.equal(condition([false]), LT_HIDE);
    });

    QUnit.test('malformed conditions fail closed without logging (parity)', assert => {
        // PHP logs and returns [FALSE, LT_HIDE]; JS silently hides.
        assert.equal(condition([]), LT_HIDE);
        assert.equal(condition(['a', '==', 'b', 'c', 'd']), LT_HIDE);
    });
});

QUnit.module('arrayCondition()', () => {
    QUnit.test('comparison operators', assert => {
        assert.true(arrayCondition([2, '<=', 3]));
        assert.true(arrayCondition([5, '>=', 5]));
        assert.false(arrayCondition([5, '<', 3]));
        assert.false(arrayCondition([5, '>', 5]));
        assert.true(arrayCondition(['a', '!=', 'b']));
    });

    QUnit.test('loose equality (parity with PHP)', assert => {
        assert.true(arrayCondition([1, '==', '1']));
        assert.false(arrayCondition([1, '==', 2]));
    });

    QUnit.test('regex operators take bare patterns (divergence from PHP)', assert => {
        // JS compiles the whole right-hand side as a RegExp. PHP uses
        // preg_match with /delimiter/ syntax, so a condition written as
        // '/b/' matches in PHP but not here. Blocks must be written for the
        // side that evaluates them.
        assert.true(arrayCondition(['abc', 'regex', 'b']));
        assert.false(arrayCondition(['abc', 'regex', '/b/']));
        assert.true(arrayCondition(['abc', '!regex', 'z']));
        assert.false(arrayCondition(['abc', '!regex', 'b']));
    });

    QUnit.test('invalid regexes throw instead of failing closed (divergence)', assert => {
        // PHP logs 'Invalid regex' and returns false; JS crashes.
        assert.throws(() => arrayCondition(['abc', 'regex', '/[/']), SyntaxError);
    });

    QUnit.test('unknown operators throw via the console.err typo (characterisation)', assert => {
        // The code calls console.err(), which does not exist; the intended
        // behaviour was a console message plus returning false.
        assert.throws(() => arrayCondition([1, '===', 1]), TypeError);
    });

    QUnit.test('replaces #placeholders against the row', assert => {
        assert.true(arrayCondition(['#0', '==', 'admin'], ['admin', 'extra']));
        assert.false(arrayCondition(['#1', '==', 'admin'], ['admin', 'other']));
    });

    QUnit.test('the right-hand side is replaced with the left value (bug)', assert => {
        // Copy-paste bug: the right-hand side is replaced with `left` instead
        // of `right`, so comparisons between two row columns compare the
        // left value against itself.
        // arrayCondition(['#0', '==', '#1'], ['a', 'b']) correctly compares
        // 'a' == 'b' (false), but evaluates 'a' == 'a' (true):
        assert.true(arrayCondition(['#0', '==', '#1'], ['a', 'b']));
        // The inverse direction is unaffected only when both sides differ in
        // the same way — with equal cells both implementations agree:
        assert.true(arrayCondition(['#0', '==', '#1'], ['a', 'a']));
    });
});
