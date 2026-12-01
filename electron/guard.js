/* ──────────────────────────────────────────────────────────────────────
   VIGILANTE DE VENTANAS
   ──────────────────────────────────────────────────────────────────────
   Si el proceso que pinta una página (renderer) muere —falta de memoria,
   un fallo de Chromium, el sistema lo mata…— Electron no hace nada: la
   ventana se queda con su color de fondo (gris oscuro en la principal) y
   sin responder hasta que se cierra la app. El proceso principal sigue
   vivo y atendiendo al gestor de ventanas, así que el sistema tampoco
   avisa de que la app no responde. Lo mismo si la página se cuelga en un
   bucle de JS: Electron solo emite 'unresponsive'.

   Aquí se vigilan todas las ventanas de la app (la principal, el
   flotante, las de OAuth, la oculta de conversión…):
     - renderer muerto → se recarga la página sola;
     - página colgada más de HANG_GRACE_MS tras el aviso 'unresponsive'
       → se mata el renderer y se recarga (salvo con las herramientas de
       desarrollador abiertas: un punto de parada también la "cuelga");
     - más de MAX_CRASHES caídas en CRASH_WINDOW_MS → en vez de recargar
       en bucle, una página de error con "Reintentar";
     - el proceso de la GPU muere → Chromium lo vuelve a lanzar, pero en
       Linux las ventanas pueden quedarse en negro hasta que se repintan:
       se fuerza el repintado.
   Cada caída se apunta en userData/crash-log.txt (con el motivo y el
   código de salida) para poder ver luego qué pasó.
   ────────────────────────────────────────────────────────────────────── */
const { app } = require('electron');
const path = require('path');
const fs = require('fs');

const HANG_GRACE_MS   = 10000;
const MAX_CRASHES     = 3;
const CRASH_WINDOW_MS = 2 * 60 * 1000;
const LOG_MAX_BYTES   = 200 * 1024;

let quitting = false;

function log(msg) {
    try {
        const file = path.join(app.getPath('userData'), 'crash-log.txt');
        /* Que no crezca sin fin: si pasa del límite se empieza de cero. */
        try { if (fs.statSync(file).size > LOG_MAX_BYTES) fs.unlinkSync(file); } catch (_) {}
        fs.appendFileSync(file, `${new Date().toISOString()} v${app.getVersion()} ${process.platform} ${msg}\n`);
    } catch (_) { /* no es grave */ }
}

function errorPage(url) {
    const html = `<!doctype html><meta charset="utf-8"><title>Melon Hub</title>
<body style="margin:0;height:100vh;display:flex;align-items:center;justify-content:center;
             background:#1a1a1a;color:#ddd;font:15px system-ui,sans-serif;text-align:center">
<div><p style="font-size:40px;margin:0">🍈</p>
<p>Melon Hub ha dejado de funcionar varias veces seguidas.</p>
<button onclick="location.href=${JSON.stringify(url)}"
        style="font:inherit;padding:6px 18px;cursor:pointer">Reintentar</button></div>`;
    return 'data:text/html;charset=utf-8,' + encodeURIComponent(html);
}

function watch(win) {
    const wc = win.webContents;
    let crashes = [];
    let hangTimer = null;
    let lastUrl = '';

    const clearHang = () => { clearTimeout(hangTimer); hangTimer = null; };
    const alive = () => !quitting && !win.isDestroyed() && !wc.isDestroyed();

    /* La última dirección buena (no la página de error) para recargar y
       para el "Reintentar". */
    wc.on('did-navigate', (_e, url) => { if (!url.startsWith('data:')) lastUrl = url; });

    wc.on('render-process-gone', (_e, details) => {
        clearHang();
        if (!alive() || details.reason === 'clean-exit') return;
        log(`renderer ${details.reason} (exit ${details.exitCode}) ${lastUrl || wc.getURL()}`);

        const now = Date.now();
        crashes = crashes.filter(t => now - t < CRASH_WINDOW_MS);
        crashes.push(now);
        /* Un respiro antes de recargar: recargar en el mismo tick del
           evento a veces deja la ventana igual de muerta. */
        setTimeout(() => {
            if (!alive()) return;
            const url = lastUrl || wc.getURL();
            if (crashes.length > MAX_CRASHES) {
                crashes = [];
                wc.loadURL(errorPage(url));
            } else if (url) {
                wc.loadURL(url);
            } else {
                wc.reload();
            }
        }, 500);
    });

    wc.on('unresponsive', () => {
        if (hangTimer || !alive()) return;
        hangTimer = setTimeout(() => {
            hangTimer = null;
            if (!alive() || wc.isDevToolsOpened()) return;
            log(`colgada más de ${HANG_GRACE_MS / 1000}s tras 'unresponsive' ${wc.getURL()}`);
            /* Esto dispara 'render-process-gone' (reason 'killed'), que recarga. */
            wc.forcefullyCrashRenderer();
        }, HANG_GRACE_MS);
    });
    wc.on('responsive', clearHang);
    win.on('closed', clearHang);
}

function start() {
    app.on('before-quit', () => { quitting = true; });
    app.on('browser-window-created', (_e, win) => watch(win));

    app.on('child-process-gone', (_e, details) => {
        if (quitting || details.type !== 'GPU') return;
        log(`GPU ${details.reason} (exit ${details.exitCode})`);
        /* Chromium relanza la GPU solo; aquí se fuerza el repintado de
           todas las ventanas para que no se queden en negro. */
        setTimeout(() => {
            for (const w of require('electron').BrowserWindow.getAllWindows()) {
                if (!w.isDestroyed()) w.webContents.invalidate();
            }
        }, 1000);
    });
}

module.exports = { start };
