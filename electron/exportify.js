/* ──────────────────────────────────────────────────────────────────────
   EXPORTIFY (importar playlists de Spotify)
   ──────────────────────────────────────────────────────────────────────
   Spotify ya no da apps de desarrollo sin Premium (y como mucho para 5
   usuarios), así que Melon Hub importa con el CSV de exportify.net, que
   tiene la suya. En la app no hace falta descargar ni subir nada:
     - Playlists → Importar → De Spotify → "Abrir exportify" abre
       exportify.net en una ventana de la app (melon:exportify-open).
     - Lo que se descarga ahí (el .csv de "Export" o el .zip de "Export
       All") no va a Descargas: se guarda en un temporal, se manda a la
       ventana principal (melon:exportify-file { name, data }) y se borra.
       El reproductor lo importa (apps/reproductor.php).
   La ventana va aparte de la de Melon Hub:
     - sesión propia (persist:exportify): recuerda el inicio de sesión de
       Spotify y solo se capturan SUS descargas;
     - sin preload: exportify no ve window.melonDesktop;
     - solo navega por exportify y el inicio de sesión de Spotify; el resto
       de enlaces (las canciones en open.spotify.com…) van al navegador.
   ────────────────────────────────────────────────────────────────────── */
const { app, BrowserWindow, ipcMain, session, shell } = require('electron');
const fsp = require('fs').promises;
const path = require('path');
const crypto = require('crypto');

const HOME = 'https://exportify.net/';
const PARTITION = 'persist:exportify';
/* exportify, el inicio de sesión de Spotify y el cierre de sesión
   (exportify abre www.spotify.com/logout en otra ventana). */
const HOSTS = ['exportify.net', 'accounts.spotify.com', 'challenge.spotify.com', 'www.spotify.com'];

let main = null, win = null, icon = null;

function allowed(url) {
    try {
        const u = new URL(url);
        return u.protocol === 'https:' && HOSTS.includes(u.hostname);
    } catch (_) {
        return false;
    }
}
function outside(url) {
    if (/^https?:\/\//i.test(url)) shell.openExternal(url);
}
function send(file) {
    if (main && !main.isDestroyed()) main.webContents.send('melon:exportify-file', file);
}

function open() {
    if (win && !win.isDestroyed()) {
        if (win.isMinimized()) win.restore();
        win.show();
        win.focus();
        return;
    }
    win = new BrowserWindow({
        width: 1100, height: 800, minWidth: 600, minHeight: 500,
        title: 'exportify — Importar de Spotify',
        icon,
        autoHideMenuBar: true,
        webPreferences: { partition: PARTITION, sandbox: true, contextIsolation: true, nodeIntegration: false },
    });
    win.setMenu(null);
    const wc = win.webContents;
    wc.setWindowOpenHandler(({ url }) => {
        if (allowed(url)) return { action: 'allow' };
        outside(url);
        return { action: 'deny' };
    });
    wc.on('will-navigate', (e, url) => {
        if (allowed(url)) return;
        e.preventDefault();
        outside(url);
    });
    win.on('closed', () => { win = null; });
    win.loadURL(HOME);
}

function start(mainWindow, iconPath) {
    main = mainWindow;
    icon = iconPath;
    session.fromPartition(PARTITION).on('will-download', (_e, item) => {
        const name = item.getFilename();
        const ext = path.extname(name).toLowerCase();
        if (ext !== '.csv' && ext !== '.zip') { item.cancel(); return; }
        const tmp = path.join(app.getPath('temp'), 'melonhub-exportify-' + crypto.randomBytes(6).toString('hex') + ext);
        item.setSavePath(tmp);
        item.once('done', async (_ev, state) => {
            try {
                if (state === 'completed') send({ name, data: await fsp.readFile(tmp) });
            } catch (_) {
                /* Si no se puede leer, la web no se entera: se puede volver a exportar. */
            }
            fsp.unlink(tmp).catch(() => {});
        });
    });
    /* Solo la ventana principal puede abrirla. */
    ipcMain.handle('melon:exportify-open', (e) => {
        if (!main || main.isDestroyed() || e.sender !== main.webContents) return false;
        open();
        return true;
    });
}

module.exports = { start };
