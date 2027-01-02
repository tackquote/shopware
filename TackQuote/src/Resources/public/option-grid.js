/*
 * TackQuote option grid for BigCommerce product pages: a quantity per size and color,
 * one total, "Add all to cart" and "Request a quote".
 *
 * A standalone file (STANDALONE_ASSETS in scripts/build-platform-bundles.mjs) that the
 * BigCommerce adapter loads only when the product has a grid and it is about to be seen,
 * so every other page of the store costs nothing. The adapter hands it `ctx`; it has no
 * identity, address or key of its own.
 *
 * MONEY: nothing is worked out here. `POST /storefront/v1/option-grid/price` prices every
 * box in one call for THIS shopper, and leaves the price fields out when they may not see
 * them. What the store CHARGES is decided by the store's own cart:
 *   prices 'account'  the store holds this very price for this customer, so the cart
 *                     charges it ("Your price"; the total stays "Estimated", because the
 *                     cart adds taxes and its own discounts);
 *   prices 'store'    the store's own public price, for a shopper who is not a linked buyer;
 *                     an option without one says "Price on request";
 *   prices 'quote'    the product is only quoted here, and the price is labelled so;
 *   prices null       no price at all: beside a cart button a price the cart does not
 *                     charge is never sent, and one line says how to get a price.
 *
 * THE CART (docs.bigcommerce.com, REST Storefront API, Carts, read 2026-12-30):
 * `POST /api/storefront/carts` creates one, `POST /api/storefront/carts/{id}/items` adds
 * to it, both with `{lineItems: [{productId, variantId, quantity}]}`, on the shopper's own
 * session cookie. The docs do not say how a request is answered when one of several lines
 * is refused, nor how many lines it may hold (UNVERIFIED), so neither is assumed: after
 * every request the cart itself is read, and only a box whose units are really there is
 * emptied. A refused batch is halved to find the refused box. A request that got no answer
 * is never sent again by itself.
 *
 * ANOTHER STORE'S CART: a page that is not BigCommerce hands over `ctx.cart` (the store
 * plugins do). The grid then reads and fills that one and never asks for BigCommerce's.
 *
 * Everything is textContent / setAttribute; no store or seller text reaches HTML or CSS.
 */
