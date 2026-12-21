/* ──────────────────────────────────────────────────────────────────────
   Tiempo en cada app (para las estadísticas de devs, apps/devstats.php)
   ──────────────────────────────────────────────────────────────────────
   MelonUso.iniciar({ plataforma, appActual, usuario }) — appActual()
   devuelve la clave de la app que se está usando ahora (o null si no hay
   ninguna: cuenta como "_inicio"); usuario (su user_key) deja guardar lo
   que falta por mandar en localStorage sin mezclarlo con otra cuenta.
   MelonUso.apertura(clave) — suma una apertura de esa app.

   Cuenta por TRAMOS con su hora de empezar y de acabar (no a pasos de
   5 s): un tramo dura mientras la pestaña se ve, la ventana tiene el
   foco (no estás en otro programa) y ha habido actividad en los últimos
   5 min, y la app de delante no cambia. Al cerrarse, sus milisegundos se
   reparten entre las horas del reloj que ha cruzado (antes todo el paso
   iba a la hora en que caía). El cambio de app se mira al hacer clic o
   pulsar una tecla (además de cada 5 s), así que va al segundo.

   Envíos (lo que menos gasta, .claude/notas/rendimiento.md): uno cada
   15 min si hay algo; al esconder la pestaña NO se manda, se guarda en
   localStorage y va en el siguiente (en el móvil se esconde cada vez que
   se cambia de app); al cerrar, se manda con sendBeacon solo si pasa de
   1 min (si no, se guarda para la próxima vez que se abra). Lo guardado
   lleva su día: el servidor lo acepta hasta 7 días después.

   Las apps van en iframes del mismo origen y los eventos de dentro no
   llegan a esta página: a cada iframe se le ponen los mismos oyentes de
   actividad en cuanto aparece (y otra vez si navega).
   ────────────────────────────────────────────────────────────────────── */
