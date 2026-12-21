<?php
/**
 * apps/devstats.php
 * Estadísticas de Melon Hub, solo para quien tiene la tag dev
 * (usuarios.es_dev, assets/php/dev-acceso.php). Está en main y en dev.
 *
 * Lee la BD del propio sitio. Si en el .env están las credenciales de
 * la otra (STATS_OTRA_DB_HOST / _NAME / _USER / _PASS y, opcional,
 * STATS_OTRA_NOMBRE), sale un selector para ver main o dev desde aquí;
 * si apuntan a la misma BD, no (main y dev compartirían los datos).
 *
 * Todo se pinta en el servidor: una carga de página = un puñado de
 * consultas, y nada se pide solo cada pocos segundos.
 */

@ini_set('display_errors', '0');
session_start();
require_once __DIR__ . '/../assets/config.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../assets/themes/theme-helpers.php';
require_once __DIR__ . '/../assets/dev-build.php';
require_once __DIR__ . '/../assets/php/dev-acceso.php';
require_once __DIR__ . '/../assets/stats/comun.php';
require_once __DIR__ . '/../assets/encuestas/encuestas.php';

if (empty($_SESSION['user']) || !isset($loginUsers[$_SESSION['user']])) {
    header('Location: ../index.php'); exit;
}
$userKey   = $_SESSION['user'];
$userLabel = $loginUsers[$userKey]['label'];
if (melon_esDev($pdo, $userKey) !== true) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Esta página es solo para devs.';
    exit;
}

/* ── Fuentes de datos: esta BD y, si está configurada, la otra ───────── */
$esteNombre = (defined('MELON_DEV_BUILD') && MELON_DEV_BUILD) ? 'Dev' : 'Main';
$fuentes = ['esta' => ['nombre' => $esteNombre, 'pdo' => $pdo]];
$otraHost = (string)env('STATS_OTRA_DB_HOST', '');
$otraName = (string)env('STATS_OTRA_DB_NAME', '');
if ($otraHost !== '' && $otraName !== '' && !($otraName === DB_NAME && $otraHost === DB_HOST)) {
    $fuentes['otra'] = [
        'nombre' => (string)env('STATS_OTRA_NOMBRE', $esteNombre === 'Dev' ? 'Main' : 'Dev'),
        'pdo'    => null,
    ];
}
$fuenteSel = (isset($_GET['bd']) && isset($fuentes[$_GET['bd']])) ? $_GET['bd'] : 'esta';
$errorFuente = '';
if ($fuenteSel === 'otra') {
    try {
        $fuentes['otra']['pdo'] = new PDO(
            'mysql:host=' . $otraHost . ';dbname=' . $otraName . ';charset=utf8mb4',
            (string)env('STATS_OTRA_DB_USER', ''), (string)env('STATS_OTRA_DB_PASS', ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Throwable $e) {
        error_log('[devstats] otra BD: ' . $e->getMessage());
        $errorFuente = 'No se puede conectar con la BD de ' . $fuentes['otra']['nombre'] . '. Se muestra la de ' . $esteNombre . '.';
        $fuenteSel = 'esta';
    }
}
$db = $fuentes[$fuenteSel]['pdo'];
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
try { melon_devEsquema($db); } catch (Throwable $_) {}
try { melon_usoEsquema($db); } catch (Throwable $_) {}
try { enc_esquema($db); } catch (Throwable $_) {}

/* ── Dar o quitar la tag dev (POST, con token de la sesión) ──────────── */
if (empty($_SESSION['devstats_csrf'])) $_SESSION['devstats_csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['devstats_csrf'];
$aviso = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'tag-dev') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $aviso = 'La página había caducado: vuelve a intentarlo.';
    } else {
        $uid = (int)($_POST['uid'] ?? 0);
        $val = ((string)($_POST['valor'] ?? '') === '1') ? 1 : 0;
        try {
            /* Que no se quede nadie con la tag (nadie podría volver a
               entrar en dev ni aquí para darla). */
            $quedan = (int)$db->query("SELECT COUNT(*) FROM usuarios WHERE es_dev = 1")->fetchColumn();
            $loTiene = (int)$db->query("SELECT es_dev FROM usuarios WHERE id = " . $uid)->fetchColumn();
            if (!$val && $loTiene && $quedan <= 1) {
                $aviso = 'No se puede quitar la tag al último dev.';
            } else {
                $db->prepare("UPDATE usuarios SET es_dev = ? WHERE id = ?")->execute([$val, $uid]);
                $aviso = $val ? 'Tag dev dada.' : 'Tag dev quitada (tarda hasta 5 min en echarle de dev).';
            }
        } catch (Throwable $e) {
            error_log('[devstats] tag: ' . $e->getMessage());
            $aviso = 'No se ha podido guardar.';
        }
    }
    $_SESSION['devstats_aviso'] = $aviso;
    header('Location: devstats.php?' . http_build_query(['bd' => $fuenteSel, 'dias' => (int)($_GET['dias'] ?? 30)]) . '#usuarios');
    exit;
}
/* ── Encuestas: normal / shadow ban (le salen menos) / bloqueado ─────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'encuesta-modo') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $aviso = 'La página había caducado: vuelve a intentarlo.';
    } else {
        $modo = (string)($_POST['modo'] ?? '');
        try {
            $st = $db->prepare("SELECT id FROM usuarios WHERE user_key = ? OR CONCAT('user', id) = ? LIMIT 1");
            $st->execute([$userKey, $userKey]);
            enc_ponerModo($db, (int)($_POST['uid'] ?? 0), $modo, (int)$st->fetchColumn());
            $aviso = ['normal' => 'Encuestas: vuelve a normal.', 'shadow' => 'Encuestas: shadow ban puesto (le saldrán menos).',
                      'bloqueado' => 'Encuestas: bloqueado (no le saldrá ninguna).'][$modo] ?? 'Nada que cambiar.';
        } catch (Throwable $e) {
            error_log('[devstats] encuesta-modo: ' . $e->getMessage());
            $aviso = 'No se ha podido guardar.';
        }
    }
    $_SESSION['devstats_aviso'] = $aviso;
    header('Location: devstats.php?' . http_build_query(['bd' => $fuenteSel, 'dias' => (int)($_GET['dias'] ?? 30)]) . '#encuestas');
    exit;
}
if (!empty($_SESSION['devstats_aviso'])) { $aviso = $_SESSION['devstats_aviso']; unset($_SESSION['devstats_aviso']); }

/* ── Rango: el elegido y el de antes, de la misma longitud (para las
   flechas de "sube / baja respecto al periodo anterior") ─────────────── */
$RANGOS = [1 => 'Hoy', 7 => '7 días', 30 => '30 días', 90 => '90 días', 365 => '1 año'];
$dias = (int)($_GET['dias'] ?? 30);
if (!isset($RANGOS[$dias])) $dias = 30;
$desde    = date('Y-m-d', strtotime('-' . ($dias - 1) . ' days'));   /* incluido */
$hasta    = date('Y-m-d', strtotime('+1 day'));                       /* excluido */
$desdeAnt = date('Y-m-d', strtotime($desde . ' -' . $dias . ' days'));
$desdeMs    = strtotime($desde) * 1000;
$hastaMs    = strtotime($hasta) * 1000;
$desdeAntMs = strtotime($desdeAnt) * 1000;
$ANTES = [1 => 'ayer', 7 => 'los 7 días anteriores', 30 => 'los 30 días anteriores', 90 => 'los 90 días anteriores', 365 => 'el año anterior'][$dias];

/* ── Consultas: si una tabla no existe en esta BD, null ("sin datos") ── */
function q(PDO $db, string $sql, array $p = []): ?array {
    try { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); }
    catch (Throwable $e) {
        /* Falta la tabla o la columna (el ajedrez no está en main, etc.):
           es lo esperado, no se llena el log en cada carga. */
        if (!($e instanceof PDOException) || !in_array((string)$e->getCode(), ['42S02', '42S22'], true)) error_log('[devstats] ' . $e->getMessage());
        return null;
    }
}
function q1(PDO $db, string $sql, array $p = []) {
    $r = q($db, $sql, $p);
    return ($r && $r[0]) ? reset($r[0]) : null;
}
/* La misma cifra en el periodo elegido y en el anterior: el SQL lleva
   "<columna> >= ? AND <columna> < ?" (en ms si $ms). Devuelve [ahora, antes]. */
function dos(PDO $db, string $sql, bool $ms = false): array {
    global $desde, $hasta, $desdeAnt, $desdeMs, $hastaMs, $desdeAntMs;
    return [q1($db, $sql, $ms ? [$desdeMs, $hastaMs] : [$desde, $hasta]),
            q1($db, $sql, $ms ? [$desdeAntMs, $desdeMs] : [$desdeAnt, $desde])];
}
/* Filas [clave => valor] (la primera columna es la clave). */
function mapa(?array $filas): array {
    $out = [];
    foreach ($filas ?? [] as $r) { $v = array_values($r); $out[$v[0]] = $v[1]; }
    return $out;
}
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function num($n): string { return $n === null ? '—' : number_format((float)$n, 0, ',', '.'); }
function dec($n, int $d = 1): string { return $n === null ? '—' : number_format((float)$n, $d, ',', '.'); }
function dur($s): string {
    if ($s === null) return '—';
    $s = (int)round($s);
    if ($s < 60) return $s . ' s';
    if ($s < 3600) return floor($s / 60) . ' min';
    $h = floor($s / 3600); $m = floor(($s % 3600) / 60);
    return num($h) . ' h' . ($m ? ' ' . $m . ' min' : '');
}
function hace(?string $f): string {
    if (!$f) return 'nunca';
    $d = time() - strtotime($f);
    if ($d < 120) return 'ahora';
    if ($d < 3600) return 'hace ' . floor($d / 60) . ' min';
    if ($d < 86400) return 'hace ' . floor($d / 3600) . ' h';
    return 'hace ' . floor($d / 86400) . ' d';
}
/* Serie diaria [fecha => valor] con los días vacíos a 0. */
function serie(?array $filas, string $desde, int $dias): array {
    $out = [];
    for ($i = 0; $i < $dias; $i++) $out[date('Y-m-d', strtotime($desde . ' +' . $i . ' days'))] = 0;
    foreach ($filas ?? [] as $r) if (isset($out[$r['d']])) $out[$r['d']] = (int)$r['n'];
    return $out;
}

/* ── Resumen ─────────────────────────────────────────────────────────── */
$totalUsuarios = q1($db, "SELECT COUNT(*) FROM usuarios");
[$nuevos, $nuevosAnt] = dos($db, "SELECT COUNT(*) FROM usuarios WHERE created_at >= ? AND created_at < ?");
$enLinea       = q1($db, "SELECT COUNT(*) FROM user_presence WHERE last_at >= NOW() - INTERVAL 2 MINUTE");
$act1          = q1($db, "SELECT COUNT(*) FROM user_presence WHERE last_at >= CURDATE()");
$act7          = q1($db, "SELECT COUNT(*) FROM user_presence WHERE last_at >= NOW() - INTERVAL 7 DAY");
$act30         = q1($db, "SELECT COUNT(*) FROM user_presence WHERE last_at >= NOW() - INTERVAL 30 DAY");
$dormidos      = ($totalUsuarios !== null && $act30 !== null) ? $totalUsuarios - $act30 : null;
/* Usuarios activos medios al día (con uso medido) / activos del mes:
   cuánto vuelve la gente (100 % = todos entran todos los días). */
