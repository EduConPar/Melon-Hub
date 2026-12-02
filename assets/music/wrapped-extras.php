<?php
/* ──────────────────────────────────────────────────────────────────────
   WRAPPED — diapositivas nuevas (2/12/2026, elegidas de la maqueta
   electron/.e2e/wrapped/ideas-preview.png): tu tribu, alma gemela,
   personalidad, reloj, la obsesión, fan nº 1, antes que nadie y Melon Hub
   en el año.
   Lo usa actionStats (wrapped-api.php) → clave `extras` del JSON; cada
   una es null si no hay datos para enseñarla (el cliente la salta).

   Las que comparan con los demás salen de wr_comunidad(): lo de TODOS
   los usuarios agregado y guardado 30 min en assets/music/cache/
   (gitignored), para no recorrer music_plays entera cada vez que alguien
   abre su Wrapped.

   Artistas: lo que viene de YouTube trae ruido ("Quevedo - Topic",
   "Arctic MonkeysVEVO"); para comparar se limpian (wr_artLimpio) y se
   comparan sin mayúsculas ni tildes (wr_artNorm). Las colaboraciones
   ("A;B") cuentan para cada uno.

   Horas: played_at se guarda con la hora de la BD, que no tiene zona
   fijada; wr_madridSql() la pasa a hora de Madrid (con el horario de
   verano del año) para el reloj, la personalidad y la obsesión.
   ────────────────────────────────────────────────────────────────────── */

const WR_MESES = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];

/* ── Tribus (nombres decididos así, 2/12) ──────────────────────────────
   Cada género (tag de Last.fm o género de Spotify, en minúsculas) va a
   la primera tribu de la lista con una palabra clave que coincida
   exacta; si no, a la primera que la contenga. El orden importa: "latin
   trap" es De Calle antes que Barras, "indie rock" Indie antes que
   Contracultura, "heavy metal" High Voltage. Tu tribu = la que más pesa
   en tus géneros; si ninguna llega al 25%, Shuffle. */
const WR_TRIBUS = [
    'Rumbo a Seúl'       => ['k-pop', 'kpop', 'j-pop', 'jpop', 'korean', 'japanese', 'city pop'],
    'Gamer'              => ['soundtrack', 'video game', 'videogame', 'game', 'anime', 'ost', 'score', 'vocaloid'],
    'De Calle'           => ['reggaeton', 'reguet', 'latin trap', 'trap latino', 'dembow', 'urbano', 'perreo', 'latin urban'],
    'High Voltage'       => ['metal', 'hardcore', 'thrash', 'deathcore'],
    'B-Sides'            => ['80s', '90s', '70s', '60s', 'oldies', 'disco', 'synthpop', 'synth-pop', 'new wave', 'retro'],
    'Pop Star'           => ['pop', 'dance pop', 'electropop', 'latin pop', 'teen pop', 'europop'],
    'Indie de Madrugada' => ['indie', 'alternative', 'alternativo', 'bedroom', 'shoegaze', 'dream pop', 'lo-fi', 'lofi'],
    'Contracultura'      => ['rock', 'punk', 'grunge', 'garage', 'emo'],
    'Barras'             => ['hip hop', 'hip-hop', 'hiphop', 'rap', 'trap', 'drill', 'grime'],
    'After Hours'        => ['electronic', 'electronica', 'electrónica', 'house', 'techno', 'edm', 'dubstep', 'trance', 'dance', 'drum and bass', 'dnb'],
    'Raíz y Guitarra'    => ['flamenco', 'rumba', 'cantautor', 'singer-songwriter', 'folk', 'acoustic', 'copla'],
    'Slow Motion'        => ['r&b', 'rnb', 'soul', 'bolero', 'ballad', 'balada'],
];
const WR_SHUFFLE = 'Shuffle';

