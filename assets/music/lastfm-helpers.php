<?php
/* ──────────────────────────────────────────────
   LAST.FM — extracción de géneros por CANCIÓN
   ──────────────────────────────────────────────
   Spotify no expone géneros a nivel de track (solo de artista),
   así que usamos Last.fm `track.getTopTags` que devuelve tags
   crowdsourced por canción específica.

   API key gratis: https://www.last.fm/api/account/create
   Sin key, el wrapped sigue funcionando con géneros de artista
   (Spotify). */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/cache-helpers.php';

/* Whitelist de "stopwords" — tags que la gente añade a Last.fm pero
   que NO son géneros (estados de ánimo opcionales, comentarios, etc.).
   Más restrictivo = géneros más limpios pero menos datos. */
/* Base de la API (LASTFM_API_BASE en .env, como para-ti.php; las pruebas
   la apuntan a un Last.fm falso). */
define('LASTFM_BASE', rtrim((string)env('LASTFM_API_BASE', 'http://ws.audioscrobbler.com'), '/'));

const LASTFM_TAG_STOPWORDS = [
    'favorites', 'favorite', 'favourites', 'favourite',
    'amazing', 'awesome', 'beautiful', 'cool', 'great', 'love',
    'songs', 'song', 'music', 'tracks', 'track',
    'seen live', 'spotify', 'soundtrack',
    'best', 'good', 'good music', 'masterpiece',
    'covers', 'cover',
    'female vocalists', 'male vocalists', 'female vocalist', 'male vocalist',
    'instrumental', 'vocal',
    'english', 'spanish', 'japanese', 'korean', 'french',
    'usa', 'uk', 'japan',
    '00s', '10s', '20s', '60s', '70s', '80s', '90s',
    '2000s', '2010s', '2020s',
    'mp3', 'youtube',
];

/** Devuelve hasta `$limit` géneros para la canción (artist + title).
 *  Tags se ordenan por `count` (popularidad) y se filtran por stopwords.
 *  Cachea 7 días — los tags de Last.fm rara vez cambian. */
