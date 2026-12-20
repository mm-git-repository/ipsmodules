(function () {
    'use strict';

    var state = window.__THS_INITIAL__ || {};
    var root = document.getElementById('ths-tile-root');
    if (!root) return;

    /* Erst nach der ersten Nachricht des Moduls gilt ein leerer Stand als „keine Ausgänge“. */
    var loaded = false;
    /* Restzeit läuft im Browser weiter, damit die Anzeige nicht nur bei Nachrichten springt. */
    var receivedAt = Date.now();
    var ticker = null;

    var PHASE = {
        0: { label: 'Licht aus', cls: '' },
        1: { label: 'Timer läuft', cls: 'timer' },
        2: { label: 'Vorwarnung', cls: 'warning' },
        3: { label: 'Dauerlicht', cls: 'permanent' }
    };

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function request(action, value) {
        if (typeof window.requestAction !== 'function') {
            return Promise.reject(new Error('requestAction nicht verfügbar'));
        }
        try {
            return Promise.resolve(window.requestAction('Tile', JSON.stringify({ action: action, value: value })));
        } catch (e) {
            return Promise.reject(e);
        }
    }

    function setMsg(text) {
        var el = root.querySelector('.ths-msg');
        if (el) el.textContent = text || '';
    }

    function showError(e) {
        setMsg(String(e && e.message ? e.message : e));
    }

    function secondsLeftNow() {
        var left = Number(state.secondsLeft) || 0;
        if (state.permanent || left <= 0) return 0;
        var elapsed = Math.floor((Date.now() - receivedAt) / 1000);
        return Math.max(0, left - elapsed);
    }

    function clock(seconds) {
        var m = Math.floor(seconds / 60);
        var s = seconds % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    function phase() {
        if (state.permanent) return 3;
        return Number(state.phase) | 0;
    }

    function luxText() {
        if (!state.luxConfigured) return '';
        if (state.lux == null) return 'Helligkeit: kein Messwert';
        return 'Helligkeit ' + Math.round(Number(state.lux)) + ' lx (' + Math.round(Number(state.luxMin)) + '–' + Math.round(Number(state.luxMax)) + ' lx)';
    }

    function timeHtml() {
        var p = phase();
        if (p === 3) return '<div class="ths-time muted">Dauerlicht</div>';
        var left = secondsLeftNow();
        if (left <= 0) return '<div class="ths-time muted">–</div>';
        return '<div class="ths-time" data-time>' + clock(left) + '</div>';
    }

    function barFill() {
        var p = phase();
        if (p === 3) return 100;
        var duration = Number(state.durationSec) || 0;
        if (duration <= 0) return 0;
        return Math.max(0, Math.min(100, secondsLeftNow() / duration * 100));
    }

    function card() {
        var p = phase();
        var info = PHASE[p] || PHASE[0];
        var conditions = state.conditionsMet === true;
        var disabled = !state.hasOutputs;
        var html = '<div class="ths-card">';
        html += '<div class="ths-head">';
        html += '<div class="ths-bulb ' + info.cls + '">&#128161;</div>';
        html += '<div class="ths-phase" data-phase>' + esc(info.label) + '</div>';
        html += '<div class="ths-pill' + (conditions ? ' ok' : '') + '" data-conditions>' + (conditions ? 'Aktiv' : 'Inaktiv') + '</div>';
        html += '</div>';
        html += '<div data-timebox>' + timeHtml() + '</div>';
        html += '<div class="ths-bar"><div class="ths-bar-fill ' + info.cls + '" data-bar style="width:' + barFill().toFixed(1) + '%"></div></div>';
        html += '<div class="ths-lux" data-lux>' + esc(luxText()) + '</div>';
        html += '<div class="ths-row">';
        html += '<button type="button" class="ths-btn' + (p === 1 || p === 2 ? ' on' : '') + '" data-action="trigger"' + (disabled ? ' disabled' : '') + '>Licht ein</button>';
        html += '<button type="button" class="ths-btn" data-action="extend"' + (p === 1 || p === 2 ? '' : ' disabled') + '>+' + (Number(state.extendSec) || 0) + ' s</button>';
        html += '<button type="button" class="ths-btn off" data-action="off"' + (p === 0 ? ' disabled' : '') + '>Aus</button>';
        html += '</div>';
        html += '<div class="ths-row">';
        html += '<button type="button" class="ths-btn perm' + (state.permanent ? ' on' : '') + '" data-action="permanent" data-value="' + (state.permanent ? '0' : '1') + '" aria-pressed="' + (state.permanent ? 'true' : 'false') + '">Dauerlicht</button>';
        html += '<button type="button" class="ths-btn' + (state.automatic ? ' on' : '') + '" data-action="automatic" data-value="' + (state.automatic ? '0' : '1') + '" role="switch" aria-checked="' + (state.automatic ? 'true' : 'false') + '">';
        html += '<span class="ths-auto-a">A</span>' + (state.automatic ? 'On' : 'Off') + '</button>';
        html += '</div>';
        html += '<div class="ths-msg"></div>';
        html += '</div>';
        return html;
    }

    function render() {
        if (!loaded && !state.name) {
            root.innerHTML = '<div class="ths-empty">Lade …</div>';
            return;
        }
        if (!state.hasOutputs) {
            root.innerHTML = '<div class="ths-card"><div class="ths-empty">Noch kein Ausgang angelegt. In der Instanz unter Ausgänge eintragen.</div></div>';
            bind();
            return;
        }
        root.innerHTML = card();
        bind();
    }

    /* Nur Zeit und Balken werden jede Sekunde neu gezeichnet; Schaltflächen bleiben unberührt. */
    function tick() {
        var timeBox = root.querySelector('[data-timebox]');
        var bar = root.querySelector('[data-bar]');
        if (timeBox) timeBox.innerHTML = timeHtml();
        if (bar) bar.style.width = barFill().toFixed(1) + '%';
    }

    function startTicker() {
        if (ticker) return;
        ticker = setInterval(tick, 1000);
    }

    function bind() {
        root.querySelectorAll('[data-action]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                var action = btn.getAttribute('data-action');
                var value = btn.getAttribute('data-value');
                setMsg('');
                if (action === 'permanent' || action === 'automatic') {
                    var want = value === '1';
                    /* Sofort anzeigen; die Modul-Nachricht bestätigt den Zustand. */
                    state[action === 'permanent' ? 'permanent' : 'automatic'] = want;
                    render();
                    request(action, want).catch(function (e) { showError(e); refresh(); });
                    return;
                }
                request(action, null).catch(function (e) { showError(e); refresh(); });
            });
        });
    }

    /* Nur vollständige Stände übernehmen: eine fremde oder leere Nachricht darf die Kachel nicht leeren. */
    function apply(next, fromModule) {
        if (!next || typeof next !== 'object' || Array.isArray(next) || !('phase' in next)) return;
        state = next;
        receivedAt = Date.now();
        if (fromModule) loaded = true;
        render();
        startTicker();
    }

    function refresh() {
        request('refresh', null).catch(function () {});
    }

    function refreshUntilLoaded(attempt) {
        if (loaded) return;
        if (attempt > 10) {
            loaded = true;
            render();
            return;
        }
        if (typeof window.requestAction === 'function') refresh();
        setTimeout(function () { refreshUntilLoaded(attempt + 1); }, attempt === 0 ? 300 : 1500);
    }

    window.handleMessage = function (data) {
        if (typeof data === 'string') {
            try {
                data = JSON.parse(data);
            } catch (e) {
                return;
            }
        }
        apply(data, true);
    };

    apply(state, false);
    if (!('phase' in state)) render();
    startTicker();
    refreshUntilLoaded(0);
})();
