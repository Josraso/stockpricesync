/* Sincronizador de stock y precios 2.0 — panel. Sin scripts en línea (CSP de PS 8/9). @author josra */
(function () {
    'use strict';

    function base() {
        var r = document.getElementById('sps-root');
        return r ? r.getAttribute('data-sps-base') : '';
    }

    function esc(t) {
        var d = document.createElement('div');
        d.textContent = t === null || t === undefined ? '' : String(t);
        return d.innerHTML;
    }

    function each(sel, fn) {
        var l = document.querySelectorAll(sel);
        for (var i = 0; i < l.length; i++) { fn(l[i]); }
    }

    function getJson(url, cb) {
        var x = new XMLHttpRequest();
        x.open('GET', url + '&_=' + Date.now(), true);
        x.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        x.onreadystatechange = function () {
            if (x.readyState !== 4) { return; }
            var d = null;
            try { d = JSON.parse(x.responseText); } catch (e) { d = null; }
            if (!d) {
                var t = (x.responseText || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().substring(0, 200);
                d = { success: false, error: 'Respuesta no válida del servidor (HTTP ' + x.status + ')' + (t ? ': ' + t : '') };
            }
            cb(d);
        };
        x.send();
    }

    var running = false;
    function warnLeave(e) {
        if (!running) { return undefined; }
        var m = 'Se están enviando datos. Si sales, lo que quede lo enviará el cron.';
        e.returnValue = m;
        return m;
    }

    function runLoop(initialPending) {
        var box = document.querySelector('[data-sps-progress]');
        var bar = document.querySelector('[data-sps-bar]');
        var txt = document.querySelector('[data-sps-progress-text]');
        var done = document.querySelector('[data-sps-done]');
        var counter = document.querySelector('[data-sps-pending]');
        var total = Math.max(initialPending || 0, 1);
        var tot = { ok: 0, warn: 0, retry: 0, failed: 0 };
        running = true;
        window.addEventListener('beforeunload', warnLeave);
        if (box) { box.style.display = ''; }
        if (done) { done.style.display = 'none'; }

        var finish = function (cls, html) {
            running = false;
            window.removeEventListener('beforeunload', warnLeave);
            if (box) { box.style.display = 'none'; }
            if (done) { done.className = 'alert ' + cls; done.innerHTML = html; done.style.display = ''; }
        };

        var step = function () {
            getJson(base() + '&sps_ajax=runQueue', function (d) {
                if (!d.success) {
                    finish('alert-danger', '<strong>Error:</strong> ' + esc(d.error));
                    return;
                }
                var s = d.stats || {};
                tot.ok += s.ok || 0; tot.warn += s.warn || 0; tot.retry += s.retry || 0; tot.failed += s.failed || 0;
                total = Math.max(total, d.pending + tot.ok + tot.warn + tot.failed);
                var pct = Math.min(100, Math.round(100 * (total - d.pending) / total));
                if (bar) { bar.style.width = pct + '%'; bar.textContent = pct + '%'; }
                if (counter) { counter.textContent = d.pending; }
                if (txt) {
                    txt.textContent = 'Enviados: ' + tot.ok + ' · con aviso: ' + tot.warn + ' · con error (se reintentan): ' + tot.retry
                        + ' · quedan ' + d.pending + '.';
                }
                var summary = tot.ok + ' bien, ' + tot.warn + ' con aviso, ' + (tot.retry + tot.failed) + ' con error.';
                if (!d.pending) {
                    finish(tot.retry || tot.failed ? 'alert-warning' : 'alert-success', '<strong>Terminado.</strong> ' + esc(summary)
                        + (tot.warn || tot.retry || tot.failed ? ' El detalle está en «Registros».' : ''));
                    return;
                }
                if (!(s.sent || s.ok || s.warn || s.retry || s.failed)) {
                    finish('alert-info', '<strong>Parado.</strong> ' + esc(summary) + ' Quedan ' + esc(d.pending)
                        + ' esperando su próximo reintento: los enviará el cron.');
                    return;
                }
                setTimeout(step, 200);
            });
        };
        step();
    }

    function ruleExample(box) {
        var rate = parseFloat(box.getAttribute('data-rate')) || 0;
        var out = box.querySelector('[data-sps-rule-example]');
        var field = function (a, b) { return document.querySelector('[name="' + a + '"]') || document.querySelector('[name="' + b + '"]'); };
        var pctEl = field('rule_percent', 'STOCKPRICESYNC_RULE_PERCENT');
        var fixEl = field('rule_fixed', 'STOCKPRICESYNC_RULE_FIXED');
        var rndEl = field('rule_rounding', 'STOCKPRICESYNC_RULE_ROUNDING');
        if (!out || !pctEl) { return; }
        var num = function (el) { return el ? (parseFloat(String(el.value).replace(',', '.')) || 0) : 0; };
        var fmt = function (n) { return n.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, '.'); };
        var roundFinal = function (f, mode) {
            f = Math.round(f * 100) / 100;
            if (mode === '00') { return Math.ceil(f - 0.000001); }
            var t = Math.floor(f) + parseInt(mode, 10) / 100;
            if (t + 0.000001 < f) { t += 1; }
            return Math.round(t * 100) / 100;
        };
        var lastCat = null;
        var checked = function (a, b) { return document.querySelector('[name="' + a + '"]:checked') || document.querySelector('[name="' + b + '"]:checked'); };
        var paint = function () {
            var scope = checked('rule_scope', 'STOCKPRICESYNC_RULE_SCOPE');
            var byCat = scope && scope.value === 'cat';
            var taxEl = checked('rule_fixed_tax', 'STOCKPRICESYNC_RULE_FIXED_TAX');
            var withTax = taxEl && taxEl.value === '1';
            var pct, fix, label = '';
            if (byCat) {
                if (!lastCat) {
                    each('[data-sps-cats] tr[data-cat]', function (tr) {
                        if (!lastCat && (tr.querySelector('[name^="cat_pct"]').value !== '' || tr.querySelector('[name^="cat_fix"]').value !== '')) { lastCat = tr; }
                    });
                }
                if (!lastCat) {
                    out.textContent = 'Pon el % o el importe en alguna categoría para ver un ejemplo.';
                    return;
                }
                pct = num(lastCat.querySelector('[name^="cat_pct"]'));
                fix = num(lastCat.querySelector('[name^="cat_fix"]'));
                label = 'Categoría «' + lastCat.querySelector('td').textContent.replace(/\s+/g, ' ').trim() + '». ';
            } else {
                pct = num(pctEl);
                fix = num(fixEl);
            }
            pct = Math.max(-99, Math.min(1000, pct));
            var mode = rndEl ? rndEl.value : '';
            var t = 1 + rate / 100;
            var p = 100;
            if (byCat && !pct && !fix) {
                mode = '';
            }
            if (pct || fix || mode !== '') {
                p = Math.max(0, 100 * (1 + pct / 100) + (withTax ? fix / t : fix));
                if (mode !== '' && p > 0) { p = roundFinal(p * t, mode) / t; }
            }
            var owner = document.querySelector('[name="price_owner"]:checked');
            out.textContent = (owner && owner.value !== 'master' ? '(Ahora manda la hija; si eligieras la principal) ' : '') + label
                + 'Ejemplo con IVA ' + String(rate).replace('.', ',') + ' %: principal 100,00 € sin IVA → ' + fmt(p) + ' € sin IVA / ' + fmt(p * t) + ' € con IVA';
        };
        each('[name="rule_percent"],[name="rule_fixed"],[name="rule_rounding"],[name="price_owner"],[name="rule_scope"],[name="rule_fixed_tax"],[name="STOCKPRICESYNC_RULE_PERCENT"],[name="STOCKPRICESYNC_RULE_FIXED"],[name="STOCKPRICESYNC_RULE_ROUNDING"],[name="STOCKPRICESYNC_RULE_SCOPE"],[name="STOCKPRICESYNC_RULE_FIXED_TAX"]', function (el) {
            el.addEventListener('input', paint);
            el.addEventListener('change', paint);
        });
        each('[data-sps-cats] [data-sps-cat-input]', function (el) {
            var tr = el.closest('tr');
            el.addEventListener('focus', function () { lastCat = tr; paint(); });
            el.addEventListener('input', function () { lastCat = tr; paint(); });
        });
        paint();
    }

    /** Regla por categorías: mostrar el árbol o el % e importe generales, plegar, buscar */
    function catRules(box) {
        var group = function (name) {
            var el = document.querySelector('[name="' + name + '"]');
            return el ? el.closest('.form-group') : null;
        };
        var rows = box.querySelectorAll('tr[data-cat]');
        var collapsed = {};
        var hiddenByParent = function (tr) {
            var parent = tr.getAttribute('data-parent');
            while (parent && collapsed[parent] !== undefined) {
                if (collapsed[parent]) { return true; }
                var p = box.querySelector('tr[data-cat="' + parent + '"]');
                parent = p ? p.getAttribute('data-parent') : null;
            }
            return false;
        };
        var search = box.querySelector('[data-sps-cat-search]');
        var only = box.querySelector('[data-sps-cat-only]');
        var count = box.querySelector('[data-sps-cat-count]');
        var refresh = function () {
            var q = search ? search.value.trim().toLowerCase() : '';
            var withRule = 0;
            for (var i = 0; i < rows.length; i++) {
                var tr = rows[i];
                var has = tr.querySelector('[name^="cat_pct"]').value.trim() !== '' || tr.querySelector('[name^="cat_fix"]').value.trim() !== '';
                tr.classList.toggle('success', has);
                if (has) { withRule++; }
                var show;
                if (q !== '') {
                    show = tr.getAttribute('data-name').indexOf(q) !== -1;
                } else {
                    show = !hiddenByParent(tr);
                }
                if (only && only.checked && !has) { show = false; }
                tr.style.display = show ? '' : 'none';
                var icon = tr.querySelector('[data-sps-cat-toggle] i');
                if (icon) { icon.className = collapsed[tr.getAttribute('data-cat')] ? 'icon-caret-right' : 'icon-caret-down'; }
            }
            if (count) { count.textContent = withRule + ' categorías con regla'; }
        };
        for (var i = 0; i < rows.length; i++) {
            collapsed[rows[i].getAttribute('data-cat')] = false;
        }
        each('[data-sps-cat-toggle]', function (a) {
            a.addEventListener('click', function (e) {
                e.preventDefault();
                var id = a.closest('tr').getAttribute('data-cat');
                collapsed[id] = !collapsed[id];
                refresh();
            });
        });
        each('[data-sps-cat-all]', function (b) {
            b.addEventListener('click', function () {
                var open = b.getAttribute('data-sps-cat-all') === '1';
                for (var k in collapsed) {
                    if (collapsed.hasOwnProperty(k)) {
                        var tr = box.querySelector('tr[data-cat="' + k + '"]');
                        // Plegar todo: quedan a la vista las categorías principales
                        collapsed[k] = !open && tr && tr.querySelector('[data-sps-cat-toggle]') ? true : false;
                    }
                }
                refresh();
            });
        });
        if (search) { search.addEventListener('input', refresh); }
        if (only) { only.addEventListener('change', refresh); }
        each('[data-sps-cats] [data-sps-cat-input]', function (el) { el.addEventListener('input', refresh); });

        var scopeName = document.querySelector('[name="rule_scope"]') ? 'rule_scope' : 'STOCKPRICESYNC_RULE_SCOPE';
        var prefix = scopeName === 'rule_scope' ? 'rule_' : 'STOCKPRICESYNC_RULE_';
        var toggleScope = function () {
            var sel = document.querySelector('[name="' + scopeName + '"]:checked');
            var byCat = sel && sel.value === 'cat';
            var g;
            if ((g = group(prefix + 'PERCENT')) || (g = group(prefix + 'percent'))) { g.style.display = byCat ? 'none' : ''; }
            if ((g = group(prefix + 'FIXED')) || (g = group(prefix + 'fixed'))) { g.style.display = byCat ? 'none' : ''; }
            var tree = box.closest('.form-group');
            if (tree) { tree.style.display = byCat ? '' : 'none'; }
        };
        each('[name="' + scopeName + '"]', function (el) { el.addEventListener('change', toggleScope); });
        toggleScope();
        refresh();
    }

    document.addEventListener('DOMContentLoaded', function () {
        each('[data-sps-confirm]', function (el) {
            el.addEventListener('click', function (e) {
                if (!window.confirm(el.getAttribute('data-sps-confirm'))) { e.preventDefault(); e.stopPropagation(); }
            });
        });

        each('[data-sps-copy]', function (btn) {
            btn.addEventListener('click', function () {
                var input = document.getElementById(btn.getAttribute('data-sps-copy'));
                if (!input) { return; }
                input.select();
                try { document.execCommand('copy'); } catch (e) { /* nada */ }
                var old = btn.innerHTML;
                btn.innerHTML = '<i class="icon-ok"></i> Copiado';
                setTimeout(function () { btn.innerHTML = old; }, 2000);
            });
        });

        each('[data-sps-test]', function (btn) {
            btn.addEventListener('click', function () {
                var who = btn.getAttribute('data-sps-test');
                var id = btn.getAttribute('data-id') || '';
                var out = document.querySelector('[data-sps-test-result="' + (who === 'main' ? 'main' : id) + '"]');
                btn.disabled = true;
                if (out) { out.innerHTML = '<i class="icon-refresh icon-spin"></i> Probando…'; }
                var url = who === 'main' ? base() + '&sps_ajax=testMain' : base() + '&sps_ajax=testShop&id_shop_remote=' + encodeURIComponent(id);
                getJson(url, function (d) {
                    btn.disabled = false;
                    if (!out) { return; }
                    out.innerHTML = d.success
                        ? '<span class="text-success"><i class="icon-check"></i> ' + esc(d.message) + '</span>'
                        : '<span class="text-danger"><i class="icon-remove"></i> ' + esc(d.error) + '</span>';
                });
            });
        });

        each('[data-sps-sendall]', function (btn) {
            btn.addEventListener('click', function () {
                if (running) { return; }
                var ask = btn.getAttribute('data-sps-ask');
                if (ask && !window.confirm(ask)) { return; }
                var sel = document.querySelector('[data-sps-sendall-type]');
                var type = btn.getAttribute('data-type') || (sel ? sel.value : 'both');
                btn.disabled = true;
                getJson(base() + '&sps_ajax=enqueueAll&type=' + encodeURIComponent(type) + '&id_shop_remote=' + encodeURIComponent(btn.getAttribute('data-id') || '0'), function (d) {
                    btn.disabled = false;
                    if (!d.success) {
                        window.alert(d.error);
                        return;
                    }
                    runLoop(d.pending);
                });
            });
        });

        each('[data-sps-run]', function (btn) {
            btn.addEventListener('click', function () {
                if (running) { return; }
                var c = document.querySelector('[data-sps-pending]');
                runLoop(c ? parseInt(c.textContent, 10) : 0);
            });
        });

        each('[data-sps-cats]', catRules);
        each('[data-sps-rule]', ruleExample);

        // Comparar con una hija: botón ocupado mientras carga
        each('[data-sps-busy]', function (btn) {
            btn.form.addEventListener('submit', function () {
                btn.disabled = true;
                btn.innerHTML = '<i class="icon-refresh icon-spin"></i> ' + btn.getAttribute('data-sps-busy');
            });
        });

        // Productos sin pareja: filtrar por motivo y por activo
        var matchKind = '';
        function matchFilter() {
            var sel = document.querySelector('[data-sps-active]');
            var act = sel ? sel.value : '';
            var shown = 0;
            each('#sps-match-table tbody tr', function (tr) {
                var ok = (matchKind === '' || tr.getAttribute('data-kind') === matchKind)
                    && (act === '' || tr.getAttribute('data-active') === act);
                tr.style.display = ok ? '' : 'none';
                if (ok) { shown++; }
            });
            var c = document.querySelector('[data-sps-match-count]');
            if (c) { c.textContent = shown + ' en pantalla'; }
        }
        each('[data-sps-kind]', function (a) {
            a.addEventListener('click', function (e) {
                e.preventDefault();
                matchKind = a.getAttribute('data-sps-kind');
                each('[data-sps-kind]', function (o) { o.classList.toggle('active', o === a); });
                matchFilter();
            });
        });
        each('[data-sps-active]', function (s) {
            s.addEventListener('change', matchFilter);
        });
        if (document.getElementById('sps-match-table')) { matchFilter(); }
    });
})();