function getLastFmTrackGenres(string $artist, string $title, int $limit = 5): array {
    if (LASTFM_API_KEY === '' || $artist === '' || $title === '') return [];

    $key = 'lastfm_tags_' . md5(mb_strtolower($artist . '|' . $title));
    $cached = cacheGet($key);
    if ($cached !== null) {
        $decoded = json_decode($cached, true);
        return is_array($decoded) ? $decoded : [];
    }

    $url = LASTFM_BASE . '/2.0/?method=track.gettoptags'
         . '&artist='  . rawurlencode($artist)
         . '&track='   . rawurlencode($title)
         . '&api_key=' . rawurlencode(LASTFM_API_KEY)
         . '&format=json'
         . '&autocorrect=1';
    $ctx = stream_context_create(['http' => [
        'timeout'       => 8,
        'ignore_errors' => true,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    if (!$raw) return [];

    $genres = lastfmGenerosDe($raw, $artist, $limit);
    cacheSet($key, json_encode($genres), 7 * 24 * 3600);
    return $genres;
}

/** Los géneros de la respuesta de track.gettoptags (la usan las dos
 *  funciones de arriba y de abajo). */
function lastfmGenerosDe(string $raw, string $artist, int $limit): array {
    $data = json_decode($raw, true);
    /* Last.fm a veces devuelve `tag` como objeto cuando solo hay uno;
       normalizamos a array. */
    $tags = $data['toptags']['tag'] ?? [];
    if (isset($tags['name'])) $tags = [$tags];

    /* Ordenamos por count DESC (la API ya lo hace pero por seguridad). */
    usort($tags, fn($a, $b) => ($b['count'] ?? 0) - ($a['count'] ?? 0));

    $genres = [];
    foreach ($tags as $t) {
        $name = mb_strtolower(trim((string)($t['name'] ?? '')));
        if ($name === '') continue;
        if (in_array($name, LASTFM_TAG_STOPWORDS, true)) continue;
        /* Filtra años en formato "2024", nombres de artista (heurística:
           si contiene el nombre del artista lo saltamos). */
        if (preg_match('/^[0-9]{4}$/', $name)) continue;
        if (mb_stripos($name, mb_strtolower($artist)) !== false) continue;
        $genres[] = $name;
        if (count($genres) >= $limit) break;
    }
    return $genres;
}

/** Varias canciones a la vez: $pares = [[artista, título], …] → mismos
 *  índices con sus géneros. Lee la caché de golpe y pide a Last.fm las
 *  que falten EN PARALELO (curl_multi, 8 a la vez) con un tope de
 *  $maxSeg segundos en total (el Wrapped tardaba hasta 50 × 8 s, una
 *  detrás de otra). Las que fallan se apuntan 1 h como fallo para no
 *  reintentarlas en cada petición; las que no llegan a tiempo salen
 *  vacías y se piden la próxima vez. */
function getLastFmTrackGenresMany(array $pares, int $limit = 5, float $maxSeg = 5.0): array {
    $out = [];
    if (LASTFM_API_KEY === '' || !$pares) return $out;
    $claves = [];
    foreach ($pares as $i => [$artist, $title]) {
        if ($artist === '' || $title === '') { $out[$i] = []; continue; }
        $claves[$i] = 'lastfm_tags_' . md5(mb_strtolower($artist . '|' . $title));
    }
    /* Caché de una vez. */
    $hay = [];
    try {
        $pdo = cachePdo();
        cacheEnsureTable($pdo);
        $todas = array_values(array_unique(array_merge($claves, array_map(fn($k) => 'lastfm_fallo_' . $k, $claves))));
        foreach (array_chunk($todas, 200) as $trozo) {
            $st = $pdo->prepare('SELECT cache_key, cache_value FROM app_cache WHERE cache_key IN (' . implode(',', array_fill(0, count($trozo), '?')) . ') AND (expires_at IS NULL OR expires_at > ?)');
            $st->execute(array_merge($trozo, [time()]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hay[$r['cache_key']] = $r['cache_value'];
        }
    } catch (Throwable $e) { /* sin caché: todo por red */ }
    $faltan = [];
    foreach ($claves as $i => $k) {
        if (isset($hay[$k])) { $d = json_decode($hay[$k], true); $out[$i] = is_array($d) ? $d : []; }
        elseif (isset($hay['lastfm_fallo_' . $k])) $out[$i] = [];
        else $faltan[$i] = $k;
    }
    if (!$faltan || !function_exists('curl_multi_init')) {
        foreach ($faltan as $i => $k) $out[$i] = [];
        ksort($out);
        return $out;
    }
    $hasta = microtime(true) + max(0.5, $maxSeg);
    $mh = curl_multi_init();
    $cola = array_keys($faltan);
    $activos = [];
    $lanzar = function () use (&$cola, &$activos, $mh, $pares, $hasta) {
        while ($cola && count($activos) < 8) {
            $i = array_shift($cola);
            [$artist, $title] = $pares[$i];
            $ch = curl_init(LASTFM_BASE . '/2.0/?method=track.gettoptags'
                . '&artist=' . rawurlencode($artist) . '&track=' . rawurlencode($title)
                . '&api_key=' . rawurlencode(LASTFM_API_KEY) . '&format=json&autocorrect=1');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT_MS => (int)max(500, ($hasta - microtime(true)) * 1000)]);
            curl_multi_add_handle($mh, $ch);
            $activos[(int)$ch] = [$ch, $i];
        }
    };
    $lanzar();
    do {
        curl_multi_exec($mh, $corriendo);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [, $i] = $activos[(int)$ch];
            unset($activos[(int)$ch]);
            $raw = curl_multi_getcontent($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $k = $faltan[$i];
            if ($info['result'] === CURLE_OK && $code === 200 && $raw) {
                $g = lastfmGenerosDe($raw, $pares[$i][0], $limit);
                $out[$i] = $g;
                cacheSet($k, json_encode($g), 7 * 24 * 3600);
            } else {
                $out[$i] = [];
                /* Sin tiempo no es un fallo de Last.fm: se pide la próxima vez. */
                if ($info['result'] !== CURLE_OPERATION_TIMEDOUT) cacheSet('lastfm_fallo_' . $k, '1', 3600);
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $lanzar();
        }
        if ($corriendo || $activos) curl_multi_select($mh, 0.1);
    } while (($corriendo || $activos || $cola) && microtime(true) < $hasta + 0.5);
    foreach ($activos as [$ch, $i]) { curl_multi_remove_handle($mh, $ch); curl_close($ch); $out[$i] = []; }
    curl_multi_close($mh);
    foreach ($faltan as $i => $k) if (!isset($out[$i])) $out[$i] = [];
    ksort($out);
    return $out;
}
