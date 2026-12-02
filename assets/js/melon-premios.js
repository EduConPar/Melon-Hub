/* ──────────────────────────────────────────────
   PREMIOS de la comunidad (obras de la Galería y reseñas)
   ──────────────────────────────────────────────
   Servidor: assets/galeria/premios.php y la acción "premiar" de
   assets/galeria/api.php. Estilos: assets/css/premios.css.

   window.MelonPremios:
     TIPOS               → [[clave, nombre], …] en el orden de la ventana
     PRECIO              → 100
     svg(clave)          → dibujo del premio (SVG)
     nombre(clave)
     fila(premios)       → HTML de los premios recibidos con su número
                           ({ genio: 2, … }), en el orden de TIPOS
     abrir(opts)         → ventana "Dar premio":
        objetivo  'obra' | 'resena'
        id        id de la obra, o item_id de la reseña
        para      user_key del autor (reseñas)
        paraLabel nombre del autor ("Mensaje para …")
        titulo, subtitulo, mini (url de la imagen)
        mios      premios que ya le ha dado (no se pueden repetir)
        onDado(tipo, puntos) tras darlo
   ────────────────────────────────────────────── */
(function () {
    if (window.MelonPremios) return;
    var me = document.currentScript;
    var BASE = me && me.src ? me.src.replace(/assets\/js\/melon-premios\.js.*$/, '') : '';

    var TIPOS = [
        ['gracioso', 'Gracioso'], ['profundo', 'Pensamientos profundos'], ['triste', 'Triste'],
        ['encanta', 'Me encanta'], ['hottake', 'Hot take'], ['lectora', 'Falta de comprensión lectora'],
        ['genio', 'GENIO']
    ];
    var PRECIO = 100;

    /* Dibujos (viewBox 32): los colores son del propio premio, no del
       tema, como las medallas. */
    var SVG = {
        gracioso: '<circle cx="16" cy="17" r="13" fill="#ffd23f" stroke="#8a5a00" stroke-width="2"/><path d="M8 13q3-3 6 0M18 13q3-3 6 0" stroke="#5a3a00" stroke-width="2" fill="none" stroke-linecap="round"/><path d="M8 18h16c0 6-4 9-8 9s-8-3-8-9Z" fill="#7a1f2b" stroke="#5a3a00" stroke-width="1.5"/><path d="M11 24q5 3 10 0" fill="#ff7a8a"/><path d="M4 11c-2 3-2 6 0 7 2-1 2-4 0-7ZM28 11c2 3 2 6 0 7-2-1-2-4 0-7Z" fill="#5ec8ff" stroke="#1d6fa0" stroke-width="1"/>',
        profundo: '<path d="M8 20c-5 0-6-6-2-8-1-5 5-8 8-5 2-4 9-3 9 1 5-1 7 5 3 7 2 4-3 7-6 5-2 3-8 3-9 0-1 0-2 0-3 0Z" fill="#cdb8ff" stroke="#4a2a8a" stroke-width="2" stroke-linejoin="round"/><circle cx="7" cy="25" r="2.2" fill="#cdb8ff" stroke="#4a2a8a" stroke-width="1.5"/><circle cx="3.5" cy="29" r="1.3" fill="#cdb8ff" stroke="#4a2a8a" stroke-width="1"/><path d="M16 9.5l1 2.3 2.4.3-1.8 1.6.5 2.4-2.1-1.2-2.1 1.2.5-2.4-1.8-1.6 2.4-.3Z" fill="#fff"/><circle cx="21" cy="16" r="1" fill="#fff"/><circle cx="11" cy="15" r=".8" fill="#fff"/>',
        triste: '<circle cx="16" cy="16" r="13" fill="#8fc4ff" stroke="#1d4f8a" stroke-width="2"/><path d="M8 11l5 2M24 11l-5 2" stroke="#16365e" stroke-width="2" stroke-linecap="round"/><circle cx="11.5" cy="16" r="1.8" fill="#16365e"/><circle cx="20.5" cy="16" r="1.8" fill="#16365e"/><path d="M11 24q5-5 10 0" stroke="#16365e" stroke-width="2" fill="none" stroke-linecap="round"/><path d="M10 19c-1.5 3-1.5 5 0 6 1.5-1 1.5-3 0-6Z" fill="#fff" stroke="#1d6fa0" stroke-width="1"/>',
        encanta: '<path d="M16 28 4 16c-4-4-3-11 3-12 4-1 7 2 9 5 2-3 5-6 9-5 6 1 7 8 3 12Z" fill="#ff4f8b" stroke="#7a1033" stroke-width="2"/><path d="M8 9c1-1 3-1 4 0" stroke="#fff" stroke-width="2" fill="none" stroke-linecap="round"/>',
        hottake: '<path d="M16 2c1 6 9 9 9 18a9 9 0 0 1-18 0c0-5 3-7 4-10 1 3 2 4 3 4-1-5 0-9 2-12Z" fill="#ff5a1f" stroke="#7a1a00" stroke-width="2" stroke-linejoin="round"/><path d="M16 14c1 4 5 5 5 9a5 5 0 0 1-10 0c0-3 2-4 3-6 0 2 1 3 2 3 0-2-1-4 0-6Z" fill="#ffd23f"/>',
        lectora: '<path d="M3 10c4-2 9-2 13 1v17c-4-3-9-3-13-1Z" fill="#fff" stroke="#3a2a6a" stroke-width="2" stroke-linejoin="round"/><path d="M29 10c-4-2-9-2-13 1v17c4-3 9-3 13-1Z" fill="#eef" stroke="#3a2a6a" stroke-width="2" stroke-linejoin="round"/><path d="M6 15h6M6 18h6M6 21h5M20 15h6M20 18h6M20 21h5" stroke="#9a96b8" stroke-width="1.2"/><circle cx="23" cy="8" r="7" fill="#ff3b3b" stroke="#7a0000" stroke-width="1.5"/><path d="M20.8 6.2q0-2.4 2.3-2.4t2.2 2.2c0 1.6-2 1.6-2 3.4" stroke="#fff" stroke-width="1.7" fill="none" stroke-linecap="round"/><circle cx="23.3" cy="11.6" r="1" fill="#fff"/>',
        genio: '<path d="M16 4a9 9 0 0 0-5 16.5c1 .8 1.5 2 1.5 3.5h7c0-1.5.5-2.7 1.5-3.5A9 9 0 0 0 16 4Z" fill="#ffe14a" stroke="#8a5a00" stroke-width="2"/><path d="M13.5 24h5v5h-5Z" fill="#b8bcc8" stroke="#4d5363" stroke-width="1.5"/><path d="M13.5 26.5h5" stroke="#4d5363" stroke-width="1.2"/><path d="M14 18c0-3-2-4-2-6M18 18c0-3 2-4 2-6M14 15h4" stroke="#c77a00" stroke-width="1.3" fill="none"/><path d="M11 9q1.5-3 4.5-3.2" stroke="#fff" stroke-width="2" fill="none" stroke-linecap="round"/><path d="M16 0v2M3 9l2 1M29 9l-2 1M5 2l1.6 1.6M27 2l-1.6 1.6" stroke="#ffb000" stroke-width="2" stroke-linecap="round"/>'
    };
    function svg(k) { return SVG[k] ? '<svg class="mp-svg" viewBox="0 0 32 32" aria-hidden="true">' + SVG[k] + '</svg>' : ''; }
    function nombre(k) { for (var i = 0; i < TIPOS.length; i++) if (TIPOS[i][0] === k) return TIPOS[i][1]; return k; }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    var PUNTOS = '<img class="mp-pts" src="' + BASE + 'assets/img/appIcons/puntosAutismo.png" alt="">';

    function fila(premios) {
        premios = premios || {};
        var h = '';
        TIPOS.forEach(function (t) {
            var n = premios[t[0]] || 0;
            if (n > 0) h += '<span class="mp-p" title="' + esc(t[1]) + '">' + svg(t[0]) + n + '</span>';
        });
        return '<span class="mp-fila">' + h + '</span>';
    }
    function total(premios) {
        var n = 0;
        Object.keys(premios || {}).forEach(function (k) { n += premios[k] || 0; });
        return n;
    }

    /* ── Ventana "Dar premio" ── */
    var dlg = null, actual = null, elegido = null, saldo = null;
    function crear() {
        dlg = document.createElement('div');
        dlg.className = 'window mp-dlg';
        dlg.style.display = 'none';
        dlg.innerHTML =
            '<div class="title-bar"><div class="title-bar-text">🏆 Dar premio</div>' +
            '<div class="title-bar-controls"><button aria-label="Close" data-mp="cerrar"></button></div></div>' +
            '<div class="window-body">' +
            '<div class="mp-prev"><div class="mp-prev-img"></div><div class="mp-prev-txt"><b></b><span></span></div></div>' +
            '<div class="mp-grid"></div>' +
            '<label class="mp-lbl">Mensaje para <span class="mp-para"></span> <small>(opcional)</small></label>' +
            '<textarea class="mp-msg" maxlength="300" rows="2"></textarea>' +
            '<div class="mp-wallet">' + PUNTOS + '<span class="mp-wallet-txt">…</span></div>' +
            '<p class="mp-status"></p>' +
            '<div class="mp-footer"><button class="button" data-mp="cerrar">Cancelar</button>' +
            '<button class="button default mp-dar" data-mp="dar" disabled></button></div>' +
            '</div>';
        document.body.appendChild(dlg);
        dlg.addEventListener('click', function (e) {
            var b = e.target.closest('[data-mp]');
            if (b && b.dataset.mp === 'cerrar') { cerrar(); return; }
            if (b && b.dataset.mp === 'dar') { dar(); return; }
            var o = e.target.closest('.mp-opt');
            if (o && !o.classList.contains('mp-dado')) { elegido = o.dataset.tipo; pintarEleccion(); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && dlg.style.display !== 'none') cerrar();
        });
    }
    function pintarEleccion() {
        dlg.querySelectorAll('.mp-opt').forEach(function (o) { o.classList.toggle('mp-sel', o.dataset.tipo === elegido); });
        var dar = dlg.querySelector('.mp-dar');
        dar.disabled = !elegido || (saldo !== null && saldo < PRECIO);
        dar.innerHTML = elegido ? svg(elegido) + 'Dar ' + esc(nombre(elegido)) : 'Elige un premio';
        pintarSaldo();
    }
    function pintarSaldo() {
        var t = dlg.querySelector('.mp-wallet-txt');
        var para = esc(actual.paraLabel || '');
        if (saldo === null) { t.textContent = 'Cada premio cuesta ' + PRECIO + ' puntos.'; return; }
        if (saldo < PRECIO) { t.innerHTML = 'Tienes <b>' + saldo + '</b> puntos: te faltan <b>' + (PRECIO - saldo) + '</b> para dar un premio.'; return; }
        t.innerHTML = 'Tienes <b>' + saldo + '</b> puntos · te quedarán <b>' + (saldo - PRECIO) + '</b>. ' + para + ' recibe los <b>' + PRECIO + '</b>.';
    }
    function abrir(opts) {
        if (!dlg) crear();
        actual = opts || {};
        elegido = null;
        var mios = actual.mios || [];
        dlg.querySelector('.mp-prev-img').innerHTML = actual.mini ? '<img src="' + esc(actual.mini) + '" alt="">' : '';
        dlg.querySelector('.mp-prev-img').style.display = actual.mini ? '' : 'none';
        dlg.querySelector('.mp-prev-txt b').textContent = actual.titulo || '';
        dlg.querySelector('.mp-prev-txt span').textContent = actual.subtitulo || '';
        dlg.querySelector('.mp-para').textContent = actual.paraLabel || '';
        dlg.querySelector('.mp-msg').value = '';
        dlg.querySelector('.mp-status').textContent = '';
        dlg.querySelector('.mp-grid').innerHTML = TIPOS.map(function (t) {
            var dado = mios.indexOf(t[0]) !== -1;
            return '<div class="mp-opt' + (dado ? ' mp-dado' : '') + '" data-tipo="' + t[0] + '" role="button" tabindex="0"' +
                (dado ? ' title="Ya le has dado este premio"' : '') + '>' + svg(t[0]) +
                '<b>' + esc(t[1]) + '</b>' + (dado ? '<span class="mp-cost">Ya dado</span>' : '<span class="mp-cost">' + PUNTOS + PRECIO + '</span>') + '</div>';
        }).join('');
        saldo = null;
        pintarEleccion();
        dlg.style.display = 'flex';
        fetch(BASE + 'assets/tienda/api.php?action=balance', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d && d.ok) { saldo = d.autismo | 0; pintarEleccion(); } })
            .catch(function () {});
    }
    function cerrar() { if (dlg) dlg.style.display = 'none'; actual = null; }
    function dar() {
        if (!actual || !elegido) return;
        var btn = dlg.querySelector('.mp-dar'), st = dlg.querySelector('.mp-status');
        btn.disabled = true;
        st.textContent = 'Dando el premio…'; st.classList.remove('mp-err');
        var tipo = elegido, opts = actual;
        fetch(BASE + 'assets/galeria/api.php?action=premiar', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ objetivo: opts.objetivo, id: opts.id, para: opts.para || '', tipo: tipo, mensaje: dlg.querySelector('.mp-msg').value })
        })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.ok) throw new Error((d && d.error) || 'No se pudo dar el premio');
                cerrar();
                if (typeof opts.onDado === 'function') opts.onDado(tipo, d.puntos);
            })
            .catch(function (e) {
                st.textContent = e.message; st.classList.add('mp-err');
                btn.disabled = false;
            });
    }

    window.MelonPremios = { TIPOS: TIPOS, PRECIO: PRECIO, svg: svg, nombre: nombre, fila: fila, total: total, abrir: abrir, cerrar: cerrar };
})();