function wr_tribuDe(string $tag): ?string {
    $tag = mb_strtolower(trim($tag), 'UTF-8');
    foreach (WR_TRIBUS as $t => $kws) if (in_array($tag, $kws, true)) return $t;
    foreach (WR_TRIBUS as $t => $kws) foreach ($kws as $k) if (mb_strpos($tag, $k) !== false) return $t;
    return null;
}
/* [tribu => peso] (ordenado) a partir de [género => peso]. */
function wr_pesosTribu(array $generos): array {
    $out = [];
    foreach ($generos as $g => $w) { $t = wr_tribuDe((string)$g); if ($t) $out[$t] = ($out[$t] ?? 0) + $w; }
    arsort($out);
    return $out;
}
function wr_tribuGanadora(array $pesos): ?array {
    $tot = array_sum($pesos);
    if (!$tot) return null;
    $t = (string)array_key_first($pesos);
    $pct = (int)round($pesos[$t] / $tot * 100);
    return $pct < 25 ? ['tribu' => WR_SHUFFLE, 'pct' => $pct, 'top' => $t] : ['tribu' => $t, 'pct' => $pct, 'top' => $t];
}

function wr_artLimpio(string $a): string {
    $a = trim(preg_replace('/\s+/u', ' ', $a));
    $a = preg_replace('/\s*-\s*topic$/iu', '', $a);
    $a = preg_replace('/\s*(vevo|official|oficial)$/iu', '', $a);
    return trim($a);
}
function wr_artNorm(string $a): string {
    $a = mb_strtolower(wr_artLimpio($a), 'UTF-8');
    return strtr($a, ['á'=>'a','é'=>'e','í'=>'i','ó'=>'o','ú'=>'u','ü'=>'u','à'=>'a','è'=>'e','ò'=>'o']);
}
/* "A;B" → ['A', 'B'] (limpios). */
function wr_arts(string $artist): array {
    $out = [];
    foreach (explode(';', $artist) as $p) { $p = wr_artLimpio($p); if ($p !== '') $out[] = $p; }
    return $out;
}

/* Expresión SQL con played_at en hora de Madrid. Desfase de la BD con
   UTC (NOW() - UTC_TIMESTAMP()) + 1 h, o 2 h entre el último domingo de
   marzo y el último de octubre (01:00 UTC) del año del Wrapped. */
function wr_madridSql(PDO $pdo, int $year): string {
    static $cache = [];
    if (isset($cache[$year])) return $cache[$year];
    $off = (int)$pdo->query("SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW())")->fetchColumn();
    /* Límites como número AAAAMMDDhhmmss: MySQL los compara igual con un
       DATETIME y no llevan comillas ni ":" dentro del SQL. */
    $ini = gmdate('Ymd010000', strtotime("last sunday of march $year UTC"));
    $fin = gmdate('Ymd010000', strtotime("last sunday of october $year UTC"));
    $utc = "DATE_SUB(played_at, INTERVAL $off SECOND)";
    return $cache[$year] = "DATE_ADD($utc, INTERVAL IF($utc >= $ini AND $utc < $fin, 7200, 3600) SECOND)";
}

function wr_fecha(string $ymd, int $year): string {
    $t = strtotime($ymd);
    $txt = (int)date('j', $t) . ' de ' . WR_MESES[(int)date('n', $t) - 1];
    return (int)date('Y', $t) === $year ? $txt : $txt . ' de ' . date('Y', $t);
}

function wr_foto(string $label): string {
    $img = function_exists('getUserImage') ? (string)getUserImage($label) : '';
    return $img !== '' ? '../' . $img : '';
}

/* ── Lo de todos (caché 30 min) ─────────────────────────────────────
   users[uid]  = [k, l, plays, secs]
   arts[uid]   = [norm => secs]          (año)
   names[norm] = nombre limpio más escuchado
   songs[uid]  = [video_id, …]           (año)
   first[norm] = [[uid, 'Y-m-d H:i:s'], …] por fecha (desde siempre)
   top_song    = la más escuchada de Melon Hub en el año */
