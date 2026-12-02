/* ──────────────────────────────────────────────────────────────────────
   GOOGLE DRIVE (Galería, D&D, Dibujo, Capturas del perfil)
   ──────────────────────────────────────────────────────────────────────
   Google no deja iniciar sesión dentro de Electron: con el user-agent de
   Electron la página de accounts.google.com se queda en blanco tras
   pulsar "Siguiente", y disfrazado de Chrome o Firefox sale "Es posible
   que el navegador o la aplicación no sean seguros" (probado el 2/12/2026
   en el pod de Electron). Así que el inicio de sesión va por el navegador
   del sistema y el token vuelve por un servidor local:
     1. La web pide un token (melon:google-token) desde un clic: la pide
        el falso google.accounts.oauth2 de assets/js/gdrive-desktop.js.
     2. Aquí se abre un servidor en 127.0.0.1 (puerto libre) y el
        navegador en <web>/assets/google-desktop.php?port=…&state=…&scope=…
     3. Esa página (en un navegador de verdad) pide el token con Google
        Identity Services y salta a http://127.0.0.1:<puerto>/#state=…&
        access_token=… (en el fragmento: no queda en ningún log).
     4. La página del servidor local lo manda por POST, el servidor
        comprueba el state y devuelve el token a la web.
   Una petición a la vez: otra nueva cancela la anterior. Se rinde a los
   5 minutos. Sin refresh tokens (haría falta el secreto del cliente en la
   app): el token dura 1 h y luego se vuelve a conectar con un clic.
   ────────────────────────────────────────────────────────────────────── */
const { ipcMain, shell } = require('electron');
const http = require('http');
const crypto = require('crypto');

const TIMEOUT_MS = 5 * 60 * 1000;
/* Solo permisos de Google; nada de cadenas raras en la URL. */
const SCOPE_RE = /^https:\/\/www\.googleapis\.com\/auth\/[a-z0-9._\/-]+( https:\/\/www\.googleapis\.com\/auth\/[a-z0-9._\/-]+)*$/i;

let appOrigin = null, openMain = () => {};
let pending = null;   // { server, state, resolve, timer }

const DONE_PAGE = `<!doctype html><meta charset="utf-8"><title>Melon Hub</title>
<body style="margin:0;height:100vh;display:flex;align-items:center;justify-content:center;
             background:#1a1a1a;color:#ddd;font:15px system-ui,sans-serif;text-align:center">
<div><p style="font-size:40px;margin:0">🍈</p><p id="m">Conectando…</p></div>
<script>
var h = location.hash.slice(1);
history.replaceState(null, '', '/');
fetch('/token', { method: 'POST', body: h }).then(function (r) {
    document.getElementById('m').textContent = r.ok
        ? 'Google Drive conectado. Ya puedes cerrar esta pestaña y volver a Melon Hub.'
        : 'No se pudo conectar. Vuelve a Melon Hub e inténtalo otra vez.';
    if (r.ok) setTimeout(function () { window.close(); }, 1500);
}).catch(function () {
    document.getElementById('m').textContent = 'Melon Hub ya no está esperando. Vuelve a la app e inténtalo otra vez.';
});
</script>`;

function finish(result) {
    if (!pending) return;
    const p = pending;
    pending = null;
    clearTimeout(p.timer);
    try { p.server.close(); } catch (_) {}
    p.resolve(result);
}

function requestToken(scope) {
    if (typeof scope !== 'string' || !SCOPE_RE.test(scope)) {
        return Promise.resolve({ error: 'invalid_scope' });
    }
    finish({ error: 'cancelled' });

    return new Promise((resolve) => {
        const state = crypto.randomBytes(24).toString('hex');
        const server = http.createServer((req, res) => {
            if (req.method === 'GET' && req.url === '/') {
                res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' });
                res.end(DONE_PAGE);
                return;
            }
            if (req.method === 'POST' && req.url === '/token') {
                let body = '';
                req.on('data', (c) => { body += c; if (body.length > 8192) req.destroy(); });
                req.on('end', () => {
                    const q = new URLSearchParams(body);
                    if (!pending || pending.server !== server || q.get('state') !== state) {
                        res.writeHead(403); res.end(); return;
                    }
                    res.writeHead(204); res.end();
                    const error = q.get('error');
                    const token = q.get('access_token');
                    const expires = parseInt(q.get('expires_in'), 10);
                    if (error || !token) {
                        finish({ error: error || 'no_token' });
                    } else {
                        finish({ access_token: token, expires_in: expires > 0 ? expires : 3600, scope: q.get('scope') || scope });
                        openMain();
                    }
                });
                return;
            }
            res.writeHead(404); res.end();
        });
        server.on('error', () => finish({ error: 'server_error' }));
        server.listen(0, '127.0.0.1', () => {
            pending = {
                server, state, resolve,
                timer: setTimeout(() => finish({ error: 'timeout' }), TIMEOUT_MS),
            };
            const url = appOrigin + '/assets/google-desktop.php?' + new URLSearchParams({
                port: String(server.address().port), state, scope,
            });
            shell.openExternal(url).catch(() => finish({ error: 'no_browser' }));
        });
    });
}

function start(origin, opts = {}) {
    appOrigin = origin;
    if (opts.openMain) openMain = opts.openMain;
    ipcMain.handle('melon:google-token', (_e, scope) => requestToken(scope));
    ipcMain.on('melon:google-token-cancel', () => finish({ error: 'cancelled' }));
}

module.exports = { start };
