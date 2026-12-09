/**
 * assets/mascota/escenas.js
 * Lo que la mascota hace en el propio escritorio, fuera de su ventana:
 *
 *  - Tenis: te lanza pelotas por la pantalla; haz clic en cada una.
 *    Un aro se cierra sobre la pelota: si aciertas justo cuando se
 *    cierra, «¡Perfecto!» (+2). 3 vidas; cada golpe va más rápido.
 *  - Escondite: se apaga la luz (pantalla negra y ruido de
 *    interruptor) y, al volver, se ha escondido detrás de una ventana,
 *    en un borde o bajo la barra de tareas. Pistas de frío/caliente;
 *    3 rondas de 10 s; fallar cuesta 2 s.
 *  - Pregunta: de vez en cuando se apaga la luz, se enciende un foco,
 *    la «cámara» se acerca y te pregunta algo en voz baja.
 *  - Ventanas de fin de partida, subida de nivel y racha de 7 días.
 *
 * Lo carga desktop-base.php tras engine.js; usa MascotaEngine._int
 * para mover y animar a la mascota (state.escena la quita del paseo).
 */
(function (global) {
    'use strict';

    var FUENTE = "'Pixelated MS Sans Serif','ms_sans_serif',Tahoma,sans-serif";
    var Z_CAPA = 99990;          /* encima de ventanas (600+) y taskbar (1000) */
    var activa = null;           /* escena en curso: 'tenis' | 'escondite' | 'pregunta' */
    var colaEventos = [];        /* subidas de nivel y rachas a enseñar al acabar */
    var ventanaAbierta = false;

    function ME() { return global.MascotaEngine; }
    function I()  { return global.MascotaEngine && global.MascotaEngine._int; }
    function raiz() { return document.getElementById('mascota-root'); }
    function rand(a, b) { return a + Math.random() * (b - a); }
    function clamp(v, a, b) { return Math.max(a, Math.min(b, v)); }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function nombre() { var st = I() && I().state; return (st && st.mascota && st.mascota.nombre) || 'Tu mascota'; }
    function seg(ms) { return (ms / 1000).toFixed(1).replace('.', ','); }

    /* ═══════════════════════════════════════════════════════════
       ESTILOS (una vez). Todo con los tokens del tema.
    ═══════════════════════════════════════════════════════════ */
    function css() {
        if (document.getElementById('mascota-escenas-css')) return;
        var bisel = 'inset -1px -1px var(--bezel-dark-1,#0a0a0a),inset 1px 1px var(--bezel-light-1,#fff),' +
                    'inset -2px -2px var(--bezel-dark-2,grey),inset 2px 2px var(--bezel-light-2,#dfdfdf)';
        var hundido = 'inset 1px 1px var(--bezel-dark-2,grey),inset -1px -1px var(--bezel-light-1,#fff),' +
                      'inset 2px 2px var(--bezel-dark-1,#0a0a0a),inset -2px -2px var(--bezel-light-2,#dfdfdf)';
        var st = document.createElement('style');
        st.id = 'mascota-escenas-css';
        st.textContent = [
            '.mesc-capa{position:fixed;inset:0;z-index:' + Z_CAPA + ';user-select:none;-webkit-user-select:none;}',
            '.mesc-panel{position:fixed;z-index:' + (Z_CAPA + 2) + ';padding:6px 8px;font:11px ' + FUENTE + ';line-height:1.35;' +
                'background:var(--btn-bg,silver);color:var(--text,#000);box-shadow:' + bisel + ';}',
            '.mesc-panel .mut,.mesc-win .mut{color:var(--text-muted,#555);}',
            '.mesc-hundido{background:var(--input-bg,#fff);color:var(--text,#000);box-shadow:' + hundido + ';}',
            '.mesc-win{position:fixed;z-index:' + (Z_CAPA + 6) + ';display:flex;flex-direction:column;font:11px ' + FUENTE + ';' +
                'background:var(--win-bg,silver);color:var(--text,#000);}',
            '.mesc-win .window-body{margin:8px;color:var(--text,#000);}',
            '.mesc-win .mesc-botones{display:flex;justify-content:center;gap:6px;margin-top:10px;}',
            '.mesc-win .mesc-botones button.prim,.mesc-panel button.prim{background:var(--accent,#000080);' +
                'color:transparent;text-shadow:0 0 var(--accent-text,#fff);outline:1px solid var(--bezel-dark-1,#0a0a0a);}',
            '.mesc-tabla{padding:4px 6px;}',
            '.mesc-tabla div{display:flex;justify-content:space-between;padding:1px 0;}',
            '.mesc-tabla b{min-width:60px;text-align:right;}',
            '.mesc-barra{height:12px;padding:2px;margin-top:3px;}',
            '.mesc-barra>div{height:100%;background:#2e7d32;}',
            '.mesc-dato{position:fixed;z-index:' + (Z_CAPA + 3) + ';pointer-events:none;font:bold 13px ' + FUENTE + ';white-space:nowrap;' +
                'color:#ffe14d;text-shadow:1px 1px 0 #000,-1px -1px 0 #000,1px -1px 0 #000,-1px 1px 0 #000;animation:mesc-sube 1.1s ease-out forwards;}',
            '@keyframes mesc-sube{0%{opacity:0;transform:translateY(4px)}15%{opacity:1}100%{opacity:0;transform:translateY(-30px)}}',
            '.mesc-pelota{position:fixed;z-index:' + (Z_CAPA + 1) + ';width:34px;height:34px;margin:-17px 0 0 -17px;border-radius:50%;pointer-events:none;' +
                'background:radial-gradient(circle at 35% 30%,#f4ff9a 0,#d7f04a 45%,#a8c61f 100%);border:2px solid #0a0a0a;}',
            '.mesc-pelota::after{content:"";position:absolute;inset:3px 9px;border:2px solid rgba(255,255,255,.85);border-top:0;border-bottom:0;border-radius:50%;}',
            '.mesc-aro{position:fixed;z-index:' + (Z_CAPA + 1) + ';border-radius:50%;border:2px dashed #fff;pointer-events:none;' +
                'box-shadow:0 0 0 1px rgba(0,0,0,.35);}',
            '.mesc-vida{display:inline-block;width:9px;height:9px;border-radius:50%;margin-left:3px;background:#d01b1b;border:1px solid #0a0a0a;}',
            '.mesc-vida.off{background:var(--bezel-dark-2,grey);}',
            '.mesc-negro{position:fixed;inset:0;z-index:' + (Z_CAPA + 8) + ';background:#000;opacity:0;pointer-events:none;transition:opacity .12s;}',
            '.mesc-pista{position:fixed;z-index:' + (Z_CAPA + 3) + ';pointer-events:none;padding:2px 6px;font:bold 11px ' + FUENTE + ';color:#fff;' +
                'border:1px solid #0a0a0a;box-shadow:1px 1px 0 #0a0a0a;}',
            '.mesc-foco{position:fixed;inset:0;z-index:' + Z_CAPA + ';background:rgba(0,0,0,0);transition:background .6s;pointer-events:all;}',
            '.mesc-haz{position:absolute;top:0;pointer-events:none;opacity:0;transition:opacity .25s;' +
                'background:linear-gradient(rgba(255,246,205,.42),rgba(255,246,205,.14));}',
            '.mesc-suelo{position:absolute;pointer-events:none;opacity:0;transition:opacity .25s;border-radius:50%;' +
                'background:radial-gradient(ellipse at center,rgba(255,246,205,.5) 0,rgba(255,246,205,0) 70%);}',
            '.mesc-susurro{max-width:300px;}',
            '.mesc-susurro .txt{font-size:13px;font-style:italic;margin:3px 0 8px;}',
            '.mesc-susurro .ops{display:flex;flex-wrap:wrap;gap:4px;}',
            '.mesc-susurro button{min-width:0;padding:0 8px;}',
            '.mesc-racha{display:flex;gap:4px;justify-content:center;margin:4px 0 8px;}',
            '.mesc-racha span{width:24px;height:24px;display:flex;align-items:center;justify-content:center;font-weight:bold;' +
                'background:var(--accent,#000080);color:var(--accent-text,#fff);box-shadow:' + bisel + ';}',
        ].join('\n');
        document.head.appendChild(st);
    }

    /* ═══════════════════════════════════════════════════════════
       SONIDOS (WebAudio, sin ficheros)
    ═══════════════════════════════════════════════════════════ */
    var actx = null;
    function audio() {
        try {
            actx = actx || new (global.AudioContext || global.webkitAudioContext)();
            if (actx.state === 'suspended') actx.resume();
        } catch (_) { actx = null; }
        return actx;
    }
    function ruido(c, t, dur, freq, q, vol, tipo) {
        var n = Math.floor(c.sampleRate * dur), buf = c.createBuffer(1, n, c.sampleRate), d = buf.getChannelData(0);
        for (var i = 0; i < n; i++) d[i] = (Math.random() * 2 - 1) * (1 - i / n);
        var src = c.createBufferSource(); src.buffer = buf;
        var f = c.createBiquadFilter(); f.type = tipo || 'bandpass'; f.frequency.value = freq; f.Q.value = q || 1;
        var g = c.createGain(); g.gain.value = vol;
        src.connect(f); f.connect(g); g.connect(c.destination);
        src.start(t);
    }
    function tono(c, t, dur, f0, f1, vol, forma) {
        var o = c.createOscillator(), g = c.createGain();
        o.type = forma || 'sine';
        o.frequency.setValueAtTime(f0, t);
        o.frequency.exponentialRampToValueAtTime(Math.max(20, f1), t + dur);
        g.gain.setValueAtTime(vol, t);
        g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
        o.connect(g); g.connect(c.destination);
        o.start(t); o.stop(t + dur + 0.02);
    }
    function sonido(tipo) {
        var c = audio();
        if (!c) return;
        var t = c.currentTime + 0.01;
        switch (tipo) {
            case 'apagar':     /* clic del interruptor y el «zumbido» que se corta */
                ruido(c, t, 0.03, 1900, 2, 0.9);
                tono(c, t + 0.01, 0.35, 120, 45, 0.35);
                tono(c, t, 0.22, 100, 100, 0.05, 'sawtooth');
                break;
            case 'encender':   /* clic y el parpadeo del fluorescente */
                ruido(c, t, 0.03, 2300, 2, 0.9);
                tono(c, t + 0.04, 0.12, 100, 100, 0.06, 'square');
                tono(c, t + 0.2, 0.18, 100, 100, 0.05, 'square');
                break;
            case 'foco':       /* golpe seco del foco de escenario */
                ruido(c, t, 0.12, 380, 0.7, 1.2, 'lowpass');
                tono(c, t, 0.45, 75, 40, 0.5);
                break;
            case 'psst':
                ruido(c, t, 0.35, 4200, 0.8, 0.35, 'highpass');
                break;
            case 'golpe':
                ruido(c, t, 0.05, 1200, 1, 0.8);
                tono(c, t, 0.09, 620, 300, 0.25, 'triangle');
                break;
            case 'perfecto':
                tono(c, t, 0.12, 880, 880, 0.18, 'square');
                tono(c, t + 0.1, 0.18, 1320, 1320, 0.18, 'square');
                break;
            case 'fallo':
                tono(c, t, 0.3, 220, 90, 0.25, 'triangle');
                break;
            case 'ventana':    /* «pop» al abrirse una ventana */
                tono(c, t, 0.06, 520, 760, 0.08, 'square');
                break;
            case 'premio':
                tono(c, t, 0.1, 660, 660, 0.15, 'square');
                tono(c, t + 0.1, 0.1, 880, 880, 0.15, 'square');
                tono(c, t + 0.2, 0.22, 1175, 1175, 0.15, 'square');
                break;
        }
    }

    /* ═══════════════════════════════════════════════════════════
       ENTRAR / SALIR DE UNA ESCENA
    ═══════════════════════════════════════════════════════════ */
    function entrar(nombreEscena) {
        css();
        activa = nombreEscena;
        var i = I(), st = i.state;
        st.escena = true;
        st.moving = false; st.falling = false; st.climbing = false; st.climbingWindow = null; st.climbingEl = null;
        st.vx = 0; st.vy = 0;
        if (ME().hideBubble) ME().hideBubble();
        if (st.hudEl) st.hudEl.style.opacity = '0';
        i.setAnim('idle');
        var r = raiz();
        if (r && r.dataset.zEscena === undefined) r.dataset.zEscena = r.style.zIndex || '8000';
        var menu = document.getElementById('mascota-ctx-inline');
        if (menu) menu.remove();
    }
    function salir() {
        var i = I(), st = i.state;
        var r = raiz();
        if (r) { r.style.zIndex = r.dataset.zEscena || '8000'; delete r.dataset.zEscena; }
        if (st.el) { st.el.style.transition = ''; st.el.style.transform = ''; st.el.style.opacity = ''; }
        st.x = clamp(st.x, 0, global.innerWidth - i.SIZE_W);
        st.y = i.groundY();
        i.applyPosition();
        i.setAnim('idle');
        st.escena = false;
        st.onEscenaClick = null;
        activa = null;
        setTimeout(siguienteEvento, 300);
    }
    function zMascota(z) { var r = raiz(); if (r) r.style.zIndex = String(z); }
    function ponerMascota(x, y) { var i = I(); i.state.x = x; i.state.y = y; i.applyPosition(); }
    /* El rectángulo del cuerpo (el PNG tiene aire transparente). */
    function rectMascota() {
        var i = I(), st = i.state;
        return { left: st.x + i.SIZE_W * 0.22, right: st.x + i.SIZE_W * 0.9, top: st.y + i.SIZE_H * 0.08, bottom: st.y + i.SIZE_H };
    }
    function dentro(r, x, y) { return x >= r.left && x <= r.right && y >= r.top && y <= r.bottom; }
    function centroMascota() { var r = rectMascota(); return { x: (r.left + r.right) / 2, y: (r.top + r.bottom) / 2 }; }

    /* Al empezar un juego se minimiza la ventana Mascota para dejar el
       escritorio libre. */
    function apartarVentana() {
        try {
            var tm = global.taskbarManager;
            var w = document.getElementById('mascota-window');
            if (tm && tm.isRegistered('mascota-window') && w && w.style.display !== 'none') tm.minimize('mascota-window');
        } catch (_) {}
    }

    function dato(texto, x, y, color) {
        var d = document.createElement('div');
        d.className = 'mesc-dato';
        d.textContent = texto;
        d.style.left = x + 'px'; d.style.top = y + 'px';
        if (color) d.style.color = color;
        document.body.appendChild(d);
        setTimeout(function () { d.remove(); }, 1150);
    }
    function panel(html, estilo) {
        var p = document.createElement('div');
        p.className = 'mesc-panel';
        p.style.cssText = estilo || '';
        p.innerHTML = html;
        document.body.appendChild(p);
        return p;
    }

    /* ═══════════════════════════════════════════════════════════
       VENTANAS (premios, nivel, racha)
    ═══════════════════════════════════════════════════════════ */
    function ventana(titulo, html, ancho, botones, alCerrar) {
        css();
        ventanaAbierta = true;
        var w = document.createElement('div');
        w.className = 'window mesc-win';
        w.setAttribute('data-no-auto-z', '');
        w.style.width = ancho + 'px';
        w.innerHTML = '<div class="title-bar"><div class="title-bar-text">' + esc(titulo) + '</div>' +
            '<div class="title-bar-controls"><button aria-label="Close"></button></div></div>' +
            '<div class="window-body">' + html + '<div class="mesc-botones"></div></div>';
        document.body.appendChild(w);
        w.style.left = Math.round((global.innerWidth - w.offsetWidth) / 2) + 'px';
        w.style.top  = Math.round(Math.max(20, (global.innerHeight - 30 - w.offsetHeight) / 2 - 30)) + 'px';
        var hecho = false;
        function cerrar(valor) {
            if (hecho) return;
            hecho = true;
            w.remove();
            document.removeEventListener('keydown', tecla, true);
            ventanaAbierta = false;
            if (alCerrar) alCerrar(valor);
            setTimeout(siguienteEvento, 200);
        }
        function tecla(e) { if (e.key === 'Escape' || e.key === 'Enter') { e.preventDefault(); cerrar(e.key === 'Enter' ? botones[0].valor : null); } }
        var fila = w.querySelector('.mesc-botones');
        botones.forEach(function (b, n) {
            var el = document.createElement('button');
            el.textContent = b.texto;
            if (n === 0) el.className = 'prim';
            el.addEventListener('click', function () { cerrar(b.valor); });
            fila.appendChild(el);
        });
        w.querySelector('.title-bar-controls button').addEventListener('click', function () { cerrar(null); });
        document.addEventListener('keydown', tecla, true);
        var p = fila.querySelector('button');
        if (p) p.focus();
        return w;
    }

    /* Subidas de nivel y rachas: en cola, de una en una y nunca en
       mitad de una escena. Los retos completados salen como «+N». */
    function eventos(lista) {
        (lista || []).forEach(function (ev) {
            if (ev.tipo === 'reto') {
                if (ME() && ME().floatText) ME().floatText('¡Reto! +' + ev.pts + ' pts', '#9be7ff');
            } else {
                colaEventos.push(ev);
            }
        });
        siguienteEvento();
    }
    function siguienteEvento() {
        if (activa || ventanaAbierta || !colaEventos.length) return;
        var ev = colaEventos.shift();
        if (ev.tipo === 'nivel') ventanaNivel(ev);
        else if (ev.tipo === 'racha') ventanaRacha(ev);
        else siguienteEvento();
    }
    function ventanaNivel(ev) {
        sonido('premio');
        if (ME().floatText) ME().floatText('¡Nivel ' + ev.nivel + '!');
        var html = '<div style="text-align:center;font-weight:bold;font-size:14px;margin:2px 0 8px">Nivel ' + ev.nivel + '</div>';
        if (ev.desbloqueo) {
            html += '<b>Desbloqueado</b><div class="mesc-hundido mesc-tabla" style="margin-top:3px">' + esc(ev.desbloqueo) + '</div>';
        } else {
            html += '<div class="mut">Sigue cuidándolo: los próximos niveles traen cosas nuevas.</div>';
        }
        if (ev.siguiente) {
            html += '<div class="mut" style="margin-top:6px">Siguiente: nivel ' + (ev.nivel + 1) + ' a ' + ev.siguiente + ' XP' +
                    (ev.siguiente_desbloqueo ? ' (' + esc(ev.siguiente_desbloqueo) + ')' : '') + '</div>';
        }
        ventana('¡' + nombre() + ' sube de nivel!', html, 300, [{ texto: '¡Genial!', valor: 1 }]);
    }
    function ventanaRacha(ev) {
        sonido('premio');
        var html = '<div class="mesc-racha">' + [1, 2, 3, 4, 5, 6, 7].map(function (n) { return '<span>' + n + '</span>'; }).join('') + '</div>' +
            '<div><b>¡' + ev.dias + ' días seguidos!</b> Regalo sorpresa: ' + esc(ev.regalo) + '.</div>';
        ventana('Racha de cuidados', html, 300, [{ texto: '¡Genial!', valor: 1 }]);
    }

    function ventanaPremios(juego, d, extra) {
        sonido('premio');
        var p = d.premios || {};
        var cab, sub;
        if (juego === 'tenis') {
            cab = d.golpes === 1 ? '¡1 golpe!' : '¡' + d.golpes + ' golpes!';
            sub = extra.perfectos + (extra.perfectos === 1 ? ' perfecto' : ' perfectos') + ' · ' +
                  (d.record ? '¡nuevo récord!' : 'récord: ' + d.record_antes);
        } else {
            cab = d.encontrados ? '¡Lo encontraste ' + d.encontrados + ' de 3 veces!' : 'No lo encontraste…';
            sub = (d.mejor_ms ? 'mejor tiempo ' + seg(d.mejor_ms) + ' s · ' : '') +
                  (d.record ? '¡nuevo récord!' : d.record_antes ? 'récord: ' + seg(d.record_antes) + ' s' : 'sin récord todavía');
        }
        var html = '<div style="text-align:center;font-weight:bold;font-size:14px">' + cab + '</div>' +
            '<div class="mut" style="text-align:center;margin-bottom:8px">' + sub + '</div>' +
            '<div class="mesc-hundido mesc-tabla">' +
                '<div><span>Ánimo</span><b>+' + (p.animo || 0) + '</b></div>' +
                '<div><span>Puntos de la tienda</span><b>+' + (p.pts || 0) + '</b></div>' +
                '<div><span>Experiencia</span><b>+' + (p.xp || 0) + ' XP</b></div>' +
                '<div><span>Energía</span><b>' + String(p.energia || 0).replace('-', '−') + '</b></div>' +
            '</div>';
        if (!p.pts && (d.golpes || d.encontrados)) html += '<div class="mut" style="margin-top:4px">Hoy ya has sacado el máximo de puntos jugando.</div>';
        /* Los retos que se completaron con esta partida. */
        var resto = [];
        (d.eventos || []).forEach(function (ev) {
            if (ev.tipo === 'reto') {
                html += '<div style="margin-top:8px" class="mut">Reto: ' + esc(ev.texto) + '</div>' +
                        '<div class="mesc-hundido mesc-barra"><div style="width:100%"></div></div>' +
                        '<div style="color:#1d7b1d;font-weight:bold;margin-top:2px">¡Completado! +' + ev.pts + ' pts</div>';
            } else resto.push(ev);
        });
        ventana((juego === 'tenis' ? 'Tenis' : 'Escondite') + ' — fin de la partida', html, 280,
            [{ texto: 'Otra vez', valor: 'otra' }, { texto: 'Cerrar', valor: null }],
            function (v) {
                resto.forEach(function (ev) { colaEventos.push(ev); });
                if (v === 'otra') {
                    jugar(juego, function (err) { if (err && ME().showBubble) ME().showBubble(err, 3000); });
                }
            });
    }

    /* Tras la partida: datos de la mascota, ventana Mascota y premios. */
    function acabarPartida(juego, cuerpo, extra) {
        I().apiFetch('juego-fin', cuerpo, function (err, d) {
            if (err || !d || !d.ok) {
                if (ME().showBubble) ME().showBubble((d && d.error) || 'No se pudo guardar la partida.', 3000);
                return;
            }
            var st = I().state;
            if (d.m && st.mascota) Object.keys(d.m).forEach(function (k) { st.mascota[k] = d.m[k]; });
            I().updateHUD();
            if (ME().refrescarVentana) ME().refrescarVentana();
            ventanaPremios(juego, d, extra || {});
        });
    }

    /* ═══════════════════════════════════════════════════════════
       JUGAR
    ═══════════════════════════════════════════════════════════ */
    function jugar(juego, cb) {
        var i = I();
        if (activa || ventanaAbierta) { if (cb) cb('Ya hay algo en marcha.'); return; }
        if (!i || !i.state.spawned || !i.state.mascota || !i.state.mascota.eclosionado) { if (cb) cb('Saca a tu mascota al escritorio para jugar.'); return; }
        if (!i.state.mascota.viva) { if (cb) cb('No puede jugar…'); return; }
        audio();      /* el AudioContext tiene que nacer de un clic */
        activa = 'cargando';
        i.apiFetch('juego-inicio', { juego: juego }, function (err, d) {
            activa = null;
            if (err || !d || !d.ok) {
                var m = (d && d.error) || 'No se pudo empezar.';
                if (ME().showBubble) ME().showBubble(m, 3000);
                if (cb) cb(m);
                return;
            }
            if (cb) cb(null);
            if (d.m && i.state.mascota) Object.keys(d.m).forEach(function (k) { i.state.mascota[k] = d.m[k]; });
            i.updateHUD();
            apartarVentana();
            if (juego === 'tenis') tenis(d); else escondite(d);
        });
    }

    /* ─────────────────────────── TENIS ─────────────────────────── */
    function tenis(ini) {
        entrar('tenis');
        var i = I(), st = i.state;
        var nivel = ini.nivel || 1;
        var golpes = 0, perfectos = 0, vidas = 3, fin = false;
        var vel = nivel >= 5 ? 1.4 : 1;       /* nivel 5: rápido desde el principio */
        var pelota = null;

        /* La mascota abajo a la izquierda, mirando hacia el centro. */
        ponerMascota(clamp(global.innerWidth * 0.08, 10, 200), i.groundY());
        st.facingRight = true;
        zMascota(Z_CAPA - 1);

        var capa = document.createElement('div');
        capa.className = 'mesc-capa';
        capa.style.cursor = 'crosshair';
        document.body.appendChild(capa);

        var hud = panel('', 'left:16px;top:16px;width:220px;');
        function pintarHud() {
            var v = '';
            for (var n = 0; n < 3; n++) v += '<span class="mesc-vida' + (n < vidas ? '' : ' off') + '"></span>';
            hud.innerHTML = '<div style="display:flex;justify-content:space-between"><b>Tenis</b><b>Golpes: ' + golpes + '</b></div>' +
                '<div style="display:flex;justify-content:space-between"><span>Vidas</span><span>' + v + '</span></div>' +
                '<div class="mut">Velocidad ×' + vel.toFixed(1).replace('.', ',') + ' · récord ' + (ini.record || 0) + '</div>' +
                '<div class="mut">Esc para terminar</div>';
        }
        pintarHud();
        var ayuda = panel('<b>Cómo se juega</b><br>La pelota crece al acercarse. Haz clic cuando el aro blanco se cierre ' +
            'sobre ella: en el momento justo es «¡Perfecto!» (+2). Si se te pasa, pierdes una vida. Con 3 fallos se acaba.',
            'right:24px;bottom:60px;width:230px;');
        var ayudaT = setTimeout(function () { ayuda.remove(); }, 9000);

        function lanzar() {
            if (fin) return;
            i.setAnim('play');
            i.waitAnimDone(function () { if (activa === 'tenis') i.setAnim('idle'); });
            var W = global.innerWidth, H = global.innerHeight - 30;
            var sx = st.x + i.SIZE_W * 0.7, sy = st.y + i.SIZE_H * 0.35;
            var tx = rand(W * 0.3, W * 0.88), ty = rand(H * 0.12, H * 0.7);
            if (tx < 280 && ty < 140) ty += 160;      /* lejos del marcador */
            var dur = 2300 / vel;
            /* Nivel 3: algunas pelotas con efecto (curva). */
            var curva = nivel >= 3 && Math.random() < 0.5 ? (Math.random() < 0.5 ? -1 : 1) * rand(90, 200) : 0;
            var b = document.createElement('div'); b.className = 'mesc-pelota';
            var a = document.createElement('div'); a.className = 'mesc-aro'; a.style.display = 'none';
            document.body.appendChild(b); document.body.appendChild(a);
            var t0 = performance.now(), GRACIA = 260;
            pelota = { b: b, a: a, x: sx, y: sy, s: 0.35, p: 0, vivo: true };
            function paso(now) {
                if (!pelota || pelota.b !== b || !pelota.vivo) return;
                var p = Math.min(1, (now - t0) / dur);
                var x = sx + (tx - sx) * p + curva * Math.sin(Math.PI * p);
                var y = sy + (ty - sy) * p - 110 * Math.sin(Math.PI * p);
                var s = 0.35 + 0.65 * p;
                pelota.x = x; pelota.y = y; pelota.s = s; pelota.p = p;
                b.style.left = x + 'px'; b.style.top = y + 'px';
                b.style.transform = 'scale(' + s + ')';
                if (p > 0.45) {
                    var aro = 34 * (1 + 2.2 * (1 - p) / 0.55);
                    a.style.display = '';
                    a.style.width = a.style.height = aro + 'px';
                    a.style.left = (x - aro / 2) + 'px'; a.style.top = (y - aro / 2) + 'px';
                }
                if (now - t0 >= dur + GRACIA) { fallo(); return; }
                requestAnimationFrame(paso);
            }
            requestAnimationFrame(paso);
        }
        function quitarPelota() {
            if (!pelota) return;
            var p = pelota; pelota = null; p.vivo = false;
            p.a.remove();
            return p;
        }
        function fallo() {
            var p = quitarPelota();
            if (!p) return;
            /* Se te pasa: sigue creciendo y desaparece. */
            p.b.style.transition = 'transform .3s, opacity .3s';
            p.b.style.transform = 'scale(1.8)'; p.b.style.opacity = '0';
            setTimeout(function () { p.b.remove(); }, 320);
            sonido('fallo');
            vidas--;
            pintarHud();
            if (ME().showBubble) ME().showBubble(vidas ? '¡Uy!' : '¡Se acabó!', 1200);
            if (vidas <= 0) terminar(); else setTimeout(lanzar, 900);
        }
        function golpe(perfecto) {
            var p = quitarPelota();
            if (!p) return;
            var n = perfecto ? 2 : 1;
            golpes += n;
            if (perfecto) perfectos++;
            sonido(perfecto ? 'perfecto' : 'golpe');
            dato(perfecto ? '¡Perfecto! +2' : '¡Bien! +1', p.x + 26, p.y - 30);
            if (ayuda.parentNode) { clearTimeout(ayudaT); ayuda.remove(); }
            /* Vuelve hacia la mascota. */
            p.b.style.transition = 'left .35s ease-in, top .35s ease-in, transform .35s';
            p.b.style.left = (st.x + i.SIZE_W * 0.7) + 'px';
            p.b.style.top = (st.y + i.SIZE_H * 0.35) + 'px';
            p.b.style.transform = 'scale(.35)';
            setTimeout(function () { p.b.remove(); }, 380);
            vel = Math.min(3.2, vel * 1.07);
            pintarHud();
            setTimeout(lanzar, 450);
        }
        function clic(e) {
            if (!pelota || fin) return;
            var x = e.clientX, y = e.clientY;
            var radio = 17 * pelota.s + 12;           /* algo de margen */
            if (Math.hypot(x - pelota.x, y - pelota.y) > radio) return;
            golpe(pelota.p >= 0.9);
        }
        function tecla(e) { if (e.key === 'Escape') { e.preventDefault(); terminar(); } }
        function terminar() {
            if (fin) return;
            fin = true;
            var p = quitarPelota(); if (p) p.b.remove();
            capa.remove(); hud.remove(); ayuda.remove(); clearTimeout(ayudaT);
            document.removeEventListener('keydown', tecla, true);
            salir();
            acabarPartida('tenis', { token: ini.token, golpes: golpes }, { perfectos: perfectos });
        }
        capa.addEventListener('mousedown', clic);
        capa.addEventListener('touchstart', function (e) { var t = e.touches[0]; if (t) { e.preventDefault(); clic(t); } }, { passive: false });
        document.addEventListener('keydown', tecla, true);
        setTimeout(lanzar, 900);
    }

    /* ───────────────────────── ESCONDITE ───────────────────────── */
    /* Ventanas de la propia aplicación que se abren por el escritorio
       para que tenga dónde esconderse. Se abren como si hicieras doble
       clic en su icono y se cierran con su botón de cerrar (así cada app
       hace lo suyo al abrir y cerrar). Las que ya tenías abiertas se usan
       también y al acabar vuelven a su sitio y tamaño. Se reparten en una
       rejilla (3×2, o 2×2 en pantallas pequeñas), con tamaño y sitio al
       azar dentro de cada celda, sin tapar el marcador ni la barra de
       tareas. Dibujo no entra: es colaborativo. */
    var APPS_ESCONDITE = ['archive', 'calendar', 'temas', 'companion', 'dnd', 'juegos', 'galeria', 'tienda'];

    function ventanasApp(hud) {
        var usadas = [];     /* { id, el, antes: cssText, registrada, visible, r, z } */
        var tm = global.taskbarManager;

        function visible(el) { return el.style.display !== 'none' && global.getComputedStyle(el).display !== 'none'; }

        /* Celdas de la rejilla, ya barajadas. */
        function celdas() {
            var i = I(), SW = i.SIZE_W, SH = i.SIZE_H;
            var W = global.innerWidth, H = global.innerHeight - 30, M = 14;
            var cols = W >= 1100 ? 3 : 2, filas = 2;
            var cw = (W - M * 2) / cols, ch = (H - M * 2) / filas;
            var h = hud.getBoundingClientRect();
            var out = [];
            for (var f = 0; f < filas; f++) {
                for (var c = 0; c < cols; c++) {
                    var x0 = M + c * cw, y0 = M + f * ch, x1 = x0 + cw - 10, y1 = y0 + ch - 10;
                    /* La celda del marcador empieza por debajo de él. */
                    if (x1 > h.left && y0 < h.bottom) y0 = h.bottom + 10;
                    if (x1 - x0 < SW * 1.15 || y1 - y0 < SH) continue;
                    out.push({ x0: x0, y0: y0, x1: x1, y1: y1 });
                }
            }
            return out.sort(function () { return Math.random() - 0.5; });
        }
        /* Pone una ventana en una celda, con tamaño y sitio al azar. */
        function colocar(u, cel) {
            var i = I(), SW = i.SIZE_W, SH = i.SIZE_H;
            var cw = cel.x1 - cel.x0, ch = cel.y1 - cel.y0;
            var ancho = clamp(cw * rand(0.65, 0.95), SW * 1.15, cw);
            var alto  = clamp(ch * rand(0.6, 0.95), SH, ch);
            var x = cel.x0 + rand(0, cw - ancho), y = cel.y0 + rand(0, ch - alto);
            var st = u.el.style;
            st.left = Math.round(x) + 'px'; st.top = Math.round(y) + 'px';
            st.width = Math.round(ancho) + 'px'; st.height = Math.round(alto) + 'px';
            st.right = 'auto'; st.bottom = 'auto'; st.maxHeight = 'none'; st.minWidth = '0'; st.minHeight = '0';
            u.r = { left: x, top: y, right: x + ancho, bottom: y + alto };
            u.z = parseInt(global.getComputedStyle(u.el).zIndex, 10) || 600;
        }

        /* Abre (o reutiliza) tantas ventanas como celdas. Devuelve lo que
           tarda en abrirse todo. */
        function abrir() {
            var libres = celdas();
            var ids = APPS_ESCONDITE.filter(function (a) {
                return document.getElementById(a + '-window') && document.getElementById(a + '-icon');
            });
            /* Primero las que ya estaban a la vista; luego, al azar. */
            ids.sort(function (a, b) {
                var va = visible(document.getElementById(a + '-window')) ? 0 : 1;
                var vb = visible(document.getElementById(b + '-window')) ? 0 : 1;
                return va - vb || Math.random() - 0.5;
            });
            ids = ids.slice(0, libres.length);
            ids.forEach(function (a, k) {
                var el = document.getElementById(a + '-window');
                var u = { id: a, el: el, antes: el.style.cssText, registrada: !!(tm && tm.isRegistered(a + '-window')), visible: visible(el) };
                usadas.push(u);
                setTimeout(function () {
                    if (!u.visible) {
                        sonido('ventana');
                        try { document.getElementById(a + '-icon').dispatchEvent(new MouseEvent('dblclick', { bubbles: true })); } catch (_) {}
                    }
                    colocar(u, libres[k]);
                }, 160 * k);
            });
            return ids.length * 160 + 400;
        }
        /* A oscuras, entre rondas: las mismas ventanas a otros sitios. */
        function recolocar() {
            var libres = celdas();
            usadas.forEach(function (u, k) { if (libres[k]) colocar(u, libres[k]); });
        }
        /* Al acabar: cierra las que abrió y devuelve las demás a su sitio. */
        function cerrar() {
            usadas.forEach(function (u, k) {
                setTimeout(function () {
                    if (!u.registrada) {
                        var x = document.getElementById(u.id + '-close');
                        if (x) x.click(); else if (tm) tm.unregister(u.id + '-window');
                    } else if (!u.visible && tm) {
                        tm.minimize(u.id + '-window');
                    }
                    /* Su tamaño y sitio de antes (y el display que deja
                       cerrar o minimizar). */
                    var disp = u.el.style.display;
                    u.el.style.cssText = u.antes;
                    u.el.style.display = disp;
                }, 90 * k);
            });
            usadas = [];
        }
        return {
            abrir: abrir,
            recolocar: recolocar,
            cerrar: cerrar,
            lista: function () { return usadas.filter(function (u) { return u.r && visible(u.el); }); },
        };
    }

    function escondite(ini) {
        entrar('escondite');
        var i = I(), st = i.state;
        var dificil = (ini.nivel || 1) >= 4;
        var ronda = 0, encontrados = 0, mejor = 0, fin = false;
        var escondido = null, tRonda = 0, limite = 10000, cronoIv = null, buscando = false, ultimoSitio = '';

        var capa = document.createElement('div');
        capa.className = 'mesc-capa';
        document.body.appendChild(capa);
        var negro = document.createElement('div');
        negro.className = 'mesc-negro';
        document.body.appendChild(negro);
        var pista = document.createElement('div');
        pista.className = 'mesc-pista';
        pista.style.display = 'none';
        document.body.appendChild(pista);
        var hud = panel('', 'right:16px;top:16px;width:230px;');
        var falsas = ventanasApp(hud);

        function restante() { return buscando ? Math.max(0, limite - (performance.now() - tRonda)) : limite; }
        function pintarHud() {
            var s = Math.ceil(restante() / 1000);
            hud.innerHTML = '<div style="display:flex;justify-content:space-between"><b>Escondite · ronda ' + clamp(ronda, 1, 3) + '/3</b>' +
                '<b>0:' + ('0' + s).slice(-2) + '</b></div>' +
                '<div class="mut">Encontrado ' + encontrados + ' de 3 · si tardas más de 10 s, gana él</div>' +
                '<div class="mut">Esc para terminar</div>';
        }

        function apagar(despues) {
            sonido('apagar');
            negro.style.transition = 'opacity .12s';
            negro.style.opacity = '1';
            negro.style.pointerEvents = 'all';
            setTimeout(despues, 1500);
        }
        function encender(despues) {
            sonido('encender');
            /* Parpadeo de fluorescente al volver. */
            var pasos = [0.35, 0.9, 0.15, 0.6, 0];
            pasos.forEach(function (o, n) { setTimeout(function () { negro.style.transition = 'opacity .05s'; negro.style.opacity = String(o); }, 70 * (n + 1)); });
            setTimeout(function () { negro.style.pointerEvents = 'none'; despues(); }, 70 * pasos.length + 60);
        }

        /* Elige el escondite (con la luz apagada). */
        function esconder() {
            var W = global.innerWidth, H = global.innerHeight, SW = i.SIZE_W, SH = i.SIZE_H;
            var sitios = [];
            var wins = falsas.lista();
            /* Casi siempre tras una ventana; a veces en un borde o bajo la
               barra de tareas. */
            if (wins.length) sitios.push('ventana', 'ventana', 'ventana', 'ventana');
            sitios.push('borde', 'barra');
            /* Las ventanas cambian cada ronda; el borde y la barra, no repetirlos. */
            sitios = sitios.filter(function (s) { return s === 'ventana' || s !== ultimoSitio; });
            var sitio = sitios[Math.floor(Math.random() * sitios.length)];
            ultimoSitio = sitio;
            st.el.style.opacity = '';
            st.facingRight = Math.random() < 0.5;
            i.setAnim(Math.random() < 0.5 ? 'sit' : 'idle');
            if (sitio === 'ventana') {
                var w = wins[Math.floor(Math.random() * wins.length)];
                /* La caja real (con width/height) y su z de ahora: el
                   escritorio sube al frente la última que se abre. */
                var r = w.el.getBoundingClientRect();
                w.z = parseInt(global.getComputedStyle(w.el).zIndex, 10) || 600;
                var y = clamp(r.top + rand(0, Math.max(0, r.height - SH)), 0, H - 30 - SH);
                if (r.height < SH) y = clamp(r.bottom - SH, 0, H - 30 - SH);
                var x;
                if (dificil) {
                    /* Del todo detrás: solo las pistas lo delatan. */
                    x = r.left + rand(0, Math.max(0, r.width - SW));
                } else if (Math.random() < 0.5 && r.left > SW * 0.5) {
                    x = r.left - SW * 0.42;     /* asoma por la izquierda */
                    st.facingRight = false;
                } else {
                    x = Math.min(r.right - SW * 0.5, W - SW * 0.6);   /* por la derecha */
                    st.facingRight = true;
                }
                ponerMascota(x, y);
                zMascota(Math.max(1, w.z - 1));
                escondido = { sitio: 'ventana', r: { left: r.left, right: r.right, top: r.top, bottom: r.bottom } };
            } else if (sitio === 'borde') {
                var izq = Math.random() < 0.5;
                var fuera = dificil ? 0.74 : 0.6;
                ponerMascota(izq ? -SW * fuera : W - SW * (1 - fuera), rand(H * 0.15, i.groundY()));
                st.facingRight = !izq;
                zMascota(Z_CAPA - 1);
                escondido = { sitio: 'borde' };
            } else {
                /* Bajo la barra de tareas (z 1000): asoma la cabeza. */
                ponerMascota(rand(W * 0.15, W * 0.85 - SW), i.groundY() + SH * (dificil ? 0.84 : 0.72));
                zMascota(999);
                escondido = { sitio: 'barra', r: { left: st.x + SW * 0.2, right: st.x + SW * 0.9, top: H - 32, bottom: H } };
            }
        }

        function nuevaRonda() {
            if (fin) return;
            ronda++;
            if (ronda > 3) { terminar(); return; }
            buscando = false;
            pintarHud();
            apagar(function () {
                if (fin) return;
                /* A oscuras, las ventanas cambian de sitio (la 1.ª ronda ya
                   las ha visto abrirse). */
                if (ronda > 1) falsas.recolocar();
                esconder();
                encender(function () {
                    if (fin) return;
                    buscando = true;
                    tRonda = performance.now();
                    limite = 10000;
                    cronoIv = setInterval(function () {
                        pintarHud();
                        if (buscando && restante() <= 0) ganaEl();
                    }, 200);
                });
            });
        }
        function acabaRonda() {
            buscando = false;
            clearInterval(cronoIv);
            pista.style.display = 'none';
            zMascota(Z_CAPA - 1);
            /* Sale de su escondite, a la vista. */
            var W = global.innerWidth;
            ponerMascota(clamp(st.x, 0, W - i.SIZE_W), clamp(st.y, 0, i.groundY()));
            i.setAnim('idle');
            pintarHud();
        }
        function ganaEl() {
            acabaRonda();
            sonido('fallo');
            if (ME().showBubble) ME().showBubble('¡Gané! 😜', 1500);
            setTimeout(nuevaRonda, 1700);
        }
        function clic(e) {
            if (!buscando || fin) return;
            var x = e.clientX, y = e.clientY;
            var ok = dentro(rectMascota(), x, y) ||
                     (escondido && escondido.r && dentro(escondido.r, x, y));
            if (ok) {
                var ms = Math.round(performance.now() - tRonda);
                encontrados++;
                if (!mejor || ms < mejor) mejor = ms;
                acabaRonda();
                sonido('perfecto');
                if (ME().showBubble) ME().showBubble('¡Me pillaste!', 1500);
                if (ME().floatText) ME().floatText('¡Encontrado! ' + seg(ms) + ' s');
                setTimeout(nuevaRonda, 1600);
            } else {
                tRonda -= 2000;      /* −2 s */
                sonido('fallo');
                var m = panel('¡Aquí no está! −2 s', 'left:' + (x + 10) + 'px;top:' + (y + 8) + 'px;pointer-events:none;color:var(--error-text,#c00);font-weight:bold;');
                setTimeout(function () { m.remove(); }, 900);
                pintarHud();
            }
        }
        function mover(e) {
            if (!buscando) { pista.style.display = 'none'; return; }
            var c = centroMascota();
            var d = Math.hypot(e.clientX - c.x, e.clientY - c.y);
            var t = d < 160 ? ['¡Caliente!', '#d01b1b'] : d < 380 ? ['Templado', '#d98a00'] : ['Frío', '#1f5fbf'];
            pista.textContent = t[0];
            pista.style.background = t[1];
            pista.style.left = (e.clientX + 16) + 'px';
            pista.style.top = (e.clientY + 14) + 'px';
            pista.style.display = '';
        }
        function tecla(e) { if (e.key === 'Escape') { e.preventDefault(); terminar(); } }
        function terminar() {
            if (fin) return;
            fin = true;
            buscando = false;
            clearInterval(cronoIv);
            capa.remove(); hud.remove(); pista.remove();
            falsas.cerrar();
            document.removeEventListener('keydown', tecla, true);
            /* Si la luz estaba apagada, se enciende antes de salir. */
            negro.style.transition = 'opacity .2s'; negro.style.opacity = '0';
            setTimeout(function () { negro.remove(); }, 250);
            salir();
            acabarPartida('escondite', { token: ini.token, encontrados: encontrados, mejor_ms: mejor });
        }
        capa.addEventListener('mousedown', clic);
        capa.addEventListener('mousemove', mover);
        capa.addEventListener('touchstart', function (e) { var t = e.touches[0]; if (t) { e.preventDefault(); clic(t); } }, { passive: false });
        st.onEscenaClick = clic;
        document.addEventListener('keydown', tecla, true);
        pintarHud();
        /* Primero se abren las ventanas, una detrás de otra; luego, a oscuras. */
        setTimeout(nuevaRonda, falsas.abrir() + 600);
    }

    /* ───────────────────── PREGUNTA (el foco) ───────────────────── */
    function pregunta(forzar) {
        var i = I();
        if (activa || ventanaAbierta || !i || !i.state.spawned) return;
        var m = i.state.mascota;
        if (!m || !m.eclosionado || !m.viva) return;
        activa = 'cargando';
        i.apiFetch('pregunta', { forzar: !!forzar }, function (err, d) {
            activa = null;
            if (err || !d || !d.ok || !d.pregunta) {
                if (forzar && ME().showBubble) ME().showBubble('Ya sé todo lo que quería saber 😊', 2500);
                return;
            }
            escenaPregunta(d.pregunta);
        });
    }

    function escenaPregunta(p) {
        entrar('pregunta');
        var i = I(), st = i.state;
        var W = global.innerWidth, SW = i.SIZE_W, SH = i.SIZE_H;
        var ZOOM = global.innerHeight < 700 ? 1.6 : 2;
        var terminado = false;

        var capa = document.createElement('div');
        capa.className = 'mesc-foco';
        var haz = document.createElement('div'); haz.className = 'mesc-haz';
        var suelo = document.createElement('div'); suelo.className = 'mesc-suelo';
        capa.appendChild(haz); capa.appendChild(suelo);
        document.body.appendChild(capa);
        zMascota(Z_CAPA + 1);

        /* 1. Se apaga la luz. */
        requestAnimationFrame(function () { capa.style.background = 'rgba(0,0,0,.86)'; });
        sonido('apagar');

        /* 2. A oscuras, se pone en el centro. */
        setTimeout(function () {
            st.el.style.transition = 'opacity .15s';
            st.el.style.opacity = '0';
            setTimeout(function () {
                st.facingRight = true;
                ponerMascota(Math.round(W / 2 - SW / 2 - 90), i.groundY());
                st.el.style.opacity = '1';
            }, 170);
        }, 650);

        /* 3. El foco. */
        setTimeout(function () {
            sonido('foco');
            var cx = st.x + SW / 2, pie = st.y + SH;
            var arriba = 70, abajo = 200 * ZOOM;
            haz.style.left = (cx - abajo / 2) + 'px';
            haz.style.width = abajo + 'px';
            haz.style.height = pie + 'px';
            var m = (abajo - arriba) / 2;
            haz.style.clipPath = 'polygon(' + m + 'px 0,' + (m + arriba) + 'px 0,100% 100%,0 100%)';
            suelo.style.left = (cx - abajo * 0.6) + 'px';
            suelo.style.width = (abajo * 1.2) + 'px';
            suelo.style.top = (pie - 30) + 'px';
            suelo.style.height = '60px';
            haz.style.opacity = '1'; suelo.style.opacity = '1';
        }, 1150);

        /* 4. La «cámara» se acerca. */
        setTimeout(function () {
            st.el.style.transformOrigin = '50% 100%';
            st.el.style.transition = 'transform .8s ease-in-out';
            st.el.style.transform = 'scale(' + ZOOM + ')';
        }, 1500);

        /* 5. Psst… y la pregunta al oído. */
        setTimeout(function () {
            sonido('psst');
            if (ME().showBubble) ME().showBubble('Psst… oye… 🤫', 1500);
        }, 2450);
        setTimeout(mostrarPregunta, 3900);

        var caja = null;
        function mostrarPregunta() {
            if (terminado) return;
            var r = st.el.getBoundingClientRect();
            var ops = (p.opciones || []).map(function (o) { return '<button data-v="' + esc(o) + '">' + esc(o) + '</button>'; }).join('');
            var html = '<div class="mut">Pregunta · +20 XP</div>' +
                '<div class="txt">«Entre tú y yo… ' + esc(p.texto.charAt(0).toLowerCase() + p.texto.slice(1)) + '»</div>' +
                '<div class="ops">' + ops + (ops ? '<button data-otra="1">Otra…</button>' : '') + '</div>' +
                '<div class="otra" style="display:' + (ops ? 'none' : 'flex') + ';gap:4px;margin-top:6px">' +
                    '<input type="text" maxlength="200" placeholder="Escribe tu respuesta" style="flex:1;min-width:0">' +
                    '<button data-enviar="1" class="prim">Enviar</button></div>' +
                '<div style="margin-top:8px;text-align:right"><button data-luego="1">Ahora no</button></div>';
            caja = panel(html, 'width:300px;');
            caja.classList.add('mesc-susurro');
            caja.style.zIndex = String(Z_CAPA + 4);
            var left = Math.min(r.right - 20, W - 316);
            caja.style.left = Math.max(8, left) + 'px';
            caja.style.top = Math.max(8, r.top + r.height * 0.15) + 'px';
            var inp = caja.querySelector('input');
            caja.addEventListener('click', function (e) {
                var b = e.target.closest('button');
                if (!b) return;
                if (b.dataset.v) responder(b.dataset.v);
                else if (b.dataset.otra) { caja.querySelector('.otra').style.display = 'flex'; inp.focus(); }
                else if (b.dataset.enviar) { if (inp.value.trim()) responder(inp.value.trim()); else inp.focus(); }
                else if (b.dataset.luego) luego();
            });
            inp.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && inp.value.trim()) { e.preventDefault(); responder(inp.value.trim()); }
            });
            if (!ops) inp.focus();
        }
        function responder(valor) {
            if (terminado) return;
            caja.querySelectorAll('button,input').forEach(function (b) { b.disabled = true; });
            i.apiFetch('responder', { clave: p.clave, valor: valor }, function (err, d) {
                if (err || !d || !d.ok) {
                    caja.querySelectorAll('button,input').forEach(function (b) { b.disabled = false; });
                    return;
                }
                if (st.memoria) st.memoria[p.clave] = valor;
                cerrarCaja();
                if (ME().showBubble) ME().showBubble('¡Shh! Será nuestro secreto 🤫', 2200);
                /* XP y eventos: los «+N» ya con la luz encendida. */
                setTimeout(function () { luces(function () { if (ME().aplicar) ME().aplicar('responder', d); }); }, 2000);
            });
        }
        function luego() {
            if (terminado) return;
            i.apiFetch('pregunta-luego', {}, function () {});
            cerrarCaja();
            if (ME().showBubble) ME().showBubble('Vale… otro día 😶', 1600);
            setTimeout(function () { luces(); }, 1400);
        }
        function cerrarCaja() { if (caja) { caja.remove(); caja = null; } document.removeEventListener('keydown', tecla, true); }
        function tecla(e) { if (e.key === 'Escape' && caja) { e.preventDefault(); luego(); } }
        document.addEventListener('keydown', tecla, true);

        /* Vuelve la luz y la cámara se aleja. */
        function luces(despues) {
            if (terminado) return;
            terminado = true;
            sonido('encender');
            st.el.style.transition = 'transform .6s ease-in-out';
            st.el.style.transform = 'scale(1)';
            haz.style.opacity = '0'; suelo.style.opacity = '0';
            capa.style.background = 'rgba(0,0,0,0)';
            setTimeout(function () {
                capa.remove();
                salir();
                if (despues) despues();
            }, 650);
        }
    }

    global.MascotaEscenas = {
        jugar:    jugar,
        pregunta: pregunta,
        eventos:  eventos,
        activa:   function () { return activa; },
    };
})(window);
