<?php
/* ─────────────────────────────────────────────────────────
   CONECTAR GOOGLE DRIVE DESDE LAS APPS
   ─────────────────────────────────────────────────────────
   Google no deja iniciar sesión dentro de Electron, así que la app abre
   esta página en el navegador del sistema (electron/google-drive.js).
   Aquí se pide el token con Google Identity Services (este origen ya
   está autorizado en el cliente de Google) y se le pasa a la app por su
   servidor local: http://127.0.0.1:<port>/#state=…&access_token=…
   Va en el fragmento para que no llegue a ningún log.
   Sin sesión: el navegador no tiene por qué tener Melon Hub abierto, y
   la puerta de melonhubdev solo actúa con sesión. El botón hace falta
   porque el popup de Google solo se abre desde un clic.
   ?movil=1 (app de Android, assets/js/gdrive-desktop.js): la vuelta es un
   intent:// solo para el paquete de la app. Va en avisoUrl, el mismo dato
   que los avisos push (MainActivity.openAviso): así funciona con las APK
   ya instaladas (1.10 o más). mobile.php comprueba el state.
   ───────────────────────────────────────────────────────── */
/* La app de Android llega con www. para salir al navegador; Google solo
   tiene autorizada la dirección sin él. */
if (preg_match('/^www\.((?:melonhubdev\.)?melonhub\.es)$/', $_SERVER['HTTP_HOST'] ?? '', $h)) {
    header('Cache-Control: no-store');
    header('Location: https://' . $h[1] . $_SERVER['REQUEST_URI'], true, 302);
    exit;
}

require_once __DIR__ . '/config.php';

$movil = ($_GET['movil'] ?? '') === '1';
$paquete = (defined('MELON_DEV_BUILD') && MELON_DEV_BUILD) ? 'es.melonhub.MelonHub.dev' : 'es.melonhub.MelonHub';
$port  = (int)($_GET['port'] ?? 0);
$state = (string)($_GET['state'] ?? '');
$scope = (string)($_GET['scope'] ?? '');
$ok = ($movil || ($port >= 1024 && $port <= 65535))
   && preg_match('/^[a-f0-9]{16,128}$/', $state)
   && preg_match('#^https://www\.googleapis\.com/auth/[a-z0-9._/-]+( https://www\.googleapis\.com/auth/[a-z0-9._/-]+)*$#i', $scope)
   && GOOGLE_CLIENT_ID !== '';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
?><!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Conectar Google Drive — Melon Hub</title>
<style>
    body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
           background: #1a1a1a; color: #ddd; font: 15px system-ui, sans-serif; text-align: center; }
    .caja { max-width: 420px; padding: 24px; }
    .melon { font-size: 40px; margin: 0; }
    button { font: inherit; padding: 8px 20px; cursor: pointer; }
    .nota { color: #888; font-size: 12px; }
    .error { color: #e88; }
</style>
<?php if ($ok): ?>
<script src="https://accounts.google.com/gsi/client" async defer></script>
<?php endif; ?>
</head>
<body>
<div class="caja">
    <p class="melon">🍈</p>
<?php if (!$ok): ?>
    <p class="error">Este enlace no es válido. Vuelve a Melon Hub y pulsa otra vez "Conectar con Google Drive".</p>
<?php else: ?>
    <p>Melon Hub quiere conectar tu Google Drive.</p>
    <p><button id="ir" disabled>Continuar con Google</button></p>
    <p id="msg" class="nota">Se abrirá la ventana de Google para elegir la cuenta.</p>
<script>
(function () {
    var MOVIL = <?php echo json_encode($movil); ?>;
    var PAQUETE = <?php echo json_encode($paquete); ?>;
    var PORT  = <?php echo json_encode($port); ?>;
    var STATE = <?php echo json_encode($state); ?>;
    var SCOPE = <?php echo json_encode($scope); ?>;
    var btn = document.getElementById('ir');
    var msg = document.getElementById('msg');
    var client = null;
    var vuelta = '';   /* móvil: el intent:// de vuelta, ya con la respuesta */

    function volver(datos) {
        datos.state = STATE;
        if (MOVIL) {
            var app = 'intent://drive#Intent;scheme=melonhub;package=' + PAQUETE + ';S.avisoUrl=' +
                encodeURIComponent('#melondrive=' + new URLSearchParams(datos).toString()) + ';end';
            /* El navegador puede no dejar abrir la app sin otro toque: el
               botón se queda para volver a mano. */
            vuelta = app;
            btn.textContent = 'Volver a Melon Hub';
            msg.textContent = datos.error
                ? 'No se pudo conectar. Vuelve a Melon Hub e inténtalo otra vez.'
                : 'Google Drive conectado. Si no se abre Melon Hub, pulsa el botón.';
            location.href = app;
            return;
        }
        location.replace('http://127.0.0.1:' + PORT + '/#' + new URLSearchParams(datos).toString());
    }

    var n = 0, iv = setInterval(function () {
        if (window.google && google.accounts && google.accounts.oauth2) {
            clearInterval(iv);
            client = google.accounts.oauth2.initTokenClient({
                client_id: <?php echo json_encode(GOOGLE_CLIENT_ID); ?>,
                scope: SCOPE,
                callback: function (resp) {
                    if (resp.error) { volver({ error: resp.error }); return; }
                    volver({ access_token: resp.access_token, expires_in: resp.expires_in, scope: resp.scope || SCOPE });
                },
                /* Cerrar el popup de Google sin elegir cuenta: se puede volver a probar. */
                error_callback: function (err) {
                    msg.textContent = err && err.type === 'popup_failed_to_open'
                        ? 'El navegador ha bloqueado la ventana de Google. Permite las ventanas emergentes y vuelve a pulsar.'
                        : 'No se ha completado. Vuelve a pulsar para intentarlo otra vez.';
                }
            });
            btn.disabled = false;
        } else if (++n > 80) {
            clearInterval(iv);
            msg.textContent = 'No se pudo cargar el inicio de sesión de Google. Recarga la página.';
            msg.className = 'error';
        }
    }, 250);

    btn.addEventListener('click', function () {
        if (vuelta) { location.href = vuelta; return; }
        if (client) client.requestAccessToken({ prompt: '' });
    });
})();
</script>
<?php endif; ?>
</div>
</body>
</html>
