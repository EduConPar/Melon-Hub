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
    'usa', 'uk', 'japan', 'american', 'british', 'canadian', 'australian',
    'spain', 'españa', 'español', 'argentina', 'mexico', 'colombia', 'chile',
    'puerto rico', 'puerto rican',
    '00s', '10s', '20s', '60s', '70s', '80s', '90s',
    '2000s', '2010s', '2020s',
    'mp3', 'youtube',
];

/* Lo que se guarda en app_cache: los géneros de una canción apenas
   cambian, y el Wrapped solo sale una vez al año → más de un año. Sin
   géneros se vuelve a mirar al mes (alguien puede haberla etiquetado). */
const LASTFM_TTL_GENEROS = 400 * 24 * 3600;
const LASTFM_TTL_VACIO   = 30 * 24 * 3600;

/** Clave de app_cache con los géneros de una canción (la lee también
 *  wr_comunidad, wrapped-extras.php). "tags2": con "tags" quedaron
 *  guardadas como vacías canciones pedidas con el nombre sin limpiar. */
function lastfmClaveCancion(string $artist, string $title): string {
    return 'lastfm_tags2_' . md5(mb_strtolower($artist . '|' . $title));
}

/** El artista como lo conoce Last.fm: sin el ruido de YouTube
 *  ("Quevedo - Topic", "Arctic MonkeysVEVO") y solo el primero de una
 *  colaboración ("A;B"). */
function lastfmArtistaLimpio(string $artist): string {
    $a = trim(explode(';', $artist)[0]);
    $a = preg_replace('/\s*-\s*topic$/iu', '', $a);
    $a = preg_replace('/\s*vevo$/iu', '', $a);
    return trim($a) !== '' ? trim($a) : trim($artist);
}

/** El título sin "(Official Video)", "[Letra]", "ft. X" ni "Artista - "
 *  delante. Si no quedara nada, el de siempre. */
function lastfmTituloLimpio(string $title, string $artistaLimpio): string {
    $t = preg_replace('/\s*[\(\[][^\)\]]*\b(official|oficial|v[ií]deo|videoclip|audio|lyrics?|letra|visuali[sz]er|remaster(ed)?|hd|hq|4k|mv|m\/v|ft|feat|prod)\b[^\)\]]*[\)\]]/iu', '', $title);
    $t = preg_replace('/\s+(ft|feat)\.?\s.+$/iu', '', $t);
    if ($artistaLimpio !== '') $t = preg_replace('/^' . preg_quote($artistaLimpio, '/') . '\s*[-–—]\s*/iu', '', $t);
    $t = trim($t);
    return $t !== '' ? $t : trim($title);
}

/** Géneros de una canción suelta (lo mismo que la de varias). */
function getLastFmTrackGenres(string $artist, string $title, int $limit = 5): array {
    return getLastFmTrackGenresMany([[$artist, $title]], $limit, 8.0)[0] ?? [];
}

/** Los géneros de la respuesta de track.gettoptags o artist.gettoptags. */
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

