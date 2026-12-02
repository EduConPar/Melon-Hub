/* ──────────────────────────────────────────────
   GALERÍA · pestaña "Explorar" (apps/galeria.php)
   ──────────────────────────────────────────────
   Lo que publica la gente: muro, ventana de una obra (premios,
   comentarios, favoritas) y "Publicar obra" desde una imagen del Drive.
   Servidor: assets/galeria/api.php. Premios: assets/js/melon-premios.js.
   Estilos: assets/css/galeria-explorar.css.

   También lleva el cambio de pestaña (Explorar / Mi galería / OCs):
   galeria.php ya no esconde todo hasta conectar el Drive; solo "Mi
   galería" lo necesita.

   Usa del script principal de galeria.php: galDriveOn, _files,
   listDriveFiles, downloadDriveBlob, ensureDriveAuth, isWip, hasWipTag,
   renderGrid, _thumbCache.
   ────────────────────────────────────────────── */
(function () {
    'use strict';
    var ROOT = '../';
    var API = ROOT + 'assets/galeria/api.php';
    var CATS = [
        ['ilustracion', 'Ilustración'], ['pixelart', 'Pixel art'], ['ocs', 'OCs'], ['fanart', 'Fanart'],
        ['bocetos', 'Bocetos'], ['paisaje', 'Paisaje'], ['animacion', 'Animación'], ['fotografia', 'Fotografía']
    ];
    var MODOS = { parati: 'Para ti', amigos: 'Amigos', tendencias: 'Tendencias', recientes: 'Recientes', premiadas: 'Más premiadas', favoritas: 'Mis favoritas' };
    var P = window.MelonPremios;

    /* autor: perfil de artista abierto ({ key, label }); art: sus datos
       (?action=artista); antes: modo y filtros del muro para "‹ Volver". */
    var S = { modo: 'parati', cat: '', q: '', premio: '', autor: null, art: null, antes: null, pag: 0, obras: [], mas: false, cargando: false, resumen: null, publicadas: {} };
    window.galPublicadas = S.publicadas;

    function $(id) { return document.getElementById(id); }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function catNombre(k) { for (var i = 0; i < CATS.length; i++) if (CATS[i][0] === k) return CATS[i][1]; return k; }
    function hace(ts) {
        var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
        if (s < 60) return 'ahora';
        if (s < 3600) return 'hace ' + Math.floor(s / 60) + ' min';
        if (s < 86400) return 'hace ' + Math.floor(s / 3600) + ' h';
        var d = Math.floor(s / 86400);
        if (d === 1) return 'ayer';
        if (d < 30) return 'hace ' + d + ' días';
        return new Date(ts * 1000).toLocaleDateString('es-ES');
    }
    function miles(n) { return (n | 0).toLocaleString('es-ES'); }
    function api(action, params, body) {
        var url = API + '?action=' + action + (params ? '&' + params : '');
        var opts = { credentials: 'same-origin' };
        if (body instanceof FormData) { opts.method = 'POST'; opts.body = body; }
        else if (body) { opts.method = 'POST'; opts.headers = { 'Content-Type': 'application/json' }; opts.body = JSON.stringify(body); }
        return fetch(url, opts).then(function (r) { return r.json(); }).then(function (d) {
            if (!d || d.error || !d.ok) throw new Error((d && d.error) || 'Error');
            return d;
        });
    }
    /* Foto de usuario cuadrada con su marco (melon-marcos.js pone el
       data-marco; el margen deja sitio a lo que sobresale, ver CSS). */
    function avatar(a, s) {
        var inner = a.img ? '<img src="' + esc(ROOT + a.img) + '" alt="">' : '<span class="gx-av-ini">' + esc((a.label || '?').charAt(0)) + '</span>';
        return '<span class="gx-av" data-marco-user="' + esc(a.key) + '" style="--s:' + s + 'px">' + inner + '</span>';
    }
    /* Imagen de una obra: del archivo (sin PHP) y, si un despliegue lo
       ha borrado, de imagen.php, que lo recupera de la BD. */
    function imgObra(ruta, extra) {
        var f = ruta.split('/').pop();
        return '<img src="' + esc(ROOT + ruta) + '" ' + (extra || '') + ' alt="" onerror="if(!this.dataset.r){this.dataset.r=1;this.src=\'' + ROOT + 'assets/galeria/imagen.php?f=' + encodeURIComponent(f) + '\'}">';
    }
    function setEstado(msg, err) {
        var el = $('gx-estado');
        if (!el) return;
        el.textContent = msg || '';
        el.classList.toggle('gx-err', !!err);
    }

    /* ═══ Pestañas ═══ */
    function mostrarPestana(tab) {
        document.querySelectorAll('.gal-tab').forEach(function (t) { t.classList.toggle('active', t.dataset.tab === tab); });
        document.querySelectorAll('.gal-sidebar-section').forEach(function (sec) { sec.style.display = sec.dataset.forTab === tab ? '' : 'none'; });
        $('gx-panel').style.display = tab === 'explorar' ? 'flex' : 'none';
        var drive = tab === 'galeria';
        var on = !!window.galDriveOn;
        $('gal-connect-view').style.display = drive && !on ? '' : 'none';
        $('gal-toolbar').style.display = drive && on ? '' : 'none';
        /* gal-grid y gal-grid-empty los alterna renderGrid según haya
           archivos o no: al volver, se limpian y se repinta. */
        $('gal-grid').style.display = drive && on ? '' : 'none';
        $('gal-grid-empty').style.display = 'none';
        if (drive && on && typeof renderGrid === 'function') renderGrid();
        var ocs = $('ocs-panel');
        if (ocs) { ocs.classList.toggle('is-active', tab === 'ocs'); ocs.style.display = tab === 'ocs' ? 'flex' : 'none'; }
        if (tab === 'ocs' && window.__ocsMostrar) window.__ocsMostrar();
        if (tab === 'explorar' && !S.obras.length && !S.cargando) cargarMuro(true);
    }
    window.galMostrarPestana = mostrarPestana;
    window.galPestanaActual = function () { var t = document.querySelector('.gal-tab.active'); return t ? t.dataset.tab : 'explorar'; };
    document.addEventListener('click', function (e) {
        var tab = e.target.closest('.gal-tab');
        if (tab) mostrarPestana(tab.dataset.tab);
    });

    /* ═══ Barra lateral ═══ */
    function amigosVisto() { return +(localStorage.getItem('gx-amigos-visto') || 0); }
    function pintarLateral() {
        var r = S.resumen || {};
        /* Con un perfil de artista abierto, la barra lateral sigue
           enseñando lo del muro (sus filtros van en la cabecera). */
        var base = S.autor ? S.antes : S;
        $('gx-descubrir').innerHTML = Object.keys(MODOS).map(function (m) {
            var n = '';
            if (m === 'amigos' && r.nuevasAmigos) n = '<span class="gx-n">' + r.nuevasAmigos + (r.nuevasAmigos === 1 ? ' nueva' : ' nuevas') + '</span>';
            if (m === 'favoritas' && r.favoritas) n = '<span class="gx-n">' + r.favoritas + '</span>';
            var ic = m === 'premiadas' ? '🏆 ' : m === 'favoritas' ? '⭐ ' : '';
            return '<div class="gx-it' + (S.modo === m && !S.autor ? ' on' : '') + '" data-modo="' + m + '">' + ic + MODOS[m] + n + '</div>';
        }).join('');
        $('gx-cats').innerHTML = '<span class="gx-chip' + (base.cat === '' ? ' on' : '') + '" data-cat="">Todas</span>' +
            CATS.map(function (c) { return '<span class="gx-chip' + (base.cat === c[0] ? ' on' : '') + '" data-cat="' + c[0] + '">' + c[1] + '</span>'; }).join('');
        var top = r.top || [];
        $('gx-top').innerHTML = top.length ? top.map(function (a, i) {
            return '<div class="gx-top" data-autor="' + esc(a.key) + '" data-label="' + esc(a.label) + '"><span class="gx-rk">' + (i + 1) + '</span>' + avatar(a, 30) +
                '<div><b>' + esc(a.label) + '</b><small>' + a.premios + (a.premios === 1 ? ' premio' : ' premios') + '</small></div></div>';
        }).join('') : '<div class="gal-empty">Nadie ha recibido premios esta semana.</div>';
    }
    function pintarEstado() {
        var r = S.resumen || {};
        if (S.autor && S.art) {
            var a = S.art;
            $('gx-st-total').textContent = miles(a.obras) + (a.obras === 1 ? ' obra de ' : ' obras de ') + (a.mio ? 'ti' : a.label);
            $('gx-st-puntos').textContent = 'Tus puntos: ' + miles(r.puntos);
            $('gx-st-dados').textContent = a.mio ? (a.dados === 1 ? 'Has dado 1 premio' : 'Has dado ' + miles(a.dados) + ' premios')
                : (a.leHeDado === 1 ? 'Le has dado 1 premio' : 'Le has dado ' + miles(a.leHeDado) + ' premios');
            return;
        }
        $('gx-st-total').textContent = miles(r.obras) + (r.obras === 1 ? ' obra publicada' : ' obras publicadas') + ' · ' + miles(r.artistas) + (r.artistas === 1 ? ' artista' : ' artistas');
        $('gx-st-puntos').textContent = 'Tus puntos: ' + miles(r.puntos);
        $('gx-st-dados').textContent = r.dadosSemana === 1 ? 'Has dado 1 premio esta semana' : 'Has dado ' + (r.dadosSemana | 0) + ' premios esta semana';
    }
    function cargarResumen() {
        return api('resumen', 'desde=' + Math.floor(amigosVisto() / 1000)).then(function (d) {
            S.resumen = d;
            pintarLateral();
            pintarEstado();
        }).catch(function () {});
    }

    /* ═══ Muro ═══ */
    function cargarMuro(deNuevo) {
        if (deNuevo) { S.pag = 0; S.obras = []; }
        S.cargando = true;
        if (deNuevo) $('gx-grid').innerHTML = '<div class="gal-empty gx-span">Cargando…</div>';
        var p = 'modo=' + S.modo + '&pag=' + S.pag + '&cat=' + encodeURIComponent(S.cat) + '&q=' + encodeURIComponent(S.q) +
            '&premio=' + encodeURIComponent(S.premio) + (S.autor ? '&autor=' + encodeURIComponent(S.autor.key) : '');
        /* Al cambiar de vista (p. ej. abrir un perfil de artista) mientras
           llega la anterior, esa respuesta ya no vale. */
        var tok = S.tok = (S.tok || 0) + 1;
        return api('muro', p).then(function (d) {
            if (tok !== S.tok) return;
            S.obras = S.obras.concat(d.obras);
            S.mas = d.mas;
            pintarMuro();
        }).catch(function (e) {
            if (tok === S.tok) $('gx-grid').innerHTML = '<div class="gal-empty gx-span">No se pudo cargar: ' + esc(e.message) + '</div>';
        }).then(function () { if (tok === S.tok) S.cargando = false; });
    }
    function tarjeta(o) {
        var tot = P.total(o.premios);
        var ratio = o.ancho && o.alto ? (o.ancho + ' / ' + o.alto) : '1';
        return '<div class="gx-card" data-id="' + o.id + '">' +
            '<div class="gx-card-img" style="aspect-ratio:' + ratio + '">' + imgObra(o.mini, 'loading="lazy"') +
            '<span class="gx-cat">' + esc(catNombre(o.categoria)) + '</span>' +
            (S.art && S.art.mio && o.visibilidad === 'amigos' ? '<span class="gx-vis">Solo amigos</span>' : '') + '</div>' +
            '<div class="gx-card-info"><div class="gx-t" title="' + esc(o.titulo) + '">' + esc(o.titulo) + '</div>' +
            /* En su perfil de artista no hace falta decir de quién es. */
            (S.autor ? '' : '<div class="gx-by" data-autor="' + esc(o.autor.key) + '" data-label="' + esc(o.autor.label) + '" title="Ver su perfil de artista">' +
                avatar(o.autor, 22) + '<span>' + esc(o.autor.label) + '</span></div>') +
            '<div class="gx-row">' + P.fila(o.premios) + '<span class="gx-tot">' + (tot ? tot + (tot === 1 ? ' premio' : ' premios') : '') + '</span></div>' +
            '</div></div>';
    }
    function pintarMuro() {
        var g = $('gx-grid');
        if (!S.obras.length) {
            var vacio = S.autor ? ((S.cat || S.premio) ? 'No hay obras con estos filtros.'
                    : (S.art && S.art.mio) ? 'Todavía no has publicado nada. ¡Estrena tu perfil con «📤 Publicar obra»!'
                    : 'No ha publicado nada que puedas ver.')
                : S.modo === 'favoritas' ? 'Todavía no tienes favoritas: pulsa ⭐ en una obra.'
                : S.modo === 'amigos' ? 'Tus amigos no han publicado nada todavía.'
                : (S.q || S.cat || S.premio || S.autor) ? 'No hay obras con estos filtros.'
                : 'Todavía no hay obras publicadas. ¡Sé quien estrena Explorar con «Publicar obra»!';
            g.innerHTML = '<div class="gal-empty gx-span">' + vacio + '</div>';
            return;
        }
        g.innerHTML = S.obras.map(tarjeta).join('') +
            (S.mas ? '<div class="gx-span gx-mas"><button class="button" id="gx-mas">Cargar más</button></div>' : '');
    }
    function elegirModo(m) {
        if (S.autor) salirArtista(false);
        S.modo = m;
        if (m === 'amigos') { localStorage.setItem('gx-amigos-visto', String(Date.now())); if (S.resumen) S.resumen.nuevasAmigos = 0; }
        document.querySelectorAll('#gx-seg .button').forEach(function (b) { b.classList.toggle('gx-press', b.dataset.modo === m); });
        pintarLateral();
        cargarMuro(true);
    }

    /* ═══ Perfil de artista ═══
       Ocupa el sitio del muro en Explorar (la barra lateral se queda):
       cabecera, sus premios por tipo, su obra más premiada y sus obras con
       sus propios filtros (orden, categoría, premio). "‹ Volver" deja el
       muro como estaba. */
    function abrirArtista(a) {
        if (!a || !a.key) return;
        if (!S.autor) S.antes = { modo: S.modo, cat: S.cat, q: S.q, premio: S.premio };
        S.autor = { key: a.key, label: a.label || '' };
        S.art = null;
        S.modo = 'recientes'; S.cat = ''; S.q = ''; S.premio = '';
        $('gx-toolbar').style.display = 'none';
        $('gx-art-bar').style.display = '';
        $('gx-art-nombre').textContent = a.label || '…';
        $('gx-art-publicar').style.display = 'none';
        $('gx-art').style.display = '';
        $('gx-art').innerHTML = '<div class="gal-empty">Cargando…</div>';
        $('gx-grid').classList.add('gx-grid-art');
        $('gx-grid-wrap').scrollTop = 0;
        pintarLateral();
        cargarArtista();
        cargarMuro(true);
    }
    window.galAbrirArtista = abrirArtista;
    function salirArtista(restaurar) {
        if (!S.autor) return;
        var b = S.antes || { modo: 'parati', cat: '', q: '', premio: '' };
        S.autor = null; S.art = null;
        S.cat = b.cat; S.premio = b.premio; S.q = b.q;
        if (restaurar) S.modo = b.modo;
        $('gx-toolbar').style.display = '';
        $('gx-art-bar').style.display = 'none';
        $('gx-art').style.display = 'none';
        $('gx-art').innerHTML = '';
        $('gx-grid').classList.remove('gx-grid-art');
        $('gx-premio').value = S.premio;
        pintarLateral();
        pintarEstado();
    }
    function cargarArtista() {
        var key = S.autor.key;
        return api('artista', 'key=' + encodeURIComponent(key)).then(function (d) {
            if (!S.autor || S.autor.key !== key) return;
            S.art = d.artista;
            S.autor.label = d.artista.label;
            $('gx-art-nombre').textContent = d.artista.label;
            $('gx-art-publicar').style.display = d.artista.mio ? '' : 'none';
            pintarArtista();
            pintarEstado();
            if (S.obras.length) pintarMuro();   /* marca "Solo amigos" en las mías */
        }).catch(function (e) {
            if (S.autor && S.autor.key === key) $('gx-art').innerHTML = '<div class="gal-empty">' + esc(e.message) + '</div>';
        });
    }
    function pintarArtista() {
        var a = S.art;
        if (!a) return;
        var meta = [];
        if (a.desde) meta.push('Artista desde ' + new Date(a.desde * 1000).toLocaleDateString('es-ES', { month: 'long', year: 'numeric' }));
        meta.push(miles(a.obras) + (a.obras === 1 ? ' obra' : ' obras'));
        meta.push(miles(a.vistas) + (a.vistas === 1 ? ' vista' : ' vistas'));
        var h = '<div class="gx-art-head">' + avatar(a, 84) +
            '<div class="gx-art-info"><div class="gx-art-nm">' + esc(a.label) + '</div>' +
            '<div class="gx-art-meta">' + esc(meta.join(' · ')) + '</div>' +
            '<span class="gx-art-oro">🏆 ' + miles(a.recibidos) + (a.recibidos === 1 ? ' premio recibido' : ' premios recibidos') +
            ' · ' + miles(a.dados) + (a.dados === 1 ? ' dado' : ' dados') + '</span>' +
            (a.frase ? '<p class="gx-art-frase">' + esc(a.frase) + '</p>' : '') + '</div>' +
            '<div class="gx-art-side"><button class="button default" id="gx-art-perfil"><img src="' + ROOT + 'assets/img/appIcons/profileIcon.png" alt="" class="gx-ic14">Ver perfil</button></div></div>';
        h += '<div class="gx-art-row"><div class="gx-box gx-art-prem"><h4><span>Premios recibidos</span><span class="faint">' + miles(a.recibidos) + ' en total</span></h4><div class="gx-prem-g">' +
            P.TIPOS.map(function (t) {
                var n = a.premios[t[0]] || 0;
                return '<div class="gx-prem-p' + (n ? '' : ' gx-zero') + '">' + P.svg(t[0]) + '<b>' + (n ? '×' + miles(n) : '—') + '</b>' + esc(t[1]) + '</div>';
            }).join('') + '</div></div>';
        var m = a.mejor;
        h += '<div class="gx-box gx-art-best"><h4><span>🏆 ' + (a.mio ? 'Tu' : 'Su') + ' obra más premiada</span></h4>' +
            (m ? '<div class="gx-art-bx" data-obra="' + m.id + '" title="Abrir la obra"><span class="gx-art-th">' + imgObra(m.mini) + '</span>' +
                '<div><b>' + esc(m.titulo) + '</b><span class="gx-muted">' + esc(catNombre(m.categoria)) + ' · ' + hace(m.ts) + '</span>' + P.fila(m.premios) + '</div></div>'
                : '<div class="faint">Todavía ninguna tiene premios.</div>') + '</div></div>';
        var cats = a.categorias || {};
        h += '<div class="gx-art-filtros"><span class="gx-art-seg">' +
            '<button class="button' + (S.modo === 'recientes' ? ' gx-press' : '') + '" data-orden="recientes">Recientes</button>' +
            '<button class="button' + (S.modo === 'premiadas' ? ' gx-press' : '') + '" data-orden="premiadas">Más premiadas</button></span>' +
            '<span class="gx-art-chips"><span class="gx-chip' + (S.cat === '' ? ' on' : '') + '" data-art-cat="">Todas · ' + miles(a.obras) + '</span>' +
            Object.keys(cats).map(function (k) { return '<span class="gx-chip' + (S.cat === k ? ' on' : '') + '" data-art-cat="' + esc(k) + '">' + esc(catNombre(k)) + ' · ' + miles(cats[k]) + '</span>'; }).join('') +
            '</span><span class="gx-flex"></span><label for="gx-art-premio" class="gx-muted">Premio:</label>' +
            '<span class="gx-sel"><select id="gx-art-premio"><option value="">Todos</option>' +
            P.TIPOS.map(function (t) { return '<option value="' + t[0] + '"' + (S.premio === t[0] ? ' selected' : '') + '>' + esc(t[1]) + '</option>'; }).join('') +
            '</select></span></div>';
        $('gx-art').innerHTML = h;
    }

    /* ═══ Ventana de una obra ═══ */
    var O = null, zoom = 0;   /* zoom 0 = ajustar a la ventana */
    function abrirObra(id) {
        var w = $('gx-obra');
        w.style.display = 'flex';
        $('gx-obra-panel').innerHTML = '<div class="gal-empty">Cargando…</div>';
        $('gx-obra-pic').innerHTML = '';
        return api('obra', 'id=' + id).then(function (d) {
            O = d.obra; zoom = 0;
            pintarObra();
        }).catch(function (e) {
            $('gx-obra-panel').innerHTML = '<div class="gal-empty">' + esc(e.message) + '</div>';
        });
    }
    window.galAbrirObra = abrirObra;
    function cerrarObra() { $('gx-obra').style.display = 'none'; O = null; }
    function pintarZoom() {
        var img = $('gx-obra-pic').querySelector('img');
        if (!img) return;
        $('gx-obra-pic').classList.toggle('gx-ajustar', zoom === 0);
        if (zoom === 0) {
            /* Ajustada: el botón dice a qué tamaño se ve (como en la maqueta). */
            img.style.width = ''; img.style.height = '';
            var pct = function () { if (zoom === 0 && O && img.naturalWidth) $('gx-zoom-pct').textContent = Math.round(img.clientWidth / img.naturalWidth * 100) + '%'; };
            if (img.complete) pct(); else img.addEventListener('load', pct, { once: true });
            return;
        }
        img.style.width = Math.round(O.ancho * zoom) + 'px';
        img.style.height = Math.round(O.alto * zoom) + 'px';
        $('gx-zoom-pct').textContent = Math.round(zoom * 100) + '%';
    }
    function pintarObra() {
        var o = O;
        $('gx-obra-titulo').textContent = 'Galería — «' + o.titulo + '»';
        $('gx-obra-pic').innerHTML = imgObra(o.imagen);
        pintarZoom();
        $('gx-obra-ant').style.visibility = o.anterior ? '' : 'hidden';
        $('gx-obra-sig').style.visibility = o.siguiente ? '' : 'hidden';
        $('gx-obra-idx').textContent = o.total > 1 ? o.posicion + ' de ' + o.total + ' obras de ' + o.autor.label : '';

        var premios = o.premios || {};
        var tot = P.total(premios);
        var quienes = o.quienes || [];
        var nombres = quienes.slice(0, 3).map(function (q) { return q.label; });
        var resto = quienes.length - nombres.length;
        var h = '';
        h += '<div class="gx-box gx-autor"><span class="gx-autor-link" title="Ver su perfil de artista">' + avatar(o.autor, 54) + '</span>' +
            '<div><b class="gx-autor-link" title="Ver su perfil de artista">' + esc(o.autor.label) + '</b><span class="muted">' + o.autor.obras + (o.autor.obras === 1 ? ' obra' : ' obras') + '</span>' +
            '<span class="gx-oro">🏆 ' + o.autor.premios + (o.autor.premios === 1 ? ' premio recibido' : ' premios recibidos') + '</span></div>' +
            (o.mia ? '' : '<button class="button" id="gx-ver-perfil">Ver perfil</button>') + '</div>';
        h += '<div class="gx-box"><h3 class="gx-ttl">' + esc(o.titulo) + '</h3>' +
            '<span class="faint">' + esc(catNombre(o.categoria)) + ' · ' + hace(o.ts) + ' · ' + miles(o.vistas) + (o.vistas === 1 ? ' vista' : ' vistas') +
            (o.visibilidad === 'amigos' ? ' · solo amigos' : '') + '</span>' +
            (o.descripcion ? '<p class="gx-desc">' + esc(o.descripcion) + '</p>' : '') +
            (o.etiquetas.length ? '<div class="gx-tags">' + o.etiquetas.map(function (t) { return '<span class="gx-chip" data-tag="' + esc(t) + '">#' + esc(t) + '</span>'; }).join('') + '</div>' : '') +
            (o.oc ? '<div class="gx-oc' + (o.oc.ficha ? ' gx-oc-link' : '') + '" id="gx-oc">' +
                (o.oc.foto ? '<img src="https://drive.google.com/thumbnail?id=' + encodeURIComponent(o.oc.foto) + '&sz=w100" referrerpolicy="no-referrer" alt="">' : '<span class="gx-oc-ph">🎭</span>') +
                '<div><b>OC: ' + esc(o.oc.nombre) + '</b>' + (o.oc.ficha ? '<span class="muted">Ver ficha del personaje →</span>' : '') + '</div></div>' : '') +
            '</div>';
        h += '<div class="gx-acts">' +
            '<button class="button gx-acc" id="gx-dar"' + (o.mia ? ' disabled title="No puedes premiar lo tuyo"' : '') + '>🏆 Dar premio</button>' +
            '<button class="button gx-ic' + (o.favorita ? ' gx-press' : '') + '" id="gx-fav" title="' + (o.favorita ? 'Quitar de favoritas' : 'Añadir a favoritas') + '">⭐</button>' +
            '<button class="button gx-ic" id="gx-orig" title="Abrir la imagen original">↗</button>' +
            '<button class="button gx-ic" id="gx-mas-menu" title="Más">⋯</button></div>';
        h += '<div class="gx-box gx-prem"><h4><span>Premios recibidos</span><span class="faint">' + tot + ' en total</span></h4><div class="gx-prem-g">' +
            P.TIPOS.map(function (t) {
                var n = premios[t[0]] || 0;
                return '<div class="gx-prem-p' + (n ? '' : ' gx-zero') + '">' + P.svg(t[0]) + '<b>' + (n ? '×' + n : '—') + '</b>' + esc(t[1]) + '</div>';
            }).join('') + '</div>' +
            (quienes.length ? '<div class="gx-quienes">' + quienes.slice(0, 5).map(function (q) { return avatar(q, 18); }).join('') +
                '<span>' + esc(nombres.join(', ')) + (resto > 0 ? ' y ' + resto + ' más' : '') + '</span></div>' : '') +
            '</div>';
        var coms = o.comentariosLista || [];
        h += '<div class="gx-box gx-com"><h4>Comentarios (' + coms.length + ')</h4><div class="gx-com-lista">' +
            (coms.length ? coms.map(function (c) {
                return '<div class="gx-c">' + avatar(c.autor, 26) + '<div><b>' + esc(c.autor.label) + '</b><small>' + hace(c.ts) + '</small>' +
                    (c.borrable ? '<span class="gx-c-x" data-borrar="' + c.id + '" title="Borrar">✕</span>' : '') +
                    '<p>' + esc(c.texto) + '</p>' +
                    (c.premio ? '<span class="gx-awg">' + P.svg(c.premio) + ' ha dado «' + esc(P.nombre(c.premio)) + '»</span>' : '') + '</div></div>';
            }).join('') : '<div class="faint">Todavía no hay comentarios.</div>') + '</div>' +
            (o.comentarios ? '<div class="gx-cin"><input type="text" id="gx-com-txt" maxlength="1000" placeholder="Escribe un comentario…"><button class="button" id="gx-com-env">Enviar</button></div>'
                : '<div class="faint">Los comentarios están desactivados.</div>') + '</div>';
        $('gx-obra-panel').innerHTML = h;
    }
    function moverMenu(x, y, items) {
        var m = $('gx-menu');
        m.innerHTML = items.map(function (it, i) { return '<div class="gal-ctx-opt' + (it.peligro ? ' gal-ctx-danger' : '') + '" data-i="' + i + '">' + esc(it.txt) + '</div>'; }).join('');
        m._items = items;
        m.style.display = 'block';
        m.style.left = Math.min(x, innerWidth - m.offsetWidth - 4) + 'px';
        m.style.top = Math.min(y, innerHeight - m.offsetHeight - 4) + 'px';
    }
    function despublicar() {
        var box = $('gx-confirmar');
        box.style.display = 'flex';
        $('gx-cf-si').onclick = function () {
            box.style.display = 'none';
            api('despublicar', '', { id: O.id }).then(function () {
                cerrarObra();
                cargarPublicadas();
                cargarResumen();
                if (S.autor) cargarArtista();
                cargarMuro(true);
            }).catch(function (e) { setEstado(e.message, true); });
        };
        $('gx-cf-no').onclick = function () { box.style.display = 'none'; };
    }

    /* ═══ Publicar obra ═══ */
    var pubFile = null;
    function cargarPublicadas() {
        return api('mis-publicadas').then(function (d) {
            Object.keys(S.publicadas).forEach(function (k) { delete S.publicadas[k]; });
            Object.keys(d.publicadas || {}).forEach(function (k) { S.publicadas[k] = d.publicadas[k]; });
            if (window.galPestanaActual() === 'galeria' && window.galDriveOn && typeof renderGrid === 'function') renderGrid();
        }).catch(function () {});
    }
    function imagenesDrive() {
        return (window._files || []).filter(function (f) {
            if (!f.mimeType || f.mimeType.indexOf('image/') !== 0) return false;
            if (typeof isWip === 'function' && isWip(f)) return false;
            if (typeof hasWipTag === 'function' && hasWipTag(f)) return false;
            return true;
        });
    }
    function miniDrive(f) {
        return (window._thumbCache && window._thumbCache.get(f.id)) || ('https://drive.google.com/thumbnail?id=' + encodeURIComponent(f.id) + '&sz=w200');
    }
    function pintarPicker() {
        var pick = $('gx-pub-pick');
        if (!window.galDriveOn) {
            pick.innerHTML = '<div class="gx-pick-msg">Conecta tu Google Drive para elegir una imagen. <button class="button" id="gx-pub-drive">☁ Conectar con Google Drive</button></div>';
            return;
        }
        var fs = imagenesDrive();
        if (!fs.length) { pick.innerHTML = '<div class="gx-pick-msg">No tienes imágenes en «Mi galería». Súbelas allí primero.</div>'; return; }
        pick.innerHTML = fs.map(function (f) {
            var pub = S.publicadas[f.id];
            return '<div class="gx-th' + (pubFile && pubFile.id === f.id ? ' gx-elegida' : '') + (pub ? ' gx-th-pub' : '') + '" data-id="' + esc(f.id) + '" title="' + esc(f.name) + (pub ? ' (ya publicada)' : '') + '">' +
                '<img src="' + esc(miniDrive(f)) + '" loading="lazy" referrerpolicy="no-referrer" alt="">' + (pub ? '<span class="gx-pub">Publicada</span>' : '') + '</div>';
        }).join('');
    }
    function elegirArchivo(f) {
        pubFile = f;
        var t = $('gx-pub-titulo');
        if (f && !t.dataset.tocado) t.value = f.name.replace(/\.[^.]+$/, '').slice(0, 100);
        pintarPicker();
    }
    function abrirPublicar(f) {
        var d = $('gx-pub');
        pubFile = null;
        $('gx-pub-titulo').value = ''; delete $('gx-pub-titulo').dataset.tocado;
        $('gx-pub-desc').value = '';
        $('gx-pub-tags').value = '';
        $('gx-pub-cat').value = 'ilustracion';
        $('gx-pub-vis-todos').checked = true;
        $('gx-pub-discord').checked = true; $('gx-pub-discord').disabled = false;
        $('gx-pub-coms').checked = true;
        $('gx-pub-st').textContent = '';
        d.style.display = 'flex';
        /* Tus OCs para vincular la obra. */
        fetch(ROOT + 'assets/ocs/api.php?action=list', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
            $('gx-pub-oc').innerHTML = '<option value="0">Ninguno</option>' + ((r && r.ocs) || []).map(function (oc) { return '<option value="' + (oc.id | 0) + '">' + esc(oc.nombre) + '</option>'; }).join('');
        }).catch(function () {});
        if (window.galDriveOn && (!window._files || !window._files.length) && typeof listDriveFiles === 'function') {
            $('gx-pub-pick').innerHTML = '<div class="gx-pick-msg">Cargando tus imágenes…</div>';
            listDriveFiles().then(function (fs) { window._files = fs || []; pintarPicker(); }).catch(function (e) {
                $('gx-pub-pick').innerHTML = '<div class="gx-pick-msg">No se pudo cargar el Drive: ' + esc(e.message) + '</div>';
            });
        } else pintarPicker();
        if (f) elegirArchivo(f);
    }
    window.galAbrirPublicar = abrirPublicar;
    function cerrarPublicar() { $('gx-pub').style.display = 'none'; pubFile = null; }

    /* La imagen entera (máx. 2560 px de lado y 8 MB; un GIF que cabe se
       deja tal cual para no perder la animación) y la miniatura del muro
       (600 px de ancho). Las hace el navegador: así el servidor no
       necesita GD ni gasta CPU. */
    function cargarImg(blob) {
        return new Promise(function (ok, ko) {
            var url = URL.createObjectURL(blob), im = new Image();
            im.onload = function () { ok({ im: im, url: url }); };
            im.onerror = function () { URL.revokeObjectURL(url); ko(new Error('No se pudo leer la imagen')); };
            im.src = url;
        });
    }
    function lienzo(im, maxW, maxH, tipo, calidad) {
        var k = Math.min(1, maxW / im.naturalWidth, maxH / im.naturalHeight);
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(im.naturalWidth * k));
        c.height = Math.max(1, Math.round(im.naturalHeight * k));
        c.getContext('2d').drawImage(im, 0, 0, c.width, c.height);
        return new Promise(function (ok) {
            c.toBlob(function (b) {
                if (b && b.type === tipo) return ok(b);
                c.toBlob(function (j) { ok(j); }, 'image/jpeg', calidad);
            }, tipo, calidad);
        });
    }
    function prepararImagen(blob) {
        var MAX = 8 * 1024 * 1024, LADO = 2560;
        return cargarImg(blob).then(function (r) {
            var im = r.im, w = im.naturalWidth, h = im.naturalHeight;
            var tal = /^image\/(jpeg|png|webp|gif)$/.test(blob.type) && blob.size <= MAX && (blob.type === 'image/gif' || (w <= LADO && h <= LADO));
            var entera = tal ? Promise.resolve(blob) : lienzo(im, LADO, LADO, 'image/webp', 0.92);
            return Promise.all([entera, lienzo(im, 600, 6000, 'image/webp', 0.85)]).then(function (bs) {
                URL.revokeObjectURL(r.url);
                if (!bs[0] || bs[0].size > MAX) throw new Error('La imagen es demasiado grande');
                return { entera: bs[0], mini: bs[1] };
            });
        });
    }
    function publicar() {
        var st = $('gx-pub-st'), btn = $('gx-pub-ok');
        st.classList.remove('gx-err');
        if (!pubFile) { st.textContent = 'Elige una imagen de tu Drive.'; st.classList.add('gx-err'); return; }
        var titulo = $('gx-pub-titulo').value.trim();
        if (!titulo) { st.textContent = 'Ponle un título.'; st.classList.add('gx-err'); return; }
        var f = pubFile;
        var vis = $('gx-pub-vis-amigos').checked ? 'amigos' : 'todos';
        var discord = $('gx-pub-discord').checked && vis === 'todos';
        btn.disabled = true;
        st.textContent = 'Descargando la imagen del Drive…';
        downloadDriveBlob(f.id, f.mimeType).then(function (blob) {
            st.textContent = 'Preparando la imagen…';
            return prepararImagen(blob);
        }).then(function (im) {
            st.textContent = 'Publicando…';
            var fd = new FormData();
            var ext = function (b) { return ({ 'image/png': 'png', 'image/gif': 'gif', 'image/webp': 'webp' })[b.type] || 'jpg'; };
            fd.append('imagen', im.entera, 'obra.' + ext(im.entera));
            fd.append('mini', im.mini, 'mini.' + ext(im.mini));
            fd.append('titulo', titulo);
            fd.append('descripcion', $('gx-pub-desc').value);
            fd.append('categoria', $('gx-pub-cat').value);
            fd.append('etiquetas', $('gx-pub-tags').value);
            fd.append('oc_id', $('gx-pub-oc').value || '0');
            fd.append('visibilidad', vis);
            fd.append('comentarios', $('gx-pub-coms').checked ? '1' : '0');
            fd.append('drive_id', f.id);
            return api('publicar', '', fd);
        }).then(function (d) {
            S.publicadas[f.id] = d.id;
            cerrarPublicar();
            setEstado('¡Obra publicada!');
            if (discord) avisarDiscord(d.imagen, titulo, $('gx-pub-desc').value);
            cargarResumen();
            /* Desde mi perfil de artista me quedo en él; si no, a Recientes. */
            if (S.autor && S.art && S.art.mio) { S.modo = 'recientes'; cargarArtista(); cargarMuro(true); }
            else elegirModo('recientes');
            if (typeof renderGrid === 'function' && window.galPestanaActual() === 'galeria') renderGrid();
        }).catch(function (e) {
            st.textContent = e.message; st.classList.add('gx-err');
        }).then(function () { btn.disabled = false; });
    }
    /* "Avisar también en Discord": lo mismo que publicaba antes la
       galería (webhook de Melon Hub), con la imagen ya copiada aquí. */
    function avisarDiscord(ruta, titulo, desc) {
        var url = new URL(ROOT + ruta, location.href).href;
        fetch(ROOT + 'assets/profile/api.php?action=discord-publish', {
            method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ image_url: url, caption: titulo + (desc ? '\n' + desc : '') })
        }).then(function (r) { return r.json(); }).then(function (d) {
            if (d && d.error) {
                setEstado(d.code === 'needsDiscordLink'
                    ? 'Obra publicada. Para avisar en Discord vincula tu cuenta (botón Discord de «Mi galería»).'
                    : 'Obra publicada, pero no se pudo avisar en Discord: ' + d.error, true);
            }
        }).catch(function () {});
    }

    /* ═══ Eventos ═══ */
    function enlazar() {
        $('gx-descubrir').addEventListener('click', function (e) { var it = e.target.closest('[data-modo]'); if (it) elegirModo(it.dataset.modo); });
        $('gx-seg').addEventListener('click', function (e) { var b = e.target.closest('[data-modo]'); if (b) elegirModo(b.dataset.modo); });
        $('gx-cats').addEventListener('click', function (e) {
            var c = e.target.closest('[data-cat]'); if (!c) return;
            salirArtista(true);
            S.cat = c.dataset.cat; pintarLateral(); cargarMuro(true);
        });
        $('gx-top').addEventListener('click', function (e) {
            var t = e.target.closest('[data-autor]'); if (!t) return;
            abrirArtista({ key: t.dataset.autor, label: t.dataset.label });
        });
        $('gx-mi-perfil').addEventListener('click', function () {
            var yo = S.resumen && S.resumen.yo;
            if (yo) abrirArtista({ key: yo, label: '' });
        });
        var tq = null;
        $('gx-buscar').addEventListener('input', function () {
            var v = this.value;
            clearTimeout(tq); tq = setTimeout(function () { salirArtista(true); S.q = v.trim(); cargarMuro(true); }, 300);
        });
        $('gx-premio').addEventListener('change', function () { S.premio = this.value; cargarMuro(true); });
        $('gx-recargar').addEventListener('click', function () { cargarResumen(); cargarMuro(true); });
        $('gx-publicar').addEventListener('click', function () { abrirPublicar(null); });
        $('gx-grid').addEventListener('click', function (e) {
            if (e.target.closest('#gx-mas')) { S.pag++; cargarMuro(false); return; }
            var by = e.target.closest('.gx-by[data-autor]');
            if (by) { abrirArtista({ key: by.dataset.autor, label: by.dataset.label }); return; }
            var c = e.target.closest('.gx-card'); if (c) abrirObra(+c.dataset.id);
        });

        /* Perfil de artista */
        $('gx-art-volver').addEventListener('click', function () { salirArtista(true); cargarMuro(true); });
        $('gx-art-recargar').addEventListener('click', function () { cargarResumen(); cargarArtista(); cargarMuro(true); });
        $('gx-art-publicar').addEventListener('click', function () { abrirPublicar(null); });
        $('gx-art').addEventListener('click', function (e) {
            var t = e.target;
            if (t.closest('#gx-art-perfil')) {
                try { if (window.parent && window.parent.openProfileAtUser) window.parent.openProfileAtUser(S.autor.key); } catch (_) {}
            } else if (t.closest('[data-obra]')) {
                abrirObra(+t.closest('[data-obra]').dataset.obra);
            } else if (t.closest('[data-orden]')) {
                S.modo = t.closest('[data-orden]').dataset.orden; pintarArtista(); cargarMuro(true);
            } else if (t.closest('[data-art-cat]')) {
                S.cat = t.closest('[data-art-cat]').dataset.artCat; pintarArtista(); cargarMuro(true);
            }
        });
        $('gx-art').addEventListener('change', function (e) {
            if (e.target.id === 'gx-art-premio') { S.premio = e.target.value; cargarMuro(true); }
        });

        /* Ventana de la obra */
        $('gx-obra-x').addEventListener('click', cerrarObra);
        $('gx-obra-ant').addEventListener('click', function () { if (O && O.anterior) abrirObra(O.anterior); });
        $('gx-obra-sig').addEventListener('click', function () { if (O && O.siguiente) abrirObra(O.siguiente); });
        $('gx-zoom-menos').addEventListener('click', function () { if (!O) return; zoom = Math.max(0.1, (zoom || ajusteActual()) / 1.25); pintarZoom(); });
        $('gx-zoom-mas').addEventListener('click', function () { if (!O) return; zoom = Math.min(8, (zoom || ajusteActual()) * 1.25); pintarZoom(); });
        $('gx-zoom-pct').addEventListener('click', function () { if (!O) return; zoom = zoom === 0 ? 1 : 0; pintarZoom(); });
        $('gx-zoom-ajustar').addEventListener('click', function () { zoom = 0; pintarZoom(); });
        $('gx-obra-panel').addEventListener('click', function (e) {
            if (!O) return;
            var t = e.target;
            if (t.closest('#gx-dar')) {
                P.abrir({
                    objetivo: 'obra', id: O.id, paraLabel: O.autor.label, titulo: O.titulo,
                    subtitulo: 'de ' + O.autor.label + ' · ' + P.total(O.premios) + ' premios', mini: ROOT + O.mini,
                    mios: O.misPremios,
                    onDado: function () { abrirObra(O.id); cargarResumen(); if (S.autor) cargarArtista(); cargarMuro(true); }
                });
            } else if (t.closest('#gx-fav')) {
                api('favorito', '', { id: O.id }).then(function (d) {
                    O.favorita = d.favorita;
                    var b = $('gx-fav'); b.classList.toggle('gx-press', d.favorita);
                    b.title = d.favorita ? 'Quitar de favoritas' : 'Añadir a favoritas';
                    cargarResumen();
                    if (S.modo === 'favoritas') cargarMuro(true);
                }).catch(function (er) { setEstado(er.message, true); });
            } else if (t.closest('#gx-orig')) {
                window.open(ROOT + O.imagen, '_blank');
            } else if (t.closest('#gx-mas-menu')) {
                var r = t.closest('#gx-mas-menu').getBoundingClientRect();
                var items = [{ txt: '🔗 Copiar enlace de la imagen', fn: function () {
                    var u = new URL(ROOT + O.imagen, location.href).href;
                    if (navigator.clipboard) navigator.clipboard.writeText(u).then(function () { setEstado('Enlace copiado.'); });
                } }];
                if (O.mia) items.push({ txt: 'Despublicar', peligro: true, fn: despublicar });
                moverMenu(r.left, r.bottom + 2, items);
                e.stopPropagation();
            } else if (t.closest('.gx-autor-link')) {
                var au = O.autor;
                cerrarObra();
                mostrarPestana('explorar');
                abrirArtista(au);
            } else if (t.closest('#gx-ver-perfil')) {
                var key = O.autor.key;
                try { if (window.parent && window.parent.openProfileAtUser) window.parent.openProfileAtUser(key); } catch (_) {}
            } else if (t.closest('#gx-oc') && O.oc && O.oc.ficha) {
                cerrarObra();
                mostrarPestana('ocs');
                if (window.__ocsAbrirFicha) window.__ocsAbrirFicha(O.oc.id);
            } else if (t.closest('[data-tag]')) {
                var tag = t.closest('[data-tag]').dataset.tag;
                cerrarObra();
                salirArtista(true);
                $('gx-buscar').value = '#' + tag; S.q = tag; cargarMuro(true);
            } else if (t.closest('#gx-com-env')) {
                enviarComentario();
            } else if (t.closest('[data-borrar]')) {
                api('borrar-comentario', '', { id: +t.closest('[data-borrar]').dataset.borrar }).then(function () { abrirObra(O.id); })
                    .catch(function (er) { setEstado(er.message, true); });
            }
        });
        $('gx-obra-panel').addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.id === 'gx-com-txt') enviarComentario(); });
        $('gx-menu').addEventListener('click', function (e) {
            var o = e.target.closest('[data-i]'); if (!o) return;
            var it = this._items[+o.dataset.i];
            this.style.display = 'none';
            if (it && it.fn) it.fn();
        });
        document.addEventListener('click', function (e) { if (!e.target.closest('#gx-menu')) $('gx-menu').style.display = 'none'; });

        /* Publicar */
        $('gx-pub-x').addEventListener('click', cerrarPublicar);
        $('gx-pub-no').addEventListener('click', cerrarPublicar);
        $('gx-pub-ok').addEventListener('click', publicar);
        $('gx-pub-titulo').addEventListener('input', function () { this.dataset.tocado = '1'; });
        $('gx-pub-pick').addEventListener('click', function (e) {
            if (e.target.closest('#gx-pub-drive')) { ensureDriveAuth(function () {}); return; }
            var th = e.target.closest('.gx-th');
            if (!th || th.classList.contains('gx-th-pub')) return;
            var f = (window._files || []).find(function (x) { return x.id === th.dataset.id; });
            if (f) elegirArchivo(f);
        });
        /* Las de "solo amigos" no se anuncian en Discord (allí las vería todo el servidor). */
        ['gx-pub-vis-todos', 'gx-pub-vis-amigos'].forEach(function (id) {
            $(id).addEventListener('change', function () {
                var am = $('gx-pub-vis-amigos').checked;
                $('gx-pub-discord').disabled = am;
                if (am) $('gx-pub-discord').checked = false;
            });
        });
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if ($('gx-menu').style.display === 'block') { $('gx-menu').style.display = 'none'; return; }
            if ($('gx-confirmar').style.display === 'flex') { $('gx-confirmar').style.display = 'none'; return; }
            if ($('gx-pub').style.display === 'flex') { cerrarPublicar(); return; }
            if ($('gx-obra').style.display === 'flex') cerrarObra();
        });
        /* El escritorio pide abrir una obra (aviso de un premio). */
        window.addEventListener('message', function (e) {
            if (e.origin !== location.origin || !e.data || e.data.type !== 'galeria-open-obra') return;
            mostrarPestana('explorar');
            abrirObra(+e.data.id);
        });
    }
    function ajusteActual() {
        var img = $('gx-obra-pic').querySelector('img');
        return img && O && O.ancho ? img.clientWidth / O.ancho : 1;
    }
    function enviarComentario() {
        var inp = $('gx-com-txt');
        var t = inp ? inp.value.trim() : '';
        if (!t || !O) return;
        inp.disabled = true;
        api('comentar', '', { id: O.id, texto: t }).then(function () { abrirObra(O.id); })
            .catch(function (e) { setEstado(e.message, true); inp.disabled = false; });
    }

    /* Al conectar el Drive (showConnected): la marca "Publicada" y el
       selector de "Publicar obra". */
    window.galDriveCambio = function () {
        if (window.galDriveOn) cargarPublicadas();
        if ($('gx-pub').style.display === 'flex') pintarPicker();
    };
    window.galTrasListarDrive = function () { if ($('gx-pub').style.display === 'flex') pintarPicker(); };

    enlazar();
    pintarLateral();
    cargarResumen();
    var obraUrl = +(new URLSearchParams(location.search).get('obra') || 0);
    mostrarPestana('explorar');
    if (obraUrl) abrirObra(obraUrl);
})();
