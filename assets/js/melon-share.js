/* ──────────────────────────────────────────────────────────────────────
   "🔗 Compartir…" de una canción (PC y móvil)
   ──────────────────────────────────────────────────────────────────────
   melonCompartirCancion(track, opts) abre un panel que sube desde abajo
   (en el PC, dentro de la ventana desde la que se pidió; en el móvil,
   pegado abajo de la pantalla) con:
     - la vista previa de la historia que se va a generar,
     - la canción, el enlace (enlace.php?cancion=…) y la casilla
       "Empezar en m:ss" si es la que suena (el enlace lleva &t=),
     - los destinos: Copiar enlace, Instagram, WhatsApp, Telegram, X,
       Discord… (los del PC y los del móvil son distintos).
   track: { videoId, title, artist, duration }
   opts:  { desde: segundo por el que va si es la que suena (o null),
            duracion: duración si se sabe, movil: true en el móvil }

   La historia es un vídeo vertical de 15 s (720×1280) que se graba aquí
   mismo: canvas + MediaRecorder (y aplanarMp4). Fondo de color plano
   (el predominante de la portada, como Spotify) y la
   tarjeta de la canción con los colores del tema de quien comparte
   (variables --win-bg, --titlebar-*, --accent…), la barra avanzando y la
   canción sonando. El audio:
     - con "Empezar en" marcado y en la app de escritorio (0.3.12,
       melonDesktop.audioClip): los 15 s que siguen a ese segundo, del
       audio de verdad (yt-dlp, como Descargar);
     - si no (web, móvil, app vieja, o falla): los primeros 15 s del
       fragmento de prueba de Deezer / iTunes (music api share-preview);
     - sin fragmento: vídeo sin sonido.
   El audio de YouTube no se puede leer desde la web ni desde el servidor
   (decidido así el 1/12/2026: opción 1).

   Mandar el vídeo a una app en el móvil: en la APK 1.11 con el plugin
   nativo MelonShare (el WebView no tiene navigator.share); en el
   navegador, navigator.share con el archivo. En el PC, Instagram no deja
   publicar historias: el botón descarga el vídeo.
   ────────────────────────────────────────────────────────────────────── */