function wr_comunidad(PDO $pdo, int $year, bool $all): array {
    $dir = __DIR__ . '/cache';
    $file = $dir . '/wrapped-com-' . ($all ? 'all' : $year) . '.json';
    if (is_file($file) && filemtime($file) > time() - 1800) {
        $d = json_decode((string)@file_get_contents($file), true);
        if (is_array($d)) return $d;
    }
    $w = $all ? '1=1' : 'played_at >= ? AND played_at < ?';
    $p = $all ? [] : [$year . '-01-01', ($year + 1) . '-01-01'];
    $q = function (string $sql, array $params) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($params); return $st->fetchAll(PDO::FETCH_ASSOC); };

    $labels = [];
    foreach ($q("SELECT id, user_key, label FROM usuarios", []) as $r) $labels[(int)$r['id']] = [$r['user_key'], $r['label']];

    $users = [];
    foreach ($q("SELECT user_id, COUNT(*) plays, SUM(IF(duration_s > 0, duration_s, 180)) secs FROM music_plays WHERE $w GROUP BY user_id", $p) as $r) {
        $uid = (int)$r['user_id'];
        if (!isset($labels[$uid])) continue;
        $users[$uid] = ['k' => $labels[$uid][0], 'l' => $labels[$uid][1], 'plays' => (int)$r['plays'], 'secs' => (int)$r['secs']];
    }

    $arts = []; $nameCount = [];
    foreach ($q("SELECT user_id, artist, COUNT(*) plays, SUM(IF(duration_s > 0, duration_s, 180)) secs FROM music_plays WHERE $w AND artist <> '' GROUP BY user_id, artist", $p) as $r) {
        $uid = (int)$r['user_id'];
        if (!isset($users[$uid])) continue;
        foreach (wr_arts((string)$r['artist']) as $a) {
            $n = wr_artNorm($a);
            $arts[$uid][$n] = ($arts[$uid][$n] ?? 0) + (int)$r['secs'];
            $nameCount[$n][$a] = ($nameCount[$n][$a] ?? 0) + (int)$r['plays'];
        }
    }
    $names = [];
    foreach ($nameCount as $n => $c) { arsort($c); $names[$n] = (string)array_key_first($c); }

    $songs = []; $porUsuario = [];
    foreach ($q("SELECT user_id, video_id, MAX(title) title, MAX(artist) artist, COUNT(*) n FROM music_plays WHERE $w GROUP BY user_id, video_id", $p) as $r) {
        $songs[(int)$r['user_id']][] = $r['video_id'];
        if ($r['artist'] !== '') $porUsuario[(int)$r['user_id']][] = [(string)$r['artist'], (string)$r['title'], (int)$r['n']];
    }

    /* Tribu de cada uno con SOLO lo que ya está en la caché de Last.fm
       (lastfm_tags_<md5> de getLastFmTrackGenres, en app_cache): sin
       pedir nada a Last.fm. Quien no tenga sus canciones ahí (no abrió
       su Wrapped ni nadie con su música) se queda sin tribu. Mismas 50
       canciones top que usa actionStats. */
    $tribus = [];
    try {
        $claves = []; $tops = [];
        foreach ($porUsuario as $u => $lista) {
            if (($users[$u]['plays'] ?? 0) < 10) continue;
            usort($lista, fn($a, $b) => $b[2] <=> $a[2]);
            $tops[$u] = array_slice($lista, 0, 50);
            foreach ($tops[$u] as $c) $claves['lastfm_tags_' . md5(mb_strtolower($c[0] . '|' . $c[1]))] = true;
        }
        $tags = [];
        $cp = function_exists('cachePdo') ? cachePdo() : $pdo;
        foreach (array_chunk(array_keys($claves), 500) as $trozo) {
            $st = $cp->prepare("SELECT cache_key, cache_value FROM app_cache WHERE cache_key IN (" . implode(',', array_fill(0, count($trozo), '?')) . ")");
            $st->execute($trozo);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$k, $v]) $tags[$k] = json_decode((string)$v, true) ?: [];
        }
        foreach ($tops as $u => $lista) {
            $gen = [];
            foreach ($lista as $c) foreach ($tags['lastfm_tags_' . md5(mb_strtolower($c[0] . '|' . $c[1]))] ?? [] as $g) $gen[$g] = ($gen[$g] ?? 0) + $c[2];
            $gan = wr_tribuGanadora(wr_pesosTribu($gen));
            if ($gan) $tribus[$u] = $gan['tribu'];
        }
    } catch (Throwable $e) { error_log('[wrapped] tribus: ' . $e->getMessage()); }

    $first = [];
    foreach ($q("SELECT user_id, artist, MIN(played_at) f FROM music_plays WHERE artist <> '' GROUP BY user_id, artist", []) as $r) {
        $uid = (int)$r['user_id'];
        if (!isset($labels[$uid])) continue;
        foreach (wr_arts((string)$r['artist']) as $a) {
            $n = wr_artNorm($a);
            if (!isset($first[$n][$uid]) || $r['f'] < $first[$n][$uid]) $first[$n][$uid] = $r['f'];
        }
    }
    foreach ($first as $n => $m) {
        asort($m);
        $first[$n] = [];
        foreach ($m as $uid => $f) $first[$n][] = [$uid, $f];
    }

    $top = $q("SELECT video_id, MAX(title) title, MAX(artist) artist, COUNT(*) plays FROM music_plays WHERE $w GROUP BY video_id ORDER BY plays DESC, video_id LIMIT 1", $p);

    $d = ['users' => $users, 'arts' => $arts, 'names' => $names, 'songs' => $songs, 'first' => $first, 'tribus' => $tribus,
          'top_song' => $top ? ['video_id' => $top[0]['video_id'], 'title' => $top[0]['title'], 'artist' => wr_artLimpio((string)$top[0]['artist']), 'plays' => (int)$top[0]['plays']] : null];
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmp = $file . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode($d, JSON_UNESCAPED_UNICODE)) !== false) @rename($tmp, $file);
    /* json_encode convierte las claves numéricas en texto: igual que al leer. */
    return json_decode(json_encode($d), true);
}

