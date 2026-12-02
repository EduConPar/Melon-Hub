/* ──────────────────────────────────────────────────────────────────────
   Enlaces melonhub://<tipo>/<valor> (ver assets/links.php en la web)
   ──────────────────────────────────────────────────────────────────────
   La web comparte enlaces normales (enlace.php?perfil=…); esa página
   prueba melonhub://… y, si la app está instalada, el sistema la abre
   con el enlace como argumento:
     - Windows: lo registra el instalador (package.json → build.protocols)
       y setAsDefaultProtocolClient para las instalaciones de antes.
     - Flatpak: MimeType=x-scheme-handler/melonhub en el .desktop.
     - AppImage: solo si el sistema la tiene integrada (no hay .desktop
       instalado al que apuntar).
   El enlace llega en process.argv (app cerrada) o en second-instance (app
   abierta). Se pasa a la página como "<tipo>:<valor>" (melonOpenLink en
   desktop-base.php) sin recargarla, para no cortar la música; si la
   página aún no está lista (o es una versión vieja de la web), se carga
   index.php?abrir=… y el escritorio lo abre al entrar.
   Los enlaces de la web pulsados dentro de la app (chat, posts…) se
   cortan aquí y se abren igual, sin pasar por enlace.php.
   enlace.php añade ?n=<código>&s=<web>: se avisa a <web>/assets/
   link-ack.php con el código para que la pestaña del navegador sepa que
   la app lo ha abierto y no siga también a la web. Solo a webs de Melon
   Hub (o la de la app), por si alguien manda un melonhub:// con otra.
   ────────────────────────────────────────────────────────────────────── */
const { app, ipcMain, net } = require('electron');

/* melonhub-dev en Melon Hub Dev (build.sh): así la de dev no le quita los
   enlaces a la normal si están las dos instaladas. */
const SCHEME = require('./package.json').melonhub.scheme || 'melonhub';

/* Igual que melonParseLink (assets/links.php). */
const VALID = {
    perfil:   /^[A-Za-z0-9_-]{1,50}$/,
    escuchar: /^[A-Za-z0-9_-]{1,50}$/,
    cancion:  /^[A-Za-z0-9_-]{11}$/,
    album:    /^[a-z]{2,12}:[A-Za-z0-9_-]{1,80}$/,
    playlist: /^[0-9]{1,10}$/,
    mix:      /^[a-f0-9]{10}$/,      /* mix compartido (api.php share-mix) */
    torneo:   /^[0-9]{1,10}$/,      /* ajedrez (melonOpenLink → Juegos) */
    reto:     /^[a-z0-9]{10}$/,
};

/* t: segundo donde empieza la canción ("Empezar en" de Compartir), que
   viaja como "cancion:<id>@<t>". */
function check(tipo, valor, t) {
    if (!(VALID[tipo] && VALID[tipo].test(valor))) return null;
    const desde = tipo === 'cancion' && /^[0-9]{1,5}$/.test(t || '') && Number(t) > 0 ? '@' + Number(t) : '';
    return tipo + ':' + valor + desde;
}

/* melonhub://perfil/user2 → "perfil:user2" */
function fromProtocol(url) {
    try {
        const u = new URL(url);
        if (u.protocol !== SCHEME + ':') return null;
        const valor = decodeURIComponent(u.pathname.replace(/^\/+/, '').replace(/\/+$/, ''));
        return check(u.hostname, valor, u.searchParams.get('t'));
    } catch (_) {
        return null;
    }
}

/* Enlaces de la propia web: enlace.php?<tipo>=… y el index.php?escuchar=…
   del botón de la presencia de Discord. */
function fromWebUrl(url, origin) {
    try {
        const u = new URL(url);
        if (u.origin !== origin) return null;
        const p = u.searchParams;
        if (/\/enlace\.php$/.test(u.pathname)) {
            for (const tipo of Object.keys(VALID)) {
                if (p.has(tipo)) return check(tipo, p.get(tipo), p.get('t'));
            }
        }
        if (/\/(index\.php)?$/.test(u.pathname) && p.has('escuchar')) return check('escuchar', p.get('escuchar'));
    } catch (_) { /* no es un enlace */ }
    return null;
}

const ACK_HOSTS = ['melonhub.es', 'melonhubdev.melonhub.es'];

/* Avisa a la web del enlace (link-ack.php) de que la app lo ha recibido. */
function ack(url, base) {
    try {
        const u = new URL(url);
        const n = u.searchParams.get('n') || '';
        const host = u.searchParams.get('s') || '';
        if (!/^[a-f0-9]{24}$/.test(n)) return;
        const own = new URL(base);
        const target = host === own.host ? own.origin
            : ACK_HOSTS.includes(host) ? 'https://' + host : null;
        if (!target) return;
        net.fetch(target + '/assets/link-ack.php?n=' + n, { method: 'POST' }).catch(() => {});
    } catch (_) { /* sin aviso: la pestaña seguirá a la web */ }
}

/* Avisa de todos los melonhub:// que traiga la línea de órdenes. */
function ackArgv(argv, base) {
    for (const a of argv || []) {
        if (typeof a === 'string' && a.toLowerCase().startsWith(SCHEME + '://')) ack(a, base);
    }
}

function fromArgv(argv) {
    for (const a of argv || []) {
        if (typeof a === 'string' && a.toLowerCase().startsWith(SCHEME + '://')) {
            const l = fromProtocol(a);
            if (l) return l;
        }
    }
    return null;
}

/* Primera página: con enlace, index.php?abrir=… (el escritorio lo abre). */
function startUrl(base, argv) {
    const l = fromArgv(argv);
    return l ? new URL('index.php?abrir=' + encodeURIComponent(l), base).href : base;
}

let win = null;
let base = null;
let showMain = () => {};
let ready = false;   /* la página ha puesto melonDesktop.onOpenLink */

function open(link) {
    if (!link || !win || win.isDestroyed()) return;
    showMain();
    if (ready) win.webContents.send('melon:open-link', link);
    else win.loadURL(new URL('index.php?abrir=' + encodeURIComponent(link), base).href);
}

function start(mainWindow, startUrlBase, opts) {
    win = mainWindow;
    base = startUrlBase;
    showMain = (opts && opts.openMain) || showMain;

    /* Windows: también para quien instaló antes de existir los enlaces. */
    if (process.platform === 'win32' && app.isPackaged) {
        try { app.setAsDefaultProtocolClient(SCHEME); } catch (_) {}
    }

    /* Cada página nueva de la ventana vuelve a avisar cuando escucha. */
    win.webContents.on('did-navigate', () => { ready = false; });
    ipcMain.on('melon:open-link-ready', (e) => {
        if (win && !win.isDestroyed() && e.sender === win.webContents) ready = true;
    });
}

module.exports = { start, open, fromArgv, fromWebUrl, startUrl, ackArgv };