(function () {
    'use strict';
    var me = document.currentScript && document.currentScript.src;
    var ROOT = me ? new URL('../../', me).href : new URL('./', location.href).href;
    var API = ROOT + 'assets/music/api.php';
    var DUR = 15;              /* segundos del vídeo */
    var VW = 720, VH = 1280;   /* tamaño del vídeo */

    /* Ventana desde la que se ha abierto el menú (el panel sube dentro de
       ella). Los menús se pintan fuera de la ventana, así que se guarda
       la del último clic que no fue en un menú. */
    var ultimaVentana = null;
    function apuntaVentana(e) {
        var t = e.target;
        if (!t || !t.closest) return;
        if (t.closest('[class*="menu"], [id*="menu"], .msh')) return;
        ultimaVentana = t.closest('.window');
    }
    document.addEventListener('pointerdown', apuntaVentana, true);
    document.addEventListener('contextmenu', apuntaVentana, true);

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function mmss(s) {
        s = Math.max(0, Math.floor(s || 0));
        return Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    }
    /* En un iframe sin melonAviso (el Wrapped), el de la página de fuera. */
    function aviso(msg) {
        var f = window.melonAviso;
        if (!f) { try { f = window.top.melonAviso; } catch (_) {} }
        if (f) f(msg);
    }

    /* Capacitor de la app de Android (también desde las apps en iframe). */
    /* El de la ventana de arriba (mobile.php): en las apps en iframe
       (musica-mobile.php) puede haber un window.Capacitor a medias, sin
       puente, que no ve los plugins. */
    function cap() {
        var cands = [];
        try { cands.push(window.top.Capacitor); } catch (_) {}
        try { cands.push(window.parent.Capacitor); } catch (_) {}
        cands.push(window.Capacitor);
        for (var i = 0; i < cands.length; i++) if (cands[i] && cands[i].nativePromise) return cands[i];
        return null;
    }
    function hayPluginShare() {
        var c = cap();
        if (!c) return false;
        try { if (c.isPluginAvailable) return !!c.isPluginAvailable('MelonShare'); } catch (_) {}
        return !!(c.PluginHeaders && c.PluginHeaders.some(function (p) { return p.name === 'MelonShare'; }));
    }
    function enApp() { return !!cap(); }

    /* ── Colores y fuente del tema ── */
    function tema() {
        var cs = getComputedStyle(document.body);
        var v = function (n, d) { var x = cs.getPropertyValue(n).trim(); return x || d; };
        return {
            winBg: v('--win-bg', '#c0c0c0'), btnBg: v('--btn-bg', '#c0c0c0'),
            text: v('--text', '#000'), muted: v('--text-muted', '#666'), input: v('--input-bg', '#fff'),
            l1: v('--bezel-light-1', '#fff'), l2: v('--bezel-light-2', '#dfdfdf'),
            d1: v('--bezel-dark-1', '#0a0a0a'), d2: v('--bezel-dark-2', '#808080'),
            tb1: v('--titlebar-start', '#000080'), tb2: v('--titlebar-end', '#1084d0'), tbText: v('--titlebar-text', '#fff'),
            accent: v('--accent', '#000080'),
            font: cs.fontFamily || 'ms_sans_serif, Tahoma, sans-serif'
        };
    }

    /* ── Portada (por la API: el canvas no puede grabar imágenes de otra web) ── */
    function cargarImg(url) {
        return fetch(API + '?action=share-img&url=' + encodeURIComponent(url), { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('img'); return r.blob(); })
            .then(function (b) { return createImageBitmap(b); });
    }
    function portada(track) {
        var yt = function () {
            /* Miniatura de YouTube: la parte con imagen (sin las franjas
               negras) y de ahí el cuadrado del centro. */
            var base = 'https://i.ytimg.com/vi/' + encodeURIComponent(track.videoId) + '/';
            return cargarImg(base + 'sddefault.jpg').catch(function () { return cargarImg(base + 'hqdefault.jpg'); })
                .then(function (img) { var lado = Math.min(img.width, img.height * 0.75); return { img: img, sx: (img.width - lado) / 2, sy: (img.height - lado) / 2, lado: lado }; });
        };
        return fetch(API + '?action=song-info&id=' + encodeURIComponent(track.videoId), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.duration && !track.duration) track.duration = d.duration;
                if (!d || !d.cover) return yt();
                return cargarImg(d.cover).then(function (img) {
                    var lado = Math.min(img.width, img.height);
                    return { img: img, sx: (img.width - lado) / 2, sy: (img.height - lado) / 2, lado: lado };
                }, yt);
            }, yt)
            .catch(function () { return null; });
    }
    var logo = null;
    function cargarLogo() {
        if (logo) return logo;
        logo = fetch(ROOT + 'icon.png').then(function (r) { return r.blob(); }).then(createImageBitmap).catch(function () { return null; });
        return logo;
    }

    /* ── Dibujo de la historia (un fotograma) ──
       Medidas en "puntos" de la maqueta (pantalla de 318 de ancho) × K. */
    var K = VW / 318;
    function bisel(ctx, x, y, w, h, c, hundido, grosor) {
        var a1 = hundido ? c.d2 : c.l1, a2 = hundido ? c.d1 : c.l2;
        var b1 = hundido ? c.l1 : c.d1, b2 = hundido ? c.l2 : c.d2;
        var p = Math.max(1, Math.round(K * (grosor || 1)));
        ctx.fillStyle = b1; ctx.fillRect(x, y + h - p, w, p); ctx.fillRect(x + w - p, y, p, h);
        ctx.fillStyle = a1; ctx.fillRect(x, y, w - p, p); ctx.fillRect(x, y, p, h - p);
        ctx.fillStyle = b2; ctx.fillRect(x + p, y + h - 2 * p, w - 2 * p, p); ctx.fillRect(x + w - 2 * p, y + p, p, h - 2 * p);
        ctx.fillStyle = a2; ctx.fillRect(x + p, y + p, w - 3 * p, p); ctx.fillRect(x + p, y + p, p, h - 3 * p);
    }
    function texto(ctx, s, x, y, size, color, peso, alinear, font, maxW) {
        ctx.font = (peso || '') + ' ' + Math.round(size * K) + 'px ' + font;
        ctx.fillStyle = color;
        ctx.textAlign = alinear || 'left';
        ctx.textBaseline = 'alphabetic';
        if (maxW) {
            var t = String(s);
            if (ctx.measureText(t).width > maxW) {
                while (t.length > 1 && ctx.measureText(t + '…').width > maxW) t = t.slice(0, -1);
                t += '…';
            }
            s = t;
        }
        ctx.fillText(s, x, y);
    }
    /* Color predominante de la portada (como el fondo de Spotify): la
       portada en 48×48 y los colores agrupados (4 bits por canal). Cuentan
       el doble los píxeles del borde (las 4 filas/columnas de fuera), y los
       colores vivos tienen algo de ventaja. Se devuelve la media real del
       grupo ganador.
       Blancos, negros y grises (neutro()) van aparte y solo ganan si de
       verdad mandan en la portada (pedido 2/12, como Spotify): la mitad o
       más de toda la portada, o el 60 % o más del borde. Si no, gana el
       color, aunque haya poco (una portada verde oscuro con letras y
       detalles blancos da fondo verde). Los oscuros o claros CON color
       (verde oscuro, granate, marino, pastel) no son neutros.
       Antes (1/12): nunca negro; quitado al pedir esto. */
    var BORDE_PX = 4, NEUTRO_TODO = 0.5, NEUTRO_BORDE = 0.6;
    function neutro(r, g, b) {
        var mx = Math.max(r, g, b), mn = Math.min(r, g, b);
        var sat = mx ? (mx - mn) / mx : 0;
        if (mx < 36 || (mx < 50 && sat < 0.6)) return true;   /* negro y casi negro */
        if (mx < 100 && sat < 0.35) return true;     /* gris muy oscuro */
        if (mn > 225) return true;                   /* blanco y casi blanco */
        if (sat < 0.15) return true;                 /* grises */
        return false;
    }
    function colorPredominante(cov, acento) {
        if (!cov) return acento;
        var n = 48, cv = document.createElement('canvas');
        cv.width = cv.height = n;
        var x = cv.getContext('2d', { willReadFrequently: true });
        x.drawImage(cov.img, cov.sx, cov.sy, cov.lado, cov.lado, 0, 0, n, n);
        var px = x.getImageData(0, 0, n, n).data;
        var color = {}, neutros = {}, total = 0, borde = 0;
        for (var i = 0; i < px.length; i += 4) {
            var r = px[i], g = px[i + 1], b = px[i + 2];
            var p = i / 4, fx = p % n, fy = (p - fx) / n;
            var enBorde = fx < BORDE_PX || fy < BORDE_PX || fx >= n - BORDE_PX || fy >= n - BORDE_PX;
            total++; if (enBorde) borde++;
            var gr;
            if (neutro(r, g, b)) {
                /* Neutros por brillo (8 escalones): todo el blanco roto junto. */
                var k = Math.max(r, g, b) >> 5;
                gr = neutros[k] || (neutros[k] = { p: 0, todo: 0, borde: 0, r: 0, g: 0, b: 0, n: 0 });
                gr.todo++; if (enBorde) gr.borde++;
            } else {
                var mx = Math.max(r, g, b), mn = Math.min(r, g, b);
                var sat = (mx - mn) / mx;
                var kc = (r >> 4) + ',' + (g >> 4) + ',' + (b >> 4);
                gr = color[kc] || (color[kc] = { p: 0, r: 0, g: 0, b: 0, n: 0 });
                gr.p += (1 + 1.5 * sat) * (enBorde ? 2 : 1);
            }
            gr.r += r; gr.g += g; gr.b += b; gr.n++;
        }
        var media = function (m) {
            return 'rgb(' + Math.round(m.r / m.n) + ',' + Math.round(m.g / m.n) + ',' + Math.round(m.b / m.n) + ')';
        };
        var mejorNeutro = null, mejorColor = null;
        Object.keys(neutros).forEach(function (k) {
            var m = neutros[k];
            m.p = Math.max(m.todo / total / NEUTRO_TODO, m.borde / borde / NEUTRO_BORDE);
            if (!mejorNeutro || m.p > mejorNeutro.p) mejorNeutro = m;
        });
        Object.keys(color).forEach(function (k) { if (!mejorColor || color[k].p > mejorColor.p) mejorColor = color[k]; });
        /* m.p >= 1: llega a la mitad de la portada o al 60 % del borde. */
        if (mejorNeutro && (mejorNeutro.p >= 1 || !mejorColor)) return media(mejorNeutro);
        return mejorColor ? media(mejorColor) : acento;
    }
    /* Fondo: color plano, el predominante de la portada (una vez). Antes
       era la portada difuminada (cambiado el 1/12, pedido). */
    function fondo(cov, c) {
        var cv = document.createElement('canvas');
        cv.width = VW; cv.height = VH;
        var ctx = cv.getContext('2d');
        ctx.fillStyle = colorPredominante(cov, c.accent);
        ctx.fillRect(0, 0, VW, VH);
        return cv;
    }
    /* t: segundos desde el principio del vídeo (0…15). La tarjeta es fija
       (sin barra, tiempos ni ecualizador: quitados el 1/12, pedido); se
       sigue pintando cada fotograma para que el vídeo tenga imagen. */
    function fotograma(ctx, d, t) {
        var c = d.c, f = d.c.font;
        ctx.drawImage(d.fondo, 0, 0);
        var x = Math.round(38 * K), w = VW - 2 * x;
        var pad = 9 * K, inW = w - 2 * 3 * K - 2 * pad;
        var alto = 3 * K + 22 * K + pad + inW + 7 * K + 34 * K + 7 * K + 16 * K + pad + 3 * K;
        var y = Math.round((VH - alto) / 2 - 10 * K);
        /* Ventana */
        ctx.fillStyle = c.winBg; ctx.fillRect(x, y, w, alto);
        ctx.save(); ctx.shadowColor = 'rgba(0,0,0,.5)'; ctx.shadowBlur = 40 * K; ctx.shadowOffsetY = 18 * K;
        ctx.fillRect(x, y, w, alto); ctx.restore();
        bisel(ctx, x, y, w, alto, c, false);
        /* Barra de título */
        var tx = x + 3 * K, ty = y + 3 * K, tw = w - 6 * K, th = 22 * K;
        var g = ctx.createLinearGradient(tx, 0, tx + tw, 0);
        g.addColorStop(0, c.tb1); g.addColorStop(1, c.tb2);
        ctx.fillStyle = g; ctx.fillRect(tx, ty, tw, th);
        texto(ctx, '♪ Melon Hub', tx + 5 * K, ty + 15 * K, 11, c.tbText, 'bold', 'left', f);
        /* Portada */
        var cx = x + 3 * K + pad, cy = ty + th + pad;
        /* Marco hundido de Win98, el doble de grueso que el de la ventana
           (pedido 1/12: "más notorio"); la portada va dentro. */
        var mg = 2 * Math.max(1, Math.round(K * 2));
        bisel(ctx, cx, cy, inW, inW, c, true, 2);
        if (d.cov) ctx.drawImage(d.cov.img, d.cov.sx, d.cov.sy, d.cov.lado, d.cov.lado, cx + mg, cy + mg, inW - 2 * mg, inW - 2 * mg);
        else { ctx.fillStyle = c.d2; ctx.fillRect(cx + mg, cy + mg, inW - 2 * mg, inW - 2 * mg); }
        var yy = cy + inW + 7 * K;
        texto(ctx, d.title || 'Canción', cx, yy + 15 * K, 15, c.text, 'bold', 'left', f, inW);
        texto(ctx, d.artist || '', cx, yy + 31 * K, 11, c.muted, '', 'left', f, inW);
        yy += 34 * K + 7 * K;
        if (d.logo) {
            ctx.imageSmoothingEnabled = false;
            ctx.drawImage(d.logo, cx, yy, 16 * K, 16 * K);
            ctx.imageSmoothingEnabled = true;
        }
        var mx = cx + (d.logo ? 21 * K : 0);
        texto(ctx, 'Melon Hub', mx, yy + 12 * K, 11, c.text, 'bold', 'left', f);
        /* La web a la derecha, sin pisar "Melon Hub": si no cabe se achica
           y, como mucho, se corta. */
        var fin = mx + ctx.measureText('Melon Hub').width + 10 * K;
        var hueco = cx + inW - fin, web = location.host.replace(/^www\./, ''), tam = 10;
        ctx.font = Math.round(tam * K) + 'px ' + f;
        while (tam > 7 && ctx.measureText(web).width > hueco) { tam -= 0.5; ctx.font = Math.round(tam * K) + 'px ' + f; }
        if (hueco > 20 * K) texto(ctx, web, cx + inW, yy + 12 * K, tam, c.muted, '', 'right', f, hueco);
    }

    /* ── Audio del vídeo ── */
    function trozo(ac, buf, desde) {
        var sr = buf.sampleRate, n = Math.round(DUR * sr);
        var out = ac.createBuffer(buf.numberOfChannels, n, sr);
        var ini = Math.max(0, Math.min(Math.round(desde * sr), buf.length - 1));
        for (var ch = 0; ch < buf.numberOfChannels; ch++) {
            var src = buf.getChannelData(ch).subarray(ini, Math.min(buf.length, ini + n));
            var dst = out.getChannelData(ch);
            dst.set(src);
            /* Entra y sale en medio segundo, sin cortes secos. */
            var fade = Math.min(Math.round(sr * 0.5), src.length >> 1);
            for (var i = 0; i < fade; i++) { var g = i / fade; dst[i] *= g; dst[src.length - 1 - i] *= g; }
        }
        return out;
    }
    function decodificar(ac, ab) {
        return new Promise(function (ok, mal) { ac.decodeAudioData(ab, ok, mal); });
    }
    function audioDePrueba(ac, d) {
        return fetch(API + '?action=share-preview&id=' + encodeURIComponent(d.videoId) +
                     '&title=' + encodeURIComponent(d.title || '') + '&artist=' + encodeURIComponent(d.artist || ''),
                     { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('sin fragmento'); return r.arrayBuffer(); })
            .then(function (ab) { return decodificar(ac, ab); })
            .then(function (b) { return { buf: trozo(ac, b, 0), real: false }; });
    }
    function audioPara(ac, d) {
        var md = window.melonDesktop;
        if (d.desdeMarcado && md && md.audioClip) {
            return md.audioClip(d.videoId).then(function (r) {
                if (!r || !r.ok || !r.data) throw new Error((r && r.error) || 'audio');
                var u8 = r.data;
                return decodificar(ac, u8.buffer.slice(u8.byteOffset, u8.byteOffset + u8.byteLength));
            }).then(function (b) {
                return { buf: trozo(ac, b, d.inicio), real: true };
            }).catch(function () {
                /* Si no se puede bajar, el de prueba (y la tarjeta desde 0). */
                d.inicio = 0;
                return audioDePrueba(ac, d);
            });
        }
        return audioDePrueba(ac, d);
    }

    /* ── MP4 fragmentado → MP4 normal ──
       MediaRecorder graba el MP4 en trozos (moof + mdat, uno por fotograma
       clave, ~3 s) con el índice vacío. Chrome lo reproduce entero, pero
       Instagram se quedaba con el primer trozo (historias de 3 s). Aquí se
       reescribe como un MP4 de toda la vida: moov delante con las tablas
       completas (stts, ctts, stss, stsz, stsc, stco) y un solo mdat con las
       muestras en el mismo orden. Devuelve null si no es fragmentado. */
    function aplanarMp4(ab) {
        var u8 = new Uint8Array(ab), dv = new DataView(ab);
        function tipo(p) { return String.fromCharCode(u8[p], u8[p + 1], u8[p + 2], u8[p + 3]); }
        function cajas(s, e) {
            var out = [], p = s;
            while (p + 8 <= e) {
                var sz = dv.getUint32(p), h = 8;
                if (sz === 1) { sz = Number(dv.getBigUint64(p + 8)); h = 16; } else if (sz === 0) sz = e - p;
                if (sz < h || p + sz > e) break;
                out.push({ t: tipo(p + 4), s: p, e: p + sz, h: h });
                p += sz;
            }
            return out;
        }
        function hijos(b) { return cajas(b.s + b.h, b.e); }
        function hijo(b, t) { return hijos(b).filter(function (x) { return x.t === t; })[0]; }
        function copia(b) { return u8.slice(b.s, b.e); }
        function caja(t, partes) {
            var n = 8; partes.forEach(function (x) { n += x.length; });
            var out = new Uint8Array(n), v = new DataView(out.buffer);
            v.setUint32(0, n);
            for (var i = 0; i < 4; i++) out[4 + i] = t.charCodeAt(i);
            var p = 8; partes.forEach(function (x) { out.set(x, p); p += x.length; });
            return out;
        }
        function u32s(arr) {   /* enteros de 32 bits seguidos (con signo o sin él) */
            var out = new Uint8Array(arr.length * 4), v = new DataView(out.buffer);
            arr.forEach(function (x, i) { v.setUint32(i * 4, x >>> 0); });
            return out;
        }
        function full(t, ver, flags, cuerpo) { return caja(t, [u32s([((ver & 255) << 24) | (flags & 0xffffff)])].concat(cuerpo)); }

        var top = cajas(0, u8.length);
        var moov = top.filter(function (x) { return x.t === 'moov'; })[0];
        var moofs = top.filter(function (x) { return x.t === 'moof'; });
        if (!moov || !moofs.length) return null;

        var trex = {};
        var mvex = hijo(moov, 'mvex');
        if (mvex) hijos(mvex).forEach(function (x) {
            if (x.t !== 'trex') return;
            var p = x.s + 12;
            trex[dv.getUint32(p)] = { dur: dv.getUint32(p + 8), size: dv.getUint32(p + 12), flags: dv.getUint32(p + 16) };
        });
        var pistas = {}, orden = [];
        hijos(moov).forEach(function (x) {
            if (x.t !== 'trak') return;
            var tk = hijo(x, 'tkhd'), v = u8[tk.s + 8];
            var id = dv.getUint32(tk.s + 12 + (v ? 16 : 8));
            var mdia = hijo(x, 'mdia'), hd = hijo(mdia, 'hdlr');
            pistas[id] = { trak: x, id: id, video: tipo(hd.s + 16) === 'vide', m: [], trozos: [] };
            orden.push(id);
        });

        var todos = [];   /* trozos de datos de todas las pistas, en orden */
        moofs.forEach(function (moof) {
            var siguiente = moof.s;
            hijos(moof).forEach(function (traf) {
                if (traf.t !== 'traf') return;
                var tf = hijo(traf, 'tfhd'), fl = dv.getUint32(tf.s + 8) & 0xffffff, id = dv.getUint32(tf.s + 12), p = tf.s + 16;
                var pista = pistas[id], def = trex[id] || { dur: 0, size: 0, flags: 0 };
                if (!pista) return;
                var base = moof.s;
                if (fl & 1) { base = Number(dv.getBigUint64(p)); p += 8; }
                else if (!(fl & 0x20000)) base = siguiente;
                if (fl & 2) p += 4;
                var dDur = def.dur, dSize = def.size, dFl = def.flags;
                if (fl & 8) { dDur = dv.getUint32(p); p += 4; }
                if (fl & 0x10) { dSize = dv.getUint32(p); p += 4; }
                if (fl & 0x20) { dFl = dv.getUint32(p); p += 4; }
                var pos = base;
                hijos(traf).forEach(function (tr) {
                    if (tr.t !== 'trun') return;
                    var ver = u8[tr.s + 8], f = dv.getUint32(tr.s + 8) & 0xffffff, n = dv.getUint32(tr.s + 12), q = tr.s + 16;
                    if (f & 1) { pos = base + dv.getInt32(q); q += 4; }
                    var primero = null;
                    if (f & 4) { primero = dv.getUint32(q); q += 4; }
                    var ini = pos, cuantas = 0;
                    for (var i = 0; i < n; i++) {
                        var mu = { dur: dDur, size: dSize, flags: (i === 0 && primero !== null) ? primero : dFl, cto: 0 };
                        if (f & 0x100) { mu.dur = dv.getUint32(q); q += 4; }
                        if (f & 0x200) { mu.size = dv.getUint32(q); q += 4; }
                        if (f & 0x400) { var ff = dv.getUint32(q); q += 4; if (!(i === 0 && primero !== null)) mu.flags = ff; }
                        if (f & 0x800) { mu.cto = ver ? dv.getInt32(q) : dv.getUint32(q); q += 4; }
                        pista.m.push(mu);
                        pos += mu.size; cuantas++;
                    }
                    var trozo = { pista: pista, off: ini, len: pos - ini, n: cuantas, nuevo: 0 };
                    pista.trozos.push(trozo);
                    todos.push(trozo);
                });
                siguiente = pos;
            });
        });
        todos.sort(function (a, b) { return a.off - b.off; });

        function rle(vals) {   /* [[cuántas, valor], …] */
            var out = [];
            vals.forEach(function (v) { if (out.length && out[out.length - 1][1] === v) out[out.length - 1][0]++; else out.push([1, v]); });
            return out;
        }
        function stbl(pista, viejo) {
            var m = pista.m, partes = [copia(hijo(viejo, 'stsd'))];
            var stts = rle(m.map(function (x) { return x.dur; }));
            partes.push(full('stts', 0, 0, [u32s([stts.length].concat([].concat.apply([], stts)))]));
            if (m.some(function (x) { return x.cto; })) {
                var neg = m.some(function (x) { return x.cto < 0; });
                var ctts = rle(m.map(function (x) { return x.cto; }));
                partes.push(full('ctts', neg ? 1 : 0, 0, [u32s([ctts.length].concat([].concat.apply([], ctts)))]));
            }
            if (pista.video) {
                var sync = [];
                m.forEach(function (x, i) { if (!(x.flags & 0x10000)) sync.push(i + 1); });
                if (sync.length < m.length) partes.push(full('stss', 0, 0, [u32s([sync.length].concat(sync))]));
            }
            partes.push(full('stsz', 0, 0, [u32s([0, m.length].concat(m.map(function (x) { return x.size; })))]));
            var stsc = [], prev = -1;
            pista.trozos.forEach(function (t, i) { if (t.n !== prev) { stsc.push(i + 1, t.n, 1); prev = t.n; } });
            partes.push(full('stsc', 0, 0, [u32s([stsc.length / 3].concat(stsc))]));
            partes.push(full('stco', 0, 0, [u32s([pista.trozos.length].concat(pista.trozos.map(function (t) { return t.nuevo; })))]));
            return caja('stbl', partes);
        }
        /* Duración: mvhd / tkhd / mdhd (versión 0 o 1). despues: bytes entre
           la cabecera "full" y la duración en cada versión. */
        function conDuracion(b, despues, dur) {
            var c = copia(b), v = new DataView(c.buffer), ver = c[8];
            var p = 12 + despues[ver ? 1 : 0];
            if (ver) v.setBigUint64(p, BigInt(Math.round(dur))); else v.setUint32(p, Math.min(0xffffffff, Math.round(dur)));
            return c;
        }
        function escala(b, ver) { return dv.getUint32(b.s + 12 + (ver ? 16 : 8)); }
        var mvhd = hijo(moov, 'mvhd'), mvTs = escala(mvhd, u8[mvhd.s + 8]), mvDur = 0;
        function trak(pista) {
            var mdia = hijo(pista.trak, 'mdia'), mdhd = hijo(mdia, 'mdhd'), ts = escala(mdhd, u8[mdhd.s + 8]);
            var total = 0; pista.m.forEach(function (x) { total += x.dur; });
            var segs = ts ? total / ts : 0;
            mvDur = Math.max(mvDur, segs * mvTs);
            function rehacer(b) {
                if (b.t === 'stbl') return stbl(pista, b);
                if (b.t === 'tkhd') return conDuracion(b, [16, 24], segs * mvTs);   /* creación, modificación, id, reservado */
                if (b.t === 'mdhd') return conDuracion(b, [12, 20], total);         /* creación, modificación, escala */
                if (b.t === 'mdia' || b.t === 'minf') return caja(b.t, hijos(b).map(rehacer));
                if (b.t === 'edts') return new Uint8Array(0);
                return copia(b);
            }
            return caja('trak', hijos(pista.trak).map(rehacer));
        }
        var ftyp = caja('ftyp', [new TextEncoder().encode('isom'), u32s([512]), new TextEncoder().encode('isomiso2avc1mp41')]);
        function hazMoov() {
            var traks = orden.map(function (id) { return trak(pistas[id]); });
            return caja('moov', [conDuracion(mvhd, [12, 20], mvDur)].concat(traks));
        }
        var moovNuevo = hazMoov();   /* primero para saber cuánto ocupa */
        var datos = 0; todos.forEach(function (t) { datos += t.len; });
        var p0 = ftyp.length + moovNuevo.length + 8;
        todos.forEach(function (t) { t.nuevo = p0; p0 += t.len; });
        moovNuevo = hazMoov();
        var out = new Uint8Array(ftyp.length + moovNuevo.length + 8 + datos);
        out.set(ftyp, 0); out.set(moovNuevo, ftyp.length);
        var q = ftyp.length + moovNuevo.length;
        new DataView(out.buffer).setUint32(q, 8 + datos);
        out.set([0x6d, 0x64, 0x61, 0x74], q + 4);   /* 'mdat' */
        todos.forEach(function (t) { out.set(u8.subarray(t.off, t.off + t.len), t.nuevo); });
        return out;
    }

    /* ── Grabar el vídeo ── */
    function tipoVideo(conAudio) {
        var c = conAudio
            ? ['video/mp4;codecs=avc1.42E01F,mp4a.40.2', 'video/mp4;codecs=avc1,mp4a', 'video/mp4;codecs=avc1.42E01F,opus', 'video/mp4', 'video/webm;codecs=vp9,opus', 'video/webm']
            : ['video/mp4;codecs=avc1.42E01F', 'video/mp4;codecs=avc1', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm'];
        for (var i = 0; i < c.length; i++) if (window.MediaRecorder && MediaRecorder.isTypeSupported(c[i])) return c[i];
        return '';
    }
    function grabar(d, ac, onProgreso) {
        return new Promise(function (ok, mal) {
            if (!window.MediaRecorder || !HTMLCanvasElement.prototype.captureStream) { mal(new Error('Este navegador no puede crear vídeos')); return; }
            var cv = document.createElement('canvas');
            cv.width = VW; cv.height = VH;
            var ctx = cv.getContext('2d');
            fotograma(ctx, d, 0);
            var stream = cv.captureStream(30);
            var fuente = null;
            if (d.audio) {
                var dest = ac.createMediaStreamDestination();
                fuente = ac.createBufferSource();
                fuente.buffer = d.audio.buf;
                fuente.connect(dest);
                dest.stream.getAudioTracks().forEach(function (tr) { stream.addTrack(tr); });
            }
            var mime = tipoVideo(!!d.audio);
            var rec;
            try { rec = new MediaRecorder(stream, mime ? { mimeType: mime, videoBitsPerSecond: 4000000 } : {}); }
            catch (e) { mal(e); return; }
            var partes = [];
            rec.ondataavailable = function (e) { if (e.data && e.data.size) partes.push(e.data); };
            rec.onerror = function (e) { mal(e.error || new Error('MediaRecorder')); };
            rec.onstop = function () {
                stream.getTracks().forEach(function (tr) { tr.stop(); });
                var tipo = (rec.mimeType || mime || 'video/webm').split(';')[0];
                var blob = new Blob(partes, { type: tipo });
                if (!/mp4/.test(tipo)) { ok({ blob: blob, ext: 'webm', mime: tipo }); return; }
                blob.arrayBuffer().then(function (ab) {
                    var plano = null;
                    try { plano = aplanarMp4(ab); } catch (e) { console.warn('[compartir] aplanarMp4', e); }
                    ok({ blob: plano ? new Blob([plano], { type: 'video/mp4' }) : blob, ext: 'mp4', mime: 'video/mp4' });
                }, function () { ok({ blob: blob, ext: 'mp4', mime: tipo }); });
            };
            var t0 = 0, reloj = null, fin = false;
            function tick() {
                if (fin) return;
                var t = ac ? ac.currentTime - t0 : (performance.now() - t0) / 1000;
                if (t >= DUR) {
                    fin = true;
                    clearInterval(reloj);
                    fotograma(ctx, d, DUR);
                    setTimeout(function () { try { rec.stop(); } catch (_) {} }, 120);
                    return;
                }
                fotograma(ctx, d, t);
                if (onProgreso) onProgreso(t / DUR);
            }
            rec.start(500);
            if (ac && fuente) { t0 = ac.currentTime + 0.05; fuente.start(t0); }
            else if (ac) t0 = ac.currentTime;
            else t0 = performance.now();
            reloj = setInterval(tick, 1000 / 30);
        });
    }

    /* ── Estilos del panel (con las variables del tema) ── */
    function estilos() {
        if (document.getElementById('msh-css')) return;
        var st = document.createElement('style');
        st.id = 'msh-css';
        st.textContent = [
            '.msh-dim{position:absolute;left:0;right:0;bottom:0;top:0;background:rgba(0,0,0,.38);z-index:60;opacity:0;transition:opacity .15s}',
            '.msh-dim.fijo{position:fixed;z-index:100000}',
            '.msh{position:absolute;left:3px;right:3px;bottom:3px;z-index:61;background:var(--win-bg,#c0c0c0);color:var(--text,#000);',
            '  box-shadow:inset -1px -1px var(--bezel-dark-1,#0a0a0a),inset 1px 1px var(--bezel-light-1,#fff),inset -2px -2px var(--bezel-dark-2,#808080),inset 2px 2px var(--bezel-light-2,#dfdfdf),0 -6px 24px rgba(0,0,0,.35);',
            '  padding:3px;display:flex;flex-direction:column;transform:translateY(105%);transition:transform .18s ease-out;max-height:calc(100% - 30px);box-sizing:border-box}',
            '.msh.fijo{position:fixed;z-index:100001;left:50%;right:auto;bottom:0;width:min(560px,100vw);margin-left:calc(min(560px,100vw) / -2)}',
            '.msh.movil{position:fixed;z-index:100001;left:0;right:0;bottom:0;padding-bottom:calc(3px + env(safe-area-inset-bottom,0px));max-height:92vh}',
            '.msh.abierto{transform:none}.msh-dim.abierto{opacity:1}',
            '.msh .title-bar{flex:none}',
            '.msh-handle{height:16px;display:flex;align-items:center;justify-content:center;flex:none;touch-action:none}',
            '.msh-handle::after{content:"";width:44px;height:4px;background:var(--bezel-dark-2,#808080)}',
            '.msh-body{padding:10px 10px 12px;display:flex;flex-direction:column;gap:10px;overflow:auto;min-height:0}',
            '.msh.movil .msh-body{padding-top:2px}',
            '.msh-tit{font-weight:bold;font-size:13px}',
            '.msh-top{display:flex;gap:12px;align-items:stretch}',
            '.msh-prev{position:relative;flex:none;width:92px;height:164px;background:#111;',
            '  box-shadow:inset -1px -1px var(--bezel-light-1,#fff),inset 1px 1px var(--bezel-dark-2,#808080),inset -2px -2px var(--bezel-light-2,#dfdfdf),inset 2px 2px var(--bezel-dark-1,#0a0a0a);padding:2px;box-sizing:border-box}',
            '.msh.movil .msh-prev{width:78px;height:139px}',
            '.msh-prev canvas{display:block;width:100%;height:100%}',
            '.msh-prev span{position:absolute;left:0;right:0;bottom:7px;text-align:center;color:#fff;font-weight:bold;font-size:9px;text-shadow:0 1px 2px #000}',
            '.msh-info{flex:1;display:flex;flex-direction:column;gap:6px;min-width:0}',
            '.msh-song{display:flex;gap:8px;align-items:center;padding:6px;background:var(--input-bg,#fff);color:var(--input-text,var(--text,#000));',
            '  box-shadow:inset -1px -1px var(--bezel-light-1,#fff),inset 1px 1px var(--bezel-dark-2,#808080),inset -2px -2px var(--bezel-light-2,#dfdfdf),inset 2px 2px var(--bezel-dark-1,#0a0a0a)}',
            '.msh-song img{width:40px;height:40px;object-fit:cover;flex:none;box-shadow:0 0 0 1px var(--bezel-dark-1,#0a0a0a)}',
            '.msh-song div{min-width:0}.msh-song b{display:block;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
            '.msh-song span{display:block;color:var(--text-muted,#666);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
            '.msh-lnk{display:flex;gap:4px}.msh-lnk input{flex:1;min-width:0;height:24px;box-sizing:border-box;color:var(--text-muted,#666)}',
            '.msh-opt{display:flex;gap:6px;align-items:center;color:var(--text-muted,#666)}.msh-opt label{color:inherit}',
            '.msh-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}',
            '.msh button.msh-tgt{display:flex;flex-direction:column;align-items:center;gap:5px;padding:8px 4px 7px;min-height:0;min-width:0;height:auto;text-align:center;line-height:1.25}',
            '.msh.movil button.msh-tgt{padding:7px 2px 6px}',
            '.msh-tgt svg{width:30px;height:30px;flex:none}.msh.movil .msh-tgt svg{width:26px;height:26px}',
            '.msh-tgt small{display:block;color:var(--text-muted,#666);font-size:10px;margin-top:-3px}',
            '.msh-estado{display:none;gap:8px;align-items:center}.msh-estado.on{display:flex}',
            '.msh-estado .barra{flex:1;height:12px;padding:3px;box-sizing:border-box;background:var(--input-bg,#fff);',
            '  box-shadow:inset -1px -1px var(--bezel-light-1,#fff),inset 1px 1px var(--bezel-dark-2,#808080),inset -2px -2px var(--bezel-light-2,#dfdfdf),inset 2px 2px var(--bezel-dark-1,#0a0a0a)}',
            '.msh-estado .barra i{display:block;height:100%;width:0;background:var(--accent,#000080)}',
            /* Tema en el propio panel: en páginas sin themes.css (el Wrapped)
               98.css dejaba la barra azul y los botones y el campo plateados. */
            '.msh .title-bar{background:linear-gradient(90deg,var(--titlebar-start,#000080),var(--titlebar-end,#1084d0))}',
            '.msh .title-bar-text{color:var(--titlebar-text,#fff)}',
            '.msh button.button,.msh .msh-lnk button{background:var(--btn-bg,silver);color:var(--btn-text,var(--text,#000));text-shadow:none;',
            '  box-shadow:inset -1px -1px var(--bezel-dark-1,#0a0a0a),inset 1px 1px var(--bezel-light-1,#fff),inset -2px -2px var(--bezel-dark-2,#808080),inset 2px 2px var(--bezel-light-2,#dfdfdf)}',
            '.msh button.button:not(:disabled):active,.msh .msh-lnk button:not(:disabled):active{box-shadow:inset -1px -1px var(--bezel-light-1,#fff),inset 1px 1px var(--bezel-dark-1,#0a0a0a),inset -2px -2px var(--bezel-light-2,#dfdfdf),inset 2px 2px var(--bezel-dark-2,#808080)}',
            '.msh button.button span{color:var(--btn-text,var(--text,#000))}',
            '.msh .msh-lnk input[type=text]{background:var(--input-bg,#fff);color:var(--text-muted,#666);',
            '  box-shadow:inset -1px -1px var(--bezel-light-1,#fff),inset 1px 1px var(--bezel-dark-2,#808080),inset -2px -2px var(--bezel-light-2,#dfdfdf),inset 2px 2px var(--bezel-dark-1,#0a0a0a)}',
            /* melonCompartirImagen: la vista previa es la imagen tal cual. */
            '.msh-prev.img{width:auto;max-width:130px;background:var(--input-bg,#fff)}',
            '.msh.movil .msh-prev.img{max-width:110px}',
            '.msh-prev.img img{display:block;height:100%;width:auto;max-width:100%;object-fit:contain}',
            '.msh-song .msh-ico{width:40px;height:40px;flex:none;display:flex;align-items:center;justify-content:center;font-size:26px;background:var(--win-bg,#c0c0c0);box-shadow:0 0 0 1px var(--bezel-dark-1,#0a0a0a)}',
            '.msh-song .msh-ico img{width:32px;height:32px;box-shadow:none;image-rendering:pixelated}',
            '.msh-nota{color:var(--text-muted,#666);font-size:11px;line-height:1.35}'
        ].join('\n');
        (document.head || document.documentElement).appendChild(st);
    }

    /* ── Iconos de los destinos ── */
    var IC = {
        link: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="2" width="26" height="26" fill="var(--input-bg,#fff)" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><path d="M13 17a4 4 0 0 0 6 0l3-3a4 4 0 0 0-6-6l-1 1M17 13a4 4 0 0 0-6 0l-3 3a4 4 0 0 0 6 6l1-1" fill="none" stroke="var(--accent,#000080)" stroke-width="2.2" stroke-linecap="round"/></svg>',
        ig: '<svg viewBox="0 0 30 30" aria-hidden="true"><defs><linearGradient id="msh-ig" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#feda75"/><stop offset=".35" stop-color="#fa7e1e"/><stop offset=".6" stop-color="#d62976"/><stop offset="1" stop-color="#4f5bd5"/></linearGradient></defs><rect x="2" y="2" width="26" height="26" rx="7" fill="url(#msh-ig)"/><rect x="7.5" y="7.5" width="15" height="15" rx="4.5" fill="none" stroke="#fff" stroke-width="2"/><circle cx="15" cy="15" r="3.6" fill="none" stroke="#fff" stroke-width="2"/><circle cx="20" cy="10" r="1.1" fill="#fff"/></svg>',
        wa: '<svg viewBox="0 0 30 30" aria-hidden="true"><circle cx="15" cy="15" r="13" fill="#25d366"/><path d="M15 7.5a7.5 7.5 0 0 0-6.4 11.4L7.6 22.5l3.7-1a7.5 7.5 0 1 0 3.7-14z" fill="none" stroke="#fff" stroke-width="1.7"/><path d="M12.3 11.6c.3-.6.6-.6.9-.6.3 0 .5.4.7 1 .2.5-.4.9-.4 1.2.3.9 1.3 1.9 2.2 2.2.3 0 .7-.6 1.2-.4.6.2 1 .4 1 .7 0 .3 0 .6-.6.9-.6.3-1.6.5-3.4-1-1.6-1.6-1.9-2.9-1.6-4z" fill="#fff"/></svg>',
        estado: '<svg viewBox="0 0 30 30" aria-hidden="true"><circle cx="15" cy="15" r="12" fill="none" stroke="#25d366" stroke-width="2.4" stroke-dasharray="15 4"/><circle cx="15" cy="15" r="7" fill="#25d366"/></svg>',
        tg: '<svg viewBox="0 0 30 30" aria-hidden="true"><circle cx="15" cy="15" r="13" fill="#2aabee"/><path d="M7.5 14.6 21 9.3c.7-.2 1.2.2 1 1.1l-2.3 10.8c-.2.8-.7 1-1.3.6l-3.5-2.6-1.7 1.6c-.2.2-.4.3-.7.3l.2-3.6 6.5-5.9c.3-.3-.1-.4-.4-.2L10.8 16l-3.4-1c-.8-.3-.8-.8.1-1.2z" fill="#fff"/></svg>',
        x: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="2" width="26" height="26" rx="6" fill="#000"/><path d="M9 8.5h3.6l9 13h-3.6zM20.6 8.5 9.4 21.5" stroke="#fff" stroke-width="1.8" fill="none"/></svg>',
        dc: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="2" width="26" height="26" rx="7" fill="#5865f2"/><path d="M10 10.5c1.6-.8 3.2-1.1 5-1.1s3.4.3 5 1.1c1.3 2 2 4.2 1.9 7.4-1.2.9-2.5 1.5-3.6 1.8l-.8-1.3c-1.6.5-3.4.5-5 0l-.8 1.3c-1.1-.3-2.4-.9-3.6-1.8-.1-3.2.6-5.4 1.9-7.4z" fill="#fff"/><circle cx="12.4" cy="15.3" r="1.3" fill="#5865f2"/><circle cx="17.6" cy="15.3" r="1.3" fill="#5865f2"/></svg>',
        video: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="5" width="26" height="20" fill="var(--input-bg,#fff)" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><path d="M12 10v10l8-5z" fill="var(--accent,#000080)"/></svg>',
        img: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="4" width="26" height="22" fill="var(--input-bg,#fff)" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><circle cx="10" cy="11" r="2.5" fill="var(--accent,#000080)"/><path d="M4 24l8-8 5 5 4-4 7 7z" fill="var(--accent,#000080)"/></svg>',
        guardar: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="3" y="3" width="24" height="24" fill="var(--input-bg,#fff)" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><rect x="8" y="3" width="13" height="8" fill="none" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><path d="M15 13v9m-4-4 4 4 4-4" fill="none" stroke="var(--accent,#000080)" stroke-width="2.4" stroke-linecap="square"/></svg>',
        mas: '<svg viewBox="0 0 30 30" aria-hidden="true"><rect x="2" y="2" width="26" height="26" fill="var(--input-bg,#fff)" stroke="var(--btn-text,var(--text,#000))" stroke-width="1.5"/><circle cx="9" cy="15" r="2" fill="var(--btn-text,var(--text,#000))"/><circle cx="15" cy="15" r="2" fill="var(--btn-text,var(--text,#000))"/><circle cx="21" cy="15" r="2" fill="var(--btn-text,var(--text,#000))"/></svg>'
    };

    /* Paquetes de Android de cada app (MelonShare). */
    var PKG = { ig: 'com.instagram.android', wa: 'com.whatsapp', tg: 'org.telegram.messenger', x: 'com.twitter.android', dc: 'com.discord' };

    function aBase64(blob) {
        return new Promise(function (ok, mal) {
            var fr = new FileReader();
            fr.onload = function () { ok(String(fr.result).replace(/^data:[^,]*,/, '')); };
            fr.onerror = mal;
            fr.readAsDataURL(blob);
        });
    }
    function descargar(blob, nombre) {
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = nombre;
        document.body.appendChild(a);
        a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 4000);
    }
    function nombreArchivo(d, ext) {
        var b = [d.artist, d.title].filter(Boolean).join(' - ').replace(/[\\/:*?"<>|]+/g, ' ').trim() || 'Canción';
        return b + ' (Melon Hub).' + ext;
    }
    /* En la app de Android, window.open carga la web dentro del propio
       WebView: wa.me salta a whatsapp://, que el WebView no sabe abrir, y
       al volver quedaba "Página web no disponible". Navegando el marco
       principal, Capacitor ve que no es de Melon Hub (allowNavigation) y
       la abre fuera sin tocar la página. */
    function abrirFuera(url) {
        if (enApp()) {
            try { window.top.location.href = url; } catch (_) { location.href = url; }
            return;
        }
        var w = null;
        try { w = window.open(url, '_blank', 'noopener'); } catch (_) {}
        if (!w && !window.melonDesktop) { try { location.href = url; } catch (_) {} }
    }

    /* ── El panel ── */
    var abierto = null;

    function cerrar() {
        if (!abierto) return;
        var a = abierto;
        abierto = null;
        a.cancelado = true;
        a.panel.classList.remove('abierto');
        a.dim.classList.remove('abierto');
        document.removeEventListener('keydown', a.tecla, true);
        setTimeout(function () { a.panel.remove(); a.dim.remove(); }, 200);
    }

    window.melonCompartirCancion = function (track, opts) {
        if (!track || !track.videoId) return;
        opts = opts || {};
        cerrar();
        estilos();
        var movil = !!opts.movil;
        var desde = (opts.desde != null && opts.desde >= 1) ? Math.floor(opts.desde) : null;
        /* Solo la app de escritorio saca el audio desde ese segundo; en el
           resto suena el fragmento de prueba y la tarjeta va desde 0:00
           (el enlace sí lleva el segundo). */
        var md = window.melonDesktop;
        var audioReal = !!(md && md.audioClip);
        var d = {
            videoId: track.videoId, title: track.title || '', artist: track.artist || '',
            total: Math.floor(opts.duracion || track.duration || 0),
            desdeMarcado: desde != null, inicio: (desde != null && audioReal) ? desde : 0,
            c: tema(), cov: null, logo: null, fondo: null, audio: null
        };
        var estado = { cancelado: false, video: null, generando: null };

        /* Dónde sube: en el PC, dentro de la ventana desde la que se pidió
           (o del reproductor); si no se ve ninguna, abajo de la pantalla. */
        var cont = null;
        if (!movil) {
            var cands = [ultimaVentana, document.getElementById('music-player')];
            for (var i = 0; i < cands.length; i++) {
                var w = cands[i];
                if (w && w.isConnected && w.offsetParent !== null && w.getBoundingClientRect().height > 260) { cont = w; break; }
            }
        }
        var dim = document.createElement('div');
        dim.className = 'msh-dim' + (cont ? '' : ' fijo');
        var panel = document.createElement('div');
        panel.className = 'msh' + (movil ? ' movil' : (cont ? '' : ' fijo'));
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', 'Compartir canción');

        var urlBase = window.melonLinkUrl ? window.melonLinkUrl('cancion', d.videoId) : ROOT + 'enlace.php?cancion=' + encodeURIComponent(d.videoId);
        function url() { return urlBase + (d.desdeMarcado && desde ? '&t=' + desde : ''); }
        function frase() { return 'Escucha "' + (d.title || 'esta canción') + '"' + (d.artist ? ' de ' + d.artist : '') + ' en Melon Hub 🍈'; }
        function textoCompleto() { return frase() + ' ' + url(); }

        var destinos = movil ? [
            ['copiar', IC.link, 'Copiar'], ['ig', IC.ig, 'Historia'], ['wa', IC.wa, 'WhatsApp'], ['estado', IC.estado, 'Estado'],
            ['tg', IC.tg, 'Telegram'], ['x', IC.x, 'X'], ['dc', IC.dc, 'Discord'], ['mas', IC.mas, 'Más…']
        ] : [
            ['copiar', IC.link, 'Copiar enlace'], ['ig', IC.ig, 'Instagram', 'Descargar historia'], ['wa', IC.wa, 'WhatsApp'], ['tg', IC.tg, 'Telegram'],
            ['x', IC.x, 'X'], ['dc', IC.dc, 'Discord'], ['video', IC.video, 'Descargar vídeo'], ['img', IC.img, 'Descargar imagen']
        ];
        var cabecera = movil
            ? '<div class="msh-handle"></div>'
            : '<div class="title-bar"><div class="title-bar-text">Compartir canción</div><div class="title-bar-controls"><button type="button" aria-label="Close" data-msh="cerrar"></button></div></div>';
        panel.innerHTML = cabecera +
            '<div class="msh-body">' +
                (movil ? '<div class="msh-tit">Compartir canción</div>' : '') +
                '<div class="msh-top">' +
                    '<div class="msh-prev"><canvas width="180" height="320"></canvas><span>0:' + DUR + '</span></div>' +
                    '<div class="msh-info">' +
                        '<div class="msh-song"><img alt="" src="https://i.ytimg.com/vi/' + encodeURIComponent(d.videoId) + '/mqdefault.jpg"><div><b>' + esc(d.title || 'Canción') + '</b><span>' + esc(d.artist) + '</span></div></div>' +
                        '<div class="msh-lnk"><input type="text" readonly aria-label="Enlace">' + (movil ? '' : '<button type="button" class="button" data-msh="copiar">Copiar</button>') + '</div>' +
                        (desde != null ? '<div class="msh-opt"><input type="checkbox" id="msh-desde" checked><label for="msh-desde">Empezar en ' + mmss(desde) + (movil ? '' : ' (donde la estás escuchando)') + '</label></div>' : '') +
                        '<div class="msh-estado"><span class="txt"></span><div class="barra"><i></i></div></div>' +
                    '</div>' +
                '</div>' +
                '<div class="msh-grid">' + destinos.map(function (x) {
                    return '<button type="button" class="button msh-tgt" data-msh="' + x[0] + '">' + x[1] + '<span>' + esc(x[2]) + (x[3] ? '<small>' + esc(x[3]) + '</small>' : '') + '</span></button>';
                }).join('') + '</div>' +
            '</div>';

        if (cont) {
            if (getComputedStyle(cont).position === 'static') cont.style.position = 'relative';
            var tb = cont.querySelector('.title-bar');
            dim.style.top = (tb ? tb.offsetHeight + 3 : 0) + 'px';
            cont.appendChild(dim);
            cont.appendChild(panel);
        } else {
            document.body.appendChild(dim);
            document.body.appendChild(panel);
        }
        var inp = panel.querySelector('.msh-lnk input');
        inp.value = url();
        var est = panel.querySelector('.msh-estado'), estTxt = est.querySelector('.txt'), estBar = est.querySelector('.barra i');
        function ponEstado(txt, frac) {
            if (txt == null) { est.classList.remove('on'); return; }
            est.classList.add('on');
            estTxt.textContent = txt;
            estBar.style.width = Math.round(Math.max(0, Math.min(1, frac || 0)) * 100) + '%';
        }

        abierto = { panel: panel, dim: dim, cancelado: false };
        abierto.tecla = function (e) { if (e.key === 'Escape') { e.stopPropagation(); cerrar(); } };
        document.addEventListener('keydown', abierto.tecla, true);
        var miAbierto = abierto;
        requestAnimationFrame(function () { panel.classList.add('abierto'); dim.classList.add('abierto'); });
        dim.addEventListener('click', cerrar);

        /* Móvil: se cierra arrastrando el tirador hacia abajo. */
        if (movil) {
            var h = panel.querySelector('.msh-handle'), y0 = null;
            h.addEventListener('pointerdown', function (e) { y0 = e.clientY; h.setPointerCapture(e.pointerId); panel.style.transition = 'none'; });
            h.addEventListener('pointermove', function (e) { if (y0 != null) panel.style.transform = 'translateY(' + Math.max(0, e.clientY - y0) + 'px)'; });
            var suelta = function (e) {
                if (y0 == null) return;
                var dy = e.clientY - y0; y0 = null;
                panel.style.transition = ''; panel.style.transform = '';
                if (dy > 70) cerrar();
            };
            h.addEventListener('pointerup', suelta);
            h.addEventListener('pointercancel', suelta);
        }

        /* Portada, logo y fuente → vista previa. */
        var prevCanvas = panel.querySelector('.msh-prev canvas');
        var grande = document.createElement('canvas');
        grande.width = VW; grande.height = VH;
        function pintaPrevia() {
            fotograma(grande.getContext('2d'), d, 0);
            var pc = prevCanvas.getContext('2d');
            pc.drawImage(grande, 0, 0, prevCanvas.width, prevCanvas.height);
        }
        /* La fuente del usuario (la que elige en Temas, regla #melon-fuente
           con !important): la que lleva el título de la canción del panel. */
        d.c.font = getComputedStyle(panel.querySelector('.msh-song b')).fontFamily || d.c.font;
        var listo = Promise.all([
            portada(track), cargarLogo(),
            (document.fonts && document.fonts.load ? Promise.all([
                document.fonts.load('bold 24px ' + d.c.font), document.fonts.load('24px ' + d.c.font)
            ]).catch(function () {}) : null)
        ]).then(function (r) {
            d.cov = r[0]; d.logo = r[1];
            if (track.duration && !d.total) d.total = Math.floor(track.duration);
            d.fondo = fondo(d.cov, d.c);
            if (d.cov) {
                var c2 = document.createElement('canvas'); c2.width = c2.height = 80;
                c2.getContext('2d').drawImage(d.cov.img, d.cov.sx, d.cov.sy, d.cov.lado, d.cov.lado, 0, 0, 80, 80);
                panel.querySelector('.msh-song img').src = c2.toDataURL();
            }
            pintaPrevia();
        });

        var chk = panel.querySelector('#msh-desde');
        if (chk) chk.addEventListener('change', function () {
            d.desdeMarcado = chk.checked;
            d.inicio = chk.checked && audioReal ? desde : 0;
            inp.value = url();
            estado.video = null; estado.generando = null;
            listo.then(pintaPrevia);
        });

        /* El vídeo: se graba una vez por panel (y casilla) y vale para
           todos los destinos. ac se crea en el clic (si no, el navegador
           no deja que suene). */
        function video() {
            if (estado.video) return Promise.resolve(estado.video);
            if (estado.generando) return estado.generando;
            var AC = window.AudioContext || window.webkitAudioContext;
            var ac = AC ? new AC() : null;
            if (ac && ac.resume) ac.resume().catch(function () {});
            ponEstado('Buscando el audio…', 0);
            panel.querySelectorAll('.msh-tgt').forEach(function (b) { b.disabled = true; });
            estado.generando = listo.then(function () {
                return ac ? audioPara(ac, d).catch(function () { return null; }) : null;
            }).then(function (au) {
                d.audio = au;
                if (miAbierto.cancelado) throw new Error('cancelado');
                ponEstado('Creando el vídeo…', 0);
                return grabar(d, ac, function (f) { ponEstado('Creando el vídeo… ' + Math.round(f * 100) + ' %', f); });
            }).then(function (v) {
                if (ac && ac.close) ac.close().catch(function () {});
                estado.video = v;
                ponEstado(null);
                panel.querySelectorAll('.msh-tgt').forEach(function (b) { b.disabled = false; });
                if (!d.audio) aviso('Sin audio: esta canción no tiene fragmento');
                return v;
            }, function (e) {
                if (ac && ac.close) ac.close().catch(function () {});
                estado.generando = null;
                ponEstado(null);
                panel.querySelectorAll('.msh-tgt').forEach(function (b) { b.disabled = false; });
                throw e;
            });
            return estado.generando;
        }
        function fallo(e) {
            if (e && e.message === 'cancelado') return;
            aviso((e && e.message && !/MediaRecorder|^img$/.test(e.message)) ? e.message : 'No se ha podido crear el vídeo');
        }

        /* Copiar el texto en el mismo toque (en el móvil no deja copiar
           después de esperar). */
        function copiar(msg) {
            var u = url();
            var ok = function () { aviso(msg || 'Enlace copiado'); };
            var viejo = function () {
                inp.focus(); inp.select();
                var r = false; try { r = document.execCommand('copy'); } catch (_) {}
                if (r) ok(); else aviso('No se ha podido copiar');
            };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(u).then(ok, viejo);
            else viejo();
        }
        function nativo(args) {
            return cap().nativePromise('MelonShare', 'compartir', args);
        }
        /* Vídeo a una app del móvil (Historia, Estado). */
        function videoA(paquete, historia) {
            if (hayPluginShare()) {
                return video().then(function (v) {
                    ponEstado('Abriendo…', 1);
                    return aBase64(v.blob).then(function (b64) {
                        ponEstado(null);
                        return nativo({ data: b64, mime: v.mime, nombre: 'melonhub-historia.' + v.ext, paquete: paquete, historia: !!historia });
                    });
                }).catch(function (e) {
                    if (e && /no-app/.test(String(e.message || e.code || e))) aviso('No tienes esa app instalada');
                    else fallo(e);
                });
            }
            if (enApp()) { aviso('Actualiza la app para compartir el vídeo'); return Promise.resolve(); }
            /* Navegador del móvil: el menú de compartir del sistema. */
            return video().then(function (v) {
                var file = new File([v.blob], 'melonhub-historia.' + v.ext, { type: v.mime });
                if (navigator.canShare && navigator.canShare({ files: [file] })) {
                    return navigator.share({ files: [file] }).catch(function () {});
                }
                descargar(v.blob, nombreArchivo(d, v.ext));
                aviso('Vídeo descargado: súbelo desde la app');
            }).catch(fallo);
        }
        /* Texto con el enlace a una app del móvil. */
        function textoA(paquete, urlWeb) {
            if (hayPluginShare()) {
                return nativo({ texto: textoCompleto(), paquete: paquete }).catch(function () {
                    if (urlWeb) abrirFuera(urlWeb); else copiar('Enlace copiado');
                });
            }
            if (urlWeb) abrirFuera(urlWeb);
            else copiar('Enlace copiado');
        }

        var URLS = {
            wa: function () { return 'https://wa.me/?text=' + encodeURIComponent(textoCompleto()); },
            tg: function () { return 'https://t.me/share/url?url=' + encodeURIComponent(url()) + '&text=' + encodeURIComponent(frase()); },
            x: function () { return 'https://twitter.com/intent/tweet?text=' + encodeURIComponent(frase()) + '&url=' + encodeURIComponent(url()); }
        };

        panel.addEventListener('click', function (e) {
            var b = e.target.closest('[data-msh]');
            if (!b || b.disabled) return;
            var a = b.getAttribute('data-msh');
            if (a === 'cerrar') { cerrar(); return; }
            if (a === 'copiar') { copiar(); return; }
            if (movil) {
                if (a === 'ig') videoA(PKG.ig, true);
                else if (a === 'estado') videoA(PKG.wa, false);
                else if (a === 'wa') textoA(PKG.wa, URLS.wa());
                else if (a === 'tg') textoA(PKG.tg, URLS.tg());
                else if (a === 'x') textoA(PKG.x, URLS.x());
                else if (a === 'dc') {
                    if (hayPluginShare()) textoA(PKG.dc, null);
                    else copiar('Enlace copiado, pégalo en Discord');
                } else if (a === 'mas') {
                    if (hayPluginShare()) nativo({ texto: textoCompleto() }).catch(function () {});
                    else if (navigator.share) navigator.share({ text: frase(), url: url() }).catch(function () {});
                    else if (enApp()) aviso('Actualiza la app para abrir el menú de compartir');
                    else copiar();
                }
                return;
            }
            /* PC */
            if (a === 'wa' || a === 'tg' || a === 'x') { abrirFuera(URLS[a]()); return; }
            if (a === 'dc') { copiar('Enlace copiado, pégalo en Discord'); return; }
            if (a === 'ig' || a === 'video') {
                video().then(function (v) {
                    descargar(v.blob, nombreArchivo(d, v.ext));
                    aviso(a === 'ig' ? 'Vídeo descargado: pásalo al móvil y súbelo a tu historia' : 'Vídeo descargado');
                }).catch(fallo);
                return;
            }
            if (a === 'img') {
                listo.then(function () {
                    var cv = document.createElement('canvas');
                    cv.width = VW; cv.height = VH;
                    fotograma(cv.getContext('2d'), d, 0);
                    cv.toBlob(function (blob) { if (blob) { descargar(blob, nombreArchivo(d, 'png')); aviso('Imagen descargada'); } }, 'image/png');
                });
            }
        });
    };
    /* ── Compartir una IMAGEN ya hecha (la tarjeta del Melon Wrapped) ──
       Mismo panel, iconos y tema que "Compartir canción" (pedido así:
       "igual que el nuevo menú de compartir canciones"), pero lo que se
       manda es la imagen:
         · móvil, APK con MelonShare (1.11+): la imagen va directa a la
           app (Historia de Instagram, WhatsApp, Estado, Telegram, post de
           X, Discord) o al menú de Android (Más…). Guardar: MelonShare
           .guardar (APK 1.12, a la galería, carpeta "Melon Hub"); si la
           APK no lo tiene, el menú de Android para elegir dónde.
         · navegador del móvil: navigator.share con el archivo (el
           sistema deja elegir la app); Guardar = descarga.
         · APK sin MelonShare: "Actualiza la app…".
         · PC: no hay forma de meter una imagen en wa.me / X / Telegram
           desde la web, así que se COPIA la imagen y se abre la web con
           el texto: "Imagen copiada: pégala…". Instagram no deja
           publicar desde el PC: se descarga.
       blob: PNG. opts: { titulo, sub, nombre, texto, url, movil } */
    function hayGuardar() {
        var c = cap();
        if (!c || !c.PluginHeaders) return false;
        return c.PluginHeaders.some(function (p) {
            return p.name === 'MelonShare' && (p.methods || []).some(function (m) { return m.name === 'guardar'; });
        });
    }
    /* Guardar/descargar una imagen: en la app (APK 1.12) a la galería con
       MelonShare.guardar; APK 1.11 → menú de Android para elegir dónde
       (el WebView no descarga blobs: por eso "Descargar" no hacía nada);
       APK más vieja → "Actualiza la app…"; navegador → descarga. */
    window.melonGuardarImagen = function (blob, nombre) {
        nombre = nombre || 'melonhub.png';
        var mime = blob.type || 'image/png';
        var nativo = function (metodo, args) { return cap().nativePromise('MelonShare', metodo, args); };
        var menu = function (d64) { return nativo('compartir', { data: d64, mime: mime, nombre: nombre }).catch(function () { aviso('No se ha podido abrir el menú'); }); };
        if (hayGuardar()) {
            return aBase64(blob).then(function (d64) {
                return nativo('guardar', { data: d64, mime: mime, nombre: nombre }).then(function () {
                    aviso('Imagen guardada en la galería');
                }, function () {
                    aviso('No se ha podido guardar: elige dónde');
                    return menu(d64);
                });
            });
        }
        if (hayPluginShare()) { aviso('Elige dónde guardarla'); return aBase64(blob).then(menu); }
        if (enApp()) { aviso('Actualiza la app para guardar la imagen'); return Promise.resolve(); }
        descargar(blob, nombre);
        aviso('Imagen descargada');
        return Promise.resolve();
    };
    window.melonCompartirImagen = function (blob, opts) {
        if (!blob) return;
        opts = opts || {};
        cerrar();
        estilos();
        var movil = !!opts.movil;
        var titulo = opts.titulo || 'Compartir imagen';
        var nombre = opts.nombre || 'melonhub.png';
        var enlace = opts.url || ROOT;
        var texto = (opts.texto || 'Mira esto en Melon Hub 🍈') + ' ' + enlace;
        var mime = blob.type || 'image/png';

        var dim = document.createElement('div');
        dim.className = 'msh-dim fijo';
        var panel = document.createElement('div');
        panel.className = 'msh' + (movil ? ' movil' : ' fijo');
        panel.setAttribute('role', 'dialog');
        panel.setAttribute('aria-label', titulo);

        var destinos = movil ? [
            ['ig', IC.ig, 'Historia'], ['wa', IC.wa, 'WhatsApp'], ['estado', IC.estado, 'Estado'], ['tg', IC.tg, 'Telegram'],
            ['x', IC.x, 'X'], ['dc', IC.dc, 'Discord'], ['guardar', IC.guardar, 'Guardar'], ['mas', IC.mas, 'Más…']
        ] : [
            ['copiar', IC.img, 'Copiar imagen'], ['ig', IC.ig, 'Instagram', 'Descargar para subirla'], ['wa', IC.wa, 'WhatsApp'], ['tg', IC.tg, 'Telegram'],
            ['x', IC.x, 'X'], ['dc', IC.dc, 'Discord'], ['enlace', IC.link, 'Copiar enlace'], ['guardar', IC.guardar, 'Descargar imagen']
        ];
        var verUrl = URL.createObjectURL(blob);
        var cabecera = movil
            ? '<div class="msh-handle"></div>'
            : '<div class="title-bar"><div class="title-bar-text">' + esc(titulo) + '</div><div class="title-bar-controls"><button type="button" aria-label="Close" data-msh="cerrar"></button></div></div>';
        panel.innerHTML = cabecera +
            '<div class="msh-body">' +
                (movil ? '<div class="msh-tit">' + esc(titulo) + '</div>' : '') +
                '<div class="msh-top">' +
                    '<div class="msh-prev img"><img alt="" src="' + verUrl + '"></div>' +
                    '<div class="msh-info">' +
                        '<div class="msh-song"><div class="msh-ico"><img alt="" src="' + ROOT + 'icon.png" onerror="this.parentNode.textContent=\'🍈\'"></div><div><b>' + esc(opts.sub || titulo) + '</b><span>' + esc(nombre) + '</span></div></div>' +
                        '<div class="msh-lnk"><input type="text" readonly aria-label="Texto">' + (movil ? '' : '<button type="button" class="button" data-msh="enlace">Copiar</button>') + '</div>' +
                        '<div class="msh-nota">' + (movil
                            ? 'Elige dónde ponerla: se abre la app con la imagen lista.'
                            : 'WhatsApp, Telegram, X y Discord: se copia la imagen y solo tienes que pegarla (Ctrl+V).') + '</div>' +
                        '<div class="msh-estado"><span class="txt"></span><div class="barra"><i></i></div></div>' +
                    '</div>' +
                '</div>' +
                '<div class="msh-grid">' + destinos.map(function (x) {
                    return '<button type="button" class="button msh-tgt" data-msh="' + x[0] + '">' + x[1] + '<span>' + esc(x[2]) + (x[3] ? '<small>' + esc(x[3]) + '</small>' : '') + '</span></button>';
                }).join('') + '</div>' +
            '</div>';
        document.body.appendChild(dim);
        document.body.appendChild(panel);
        var inp = panel.querySelector('.msh-lnk input');
        inp.value = texto;

        abierto = { panel: panel, dim: dim, cancelado: false };
        abierto.tecla = function (e) { if (e.key === 'Escape') { e.stopPropagation(); cerrar(); } };
        document.addEventListener('keydown', abierto.tecla, true);
        requestAnimationFrame(function () { panel.classList.add('abierto'); dim.classList.add('abierto'); });
        dim.addEventListener('click', cerrar);
        setTimeout(function cuandoSeCierre() {
            if (panel.isConnected) { setTimeout(cuandoSeCierre, 1000); return; }
            URL.revokeObjectURL(verUrl);
        }, 1000);
        if (movil) {
            var h = panel.querySelector('.msh-handle'), y0 = null;
            h.addEventListener('pointerdown', function (e) { y0 = e.clientY; h.setPointerCapture(e.pointerId); panel.style.transition = 'none'; });
            h.addEventListener('pointermove', function (e) { if (y0 != null) panel.style.transform = 'translateY(' + Math.max(0, e.clientY - y0) + 'px)'; });
            var suelta = function (e) {
                if (y0 == null) return;
                var dy = e.clientY - y0; y0 = null;
                panel.style.transition = ''; panel.style.transform = '';
                if (dy > 70) cerrar();
            };
            h.addEventListener('pointerup', suelta);
            h.addEventListener('pointercancel', suelta);
        }

        function copiarTexto(msg) {
            var ok = function () { aviso(msg || 'Copiado'); };
            var viejo = function () {
                inp.focus(); inp.select();
                var r = false; try { r = document.execCommand('copy'); } catch (_) {}
                if (r) ok(); else aviso('No se ha podido copiar');
            };
            if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(texto).then(ok, viejo);
            else viejo();
        }
        /* Copia la imagen al portapapeles; si el navegador no deja, la
           descarga. Devuelve si se copió. */
        function copiarImagen() {
            if (navigator.clipboard && navigator.clipboard.write && window.ClipboardItem) {
                var item = {}; item[mime] = blob;
                return navigator.clipboard.write([new ClipboardItem(item)]).then(function () { return true; }, function () { descargar(blob, nombre); return false; });
            }
            descargar(blob, nombre);
            return Promise.resolve(false);
        }
        var b64 = null;
        function base64() { return b64 ? Promise.resolve(b64) : aBase64(blob).then(function (x) { b64 = x; return x; }); }
        function nativo(metodo, args) { return cap().nativePromise('MelonShare', metodo, args); }
        /* Móvil: la imagen a una app (o al menú de Android sin paquete). */
        function imagenA(paquete, historia) {
            if (hayPluginShare()) {
                return base64().then(function (d64) {
                    return nativo('compartir', { data: d64, mime: mime, nombre: nombre, texto: texto, paquete: paquete || '', historia: !!historia });
                }).catch(function (e) {
                    if (e && /no-app/.test(String(e.message || e.code || e))) aviso('No tienes esa app instalada');
                    else aviso('No se ha podido compartir');
                });
            }
            if (enApp()) { aviso('Actualiza la app para compartir la imagen'); return Promise.resolve(); }
            var file = new File([blob], nombre, { type: mime });
            if (navigator.canShare && navigator.canShare({ files: [file] })) {
                return navigator.share({ files: [file], text: texto }).catch(function () {});
            }
            descargar(blob, nombre);
            aviso('Imagen descargada: súbela desde la app');
            return Promise.resolve();
        }
        function guardar() { return window.melonGuardarImagen(blob, nombre); }
        var URLS = {
            wa: function () { return 'https://wa.me/?text=' + encodeURIComponent(texto); },
            tg: function () { return 'https://t.me/share/url?url=' + encodeURIComponent(enlace) + '&text=' + encodeURIComponent(opts.texto || ''); },
            x: function () { return 'https://twitter.com/intent/tweet?text=' + encodeURIComponent(opts.texto || '') + '&url=' + encodeURIComponent(enlace); }
        };
        var NOMBRES = { wa: 'WhatsApp', tg: 'Telegram', x: 'X', dc: 'Discord' };

        panel.addEventListener('click', function (e) {
            var b = e.target.closest('[data-msh]');
            if (!b || b.disabled) return;
            var a = b.getAttribute('data-msh');
            if (a === 'cerrar') { cerrar(); return; }
            if (a === 'enlace') { copiarTexto('Texto y enlace copiados'); return; }
            if (a === 'guardar') { guardar(); return; }
            if (movil) {
                if (a === 'ig') imagenA(PKG.ig, true);
                else if (a === 'wa' || a === 'estado') imagenA(PKG.wa, false);
                else if (a === 'tg' || a === 'x' || a === 'dc') imagenA(PKG[a], false);
                else if (a === 'mas') imagenA('', false);
                return;
            }
            /* PC */
            if (a === 'copiar') { copiarImagen().then(function (ok) { aviso(ok ? 'Imagen copiada' : 'Imagen descargada'); }); return; }
            if (a === 'ig') { descargar(blob, nombre); aviso('Imagen descargada: pásala al móvil y súbela a Instagram'); return; }
            /* El portapapeles hay que pedirlo en el mismo clic; la web se
               abre a la vez (si no, el navegador bloquea la ventana). */
            var donde = NOMBRES[a];
            copiarImagen().then(function (ok) {
                aviso(ok ? 'Imagen copiada: pégala en ' + donde + ' (Ctrl+V)' : 'Imagen descargada: adjúntala en ' + donde);
            });
            if (a !== 'dc') abrirFuera(URLS[a]());
        });
    };

    window.melonCerrarCompartir = cerrar;
})();
