/* Puente entre la web y la app de escritorio (window.melonDesktop). La web
   lo usa para saber que corre dentro de la app y para el aviso de
   actualización del haro (desktop-base.php). */
const { contextBridge, ipcRenderer } = require('electron');

contextBridge.exposeInMainWorld('melonDesktop', {
    platform: process.platform,

    /* Actualizaciones (updater.js). cb recibe { status, version, percent,
       error } con status idle | available | downloading | error: primero
       el estado actual y después cada cambio. */
    onUpdate(cb) {
        ipcRenderer.on('melon:update', (_e, s) => cb(s));
        ipcRenderer.invoke('melon:update-state').then(cb).catch(() => {});
    },
    installUpdate() {
        return ipcRenderer.invoke('melon:update-install');
    },

    /* Reproductor de la ventana principal (apps/reproductor.php): manda lo
       que suena y obedece los botones del reproductor flotante. */
    setNowPlaying(info) {
        ipcRenderer.send('melon:now-playing', info);
    },
    onPlayerCommand(cb) {
        ipcRenderer.on('melon:player-command', (_e, action, value) => cb(action, value));
    },

    /* Descargar la canción que suena (download.js). info: { id, videoId,
       title, artist, album, cover, format: mp3 | m4a | wav, kbps }. Devuelve
       { ok, name, file } | { ok: false, error } | { ok: false, cancelled }.
       onDownloadProgress recibe { id, stage: setup | update | download |
       convert, percent }. */
    download(info) {
        return ipcRenderer.invoke('melon:download', info);
    },
    /* Audio original de una canción para el vídeo de "Compartir canción"
       (assets/js/melon-share.js): { ok, data: Uint8Array, ext } |
       { ok: false, error }. Desde la 0.3.12. */
    audioClip(videoId) {
        return ipcRenderer.invoke('melon:audio-clip', videoId);
    },
    cancelDownload(id) {
        ipcRenderer.send('melon:download-cancel', id);
    },
    onDownloadProgress(cb) {
        ipcRenderer.on('melon:download-progress', (_e, p) => cb(p));
    },

    /* Extras de escritorio (desktop-extras.js). notify: notificación del
       sistema { title, body } (solo sale si no se está mirando la app).
       setBadge: mensajes del chat sin leer en el icono de la bandeja.
       prepareDrag / startDrag: arrastrar una imagen fuera de la app como
       archivo (preparar al pulsarla, empezar al arrastrarla). */
    notify(n) {
        ipcRenderer.send('melon:notify', n);
    },
    setBadge(n) {
        ipcRenderer.send('melon:badge', n);
    },
    prepareDrag(url) {
        ipcRenderer.send('melon:drag-prepare', url);
    },
    startDrag(url) {
        ipcRenderer.send('melon:drag-start', url);
    },

    /* Enlaces melonhub://… y los de la web pulsados dentro de la app
       (links.js): cb recibe "<tipo>:<valor>" (melonOpenLink en
       desktop-base.php). Registrarlo avisa de que la página ya escucha. */
    onOpenLink(cb) {
        ipcRenderer.on('melon:open-link', (_e, link) => cb(link));
        ipcRenderer.send('melon:open-link-ready');
    },

    /* Importar de Spotify con exportify (exportify.js): open() abre
       exportify.net en una ventana de la app; onFile recibe cada .csv o
       .zip que se descarga ahí: { name, data: Uint8Array }. */
    exportify: {
        open() {
            return ipcRenderer.invoke('melon:exportify-open');
        },
        onFile(cb) {
            ipcRenderer.on('melon:exportify-file', (_e, f) => cb(f));
        },
    },

    /* Google Drive (google-drive.js, desde la 0.3.12): el inicio de sesión
       de Google va por el navegador del sistema. googleToken(scope) →
       { access_token, expires_in, scope } | { error }. Lo usa
       assets/js/gdrive-desktop.js. */
    googleToken(scope) {
        return ipcRenderer.invoke('melon:google-token', scope);
    },
    cancelGoogleToken() {
        ipcRenderer.send('melon:google-token-cancel');
    },

    /* Reproductor flotante (apps/mini-player.html, mini-player.js). */
    mini: {
        onState(cb) {
            ipcRenderer.on('melon:mini-state', (_e, s) => cb(s));
            ipcRenderer.invoke('melon:mini-get').then(cb).catch(() => {});
        },
        onLook(cb) {
            ipcRenderer.on('melon:mini-look', (_e, look) => cb(look));
        },
        command(action, value) {
            ipcRenderer.send('melon:mini-command', action, value);
        },
        openMain() {
            ipcRenderer.send('melon:mini-open-main');
        },
        minimize() {
            ipcRenderer.send('melon:mini-minimize');
        },
        close() {
            ipcRenderer.send('melon:mini-close');
        },
        fit(width, height) {
            ipcRenderer.send('melon:mini-fit', width, height);
        },
        /* La ventana se estira por los bordes (0.3.12): la página quita el
           tirador de la esquina. Con apps anteriores no existe y lo deja. */
        bordes: true,
        /* "🔗 Compartir…" del flotante abre el panel en la ventana
           principal (orden 'share', 0.3.12). Sin esto copia el enlace. */
        compartir: true,
    },
});