/** Lee varias claves de app_cache de una vez: [clave => valor]. */
function lastfmCacheVarias(array $claves): array {
    $hay = [];
    try {
        $pdo = cachePdo();
        cacheEnsureTable($pdo);
        foreach (array_chunk(array_values(array_unique($claves)), 200) as $trozo) {
            $st = $pdo->prepare('SELECT cache_key, cache_value FROM app_cache WHERE cache_key IN (' . implode(',', array_fill(0, count($trozo), '?')) . ') AND (expires_at IS NULL OR expires_at > ?)');
            $st->execute(array_merge($trozo, [time()]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $hay[$r['cache_key']] = $r['cache_value'];
        }
    } catch (Throwable $e) { /* sin caché: todo por red */ }
    return $hay;
}

/** Varias peticiones a Last.fm EN PARALELO (curl_multi, 8 a la vez)
 *  hasta la hora $hasta: [i => parámetros] → [i => respuesta JSON |
 *  false si ha fallado]. Las que no llegan a tiempo no salen. "No existe"
 *  (error 6, que puede venir con un 404) es una respuesta, no un fallo. */
function lastfmPedirVarias(array $peticiones, float $hasta): array {
    $out = [];
    if (!$peticiones || !function_exists('curl_multi_init')) return $out;
    $mh = curl_multi_init();
    $cola = array_keys($peticiones);
    $activos = [];
    $lanzar = function () use (&$cola, &$activos, $mh, $peticiones, $hasta) {
        while ($cola && count($activos) < 8 && microtime(true) < $hasta) {
            $i = array_shift($cola);
            $ch = curl_init(LASTFM_BASE . '/2.0/?' . http_build_query($peticiones[$i]
                + ['api_key' => LASTFM_API_KEY, 'format' => 'json', 'autocorrect' => 1], '', '&', PHP_QUERY_RFC3986));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT_MS => (int)max(500, ($hasta - microtime(true)) * 1000)]);
            curl_multi_add_handle($mh, $ch);
            $activos[(int)$ch] = [$ch, $i];
        }
    };
    $lanzar();
    while ($activos && microtime(true) < $hasta + 0.5) {
        curl_multi_exec($mh, $corriendo);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            [, $i] = $activos[(int)$ch];
            unset($activos[(int)$ch]);
            $raw  = (string)curl_multi_getcontent($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($info['result'] === CURLE_OK) {
                $d = json_decode($raw, true);
                $err = is_array($d) ? (int)($d['error'] ?? 0) : -1;
                $out[$i] = ($err === 6 || ($err === 0 && $code === 200)) ? $raw : false;
            } elseif ($info['result'] !== CURLE_OPERATION_TIMEDOUT) {
                $out[$i] = false;
            }
            curl_multi_remove_handle($mh, $ch);
            $lanzar();
        }
        if ($activos) curl_multi_select($mh, 0.1);
    }
    foreach ($activos as [$ch]) curl_multi_remove_handle($mh, $ch);
    curl_multi_close($mh);
    return $out;
}

/** Varias canciones a la vez: $pares = [[artista, título], …] → mismos
 *  índices con sus géneros. Lo que no esté en la caché se pide a Last.fm
 *  en paralelo, con un tope de $maxSeg segundos en total (el Wrapped
 *  tardaba hasta 50 × 8 s, una detrás de otra):
 *    1. los de la canción (track.gettoptags);
 *    2. muchas no tienen ninguno (sobre todo lo que no es en inglés):
 *       para esas, los de su artista (artist.gettoptags).
 *  Los fallos se apuntan 1 h para no reintentarlos en cada petición; lo
 *  que no llega a tiempo sale vacío y se pide la próxima vez. */
