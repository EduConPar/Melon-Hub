<?php
/* ──────────────────────────────────────────────────────────────────────
   SPOTIFY CON LA CUENTA DEL USUARIO (importar sus playlists)
   ──────────────────────────────────────────────────────────────────────
   Sustituye al CSV de exportify.net: el usuario conecta su Spotify
   (spotify-login.php → Spotify → spotify-callback.php) y el reproductor
   lista sus playlists (api.php?action=spotify-my-playlists). "Exportar"
   pide el CSV de una (spotify-playlist-csv, mismas columnas que
   exportify) y el cliente lo lee como leía el de exportify.
   - Flujo "authorization code" con el client secret en el servidor: el
     token no pasa por el navegador y se puede renovar solo (refresh).
   - El `state` va a app_cache (no a la sesión) con el usuario: así el
     callback funciona aunque Spotify se abra en otro navegador (la app
     de escritorio vieja manda los dominios externos al navegador del
     sistema, que no tiene la sesión). El escritorio se entera por el
     timbre ('spotify') o por postMessage si es un popup suyo.
   - Tokens en app_cache, clave sp_user:<user_key>: {a, r, e}.
   - La redirect URI (…/assets/music/spotify-callback.php de cada dominio)
   tiene que estar dada de alta en el panel de developer.spotify.com.
   - SPOTIFY_ACCOUNTS_BASE / SPOTIFY_API_BASE (.env, o SP_ACCOUNTS / SP_API
     definidas antes de incluir esto) solo para pruebas con un Spotify falso.
   ────────────────────────────────────────────────────────────────────── */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/cache-helpers.php';

defined('SP_ACCOUNTS') || define('SP_ACCOUNTS', rtrim(env('SPOTIFY_ACCOUNTS_BASE', 'https://accounts.spotify.com'), '/'));
defined('SP_API')      || define('SP_API',      rtrim(env('SPOTIFY_API_BASE',      'https://api.spotify.com/v1'), '/'));
/* Playlists privadas y colaborativas además de las públicas. */
define('SP_SCOPES', 'playlist-read-private playlist-read-collaborative');
/* Lo que dura la conexión sin usarla (el refresh token no caduca solo). */
define('SP_USER_TTL', 180 * 86400);

function sp_origen(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
}
/* Todos los que la usan viven en assets/music/. */
function sp_redirectUri(): string {
    return sp_origen() . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/spotify-callback.php';
}

/* POST a /api/token con las credenciales de la app. null si falla. */
function sp_tokenPost(array $campos): ?array {
    $ctx = stream_context_create(['http' => [
        'method'        => 'POST',
        'timeout'       => 10,
        'ignore_errors' => true,
        'header'        => "Authorization: Basic " . base64_encode(SPOTIFY_CLIENT_ID . ':' . SPOTIFY_CLIENT_SECRET)
                         . "\r\nContent-Type: application/x-www-form-urlencoded\r\n",
        'content'       => http_build_query($campos),
    ]]);
    $raw = @file_get_contents(SP_ACCOUNTS . '/api/token', false, $ctx);
    $d = $raw ? json_decode($raw, true) : null;
    return (is_array($d) && !empty($d['access_token'])) ? $d : null;
}

function sp_userGuardar(string $userKey, array $tok, string $refreshViejo = ''): void {
    $v = [
        'a' => $tok['access_token'],
        /* Al renovar, Spotify puede no mandar otro refresh: vale el viejo. */
        'r' => $tok['refresh_token'] ?? $refreshViejo,
        'e' => time() + (int)($tok['expires_in'] ?? 3600) - 60,
    ];
    cacheSet('sp_user:' . $userKey, json_encode($v), SP_USER_TTL);
}
function sp_userOlvidar(string $userKey): void {
    cacheSet('sp_user:' . $userKey, '', 0);
}

/* Token válido del usuario (renovado si hace falta) o null si no está
   conectado o Spotify ya no lo acepta. */
function sp_userToken(string $userKey): ?string {
    $raw = cacheGet('sp_user:' . $userKey);
    $v = $raw ? json_decode($raw, true) : null;
    if (!is_array($v) || empty($v['a'])) return null;
    if ((int)$v['e'] > time()) return $v['a'];
    if (empty($v['r'])) { sp_userOlvidar($userKey); return null; }
    $tok = sp_tokenPost(['grant_type' => 'refresh_token', 'refresh_token' => $v['r']]);
    if (!$tok) { sp_userOlvidar($userKey); return null; }
    sp_userGuardar($userKey, $tok, $v['r']);
    return $tok['access_token'];
}

