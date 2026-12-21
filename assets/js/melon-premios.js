/* ──────────────────────────────────────────────
   PREMIOS de la comunidad (obras de la Galería y reseñas)
   ──────────────────────────────────────────────
   Servidor: assets/galeria/premios.php y la acción "premiar" de
   assets/galeria/api.php. Estilos: assets/css/premios.css.

   window.MelonPremios:
     TIPOS               → [[clave, nombre], …] en el orden de la ventana
     PRECIO              → 100
     svg(clave)          → dibujo del premio (<img>, assets/img/premios/)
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

    /* Dibujo de cada premio: assets/img/premios/<clave>.png (pixel art de
       colores propios, no del tema, como las medallas). Se llama svg()
       porque antes eran SVG: así no cambia nadie que lo use (y la clase
       mp-svg, que da el tamaño, sigue siendo la misma). */
    function svg(k) {
        for (var i = 0; i < TIPOS.length; i++) if (TIPOS[i][0] === k)
            return '<img class="mp-svg" src="' + BASE + 'assets/img/premios/' + k + '.png" alt="" aria-hidden="true" draggable="false">';
        return '';
    }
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
