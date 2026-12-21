<?php
/**
 * assets/mascota/api.php
 * Endpoint AJAX de la mascota. Las reglas del juego están en nucleo.php.
 *
 * Lectura:   get, estado, heartbeat, get-foods, get-memoria, pregunta
 * Cuidados:  feed, acariciar, banar, dormir
 * Despensa:  cocinar, comprar
 * Juegos:    juego-inicio, juego-fin   (Tenis y Escondite del escritorio)
 * Preguntas: responder (= save-memoria), pregunta-luego
 * Huevo:     warm, hatch, break-egg, set-skin
 * Otros:     rename, reset-death, delete
 *
 * Las acciones que cambian algo devuelven `m` (la mascota ya actualizada)
 * y `eventos` (subidas de nivel, retos cumplidos, racha) para que el
 * escritorio los enseñe.
 */

header('Content-Type: application/json; charset=utf-8');
@ini_set('display_errors', '0');

require_once __DIR__ . '/../../assets/config.php';
require_once __DIR__ . '/../../db.php';
/* `userIdByKey()` vive en theme-helpers: resuelve $_SESSION['user']
   (slug) → user_id (int). */
require_once __DIR__ . '/../../assets/themes/theme-helpers.php';
require_once __DIR__ . '/nucleo.php';
require_once __DIR__ . '/skins.php';

/* ── Sesión y autenticación ─────────────────────────────────────── */
session_start();
if (empty($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'No autenticado']);
    exit;
}
$userKey = $_SESSION['user'];
if (!isset($loginUsers[$userKey])) {
    http_response_code(403);
    echo json_encode(['error' => 'Usuario inválido']);
    exit;
}
$userId = userIdByKey($userKey);
if (!$userId) {
    http_response_code(500);
    echo json_encode(['error' => 'No se pudo obtener user_id']);
    exit;
}
session_write_close();

try {
    mascotaEsquema($pdo);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Esquema BD: ' . $e->getMessage()]);
    exit;
}

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$body = [];
$raw = file_get_contents('php://input');
if ($raw) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) $body = $decoded;
}

/* Respuestas */
function ok(array $extra = []): void { echo json_encode(['ok' => true] + $extra); }
function nok(string $error, array $extra = []): void { echo json_encode(['ok' => false, 'error' => $error] + $extra); }

/* La mascota viva y nacida, o null con el error ya contestado. */
function mascotaActiva(): ?array {
    global $pdo, $userId;
    $m = mascotaCargar($pdo, $userId);
    if (!$m['eclosionado']) { nok('Es un huevo: todavía no puede hacer eso.'); return null; }
    if (!$m['viva'])        { nok('Tu mascota ha muerto.'); return null; }
    return $m;
}

/* Guarda las barras que cambian (recortadas a 0-100) y la última vez
   que alguien la cuidó (para la muerte por abandono). */
function guardarBarras(array $vals): void {
    global $pdo, $userId;
    $vals = array_map(fn($v) => mascotaClamp((int)$v), $vals);
    $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($vals)));
    $pdo->prepare("UPDATE mascotas SET $set, ultima_vez = NOW() WHERE user_id = ?")
        ->execute([...array_values($vals), $userId]);
}

function mFresca(): array {
    global $pdo, $userId;
    return mascotaCargar($pdo, $userId);
}

/* Segundos que faltan para poder repetir algo (0 = ya se puede). */
function espera(?string $desde, int $segundos): int {
    if (!$desde) return 0;
    return max(0, strtotime($desde) + $segundos - time());
}

/* ¿Toca una pregunta? (escena del foco: como mucho cada 2 h y si
   quedan por responder). Va en get y heartbeat para que el
   escritorio no tenga que preguntarlo aparte. */
function preguntaLista(array $m): bool {
    return $m['eclosionado'] && $m['viva'] && espera($m['ultima_pregunta'], 7200) <= 0 && preguntasPendientes();
}

