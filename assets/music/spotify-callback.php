<?php
/* Vuelta del inicio de sesión de Spotify (spotify-login.php). Cambia el
   código por los tokens y los guarda para el usuario del `state`. Avisa
   al reproductor por postMessage ('spotify-linked', si es su popup) y por
   el timbre ('spotify', si Spotify se abrió en el navegador del sistema),
   y se cierra. */
session_start();
require_once __DIR__ . '/spotify-user.php';
require_once dirname(__DIR__, 2) . '/db.php';

function finish(string $status, string $detail = ''): void {
    $s = json_encode($status); $d = json_encode($detail);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Spotify</title>'
       . '<style>body{font-family:system-ui,sans-serif;background:#121212;color:#fff;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;text-align:center;padding:20px;box-sizing:border-box}h2{margin:0 0 6px;font-size:18px}p{margin:0;font-size:13px;color:#b3b3b3}</style></head>'
       . '<body><div><h2 id="t"></h2><p id="d"></p></div><script>'
       . "var status = $s, detail = $d;"
       . "document.getElementById('t').textContent = status === 'ok' ? '✓ Spotify conectado' : '✗ No se pudo conectar Spotify';"
       . "document.getElementById('d').textContent = detail || (status === 'ok' ? 'Ya puedes volver a Melon Hub.' : '');"
       . "try { if (window.opener && !window.opener.closed) window.opener.postMessage({ type: 'spotify-linked', status: status, detail: detail }, location.origin); } catch (e) {}"
       . "setTimeout(function () { try { window.close(); } catch (e) {} }, status === 'ok' ? 800 : 3000);"
       . '</script></body></html>';
    exit;
}

$state = (string)($_GET['state'] ?? '');
if (!preg_match('/^[0-9a-f]{32}$/', $state)) finish('error', 'Petición no válida');
$userKey = cacheGet('sp_oauth:' . $state);
cacheSet('sp_oauth:' . $state, '', 0);   /* un solo uso */
if (!$userKey || !isset($loginUsers[$userKey])) finish('error', 'El enlace ha caducado: vuelve a pulsar "Conectar con Spotify".');
/* Con sesión en este navegador, tiene que ser la misma persona. */
if (!empty($_SESSION['user']) && $_SESSION['user'] !== $userKey) finish('error', 'La sesión cambió por el camino');

if (!empty($_GET['error'])) finish('error', $_GET['error'] === 'access_denied' ? 'Cancelado' : 'Spotify devolvió un error');
$code = (string)($_GET['code'] ?? '');
if ($code === '') finish('error', 'Cancelado');

$tok = sp_tokenPost([
    'grant_type'   => 'authorization_code',
    'code'         => $code,
    'redirect_uri' => sp_redirectUri(),
]);
if (!$tok) finish('error', 'Spotify no aceptó el inicio de sesión');
sp_userGuardar($userKey, $tok);

try {
    require_once dirname(__DIR__) . '/php/timbre.php';
    $st = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
    $st->execute([$userKey]);
    rt_usuario((int)$st->fetchColumn(), 'spotify');
} catch (Throwable $e) {}

finish('ok');
