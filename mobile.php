<?php
/* ──────────────────────────────────────────────────────────────────────
   MOBILE.PHP — Entrada móvil estilo "feature phone" (Nokia/Symbian).
   ──────────────────────────────────────────────────────────────────────
   - Lista de apps en orden alfabético, una por fila.
   - Sin escritorio, sin carpetas, sin arrastrar iconos.
   - Reloj y fecha en la barra de estado superior.
   - Manifest PWA + banner de instalación (Android Chrome via
     beforeinstallprompt; iOS Safari muestra instrucciones manuales).
   - Sesión persistente 30 días → al abrir la PWA va directo aquí sin
     pedir login si el usuario ya entró alguna vez en este dispositivo.
   ────────────────────────────────────────────────────────────────────── */
require_once __DIR__ . '/assets/mobile-detect.php';
setLongSessionCookie();
/* Cookie de bypass del interstitial de ngrok-free. Ver mobile-landing.php
   para detalle. Inocua fuera de túneles ngrok. */
setcookie('abuse_interstitial', 'true', [
    'expires'  => time() + 86400 * 30,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']),
    'samesite' => 'Lax',
]);
session_start();
require_once __DIR__ . '/assets/config.php';

/* MARCADOR PWA
   El start_url del manifest incluye ?pwa=1. Si llega esa marca,
   activamos $_SESSION['is_pwa'] = true para esta sesión: a partir de
   aquí, el usuario navega dentro de Melon Hub. Las navegaciones
   internas (sin ?pwa=1) seguirán siendo PWA gracias a la sesión. */
if (isset($_GET['pwa'])) {
    $_SESSION['is_pwa'] = true;
}

/* AUTO-LOGIN POR TOKEN
   Si la PWA fue instalada desde la landing, su start_url incluye
   ?t=TOKEN. Lo consumimos AQUÍ antes del check de sesión. Si el token
   es válido, montamos $_SESSION['user'] y redirigimos a la URL limpia
   (sin token, sin ?pwa) para no dejarlos en address bar / referers. */
if (isset($_GET['t']) && (!isset($_SESSION['user']) || !isset($loginUsers[$_SESSION['user']]))) {
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/assets/mobile-token.php';
    $userKey = mtConsumeToken($pdo, (string)$_GET['t']);
    if ($userKey !== null && isset($loginUsers[$userKey])) {
        $_SESSION['user'] = $userKey;
    }
}
/* Si traemos ?pwa o ?t en la URL, redirigimos a la URL limpia. */
if (isset($_GET['pwa']) || isset($_GET['t'])) {
    header('Location: mobile.php');
    exit;
}

/* Sesión recordada (assets/remember-login.php): si el servidor borró la
   sesión de PHP, se rehace con el token de la cookie. Así la app de
   Android no pide entrar cada vez. */
if (!isset($_SESSION['user']) && !empty($_COOKIE['melon_remember'])) {
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/assets/remember-login.php';
    restoreRememberedLogin($pdo);
}
if (!isset($_SESSION['user']) || !isset($loginUsers[$_SESSION['user']])) {
    /* Móvil sin sesión → al login manual. La landing PWA (pitch +
       guía de instalación + register) sigue disponible vía el link
       "¿No tienes cuenta? Crear una nueva" del propio login-manual,
       o yendo a mobile-landing.php directo. Esto evita que cada vez
       que se abre la app deslogueado se tenga que ver la guía de
       instalación. */
    header('Location: login-manual.php');
    exit;
}

/* PWA hint — informativo, no estricto. Antes redirigíamos a la
   landing si is_pwa no estaba seteado, pero eso provocaba un bucle
   infinito cuando la PWA se abría sin sesión válida (mobile.php → no
   session → redirect landing → JS detecta standalone → redirect
   mobile.php?pwa=1 → no session → loop) y también impedía abrir la
   URL en navegador normal. Si tienen sesión, los dejamos pasar; el
   JS de abajo decide qué viewport meta usar según el modo display. */
$userKey   = $_SESSION['user'];
$userLabel = $loginUsers[$userKey]['label'];

/* Enlace compartido que espera desde index.php?abrir=… (assets/links.php):
   lo abre mOpenLink al cargar. */
require_once __DIR__ . '/assets/links.php';
$melonPendingLink = melonTakePendingLink();
if (isset($_GET['abrir'])) $melonPendingLink = melonParseLinkString((string)$_GET['abrir']) ?? $melonPendingLink;

$projectBaseUrl = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';

/* Dirección de la TV en la red de casa (LAN_URL en .env), para Smart TVs
   que no terminan el TLS moderno: HTTP plano por IP local. Sin ella, la
   de esta misma web (antes se adivinaba la IP del servidor, que en el
   hosting no es la de casa). */
$tvLanUrl = trim((string) env('LAN_URL', ''));

/* Token de dispositivo PARA EL MANIFEST. Si el usuario instala la PWA
   desde aquí (no desde la landing), también queremos que su start_url
   contenga el token y haga auto-login al abrirla — necesario en iOS
   16.4+ donde la PWA tiene cookie jar aislado del navegador.
   Cacheamos el token por sesión para no crear uno nuevo en cada
   render. */
$tokenForManifest = '';
if (empty($_SESSION['device_token'])) {
    require_once __DIR__ . '/db.php';
    require_once __DIR__ . '/assets/mobile-token.php';
    $uid = (int)$pdo->query('SELECT id FROM usuarios WHERE user_key = '
                            . $pdo->quote($userKey))->fetchColumn();
    if ($uid > 0) {
        $_SESSION['device_token'] = mtCreateToken($pdo, $uid, $_SERVER['HTTP_USER_AGENT'] ?? null);
    }
}
$tokenForManifest = (string)($_SESSION['device_token'] ?? '');

/* Lista de apps disponibles. Las marcadas como `external=true` abren en
   pestaña nueva. Las marcadas como `wip=true` son apps que en el
   escritorio existen como parciales (perfil, reproductor) y todavía no
   tienen entrada standalone para móvil — apuntan al placeholder. */
$apps = [
    ['name' => 'Calendario',   'url' => 'apps/mobile/calendario-mobile.php',                                    'emoji' => '📅', 'icon' => 'assets/img/appIcons/calendarioIcon.png',   'external' => false, 'wip' => false],
    ['name' => 'Chat',         'url' => 'apps/mobile/chat-mobile.php',                                          'emoji' => '💬', 'icon' => 'assets/img/appIcons/chatIcon.png',         'external' => false, 'wip' => false],
    ['name' => 'Companion',    'url' => 'apps/mobile/companion-mobile.php',                                     'emoji' => '💀', 'icon' => 'assets/img/appIcons/companionIcon.png',    'external' => false, 'wip' => false],
    ['name' => 'D&D',          'url' => 'apps/mobile/dnd-mobile.php',                                           'emoji' => '⚔',  'icon' => 'assets/img/appIcons/dndIcon.png',          'external' => false, 'wip' => false],
    ['name' => 'Dibujo',       'url' => 'apps/mobile/dibujo-mobile.php',                                        'emoji' => '✏️', 'icon' => 'assets/img/appIcons/drawingIcon.png',      'external' => false, 'wip' => false],
    ['name' => 'Galería',      'url' => 'apps/mobile/galeria-mobile.php',                                       'emoji' => '🖼', 'icon' => 'assets/img/appIcons/galeriaIcon.png',     'external' => false, 'wip' => false],
    ['name' => 'Juegos',       'url' => 'apps/mobile/juegos-mobile.php',                                        'emoji' => '🎮', 'icon' => 'assets/img/appIcons/juegosIcon.png',       'external' => false, 'wip' => false],
    ['name' => 'MelonArchive', 'url' => 'apps/mobile/melonarchive-mobile.php',                                  'emoji' => '📼', 'icon' => 'assets/img/appIcons/melonArchiveIcon.png', 'external' => false, 'wip' => false],
    ['name' => 'Música',       'url' => 'apps/mobile/musica-mobile.php',                                        'emoji' => '🎵', 'icon' => 'assets/img/appIcons/musicaIcon.png',       'external' => false, 'wip' => false],
    ['name' => 'Perfil',       'url' => 'apps/mobile/perfil-mobile.php',                                        'emoji' => '👤', 'icon' => 'assets/img/appIcons/profileIcon.png',      'external' => false, 'wip' => false],
    ['name' => 'Temas',        'url' => 'apps/mobile/temas-mobile.php',                                         'emoji' => '🎨', 'icon' => 'assets/img/appIcons/temasIcon.png',        'external' => false, 'wip' => false],
    ['name' => 'Tienda',       'url' => 'apps/mobile/tienda-mobile.php',                                        'emoji' => '🛒', 'icon' => 'assets/img/appIcons/tiendaIcon.png',       'external' => false, 'wip' => false],
];
usort($apps, fn($a, $b) => strcasecmp($a['name'], $b['name']));

/* db.php DEBE cargarse al scope de archivo ANTES de llamar a
   getUserImage(). Razón: getUserImage cae en _restorePhotoFromDb()
   cuando no encuentra la foto en uploads/profile-photos/, y esa función
   hace `require_once db.php` DENTRO de la función. Si la primera carga
   de db.php es desde dentro de una función, `$pdo = new PDO(...)` queda
   en scope local; el `require_once` posterior a scope de archivo es
   no-op (require_once ya cumplido), así que $pdo global nunca se
   asigna → fatal null en todos los queries posteriores. */
require_once __DIR__ . '/db.php';

/* Avatar del usuario para mostrar en la cabecera.
   Usamos getUserImage() (helper canónico en assets/config.php) para
   que la cascada sea correcta:
     1. uploads/profile-photos/{label}.{ext}  ← foto subida en registro
     2. Restaurar desde BD usuarios.photo_data si filesystem se purgó
     3. assets/img/{label}.{ext}              ← seeds shipped (Capi, Angie)
   Antes la cabecera solo miraba la opción 3, así que ningún usuario
   creado vía mobile-landing.php veía su avatar. */
$userImg = getUserImage($userLabel);

/* ── TEMA ACTIVO DEL USUARIO ──
   Misma lógica que desktop-base.php: cargamos el tema del usuario para
   aplicar su paleta de colores (border colors, accent, background…)
   sobre el look base de Win98. Si no tiene tema custom, body queda con
   los tokens por defecto de tokens.css. */
require_once __DIR__ . '/assets/themes/theme-helpers.php';
require_once __DIR__ . '/assets/php/active-interface.php';
/* db.php tiene que estar requerido al SCOPE de archivo (no dentro de
   funciones/closures) para que $pdo viva en $GLOBALS y la closure de
   sync de interfaz lo encuentre. Antes solo se requería en el branch
   de ?t= (token PWA) → en cargas normales $pdo era null → fatal. */
require_once __DIR__ . '/db.php';
/* Programa beta (assets/php/beta.php): con la suscripción, <html class="mh-beta">
   y window.MELON_BETA; lo marcado solo-beta solo se ve así. */
require_once __DIR__ . '/assets/php/beta.php';
$esBeta = melon_esBeta($pdo, $userKey);
$betaSuscrito = melon_betaSuscrito($pdo, $userKey);   /* Ajustes; en dev $esBeta es siempre true */
/* Versión nueva sin anunciar (assets/php/novedades.php): la dice el aviso. */
require_once __DIR__ . '/assets/php/novedades.php';
$novedad = nov_pendiente($pdo, (string)$userKey);
/* Modo dev (assets/php/modo-dev.php): la misma casilla que la del menú
   Inicio del escritorio, en Ajustes. Solo para quien tiene la tag y solo
   en la build normal (en la de dev ya está todo). */
require_once __DIR__ . '/assets/php/modo-dev.php';
[$esDevUsuario, $modoDev] = melon_estadoDev($pdo, $userKey);
$casillaModoDev = $esDevUsuario && !(defined('MELON_DEV_BUILD') && MELON_DEV_BUILD);
$funcionesDev = melon_funcionesDev($pdo, $userKey);
/* Melon Wrapped (assets/music/wrapped-fechas.php): en sus fechas, entrada
   en Ajustes para volver a abrirlo (el aviso push solo sale una vez). */
require_once __DIR__ . '/assets/music/wrapped-fechas.php';
/* Hasta lanzarlo (melon_wrappedParaTodos), solo con las funciones de dev. */
$wrappedDisponible = melon_wrappedDisponible() && (melon_wrappedParaTodos() || $funcionesDev);
$wrappedAnio = melon_wrappedAnio();

/* Aniversario de Melon (22 de diciembre): 1000 puntos al pulsar
   "Recibir" en el aviso (assets/php/aniversario.php).
   $anivEspera: cuándo pedir el aviso (null = hoy no toca). */
require_once __DIR__ . '/assets/php/aniversario.php';
$anivEspera = aniv_espera();
/* Objetos de evento en la tienda (assets/php/evento-tienda.php): el aviso
   que le toca, o los segundos que faltan si empieza en las próximas 24 h. */
require_once __DIR__ . '/assets/php/evento-tienda.php';
$eventoTienda = evt_pendiente($pdo, (string)$userKey);
$eventoEspera = evt_espera();

/* Timbre (assets/php/timbre.php): archivo estático del usuario que mira
   window.melonTimbre (assets/js/timbre.js) en vez de preguntar a cada API
   cada pocos segundos. Se crea ya si no existe y se lee lo que tiene ahora:
   es el punto de partida de la página. */
require_once __DIR__ . '/assets/php/timbre.php';
[$rtTimbre, $rtTimbreDatos] = (function () use ($pdo, $userKey) {
    $st = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
    $st->execute([$userKey]);
    $uid = (int)$st->fetchColumn();
    if ($uid <= 0) return ['', []];
    rt_asegurarUsuario($uid);
    $url = rt_urlUsuario($uid);
    $datos = json_decode((string)@file_get_contents(__DIR__ . '/' . $url), true);
    return [$url, is_array($datos) ? $datos : []];
})();

/* TV (reproductor → 📺, assets/music/tv-lib.php): archivos de rt/tv/ con
   cómo va la TV y su cola, y la hora del servidor para calcular por dónde
   va la canción. */
require_once __DIR__ . '/assets/music/tv-lib.php';
$tvRt = (function () use ($pdo, $userKey) {
    $st = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
    $st->execute([$userKey]);
    $uid = (int)$st->fetchColumn();
    return $uid > 0 ? ['estado' => tv_urlEstado($uid), 'cola' => tv_urlCola($uid)] : null;
})();

/* INTERFAZ POR USUARIO (mismo sync que desktop-base.php):
   SIEMPRE sincronizamos cookie ← BD. La slug vive directamente en
   user_settings.active_interface_slug (string JSON por CHECK constraint).
   Si no hay preferencia, fallback 'win98'. */
(function() use (&$pdo, $userKey) {
    /** @var PDO $pdo */
    $slug = 'win98';
    $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
    $stmt->execute([$userKey]);
    $uid = (int)($stmt->fetchColumn() ?: 0);
    if ($uid) {
        $stmt = $pdo->prepare("SELECT value FROM user_settings WHERE user_id = ? AND key_name = 'active_interface_slug'");
        $stmt->execute([$uid]);
        $raw = (string)$stmt->fetchColumn();
        if ($raw !== '') {
            $candidate = json_decode($raw, true);
            if (is_string($candidate) && $candidate !== ''
                && is_dir(__DIR__ . '/assets/interfaces/' . $candidate . '/')) {
                $slug = $candidate;
            }
        }
    }
    /* Vista previa de la tienda (active-interface.php): manda la suya. */
    $vp = melonVistaPrevia();
    if ($vp && $vp['tipo'] === 'interfaz') $slug = $vp['slug'];
    $currentCookie = $_COOKIE['activeInterface'] ?? '';
    if ($currentCookie !== $slug) {
        setcookie('activeInterface', $slug, [
            'expires'  => time() + 60 * 60 * 24 * 365,
            'path'     => '/',
            'secure'   => !empty($_SERVER['HTTPS']),
            'samesite' => 'Lax',
        ]);
        $_COOKIE['activeInterface'] = $slug;
    }
})();

/* FUENTE POR USUARIO/INTERFAZ (assets/php/fuentes.php; como
   desktop-base.php): la de la interfaz activa pasa de la BD a la cookie
   melonFuente, que lee emitInterfaceCss() aquí y en las apps del móvil
   (iframes). La de serie = sin cookie. */
(function() use (&$pdo, $userKey) {
    require_once __DIR__ . '/assets/php/fuentes.php';
    $stmt = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
    $stmt->execute([$userKey]);
    $uid = (int)($stmt->fetchColumn() ?: 0);
    $iface = getActiveInterface();
    $slug = melonFuenteActiva($pdo, $uid, $iface);
    /* Vista previa de una fuente (active-interface.php): manda la suya. */
    $vp = melonVistaPrevia();
    if ($vp && $vp['tipo'] === 'fuente') $slug = $vp['slug'];
    melonFuenteCookie($slug === melonFuenteDefecto($iface) ? '' : $slug);
})();

/* Tema por interfaz: lee cookie themeFor_<interface>, retrocompat con
   el global. Si no hay tema activo para esta interfaz, $activeTheme = ''
   y el browser cae a los tokens default del :root de la interfaz. */
$_activeInterface = getActiveInterface();
$_themeMeta       = getActiveThemeForInterface($userKey, $userLabel, $_activeInterface);
$activeTheme      = $_themeMeta['name'];
$activeThemeClass = $_themeMeta['className'];
$activeThemeCss   = $_themeMeta['cssRel'];
if ($activeThemeCss !== '' && !file_exists(__DIR__ . '/' . $activeThemeCss)) $activeThemeCss = '';
/* Retrocompat con código que pueda leer $_userThemes después. */
$_userThemes = loadUserThemes($userKey);
$wallpaper = getUserWallpaper($userLabel);

/* Color de fondo del tema del usuario para inyectar en
   <meta name="theme-color">. Android lo usa para tintar el área donde
   está la barra del SO en modo standalone — sin esto se queda el teal
   del default y no coincide con el tema. */
$themeBgColor = '#000000';   /* fallback por defecto = negro */
if ($activeTheme !== '' && isset($_userThemes['themes'][$activeTheme]['colors']['desktopBg'])) {
    $candidate = (string)$_userThemes['themes'][$activeTheme]['colors']['desktopBg'];
    /* Sanitizar: solo aceptamos un hex #RRGGBB o #RGB válido. */
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $candidate)) {
        $themeBgColor = $candidate;
    }
}

/* Delta de tamaño de fuente del tema activo (px). Default 0. Lo
   emitimos como `window.__fontScaleDelta` ANTES de cargar
   interface-loader.js — así font-scale.js lo lee al boot y el primer
   paint del shell + del iframe ya sale con el tamaño correcto. */
$activeFsDelta = 0;
if ($activeTheme !== '' && isset($_userThemes['themes'][$activeTheme]['colors']['fontDelta'])) {
    $activeFsDelta = (int)$_userThemes['themes'][$activeTheme]['colors']['fontDelta'];
    if ($activeFsDelta < -6) $activeFsDelta = -6;
    if ($activeFsDelta >  10) $activeFsDelta = 10;
}
?>
<!DOCTYPE html>
<html lang="es"<?= $esBeta ? ' class="mh-beta"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <script>
    /* Una carcasa nunca dentro de otra (14/11, bug "doble reproductor"):
       si una app del iframe acaba cargando mobile.php (la X de su barra de
       título, una sesión caducada que redirige aquí…), salía otra carcasa
       entera dentro, con su reproductor y su disco: dos discos, y lo que se
       ponía desde el widget y desde el buscador iba por reproductores
       distintos. Aquí se para antes de cargar nada (ni YouTube) y se pide a
       la de fuera que enseñe el menú. */
    (function(){
        try {
            if (window.parent === window || !window.parent.document.getElementById('shell-app')) return;
        } catch (_) { return; }   /* otro origen: no es una carcasa nuestra */
        try { window.parent.postMessage({ type: 'shell:menu' }, '*'); } catch (_) {}
        try { window.stop(); } catch (_) {}
        location.replace('about:blank');
    })();
    </script>
    <!-- Antes redirigíamos a la landing si NO estábamos en standalone
         (PWA instalada). Eso causaba dos problemas:
           - Bucle infinito al abrir la PWA sin sesión (las cookies se
             comparten en Android entre PWA y navegador y el ping-pong
             entre mobile.php y mobile-landing.php no terminaba).
           - Bloqueaba abrir la URL en navegador normal después de
             instalar la PWA.
         Política nueva: si tienes sesión, entras. La barra del
         navegador solo desaparecerá si abres desde el icono de la PWA
         (eso es una decisión del SO, no nuestra). -->
    <script>
    (function(){
        /* Marca cosmética: añade `is-standalone` al <html> para que el
           CSS pueda esconder elementos redundantes cuando estamos en
           PWA (por ejemplo, el banner "instala la app"). Sin redirect. */
        /* "MelonHubApp" en el User-Agent: la app de Android. */
        var sa = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
              || window.navigator.standalone === true
              || /MelonHubApp/.test(navigator.userAgent);
        if (sa) document.documentElement.classList.add('is-standalone');
        /* `is-native-app`: solo la app de Android (ahí la música sigue
           sonando fuera de la app y sobra la pantalla de bloqueo). */
        if (/MelonHubApp/.test(navigator.userAgent)) document.documentElement.classList.add('is-native-app');
    })();
    /* --mh-vh: viewport height en px sincronizado con window.innerHeight.
       Sobrevive al bfcache (al volver de otra app, refrescamos en
       `pageshow`) → el footer NO se queda descuelgado fuera del viewport. */
    (function(){
        function setVh(){
            document.documentElement.style.setProperty('--mh-vh', window.innerHeight + 'px');
        }
        setVh();
        window.addEventListener('resize', setVh);
        window.addEventListener('orientationchange', setVh);
        window.addEventListener('pageshow', setVh);
        window.addEventListener('visibilitychange', setVh);
    })();
    </script>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <!-- theme-color = mismo color que el fondo del tema del usuario,
         para que la barra del SO en Android no destaque. -->
    <meta name="theme-color" content="<?= htmlspecialchars($themeBgColor) ?>">
    <title>Melon Hub — <?= htmlspecialchars($userLabel) ?></title>
    <link rel="icon" href="assets/img/mobile/icon.png" type="image/png">
    <link rel="manifest" href="manifest.php<?= $tokenForManifest !== '' ? '?token=' . htmlspecialchars($tokenForManifest) : '' ?>">
    <?php require_once __DIR__ . '/assets/mobile-downloads.php'; suppressPwaInstallPrompt(); ?>
    <link rel="apple-touch-icon" href="assets/img/mobile/icon.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="Melon Hub">
    <!-- Mismo stack visual que el escritorio Win98 + tema del usuario -->
    <link rel="stylesheet" href="assets/css/98.css">
    <link rel="stylesheet" href="assets/css/tokens.css">
    <link rel="stylesheet" href="assets/css/base.css?v=<?= filemtime(__DIR__ . '/assets/css/base.css') ?>">
    <!-- Marcos de perfil en las fotos de los usuarios (data-marco-user) -->
    <link rel="stylesheet" href="assets/css/marcos.css?v=<?= @filemtime(__DIR__ . '/assets/css/marcos.css') ?>">
    <script src="assets/js/melon-marcos.js?v=<?= @filemtime(__DIR__ . '/assets/js/melon-marcos.js') ?>"></script>
    <script>try{if(localStorage.getItem('lcd-filter')!=='0'){var c=document.documentElement.classList;c.add('lcd-filter-on');if(window.top===window)c.add('lcd-filter-top');}}catch(e){}</script>
    <!-- Icon pack swap — debe cargar antes del primer render. -->
    <script src="assets/js/icon-pack.js"></script>
    <script src="assets/js/notif-sound.js"></script>
    <!-- "🔗 Copiar enlace" y el aviso junto al dedo (melonAviso) del menú del vinilo. -->
    <script src="assets/js/melon-links.js?v=<?= @filemtime(__DIR__ . '/assets/js/melon-links.js') ?>"></script>
    <!-- "🔗 Compartir…" de una canción (panel, historia en vídeo). -->
    <script src="assets/js/melon-share.js?v=<?= @filemtime(__DIR__ . '/assets/js/melon-share.js') ?>"></script>
    <script src="assets/js/uso-apps.js?v=<?= @filemtime(__DIR__ . '/assets/js/uso-apps.js') ?>"></script>
    <link rel="stylesheet" href="assets/css/themes.css">
    <link rel="stylesheet" href="assets/css/encuesta.css?v=<?= @filemtime(__DIR__ . '/assets/css/encuesta.css') ?>">
    <?php if ($activeThemeCss): ?>
    <link rel="stylesheet" id="active-theme-link" href="<?= htmlspecialchars($activeThemeCss); ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="assets/css/mobile-theme.css?v=<?= filemtime(__DIR__ . '/assets/css/mobile-theme.css') ?>">
    <!-- INTERFACE CSS: al final del head para sobreescribir Win98 base. -->
    <?php
        require_once __DIR__ . '/assets/php/active-interface.php';
        emitInterfaceCss('');
    ?>
    <!-- Delta de tamaño de fuente del tema activo, antes del loader
         para que font-scale.js lo lea ya correcto al boot. -->
    <script>window.__fontScaleDelta = <?= (int)$activeFsDelta ?>;</script>
    <script src="assets/js/interface-loader.js?v=fs1"></script>
    <link href="https://fonts.googleapis.com/css2?family=VT323&display=swap" rel="stylesheet">
    <style>
        /* Tweaks específicos de mobile.php — todo lo común vive en
           assets/css/mobile-theme.css. Aquí solo el ajuste de la lista
           de apps para que ocupe el flex restante. */
        .mh-apps { flex: 1; min-height: 0; }

        /* ── SPA SHELL ──
           Dos "vistas" superpuestas: el launcher y un iframe donde
           cargan las sub-apps. Al tap en una app icono → ocultamos el
           launcher y mostramos el iframe con la URL. Al volver al
           menú (postMessage desde la app) revertimos. La sesión, el
           player YT y el mini-player viven aquí y nunca se descargan
           → la música sigue sonando aunque navegues a otra app. */
        #shell-app {
            position: fixed;
            top: 0; left: 0; right: 0;
            bottom: 0;
            z-index: 60;
            background: var(--desktop-bg, #000);
        }
        #shell-app[hidden] { display: none !important; }
        #app-frame {
            width: 100%;
            height: 100%;
            border: 0;
            display: block;
            background: transparent;
        }

        /* ── PANEL DE AJUSTES (slide-up sheet) ──
           Backdrop fixed + ventana Win98 centrada que aparece al pulsar
           "⚙ Ajustes" del statusbar. Cada opción es un botón Win98
           grande. Al tap fuera o en X se cierra. */
        #mh-settings-backdrop {
            position: fixed; inset: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 80;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            box-sizing: border-box;
        }
        #mh-settings-backdrop.is-open { display: flex; }
        #mh-settings-panel {
            width: 100%;
            max-width: 340px;
            display: flex;
            flex-direction: column;
        }
        #mh-settings-panel .window-body {
            padding: 12px;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        #mh-settings-panel .mh-set-btn {
            display: flex; align-items: center; gap: 10px;
            min-height: 48px;
            font-size: 13px;
            text-align: left;
            padding: 8px 12px;
            text-decoration: none;
            color: var(--text, #000);
            background: var(--btn-bg, silver);
            box-shadow:
                inset -1px -1px var(--bezel-dark-1, #0a0a0a),
                inset  1px  1px var(--bezel-light-1, #fff),
                inset -2px -2px var(--bezel-dark-2, grey),
                inset  2px  2px var(--bezel-light-2, #dfdfdf);
            cursor: pointer;
            border: 0;
            box-sizing: border-box;
            width: 100%;
            font-family: inherit;
        }
        #mh-settings-panel .mh-set-btn:active {
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-2, grey);
            padding: 9px 11px 7px 13px;
        }
        #mh-settings-panel .mh-set-btn.danger { color: var(--error-text, #800000); }
        #mh-settings-panel .mh-set-emoji { font-size: 18px; line-height: 1; }
        /* Casilla del "Modo dev" (la .menu-casilla de base.css, la del menú Inicio). */
        #mh-settings-panel .mh-set-emoji .menu-casilla { display: inline-block; vertical-align: middle; }
        #mh-settings-panel .mh-set-text { flex: 1; min-width: 0; }
        #mh-settings-panel .mh-set-text small {
            display: block;
            font-size: 10px;
            color: var(--text-muted, #666);
            margin-top: 2px;
        }

        /* ── MODAL CAMBIAR CONTRASEÑA / REPORTES ── (igual estilo Win98) */
        #mh-cp-backdrop, #mh-rep-backdrop, #mh-cl-backdrop, #mh-beta-backdrop, #mh-enc-backdrop {
            position: fixed; inset: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 90;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            box-sizing: border-box;
        }
        #mh-cp-backdrop.is-open, #mh-rep-backdrop.is-open, #mh-cl-backdrop.is-open, #mh-beta-backdrop.is-open, #mh-enc-backdrop.is-open { display: flex; }
        #mh-enc-window { width: 100%; max-width: 380px; max-height: 88vh; display: flex; flex-direction: column; }
        #mh-enc-window .window-body { padding: 12px; overflow-y: auto; }
        #mh-beta-window { width: 100%; max-width: 340px; display: flex; flex-direction: column; }
        #mh-beta-window .window-body { padding: 14px; }
        #mh-beta-window p { margin: 0 0 8px; font-size: 12px; line-height: 1.45; }
        #mh-beta-actions { display: flex; justify-content: flex-end; gap: 6px; margin-top: 12px; }
        #mh-beta-actions button { min-height: 30px; }
        #mh-cl-window {
            width: 100%; max-width: 380px;
            max-height: 88vh;
            display: flex; flex-direction: column;
        }
        /* H1 = título de versión. Bezel hundido Win98 con fondo accent
           para que cada versión se vea como cabecera de sección
           inequívoca. */
        #mh-cl-body h1 {
            font-size: 17px;
            margin: 0 0 14px;
            padding: 10px 12px;
            background: var(--accent, #000080);
            color: var(--accent-text, #fff);
            box-shadow:
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  2px  2px var(--bezel-dark-2, grey),
                inset -2px -2px var(--bezel-light-2, #dfdfdf);
        }
        #mh-cl-body h2 { font-size: 14px; margin: 14px 0 8px; border-bottom: 1px solid var(--border, #808080); padding-bottom: 3px; }
        #mh-cl-body h3 { font-size: 12px; margin: 10px 0 4px; color: var(--text-muted, #444); }
        #mh-cl-body p  { margin: 0 0 8px; }
        #mh-cl-body ul, #mh-cl-body ol { margin: 0 0 8px; padding-left: 20px; }
        #mh-cl-body li { margin: 0 0 3px; }
        #mh-cl-body code { font-family: 'Lucida Console', Consolas, monospace; background: rgba(0,0,0,0.08); padding: 1px 4px; font-size: 11px; }
        #mh-cl-body pre { background: rgba(0,0,0,0.08); padding: 8px; overflow-x: auto; }
        #mh-cl-body pre code { background: transparent; padding: 0; }
        #mh-cl-body a { color: var(--accent, #000080); }
        /* HR = divisor doble Win98 (línea oscura + clara debajo) con
           margen amplio para airear las versiones. */
        #mh-cl-body hr {
            border: 0;
            border-top: 2px solid var(--bezel-dark-1, #0a0a0a);
            border-bottom: 2px solid var(--bezel-light-1, #fff);
            margin: 32px 0;
        }
        #mh-rep-window { width: 100%; max-width: 380px; max-height: 92vh; display: flex; flex-direction: column; }
        #mh-rep-window .window-body { padding: 12px; overflow-y: auto; }
        #mh-rep-window input[type="text"], #mh-rep-window textarea {
            font-size: 13px; padding: 4px 6px;
        }
        #mh-rep-status { font-size: 11px; min-height: 14px; margin: 6px 0 0; }
        /* Botones tipo (Bug/Sugerencia): el activo se destaca con
           fondo accent + bezel hundido para que sea inequívoco. */
        .mh-rep-type-btn { transition: none; }
        .mh-rep-type-btn.is-active {
            background: var(--accent, #000080) !important;
            color: var(--accent-text, #fff) !important;
            font-weight: bold;
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-2, grey) !important;
        }
        .mh-rep-type-btn:not(.is-active) { opacity: 0.85; }
        #mh-cp-window { width: 100%; max-width: 320px; display: flex; flex-direction: column; }
        #mh-cp-window .window-body {
            padding: 14px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        #mh-cp-window label { font-size: 11px; }
        #mh-cp-window input[type="password"] {
            width: 100%;
            box-sizing: border-box;
            min-height: 26px;
            font-size: 13px;
            margin-top: 3px;
        }
        #mh-cp-status { font-size: 11px; min-height: 14px; margin: 4px 0 0; }
        #mh-cp-actions {
            display: flex;
            justify-content: flex-end;
            gap: 6px;
            margin-top: 6px;
        }

        /* ── MODAL ELIMINAR CUENTA ── (mismo backdrop+ventana que cp). */
        #mh-del-backdrop {
            position: fixed; inset: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 91;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            box-sizing: border-box;
        }
        #mh-del-backdrop.is-open { display: flex; }
        #mh-del-window { width: 100%; max-width: 320px; display: flex; flex-direction: column; }
        #mh-del-window .window-body {
            padding: 14px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        #mh-del-window label { font-size: 11px; }
        #mh-del-window input[type="password"] {
            width: 100%;
            box-sizing: border-box;
            min-height: 26px;
            font-size: 13px;
            margin-top: 3px;
        }
        #mh-del-status { font-size: 11px; min-height: 14px; margin: 4px 0 0; }

        /* Modal notificaciones — reutiliza el patrón visual de #mh-cp. */
        #mh-notif-backdrop {
            position: fixed; inset: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 90;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            box-sizing: border-box;
        }
        #mh-notif-backdrop.is-open { display: flex; }
        #mh-notif-window { width: 100%; max-width: 340px; display: flex; flex-direction: column; }
        #mh-notif-window .window-body { padding: 14px; }
        #mh-notif-window .field-row { margin: 6px 0; }
        #mh-notif-window label { font-size: 11px; }

        /* ── BARRA DE TAREAS DE MÚSICA ──
           Sustituye al vinilo flotante (1/12), que tapaba la lista y las
           apps. Con algo en la cola, la barra de estado del menú
           ("⚙ Ajustes") se vuelve una barra de tareas Win98:
           [⚙ Ajustes][canción][bandeja]. Dentro de una app, #mu-task se
           muda a #mu-task-strip (fija abajo; el iframe acaba antes, así
           que no tapa nada) y, como allí no hay Ajustes, el botón de la
           canción ocupa toda la barra con el ecualizador y el tiempo
           dentro. Tocar la canción abre el reproductor grande. Son div
           (no button) para que 98.css no les pinte encima. */
        .mu-task {
            display: none;
            align-items: stretch;
            gap: 3px;
            height: 38px;
            margin: 0 1px;
            flex-shrink: 0;
        }
        body.mu-has-task .mh-statusbar { display: none; }
        body.mu-has-task .mu-task { display: flex; }
        .mu-task-set, .mu-task-song, .mu-task-tray {
            display: flex;
            align-items: center;
            box-sizing: border-box;
            color: var(--text, #000);
            font-family: inherit;
            cursor: pointer;
            -webkit-user-select: none;
            user-select: none;
            -webkit-tap-highlight-color: transparent;
        }
        .mu-task-set {
            gap: 4px;
            padding: 0 9px 0 7px;
            font-size: 12px;
            font-weight: bold;
            background: var(--btn-bg, silver);
            box-shadow:
                inset -1px -1px var(--bezel-dark-1, #0a0a0a),
                inset  1px  1px var(--bezel-light-1, #fff),
                inset -2px -2px var(--bezel-dark-2, grey),
                inset  2px  2px var(--bezel-light-2, #dfdfdf);
        }
        .mu-task-set:active, .mu-task-song:active {
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-2, grey);
        }
        .mu-task-set-ic { font-size: 14px; }
        /* Botón de "programa abierto": hundido y con el tramado de
           puntos de los botones activos de la barra de tareas de Win98. */
        .mu-task-song {
            flex: 1;
            min-width: 0;
            position: relative;
            gap: 7px;
            padding: 3px 6px 4px 4px;
            background: repeating-conic-gradient(var(--btn-bg, silver) 0 25%, var(--bezel-light-1, #fff) 0 50%) 0 0 / 2px 2px;
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-2, grey);
        }
        .mu-task-cover {
            width: 28px; height: 28px;
            flex-shrink: 0;
            display: flex; align-items: center; justify-content: center;
            font-size: 14px;
            background: var(--accent, #000080) center / cover no-repeat;
            box-shadow: 0 0 0 1px var(--bezel-dark-1, #0a0a0a);
        }
        .mu-task-tx { flex: 1; min-width: 0; line-height: 1.2; }
        .mu-task-title, .mu-task-artist {
            display: block;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .mu-task-title  { font-size: 12px; font-weight: bold; }
        .mu-task-artist { font-size: 11px; color: var(--text-muted, #555); }
        .mu-task-in {
            display: none;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            font-weight: bold;
            padding-right: 2px;
        }
        /* ⏸/▶ solo indica el estado (⏸ no existe en la fuente pixel). */
        .mu-task-pp { display: flex; padding-right: 2px; }
        .mu-task-pp svg { width: 10px; height: 12px; fill: var(--text, #000); }
        .mu-task-pp .ic-play,
        .mu-task.paused .mu-task-pp .ic-pause { display: none; }
        .mu-task.paused .mu-task-pp .ic-play { display: block; }
        .mu-task-pg {
            position: absolute;
            left: 4px; right: 4px; bottom: 3px;
            height: 2px;
            background: color-mix(in srgb, var(--text, #000) 15%, transparent);
            pointer-events: none;
        }
        .mu-task-pg i { display: block; height: 100%; width: 0; background: var(--accent, #000080); }
        .mu-task-tray {
            gap: 6px;
            padding: 0 7px;
            font-size: 11px;
            font-weight: bold;
            box-shadow:
                inset  1px  1px var(--bezel-dark-2, grey),
                inset -1px -1px var(--bezel-light-1, #fff);
        }
        .mu-eq { display: inline-flex; align-items: flex-end; gap: 2px; height: 12px; }
        .mu-eq i {
            width: 3px; height: 100%;
            background: var(--accent, #000080);
            transform-origin: bottom;
            animation: mu-eq 0.9s ease-in-out infinite alternate;
        }
        .mu-eq i:nth-child(2) { animation-delay: -0.3s; }
        .mu-eq i:nth-child(3) { animation-delay: -0.6s; }
        .mu-eq i:nth-child(4) { animation-delay: -0.15s; }
        .mu-eq i:nth-child(5) { animation-delay: -0.45s; }
        .mu-task.paused .mu-eq i { animation-play-state: paused; }
        @keyframes mu-eq {
            from { transform: scaleY(0.25); }
            to   { transform: scaleY(1); }
        }
        @media (prefers-reduced-motion: reduce) { .mu-eq i { animation: none; } }
        /* Dentro de una app: tira fija abajo, encima del iframe. */
        #mu-task-strip {
            display: none;
            position: fixed;
            left: 0; right: 0; bottom: 0;
            z-index: 61;
            padding: 3px 3px calc(4px + env(safe-area-inset-bottom, 0px));
            background: var(--win-bg, silver);
            box-shadow:
                inset 0 1px var(--bezel-light-2, #dfdfdf),
                inset 0 2px var(--bezel-light-1, #fff);
        }
        #mu-task-strip .mu-task { margin: 0; }
        body.mu-has-task.mu-in-app #mu-task-strip { display: block; }
        body.mu-has-task.mu-in-app #shell-app { bottom: calc(45px + env(safe-area-inset-bottom, 0px)); }
        #mu-task-strip .mu-task-set,
        #mu-task-strip .mu-task-tray { display: none; }
        #mu-task-strip .mu-task-in { display: flex; }
        @keyframes mu-spin {
            from { transform: rotate(0deg); }
            to   { transform: rotate(360deg); }
        }

        /* ── FULLSCREEN PLAYER (versión completa con LCD + marquee) ── */
        .mu-full {
            --lcd:      var(--accent, #00ff88);
            --lcd-soft: color-mix(in srgb, var(--accent, #00ff88) 65%, transparent);
            --lcd-dim:  color-mix(in srgb, var(--accent, #00ff88) 35%, transparent);
            --lcd-veil: color-mix(in srgb, var(--accent, #00ff88) 5%, transparent);
            position: fixed; inset: 0;
            z-index: 200;
            background: var(--win-bg, silver);
            color: var(--text, #000);
            overflow: hidden;
            transform: translateY(100%);
            transition: transform 0.3s ease;
        }
        .mu-full.visible { transform: translateY(0); }
        .mu-full::after {
            content: '';
            position: absolute; inset: 0;
            background: repeating-linear-gradient(to bottom,
                var(--lcd-veil) 0,
                var(--lcd-veil) 1px,
                transparent 1px,
                transparent 3px);
            mix-blend-mode: screen;
            pointer-events: none;
            z-index: 999;
        }
        .mu-full-splash { display: none; }
        .mu-full-window {
            position: relative; z-index: 2;
            width: 100%; height: 100%;
            margin: 0;
            display: flex; flex-direction: column;
            box-sizing: border-box;
            background: transparent;
            box-shadow: none;
            padding: 3px;
        }
        .mu-full-window > .title-bar { flex-shrink: 0; }
        .mu-full-body {
            flex: 1;
            display: flex; flex-direction: column;
            min-height: 0;
            margin: 0;
            padding: 10px 12px;
            background: transparent;
            overflow: hidden;
            gap: 10px;
        }
        /* Display sunken con vinilo. Brillo radial + scanlines. */
        .mu-full-display {
            flex: 1;
            display: flex; align-items: center; justify-content: center;
            padding: 12px;
            min-height: 0;
            background: var(--input-bg, #000);
            background-image:
                radial-gradient(ellipse at center, rgba(0,0,0,0) 40%, rgba(0,0,0,0.35) 100%);
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-2, grey),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-1, #0a0a0a);
            position: relative;
            overflow: hidden;
        }
        .mu-full-display::after {
            content: '';
            position: absolute; inset: 0;
            background: repeating-linear-gradient(to bottom,
                rgba(255,255,255,0.025) 0,
                rgba(255,255,255,0.025) 1px,
                transparent 1px,
                transparent 3px);
            pointer-events: none;
        }
        .mu-vinyl-wrap {
            width: min(72vw, 300px);
            max-height: 100%;
            aspect-ratio: 1;
            position: relative;
            filter: drop-shadow(0 10px 18px rgba(0,0,0,0.65));
        }
        .mu-vinyl {
            position: absolute; inset: 0;
            border-radius: 50%;
            background:
                repeating-radial-gradient(circle at center,
                    rgba(255,255,255,0.04) 0,
                    rgba(255,255,255,0.04) 1px,
                    transparent 1px,
                    transparent 5px),
                radial-gradient(circle at center,
                    #1f1f1f 0%, #0a0a0a 70%, #050505 100%);
            animation: mu-spin 6s linear infinite;
        }
        .mu-vinyl.paused { animation-play-state: paused; }
        /* Battery-saver: cuando el tab está oculto (pantalla bloqueada
           o app en background), pausamos TODAS las animaciones de
           transformación visible (vinyl spin, blink del hint, glow
           pulses). Sin esto, Chrome móvil y PWAs Android pueden seguir
           recompositando los GPU layers cuando la pantalla está apagada.
           CPU+GPU savings sin impacto en UX (nada se ve). */
        body.mu-hidden .mu-vinyl,
        body.mu-hidden .mu-lock-hint,
        body.mu-hidden .mu-vinyl-label {
            animation-play-state: paused !important;
        }
        /* Lock screen minimalista: el vinyl está display:none, así que no
           hay nada que ralentizar. Regla legacy eliminada. */
        .mu-vinyl::after {
            content: '';
            position: absolute; inset: 6px;
            border-radius: 50%;
            box-shadow:
                inset 12px -20px 30px rgba(255,255,255,0.04),
                inset -6px 8px 18px rgba(0,0,0,0.6);
            pointer-events: none;
        }
        .mu-vinyl-label {
            position: absolute;
            top: 50%; left: 50%;
            width: 36%; height: 36%;
            transform: translate(-50%, -50%);
            border-radius: 50%;
            background-color: var(--accent, #000080);
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            box-shadow:
                0 0 0 2px rgba(0,0,0,0.5),
                inset 0 0 0 1px rgba(255,255,255,0.12);
            overflow: hidden;
        }
        .mu-vinyl-label.empty {
            display: flex; align-items: center; justify-content: center;
            font-size: 36px;
            color: var(--accent-text, #fff);
        }
        .mu-vinyl-hole {
            position: absolute;
            top: 50%; left: 50%;
            width: 3.2%; height: 3.2%;
            transform: translate(-50%, -50%);
            border-radius: 50%;
            background: #050505;
            box-shadow: 0 0 0 1px rgba(255,255,255,0.18);
            z-index: 2;
        }

        /* Info LCD: marker blink + glow + scanlines internas. */
        .mu-full-info {
            display: flex; align-items: center;
            gap: 10px;
            padding: 8px 12px;
            background: var(--input-bg, #fff);
            color: var(--lcd);
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-2, grey),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-1, #0a0a0a);
            box-sizing: border-box;
            flex-shrink: 0;
            min-height: 50px;
            position: relative;
            overflow: hidden;
        }
        .mu-full-info::after {
            content: '';
            position: absolute; inset: 0;
            background: repeating-linear-gradient(to bottom,
                var(--lcd-veil) 0,
                var(--lcd-veil) 1px,
                transparent 1px,
                transparent 3px);
            pointer-events: none;
        }
        .mu-full-info-marker {
            font-family: 'VT323', monospace;
            font-size: 24px;
            color: var(--lcd);
            text-shadow: 0 0 8px var(--lcd-soft);
            line-height: 1;
            flex-shrink: 0;
            animation: mu-blink 1s steps(2) infinite;
        }
        @keyframes mu-blink {
            from { opacity: 1; }
            to   { opacity: 0.25; }
        }
        .mu-full-info-text {
            flex: 1; min-width: 0;
            text-align: left;
        }
        /* Wrappers de title/artist con altura fija + marquee. */
        .mu-full-title-wrap {
            font-size: clamp(18px, 5.5vw, 24px);
            line-height: 1.15;
            height: 1.15em;
            overflow: hidden;
            white-space: nowrap;
            margin: 0 0 2px;
        }
        .mu-full-artist-wrap {
            font-size: clamp(13px, 3.8vw, 16px);
            line-height: 1.3;
            height: 1.3em;
            overflow: hidden;
            white-space: nowrap;
        }
        .mu-full-title-track,
        .mu-full-artist-track {
            display: inline-block;
            will-change: transform;
        }
        .mu-full-title,
        .mu-full-artist {
            display: inline-block;
            font-family: 'VT323', monospace;
            letter-spacing: 1px;
            text-shadow: 0 0 6px var(--lcd-soft);
            line-height: inherit;
        }
        .mu-full-title  { color: var(--lcd); }
        .mu-full-artist { color: var(--lcd-soft); }
        .mu-full-title-wrap.marquee .mu-full-title-track,
        .mu-full-artist-wrap.marquee .mu-full-artist-track {
            display: inline-flex;
            gap: 3em;
            animation: mu-marquee var(--mu-marquee-duration, 12s) linear infinite;
        }
        @keyframes mu-marquee {
            from { transform: translateX(0); }
            to   { transform: translateX(calc(-1 * var(--mu-marquee-cycle, 100%))); }
        }

        /* Progress bar + tiempos. */
        .mu-full-progress-row {
            display: flex; align-items: center;
            gap: 8px;
            padding: 0 4px;
            flex-shrink: 0;
        }
        .mu-full-time {
            font-family: 'VT323', monospace;
            font-size: 14px;
            color: var(--lcd) !important;
            text-shadow: 0 0 5px var(--lcd-soft);
            font-variant-numeric: tabular-nums;
            min-width: 38px;
            text-align: center;
        }
        .mu-full-progress {
            flex: 1;
            height: 14px;
            background: var(--input-bg, #fff);
            box-shadow:
                inset -1px -1px var(--bezel-light-1, #fff),
                inset  1px  1px var(--bezel-dark-2, grey),
                inset -2px -2px var(--bezel-light-2, #dfdfdf),
                inset  2px  2px var(--bezel-dark-1, #0a0a0a);
            position: relative;
            overflow: hidden;
            padding: 2px;
            box-sizing: border-box;
            cursor: pointer;
            touch-action: none;   /* permite arrastrar para buscar sin scrollear */
        }
        .mu-full-progress-fill {
            height: 100%;
            width: 0;
            background: linear-gradient(90deg,
                var(--accent, #000080) 0%,
                var(--accent-deep, var(--accent, #1084d0)) 100%);
            transition: width 0.25s linear;
        }

        /* Controles grandes. */
        .mu-full-controls {
            display: flex; justify-content: center; align-items: center;
            gap: 10px;
            flex-shrink: 0;
            padding: 4px 0 2px;
        }
        .mu-full-btn {
            min-width: 60px;
            min-height: 52px;
            padding: 0 12px;
            font-size: 20px;
            font-family: inherit;
            line-height: 1;
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--text, #000);
        }
        .mu-full-btn.primary {
            min-width: 88px;
            min-height: 60px;
            font-size: 26px;
        }

        /* Iconos play/pausa dibujados con CSS. */
        .mu-icon-play, .mu-icon-pause {
            display: inline-block;
            color: inherit;
            line-height: 0;
        }
        .mu-icon-pause { display: none; }
        .is-playing > .mu-icon-play  { display: none; }
        .is-playing > .mu-icon-pause { display: inline-flex; }
        #mu-full-toggle .mu-icon-play {
            width: 0; height: 0;
            border-style: solid;
            border-width: 11px 0 11px 18px;
            border-color: transparent transparent transparent currentColor;
            margin-left: 4px;
        }
        .mu-icon-pause {
            align-items: center; justify-content: center;
        }
        .mu-icon-pause::before,
        .mu-icon-pause::after {
            content: ''; display: block; background: currentColor;
        }
        #mu-full-toggle .mu-icon-pause::before,
        #mu-full-toggle .mu-icon-pause::after {
            width: 6px; height: 22px; margin: 0 3px;
        }

        /* Acciones extras: shuffle + add + lock (icon-only). */
        .mu-full-extras {
            display: flex; justify-content: center; align-items: stretch;
            gap: 8px;
            flex-shrink: 0;
            padding: 2px 0;
        }
        .mu-full-extra {
            flex: 0 0 auto;
            width: 56px;
            min-height: 36px;
            padding: 0;
            font-family: inherit;
            color: var(--text, #000);
            display: inline-flex; align-items: center; justify-content: center;
        }
        .mu-full-extra svg {
            width: 22px; height: 22px;
            display: block;
        }
        .mu-full-extra.is-on {
            box-shadow:
                inset -1px -1px var(--bezel-light-2, #fff),
                inset  1px  1px var(--bezel-dark-1, #0a0a0a),
                inset -2px -2px var(--bezel-light-1, #dfdfdf),
                inset  2px  2px var(--bezel-dark-2, grey) !important;
            color: var(--accent, #000080);
        }

        /* Footer chevron-down ancho completo. */
        .mu-full-footer {
            flex-shrink: 0;
            display: flex;
            margin: 0 1px 1px;
            padding-bottom: env(safe-area-inset-bottom);
        }
        .mu-full-footer-btn {
            flex: 1;
            min-height: 32px;
            padding: 0;
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--text, #000);
            font-family: inherit;
        }
        .mu-full-footer-btn svg {
            width: 22px; height: 22px;
            display: block;
        }

        /* ── MODAL "CONECTAR TV" ── */
        .mu-tv-backdrop {
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.55);
            z-index: 310;
            display: flex; align-items: center; justify-content: center;
            padding: 16px;
        }
        .mu-tv-backdrop[hidden] { display: none !important; }
        .mu-tv-window {
            width: 100%; max-width: 360px;
            max-height: calc(100vh - 32px);
            display: flex; flex-direction: column;
            background: var(--win-bg, silver);
            color: var(--text, #000);
            box-shadow: 0 8px 32px rgba(0,0,0,0.5);
        }
        .mu-tv-window > .window-body {
            flex: 1;
            overflow-y: auto;
            padding: 12px 14px;
        }
        .mu-tv-intro {
            font-size: 11px;
            color: var(--text, #000);
            line-height: 1.45;
            margin: 0 0 12px;
        }
        .mu-tv-code-wrap {
            background: var(--input-bg, #fff);
            padding: 16px 12px;
            margin: 0 0 12px;
            text-align: center;
            box-shadow:
                inset  1px  1px var(--bezel-dark-1, #808080),
                inset -1px -1px var(--bezel-light-1, #fff);
        }
        /* El código de la TV se escribe aquí (sin el relieve del input de
           98.css: va dentro del hueco de .mu-tv-code-wrap). */
        .mu-tv-backdrop input.mu-tv-code {
            display: block;
            width: 100%;
            box-sizing: border-box;
            height: auto;
            padding: 0;
            border: 0;
            box-shadow: none;
            background: transparent;
            text-align: center;
            font-family: 'VT323', Consolas, Monaco, monospace;
            font-size: 36px;
            font-weight: bold;
            letter-spacing: 8px;
            color: var(--accent, #000080);
            line-height: 1;
            outline: none;
        }
        .mu-tv-backdrop input.mu-tv-code::placeholder { color: var(--text-faint, #999); opacity: 0.6; }
        .mu-tv-pair {
            display: block;
            width: 100%;
            min-height: 28px;
            margin: 0 0 12px;
        }
        .mu-tv-code-meta {
            margin-top: 6px;
            font-size: 10px;
            color: var(--text-faint, #666);
        }
        #mu-tv-url-inline { font-family: 'VT323', monospace; font-size: 12px; }
        .mu-tv-url-row {
            display: flex; gap: 6px;
            margin-bottom: 10px;
        }
        .mu-tv-url-row input {
            flex: 1; min-width: 0;
            font-family: 'VT323', monospace;
            font-size: 13px;
            padding: 3px 6px;
            color: var(--text, #000);
            background: var(--input-bg, #fff);
        }
        .mu-tv-url-row .button {
            min-height: 24px;
            font-size: 11px;
            padding: 0 10px;
        }
        .mu-tv-steps {
            font-size: 11px;
            color: var(--text, #000);
            margin: 0; padding-left: 18px;
            line-height: 1.55;
        }
        .mu-tv-steps li { margin-bottom: 4px; }

        /* ── SHELL MODALS (action menu vinilo + playlist picker + alert) ──
           Modales bottom-sheet Win98 que viven sobre el shell. Aparecen
           encima del fullscreen (z-index 300 > .mu-full 200). */
        .shell-modal-backdrop {
            position: fixed; inset: 0;
            background: rgba(0,0,0,0.55);
            z-index: 300;
            display: flex; align-items: center; justify-content: center;
            padding: 16px; box-sizing: border-box;
        }
        .shell-modal {
            width: 100%; max-width: 380px;
            max-height: calc(100vh - 32px);
            display: flex; flex-direction: column;
            background: var(--win-bg, silver);
            color: var(--text, #000);
            box-shadow: 0 8px 32px rgba(0,0,0,0.5);
        }
        .shell-modal > .title-bar { flex-shrink: 0; min-height: 22px; }
        .shell-modal > .window-body {
            flex: 1; overflow-y: auto; padding: 12px 14px;
            background: var(--win-body-bg, var(--win-bg, silver));
            color: var(--text, #000);
        }
        .shell-modal-list { display: flex; flex-direction: column; gap: 6px; }
        /* Menú del vinilo: la misma lista que los menús de mantener
           pulsado de Música (.mu-modal-list y "…" de musica-mobile.php). */
        .shell-menu-msg { margin: 0 0 6px; font-size: 12px; color: var(--text-faint, #666); }
        .shell-menu-list {
            border: 2px inset var(--bezel-dark-2, grey);
            background: var(--input-bg, #fff);
            padding: 2px; margin-top: 4px;
        }
        .shell-menu-item, .shell-menu-mas {
            display: flex; align-items: center; gap: 8px;
            padding: 6px 8px; font-size: 12px;
            color: var(--input-text, var(--text, #000));
            cursor: pointer; -webkit-tap-highlight-color: transparent;
        }
        .shell-menu-item { border-bottom: 1px dotted var(--text-faint, #aaa); }
        .shell-menu-list > .shell-menu-item:last-child,
        .shell-menu-sub > .shell-menu-item:last-child { border-bottom: none; }
        .shell-menu-item img { width: 15px; height: 15px; object-fit: contain; image-rendering: pixelated; vertical-align: -3px; margin-right: 6px; }
        .shell-menu-item .item-main, .shell-menu-mas .item-main { flex: 1; min-width: 0; }
        .shell-menu-mas svg { flex-shrink: 0; transition: transform .12s ease; }
        .shell-menu-mas.abierto svg { transform: rotate(90deg); }
        .shell-menu-sub .shell-menu-item { padding-left: 24px; }
        .shell-menu-sub .shell-menu-item:first-child { border-top: 1px dotted var(--text-faint, #aaa); }
        .shell-menu-item:active, .shell-menu-mas:active { background: var(--accent, #000080); color: var(--accent-text, #fff); }
        .shell-modal-item {
            display: flex; align-items: center; gap: 12px;
            justify-content: flex-start; text-align: left;
            padding: 0 14px; font-size: 13px;
            min-height: 44px; width: 100%;
        }
        .shell-modal-icon {
            font-size: 16px; width: 20px; text-align: center;
            flex-shrink: 0; color: var(--accent, #000080);
        }
        .shell-modal-item-pl {
            flex-direction: column; align-items: flex-start;
            gap: 2px; min-height: 50px;
            padding: 8px 12px;
        }
        .shell-modal-item-pl-name { font-weight: bold; font-size: 13px; }
        .shell-modal-item-pl-meta {
            font-size: 11px; color: var(--text-faint, #666);
        }
        .shell-modal-msg {
            font-size: 12px; line-height: 1.5;
            margin: 0 0 12px; color: var(--text, #000);
        }
        .shell-modal-actions {
            display: flex; justify-content: flex-end; gap: 6px;
            margin-top: 12px; padding-top: 8px;
            border-top: 1px solid var(--bezel-dark-2, grey);
        }
        .shell-modal-actions .button { min-height: 28px; min-width: 70px; }

        /* ── LOCK SCREEN MINIMALISTA ──
           Optimizada para batería en AMOLED:
             - Fondo NEGRO puro (#000) → píxeles apagados en AMOLED.
             - Sin filtro CRT (scanlines), sin viñeta, sin sombras.
             - Sin animación de fade, sin blink del hint, sin transiciones.
             - Vinilo, título y artista OCULTOS (display:none) — los
               elementos siguen en el DOM para que el JS no rompa al
               actualizarlos, pero no se pintan.
             - Solo se ve el hint "↑ Desliza para desbloquear" en gris
               medio #999 (AMOLED-friendly: ~50% menos consumo por píxel
               que blanco puro).
             - contain:strict aísla el subtree del compositor. */
        .mu-lock {
            position: fixed; inset: 0;
            z-index: 250;
            display: none;
            background: #000;
            color: #999;
            -webkit-tap-highlight-color: transparent;
            contain: strict;
        }
        .mu-lock.visible { display: block; }
        /* App de Android: sin pantalla de bloqueo ni su botón (la música
           sigue con la pantalla apagada, ver mobile-app/). */
        html.is-native-app .mu-lock,
        html.is-native-app #mu-full-lock { display: none !important; }
        .mu-lock-stage,
        .mu-lock-vinyl-wrap,
        .mu-lock-title,
        .mu-lock-artist { display: none !important; }
        /* Ocultar TODOS los filtros LCD (scanlines) cuando el lock está
           activo. Dos fuentes a apagar:
           1. Filtro LCD GLOBAL del shell — html.lcd-filter-on body::before
              (scanlines) y html.lcd-filter-top body::after (viñeta), con
              z-index 2147483645 (máx). Vive en base.css, se pinta sobre
              TODO el documento incluyendo el lock. La causa real del bug.
           2. Filtros del fullscreen player: .mu-full::after usa
              mix-blend-mode: screen, que rompe el aislamiento de
              stacking context. Por si acaso, también lo apago. */
        html.lcd-filter-on body.mu-lock-active::before,
        html.lcd-filter-top body.mu-lock-active::after { display: none !important; }
        body.mu-lock-active .mu-full::after,
        body.mu-lock-active .mu-full-display::after,
        body.mu-lock-active .mu-full-info::after { display: none !important; }
        .mu-lock-hint {
            position: absolute;
            left: 0; right: 0;
            bottom: max(28px, env(safe-area-inset-bottom) + 28px);
            text-align: center;
            font-family: 'VT323', monospace;
            font-size: 12px;
            letter-spacing: 1.5px;
            color: #999;
            pointer-events: none;
            white-space: nowrap;
        }

        /* iframe del YT — invisible al usuario, solo lo necesitamos
           para que el audio fluya. */
        #yt-host {
            position: absolute;
            left: -9999px;
            width: 1px; height: 1px;
            opacity: 0;
            pointer-events: none;
        }
    </style>
</head>
<body class="mh-body <?= htmlspecialchars($activeThemeClass) ?>">

<?php /* Vista previa de una interfaz o fuente de la tienda (active-interface.php). */
melonVistaPreviaBarra("if (window.mOpenApp) window.mOpenApp('apps/mobile/tienda-mobile.php?cat=interfaces', 'Tienda');"); ?>

<!-- VENTANA Win98 principal con el tema del usuario aplicado -->
<div class="window mh-window" id="melonWindow">
    <div class="title-bar">
        <div class="title-bar-text">🍉 Melon Hub - <?= htmlspecialchars($userLabel) ?></div>
        <div class="title-bar-controls">
            <button aria-label="Minimize"></button>
            <button aria-label="Maximize" disabled></button>
            <button aria-label="Close" onclick="return false;"></button>
        </div>
    </div>
    <div class="window-body">

        <!-- Header: avatar + saludo + reloj -->
        <div class="mh-userbar">
            <div class="mh-userbar-avatar" data-marco-user="<?= htmlspecialchars($userKey) ?>"><?php /* marco de perfil (melon-marcos.js) */ ?>
                <?php if ($userImg): ?>
                    <img src="<?= htmlspecialchars($userImg) ?>" alt="">
                <?php else: ?>
                    <span>👤</span>
                <?php endif; ?>
            </div>
            <div class="mh-userbar-text">
                <div class="mh-userbar-greeting">Hola,</div>
                <div class="mh-userbar-name"><?= htmlspecialchars($userLabel) ?></div>
            </div>
            <div>
                <div class="mh-userbar-clock" id="mh-clock">--:--</div>
                <div class="mh-userbar-date" id="mh-date">—</div>
            </div>
        </div>

        <!-- Lista de aplicaciones (sunken panel) -->
        <div class="mh-panel mh-apps">
            <?php
            /* Inline helper: comprueba si el icono existe en raíz o en
               la carpeta Melon (donde viven todos los iconos por
               defecto desde el sistema de packs). */
            $_iconExists = function($rel) {
                if (!$rel) return false;
                if (file_exists(__DIR__ . '/' . $rel)) return true;
                $melon = preg_replace('#/appIcons/#', '/appIcons/Melon/', $rel, 1);
                return file_exists(__DIR__ . '/' . $melon);
            };
            foreach ($apps as $app):
                $hasIcon = $app['icon'] && $_iconExists($app['icon']);
                $external = $app['external'];
                $chev = $external ? '↗' : '›';
                /* Apps internas: cargan en el iframe shell (sin navegar).
                   Externas (Companion, Dibujo): siguen abriendo en pestaña nueva. */
                $href  = $external ? htmlspecialchars($app['url']) : '#';
                $extra = $external
                    ? ' target="_blank" rel="noopener"'
                    : ' data-app-url="' . htmlspecialchars($app['url']) . '" data-app-name="' . htmlspecialchars($app['name']) . '"';
            ?>
                <a class="mh-row<?= $external ? '' : ' shell-launch' ?>" href="<?= $href ?>"<?= $extra ?> data-app-id="<?= htmlspecialchars(strtolower($app['name'])) ?>">
                    <div class="mh-row-icon">
                        <?php if ($hasIcon): ?>
                            <img src="<?= htmlspecialchars($app['icon']) ?>" alt="">
                        <?php else: ?>
                            <span><?= htmlspecialchars($app['emoji']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="mh-row-name"><?= htmlspecialchars($app['name']) ?></div>
                    <?php if ($app['name'] === 'Chat'): ?>
                        <!-- Badge de mensajes sin leer. JS de mobile.php hace
                             polling a get-unread-chats y le pone .is-on +
                             texto cuando hay > 0. -->
                        <span class="mh-row-badge" id="mh-chat-unread-badge" aria-label="mensajes sin leer">0</span>
                    <?php endif; ?>
                    <div class="mh-row-chev"><?= htmlspecialchars($chev) ?></div>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Status bar Win98 con un único acceso: Ajustes (que abre el
             panel inferior con las acciones de cuenta y enlaces). -->
        <div class="mh-statusbar">
            <a href="#" id="mh-settings-link">⚙ Ajustes</a>
        </div>
        <!-- Con música, la barra de estado pasa a ser esta barra de tareas
             (ver .mu-task en el CSS). Dentro de una app se muda a
             #mu-task-strip. -->
        <div class="mu-task paused" id="mu-task">
            <div class="mu-task-set" id="mu-task-set" role="button" tabindex="0"><span class="mu-task-set-ic">⚙</span>Ajustes</div>
            <div class="mu-task-song" id="mu-task-song" role="button" tabindex="0" aria-label="Abrir el reproductor">
                <span class="mu-task-cover" id="mu-task-cover">🎵</span>
                <span class="mu-task-tx">
                    <span class="mu-task-title" id="mu-task-title">—</span>
                    <span class="mu-task-artist" id="mu-task-artist"></span>
                </span>
                <span class="mu-task-in"><span class="mu-eq"><i></i><i></i><i></i><i></i><i></i></span><span class="mu-task-time">0:00</span></span>
                <span class="mu-task-pp" aria-hidden="true">
                    <svg class="ic-pause" viewBox="0 0 10 12"><rect x="1" y="1" width="3" height="10"/><rect x="6" y="1" width="3" height="10"/></svg>
                    <svg class="ic-play" viewBox="0 0 10 12"><path d="M1 0.5 L9.5 6 L1 11.5 Z"/></svg>
                </span>
                <span class="mu-task-pg"><i id="mu-task-pg"></i></span>
            </div>
            <div class="mu-task-tray" id="mu-task-tray"><span class="mu-eq"><i></i><i></i><i></i><i></i><i></i></span><span class="mu-task-time">0:00</span></div>
        </div>

    </div>
</div>

<!-- PANEL DE AJUSTES — abierto desde "⚙ Ajustes" del statusbar. -->
<div id="mh-settings-backdrop">
    <div class="window" id="mh-settings-panel">
        <div class="title-bar">
            <div class="title-bar-text">⚙ Ajustes</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-settings-close"></button>
            </div>
        </div>
        <div class="window-body">
            <?php if ($wrappedDisponible): ?>
            <!-- Melon Wrapped (en sus fechas): volver a abrirlo cuando se quiera. -->
            <button class="mh-set-btn" type="button" id="mh-set-wrapped">
                <span class="mh-set-emoji">🎁</span>
                <span class="mh-set-text">Melon Wrapped <?= (int)$wrappedAnio ?>
                    <small>Tu año en música</small>
                </span>
            </button>
            <?php endif; ?>
            <?php if ($funcionesDev): ?>
            <!-- Solo dev: manda ya el aviso push del Wrapped a este usuario
                 (en la build de dev el cron no lo manda). -->
            <button class="mh-set-btn" type="button" id="mh-set-wrapped-aviso">
                <span class="mh-set-emoji">🔔</span>
                <span class="mh-set-text">Reenviar aviso del Wrapped
                    <small id="mh-set-wrapped-aviso-sub">Solo dev: te manda el push del Wrapped</small>
                </span>
            </button>
            <?php endif; ?>
            <button class="mh-set-btn" type="button" id="mh-set-notifications">
                <span class="mh-set-emoji"><img src="assets/img/appIcons/bellIcon.png" alt="" style="width:16px;height:16px;object-fit:contain;image-rendering:pixelated;"></span>
                <span class="mh-set-text" id="mh-set-notif-text">Notificaciones
                    <small id="mh-set-notif-sub">Configura categorías y activación</small>
                </span>
            </button>
            <button class="mh-set-btn" type="button" id="mh-set-change-photo">
                <span class="mh-set-emoji"><img src="assets/img/appIcons/profileIcon.png" alt="" style="width:16px;height:16px;object-fit:contain;image-rendering:pixelated;"></span>
                <span class="mh-set-text">Cambiar foto de perfil
                    <small id="mh-set-photo-sub">Sustituye tu avatar (jpg/png/gif/webp, máx 5MB)</small>
                </span>
            </button>
            <!-- Input oculto: el OS abre su propio file picker como "modal". -->
            <input type="file" id="mh-set-photo-input" accept="image/jpeg,image/png,image/gif,image/webp" style="display:none;">
            <button class="mh-set-btn" type="button" id="mh-set-changelog">
                <span class="mh-set-emoji"><img src="assets/img/appIcons/newsIcon.png" alt="" style="width:16px;height:16px;object-fit:contain;image-rendering:pixelated;"></span>
                <span class="mh-set-text">Changelog
                    <small>Novedades y cambios recientes</small>
                </span>
            </button>
            <button class="mh-set-btn" type="button" id="mh-set-report">
                <span class="mh-set-emoji">🪲</span>
                <span class="mh-set-text">Reportes
                    <small>Manda un bug o una sugerencia</small>
                </span>
            </button>
            <!-- Programa beta (assets/beta/api.php): abre la ventana que lo explica. -->
            <button class="mh-set-btn" type="button" id="mh-set-beta">
                <span class="mh-set-emoji"><span class="beta-tag">BETA</span></span>
                <span class="mh-set-text">Beta tester
                    <small id="mh-set-beta-sub"><?= $betaSuscrito ? 'Suscrito: pruebas las novedades antes que nadie' : 'Prueba las novedades antes que nadie' ?></small>
                </span>
            </button>
            <?php if ($casillaModoDev): ?>
            <!-- Modo dev (solo devs, solo en la Melon Hub normal): como la casilla
                 del menú Inicio del escritorio, la pone o quita y recarga. -->
            <button class="mh-set-btn" type="button" id="mh-set-modo-dev">
                <span class="mh-set-emoji"><span class="menu-casilla<?= $modoDev ? ' on' : '' ?>" aria-hidden="true"></span></span>
                <span class="mh-set-text">Modo dev
                    <small id="mh-set-modo-dev-sub"><?= $modoDev ? 'Activado: ves las funciones solo-dev' : 'Ver las funciones solo-dev' ?></small>
                </span>
            </button>
            <?php endif; ?>
            <button class="mh-set-btn" type="button" id="mh-set-change-password">
                <!-- Icono de llaves con fallback al emoji 🔑 si el PNG
                     no existe en el pack activo. onerror reemplaza el
                     <img> por el texto del span padre. -->
                <span class="mh-set-emoji" id="mh-set-cp-icon"><img src="assets/img/appIcons/keysIcon.png" alt="" style="width:16px;height:16px;object-fit:contain;image-rendering:pixelated;" onerror="var p=this.parentNode; p.textContent='🔑';"></span>
                <span class="mh-set-text">Cambiar contraseña
                    <small>Actualiza la contraseña de tu cuenta</small>
                </span>
            </button>
            <a class="mh-set-btn danger" href="logout.php?to=manual">
                <span class="mh-set-text">Cerrar sesión
                    <small>Sale y vuelve a la pantalla de login</small>
                </span>
            </a>
            <button class="mh-set-btn danger" type="button" id="mh-set-delete-account">
                <span class="mh-set-text">Eliminar cuenta
                    <small>Borra permanentemente tu cuenta y todos sus datos</small>
                </span>
            </button>
        </div>
    </div>
</div>

<!-- MODAL CHANGELOG — renderiza changelog.md con un mini parser MD. -->
<div id="mh-cl-backdrop">
    <div class="window" id="mh-cl-window">
        <div class="title-bar">
            <div class="title-bar-text">Changelog</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-cl-close"></button>
            </div>
        </div>
        <div class="window-body" style="padding:0;display:flex;flex-direction:column;flex:1;min-height:0;">
            <div id="mh-cl-body" style="flex:1;min-height:0;overflow-y:auto;padding:12px 14px;font-size:13px;line-height:1.5;">
                Cargando…
            </div>
        </div>
    </div>
</div>

<!-- MODAL REPORTES — manda bug/sugerencia al canal de Discord. -->
<div id="mh-rep-backdrop">
    <div class="window" id="mh-rep-window">
        <div class="title-bar">
            <div class="title-bar-text">🪲 Reportes</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-rep-close"></button>
            </div>
        </div>
        <div class="window-body" data-report-type="bug">
            <div style="font-size:11px;margin:0 0 4px;">Tipo:</div>
            <div style="display:flex;gap:6px;margin-bottom:10px;">
                <button type="button" class="button mh-rep-type-btn is-active" data-type="bug" style="flex:1;font-size:13px;padding:8px 10px;min-height:38px;">🐛 Bug</button>
                <button type="button" class="button mh-rep-type-btn" data-type="suggestion" style="flex:1;font-size:13px;padding:8px 10px;min-height:38px;">💡 Sugerencia</button>
            </div>
            <label style="display:block;font-size:11px;margin:0 0 4px;">Título</label>
            <input type="text" id="mh-rep-title" maxlength="200" style="width:100%;box-sizing:border-box;padding:4px 6px;">
            <label style="display:block;font-size:11px;margin:10px 0 4px;">Descripción</label>
            <textarea id="mh-rep-body" maxlength="1900" rows="6" style="width:100%;box-sizing:border-box;resize:vertical;padding:4px 6px;font-family:inherit;font-size:13px;"></textarea>
            <div style="font-size:11px;margin:10px 0 4px;">Imágenes (opcional, máx 4)</div>
            <div style="display:flex;gap:6px;align-items:center;">
                <!-- Input file nativo OCULTO; el botón Win98 de al lado
                     lo dispara con .click() para que el control use el
                     estilo de la interfaz en lugar del look nativo del
                     navegador móvil. -->
                <input type="file" id="mh-rep-files" accept="image/jpeg,image/png,image/gif,image/webp" multiple style="display:none;">
                <button type="button" class="button" id="mh-rep-files-browse" style="min-height:30px;">Examinar...</button>
                <span id="mh-rep-files-name" style="font-size:11px;color:var(--text-faint,#666);flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">Sin archivos</span>
            </div>
            <div id="mh-rep-files-list" style="font-size:10px;color:var(--text-faint,#666);margin-top:4px;min-height:12px;"></div>
            <p id="mh-rep-status"></p>
            <div id="mh-rep-actions" style="display:flex;gap:6px;justify-content:flex-end;margin-top:10px;">
                <button id="mh-rep-cancel">Cancelar</button>
                <button id="mh-rep-ok" class="default">Enviar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL PROGRAMA BETA — el mismo texto y endpoint que el escritorio
     (menú Inicio → "Beta tester..."). -->
<div id="mh-beta-backdrop">
    <div class="window" id="mh-beta-window">
        <div class="title-bar">
            <div class="title-bar-text">Programa beta</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-beta-close"></button>
            </div>
        </div>
        <div class="window-body">
            <p>Como <b>beta tester</b> pruebas las funciones nuevas de Melon Hub antes de que salgan para todos. Las verás marcadas con la etiqueta <span class="beta-tag">BETA</span>.</p>
            <p>Están en pruebas: pueden fallar o cambiar. Si encuentras algo raro, cuéntalo en <i>Reportes</i> de los ajustes.</p>
            <p>Al suscribirte ganas la medalla <b>Tester</b>, que se queda en tu perfil aunque luego te des de baja. Puedes darte de baja cuando quieras.</p>
            <p id="mh-beta-estado" style="margin-top:10px;"></p>
            <div id="mh-beta-actions">
                <button id="mh-beta-cerrar">Cerrar</button>
                <button id="mh-beta-ok" class="default">Suscribirme</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL ENCUESTA DE SATISFACCIÓN — la abre el aviso (Responder); el
     formulario lo pinta assets/js/encuesta.js, igual que en el escritorio. -->
<div id="mh-enc-backdrop">
    <div class="window" id="mh-enc-window">
        <div class="title-bar">
            <div class="title-bar-text" id="mh-enc-titulo">Encuesta</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-enc-close"></button>
            </div>
        </div>
        <div class="window-body" id="mh-enc-cuerpo"></div>
    </div>
</div>

<!-- MODAL CAMBIAR CONTRASEÑA — mismo endpoint que el escritorio. -->
<div id="mh-cp-backdrop">
    <div class="window" id="mh-cp-window">
        <div class="title-bar">
            <div class="title-bar-text">🔑 Cambiar contraseña</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-cp-close"></button>
            </div>
        </div>
        <div class="window-body">
            <label>Contraseña actual:
                <input type="password" id="mh-cp-current" autocomplete="current-password">
            </label>
            <label>Nueva contraseña:
                <input type="password" id="mh-cp-new" autocomplete="new-password" minlength="6">
            </label>
            <label>Repetir nueva:
                <input type="password" id="mh-cp-confirm" autocomplete="new-password" minlength="6">
            </label>
            <p id="mh-cp-status"></p>
            <div id="mh-cp-actions">
                <button id="mh-cp-cancel">Cancelar</button>
                <button id="mh-cp-ok" class="default">Aceptar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL ELIMINAR CUENTA — pide contraseña, llama a delete-user.php.
     Acción IRREVERSIBLE: el backend borra los datos del usuario en
     cascada. Tras OK redirige a logout para limpiar la sesión. -->
<div id="mh-del-backdrop">
    <div class="window" id="mh-del-window">
        <div class="title-bar">
            <div class="title-bar-text">Eliminar cuenta</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-del-close" type="button"></button>
            </div>
        </div>
        <div class="window-body">
            <p style="margin:0 0 8px;font-size:11px;color:var(--error-text,#800000);">
                Esto borrará permanentemente tu cuenta y todos sus datos. La acción es irreversible.
            </p>
            <label>Contraseña actual:
                <input type="password" id="mh-del-password" autocomplete="current-password">
            </label>
            <p id="mh-del-status"></p>
            <div id="mh-cp-actions">
                <button id="mh-del-cancel" type="button">Cancelar</button>
                <button id="mh-del-ok" type="button" class="default" style="color:var(--error-text,#800000);">Eliminar</button>
            </div>
        </div>
    </div>
</div>

<!-- MODAL NOTIFICACIONES — 3 categorías (mismo backend que la app de
     perfil del desktop) + toggle de push del navegador. Si una
     categoría se desactiva, su sonido se silencia EN ESTE móvil (las
     prefs van a localStorage y los pollings las consultan antes de
     llamar a playNotifSound). El toggle de push gestiona el permiso
     del navegador llamando al flujo existente. -->
<div id="mh-notif-backdrop">
    <div class="window" id="mh-notif-window">
        <div class="title-bar">
            <div class="title-bar-text"><img src="assets/img/appIcons/bellIcon.png" alt="" style="width:14px;height:14px;object-fit:contain;image-rendering:pixelated;vertical-align:middle;margin-right:4px;">Notificaciones</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mh-notif-close"></button>
            </div>
        </div>
        <div class="window-body">
            <p style="margin:0 0 8px;font-size:11px;">Activar el sonido para:</p>
            <div class="field-row">
                <input type="checkbox" id="mh-notif-mute-profile" checked>
                <label for="mh-notif-mute-profile">Perfil de otros (reseñas, posts, follows)</label>
            </div>
            <div class="field-row">
                <input type="checkbox" id="mh-notif-mute-social" checked>
                <label for="mh-notif-mute-social">Likes y comentarios</label>
            </div>
            <div class="field-row">
                <input type="checkbox" id="mh-notif-mute-messages" checked>
                <label for="mh-notif-mute-messages">Mensajes (no molestar al desactivar)</label>
            </div>
            <hr style="margin:10px 0;border:none;border-top:1px solid var(--bezel-dark-2,#808080);">
            <div class="field-row">
                <input type="checkbox" id="mh-notif-push">
                <label for="mh-notif-push">Recibir notificaciones del sistema</label>
            </div>
            <p id="mh-notif-status" style="margin:8px 0 0;font-size:10px;min-height:14px;color:var(--text-muted,#808080);"></p>
            <div id="mh-cp-actions" style="margin-top:8px;">
                <button type="button" id="mh-notif-cancel">Cerrar</button>
                <button type="button" id="mh-notif-save" class="default">Guardar</button>
            </div>
        </div>
    </div>
</div>

<!-- VISTA APP: iframe que carga la sub-app cuando el usuario tap una. -->
<div id="shell-app" hidden>
    <iframe id="app-frame" allow="autoplay; encrypted-media; clipboard-write; web-share"></iframe>
</div>

<!-- Tira de abajo con la barra de tareas de música mientras hay una app
     abierta (#mu-task se mueve aquí en showApp y vuelve en showMenu). -->
<div id="mu-task-strip"></div>

<!-- Listen-Together: modal de invitar usuarios + toast inferior. -->
<style>
    @keyframes ltLivePulseM {
        0%, 100% { opacity: 1;   transform: scale(1); }
        50%      { opacity: 0.3; transform: scale(0.75); }
    }
    #mu-lt-modal {
        display:none; position:fixed; left:50%; top:50%;
        transform:translate(-50%, -50%);
        width: min(320px, 90vw); max-height: 80vh; overflow-y:auto;
        z-index: 9100;
    }
    #mu-lt-modal .window-body { padding: 8px 10px; }
    #mu-lt-modal .lt-section-title {
        font-size: 11px; font-weight: bold; margin: 4px 0 6px; opacity: 0.85;
    }
    #mu-lt-user-list {
        max-height: 50vh; overflow-y: auto;
        background: var(--input-bg, #fff); color: var(--input-text, #000);
        padding: 2px; margin-bottom: 8px;
        box-shadow:
            inset  1px  1px var(--bezel-dark-2, grey),
            inset -1px -1px var(--bezel-light-1, #fff);
    }
    .mu-lt-user-row {
        display: flex; align-items: center; justify-content: space-between;
        padding: 6px 8px; font-size: 12px; cursor: default;
    }
    .mu-lt-user-row + .mu-lt-user-row {
        border-top: 1px dotted rgba(0,0,0,0.15);
    }
    .mu-lt-user-row button {
        font-size: 11px; padding: 4px 10px;
        font-family: inherit;
        background: var(--btn-bg, silver); color: var(--text, #000);
        border: 0; cursor: pointer;
        box-shadow:
            inset -1px -1px var(--bezel-dark-1, #0a0a0a),
            inset  1px  1px var(--bezel-light-1, #fff),
            inset -2px -2px var(--bezel-dark-2, grey),
            inset  2px  2px var(--bezel-light-2, #dfdfdf);
    }
    .mu-lt-user-row button.invited { opacity: 0.6; }
    #mu-lt-status { font-size: 11px; opacity: 0.75; padding: 4px 0; }
    /* Toast Win98 inferior */
    .mu-lt-toast {
        position: fixed; left: 50%; bottom: 12vh;
        transform: translateX(-50%);
        background: var(--win-bg, silver);
        color: var(--text, #000);
        padding: 8px 14px; max-width: 92vw;
        font-size: 12px;
        z-index: 9300;
        animation: muLtToastIn 0.28s ease;
        box-shadow:
            inset -1px -1px var(--bezel-dark-1, #0a0a0a),
            inset  1px  1px var(--bezel-light-1, #fff),
            inset -2px -2px var(--bezel-dark-2, grey),
            inset  2px  2px var(--bezel-light-2, #dfdfdf),
            3px 3px 8px rgba(0,0,0,0.35);
    }
    .mu-lt-toast .toast-title { font-weight: bold; margin-bottom: 2px; }
    .mu-lt-toast .toast-msg   { opacity: 0.85; font-size: 11px; }
    .mu-lt-toast .toast-actions { margin-top: 8px; display: flex; gap: 6px; justify-content: flex-end; }
    .mu-lt-toast .toast-actions button {
        background: var(--btn-bg, silver); color: var(--text, #000);
        border: 0; padding: 3px 12px; font-size: 11px; font-family: inherit;
        box-shadow:
            inset -1px -1px var(--bezel-dark-1, #0a0a0a),
            inset  1px  1px var(--bezel-light-1, #fff),
            inset -2px -2px var(--bezel-dark-2, grey),
            inset  2px  2px var(--bezel-light-2, #dfdfdf);
    }
    @keyframes muLtToastIn {
        from { opacity: 0; transform: translate(-50%, 16px); }
        to   { opacity: 1; transform: translate(-50%,  0); }
    }
</style>

<div class="window" id="mu-lt-modal">
    <div class="title-bar">
        <div class="title-bar-text">🎧 Escuchar juntos</div>
        <div class="title-bar-controls">
            <button aria-label="Close" id="mu-lt-modal-close"></button>
        </div>
    </div>
    <div class="window-body">
        <div class="lt-section-title">Estado</div>
        <div id="mu-lt-status">No estás en ninguna sesión.</div>
        <div class="lt-section-title">Invitar a:</div>
        <div id="mu-lt-user-list">
            <div style="font-size:11px;text-align:center;padding:8px;">Cargando…</div>
        </div>
        <div style="display:flex;justify-content:flex-end;gap:4px;">
            <button class="button" id="mu-lt-end-btn" style="display:none;">Cerrar sesión</button>
        </div>
    </div>
</div>

<!-- FULLSCREEN PLAYER (shell) — versión completa: title-bar con
     playlist name, display sunken con vinilo, info LCD con marker
     blink + marquee, progress + tiempos LCD, 3 botones primarios,
     fila de extras (shuffle/add/lock), footer chevron-down. -->
<div class="mu-full" id="mu-full" aria-hidden="true">
    <div class="mu-full-splash" id="mu-full-splash"></div>
    <div class="window mu-full-window">
        <div class="title-bar">
            <div class="title-bar-text">🎵 Melon Player — <span id="mu-full-tb-pl">Reproduciendo</span></div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mu-full-close" type="button"></button>
            </div>
        </div>
        <div class="window-body mu-full-body">

            <div class="mu-full-display" style="position:relative;">
                <div class="mu-vinyl-wrap">
                    <div class="mu-vinyl" id="mu-vinyl">
                        <div class="mu-vinyl-label empty" id="mu-vinyl-label">🎵</div>
                        <div class="mu-vinyl-hole"></div>
                    </div>
                </div>
                <!-- Indicador LIVE — pulsa cuando estás en sesión de escucha conjunta. -->
                <span id="lt-live-dot-m" title="" style="display:none;position:absolute;top:10px;right:10px;width:12px;height:12px;border-radius:50%;background:var(--accent, #1db954);box-shadow:0 0 7px var(--accent, #1db954),0 0 1px rgba(0,0,0,0.5);animation:ltLivePulseM 1.2s ease-in-out infinite;z-index:5;"></span>
            </div>

            <div class="mu-full-info">
                <div class="mu-full-info-marker">♪</div>
                <div class="mu-full-info-text">
                    <div class="mu-full-title-wrap" id="mu-full-title-wrap">
                        <span class="mu-full-title-track" id="mu-full-title-track">
                            <span class="mu-full-title" id="mu-full-title">—</span>
                        </span>
                    </div>
                    <div class="mu-full-artist-wrap" id="mu-full-artist-wrap">
                        <span class="mu-full-artist-track" id="mu-full-artist-track">
                            <span class="mu-full-artist" id="mu-full-artist">—</span>
                        </span>
                    </div>
                </div>
            </div>

            <div class="mu-full-progress-row">
                <span class="mu-full-time" id="mu-full-time-cur">0:00</span>
                <div class="mu-full-progress" id="mu-full-progress">
                    <div class="mu-full-progress-fill" id="mu-full-progress-fill"></div>
                </div>
                <span class="mu-full-time" id="mu-full-time-tot">0:00</span>
            </div>

            <div class="mu-full-controls">
                <button class="button mu-full-btn" id="mu-full-prev" type="button" aria-label="Anterior">⏮</button>
                <button class="button default mu-full-btn primary" id="mu-full-toggle" type="button" aria-label="Play/Pausa">
                    <span class="mu-icon-play"  aria-hidden="true"></span>
                    <span class="mu-icon-pause" aria-hidden="true"></span>
                </button>
                <button class="button mu-full-btn" id="mu-full-next" type="button" aria-label="Siguiente">⏭</button>
            </div>

            <div class="mu-full-extras">
                <button class="button mu-full-extra" id="mu-full-shuffle" type="button" aria-label="Aleatorio" aria-pressed="false">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <polyline points="16 3 21 3 21 8"/>
                        <line x1="4" y1="20" x2="21" y2="3"/>
                        <polyline points="21 16 21 21 16 21"/>
                        <line x1="15" y1="15" x2="21" y2="21"/>
                        <line x1="4" y1="4" x2="9" y2="9"/>
                    </svg>
                </button>
                <button class="button mu-full-extra" id="mu-full-lock" type="button" aria-label="Bloquear pantalla">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="4" y="11" width="16" height="10" rx="1.5"/>
                        <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                    </svg>
                </button>
                <button class="button mu-full-extra" id="mu-full-tv" type="button" aria-label="Enviar a TV">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="2" y="5" width="20" height="13" rx="1.5"/>
                        <line x1="8" y1="22" x2="16" y2="22"/>
                        <line x1="12" y1="18" x2="12" y2="22"/>
                    </svg>
                </button>
                <button class="button mu-full-extra" id="mu-full-lyrics" type="button" aria-label="Letra">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="9" y="2" width="6" height="12" rx="3"/>
                        <path d="M5 10v2a7 7 0 0 0 14 0v-2"/>
                        <line x1="12" y1="19" x2="12" y2="22"/>
                        <line x1="8" y1="22" x2="16" y2="22"/>
                    </svg>
                </button>
            </div>

        </div>
        <div class="mu-full-footer">
            <button class="button mu-full-footer-btn" id="mu-full-menu" type="button" aria-label="Cerrar reproductor">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="6 9 12 15 18 9"/>
                </svg>
            </button>
        </div>
    </div>
</div>

<!-- LOCK SCREEN (shell) -->
<div class="mu-lock" id="mu-lock" aria-hidden="true">
    <div class="mu-lock-stage">
        <div class="mu-lock-vinyl-wrap">
            <div class="mu-vinyl" id="mu-lock-vinyl">
                <div class="mu-vinyl-label" id="mu-lock-vinyl-label">🎵</div>
                <div class="mu-vinyl-hole"></div>
            </div>
        </div>
        <div class="mu-lock-title"  id="mu-lock-title">—</div>
        <div class="mu-lock-artist" id="mu-lock-artist">—</div>
    </div>
    <div class="mu-lock-hint" id="mu-lock-hint">↑ Desliza para desbloquear</div>
</div>

<!-- Modal "Conectar TV" — el botón 📺 del fullscreen lo abre si no hay
     ninguna TV encendida. La TV (tv.php) enseña un QR (lo abre la app con
     la cámara) y un código, que se escribe aquí. -->
<div class="mu-tv-backdrop" id="mu-tv-backdrop"
     data-lan-url="<?= htmlspecialchars($tvLanUrl, ENT_QUOTES) ?>" hidden>
    <div class="window mu-tv-window">
        <div class="title-bar">
            <div class="title-bar-text">📺 Conectar a TV</div>
            <div class="title-bar-controls">
                <button aria-label="Close" id="mu-tv-close" type="button"></button>
            </div>
        </div>
        <div class="window-body">
            <p class="mu-tv-intro">
                En el navegador de tu TV abre <strong id="mu-tv-url-inline"></strong>.
                Escanea su QR con la cámara del móvil o escribe aquí el código que sale:
            </p>
            <div class="mu-tv-code-wrap">
                <input class="mu-tv-code" id="mu-tv-code" type="text" inputmode="numeric"
                       maxlength="7" placeholder="000 000" autocomplete="off" aria-label="Código de la TV">
                <div class="mu-tv-code-meta" id="mu-tv-code-meta"></div>
            </div>
            <button class="button default mu-tv-pair" id="mu-tv-pair" type="button">Conectar</button>
            <ol class="mu-tv-steps">
                <li>Abre la dirección de abajo en el navegador de la TV.</li>
                <li>Escanea el QR o escribe el código.</li>
                <li>Listo: la TV se queda recordada. Pulsa 📺 para que suene en ella.</li>
            </ol>
            <div class="mu-tv-url-row">
                <input type="text" id="mu-tv-url" readonly>
                <button class="button" id="mu-tv-copy" type="button">Copiar</button>
            </div>
        </div>
    </div>
</div>

<!-- Host del YouTube IFrame Player (off-screen). -->
<div id="yt-host"><div id="yt-iframe"></div></div>

<script src="assets/js/timbre.js?v=<?= @filemtime(__DIR__ . '/assets/js/timbre.js') ?>"></script>
<script src="assets/js/encuesta.js?v=<?= @filemtime(__DIR__ . '/assets/js/encuesta.js') ?>"></script>
<script>
/* Timbre del móvil (assets/js/timbre.js). Con la app en segundo plano se
   mira cada 15 s (los avisos antes iban cada 60 s en segundo plano). */
window.melonTimbre = window.melonCrearTimbre(<?= json_encode($rtTimbre) ?>, <?= json_encode((object)$rtTimbreDatos) ?>, 15000);
</script>

<script>
/* ─── Reloj y fecha del header ─────────────────────────────────── */
(function() {
    var clockEl = document.getElementById('mh-clock');
    var dateEl  = document.getElementById('mh-date');
    if (!clockEl || !dateEl) return;
    var DAYS   = ['Domingo','Lunes','Martes','Miércoles','Jueves','Viernes','Sábado'];
    var MONTHS = ['ene','feb','mar','abr','may','jun','jul','ago','sep','oct','nov','dic'];
    function pad(n){ return n < 10 ? '0' + n : '' + n; }
    function tick() {
        var d = new Date();
        clockEl.textContent = pad(d.getHours()) + ':' + pad(d.getMinutes());
        dateEl.textContent  = DAYS[d.getDay()] + ' ' + d.getDate() + ' ' + MONTHS[d.getMonth()];
    }
    tick();
    /* Cada 15 s basta porque no mostramos segundos. */
    setInterval(tick, 15000);
})();

/* ─── Service worker ─────────────────────────────────────────── */
if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('service-worker.js', { scope: '<?= $projectBaseUrl ?>' })
        .catch(function(err){ console.warn('[mobile] sw register fail', err); });
}

/* ════════════════════════════════════════════════════════════════
   SPA SHELL — navegación entre apps vía iframe + URL hash routing
   ════════════════════════════════════════════════════════════════ */
(function(){
    var launcherEl = document.getElementById('melonWindow');
    var appShell   = document.getElementById('shell-app');
    var appFrame   = document.getElementById('app-frame');

    /* Helpers de presentación — manipulan SOLO el DOM, sin tocar el
       history. Quien llame a openApp() empuja un estado; popstate
       (back del SO) restaura el estado anterior y reusa estos helpers.

       OJO con history pollution: asignar `iframe.src` empuja una
       entrada al history del TOP window. Esto rompe la navegación
       cuando se abre, se cierra y se vuelve a abrir una app (la pila
       queda llena de entradas fantasma y el back se desincroniza).
       Usamos contentWindow.location.replace() para cargar sin empujar.
       Tampoco reseteamos a 'about:blank' al volver al menú — el
       iframe se queda oculto con la última URL hasta el próximo open. */
    /* Estadísticas de uso (assets/js/uso-apps.js): la app es el nombre
       del archivo sin "-mobile.php" (musica-mobile.php → musica), las
       mismas claves que en el escritorio. Con el menú delante, "_inicio". */
    function usoClave(url) {
        var f = String(url || '').split('#')[0].split('?')[0].split('/').pop();
        return f.replace(/\.php$/, '').replace(/-mobile$/, '').slice(0, 32) || null;
    }
    if (window.MelonUso) {
        MelonUso.iniciar({
            plataforma: /MelonHubApp/.test(navigator.userAgent) ? 'app-movil' : 'movil',
            /* Para guardar lo que falta por mandar sin mezclarlo con otra cuenta. */
            usuario: <?= json_encode((string)($_SESSION['user'] ?? '')) ?>,
            appActual: function () {
                if (appShell.hidden) return null;
                try { return usoClave(appFrame.contentWindow.location.pathname); }
                catch (_) { return usoClave(appFrame.src); }
            }
        });
    }

    /* La barra de tareas de música (#mu-task) va en la ventana del menú
       y, con una app delante, en la tira fija de abajo. */
    var muTask      = document.getElementById('mu-task');
    var muTaskStrip = document.getElementById('mu-task-strip');
    var muTaskHome  = muTask ? muTask.parentNode : null;
    function moverBarraMusica(enApp) {
        document.body.classList.toggle('mu-in-app', enApp);
        if (!muTask || !muTaskStrip || !muTaskHome) return;
        var destino = enApp ? muTaskStrip : muTaskHome;
        if (muTask.parentNode !== destino) destino.appendChild(muTask);
    }

    function showApp(url) {
        appShell.hidden = false;
        if (launcherEl) launcherEl.style.visibility = 'hidden';
        moverBarraMusica(true);
        if (!url) return;
        try { appFrame.contentWindow.location.replace(url); }
        catch (_) { appFrame.src = url; }
    }
    function showMenu() {
        if (appShell.hidden) return;
        appShell.hidden = true;
        /* El Wrapped lleva su música: oculto seguiría sonando. Se vacía
           (replace no empuja historial). */
        try {
            if (/\/apps\/wrapped\.php/.test(appFrame.contentWindow.location.pathname)) appFrame.contentWindow.location.replace('about:blank');
        } catch (_) {}
        if (launcherEl) launcherEl.style.visibility = '';
        moverBarraMusica(false);
    }

    /* Abrir una app: empuja un estado al history para que el back del
       teléfono nos devuelva al estado anterior (sea otra app abierta o
       el menú).
       replaceHistory=true → usa history.replaceState en lugar de
       pushState. Útil cuando reabrimos la app tras un reload (p.ej.
       cambio de pack de iconos): la entrada previa ya está en el
       history, no hace falta apilar otra. Sin esto, cada cambio de
       pack acumula una entrada y "‹ Menú" requiere N taps para volver. */
    function openApp(url, name, replaceHistory) {
        if (!url) return;
        if (window.MelonUso && !replaceHistory) MelonUso.apertura(usoClave(url));
        showApp(url);
        try {
            var state = { app: url, name: name };
            var hash  = '#app=' + encodeURIComponent(name || url);
            if (replaceHistory) history.replaceState(state, '', hash);
            else                history.pushState(state, '', hash);
        } catch (_) {}
    }

    /* Apps que piden volver vía postMessage (botón "cerrar" interno).
       Disparamos history.back() para que pase por el mismo flujo que el
       back físico: popstate decide si hay app anterior o si toca menú. */
    function goBack() {
        try { history.back(); }
        catch (_) { showMenu(); }
    }

    /* Modal "Coming soon..." Win98 — usado para apps móviles aún no
       implementadas (Dibujo, por ejemplo). Reusa los estilos
       .shell-modal-* que ya están definidos arriba. */
    function showComingSoonModal(appName) {
        var bd = document.createElement('div');
        bd.className = 'shell-modal-backdrop';
        bd.innerHTML =
            '<div class="shell-modal window">' +
                '<div class="title-bar">' +
                    '<div class="title-bar-text">' + (appName || 'App') + '</div>' +
                    '<div class="title-bar-controls"><button aria-label="Close"></button></div>' +
                '</div>' +
                '<div class="window-body">' +
                    '<p style="text-align:center;font-size:17px;margin:24px 8px;">Coming soon...</p>' +
                    '<div style="text-align:right;">' +
                        '<button data-close style="min-width:75px;">Aceptar</button>' +
                    '</div>' +
                '</div>' +
            '</div>';
        document.body.appendChild(bd);
        var close = function(){ bd.remove(); };
        bd.querySelector('button[aria-label="Close"]').addEventListener('click', close);
        bd.querySelector('[data-close]').addEventListener('click', close);
        bd.addEventListener('click', function(e){ if (e.target === bd) close(); });
    }

    /* Tap en un icono de app interna → cargar en iframe.
       Caso especial: Dibujo aún no tiene versión móvil terminada → modal
       "Coming soon..." en lugar de cargar la app. */
    document.querySelectorAll('.shell-launch').forEach(function(a){
        a.addEventListener('click', function(e){
            e.preventDefault();
            if (a.dataset.appName === 'Dibujo') {
                showComingSoonModal('Dibujo');
                return;
            }
            openApp(a.dataset.appUrl, a.dataset.appName);
        });
    });

    /* Deep link Discord: si pendingOpenEvent existe en sessionStorage,
       lo movemos a calOpenEvent (que el iframe leerá) y abrimos
       Calendario directamente. El módulo de eventos lo consumirá. */
    (function() {
        try {
            var pe = sessionStorage.getItem('pendingOpenEvent');
            if (!pe) return;
            sessionStorage.removeItem('pendingOpenEvent');
            sessionStorage.setItem('calOpenEvent', pe);
            openApp('apps/mobile/calendario-mobile.php', 'Calendario', false);
        } catch(_){}
    })();

    /* Widgets de calendario de la app de Android (CalendarWidget): tocar un
       día o algo de "Próximos" abre el calendario en ese día. Con una app
       vieja el evento no llega nunca. */
    (function() {
        var cap = window.Capacitor;
        if (!cap || typeof cap.addListener !== 'function') return;
        try {
            /* También los enlaces ("open-link", mOpenLink abajo): con la app
               abriéndose, Capacitor entrega la orden guardada solo al
               primer oyente, que es este. */
            cap.addListener('MelonMusic', 'widgetCommand', function(cmd){
                if (cmd && cmd.action === 'open-link') { mOpenLink(cmd.link); return; }
                if (cmd && cmd.action === 'open-push') { mhDriveVuelta(cmd.url); return; }
                if (!cmd || cmd.action !== 'open-calendar') return;
                var dia = /^\d{4}-\d{2}-\d{2}$/.test(cmd.day || '') ? cmd.day : '';
                openApp('apps/mobile/calendario-mobile.php' + (dia ? '?dia=' + dia : ''), 'Calendario', false);
            });
        } catch (_) {}
    })();

    /* Vuelta de "Conectar Google Drive" (assets/google-desktop.php?movil=1):
       llega como un aviso con "#melondrive=state=…&access_token=…". Solo vale
       si es la que se pidió (state); se deja en localStorage y la app que la
       espera (iframe, assets/js/gdrive-desktop.js) la recoge con el evento
       storage. */
    function mhDriveVuelta(url) {
        var m = /^#melondrive=(.+)$/.exec(String(url || ''));
        if (!m) return;
        try {
            var q = new URLSearchParams(m[1]);
            var p = JSON.parse(localStorage.getItem('melonDrive:pide') || 'null');
            if (!p || !p.state || p.state !== q.get('state') || Date.now() - p.t > 10 * 60 * 1000) return;
            localStorage.removeItem('melonDrive:pide');
            var dura = parseInt(q.get('expires_in'), 10);
            localStorage.setItem('melonDrive:vuelta', JSON.stringify({
                pedido: p.scope,
                error: q.get('error') || (q.get('access_token') ? '' : 'no_token'),
                access_token: q.get('access_token') || '',
                expires_at: Date.now() + (dura > 0 ? dura : 3600) * 1000,
                scope: q.get('scope') || p.scope
            }));
        } catch (_) {}
    }

    /* ── Enlaces compartidos (assets/links.php) ──
       "<tipo>:<valor>" de index.php?abrir=… (pendiente al entrar) o de la
       app de Android (melonhub://… o enlace.php abierto con la app), que
       lo manda como la orden "open-link" del widget. */
    function mOpenLink(link) {
        var m = /^([a-z]+):(.+)$/.exec(String(link || ''));
        if (!m) return;
        var tipo = m[1], valor = m[2];
        if (tipo === 'perfil') {
            openApp('apps/mobile/perfil-mobile.php' + (valor === <?= json_encode($userKey) ?> ? '' : '?as=' + encodeURIComponent(valor)), 'Perfil');
        } else if (tipo === 'album' || tipo === 'playlist' || tipo === 'mix') {
            openApp('apps/mobile/musica-mobile.php?' + tipo + '=' + encodeURIComponent(valor), 'Música');
        } else if (tipo === 'cancion') {
            /* "<id>@<segundo>": enlace con "Empezar en" (Compartir). */
            var desdeSeg = 0, at = valor.indexOf('@');
            if (at > 0) { desdeSeg = parseInt(valor.slice(at + 1), 10) || 0; valor = valor.slice(0, at); }
            /* Como se ve en Melon Hub (song-info), no el título de YouTube. */
            fetch('assets/music/api.php?action=song-info&id=' + encodeURIComponent(valor), { credentials: 'same-origin' })
                .then(function(r){ return r.json(); })
                .catch(function(){ return {}; })
                .then(function(d){
                    d = d || {};
                    if (!window.MuShell) return;
                    MuShell.loadQueue([{ videoId: d.videoId || valor, title: d.title || '', artist: d.artist || '', duration: d.duration || 0 }], 0, '', desdeSeg);
                    if (MuShell.openFullscreen) MuShell.openFullscreen();
                });
        } else if (tipo === 'escuchar') {
            mJoinListen(valor);
        } else if (tipo === 'torneo' || tipo === 'reto') {
            /* Torneo de ajedrez o reto por enlace (ajedrez.js, abrirDesde). */
            openApp('apps/mobile/juegos-mobile.php?abrir=' + encodeURIComponent(tipo + ':' + valor), 'Juegos');
        } else if (tipo === 'tv') {
            /* QR de la TV (tv.php): queda emparejada con esta cuenta. */
            if (window.MuShell && MuShell.tvEmparejar) MuShell.tvEmparejar({ token: valor });
        }
    }
    window.mOpenLink = mOpenLink;
    /* Para los avisos (mNotifSystem): "Abrir" un regalo → la tienda. */
    window.mOpenApp = openApp;

    /* "Escuchar conmigo": como melonJoinListen del escritorio. Pide unirse
       (aunque no seáis amigos) y acepta sola la invitación del anfitrión. */
    function mJoinListen(host) {
        var ltF = window.ltFetchFromNotif, join = window.ltJoinAsGuestFromNotif;
        if (!host || host === <?= json_encode($userKey) ?> || !ltF || !join) return;
        ltF('request-join', { body: { host: host } }).then(function(r){
            if (!r || !r.ok) return;
            var until = Date.now() + 120000;
            var t = setInterval(function(){
                if (Date.now() > until) { clearInterval(t); return; }
                ltF('invites').then(function(inv){
                    var mine = inv && inv.ok && (inv.invites || []).filter(function(i){ return i.from_user_key === host; })[0];
                    if (!mine) return;
                    clearInterval(t);
                    join(mine.id);
                });
            }, 2000);
        });
    }

    (function() {
        var pending = <?= json_encode($melonPendingLink) ?>;
        /* Que recargar no lo vuelva a abrir. */
        if (/[?&]abrir=/.test(location.search)) {
            try {
                var qs = location.search.replace(/([?&])abrir=[^&]*&?/, '$1').replace(/[?&]$/, '');
                history.replaceState(history.state, '', location.pathname + qs + location.hash);
            } catch (_) {}
        }
        if (pending) setTimeout(function(){ mOpenLink(pending); }, 600);
    })();

    /* Apps embebidas → postMessage para volver atrás o lanzar otra. */
    window.addEventListener('message', function(ev){
        var d = ev.data || {};
        if (d.type === 'shell:back' || d.type === 'wrapped-close') goBack();
        /* Una mobile.php que se iba a cargar dentro del iframe (ver el
           principio de la cabecera): fuera la app y al menú. */
        else if (d.type === 'shell:menu') {
            showMenu();
            try { history.replaceState(null, '', location.pathname + location.search); } catch (_) {}
        }
        else if (d.type === 'shell:open' && d.url) openApp(d.url, d.name);
        else if (d.type === 'theme-activated') {
            /* La app de Temas (iframe) activó un tema nuevo. Refrescamos:
                 1) Reemplazamos el <link id="active-theme-link"> del shell
                    con el CSS del tema nuevo (cache-bust con ?t=).
                 2) Sustituimos la clase del tema en <body> conservando
                    el resto (mh-body, etc.). El patrón es "-{userLabel}".
               Resultado: el menú principal del shell adopta el tema sin
               recargar la PWA y sin perder la app abierta encima. */
            var newClass = d.className || '';
            var basePath = d.cssBasePath || '';
            var existing = document.getElementById('active-theme-link');
            if (basePath) {
                var href = basePath + (basePath.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now();
                if (existing) existing.href = href;
                else {
                    var link = document.createElement('link');
                    link.rel = 'stylesheet';
                    link.id  = 'active-theme-link';
                    link.href = href;
                    document.head.appendChild(link);
                }
            } else if (existing) existing.remove();

            var userLabelSlug = <?= json_encode(preg_replace('/[^A-Za-z0-9_-]/', '', $userLabel)) ?>;
            var themeClassRe  = new RegExp('-' + userLabelSlug + '$');
            var keep = (document.body.className || '').split(/\s+/).filter(function(c){
                return c && !themeClassRe.test(c);
            });
            if (newClass) keep.push(newClass);
            document.body.className = keep.join(' ');
        }
        else if (d.type === 'font-scale-delta' && typeof d.delta === 'number') {
            /* Slider del tamaño de fuente en temas-mobile cambió. Lo
               aplicamos al shell y al iframe de la app abierta (si lo
               hay) para preview en vivo y al activar el tema. */
            if (typeof window.setFontScaleDelta === 'function') {
                window.setFontScaleDelta(d.delta);
            }
            var fr = document.getElementById('app-frame');
            if (fr && fr.contentWindow) {
                try { fr.contentWindow.postMessage({ type:'font-scale-delta', delta:d.delta }, '*'); }
                catch (_) {}
            }
        }
    });

    /* Back del SO (botón físico Android, gesto swipe iOS, back del
       browser). Restauramos el estado anterior:
         - Si había otra app abierta antes → la mostramos.
         - Si no → cae al menú principal. */
    window.addEventListener('popstate', function(e){
        var s = e.state;
        if (s && s.app) {
            showApp(s.app);
        } else {
            showMenu();
        }
    });

    /* Deep-link desde notificación push: #chat=USERKEY
       Carga la app de Chat con el mismo hash → chat-mobile lo lee al
       cargar y abre la conversación con esa persona. Limpia el hash del
       shell para que no se vuelva a disparar tras navegar.
       Re-evaluado en cada hashchange: el SW llama Client.navigate(url)
       cuando ya hay una pestaña abierta, lo que cambia el hash sin
       recargar; sin el listener, el deep-link solo funcionaba en
       pestaña nueva.
       (Antes apuntaba a perfil-mobile.php; ahora hay una app dedicada
       de Chat — chat-mobile.php — y el deep-link la abre directamente.) */
    function dispatchChatHash(){
        var m = /#chat=([a-z0-9_-]+)/i.exec(location.hash);
        if (!m) return;
        var k = encodeURIComponent(m[1]);
        try { history.replaceState(null, '', location.pathname); } catch (_) {}
        openApp('apps/mobile/chat-mobile.php#chat=' + k, 'Chat');
    }
    dispatchChatHash();
    window.addEventListener('hashchange', dispatchChatHash);

    /* #abrir=<que> (avisos push de juegos y racha; assets/juegos/ajedrez.php
       ajz_push, assets/push/cron.php): partida:N / torneo:N / ajedrez /
       wordelon → Juegos; reto-aceptar:N → acepta el reto (botón Aceptar
       del aviso de la app) y abre la partida; perfil → mi perfil (racha);
       wrapped → el Melon Wrapped.
       mOpenJuegos y mAjzAceptarReto se definen más abajo (mAjedrez): se
       espera a que la página acabe de cargar. */
    function dispatchAbrirHash(){
        var m = /#abrir=([a-z-]+(?::[0-9]{1,10})?)/i.exec(location.hash);
        if (!m) return;
        var que = m[1];
        try { history.replaceState(null, '', location.pathname); } catch (_) {}
        setTimeout(function(){
            var r = /^reto-aceptar:(\d+)$/.exec(que);
            if (r) { if (window.mAjzAceptarReto) window.mAjzAceptarReto(+r[1]); return; }
            if (que === 'perfil') { openApp('apps/mobile/perfil-mobile.php', 'Perfil'); return; }
            /* Aviso de objetos de evento (assets/push/cron.php): ya está en
               la tienda, así que el aviso de dentro sobra (mEventoTienda). */
            if (que === 'tienda') { window.mEventoDesdePush = true; openApp('apps/mobile/tienda-mobile.php', 'Tienda'); return; }
            /* Aviso del Wrapped (assets/push/cron.php, diciembre). */
            if (que === 'wrapped') { openApp('apps/wrapped.php?movil=1', 'Wrapped'); return; }
            if (/^(partida|torneo):\d+$|^ajedrez$|^wordelon$/.test(que) && window.mOpenJuegos) window.mOpenJuegos(que);
        }, document.readyState === 'complete' ? 0 : 600);
    }
    dispatchAbrirHash();
    window.addEventListener('hashchange', dispatchAbrirHash);
    /* "Melon Wrapped AAAA" de Ajustes (otro script) abre lo mismo que el aviso. */
    window.mOpenWrapped = function(){ openApp('apps/wrapped.php?movil=1', 'Wrapped'); };

    /* Deep-link directo desde el SW (tap en notificación push).
       El SW envía postMessage({type:'sw:deep-link', url:'/scrapbookOnline/mobile.php?pwa=1#chat=user1'}).
       Lo procesamos siempre, incluso si el hash actual ya coincide:
       evita el bug "tap en notif del mismo chat 2 veces seguidas → solo
       abre la primera (hashchange no dispara porque el hash no cambia)".
       Forzamos un dispatch de hashchange para que TODOS los listeners
       (chat, #notif= de invites, etc.) reprocesen — no solo el de chat. */
    navigator.serviceWorker && navigator.serviceWorker.addEventListener('message', function(e){
        var d = (e && e.data) || {};
        if (d.type !== 'sw:deep-link' || !d.url) return;
        try {
            var u = new URL(d.url, location.origin);
            if (!u.hash) return;
            /* Si el hash actual es distinto, asignar location.hash ya
               dispara un hashchange real. Si es el mismo, dispatcheamos
               un event sintético para forzar reproceso. */
            if (location.hash !== u.hash) {
                location.hash = u.hash;
            } else {
                window.dispatchEvent(new HashChangeEvent('hashchange', {
                    oldURL: location.href,
                    newURL: location.href
                }));
            }
        } catch (_) {}
    });

    /* Auto-open de la app Temas si hay flag 'temas-restore-tab' en
       sessionStorage (la pone temas-mobile.php antes de un reload por
       cambio de pack de iconos). Al abrir Temas, temas-mobile leerá la
       misma flag y activará el tab correspondiente.
       3er arg `true` → REPLACE (no PUSH) en history. Sin esto, cada
       cambio de pack apila otra entrada y "‹ Menú" requiere N taps
       para volver al menú. */
    try {
        if (sessionStorage.getItem('temas-restore-tab')) {
            openApp('apps/mobile/temas-mobile.php', 'Temas', true);
        }
    } catch (_) {}
})();

/* ════════════════════════════════════════════════════════════════
   MUSIC ENGINE — vive en la shell, NUNCA se descarga al navegar
   ════════════════════════════════════════════════════════════════ */
window.MuShell = (function(){
    var QUEUE = [];
    var CUR_IDX = -1;
    var CUR_PL_NAME = '';
    var SHUFFLE_ON = false;
    var YT_PLAYER = null;
    var YT_READY  = false;
    var pendingLoadId = null;
    var pendingLoadStart = 0;   /* segundo de inicio de pendingLoadId (enlace con "Empezar en") */
    /* Última canción (solo la app de Android): al abrirla queda preparada
       en pausa donde iba (pendingCue/restorePos) y el widget la enseña. */
    var IS_ANDROID_APP = /MelonHubApp/.test(navigator.userAgent);
    var LAST_QUEUE_KEY = 'melonApp:lastQueue';
    var LAST_POS_KEY   = 'melonApp:lastPos';
    var LAST_SHUFFLE_KEY = 'melonApp:shuffle';
    var pendingCue = null;
    var restorePos = 0;
    var playWhenReady = false;
    /* Hasta cuándo una parada de YouTube tras cambiar de canción no cuenta
       como pausa (ver onYTState). 0 = nada pendiente. */
    var autoPlayUntil = 0;
    var subscribers = [];
    var progressTimer = null;
    /* Modo TV (botón 📺, ver tvEntrar): la TV suena y el móvil manda.
       pendientes = órdenes sin contestar; ultimaN = número de la última. */
    var TV = { on: false, st: null, ultimaN: 0, pendientes: 0, mostrado: '', timer: null };
    /* Label del usuario actual — usado al añadir tracks a playlists
       para el campo addedBy. */
    var ME_LABEL = <?= json_encode($userLabel ?? '') ?>;

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function fmt(sec){
        sec = Math.max(0, Math.floor(sec || 0));
        var m = Math.floor(sec / 60), s = sec % 60;
        return m + ':' + (s < 10 ? '0' + s : s);
    }

    /* Progreso y tiempo de la barra de tareas de música (#mu-task). Lo
       llaman tickProgress y tvTick, solo con la página a la vista. */
    var _muTaskPg = null, _muTaskTimes = null;
    function pintarBarraMusica(cur, tot) {
        if (!_muTaskPg) {
            _muTaskPg = document.getElementById('mu-task-pg');
            _muTaskTimes = document.querySelectorAll('#mu-task .mu-task-time');
        }
        if (_muTaskPg) _muTaskPg.style.width = (tot > 0 ? Math.min(100, cur / tot * 100) : 0) + '%';
        var t = fmt(cur);
        for (var i = 0; i < _muTaskTimes.length; i++) {
            if (_muTaskTimes[i].textContent !== t) _muTaskTimes[i].textContent = t;
        }
    }

    /* ── YT IFrame API ──
       Battery-saver: como en el móvil el iframe está oculto (1×1 px en
       offscreen) y solo necesitamos el AUDIO, sugerimos calidad mínima
       (240p / 'small'). El decodificador de video gasta menos CPU
       cuando trabaja con frames pequeños. YT igual respeta su política
       (puede negar la sugerencia si el server prefiere otra), pero la
       diferencia con hardware decoder común es ~10-25% menos uso CPU
       en background. No afecta a la calidad del audio. */
    window.onYouTubeIframeAPIReady = function() {
        YT_PLAYER = new window.YT.Player('yt-iframe', {
            height: '1', width: '1',
            playerVars: {
                playsinline: 1,
                autoplay: 0,
                /* iv_load_policy=3 oculta anotaciones (otro paint).
                   modestbranding y rel=0 reducen UI propia del player. */
                iv_load_policy: 3,
                modestbranding: 1,
                rel: 0,
            },
            events: {
                'onReady': function(){
                    YT_READY = true;
                    /* Forzar 240p tras ready — la sugerencia se aplica
                       en cada video cargado. Best-effort, errores callados. */
                    try { YT_PLAYER.setPlaybackQuality && YT_PLAYER.setPlaybackQuality('small'); } catch (_) {}
                    if (pendingLoadId) {
                        YT_PLAYER.loadVideoById(pendingLoadStart > 0 ? { videoId: pendingLoadId, startSeconds: pendingLoadStart } : pendingLoadId);
                        pendingLoadId = null; pendingLoadStart = 0;
                    }
                    else if (pendingCue) {
                        /* Última canción: cargada en pausa donde iba. Si
                           ya se pidió ▶ (⏯ del widget), arranca. */
                        YT_PLAYER.cueVideoById({ videoId: pendingCue, startSeconds: restorePos });
                        pendingCue = null;
                        if (playWhenReady) { playWhenReady = false; YT_PLAYER.playVideo(); }
                    }
                },
                'onStateChange': function(e){
                    /* Re-aplicar calidad 'small' cuando un video nuevo
                       arranca (state 1 = playing tras buffer). YT a veces
                       resetea la calidad entre tracks. */
                    if (e.data === 1) {
                        try { YT_PLAYER.setPlaybackQuality && YT_PLAYER.setPlaybackQuality('small'); } catch (_) {}
                    }
                    onYTState(e);
                },
                'onError': function(){ next(); }
            }
        });
    };
    (function loadYT(){
        var s = document.createElement('script');
        s.src = 'https://www.youtube.com/iframe_api';
        document.head.appendChild(s);
    })();

    /* ⏯ y los vinilos: sonando o en pausa (de YouTube o, en modo TV, de
       la TV). */
    function pintarPlay(playing) {
        var ftog = document.getElementById('mu-full-toggle');
        if (ftog) ftog.classList.toggle('is-playing', playing);
        var v1 = document.getElementById('mu-vinyl');
        var v2 = document.getElementById('mu-task');
        var v3 = document.getElementById('mu-lock-vinyl');
        if (v1) v1.classList.toggle('paused', !playing);
        if (v2) v2.classList.toggle('paused', !playing);
        if (v3) v3.classList.toggle('paused', !playing);
    }

    function onYTState(e) {
        var playing = (e.data === 1);
        /* Modo TV: el YouTube del móvil está callado. Si algo lo arranca,
           se para; la pantalla la pinta la TV (tvPintar). Solo se suelta
           el servicio de música de la app. */
        if (TV.on) {
            if (playing) { try { YT_PLAYER.pauseVideo(); } catch (_) {} }
            else if (e.data === 2 || e.data === 5) nativeMusicPlaying(false, QUEUE[CUR_IDX]);
            return;
        }
        pintarPlay(playing);
        setMediaPlaybackState(playing ? 'playing' : 'paused');
        /* App Android: solo cuenta play (1) y pausa/parada (2, 5). Entre
           canciones (0, -1, 3) no se avisa: si se soltara, la música se
           cortaría al pasar de canción con la app en segundo plano. */
        /* Al cambiar de canción (⏭ del widget con la app en segundo plano,
           o al acabar una), YouTube a veces carga la siguiente y se queda
           parada (2 / 5 / -1) en vez de arrancar. Eso no es una pausa: no
           se suelta el servicio (la app se congelaría y la página pasaría a
           oculta, y ya no arrancaría sin darle a ▶) y se le vuelve a dar a
           ▶. Una pausa de verdad (togglePlay, MediaSession) cancela esto. */
        var stalled = (e.data === 2 || e.data === 5 || e.data === -1) && Date.now() < autoPlayUntil;
        if (e.data === 1) autoPlayUntil = 0;
        if (stalled) {
            setTimeout(function(){
                if (!autoPlayUntil || !YT_PLAYER) return;
                try {
                    var st = YT_PLAYER.getPlayerState();
                    if (st !== 1 && st !== 3) YT_PLAYER.playVideo();
                } catch (_) {}
            }, 400);
        }
        if (e.data === 1) nativeMusicPlaying(true, QUEUE[CUR_IDX]);
        else if ((e.data === 2 || e.data === 5) && !stalled) nativeMusicPlaying(false, QUEUE[CUR_IDX]);
        if (e.data === 1) restorePos = 0;
        if (e.data === 1 || ((e.data === 2 || e.data === 5) && !stalled)) nativeWidgetState(e.data === 1);
        if (e.data === 2 && !stalled) saveLastPos();
        if (e.data === 0) next();
        broadcast({ type: 'mushell:state', state: e.data, idx: CUR_IDX });
        publishNowPlaying(playing, true);
        /* Host de sesión conjunta: propaga play/pausa al instante. */
        if (LT_ROLE === 'host' && (e.data === 1 || e.data === 2)) ltHostBroadcastDebounced();
    }

    /* Publica el track actual al endpoint save-now-playing para que
       la TV (tv.php) lo lea via polling. Best-effort, errores callados.
       Throttled a 1 call/s mediante __NP_LAST. */
    var __NP_LAST = 0;
    function publishNowPlaying(isPlaying, force) {
        if (CUR_IDX < 0 || !QUEUE[CUR_IDX]) return;
        var now = Date.now();
        /* Throttle de 500ms para el tick periódico (antes 800), pero los
           eventos "importantes" (cambio de pista, play/pause) lo saltan
           para que la TV reaccione al instante. Bajamos el throttle
           para permitir el ritmo de 2s + cubrir ráfagas (cambio de
           track + start play). */
        if (!force && now - __NP_LAST < 500) return;
        __NP_LAST = now;
        var tr = QUEUE[CUR_IDX];
        var pos = 0, dur = 0;
        try { pos = YT_PLAYER && YT_PLAYER.getCurrentTime ? YT_PLAYER.getCurrentTime() : 0; } catch (_) {}
        try { dur = YT_PLAYER && YT_PLAYER.getDuration    ? YT_PLAYER.getDuration()    : 0; } catch (_) {}
        try {
            fetch('assets/music/api.php?action=save-now-playing', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    videoId:   tr.videoId,
                    title:     tr.title  || '',
                    artist:    tr.artist || '',
                    plName:    CUR_PL_NAME,
                    position:  pos,
                    duration:  dur,
                    isPlaying: !!isPlaying,
                }),
                keepalive: true
            });
        } catch (_) {}
    }

    /* ── App Android (mobile-app/, MelonMusicPlugin) ──
       Mientras suena, la app mantiene la música al salir de ella o
       apagar la pantalla. La web puede ir por delante de la app
       instalada: sin el plugin, la promesa falla y no pasa nada. */
    function nativeMusicPlaying(playing, tr) {
        var cap = window.Capacitor;
        if (!cap || typeof cap.nativePromise !== 'function') return;
        try {
            cap.nativePromise('MelonMusic', 'setPlaying', {
                playing: !!playing,
                title:   (tr && tr.title)  || '',
                artist:  (tr && tr.artist) || '',
                /* Para la carátula del widget de la app. */
                videoId: (tr && tr.videoId) || ''
            }).catch(function(){});
        } catch (_) {}
    }

    /* Lo que pinta el widget de la app: canción, por dónde va (la app la
       va avanzando sola mientras suena) y si está en aleatorio. */
    /* fresh: canción recién puesta; YouTube aún da el tiempo de la
       anterior, así que va desde 0 con la duración de la lista. */
    function nativeWidgetState(playing, fresh) {
        var cap = window.Capacitor;
        if (!cap || typeof cap.nativePromise !== 'function') return;
        var tr = QUEUE[CUR_IDX];
        if (!tr) return;
        var cur = 0, tot = 0;
        if (!fresh) {
            try { cur = YT_PLAYER.getCurrentTime() || 0; tot = YT_PLAYER.getDuration() || 0; } catch (_) {}
        }
        /* Recién recuperada y sin tocar, YouTube aún dice 0. */
        if (!cur && restorePos) cur = restorePos;
        if (!tot) tot = tr.duration || 0;
        try {
            cap.nativePromise('MelonMusic', 'setWidgetState', {
                playing:  !!playing,
                title:    tr.title  || '',
                artist:   tr.artist || '',
                videoId:  tr.videoId || '',
                position: cur,
                duration: tot,
                shuffle:  SHUFFLE_ON
            }).catch(function(){});
        } catch (_) {}
    }
    function nativeWidgetStateNow() {
        var playing = false;
        try { playing = YT_PLAYER.getPlayerState() === 1; } catch (_) {}
        nativeWidgetState(playing);
    }

    /* Botones del widget y de la notificación de música de la app
       (PlayerWidget, MusicService). Con una app vieja el
       evento no llega nunca y no pasa nada. */
    (function setupNativeWidget(){
        var cap = window.Capacitor;
        if (!cap || typeof cap.addListener !== 'function') return;
        try {
            cap.addListener('MelonMusic', 'widgetCommand', function(cmd){
                if (!cmd) return;
                if (cmd.action === 'toggle') togglePlay();
                else if (cmd.action === 'next') next();
                else if (cmd.action === 'prev') prev();
                else if (cmd.action === 'shuffle') setShuffle(!SHUFFLE_ON);
                else if (cmd.action === 'set-shuffle') setShuffle(!!cmd.on);
                else if (cmd.action === 'play-playlist') loadQueue(cmd.tracks, cmd.index, cmd.name);
                else if (cmd.action === 'open-push') {
                    if (/^#melondrive=/.test(cmd.url || '')) return;   /* mhDriveVuelta */
                    /* Aviso push tocado (MelonNotifs → MainActivity). */
                    if (typeof window.mhAbrirAviso === 'function') window.mhAbrirAviso(cmd.url);
                    else window.mhAvisoPendiente = cmd.url;   /* lo abre setupNativePush */
                }
                else if (cmd.action === 'seek') {
                    /* Barra de la notificación de música (MusicService). */
                    if (TV.on) { tvSaltar(Math.max(0, Number(cmd.position) || 0)); return; }
                    if (!YT_PLAYER || typeof YT_PLAYER.seekTo !== 'function') return;
                    try { YT_PLAYER.seekTo(Math.max(0, Number(cmd.position) || 0), true); } catch (_) {}
                    restorePos = 0;
                    saveLastPos();
                    nativeWidgetStateNow();
                }
            });
        } catch (_) {}
    })();

    /* ── Última canción (app de Android) ──
       La cola se guarda al cambiar de canción y la posición cada pocos
       segundos (por separado: la cola puede ser larga). */
    function saveLastQueue() {
        if (!IS_ANDROID_APP || CUR_IDX < 0) return;
        try {
            localStorage.setItem(LAST_QUEUE_KEY, JSON.stringify({ queue: QUEUE, idx: CUR_IDX, plName: CUR_PL_NAME }));
            localStorage.setItem(LAST_POS_KEY, '0');
        } catch (_) {}
    }
    function saveLastPos() {
        if (!IS_ANDROID_APP || CUR_IDX < 0) return;
        var cur = 0;
        try { cur = YT_PLAYER.getCurrentTime() || 0; } catch (_) {}
        if (!cur && restorePos) return;   /* aún sin cargar: no pisar la guardada */
        try { localStorage.setItem(LAST_POS_KEY, String(Math.floor(cur))); } catch (_) {}
    }

    /* ── Media Session ── */
    function updateMediaSession(tr) {
        if (!('mediaSession' in navigator)) return;
        if (!tr) { navigator.mediaSession.metadata = null; return; }
        try {
            navigator.mediaSession.metadata = new MediaMetadata({
                title:  tr.title  || 'Track',
                artist: tr.artist || 'Melon Hub',
                album:  'Melon Hub',
                /* Battery-saver: solo dos resoluciones de artwork.
                   Antes incluíamos también maxresdefault (1280×720, ~70-200 KB)
                   pero ningún SO realmente la usa para la notificación de
                   media — Android pinta como mucho 480×480 px en la
                   pantalla bloqueada. Cada track ahorra una descarga grande
                   y el SO elige hq/mq según necesite. */
                artwork: tr.videoId ? [
                    { src: 'https://i.ytimg.com/vi/' + tr.videoId + '/mqdefault.jpg', sizes: '320x180', type: 'image/jpeg' },
                    { src: 'https://i.ytimg.com/vi/' + tr.videoId + '/hqdefault.jpg', sizes: '480x360', type: 'image/jpeg' }
                ] : []
            });
        } catch (_) {}
    }
    function setMediaPlaybackState(state) {
        if (!('mediaSession' in navigator)) return;
        try { navigator.mediaSession.playbackState = state; } catch (_) {}
    }
    if ('mediaSession' in navigator) {
        try {
            navigator.mediaSession.setActionHandler('play',           function(){ if (TV.on) { tvSonar(true); return; } if (YT_PLAYER) YT_PLAYER.playVideo();  });
            navigator.mediaSession.setActionHandler('pause',          function(){ if (TV.on) { tvSonar(false); return; } autoPlayUntil = 0; if (YT_PLAYER) YT_PLAYER.pauseVideo(); });
            navigator.mediaSession.setActionHandler('previoustrack',  prev);
            navigator.mediaSession.setActionHandler('nexttrack',      next);
            navigator.mediaSession.setActionHandler('stop',           function(){ autoPlayUntil = 0; if (YT_PLAYER) YT_PLAYER.stopVideo();  });
        } catch (_) {}
    }

    /* ── Render UI con el track actual ── */
    function renderTrack(tr) {
        var thumbUrl = tr && tr.videoId ? 'https://i.ytimg.com/vi/' + tr.videoId + '/mqdefault.jpg' : '';
        function setLabel(id, txt) {
            var el = document.getElementById(id);
            if (!el) return;
            if (thumbUrl) {
                el.style.backgroundImage = "url('" + thumbUrl + "')";
                el.classList.remove('empty');
                el.textContent = '';
            } else {
                el.style.backgroundImage = '';
                el.classList.add('empty');
                el.textContent = txt || '🎵';
            }
        }
        setLabel('mu-task-cover',   '🎵');
        setLabel('mu-vinyl-label',  '🎵');
        setLabel('mu-lock-vinyl-label', '🎵');
        var title  = tr ? (tr.title  || tr.videoId || '—') : '—';
        var artist = tr ? (tr.artist || '') : '';
        var t1 = document.getElementById('mu-full-title');  if (t1) t1.textContent = title;
        var a1 = document.getElementById('mu-full-artist'); if (a1) a1.textContent = artist;
        var t2 = document.getElementById('mu-lock-title');  if (t2) t2.textContent = title;
        var a2 = document.getElementById('mu-lock-artist'); if (a2) a2.textContent = artist;
        var t3 = document.getElementById('mu-task-title');  if (t3) t3.textContent = title;
        var a3 = document.getElementById('mu-task-artist'); if (a3) a3.textContent = artist;
        /* Title-bar: nombre de la playlist activa. */
        var tbPl = document.getElementById('mu-full-tb-pl');
        if (tbPl) tbPl.textContent = CUR_PL_NAME || 'Reproduciendo';
        /* Marquee de title y artist en el reproductor grande. */
        setupMarquee('mu-full-title-wrap',  'mu-full-title-track',  'mu-full-title');
        setupMarquee('mu-full-artist-wrap', 'mu-full-artist-track', 'mu-full-artist');
    }

    /* ── Marquee ticker ──
       Si el texto desborda su wrap, lo clona dentro del track y anima
       el track una distancia igual a (ancho del texto + gap) → loop
       continuo con espacio en blanco entre cada pasada. */
    function setupMarquee(wrapId, trackId, textId) {
        var wrap = document.getElementById(wrapId);
        var track = document.getElementById(trackId);
        var text = document.getElementById(textId);
        if (!wrap || !track || !text) return;
        wrap.classList.remove('marquee');
        while (track.children.length > 1) track.removeChild(track.lastChild);
        track.style.removeProperty('--mu-marquee-cycle');
        track.style.removeProperty('--mu-marquee-duration');
        requestAnimationFrame(function(){
            var textW = text.offsetWidth;
            if (textW <= wrap.clientWidth + 4) return;
            var dup = text.cloneNode(true);
            dup.removeAttribute('id');
            dup.setAttribute('aria-hidden', 'true');
            track.appendChild(dup);
            var em  = parseFloat(getComputedStyle(text).fontSize) || 16;
            var gap = em * 3;
            var cycle = textW + gap;
            var duration = Math.max(8, cycle / 50).toFixed(1) + 's';
            track.style.setProperty('--mu-marquee-cycle', cycle + 'px');
            track.style.setProperty('--mu-marquee-duration', duration);
            wrap.classList.add('marquee');
        });
    }

    /* ── WRAPPED tracking — logea cada cambio de track con el tiempo
       real escuchado para que las escuchas DESDE EL MÓVIL cuenten en
       las stats anuales del usuario. Replica el patrón de
       reproductor.php. */
    var _wrappedLastTrack      = null;
    var _wrappedLastPlaylistId = null;
    var WRAPPED_URL = 'assets/music/wrapped-api.php?action=log';

    function sendWrappedLog(track, listenedS, playlistId) {
        if (!track || !track.videoId || !track.title) return;
        listenedS = Math.max(0, Math.floor(listenedS || 0));
        if (listenedS < 3) return;
        var body = JSON.stringify({
            videoId:    track.videoId,
            title:      track.title,
            artist:     track.artist || '',
            playlistId: playlistId,
            durationS:  listenedS,
        });
        try {
            if (navigator.sendBeacon) {
                var blob = new Blob([body], { type: 'application/json' });
                if (navigator.sendBeacon(WRAPPED_URL, blob)) return;
            }
        } catch (_) {}
        try {
            fetch(WRAPPED_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: body,
                keepalive: true,
            }).catch(function(){});
        } catch (_) {}
    }
    (function setupWrappedFlush() {
        function flush() {
            if (!_wrappedLastTrack) return;
            var listened = 0;
            try {
                if (YT_PLAYER && typeof YT_PLAYER.getCurrentTime === 'function') {
                    listened = YT_PLAYER.getCurrentTime() || 0;
                }
            } catch (_) {}
            sendWrappedLog(_wrappedLastTrack, listened, _wrappedLastPlaylistId);
        }
        window.addEventListener('pagehide', flush);
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'hidden') flush();
        });
    })();

    /* ════════════════════════════════════════════════════════════════
       LISTEN TOGETHER — móvil. Mismo modelo que reproductor.php desktop:
       polling cada 2s para guest, broadcast en cada track change para
       host. Backend compartido en assets/listen/api.php.
       ════════════════════════════════════════════════════════════════ */
    var LT_URL = 'assets/listen/api.php';
    /* Esta copia de Melon Hub (una por carga de página). La API solo deja
       mandar el estado de la sesión a una: si el anfitrión lo tiene abierto en
       más sitios, las demás no pisan lo que suena (update-state en
       assets/listen/api.php). */
    var LT_CLIENT = Math.random().toString(36).slice(2) + Date.now().toString(36);
    /* Umbral de re-sync del guest (s): por debajo no se hace seek, evita
       micro-saltos atrás/alante por desfases pequeños. */
    var LT_SEEK_THRESHOLD_S = 2;
    var LT_ROLE = null;
    var LT_SESSION_ID = null;
    var LT_GUEST_POLL_T = null;
    var LT_HOST_BCAST_T = null;
    var LT_INVITES_POLL_T = null;
    var LT_HOST_BCAST_INTERVAL = null;
    var LT_KNOWN_PARTICIPANTS = {};
    var LT_SHOWN_INVITES = {};

    function ltFetch(action, opts) {
        opts = opts || {};
        var isGet = !opts.body;
        return fetch(LT_URL + '?action=' + encodeURIComponent(action), {
            method: isGet ? 'GET' : 'POST',
            credentials: 'same-origin',
            headers: isGet ? {} : { 'Content-Type': 'application/json' },
            body:    opts.body ? JSON.stringify(opts.body) : undefined,
        }).then(function(r){ return r.json(); }).catch(function(){ return { ok: false }; });
    }

    function ltToast(opts) {
        /* Toast Win98 inferior. opts: {title, message, actions: [{label, fn}], duration} */
        var existing = document.getElementById('mu-lt-toast-' + (opts.id || ''));
        if (existing) existing.remove();
        var t = document.createElement('div');
        t.id = 'mu-lt-toast-' + (opts.id || Date.now());
        t.className = 'mu-lt-toast';
        var html = '';
        if (opts.title)   html += '<div class="toast-title">' + opts.title + '</div>';
        if (opts.message) html += '<div class="toast-msg">' + opts.message + '</div>';
        if (opts.actions && opts.actions.length) {
            html += '<div class="toast-actions">';
            opts.actions.forEach(function(a, i){
                html += '<button data-act-i="' + i + '">' + a.label + '</button>';
            });
            html += '</div>';
        }
        t.innerHTML = html;
        document.body.appendChild(t);
        if (opts.actions && opts.actions.length) {
            t.querySelectorAll('button[data-act-i]').forEach(function(b){
                b.addEventListener('click', function(){
                    var i = +b.getAttribute('data-act-i');
                    if (opts.actions[i] && opts.actions[i].fn) opts.actions[i].fn();
                    t.remove();
                });
            });
        }
        if (!opts.actions || !opts.actions.length) {
            setTimeout(function(){ if (t.parentNode) t.remove(); }, opts.duration || 4500);
        }
    }

    function ltUpdateLiveDot(mode, hostLabel) {
        var el = document.getElementById('lt-live-dot-m');
        if (!el) return;
        if (!mode) { el.style.display = 'none'; el.title = ''; return; }
        el.style.display = 'block';
        el.title = mode === 'host'
            ? 'En directo · estás hosteando una sesión'
            : 'En directo · escuchando con ' + (hostLabel || 'el host');
    }

    /* ── HOST: broadcast del estado ──────────────────────── */
    async function ltHostBroadcast() {
        if (LT_ROLE !== 'host') return;
        /* Recoge estado del player solo si hay track cargado. Si no, sigue
           mandando heartbeat (update-state vacío) para que el backend
           refresque last_seen_at del host. Sin esto el wrapped contaría
           cero minutos si la sesión está creada pero todavía no se ha
           pulsado play. */
        var tr        = null;
        var ct        = 0;
        var dur       = 0;
        var isPlaying = false;
        if (YT_PLAYER && CUR_IDX >= 0 && CUR_IDX < QUEUE.length) {
            tr = QUEUE[CUR_IDX] || null;
            if (tr) {
                try {
                    ct  = Math.floor(YT_PLAYER.getCurrentTime() || 0);
                    dur = Math.floor(YT_PLAYER.getDuration()    || 0);
                    isPlaying = YT_PLAYER.getPlayerState && YT_PLAYER.getPlayerState() === 1;
                } catch (_) {}
            }
        }
        var r = await ltFetch('update-state', { body: {
            clientId:     LT_CLIENT,
            videoId:      tr ? tr.videoId : '',
            title:        tr ? (tr.title  || '') : '',
            artist:       tr ? (tr.artist || '') : '',
            coverUrl:     tr ? ('https://i.ytimg.com/vi/' + tr.videoId + '/mqdefault.jpg') : '',
            currentTimeS: ct,
            durationS:    dur,
            isPlaying:    isPlaying,
        }});
        if (r && r.ok && r.participants_list) {
            r.participants_list.forEach(function(p){
                if (p.user_key && !LT_KNOWN_PARTICIPANTS[p.user_key]) {
                    LT_KNOWN_PARTICIPANTS[p.user_key] = true;
                    var name = p.label || '?';
                    ltToast({
                        id:      'joiner-' + p.user_key,
                        title:   '🎧 ' + name + ' se unió',
                        message: name + ' está escuchando contigo en tiempo real.',
                        duration: 4500,
                    });
                }
            });
        }
    }
    function ltHostBroadcastDebounced() {
        if (LT_HOST_BCAST_T) clearTimeout(LT_HOST_BCAST_T);
        LT_HOST_BCAST_T = setTimeout(ltHostBroadcast, 600);
    }

    /* ── GUEST: poll + sync ──────────────────────────────── */
    /* Invitado: lo que suena sale del archivo estático de la sesión, que el
       anfitrión reescribe cada 5 s (rt/s/…, update-state en
       assets/listen/api.php); leerlo no gasta PHP ni BD. A la API (`poll`)
       solo cada 10 s: es la señal de que sigo en la sesión y da la hora
       del servidor, con la que se calcula dónde va el anfitrión
       (LT_DESFASE). Antes, la API cada 2 s. Si el archivo falla, la API
       como antes. */
    var LT_RT = null, LT_DESFASE = 0, LT_ULT_POLL = 0;
    async function ltLeerSesion() {
        var ahora = Date.now();
        if (!LT_RT || ahora - LT_ULT_POLL >= 10000) {
            LT_ULT_POLL = ahora;
            var r = await ltFetch('poll');
            if (r && r.ok) {
                if (r.rt) LT_RT = r.rt;
                if (r.server_time) LT_DESFASE = parseInt(r.server_time, 10) - Math.round((ahora + Date.now()) / 2000);
            }
            return r;
        }
        try {
            var f = await fetch(LT_RT, { cache: 'no-cache', credentials: 'same-origin' });
            if (!f.ok) throw new Error('sesion ' + f.status);
            var d = await f.json();
            if (d.closed) return { ok: true, session: null, closed: true };
            if (!d.session) throw new Error('sesion vacia');
            return { ok: true, session: d.session, server_time: Math.round(Date.now() / 1000) + LT_DESFASE };
        } catch (_) {
            LT_ULT_POLL = Date.now();
            return ltFetch('poll');
        }
    }
    async function ltGuestPoll() {
        if (LT_ROLE !== 'guest') return;
        var r = await ltLeerSesion();
        if (!r || !r.ok) return;
        if (r.closed || !r.session) {
            ltLeaveLocal('El host cerró la sesión.');
            return;
        }
        var s = r.session;
        if (!YT_PLAYER || !s.video_id) return;

        var isPlaying = parseInt(s.is_playing, 10) === 1;
        /* Posición real estimada del host AHORA = último current_time_s +
           tiempo transcurrido desde que lo posteó (solo si suena). Sin
           esta compensación se sincroniza contra un valor obsoleto y
           aparecían micro-saltos. */
        var elapsed = isPlaying
            ? Math.max(0, (parseInt(r.server_time, 10) || 0) - (parseInt(s.updated_at_epoch, 10) || 0))
            : 0;
        var hostT = (parseInt(s.current_time_s, 10) || 0) + elapsed;

        var curVid = '';
        try {
            var d = YT_PLAYER.getVideoData && YT_PLAYER.getVideoData();
            if (d) curVid = d.video_id || '';
        } catch (_) {}
        if (curVid !== s.video_id) {
            try { YT_PLAYER.loadVideoById(s.video_id, hostT); } catch (_) {}
            /* Actualiza UI del widget: label + título visible cuando se abre fullscreen. */
            try {
                var fa = document.getElementById('mu-full-title');
                if (fa) fa.textContent = s.track_title || '';
                var ar = document.getElementById('mu-full-artist');
                if (ar) ar.textContent = s.track_artist || '';
            } catch (_) {}
            return;
        }

        /* Corrección de drift con banda muerta: solo seek si supera el
           umbral → sin saltos nerviosos por desfases pequeños. */
        var myT = 0;
        try { myT = YT_PLAYER.getCurrentTime() || 0; } catch (_) {}
        if (Math.abs(myT - hostT) > LT_SEEK_THRESHOLD_S) {
            try { YT_PLAYER.seekTo(hostT, true); } catch (_) {}
        }
        try {
            var ps = YT_PLAYER.getPlayerState();
            if (isPlaying && ps !== 1) YT_PLAYER.playVideo();
            else if (!isPlaying && ps === 1) { autoPlayUntil = 0; YT_PLAYER.pauseVideo(); }
        } catch (_) {}
    }

    /* ── Entrada/salida de sesión ────────────────────────── */
    async function ltStartAsHost() {
        var r = await ltFetch('create', { body: { clientId: LT_CLIENT } });
        if (!r || !r.ok) {
            ltToast({ title: 'Error', message: 'No se pudo crear sesión.', duration: 3500 });
            return null;
        }
        LT_ROLE = 'host';
        LT_SESSION_ID = r.session_id;
        ltHostBroadcast();
        if (LT_HOST_BCAST_INTERVAL) clearInterval(LT_HOST_BCAST_INTERVAL);
        LT_HOST_BCAST_INTERVAL = setInterval(ltHostBroadcast, 5000);
        ltUpdateLiveDot('host');
        return r;
    }

    async function ltJoinAsGuest(inviteId) {
        LT_RT = null;   /* el archivo de la sesión lo da el primer poll */
        var r = await ltFetch('accept', { body: { inviteId: inviteId } });
        if (!r || !r.ok) {
            ltToast({ title: 'Error', message: r.error || 'No se pudo unir.', duration: 3500 });
            return;
        }
        LT_ROLE = 'guest';
        LT_SESSION_ID = r.session_id;
        if (LT_GUEST_POLL_T) clearInterval(LT_GUEST_POLL_T);
        ltGuestPoll();
        LT_GUEST_POLL_T = setInterval(ltGuestPoll, 2000);
        ltUpdateLiveDot('guest', r.host_label);
        var name = r.host_label || 'el host';
        ltToast({
            id: 'joined-' + r.session_id,
            title: '🎧 Te has unido a la sesión de ' + name,
            message: 'Ahora escuchas en tiempo real con ' + name + '.',
            duration: 4500,
        });
    }

    async function ltLeave() {
        await ltFetch('leave', { body: {} });
        ltLeaveLocal();
    }
    function ltLeaveLocal(msg) {
        LT_ROLE = null;
        LT_SESSION_ID = null;
        LT_RT = null;   /* el archivo de esta sesión ya no vale */
        if (LT_GUEST_POLL_T)       { clearInterval(LT_GUEST_POLL_T);       LT_GUEST_POLL_T = null; }
        if (LT_HOST_BCAST_INTERVAL){ clearInterval(LT_HOST_BCAST_INTERVAL); LT_HOST_BCAST_INTERVAL = null; }
        if (LT_HOST_BCAST_T)       { clearTimeout(LT_HOST_BCAST_T); LT_HOST_BCAST_T = null; }
        LT_KNOWN_PARTICIPANTS = {};
        ltUpdateLiveDot(null);
        if (msg) ltToast({ title: 'Sesión cerrada', message: msg, duration: 3500 });
        ltRefreshModalStatus();
    }

    /* ── Modal de invitar ────────────────────────────────── */
    async function ltOpenModal() {
        var modal = document.getElementById('mu-lt-modal');
        if (!modal) return;
        modal.style.display = 'block';
        ltRefreshModalStatus();
        var list = document.getElementById('mu-lt-user-list');
        var r = await ltFetch('users');
        if (!r || !r.ok || !r.users || !r.users.length) {
            list.innerHTML = '<div style="font-size:12px;text-align:center;padding:10px;line-height:1.45;">Aún no tienes amigos que invitar.<br><span style="opacity:0.75;font-size:11px;">Seguíos entre vosotros para haceros amigos.</span></div>';
            return;
        }
        list.innerHTML = r.users.map(function(u){
            return '<div class="mu-lt-user-row">' +
                '<span>' + (u.label || u.user_key) + '</span>' +
                '<button data-userkey="' + u.user_key + '">Invitar</button>' +
                '</div>';
        }).join('');
        list.querySelectorAll('button[data-userkey]').forEach(function(b){
            b.addEventListener('click', async function(){
                if (LT_ROLE !== 'host') {
                    var res = await ltStartAsHost();
                    if (!res) return;
                }
                var k = b.getAttribute('data-userkey');
                var inv = await ltFetch('invite', { body: { toUser: k } });
                if (inv && inv.ok) {
                    b.textContent = '✓ Invitado';
                    b.classList.add('invited');
                    b.disabled = true;
                    ltRefreshModalStatus();
                } else {
                    ltToast({ title: 'Error', message: inv.error || 'No se pudo invitar.', duration: 3500 });
                }
            });
        });
    }
    function ltCloseModal() {
        var modal = document.getElementById('mu-lt-modal');
        if (modal) modal.style.display = 'none';
    }
    function ltRefreshModalStatus() {
        var s = document.getElementById('mu-lt-status');
        var endBtn = document.getElementById('mu-lt-end-btn');
        if (!s) return;
        if (LT_ROLE === 'host') {
            s.innerHTML = '🎤 <strong>Hosteando</strong> una sesión. Invita usuarios para que se unan.';
            if (endBtn) endBtn.style.display = '';
        } else if (LT_ROLE === 'guest') {
            s.innerHTML = '🎧 Estás escuchando como invitado.';
            if (endBtn) endBtn.style.display = '';
        } else {
            s.innerHTML = 'No estás en ninguna sesión. Invita a alguien para empezar.';
            if (endBtn) endBtn.style.display = 'none';
        }
    }

    /* ── Polling de invites de listen-together ──────────────
       Ahora delegado al mNotifPollAll() unificado (definido más abajo,
       fuera de este IIFE). Mantenemos la función como stub porque
       ltBootstrap la referencia, pero ya no hace nada — la unificación
       cubre los invites de listen junto con partner/playlist/item. */
    async function ltPollInvites() { /* no-op: ahora mNotifPollAll */ }
    /* Exposición global para que mNotifPollAll pueda aceptar invites de
       listen-together delegando a ltJoinAsGuest (que vive en este scope). */
    window.ltJoinAsGuestFromNotif = ltJoinAsGuest;
    window.ltFetchFromNotif       = ltFetch;

    /* Wire UI buttons — el botón mu-full-lt ya no existe; la entrada
       a Listen Together se hace desde el menú long-press del vinilo. */
    document.addEventListener('DOMContentLoaded', function(){
        var close = document.getElementById('mu-lt-modal-close');
        if (close) close.addEventListener('click', ltCloseModal);
        var end = document.getElementById('mu-lt-end-btn');
        if (end) end.addEventListener('click', function(){ ltLeave(); ltCloseModal(); });
    });
    /* Exposición global para que openVinylMenu (en otro scope) pueda
       abrir el modal de Listen Together. */
    window.ltOpenModal = ltOpenModal;

    /* Bootstrap: recuperar sesión existente al cargar. */
    (async function ltBootstrap(){
        var r = await ltFetch('current');
        if (!r || !r.ok || !r.role) {
            LT_INVITES_POLL_T = setInterval(ltPollInvites, 5000);
            return;
        }
        LT_ROLE = r.role;
        LT_SESSION_ID = r.session ? r.session.id : null;
        if (LT_ROLE === 'guest') {
            if (LT_GUEST_POLL_T) clearInterval(LT_GUEST_POLL_T);
            LT_GUEST_POLL_T = setInterval(ltGuestPoll, 2000);
            ltGuestPoll();
            ltUpdateLiveDot('guest', r.host_label);
        } else if (LT_ROLE === 'host') {
            if (LT_HOST_BCAST_INTERVAL) clearInterval(LT_HOST_BCAST_INTERVAL);
            LT_HOST_BCAST_INTERVAL = setInterval(ltHostBroadcast, 5000);
            ltUpdateLiveDot('host');
        }
    })();

    /* ── Playback control ── */
    /* startAt: segundo por el que empezar (al volver de la TV). */
    function playCurrent(startAt) {
        if (CUR_IDX < 0 || CUR_IDX >= QUEUE.length) return;
        var tr = QUEUE[CUR_IDX];
        if (!tr || !tr.videoId) { next(); return; }
        rememberListened();

        /* WRAPPED tracking: logea el track ANTERIOR antes de cargar el
           nuevo, con el tiempo escuchado real. Cubre next/prev/end. */
        if (_wrappedLastTrack && _wrappedLastTrack.videoId !== tr.videoId) {
            var listenedPrev = 0;
            try {
                if (YT_PLAYER && typeof YT_PLAYER.getCurrentTime === 'function') {
                    listenedPrev = YT_PLAYER.getCurrentTime() || 0;
                }
            } catch (_) {}
            sendWrappedLog(_wrappedLastTrack, listenedPrev, _wrappedLastPlaylistId);
        }
        _wrappedLastTrack      = tr;
        _wrappedLastPlaylistId = (typeof CUR_PL_ID !== 'undefined' && CUR_PL_ID) ? CUR_PL_ID : null;

        renderTrack(tr);
        document.body.classList.add('mu-has-task');
        updateMediaSession(tr);
        startProgressTimer();
        restorePos = 0;
        pendingCue = null;
        /* Esta canción tiene que sonar: si YouTube se queda parado al
           cargarla, onYTState le vuelve a dar a ▶. */
        autoPlayUntil = Date.now() + 10000;
        saveLastQueue();
        /* El widget cambia de canción ya, sin esperar a que YouTube cargue. */
        nativeWidgetState(true, true);
        if (!YT_READY || !YT_PLAYER) { pendingLoadId = tr.videoId; pendingLoadStart = startAt > 0 ? startAt : 0; return; }
        YT_PLAYER.loadVideoById(startAt > 0 ? { videoId: tr.videoId, startSeconds: startAt } : tr.videoId);
        broadcast({ type: 'mushell:track', idx: CUR_IDX, total: QUEUE.length, track: tr, plName: CUR_PL_NAME });
        publishNowPlaying(true, true);
        /* Listen-Together: si soy host, broadcast estado al backend (debounced). */
        if (LT_ROLE === 'host') ltHostBroadcastDebounced();
    }
    function pickRandomIdx() {
        if (QUEUE.length <= 1) return CUR_IDX;
        var r;
        do { r = Math.floor(Math.random() * QUEUE.length); } while (r === CUR_IDX);
        return r;
    }

    /* Historial de lo escuchado para el aleatorio (como el del PC, en
       reproductor.php): ⏮ vuelve a la canción que sonaba antes (no a una
       al azar) y ⏭, después de volver atrás, rehace el mismo camino en
       vez de sortear otra. Cada entrada guarda la playlist y el videoId:
       si la cola ya no es la misma, se descarta. */
    var shuffleBack = [], shuffleForward = [], shuffleNow = null, shuffleNav = false;
    function rememberListened() {
        var entry = { pl: CUR_PL_NAME, idx: CUR_IDX, vid: QUEUE[CUR_IDX].videoId };
        var same = shuffleNow && shuffleNow.vid === entry.vid && shuffleNow.pl === entry.pl;
        /* Una canción nueva que no viene de ⏮/⏭ por el historial (tocada
           en la lista, al azar…) abre camino nuevo: lo de delante se olvida. */
        if (!same && !shuffleNav && shuffleNow) {
            shuffleBack.push(shuffleNow);
            if (shuffleBack.length > 200) shuffleBack.shift();
            shuffleForward = [];
        }
        shuffleNow = entry;
        shuffleNav = false;
    }
    /* Saca del historial la última canción que siga en la cola (-1 si ninguna). */
    function historyStep(stack) {
        while (stack.length) {
            var e = stack.pop();
            if (e.pl === CUR_PL_NAME && QUEUE[e.idx] && QUEUE[e.idx].videoId === e.vid) return e.idx;
        }
        return -1;
    }
    /* ── Cola ("Añadir a la cola" de Música) ── Como en el escritorio
       (colaAnadir de apps/reproductor.php): COLA guarda las añadidas que
       aún no han sonado; al pasar a la siguiente, la primera se mete en
       QUEUE detrás de la actual con _cola y suena; al salir de ella se
       quita y la playlist sigue por donde iba. No pasa por la TV (allí
       manda la cola de la TV). */
    var COLA = [];
    function enqueue(tr) {
        if (!tr || !tr.videoId) return;
        var t = { videoId: tr.videoId, title: tr.title || '', artist: tr.artist || '', duration: tr.duration || 0 };
        /* Sin nada cargado no hay "después": suena ya. */
        if (CUR_IDX < 0 || !QUEUE.length) { loadQueue([t], 0, ''); return; }
        COLA.push(t);
    }
    /* Si la que suena venía de la cola, la quita de QUEUE (CUR_IDX queda
       en la de antes, o -1). */
    function colaQuitaActual() {
        if (!QUEUE[CUR_IDX] || !QUEUE[CUR_IDX]._cola) return false;
        QUEUE.splice(CUR_IDX, 1);
        CUR_IDX--;
        return true;
    }
    function next() {
        if (TV.on) { tvCmd({ c: 'next' }); return; }
        if (CUR_IDX < 0) return;
        colaQuitaActual();
        if (COLA.length) {
            var t = COLA.shift();
            t._cola = true;
            QUEUE.splice(CUR_IDX + 1, 0, t);
            CUR_IDX++;
            playCurrent();
            return;
        }
        if (!QUEUE.length) return;
        if (SHUFFLE_ON && QUEUE.length > 1) {
            /* Si se había vuelto atrás, la que venía después; si no, al azar. */
            var fwd = historyStep(shuffleForward);
            if (fwd !== -1) {
                if (shuffleNow) shuffleBack.push(shuffleNow);
                shuffleNav = true;
                CUR_IDX = fwd;
            } else {
                CUR_IDX = pickRandomIdx();
            }
        } else {
            CUR_IDX = (CUR_IDX + 1) % QUEUE.length;
        }
        playCurrent();
    }
    function prev() {
        if (TV.on) { tvCmd({ c: 'prev' }); return; }
        if (CUR_IDX < 0) return;
        /* ⏮ desde una de la cola: vuelve a la que sonaba antes de ella. */
        if (colaQuitaActual()) {
            if (!QUEUE.length) return;
            if (CUR_IDX < 0) CUR_IDX = QUEUE.length - 1;
            playCurrent();
            return;
        }
        /* En aleatorio, a la que sonaba antes (si queda en el historial);
           si no, la anterior de la lista, como sin aleatorio. */
        var back = SHUFFLE_ON ? historyStep(shuffleBack) : -1;
        if (back !== -1) {
            if (shuffleNow) shuffleForward.push(shuffleNow);
            shuffleNav = true;
            CUR_IDX = back;
        } else {
            CUR_IDX = (CUR_IDX - 1 + QUEUE.length) % QUEUE.length;
        }
        playCurrent();
    }
    function togglePlay() {
        if (TV.on) { tvSonar(!(TV.st && TV.st.on && TV.st.playing)); return; }
        if (CUR_IDX < 0) return;
        /* Última canción recuperada y YouTube aún cargando: suena en
           cuanto esté (⏯ del widget con la app recién abierta). */
        if (!YT_READY || !YT_PLAYER) { if (pendingCue) playWhenReady = true; return; }
        var st = YT_PLAYER.getPlayerState();
        if (st === 1) { autoPlayUntil = 0; YT_PLAYER.pauseVideo(); }
        else          YT_PLAYER.playVideo();
    }

    /* ── Progress timer ──
       Battery-saver: cuando el tab está oculto (pantalla bloqueada o app
       en background), reducimos drásticamente el ritmo del timer porque:
         - La UI no se está renderizando → updates al DOM son inútiles.
         - getCurrentTime() del YT iframe IPCs entre frames cuestan CPU.
         - LT publish y todo el flujo de progreso pueden ir más espaciados.
       Cuando visible volvemos al rate alto (500ms) para que el slider sea
       fluido. La música sigue sonando porque la mantiene el iframe + la
       MediaSession del SO, no nuestro JS. */
    var PROGRESS_INTERVAL_VISIBLE = 500;
    var PROGRESS_INTERVAL_HIDDEN  = 2500;
    function startProgressTimer() {
        if (progressTimer) return;
        var iv = (document.visibilityState === 'hidden')
            ? PROGRESS_INTERVAL_HIDDEN : PROGRESS_INTERVAL_VISIBLE;
        progressTimer = setInterval(tickProgress, iv);
        tickProgress();
    }
    function restartProgressTimer() {
        if (!progressTimer) return;
        clearInterval(progressTimer);
        progressTimer = null;
        startProgressTimer();
    }
    var __NP_TICK = 0;
    var __LAST_POS_TICK = 0;
    var _muScrub = false;   /* true mientras el usuario arrastra la barra */
    function tickProgress() {
        if (TV.on) { tvTick(); return; }
        if (!YT_READY || !YT_PLAYER) return;
        var cur = 0, tot = 0;
        try { cur = YT_PLAYER.getCurrentTime() || 0; tot = YT_PLAYER.getDuration() || 0; } catch (_) {}
        var hidden = (document.visibilityState === 'hidden');
        /* DOM updates SOLO cuando visible — si está oculto no hay nada
           que repintar, evitamos style recalcs y layout invalidations.
           Durante el arrastre (_muScrub) NO repintamos progreso para no
           pisar la previsualización del dedo. */
        if (!hidden && !_muScrub) {
            pintarBarraMusica(cur, tot);
            var pct = tot > 0 ? Math.min(100, (cur / tot) * 100) : 0;
            var fillEl = document.getElementById('mu-full-progress-fill');
            if (fillEl) fillEl.style.width = pct + '%';
            var c1 = document.getElementById('mu-full-time-cur'); if (c1) c1.textContent = fmt(cur);
            var t1 = document.getElementById('mu-full-time-tot'); if (t1) t1.textContent = fmt(tot);
        }
        /* Informa al SO la posición del track — Android usa esto para
           mantener actualizado el progreso en la notificación de media
           SIN que nuestro JS tenga que poll constantemente. Es gratis
           para nosotros (delegación al SO), y mejora la experiencia en
           lock screen incluso si nuestro intervalo es alto. */
        if (tot > 0 && 'mediaSession' in navigator && 'setPositionState' in navigator.mediaSession) {
            try {
                var playRate = 1;
                try { playRate = YT_PLAYER.getPlaybackRate() || 1; } catch (_) {}
                navigator.mediaSession.setPositionState({
                    duration:     tot,
                    position:     Math.min(cur, tot),
                    playbackRate: playRate,
                });
            } catch (_) {}
        }
        /* Sync periódico con la TV cada ~2s visible, ~10s oculto.
           publishNowPlaying tiene su propio throttle. */
        if (Date.now() - __LAST_POS_TICK > 5000) {
            __LAST_POS_TICK = Date.now();
            var isPlaying = false;
            try { isPlaying = YT_PLAYER.getPlayerState() === 1; } catch (_) {}
            if (isPlaying) saveLastPos();
        }
        var npGap = hidden ? 10000 : 2000;
        if (Date.now() - __NP_TICK > npGap) {
            __NP_TICK = Date.now();
            var playing = false;
            try { playing = YT_PLAYER.getPlayerState() === 1; } catch (_) {}
            publishNowPlaying(playing);
        }
    }

    /* ── Tap / arrastre sobre la barra de progreso → busca ese punto ── */
    (function(){
        var bar = document.getElementById('mu-full-progress');
        if (!bar) return;
        function ratioFromX(clientX){
            var rect = bar.getBoundingClientRect();
            if (rect.width <= 0) return 0;
            var r = (clientX - rect.left) / rect.width;
            return Math.max(0, Math.min(1, r));
        }
        function preview(r){
            var fill = document.getElementById('mu-full-progress-fill');
            if (fill) fill.style.width = (r * 100) + '%';
            var tot = TV.on ? tvDur() : ((YT_PLAYER && YT_PLAYER.getDuration) ? (YT_PLAYER.getDuration() || 0) : 0);
            var c1 = document.getElementById('mu-full-time-cur');
            if (c1 && tot > 0) c1.textContent = fmt(r * tot);
        }
        function commit(r){
            if (TV.on) { if (tvDur() > 0) tvSaltar(r * tvDur()); return; }
            if (!YT_PLAYER || !YT_PLAYER.getDuration) return;
            var tot = YT_PLAYER.getDuration() || 0;
            if (tot <= 0) return;
            try { YT_PLAYER.seekTo(r * tot, true); } catch (_) {}
            restorePos = 0;
            saveLastPos();
            nativeWidgetStateNow();
        }
        bar.addEventListener('pointerdown', function(e){
            _muScrub = true;
            try { bar.setPointerCapture(e.pointerId); } catch (_) {}
            preview(ratioFromX(e.clientX));
            e.preventDefault();
        });
        bar.addEventListener('pointermove', function(e){
            if (!_muScrub) return;
            preview(ratioFromX(e.clientX));
        });
        function end(e){
            if (!_muScrub) return;
            _muScrub = false;
            try { bar.releasePointerCapture(e.pointerId); } catch (_) {}
            commit(ratioFromX(e.clientX));
        }
        bar.addEventListener('pointerup', end);
        bar.addEventListener('pointercancel', end);
    })();

    /* ── Fullscreen player ── */
    function openFullscreen() {
        if (CUR_IDX < 0) return;
        var el = document.getElementById('mu-full');
        el.classList.add('visible');
        el.setAttribute('aria-hidden', 'false');
    }
    function closeFullscreen() {
        var el = document.getElementById('mu-full');
        el.classList.remove('visible');
        el.setAttribute('aria-hidden', 'true');
    }
    document.getElementById('mu-full-close').addEventListener('click', closeFullscreen);
    document.getElementById('mu-full-menu').addEventListener('click', closeFullscreen);

    /* Tap en el título del reproductor grande → cierra el fullscreen
       del shell y abre el viewer del álbum del track actual.
       Como musica-mobile.php vive en un iframe, le pasamos el track
       por DOS canales:
         1. Hash en la URL del iframe (#open-album=videoId=...).
            Útil si la app NO estaba cargada todavía: al arrancar lee
            el hash y dispara muOpenAlbumFromTrack.
         2. postMessage `{type:'mu:open-album', tr}` después del load.
            Útil si la app YA estaba cargada (entonces location.replace
            con solo cambio de hash a veces no dispara hashchange según
            navegador) y como red de seguridad si el hash falla por
            cualquier razón.
       Atamos el listener al WRAP, no al span (el span solo ocupa el
       ancho del texto). */
    (function(){
        var wrap = document.getElementById('mu-full-title-wrap');
        if (!wrap) return;
        wrap.style.cursor = 'pointer';
        wrap.addEventListener('click', function(e){
            e.stopPropagation();
            if (CUR_IDX < 0 || !QUEUE[CUR_IDX]) return;
            var tr = QUEUE[CUR_IDX];
            closeFullscreen();
            var trPayload = {
                videoId: tr.videoId || '',
                title:   tr.title   || '',
                artist:  tr.artist  || ''
            };
            var params = new URLSearchParams(trPayload);
            var url = 'apps/mobile/musica-mobile.php#open-album=' + params.toString();
            /* postMessage helper: enviarlo al iframe activo. Si la app
               aún se está cargando, lo enviamos al `load` siguiente. */
            function sendOpenAlbum() {
                try {
                    appFrame.contentWindow.postMessage(
                        { type: 'mu:open-album', tr: trPayload }, '*'
                    );
                } catch (_) {}
            }
            /* Detectar si la app ya está en musica-mobile (postMessage
               directo) o si hay que esperar al load (caso "primera vez
               que se abre musica" o "venía de otra app"). */
            var currentPath = '';
            try {
                currentPath = appFrame.contentWindow.location.pathname || '';
            } catch (_) {}
            var alreadyOnMusica = currentPath.indexOf('musica-mobile.php') !== -1;
            if (alreadyOnMusica) {
                /* Ya está cargada → reusa el iframe + postMessage. */
                openApp(url, 'Música');
                /* Pequeño defer para que muOpenAlbumFromTrack no choque
                   con el hashchange handler que también dispara. */
                setTimeout(sendOpenAlbum, 0);
            } else {
                /* Hay que cargar la app. Esperamos al `load` del iframe
                   y entonces lanzamos postMessage. */
                var onLoad = function() {
                    appFrame.removeEventListener('load', onLoad);
                    sendOpenAlbum();
                };
                appFrame.addEventListener('load', onLoad);
                openApp(url, 'Música');
            }
        });
    })();
    document.getElementById('mu-full-prev').addEventListener('click', prev);
    document.getElementById('mu-full-next').addEventListener('click', next);
    document.getElementById('mu-full-toggle').addEventListener('click', togglePlay);

    /* ── Lock screen ── */
    function openLock() {
        if (CUR_IDX < 0) return;
        /* En la app de Android no hay pantalla de bloqueo: así tampoco se
           abre sola al volver del segundo plano (attachAutoLock). */
        if (document.documentElement.classList.contains('is-native-app')) return;
        var lock = document.getElementById('mu-lock');
        var hint = document.getElementById('mu-lock-hint');
        if (hint) { hint.style.transform = ''; hint.style.opacity = ''; }
        lock.classList.add('visible');
        lock.setAttribute('aria-hidden', 'false');
        /* Apaga los filtros LCD del fullscreen subyacente vía CSS. */
        document.body.classList.add('mu-lock-active');
        muRequestFs();
        /* Notifica al heartbeat de presencia que el usuario está en lock
           screen del reproductor → debe pasar a 'away'. Escuchar música
           no es actividad. */
        try { window.dispatchEvent(new Event('melon:idle:on')); } catch (_) {}
    }
    function closeLock() {
        var lock = document.getElementById('mu-lock');
        var hint = document.getElementById('mu-lock-hint');
        lock.classList.remove('visible');
        lock.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('mu-lock-active');
        setTimeout(function(){ if (hint) { hint.style.transform = ''; hint.style.opacity = ''; } }, 1200);
        muExitFs();
        /* Salimos del lock screen → el heartbeat vuelve a 'online'. */
        try { window.dispatchEvent(new Event('melon:idle:off')); } catch (_) {}
    }
    function muRequestFs() {
        var el = document.documentElement;
        var fn = el.requestFullscreen || el.webkitRequestFullscreen;
        if (fn) try { fn.call(el).catch(function(){}); } catch (_) {}
    }
    function muExitFs() {
        var fn = document.exitFullscreen || document.webkitExitFullscreen;
        if (fn && (document.fullscreenElement || document.webkitFullscreenElement)) {
            try { fn.call(document).catch(function(){}); } catch (_) {}
        }
    }
    document.getElementById('mu-full-lock').addEventListener('click', openLock);

    /* Shuffle: toggle visual + comportamiento. */
    /* desdeTv: lo cuenta la TV (no se le vuelve a mandar). */
    function setShuffle(on, desdeTv) {
        SHUFFLE_ON = on;
        if (TV.on && !desdeTv) {
            if (TV.st) TV.st.shuffle = on;
            tvCmd({ c: 'shuffle', on: on });
        }
        var btn = document.getElementById('mu-full-shuffle');
        btn.classList.toggle('is-on', SHUFFLE_ON);
        btn.setAttribute('aria-pressed', SHUFFLE_ON ? 'true' : 'false');
        /* En la app se recuerda con la última canción (restoreLast). */
        if (IS_ANDROID_APP) { try { localStorage.setItem(LAST_SHUFFLE_KEY, SHUFFLE_ON ? '1' : '0'); } catch (_) {} }
        nativeWidgetStateNow();
    }
    document.getElementById('mu-full-shuffle').addEventListener('click', function(){
        setShuffle(!SHUFFLE_ON);
    });

    /* Letra: 1 tap → abre panel sobre el player; doble-tap rápido (<400ms)
       → cierra. Esto se delega a window.mLyricsHandleTap expuesto por
       el módulo mLyricsModule más abajo. */
    var lyricsBtn = document.getElementById('mu-full-lyrics');
    if (lyricsBtn) lyricsBtn.addEventListener('click', function(){
        if (typeof window.mLyricsHandleTap === 'function') window.mLyricsHandleTap();
    });

    /* (mu-full-add eliminado — la opción "Añadir a playlist" ahora vive
       solo en el menú long-press del vinilo, evitando duplicidad.) */

    /* ── TV: el móvil de mando (botón 📺) ──
       La TV (tv.php) suena y lleva la cola; el móvil le manda órdenes
       (assets/music/tv-api.php cmd) y lee cómo va en su archivo de
       rt/tv/ (estático: no gasta PHP), cada 1 s (5 s en segundo plano).
       📺 sin pulsar: si hay una TV encendida (su estado tiene menos de
       2,5 min), la música pasa a ella donde iba y el YouTube del móvil se
       calla; si no, la ventana para emparejar una. 📺 pulsado: vuelve al
       móvil donde iba la TV, y la TV se queda esperando. Si se cierra la
       app, la TV sigue; al abrirla otra vez vuelve a ser su mando
       (localStorage melonTv:on). */
    var TV_RT    = <?= json_encode($tvRt) ?>;
    var TV_RELOJ = <?= tv_ahora() ?> - Date.now();   /* servidor − móvil (ms) */
    var TV_KEY   = 'melonTv:on';

    function tvAhora() { return Date.now() + TV_RELOJ; }
    /* Los archivos de rt/tv/ son HTML con el JSON en <pre id="d"> (los
       lee también la TV con un iframe). */
    function tvLeer(url) {
        return fetch(url, { cache: 'no-cache', credentials: 'same-origin' })
            .then(function(r){ return r.ok ? r.text() : ''; })
            .then(function(html){
                var m = /<pre id="d">([\s\S]*?)<\/pre>/.exec(html || '');
                if (!m) return null;
                var t = document.createElement('textarea');
                t.innerHTML = m[1];
                return JSON.parse(t.value);
            })
            .catch(function(){ return null; });
    }
    function tvViva(st) { return !!(st && st.t && tvAhora() - st.t < 150000); }
    function tvDur() {
        var st = TV.st;
        return (st && (st.dur || (st.track && st.track.duration))) || 0;
    }
    function tvPos() {
        var st = TV.st;
        if (!st || !st.track) return 0;
        var p = st.pos || 0;
        if (st.playing) p += Math.max(0, (tvAhora() - st.t) / 1000);
        var d = tvDur();
        return d > 0 ? Math.min(p, d) : p;
    }

    /* Orden a la TV. Mientras no conteste, lo que diga el archivo de la
       TV es de antes de la orden: no se pinta (ver tvAplicar). */
    function tvCmd(o) {
        TV.pendientes++;
        return fetch('assets/music/tv-api.php?action=cmd', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(o)
        }).then(function(r){ return r.json(); })
          .catch(function(){ return null; })
          .then(function(d){
              TV.pendientes--;
              if (d && d.n) TV.ultimaN = Math.max(TV.ultimaN, d.n);
              else if (window.mToast) mToast({ id: 'tv', title: '📺 TV', message: 'No se ha podido mandar a la TV.' });
              return d;
          });
    }
    /* Lo que suena en el móvil, a la TV (donde iba). */
    function tvCargar(play, pos) {
        var tr = QUEUE[CUR_IDX];
        if (!tr) return;
        TV.st = { on: 1, track: tr, idx: CUR_IDX, pl: CUR_PL_NAME, playing: !!play, pos: pos || 0,
                  dur: tr.duration || 0, shuffle: SHUFFLE_ON, t: tvAhora(), n: 0 };
        tvPintar();
        tvCmd({ c: 'load', queue: QUEUE, idx: CUR_IDX, pos: pos || 0, play: !!play, shuffle: SHUFFLE_ON, pl: CUR_PL_NAME });
    }
    function tvSonar(play) {
        if (!TV.st || !TV.st.on) return;
        TV.st.pos = tvPos();
        TV.st.t = tvAhora();
        TV.st.playing = play;
        pintarPlay(play);
        tvCmd({ c: play ? 'play' : 'pause' });
    }
    function tvSaltar(pos) {
        if (!TV.st || !TV.st.on) return;
        TV.st.pos = pos;
        TV.st.t = tvAhora();
        tvTick();
        tvCmd({ c: 'seek', pos: pos });
    }

    function tvBoton(on) {
        var b = document.getElementById('mu-full-tv');
        if (!b) return;
        b.classList.toggle('is-on', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    function tvEntrar(st) {
        var sonaba = false, pos = 0;
        try { sonaba = YT_PLAYER.getPlayerState() === 1; pos = YT_PLAYER.getCurrentTime() || 0; } catch (_) {}
        if (!pos && restorePos) pos = restorePos;
        TV.on = true;
        TV.st = st;
        TV.ultimaN = 0;
        TV.mostrado = '';
        try { localStorage.setItem(TV_KEY, '1'); } catch (_) {}
        tvBoton(true);
        autoPlayUntil = 0;
        playWhenReady = false;
        try { if (YT_PLAYER) YT_PLAYER.pauseVideo(); } catch (_) {}
        if (CUR_IDX >= 0 && QUEUE[CUR_IDX]) {
            tvCargar(sonaba, pos);
        } else if (st && st.on) {
            /* Nada en el móvil y la TV ya suena: se coge lo suyo. */
            tvAdoptar(st);
        }
        startProgressTimer();
        tvPoll();
    }
    /* La TV ya suena (app recién abierta, o nada puesto en el móvil): su
       cola pasa a ser la del móvil, para seguir con ella al volver. */
    function tvAdoptar(st) {
        tvLeer(TV_RT.cola).then(function(c){
            if (c && c.queue && c.queue.length) {
                QUEUE = c.queue;
                CUR_PL_NAME = st.pl || '';
            }
            TV.st = st;
            tvPintar();
        });
    }
    /* Volver al móvil. stop: la TV se queda esperando. seguir: el móvil
       sigue sonando donde iba la TV (si sonaba). */
    function tvSalir(stop, seguir) {
        var st = TV.st;
        var sonaba = !!(st && st.on && st.playing);
        var pos = tvPos();
        TV.on = false;
        TV.st = null;
        TV.mostrado = '';
        clearTimeout(TV.timer);
        try { localStorage.removeItem(TV_KEY); } catch (_) {}
        tvBoton(false);
        if (stop) tvCmd({ c: 'stop' });
        if (!st || !st.on || CUR_IDX < 0 || !QUEUE[CUR_IDX]) { pintarPlay(false); return; }
        if (sonaba && seguir) {
            playCurrent(pos);
        } else {
            var tr = QUEUE[CUR_IDX];
            restorePos = pos;
            renderTrack(tr);
            pintarPlay(false);
            if (YT_READY && YT_PLAYER) YT_PLAYER.cueVideoById({ videoId: tr.videoId, startSeconds: pos });
            else pendingCue = tr.videoId;
        }
    }

    function tvPoll() {
        clearTimeout(TV.timer);
        if (!TV.on) return;
        tvLeer(TV_RT.estado).then(function(st){
            if (!TV.on) return;
            if (st) tvAplicar(st);
            TV.timer = setTimeout(tvPoll, document.visibilityState === 'hidden' ? 5000 : 1000);
        });
    }
    function tvAplicar(st) {
        /* Aún no ha hecho la última orden: lo de antes no se pinta. */
        if (TV.pendientes > 0 || (st.n || 0) < TV.ultimaN) {
            if (!tvViva(st)) tvPerdida();
            return;
        }
        if (!tvViva(st)) { tvPerdida(); return; }
        if (!st.on) {
            /* Esperando: si estaba sonando, alguien la ha parado (o se ha
               recargado sin canción). */
            if (TV.st && TV.st.on) {
                tvSalir(false, false);
                if (window.mToast) mToast({ id: 'tv', title: '📺 TV', message: 'La TV ha dejado de sonar.' });
            }
            return;
        }
        TV.st = st;
        tvPintar();
    }
    function tvPerdida() {
        tvSalir(false, false);
        if (window.mToast) mToast({ id: 'tv', title: '📺 TV', message: 'No se encuentra la TV. La música vuelve al móvil.' });
    }
    /* Pinta en el móvil lo que suena en la TV. */
    function tvPintar() {
        var st = TV.st;
        if (!st || !st.on || !st.track) return;
        var vid = st.track.videoId;
        if (!(QUEUE[st.idx] && QUEUE[st.idx].videoId === vid)) {
            for (var i = 0; i < QUEUE.length; i++) if (QUEUE[i].videoId === vid) { st.idx = i; break; }
        }
        if (QUEUE[st.idx] && QUEUE[st.idx].videoId === vid) CUR_IDX = st.idx;
        if (TV.mostrado !== vid) {
            TV.mostrado = vid;
            renderTrack(QUEUE[CUR_IDX] && QUEUE[CUR_IDX].videoId === vid ? QUEUE[CUR_IDX] : st.track);
            document.body.classList.add('mu-has-task');
        }
        pintarPlay(!!st.playing);
        if (!!st.shuffle !== SHUFFLE_ON) setShuffle(!!st.shuffle, true);
        tvTick();
    }
    function tvTick() {
        if (document.visibilityState === 'hidden' || _muScrub) return;
        var cur = tvPos(), tot = tvDur();
        pintarBarraMusica(cur, tot);
        var fillEl = document.getElementById('mu-full-progress-fill');
        if (fillEl) fillEl.style.width = (tot > 0 ? Math.min(100, cur / tot * 100) : 0) + '%';
        var c1 = document.getElementById('mu-full-time-cur'); if (c1) c1.textContent = fmt(cur);
        var t1 = document.getElementById('mu-full-time-tot'); if (t1) t1.textContent = fmt(tot);
    }

    /* Emparejar una TV: token (QR, enlace.php?tv=… abierto con la app) o
       el código que enseña. */
    function tvEmparejar(datos) {
        return fetch('assets/music/tv-api.php?action=pair', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(datos)
        }).then(function(r){ return r.json(); })
          .catch(function(){ return { ok: false, error: 'Sin conexión' }; })
          .then(function(d){
              d = d || {};
              if (d.ok) {
                  var bd = document.getElementById('mu-tv-backdrop');
                  if (bd) bd.hidden = true;
                  if (window.mToast) mToast({ id: 'tv', title: '📺 TV conectada', message: 'Pulsa 📺 en el reproductor para que suene en ella.' });
              } else if (!datos.code && window.mToast) {
                  mToast({ id: 'tv', title: '📺 TV', message: d.error || 'No se ha podido conectar la TV.' });
              }
              return d;
          });
    }

    /* Ventana para emparejar (📺 sin ninguna TV encendida). */
    (function attachTvCast(){
        var bd        = document.getElementById('mu-tv-backdrop');
        var closeBtn  = document.getElementById('mu-tv-close');
        var openBtn   = document.getElementById('mu-full-tv');
        var urlInput  = document.getElementById('mu-tv-url');
        var copyBtn   = document.getElementById('mu-tv-copy');
        var urlInline = document.getElementById('mu-tv-url-inline');
        var codeInput = document.getElementById('mu-tv-code');
        var codeMeta  = document.getElementById('mu-tv-code-meta');
        var pairBtn   = document.getElementById('mu-tv-pair');

        /* LAN_URL (.env) si la hay: Smart TVs viejas que no terminan el
           TLS moderno, por HTTP plano en la red de casa. Si no, esta web.
           Con el "http(s)://" entero: si solo va el host, muchas TVs le
           ponen https:// por su cuenta. */
        var lanUrl = bd.getAttribute('data-lan-url') || '';
        var tvUrl  = lanUrl || (location.origin + location.pathname.replace(/\/[^\/]*$/, '/') + 'tv.php');

        function open(){
            urlInput.value = tvUrl;
            urlInline.textContent = tvUrl;
            codeInput.value = '';
            codeMeta.textContent = '';
            bd.hidden = false;
        }
        function close(){ bd.hidden = true; }

        openBtn.addEventListener('click', function(){
            if (TV.on) { tvSalir(true, true); return; }
            if (!TV_RT) { open(); return; }
            openBtn.disabled = true;
            tvLeer(TV_RT.estado).then(function(st){
                openBtn.disabled = false;
                if (tvViva(st)) tvEntrar(st);
                else open();
            });
        });
        closeBtn.addEventListener('click', close);
        bd.addEventListener('click', function(e){ if (e.target === bd) close(); });

        /* "123 456" mientras se escribe. */
        codeInput.addEventListener('input', function(){
            var d = codeInput.value.replace(/\D/g, '').slice(0, 6);
            codeInput.value = d.length > 3 ? d.slice(0, 3) + ' ' + d.slice(3) : d;
            codeMeta.textContent = '';
        });
        function emparejar(){
            var code = codeInput.value.replace(/\D/g, '');
            if (code.length !== 6) { codeMeta.textContent = 'El código tiene 6 cifras'; return; }
            pairBtn.disabled = true;
            codeMeta.textContent = 'Conectando…';
            tvEmparejar({ code: code }).then(function(d){
                pairBtn.disabled = false;
                codeMeta.textContent = d.ok ? '' : (d.error || 'No se ha podido conectar');
            });
        }
        pairBtn.addEventListener('click', emparejar);
        codeInput.addEventListener('keydown', function(e){ if (e.key === 'Enter') emparejar(); });

        copyBtn.addEventListener('click', function(){
            urlInput.select();
            try {
                if (navigator.clipboard) navigator.clipboard.writeText(tvUrl);
                else document.execCommand('copy');
                copyBtn.textContent = '✓ Copiado';
                setTimeout(function(){ copyBtn.textContent = 'Copiar'; }, 1500);
            } catch (_) {}
        });
    })();

    /* Swipe-up para desbloquear (solo el hint se mueve). */
    (function attachLockSwipe(){
        var lock = document.getElementById('mu-lock');
        var hint = document.getElementById('mu-lock-hint');
        var sy = null;
        function thr(){ return window.innerHeight / 3; }
        lock.addEventListener('touchstart', function(e){
            if (!e.touches || e.touches.length !== 1) return;
            sy = e.touches[0].clientY;
            hint.style.transition = 'none';
        }, { passive: true });
        lock.addEventListener('touchmove', function(e){
            if (sy === null || !e.touches[0]) return;
            var dy = sy - e.touches[0].clientY;
            if (dy > 0) {
                /* Solo translateY: el CSS centra el hint con left:0;right:0;
                   text-align:center (no por translateX). Aplicar translateX
                   aquí lo descentraba hacia la izquierda durante el swipe. */
                hint.style.transform = 'translateY(' + (-dy * 1.8) + 'px)';
                hint.style.opacity = String(0.8 - Math.min(1, dy/thr()) * 0.6);
            }
        }, { passive: true });
        function end(e){
            if (sy === null) return;
            var t = e.changedTouches && e.changedTouches[0];
            var dy = t ? (sy - t.clientY) : 0;
            sy = null;
            hint.style.transition = '';
            if (dy >= thr()) closeLock();
            else { hint.style.transform = ''; hint.style.opacity = ''; }
        }
        lock.addEventListener('touchend',    end);
        lock.addEventListener('touchcancel', end);
    })();

    /* ── Auto-lock al volver del background ──
       Si la app estaba con una pista cargada cuando la pantalla se
       apagó (o el usuario salió a otra app), al volver mostramos el
       lock screen para que tenga la info de "now playing" delante.
       Skip si el lock ya está abierto o si no hay pista. */
    (function attachAutoLock(){
        var wasActiveOnHide = false;
        document.addEventListener('visibilitychange', function(){
            if (document.visibilityState === 'hidden') {
                wasActiveOnHide = (CUR_IDX >= 0);
            } else if (document.visibilityState === 'visible') {
                if (wasActiveOnHide && CUR_IDX >= 0) {
                    var lock = document.getElementById('mu-lock');
                    if (!lock.classList.contains('visible')) openLock();
                }
                wasActiveOnHide = false;
            }
        });
    })();

    /* ── Battery saver — throttle de TODOS los timers cuando el tab
       está oculto (pantalla bloqueada o app en background).
       La música no la mantiene nuestro JS: la mantiene el iframe de YT
       + la MediaSession del SO. Nuestro JS solo actualiza UI y sincroniza
       Listen Together. Cuando hidden, podemos espaciar drásticamente:
         - progressTimer: 500ms → 2500ms (UI invisible, basta para
           que setPositionState mantenga la notificación al día)
         - LT_GUEST_POLL: 2s → 10s (el host sigue tocando, podemos
           tolerar 10s de drift que se corrige al volver)
         - LT_HOST_BCAST: 5s → 15s
         - LT_INVITES_POLL: 5s → 30s (invitaciones no son urgentes)
       Al volver visible, restauramos. */
    (function attachBatterySaver(){
        function reschedule(timerVar, fn, ivVisible, ivHidden) {
            /* Closure helper para reiniciar un setInterval con nuevo
               ritmo. Devuelve el nuevo handle. */
            if (!window[timerVar]) return null;
            clearInterval(window[timerVar]);
            var iv = (document.visibilityState === 'hidden') ? ivHidden : ivVisible;
            return setInterval(fn, iv);
        }
        function applyHiddenClass(){
            /* Toggle body.mu-hidden — el CSS pausa todas las animaciones
               cuando el tab no es visible. Chrome móvil y PWAs Android
               no siempre las pausan automáticamente (a diferencia de
               desktop), así que lo forzamos explícitamente. */
            document.body.classList.toggle('mu-hidden', document.visibilityState === 'hidden');
        }
        applyHiddenClass();
        document.addEventListener('visibilitychange', function(){
            applyHiddenClass();
            /* Progress timer — reusa la función helper que ya respeta visibility. */
            if (typeof restartProgressTimer === 'function') restartProgressTimer();
            /* LT polls — guard porque podrían estar inactivos según rol.
               IMPORTANTE: NO los paramos, solo los espaciamos. Eso garantiza
               que el host móvil sigue avisando a la TV de cambios cada
               15s aunque esté hidden (en lugar de cada 5s). El guest móvil
               sigue recibiendo updates del host cada 10s. La música y el
               handoff a TV NO se rompen. */
            try {
                if (typeof LT_GUEST_POLL_T !== 'undefined' && LT_GUEST_POLL_T) {
                    LT_GUEST_POLL_T = reschedule('LT_GUEST_POLL_T', ltGuestPoll, 2000, 10000);
                }
            } catch (_) {}
            try {
                if (typeof LT_HOST_BCAST_INTERVAL !== 'undefined' && LT_HOST_BCAST_INTERVAL) {
                    LT_HOST_BCAST_INTERVAL = reschedule('LT_HOST_BCAST_INTERVAL', ltHostBroadcast, 5000, 15000);
                }
            } catch (_) {}
            try {
                if (typeof LT_INVITES_POLL_T !== 'undefined' && LT_INVITES_POLL_T) {
                    LT_INVITES_POLL_T = reschedule('LT_INVITES_POLL_T', ltPollInvites, 5000, 30000);
                }
            } catch (_) {}
        });
    })();

    /* ── Barra de tareas de música (sustituye al vinilo flotante) ──
       Tocar la canción abre el reproductor grande; "⚙ Ajustes" hace lo
       mismo que el enlace de la barra de estado, que con música está
       oculto. */
    (function attachTask(){
        function tecla(el, fn){
            if (!el) return;
            el.addEventListener('click', fn);
            el.addEventListener('keydown', function(e){
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); fn(); }
            });
        }
        tecla(document.getElementById('mu-task-song'), openFullscreen);
        tecla(document.getElementById('mu-task-set'), function(){
            var l = document.getElementById('mh-settings-link');
            if (l) l.click();
        });
    })();

    /* ── Modales del shell (action menu + playlist picker + alerts) ──
       Bottom-sheets Win98 reutilizables. El long-press sobre el vinilo
       y el botón "+" del fullscreen usan estos para sus acciones. */

    function getCurrentTrack(){
        return (CUR_IDX >= 0 && QUEUE[CUR_IDX]) ? QUEUE[CUR_IDX] : null;
    }

    function shellOpenModal(opts){
        var bd = document.createElement('div');
        bd.className = 'shell-modal-backdrop';
        bd.innerHTML =
            '<div class="window shell-modal">' +
                '<div class="title-bar">' +
                    '<div class="title-bar-text">' + esc(opts.title || '') + '</div>' +
                    '<div class="title-bar-controls">' +
                        '<button aria-label="Close" type="button"></button>' +
                    '</div>' +
                '</div>' +
                '<div class="window-body"></div>' +
            '</div>';
        document.body.appendChild(bd);
        var body = bd.querySelector('.window-body');
        if (typeof opts.body === 'string') body.innerHTML = opts.body;
        function close(){
            if (!bd.parentNode) return;
            bd.parentNode.removeChild(bd);
            if (typeof opts.onClose === 'function') opts.onClose();
        }
        bd.querySelector('.title-bar-controls button').addEventListener('click', close);
        bd.addEventListener('click', function(e){ if (e.target === bd) close(); });
        return { body: body, close: close, root: bd };
    }
    function shellAlert(msg, title){
        var m = shellOpenModal({
            title: title || 'Aviso',
            body:
                '<div class="shell-modal-msg">' + esc(msg) + '</div>' +
                '<div class="shell-modal-actions">' +
                    '<button class="button default" data-act="ok" type="button">OK</button>' +
                '</div>'
        });
        m.body.querySelector('[data-act="ok"]').addEventListener('click', m.close);
    }
    function shellConfirm(msg, onOk){
        var m = shellOpenModal({
            title: 'Confirmar',
            body:
                '<div class="shell-modal-msg">' + esc(msg) + '</div>' +
                '<div class="shell-modal-actions">' +
                    '<button class="button" data-act="no" type="button">Cancelar</button>' +
                    '<button class="button default" data-act="ok" type="button">OK</button>' +
                '</div>'
        });
        m.body.querySelector('[data-act="no"]').addEventListener('click', m.close);
        m.body.querySelector('[data-act="ok"]').addEventListener('click', function(){
            m.close(); if (typeof onOk === 'function') onOk();
        });
    }

    /* ── Actualizar la app de Android (MelonUpdaterPlugin) ──
       Como el escritorio (electron/updater.js): mira cada 5 min si hay
       versión nueva y avisa con una ventana. "Más tarde" (o cerrarla)
       calla esa versión hasta que se vuelva a abrir la app. La app
       baja el APK y abre el instalador de Android, que la actualiza
       encima sin perder nada. Sin el plugin (navegador, PWA o app
       vieja) nativePromise no existe o falla y no se avisa. */
    (function setupAppUpdater(){
        var cap = window.Capacitor;
        if (!cap || typeof cap.nativePromise !== 'function') return;
        var KEY = 'melonApkLater';
        var open = false;
        function laterFor() {
            try { return +sessionStorage.getItem(KEY) || 0; } catch (_) { return 0; }
        }
        function check() {
            if (open) return;
            cap.nativePromise('MelonUpdater', 'check').then(function(r){
                if (open || !r || !r.available || r.versionCode <= laterFor()) return;
                showUpdate(r);
            }).catch(function(){});
        }
        function showUpdate(r) {
            open = true;
            var installing = false;
            var m = shellOpenModal({
                title: 'Actualización',
                body:
                    '<div class="shell-modal-msg">Hay una versión nueva de Melon Hub' +
                        (r.versionName ? ' (' + esc(r.versionName) + ')' : '') + '.</div>' +
                    '<div class="shell-modal-actions">' +
                        '<button class="button" data-act="later" type="button">Más tarde</button>' +
                        '<button class="button default" data-act="update" type="button">Actualizar</button>' +
                    '</div>',
                onClose: function(){
                    open = false;
                    window.removeEventListener('melonUpdateProgress', onProgress);
                    if (!installing) { try { sessionStorage.setItem(KEY, String(r.versionCode)); } catch (_) {} }
                }
            });
            var msg = m.body.querySelector('.shell-modal-msg');
            var btnLater = m.body.querySelector('[data-act="later"]');
            var btnUpdate = m.body.querySelector('[data-act="update"]');
            function onProgress(e) {
                msg.textContent = e.percent >= 0 ? 'Descargando… ' + e.percent + '%' : 'Descargando…';
            }
            btnLater.addEventListener('click', m.close);
            btnUpdate.addEventListener('click', function(){
                btnLater.disabled = btnUpdate.disabled = true;
                msg.textContent = 'Descargando…';
                window.addEventListener('melonUpdateProgress', onProgress);
                cap.nativePromise('MelonUpdater', 'install').then(function(res){
                    if (res && res.status === 'installing') {
                        /* Sigue el instalador de Android. */
                        installing = true;
                        m.close();
                        return;
                    }
                    msg.textContent = 'Para actualizar, permite que Melon Hub instale aplicaciones y vuelve a intentarlo.';
                    btnLater.disabled = btnUpdate.disabled = false;
                    btnUpdate.textContent = 'Reintentar';
                }).catch(function(){
                    msg.textContent = 'No se pudo descargar la actualización. Comprueba la conexión y vuelve a intentarlo.';
                    btnLater.disabled = btnUpdate.disabled = false;
                    btnUpdate.textContent = 'Reintentar';
                });
            });
        }
        check();
        setInterval(check, 5 * 60 * 1000);
    })();

    /* Menú vinilo: 2 acciones (perfil + playlist). */
    /* Icono musicaIcon.png para la opción "Corregir" (lo reescribe
       icon-pack.js según el pack activo). */
    var SHELL_FIX_ICON =
        '<img src="assets/img/appIcons/musicaIcon.png" alt="" ' +
            'style="width:16px;height:16px;object-fit:contain;image-rendering:pixelated;vertical-align:middle;">';

    /* Menú del vinilo: el común de los menús de mantener pulsado de Música
       (muMenuCancion de musica-mobile.php, 1/12): Añadir a la cola ·
       📋 Añadir a una playlist · Corregir · 🎧 Escuchar juntos · "…" con
       🔗 Copiar enlace y ➕ Añadir a mi perfil. Mismo aspecto (lista
       .shell-menu-*, como .mu-modal-list). */
    /* "🔗 Compartir…" de la que suena (melon-share.js), con "Empezar en". */
    function shellCompartir(tr){
        if (!tr || !tr.videoId || !window.melonCompartirCancion) return;
        var t = getTiempo();
        window.melonCompartirCancion(tr, { desde: t.pos, duracion: t.dur || tr.duration || 0, movil: true });
    }
    function openVinylMenu(){
        var tr = getCurrentTrack(); if (!tr) return;
        /* Etiqueta de Listen Together según rol actual. */
        var ltLabel = 'Escuchar juntos…';
        if (typeof LT_ROLE !== 'undefined') {
            if (LT_ROLE === 'host')  ltLabel = 'Invitar a más usuarios…';
            if (LT_ROLE === 'guest') ltLabel = 'Ver sesión actual';
        }
        function fila(act, html) { return '<div class="shell-menu-item" data-act="' + act + '"><div class="item-main">' + html + '</div></div>'; }
        var mas = (window.melonCompartirCancion && tr.videoId ? fila('link', '🔗 Compartir…') : '') + fila('profile', '➕ Añadir a mi perfil');
        var m = shellOpenModal({
            title: 'Opciones',
            body:
                '<p class="shell-menu-msg">' + esc(tr.title || tr.videoId || 'Canción') + (tr.artist ? ' — ' + esc(tr.artist) : '') + '</p>' +
                '<div class="shell-menu-list">' +
                    fila('queue', 'Añadir a la cola') +
                    fila('playlist', '📋 Añadir a una playlist') +
                    fila('fix', SHELL_FIX_ICON + 'Corregir') +
                    fila('listen-together', '🎧 ' + ltLabel) +
                    '<div class="shell-menu-mas" role="button" aria-expanded="false"><div class="item-main">…</div>' +
                        '<svg width="4" height="7" viewBox="0 0 4 7" aria-hidden="true"><path d="M0 0h1v1h1v1h1v1h1v1h-1v1h-1v1h-1v1h-1z" fill="currentColor"/></svg>' +
                    '</div><div class="shell-menu-sub" hidden>' + mas + '</div>' +
                '</div>' +
                '<div class="shell-modal-actions"><button class="button" data-act="cancel" type="button">Cerrar</button></div>'
        });
        /* "…": se despliega debajo, dentro de la lista; otro toque lo recoge. */
        var t = m.body.querySelector('.shell-menu-mas');
        t.addEventListener('click', function(){
            var sub = t.nextElementSibling, abrir = sub.hasAttribute('hidden');
            if (abrir) sub.removeAttribute('hidden'); else sub.setAttribute('hidden', '');
            t.classList.toggle('abierto', abrir);
            t.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            if (abrir) sub.lastElementChild.scrollIntoView({ block: 'nearest' });
        });
        m.body.querySelector('[data-act="cancel"]').addEventListener('click', m.close);
        m.body.querySelectorAll('.shell-menu-item').forEach(function(el){
            el.addEventListener('click', function(){
                var act = el.dataset.act;
                m.close();
                if (act === 'queue') {
                    enqueue(tr);
                    if (window.melonAviso) window.melonAviso('Añadida a la cola');
                }
                if (act === 'playlist') openShellPlaylistPicker(tr);
                if (act === 'fix')      shellReportWrongAlbum(tr);
                if (act === 'listen-together' && typeof window.ltOpenModal === 'function') window.ltOpenModal();
                if (act === 'link')     shellCompartir(tr);
                if (act === 'profile')  addCurrentToProfile(tr);
            });
        });
    }

    /* ─── CORREGIR CANCIÓN (shell móvil) ──────────────────────────────
       Port del muReportWrongAlbum de musica-mobile: corrige título,
       artista, link de YouTube y/o álbum del track actual. Persiste por
       videoId vía report-album. El álbum se busca en vivo y al elegir un
       resultado queda seleccionado; se envía al pulsar Guardar. */
    function shellReportWrongAlbum(tr){
        if (!tr || !tr.videoId) { shellAlert('Esta canción no se puede corregir.'); return; }
        var chosenAlbum = null;
        var inLbl = 'font-size:11px;font-weight:bold;display:block;margin:0 0 2px;';
        var inSty = 'width:100%;box-sizing:border-box;margin-bottom:8px;';
        var m = shellOpenModal({
            title: 'Corregir canción',
            body:
                '<p class="shell-modal-msg" style="text-align:left;font-size:11px;line-height:1.45;opacity:0.85;margin:0 0 8px;">' +
                    'Corrige los datos de esta canción. Se guardan para siempre: al añadirla a otra playlist o importarla se usarán estos valores.' +
                '</p>' +
                '<label style="' + inLbl + '">Título</label>' +
                '<input type="text" class="sfx-title" autocomplete="off" placeholder="Título de la canción" style="' + inSty + '">' +
                '<label style="' + inLbl + '">Artista</label>' +
                '<input type="text" class="sfx-artist" autocomplete="off" placeholder="Nombre del artista" style="' + inSty + '">' +
                '<label style="' + inLbl + '">Link de YouTube</label>' +
                '<input type="text" class="sfx-link" autocomplete="off" placeholder="Pega un enlace de YouTube (opcional)" style="' + inSty + '">' +
                '<label style="' + inLbl + '">Álbum</label>' +
                '<input type="text" class="sfx-album" autocomplete="off" placeholder="Escribe el nombre del álbum (opcional)…" style="width:100%;box-sizing:border-box;">' +
                '<div class="sfx-chosen" style="display:none;align-items:center;gap:8px;margin-top:6px;padding:4px 6px;border:1px solid var(--bezel-dark-2,grey);"></div>' +
                '<div class="sfx-results" style="margin-top:6px;max-height:34vh;overflow-y:auto;"></div>' +
                '<div class="shell-modal-actions">' +
                    '<button class="button" data-act="cancel" type="button">Cancelar</button>' +
                    '<button class="button default" data-act="save" type="button">Guardar</button>' +
                '</div>'
        });
        var titleIn  = m.body.querySelector('.sfx-title');
        var artistIn = m.body.querySelector('.sfx-artist');
        var linkIn   = m.body.querySelector('.sfx-link');
        var input    = m.body.querySelector('.sfx-album');
        var resultsEl= m.body.querySelector('.sfx-results');
        var chosenEl = m.body.querySelector('.sfx-chosen');
        titleIn.value  = tr.title  || '';
        artistIn.value = tr.artist || '';
        m.body.querySelector('[data-act="cancel"]').addEventListener('click', m.close);

        function renderChosen(){
            if (!chosenAlbum) { chosenEl.style.display = 'none'; chosenEl.innerHTML = ''; return; }
            chosenEl.style.display = 'flex';
            chosenEl.innerHTML =
                '<img src="' + esc(chosenAlbum.image || '') + '" alt="" style="width:36px;height:36px;object-fit:cover;flex:0 0 36px;background:#222;" onerror="this.style.visibility=\'hidden\'">' +
                '<div style="min-width:0;flex:1;">' +
                    '<div style="font-size:12px;font-weight:bold;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(chosenAlbum.name || '') + '</div>' +
                    '<div style="font-size:10px;opacity:0.7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(chosenAlbum.artist || '') + '</div>' +
                '</div>' +
                '<button class="button" type="button" data-act="rm-album" style="flex:0 0 auto;">Quitar</button>';
            chosenEl.querySelector('[data-act="rm-album"]').addEventListener('click', function(){ chosenAlbum = null; renderChosen(); });
        }

        function submit(){
            var payload = {
                videoId:   tr.videoId,
                title:     (titleIn.value  || '').trim(),
                artist:    (artistIn.value || '').trim(),
                videoLink: (linkIn.value   || '').trim()
            };
            if (chosenAlbum) {
                payload.albumKey    = chosenAlbum.albumKey || '';
                payload.albumName   = chosenAlbum.name   || '';
                payload.albumArtist = chosenAlbum.artist || '';
                payload.albumImage  = chosenAlbum.image  || '';
            }
            fetch('assets/music/api.php?action=report-album', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d || !d.ok) { shellAlert((d && d.error) || 'No se pudo guardar la corrección'); return; }
                /* Refleja título/artista en el track actual y repinta. */
                if (payload.title)  tr.title  = payload.title;
                if (payload.artist) tr.artist = payload.artist;
                m.close();
                if (typeof renderTrack === 'function') renderTrack(getCurrentTrack());
                var alb = d.album;
                shellAlert((alb && alb.albumName) ? ('Canción corregida · álbum: ' + alb.albumName) : 'Canción corregida', 'Hecho');
            })
            .catch(function(){ shellAlert('Error al guardar la corrección.'); });
        }
        m.body.querySelector('[data-act="save"]').addEventListener('click', submit);

        function renderResults(list){
            resultsEl.innerHTML = '';
            (list || []).forEach(function(a){
                var row = document.createElement('div');
                row.className = 'shell-modal-item';
                row.style.cssText = 'display:flex;align-items:center;gap:8px;min-height:48px;padding:4px 6px;cursor:pointer;';
                row.innerHTML =
                    '<img src="' + esc(a.image || '') + '" alt="" style="width:36px;height:36px;object-fit:cover;flex:0 0 36px;background:#222;" onerror="this.style.visibility=\'hidden\'">' +
                    '<div style="min-width:0;flex:1;text-align:left;">' +
                        '<div style="font-size:12px;font-weight:bold;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(a.name || '') + '</div>' +
                        '<div style="font-size:10px;opacity:0.7;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + esc(a.artist || '') + '</div>' +
                    '</div>';
                row.addEventListener('click', function(){
                    chosenAlbum = { albumKey: a.albumKey, name: a.name || '', artist: a.artist || '', image: a.image || '' };
                    renderChosen();
                    input.value = '';
                    resultsEl.innerHTML = '';
                    lastQ = null;
                });
                resultsEl.appendChild(row);
            });
        }

        var searchT = null, lastQ = null;
        function doSearch(){
            var q = (input.value || '').trim();
            if (q === lastQ) return;
            lastQ = q;
            if (q.length < 2) { resultsEl.innerHTML = ''; return; }
            var url = 'assets/music/api.php?action=search-albums&q=' + encodeURIComponent(q) +
                      '&artist=' + encodeURIComponent((artistIn.value || '').trim() || tr.artist || '');
            fetch(url, { credentials: 'same-origin' })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    if ((input.value || '').trim() !== q) return;   /* respuesta obsoleta */
                    renderResults(d && d.results ? d.results : []);
                })
                .catch(function(){ /* silencioso */ });
        }
        input.addEventListener('input', function(){ clearTimeout(searchT); searchT = setTimeout(doSearch, 300); });
    }

    /* Picker: fetch playlists del usuario y permite elegir destino. */
    function openShellPlaylistPicker(tr){
        if (!tr) tr = getCurrentTrack();
        if (!tr) return;
        var m = shellOpenModal({
            title: 'Añadir a playlist',
            body: '<div class="shell-modal-msg" style="text-align:center;color:var(--text-faint,#666);">Cargando playlists…</div>'
        });
        fetch('assets/music/api.php?action=get-playlists', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                var playlists = Array.isArray(d) ? d : [];
                if (!playlists.length) {
                    m.body.innerHTML =
                        '<div class="shell-modal-msg">No tienes playlists todavía.</div>' +
                        '<div class="shell-modal-actions">' +
                            '<button class="button default" data-act="close" type="button">OK</button>' +
                        '</div>';
                    m.body.querySelector('[data-act="close"]').addEventListener('click', m.close);
                    return;
                }
                var html =
                    '<div class="shell-modal-msg">Añadir "' + esc(tr.title || tr.videoId || 'canción') + '" a:</div>' +
                    '<div class="shell-modal-list">';
                playlists.forEach(function(pl, pi){
                    var n = (pl.tracks || []).length;
                    var sharedTag = pl.sharedLabel
                        ? '<span style="font-size:10px;color:var(--text-faint,#666);margin-left:6px;">de ' + esc(pl.sharedLabel) + '</span>'
                        : '';
                    html +=
                        '<button class="button shell-modal-item shell-modal-item-pl" data-pi="' + pi + '" type="button">' +
                            '<div class="shell-modal-item-pl-name">' + esc(pl.name) + sharedTag + '</div>' +
                            '<div class="shell-modal-item-pl-meta">' + n + ' canción' + (n === 1 ? '' : 'es') + '</div>' +
                        '</button>';
                });
                html += '</div>' +
                    '<div class="shell-modal-actions">' +
                        '<button class="button" data-act="cancel" type="button">Cancelar</button>' +
                    '</div>';
                m.body.innerHTML = html;
                m.body.querySelector('[data-act="cancel"]').addEventListener('click', m.close);
                m.body.querySelectorAll('[data-pi]').forEach(function(el){
                    el.addEventListener('click', function(){
                        var pi = parseInt(el.dataset.pi, 10);
                        var pl = playlists[pi]; if (!pl) return;
                        m.close(); addTrackToPlaylistShell(pl, tr);
                    });
                });
            })
            .catch(function(){
                m.body.innerHTML =
                    '<div class="shell-modal-msg" style="color:var(--error-text,#c00);">Error cargando playlists.</div>' +
                    '<div class="shell-modal-actions"><button class="button default" data-act="close" type="button">OK</button></div>';
                m.body.querySelector('[data-act="close"]').addEventListener('click', m.close);
            });
    }

    /* POST save-playlist-item con el track añadido. Si hay duplicado por
       videoId, confirmamos antes. */
    function addTrackToPlaylistShell(pl, tr){
        var dup = tr.videoId && (pl.tracks || []).some(function(t){ return t && t.videoId === tr.videoId; });
        function doSave(){
            var newTracks = (pl.tracks || []).slice();
            var trCopy = {};
            for (var k in tr) if (tr.hasOwnProperty(k)) trCopy[k] = tr[k];
            trCopy.addedBy = ME_LABEL;
            newTracks.push(trCopy);
            var payload = { id: pl.id, name: pl.name, tracks: newTracks };
            if (pl.sharedFrom) payload.sharedFrom = pl.sharedFrom;
            fetch('assets/music/api.php?action=save-playlist-item', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (d && d.error) { shellAlert(d.error); return; }
                shellAlert('"' + (tr.title || 'Canción') + '" añadida a "' + pl.name + '"', 'Añadida');
            })
            .catch(function(){ shellAlert('Error al guardar.'); });
        }
        if (dup) shellConfirm('"' + (tr.title || 'Canción') + '" ya está en "' + pl.name + '". ¿Añadirla otra vez?', doSave);
        else doSave();
    }

    /* Añade el track actual a la lista de música del perfil del usuario.
       Replica el flow de musica-mobile (GET-merge-POST) para no perder
       reseñas/featured de otros items. Tras guardar, ofrece reseñar. */
    function addCurrentToProfile(tr){
        if (!tr) tr = getCurrentTrack();
        if (!tr) return;
        fetch('assets/profile/api.php?action=get-lists', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                var music = (Array.isArray(d.music) ? d.music : [])
                    .filter(function(m){ return m && !m.sharedFrom; });
                if (tr.videoId && music.some(function(m){ return m && m.ytId === tr.videoId; })) {
                    shellAlert('"' + (tr.title || tr.videoId) + '" ya está en tu perfil');
                    return;
                }
                var newItem = {
                    id: 'item_' + Date.now(),
                    type: 'song',
                    title: tr.title || tr.videoId || 'Sin título',
                    artist: tr.artist || '',
                    ytId: tr.videoId || '',
                    image: tr.videoId ? 'https://img.youtube.com/vi/' + tr.videoId + '/mqdefault.jpg' : '',
                    featured: false,
                    addedAt: Math.floor(Date.now() / 1000)
                };
                music.push(newItem);
                fetch('assets/profile/api.php?action=save-lists', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ category: 'music', items: music })
                })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    if (d && d.error) { shellAlert(d.error); return; }
                    /* Localiza el item recién insertado por ytId (único) →
                       el server le asignó un id canónico que necesitamos para
                       guardar la reseña después. */
                    var fresh = (d && Array.isArray(d.items)) ? d.items : music;
                    var saved = tr.videoId
                        ? fresh.find(function(m){ return m && m.ytId === tr.videoId; })
                        : null;
                    if (!saved) {
                        shellAlert('"' + (tr.title || 'Canción') + '" añadida a tu perfil', 'Añadida');
                        return;
                    }
                    /* Prompt: ¿quieres dejar una reseña? */
                    shellReviewPrompt(
                        '"' + (tr.title || 'Canción') + '" añadida. ¿Quieres dejar una reseña?',
                        function(){ shellOpenReviewEditor(saved.id, saved.title || tr.title || ''); }
                    );
                })
                .catch(function(){ shellAlert('Error al guardar.'); });
            })
            .catch(function(){ shellAlert('Error obteniendo el perfil.'); });
    }

    /* Prompt "¿Reseñar?" con dos botones — variante del shellConfirm con
       texto adaptado y botón positivo destacado. */
    function shellReviewPrompt(message, onYes){
        var m = shellOpenModal({
            title: '¿Añadir reseña?',
            body:
                '<div class="shell-modal-msg">' + esc(message) + '</div>' +
                '<div class="shell-modal-actions">' +
                    '<button class="button" data-act="no" type="button">No, gracias</button>' +
                    '<button class="button default" data-act="yes" type="button">★ Sí</button>' +
                '</div>'
        });
        m.body.querySelector('[data-act="no"]').addEventListener('click', m.close);
        m.body.querySelector('[data-act="yes"]').addEventListener('click', function(){
            m.close(); if (typeof onYes === 'function') onYes();
        });
    }

    /* Editor de reseña en el shell. Estrellas con half-star detection
       (tap en mitad izquierda = .5). Save → GET-merge-POST save-lists
       para no pisar otros items del perfil. */
    function shellOpenReviewEditor(musicId, title){
        var sel = 0;
        var bodyHtml =
            '<div class="shell-modal-msg" style="text-align:center;font-weight:bold;">' + esc(title || 'Canción') + '</div>' +
            '<div style="text-align:center;margin:6px 0 12px;">' +
                '<div id="sh-re-stars" style="font-size:32px;line-height:1;color:var(--accent,#000080);user-select:none;"></div>' +
                '<div id="sh-re-num" style="font-size:14px;margin-top:6px;font-weight:bold;min-height:18px;color:var(--accent,#000080);"></div>' +
            '</div>' +
            '<label for="sh-re-comment" style="font-size:11px;display:block;margin-bottom:4px;">Comentario (opcional)</label>' +
            '<textarea id="sh-re-comment" rows="3" maxlength="500" style="width:100%;box-sizing:border-box;resize:vertical;font-family:inherit;font-size:13px;padding:6px 8px;" placeholder="Tu opinión..."></textarea>' +
            '<div class="shell-modal-actions">' +
                '<button class="button" data-act="cancel" type="button">Cancelar</button>' +
                '<button class="button default" data-act="save" type="button">Guardar</button>' +
            '</div>';
        var m = shellOpenModal({ title: '★ Reseña', body: bodyHtml });
        var starsEl   = m.body.querySelector('#sh-re-stars');
        var numEl     = m.body.querySelector('#sh-re-num');
        var commentEl = m.body.querySelector('#sh-re-comment');

        function paintStar(span, val, pos){
            if (val >= pos)            { span.innerHTML = '★'; span.style.clipPath = ''; }
            else if (val >= pos - 0.5) { span.innerHTML = '★'; span.style.clipPath = 'inset(0 50% 0 0)'; }
            else                       { span.innerHTML = '☆'; span.style.clipPath = ''; }
        }
        function drawStars(){
            starsEl.innerHTML = '';
            for (var i = 1; i <= 5; i++) {
                var s = document.createElement('span');
                s.setAttribute('data-star', String(i));
                s.style.cssText = 'display:inline-block;position:relative;width:1.1em;cursor:pointer;';
                paintStar(s, sel, i);
                starsEl.appendChild(s);
            }
            numEl.textContent = sel > 0 ? String(sel) : '';
        }
        drawStars();
        starsEl.addEventListener('click', function(e){
            var target = e.target.closest('[data-star]');
            if (!target) return;
            var rect = target.getBoundingClientRect();
            var pos  = parseInt(target.getAttribute('data-star'), 10);
            var half = (e.clientX - rect.left) < rect.width / 2;
            sel = half ? pos - 0.5 : pos;
            drawStars();
        });

        m.body.querySelector('[data-act="cancel"]').addEventListener('click', m.close);
        m.body.querySelector('[data-act="save"]').addEventListener('click', function(){
            if (!sel) { shellAlert('Selecciona una puntuación'); return; }
            var review = {
                stars:      sel,
                comment:    (commentEl.value || '').trim(),
                reviewedAt: Math.floor(Date.now() / 1000)
            };
            /* GET-merge-POST: traemos la lista fresca para no pisar
               cambios concurrentes en otros items. */
            fetch('assets/profile/api.php?action=get-lists', { credentials: 'same-origin' })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    var music = (Array.isArray(d.music) ? d.music : [])
                        .filter(function(it){ return it && !it.sharedFrom; });
                    var idx = music.findIndex(function(it){ return it && it.id === musicId; });
                    if (idx === -1) { shellAlert('No se encontró la canción en tu perfil'); m.close(); return; }
                    music[idx].review = review;
                    fetch('assets/profile/api.php?action=save-lists', {
                        method: 'POST', credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({ category: 'music', items: music })
                    })
                    .then(function(r){ return r.json(); })
                    .then(function(d){
                        if (d && d.error) { shellAlert(d.error); return; }
                        m.close();
                        /* Notify a followers — mismo flow que el editor del perfil. */
                        fetch('assets/profile/api.php?action=notify-review', {
                            method: 'POST', credentials: 'same-origin',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ category: 'music', title: music[idx].title || '', itemType: music[idx].type || 'song' })
                        }).catch(function(){});
                    })
                    .catch(function(){ shellAlert('Error guardando la reseña.'); });
                })
                .catch(function(){ shellAlert('Error obteniendo el perfil.'); });
        });
    }

    /* Long-press sobre el vinilo del fullscreen → openVinylMenu. */
    (function attachVinylLongPress(){
        var vinyl = document.getElementById('mu-vinyl');
        if (!vinyl) return;
        var sx = 0, sy = 0, lpTimer = null, fired = false;
        var LP_MS_V = 500, LP_MOVE_V = 12;
        function start(e){
            var t = (e.touches && e.touches[0]) || e;
            sx = t.clientX || 0; sy = t.clientY || 0;
            fired = false;
            if (lpTimer) clearTimeout(lpTimer);
            lpTimer = setTimeout(function(){
                lpTimer = null; fired = true;
                try { navigator.vibrate && navigator.vibrate(30); } catch (_) {}
                openVinylMenu();
            }, LP_MS_V);
        }
        function move(e){
            if (!lpTimer) return;
            var t = (e.touches && e.touches[0]) || e;
            if (Math.abs((t.clientX||0) - sx) > LP_MOVE_V || Math.abs((t.clientY||0) - sy) > LP_MOVE_V) {
                clearTimeout(lpTimer); lpTimer = null;
            }
        }
        function end(e){
            if (lpTimer) { clearTimeout(lpTimer); lpTimer = null; }
            if (fired && e && e.cancelable) e.preventDefault();
        }
        vinyl.addEventListener('touchstart', start, { passive: true });
        vinyl.addEventListener('touchmove',  move,  { passive: true });
        vinyl.addEventListener('touchend',   end);
        vinyl.addEventListener('touchcancel', end);
        vinyl.addEventListener('mousedown', start);
        document.addEventListener('mouseup', end);
    })();

    /* ── API pública / postMessage bridge ── */
    /* startAt: segundo por el que empezar (enlace con "Empezar en"). */
    function loadQueue(tracks, startIdx, plName, startAt) {
        if (!tracks || !tracks.length) return;
        QUEUE = tracks.slice();
        CUR_IDX = Math.max(0, Math.min(startIdx|0, QUEUE.length - 1));
        CUR_PL_NAME = plName || '';
        if (TV.on) { tvCargar(true, 0); return; }
        playCurrent(startAt);
    }
    function getState() {
        var tr = (CUR_IDX >= 0 && QUEUE[CUR_IDX]) ? QUEUE[CUR_IDX] : null;
        return {
            queue: QUEUE, idx: CUR_IDX, track: tr, plName: CUR_PL_NAME,
            playing: !!(YT_PLAYER && YT_PLAYER.getPlayerState && YT_PLAYER.getPlayerState() === 1)
        };
    }
    /* Segundo y duración de la que suena ("Empezar en" de Compartir). */
    function getTiempo() {
        try { return { pos: YT_PLAYER.getCurrentTime() || 0, dur: YT_PLAYER.getDuration() || 0 }; }
        catch (_) { return { pos: 0, dur: 0 }; }
    }
    window.addEventListener('message', function(ev){
        var d = ev.data || {};
        if (d.type === 'mushell:load')          { loadQueue(d.queue, d.idx); subscribers.push(ev.source); }
        else if (d.type === 'mushell:subscribe') { subscribers.push(ev.source); }
        else if (d.type === 'mushell:enqueue')  enqueue(d.track);
        else if (d.type === 'mushell:next')     next();
        else if (d.type === 'mushell:prev')     prev();
        else if (d.type === 'mushell:toggle')   togglePlay();
        else if (d.type === 'mushell:open-full') openFullscreen();
        else if (d.type === 'mushell:open-lock') openLock();
        else if (d.type === 'mushell:state-request') {
            try { ev.source.postMessage({ type: 'mushell:state-snapshot', state: getState() }, '*'); } catch (_) {}
        }
    });
    function broadcast(msg) {
        subscribers = subscribers.filter(function(w){ return w && !w.closed; });
        subscribers.forEach(function(w){ try { w.postMessage(msg, '*'); } catch (_) {} });
    }

    /* Acceso a tiempo de reproducción del player — usado por el módulo
       de letras para sincronizar el highlight con el audio. Devuelve 0
       si el player aún no está listo. */
    function getCurrentTime() {
        try { return (YT_PLAYER && YT_PLAYER.getCurrentTime) ? (YT_PLAYER.getCurrentTime() || 0) : 0; }
        catch(_) { return 0; }
    }
    function getDuration() {
        try { return (YT_PLAYER && YT_PLAYER.getDuration) ? (YT_PLAYER.getDuration() || 0) : 0; }
        catch(_) { return 0; }
    }

    /* Al abrir la app: la última canción preparada en pausa donde iba. */
    (function restoreLast(){
        if (!IS_ANDROID_APP) return;
        /* El aleatorio sigue como estaba, también en el widget (si no,
           al reabrir la app salía apagado y se lo contaba así). */
        var shuffleOn = false;
        try { shuffleOn = localStorage.getItem(LAST_SHUFFLE_KEY) === '1'; } catch (_) {}
        if (shuffleOn) setShuffle(true);
        var d = null;
        try { d = JSON.parse(localStorage.getItem(LAST_QUEUE_KEY) || 'null'); } catch (_) {}
        if (!d || !Array.isArray(d.queue) || !d.queue.length) return;
        QUEUE = d.queue;
        CUR_IDX = Math.max(0, Math.min(d.idx | 0, QUEUE.length - 1));
        CUR_PL_NAME = d.plName || '';
        var tr = QUEUE[CUR_IDX];
        if (!tr || !tr.videoId) { QUEUE = []; CUR_IDX = -1; return; }
        try { restorePos = parseFloat(localStorage.getItem(LAST_POS_KEY)) || 0; } catch (_) {}
        /* Punto de partida del historial del aleatorio: ⏮ desde la
           siguiente vuelve a esta. */
        rememberListened();
        renderTrack(tr);
        document.body.classList.add('mu-has-task');
        ['mu-vinyl', 'mu-task', 'mu-lock-vinyl'].forEach(function(id){
            var el = document.getElementById(id);
            if (el) el.classList.add('paused');
        });
        updateMediaSession(tr);
        if (YT_READY && YT_PLAYER) YT_PLAYER.cueVideoById({ videoId: tr.videoId, startSeconds: restorePos });
        else pendingCue = tr.videoId;
        /* Para que al darle a ▶ avance la barra y se vaya guardando. */
        startProgressTimer();
        nativeWidgetState(false);
    })();

    /* La TV seguía sonando con la app cerrada: el móvil vuelve a ser su
       mando (si sigue encendida y sonando). */
    (function tvAlAbrir(){
        var on = false;
        try { on = localStorage.getItem(TV_KEY) === '1'; } catch (_) {}
        if (!on || !TV_RT) return;
        tvLeer(TV_RT.estado).then(function(st){
            if (!tvViva(st) || !st.on) { try { localStorage.removeItem(TV_KEY); } catch (_) {} return; }
            TV.on = true;
            TV.st = st;
            tvBoton(true);
            playWhenReady = false;
            try { if (YT_PLAYER) YT_PLAYER.pauseVideo(); } catch (_) {}
            tvAdoptar(st);
            startProgressTimer();
            tvPoll();
        });
    })();

    /* Colores del widget de la app: los del tema activo (variables CSS). */
    (function sendWidgetTheme(){
        var cap = window.Capacitor;
        if (!IS_ANDROID_APP || !cap || typeof cap.nativePromise !== 'function') return;
        /* En vista previa (tienda) los widgets se quedan con la tuya. */
        <?php if (melonVistaPrevia() && melonVistaPrevia()['tipo'] === 'interfaz'): ?>return;<?php endif; ?>
        var KEYS = ['win-bg', 'win-body-bg', 'titlebar-start', 'titlebar-end', 'titlebar-text', 'text',
                    'text-muted', 'btn-bg', 'btn-text', 'accent', 'accent-text', 'input-bg',
                    'bezel-light-1', 'bezel-light-2', 'bezel-dark-1', 'bezel-dark-2', 'border',
                    'hover-bg', 'active-rose', 'accent-deep'];
        /* El navegador pasa cualquier color CSS (nombres, rgb…) a rgb(). */
        var probe = document.createElement('span');
        probe.style.display = 'none';
        document.body.appendChild(probe);
        var cs = getComputedStyle(document.body);
        var colors = {};
        KEYS.forEach(function(k){
            var v = cs.getPropertyValue('--' + k).trim();
            if (!v) return;
            probe.style.color = '';
            probe.style.color = v;
            var m = getComputedStyle(probe).color.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/);
            if (!m) return;
            colors[k] = '#' + [m[1], m[2], m[3]].map(function(n){ return ('0' + (+n).toString(16)).slice(-2); }).join('');
        });
        probe.remove();
        try {
            cap.nativePromise('MelonMusic', 'setWidgetTheme', {
                interface: <?= json_encode($_activeInterface) ?>,
                colors: colors
            }).catch(function(){});
        } catch (_) {}
    })();

    return {
        loadQueue: loadQueue, enqueue: enqueue, next: next, prev: prev, toggle: togglePlay,
        openFullscreen: openFullscreen, openLock: openLock, getState: getState, getTiempo: getTiempo,
        tvEmparejar: tvEmparejar,
        getCurrentTime: getCurrentTime, getDuration: getDuration,
    };
})();

/* ─── Web Push setup (shell-level) ────────────────────────────────
   Vive aquí, no en perfil-mobile, para que el prompt de permisos
   aparezca al entrar a la PWA, no escondido detrás de un tab.
   - Registra el SW (/service-worker.js, ya servido desde la raíz).
   - Si Notification.permission === 'default' pide permiso una vez.
   - Con permiso concedido, pide la VAPID public, suscribe y POSTea
     la sub al server. Errores silenciosos para no contaminar el shell. */
(function setupPush(){
    if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;

    /* Auto-reload del shell cuando un SW NUEVO sustituye a uno viejo.
       Importante saltarlo en el PRIMER install (de null → SW recién
       creado), porque si no la primera apertura se recarga sola y se
       come el banner de permiso antes de que el usuario lo vea. */
    var reloading = false;
    var hadController = !!navigator.serviceWorker.controller;
    navigator.serviceWorker.addEventListener('controllerchange', function(){
        if (reloading || !hadController) return;
        reloading = true;
        location.reload();
    });

    /* Registro del SW como promise reutilizable. El banner del primer
       install puede mostrarse ANTES de que esto termine; si el usuario
       acepta, el subscribe espera al `then`. */
    var regPromise = navigator.serviceWorker.register('service-worker.js');

    /* Si la pestaña empieza SIN controller (primer install), mostramos el
       banner ya — no esperamos a que SW.register termine para no perder
       la primera oportunidad de pedir permiso. */
    if (!hadController && Notification.permission === 'default') {
        showPushBanner(function(){
            Notification.requestPermission().then(function(perm){
                if (perm !== 'granted') return;
                regPromise.then(subscribeToPush).catch(function(){});
            });
        });
    }

    regPromise.then(function(reg){
        /* Fuerza al browser a comprobar si hay una versión nueva del SW
           en cada carga del shell. Si la hay, se descarga, instala y
           activa inmediatamente (skipWaiting), disparando controllerchange. */
        reg.update().catch(function(){});
        if (Notification.permission === 'denied') return;
        /* Si ya está concedido (la PWA se recarga, o reentras), suscribimos
           de inmediato — no hace falta volver a pedir permiso. */
        if (Notification.permission === 'granted') {
            subscribeToPush(reg);
            return;
        }
        /* Chrome/Safari/Firefox bloquean Notification.requestPermission()
           sin gesto del usuario. Inyectamos un banner en mobile.php que el
           usuario tiene que tocar conscientemente — el tap del botón cuenta
           como gesto y Chrome abre el prompt nativo. */
        showPushBanner(function(){
            Notification.requestPermission().then(function(perm){
                if (perm === 'granted') subscribeToPush(reg);
            });
        });
    }).catch(function(){});

    function showPushBanner(onAccept) {
        if (document.getElementById('push-perm-banner')) return;
        var bd = document.createElement('div');
        bd.id = 'push-perm-banner';
        bd.style.cssText = [
            'position:fixed', 'left:0', 'right:0',
            'top:env(safe-area-inset-top,0)',
            'z-index:9500',
            'padding:10px 12px',
            'background:var(--accent,#000080)',
            'color:var(--accent-text,#fff)',
            'display:flex', 'align-items:center', 'gap:10px',
            'font-size:12px',
            'box-shadow:0 2px 6px rgba(0,0,0,0.4)'
        ].join(';');
        bd.innerHTML =
            '<span style="flex:1;"><img src="assets/img/appIcons/bellIcon.png" alt="" style="width:14px;height:14px;object-fit:contain;image-rendering:pixelated;vertical-align:-2px;margin-right:4px;">Activa las notificaciones para no perderte mensajes.</span>' +
            '<button class="button" id="push-perm-ok"    type="button" style="min-height:26px;font-size:11px;">Activar</button>' +
            '<button class="button" id="push-perm-skip"  type="button" style="min-height:26px;font-size:11px;">Luego</button>';
        document.body.appendChild(bd);
        function close(){ if (bd.parentNode) bd.parentNode.removeChild(bd); }
        document.getElementById('push-perm-ok').addEventListener('click', function(){
            close(); onAccept();
        });
        document.getElementById('push-perm-skip').addEventListener('click', close);
    }

    function subscribeToPush(reg) {
        fetch('assets/profile/api.php?action=get-vapid-public-key', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d || !d.ok || !d.publicKey) return;
                return reg.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(d.publicKey)
                });
            })
            .then(function(sub){
                if (!sub) return;
                var json = sub.toJSON();
                fetch('assets/profile/api.php?action=save-push-subscription', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        endpoint: json.endpoint,
                        p256dh:   json.keys && json.keys.p256dh,
                        auth:     json.keys && json.keys.auth
                    })
                });
            })
            .catch(function(){});
    }

    /* Helper público para que las apps iframe (perfil-mobile,
       calendario-mobile…) limpien notificaciones cuando el usuario
       responde abriendo el chat o aceptando una invitación. Enruta al
       SW por postMessage. Acepta:
         · { tag: 'chat:user1' }       — cierra solo ese tag
         · { tagPrefix: 'chat:' }      — cierra todos los chat:*
         · { urlContains: '/calendario' } — por URL del payload
         · { all: true }               — TODAS */
    window.mhClearNotifications = function(opts) {
        if (!('serviceWorker' in navigator)) return;
        var ctrl = navigator.serviceWorker.controller;
        var msg = Object.assign({ type: 'clear-notifications' }, opts || {});
        if (ctrl) { ctrl.postMessage(msg); return; }
        /* Si el SW aún no controla la página, esperamos al ready. */
        navigator.serviceWorker.ready.then(function(reg){
            if (reg && reg.active) reg.active.postMessage(msg);
        }).catch(function(){});
    };

    /* Expuesto al panel de Ajustes — el botón "Activar notificaciones"
       lo invoca cuando el usuario lo toca. Si el permiso ya está
       concedido se re-suscribe (idempotente vía UPSERT en backend).
       Si está 'default', pide permiso. Si está 'denied', no se puede
       reabrir el prompt del browser → resolve(false) para que el
       caller muestre el aviso correspondiente. */
    window.mhRequestNotifications = function() {
        return new Promise(function(resolve) {
            if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                resolve({ ok: false, reason: 'unsupported' });
                return;
            }
            if (Notification.permission === 'denied') {
                resolve({ ok: false, reason: 'denied' });
                return;
            }
            function done() {
                regPromise.then(function(reg){
                    subscribeToPush(reg);
                    resolve({ ok: true, reason: 'granted' });
                }).catch(function(){ resolve({ ok: false, reason: 'sw-error' }); });
            }
            if (Notification.permission === 'granted') { done(); return; }
            Notification.requestPermission().then(function(perm){
                if (perm === 'granted') done();
                else resolve({ ok: false, reason: perm });
            }).catch(function(){ resolve({ ok: false, reason: 'prompt-error' }); });
        });
    };

    function urlBase64ToUint8Array(b64) {
        var padding = '='.repeat((4 - b64.length % 4) % 4);
        var base64 = (b64 + padding).replace(/-/g, '+').replace(/_/g, '/');
        var raw = atob(base64);
        var out = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
        return out;
    }
})();

/* ─── Avisos push de la app de Android (FCM) ──────────────────────────
   El WebView de la app no tiene PushManager (setupPush de arriba no hace
   nada ahí): la APK lleva @capacitor/push-notifications. Al abrir la app
   se pide el permiso de Android (13+, una vez; si se niega no se insiste)
   y el token de Firebase se guarda en push_subscriptions con tipo 'fcm'
   (assets/profile/api.php, save-fcm-token). El servidor manda a la vez a
   la PWA y a la app (assets/push/send-push.php, melonPushEnviar).
   Con la app en segundo plano o cerrada, Android pinta el aviso solo
   (icono y canal "avisos" del AndroidManifest). Tocarlo abre la app y
   llega aquí con la URL del aviso: se trata igual que el sw:deep-link de
   la PWA (si solo cambia el hash, hashchange; si no, se navega). */
(function setupNativePush(){
    var cap = window.Capacitor;
    if (!/MelonHubApp/.test(navigator.userAgent)) return;
    if (!cap || typeof cap.nativePromise !== 'function' || typeof cap.addListener !== 'function') return;
    var P = 'PushNotifications';

    function abrirUrl(url) {
        try {
            var u = new URL(url, location.href);
            if (u.origin === location.origin && u.pathname === location.pathname && u.hash) {
                if (location.hash !== u.hash) location.hash = u.hash;
                else window.dispatchEvent(new HashChangeEvent('hashchange', {
                    oldURL: location.href, newURL: location.href
                }));
            } else {
                location.href = u.href;
            }
        } catch (_) {}
    }

    /* También lo usa la orden "open-push" (aviso tocado con la app de
       estilo nuevo, MainActivity.openAviso → setupNativeWidget). */
    window.mhAbrirAviso = abrirUrl;
    if (window.mhAvisoPendiente) { abrirUrl(window.mhAvisoPendiente); window.mhAvisoPendiente = null; }

    try {
        cap.addListener(P, 'registration', function(t){
            if (!t || !t.value) return;
            /* v: 2 si la app monta los avisos ella (AvisosService, APK
               1.10+; lo dice MelonMusic.avisosConEstilo): el servidor le
               manda mensajes de datos. Las APK anteriores no tienen ese
               método y reciben el aviso ya hecho. */
            cap.nativePromise('MelonMusic', 'avisosConEstilo', {}).then(function(r){
                return !!(r && r.ok);
            }).catch(function(){ return false; }).then(function(conEstilo){
                return fetch('assets/profile/api.php?action=save-fcm-token', {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ token: t.value, v: conEstilo ? 2 : 1 })
                });
            }).catch(function(){});
        });
        cap.addListener(P, 'pushNotificationActionPerformed', function(a){
            var d = a && a.notification && a.notification.data;
            if (d && d.url) abrirUrl(d.url);
        });
    } catch (_) { return; }

    cap.nativePromise(P, 'createChannel', {
        id: 'avisos', name: 'Avisos', description: 'Mensajes, invitaciones y avisos de Melon Hub',
        importance: 4, visibility: 1
    }).catch(function(){}).then(function(){
        return cap.nativePromise(P, 'checkPermissions', {});
    }).then(function(p){
        if (p && p.receive === 'granted') return p;
        if (p && p.receive === 'denied') return null;
        return cap.nativePromise(P, 'requestPermissions', {});
    }).then(function(p){
        if (p && p.receive === 'granted') return cap.nativePromise(P, 'register', {});
    }).catch(function(){});
})();
</script>

<script>
/* ════════════════════════════════════════
   PANEL DE AJUSTES + CAMBIAR CONTRASEÑA
   ────────────────────────────────────────
   - Panel: tap en "⚙ Ajustes" del statusbar → muestra backdrop con el
     panel Win98 centrado. Cierra con X, tap fuera, o Esc.
   - Cambiar contraseña: dentro del panel → abre modal con 3 inputs.
     Validación cliente + POST a assets/auth/change-password.php (el
     mismo endpoint que usa el escritorio). Status en línea con
     resultado del backend.
════════════════════════════════════════ */
(function(){
    /* ── panel ajustes ── */
    var settingsLink = document.getElementById('mh-settings-link');
    var settingsBp   = document.getElementById('mh-settings-backdrop');
    var settingsClose = document.getElementById('mh-settings-close');

    function openSettings(e){
        if (e) e.preventDefault();
        settingsBp.classList.add('is-open');
        /* Refresca el texto del botón de notificaciones cada vez que se
           abre el panel — el permiso pudo cambiar fuera de la PWA
           (revocado por el usuario en Ajustes del SO, etc.). */
        refreshNotifLabel();
    }
    function closeSettings(){ settingsBp.classList.remove('is-open'); }

    if (settingsLink)  settingsLink.addEventListener('click', openSettings);
    if (settingsClose) settingsClose.addEventListener('click', closeSettings);
    /* Tap en el backdrop (no en la ventana) cierra. */
    if (settingsBp) settingsBp.addEventListener('click', function(e){
        if (e.target === settingsBp) closeSettings();
    });

    /* ── botón Activar notificaciones ──
       Estado del label según Notification.permission:
         · default → "Activar notificaciones"
         · granted → "✓ Notificaciones activas"
         · denied  → "Notificaciones bloqueadas — habilítalas en Ajustes del SO"
       Tap dispara mhRequestNotifications() expuesto por el setupPush IIFE. */
    var notifBtn  = document.getElementById('mh-set-notifications');
    var notifText = document.getElementById('mh-set-notif-text');
    var notifSub  = document.getElementById('mh-set-notif-sub');
    function refreshNotifLabel() {
        if (!notifBtn || !('Notification' in window)) {
            if (notifBtn) notifBtn.style.display = 'none';
            return;
        }
        var p = Notification.permission;
        var hint;
        if (p === 'granted')      hint = 'Sistema: activas — configura categorías';
        else if (p === 'denied')  hint = 'Sistema: bloqueadas — configura sonido en la app';
        else                       hint = 'Configura categorías y activación';
        notifSub.textContent = hint;
        notifBtn.classList.toggle('danger', p === 'denied');
    }

    /* Modal de notificaciones: 3 categorías + toggle del permiso de
       sistema. Mismo storage que el desktop (BD vía notif-settings +
       localStorage para que los pollings del móvil lo lean). */
    var notifBd     = document.getElementById('mh-notif-backdrop');
    var notifWin    = document.getElementById('mh-notif-window');
    var notifClose  = document.getElementById('mh-notif-close');
    var notifCancel = document.getElementById('mh-notif-cancel');
    var notifSave   = document.getElementById('mh-notif-save');
    var cbProfile   = document.getElementById('mh-notif-mute-profile');
    var cbSocial    = document.getElementById('mh-notif-mute-social');
    var cbMessages  = document.getElementById('mh-notif-mute-messages');
    var cbPush      = document.getElementById('mh-notif-push');
    var notifStatus = document.getElementById('mh-notif-status');

    function syncPushToggleFromState() {
        if (!cbPush) return;
        if (!('Notification' in window)) {
            cbPush.checked = false; cbPush.disabled = true;
            return;
        }
        var p = Notification.permission;
        cbPush.checked  = (p === 'granted');
        cbPush.disabled = (p === 'denied'); /* el SO lo bloqueó; el usuario debe ir a ajustes */
    }
    function openNotifDialog() {
        /* Carga prefs desde localStorage (lo refrescamos contra BD al
           abrir, igual que el desktop). UI: checked = SUENA. */
        try {
            var cached = JSON.parse(localStorage.getItem('melonNotifPrefs') || 'null') || {};
            cbProfile.checked  = !cached.mute_profile;
            cbSocial.checked   = !cached.mute_social;
            cbMessages.checked = !cached.mute_messages;
        } catch (_) {
            cbProfile.checked = cbSocial.checked = cbMessages.checked = true;
        }
        syncPushToggleFromState();
        notifStatus.textContent = '';
        notifBd.classList.add('is-open');
        /* Refresh desde BD para alinear con el desktop. */
        fetch('assets/profile/api.php?action=notif-settings')
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (d && d.ok) {
                    cbProfile.checked  = !d.mute_profile;
                    cbSocial.checked   = !d.mute_social;
                    cbMessages.checked = !d.mute_messages;
                }
            })
            .catch(function(){});
    }
    function closeNotifDialog() { notifBd.classList.remove('is-open'); }

    if (notifBtn) {
        notifBtn.addEventListener('click', openNotifDialog);
        refreshNotifLabel();
    }
    if (notifClose)  notifClose.addEventListener('click', closeNotifDialog);
    if (notifCancel) notifCancel.addEventListener('click', closeNotifDialog);
    /* Tap en backdrop (fuera del window) también cierra. */
    if (notifBd) notifBd.addEventListener('click', function(e){
        if (e.target === notifBd) closeNotifDialog();
    });
    /* Toggle de push: si el user lo marca y aún no hay permiso, lo
       pedimos. Si ya está granted, no hay nada que pedir — el OS lo
       gestiona. denied no se puede revertir desde la app. */
    if (cbPush) cbPush.addEventListener('change', function(){
        if (!('Notification' in window)) return;
        if (cbPush.checked && Notification.permission !== 'granted') {
            if (typeof window.mhRequestNotifications === 'function') {
                notifStatus.textContent = 'Solicitando permiso…';
                window.mhRequestNotifications().then(function(res){
                    syncPushToggleFromState();
                    refreshNotifLabel();
                    if (res && res.ok)              notifStatus.textContent = '✓ Activadas en el sistema';
                    else if (res && res.reason === 'denied')      notifStatus.textContent = 'Bloqueadas por el sistema';
                    else if (res && res.reason === 'unsupported') notifStatus.textContent = 'No soportado';
                    else notifStatus.textContent = '';
                });
            }
        }
        /* Si el user lo desmarca y ya estaba granted, no podemos
           "revocar" el permiso desde JS — pero al desactivar las 3
           categorías, no sonará nada en práctica. Mostramos hint. */
        else if (!cbPush.checked && Notification.permission === 'granted') {
            notifStatus.textContent = 'Para revocar el permiso del SO, hazlo desde sus ajustes.';
        }
    });
    if (notifSave) notifSave.addEventListener('click', function(){
        var payload = {
            mute_profile:  !cbProfile.checked,
            mute_social:   !cbSocial.checked,
            mute_messages: !cbMessages.checked
        };
        notifStatus.textContent = 'Guardando…';
        fetch('assets/profile/api.php?action=notif-settings', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
        .then(function(r){ return r.json(); })
        .then(function(d){
            if (d && d.ok) {
                /* Refleja en localStorage para que los pollings del chat
                   y de notifs del móvil lo apliquen inmediatamente. */
                try { localStorage.setItem('melonNotifPrefs', JSON.stringify(payload)); } catch (_) {}
                notifStatus.textContent = 'Guardado.';
                setTimeout(closeNotifDialog, 600);
            } else {
                notifStatus.textContent = 'Error al guardar.';
            }
        })
        .catch(function(){ notifStatus.textContent = 'Error de red.'; });
    });

    /* ── cambiar foto de perfil ──
       El input file está oculto en el panel. El botón solo dispara su
       click → el OS abre su propio selector. Al cambiar la selección,
       validamos, subimos al endpoint existente del desktop (reutiliza
       sesión + valida ext/tamaño server-side) y refrescamos el avatar
       de la cabecera para feedback inmediato. */
    var photoBtn   = document.getElementById('mh-set-change-photo');
    var photoInput = document.getElementById('mh-set-photo-input');
    var photoSub   = document.getElementById('mh-set-photo-sub');
    var photoSubDefault = photoSub ? photoSub.textContent : '';

    function setPhotoStatus(msg, color) {
        if (!photoSub) return;
        photoSub.textContent = msg;
        photoSub.style.color = color || '';
    }
    function resetPhotoStatus() {
        setPhotoStatus(photoSubDefault, '');
    }

    if (photoBtn && photoInput) {
        photoBtn.addEventListener('click', function() {
            resetPhotoStatus();
            photoInput.value = ''; // permite re-elegir el mismo archivo
            photoInput.click();
        });
        photoInput.addEventListener('change', function() {
            var file = photoInput.files && photoInput.files[0];
            if (!file) return;
            /* Pre-validación cliente para mensajes inmediatos antes de
               subir 5 MB en balde — el server vuelve a validar igualmente. */
            var ok = ['image/jpeg','image/png','image/gif','image/webp'].indexOf(file.type) !== -1;
            if (!ok) {
                setPhotoStatus('✗ Formato no permitido (jpg/png/gif/webp)', 'var(--error-text,#c00)');
                return;
            }
            if (file.size > 5 * 1024 * 1024) {
                setPhotoStatus('✗ La imagen supera los 5MB', 'var(--error-text,#c00)');
                return;
            }
            setPhotoStatus('Subiendo…', 'var(--text-muted,#666)');
            photoBtn.disabled = true;
            var fd = new FormData();
            fd.append('photo', file);
            fetch('assets/img/save-profile-photo.php', { method: 'POST', body: fd })
                .then(function(r){ return r.json(); })
                .then(function(data){
                    photoBtn.disabled = false;
                    if (!data || data.error) {
                        setPhotoStatus('✗ ' + (data && data.error || 'Error al subir'), 'var(--error-text,#c00)');
                        return;
                    }
                    setPhotoStatus('✔ Foto actualizada', 'var(--accent-deep,#080)');
                    /* Refresca el avatar de la cabecera con cache-bust. Si
                       la cabecera no tenía img (usuario sin foto previa),
                       reemplazamos el placeholder por una img nueva. */
                    var avatarBox = document.querySelector('.mh-userbar-avatar');
                    if (avatarBox) {
                        var existing = avatarBox.querySelector('img');
                        var src = data.photo + '?t=' + Date.now();
                        if (existing) {
                            existing.src = src;
                        } else {
                            avatarBox.innerHTML = '<img src="' + src + '" alt="">';
                        }
                    }
                    /* Vuelve al texto original a los 2.5s. */
                    setTimeout(resetPhotoStatus, 2500);
                })
                .catch(function(e){
                    photoBtn.disabled = false;
                    setPhotoStatus('✗ Error de red: ' + e.message, 'var(--error-text,#c00)');
                });
        });
    }

    /* ── modal cambiar contraseña ── */
    var cpOpen   = document.getElementById('mh-set-change-password');
    var cpBp     = document.getElementById('mh-cp-backdrop');
    var cpClose  = document.getElementById('mh-cp-close');
    var cpCancel = document.getElementById('mh-cp-cancel');
    var cpOk     = document.getElementById('mh-cp-ok');
    var cpCurrent = document.getElementById('mh-cp-current');
    var cpNew     = document.getElementById('mh-cp-new');
    var cpConfirm = document.getElementById('mh-cp-confirm');
    var cpStatus  = document.getElementById('mh-cp-status');

    function cpReset(){
        cpCurrent.value = ''; cpNew.value = ''; cpConfirm.value = '';
        cpStatus.textContent = ''; cpStatus.style.color = '';
        cpOk.disabled = false;
    }
    function cpOpenModal(){
        cpReset();
        closeSettings();
        cpBp.classList.add('is-open');
        setTimeout(function(){ cpCurrent.focus(); }, 30);
    }
    function cpCloseModal(){ cpBp.classList.remove('is-open'); cpReset(); }

    if (cpOpen)   cpOpen.addEventListener('click', cpOpenModal);
    if (cpClose)  cpClose.addEventListener('click', cpCloseModal);
    if (cpCancel) cpCancel.addEventListener('click', cpCloseModal);
    if (cpBp) cpBp.addEventListener('click', function(e){
        if (e.target === cpBp) cpCloseModal();
    });

    async function cpSubmit(){
        var c = cpCurrent.value, n = cpNew.value, r = cpConfirm.value;
        function err(msg){ cpStatus.style.color = 'var(--error-text,#c00)'; cpStatus.textContent = msg; }
        if (!c || !n || !r)        return err('Rellena todos los campos.');
        if (n.length < 6)          return err('La nueva debe tener al menos 6 caracteres.');
        if (n !== r)               return err('La nueva contraseña y la repetición no coinciden.');
        if (c === n)               return err('La nueva tiene que ser distinta de la actual.');

        cpOk.disabled = true;
        cpStatus.style.color = 'var(--text-muted,#666)';
        cpStatus.textContent = 'Guardando…';
        try {
            var resp = await fetch('assets/auth/change-password.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ current: c, new: n })
            });
            var data = await resp.json().catch(function(){ return { error: 'Respuesta inválida' }; });
            if (!resp.ok || data.error){
                err('✗ ' + (data.error || ('HTTP ' + resp.status)));
                cpOk.disabled = false;
                return;
            }
            cpStatus.style.color = 'var(--accent-deep,#080)';
            cpStatus.textContent = '✔ Contraseña actualizada.';
            setTimeout(cpCloseModal, 900);
        } catch (e) {
            err('✗ Error de red: ' + e.message);
            cpOk.disabled = false;
        }
    }
    if (cpOk) cpOk.addEventListener('click', cpSubmit);
    [cpCurrent, cpNew, cpConfirm].forEach(function(el){
        if (!el) return;
        el.addEventListener('keydown', function(ev){
            if (ev.key === 'Enter'){ ev.preventDefault(); cpSubmit(); }
            else if (ev.key === 'Escape'){ ev.preventDefault(); cpCloseModal(); }
        });
    });

    /* ── modal Programa beta ── (assets/beta/api.php; como el escritorio).
       Al cambiar se pone o quita la clase mh-beta del <html>; las apps
       (iframes) y lo que decide el servidor lo cogen al volver a abrirlas. */
    window.MELON_BETA = <?= $esBeta ? 'true' : 'false' ?>;
    /* Build de dev: lo beta se ve siempre; Ajustes sigue siendo la suscripción. */
    window.MELON_BETA_FORZADA = <?= melon_betaForzada() ? 'true' : 'false' ?>;
    var _betaSuscrito = <?= $betaSuscrito ? 'true' : 'false' ?>;
    (function(){
        var abrir = document.getElementById('mh-set-beta');
        var bp    = document.getElementById('mh-beta-backdrop');
        var est   = document.getElementById('mh-beta-estado');
        var ok    = document.getElementById('mh-beta-ok');
        var sub   = document.getElementById('mh-set-beta-sub');
        if (!abrir || !bp) return;
        function pintar(beta, msg){   /* beta = suscrito */
            _betaSuscrito = !!beta;
            window.MELON_BETA = !!beta || window.MELON_BETA_FORZADA;
            document.documentElement.classList.toggle('mh-beta', window.MELON_BETA);
            est.innerHTML = msg || ('Estado: <b>' + (beta ? 'suscrito' : 'no suscrito') + '</b>');
            ok.textContent = beta ? 'Darme de baja' : 'Suscribirme';
            ok.disabled = false;
            sub.textContent = beta ? 'Suscrito: pruebas las novedades antes que nadie' : 'Prueba las novedades antes que nadie';
        }
        function cerrar(){ bp.classList.remove('is-open'); }
        abrir.addEventListener('click', function(){
            closeSettings();
            pintar(_betaSuscrito);
            bp.classList.add('is-open');
            fetch('assets/beta/api.php', { credentials: 'same-origin' })
                .then(function(r){ return r.json(); })
                .then(function(d){ if (d && d.ok) pintar(d.beta); })
                .catch(function(){});
        });
        document.getElementById('mh-beta-close').addEventListener('click', cerrar);
        document.getElementById('mh-beta-cerrar').addEventListener('click', cerrar);
        bp.addEventListener('click', function(e){ if (e.target === bp) cerrar(); });
        ok.addEventListener('click', function(){
            var quiere = !_betaSuscrito;
            ok.disabled = true;
            fetch('assets/beta/api.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ beta: quiere })
            }).then(function(r){ return r.json(); }).then(function(d){
                if (!d || !d.ok) throw new Error(d && d.error || 'error');
                pintar(d.beta, d.beta
                    ? '¡Ya eres beta tester! Tienes la medalla <b>Tester</b> en tu perfil.'
                    : 'Te has dado de baja. La medalla <b>Tester</b> se queda en tu perfil.');
            }).catch(function(){
                ok.disabled = false;
                est.textContent = 'No se ha podido guardar. Inténtalo otra vez.';
            });
        });
    })();

    /* Modo dev (assets/php/modo-dev.php): el botón de Ajustes lo cambia y
       recarga, porque lo solo-dev lo pinta el servidor (igual que la
       casilla del menú Inicio del escritorio). */
    (function(){
        var btn = document.getElementById('mh-set-modo-dev');
        if (!btn) return;
        var ocupado = false;
        btn.addEventListener('click', function(){
            if (ocupado) return;
            ocupado = true;
            var quiere = !btn.querySelector('.menu-casilla').classList.contains('on');
            fetch('assets/dev/modo-api.php', {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ modo: quiere })
            }).then(function(r){ return r.json(); }).then(function(d){
                if (!d || !d.ok) throw new Error(d && d.error || 'error');
                location.reload();
            }).catch(function(){
                ocupado = false;
                document.getElementById('mh-set-modo-dev-sub').textContent = 'No se ha podido guardar. Inténtalo otra vez.';
            });
        });
    })();

    /* Melon Wrapped en Ajustes: cierra el panel y lo abre. Y, solo dev,
       "Reenviar aviso del Wrapped" (wrapped-api.php?action=dev-push). */
    (function(){
        var abrir = document.getElementById('mh-set-wrapped');
        if (abrir) abrir.addEventListener('click', function(){
            closeSettings();
            if (window.mOpenWrapped) window.mOpenWrapped();
        });
        var aviso = document.getElementById('mh-set-wrapped-aviso');
        if (!aviso) return;
        var sub = document.getElementById('mh-set-wrapped-aviso-sub');
        aviso.addEventListener('click', function(){
            sub.textContent = 'Enviando…';
            fetch('assets/music/wrapped-api.php?action=dev-push', { method: 'POST', credentials: 'same-origin' })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    if (!d || !d.ok) throw new Error(d && d.error || 'error');
                    sub.textContent = d.dispositivos > 0
                        ? 'Enviado a ' + d.dispositivos + (d.dispositivos === 1 ? ' dispositivo' : ' dispositivos')
                        : 'No tienes avisos activados en ningún dispositivo';
                })
                .catch(function(){ sub.textContent = 'No se ha podido enviar. Inténtalo otra vez.'; });
        });
    })();

    /* ── modal Changelog ──
       Renderiza changelog.md con un mini parser Markdown inline. */
    (function(){
        var clOpen  = document.getElementById('mh-set-changelog');
        var clBp    = document.getElementById('mh-cl-backdrop');
        var clClose = document.getElementById('mh-cl-close');
        var clBody  = document.getElementById('mh-cl-body');
        if (!clOpen || !clBp) return;
        var loaded = false;

        function escHtml(s){
            return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
        }
        /* La última versión arriba (pedido así): changelog.md se sigue
           escribiendo con lo nuevo al FINAL (así lo lee también el bot de
           Discord, assets/php/changelog-discord.php); aquí se parte por los
           "# Versión" y se da la vuelta. Los "---" se vuelven a poner entre
           versiones. */
        function ultimaPrimero(md){
            var bloques = [], actual = null;
            String(md).replace(/\r/g, '').split('\n').forEach(function(l){
                if (/^#\s/.test(l)) { actual = [l]; bloques.push(actual); return; }
                if (/^-{3,}\s*$/.test(l)) return;
                if (actual) actual.push(l); else { actual = [l]; bloques.push(actual); }
            });
            return bloques.reverse().map(function(b){ return b.join('\n').trim(); })
                .filter(Boolean).join('\n\n---\n\n');
        }
        function mdToHtml(md){
            var lines = String(md).split(/\r?\n/);
            var out = [], i = 0, inUl = false, inOl = false, inCode = false;
            function flushList(){
                if (inUl) { out.push('</ul>'); inUl = false; }
                if (inOl) { out.push('</ol>'); inOl = false; }
            }
            function inline(s){
                s = s.replace(/`([^`]+)`/g, function(_, c){ return '<code>' + escHtml(c) + '</code>'; });
                s = escHtml(s);
                s = s.replace(/&lt;code&gt;([\s\S]*?)&lt;\/code&gt;/g, '<code>$1</code>');
                s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
                s = s.replace(/(^|[^*])\*([^*\s][^*]*?)\*/g, '$1<em>$2</em>');
                s = s.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function(_, t, u){
                    return '<a href="' + u + '" target="_blank" rel="noopener noreferrer">' + t + '</a>';
                });
                return s;
            }
            while (i < lines.length) {
                var line = lines[i];
                if (/^```/.test(line)) {
                    flushList();
                    if (!inCode) { inCode = true; out.push('<pre><code>'); }
                    else { inCode = false; out.push('</code></pre>'); }
                    i++; continue;
                }
                if (inCode) { out.push(escHtml(line)); i++; continue; }
                /* Horizontal rule (--- o *** o ___) — divisor entre versiones. */
                if (/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
                    flushList();
                    out.push('<hr>');
                    i++; continue;
                }
                var h = line.match(/^(#{1,3})\s+(.*)$/);
                if (h) {
                    flushList();
                    var lvl = h[1].length;
                    out.push('<h' + lvl + '>' + inline(h[2]) + '</h' + lvl + '>');
                    i++; continue;
                }
                var ul = line.match(/^\s*[-*]\s+(.*)$/);
                if (ul) {
                    if (inOl) { out.push('</ol>'); inOl = false; }
                    if (!inUl) { out.push('<ul>'); inUl = true; }
                    out.push('<li>' + inline(ul[1]) + '</li>');
                    i++; continue;
                }
                var ol = line.match(/^\s*\d+\.\s+(.*)$/);
                if (ol) {
                    if (inUl) { out.push('</ul>'); inUl = false; }
                    if (!inOl) { out.push('<ol>'); inOl = true; }
                    out.push('<li>' + inline(ol[1]) + '</li>');
                    i++; continue;
                }
                if (!line.trim()) { flushList(); i++; continue; }
                flushList();
                out.push('<p>' + inline(line) + '</p>');
                i++;
            }
            flushList();
            if (inCode) out.push('</code></pre>');
            return out.join('\n');
        }

        function openModal(){
            closeSettings();
            clBp.classList.add('is-open');
            if (loaded) return;
            loaded = true;
            clBody.textContent = 'Cargando…';
            fetch('changelog.md?ts=' + Date.now())
                .then(function(r){ if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
                .then(function(md){ clBody.innerHTML = mdToHtml(ultimaPrimero(md)); })
                .catch(function(err){
                    clBody.innerHTML = '<p style="color:var(--error-text,#c00);">Error al cargar el changelog: ' + escHtml(err.message) + '</p>';
                });
        }
        function closeModal(){ clBp.classList.remove('is-open'); }
        /* Para el aviso de versión nueva: abierto por arriba, que es donde
           está la última versión. */
        window.mhAbrirChangelog = function(){ openModal(); clBody.scrollTop = 0; };
        clOpen.addEventListener('click', openModal);
        clClose.addEventListener('click', closeModal);
        clBp.addEventListener('click', function(e){ if (e.target === clBp) closeModal(); });
    })();

    /* ── modal Reportes (bug / sugerencia → Discord) ── */
    (function(){
        var repOpen  = document.getElementById('mh-set-report');
        var repBp    = document.getElementById('mh-rep-backdrop');
        var repClose = document.getElementById('mh-rep-close');
        var repCancel= document.getElementById('mh-rep-cancel');
        var repOk    = document.getElementById('mh-rep-ok');
        var repTitle = document.getElementById('mh-rep-title');
        var repBody  = document.getElementById('mh-rep-body');
        var repFiles = document.getElementById('mh-rep-files');
        var repList  = document.getElementById('mh-rep-files-list');
        var repStat  = document.getElementById('mh-rep-status');
        var repWin   = document.getElementById('mh-rep-window');
        var repBody2 = repWin ? repWin.querySelector('[data-report-type]') : null;
        var typeBtns = repWin ? repWin.querySelectorAll('.mh-rep-type-btn') : [];
        var browseBtn = document.getElementById('mh-rep-files-browse');
        var fileName  = document.getElementById('mh-rep-files-name');
        if (!repOpen || !repBp) return;
        function setStat(msg, color){ repStat.style.color = color || ''; repStat.textContent = msg || ''; }
        function setType(t){
            if (repBody2) repBody2.dataset.reportType = t;
            typeBtns.forEach(function(b){ b.classList.toggle('is-active', b.dataset.type === t); });
        }
        /* Resumen del listado de archivos junto al botón Examinar... */
        function updateFileNameSummary(n){
            if (!fileName) return;
            if (!n) { fileName.textContent = 'Sin archivos'; return; }
            if (n === 1) { fileName.textContent = repFiles.files[0].name; return; }
            fileName.textContent = n + ' archivos seleccionados';
        }
        function reset(){
            repTitle.value = ''; repBody.value = '';
            repFiles.value = ''; repList.textContent = '';
            updateFileNameSummary(0);
            setType('bug');
            setStat('');
            repOk.disabled = false;
        }
        /* Botón Win98 dispara el input file oculto. */
        if (browseBtn) browseBtn.addEventListener('click', function(){ repFiles.click(); });
        function openModal(){
            reset();
            closeSettings();
            repBp.classList.add('is-open');
            setTimeout(function(){ repTitle.focus(); }, 30);
        }
        function closeModal(){ repBp.classList.remove('is-open'); reset(); }
        repOpen.addEventListener('click', openModal);
        repClose.addEventListener('click', closeModal);
        repCancel.addEventListener('click', closeModal);
        repBp.addEventListener('click', function(e){ if (e.target === repBp) closeModal(); });
        typeBtns.forEach(function(b){
            b.addEventListener('click', function(){ setType(b.dataset.type); });
        });
        repFiles.addEventListener('change', function(){
            var n = repFiles.files ? repFiles.files.length : 0;
            if (!n) { repList.textContent = ''; updateFileNameSummary(0); return; }
            /* Tope cliente-side: 4 archivos máx. El backend también
               valida tamaño individual (8MB) y formato. */
            if (n > 4) {
                setStat('Máximo 4 imágenes.', 'var(--error-text, #c00)');
                repFiles.value = ''; repList.textContent = ''; updateFileNameSummary(0); return;
            }
            var names = [];
            for (var i = 0; i < n; i++) names.push(repFiles.files[i].name);
            repList.textContent = names.join(', ');
            updateFileNameSummary(n);
        });
        repOk.addEventListener('click', function(){
            var type = (repBody2 && repBody2.dataset.reportType) || 'bug';
            var t = (repTitle.value || '').trim();
            var b = (repBody.value  || '').trim();
            if (!t) { setStat('Pon un título.', 'var(--error-text, #c00)'); return; }
            if (!b) { setStat('Escribe la descripción.', 'var(--error-text, #c00)'); return; }
            repOk.disabled = true;
            setStat('Enviando…', 'var(--text-muted, #666)');
            var fd = new FormData();
            fd.append('type',  type);
            fd.append('title', t);
            fd.append('body',  b);
            if (repFiles.files) {
                for (var i = 0; i < repFiles.files.length && i < 4; i++) {
                    fd.append('files[]', repFiles.files[i]);
                }
            }
            fetch('assets/profile/api.php?action=submit-report', {
                method: 'POST',
                credentials: 'same-origin',
                body: fd
            })
            .then(function(r){ return r.json().catch(function(){ return {}; }); })
            .then(function(d){
                if (d && d.ok) {
                    setStat('✔ Enviado.', '');
                    setTimeout(closeModal, 900);
                } else {
                    setStat((d && d.error) || 'Error al enviar.', 'var(--error-text, #c00)');
                    repOk.disabled = false;
                }
            })
            .catch(function(){
                setStat('Error de red.', 'var(--error-text, #c00)');
                repOk.disabled = false;
            });
        });
    })();

    /* ── modal eliminar cuenta ── */
    var delOpen   = document.getElementById('mh-set-delete-account');
    var delBp     = document.getElementById('mh-del-backdrop');
    var delClose  = document.getElementById('mh-del-close');
    var delCancel = document.getElementById('mh-del-cancel');
    var delOk     = document.getElementById('mh-del-ok');
    var delPwd    = document.getElementById('mh-del-password');
    var delStatus = document.getElementById('mh-del-status');
    var MY_USER_KEY = <?= json_encode($userKey) ?>;

    function delReset(){
        if (delPwd) delPwd.value = '';
        if (delStatus) { delStatus.textContent = ''; delStatus.style.color = ''; }
        if (delOk) delOk.disabled = false;
    }
    function delOpenModal(){
        delReset();
        closeSettings();
        delBp.classList.add('is-open');
        setTimeout(function(){ delPwd && delPwd.focus(); }, 30);
    }
    function delCloseModal(){ delBp.classList.remove('is-open'); delReset(); }

    if (delOpen)   delOpen.addEventListener('click', delOpenModal);
    if (delClose)  delClose.addEventListener('click', delCloseModal);
    if (delCancel) delCancel.addEventListener('click', delCloseModal);
    if (delBp) delBp.addEventListener('click', function(e){
        if (e.target === delBp) delCloseModal();
    });

    async function delSubmit(){
        function err(msg){ delStatus.style.color = 'var(--error-text,#c00)'; delStatus.textContent = msg; }
        var p = delPwd.value;
        if (!p) return err('Introduce tu contraseña para confirmar.');
        delOk.disabled = true;
        delStatus.style.color = 'var(--text-muted,#666)';
        delStatus.textContent = 'Eliminando…';
        try {
            /* delete-user.php espera form-urlencoded: user + password. */
            var body = new URLSearchParams();
            body.set('user', MY_USER_KEY);
            body.set('password', p);
            var resp = await fetch('delete-user.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: body.toString()
            });
            var data = await resp.json().catch(function(){ return { error: 'Respuesta inválida' }; });
            if (!resp.ok || data.error){
                err('✗ ' + (data.error || ('HTTP ' + resp.status)));
                delOk.disabled = false;
                return;
            }
            delStatus.style.color = 'var(--accent-deep,#080)';
            delStatus.textContent = '✔ Cuenta eliminada. Cerrando sesión…';
            /* logout para limpiar la sesión y volver a la landing. */
            setTimeout(function(){ window.location.href = 'logout.php?to=manual'; }, 700);
        } catch (e) {
            err('✗ Error de red: ' + e.message);
            delOk.disabled = false;
        }
    }
    if (delOk) delOk.addEventListener('click', delSubmit);
    if (delPwd) delPwd.addEventListener('keydown', function(ev){
        if (ev.key === 'Enter')       { ev.preventDefault(); delSubmit(); }
        else if (ev.key === 'Escape') { ev.preventDefault(); delCloseModal(); }
    });

    /* Esc global cierra cualquier panel abierto. */
    document.addEventListener('keydown', function(ev){
        if (ev.key !== 'Escape') return;
        if (delBp && delBp.classList.contains('is-open')) delCloseModal();
        else if (cpBp && cpBp.classList.contains('is-open')) cpCloseModal();
        else if (settingsBp && settingsBp.classList.contains('is-open')) closeSettings();
    });
})();

/* ════════════════════════════════════════════════════════════════
   NOTIFICACIONES UNIFICADAS — sondea cada 15s assets/notifications/
   pending.php y muestra como toast los invites pendientes de las 4
   fuentes (listen, partner, playlist, item).
   - Al cargar la app: fetch inmediato → si hay pending, los muestra.
   - Deep-link #notif=<source> (viene de tap en push): el primer invite
     de esa fuente se abre como SHEET full-overlay (más visible) en vez
     de toast pequeño.
   ════════════════════════════════════════════════════════════════ */
(function mNotifSystem(){
    var SHOWN = {};   /* {source: {id: true}} → evita spam */
    var POLL_T = null;
    var POLL_URL = 'assets/notifications/pending.php';
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }

    /* Toast reusable (idéntico estilo a ltToast). */
    /* También para las apps de dentro (perfil: la racha encendida). */
    window.mToast = function(opts){ mToast(opts); };
    /* Los avisos con botones (aniversario, versión nueva, encuesta) salen
       en el mismo sitio: uno detrás de otro. Si ya hay uno a la espera de
       que lo pulsen, este espera a que se cierre. */
    window.mToastTurno = function(opts){
        if (document.querySelector('.mu-lt-toast .toast-actions')) { setTimeout(function(){ window.mToastTurno(opts); }, 1000); return; }
        mToast(opts);
    };
    function mToast(opts) {
        var existing = document.getElementById('m-toast-' + (opts.id || ''));
        if (existing) existing.remove();
        var t = document.createElement('div');
        t.id = 'm-toast-' + (opts.id || Date.now());
        t.className = 'mu-lt-toast';
        if (opts.sheet) t.classList.add('mu-lt-toast-sheet');
        var html = '';
        if (opts.title)   html += '<div class="toast-title">'   + opts.title   + '</div>';
        if (opts.message) html += '<div class="toast-msg">'     + opts.message + '</div>';
        if (opts.actions && opts.actions.length) {
            html += '<div class="toast-actions">';
            opts.actions.forEach(function(a, i){
                html += '<button data-act-i="' + i + '">' + a.label + '</button>';
            });
            html += '</div>';
        }
        t.innerHTML = html;
        document.body.appendChild(t);
        if (opts.actions && opts.actions.length) {
            t.querySelectorAll('button[data-act-i]').forEach(function(b){
                b.addEventListener('click', function(){
                    var i = +b.getAttribute('data-act-i');
                    if (opts.actions[i] && opts.actions[i].fn) opts.actions[i].fn();
                    t.remove();
                });
            });
        }
        if (!opts.actions || !opts.actions.length) {
            setTimeout(function(){ if (t.parentNode) t.remove(); }, opts.duration || 4500);
        }
    }

    /* AbortController para fetches en vuelo. Cuando la app va a hidden,
       cancelamos lo que esté en marcha para liberar la radio del móvil
       (lo más caro energéticamente — antenas en TX consumen mucho). El
       siguiente poll arrancará fresco al volver visible. */
    var POLL_CTRL = null;
    function fetchJSON(url, opts) {
        opts = opts || {};
        if (POLL_CTRL) { try { POLL_CTRL.abort(); } catch (_) {} }
        POLL_CTRL = new AbortController();
        var init = {
            credentials: 'same-origin',
            method: opts.method || 'GET',
            signal: POLL_CTRL.signal,
        };
        if (opts.body) {
            init.headers = { 'Content-Type': 'application/json' };
            init.body    = JSON.stringify(opts.body);
        }
        return fetch(url, init).then(function(r){ return r.json(); })
                               .catch(function(){ return { ok: false }; });
    }
    /* Al ocultarse, aborta fetch en vuelo si lo hay. */
    document.addEventListener('visibilitychange', function(){
        if (document.visibilityState === 'hidden' && POLL_CTRL) {
            try { POLL_CTRL.abort(); } catch (_) {}
            POLL_CTRL = null;
        }
    });

    /* Handlers por fuente. Cada uno define icono, mensaje y acciones. */
    var HANDLERS = {
        listen: function(inv, asSheet){
            mToast({
                id:    'listen-' + inv.id,
                sheet: asSheet,
                title: '🎧 ' + (inv.fromLabel || '?') + ' te invita',
                message: inv.trackTitle
                    ? 'Escuchar juntos: ' + inv.trackTitle
                    : 'Escuchar juntos en directo',
                actions: [
                    { label: 'Rechazar', fn: function(){
                        if (window.ltFetchFromNotif) {
                            window.ltFetchFromNotif('decline', { body: { inviteId: inv.id } });
                        }
                    }},
                    { label: 'Aceptar', fn: function(){
                        if (window.ltJoinAsGuestFromNotif) {
                            window.ltJoinAsGuestFromNotif(inv.id);
                        }
                    }},
                ],
            });
        },
        partner: function(inv, asSheet){
            mToast({
                id:    'partner-' + inv.id,
                sheet: asSheet,
                title: (inv.fromLabel || '?') + ' te ha invitado a compartir calendario',
                message: 'Acepta para vincular vuestros calendarios.',
                actions: [
                    { label: 'Rechazar', fn: function(){
                        fetchJSON('assets/couple/api.php?action=respond-partner-invite',
                            { method: 'POST', body: { inviteId: inv.id, response: 'reject' } });
                    }},
                    { label: 'Aceptar', fn: function(){
                        fetchJSON('assets/couple/api.php?action=respond-partner-invite',
                            { method: 'POST', body: { inviteId: inv.id, response: 'accept' } });
                    }},
                ],
            });
        },
        playlist: function(inv, asSheet){
            mToast({
                id:    'playlist-' + inv.id,
                sheet: asSheet,
                title: '📋 ' + (inv.fromLabel || '?') + ' te invita',
                message: 'Colaborar en "' + (inv.playlistName || 'playlist') + '"',
                actions: [
                    { label: 'Rechazar', fn: function(){
                        fetchJSON('assets/music/api.php?action=respond-invite',
                            { method: 'POST', body: { inviteId: inv.id, action: 'reject' } });
                    }},
                    { label: 'Aceptar', fn: function(){
                        fetchJSON('assets/music/api.php?action=respond-invite',
                            { method: 'POST', body: { inviteId: inv.id, action: 'accept' } });
                    }},
                ],
            });
        },
        item: function(inv, asSheet){
            mToast({
                id:    'item-' + inv.id,
                sheet: asSheet,
                title: '➕ ' + (inv.fromLabel || '?') + ' te invita',
                message: 'Colaborar en "' + (inv.itemTitle || 'item') + '"',
                actions: [
                    { label: 'Rechazar', fn: function(){
                        fetchJSON('assets/profile/api.php?action=respond-item-invite',
                            { method: 'POST', body: { inviteId: inv.id, action: 'reject' } });
                    }},
                    { label: 'Aceptar', fn: function(){
                        fetchJSON('assets/profile/api.php?action=respond-item-invite',
                            { method: 'POST', body: { inviteId: inv.id, action: 'accept' } });
                    }},
                ],
            });
        },
        /* Amigos (assets/profile/amigos.php, decidido así): solicitud
           pendiente con Rechazar / Aceptar, y "te ha aceptado" (una vez,
           se cierra sola). Si el Perfil está abierto, su página de
           Amigos se pone al día (timbre 'amigos'). */
        amigo: function(inv, asSheet){
            mToast({
                id:    'amigo-' + inv.id,
                sheet: asSheet,
                title: esc(inv.fromLabel || '?') + ' quiere ser tu amigo',
                message: 'Solicitud de amistad',
                actions: [
                    { label: 'Rechazar', fn: function(){
                        fetchJSON('assets/profile/api.php?action=friend-reject',
                            { method: 'POST', body: { user: inv.fromKey } });
                    }},
                    { label: 'Aceptar', fn: function(){
                        fetchJSON('assets/profile/api.php?action=friend-accept',
                            { method: 'POST', body: { user: inv.fromKey } });
                    }},
                ],
            });
        },
        'amigo-ok': function(inv, asSheet){
            mToast({
                id:    'amigo-ok-' + inv.id,
                sheet: asSheet,
                title: esc(inv.fromLabel || '?') + ' ha aceptado tu solicitud',
                message: 'Ahora sois amigos',
            });
        },
        /* Regalo de la tienda sin abrir: "Abrir" → la tienda con ese regalo
           (?regalo=ID, tienda-mobile.php). Sale hasta que se abre. */
        'regalo': function(inv, asSheet){
            mToast({
                id:    'regalo-' + inv.id,
                sheet: asSheet,
                title: 'Regalo',
                message: esc(inv.fromLabel || '?') + ' te ha enviado un regalo',
                actions: [
                    { label: 'Cerrar', fn: function(){} },
                    { label: 'Abrir',  fn: function(){
                        if (window.mOpenApp) window.mOpenApp('apps/mobile/tienda-mobile.php?regalo=' + encodeURIComponent(inv.id), 'Tienda');
                    } },
                ],
            });
        },
        /* Racha encendida sola (racha.php, racha_auto). */
        'racha': function(inv, asSheet){
            mToast({
                id:    'racha-' + inv.id,
                sheet: asSheet,
                title: '🔥 ' + esc(inv.titulo || 'Racha'),
                message: esc(inv.mensaje || ''),
                duration: 6000,
            });
        },
        /* Invitación cumplida (racha.php): en el PC sale en la campana. */
        'invita': function(inv, asSheet){
            mToast({
                id:    'invita-' + inv.id,
                sheet: asSheet,
                title: esc(inv.fromLabel || '?') + ' ha llegado a 7 días de racha',
                message: '+' + (parseInt(inv.puntos, 10) || 500) + ' puntos de autismo por invitarle',
                duration: 8000,
            });
        },
    };

    /* Sondeo: descarga pending → muestra los nuevos. Si la URL tiene un
       deep-link de push (#notif=<source>), el primer invite de esa
       fuente sale como SHEET y bypasea el SHOWN-tracking para que
       siempre vuelva a aparecer al tap (incluso si el toast se
       descartó antes). */
    function poll(checkDeepLink) {
        return fetchJSON(POLL_URL).then(function(d){
            if (!d || !d.ok || !Array.isArray(d.invites)) return;
            var deepSource = null;
            if (checkDeepLink) {
                var m = /#notif=([a-z]+)/i.exec(location.hash);
                if (m) {
                    deepSource = m[1].toLowerCase();
                    try { history.replaceState(null, '', location.pathname); } catch (_) {}
                }
            }
            var deepShown = false;
            d.invites.forEach(function(inv){
                var src = inv.source;
                if (!HANDLERS[src]) return;
                SHOWN[src] = SHOWN[src] || {};
                var isDeep = (deepSource === src) && !deepShown;
                if (SHOWN[src][inv.id] && !isDeep) return;
                SHOWN[src][inv.id] = true;
                if (isDeep) deepShown = true;
                HANDLERS[src](inv, isDeep);
            });
            /* Solicitud de amistad o regalo que ya no está (aceptada o
               rechazada desde el PC o la tienda, cancelada): fuera su aviso. */
            ['amigo', 'regalo'].forEach(function(src){
                var siguen = {};
                d.invites.forEach(function(inv){ if (inv.source === src) siguen[inv.id] = true; });
                Object.keys(SHOWN[src] || {}).forEach(function(id){
                    if (siguen[id]) return;
                    var t = document.getElementById('m-toast-' + src + '-' + id);
                    if (t) t.remove();
                    delete SHOWN[src][id];
                });
            });
        });
    }

    /* Estilo extra para "sheet" — toast ampliado al centro de la pantalla
       cuando viene de un deep-link de push. */
    var st = document.createElement('style');
    st.textContent = '.mu-lt-toast-sheet { bottom: auto !important; top: 50% !important; '
        + 'transform: translate(-50%, -50%) !important; min-width: 280px; max-width: 92vw; '
        + 'padding: 14px 18px !important; }';
    document.head.appendChild(st);

    /* Arranque: poll inmediato + cada 15s visible / 60s hidden.
       hashchange: si llega un #notif=<source> mientras la app está
       abierta (lo dispara el SW al navegar tras tap en push), re-poll
       con detección de deep-link para sacar la sheet. */
    poll(true);
    function startNotifPoll(){
        if (POLL_T) clearInterval(POLL_T);
        var iv = (document.visibilityState === 'hidden') ? 60000 : 15000;
        POLL_T = setInterval(function(){ poll(false); }, iv);
    }
    if (window.melonTimbre) {
        /* Con timbre (assets/js/timbre.js): cuando cambia alguno de los
           temas de estos avisos (Escuchar juntos, playlists, listas,
           pareja); si llegan varios a la vez, una sola petición. Si el
           timbre no responde, cada 15 s como antes. Al volver a primer
           plano, una vez (el sistema pudo dormir la página). */
        var pendiente = null;
        var pedir = function(){
            if (pendiente) return;
            pendiente = setTimeout(function(){ pendiente = null; poll(false); }, 50);
        };
        window.melonTimbre.on('lt', pedir, 15000);
        ['musica', 'items', 'pareja', 'amigos', 'invita', 'regalo', 'racha'].forEach(function(t){ window.melonTimbre.on(t, pedir); });
        document.addEventListener('visibilitychange', function(){
            if (document.visibilityState === 'visible') pedir();
        });
    } else {
        startNotifPoll();
        document.addEventListener('visibilitychange', startNotifPoll);
    }
    window.addEventListener('hashchange', function(){
        if (/#notif=/i.test(location.hash)) poll(true);
    });
})();

/* ── Premios recibidos (como pollPremios de desktop-base.php, donde
   avisa el haro): aviso de la carcasa con quién te lo ha dado y los
   puntos; si es de una obra, "Abrir" la enseña en la Galería. Se pide
   premio-avisos al abrir y cuando suena el timbre 'premio'. ── */
(function mPremios(){
    if (!window.mToast) return;
    function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function pedir(){
        fetch('assets/galeria/api.php?action=premio-avisos', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                ((d && d.avisos) || []).forEach(function(a){
                    var o = {
                        id:      'premio-' + a.id,
                        title:   '🏆 Premio',
                        message: '¡' + esc(a.de.label) + ' te ha dado «' + esc(a.nombre) + '» en tu ' + (a.objetivo === 'obra' ? 'obra' : 'reseña de') + ' «' + esc(a.titulo) + '»! +' + (a.puntos | 0) + ' puntos',
                        duration: 8000
                    };
                    if (a.obraId) o.actions = [
                        { label: 'Cerrar', fn: function(){} },
                        { label: 'Abrir',  fn: function(){ if (window.mOpenApp) window.mOpenApp('apps/mobile/galeria-mobile.php?obra=' + encodeURIComponent(a.obraId), 'Galería'); } }
                    ];
                    window.mToast(o);
                });
            })
            .catch(function(){});
    }
    setTimeout(pedir, 6500);
    if (window.melonTimbre) window.melonTimbre.on('premio', pedir, 120000);
})();

<?php if ($anivEspera !== null): ?>
/* ── Aniversario de Melon (assets/php/aniversario.php; en el escritorio
   avisa el haro): hoy, al abrir; la víspera, pasada la medianoche si la
   app sigue abierta. Un solo botón, "Recibir", que da los puntos; sin
   pulsarlo, vuelve a salir la próxima vez. ── */
(function mAniversario(){
    if (!window.mToast) return;
    setTimeout(function(){
        fetch('assets/profile/api.php?action=aniversario', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                var a = d && d.aviso;
                if (!a) return;
                window.mToastTurno({ id: a.id, title: '🎂 ' + a.titulo, message: a.mensaje, actions: [
                    { label: 'Recibir', fn: function(){
                        fetch('assets/profile/api.php?action=aniversario-recibir', { method: 'POST', credentials: 'same-origin' })
                            .then(function(r){ return r.json(); })
                            .then(function(x){
                                if (x && x.ok) return;
                                window.mToast({ id: a.id + '-error', title: '🎂 ' + a.titulo, message: (x && x.error) || 'No se han podido dar los puntos' });
                            })
                            .catch(function(){});
                    } }
                ] });
            })
            .catch(function(){});
    }, <?= $anivEspera ? ($anivEspera + random_int(2, 60)) * 1000 : 4000 ?>);
})();
<?php endif; ?>

/* ── Versión nueva (assets/php/novedades.php), como el haro del
   escritorio: "Ver changelog" (lo abre por la última versión) y
   "Cerrar"; los dos la dan por vista. Sin pulsar ninguno, vuelve a salir
   la próxima vez. ── */
(function mNovedad(){
    var version = <?= json_encode($novedad) ?>;
    if (!version || !window.mToast) return;
    function vista(){
        fetch('assets/profile/api.php?action=novedad-vista', { method: 'POST', credentials: 'same-origin' }).catch(function(){});
    }
    setTimeout(function(){
        window.mToastTurno({
            id: 'novedad',
            title: 'Nueva actualización',
            message: 'Melon Hub se ha actualizado a la ' + version.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '. ¿Quieres ver qué hay de nuevo?',
            actions: [
                { label: 'Cerrar',        fn: vista },
                { label: 'Ver changelog', fn: function(){ vista(); if (window.mhAbrirChangelog) window.mhAbrirChangelog(); } }
            ]
        });
    }, 4000);
})();

/* ── Objetos de evento en la tienda (assets/php/evento-tienda.php), como
   el haro del escritorio: "Ir a la tienda" y "Cerrar"; los dos lo dan por
   visto. Sin pulsar ninguno, vuelve a salir la próxima vez. ── */
(function mEventoTienda(){
    var aviso = <?= json_encode($eventoTienda) ?>;
    var espera = <?= json_encode($eventoEspera === null ? null : ($eventoEspera + random_int(2, 60)) * 1000) ?>;
    function mostrar(a){
        if (!window.mToast) return;
        function esc(s){ return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;'); }
        function visto(){
            fetch('assets/profile/api.php?action=evento-visto&edicion=' + encodeURIComponent(a.edicion), { method: 'POST', credentials: 'same-origin' }).catch(function(){});
        }
        if (window.mEventoDesdePush) { visto(); return; }
        window.mToastTurno({
            id: 'evento-tienda',
            title: esc(a.titulo),
            message: esc(a.mensaje),
            actions: [
                { label: 'Cerrar',         fn: visto },
                { label: 'Ir a la tienda', fn: function(){ visto(); if (window.mOpenApp) window.mOpenApp('apps/mobile/tienda-mobile.php?cat=' + encodeURIComponent(a.cat), 'Tienda'); } }
            ]
        });
    }
    if (aviso) setTimeout(function(){ mostrar(aviso); }, 4500);
    if (espera !== null) setTimeout(function(){
        fetch('assets/profile/api.php?action=evento-tienda', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){ if (d && d.aviso) mostrar(d.aviso); })
            .catch(function(){});
    }, espera);
})();

/* ── Encuesta de satisfacción (como en el escritorio, donde avisa el
   haro): se pregunta una vez al abrir si toca; si sí, sale un aviso.
   Rechazar = no la quiere; Responder abre la ventana. Cerrarla sin
   enviar la deja pendiente: vuelve a salir la próxima vez. */
(function mEncuesta(){
    if (!window.MelonEncuesta || !window.mToast) return;
    var plat = /MelonHubApp/.test(navigator.userAgent) ? 'app-movil' : 'movil';
    var bp = document.getElementById('mh-enc-backdrop');
    function cerrar(){ bp.classList.remove('is-open'); }
    document.getElementById('mh-enc-close').addEventListener('click', cerrar);
    function abrir(enc){
        MelonEncuesta.pintar(document.getElementById('mh-enc-cuerpo'), enc, {
            plataforma: plat, titulo: document.getElementById('mh-enc-titulo'), cerrar: cerrar
        });
        bp.classList.add('is-open');
    }
    setTimeout(function(){
        MelonEncuesta.pedir().then(function(enc){
            if (!enc) return;
            window.mToastTurno({
                id: 'encuesta-' + enc.id,
                title: '<img src="' + enc.icono + '" alt="" class="enc-tit-ic">Encuesta',
                message: '¿Nos ayudas a mejorar ' + enc.nombre.replace(/&/g, '&amp;').replace(/</g, '&lt;') + '? Gana hasta ' + (enc.puntos + enc.extra) + ' puntos.',
                actions: [
                    { label: 'Rechazar',  fn: function(){ MelonEncuesta.rechazar(enc, plat); } },
                    { label: 'Responder', fn: function(){ abrir(enc); } }
                ]
            });
        });
    }, 15000);
})();

/* ── Ajedrez (como pollAjedrez de desktop-base.php; decidido así, 7/11):
   avisos de la carcasa con los retos que te llegan (Rechazar / Aceptar),
   las partidas que te esperan (reto aceptado, ronda de torneo: "Jugar")
   y los torneos cancelados en los que estabas. Si Juegos ya enseña el
   ajedrez (ajzViendo de ajedrez.js), la partida entra sola. Se pide
   ajz-avisos cuando el timbre dice que ha cambiado su "aviso" (o cada
   10 s si no responde) y a la hora de su próximo torneo (esa llamada lo
   arranca: ajz_tick). ── */
(function mAjedrez(){
    var API = 'assets/juegos/api.php';
    var VISTOS = {};          /* id del aviso → ya enseñado (una vez por sesión) */
    var pidiendo = false, otra = false, plazo = null;
    function esc(s){ return String(s == null ? '' : s).replace(/[&<>"]/g, function(c){ return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function post(action, body){
        return fetch(API + '?action=' + action, {
            method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
        }).then(function(r){ return r.json(); });
    }
    function abrir(que){
        if (window.mOpenApp) window.mOpenApp('apps/mobile/juegos-mobile.php?abrir=' + encodeURIComponent(que), 'Juegos');
    }
    window.mOpenJuegos = abrir;
    function toast(o){ if (window.mToast) window.mToast(o); }
    function error(msg){ toast({ id: 'ajz-err', title: 'Ajedrez', message: esc(msg) }); }
    /* Aceptar un reto: el aviso de aquí y el botón Aceptar del aviso push
       de la app (#abrir=reto-aceptar:N). */
    function aceptarReto(id){
        post('ajz-reto-responder', { id: id, aceptar: true }).then(function(r){
            var t = document.getElementById('m-toast-ajz-reto-' + id);
            if (t) t.remove();
            if (r && r.ok && r.partida) abrir('partida:' + r.partida);
            else error((r && r.error) || 'No se ha podido aceptar el reto');
        }).catch(function(){ error('Sin conexión'); });
    }
    window.mAjzAceptarReto = aceptarReto;
    /* ¿Juegos (abierto y a la vista) está en el ajedrez? */
    function viendo(){
        var shell = document.getElementById('shell-app'), f = document.getElementById('app-frame');
        if (!shell || shell.hidden || !f) return null;
        try { return f.contentWindow.ajzViendo ? f.contentWindow.ajzViendo() : null; } catch (e) { return null; }
    }
    function programar(d){
        if (plazo) { clearTimeout(plazo); plazo = null; }
        var falta = d.prox && d.ahora ? d.prox - d.ahora : -1;
        if (falta > 0 && falta < 6 * 3600000) plazo = setTimeout(pedir, falta + 300 + Math.random() * 1500);
    }
    function una(id, o){
        if (VISTOS[id]) return;
        VISTOS[id] = true;
        o.id = id;
        toast(o);
    }
    function pedir(){
        if (pidiendo) { otra = true; return; }
        pidiendo = true;
        fetch(API + '?action=ajz-avisos', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d || !d.ok) return;
                programar(d);
                var siguen = {};
                (d.retos || []).forEach(function(x){
                    var u = x.de || {};
                    siguen['ajz-reto-' + x.id] = true;
                    una('ajz-reto-' + x.id, {
                        title: 'Ajedrez',
                        message: esc(u.nombre || 'Alguien') + ' te reta a una partida (' + esc(x.ritmo) + (x.apuesta > 0 ? ', apuesta ' + (x.apuesta | 0) + ' puntos' : '') + ')',
                        actions: [
                            { label: 'Rechazar', fn: function(){ post('ajz-reto-responder', { id: x.id, aceptar: false }).catch(function(){}); } },
                            { label: 'Aceptar', fn: function(){ aceptarReto(x.id); } },
                        ],
                    });
                });
                (d.cancelados || []).forEach(function(c){
                    una('ajz-cancelado-' + c.id, {
                        title: 'Ajedrez',
                        message: 'Se ha cancelado el torneo «' + esc(c.torneo) + '» ' +
                                 (c.motivo === 'vacio' ? 'porque no se llenó a tiempo.' : 'porque lo ha cancelado quien lo organizaba.') +
                                 (c.devuelto > 0 ? ' Se te han devuelto los ' + (c.devuelto | 0) + ' puntos de la entrada.' : ''),
                        duration: 9000,
                    });
                });
                var v = viendo();
                (d.partidas || []).forEach(function(p){
                    if (v && (v.vista === 'menu' || v.partida === p.id || (v.vista === 'torneo' && p.torneoId && v.torneo === p.torneoId))) return;
                    var u = p.rival || {};
                    siguen['ajz-partida-' + p.id] = true;
                    una('ajz-partida-' + p.id, {
                        title: 'Ajedrez',
                        message: p.torneo ? 'Empieza tu partida del torneo ' + esc(p.torneo) + ' contra ' + esc(u.nombre || '?')
                                          : esc(u.nombre || 'Tu rival') + ' ha aceptado tu reto: ¡a jugar!',
                        actions: [
                            { label: 'Cerrar', fn: function(){} },
                            { label: 'Jugar', fn: function(){ abrir('partida:' + p.id); } },
                        ],
                    });
                });
                /* Reto o partida que ya no está (aceptado en el PC, caducado…): fuera su aviso. */
                Object.keys(VISTOS).forEach(function(id){
                    if (!/^ajz-(reto|partida)-/.test(id) || siguen[id]) return;
                    var t = document.getElementById('m-toast-' + id);
                    if (t) t.remove();
                    delete VISTOS[id];
                });
            })
            .catch(function(){})
            .then(function(){
                pidiendo = false;
                if (otra) { otra = false; pedir(); }
            });
    }
    setTimeout(pedir, 4000);
    if (window.melonTimbre) window.melonTimbre.on('aviso', pedir, 10000);
    else setInterval(pedir, 10000);
    document.addEventListener('visibilitychange', function(){ if (document.visibilityState === 'visible') pedir(); });
})();

/* Tier 2 #5 — Idle broadcast desde los iframes de apps.
   El reproductor móvil emite postMessage `{type:'melon:idle', on:true/false}`
   cuando se entra/sale del lock screen. Lo traducimos a un evento DOM
   local `melon:idle:on` / `melon:idle:off` para que cada poller del
   shell pueda pausarse y reanudar sin depender de globals. */
(function mIdleBridge(){
    window.addEventListener('message', function(ev){
        var d = ev && ev.data;
        if (!d || d.type !== 'melon:idle') return;
        try {
            window.dispatchEvent(new Event(d.on ? 'melon:idle:on' : 'melon:idle:off'));
        } catch (_) {}
    });
    /* También respondemos a visibilitychange del propio shell por
       redundancia: si el SO pone el documento en background, también
       paramos los polls (el iframe del reproductor también lo hace en
       su lado). */
    document.addEventListener('visibilitychange', function(){
        try {
            window.dispatchEvent(new Event(document.hidden ? 'melon:idle:on' : 'melon:idle:off'));
        } catch (_) {}
    });
})();

/* Heartbeat de presencia — móvil, mismo endpoint que desktop.
   30s visible / 90s hidden. La presencia no es time-sensitive en
   background; basta con avisar cada minuto y medio. */
(function mPresenceHeartbeat(){
    var AWAY_AFTER_MS = 5 * 60 * 1000;   /* 5 min de inactividad → away */
    var PING_T = null;
    var idleOff = false;
    /* Estado actual enviado al backend. Cuando se entra en lock /
       pantalla bloqueada / pestaña hidden, mandamos 'away'. */
    var currentState = 'online';
    var lastActivity = Date.now();
    var awayTimer    = null;

    function ping(){
        /* Seguimos latiendo SIEMPRE — escuchar música o tener la
           pantalla bloqueada no debe hacernos desaparecer. Lo que
           cambia es `currentState`: 'online' o 'away'. */
        fetch('assets/profile/api.php?action=heartbeat&state=' + encodeURIComponent(currentState), {
            method: 'POST', credentials: 'same-origin'
        }).catch(function(){});
    }
    function setState(next){
        if (next === currentState) return;
        currentState = next;
        /* Heartbeat inmediato para que el cambio se vea sin esperar al
           próximo intervalo. */
        ping();
    }
    function scheduleAwayCheck(){
        if (awayTimer) clearTimeout(awayTimer);
        awayTimer = setTimeout(function(){
            if (Date.now() - lastActivity >= AWAY_AFTER_MS) setState('away');
        }, AWAY_AFTER_MS);
    }
    function onActivity(){
        lastActivity = Date.now();
        /* En lock screen del reproductor o con la pestaña oculta NO
           contamos eventos de touch/scroll/etc como actividad —
           escuchar música no es estar disponible. El state seguirá
           siendo 'away' hasta que el lock screen se cierre y la
           pestaña vuelva a primer plano. */
        if (idleOff || document.hidden) return;
        if (currentState !== 'online') setState('online');
        scheduleAwayCheck();
    }
    ['mousemove','mousedown','keydown','touchstart','scroll','wheel','pointerdown'].forEach(function(ev){
        window.addEventListener(ev, onActivity, { passive: true, capture: true });
    });
    function startPing(){
        if (PING_T) clearInterval(PING_T);
        /* En lock screen o pestaña oculta latimos más espaciado (90s),
           pero NUNCA paramos — si paramos, otros usuarios nos verían
           caer offline después de 60s en vez de seguir viéndonos como
           ausentes. */
        var iv = (idleOff || document.visibilityState === 'hidden') ? 90000 : 30000;
        PING_T = setInterval(ping, iv);
    }
    function stopPing(){
        if (PING_T) { clearInterval(PING_T); PING_T = null; }
    }
    /* Pestaña oculta = pantalla apagada / app en background / otra
       pestaña activa → away. Al volver visible se considera actividad. */
    document.addEventListener('visibilitychange', function(){
        if (document.hidden) setState('away');
        else                 onActivity();
        startPing();
    });
    /* Reproductor avisa con `melon:idle` cuando la pantalla de bloqueo
       de música se activa. Marcamos away aunque sigamos en pantalla y
       espaciamos el ping a 90s, pero NO lo paramos: queremos que otros
       sigan viéndonos en Social como ausentes (amarillo), no offline. */
    window.addEventListener('melon:idle:on',  function(){
        idleOff = true; setState('away'); startPing();
    });
    window.addEventListener('melon:idle:off', function(){
        idleOff = false; onActivity(); startPing(); ping();
    });
    ping();
    startPing();
    scheduleAwayCheck();
})();

/* ════════════════════════════════════════════════════════════════
   LETRAS (LRCLIB) — overlay full-screen sobre el reproductor móvil.
   ════════════════════════════════════════════════════════════════ */
(function mLyricsModule() {
    /* Panel de letras montado DENTRO del fullscreen player (#mu-full).
       No es overlay full-screen — solo aparece sobre el contenido del
       player y oscurece ligeramente lo que hay detrás. */
    var muFull = document.getElementById('mu-full');
    var muFullWin = muFull ? muFull.querySelector('.mu-full-window') : null;
    var overlay = document.createElement('div');
    overlay.id = 'm-lyrics-overlay';
    overlay.innerHTML =
        '<div id="m-lyr-scroll">' +
            '<div id="m-lyr-empty">Cargando…</div>' +
            '<div id="m-lyr-lines"></div>' +
        '</div>';
    /* Lo inyectamos dentro del .mu-full-window para que respete sus
       bordes y bezels Win98. Posicionamiento absoluto via CSS. */
    if (muFullWin) muFullWin.appendChild(overlay);
    else document.body.appendChild(overlay);

    /* CSS del overlay + dim del player subyacente. */
    var st = document.createElement('style');
    st.textContent =
        /* Overlay extra transparente — apenas un tinte oscuro para que
           el contenido del reproductor siga siendo claramente visible
           detrás, con un blur suave que da el efecto vidrio.
           USAMOS visibility + opacity en lugar de display:none para
           que las transiciones de los HIJOS (letra) funcionen — con
           display:none los hijos no están en el render tree y CSS no
           dispara su transición al cambiar el display. */
        '#m-lyrics-overlay { position: absolute; inset: 0; ' +
            'background: rgba(0,0,0,0.12); ' +
            'backdrop-filter: blur(4px) saturate(1.05); ' +
            '-webkit-backdrop-filter: blur(4px) saturate(1.05); ' +
            'color: #fff; display: flex; flex-direction: column; z-index: 20; ' +
            'opacity: 0; visibility: hidden; pointer-events: none; ' +
            'transition: opacity 2.4s ease, backdrop-filter 2.4s ease, visibility 0s linear 2.4s; }' +
        '.mu-full.lyrics-active #m-lyrics-overlay { opacity: 1; visibility: visible; pointer-events: auto; ' +
            'transition: opacity 2.4s ease, backdrop-filter 2.4s ease, visibility 0s linear 0s; }' +
        /* Dim suave del contenido subyacente — sigue siendo claramente
           visible (45% opacidad, blur mínimo) para que se vea el
           reproductor original a través de las letras. */
        '.mu-full .title-bar, .mu-full-display, .mu-full-info, .mu-full-progress-row, .mu-full-controls, .mu-full-extras { ' +
            'transition: opacity 2.4s ease, filter 2.4s ease; }' +
        '.mu-full.lyrics-active .title-bar, ' +
        '.mu-full.lyrics-active .mu-full-display, ' +
        '.mu-full.lyrics-active .mu-full-info, ' +
        '.mu-full.lyrics-active .mu-full-progress-row, ' +
        '.mu-full.lyrics-active .mu-full-controls, ' +
        '.mu-full.lyrics-active .mu-full-extras { opacity: 0.45; filter: blur(1px); }' +
        '#m-lyr-scroll { flex: 1; overflow-y: auto; padding: 26px 22px; font-size: 17px; line-height: 1.8; text-align: center; -webkit-overflow-scrolling: touch; ' +
            /* Scrollbar invisible (Firefox + Chrome/Safari/Edge) — scroll
               sigue funcionando con touch/wheel pero no se ve la barra. */
            'scrollbar-width: none; -ms-overflow-style: none; ' +
            /* Entrada: empieza translucida y desplazada un poco abajo;
               cierra → vuelve a ese estado. Transición 2s. */
            'opacity: 0; transform: translateY(24px); ' +
            'transition: opacity 2s ease, transform 2s ease; }' +
        '#m-lyr-scroll::-webkit-scrollbar { display: none; width: 0; height: 0; }' +
        /* Cuando el overlay está activo, la letra entra con un pequeño
           DELAY (0.5s) para que el efecto se sienta "después" del fondo. */
        '.mu-full.lyrics-active #m-lyr-scroll { opacity: 1; transform: translateY(0); ' +
            'transition: opacity 2s ease 0.5s, transform 2s ease 0.5s; }' +
        '#m-lyr-empty { opacity: 0.65; padding-top: 35%; font-size: 15px; }' +
        '.m-lyr-line { padding: 8px 0; color: rgba(255,255,255,0.5); transition: color 0.25s, transform 0.25s, opacity 0.25s, font-weight 0.25s; opacity: 0.7; }' +
        '.m-lyr-line.active { color: var(--accent, #1db954); font-weight: bold; opacity: 1; transform: scale(1.1); text-shadow: 0 0 10px color-mix(in srgb, var(--accent) 50%, transparent); }' +
        '.m-lyr-line.past { opacity: 0.3; }';
    document.head.appendChild(st);

    /* Double-tap detection: cuando el overlay está activo, dos taps en
       <400ms en cualquier parte → cierra. El scroll de las letras no
       dispara click (touchmove cancela el click), así que esto NO
       interfiere con el scrolling. */
    var __overlayLastTap = 0;
    overlay.addEventListener('click', function() {
        if (!LYR_OPEN) return;
        var now = Date.now();
        if (now - __overlayLastTap < 400) {
            closeLyr();
            __overlayLastTap = 0;
        } else {
            __overlayLastTap = now;
        }
    });

    var LYR_VID = null, LYR_LINES = null, LYR_PLAIN = null;
    var LYR_LAST = -1, LYR_OPEN = false, LYR_TIMER = null;

    var linesEl  = overlay.querySelector('#m-lyr-lines');
    var emptyEl  = overlay.querySelector('#m-lyr-empty');
    var scrollEl = overlay.querySelector('#m-lyr-scroll');
    /* Stubs no-op para el código de fetch que antes actualizaba header
       (header eliminado per UX request — solo lyrics centradas). */
    var trackEl  = { textContent: '' };
    var statusEl = { textContent: '' };
    /* Sin botón close — el cierre es exclusivo por doble-tap sobre el
       overlay (handler en línea más arriba). */

    function escHtml(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

    function parseLRC(lrc) {
        var lines = [];
        if (!lrc) return lines;
        lrc.split(/\r?\n/).forEach(function(raw){
            var stamps = []; var rest = raw;
            var re = /^\s*\[(\d{1,2}):(\d{2})(?:\.(\d{1,3}))?\]/;
            var m;
            while ((m = re.exec(rest))) {
                var min = +m[1], sec = +m[2], frac = m[3] ? +m[3] / Math.pow(10, m[3].length) : 0;
                stamps.push(min * 60 + sec + frac);
                rest = rest.slice(m[0].length);
            }
            var text = rest.trim();
            if (stamps.length && text) stamps.forEach(function(t){ lines.push({ time:t, text:text }); });
        });
        lines.sort(function(a,b){ return a.time - b.time; });
        return lines;
    }

    function curTrack() {
        /* QUEUE/CUR_IDX viven dentro del IIFE de MuShell y no son visibles
           aquí. Usamos su API pública. */
        try {
            if (window.MuShell && typeof window.MuShell.getState === 'function') {
                return window.MuShell.getState().track || null;
            }
        } catch(_){}
        return null;
    }
    function curIdx() {
        try {
            if (window.MuShell && typeof window.MuShell.getState === 'function') {
                var s = window.MuShell.getState();
                return (typeof s.idx === 'number') ? s.idx : -1;
            }
        } catch(_){}
        return -1;
    }

    /* Battery-saver: cuando el tab está oculto el tick no sirve para nada
       (lyrics no se renderizan sin pantalla). 250ms × N minutos en
       background es de los mayores drenajes del módulo. Si hidden NO
       arrancamos el interval; cuando vuelve visible se reactiva. */
    function startLyrTick() {
        if (LYR_TIMER) return;
        if (document.visibilityState === 'hidden') return;  /* skip mientras hidden */
        LYR_TIMER = setInterval(tick, 250);
    }
    function stopLyrTick() {
        if (!LYR_TIMER) return;
        clearInterval(LYR_TIMER);
        LYR_TIMER = null;
    }
    function openLyr() {
        if (muFull) muFull.classList.add('lyrics-active');
        LYR_OPEN = true;
        fetchForCurrent();
        startLyrTick();
    }
    function closeLyr() {
        if (muFull) muFull.classList.remove('lyrics-active');
        LYR_OPEN = false;
        stopLyrTick();
    }
    /* Suspende tick cuando la pantalla del móvil se apaga / app va a
       background. Reanuda al volver. Idempotente. */
    document.addEventListener('visibilitychange', function(){
        if (!LYR_OPEN) return;
        if (document.visibilityState === 'hidden') stopLyrTick();
        else startLyrTick();
    });
    window.mLyricsOpen = openLyr;
    /* Botón del micrófono: solo ABRE. El cierre vive en el overlay
       (doble-tap sobre el panel oscuro). Si el panel ya está abierto
       y se vuelve a tocar el botón → no hace nada. */
    window.mLyricsHandleTap = function() {
        if (!LYR_OPEN) openLyr();
    };

    function setEmpty(msg) {
        emptyEl.style.display = 'block';
        emptyEl.textContent = msg;
        linesEl.innerHTML = '';
    }

    /* Controller del fetch activo — se aborta al cambiar de canción
       para no pisar el estado nuevo con respuestas viejas. */
    var LYR_FETCH_CTRL = null;

    function fetchForCurrent() {
        var tr = curTrack();
        if (!tr || !tr.videoId) { setEmpty('No hay canción en reproducción.'); return; }
        if (tr.videoId === LYR_VID && (LYR_LINES || LYR_PLAIN)) return;
        /* Aborta fetch previo si seguía en vuelo — su respuesta sería
           para la canción anterior y pisaría el estado de la nueva. */
        if (LYR_FETCH_CTRL) { try { LYR_FETCH_CTRL.abort(); } catch(_){} }
        var ctrl = new AbortController();
        LYR_FETCH_CTRL = ctrl;
        LYR_VID = tr.videoId; LYR_LINES = null; LYR_PLAIN = null; LYR_LAST = -1;
        trackEl.textContent = (tr.title || '') + (tr.artist ? ' — ' + tr.artist : '');
        setEmpty('Buscando letra…');
        statusEl.textContent = '';
        var dur = 0;
        try { dur = Math.floor((window.MuShell ? window.MuShell.getDuration() : 0) || 0); } catch(_){}
        var qs = new URLSearchParams({
            title: tr.title || '', artist: tr.artist || '', duration: String(dur),
        });
        fetch('assets/music/api.php?action=get-lyrics&' + qs.toString(), {
            credentials: 'same-origin',
            signal: ctrl.signal,
        })
            .then(function(r){ return r.json(); })
            .then(function(d){
                /* GUARD STALE — antes de cualquier render. Si el track
                   cambió o el fetch fue abortado, este response es de la
                   canción vieja: no pisar el "Buscando letra…" del track
                   nuevo con un mensaje de "no encontrada". */
                if (ctrl.signal.aborted) return;
                if (LYR_VID !== tr.videoId) return;
                if (!d || !d.ok || !d.found) { setEmpty('🥲 No se encontró letra para esta canción.'); return; }
                if (d.synced) {
                    LYR_LINES = parseLRC(d.synced);
                    if (LYR_LINES.length) {
                        emptyEl.style.display = 'none';
                        linesEl.innerHTML = LYR_LINES.map(function(ln, i){
                            return '<div class="m-lyr-line" data-i="' + i + '">' + escHtml(ln.text) + '</div>';
                        }).join('');
                        statusEl.textContent = '⏱ sincronizada';
                        return;
                    }
                    LYR_PLAIN = d.plain;
                }
                if (d.plain || LYR_PLAIN) {
                    LYR_PLAIN = LYR_PLAIN || d.plain;
                    emptyEl.style.display = 'none';
                    linesEl.innerHTML = '<div style="text-align:center;">' +
                        escHtml(LYR_PLAIN).replace(/\n/g, '<br>') + '</div>';
                    statusEl.textContent = 'sin sync';
                    return;
                }
                setEmpty('🥲 No se encontró letra para esta canción.');
            })
            .catch(function(e){
                /* Abort no es error — track cambió a propósito. */
                if (e && e.name === 'AbortError') return;
                if (LYR_VID === tr.videoId) setEmpty('Error de red al buscar la letra.');
            })
            .finally(function(){
                if (LYR_FETCH_CTRL === ctrl) LYR_FETCH_CTRL = null;
            });
    }

    function tick() {
        if (!LYR_OPEN || !LYR_LINES || !LYR_LINES.length) return;
        var t = 0;
        try { t = (window.MuShell ? window.MuShell.getCurrentTime() : 0) || 0; } catch(_){}
        var lo = 0, hi = LYR_LINES.length - 1, idx = -1;
        while (lo <= hi) {
            var mid = (lo + hi) >> 1;
            if (LYR_LINES[mid].time <= t) { idx = mid; lo = mid + 1; } else { hi = mid - 1; }
        }
        if (idx === LYR_LAST) return;
        LYR_LAST = idx;
        var all = linesEl.querySelectorAll('.m-lyr-line');
        for (var i = 0; i < all.length; i++) {
            all[i].classList.remove('active', 'past');
            if (i < idx) all[i].classList.add('past');
            if (i === idx) all[i].classList.add('active');
        }
        var activeEl = all[idx];
        if (activeEl) {
            var top = activeEl.offsetTop - scrollEl.clientHeight / 2 + activeEl.clientHeight / 2;
            scrollEl.scrollTo({ top: top, behavior: 'smooth' });
        }
    }

    /* Watcher de cambio de track: cada 500ms visible, 2500ms hidden.
       Cuando hidden no necesitamos pillar cambios rápido — el usuario
       no está viendo las letras. */
    var __lastCurIdx = -1;
    var LYR_WATCH_T = null;
    function startLyrWatcher() {
        if (LYR_WATCH_T) clearInterval(LYR_WATCH_T);
        var iv = (document.visibilityState === 'hidden') ? 2500 : 500;
        LYR_WATCH_T = setInterval(function(){
            if (!LYR_OPEN) return;
            var idx = curIdx();
            if (idx !== __lastCurIdx) {
                __lastCurIdx = idx;
                fetchForCurrent();
            }
        }, iv);
    }
    startLyrWatcher();
    document.addEventListener('visibilitychange', startLyrWatcher);
})();

/* Polling de mensajes sin leer del chat → badge rojo en la fila "Chat"
   del launcher. Vive aquí (no en chat-mobile.php) para que el badge esté
   actualizado siempre que el usuario vuelva al menú, esté donde esté.
   Reutiliza el mismo endpoint que perfil-mobile (assets/profile/api.php). */
(function mChatUnreadPoll(){
    var badge = document.getElementById('mh-chat-unread-badge');
    if (!badge) return;
    function setBadge(n) {
        if (n > 0) {
            badge.textContent = n > 99 ? '99+' : String(n);
            badge.classList.add('is-on');
        } else {
            badge.classList.remove('is-on');
        }
    }
    var _prevTotal = -1;
    function poll(){
        fetch('assets/profile/api.php?action=get-unread-chats', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d || !d.ok) return;
                var counts = d.counts || {};
                var total = 0;
                for (var k in counts) {
                    if (Object.prototype.hasOwnProperty.call(counts, k)) total += counts[k] | 0;
                }
                /* notif-sound.js: si subió respecto al baseline anterior,
                   suena (con throttle interno). Salta el primer load. */
                if (_prevTotal >= 0 && total > _prevTotal
                    && typeof window.playNotifSound === 'function') {
                    window.playNotifSound();
                }
                _prevTotal = total;
                setBadge(total);
            })
            .catch(function(){});
    }
    var pollT = null;
    var idleOff = false;
    /* Con timbre (window.melonTimbre, assets/js/timbre.js) se pide cuando
       cambia 'chat' (si no responde, cada 10 s como antes); sin timbre,
       cada 10 s. En la pantalla de bloqueo del reproductor, nada. */
    function startPoll(){
        if (window.melonTimbre) return;
        if (pollT) clearInterval(pollT);
        if (idleOff) return;
        pollT = setInterval(poll, 10000);
    }
    function stopPoll(){
        if (pollT) { clearInterval(pollT); pollT = null; }
    }
    poll();
    if (window.melonTimbre) window.melonTimbre.on('chat', function(){ if (!idleOff) poll(); }, 10000);
    startPoll();
    /* Refresca al volver a la pestaña — bfcache deja el contador stale. */
    document.addEventListener('visibilitychange', function(){
        if (document.visibilityState === 'visible' && !idleOff) poll();
    });
    /* Tier 2 #5: pausar mientras el reproductor está en lock screen. */
    window.addEventListener('melon:idle:on',  function(){ idleOff = true;  stopPoll(); });
    window.addEventListener('melon:idle:off', function(){ idleOff = false; startPoll(); poll(); });
})();

/* Polling de recordatorios próximos (7/2/1 días). Mismo endpoint que
   desktop. Aquí no tenemos notifSystem; reusamos el estilo de toast
   Win98 inferior creando una instancia local con la misma CSS class
   .mu-lt-toast que ya está definida en este archivo. */
(function mRemindersPoll(){
    function whenLabel(t){
        if (t === 1) return 'mañana';
        if (t === 2) return 'en 2 días';
        if (t === 7) return 'en 1 semana';
        return 'en ' + t + ' días';
    }
    function showReminderToast(rm) {
        var existing = document.getElementById('reminder-toast-' + rm.id + '-' + rm.threshold);
        if (existing) existing.remove();
        var t = document.createElement('div');
        t.id = 'reminder-toast-' + rm.id + '-' + rm.threshold;
        t.className = 'mu-lt-toast';
        t.innerHTML =
            '<div class="toast-title">🔔 Recordatorio</div>' +
            '<div class="toast-msg">' + (rm.titulo || '') + ' ' + whenLabel(rm.threshold) + '</div>';
        document.body.appendChild(t);
        if (typeof window.playNotifSound === 'function') window.playNotifSound();
        setTimeout(function(){ if (t.parentNode) t.remove(); }, 8000);
    }
    function poll(){
        fetch('assets/couple/api.php?action=upcoming-reminders', { credentials: 'same-origin' })
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (!d || !d.ok || !Array.isArray(d.reminders)) return;
                d.reminders.forEach(showReminderToast);
            })
            .catch(function(){});
    }
    setTimeout(poll, 5000);
    setInterval(poll, 5 * 60 * 1000);
})();
</script>

</body>
</html>