$serieAltas    = serie(q($db, "SELECT DATE(created_at) d, COUNT(*) n FROM usuarios WHERE created_at >= ? GROUP BY DATE(created_at)", [$desde]), $desde, $dias);
$serieActivos  = serie(q($db, "SELECT dia d, COUNT(DISTINCT user_id) n FROM uso_horas WHERE dia >= ? GROUP BY dia", [$desde]), $desde, $dias);
[$activosPer, $activosPerAnt] = dos($db, "SELECT COUNT(DISTINCT user_id) FROM uso_horas WHERE dia >= ? AND dia < ?");
$mediaDiaActivos = array_sum($serieActivos) / max(1, $dias);
$fidelidad     = $activosPer ? $mediaDiaActivos / $activosPer * 100 : null;
$primerDiaUso  = q1($db, "SELECT MIN(dia) FROM uso_horas");
/* Tiempo en apps por día, en minutos (uso_horas: todo lo medido). */
$serieTiempo   = serie(q($db, "SELECT dia d, ROUND(SUM(segundos) / 60) n FROM uso_horas WHERE dia >= ? GROUP BY dia", [$desde]), $desde, $dias);

/* ── Música ──────────────────────────────────────────────────────────── */
[$escuchas, $escuchasAnt]       = dos($db, "SELECT COUNT(*) FROM music_plays WHERE played_at >= ? AND played_at < ?");
[$segMusica, $segMusicaAnt]     = dos($db, "SELECT COALESCE(SUM(duration_s),0) FROM music_plays WHERE played_at >= ? AND played_at < ?");
[$oyentes, $oyentesAnt]         = dos($db, "SELECT COUNT(DISTINCT user_id) FROM music_plays WHERE played_at >= ? AND played_at < ?");
$cancionesDist = q1($db, "SELECT COUNT(DISTINCT video_id) FROM music_plays WHERE played_at >= ?", [$desde]);
$artistasDist  = q1($db, "SELECT COUNT(DISTINCT artist) FROM music_plays WHERE played_at >= ? AND artist <> ''", [$desde]);
/* Escuchas sin duración (el reproductor no llegó a mandarla): no suman tiempo. */
$sinDuracion   = q1($db, "SELECT COUNT(*) FROM music_plays WHERE played_at >= ? AND duration_s <= 0", [$desde]);
$conDuracion   = ($escuchas !== null && $sinDuracion !== null) ? $escuchas - $sinDuracion : null;
$serieMinMusica = serie(q($db, "SELECT DATE(played_at) d, ROUND(SUM(duration_s) / 60) n FROM music_plays WHERE played_at >= ? GROUP BY DATE(played_at)", [$desde]), $desde, $dias);
$serieEscuchas  = serie(q($db, "SELECT DATE(played_at) d, COUNT(*) n FROM music_plays WHERE played_at >= ? GROUP BY DATE(played_at)", [$desde]), $desde, $dias);
$serieOyentes   = serie(q($db, "SELECT DATE(played_at) d, COUNT(DISTINCT user_id) n FROM music_plays WHERE played_at >= ? GROUP BY DATE(played_at)", [$desde]), $desde, $dias);
$topCanciones  = q($db, "SELECT MAX(title) title, MAX(artist) artist, COUNT(*) n, COUNT(DISTINCT user_id) u, COALESCE(SUM(duration_s),0) s
                         FROM music_plays WHERE played_at >= ? GROUP BY video_id ORDER BY n DESC LIMIT 15", [$desde]) ?? [];
$topArtistas   = q($db, "SELECT artist, COUNT(*) n, COUNT(DISTINCT user_id) u, COALESCE(SUM(duration_s),0) s FROM music_plays
                         WHERE played_at >= ? AND artist <> '' GROUP BY artist ORDER BY s DESC LIMIT 15", [$desde]) ?? [];
$topOyentes    = q($db, "SELECT u.label, COUNT(*) n, COALESCE(SUM(m.duration_s),0) s, COUNT(DISTINCT m.video_id) c FROM music_plays m
                         JOIN usuarios u ON u.id = m.user_id WHERE m.played_at >= ? GROUP BY m.user_id, u.label ORDER BY s DESC LIMIT 12", [$desde]) ?? [];
$topAlbumes    = q($db, "SELECT album_title, MAX(artist) artist, COUNT(*) n, COUNT(DISTINCT user_id) u FROM music_album_actions
                         WHERE played_at >= ? AND action_type = 'play' GROUP BY album_title ORDER BY n DESC LIMIT 10", [$desde]) ?? [];
$calorMusica = array_fill(0, 7, array_fill(0, 24, 0));
foreach (q($db, "SELECT WEEKDAY(played_at) wd, HOUR(played_at) h, SUM(duration_s) s FROM music_plays WHERE played_at >= ? GROUP BY wd, h", [$desde]) ?? [] as $r) {
    $calorMusica[(int)$r['wd']][(int)$r['h']] = (int)$r['s'];
}

/* ── Apps ────────────────────────────────────────────────────────────── */
$apps = q($db, "SELECT app, SUM(segundos) s, SUM(aperturas) n, COUNT(DISTINCT user_id) u, COUNT(DISTINCT user_id, dia) ud
                FROM uso_apps WHERE dia >= ? GROUP BY app ORDER BY s DESC", [$desde]) ?? [];
$tiempoApps = 0; foreach ($apps as $a) if ($a['app'] !== '_inicio') $tiempoApps += (int)$a['s'];
[$tiempoTotal, $tiempoTotalAnt] = dos($db, "SELECT COALESCE(SUM(segundos),0) FROM uso_horas WHERE dia >= ? AND dia < ?");
$plataformas = q($db, "SELECT plataforma, SUM(segundos) s, COUNT(DISTINCT user_id) u FROM uso_apps WHERE dia >= ? GROUP BY plataforma ORDER BY s DESC", [$desde]) ?? [];
$calor = array_fill(0, 7, array_fill(0, 24, 0));
foreach (q($db, "SELECT WEEKDAY(dia) wd, hora, SUM(segundos) s FROM uso_horas WHERE dia >= ? GROUP BY wd, hora", [$desde]) ?? [] as $r) {
    $calor[(int)$r['wd']][(int)$r['hora']] = (int)$r['s'];
}

/* ── Juegos ──────────────────────────────────────────────────────────── */
$wd = q($db, "SELECT COUNT(*) jugadas, SUM(terminado) terminadas, SUM(acertado) acertadas,
                     AVG(CASE WHEN acertado = 1 THEN JSON_LENGTH(intentos) END) media_intentos,
                     COUNT(DISTINCT user_id) jugadores, COALESCE(SUM(puntos),0) puntos
              FROM wordelon_partidas WHERE dia >= ?", [$desde]);
$wd = $wd[0] ?? null;
/* Con cuántos intentos se acierta (1 a 6). */
$wdIntentos = mapa(q($db, "SELECT JSON_LENGTH(intentos) k, COUNT(*) n FROM wordelon_partidas WHERE dia >= ? AND acertado = 1 GROUP BY k ORDER BY k", [$desde]));
$bm = q($db, "SELECT modo, COUNT(*) n, SUM(estado = 'ganada') g, SUM(estado = 'perdida') p, COUNT(DISTINCT user_id) u,
                     MIN(CASE WHEN estado = 'ganada' THEN ms END) mejor, AVG(CASE WHEN estado = 'ganada' THEN ms END) media,
                     MAX(CASE WHEN estado = 'ganada' THEN ronda END) ronda, COALESCE(SUM(puntos + bonus),0) puntos
              FROM bm_partidas WHERE inicio_ms >= ? GROUP BY modo", [$desdeMs]);
$ajz = q($db, "SELECT COUNT(*) n, SUM(estado = 'terminada') t, SUM(torneo_id IS NOT NULL) tor FROM ajz_partidas WHERE creada >= ?", [$desdeMs]);
$ajz = $ajz[0] ?? null;
$ajzJugadores = q1($db, "SELECT COUNT(DISTINCT j) FROM (SELECT blanco_id j FROM ajz_partidas WHERE creada >= ?
                         UNION SELECT negro_id FROM ajz_partidas WHERE creada >= ?) x", [$desdeMs, $desdeMs]);
/* Cada juego por su lado y se suman: con un UNION, la falta de una
   tabla (el ajedrez en main) dejaba la gráfica entera vacía. */
$serieJuegos = serie([], $desde, $dias);
$partidas = 0; $partidasAnt = 0;
foreach ([
    ["SELECT dia d, COUNT(*) n FROM wordelon_partidas WHERE dia >= ? GROUP BY dia", $desde,
     "SELECT COUNT(*) FROM wordelon_partidas WHERE dia >= ? AND dia < ?", false],
    ["SELECT DATE(FROM_UNIXTIME(inicio_ms/1000)) d, COUNT(*) n FROM bm_partidas WHERE inicio_ms >= ? GROUP BY d", $desdeMs,
     "SELECT COUNT(*) FROM bm_partidas WHERE inicio_ms >= ? AND inicio_ms < ?", true],
    ["SELECT DATE(FROM_UNIXTIME(creada/1000)) d, COUNT(*) n FROM ajz_partidas WHERE creada >= ? GROUP BY d", $desdeMs,
     "SELECT COUNT(*) FROM ajz_partidas WHERE creada >= ? AND creada < ?", true],
] as [$sql, $p, $sqlTot, $ms]) {
    foreach (serie(q($db, $sql, [$p]), $desde, $dias) as $d => $n) $serieJuegos[$d] += $n;
    [$a, $b] = dos($db, $sqlTot, $ms);
    $partidas += (int)$a; $partidasAnt += (int)$b;
}
/* Quién más gana (Wordelon acertado + Buscaminas ganada). */
$ganadas = [];
foreach ([
    ["SELECT user_id, COUNT(*) FROM wordelon_partidas WHERE dia >= ? AND acertado = 1 GROUP BY user_id", $desde],
    ["SELECT user_id, COUNT(*) FROM bm_partidas WHERE inicio_ms >= ? AND estado = 'ganada' GROUP BY user_id", $desdeMs],
] as [$sql, $p]) foreach (mapa(q($db, $sql, [$p])) as $u => $n) $ganadas[$u] = ($ganadas[$u] ?? 0) + (int)$n;
arsort($ganadas);
$ganadas = array_slice($ganadas, 0, 10, true);
$MODOS_BM = ['dia' => 'Del día', 'inf' => 'Infinito'];

/* ── Tienda y social ─────────────────────────────────────────────────── */
[$gasto, $gastoAnt]     = dos($db, "SELECT COALESCE(SUM(precio),0) FROM tienda_gastos WHERE creado_en >= ? AND creado_en < ?");
[$compras, $comprasAnt] = dos($db, "SELECT COUNT(*) FROM tienda_gastos WHERE creado_en >= ? AND creado_en < ?");
$compradores = q1($db, "SELECT COUNT(DISTINCT user_id) FROM tienda_gastos WHERE creado_en >= ?", [$desde]);
$topItems    = q($db, "SELECT COALESCE(NULLIF(i.nombre, ''), i.slug, CONCAT('#', g.item_id)) item, COUNT(*) n, SUM(g.precio) p
                       FROM tienda_gastos g LEFT JOIN tienda_items i ON i.id = g.item_id
                       WHERE g.creado_en >= ? GROUP BY g.item_id ORDER BY n DESC LIMIT 10", [$desde]) ?? [];
$gastoCat    = mapa(q($db, "SELECT COALESCE(i.categoria, '?') c, SUM(g.precio) p FROM tienda_gastos g LEFT JOIN tienda_items i ON i.id = g.item_id
                            WHERE g.creado_en >= ? GROUP BY c ORDER BY p DESC", [$desde]));
$regalos     = q1($db, "SELECT COUNT(*) FROM tienda_regalos WHERE creado_en >= ?", [$desde]);
$circulacion = q1($db, "SELECT COALESCE(SUM(autismo),0) FROM usuarios");
$topSaldos   = q($db, "SELECT label, autismo n FROM usuarios ORDER BY autismo DESC LIMIT 8") ?? [];
$amistades   = q1($db, "SELECT COUNT(*) FROM follows a JOIN follows b ON b.follower_id = a.followee_id AND b.followee_id = a.follower_id WHERE a.follower_id < a.followee_id");
$solicitudes = q1($db, "SELECT COUNT(*) FROM friend_requests");
[$seguimientos, $seguimientosAnt] = dos($db, "SELECT COUNT(*) FROM follows WHERE created_at >= ? AND created_at < ?");
[$mensajes, $mensajesAnt]         = dos($db, "SELECT COUNT(*) FROM messages WHERE sent_at >= ? AND sent_at < ?");
[$resenas, $resenasAnt]           = dos($db, "SELECT COUNT(*) FROM list_item_reviews WHERE reviewed_at >= ? AND reviewed_at < ?");
[$comentarios, $comentariosAnt]   = dos($db, "SELECT COUNT(*) FROM profile_comments WHERE created_at >= ? AND created_at < ? AND deleted_at IS NULL");
$eventos     = q1($db, "SELECT COUNT(*) FROM events WHERE created_at >= ?", [$desde]);
$conMovil    = q1($db, "SELECT COUNT(DISTINCT user_id) FROM device_tokens");
$conSteam    = q1($db, "SELECT COUNT(*) FROM usuarios WHERE steam_id IS NOT NULL AND steam_id <> ''");
$CATS_TIENDA = ['perfil' => 'Perfil', 'interfaz' => 'Interfaces', 'fuente' => 'Fuentes', 'marco' => 'Marcos', 'iconos' => 'Iconos',
                'mascota' => 'Mascota', 'discord' => 'Discord', 'consumible' => 'Consumibles', '?' => 'Sin categoría'];

/* ── Usuarios: la lista y, por separado, lo de cada uno (si falta una
   tabla, esa columna sale "—" y el resto sigue) ─────────────────────── */
$usuarios = q($db, "
    SELECT u.id, u.label, u.created_at, u.es_dev, u.autismo, p.last_at, s.current AS racha, s.best AS racha_max
    FROM usuarios u
    LEFT JOIN user_presence p ON p.user_id = u.id
    LEFT JOIN user_streaks  s ON s.user_id = u.id
    ORDER BY u.id");
if ($usuarios === null) {
    $usuarios = q($db, "SELECT id, label, created_at, es_dev, NULL autismo, NULL last_at, NULL racha, NULL racha_max FROM usuarios ORDER BY id") ?? [];
}
$uEscuchas = []; $uEscuchado = [];
foreach (q($db, "SELECT user_id, COUNT(*) n, COALESCE(SUM(duration_s),0) s FROM music_plays WHERE played_at >= ? GROUP BY user_id", [$desde]) ?? [] as $r) {
    $uEscuchas[$r['user_id']] = (int)$r['n']; $uEscuchado[$r['user_id']] = (int)$r['s'];
}
$uTiempo = []; $uApp = []; $uPlat = [];
$mejorApp = []; $mejorPlat = [];
foreach (q($db, "SELECT user_id, app, plataforma, SUM(segundos) s FROM uso_apps WHERE dia >= ? GROUP BY user_id, app, plataforma", [$desde]) ?? [] as $r) {
    $id = $r['user_id']; $s = (int)$r['s'];
    $uTiempo[$id] = ($uTiempo[$id] ?? 0) + $s;
    if ($r['app'] !== '_inicio') $mejorApp[$id][$r['app']] = ($mejorApp[$id][$r['app']] ?? 0) + $s;
    $mejorPlat[$id][$r['plataforma']] = ($mejorPlat[$id][$r['plataforma']] ?? 0) + $s;
}
foreach ($mejorApp as $id => $l) { arsort($l); $uApp[$id] = array_key_first($l); }
foreach ($mejorPlat as $id => $l) { arsort($l); $uPlat[$id] = array_key_first($l); }
$uPartidas = [];
foreach ([
    ["SELECT user_id, COUNT(*) FROM wordelon_partidas WHERE dia >= ? GROUP BY user_id", $desde],
    ["SELECT user_id, COUNT(*) FROM bm_partidas WHERE inicio_ms >= ? GROUP BY user_id", $desdeMs],
] as [$sql, $p]) foreach (mapa(q($db, $sql, [$p])) as $u => $n) $uPartidas[$u] = ($uPartidas[$u] ?? 0) + (int)$n;
$nombrePorId = [];
foreach ($usuarios as $u) $nombrePorId[$u['id']] = $u['label'];

/* ── Encuestas (las respuestas, por la fecha en que se respondieron) ── */
$encTot = q($db, "SELECT COUNT(*) enviadas, SUM(estado = 'respondida') resp, SUM(estado = 'rechazada') rech,
                         SUM(estado = 'pendiente') pend, SUM(comentario IS NOT NULL) coment, COALESCE(SUM(puntos),0) puntos
                  FROM encuestas WHERE creada >= ?", [$desde]);
$encTot = $encTot[0] ?? null;
/* Título corto de cada nota (columnas de ENC_NOTAS, mismo orden). */
$NOTAS_ENC = ['intuitiva' => 'Intuitiva', 'util' => 'Útil', 'uso' => 'Uso', 'bonita' => 'Bonita', 'rapida' => 'Rápida',
              'recomendar' => 'Recomendar', 'general' => 'General'];
$NOTAS_ENC_TIP = ['intuitiva' => '¿Cómo de intuitiva es?', 'util' => '¿Cómo de útil es?', 'uso' => '¿Cuánto la usa?',
                  'bonita' => '¿Cómo de bonita es?', 'rapida' => '¿Cómo de rápida va?',
                  'recomendar' => '¿Es una razón para recomendar Melon Hub a un amigo?', 'general' => 'Satisfacción general'];
$avgs = ''; foreach (ENC_NOTAS as $c) $avgs .= "AVG($c) $c, ";
$encApps = q($db, "SELECT app, COUNT(*) n, $avgs SUM(comentario IS NOT NULL) c
                   FROM encuestas WHERE estado = 'respondida' AND respondida >= ? GROUP BY app ORDER BY n DESC", [$desde]) ?? [];
/* Media de cada nota con todas las apps juntas. */
$encMedias = q($db, "SELECT " . rtrim($avgs, ', ') . " FROM encuestas WHERE estado = 'respondida' AND respondida >= ?", [$desde]);
$encMedias = $encMedias[0] ?? [];
$encRech = [];
foreach (q($db, "SELECT app, COUNT(*) n FROM encuestas WHERE estado = 'rechazada' AND respondida >= ? GROUP BY app", [$desde]) ?? [] as $r) $encRech[$r['app']] = (int)$r['n'];
$encResp = q($db, "SELECT e.id, e.user_id, e.app, e.respondida, e." . implode(', e.', ENC_NOTAS) . ", e.comentario, e.puntos, e.plataforma,
                          u.label, COALESCE(m.modo, 'normal') modo
                   FROM encuestas e JOIN usuarios u ON u.id = e.user_id LEFT JOIN encuestas_usuarios m ON m.user_id = e.user_id
                   WHERE e.estado = 'respondida' AND e.respondida >= ? ORDER BY e.respondida DESC LIMIT 500", [$desde]) ?? [];
/* Comentarios libres agrupados por app (la que más tiene, primero). */
$encComent = [];
foreach ($encResp as $r) if ($r['comentario'] !== null) $encComent[$r['app']][] = $r;
uasort($encComent, function ($a, $b) { return count($b) - count($a); });
$encModerados = q($db, "SELECT m.user_id, m.modo, m.cambiado, u.label, p.label por
                        FROM encuestas_usuarios m JOIN usuarios u ON u.id = m.user_id LEFT JOIN usuarios p ON p.id = m.cambiado_por
                        WHERE m.modo <> 'normal' ORDER BY m.cambiado DESC") ?? [];
$MODOS_ENC = ['normal' => 'Normal', 'shadow' => 'Shadow ban', 'bloqueado' => 'Bloqueado'];

/* ── Piezas de la página ─────────────────────────────────────────────── */
/* Botones Normal / Shadow ban / Bloquear de un usuario (el suyo, hundido). */
function botonesModo(int $uid, string $modo): string {
    $h = '<form method="post" action="' . e(urlCon([])) . '" class="ds-modo">'
       . '<input type="hidden" name="accion" value="encuesta-modo"><input type="hidden" name="csrf" value="' . e($GLOBALS['csrf']) . '">'
       . '<input type="hidden" name="uid" value="' . $uid . '">';
    foreach (['normal' => 'Normal', 'shadow' => 'Shadow ban', 'bloqueado' => 'Bloquear'] as $m => $t) {
        $h .= '<button type="submit" name="modo" value="' . $m . '" class="ds-tag-btn' . ($m === $modo ? ' ds-on' : '') . '"'
            . ($m === $modo ? ' disabled' : '') . '>' . $t . '</button>';
    }
    return $h . '</form>';
}
/* Media del 1 al 5 con su barrita. */
function media($v): string {
    if ($v === null) return '—';
    return '<span class="ds-pct" style="width:50px"><i style="width:' . round($v / 5 * 100, 1) . '%"></i></span>' . dec($v);
}
/* "▲ 12 %" respecto al periodo anterior (triángulo con CSS: la fuente
   pixel de Win98 no tiene ▲▼). Sin dato de antes, nada. */
function delta($ahora, $antes): string {
    global $ANTES;
    if ($ahora === null || $antes === null) return '';
    $ahora = (float)$ahora; $antes = (float)$antes;
    if ($antes == 0) return $ahora > 0 ? '<span class="ds-delta ds-sube" data-tip="No había nada en ' . e($ANTES) . '">nuevo</span>' : '';
    $p = ($ahora - $antes) / $antes * 100;
    if (abs($p) < 0.5) return '<span class="ds-delta" data-tip="Igual que en ' . e($ANTES) . '">=</span>';
    return '<span class="ds-delta ' . ($p > 0 ? 'ds-sube' : 'ds-baja') . '" data-tip="Respecto a ' . e($ANTES) . '"><b></b>'
         . number_format(abs($p), 0, ',', '.') . ' %</span>';
}
/* Línea pequeña con la serie diaria (debajo de una cifra). */
function chispa(array $serie): string {
    $v = array_values($serie);
    $n = count($v);
    if ($n < 2 || !max($v)) return '';
    $max = max($v);
    $pts = [];
    foreach ($v as $i => $x) $pts[] = round($i / ($n - 1) * 100, 2) . ',' . round(22 - $x / $max * 20, 2);
    return '<svg class="ds-chispa" viewBox="0 0 100 24" preserveAspectRatio="none" aria-hidden="true">'
         . '<polygon points="0,24 ' . implode(' ', $pts) . ' 100,24"/><polyline points="' . implode(' ', $pts) . '"/></svg>';
}
function cifra(string $titulo, $valor, string $sub = '', string $delta = '', array $serie = []): string {
    return '<div class="ds-cifra"><div class="ds-cifra-t"><span>' . e($titulo) . '</span>' . $delta . '</div>'
        . '<div class="ds-cifra-v">' . $valor . '</div>'
        . ($sub !== '' ? '<div class="ds-cifra-s">' . e($sub) . '</div>' : '') . chispa($serie) . '</div>';
}
/* Barras de una serie diaria, con líneas de guía y el valor al pasar el
   ratón. $fmt pinta el valor (num por defecto). */
function barras(array $serie, string $unidad = '', ?callable $fmt = null): string {
    /* Las líneas de guía, sin la unidad ("1 cuentas"); el aviso, con ella. */
    $guia = $fmt ?? fn($v) => num($v);
    $fmt = $fmt ?? fn($v) => num($v) . ($unidad ? ' ' . $unidad : '');
    $max = max(1, max($serie ?: [0]));
    $n = count($serie);
    $h = '<div class="ds-graf"><div class="ds-guia"><span>' . e($guia($max)) . '</span><span>' . e($guia($max / 2)) . '</span><span>0</span></div>'
       . '<div class="ds-barras" style="--n:' . $n . '">';
    foreach ($serie as $d => $v) {
        $t = date('d/m', strtotime($d)) . ' · ' . $fmt($v);
        $h .= '<div class="ds-barra" data-tip="' . e($t) . '"><i style="height:' . round($v / $max * 100, 1) . '%"></i></div>';
    }
    $claves = array_keys($serie);
    $medio = $claves[intdiv($n - 1, 2)];
    $h .= '</div></div><div class="ds-eje"><span>' . e(date('d/m', strtotime($claves[0]))) . '</span>'
        . ($n > 2 ? '<span>' . e(date('d/m', strtotime($medio))) . '</span>' : '')
        . '<span>' . e(date('d/m', strtotime(end($claves)))) . '</span></div>';
    return $h;
}
/* Clasificación con barra: [[nombre, valor, texto del valor, detalle]]. */
function ranking(array $filas, string $vacio = 'Nada en este periodo.', bool $numerada = true): string {
    if (!$filas) return '<p class="ds-nota">' . e($vacio) . '</p>';
    $max = max(1, max(array_map(fn($f) => (float)$f[1], $filas)));
    $h = '<ol class="ds-rank' . ($numerada ? '' : ' ds-sin-n') . '">';
    foreach (array_values($filas) as $i => [$nombre, $valor, $texto, $detalle]) {
        $h .= '<li><span class="ds-rank-n">' . ($i + 1) . '</span><div class="ds-rank-c"><div class="ds-rank-f"><span class="ds-rank-nom">' . $nombre . '</span>'
            . '<span class="ds-rank-v">' . e($texto) . '</span></div><div class="ds-rank-b"><i style="width:' . round($valor / $max * 100, 1) . '%"></i></div>'
            . ($detalle !== '' ? '<div class="ds-rank-d">' . e($detalle) . '</div>' : '') . '</div></li>';
    }
    return $h . '</ol>';
}
/* Reparto en una barra (plataformas, categorías…): [nombre => valor]. */
function reparto(array $partes, ?callable $fmt = null): string {
    $fmt = $fmt ?? fn($v) => num($v);
    $tot = array_sum($partes);
    if ($tot <= 0) return '<p class="ds-nota">Nada en este periodo.</p>';
    $tonos = [100, 72, 50, 34, 22, 14, 9];
    $b = '<div class="ds-reparto">'; $l = '<ul class="ds-leyenda">'; $i = 0;
    foreach ($partes as $nom => $v) {
        $p = $v / $tot * 100;
        $col = 'color-mix(in srgb, var(--accent) ' . $tonos[min($i, 6)] . '%, var(--input-bg))';
        $t = $nom . ' · ' . $fmt($v) . ' (' . dec($p) . ' %)';
        $b .= '<i style="width:' . round($p, 2) . '%;background:' . $col . '" data-tip="' . e($t) . '"></i>';
        $l .= '<li><b style="background:' . $col . '"></b>' . e($nom) . ' <span>' . e(dec($p, 0)) . ' %</span></li>';
        $i++;
    }
    return $b . '</div>' . $l . '</ul>';
}
/* Mapa de calor día de la semana × hora. */
function calor(array $m, string $que): string {
    global $DIAS_SEM;
    $max = 0; foreach ($m as $f) $max = max($max, max($f));
    $h = '<div class="ds-calor-env"><table class="ds-calor"><thead><tr><th></th>';
    for ($x = 0; $x < 24; $x++) $h .= '<th>' . ($x % 3 === 0 ? $x : '') . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($m as $d => $fila) {
        $h .= '<tr><th>' . $DIAS_SEM[$d] . '</th>';
        foreach ($fila as $x => $s) {
            $p = $max ? round($s / $max * 100) : 0;
            $h .= '<td data-tip="' . e($DIAS_SEM[$d] . ' ' . $x . ':00–' . ($x + 1) . ':00 · ' . dur($s) . ' ' . $que) . '" style="background:color-mix(in srgb, var(--accent) '
                . $p . '%, color-mix(in srgb, var(--input-text) 7%, var(--input-bg)))"></td>';
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
}
/* Ventanita con título (como las secciones del Buscaminas). */
function bloque(string $titulo, string $cuerpo, string $extra = ''): string {
    return '<div class="ds-bloque' . ($extra ? ' ' . $extra : '') . '"><div class="ds-bloque-t">' . e($titulo) . '</div><div class="ds-bloque-c">' . $cuerpo . '</div></div>';
}
function urlCon(array $cambios): string {
    return 'devstats.php?' . http_build_query(array_merge(['bd' => $GLOBALS['fuenteSel'], 'dias' => $GLOBALS['dias']], $cambios));
}
$DIAS_SEM = ['Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb', 'Dom'];
$NOMBRE_PLAT = ['web' => 'Navegador (PC)', 'electron' => 'App de escritorio', 'movil' => 'Móvil (navegador/PWA)', 'app-movil' => 'App de Android'];
$fmtMin = fn($v) => dur($v * 60);

/* ── Tema del usuario (mismo bloque que el resto de apps) ────────────── */
refreshActiveThemeCss($userKey, $userLabel);
$_ut         = loadUserThemes($userKey);
$activeTheme = !empty($_ut['active']) ? sanitizeThemeName($_ut['active']) : '';
$themeCssRel = '';
$themeClass  = '';
if ($activeTheme !== '' && isset(((array)$_ut['themes'])[$activeTheme])) {
    $themeClass  = themeCssClassName($activeTheme, $userLabel);
    $themeCssRel = '../' . themeCssRelPath($activeTheme, $userLabel);
    if (!file_exists(__DIR__ . '/' . $themeCssRel)) $themeCssRel = '';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Estadísticas · Melon Hub</title>
    <link rel="stylesheet" href="../assets/css/98.css">
    <link rel="stylesheet" href="../assets/css/tokens.css">
    <link rel="stylesheet" href="../assets/css/base.css">
    <script src="../assets/js/icon-pack.js"></script>
    <?php require_once dirname(__DIR__) . "/assets/php/active-interface.php"; emitInterfaceCss("../"); ?>
    <script src="../assets/js/interface-loader.js?v=fs1"></script>
    <link rel="stylesheet" href="../assets/css/themes.css?v=<?= @filemtime(dirname(__DIR__) . '/assets/css/themes.css') ?>">
    <?php if ($themeCssRel): ?>
    <link rel="stylesheet" id="active-theme-link" href="<?= e($themeCssRel) ?>">
    <?php endif; ?>
    <style>
        /* Todo con las variables del tema: 98.css pinta fijo (plateado y
           blanco) ventanas, pestañas, tablas, legend y select, con
           selectores fuertes; aquí van con al menos esa especificidad. */
        html, body {
            margin: 0; min-height: 100%;
            background: var(--desktop-bg, teal); color: var(--text, #000);
            font-size: 11px;
            font-family: 'Pixelated MS Sans Serif', 'ms_sans_serif', Tahoma, sans-serif;
        }
        /* base.css deja el body de las apps del escritorio con 100vh y
           overflow hidden (van dentro de ventanas): aquí es una página
           suelta y tiene que bajar (Encuestas no cabía y se cortaba). */
        html body { height: auto; min-height: 100vh; overflow: visible; padding: 0; box-sizing: border-box; user-select: text; }
        html { overflow-y: auto; }
        .ds-win.window {
            margin: 0; min-height: 100vh; box-sizing: border-box;
            display: flex; flex-direction: column;
            background: var(--win-bg); color: var(--text);
            box-shadow: inset -1px -1px var(--bezel-dark-1), inset 1px 1px var(--bezel-light-2),
                        inset -2px -2px var(--bezel-dark-2), inset 2px 2px var(--bezel-light-1);
        }
        .ds-win .title-bar { background: linear-gradient(90deg, var(--titlebar-start), var(--titlebar-end)); }
        .ds-win .title-bar-text { color: var(--titlebar-text); }
        .ds-win > .window-body { flex: 1; display: flex; flex-direction: column; margin: 0; }
        .ds-win .window[role=tabpanel] { flex: 1; }
        /* Barra de título, periodo y pestañas siempre a mano al bajar. */
        .ds-cabeza { position: sticky; top: 0; z-index: 20; background: var(--win-bg); padding: 3px 3px 0;
            box-shadow: 0 1px 0 var(--bezel-dark-2); }
        .ds-cuerpo { flex: 1; display: flex; flex-direction: column; padding: 0 3px 3px; }

        /* Aviso al pasar el ratón (barras, mapas, flechas), al momento:
           el title del navegador tarda ~1 s. */
        #ds-tip { position: fixed; z-index: 50; pointer-events: none; display: none; white-space: nowrap;
            background: var(--warning-bg, #fffbe6); color: var(--warning-text, #444);
            border: 1px solid var(--bezel-dark-2); padding: 2px 6px; }
        .ds-win button { background: var(--btn-bg); text-shadow: 0 0 var(--btn-text);
            box-shadow: inset -1px -1px var(--bezel-dark-1), inset 1px 1px var(--bezel-light-1),
                        inset -2px -2px var(--bezel-dark-2), inset 2px 2px var(--bezel-light-2); }
        .ds-win button:not(:disabled):active { box-shadow: inset 1px 1px var(--bezel-dark-1), inset -1px -1px var(--bezel-light-1),
                        inset 2px 2px var(--bezel-dark-2), inset -2px -2px var(--bezel-light-2); }
        .ds-win button.ds-on { box-shadow: inset 1px 1px var(--bezel-dark-1), inset -1px -1px var(--bezel-light-1),
                        inset 2px 2px var(--bezel-dark-2), inset -2px -2px var(--bezel-light-2); font-weight: bold; }
        .ds-win input[type=search] { background: var(--input-bg); color: var(--input-text);
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-win fieldset legend { background: var(--win-bg); color: var(--text); }
        .ds-win a { color: var(--link-text, var(--accent)); }

        .ds-top { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 14px; margin: 6px 2px 8px; }
        .ds-grupo { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; }
        .ds-grupo > span { margin-right: 2px; color: var(--text-muted); }
        .ds-grupo button { min-width: 0; padding: 0 8px; }
        .ds-quien { margin-left: auto; color: var(--text-muted); }
        .ds-aviso { padding: 4px 8px; margin: 6px 2px 0; background: var(--warning-bg); color: var(--warning-text);
            box-shadow: inset 1px 1px var(--bezel-dark-2), inset -1px -1px var(--bezel-light-1); }

        .ds-win menu[role=tablist] { flex-wrap: wrap; margin: 0; }
        .ds-win menu[role=tablist] > li {
            background: var(--win-bg); color: var(--text);
            box-shadow: inset -1px 0 var(--bezel-dark-1), inset 1px 1px var(--bezel-light-2),
                        inset -2px 0 var(--bezel-dark-2), inset 2px 2px var(--bezel-light-1);
        }
        .ds-win menu[role=tablist] > li[aria-selected=true] { background-color: var(--win-bg); }
        .ds-win menu[role=tablist] > li > a { color: var(--text); cursor: pointer; padding: 4px 10px; }
        .ds-win menu[role=tablist] > li > a:focus { outline: 1px dotted var(--text); }
        .ds-win .window[role=tabpanel] {
            background: var(--win-bg); color: var(--text);
            box-shadow: inset -1px -1px var(--bezel-dark-1), inset 1px 1px var(--bezel-light-2),
                        inset -2px -2px var(--bezel-dark-2), inset 2px 2px var(--bezel-light-1);
        }
        .ds-panel { display: none; padding: 12px; }
        .ds-panel.on { display: block; }
        .ds-nota { color: var(--text-muted); margin: 4px 0 8px; }

        /* Cifras: tarjeta hundida con la flecha respecto al periodo anterior
           y la línea de los días debajo. */
        .ds-cifras { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; margin-bottom: 12px; }
        .ds-cifra { position: relative; padding: 8px 9px 6px; background: var(--input-bg); color: var(--input-text);
            display: flex; flex-direction: column; min-height: 64px; overflow: hidden;
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-cifra::before { content: ''; position: absolute; left: 2px; top: 2px; bottom: 2px; width: 3px; background: var(--accent); }
        .ds-cifra-t { display: flex; align-items: center; gap: 6px; color: var(--text-muted); }
        .ds-cifra-t > span:first-child { flex: 1; }
        .ds-cifra-v { font-size: 20px; font-weight: bold; margin-top: 3px; line-height: 1.1; }
        .ds-cifra-s { color: var(--text-muted); margin-top: 3px; }
        .ds-chispa { display: block; width: 100%; height: 22px; margin-top: auto; padding-top: 4px; }
        .ds-chispa polyline { fill: none; stroke: var(--accent); stroke-width: 1.5; vector-effect: non-scaling-stroke; }
        .ds-chispa polygon { fill: color-mix(in srgb, var(--accent) 18%, transparent); stroke: none; }
        .ds-delta { display: inline-flex; align-items: center; gap: 3px; padding: 0 4px; font-weight: bold; white-space: nowrap;
            background: color-mix(in srgb, var(--input-text) 8%, var(--input-bg)); color: var(--input-text); }
        .ds-delta b { width: 0; height: 0; border-left: 4px solid transparent; border-right: 4px solid transparent; }
        .ds-sube { background: var(--accent); color: var(--accent-text); }
        .ds-sube b { border-bottom: 5px solid currentColor; }
        .ds-baja { background: var(--warning-bg); color: var(--warning-text); }
        .ds-baja b { border-top: 5px solid currentColor; }

        /* Ventanitas de cada gráfica o lista. */
        .ds-rejilla { display: grid; grid-template-columns: repeat(auto-fit, minmax(360px, 1fr)); gap: 10px; margin-bottom: 10px; }
        .ds-bloque { display: flex; flex-direction: column; min-width: 0; background: var(--win-bg);
            box-shadow: inset -1px -1px var(--bezel-dark-1), inset 1px 1px var(--bezel-light-2),
                        inset -2px -2px var(--bezel-dark-2), inset 2px 2px var(--bezel-light-1); padding: 3px; }
        .ds-bloque-t { padding: 2px 6px; font-weight: bold; color: var(--titlebar-text);
            background: linear-gradient(90deg, var(--titlebar-start), var(--titlebar-end)); }
        .ds-bloque-c { flex: 1; padding: 8px; }
        .ds-bloque.ds-ancho { grid-column: 1 / -1; }
        .ds-rejilla.ds-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }

        /* Barras por día con líneas de guía. */
        .ds-graf { display: flex; gap: 6px; padding: 6px; background: var(--input-bg); color: var(--input-text);
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-guia { display: flex; flex-direction: column; justify-content: space-between; text-align: right; color: var(--text-muted);
            font-size: 10px; min-width: 34px; height: 130px; }
        .ds-barras { flex: 1; display: grid; grid-template-columns: repeat(var(--n), 1fr); align-items: end; gap: 1px; height: 130px;
            background: linear-gradient(to bottom, color-mix(in srgb, var(--input-text) 14%, transparent) 1px, transparent 1px) 0 0 / 100% 50%,
                        linear-gradient(to top, color-mix(in srgb, var(--input-text) 30%, transparent) 1px, transparent 1px); }
        .ds-barra { height: 100%; display: flex; align-items: flex-end; }
        .ds-barra i { display: block; width: 100%; min-height: 1px; background: var(--accent); }
        .ds-barra:hover i { background: var(--accent-deep, var(--accent)); outline: 1px solid var(--input-text); }
        .ds-eje { display: flex; justify-content: space-between; color: var(--text-muted); margin: 3px 0 0 46px; }

        /* Clasificaciones con barra. */
        .ds-rank { list-style: none; margin: 0; padding: 4px 6px; background: var(--input-bg); color: var(--input-text);
            max-height: 360px; overflow: auto;
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-rank li { display: flex; gap: 8px; align-items: flex-start; padding: 4px 0; }
        .ds-rank li + li { border-top: 1px dotted color-mix(in srgb, var(--input-text) 20%, transparent); }
        .ds-rank-n { width: 18px; text-align: right; color: var(--text-muted); font-variant-numeric: tabular-nums; padding-top: 1px; }
        .ds-sin-n .ds-rank-n { display: none; }
        .ds-rank li:nth-child(-n+3) .ds-rank-n { color: var(--input-text); font-weight: bold; }
        .ds-rank-c { flex: 1; min-width: 0; }
        .ds-rank-f { display: flex; gap: 8px; align-items: baseline; }
        .ds-rank-nom { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ds-rank-nom small { color: var(--text-muted); font-size: 11px; }
        .ds-rank-v { font-weight: bold; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .ds-rank-b { height: 5px; margin-top: 3px; background: color-mix(in srgb, var(--input-text) 9%, var(--input-bg)); }
        .ds-rank-b i { display: block; height: 100%; background: var(--accent); }
        .ds-rank-d { color: var(--text-muted); margin-top: 2px; }

        /* Reparto en una barra con su leyenda. */
        .ds-reparto { display: flex; height: 22px; background: var(--input-bg);
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); padding: 2px; }
        .ds-reparto i { display: block; height: 100%; min-width: 2px; }
        .ds-reparto i + i { box-shadow: -1px 0 var(--input-bg); }
        .ds-leyenda { list-style: none; padding: 0; margin: 6px 0 0; display: flex; flex-wrap: wrap; gap: 4px 14px; }
        .ds-leyenda b { display: inline-block; width: 10px; height: 10px; margin-right: 4px; vertical-align: -1px; outline: 1px solid var(--bezel-dark-2); }
        .ds-leyenda span { color: var(--text-muted); }

        /* Tablas: la cabecera se queda arriba al bajar dentro de su caja. */
        .ds-tabla-env { overflow: auto; max-height: 520px; background: var(--input-bg);
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        /* La de usuarios, tan alta como quepa (no la caja de 520 px). */
        .ds-tabla-env.ds-alta { max-height: calc(100vh - 175px); min-height: 300px; }
        .ds-win table.ds-t { width: 100%; background: var(--input-bg); color: var(--input-text); border-collapse: collapse; }
        .ds-win table.ds-t > thead > tr > th {
            position: sticky; top: 0; z-index: 1;
            background: var(--btn-bg); color: var(--btn-text); cursor: pointer; user-select: none; white-space: nowrap;
            box-shadow: inset -1px -1px var(--bezel-dark-1), inset 1px 1px var(--bezel-light-1),
                        inset -2px -2px var(--bezel-dark-2), inset 2px 2px var(--bezel-light-2);
            padding: 3px 6px; height: auto; text-align: left;
        }
        .ds-win table.ds-t > thead > tr > th.ds-num { text-align: right; }
        .ds-win table.ds-t > thead > tr > th[data-orden]::after { content: ''; display: inline-block; margin-left: 5px; vertical-align: 1px;
            border-left: 4px solid transparent; border-right: 4px solid transparent; }
        .ds-win table.ds-t > thead > tr > th[data-orden=asc]::after { border-bottom: 5px solid currentColor; }
        .ds-win table.ds-t > thead > tr > th[data-orden=desc]::after { border-top: 5px solid currentColor; }
        .ds-win table.ds-t > tbody > tr > td { padding: 3px 6px; height: auto; }
        .ds-win table.ds-t > tbody > tr:nth-child(even) { background: color-mix(in srgb, var(--input-text) 5%, var(--input-bg)); }
        .ds-win table.ds-t > tbody > tr:hover { background: color-mix(in srgb, var(--accent) 14%, var(--input-bg)); }
        .ds-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .ds-mute { color: var(--text-muted); }
        .ds-pct { display: inline-block; width: 70px; height: 8px; vertical-align: middle; margin-right: 6px;
            background: color-mix(in srgb, var(--input-text) 12%, var(--input-bg)); }
        .ds-pct i { display: block; height: 100%; background: var(--accent); }
        .ds-tag { display: inline-block; padding: 0 4px; background: var(--accent); color: var(--accent-text); }
        .ds-tag-btn { min-height: 18px !important; padding: 0 6px !important; min-width: 0 !important; }
        .ds-modo { display: inline-flex; gap: 2px; margin: 0; white-space: nowrap; }
        /* El modo que tiene: hundido y sin el gris de desactivado de 98.css. */
        .ds-win .ds-modo button.ds-on:disabled { color: var(--btn-text); text-shadow: none; }
        .ds-coment { white-space: pre-wrap; word-break: break-word; min-width: 220px; max-width: 520px; }
        .ds-tag-shadow { background: var(--warning-bg); color: var(--warning-text); }
        /* Comentarios libres: tarjetas hundidas, agrupadas por app (con su
           propia barra para bajar, para no hacer la página eterna). */
        .ds-com-scroll { max-height: 560px; overflow: auto; padding-right: 4px; }
        .ds-com-app { font-weight: bold; margin: 10px 0 4px; }
        .ds-com-app:first-child { margin-top: 0; }
        .ds-coms { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 8px; }
        .ds-com { padding: 8px; background: var(--input-bg); color: var(--input-text); display: flex; flex-direction: column; gap: 5px;
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-com-cab { display: flex; flex-wrap: wrap; align-items: baseline; gap: 4px 8px; }
        .ds-com-cab .ds-nota { margin-left: auto !important; }
        .ds-com-txt { white-space: pre-wrap; word-break: break-word; font-size: 12px; line-height: 1.4; }
        .ds-com-notas { display: flex; flex-wrap: wrap; gap: 2px 10px; color: var(--text-muted); }
        .ds-com-notas b { color: var(--input-text); }

        /* Mapa de calor. 98.css: table con fondo blanco y thead plateado con bisel. */
        .ds-calor-env { overflow: auto; padding: 6px; background: var(--input-bg);
            box-shadow: inset -1px -1px var(--bezel-light-1), inset 1px 1px var(--bezel-dark-2),
                        inset -2px -2px var(--bezel-light-2), inset 2px 2px var(--bezel-dark-1); }
        .ds-win table.ds-calor { border-collapse: separate; border-spacing: 2px; background: transparent; width: 100%; }
        .ds-win table.ds-calor td, .ds-win table.ds-calor th { padding: 0; font-weight: normal; color: var(--input-text); height: auto; }
        .ds-win table.ds-calor th { padding-right: 4px; text-align: right; width: 26px; }
        .ds-win table.ds-calor td { min-width: 12px; height: 16px; }
        .ds-win table.ds-calor td:hover { outline: 1px solid var(--input-text); }
        .ds-win table.ds-calor > thead > tr > th { background: none; box-shadow: none; text-align: left; padding: 0; position: static; color: var(--text-muted); }
        @media (max-width: 760px) { .ds-rejilla, .ds-rejilla.ds-2 { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="<?= e($themeClass) ?>">
<div class="window ds-win">
    <div class="ds-cabeza">
    <div class="title-bar">
        <div class="title-bar-text">Estadísticas de Melon Hub — <?= e($fuentes[$fuenteSel]['nombre']) ?></div>
    </div>
    <?php if ($errorFuente): ?><div class="ds-aviso"><?= e($errorFuente) ?></div><?php endif; ?>
    <?php if ($aviso): ?><div class="ds-aviso"><?= e($aviso) ?></div><?php endif; ?>
    <div class="ds-top">
        <?php if (count($fuentes) > 1): ?>
        <div class="ds-grupo"><span>Datos de:</span>
            <?php foreach ($fuentes as $k => $f): ?>
            <button type="button" class="<?= $k === $fuenteSel ? 'ds-on' : '' ?>" data-ir="<?= e(urlCon(['bd' => $k])) ?>"><?= e($f['nombre']) ?></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="ds-grupo"><span>Periodo:</span>
            <?php foreach ($RANGOS as $d => $t): ?>
            <button type="button" class="<?= $d === $dias ? 'ds-on' : '' ?>" data-ir="<?= e(urlCon(['dias' => $d])) ?>"><?= e($t) ?></button>
            <?php endforeach; ?>
        </div>
        <span class="ds-quien"><?= e(date('d/m/Y', strtotime($desde))) ?> – <?= e(date('d/m/Y')) ?> · las flechas comparan con <?= e($ANTES) ?></span>
    </div>
    <menu role="tablist">
        <li role="tab" aria-selected="true" data-tab="resumen"><a>Resumen</a></li>
        <li role="tab" aria-selected="false" data-tab="usuarios"><a>Usuarios</a></li>
        <li role="tab" aria-selected="false" data-tab="apps"><a>Apps</a></li>
        <li role="tab" aria-selected="false" data-tab="musica"><a>Música</a></li>
        <li role="tab" aria-selected="false" data-tab="juegos"><a>Juegos</a></li>
        <li role="tab" aria-selected="false" data-tab="social"><a>Tienda y social</a></li>
        <li role="tab" aria-selected="false" data-tab="encuestas"><a>Encuestas</a></li>
    </menu>
    </div>
    <div class="window-body ds-cuerpo">
        <div class="window" role="tabpanel">

        <!-- ── Resumen ─────────────────────────────────────────────── -->
        <section class="ds-panel on" id="p-resumen">
            <div class="ds-cifras">
                <?= cifra('Usuarios', num($totalUsuarios), 'cuentas en total') ?>
                <?= cifra('Cuentas nuevas', num($nuevos), $RANGOS[$dias], delta($nuevos, $nuevosAnt), $serieAltas) ?>
                <?= cifra('En línea ahora', num($enLinea), 'últimos 2 min') ?>
                <?= cifra('Activos hoy', num($act1), 'de ' . num($act30) . ' activos este mes') ?>
                <?= cifra('Activos 7 días', num($act7)) ?>
                <?= cifra('Activos en el periodo', num($activosPer), 'con uso medido', delta($activosPer, $activosPerAnt), $serieActivos) ?>
                <?= cifra('Fidelidad', $fidelidad === null ? '—' : dec($fidelidad, 0) . ' %', 'media diaria / activos del periodo') ?>
                <?= cifra('Dormidos', num($dormidos), 'más de 30 días sin entrar') ?>
                <?= cifra('Tiempo en Melon Hub', e(dur($tiempoTotal)), $activosPer ? dur($tiempoTotal / max(1, $activosPer)) . ' por usuario activo' : '', delta($tiempoTotal, $tiempoTotalAnt), $serieTiempo) ?>
                <?= cifra('Música escuchada', e(dur($segMusica)), num(round($segMusica / 60)) . ' minutos', delta($segMusica, $segMusicaAnt), $serieMinMusica) ?>
                <?= cifra('Partidas jugadas', num($partidas), 'todos los juegos', delta($partidas, $partidasAnt), $serieJuegos) ?>
                <?= cifra('Puntos gastados', num($gasto), num($compras) . ' compras', delta($gasto, $gastoAnt)) ?>
                <?= cifra('Mensajes de chat', num($mensajes), '', delta($mensajes, $mensajesAnt)) ?>
            </div>
            <div class="ds-rejilla ds-2">
                <?= bloque('Usuarios activos por día', barras($serieActivos, 'usuarios')
                    . '<p class="ds-nota">' . ($primerDiaUso ? 'Se mide desde el ' . e(date('d/m/Y', strtotime($primerDiaUso))) . '.' : 'Aún no hay datos: se empieza a medir al subir esta versión.') . '</p>') ?>
                <?= bloque('Tiempo en Melon Hub por día', barras($serieTiempo, '', $fmtMin)) ?>
                <?= bloque('Música escuchada por día', barras($serieMinMusica, '', $fmtMin)) ?>
                <?= bloque('Cuentas creadas por día', barras($serieAltas, 'cuentas')) ?>
            </div>
        </section>

        <!-- ── Usuarios ────────────────────────────────────────────── -->
        <section class="ds-panel" id="p-usuarios">
            <div class="ds-top" style="margin-top:0">
                <input type="search" id="ds-buscar" placeholder="Buscar usuario…" style="width:200px">
                <span class="ds-nota" style="margin:0"><?= num(count($usuarios)) ?> usuarios · escuchas, tiempos y partidas: <?= e($RANGOS[$dias]) ?> · clic en una columna para ordenar</span>
            </div>
            <div class="ds-tabla-env ds-alta">
            <table class="ds-t ds-ordenable" id="ds-tabla-usuarios">
                <thead><tr>
                    <th data-tipo="n" class="ds-num">ID</th><th>Usuario</th><th data-tipo="n">Alta</th><th data-tipo="n">Última vez</th>
                    <th data-tipo="n" class="ds-num">Racha</th><th data-tipo="n" class="ds-num">Mejor</th>
                    <th data-tipo="n" class="ds-num">Puntos</th>
                    <th data-tipo="n" class="ds-num">Escuchas</th><th data-tipo="n" class="ds-num">Escuchado</th>
                    <th data-tipo="n" class="ds-num">En Melon Hub</th><th>App favorita</th><th>Dónde entra</th>
                    <th data-tipo="n" class="ds-num">Partidas</th><th data-tipo="n">Dev</th>
                </tr></thead>
                <tbody>
                <?php foreach ($usuarios as $u): $id = $u['id']; $esYo = ($fuenteSel === 'esta' && strcasecmp($u['label'], $userLabel) === 0); ?>
                <tr data-buscar="<?= e(mb_strtolower($u['label'])) ?>">
                    <td class="ds-num" data-v="<?= (int)$id ?>"><?= (int)$id ?></td>
                    <td><b><?= e($u['label']) ?></b></td>
                    <td data-v="<?= $u['created_at'] ? strtotime($u['created_at']) : 0 ?>"><?= $u['created_at'] ? e(date('d/m/Y', strtotime($u['created_at']))) : '—' ?></td>
                    <td data-v="<?= $u['last_at'] ? strtotime($u['last_at']) : 0 ?>" title="<?= e($u['last_at'] ?? '') ?>"><?= e(hace($u['last_at'])) ?></td>
                    <td class="ds-num" data-v="<?= (int)$u['racha'] ?>"><?= num($u['racha']) ?></td>
                    <td class="ds-num" data-v="<?= (int)$u['racha_max'] ?>"><?= num($u['racha_max']) ?></td>
                    <td class="ds-num" data-v="<?= (int)$u['autismo'] ?>"><?= num($u['autismo']) ?></td>
                    <td class="ds-num" data-v="<?= $uEscuchas[$id] ?? 0 ?>"><?= !empty($uEscuchas[$id]) ? num($uEscuchas[$id]) : '<span class="ds-mute">—</span>' ?></td>
                    <td class="ds-num" data-v="<?= $uEscuchado[$id] ?? 0 ?>"><?= !empty($uEscuchado[$id]) ? e(dur($uEscuchado[$id])) : '<span class="ds-mute">—</span>' ?></td>
                    <td class="ds-num" data-v="<?= $uTiempo[$id] ?? 0 ?>"><?= !empty($uTiempo[$id]) ? e(dur($uTiempo[$id])) : '<span class="ds-mute">—</span>' ?></td>
                    <td><?= isset($uApp[$id]) ? e(melon_usoNombreApp($uApp[$id])) : '<span class="ds-mute">—</span>' ?></td>
                    <td><?= isset($uPlat[$id]) ? e($NOMBRE_PLAT[$uPlat[$id]] ?? $uPlat[$id]) : '<span class="ds-mute">—</span>' ?></td>
                    <td class="ds-num" data-v="<?= $uPartidas[$id] ?? 0 ?>"><?= !empty($uPartidas[$id]) ? num($uPartidas[$id]) : '<span class="ds-mute">—</span>' ?></td>
                    <td data-v="<?= (int)$u['es_dev'] ?>">
                        <form method="post" action="<?= e(urlCon([])) ?>" style="display:inline-flex;gap:4px;align-items:center;margin:0">
                            <input type="hidden" name="accion" value="tag-dev">
                            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
                            <input type="hidden" name="uid" value="<?= (int)$id ?>">
                            <input type="hidden" name="valor" value="<?= $u['es_dev'] ? '0' : '1' ?>">
                            <?php if ($u['es_dev']): ?><span class="ds-tag">dev</span><?php endif; ?>
                            <?php if (!$esYo): ?>
                            <button type="submit" class="ds-tag-btn"><?= $u['es_dev'] ? 'Quitar' : 'Dar' ?></button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <p class="ds-nota">"Escuchado" suma la duración de lo que el reproductor ha mandado; "En Melon Hub", el tiempo con la pestaña delante y actividad. La tag dev deja entrar en la Melon Hub de dev y en esta página. Se da y se quita en la BD que estás viendo (<?= e($fuentes[$fuenteSel]['nombre']) ?>).</p>
        </section>

        <!-- ── Apps ────────────────────────────────────────────────── -->
        <section class="ds-panel" id="p-apps">
            <?php if (!$apps): ?>
            <p class="ds-nota">Aún no hay datos de uso en este periodo. El tiempo en cada app se empieza a medir al subir esta versión (escritorio y móvil).</p>
            <?php else: ?>
            <div class="ds-cifras">
                <?= cifra('Tiempo total', e(dur($tiempoTotal)), 'con la pestaña delante', delta($tiempoTotal, $tiempoTotalAnt), $serieTiempo) ?>
                <?= cifra('Dentro de una app', e(dur($tiempoApps)), $tiempoTotal ? dec($tiempoApps / $tiempoTotal * 100, 0) . ' % del total' : '') ?>
                <?= cifra('Al día por usuario', e(dur(array_sum($serieTiempo) * 60 / max(1, array_sum($serieActivos)))), 'en los días que entra') ?>
                <?= cifra('Apps usadas', num(count(array_filter($apps, fn($a) => $a['app'] !== '_inicio')))) ?>
            </div>
            <?php
                $filasApps = [];
                foreach ($apps as $a) if ($a['app'] !== '_inicio') $filasApps[] = [e(melon_usoNombreApp($a['app'])), (int)$a['s'], dur($a['s']),
                    num($a['u']) . ' usuarios · ' . num($a['n']) . ' aperturas · ' . dur($a['ud'] ? $a['s'] / $a['ud'] : 0) . ' al día por usuario'];
                $partesPlat = [];
                foreach ($plataformas as $p) $partesPlat[$NOMBRE_PLAT[$p['plataforma']] ?? $p['plataforma']] = (int)$p['s'];
            ?>
            <div class="ds-rejilla">
                <?= bloque('Apps con más tiempo', ranking(array_slice($filasApps, 0, 12))) ?>
                <div>
                    <?= bloque('Por plataforma', reparto($partesPlat, 'dur')) ?>
                    <div style="height:10px"></div>
                    <?= bloque('Horas punta (tiempo en Melon Hub)', calor($calor, 'de uso')) ?>
                </div>
            </div>
            <?= bloque('Todas las apps', '<div class="ds-tabla-env"><table class="ds-t ds-ordenable">
                <thead><tr><th>App</th><th data-tipo="n" class="ds-num">Tiempo</th><th data-tipo="n">% del tiempo en apps</th>
                    <th data-tipo="n" class="ds-num">Aperturas</th><th data-tipo="n" class="ds-num">Usuarios</th>
                    <th data-tipo="n" class="ds-num">Por usuario</th><th data-tipo="n" class="ds-num">Por apertura</th></tr></thead><tbody>'
                . implode('', array_map(function ($a) use ($tiempoApps) {
                    $pct = ($a['app'] !== '_inicio' && $tiempoApps) ? $a['s'] / $tiempoApps * 100 : null;
                    return '<tr><td>' . e(melon_usoNombreApp($a['app'])) . '</td>'
                        . '<td class="ds-num" data-v="' . (int)$a['s'] . '">' . e(dur($a['s'])) . '</td>'
                        . '<td data-v="' . ($pct === null ? -1 : round($pct, 2)) . '">' . ($pct !== null ? '<span class="ds-pct"><i style="width:' . round($pct, 1) . '%"></i></span>' . dec($pct) . ' %' : '—') . '</td>'
                        . '<td class="ds-num" data-v="' . (int)$a['n'] . '">' . num($a['n']) . '</td>'
                        . '<td class="ds-num" data-v="' . (int)$a['u'] . '">' . num($a['u']) . '</td>'
                        . '<td class="ds-num" data-v="' . ($a['u'] ? (int)($a['s'] / $a['u']) : 0) . '">' . e(dur($a['u'] ? $a['s'] / $a['u'] : 0)) . '</td>'
                        . '<td class="ds-num" data-v="' . ($a['n'] ? (int)($a['s'] / $a['n']) : 0) . '">' . ($a['n'] ? e(dur($a['s'] / $a['n'])) : '—') . '</td></tr>';
                }, $apps)) . '</tbody></table></div>
                <p class="ds-nota">Cuenta el tiempo con la app delante, la pestaña visible y actividad en los últimos 5 min. "Escritorio / menú" es el tiempo sin ninguna app delante.</p>', 'ds-ancho') ?>
            <?php endif; ?>
        </section>

        <!-- ── Música ──────────────────────────────────────────────── -->
        <section class="ds-panel" id="p-musica">
            <div class="ds-cifras">
                <?= cifra('Tiempo escuchado', e(dur($segMusica)), num(round($segMusica / 60)) . ' minutos en total', delta($segMusica, $segMusicaAnt), $serieMinMusica) ?>
                <?= cifra('Escuchas', num($escuchas), num(round($escuchas / max(1, $dias))) . ' al día', delta($escuchas, $escuchasAnt), $serieEscuchas) ?>
                <?= cifra('Oyentes', num($oyentes), 'han escuchado algo', delta($oyentes, $oyentesAnt), $serieOyentes) ?>
                <?= cifra('Al día', e(dur($segMusica / max(1, $dias))), 'entre todos') ?>
                <?= cifra('Por oyente', e(dur($oyentes ? $segMusica / $oyentes : 0)), num($oyentes ? $escuchas / $oyentes : 0) . ' escuchas') ?>
                <?= cifra('Por escucha', e(dur($conDuracion ? $segMusica / $conDuracion : 0)), 'de media') ?>
                <?= cifra('Canciones distintas', num($cancionesDist)) ?>
                <?= cifra('Artistas distintos', num($artistasDist)) ?>
            </div>
            <div class="ds-rejilla">
                <?= bloque('Música escuchada por día', barras($serieMinMusica, '', $fmtMin)) ?>
                <?= bloque('Cuándo se escucha', calor($calorMusica, 'de música')) ?>
            </div>
            <div class="ds-rejilla">
                <?= bloque('Canciones más escuchadas', ranking(array_map(fn($c) => [e($c['title']) . ($c['artist'] !== '' ? ' <small>— ' . e($c['artist']) . '</small>' : ''),
                    (int)$c['n'], num($c['n']) . ' escuchas', dur($c['s']) . ' · ' . num($c['u']) . ' oyentes'], $topCanciones))) ?>
                <?= bloque('Artistas más escuchados (por tiempo)', ranking(array_map(fn($a) => [e($a['artist']), (int)$a['s'], dur($a['s']),
                    num($a['n']) . ' escuchas · ' . num($a['u']) . ' oyentes'], $topArtistas))) ?>
                <?= bloque('Quién más escucha', ranking(array_map(fn($o) => [e($o['label']), (int)$o['s'], dur($o['s']),
                    num($o['n']) . ' escuchas · ' . num($o['c']) . ' canciones distintas · ' . ($segMusica ? dec($o['s'] / $segMusica * 100) : '0') . ' % del total'], $topOyentes))) ?>
                <?= bloque('Álbumes más puestos', ranking(array_map(fn($a) => [e($a['album_title']) . ($a['artist'] !== '' ? ' <small>— ' . e($a['artist']) . '</small>' : ''),
                    (int)$a['n'], num($a['n']) . ' veces', num($a['u']) . ' oyentes'], $topAlbumes))) ?>
            </div>
            <?php if ($sinDuracion): ?><p class="ds-nota"><?= num($sinDuracion) ?> escuchas de este periodo no tienen duración (el reproductor no la mandó) y no suman tiempo.</p><?php endif; ?>
        </section>

        <!-- ── Juegos ──────────────────────────────────────────────── -->
        <section class="ds-panel" id="p-juegos">
            <div class="ds-cifras">
                <?= cifra('Partidas', num($partidas), 'todos los juegos', delta($partidas, $partidasAnt), $serieJuegos) ?>
                <?= cifra('Puntos ganados', num((int)($wd['puntos'] ?? 0) + array_sum(array_map(fn($r) => (int)$r['puntos'], $bm ?? []))), 'Wordelon y Buscaminas') ?>
            </div>
            <div class="ds-rejilla">
                <?= bloque('Partidas por día (todos los juegos)', barras($serieJuegos, 'partidas')) ?>
                <?= bloque('Quién más gana', ranking(array_map(fn($u, $n) => [e($nombrePorId[$u] ?? '#' . $u), $n, num($n) . ' ganadas', ''], array_keys($ganadas), $ganadas))) ?>
            </div>
            <div class="ds-rejilla">
            <?php
                if ($wd === null) $cuerpo = '<p class="ds-nota">Sin datos en esta BD.</p>';
                else {
                    $cuerpo = '<div class="ds-cifras">'
                        . cifra('Partidas', num($wd['jugadas']), num($wd['jugadores']) . ' jugadores')
                        . cifra('Acertadas', $wd['terminadas'] ? dec($wd['acertadas'] / $wd['terminadas'] * 100, 0) . ' %' : '—', 'de las terminadas')
                        . cifra('Intentos de media', $wd['media_intentos'] !== null ? dec($wd['media_intentos'], 2) : '—', 'al acertar')
                        . '</div>';
                    $filas = [];
                    for ($k = 1; $k <= 6; $k++) $filas[] = [$k . ($k === 1 ? ' intento' : ' intentos'), (int)($wdIntentos[$k] ?? 0), num($wdIntentos[$k] ?? 0), ''];
                    $cuerpo .= '<div class="ds-nota">Con cuántos intentos se acierta</div>' . ranking($filas, '', false);
                }
                echo bloque('Wordelon', $cuerpo);
                if (!$bm) $cuerpo = '<p class="ds-nota">' . ($bm === null ? 'Sin datos en esta BD.' : 'Ninguna partida en este periodo.') . '</p>';
                else {
                    $cuerpo = '<div class="ds-tabla-env"><table class="ds-t"><thead><tr><th>Modo</th><th class="ds-num">Partidas</th><th class="ds-num">Ganadas</th>'
                        . '<th class="ds-num">Jugadores</th><th class="ds-num">Mejor tiempo</th><th class="ds-num">Media al ganar</th><th class="ds-num">Ronda máx.</th><th class="ds-num">Puntos</th></tr></thead><tbody>';
                    foreach ($bm as $r) $cuerpo .= '<tr><td>' . e($MODOS_BM[$r['modo']] ?? $r['modo']) . '</td><td class="ds-num">' . num($r['n']) . '</td>'
                        . '<td class="ds-num">' . num($r['g']) . ' <span class="ds-mute">(' . ($r['n'] ? dec($r['g'] / $r['n'] * 100, 0) : 0) . ' %)</span></td>'
                        . '<td class="ds-num">' . num($r['u']) . '</td>'
                        . '<td class="ds-num">' . ($r['mejor'] !== null ? e(dec($r['mejor'] / 1000) . ' s') : '—') . '</td>'
                        . '<td class="ds-num">' . ($r['media'] !== null ? e(dur($r['media'] / 1000)) : '—') . '</td>'
                        . '<td class="ds-num">' . ($r['modo'] === 'inf' && $r['ronda'] !== null ? num($r['ronda']) : '—') . '</td>'
                        . '<td class="ds-num">' . num($r['puntos']) . '</td></tr>';
                    $cuerpo .= '</tbody></table></div>';
                }
                echo bloque('Buscaminas', $cuerpo);
                if ($ajz !== null) echo bloque('Ajedrez', '<div class="ds-cifras">' . cifra('Partidas', num($ajz['n'])) . cifra('Terminadas', num($ajz['t']))
                    . cifra('De torneo', num($ajz['tor'])) . cifra('Jugadores', num($ajzJugadores)) . '</div>');
            ?>
            </div>
        </section>

        <!-- ── Tienda y social ─────────────────────────────────────── -->
        <section class="ds-panel" id="p-social">
            <div class="ds-cifras">
                <?= cifra('Puntos gastados', num($gasto), $RANGOS[$dias], delta($gasto, $gastoAnt)) ?>
                <?= cifra('Compras', num($compras), num($compradores) . ' compradores', delta($compras, $comprasAnt)) ?>
                <?= cifra('Gasto medio', num($compradores ? $gasto / $compradores : 0), 'puntos por comprador') ?>
                <?= cifra('Regalos enviados', num($regalos)) ?>
                <?= cifra('Puntos en circulación', num($circulacion), $totalUsuarios ? num($circulacion / $totalUsuarios) . ' de media por usuario' : '') ?>
            </div>
            <div class="ds-rejilla">
                <?= bloque('Lo más comprado', ranking(array_map(fn($i) => [e($i['item']), (int)$i['n'], num($i['n']) . ' compras', num($i['p']) . ' puntos'], $topItems))) ?>
                <div>
                    <?php $partesCat = []; foreach ($gastoCat as $c => $p) $partesCat[$CATS_TIENDA[$c] ?? ucfirst($c)] = (int)$p; ?>
                    <?= bloque('Gasto por sección de la tienda', reparto($partesCat, fn($v) => num($v) . ' puntos')) ?>
                    <div style="height:10px"></div>
                    <?= bloque('Más puntos ahora', ranking(array_map(fn($s) => [e($s['label']), (int)$s['n'], num($s['n']), ''], $topSaldos))) ?>
                </div>
            </div>
            <div class="ds-cifras">
                <?= cifra('Mensajes de chat', num($mensajes), $RANGOS[$dias], delta($mensajes, $mensajesAnt)) ?>
                <?= cifra('Reseñas escritas', num($resenas), '', delta($resenas, $resenasAnt)) ?>
                <?= cifra('Comentarios en perfiles', num($comentarios), '', delta($comentarios, $comentariosAnt)) ?>
                <?= cifra('Nuevos seguimientos', num($seguimientos), '', delta($seguimientos, $seguimientosAnt)) ?>
                <?= cifra('Amistades', num($amistades), 'en total') ?>
                <?= cifra('Solicitudes pendientes', num($solicitudes)) ?>
                <?= cifra('Eventos creados', num($eventos), $RANGOS[$dias]) ?>
                <?= cifra('Con el móvil vinculado', num($conMovil), 'PWA o app de Android') ?>
                <?= cifra('Con Steam vinculado', num($conSteam)) ?>
            </div>
        </section>

        <!-- ── Encuestas ───────────────────────────────────────────── -->
        <section class="ds-panel" id="p-encuestas">
            <?php if ($encTot === null): ?><p class="ds-nota">Sin datos en esta BD (las encuestas aún no están en ella).</p><?php else: ?>
            <div class="ds-cifras">
                <?= cifra('Enviadas', num($encTot['enviadas']), $RANGOS[$dias]) ?>
                <?= cifra('Respondidas', num($encTot['resp']), $encTot['enviadas'] ? dec($encTot['resp'] / $encTot['enviadas'] * 100, 0) . ' % de las enviadas' : '') ?>
                <?= cifra('Rechazadas', num($encTot['rech'])) ?>
                <?= cifra('Sin contestar', num($encTot['pend']), 'aún pendientes') ?>
                <?= cifra('Con comentario', num($encTot['coment'])) ?>
                <?= cifra('Puntos dados', num($encTot['puntos'])) ?>
            </div>

            <div class="ds-rejilla">
                <?php $filas = []; foreach ($NOTAS_ENC as $c => $t) if (isset($encMedias[$c]) && $encMedias[$c] !== null) $filas[] = [e($t) . ' <small>' . e($NOTAS_ENC_TIP[$c]) . '</small>', (float)$encMedias[$c], dec($encMedias[$c]) . ' / 5', '']; ?>
                <?= bloque('Nota media (todas las apps)', ranking($filas, 'Ninguna respuesta en este periodo.')) ?>
                <?= bloque('Por app', !$encApps ? '<p class="ds-nota">Ninguna respuesta en este periodo.</p>' :
                    '<div class="ds-tabla-env"><table class="ds-t ds-ordenable"><thead><tr><th>App</th><th data-tipo="n" class="ds-num">Resp.</th><th data-tipo="n" class="ds-num">Rech.</th>'
                    . implode('', array_map(fn($c, $t) => '<th data-tipo="n" title="' . e($NOTAS_ENC_TIP[$c]) . '">' . e($t) . '</th>', array_keys($NOTAS_ENC), $NOTAS_ENC))
                    . '<th data-tipo="n" class="ds-num">Coment.</th></tr></thead><tbody>'
                    . implode('', array_map(fn($a) => '<tr><td>' . e(enc_nombreApp($a['app'])) . '</td><td class="ds-num" data-v="' . (int)$a['n'] . '">' . num($a['n']) . '</td>'
                        . '<td class="ds-num" data-v="' . ($encRech[$a['app']] ?? 0) . '">' . num($encRech[$a['app']] ?? 0) . '</td>'
                        . implode('', array_map(fn($c) => '<td data-v="' . (float)$a[$c] . '">' . media($a[$c]) . '</td>', ENC_NOTAS))
                        . '<td class="ds-num" data-v="' . (int)$a['c'] . '">' . num($a['c']) . '</td></tr>', $encApps))
                    . '</tbody></table></div>') ?>
            </div>

            <?php ob_start(); ?>
            <?php if (!$encComent): ?><p class="ds-nota">Nadie ha escrito qué cambiaría en este periodo.</p><?php else: ?>
            <div class="ds-com-scroll">
            <?php foreach ($encComent as $app => $lista): ?>
            <div class="ds-com-app"><?= e(enc_nombreApp($app)) ?> <span class="ds-nota">(<?= count($lista) ?>)</span></div>
            <div class="ds-coms">
                <?php foreach ($lista as $r): ?>
                <div class="ds-com">
                    <div class="ds-com-cab">
                        <b><?= e($r['label']) ?></b><?php if ($r['modo'] !== 'normal'): ?> <span class="ds-tag ds-tag-shadow"><?= e($MODOS_ENC[$r['modo']]) ?></span><?php endif; ?>
                        <span class="ds-nota" style="margin:0"><?= e(date('d/m/Y H:i', strtotime($r['respondida']))) ?> · <?= e($NOMBRE_PLAT[$r['plataforma']] ?? (string)$r['plataforma']) ?></span>
                    </div>
                    <div class="ds-com-txt"><?= e($r['comentario']) ?></div>
                    <div class="ds-com-notas"><?php foreach ($NOTAS_ENC as $c => $t): ?><span title="<?= e($NOTAS_ENC_TIP[$c]) ?>"><?= e($t) ?> <b><?= $r[$c] !== null ? (int)$r[$c] : '—' ?></b></span><?php endforeach; ?></div>
                    <?= botonesModo((int)$r['user_id'], $r['modo']) ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?= bloque('Comentarios', ob_get_clean(), 'ds-ancho') ?>

            <div style="height:10px"></div>
            <?php ob_start(); ?>
            <?php if (!$encResp): ?><p class="ds-nota">Ninguna respuesta en este periodo.</p><?php else: ?>
            <div class="ds-top" style="margin-top:0">
                <input type="search" id="ds-buscar-enc" placeholder="Buscar usuario, app o texto…" style="width:240px">
                <span class="ds-nota" style="margin:0"><?= num(count($encResp)) ?> respuestas (<?= e($RANGOS[$dias]) ?>, las 500 últimas como mucho)</span>
            </div>
            <div class="ds-tabla-env"><table class="ds-t ds-ordenable" id="ds-tabla-enc">
                <thead><tr><th data-tipo="n">Fecha</th><th>Usuario</th><th>App</th>
                    <?php foreach ($NOTAS_ENC as $c => $t): ?><th data-tipo="n" class="ds-num" title="<?= e($NOTAS_ENC_TIP[$c]) ?>"><?= e($t) ?></th><?php endforeach; ?>
                    <th>Qué cambiaría o añadiría</th>
                    <th>Plataforma</th><th>Encuestas</th></tr></thead>
                <tbody><?php foreach ($encResp as $r): ?>
                <tr data-buscar="<?= e(mb_strtolower($r['label'] . ' ' . enc_nombreApp($r['app']) . ' ' . $r['comentario'])) ?>">
                    <td data-v="<?= strtotime($r['respondida']) ?>" title="<?= e($r['respondida']) ?>"><?= e(date('d/m/Y H:i', strtotime($r['respondida']))) ?></td>
                    <td><?= e($r['label']) ?><?php if ($r['modo'] !== 'normal'): ?> <span class="ds-tag ds-tag-shadow"><?= e($MODOS_ENC[$r['modo']]) ?></span><?php endif; ?></td>
                    <td><?= e(enc_nombreApp($r['app'])) ?></td>
                    <?php foreach (ENC_NOTAS as $c): ?><td class="ds-num" data-v="<?= (int)$r[$c] ?>"><?= $r[$c] !== null ? (int)$r[$c] : '—' ?></td><?php endforeach; ?>
                    <td class="ds-coment"><?= $r['comentario'] !== null ? e($r['comentario']) : '<span class="ds-mute">—</span>' ?></td>
                    <td><?= e($NOMBRE_PLAT[$r['plataforma']] ?? (string)$r['plataforma']) ?></td>
                    <td><?= botonesModo((int)$r['user_id'], $r['modo']) ?></td>
                </tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
            <?= bloque('Respuestas', ob_get_clean(), 'ds-ancho') ?>

            <div style="height:10px"></div>
            <?php ob_start(); ?>
            <?php if (!$encModerados): ?><p class="ds-nota">Ninguno.</p><?php else: ?>
            <div class="ds-tabla-env"><table class="ds-t">
                <thead><tr><th>Usuario</th><th>Estado</th><th>Desde</th><th>Por</th><th>Cambiar</th></tr></thead>
                <tbody><?php foreach ($encModerados as $m): ?>
                <tr><td><?= e($m['label']) ?></td><td><?= e($MODOS_ENC[$m['modo']] ?? $m['modo']) ?></td>
                    <td><?= $m['cambiado'] ? e(date('d/m/Y', strtotime($m['cambiado']))) : '—' ?></td><td><?= e($m['por'] ?? '—') ?></td>
                    <td><?= botonesModo((int)$m['user_id'], $m['modo']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
            <p class="ds-nota">Cada encuesta pregunta por una app al azar: <?= count(ENC_NOTAS) ?> notas del 1 al 5 (<?= ENC_PUNTOS ?> puntos) y un comentario opcional (<?= ENC_PUNTOS_EXTRA ?> más si tiene <?= ENC_MIN_COMENTARIO ?> letras o más).
                Normal: como mucho una cada <?= ENC_DIAS ?> días. <b>Shadow ban</b>: una cada <?= ENC_DIAS_SHADOW ?> días como mucho (unas 4 veces menos); no se entera.
                <b>Bloqueado</b>: no le sale ninguna (la que tuviera sin responder se anula). Se cambia en la BD que estás viendo (<?= e($fuentes[$fuenteSel]['nombre']) ?>).</p>
            <?= bloque('Usuarios con shadow ban o bloqueados', ob_get_clean(), 'ds-ancho') ?>
            <?php endif; ?>
        </section>

        </div>
    </div>
</div>

<script>
(function () {
    /* Botones de fuente y periodo: llevan la pestaña abierta en el #. */
    document.querySelectorAll('[data-ir]').forEach(function (b) {
        b.addEventListener('click', function () { location.href = b.getAttribute('data-ir') + location.hash; });
    });
    /* Pestañas (la abierta va en el #, para recargar sin perderla). Al
       cambiar, arriba del todo: la cabecera se queda pegada. */
    var tabs = document.querySelectorAll('menu[role=tablist] > li');
    function abrir(id) {
        if (!document.getElementById('p-' + id)) id = 'resumen';
        tabs.forEach(function (t) { t.setAttribute('aria-selected', t.dataset.tab === id ? 'true' : 'false'); });
        document.querySelectorAll('.ds-panel').forEach(function (p) { p.classList.toggle('on', p.id === 'p-' + id); });
    }
    tabs.forEach(function (t) {
        t.addEventListener('click', function () {
            history.replaceState(null, '', '#' + t.dataset.tab); abrir(t.dataset.tab); window.scrollTo(0, 0);
        });
    });
    abrir(location.hash.slice(1));
    /* Un enlace o "atrás" que solo cambia el # no recarga la página. */
    window.addEventListener('hashchange', function () { abrir(location.hash.slice(1)); });

    /* Ordenar tablas por columna (clic en la cabecera; la flechita dice
       hacia dónde). */
    document.querySelectorAll('table.ds-ordenable').forEach(function (tabla) {
        var ths = tabla.querySelectorAll('thead th');
        ths.forEach(function (th, i) {
            th.addEventListener('click', function () {
                var asc = th.dataset.orden !== 'asc';
                ths.forEach(function (o) { delete o.dataset.orden; });
                th.dataset.orden = asc ? 'asc' : 'desc';
                var cuerpo = tabla.tBodies[0];
                var filas = Array.prototype.slice.call(cuerpo.rows);
                var num = th.dataset.tipo === 'n';
                filas.sort(function (a, b) {
                    var ca = a.cells[i], cb = b.cells[i];
                    var va = ca.dataset.v !== undefined ? ca.dataset.v : ca.textContent.trim();
                    var vb = cb.dataset.v !== undefined ? cb.dataset.v : cb.textContent.trim();
                    var r = num ? (parseFloat(va) - parseFloat(vb)) : String(va).localeCompare(String(vb), 'es');
                    return asc ? r : -r;
                });
                filas.forEach(function (f) { cuerpo.appendChild(f); });
            });
        });
    });

    /* Aviso al pasar el ratón por algo con data-tip (barras, mapas,
       repartos, flechas): sale al entrar y sigue al ratón, por encima (o
       por debajo si no cabe) y sin salirse por los lados. Un solo oyente
       para toda la página. */
    var tip = document.createElement('div');
    tip.id = 'ds-tip';
    document.body.appendChild(tip);
    var actual = null;
    function moverTip(ev) {
        var r = tip.getBoundingClientRect();
        var x = Math.max(4, Math.min(ev.clientX - r.width / 2, window.innerWidth - r.width - 4));
        var y = ev.clientY - r.height - 10;
        if (y < 4) y = ev.clientY + 18;
        tip.style.left = x + 'px'; tip.style.top = y + 'px';
    }
    document.addEventListener('mouseover', function (ev) {
        var el = ev.target.closest ? ev.target.closest('[data-tip]') : null;
        if (el === actual) return;
        actual = el;
        if (!el) { tip.style.display = 'none'; return; }
        tip.textContent = el.dataset.tip; tip.style.display = 'block'; moverTip(ev);
    });
    document.addEventListener('mousemove', function (ev) { if (actual) moverTip(ev); });
    document.addEventListener('mouseleave', function () { actual = null; tip.style.display = 'none'; });

    /* Buscar en una tabla (usuarios / respuestas de las encuestas). */
    [['ds-buscar', '#ds-tabla-usuarios'], ['ds-buscar-enc', '#ds-tabla-enc']].forEach(function (p) {
        var caja = document.getElementById(p[0]);
        if (caja) caja.addEventListener('input', function () {
            var t = caja.value.trim().toLowerCase();
            document.querySelectorAll(p[1] + ' tbody tr').forEach(function (f) {
                f.style.display = (!t || f.dataset.buscar.indexOf(t) !== -1) ? '' : 'none';
            });
        });
    });
})();
</script>
</body>
</html>