function getLastFmTrackGenresMany(array $pares, int $limit = 5, float $maxSeg = 5.0): array {
    $out = array_fill_keys(array_keys($pares), []);
    if (LASTFM_API_KEY === '' || !$pares) return $out;
    $hasta = microtime(true) + max(0.5, $maxSeg);

    $claves = [];
    foreach ($pares as $i => [$artist, $title]) {
        if ($artist !== '' && $title !== '') $claves[$i] = lastfmClaveCancion($artist, $title);
    }
    $hay = lastfmCacheVarias(array_merge($claves, array_map(fn($k) => 'lastfm_fallo_' . $k, $claves)));
    $faltan = [];   /* i => [artista, título] limpios */
    foreach ($claves as $i => $k) {
        if (isset($hay[$k])) { $d = json_decode($hay[$k], true); $out[$i] = is_array($d) ? $d : []; }
        elseif (!isset($hay['lastfm_fallo_' . $k])) {
            $a = lastfmArtistaLimpio($pares[$i][0]);
            $faltan[$i] = [$a, lastfmTituloLimpio($pares[$i][1], $a)];
        }
    }
    if (!$faltan) return $out;

    $fallo   = fn(int $i) => cacheSet('lastfm_fallo_' . $claves[$i], '1', 3600);
    $guardar = function (int $i, array $g) use (&$out, $claves) {
        $out[$i] = $g;
        cacheSet($claves[$i], json_encode($g), $g ? LASTFM_TTL_GENEROS : LASTFM_TTL_VACIO);
    };

    /* 1. Por canción. */
    $resp = lastfmPedirVarias(array_map(fn($p) => ['method' => 'track.gettoptags', 'artist' => $p[0], 'track' => $p[1]], $faltan), $hasta);
    $sinTags = [];
    foreach ($resp as $i => $raw) {
        if ($raw === false) { $fallo($i); continue; }
        $g = lastfmGenerosDe($raw, $faltan[$i][0], $limit);
        if ($g) $guardar($i, $g); else $sinTags[$i] = $faltan[$i][0];
    }
    if (!$sinTags) return $out;

    /* 2. Por artista, cada uno una sola vez. "A, B" y "A feat. B" pueden
       ser un nombre (Tyler, The Creator) o una colaboración: se piden el
       nombre entero y el primero, y vale el entero si tiene géneros. */
    $candidatos = []; $pedir = [];
    foreach ($sinTags as $i => $a) {
        $candidatos[$i] = array_values(array_unique([$a, trim(preg_split('/\s*,\s|\s+(?:&|x|ft\.?|feat\.?)\s+/iu', $a)[0]) ?: $a]));
        foreach ($candidatos[$i] as $c) $pedir['lastfm_art_' . md5(mb_strtolower($c))] = $c;
    }
    $deArtista = array_map(fn($v) => json_decode($v, true) ?: [], lastfmCacheVarias(array_keys($pedir)));
    $resp = lastfmPedirVarias(array_map(fn($c) => ['method' => 'artist.gettoptags', 'artist' => $c], array_diff_key($pedir, $deArtista)), $hasta);
    foreach ($resp as $k => $raw) {
        if ($raw === false) { $deArtista[$k] = false; continue; }
        $deArtista[$k] = lastfmGenerosDe($raw, $pedir[$k], $limit);
        cacheSet($k, json_encode($deArtista[$k]), $deArtista[$k] ? LASTFM_TTL_GENEROS : LASTFM_TTL_VACIO);
    }
    foreach ($candidatos as $i => $cs) {
        $g = []; $sabido = true;
        foreach ($cs as $c) {
            $r = $deArtista['lastfm_art_' . md5(mb_strtolower($c))] ?? null;
            if (!is_array($r)) { $sabido = false; if ($r === false) $fallo($i); continue; }
            if ($r) { $g = $r; break; }
        }
        /* Sin respuesta de algún artista no se da por "sin géneros". */
        if ($g || $sabido) $guardar($i, $g);
    }
    return $out;
}

/** Recopila los géneros de lo que se ha escuchado este año (lo llama el
 *  cron cada hora, assets/push/cron.php): las $max canciones más
 *  escuchadas que aún no los tienen guardados. Así, en diciembre el
 *  Wrapped los encuentra ya hechos. Devuelve cuántas ha completado. */
function lastfm_recopilarGeneros(PDO $pdo, int $anio, int $max = 60, float $maxSeg = 30.0): int {
    if (LASTFM_API_KEY === '') return 0;
    $st = $pdo->prepare("SELECT artist, title, COUNT(*) n FROM music_plays
                         WHERE played_at >= ? AND played_at < ? AND artist <> '' AND title <> ''
                         GROUP BY artist, title ORDER BY n DESC");
    $st->execute([$anio . '-01-01', ($anio + 1) . '-01-01']);
    $todas = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$a, $t]) $todas[lastfmClaveCancion($a, $t)] = [$a, $t];
    $claves = array_keys($todas);
    $hay = lastfmCacheVarias(array_merge($claves, array_map(fn($k) => 'lastfm_fallo_' . $k, $claves)));
    $pend = array_filter($todas, fn($k) => !isset($hay[$k]) && !isset($hay['lastfm_fallo_' . $k]), ARRAY_FILTER_USE_KEY);
    $pend = array_values(array_slice($pend, 0, $max));
    if (!$pend) return 0;
    return count(array_filter(getLastFmTrackGenresMany($pend, 5, $maxSeg)));
}
