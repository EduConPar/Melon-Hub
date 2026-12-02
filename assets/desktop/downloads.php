<?php
/* ──────────────────────────────────────────────────────────────────────
   Instalables de la app de escritorio (electron/)
   ──────────────────────────────────────────────────────────────────────
   Viven en GitHub Releases del repo (los sube electron/build.sh --publish)
   con nombres fijos, así que el enlace no cambia entre versiones.

   Cada entorno descarga la build que apunta a su propia web: la de dev
   abre melonhubdev.melonhub.es (release `escritorio-dev`) y la de
   producción, melonhub.es (release `escritorio`; build.sh --prod).
   Desde la 0.3.12 la de dev es otra app, "Melon Hub Dev", con sus propios
   nombres de archivo: se instala junto a la normal sin pisarla.
   ────────────────────────────────────────────────────────────────────── */
require_once dirname(__DIR__) . '/dev-build.php';

/* [formato => URL]. 'windows' y 'linux' son las descargas por defecto de
   cada sistema; 'linux-appimage', la alternativa para Linux sin Flatpak. */
function desktopDownloads(): array {
    $tag = MELON_DEV_BUILD ? 'escritorio-dev' : 'escritorio';
    $base = 'https://github.com/EduConPar/Scrapbook-Online/releases/download/' . $tag . '/';
    $nombre = MELON_DEV_BUILD ? 'MelonHubDev' : 'MelonHub';
    return [
        'windows'        => $base . $nombre . '-Setup.exe',
        'linux'          => $base . $nombre . '.flatpak',
        'linux-appimage' => $base . $nombre . '.AppImage',
    ];
}

/* Sistemas con descarga (para el aviso del haro). */
function desktopDownloadSystems(): array {
    return array_values(array_intersect(['windows', 'linux'], array_keys(desktopDownloads())));
}
