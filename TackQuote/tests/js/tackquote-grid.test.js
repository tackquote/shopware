/**
 * The shop's side of the size grid (src/Resources/public/tackquote-grid.js): the cart, the
 * quote list, money, text and the theme's colors. The grid itself is tested in TackQuote.
 *
 * Run: node TackQuote/tests/js/tackquote-grid.test.js   (Node 18+, no dependencies)
 */
'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const test = require('node:test');

let refreshed = 0;
global.window = {
    PluginManager: { getPluginInstances: () => [{ fetch: () => (refreshed += 1) }] },
};
global.document = {};
const api = require(path.join(__dirname, '..', '..', 'src', 'Resources', 'public', 'tackquote-grid.js'));
const at = { productId: 'p', checkUrl: '/check', addUrl: '/add', cartUrl: '/cart' };
const lines = [{ id: 'a', quantity: 2, other: 1 }];

test('adding sends ids and quantities only, and refreshes the header cart', async () => {
    let asked;
    let changed = 0;
    const answer = { added: ['a'], refused: [], reasons: {}, cart: { units: { a: 2 }, count: 2 } };
    const cart = api.cartOf(at, async (url, body) => ((asked = [url, body]), answer), () => (changed += 1));
    assert.deepEqual(await cart.add(lines), { unsure: false, ...answer });
    assert.deepEqual(asked, ['/add', { productId: 'p', lines: '[{"id":"a","quantity":2}]' }]);
    assert.equal(changed, 1);
});

test('a refusal means nothing went in; no answer means only the cart can tell', async () => {
    let changed = 0;
    const with_ = (error) => api.cartOf(at, () => Promise.reject(error), () => (changed += 1)).add(lines);
    assert.deepEqual(await with_({ code: 'too_many_requests' }), { added: [], refused: ['a'], reasons: {}, unsure: false, cart: null });
    assert.equal(changed, 0);
    assert.deepEqual(await with_(null), { added: [], refused: [], reasons: {}, unsure: true, cart: null });
    assert.equal(changed, 1);
});

test('reading the cart asks for no price', async () => {
    let asked;
    const cart = api.cartOf(at, async (url, body) => ((asked = [url, body]), { cart: { units: {}, count: 0 } }), () => {});
    assert.deepEqual(await cart.read(), { units: {}, count: 0 });
    assert.deepEqual(asked, ['/check', { productId: 'p', lines: '[]' }]);
    assert.equal(await api.cartOf(at, () => Promise.reject(null), () => {}).read(), null);
});

test('the same variant asked for twice is one quote line', () => {
    const saved = [{ id: 'a', name: 'Red', quantity: 2 }];
    const more = [
        { cell: { id: 'a', name: 'Red' }, quantity: 3 },
        { cell: { id: 'b', name: 'Blue' }, quantity: 1 },
    ];
    assert.deepEqual(api.merged(saved, more), [
        { id: 'a', name: 'Red', quantity: 5 },
        { id: 'b', name: 'Blue', quantity: 1 },
    ]);
    assert.equal(saved[0].quantity, 2);
});

test('money is written with the shop\'s decimals and language', () => {
    assert.equal(api.moneyIn('en-GB', 2)(1234.5, 'EUR'), '€1,234.50');
    assert.equal(api.moneyIn('en-GB', 3)(0.125, 'EUR'), '€0.125');
    assert.match(api.moneyIn('de-DE', 2)(1234.5, 'EUR'), /^1\.234,50\s€$/);
    assert.equal(api.moneyIn('not a language', 2)(5, 'EUR'), '5.00 EUR');
});

test('text fills its places and keeps an unknown one', () => {
    const t = api.translator({ k: 'Only {limit} of {what}' });
    assert.equal(t('k', { limit: 0 }), 'Only 0 of {what}');
    assert.equal(t('missing'), '');
});

test('theme colors are used only where they can be read', () => {
    const white = [255, 255, 255, 1];
    const good = api.palette({ page: white, text: [20, 20, 20, 1], fill: [0, 60, 120, 1], words: white });
    assert.deepEqual([good.accent, good.onAccent, good.dark], [[0, 60, 120, 1], white, false]);
    const pale = api.palette({ page: white, text: [230, 230, 230, 1], fill: [250, 240, 100, 1], words: white });
    assert.deepEqual([pale.text, pale.accent], [[0, 0, 0, 1], [0, 0, 0, 1]]);
    assert.equal(api.palette({ page: [10, 10, 10, 1] }).dark, true);
});
