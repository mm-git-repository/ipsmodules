(function () {
    'use strict';

    var state = window.__RLS_INITIAL__ || {};
    var root = document.getElementById('rls-tile-root');
    if (!root) return;
    var STEPS = [100, 75, 50, 25, 0];
    /* Zeichenfläche 84 × 148: Rollladenkasten oben, darunter die Scheibe, kein Außenrahmen. */
    var GLASS_W = 84;
    var GLASS_TOP = 12;
    var GLASS_HEIGHT = 136;
    var VIEW_H = GLASS_TOP + GLASS_HEIGHT;
    /* Laufende Fahrten: Startzeit im Browser, damit das Bild zwischen den Meldungen weiterläuft. */
    var motionStart = {};
    var animating = false;
    /* Erst nach der ersten Nachricht des Moduls gilt eine leere Liste als „kein Rollladen angelegt“. */
    var loaded = false;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function request(ident, value) {
        if (typeof window.requestAction !== 'function') {
            return Promise.reject(new Error('requestAction nicht verfügbar'));
        }
        try {
            return Promise.resolve(window.requestAction(ident, value));
        } catch (e) {
            return Promise.reject(e);
        }
    }

    function setMsg(text) {
        var el = root.querySelector('.rls-msg');
        if (el) el.textContent = text || '';
    }

    function label(position) {
        if (position >= 100) return 'Offen';
        if (position <= 0) return 'Zu';
        return position + ' %';
    }

    function shownPosition(shutter) {
        var motion = shutter.motion | 0;
        var position = Number(shutter.position) || 0;
        var start = motionStart[shutter.index];
        if (!motion || !start) return position;
        var step = Math.max(200, Number(shutter.stepMs) || 2500);
        var delta = (Date.now() - start.at) / step * 25;
        var next = start.from + (motion === 1 ? delta : -delta);
        var target = shutter.target == null ? (motion === 1 ? 100 : 0) : Number(shutter.target);
        return motion === 1 ? Math.min(next, target, 100) : Math.max(next, target, 0);
    }

    function slats(cover) {
        var html = '';
        for (var y = GLASS_TOP + cover - 6; y > GLASS_TOP; y -= 6) {
            html += '<line x1="2" x2="' + (GLASS_W - 2) + '" y1="' + y.toFixed(1) + '" y2="' + y.toFixed(1) +
                '" stroke="#2b3a4e" stroke-width="1" vector-effect="non-scaling-stroke"/>';
        }
        return html;
    }

    function windowSvg(shutter) {
        var position = Math.max(0, Math.min(100, shownPosition(shutter)));
        var cover = GLASS_HEIGHT * (100 - position) / 100;
        var zones = '';
        STEPS.forEach(function (step, i) {
            var h = GLASS_HEIGHT / STEPS.length;
            zones += '<rect class="rls-zone" data-move="' + step + '" data-shutter="' + shutter.index + '" x="0" y="' +
                (GLASS_TOP + i * h).toFixed(1) + '" width="' + GLASS_W + '" height="' + h.toFixed(1) + '"><title>' + label(step) + '</title></rect>';
        });
        var line = ' stroke="#e7eef7" stroke-width="3" vector-effect="non-scaling-stroke"/>';
        /* preserveAspectRatio="none": die Scheibe füllt die Höhe der Buttons, die Linien behalten ihre Stärke. */
        return '<svg viewBox="0 0 ' + GLASS_W + ' ' + VIEW_H + '" preserveAspectRatio="none" role="img" aria-label="' +
            esc(shutter.name + ' ' + label(Math.round(position))) + '">' +
            '<defs><linearGradient id="rls-sky-' + shutter.index + '" x1="0" y1="0" x2="0" y2="1">' +
            '<stop offset="0" stop-color="#6fb3ff"/><stop offset="1" stop-color="#cfe8ff"/></linearGradient></defs>' +
            '<rect x="0" y="' + GLASS_TOP + '" width="' + GLASS_W + '" height="' + GLASS_HEIGHT + '" fill="url(#rls-sky-' + shutter.index + ')"/>' +
            '<line x1="' + GLASS_W / 2 + '" x2="' + GLASS_W / 2 + '" y1="' + GLASS_TOP + '" y2="' + VIEW_H + '"' + line +
            '<line x1="0" x2="' + GLASS_W + '" y1="' + (GLASS_TOP + GLASS_HEIGHT / 2) + '" y2="' + (GLASS_TOP + GLASS_HEIGHT / 2) + '"' + line +
            '<rect x="0" y="' + GLASS_TOP + '" width="' + GLASS_W + '" height="' + cover.toFixed(1) + '" fill="#8796a8"/>' +
            slats(cover) +
            '<rect x="0" y="' + (GLASS_TOP + cover - 4).toFixed(1) + '" width="' + GLASS_W + '" height="4" fill="#5d6b7d"/>' +
            '<rect x="0" y="0" width="' + GLASS_W + '" height="' + GLASS_TOP + '" fill="#26374d"/>' +
            zones +
            '</svg>';
    }

    function card(shutter) {
        var motion = shutter.motion | 0;
        var position = Math.round(Number(shutter.position) || 0);
        var moving = motion !== 0;
        var html = '<div class="rls-card" data-card="' + shutter.index + '">';
        html += '<div class="rls-body"><div class="rls-window" data-window="' + shutter.index + '">' + windowSvg(shutter) + '</div>';
        html += '<div class="rls-steps">';
        STEPS.forEach(function (step) {
            var cls = 'rls-step';
            if (!moving && Math.abs(position - step) < 13) cls += ' current';
            if (moving && shutter.target === step) cls += ' target';
            html += '<button type="button" class="' + cls + '" data-move="' + step + '" data-shutter="' + shutter.index + '">' + label(step) + '</button>';
        });
        html += '<button type="button" class="rls-step stop" data-stop="' + shutter.index + '"' + (moving ? '' : ' disabled') + '>Stopp</button>';
        var autoReady = (state.autoMode | 0) !== 0;
        var autoOn = autoReady && shutter.automatic === true;
        html += '<button type="button" class="rls-auto' + (autoOn ? ' on' : '') + '" data-auto="' + shutter.index + '" role="switch" aria-checked="' +
            (autoOn ? 'true' : 'false') + '" title="Automatik"' + (autoReady ? '' : ' disabled') + '>' +
            '<span class="rls-auto-a">A</span><span class="rls-auto-state">' + (autoOn ? 'On' : 'Off') + '</span></button>';
        html += '</div></div></div>';
        return html;
    }

    function render() {
        var list = Array.isArray(state.shutters) ? state.shutters : [];
        var html = '';
        if (!loaded && !list.length) {
            root.innerHTML = '<div class="rls-empty">Lade …</div><div class="rls-msg"></div>';
            bind();
            return;
        }
        if (!list.length) {
            html += '<div class="rls-empty">Noch kein Rollladen angelegt. In der Instanz unter Rollläden eintragen.</div>';
        } else {
            html += '<div class="rls-list">' + list.map(card).join('') + '</div>';
        }
        html += '<div class="rls-msg"></div>';
        root.innerHTML = html;
        bind();
    }

    function paintWindows() {
        var list = Array.isArray(state.shutters) ? state.shutters : [];
        var busy = false;
        list.forEach(function (shutter) {
            if (!(shutter.motion | 0)) return;
            busy = true;
            var box = root.querySelector('[data-window="' + shutter.index + '"]');
            if (box) box.innerHTML = windowSvg(shutter);
        });
        bindZones();
        if (busy) {
            window.requestAnimationFrame(function () { setTimeout(paintWindows, 120); });
        } else {
            animating = false;
        }
    }

    function startAnimation() {
        if (animating) return;
        animating = true;
        paintWindows();
    }

    function showError(e) {
        setMsg(String(e && e.message ? e.message : e));
    }

    function move(shutter, position) {
        setMsg('');
        request('Move', JSON.stringify({ shutter: shutter, position: position })).catch(showError);
    }

    function stop(shutter) {
        setMsg('');
        request('Stop', JSON.stringify({ shutter: shutter })).catch(showError);
    }

    function bindZones() {
        root.querySelectorAll('.rls-zone[data-move]').forEach(function (zone) {
            zone.onclick = function () {
                var index = parseInt(zone.getAttribute('data-shutter'), 10);
                var shutter = (state.shutters || []).filter(function (s) { return s.index === index; })[0];
                if (shutter && (shutter.motion | 0)) {
                    stop(index);
                    return;
                }
                move(index, parseInt(zone.getAttribute('data-move'), 10));
            };
        });
    }

    function bind() {
        root.querySelectorAll('.rls-step[data-move]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                move(parseInt(btn.getAttribute('data-shutter'), 10), parseInt(btn.getAttribute('data-move'), 10));
            });
        });
        root.querySelectorAll('[data-stop]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                stop(parseInt(btn.getAttribute('data-stop'), 10));
            });
        });
        root.querySelectorAll('[data-auto]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) return;
                var index = parseInt(btn.getAttribute('data-auto'), 10);
                var shutter = (state.shutters || []).filter(function (s) { return s.index === index; })[0];
                if (!shutter) return;
                var want = shutter.automatic !== true;
                shutter.automatic = want;
                render();
                request('Auto' + index, want).catch(function (e) {
                    showError(e);
                    refresh();
                });
            });
        });
        bindZones();
    }

    /* Nur vollständige Stände übernehmen: eine fremde oder leere Nachricht darf die Liste nicht löschen. */
    function apply(next, fromModule) {
        if (!next || typeof next !== 'object' || Array.isArray(next) || !Array.isArray(next.shutters)) return;
        next.shutters.forEach(function (shutter) {
            var motion = shutter.motion | 0;
            if (motion) {
                motionStart[shutter.index] = { at: Date.now(), from: Number(shutter.position) || 0 };
            } else {
                delete motionStart[shutter.index];
            }
        });
        state = next;
        if (fromModule) loaded = true;
        render();
        if (next.shutters.some(function (s) { return (s.motion | 0) !== 0; })) startAnimation();
    }

    /* Das HTML der Kachel kann älter sein als der Stand im Modul; daher nach dem Laden frisch abfragen. */
    function refresh() {
        request('Refresh', '').catch(function () {});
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
    if (!Array.isArray(state.shutters)) render();
    refreshUntilLoaded(0);
})();