/* ── Las diapositivas de un usuario ── */
/* $generos / $genCanciones: los de actionStats (género => peso y género =>
   canciones), para la tribu propia. */
function wr_extras(PDO $pdo, int $uid, int $year, bool $all, array $generos = [], array $genCanciones = []): array {
    $com   = wr_comunidad($pdo, $year, $all);
    $users = $com['users'];
    $arts  = $com['arts'];
    $names = $com['names'];
    $me    = $users[$uid] ?? null;
    $out   = ['tribu' => null, 'alma' => null, 'personalidad' => null, 'reloj' => null, 'obsesion' => null,
              'fan' => null, 'pionero' => null, 'comunidad' => null];
    if (!$me) return $out;
    $mine = $arts[$uid] ?? [];
    $nombre = fn(string $n) => $names[$n] ?? $n;
    $persona = fn($id) => ['user_key' => $users[$id]['k'] ?? '', 'label' => $users[$id]['l'] ?? '', 'image_url' => wr_foto((string)($users[$id]['l'] ?? ''))];

    $w = 'user_id = ?' . ($all ? '' : ' AND played_at >= ? AND played_at < ?');
    $p = $all ? [$uid] : [$uid, $year . '-01-01', ($year + 1) . '-01-01'];
    $q = function (string $sql, array $params) use ($pdo) { $st = $pdo->prepare($sql); $st->execute($params); return $st->fetchAll(PDO::FETCH_ASSOC); };

    /* Mis canciones (para la música de cada slide). */
    $misCanciones = $q("SELECT video_id, MAX(title) title, MAX(artist) artist, COUNT(*) plays FROM music_plays WHERE $w GROUP BY video_id ORDER BY plays DESC, video_id LIMIT 400", $p);
    $cancion = fn(array $r) => ['video_id' => $r['video_id'], 'title' => $r['title'], 'artist' => $r['artist']];
    $cancionDe = function (string $norm) use ($misCanciones, $cancion) {
        foreach ($misCanciones as $r) foreach (wr_arts((string)$r['artist']) as $a) if (wr_artNorm($a) === $norm) return $cancion($r);
        return null;
    };

    /* Oyentes por artista (para fan, nicho y Melon Hub). */
    $oyentes = []; $secsArt = [];
    foreach ($arts as $u => $m) foreach ($m as $n => $s) { $oyentes[$n][$u] = $s; $secsArt[$n] = ($secsArt[$n] ?? 0) + $s; }

    /* 2. Tu tribu: la mía con mis géneros completos; los demás de la
       caché (wr_comunidad). Subtítulo con los dos géneros que más pesan
       dentro de la tribu (en Shuffle, los dos que más pesan en total). */
    $gan = wr_tribuGanadora(wr_pesosTribu($generos));
    if ($gan) {
        $dentro = [];
        foreach ($generos as $g => $peso) if ($gan['tribu'] === WR_SHUFFLE || wr_tribuDe((string)$g) === $gan['tribu']) $dentro[$g] = $peso;
        arsort($dentro);
        $top2 = array_slice(array_keys($dentro), 0, 2);
        $tot = array_sum(array_filter($generos, fn($peso, $g) => wr_tribuDe((string)$g) !== null, ARRAY_FILTER_USE_BOTH)) ?: 1;
        $pct = $gan['tribu'] === WR_SHUFFLE ? 0 : (int)round(array_sum($dentro) / $tot * 100);
        $miembros = [];
        $poblacion = [];
        foreach ($com['tribus'] ?? [] as $u => $t) {
            if ((int)$u === $uid) continue;
            $poblacion[$t] = ($poblacion[$t] ?? 0) + 1;
            if ($t === $gan['tribu']) $miembros[] = (int)$u;
        }
        usort($miembros, fn($a, $b) => ($users[$b]['secs'] ?? 0) <=> ($users[$a]['secs'] ?? 0));
        unset($poblacion[$gan['tribu']]);
        arsort($poblacion);
        $cancionT = null;
        foreach ($top2 as $g) if (!empty($genCanciones[$g][0]['video_id'])) { $cancionT = $genCanciones[$g][0]; break; }
        $out['tribu'] = [
            'tribu'    => $gan['tribu'],
            'pct'      => $pct,
            'generos'  => array_map(fn($g) => mb_strtolower((string)$g, 'UTF-8'), $top2),
            'miembros' => array_map($persona, array_slice($miembros, 0, 5)),
            'mas'      => max(0, count($miembros) - 5),
            'otras'    => array_slice(array_keys($poblacion), 0, 4),
            'song'     => $cancionT ? ['video_id' => $cancionT['video_id'], 'title' => $cancionT['title'], 'artist' => $cancionT['artist'] ?? ''] : null,
        ];
    }

    /* 1. Alma gemela: coseno entre los vectores de artistas (raíz de los
       segundos, para que un artista machacado no lo decida todo) con
       quien tenga al menos 10 escuchas. */
    $vec = function (array $m) { $v = []; foreach ($m as $n => $s) $v[$n] = sqrt($s); return $v; };
    $vm = $vec($mine);
    $nm = sqrt(array_sum(array_map(fn($x) => $x * $x, $vm))) ?: 1;
    $best = null;
    foreach ($arts as $u => $m) {
        $u = (int)$u;
        if ($u === $uid || ($users[$u]['plays'] ?? 0) < 10) continue;
        $vo = $vec($m);
        $no = sqrt(array_sum(array_map(fn($x) => $x * $x, $vo))) ?: 1;
        $dot = 0; $comunes = [];
        foreach ($vm as $n => $x) if (isset($vo[$n])) { $dot += $x * $vo[$n]; $comunes[$n] = min($x / $nm, $vo[$n] / $no); }
        $cos = $dot / ($nm * $no);
        if ($cos > 0 && (!$best || $cos > $best['cos'])) $best = ['u' => $u, 'cos' => $cos, 'comunes' => $comunes];
    }
    if ($best && count($me) && ($me['plays'] ?? 0) >= 10) {
        arsort($best['comunes']);
        $susCanciones = array_flip($com['songs'][$best['u']] ?? []);
        $comunesC = array_values(array_filter($misCanciones, fn($r) => isset($susCanciones[$r['video_id']])));
        $out['alma'] = $persona($best['u']) + [
            'pct'       => max(1, (int)round($best['cos'] * 100)),
            'artistas'  => array_map($nombre, array_slice(array_keys($best['comunes']), 0, 3)),
            'canciones' => count($comunesC),
            'song'      => $comunesC ? $cancion($comunesC[0]) : null,
        ];
    }

    /* Horas (Madrid): minutos por hora del día. */
    $hora = wr_madridSql($pdo, $year);
    $porHora = array_fill(0, 24, 0);
    foreach ($q("SELECT HOUR($hora) h, SUM(IF(duration_s > 0, duration_s, 180)) secs FROM music_plays WHERE $w GROUP BY h", $p) as $r) {
        $porHora[(int)$r['h']] = (int)$r['secs'];
    }
    $totH = array_sum($porHora) ?: 1;
    $noche = 0; $manana = 0;
    foreach ($porHora as $h => $s) { if ($h >= 21 || $h < 6) $noche += $s; elseif ($h < 12) $manana += $s; }

    /* 4. Reloj. */
    if ($me['plays'] >= 20) {
        $pico = array_keys($porHora, max($porHora))[0];
        $out['reloj'] = ['minutos' => array_map(fn($s) => (int)round($s / 60), $porHora), 'pico' => $pico,
                         'noche_pct' => (int)round($noche / $totH * 100)];
    }

    /* 3. Personalidad: cuatro ejes de 0 (polo izquierdo) a 100 (derecho). */
    if ($me['plays'] >= 20) {
        $ordenados = $mine; arsort($ordenados);
        $totA = array_sum($mine) ?: 1;
        $top5 = array_sum(array_slice($ordenados, 0, 5)) / $totA;
        $distintas = count($misCanciones) ?: 1;
        $conPlays = count(array_filter($users, fn($x) => $x['plays'] >= 10));
        $minOy = $conPlays >= 5 ? 3 : 2;
        $popular = 0;
        foreach ($mine as $n => $s) if (count($oyentes[$n] ?? []) >= $minOy) $popular += $s;
        $c = fn($v) => (int)max(0, min(100, round($v)));
        $ejes = [
            ['izq' => 'fiel',       'der' => 'explorador', 'v' => $c((1 - $top5) * 100)],
            ['izq' => 'madrugador', 'der' => 'buho',       'v' => $c(50 + ($noche - $manana) / $totH * 100)],
            ['izq' => 'variado',    'der' => 'repetidor',  'v' => $c(($me['plays'] / $distintas - 1) / 4 * 100)],
            ['izq' => 'mainstream', 'der' => 'nicho',      'v' => $c((1 - $popular / $totA) * 100)],
        ];
        $out['personalidad'] = ['ejes' => $ejes];
    }

    /* 5. La obsesión: el día con más escuchas de una misma canción (3 o más). */
    $ob = $q("SELECT DATE($hora) d, video_id, MAX(title) title, MAX(artist) artist, COUNT(*) n, SUM(IF(duration_s > 0, duration_s, 180)) secs
              FROM music_plays WHERE $w GROUP BY d, video_id HAVING n >= 3 ORDER BY n DESC, secs DESC, d LIMIT 1", $p);
    if ($ob) {
        $out['obsesion'] = ['fecha' => wr_fecha($ob[0]['d'], $year), 'veces' => (int)$ob[0]['n'], 'minutos' => (int)round($ob[0]['secs'] / 60),
                            'song' => ['video_id' => $ob[0]['video_id'], 'title' => $ob[0]['title'], 'artist' => wr_artLimpio((string)$ob[0]['artist'])]];
    }

    /* 6. Fan nº 1: entre mis 15 artistas con más minutos, el puesto entre
       sus oyentes (2 o más). Mejor uno donde voy primero y con más gente. */
    $misTop = $mine; arsort($misTop);
    $cands = [];
    foreach (array_slice($misTop, 0, 15, true) as $n => $s) {
        $oy = $oyentes[$n] ?? [];
        if (count($oy) < 2) continue;
        arsort($oy);
        $puesto = array_search($uid, array_map('intval', array_keys($oy)), true) + 1;
        $cands[] = ['n' => $n, 'puesto' => $puesto, 'oyentes' => count($oy), 'secs' => $s, 'pct' => (int)round($s / ($secsArt[$n] ?: 1) * 100)];
    }
    usort($cands, fn($a, $b) => [$a['puesto'], -$a['oyentes'], -$a['secs']] <=> [$b['puesto'], -$b['oyentes'], -$b['secs']]);
    if ($cands) {
        $f = $cands[0];
        $tambien = array_map(fn($x) => $nombre($x['n']), array_slice(array_values(array_filter(array_slice($cands, 1), fn($x) => $x['puesto'] === 1)), 0, 2));
        $out['fan'] = ['artista' => $nombre($f['n']), 'puesto' => $f['puesto'], 'oyentes' => $f['oyentes'],
                       'minutos' => (int)round($f['secs'] / 60), 'pct' => $f['pct'], 'tambien' => $f['puesto'] === 1 ? $tambien : [],
                       'song' => $cancionDe($f['n'])];
    }

    /* 7. Antes que nadie: de lo que he escuchado este año, el artista que
       puse yo primero de todo Melon Hub (desde siempre) y al que más
       gente llegó después. */
    $pi = null;
    foreach ($mine as $n => $s) {
        $lista = $com['first'][$n] ?? [];
        if (count($lista) < 2 || (int)$lista[0][0] !== $uid) continue;
        if (!$pi || count($lista) > count($pi['lista']) || (count($lista) === count($pi['lista']) && $lista[0][1] < $pi['lista'][0][1])) $pi = ['n' => $n, 'lista' => $lista];
    }
    if ($pi) {
        $despues = array_slice($pi['lista'], 1);
        $out['pionero'] = ['artista' => $nombre($pi['n']), 'fecha' => wr_fecha(substr($pi['lista'][0][1], 0, 10), $year),
                           'despues' => count($despues),
                           'gente' => array_map(fn($x) => $persona((int)$x[0]), array_slice($despues, 0, 4)),
                           'song' => $cancionDe($pi['n'])];
    }

    /* 8. Melon Hub en el año. */
    $conMusica = array_filter($users, fn($x) => $x['plays'] > 0);
    if (count($conMusica) >= 2) {
        $total = array_sum(array_column($conMusica, 'secs')) ?: 1;
        $porSecs = array_column($conMusica, 'secs');
        rsort($porSecs);
        arsort($secsArt);
        $out['comunidad'] = [
            'minutos'  => (int)round($total / 60),
            'cancion'  => $com['top_song'],
            'artista'  => $secsArt ? $nombre((string)array_key_first($secsArt)) : '',
            'pct'      => max(0, (int)round($me['secs'] / $total * 100)),
            'puesto'   => array_search($me['secs'], $porSecs, true) + 1,
            'usuarios' => count($conMusica),
        ];
    }
    return $out;
}
