<?php
/* Conectar Spotify (importar playlists; ver spotify-user.php): manda al
   inicio de sesión de Spotify, que vuelve a spotify-callback.php. El
   `state` dice de quién es la vuelta (app_cache, 15 min, un solo uso). */
session_start();
require_once __DIR__ . '/spotify-user.php';
$userKey = $_SESSION['user'] ?? null;
if (!$userKey || !isset($loginUsers[$userKey])) { header('Location: ../../index.php'); exit; }

$state = bin2hex(random_bytes(16));
cacheSet('sp_oauth:' . $state, $userKey, 900);

header('Location: ' . SP_ACCOUNTS . '/authorize?' . http_build_query([
    'response_type' => 'code',
    'client_id'     => SPOTIFY_CLIENT_ID,
    'scope'         => SP_SCOPES,
    'redirect_uri'  => sp_redirectUri(),
    'state'         => $state,
]));
