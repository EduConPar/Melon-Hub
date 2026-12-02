<?php
/* ─────────────────────────────────────────────────────────
   CONECTAR GOOGLE DRIVE DESDE LA APP DE ESCRITORIO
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
   ───────────────────────────────────────────────────────── */
require_once __DIR__ . '/config.php';

$port  = (int)($_GET['port'] ?? 0);
$state = (string)($_GET['state'] ?? '');
$scope = (string)($_GET['scope'] ?? '');
$ok = $port >= 1024 && $port <= 65535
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
    var PORT  = <?php echo json_encode($port); ?>;
    var STATE = <?php echo json_encode($state); ?>;
    var SCOPE = <?php echo json_encode($scope); ?>;
    var btn = document.getElementById('ir');
    var msg = document.getElementById('msg');
    var client = null;

    function volver(datos) {
        datos.state = STATE;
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
        if (client) client.requestAccessToken({ prompt: '' });
    });
})();
</script>
<?php endif; ?>
</div>
</body>
</html>
