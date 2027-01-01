/**
 * The size and color grid on a Shopware product page.
 *
 * The grid itself is option-grid.js, the same file TackQuote's other storefronts use. This
 * one gives it the shop's side: what to show (OptionGridService), the cart, the quote form
 * and the theme's colors. Nothing is asked before the shopper is about to see the grid; if
 * anything is missing, the page stays as it was.
 */
(function () {
    'use strict';

    // ── Asking the shop ─────────────────────────────────────────────────────

    /** POST a form; the answer's JSON, or a rejection with the shop's `{code}` or null. */
    function post(url, fields) {
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            body: new URLSearchParams(fields),
        }).then(
            function (response) {
                return response.json().then(
                    function (body) {
                        return response.ok ? body : Promise.reject(body && body.code ? body : null);
                    },
                    function () {
                        return Promise.reject(null);
                    }
                );
            },
            function () {
                return Promise.reject(null);
            }
        );
    }

    /** The shop's cart, as the grid uses it. */
    function cartOf(at, ask, changed) {
        return {
            url: at.cartUrl,
            read: function () {
                return ask(at.checkUrl, { productId: at.productId, lines: '[]' }).then(
                    function (got) {
                        return got.cart || null;
                    },
                    function () {
                        return null;
                    }
                );
            },
            add: function (lines) {
                return ask(at.addUrl, { productId: at.productId, lines: toLines(lines) }).then(
                    function (got) {
                        if (got.added.length) changed();
                        return Object.assign({ unsure: false }, got);
                    },
                    function (error) {
                        // The shop said why it did not even try: nothing went in.
                        if (error && error.code) {
                            return {
                                added: [],
                                refused: lines.map(function (l) {
                                    return l.id;
                                }),
                                reasons: {},
                                unsure: false,
                                cart: null,
                            };
                        }
                        // No answer: some may be in the cart. Only the cart can tell.
                        changed();
                        return { added: [], refused: [], reasons: {}, unsure: true, cart: null };
                    }
                );
            },
        };
    }

    function toLines(lines) {
        return JSON.stringify(
            lines.map(function (l) {
                return { id: l.id, quantity: l.quantity };
            })
        );
    }

    /** Shopware's own header cart reads itself again (its CartWidget plugin). */
    function cartChanged() {
        try {
            window.PluginManager.getPluginInstances('CartWidget').forEach(function (widget) {
                widget.fetch();
            });
        } catch (e) {
            // A theme without that widget: the cart page is right anyway.
        }
    }

    // ── Text and money ──────────────────────────────────────────────────────

    function translator(text) {
        return function (key, params) {
            return String(text[key] || '').replace(/\{(\w+)\}/g, function (whole, name) {
                return params && params[name] !== undefined && params[name] !== null ? String(params[name]) : whole;
            });
        };
    }

    /** As the shop writes prices: its language (`<html lang>`) and its number of decimals. */
    function moneyIn(language, decimals) {
        return function (amount, currency) {
            const shape = {
                style: 'currency',
                currency: currency,
                minimumFractionDigits: decimals,
                maximumFractionDigits: decimals,
            };
            try {
                return new Intl.NumberFormat(language || undefined, shape).format(amount);
            } catch (e) {
                return amount.toFixed(decimals) + ' ' + currency;
            }
        };
    }

    // ── The quote form ──────────────────────────────────────────────────────

    /** Saved lines with new ones added: the same variant is one line. */
    function merged(saved, lines) {
        const out = saved.map(function (l) {
            return Object.assign({}, l);
        });
        lines.forEach(function (line) {
            const id = String(line.cell.id);
            const same = out.filter(function (l) {
                return l.id === id;
            })[0];
            if (same) same.quantity += line.quantity;
            else out.push({ id: id, name: line.cell.name, quantity: line.quantity });
        });
        return out;
    }

    /**
     * The variants a quote is asked for, shown in the product's quote form and kept for the
     * visit, so a page change does not lose them. The shop looks up name, number and price.
     */
    function quoteList(modal, family) {
        const root = modal.closest('.tack-quote-request');
        const form = modal.querySelector('.js-tack-quote-form');
        const box = modal.querySelector('.js-tack-quote-lines');
        const quantity = modal.querySelector('.js-tack-quote-quantity');
        const key = 'tackquote-grid-quote-' + family;
        let lines = [];
        try {
            const saved = JSON.parse(window.sessionStorage.getItem(key) || '[]');
            lines = saved.filter(function (l) {
                return l && typeof l.id === 'string' && typeof l.name === 'string' && l.quantity > 0;
            });
        } catch (e) {
            lines = [];
        }

        function set(next) {
            lines = next;
            try {
                window.sessionStorage.setItem(key, JSON.stringify(lines));
            } catch (e) {
                // Storage switched off: the list lives as long as the page.
            }
            draw();
        }

        function draw() {
            box.textContent = '';
            box.classList.toggle('d-none', lines.length === 0);
            quantity.classList.toggle('d-none', lines.length > 0);
            if (!lines.length) return;
            const title = document.createElement('p');
            title.className = 'mb-1 fw-bold';
            title.textContent = box.getAttribute('data-title');
            const list = document.createElement('ul');
            list.className = 'list-unstyled mb-0';
            lines.forEach(function (line) {
                const row = document.createElement('li');
                row.className = 'd-flex justify-content-between align-items-center';
                const words = document.createElement('span');
                words.textContent = line.quantity + ' × ' + line.name;
                const remove = document.createElement('button');
                remove.type = 'button';
                // Beside a long name the button must keep its width, or the theme cuts its label to "Remo...".
                remove.className = 'btn btn-link btn-sm flex-shrink-0';
                remove.textContent = box.getAttribute('data-remove');
                remove.setAttribute('aria-label', box.getAttribute('data-remove') + ': ' + line.name);
                remove.addEventListener('click', function () {
                    set(
                        lines.filter(function (l) {
                            return l.id !== line.id;
                        })
                    );
                });
                row.appendChild(words);
                row.appendChild(remove);
                list.appendChild(row);
            });
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'lines';
            field.value = toLines(lines);
            box.appendChild(title);
            box.appendChild(list);
            box.appendChild(field);
        }

        root.addEventListener('tackquote:quoted', function () {
            set([]);
        });
        draw();

        return {
            add: function (more) {
                // A request sent before left its thanks in place of the form.
                form.classList.remove('d-none');
                modal.querySelector('.js-tack-quote-success').classList.add('d-none');
                set(merged(lines, more));
            },
            open: function () {
                window.bootstrap.Modal.getOrCreateInstance(modal).show();
            },
        };
    }

    // ── The theme's colors ──────────────────────────────────────────────────

    let pixel = null;

    /** A CSS color as [r, g, b, alpha 0..1], or null; a canvas reads every notation. */
    function color(value) {
        const m = /^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+))?\s*\)$/.exec(value || '');
        if (m) return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
        if (!value || !window.CSS || !window.CSS.supports('color', value)) return null;
        if (!pixel) {
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            pixel = canvas.getContext('2d', { willReadFrequently: true });
        }
        if (!pixel) return null;
        pixel.clearRect(0, 0, 1, 1);
        pixel.fillStyle = value;
        pixel.fillRect(0, 0, 1, 1);
        const d = pixel.getImageData(0, 0, 1, 1).data;
        return [d[0], d[1], d[2], d[3] / 255];
    }

    function luminance(c) {
        const v = [c[0], c[1], c[2]].map(function (n) {
            const s = n / 255;
            return s <= 0.04045 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
        });
        return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
    }

    /** WCAG contrast of two opaque colors; 0 when either cannot be told. */
    function contrast(a, b) {
        if (!a || !b || a[3] < 1 || b[3] < 1) return 0;
        const x = luminance(a);
        const y = luminance(b);
        return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
    }

    /** The shared grid's message colors, on a light and on a dark page. */
    const MESSAGES = {
        good: [[27, 110, 60, 1], [143, 216, 168, 1]],
        bad: [[179, 38, 30, 1], [255, 180, 171, 1]],
        warn: [[138, 75, 0, 1], [255, 204, 128, 1]],
    };

    /**
     * The line around the boxes. The shared grid's own, gray at 40%, is 1.6:1 on a white page and
     * vanishes on a mid-gray one. Under 1.3:1 it is the text's color, as light as 3:1 allows
     * (WCAG 1.4.11); anywhere else null, and the grid's own line stays.
     */
    function border(text, page) {
        function over(c, strength) {
            return [0, 1, 2]
                .map(function (i) {
                    return Math.round(c[i] * strength + page[i] * (1 - strength));
                })
                .concat(1);
        }
        if (contrast(over([127, 127, 127], 0.4), page) >= 1.3) return null;
        let twentieths = 8;
        while (twentieths < 20 && contrast(over(text, twentieths / 20), page) < 3) twentieths += 1;
        return over(text, twentieths / 20);
    }

    /** The theme's colors where they can be read, black or white where not. */
    function palette(theme) {
        const page = theme.page || [255, 255, 255, 1];
        const black = [0, 0, 0, 1];
        const white = [255, 255, 255, 1];
        const ink = contrast(white, page) > contrast(black, page) ? white : black;
        const text = contrast(theme.text, page) >= 4.5 ? theme.text : ink;
        const usable = contrast(theme.words, theme.fill) >= 4.5 && contrast(theme.fill, page) >= 3;
        // On a mid-gray page green, red and amber cannot be read: the message is in the text's color.
        function message(name) {
            const own = MESSAGES[name][ink === white ? 1 : 0];
            return contrast(own, page) >= 4.5 ? own : ink;
        }
        return {
            page: page,
            good: message('good'),
            bad: message('bad'),
            warn: message('warn'),
            line: border(text, page),
            text: text,
            accent: usable ? theme.fill : ink,
            onAccent: usable ? theme.words : page,
            dark: ink === white,
        };
    }

    /** Put the theme's colors, corners and font on the grid; whether the page is dark. */
    function dress(host) {
        let page = null;
        for (let n = host; n && !page; n = n.parentElement) {
            const c = color(window.getComputedStyle(n).backgroundColor);
            page = c && c[3] === 1 ? c : null;
        }
        const button = document.querySelector('.btn-buy') || document.querySelector('.btn-primary');
        const own = window.getComputedStyle(host);
        const look = button ? window.getComputedStyle(button) : null;
        const p = palette({
            page: page,
            text: color(own.color),
            fill: look ? color(look.backgroundColor) : null,
            words: look ? color(look.color) : null,
        });
        const css = function (c) {
            return 'rgb(' + c[0] + ', ' + c[1] + ', ' + c[2] + ')';
        };
        const vars = {
            '--tq-bg': css(p.page),
            '--tq-color': css(p.text),
            '--tq-good': css(p.good),
            '--tq-bad': css(p.bad),
            '--tq-warn': css(p.warn),
            // A theme that sets its own keeps it.
            '--tq-input-border': p.line && !own.getPropertyValue('--tq-input-border').trim() ? css(p.line) : '',
            '--tq-accent': css(p.accent),
            '--tq-accent-text': css(p.onAccent),
            '--tq-btn-radius': look ? look.borderTopLeftRadius : '',
            '--tq-btn-font': look ? look.fontFamily : '',
        };
        Object.keys(vars).forEach(function (name) {
            if (vars[name]) host.style.setProperty(name, vars[name]);
        });
        return p.dark;
    }

    // ── Drawing ─────────────────────────────────────────────────────────────

    let library = null;

    /** The shared grid script, loaded once. */
    function loadLibrary(url) {
        if (window.TackQuoteOptionGrid) return Promise.resolve(window.TackQuoteOptionGrid);
        if (!library) {
            library = new Promise(function (resolve) {
                const script = document.createElement('script');
                script.src = url;
                script.async = true;
                script.onload = function () {
                    resolve(window.TackQuoteOptionGrid || null);
                };
                script.onerror = function () {
                    resolve(null);
                };
                document.head.appendChild(script);
            });
        }
        return library;
    }

    function draw(host) {
        const at = {
            productId: host.getAttribute('data-tackquote-grid'),
            checkUrl: host.getAttribute('data-check-url'),
            addUrl: host.getAttribute('data-add-url'),
            cartUrl: host.getAttribute('data-cart-url'),
        };
        const modal = document.querySelector(host.getAttribute('data-quote-form'));
        return Promise.all([
            post(host.getAttribute('data-grid-url'), { productId: at.productId }),
            loadLibrary(host.getAttribute('data-script-url')),
        ])
            .then(function (got) {
                const answer = got[0];
                if (!got[1] || !modal || answer.status !== 'ok') {
                    host.remove();
                    return;
                }
                const quotes = quoteList(modal, host.getAttribute('data-family'));
                host.hidden = false;
                got[1].mount(host, {
                    answer: answer,
                    productId: host.getAttribute('data-family'),
                    productName: answer.grid.name,
                    t: translator(answer.text),
                    money: moneyIn(document.documentElement.lang, answer.decimals),
                    dark: dress(host),
                    inColumn: true,
                    canCart: function () {
                        return answer.cart === true;
                    },
                    cart: cartOf(at, post, cartChanged),
                    themeButton: function (button, second) {
                        button.classList.add('btn', second ? 'btn-outline-primary' : 'btn-primary');
                    },
                    price: function (lines) {
                        return post(at.checkUrl, { productId: at.productId, lines: toLines(lines) }).catch(function () {
                            return null;
                        });
                    },
                    quote: quotes.add,
                    openQuote: quotes.open,
                });
            })
            .catch(function () {
                host.remove();
            });
    }

    function start() {
        // The same script stands beside every product form on the page.
        const hosts = document.querySelectorAll('[data-tackquote-grid]:not([data-tackquote-seen])');
        hosts.forEach(function (host) {
            host.setAttribute('data-tackquote-seen', '');
            if (typeof window.IntersectionObserver !== 'function') {
                draw(host);
                return;
            }
            // A hidden element is never "seen", so the element before it is watched.
            const near = new window.IntersectionObserver(
                function (entries) {
                    if (
                        entries.some(function (e) {
                            return e.isIntersecting;
                        })
                    ) {
                        near.disconnect();
                        draw(host);
                    }
                },
                { rootMargin: '400px' }
            );
            near.observe(host.previousElementSibling || host.parentElement);
        });
    }

    // Node tests load this file without a page; browsers have no `module`.
    if (typeof module === 'object' && module && module.exports) {
        module.exports = { cartOf: cartOf, color: color, dress: dress, merged: merged, moneyIn: moneyIn, palette: palette, toLines: toLines, translator: translator };
        return;
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
