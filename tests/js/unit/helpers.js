/*
 * Helper-function tests: escape(), tr(), generateId(), replaceHashes(),
 * replaceHashesTable().
 *
 * Semantics are pinned to match the PHP-side characterisation where the two
 * implementations overlap; deliberate divergences are commented as such.
 */

// navigator.language is read-only in practice and depends on the machine
// running the browser, so tests that exercise tr()'s translations override it
// and restore it afterwards.
let LT_originalNavigatorLanguage = null;

function setNavigatorLanguage(lang) {
    if (LT_originalNavigatorLanguage === null) {
        LT_originalNavigatorLanguage = navigator.language;
    }
    Object.defineProperty(navigator, 'language', { value: lang, configurable: true });
}

function restoreNavigatorLanguage() {
    delete navigator.language; // removes the own property; the real one returns
    LT_originalNavigatorLanguage = null;
}

QUnit.module('escape()', () => {
    QUnit.test("escapes < and both double quotes, but leaves > alone", assert => {
        // escape() replaces only '<' and '"' — every double quote, and no
        // '>' (the first version of this test wrongly expected '&gt;').
        assert.strictEqual(escape('<a "b">'), '&lt;a &quot;b&quot;>');
        assert.strictEqual(escape('<x>'), '&lt;x>');
        assert.strictEqual(escape("it's"), "it's"); // single quotes untouched
    });
    QUnit.test('returns non-strings untouched', assert => {
        assert.strictEqual(escape(5), 5);
        assert.strictEqual(escape(null), null);
        assert.strictEqual(escape(undefined), undefined);
    });
});

QUnit.module('tr()', hooks => {
    hooks.beforeEach(() => restoreNavigatorLanguage());
    hooks.afterEach(() => restoreNavigatorLanguage());

    QUnit.test('translates for Dutch locales', assert => {
        setNavigatorLanguage('nl-NL');
        assert.equal(tr('Total'), 'Totaal');
        assert.equal(tr('Insert'), 'Toevoegen');
        assert.equal(tr('Next'), 'Volgende');
        assert.equal(tr('Previous'), 'Vorige');
        assert.equal(tr('Field'), 'Veld');
        assert.equal(tr('may not be empty'), 'mag niet leeg zijn');
    });

    QUnit.test('accepts the bare nl locale too', assert => {
        setNavigatorLanguage('nl');
        assert.equal(tr('Page'), 'Pagina');
    });

    QUnit.test('passes everything through for other locales', assert => {
        setNavigatorLanguage('en-US');
        assert.equal(tr('Total'), 'Total');
        assert.equal(tr('Insert'), 'Insert');
    });

    QUnit.test('passes unknown strings through unchanged', assert => {
        setNavigatorLanguage('nl-NL');
        assert.equal(tr('No such string'), 'No such string');
    });
});

QUnit.module('generateId()', () => {
    QUnit.test('returns random base64 of the requested size', assert => {
        let id = generateId(8);
        assert.equal(typeof id, 'string');
        assert.ok(id.length > 0);
        // '+' is mapped to '-' for URL-safety; restore it before decoding
        assert.equal(atob(id.replace(/-/g, '+')).length, 8);
        assert.notEqual(generateId(8), generateId(8));
    });

    QUnit.test('maps only the first + to - (characterisation)', assert => {
        // generateId() uses String.replace() without the /g flag, so a base64
        // value containing multiple '+' keeps all but the first. To get '+'
        // into the base64 output deterministically, the random bytes must
        // encode to '++++' — that is [0xfb, 0xef, 0xbe]: three bytes whose
        // 24 bits form four 111110 groups (base64 index 62 = '+').
        const real = crypto.getRandomValues;
        crypto.getRandomValues = arr => { arr.set([0xfb, 0xef, 0xbe]); return arr; };
        try {
            assert.equal(generateId(3), '-+++');
        } finally {
            crypto.getRandomValues = real;
        }
    });
});

QUnit.module('replaceHashes()', () => {
    QUnit.test('substitutes #id and indexed values', assert => {
        const row = [7, 'alice'];
        assert.equal(replaceHashes('Row #id: Row #0', row), 'Row 7: Row 7');
        assert.equal(replaceHashes('#1', row), 'alice');
        assert.equal(replaceHashes('#0 and #1', row), '7 and alice');
    });

    QUnit.test('leaves unmatched placeholders alone', assert => {
        assert.equal(replaceHashes('#9', [1, 'a']), '#9');
        assert.equal(replaceHashes('no hashes here', [1, 'a']), 'no hashes here');
    });

    QUnit.test('returns the input unchanged when it holds no hash', assert => {
        assert.equal(replaceHashes('plain', [1, 'a']), 'plain');
    });

    QUnit.test('renders null cells as empty strings', assert => {
        assert.equal(replaceHashes('x#1y', [1, null]), 'xy');
    });

    QUnit.test('multi-digit placeholders survive a too-short row (parity with PHP)', assert => {
        // Substitution runs from the highest index down to #0, but '#1' must
        // not fire inside '#10' just because the row ends at 2 columns.
        assert.equal(replaceHashes('#10', [7, 'alice']), '#10');
    });

    QUnit.test('multi-digit placeholders resolve when the column exists (parity with PHP)', assert => {
        let row = ['c0', 'c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8', 'c9', 'c10'];
        assert.equal(replaceHashes('#10', row), 'c10');
        assert.equal(replaceHashes('#1 #10 #0', row), 'c1 c10 c0');
    });

    QUnit.test('hashes inside values do not contaminate (divergence from PHP)', assert => {
        // JS escapes '#' inside substituted values via a NUL round-trip, so a
        // value containing a placeholder is inserted literally. PHP's
        // lt_replace_hashes() lacks this guard and double-substitutes
        // ('#0 #1' becomes '1 1' there); this is a deliberate divergence.
        assert.equal(replaceHashes('#0 #1', [1, '#0']), '1 #0');
    });

    QUnit.test('returntype hands back the raw cell value', assert => {
        assert.strictEqual(replaceHashes('#0', [7, 'a'], true), 7);
        assert.strictEqual(replaceHashes('#1', [7, 'a'], true), 'a');
        // Partial strings still go through the string path
        assert.equal(replaceHashes('x#0', [7, 'a'], true), 'x7');
    });
});

QUnit.module('replaceHashesTable()', () => {
    QUnit.test('substitutes the row counter #n', assert => {
        assert.equal(replaceHashesTable('row #n', 3), 'row 3');
    });

    QUnit.test('combines the counter with row placeholders', assert => {
        assert.equal(replaceHashesTable('#n: #0', 2, [9, 'x']), '2: 9');
    });

    QUnit.test('passes strings without hashes through', assert => {
        assert.equal(replaceHashesTable('plain', 1), 'plain');
    });
});
