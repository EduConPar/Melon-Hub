/* ─────────────────────────────────────────────────────────
   GOOGLE DRIVE EN LA APP DE ESCRITORIO
   ─────────────────────────────────────────────────────────
   Google no deja iniciar sesión dentro de Electron: el popup de Google
   Identity Services se quedaba en blanco. En la app (0.3.12 o más, con
   melonDesktop.googleToken) este script pone su propio
   google.accounts.oauth2 (initTokenClient y revoke) que pide el token a
   la app, y la app hace el inicio de sesión en el navegador del sistema
   (electron/google-drive.js → assets/google-desktop.php). Así la Galería,
   D&D, Dibujo y las Capturas del perfil siguen igual que en la web.
   Fuera de la app (o con una app más antigua) no hace nada.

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
    if (!md || typeof md.googleToken !== 'function') return;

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
                if (!activo) {
                    llamar(cfg.error_callback, { type: 'popup_failed_to_open', message: 'Hace falta un clic' });
                    return;
                }
                var scope = (opts && opts.scope) || cfg.scope;
                md.googleToken(scope).then(function (r) {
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
