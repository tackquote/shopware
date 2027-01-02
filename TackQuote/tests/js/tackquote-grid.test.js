/**
 * The shop's side of the size grid (src/Resources/public/tackquote-grid.js): the cart, the
 * quote list, money, text and the theme's colors. The grid itself is tested in TackQuote.
 *
 * Run: node TackQuote/tests/js/tackquote-grid.test.js   (Node 18+, no dependencies)
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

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

test('green, red and amber are used only where they can be read', () => {
    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
        const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const on = (gray) => {
        const p = api.palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
        return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
    };
    for (let gray = 0; gray <= 255; gray++) {
        for (const c of on(gray)) {
            const pair = [light(c), light([gray, gray, gray])];
            const ratio = Math.max(...pair) / Math.min(...pair);
            assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
        }
    }

    // On a white and on a black page they are the shared grid's own.
    const sheet = fs.readFileSync(path.join(__dirname, '../../src/Resources/public/option-grid.js'), 'utf8');
    ['good', 'bad', 'warn'].forEach((name, i) => {
        const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
            m[1].match(/../g).map((hex) => parseInt(hex, 16))
        );
        assert.deepEqual(own, [on(255)[i], on(0)[i]], name);
    });
});

test("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", () => {
    document.querySelector = () => null;
    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
        const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
    const rgb = (c) => `rgb(${c.join(', ')})`;
    // What the page's script puts on the grid for the boxes; `own` is a theme's.
    const line = (page, text, own = '') => {
        const set = {};
        window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
        api.dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
        assert.ok(set['--tq-bg'], 'the page was read');
        return set['--tq-input-border'];
    };
    // The shared grid's own line on that page: gray at 40%.
    const sheet = fs.readFileSync(path.join(__dirname, '../../src/Resources/public/option-grid.js'), 'utf8');
    assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
    const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
    const check = (page, text) => {
        const now = line(page, text);
        if (today(page) >= 1.3) assert.equal(now, undefined, `${page} keeps today's line`);
        else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
    };
    for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) check([gray, gray, gray], [text, text, text]);
    for (let n = 0; n < 216; n++) check([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

    // White, light and dark pages are not touched; mid-gray ones are.
    for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
        assert.equal(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
    for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
    // A theme's own line stays.
    assert.equal(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
});

test("the quote form follows the page's quantity and shows one message", async () => {
    const twig = fs.readFileSync(
        path.join(__dirname, '../../src/Resources/views/storefront/component/buy-widget/buy-widget.html.twig'),
        'utf8'
    );
    const script = twig.match(/<script>([\s\S]*?)<\/script>/)[1];
    const node = (more) => {
        const hidden = new Set(['d-none']);
        return {
            on: {},
            textContent: '',
            hidden,
            classList: { add: (c) => hidden.add(c), remove: (c) => hidden.delete(c) },
            addEventListener(name, fn) { this.on[name] = fn; },
            ...more,
        };
    };
    const own = node({ value: '1' });
    const form = node({ querySelector: (what) => (what === '[name="quantity"]' ? own : null) });
    const parts = { form, error: node(), success: node(), submit: node(), name: node() };
    let buyBox = null;
    const data = { 'data-product-id': 'p1', 'data-endpoint': '/quote', 'data-msg-success': 'Sent', 'data-msg-network-error': 'No answer' };
    const root = node({
        dataset: {},
        dispatchEvent() {},
        getAttribute: (name) => data[name],
        setAttribute: (name, value) => { data[name] = value; },
        closest: (what) => (what === '[data-buy-box]' ? buyBox : null),
        querySelector: (what) => parts[what.replace('.js-tack-quote-', '')],
    });
    const box = { value: '4' };
    let answer = { success: true };
    vm.runInNewContext(script, {
        document: {
            readyState: 'complete',
            querySelectorAll: () => [root],
            querySelector: (what) => (what === '[name="lineItems[p1][quantity]"]:not([type="hidden"])' ? box : null),
        },
        URLSearchParams,
        FormData: class { *[Symbol.iterator]() { yield ['quantity', own.value]; } },
        CustomEvent: class {},
        fetch: async () => {
            if (!answer) throw new Error('offline');
            return { json: async () => answer };
        },
    });
    for (const wanted of ['4', '7']) {
        box.value = wanted;
        root.on['show.bs.modal']();
        assert.equal(own.value, wanted);
    }
    own.value = '2';
    own.on.input();
    root.on['show.bs.modal']();
    assert.equal(own.value, '2');

    const send = async () => {
        form.on.submit({ preventDefault() {} });
        await new Promise((resolve) => setImmediate(resolve));
        return [parts.error, parts.success].map((el) => [el.textContent, el.hidden.has('d-none')]);
    };
    assert.deepEqual(await send(), [['', true], ['Sent', false]]);
    answer = { success: false, message: 'Email missing' };
    assert.deepEqual(await send(), [['Email missing', false], ['', true]]);
    answer = null;
    assert.deepEqual(await send(), [['No answer', false], ['', true]]);

    // A buy box on a shop page: another variant was chosen there.
    buyBox = {
        querySelector: (what) => (what === '.js-tack-quote-product'
            ? { textContent: 'Shirt', getAttribute: (name) => ({ 'data-product-id': 'p2' })[name] }
            : null),
    };
    root.on['show.bs.modal']();
    assert.deepEqual([data['data-product-id'], parts.name.textContent], ['p2', 'Shirt']);
    assert.match(twig.slice(twig.indexOf('{% block buy_widget_buy_form %}')), /^[\s\S]*?endif %}[\s\S]*?class="js-tack-quote-product" data-product-id="{{ product\.id }}"[\s\S]*?endblock/);
});

test('the page gives the shared grid everything it calls', async () => {
    const js = (file) => fs.readFileSync(path.join(__dirname, '../../src/Resources/public', file), 'utf8');
    const called = [...new Set([...js('option-grid.js').matchAll(/\bctx\.(\w+)\(/g)].map((m) => m[1]))];
    assert.ok(called.includes('canCart') && called.includes('quote'), 'the names were read');

    let given = null;
    const set = {};
    const host = {
        getAttribute: (name) => name,
        setAttribute() {},
        style: { setProperty: (name, value) => (set[name] = value) },
        parentElement: null,
        remove() {
            throw new Error('the grid was taken off the page');
        },
    };
    const node = {
        addEventListener() {},
        appendChild() {},
        classList: { toggle() {} },
        closest: () => node,
        getAttribute: () => '',
        querySelector: () => node,
    };
    const window = {
        TackQuoteOptionGrid: { mount: (_, ctx) => (given = ctx) },
        getComputedStyle: () => ({ backgroundColor: 'rgb(136, 136, 136)', color: 'rgb(0, 0, 0)', getPropertyValue: () => '' }),
    };
    const document = {
        readyState: 'complete',
        documentElement: { lang: 'en-GB' },
        querySelectorAll: () => [host],
        querySelector: () => node,
    };
    const answer = { status: 'ok', grid: { name: 'Tee' }, text: {}, decimals: 2, cart: true };
    const fetch = async () => ({ ok: true, status: 200, json: async () => answer });
    window.fetch = fetch;
    vm.runInNewContext(js('tackquote-grid.js'), { window, document, fetch, URLSearchParams, FormData, Intl });
    for (let i = 0; i < 20 && !given; i++) await new Promise((done) => setTimeout(done, 5));
    assert.ok(given, 'the grid was drawn');
    // `swatchOf` may be left out; the shared grid asks first.
    const missing = [...called, 'openQuote'].filter((name) => typeof given[name] !== 'function');
    assert.deepEqual(missing, ['swatchOf']);
    for (const name of ['--tq-good', '--tq-bad', '--tq-warn']) assert.equal(set[name], 'rgb(0, 0, 0)', name);
});
