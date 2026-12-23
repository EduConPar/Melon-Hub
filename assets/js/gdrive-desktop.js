/* ─────────────────────────────────────────────────────────
   GOOGLE DRIVE EN LAS APPS (ESCRITORIO Y ANDROID)
   ─────────────────────────────────────────────────────────
   Google no deja iniciar sesión dentro de Electron: el popup de Google
   Identity Services se quedaba en blanco. En la app (0.3.13 o más, con
   melonDesktop.googleToken) este script pone su propio
   google.accounts.oauth2 (initTokenClient y revoke) que pide el token a
   la app, y la app hace el inicio de sesión en el navegador del sistema
   (electron/google-drive.js → assets/google-desktop.php). Así la Galería,
   D&D, Dibujo y las Capturas del perfil siguen igual que en la web.
   En la app de Android pasa algo parecido: el popup de Google se abre en
   el navegador del teléfono y, al elegir la cuenta, intenta contestar a
   una ventana que allí no existe (en blanco). Se usa la misma página
   (google-desktop.php?movil=1), que vuelve a la app con un intent://; lo
   recoge mobile.php (mhDriveVuelta) y llega aquí por localStorage.
   Fuera de las apps (o con una de escritorio más antigua) no hace nada.

   Cargarlo SIN async y ANTES del script de Google (gsi/client): cuando
   ese llega, sus asignaciones a google.accounts.oauth2.* chocan con los
   setters vacíos de aquí y se quedan las nuestras.

   Como el GIS de verdad, solo pide el token desde un clic (o tecla): el
   refresco "silencioso" de cada hora no puede abrir el navegador solo,
   así que avisa por error_callback (popup_failed_to_open) igual que un
   popup bloqueado, y la app enseña otra vez "Conectar".
   ───────────────────────────────────────────────────────── */
(function () {
    var md = null;
    try { md = window.melonDesktop || (window.parent !== window && window.parent.melonDesktop) || null; } catch (_) {}

    /* pedir(scope) → promesa con { access_token, expires_in, scope } o { error }. */
    var movil = /MelonHubApp/.test(navigator.userAgent);
    var pedir = null;
    if (md && typeof md.googleToken === 'function') pedir = function (scope) { return md.googleToken(scope); };
    else if (movil) pedir = pedirMovil;
    if (!pedir) return;

    /* ── Android ──
       melonDrive:pide   = { state, t }: lo que se está esperando; mobile.php
                           solo acepta una vuelta con ese state.
       melonDrive:vuelta = la respuesta. Si Android cerró la app mientras se
                           estaba en el navegador, se queda guardada y la
                           usa la siguiente petición. */
    var PIDE = 'melonDrive:pide', VUELTA = 'melonDrive:vuelta';
    var esperando = null;

    /* Respuesta guardada para ese permiso (se gasta al leerla). */
    function leerVuelta(scope) {
        var v = null;
        try { v = JSON.parse(localStorage.getItem(VUELTA) || 'null'); } catch (_) {}
        if (!v || v.pedido !== scope) return null;
        try { localStorage.removeItem(VUELTA); } catch (_) {}
        if (v.error) return { error: v.error };
        var quedan = Math.floor((v.expires_at - Date.now()) / 1000);
        return v.access_token && quedan > 60
            ? { access_token: v.access_token, expires_in: quedan, scope: v.scope }
            : null;
    }
    function hayVuelta() {
        try { return movil && !!localStorage.getItem(VUELTA); } catch (_) { return false; }
    }

    function pedirMovil(scope) {
        if (esperando) { esperando.resolve({ error: 'cancelled' }); esperando = null; }
        var guardada = leerVuelta(scope);
        if (guardada && !guardada.error) return Promise.resolve(guardada);
        return new Promise(function (resolve) {
            var state = Array.from(crypto.getRandomValues(new Uint8Array(24)), function (b) {
                return ('0' + b.toString(16)).slice(-2);
            }).join('');
            try { localStorage.setItem(PIDE, JSON.stringify({ state: state, scope: scope, t: Date.now() })); }
            catch (_) { resolve({ error: 'no_storage' }); return; }
            esperando = { scope: scope, resolve: resolve };
            /* Con www.: es la misma web, pero la app solo se queda dentro con
               melonhub.es a secas (allowNavigation), así que esto lo abre en el
               navegador. google-desktop.php quita el www. al llegar. */
            var a = document.createElement('a');
            a.href = 'https://www.' + location.host + '/assets/google-desktop.php?' +
                new URLSearchParams({ movil: '1', state: state, scope: scope });
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            document.body.appendChild(a);
            a.click();
            a.remove();
        });
    }
    /* mobile.php (la página de fuera) guarda la vuelta: avisa este evento. */
    if (movil) window.addEventListener('storage', function (e) {
        if (e.key !== VUELTA || !e.newValue || !esperando) return;
        var r = leerVuelta(esperando.scope);
        if (!r) return;
        var p = esperando;
        esperando = null;
        p.resolve(r);
    });

    /* Propiedad fija: el gsi/client no puede cambiarla (su setter no hace nada). */
    function fijar(obj, nombre, valor) {
        Object.defineProperty(obj, nombre, {
            get: function () { return valor; },
            set: function () {},
            enumerable: true,
            configurable: true
        });
        return valor;
    }

    var oauth2 = {};
    fijar(window, 'google', window.google || {});
    fijar(google, 'accounts', google.accounts || {});
    fijar(google.accounts, 'oauth2', oauth2);

    function llamar(fn, arg) {
        if (typeof fn === 'function') setTimeout(function () { fn(arg); }, 0);
    }

    fijar(oauth2, 'initTokenClient', function (cfg) {
        cfg = cfg || {};
        return {
            requestAccessToken: function (opts) {
                var activo = navigator.userActivation ? navigator.userActivation.isActive : true;
                if (!activo && !hayVuelta()) {
                    llamar(cfg.error_callback, { type: 'popup_failed_to_open', message: 'Hace falta un clic' });
                    return;
                }
                var scope = (opts && opts.scope) || cfg.scope;
                pedir(scope).then(function (r) {
                    if (r && r.access_token) {
                        llamar(cfg.callback, {
                            access_token: r.access_token,
                            expires_in: r.expires_in,
                            scope: r.scope || scope,
                            token_type: 'Bearer'
                        });
                    } else if (r && (r.error === 'cancelled' || r.error === 'timeout')) {
                        /* Otra petición la sustituyó o nadie volvió del navegador:
                           como cerrar el popup, no como un error de Google. */
                        llamar(cfg.error_callback, { type: 'popup_closed', message: r.error });
                    } else {
                        llamar(cfg.callback, { error: (r && r.error) || 'unknown_error' });
                    }
                }, function () {
                    llamar(cfg.callback, { error: 'unknown_error' });
                });
            }
        };
    });

    fijar(oauth2, 'revoke', function (token, done) {
        fetch('https://oauth2.googleapis.com/revoke?token=' + encodeURIComponent(token), {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' }
        }).then(function (r) {
            llamar(done, { successful: r.ok });
        }, function () {
            llamar(done, { successful: false });
        });
    });
})();