(function () {
    if (window.MelonUso) return;

    var PASO_MS    = 5000;
    var ENVIO_MS   = 15 * 60 * 1000;
    var INACTIVO   = 5 * 60 * 1000;
    var MIN_BEACON = 60;          /* segundos: menos, se guarda en vez de mandarse al cerrar */
    var URL_ENVIO  = 'assets/stats/uso.php';

    var plataforma = 'web';
    var appActual  = function () { return null; };
    var usuario    = '';
    var ultimaActividad = Date.now();
    var ultimoPaso = Date.now();
    var tramo  = null;            /* { app, desde (ms) } mientras se cuenta */
    var cubos  = {};              /* 'AAAA-MM-DD' → { a: { app: {s, n} }, h: { hora: s } } */
    var pendiente = null;         /* paso() pedido para dentro de un momento */
    var docsVistos = (typeof WeakSet === 'function') ? new WeakSet() : null;

    function diaDe(d) {
        return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    }
    function cubo(dia) { return cubos[dia] || (cubos[dia] = { a: {}, h: {} }); }
    function entrada(c, k) { return c.a[k] || (c.a[k] = { s: 0, n: 0 }); }

    /* ── Actividad (también dentro de los iframes) ── */
    function actividad() {
        ultimaActividad = Date.now();
        if (!tramo) pronto();          /* vuelve tras estar parado: empieza ya, no en el próximo paso */
    }
    function clic() { ultimaActividad = Date.now(); pronto(); }   /* puede haber cambiado de app */
    var MOVIMIENTO = ['pointermove', 'wheel', 'touchstart', 'scroll'];
    var PULSACION  = ['pointerdown', 'keydown'];
    function escuchar(doc) {
        if (!doc || (docsVistos && docsVistos.has(doc))) return;
        if (docsVistos) docsVistos.add(doc);
        try {
            MOVIMIENTO.forEach(function (ev) { doc.addEventListener(ev, actividad, { passive: true, capture: true }); });
            PULSACION.forEach(function (ev) { doc.addEventListener(ev, clic, { passive: true, capture: true }); });
        } catch (_) {}
    }
    function escucharIframes() {
        var ifr = document.getElementsByTagName('iframe');
        for (var i = 0; i < ifr.length; i++) {
            try { escuchar(ifr[i].contentDocument); } catch (_) { /* otro origen (YouTube…) */ }
        }
    }
    function pronto() {
        if (pendiente) return;
        pendiente = setTimeout(function () { pendiente = null; paso(); }, 250);
    }

    /* ── Tramos ── */
    /* Reparte [desde, hasta) entre las horas (y días) del reloj local. */
    function sumar(app, desde, hasta) {
        while (desde < hasta) {
            var d = new Date(desde);
            var finHora = new Date(d.getFullYear(), d.getMonth(), d.getDate(), d.getHours() + 1).getTime();
            var t = Math.min(hasta, finHora);
            var s = (t - desde) / 1000;
            var c = cubo(diaDe(d));
            entrada(c, app).s += s;
            c.h[d.getHours()] = (c.h[d.getHours()] || 0) + s;
            desde = t;
        }
    }
    function cerrarTramo(hasta) {
        if (tramo && hasta > tramo.desde) sumar(tramo.app, tramo.desde, hasta);
        tramo = null;
    }
    /* Corta el tramo en curso (para mandar lo que lleva) y sigue con otro. */
    function cortar() {
        if (!tramo) return;
        var app = tramo.app, ahora = Date.now();
        cerrarTramo(ahora);
        tramo = { app: app, desde: ahora };
    }
    function contando(ahora) {
        if (document.visibilityState !== 'visible') return false;
        if (ahora - ultimaActividad >= INACTIVO) return false;
        /* Sin foco = otra ventana delante (otro programa). hasFocus() también
           es true si el foco está en un iframe de dentro. */
        try { if (!document.hasFocus()) return false; } catch (_) {}
        return true;
    }
    function paso() {
        var ahora = Date.now();
        /* Si el navegador ha dormido la pestaña (los pasos no llegan), el
           tramo acaba en el último paso que sí llegó: el hueco no cuenta. */
        if (tramo && ahora - ultimoPaso > PASO_MS * 3) cerrarTramo(ultimoPaso);
        ultimoPaso = ahora;
        escucharIframes();
        var app = null;
        if (contando(ahora)) {
            try { app = appActual(); } catch (_) {}
            app = app || '_inicio';
        }
        if (tramo && app !== tramo.app) {
            /* Parado por inactividad: el tramo acaba cuando vencieron los
               5 min, no en este paso. */
            var fin = (app === null && ahora - ultimaActividad >= INACTIVO) ? ultimaActividad + INACTIVO : ahora;
            cerrarTramo(Math.max(tramo.desde, Math.min(fin, ahora)));
        }
        if (app !== null && !tramo) tramo = { app: app, desde: ahora };
    }

    /* ── Guardado local (lo que aún no se ha mandado) ── */
    function claveLocal() { return usuario ? 'melonUso:' + usuario : ''; }
    function mezclar(destino, origen) {
        Object.keys(origen || {}).forEach(function (dia) {
            var o = origen[dia], c = destino[dia] || (destino[dia] = { a: {}, h: {} });
            Object.keys(o.a || {}).forEach(function (k) {
                var e = c.a[k] || (c.a[k] = { s: 0, n: 0 });
                e.s += +o.a[k].s || 0; e.n += +o.a[k].n || 0;
            });
            Object.keys(o.h || {}).forEach(function (h) { c.h[h] = (c.h[h] || 0) + (+o.h[h] || 0); });
        });
        return destino;
    }
    function leerLocal() {
        var k = claveLocal();
        if (!k) return null;
        try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (_) { return null; }
    }
    /* Lo de esta pestaña se suma a lo guardado (puede haber otra pestaña
       que también guarde) y aquí se queda vacío. */
    function guardar() {
        var k = claveLocal();
        if (!k || !Object.keys(cubos).length) return false;
        try {
            localStorage.setItem(k, JSON.stringify(mezclar(leerLocal() || {}, cubos)));
            cubos = {};
            return true;
        } catch (_) { return false; }
    }
    /* Lo guardado pasa a esta pestaña (y se borra, para no mandarlo dos veces). */
    function reclamar() {
        var k = claveLocal(), g = leerLocal();
        if (!g) return;
        try { localStorage.removeItem(k); } catch (_) {}
        mezclar(cubos, g);
    }

    /* ── Envío ── */
    /* Segundos enteros: lo que no llega a un segundo se queda para el
       siguiente envío (así no se pierde nada redondeando). */
    function preparar() {
        var b = [], total = 0;
        Object.keys(cubos).sort().forEach(function (dia) {
            var c = cubos[dia], a = {}, h = {}, hay = false;
            Object.keys(c.a).forEach(function (k) {
                var s = Math.floor(c.a[k].s), n = c.a[k].n;
                if (s > 0 || n > 0) { a[k] = [s, n]; c.a[k].s -= s; c.a[k].n = 0; total += s; hay = true; }
            });
            Object.keys(c.h).forEach(function (x) {
                var s = Math.floor(c.h[x]);
                if (s > 0) { h[x] = s; c.h[x] -= s; hay = true; }
            });
            if (hay) b.push({ d: dia, a: a, h: h });
        });
        /* Fuera los días que ya solo tienen restos de menos de 1 s. */
        var hoy = diaDe(new Date());
        Object.keys(cubos).forEach(function (dia) { if (dia !== hoy) delete cubos[dia]; });
        return b.length ? { cuerpo: JSON.stringify({ p: plataforma, b: b.slice(-8) }), total: total } : null;
    }
    function segundosPendientes() {
        var t = 0;
        Object.keys(cubos).forEach(function (dia) { Object.keys(cubos[dia].a).forEach(function (k) { t += cubos[dia].a[k].s; }); });
        return t;
    }
    function mandar(cuerpo, beacon) {
        if (beacon && navigator.sendBeacon) {
            try { if (navigator.sendBeacon(URL_ENVIO, new Blob([cuerpo], { type: 'application/json' }))) return; } catch (_) {}
        }
        try {
            fetch(URL_ENVIO, { method: 'POST', credentials: 'same-origin', keepalive: true,
                headers: { 'Content-Type': 'application/json' }, body: cuerpo }).catch(function () {});
        } catch (_) {}
    }
    function enviarPeriodico() {
        paso(); cortar(); reclamar();
        var p = preparar();
        if (p) mandar(p.cuerpo, false);
    }
    function alEsconder() {
        paso(); cerrarTramo(Date.now());
        if (!guardar()) { var p = preparar(); if (p) mandar(p.cuerpo, true); }
    }
    function alCerrar() {
        cerrarTramo(Date.now()); reclamar();
        /* Poco tiempo: se guarda y va en la próxima visita (una petición
           menos). Sin usuario no se puede guardar: se manda. */
        if (segundosPendientes() < MIN_BEACON && guardar()) return;
        var p = preparar();
        if (p) mandar(p.cuerpo, true);
    }

    window.MelonUso = {
        iniciar: function (op) {
            op = op || {};
            if (op.plataforma) plataforma = op.plataforma;
            if (typeof op.appActual === 'function') appActual = op.appActual;
            if (op.url) URL_ENVIO = op.url;
            if (op.usuario) usuario = String(op.usuario);
            escuchar(document);
            setInterval(paso, PASO_MS);
            setInterval(enviarPeriodico, ENVIO_MS);
            /* Lo que quedó guardado de la última vez sale en el primer envío
               (a los 15 s, no en la carga, que ya pide bastante). */
            setTimeout(function () { if (leerLocal()) enviarPeriodico(); }, 15000);
            window.addEventListener('focus', pronto);
            window.addEventListener('blur', pronto);
            window.addEventListener('pagehide', alCerrar);
            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'hidden') alEsconder(); else pronto();
            });
            paso();
        },
        apertura: function (k) {
            if (!k) return;
            entrada(cubo(diaDe(new Date())), k).n++;
            pronto();                  /* la app recién abierta pasa delante */
        },
        /* Para las pruebas: lo que lleva contado sin mandar. */
        _estado: function () { return { tramo: tramo, cubos: JSON.parse(JSON.stringify(cubos)), guardado: leerLocal() }; }
    };
})();