((global) => {
  if (global.TackQuoteOptionGrid) return;
  const doc = global.document;
  const PRICE_DELAY_MS = 300;
  const MAX_QUANTITY = 1000000;
  /** Requests one press may make while it looks for the refused box. */
  const MAX_CART_REQUESTS = 16;
  const has = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

  // ── Pure rules (the buyer portal's grid-model.ts has the same ones) ──

  function cleanQuantity(raw) {
    const digits = String(raw)
      .trim()
      .replace(/[,\s\u00a0\u202f']/g, '');
    if (!/^\d+$/.test(digits)) return '';
    const n = Math.min(Number(digits), MAX_QUANTITY);
    return n > 0 ? String(n) : '';
  }

  /** Something was written that is not a quantity ("12.5"), rather than nothing or zero. */
  function isRefused(raw) {
    const value = String(raw).trim();
    return value !== '' && !/^0+$/.test(value) && cleanQuantity(value) === '';
  }

  /** More boxes on screen than this are found faster by typing a name than by looking. */
  const MOST_BOXES = 150;
  const MOST_COLUMNS = 16;
  const SEARCH_FROM = 24;
  const LIST_PAGE = 60;

  /** The grid as given, or as one list when it is too large to look through. */
  function readable(grid) {
    if (grid.kind === 'list') return grid;
    if (grid.rows.length * grid.columns.length <= MOST_BOXES && grid.columns.length <= MOST_COLUMNS)
      return grid;
    return Object.assign({}, grid, {
      kind: 'list',
      groups: [],
      images: grid.images
        ? grid.cells.map((c) => (c.row === null ? null : grid.images[c.row] || null))
        : undefined,
      cells: grid.cells.map((c) => Object.assign({}, c, { row: null, column: null, group: null })),
    });
  }

  /** The list entries whose name or SKU has every word typed. */
  function matching(cells, search) {
    const words = search
      .toLowerCase()
      .split(/[\s,]+/)
      .filter((w) => w);
    return cells.filter((c) => {
      const value = `${c.label} ${c.sku || ''}`.toLowerCase();
      return words.every((w) => value.indexOf(w) !== -1);
    });
  }

  function boxesOf(grid, group) {
    if (grid.kind === 'list') return grid.cells.map((c) => [c]);
    const rows = grid.rows.map(() => grid.columns.map(() => null));
    grid.cells.forEach((c) => {
      if (c.row === null || c.column === null) return;
      if (grid.groups.length && c.group !== group) return;
      rows[c.row][c.column] = c;
    });
    return rows;
  }

  function placeOf(boxes, id) {
    for (let r = 0; r < boxes.length; r++) {
      for (let c = 0; c < boxes[r].length; c++) {
        if (boxes[r][c] && boxes[r][c].id === id) return [r, c];
      }
    }
    return null;
  }

  function nextBox(boxes, id, dr, dc) {
    const at = placeOf(boxes, id);
    if (!at) return null;
    let r = at[0] + dr;
    let c = at[1] + dc;
    while (r >= 0 && r < boxes.length && c >= 0 && c < boxes[r].length) {
      if (boxes[r][c]) return boxes[r][c].id;
      r += dr;
      c += dc;
    }
    return null;
  }

  /** Spreadsheet cells laid over the boxes from `id`; null when it is one plain value. */
  function pasteInto(boxes, id, raw) {
    const sheet = String(raw)
      .replace(/\r\n?/g, '\n')
      .replace(/\n+$/, '')
      .split('\n')
      .map((line) => line.split('\t'));
    if (sheet.length === 1 && sheet[0].length === 1) return null;
    const at = placeOf(boxes, id);
    if (!at) return null;
    const values = {};
    let ignored = 0;
    sheet.forEach((line, r) => {
      line.forEach((value, c) => {
        const quantity = cleanQuantity(value);
        if (!quantity && !isRefused(value)) return;
        const row = quantity ? boxes[at[0] + r] : null;
        const cell = row ? row[at[1] + c] : null;
        if (cell) values[cell.id] = quantity;
        else ignored += 1;
      });
    });
    return { values: values, filled: Object.keys(values).length, ignored: ignored };
  }

  // ── What is typed, kept for this tab ──
  // Another button on the page may leave it (the theme's Add to Cart opens the cart page
  // on some stores); what was typed here is still there on the way back.
  const KEPT = 'tackquote-option-grid:';

  function readTyped(productId, cells) {
    const out = {};
    try {
      const raw = JSON.parse(global.sessionStorage.getItem(KEPT + productId) || '{}') || {};
      Object.keys(cells).forEach((id) => {
        const value = has(raw, id) ? cleanQuantity(raw[id]) : '';
        if (value) out[id] = value;
      });
    } catch (_) {}
    return out;
  }

  function writeTyped(productId, typed) {
    try {
      if (Object.keys(typed).length) {
        global.sessionStorage.setItem(KEPT + productId, JSON.stringify(typed));
      } else global.sessionStorage.removeItem(KEPT + productId);
    } catch (_) {}
  }

  /**
   * Money written as the theme writes it: "$14.00" on the page gives "$13.30" here, where
   * the browser's own format may say "US$13.30". `sample` is a price from the page; without
   * a readable one, `fallback` writes the money as everywhere else in the widget.
   */
  function moneyLike(sample, fallback) {
    const seen =
      /([^\d\s:()]{0,4}[ \u00a0]?)(\d[\d.,'\u2019 \u00a0\u202f]*)([^\d\s:()\-\u2013]{0,4})/.exec(
        String(sample || ''),
      );
    const number = seen ? seen[2].trimEnd() : '';
    const before = seen ? seen[1] : '';
    // The gap before a trailing symbol belongs to the symbol: "14,00 kr".
    const after = seen?.[3] ? seen[2].slice(number.length) + seen[3] : '';
    if (!number || !(before + after).trim()) return fallback;
    return (amount, currency) => {
      const n = Number(amount);
      let digits;
      try {
        digits = new global.Intl.NumberFormat('en', {
          style: 'currency',
          currency: currency,
        }).resolvedOptions().maximumFractionDigits;
      } catch (_) {}
      if (!Number.isFinite(n) || digits === undefined) return fallback(amount, currency);
      const marks = number.replace(/\d/g, '');
      const tail = /(\D)(\d+)$/.exec(number);
      const hasDecimals = digits > 0 && !!tail && tail[2].length === digits;
      // A store that drops ".00" still shows cents when there are any.
      const point = hasDecimals ? tail[1] : /^[.\s\u00a0\u202f]/.test(marks) ? ',' : '.';
      const comma =
        marks.length > (hasDecimals ? 1 : 0) ? marks.charAt(0) : point === ',' ? '.' : ',';
      const parts = Math.abs(n).toFixed(digits).split('.');
      const whole = parts[0].replace(/\B(?=(\d{3})+$)/g, comma);
      return `${n < 0 ? '-' : ''}${before}${whole}${parts[1] ? point + parts[1] : ''}${after}`;
    };
  }

  // ── The store's own cart ──

  /** `{id, units: {variantId: quantity}, count}`; an empty cart has no id; null = not known. */
  function cartFrom(body) {
    const cart = Array.isArray(body) ? body[0] : body;
    if (!cart) return { id: '', units: {}, count: 0 };
    if (typeof cart.id !== 'string' || !cart.lineItems) return null;
    const units = {};
    let count = 0;
    []
      .concat(cart.lineItems.physicalItems || [], cart.lineItems.digitalItems || [])
      .forEach((l) => {
        const n = Number(l.quantity) || 0;
        if (l.parentId) return;
        count += n;
        units[String(l.variantId)] = (units[String(l.variantId)] || 0) + n;
      });
    return { id: cart.id, units: units, count: count };
  }

  function readCart() {
    return global
      .fetch('/api/storefront/carts', {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      })
      .then((res) => (res.status === 204 ? [] : res.ok ? res.json() : null))
      .then((body) => (body === null ? null : cartFrom(body)))
      .catch(() => null);
  }

  /**
   * The store's own sentence for a refusal (`title` or `detail`; the shape of a stock error
   * is UNVERIFIED), when it reads like one. Anything else is '', and ours is shown: a code,
   * or words for the developer of a theme ("This product has options, variant ID is required").
   */
  function plainReason(body) {
    const said = [body?.detail, body?.title].filter(
      (x) =>
        typeof x === 'string' &&
        x.trim().length <= 160 &&
        /^\S+( \S+)+$/.test(x.trim()) &&
        !/[_{}<>[\]]|https?:|error|exception|\b\d{3}\b/i.test(x) &&
        !/\bids?\b|\b(has options|parameter|payload|json|field|request|null|undefined|invalid)\b/i.test(
          x,
        ),
    )[0];
    return said ? said.trim() : '';
  }

  /**
   * Adds the lines and answers what the cart then really holds:
   * `{added: [id], refused: [id], unsure: bool, cart}`. `unsure`: the store's answer
   * was lost and the cart could not be read, so nothing is claimed either way.
   */
  function addToStoreCart(productId, lines) {
    const out = { added: [], refused: [], reasons: {}, unsure: false, cart: null };
    let left = MAX_CART_REQUESTS;

    const settle = (part, before, after) => {
      const rest = [];
      part.forEach((l) => {
        const gained = (after.units[l.id] || 0) - (before.units[l.id] || 0);
        if (gained >= l.quantity) out.added.push(l.id);
        else rest.push(l);
      });
      return rest;
    };

    function send(part, before) {
      left -= 1;
      const url = before.id
        ? `/api/storefront/carts/${encodeURIComponent(before.id)}/items`
        : '/api/storefront/carts';
      const lineItems = part.map((l) => ({
        productId: Number(productId),
        variantId: Number(l.id),
        quantity: l.quantity,
      }));
      return global
        .fetch(url, {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          body: JSON.stringify({ lineItems: lineItems }),
        })
        .then((res) =>
          res.ok
            ? { status: res.status, reason: '' }
            : res
                .json()
                .catch(() => null)
                .then((body) => ({ status: res.status, reason: plainReason(body) })),
        )
        .catch(() => ({ status: 0, reason: '' }))
        .then(({ status, reason }) =>
          readCart().then((after) => {
            if (!after) {
              out.unsure = true;
              return before;
            }
            out.cart = after;
            const rest = settle(part, before, after);
            if (!rest.length) return after;
            // Only a refusal (a 4xx that is not "slow down") says something about a line.
            const refusal = status >= 400 && status < 500 && status !== 429 && status !== 408;
            if (!refusal || rest.length === 1 || left < 2 || rest.length < part.length) {
              rest.forEach((l) => {
                out.refused.push(l.id);
              });
              // The reason is about this line only when it was asked for alone.
              if (part.length === 1 && reason) out.reasons[part[0].id] = reason;
              return after;
            }
            const middle = Math.ceil(rest.length / 2);
            const second = rest.slice(middle);
            return send(rest.slice(0, middle), after).then((now) => {
              if (!out.unsure && left > 0) return send(second, now);
              second.forEach((l) => {
                out.refused.push(l.id);
              });
              return now;
            });
          }),
        );
    }

    return readCart().then((before) => {
      if (!before) {
        out.unsure = true;
        return out;
      }
      return send(lines, before).then(() => out);
    });
  }

  /** The theme's cart count (Cornerstone `.cart-quantity`; UNVERIFIED beyond it). */
  function showCartCount(cart) {
    if (!cart) return;
    doc.querySelectorAll('.cart-quantity').forEach((n) => {
      n.textContent = String(cart.count);
      n.classList.toggle('countPill--positive', cart.count > 0);
    });
  }

  // ── The look: the theme's own fonts, colours and radii (--tq-* sampled by the adapter) ──

  const LINE = 'var(--tq-input-border,rgba(127,127,127,.4))';
  /** Rules between rows, lighter than a field's own border on any background. */
  const RULE = 'var(--tq-rule,rgba(127,127,127,.32))';
  const MUTED = 'opacity:var(--tq-muted-opacity,.85)';
  // A page's adapter may pass --tq-input-border, --tq-rule and --tq-muted-opacity; see fullStrength().
  const SHEET = [
    '.tq-og{container-type:inline-size;clear:both;box-sizing:border-box;width:100%;max-width:var(--tq-content-max,100%);margin:32px auto;padding:0 var(--tq-content-pad-x,0);font-family:var(--tq-font,inherit);font-size:var(--tq-font-size,16px);line-height:1.5;color:var(--tq-color,inherit);text-align:start}',
    '.tq-og[data-in-column]{max-width:100%;padding:0}',
    '.tq-og *{box-sizing:border-box}',
    `.tq-og__card{border:1px solid ${RULE};border-radius:var(--tq-card-radius,4px);background:var(--tq-bg,transparent)}`,
    '.tq-og__head{padding:20px 16px 0}',
    '.tq-og__title{margin:0 0 4px;font-family:var(--tq-heading-font,inherit);font-weight:var(--tq-heading-weight,600);text-transform:var(--tq-heading-transform,none);color:var(--tq-heading-color,inherit);font-size:1.25em;line-height:1.3}',
    '.tq-og p{margin:0;padding:0}',
    `.tq-og__muted{font-size:.875em;${MUTED}}`,
    // Order limits under the total: dimmed, they cannot be read on a mid-gray page.
    '.tq-og__hints p{opacity:1}',
    '.tq-og__groups{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0 0;padding:0 16px;border:0;min-width:0}',
    '.tq-og__groups legend{padding:0;margin:0 0 8px;font-size:.875em;font-weight:600}',
    `.tq-og__group{min-height:44px;padding:0 16px;font:inherit;font-size:.9375em;color:inherit;background:transparent;border:1px solid ${LINE};border-radius:var(--tq-btn-radius,4px);cursor:pointer}`,
    '.tq-og__group[aria-pressed="true"]{background:var(--tq-accent,#222);color:var(--tq-accent-text,#fff);border-color:var(--tq-accent,#222)}',
    '.tq-og__scroll{margin-top:16px}',
    '.tq-og table{display:block;width:100%;margin:0;border:0;border-collapse:separate;border-spacing:0;background:transparent}',
    '.tq-og tbody{display:block}',
    '.tq-og thead{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}',
    `.tq-og tbody tr{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px 12px;padding:16px;border-top:1px solid ${RULE};background:transparent}`,
    '.tq-og th,.tq-og td{padding:0;border:0;background:transparent;text-align:start;vertical-align:top;font-size:inherit;color:inherit}',
    '.tq-og tbody th{position:sticky;top:0;z-index:1;grid-column:1/-1;display:flex;justify-content:space-between;align-items:center;gap:12px;padding:4px 0;font-weight:600;background:var(--tq-bg,#fff)}',
    `.tq-og__rowunits{font-size:.8125em;font-weight:400;${MUTED}}`,
    '.tq-og .tq-og__none,.tq-og .tq-og__units{display:none}',
    '.tq-og__list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px;list-style:none;margin:16px 0 0;padding:0 16px 16px}',
    '.tq-og__name{display:block;margin-bottom:4px;font-size:.8125em;font-weight:600;text-align:center;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}',
    // Where the boxes of a row can share their lines, a long name wraps and the boxes stay level.
    '@supports (grid-template-rows:subgrid){.tq-og__list{row-gap:0;margin-bottom:-12px}.tq-og__list>li,.tq-og__list>li>div{display:grid;grid-template:subgrid/minmax(0,1fr);grid-row:span 3}.tq-og__list>li{margin-bottom:12px}.tq-og__list .tq-og__name{align-self:end;overflow:visible;white-space:normal;overflow-wrap:anywhere}}',
    // The same in the cells of two options, which are boxes in a row only below 640 px.
    '@supports (grid-template-rows:subgrid){@container not (min-width:640px){.tq-og tbody tr{row-gap:0;padding-bottom:8px}.tq-og tbody :is(th,td){margin-bottom:8px}.tq-og tbody td,.tq-og tbody td>div{display:grid;grid-template:subgrid/minmax(0,1fr);grid-row:span 3}.tq-og td .tq-og__name{align-self:end;overflow:visible;white-space:normal;overflow-wrap:anywhere}}}',
    `.tq-og__pic{display:inline-block;flex:none;width:32px;height:32px;margin-inline-end:8px;vertical-align:middle;border:1px solid ${RULE};border-radius:var(--tq-card-radius,4px);object-fit:cover;background-size:cover}`,
    '.tq-og__pic[hidden]{display:none}',
    '.tq-og__rowname{display:inline-flex;align-items:center;min-width:0;overflow-wrap:anywhere}',
    `.tq-og__worth{display:block;font-size:.875em;${MUTED}}`,
    '.tq-og__find{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin-top:16px;padding:0 16px}',
    `.tq-og .tq-og__search{flex:0 1 320px;width:100%;height:44px;margin:0;padding:0 12px;font:inherit;font-size:16px;color:inherit;background:var(--tq-input-bg,transparent);border:1px solid ${LINE};border-radius:var(--tq-input-radius,4px);box-shadow:none}`,
    '.tq-og__more{margin:0 16px 16px}',
    '.tq-og__sum .tq-og__group{align-self:center}',
    '.tq-og__group[hidden]{display:none}',
    '.tq-og__say .tq-og__group{color:var(--tq-color,inherit)}',
    `.tq-og .tq-og__input{display:block;width:100%;min-width:0;height:44px;margin:0;padding:0 6px;font:inherit;font-size:16px;font-weight:600;font-variant-numeric:tabular-nums;text-align:center;color:inherit;background:var(--tq-input-bg,transparent);border:1px solid ${LINE};border-radius:var(--tq-input-radius,4px);box-shadow:none;appearance:none}`,
    '.tq-og .tq-og__input::placeholder{color:currentColor;opacity:var(--tq-hint-opacity,.5);font-weight:400}',
    '.tq-og .tq-og__input[data-filled]{border-color:var(--tq-accent,currentColor);box-shadow:inset 0 0 0 1px var(--tq-accent,currentColor)}',
    '.tq-og .tq-og__input[aria-invalid]{border-color:var(--tq-og-bad);box-shadow:inset 0 0 0 1px var(--tq-og-bad)}',
    '.tq-og :is(input,button,a):focus-visible{outline:2px solid currentColor;outline-offset:2px}',
    // Its text never sets the width of a column: a long message wraps in the width the boxes have.
    '.tq-og__note{display:flex;flex-direction:column;contain:inline-size;overflow-wrap:anywhere;hyphens:auto;min-height:1.35em;margin-top:4px;font-size:.75em;line-height:1.35;text-align:center;font-variant-numeric:tabular-nums}',
    '.tq-og__note--tall{min-height:2.7em}',
    // The page's adapter passes --tq-bad, --tq-good and --tq-warn where these cannot be read.
    '.tq-og{--tq-og-bad:var(--tq-bad,#b3261e);--tq-og-good:var(--tq-good,#1b6e3c);--tq-og-warn:var(--tq-warn,#8a4b00)}',
    '.tq-og[data-dark]{--tq-og-bad:var(--tq-bad,#ffb4ab);--tq-og-good:var(--tq-good,#8fd8a8);--tq-og-warn:var(--tq-warn,#ffcc80)}',
    '.tq-og__bad{color:var(--tq-og-bad)}',
    '.tq-og__good{color:var(--tq-og-good)}',
    '.tq-og__refused{flex-basis:100%}',
    '.tq-og__warn{color:var(--tq-og-warn)}',
    `.tq-og__foot{padding:16px;border-top:1px solid ${RULE};border-radius:0 0 var(--tq-card-radius,4px) var(--tq-card-radius,4px);background:var(--tq-bg,#fff)}`,
    '.tq-og__sum{display:flex;flex-wrap:wrap;align-items:baseline;gap:0 12px}',
    '.tq-og__total{font-size:1.375em;font-weight:700;font-variant-numeric:tabular-nums}',
    '.tq-og__total[data-stale]{opacity:var(--tq-hint-opacity,.5)}',
    '.tq-og__actions{display:flex;gap:8px;margin-top:12px}',
    '.tq-og .tq-og__btn{flex:1 1 0;min-height:44px;margin:0;padding:8px 12px;font-family:var(--tq-btn-font,inherit);font-size:var(--tq-btn-size,1em);font-weight:var(--tq-btn-weight,600);text-transform:var(--tq-btn-transform,none);letter-spacing:var(--tq-btn-spacing,normal);line-height:1.25;border-radius:var(--tq-btn-radius,4px);cursor:pointer;width:auto}',
    '.tq-og .tq-og__btn:not(.button){background:var(--tq-accent,#222);color:var(--tq-accent-text,#fff);border:1px solid var(--tq-accent,#222)}',
    `.tq-og .tq-og__btn--second:not(.button){background:var(--tq-btn2-bg,transparent);color:var(--tq-btn2-text,inherit);border-color:var(--tq-btn2-border,${LINE})}`,
    '.tq-og .tq-og__btn[aria-disabled="true"]{opacity:.55;cursor:default}',
    '.tq-og .tq-og__fix{display:flex;flex-wrap:wrap;align-items:center;gap:4px 12px;margin-top:4px;font-size:.9375em}',
    '.tq-og .tq-og__fix[hidden]{display:none}',
    '.tq-og__fix button{color:var(--tq-color,inherit)}',
    '.tq-og-aside{opacity:0!important;visibility:hidden!important;pointer-events:none!important}',
    '.tq-og__say{display:flex;flex-wrap:wrap;align-items:center;gap:4px 12px;font-size:.9375em}',
    // A theme's own paragraph margin, and .tq-og p above, must not pull the message onto the buttons.
    '.tq-og p.tq-og__say{margin-top:12px!important}',
    '.tq-og .tq-og__say:empty{display:none}',
    '.tq-og__say a{display:inline-flex;align-items:center;min-height:44px;color:inherit;font-weight:600;text-decoration:underline}',
    '.tq-og__sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}',
    '@container (min-width:640px){.tq-og__head{padding:24px 24px 0}.tq-og__groups,.tq-og__find{padding:0 24px}.tq-og__more{margin:0 24px 24px}.tq-og__scroll{max-height:580px;overflow:auto}.tq-og table{display:table}.tq-og tbody{display:table-row-group}.tq-og thead{display:table-header-group;position:static;width:auto;height:auto;overflow:visible;clip-path:none}.tq-og tr,.tq-og tbody tr{display:table-row}' +
      `.tq-og thead th{position:sticky;top:0;z-index:2;padding:0 6px 8px;text-align:center;font-weight:600;background:var(--tq-bg,#fff)}.tq-og thead th:first-child{left:0;z-index:3;padding-inline-start:24px;text-align:start;font-size:.8125em;font-weight:400}.tq-og thead th:last-child{padding-inline-end:24px;text-align:end;font-size:.8125em;font-weight:400}.tq-og tbody th{display:table-cell;position:sticky;top:auto;left:0;z-index:1;max-width:220px;padding:23px 12px 0 24px;border-top:1px solid ${RULE};background:var(--tq-bg,#fff)}.tq-og tbody td{padding:12px 6px;min-width:88px;border-top:1px solid ${RULE}}.tq-og .tq-og__none{display:table-cell}.tq-og .tq-og__units{display:table-cell;padding:23px 24px 0 6px;text-align:end;font-variant-numeric:tabular-nums;min-width:0}.tq-og__rowname{display:block;overflow-wrap:break-word}.tq-og__rowunits{display:none}.tq-og table .tq-og__name{display:none}.tq-og__list{grid-template-columns:repeat(4,minmax(0,1fr));padding:0 24px 24px}.tq-og__foot{position:sticky;bottom:0;z-index:3;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:0 24px;padding:16px 24px}.tq-og__actions{margin-top:0}.tq-og .tq-og__btn{flex:0 0 auto;padding:10px 24px}.tq-og__say{flex-basis:100%}}`,
    '@media (prefers-reduced-motion:no-preference){.tq-og__input,.tq-og__group{transition:border-color .15s,background-color .15s}}',
  ].join('');

  function injectSheet() {
    if (doc.getElementById('tq-og-sheet')) return;
    const s = doc.createElement('style');
    s.id = 'tq-og-sheet';
    s.textContent = SHEET;
    (doc.head || doc.body).appendChild(s);
  }

  // ── The grid ──

  let mounted = 0;
  /** Sentences that say a number; without one the server's own sentence is shown. */
  const NEEDS_LIMIT = /^(PACK_SIZE|ORDER_MULTIPLE|M(IN|AX)_(ORDER|PARENT)_QTY)$/;

  /**
   * ctx: { answer, productId, swatchOf(name) -> css background or '',
   *        productName, t, money, canCart(), quote(lines),
   *        launcher?: selector of the page's floating quote button ('#tack-fab'),
   *        price(lines) -> Promise<body|null>, themeButton(btn, second), dark,
   *        cart?: { url,
   *                 read() -> Promise<{units: {id: quantity}, count}|null>,
   *                 add(lines) -> Promise<{added: [id], refused: [id], reasons: {id: text},
   *                               unsure, cart}> } }
   * `answer` is the body of GET /storefront/v1/option-grid.
   */
  /** WCAG 2.2 relative luminance of [r, g, b], plus the .05 its contrast formula adds. */
  function light(c) {
    const [r, g, b] = c.map((n) => {
      const s = n / 255;
      return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
  }

  /**
   * On a mid-gray page a dimmed line of text cannot be read, and a see-through gray line is not
   * seen: there, and only there, small text gets its full strength and the rules the text's
   * color. What the theme or the page's adapter set itself stays.
   */
  function fullStrength(host, card) {
    const over = (c, part, under) => [0, 1, 2].map((i) => c[i] * part + under[i] * (1 - part));
    const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
    const read = (css) => {
      const m = /^rgba?\(([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)(?:[,\s/]+([\d.]+))?\)$/.exec(css);
      return m && [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
    };
    const layers = [];
    for (let n = card; n; n = n.parentElement) {
      const c = read(global.getComputedStyle(n).backgroundColor);
      if (c && c[3] > 0) layers.unshift(c);
      if (c && c[3] === 1) break;
    }
    const page = layers.reduce((under, c) => over(c, c[3], under), [255, 255, 255]);
    const look = global.getComputedStyle(host);
    const words = read(look.color);
    if (!words || ratio(over([127, 127, 127], 0.4, page), page) >= 1.3) return;
    const set = (name, value) => {
      if (!look.getPropertyValue(name).trim()) host.style.setProperty(name, value);
    };
    if (ratio(over(words, words[3] * 0.85, page), page) < 4.5) set('--tq-muted-opacity', '1');
    set('--tq-hint-opacity', '1');
    set('--tq-rule', `rgba(${words.slice(0, 3).join(',')},.25)`);
  }

  function mount(host, ctx) {
    injectSheet();
    const grid = readable(ctx.answer.grid);
    const t = ctx.t;
    const storeCart = ctx.cart || {
      url: '/cart.php',
      read: readCart,
      add: (lines) => addToStoreCart(ctx.productId, lines),
    };
    const uid = `tq-og-${++mounted}`;
    const cells = {};
    grid.cells.forEach((c) => {
      cells[c.id] = c;
    });
    const typed = readTyped(ctx.productId, cells);
    const views = {};
    let group = 0;
    let inCart = 0;
    let search = '';
    let shown = LIST_PAGE;
    const listed = () => matching(grid.cells, search).slice(0, shown);
    let boxes = grid.kind === 'list' ? listed().map((c) => [c]) : boxesOf(grid, group);
    let answer = null;
    let own = {}; // problems the store's cart gave, by box
    /** The box a number is being typed in: half a number is not a mistake yet. */
    let typing = '';
    let settle = null;
    let stale = false;
    let timer = null;
    let asked = 0;
    let busy = false;

    const el = (tag, className, textValue) => {
      const n = doc.createElement(tag);
      if (className) n.className = className;
      if (textValue !== undefined) n.textContent = textValue;
      return n;
    };
    const countUnits = (n) =>
      t(n === 1 ? 'tackquote.widget.grid_units_one' : 'tackquote.widget.grid_units_many', {
        count: n,
      });
    const countOptions = (n) =>
      t(n === 1 ? 'tackquote.widget.grid_options_one' : 'tackquote.widget.grid_options_many', {
        count: n,
      });
    const linesNow = () =>
      Object.keys(typed).map((id) => ({ id: id, quantity: Number(typed[id]) }));

    /** The server's problem in the shopper's language; its own sentence when we have none. */
    function sentence(p) {
      const key = {
        PACK_SIZE: 'tackquote.widget.grid_problem_pack',
        ORDER_MULTIPLE: 'tackquote.widget.grid_problem_multiple',
        MIN_ORDER_QTY: 'tackquote.widget.grid_problem_min',
        MAX_ORDER_QTY: 'tackquote.widget.grid_problem_max',
        MIN_PARENT_QTY: 'tackquote.widget.grid_problem_min_total',
        MAX_PARENT_QTY: 'tackquote.widget.grid_problem_max_total',
        SOLD_OUT: 'tackquote.widget.grid_sold_out',
        INSUFFICIENT_STOCK:
          p.limit === undefined
            ? 'tackquote.widget.grid_problem_stock'
            : 'tackquote.widget.grid_problem_only_left',
        NOT_AVAILABLE: 'tackquote.widget.grid_problem_gone',
        CART_NOT_AVAILABLE: 'tackquote.widget.grid_problem_quote_only',
        STORE_REFUSED: 'tackquote.widget.grid_problem_store_refused',
      }[p.code];
      if (p.code === 'STORE_REFUSED' && p.message) return p.message;
      const limited = p.limit !== undefined && p.limit !== null;
      if (!key || (NEEDS_LIMIT.test(p.code) && !limited)) return p.message;
      return t(key, { limit: p.limit, count: p.actual === undefined ? '' : p.actual });
    }

    // Frame
    host.className = 'tq-og';
    if (ctx.inColumn) host.setAttribute('data-in-column', '');
    if (ctx.dark) host.setAttribute('data-dark', '');
    host.textContent = '';
    const card = el('section', 'tq-og__card');
    card.setAttribute('aria-labelledby', `${uid}-title`);
    host.appendChild(card);
    fullStrength(host, card);
    const head = el('div', 'tq-og__head');
    const title = el(
      'h2',
      'tq-og__title',
      grid.rowAxis && grid.columnAxis
        ? t('tackquote.widget.grid_title', { row: grid.rowAxis, column: grid.columnAxis })
        : t('tackquote.widget.grid_title_list'),
    );
    title.id = `${uid}-title`;
    head.appendChild(title);
    const priced = grid.cells.some((c) => c.unitPrice !== undefined);
    // The store's public price: what its cart charges a shopper with no price of their own.
    const open = ctx.answer.prices === 'store';
    const charged = ctx.answer.prices === 'account' || open;
    const intro = [];
    if (priced)
      intro.push(
        t(
          open
            ? 'tackquote.widget.grid_intro_store_price'
            : charged
              ? 'tackquote.widget.grid_intro_your_price'
              : 'tackquote.widget.grid_intro_quote_price',
        ),
      );
    else
      intro.push(
        t(
          ctx.answer.noPrice === 'sign_in'
            ? 'tackquote.widget.grid_sign_in'
            : 'tackquote.widget.grid_ask_price',
        ),
      );
    if (grid.minTotal && grid.maxTotal) {
      intro.push(
        t('tackquote.widget.grid_intro_between', { min: grid.minTotal, max: grid.maxTotal }),
      );
    } else if (grid.minTotal)
      intro.push(t('tackquote.widget.grid_intro_min', { min: grid.minTotal }));
    else if (grid.maxTotal)
      intro.push(t('tackquote.widget.grid_intro_max', { max: grid.maxTotal }));
    // Said only where the price falls with quantity.
    if (grid.breaks === 'together') intro.push(t('tackquote.widget.grid_breaks_together'));
    if (grid.breaks === 'each') {
      intro.push(
        grid.kind === 'grid' && !grid.groupAxis
          ? t('tackquote.widget.grid_breaks_axes', { row: grid.rowAxis, column: grid.columnAxis })
          : t('tackquote.widget.grid_breaks_each'),
      );
    }
    if (intro.length) head.appendChild(el('p', 'tq-og__muted', intro.join(' ')));
    card.appendChild(head);

    let groupButtons = [];
    if (grid.groups.length > 1) {
      const set = el('fieldset', 'tq-og__groups');
      set.appendChild(el('legend', '', grid.groupAxis || ''));
      groupButtons = grid.groups.map((name, i) => {
        const b = el('button', 'tq-og__group', name);
        b.type = 'button';
        b.addEventListener('click', () => {
          showGroup(i);
        });
        set.appendChild(b);
        return b;
      });
      card.appendChild(set);
    }
    const count = el('p', 'tq-og__muted');
    count.setAttribute('role', 'status');
    if (grid.kind === 'list' && grid.cells.length > SEARCH_FROM) {
      const find = el('div', 'tq-og__find');
      const field = el('input', 'tq-og__search');
      field.type = 'search';
      field.setAttribute('aria-label', t('tackquote.widget.grid_find'));
      field.setAttribute('placeholder', t('tackquote.widget.grid_find'));
      field.addEventListener('input', () => {
        search = field.value;
        shown = LIST_PAGE;
        draw();
      });
      // Enter must never submit the theme's product form around us.
      field.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') e.preventDefault();
      });
      find.appendChild(field);
      find.appendChild(count);
      card.appendChild(find);
    }
    const body = el('div', 'tq-og__scroll');
    card.appendChild(body);

    const foot = el('div', 'tq-og__foot');
    const sums = el('div');
    const sum = el('p', 'tq-og__sum');
    const total = el('span', 'tq-og__total');
    const unitsText = el('span', 'tq-og__muted');
    if (priced) sum.appendChild(total);
    sum.appendChild(unitsText);
    const clearButton = el('button', 'tq-og__group', t('tackquote.widget.grid_clear'));
    clearButton.type = 'button';
    clearButton.addEventListener('click', () => {
      if (busy) return;
      const before = Object.assign({}, typed);
      Object.keys(before).forEach((id) => {
        put(id, '');
      });
      reprice(0);
      tell(t('tackquote.widget.grid_cleared'));
      const undo = el('button', 'tq-og__group', t('tackquote.widget.grid_undo'));
      undo.type = 'button';
      undo.addEventListener('click', () => {
        Object.keys(before).forEach((id) => {
          // A number typed since then is newer than the one cleared.
          if (!typed[id]) put(id, before[id]);
        });
        tell('');
        reprice(0);
      });
      say.appendChild(undo);
      undo.focus();
    });
    sum.appendChild(clearButton);
    sums.appendChild(sum);
    // Kept in place, never rebuilt: its button must still be there when the press ends.
    const fix = el('p', 'tq-og__fix tq-og__bad');
    fix.hidden = true;
    const fixText = el('span');
    const fixButton = el('button', 'tq-og__group');
    fixButton.type = 'button';
    const fixMore = el('span');
    fix.appendChild(fixText);
    fix.appendChild(fixButton);
    fix.appendChild(fixMore);
    sums.appendChild(fix);
    const hints = el('div', 'tq-og__hints');
    sums.appendChild(hints);
    foot.appendChild(sums);
    const actions = el('div', 'tq-og__actions');
    const cartOn = ctx.canCart();
    const cartButton = el('button', 'tq-og__btn', t('tackquote.widget.grid_add_all'));
    const quoteButton = el(
      'button',
      `tq-og__btn${cartOn ? ' tq-og__btn--second' : ''}`,
      t('tackquote.widget.grid_quote'),
    );
    quoteButton.type = 'button';
    cartButton.type = 'button';
    ctx.themeButton(quoteButton, cartOn);
    actions.appendChild(quoteButton);
    if (cartOn) {
      ctx.themeButton(cartButton, false);
      actions.appendChild(cartButton);
    }
    foot.appendChild(actions);
    const say = el('p', 'tq-og__say');
    say.setAttribute('role', 'status');
    say.setAttribute('aria-live', 'polite');
    foot.appendChild(say);
    card.appendChild(foot);

    /** The store's own swatch for this value, else the seller's photo; nothing without one. */
    function pictureOf(name, src) {
      const swatch = ctx.swatchOf ? ctx.swatchOf(name) : '';
      if (!swatch && !src) return null;
      const n = el(swatch ? 'span' : 'img', 'tq-og__pic');
      if (swatch) n.style.background = swatch;
      else {
        n.alt = '';
        n.width = 36;
        n.height = 36;
        n.loading = 'lazy';
        n.addEventListener('error', () => {
          n.hidden = true;
        });
        n.src = src;
      }
      return n;
    }

    /** Sets a box, whether or not it is on screen. */
    function put(id, value) {
      setValue(id, value);
      if (views[id]) views[id].input.value = value;
    }

    function tell(message, bad, href) {
      say.textContent = message;
      say.classList.toggle('tq-og__bad', !!bad);
      say.classList.remove('tq-og__good');
      if (href) {
        const a = el('a', '', t('tackquote.widget.grid_view_cart'));
        a.setAttribute('href', href);
        say.appendChild(a);
      }
    }

    // Boxes
    function boxFor(cell, showName, picture, tall) {
      const wrap = el('div');
      const name = el('span', 'tq-og__name', showName);
      name.setAttribute('aria-hidden', 'true');
      const input = el('input', 'tq-og__input');
      if (picture) name.insertBefore(picture, name.firstChild);
      const note = el('span', `tq-og__note${tall ? ' tq-og__note--tall' : ''}`);
      note.id = `${uid}-n-${cell.id}`;
      input.type = 'text';
      input.setAttribute('inputmode', 'numeric');
      input.setAttribute('autocomplete', 'off');
      input.setAttribute('placeholder', '0');
      input.setAttribute('data-id', cell.id);
      input.setAttribute('aria-label', t('tackquote.widget.grid_box_name', { option: cell.label }));
      input.setAttribute('aria-describedby', note.id);
      input.value = typed[cell.id] || '';
      wrap.appendChild(name);
      wrap.appendChild(input);
      wrap.appendChild(note);
      views[cell.id] = { input: input, note: note };
      return wrap;
    }

    function draw() {
      Object.keys(views).forEach((k) => {
        delete views[k];
      });
      body.textContent = '';
      groupButtons.forEach((b, i) => {
        b.setAttribute('aria-pressed', String(i === group));
      });
      if (grid.kind === 'list') {
        const list = el('ul', 'tq-og__list');
        list.setAttribute('role', 'list');
        const found = matching(grid.cells, search);
        const now = found.slice(0, shown);
        boxes = now.map((c) => [c]);
        now.forEach((c) => {
          const li = el('li');
          const src = grid.images ? grid.images[grid.cells.indexOf(c)] : null;
          li.appendChild(boxFor(c, c.label, pictureOf(c.label, src), !!stockText(c)[0]));
          list.appendChild(li);
        });
        body.appendChild(list);
        count.textContent = countOptions(found.length);
        if (found.length > now.length) {
          const more = el('button', 'tq-og__group tq-og__more', t('tackquote.widget.grid_more'));
          more.type = 'button';
          more.addEventListener('click', () => {
            const next = found[shown];
            shown += LIST_PAGE;
            draw();
            goTo(next.id);
          });
          body.appendChild(more);
        }
      } else {
        const table = el('table');
        const thead = el('thead');
        const top = el('tr');
        [grid.rowAxis]
          .concat(grid.columns, [
            t(priced ? 'tackquote.widget.grid_row_total' : 'tackquote.widget.grid_units'),
          ])
          .forEach((name) => {
            const th = el('th', '', name);
            th.setAttribute('scope', 'col');
            top.appendChild(th);
          });
        thead.appendChild(top);
        table.appendChild(thead);
        const tbody = el('tbody');
        boxes.forEach((row, r) => {
          if (!row.some((c) => c)) return;
          const tr = el('tr');
          const th = el('th');
          th.setAttribute('scope', 'row');
          const rowName = el('span', 'tq-og__rowname', grid.rows[r]);
          const picture = pictureOf(grid.rows[r], grid.images ? grid.images[r] : null);
          if (picture) rowName.insertBefore(picture, rowName.firstChild);
          th.appendChild(rowName);
          const tall = row.some((c) => c && stockText(c)[0]);
          const small = el('span', 'tq-og__rowunits');
          small.setAttribute('aria-hidden', 'true');
          th.appendChild(small);
          tr.appendChild(th);
          row.forEach((c, i) => {
            const td = el('td', c ? '' : 'tq-og__none');
            if (c) td.appendChild(boxFor(c, grid.columns[i], null, tall));
            else td.appendChild(el('span', 'tq-og__sr', t('tackquote.widget.grid_not_made')));
            tr.appendChild(td);
          });
          const units = el('td', 'tq-og__units');
          tr.appendChild(units);
          views[`row-${r}`] = { units: units, small: small };
          tbody.appendChild(tr);
        });
        table.appendChild(tbody);
        body.appendChild(table);
      }
      refresh();
    }

    function showGroup(i) {
      group = i;
      boxes = boxesOf(grid, group);
      draw();
    }

    function goTo(id) {
      const c = cells[id];
      if (c && c.group !== null && c.group !== group && grid.groups.length > 1) showGroup(c.group);
      if (c && grid.kind === 'list' && !views[id]) {
        search = '';
        shown = grid.cells.indexOf(c) + LIST_PAGE;
        const field = card.querySelector('.tq-og__search');
        if (field) field.value = '';
        draw();
      }
      if (views[id]) views[id].input.focus();
    }

    function stockText(c) {
      const left = c.left === undefined ? '' : t('tackquote.widget.grid_left', { count: c.left });
      if (c.stock === 'sold_out') return [t('tackquote.widget.grid_sold_out'), 'tq-og__bad'];
      if (c.stock === 'backorder') return [t('tackquote.widget.grid_backorder'), ''];
      if (c.stock === 'preorder') return [t('tackquote.widget.grid_preorder'), ''];
      if (c.stock === 'low_stock')
        return [left || t('tackquote.widget.grid_low_stock'), 'tq-og__warn'];
      return [left, ''];
    }

    function problemFor(id) {
      if (own[id]) return own[id];
      if (!answer) return null;
      // Without a cart button, what only the cart would refuse is no problem.
      const p = answer.problems.filter((x) => x.id === id && (cartOn || x.blocks === 'all'))[0];
      const judged = answer.lines.filter((l) => l.id === id)[0];
      // The answer may be about another number than the one in the box now.
      if (!p || (judged && judged.quantity !== Number(typed[id] || 0))) return null;
      return p;
    }

    /** The first box to look at, beside the total, with the quantity that would work. */
    function showFix() {
      const wrong = Object.keys(typed).filter((id) => id !== typing && !own[id] && problemFor(id));
      const id = wrong[0];
      fix.hidden = !id;
      if (!id) return;
      const p = problemFor(id);
      fixText.textContent =
        `${cells[id].label}: ${sentence(p)}` +
        (p.code === 'SOLD_OUT' ? ` ${t('tackquote.widget.grid_still_quote')}` : '');
      const label =
        p.use === undefined
          ? t('tackquote.widget.grid_remove')
          : t('tackquote.widget.grid_use', { count: p.use });
      fixButton.textContent = label;
      fixButton.setAttribute('aria-label', `${label}, ${cells[id].label}`);
      fixButton.setAttribute('data-fix', id);
      fixButton.setAttribute('data-use', p.use === undefined ? '' : String(p.use));
      fixMore.textContent =
        wrong.length > 1
          ? t('tackquote.widget.grid_more_to_check', { count: wrong.length - 1 })
          : '';
    }
    fixButton.addEventListener('click', () => {
      const id = fixButton.getAttribute('data-fix');
      const value = fixButton.getAttribute('data-use');
      setValue(id, value);
      goTo(id);
      if (views[id]) views[id].input.value = value;
      tell('');
      reprice(0);
    });

    /** Paints values, prices, problems and totals; never rebuilds a box being typed in. */
    function refresh() {
      const priceOf = {};
      const totalOf = {};
      (answer ? answer.lines : []).forEach((l) => {
        priceOf[l.id] = l.unitPrice;
        totalOf[l.id] = l.lineTotal;
      });
      grid.cells.forEach((c) => {
        const v = views[c.id];
        if (!v) return;
        const value = typed[c.id] || '';
        if (v.input.value !== value && doc.activeElement !== v.input) v.input.value = value;
        if (value) v.input.setAttribute('data-filled', '');
        else v.input.removeAttribute('data-filled');
        const problem = c.id === typing ? null : problemFor(c.id);
        if (problem) v.input.setAttribute('aria-invalid', 'true');
        else v.input.removeAttribute('aria-invalid');
        v.note.textContent = '';
        if (problem) {
          v.note.appendChild(el('span', 'tq-og__bad', sentence(problem)));
          return;
        }
        // The newest answer wins, also when it no longer has a price for this box.
        const price = has(priceOf, c.id) ? priceOf[c.id] : c.unitPrice;
        if (price !== undefined)
          v.note.appendChild(el('span', '', ctx.money(price, grid.currency)));
        else if (open) v.note.appendChild(el('span', '', t('tackquote.widget.price_on_request')));
        const stock = stockText(c);
        if (stock[0]) v.note.appendChild(el('span', stock[1], stock[0]));
      });
      if (grid.kind === 'grid') {
        boxes.forEach((row, r) => {
          const v = views[`row-${r}`];
          if (!v) return;
          const n = row.reduce((s, c) => s + (c ? Number(typed[c.id] || 0) : 0), 0);
          // The sum of the server's own line totals, once they are about what is typed.
          const sums = row
            .filter((c) => c && typed[c.id])
            .map((c) => (stale ? undefined : totalOf[c.id]));
          const worth =
            sums.length && sums.every((x) => x !== undefined)
              ? ctx.money(
                  sums.reduce((s, x) => s + x, 0),
                  grid.currency,
                )
              : '';
          v.units.textContent = '';
          if (n) v.units.appendChild(el('strong', '', String(n)));
          if (worth) v.units.appendChild(el('span', 'tq-og__worth', worth));
          v.small.textContent = n ? countUnits(n) + (worth ? `, ${worth}` : '') : '';
        });
      }
      const lines = linesNow();
      const units = lines.reduce((s, l) => s + l.quantity, 0);
      total.textContent = ctx.money(answer && units ? answer.total || 0 : 0, grid.currency);
      total.hidden = !!(answer && units && answer.total === undefined);
      if (stale) total.setAttribute('data-stale', '');
      else total.removeAttribute('data-stale');
      const parts = [];
      if (units) {
        if (priced && !total.hidden)
          parts.push(
            t(charged ? 'tackquote.widget.grid_estimated' : 'tackquote.widget.grid_quote_total'),
          );
        parts.push(`${countUnits(units)}, ${countOptions(lines.length)}`);
        const wrong = lines.filter((l) => l.id !== typing && problemFor(l.id)).length;
        if (wrong && priced && !total.hidden)
          parts.push(t('tackquote.widget.grid_total_includes', { options: countOptions(wrong) }));
      } else parts.push(t('tackquote.widget.grid_empty'));
      unitsText.textContent = parts.join(' · ');
      clearButton.hidden = !units;
      showFix();
      hints.textContent = '';
      if (answer && units) {
        answer.problems
          .filter((p) => p.id === null && !(cartOn && metByCart(p)))
          .forEach((p) => {
            hints.appendChild(el('p', 'tq-og__muted tq-og__warn', sentence(p)));
          });
        (answer.notes || []).forEach((n) => {
          hints.appendChild(el('p', 'tq-og__muted', n));
        });
        if (answer.unpriced)
          hints.appendChild(el('p', 'tq-og__muted', t('tackquote.widget.grid_unpriced')));
      }
    }

    /** Asks the server for the whole grid at once; an older answer never replaces a newer one. */
    function reprice(delay) {
      clearTimeout(timer);
      const mine = ++asked;
      const lines = linesNow();
      if (!lines.length) {
        answer = null;
        stale = false;
        refresh();
        return Promise.resolve(null);
      }
      stale = true;
      refresh();
      return new Promise((done) => {
        timer = setTimeout(() => {
          ctx.price(lines).then((next) => {
            if (mine === asked) {
              answer = next;
              stale = false;
              if (!next) tell(t('tackquote.widget.grid_price_failed'), true);
              refresh();
            }
            done(next);
          });
        }, delay);
      });
    }

    function setValue(id, value) {
      delete own[id];
      if (value) typed[id] = value;
      else delete typed[id];
      writeTyped(ctx.productId, typed);
    }

    card.addEventListener('input', (e) => {
      const id = e.target.getAttribute('data-id');
      if (!id || !cells[id]) return;
      // A stray letter or point is not typed; it never empties the box.
      if (isRefused(e.target.value)) {
        e.target.value = typed[id] || '';
        return;
      }
      const value = cleanQuantity(e.target.value);
      e.target.value = value;
      clearTimeout(settle);
      typing = id;
      setValue(id, value);
      tell('');
      reprice(PRICE_DELAY_MS);
    });
    card.addEventListener('focusin', (e) => {
      if (e.target.getAttribute('data-id')) e.target.select();
    });
    card.addEventListener('focusout', () => {
      if (!typing) return;
      // A moment later, so a warning that appears never moves a button under the finger.
      clearTimeout(settle);
      settle = setTimeout(() => {
        typing = '';
        refresh();
      }, 200);
    });
    card.addEventListener('paste', (e) => {
      const id = e.target.getAttribute('data-id');
      const data = e.clipboardData ? e.clipboardData.getData('text') : '';
      const pasted = id ? pasteInto(boxes, id, data) : null;
      if (!pasted) return;
      e.preventDefault();
      Object.keys(pasted.values).forEach((k) => {
        setValue(k, pasted.values[k]);
        if (views[k]) views[k].input.value = pasted.values[k];
      });
      tell(
        t('tackquote.widget.grid_pasted', { count: pasted.filled }) +
          (pasted.ignored
            ? ` ${t('tackquote.widget.grid_paste_ignored', { count: pasted.ignored })}`
            : ''),
      );
      reprice(0);
    });
    card.addEventListener('keydown', (e) => {
      const id = e.target.getAttribute('data-id');
      if (!id || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
      const step = {
        ArrowUp: [-1, 0],
        ArrowDown: [1, 0],
        ArrowLeft: [0, -1],
        ArrowRight: [0, 1],
        Enter: [1, 0],
      }[e.key];
      if (!step) return;
      // Enter must never submit the theme's product form around us.
      if (e.key === 'Enter') e.preventDefault();
      const box = e.target;
      const all = box.selectionStart === 0 && box.selectionEnd === box.value.length;
      if (e.key === 'ArrowLeft' && !all && box.selectionStart > 0) return;
      if (e.key === 'ArrowRight' && !all && box.selectionEnd < box.value.length) return;
      const next = nextBox(boxes, id, step[0], step[1]);
      if (!next) return;
      e.preventDefault();
      goTo(next);
    });

    function setBusy(on) {
      busy = on;
      [cartButton, quoteButton].forEach((b) => {
        if (on) b.setAttribute('aria-disabled', 'true');
        else b.removeAttribute('aria-disabled');
      });
      cartButton.textContent = t(
        on === 'cart' ? 'tackquote.widget.grid_adding' : 'tackquote.widget.grid_add_all',
      );
      // The quote cart's button may have come onto the page with these lines.
      if (!on) keepClear();
    }

    /** Units of this product the store's cart holds, as last read. */
    function holds(cart) {
      if (cart) inCart = Object.keys(cells).reduce((s, id) => s + (cart.units[id] || 0), 0);
    }

    /** The product's minimum counts what is already in the cart, for the cart only. */
    function metByCart(p) {
      const units = linesNow().reduce((s, l) => s + l.quantity, 0);
      return p.code === 'MIN_PARENT_QTY' && inCart > 0 && inCart + units >= p.limit;
    }

    /** The newest answer, then the first problem that stops this button; null = go on. */
    function check(cart) {
      return (cart ? storeCart.read().then(holds) : Promise.resolve())
        .then(() => reprice(0))
        .then((fresh) => {
          if (!fresh) return t('tackquote.widget.grid_price_failed');
          const stop = fresh.problems.filter((p) => (cart ? !metByCart(p) : p.blocks === 'all'));
          if (!stop.length) return null;
          const boxed = stop.filter((p) => p.id && cells[p.id])[0];
          if (!boxed) return sentence(stop[0]);
          goTo(boxed.id);
          return `${cells[boxed.id].label}: ${sentence(boxed)}`;
        });
    }

    function start() {
      if (busy) return false;
      typing = '';
      if (linesNow().length) return true;
      tell(t('tackquote.widget.grid_type_first'), true);
      const first = grid.cells.filter((c) => views[c.id])[0];
      if (first) goTo(first.id);
      return false;
    }

    cartButton.addEventListener('click', () => {
      // `busy` is set before anything is awaited: a second click finds it set.
      if (!start()) return;
      setBusy('cart');
      own = {};
      tell('');
      check(true)
        .then((stop) => {
          if (stop) {
            tell(t('tackquote.widget.grid_nothing_added', { reason: stop }), true);
            return null;
          }
          const lines = linesNow();
          return storeCart.add(lines).then((done) => {
            if (!ctx.cart) showCartCount(done.cart);
            holds(done.cart);
            done.added.forEach((id) => {
              setValue(id, '');
              if (views[id]) views[id].input.value = '';
            });
            done.refused.forEach((id) => {
              own[id] = {
                id: id,
                code: 'STORE_REFUSED',
                message: done.reasons[id] || '',
                blocks: 'cart',
              };
            });
            // In a list the last full stop is the list's own.
            const names = done.refused
              .map((id) =>
                [cells[id].label, (done.reasons[id] || '').replace(/[.\u3002]$/, '')]
                  .filter(Boolean)
                  .join(': '),
              )
              .slice(0, 5)
              .join('; ');
            if (done.unsure) tell(t('tackquote.widget.grid_cart_unsure'), true, storeCart.url);
            else if (done.added.length) {
              tell(
                t('tackquote.widget.grid_added', { options: countOptions(done.added.length) }),
                false,
                storeCart.url,
              );
              say.classList.add('tq-og__good');
              // What went in is good news; only the rest is a problem.
              if (done.refused.length)
                say.appendChild(
                  el(
                    'span',
                    'tq-og__bad tq-og__refused',
                    t('tackquote.widget.grid_not_accepted', { refused: names }),
                  ),
                );
            } else tell(t('tackquote.widget.grid_refused_all', { refused: names }), true);
            return reprice(0);
          });
        })
        .catch(() => {
          tell(t('tackquote.widget.grid_cart_unsure'), true, storeCart.url);
        })
        .then(() => {
          setBusy(false);
          refresh();
        });
    });

    quoteButton.addEventListener('click', () => {
      if (!start()) return;
      setBusy('quote');
      tell('');
      check(false)
        .then((stop) => {
          if (stop) {
            tell(stop, true);
            return;
          }
          const priceOf = {};
          answer.lines.forEach((l) => {
            priceOf[l.id] = l.unitPrice;
          });
          const lines = linesNow();
          ctx.quote(
            lines.map((l) => ({
              cell: cells[l.id],
              quantity: l.quantity,
              unitPrice: has(priceOf, l.id) ? priceOf[l.id] : undefined,
            })),
          );
          // Emptied, so a second press adds nothing twice.
          lines.forEach((l) => {
            setValue(l.id, '');
            if (views[l.id]) views[l.id].input.value = '';
          });
          tell(t('tackquote.widget.grid_quoted', { options: countOptions(lines.length) }));
          const view = el('button', 'tq-og__group', t('tackquote.widget.view_quote_cart'));
          view.type = 'button';
          view.addEventListener('click', ctx.openQuote);
          say.appendChild(view);
          reprice(0);
        })
        .catch(() => {
          tell(t('tackquote.widget.grid_price_failed'), true);
        })
        .then(() => {
          setBusy(false);
        });
    });

    draw();
    if (linesNow().length) reprice(0);

    /*
     * The floating quote cart is fixed over one of the page's corners. Where it would sit on
     * the pinned total, its buttons and messages keep clear of it. On a phone the total is not
     * pinned, so the page scrolls it under the cart, which steps aside while it is there.
     */
    function keepClear() {
      foot.style.paddingLeft = '';
      foot.style.paddingRight = '';
      const fab = doc.querySelector(ctx.launcher || '#tack-fab');
      if (!fab) return;
      const f = fab.getBoundingClientRect();
      const pinned = global.getComputedStyle(foot).position === 'sticky';
      const b = foot.getBoundingClientRect();
      const beside = b.width > 0 && f.width > 0 && f.left < b.right && f.right > b.left;
      fab.classList.toggle(
        'tq-og-aside',
        !pinned && beside && f.top < b.bottom && f.bottom > b.top,
      );
      if (!pinned || !beside) return;
      if (f.left + f.right > b.left + b.right) {
        foot.style.paddingRight = `${Math.ceil(b.right - f.left) + 12}px`;
      } else {
        foot.style.paddingLeft = `${Math.ceil(f.right - b.left) + 12}px`;
      }
    }
    keepClear();
    global.addEventListener('resize', keepClear);
    let framed = false;
    global.addEventListener(
      'scroll',
      () => {
        if (framed) return;
        framed = true;
        global.requestAnimationFrame(() => {
          framed = false;
          keepClear();
        });
      },
      { passive: true },
    );
  }

  global.TackQuoteOptionGrid = {
    mount: mount,
    moneyLike: moneyLike,
    // For the specs: the pure rules and the cart exchange.
    _: { cleanQuantity, matching, readable, boxesOf, nextBox, pasteInto, addToStoreCart, cartFrom },
  };
})(typeof window !== 'undefined' ? window : this);