/* Claves de preguntas aún sin responder. */
function preguntasPendientes(): array {
    global $pdo, $userId;
    $st = $pdo->prepare("SELECT clave FROM mascota_memoria WHERE user_id = ?");
    $st->execute([$userId]);
    return array_values(array_diff(array_keys(MASCOTA_PREGUNTAS), $st->fetchAll(PDO::FETCH_COLUMN)));
}

try {
    switch ($action) {

    /* ── Lectura ──────────────────────────────────────────────── */
    case 'get':
        $m = mascotaCargar($pdo, $userId);
        ok(['mascota' => $m, 'pending_preguntas' => preguntasPendientes(), 'pregunta_lista' => preguntaLista($m)]);
        break;

    case 'estado':
        ok(mascotaEstado($pdo, $userId));
        break;

    case 'heartbeat': {
        /* Cada 5 min desde el escritorio. El desgaste lo hace
           mascotaCargar; mientras el escritorio está abierto no muere
           (ultima_vez). */
        $m = mascotaCargar($pdo, $userId);
        if ($m['viva'] && $m['eclosionado']) {
            $pdo->prepare("UPDATE mascotas SET ultima_vez = NOW() WHERE user_id = ?")->execute([$userId]);
        }
        ok(['mascota' => $m, 'pregunta_lista' => preguntaLista($m)]);
        break;
    }

    case 'get-foods': {
        /* Para la bandeja rápida del escritorio. */
        mascotaCargar($pdo, $userId);
        $st = $pdo->prepare("SELECT alimento, valor, revelado FROM mascota_gustos WHERE user_id = ?");
        $st->execute([$userId]);
        $g = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $g[$r['alimento']] = (int)$r['revelado'] ? mascotaGustoTexto((int)$r['valor']) : null;
        $des = mascotaDespensa($pdo, $userId);
        $list = [];
        foreach (MASCOTA_FOODS as $slug => $f) {
            $list[] = ['slug' => $slug, 'nombre' => $f['nombre'], 'emoji' => $f['emoji'], 'cat' => $f['cat'],
                       'qty' => $des[$slug] ?? 0, 'gusto' => $g[$slug] ?? null];
        }
        ok(['foods' => $list]);
        break;
    }

    case 'get-memoria': {
        $st = $pdo->prepare("SELECT clave, valor FROM mascota_memoria WHERE user_id = ?");
        $st->execute([$userId]);
        ok(['memoria' => $st->fetchAll(PDO::FETCH_KEY_PAIR)]);
        break;
    }

    /* ── Cuidados ─────────────────────────────────────────────── */
    case 'feed': {
        if (!($m = mascotaActiva())) break;
        $item = (string)($body['alimento'] ?? '');
        if (!isset(MASCOTA_FOODS[$item])) { nok('Alimento no reconocido.'); break; }
        $f = MASCOTA_FOODS[$item];
        if ($m['hambre'] >= 95 && $f['hambre'] > 0) { nok('¡Está lleno! Dáselo luego.', ['lleno' => true]); break; }
        if (!mascotaQuitarItem($pdo, $userId, $item)) { nok('No te queda ' . $f['nombre'] . '.'); break; }

        $st = $pdo->prepare("SELECT valor, revelado FROM mascota_gustos WHERE user_id = ? AND alimento = ?");
        $st->execute([$userId, $item]);
        $g = $st->fetch(PDO::FETCH_ASSOC) ?: ['valor' => 50, 'revelado' => 0];
        $v = (int)$g['valor'];
        [$extra, $reaccion] = $v >= 80 ? [10, 'love'] : ($v >= 60 ? [5, 'like'] : ($v >= 40 ? [0, 'neutral'] : ($v >= 20 ? [-5, 'dislike'] : [-10, 'hate'])));
        $animo = $f['animo'] + $extra;
        /* Antojo del día: si es de esa categoría, el ánimo que gana se
           dobla. */
        $antojo = $f['cat'] === $m['antojo'];
        if ($antojo && $animo > 0) $animo *= 2;
        $hambre = $f['hambre'] + (mascotaRasgo($m, 'gloton') && $f['hambre'] > 0 ? 5 : 0);
        guardarBarras([
            'hambre'    => $m['hambre'] + $hambre,
            'felicidad' => $m['felicidad'] + $animo,
            'energia'   => $m['energia'] + $f['energia'],
            'higiene'   => $m['higiene'] + $f['higiene'],
        ]);
        $eventos = [];
        if (!(int)$g['revelado']) {
            $pdo->prepare("UPDATE mascota_gustos SET revelado = 1 WHERE user_id = ? AND alimento = ?")->execute([$userId, $item]);
            if ($reaccion === 'love') mascotaDiario($pdo, $userId, 'Probó ' . $f['nombre'] . ' por primera vez. ¡Le encanta!');
        }
        mascotaDarXp($pdo, $userId, $reaccion === 'love' ? 5 : 2, $eventos);
        if ($antojo) mascotaReto($pdo, $userId, 'antojo', 1, $eventos);
        mascotaReto($pdo, $userId, 'comidas', 1, $eventos);
        mascotaCuidado($pdo, $userId, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'alimento' => $item, 'nombre' => $f['nombre'], 'emoji' => $f['emoji'],
            'reaccion' => $reaccion, 'gusto' => mascotaGustoTexto($v), 'antojo' => $antojo,
            'cambios' => ['hambre' => $hambre, 'animo' => $animo, 'energia' => $f['energia'], 'higiene' => $f['higiene']]]);
        break;
    }

    case 'acariciar': {
        if (!($m = mascotaActiva())) break;
        /* Se puede acariciar siempre, pero solo da ánimo y XP cada 5 min. */
        if (espera($m['ultima_caricia'], 300) > 0) { ok(['m' => $m, 'eventos' => [], 'cambios' => []]); break; }
        $eventos = [];
        $animo = mascotaRasgo($m, 'carinoso') ? 6 : 3;
        guardarBarras(['felicidad' => $m['felicidad'] + $animo]);
        $pdo->prepare("UPDATE mascotas SET ultima_caricia = NOW() WHERE user_id = ?")->execute([$userId]);
        mascotaDarXp($pdo, $userId, 2, $eventos);
        mascotaReto($pdo, $userId, 'caricias', 1, $eventos);
        mascotaCuidado($pdo, $userId, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'cambios' => ['animo' => $animo]]);
        break;
    }

    case 'banar': {
        if (!($m = mascotaActiva())) break;
        if (($s = espera($m['ultimo_bano'], 3600)) > 0) { nok('Ya está limpio. Otro baño dentro de ' . ceil($s / 60) . ' min.'); break; }
        $eventos = [];
        $higiene = min(100, $m['higiene'] + 50) - $m['higiene'];
        $animo = mascotaRasgo($m, 'presumido') ? 5 : 0;
        guardarBarras(['higiene' => $m['higiene'] + $higiene, 'felicidad' => $m['felicidad'] + $animo]);
        $pdo->prepare("UPDATE mascotas SET ultimo_bano = NOW() WHERE user_id = ?")->execute([$userId]);
        mascotaDarXp($pdo, $userId, 3, $eventos);
        mascotaReto($pdo, $userId, 'bano', 1, $eventos);
        mascotaCuidado($pdo, $userId, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'cambios' => ['higiene' => $higiene, 'animo' => $animo]]);
        break;
    }

    case 'dormir': {
        if (!($m = mascotaActiva())) break;
        if ($m['energia'] >= 90) { nok('No tiene sueño.'); break; }
        if (($s = espera($m['ultimo_sueno'], 7200)) > 0) { nok('Acaba de dormir. Otra siesta dentro de ' . ceil($s / 60) . ' min.'); break; }
        $eventos = [];
        $energia = min(100, $m['energia'] + (mascotaRasgo($m, 'dormilon') ? 60 : 40)) - $m['energia'];
        guardarBarras(['energia' => $m['energia'] + $energia]);
        $pdo->prepare("UPDATE mascotas SET ultimo_sueno = NOW() WHERE user_id = ?")->execute([$userId]);
        mascotaCuidado($pdo, $userId, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'cambios' => ['energia' => $energia]]);
        break;
    }

    /* ── Despensa ─────────────────────────────────────────────── */
    case 'cocinar': {
        if (!($m = mascotaActiva())) break;
        $a = (string)($body['a'] ?? ''); $b = (string)($body['b'] ?? '');
        if ($a === '' || $b === '' || $a === $b) { nok('Elige dos ingredientes distintos.'); break; }
        $des = mascotaDespensa($pdo, $userId);
        if (empty($des[$a]) || empty($des[$b])) { nok('No tienes esos ingredientes.'); break; }
        $plato = null;
        foreach (MASCOTA_RECETAS as [$x, $y, $r]) {
            if (($x === $a && $y === $b) || ($x === $b && $y === $a)) $plato = $r;
        }
        if (!$plato) { nok('Eso no combina… Prueba con otra cosa.', ['sin_receta' => true]); break; }
        mascotaQuitarItem($pdo, $userId, $a);
        mascotaQuitarItem($pdo, $userId, $b);
        mascotaDarItem($pdo, $userId, $plato, 1);
        $eventos = [];
        $st = $pdo->prepare("INSERT IGNORE INTO mascota_recetas (user_id, receta) VALUES (?, ?)");
        $st->execute([$userId, $plato]);
        $nueva = $st->rowCount() > 0;
        if ($nueva) mascotaDiario($pdo, $userId, 'Ha aprendido una receta: ' . MASCOTA_FOODS[$plato]['nombre'] . '.');
        mascotaDarXp($pdo, $userId, $nueva ? 15 : 5, $eventos);
        mascotaReto($pdo, $userId, 'cocinar', 1, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'plato' => $plato, 'nombre' => MASCOTA_FOODS[$plato]['nombre'],
            'emoji' => MASCOTA_FOODS[$plato]['emoji'], 'nueva' => $nueva]);
        break;
    }

    case 'comprar': {
        if (!($m = mascotaActiva())) break;
        $item = (string)($body['item'] ?? '');
        if (!in_array($item, mascotaMercado($userId, $m['nivel']), true)) { nok('Eso no está hoy en el mercado.'); break; }
        $precio = (int)MASCOTA_FOODS[$item]['precio'];
        /* Cobro atómico: solo si llega el saldo. */
        $st = $pdo->prepare("UPDATE usuarios SET autismo = autismo - ? WHERE id = ? AND autismo >= ?");
        $st->execute([$precio, $userId, $precio]);
        if (!$st->rowCount()) { nok('No tienes puntos suficientes.'); break; }
        try { require_once dirname(__DIR__) . '/php/timbre.php'; rt_saldo($userId); } catch (Throwable) {}
        mascotaDarItem($pdo, $userId, $item, 1);
        $st = $pdo->prepare("SELECT autismo FROM usuarios WHERE id = ?");
        $st->execute([$userId]);
        ok(['item' => $item, 'nombre' => MASCOTA_FOODS[$item]['nombre'], 'puntos' => (int)$st->fetchColumn()]);
        break;
    }

    /* ── Juegos del escritorio ────────────────────────────────── */
    case 'juego-inicio': {
        if (!($m = mascotaActiva())) break;
        $juego = (string)($body['juego'] ?? '');
        if (!isset(MASCOTA_JUEGOS[$juego])) { nok('Juego desconocido.'); break; }
        $coste = MASCOTA_JUEGOS[$juego]['energia'];
        if ($m['energia'] < $coste) { nok('Está demasiado cansado para jugar. Déjalo dormir un rato.', ['cansado' => true]); break; }
        if ($m['hambre'] < 15) { nok('Tiene demasiada hambre para jugar.'); break; }
        guardarBarras(['energia' => $m['energia'] - $coste]);
        $token = bin2hex(random_bytes(16));
        $pdo->prepare("DELETE FROM mascota_partidas WHERE user_id = ? AND inicio < DATE_SUB(NOW(), INTERVAL 1 DAY)")->execute([$userId]);
        $pdo->prepare("INSERT INTO mascota_partidas (token, user_id, juego) VALUES (?, ?, ?)")->execute([$token, $userId, $juego]);
        ok(['token' => $token, 'nivel' => $m['nivel'],
            'record' => $juego === 'tenis' ? $m['record_tenis'] : $m['record_escondite'], 'm' => mFresca()]);
        break;
    }

    case 'juego-fin': {
        if (!($m = mascotaActiva())) break;
        $token = (string)($body['token'] ?? '');
        $st = $pdo->prepare("SELECT juego, TIMESTAMPDIFF(SECOND, inicio, NOW()) AS dur FROM mascota_partidas
                             WHERE token = ? AND user_id = ? AND terminada = 0");
        $st->execute([$token, $userId]);
        $p = $st->fetch(PDO::FETCH_ASSOC);
        if (!$p) { nok('Partida no encontrada.'); break; }
        $pdo->prepare("UPDATE mascota_partidas SET terminada = 1 WHERE token = ?")->execute([$token]);
        $dur = (int)$p['dur'] + 1;
        $eventos = [];
        $record = false;
        if ($p['juego'] === 'tenis') {
            /* Golpes: no más de 3 por segundo de partida. */
            $golpes = max(0, min((int)($body['golpes'] ?? 0), $dur * 3, 300));
            $animo  = min(20, 5 + intdiv($golpes, 2));
            $xp     = min(40, 5 + $golpes * 2);
            $pts    = $golpes * 3;
            if ($golpes > $m['record_tenis']) {
                $record = true;
                $pdo->prepare("UPDATE mascotas SET record_tenis = ? WHERE user_id = ?")->execute([$golpes, $userId]);
                mascotaDiario($pdo, $userId, 'Nuevo récord en Tenis: ' . $golpes . ' golpes.');
            }
            mascotaReto($pdo, $userId, 'tenis', $golpes, $eventos);
            $resumen = ['golpes' => $golpes, 'record_antes' => $m['record_tenis']];
        } else {
            /* Escondite: 3 rondas; mejor tiempo en ms (mínimo creíble
               0,4 s) y como mucho una ronda por cada 2 s de partida. */
            $enc   = max(0, min(3, (int)($body['encontrados'] ?? 0), intdiv($dur, 2)));
            $mejor = (int)($body['mejor_ms'] ?? 0);
            $mejor = ($enc > 0 && $mejor >= 400) ? min($mejor, 60000) : 0;
            $animo = 5 + $enc * 4;
            $xp    = 5 + $enc * 8;
            $pts   = $enc * 12;
            if ($mejor && (!$m['record_escondite'] || $mejor < $m['record_escondite'])) {
                $record = true;
                $pdo->prepare("UPDATE mascotas SET record_escondite = ? WHERE user_id = ?")->execute([$mejor, $userId]);
                mascotaDiario($pdo, $userId, 'Nuevo récord en Escondite: lo encontraste en ' . number_format($mejor / 1000, 1, ',', '') . ' s.');
            }
            mascotaReto($pdo, $userId, 'escondite', $enc, $eventos);
            $resumen = ['encontrados' => $enc, 'mejor_ms' => $mejor, 'record_antes' => $m['record_escondite']];
        }
        if (mascotaRasgo($m, 'jugueton')) $animo += 5;
        /* Tope de 100 puntos al día por jugar. */
        $pts = max(0, min($pts, 100 - $m['pts_juegos']));
        if ($pts) {
            mascotaSumarPuntos($pdo, $userId, $pts);
            $pdo->prepare("UPDATE mascotas SET pts_juegos = pts_juegos + ? WHERE user_id = ?")->execute([$pts, $userId]);
        }
        guardarBarras(['felicidad' => $m['felicidad'] + $animo, 'hambre' => $m['hambre'] - 3]);
        mascotaDarXp($pdo, $userId, $xp, $eventos);
        mascotaCuidado($pdo, $userId, $eventos);
        ok(['m' => mFresca(), 'eventos' => $eventos, 'juego' => $p['juego'], 'record' => $record,
            'premios' => ['animo' => $animo, 'pts' => $pts, 'xp' => $xp, 'energia' => -MASCOTA_JUEGOS[$p['juego']]['energia']]] + $resumen);
        break;
    }

    /* ── Preguntas (escena del foco en el escritorio) ─────────── */
    case 'pregunta': {
        /* Una pregunta pendiente si toca (cada 2 h como mucho). `forzar`
           (menú de dev) se salta la espera. */
        $m = mascotaCargar($pdo, $userId);
        if (!$m['eclosionado'] || !$m['viva']) { ok(['pregunta' => null]); break; }
        if (empty($body['forzar']) && espera($m['ultima_pregunta'], 7200) > 0) { ok(['pregunta' => null]); break; }
        $pend = preguntasPendientes();
        if (!$pend) { ok(['pregunta' => null]); break; }
        $clave = $pend[array_rand($pend)];
        ok(['pregunta' => ['clave' => $clave] + MASCOTA_PREGUNTAS[$clave]]);
        break;
    }

    case 'responder':
    case 'save-memoria': {
        $clave = trim((string)($body['clave'] ?? ''));
        $valor = mb_substr(trim((string)($body['valor'] ?? '')), 0, 200);
        if (!isset(MASCOTA_PREGUNTAS[$clave]) || $valor === '') { nok('Datos inválidos'); break; }
        $pdo->prepare("INSERT INTO mascota_memoria (user_id, clave, valor) VALUES (?, ?, ?)
                       ON DUPLICATE KEY UPDATE valor = VALUES(valor), guardado_en = NOW()")->execute([$userId, $clave, $valor]);
        $pdo->prepare("UPDATE mascotas SET ultima_pregunta = NOW() WHERE user_id = ?")->execute([$userId]);
        $eventos = [];
        $m = mascotaCargar($pdo, $userId);
        $xp = 20 + (mascotaRasgo($m, 'curioso') ? 10 : 0);
        if ($m['eclosionado'] && $m['viva']) mascotaDarXp($pdo, $userId, $xp, $eventos);
        ok(['clave' => $clave, 'valor' => $valor, 'eventos' => $eventos, 'xp' => $xp, 'm' => mFresca()]);
        break;
    }

    case 'pregunta-luego':
        /* "Ahora no": vuelve a intentarlo dentro de 1 h. */
        $pdo->prepare("UPDATE mascotas SET ultima_pregunta = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE user_id = ?")->execute([$userId]);
        ok();
        break;

    /* ── Huevo ────────────────────────────────────────────────── */
    case 'warm': {
        $m = mascotaCargar($pdo, $userId);
        if ($m['eclosionado']) { nok('La mascota ya nació — no necesita calor.'); break; }
        if (!$m['viva'])       { nok('El huevo se enfrió y murió.'); break; }
        $t = min(100, $m['temperatura'] + 30);
        $pdo->prepare("UPDATE mascotas SET temperatura = ?, ultima_vez = NOW() WHERE user_id = ?")->execute([$t, $userId]);
        ok(['temperatura' => $t]);
        break;
    }

    case 'hatch': {
        /* Fin de la incubación (3 días) o el botón de dev (`dev`): marca
           eclosionado, pone el nombre y deja todo como recién nacido. */
        $m = mascotaCargar($pdo, $userId);
        if ($m['eclosionado']) { nok('La mascota ya nació.'); break; }
        if (!$m['viva'])       { nok('El huevo está muerto — no puede eclosionar.'); break; }
        if (empty($body['dev']) && $m['segundos_para_eclosion'] !== 0) {
            nok('El huevo aún no está listo para eclosionar.', ['segundos_para_eclosion' => $m['segundos_para_eclosion']]);
            break;
        }
        $nombre = mb_substr(trim((string)($body['nombre'] ?? '')), 0, 40);
        if ($nombre === '') { nok('Nombre requerido para eclosionar.'); break; }
        $pdo->prepare("UPDATE mascotas SET eclosionado = 1, nombre = ?, hambre = 80, felicidad = 80, energia = 80, higiene = 80,
                       xp = 0, racha = 0, racha_dia = NULL, nacio_at = NOW(), desgaste_at = NOW(), ultima_vez = NOW(),
                       dia_actual = NULL, despensa_ini = 0, rasgos = '', record_tenis = 0, record_escondite = 0,
                       pts_juegos = 0, ultima_pregunta = NOW() WHERE user_id = ?")->execute([$nombre, $userId]);
        foreach (['mascota_despensa', 'mascota_retos', 'mascota_diario', 'mascota_recetas'] as $t) {
            $pdo->prepare("DELETE FROM `$t` WHERE user_id = ?")->execute([$userId]);
        }
        mascotaDiario($pdo, $userId, '¡' . $nombre . ' ha nacido!');
        ok(['mascota' => mFresca()]);
        break;
    }

    case 'break-egg': {
        $m = mascotaCargar($pdo, $userId);
        if ($m['eclosionado']) { nok('La mascota ya nació — no es un huevo.'); break; }
        if ($m['viva']) $pdo->prepare("UPDATE mascotas SET viva = 0, ultima_vez = NOW() WHERE user_id = ?")->execute([$userId]);
        ok(['mascota' => mFresca()]);
        break;
    }

    case 'set-skin': {
        /* Elegir qué mascota saldrá del huevo (solo con un huevo vivo y
           una skin que el usuario tenga). */
        $slug = (string)($body['skin'] ?? '');
        if (!in_array($slug, array_column(mascotaSkinsDelUsuario($pdo, $userId), 'slug'), true)) { nok('No tienes esa mascota.'); break; }
        $m = mascotaCargar($pdo, $userId);
        if ($m['eclosionado']) { nok('Tu mascota ya nació: solo se puede elegir mientras es un huevo.'); break; }
        if (!$m['viva'])       { nok('El huevo se enfrió y murió.'); break; }
        $pdo->prepare("UPDATE mascotas SET skin = ? WHERE user_id = ? AND eclosionado = 0")->execute([$slug, $userId]);
        ok(['skin' => $slug]);
        break;
    }

    /* ── Otros ────────────────────────────────────────────────── */
    case 'rename': {
        $nombre = mb_substr(trim((string)($body['nombre'] ?? '')), 0, 60);
        if ($nombre === '') { nok('Nombre vacío'); break; }
        $pdo->prepare("UPDATE mascotas SET nombre = ? WHERE user_id = ?")->execute([$nombre, $userId]);
        ok(['nombre' => $nombre]);
        break;
    }

    case 'reset-death': {
        $m = mascotaCargar($pdo, $userId);
        if ($m['viva']) { nok('La mascota no está muerta.'); break; }
        $pdo->prepare("UPDATE mascotas SET viva = 1, hambre = 30, felicidad = 20, energia = 50, higiene = 50,
                       ultima_vez = NOW(), desgaste_at = NOW() WHERE user_id = ?")->execute([$userId]);
        ok(['mensaje' => 'Mascota revivida con hambre baja.']);
        break;
    }

    case 'delete': {
        /* Solo para testeo: borra todo; la próxima carga crea un huevo. */
        $pdo->beginTransaction();
        foreach (['mascota_memoria', 'mascota_gustos', 'mascota_despensa', 'mascota_recetas', 'mascota_retos',
                  'mascota_diario', 'mascota_partidas', 'mascotas'] as $t) {
            $pdo->prepare("DELETE FROM `$t` WHERE user_id = ?")->execute([$userId]);
        }
        $pdo->commit();
        ok(['mensaje' => 'Mascota eliminada.']);
        break;
    }

    case 'play':
        /* El antiguo "Jugar" (+10 ánimo sin juego): ahora son Tenis y
           Escondite (juego-inicio / juego-fin). */
        http_response_code(410);
        nok('Ahora se juega al Tenis o al Escondite.');
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Acción desconocida: ' . htmlspecialchars($action)]);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage(), 'file' => basename($e->getFile()), 'line' => $e->getLine()]);
}