/* GET a la Web API con el token del usuario: [código HTTP, json|null].
   Un 429 con Retry-After corto se reintenta una vez. */
function sp_userGet(string $url, string $tok): array {
    if (strpos($url, 'http') !== 0) $url = SP_API . $url;
    for ($intento = 0; $intento < 2; $intento++) {
        $ctx = stream_context_create(['http' => [
            'timeout'       => 15,
            'ignore_errors' => true,
            'header'        => "Authorization: Bearer {$tok}\r\nAccept: application/json\r\n",
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        $code = 0; $espera = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
            if (stripos($h, 'Retry-After:') === 0) $espera = (int)trim(substr($h, 12));
        }
        if ($code === 429 && $intento === 0 && $espera > 0 && $espera <= 5) { sleep($espera); continue; }
        return [$code, $raw ? json_decode($raw, true) : null];
    }
    return [429, null];
}

/* Todas las playlists del usuario (propias y seguidas). */
function sp_userPlaylists(string $tok): array {
    $out = [];
    $url = '/me/playlists?limit=50';
    for ($pag = 0; $url && $pag < 40; $pag++) {
        [$code, $d] = sp_userGet($url, $tok);
        if ($code !== 200 || !is_array($d)) throw new RuntimeException('spotify ' . $code, $code);
        foreach ($d['items'] ?? [] as $p) {
            if (!is_array($p) || empty($p['id'])) continue;
            /* `tracks.total` de siempre; `items.total` en la API de 2026. */
            $total = $p['tracks']['total'] ?? ($p['items']['total'] ?? null);
            $img = '';
            if (!empty($p['images']) && is_array($p['images'])) {
                /* La primera es la grande (640): la que se guarda como portada. */
                $img = (string)($p['images'][0]['url'] ?? '');
            }
            $out[] = [
                'id'     => (string)$p['id'],
                'name'   => (string)($p['name'] ?? ''),
                'image'  => $img,
                'total'  => $total === null ? null : (int)$total,
                'owner'  => (string)($p['owner']['display_name'] ?? ($p['owner']['id'] ?? '')),
            ];
        }
        $url = $d['next'] ?? null;
    }
    return $out;
}

/* Canciones de una playlist: [{uri,name,album,artists,release,ms,added}].
   Primero /items (API de 2026); si no existe, /tracks (la de antes). Los
   elementos vienen en `item` (nuevo) o `track` (viejo). Los episodios de
   podcast se saltan. */
function sp_userPlaylistTracks(string $tok, string $plId): array {
    $base = '/playlists/' . rawurlencode($plId);
    [$code, $d] = sp_userGet($base . '/items?limit=50', $tok);
    if ($code === 404 || $code === 405) [$code, $d] = sp_userGet($base . '/tracks?limit=100', $tok);
    $out = [];
    for ($pag = 0; $pag < 200; $pag++) {
        if ($code !== 200 || !is_array($d)) throw new RuntimeException('spotify ' . $code, $code);
        foreach ($d['items'] ?? [] as $it) {
            $t = $it['item'] ?? ($it['track'] ?? null);
            if (!is_array($t) || ($t['type'] ?? 'track') !== 'track') continue;
            $name = trim((string)($t['name'] ?? ''));
            if ($name === '') continue;
            $artistas = [];
            foreach ($t['artists'] ?? [] as $a) if (!empty($a['name'])) $artistas[] = $a['name'];
            $out[] = [
                'uri'     => (string)($t['uri'] ?? ''),
                'name'    => $name,
                'album'   => (string)($t['album']['name'] ?? ''),
                'artists' => implode(', ', $artistas),
                'release' => (string)($t['album']['release_date'] ?? ''),
                'ms'      => (int)($t['duration_ms'] ?? 0),
                'added'   => (string)($it['added_at'] ?? ''),
            ];
        }
        if (empty($d['next'])) break;
        [$code, $d] = sp_userGet($d['next'], $tok);
    }
    return $out;
}

/* CSV con las columnas de exportify.net (las que se rellenan). */
function sp_csv(array $tracks): string {
    $f = fopen('php://temp', 'r+');
    fputcsv($f, ['Track URI', 'Track Name', 'Album Name', 'Artist Name(s)', 'Release Date', 'Duration (ms)', 'Added At'], ',', '"', '');
    foreach ($tracks as $t) {
        fputcsv($f, [$t['uri'], $t['name'], $t['album'], $t['artists'], $t['release'], $t['ms'], $t['added']], ',', '"', '');
    }
    rewind($f);
    $csv = stream_get_contents($f);
    fclose($f);
    return $csv;
}
