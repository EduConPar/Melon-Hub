<?php
/* ──────────────────────────────────────────────────────────────────────
   POST: tiempo en cada app (assets/js/uso-apps.js).
   Cuerpo: {"p":"web|electron|movil|app-movil",
            "b":[{"d":"AAAA-MM-DD", "a":{"<app>":[segundos, aperturas]},
                  "h":{"<hora 0-23>":segundos}}, …]}
   Un bloque por día (lo guardado en el navegador de días anteriores va
   en el mismo envío). También vale el formato de antes, de un solo día
   ({"a":{"<app>":{"s":…,"n":…}}, "h":{…}, "d":…}), por los navegadores
   que aún tengan el JS viejo en caché.
   Llega como mucho cada 15 min por escritorio abierto (y al cerrar, por
   sendBeacon, si pasa de 1 min).

   Topes (para que un cliente roto o tramposo no infle las cifras): por
   hora, 3600 s; por día, 86400 s; también en la BD, sumando con LEAST:
   así PC y móvil abiertos a la vez no pasan de 60 min en una hora.
   Días aceptados: de 7 días atrás a mañana (el navegador manda su día
   local; lo guardado de otra visita puede llegar días después).
   Dos consultas como mucho (una por tabla), no una por fila.
   ────────────────────────────────────────────────────────────────────── */
define('MELON_DB_RAPIDO', true);
require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__, 2) . '/db.php';
require_once __DIR__ . '/comun.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Solo POST', 405);
$u = requireAuth();
/* El cuerpo puede ser lo único que manda sendBeacon: no hay más que
   leer y la sesión no se toca, así que se suelta ya (no bloquea las
   demás peticiones del mismo usuario). */
session_write_close();

$d = jsonBody();
$plat = (string)($d['p'] ?? 'web');
if (!in_array($plat, ['web', 'electron', 'movil', 'app-movil'], true)) $plat = 'web';

/* Bloques por día (formato nuevo) o uno solo (el de antes). */
$bloques = [];
if (is_array($d['b'] ?? null)) {
    foreach (array_slice($d['b'], 0, 8) as $b) if (is_array($b)) $bloques[] = $b;
} else {
    $a = [];
    foreach ((is_array($d['a'] ?? null) ? $d['a'] : []) as $k => $v) if (is_array($v)) $a[$k] = [$v['s'] ?? 0, $v['n'] ?? 0];
    $bloques[] = ['d' => $d['d'] ?? '', 'a' => $a, 'h' => $d['h'] ?? []];
}

const USO_MAX_HORA = 3600;
const USO_MAX_DIA  = 86400;
$hoy = date('Y-m-d');
$filasApps = [];   /* [dia, app, s, n] */
$filasHoras = [];  /* [dia, hora, s] */
foreach ($bloques as $b) {
    /* El día del navegador (su hora local, como las horas): de 7 días
       atrás a mañana; si no, hoy. */
    $dia = (string)($b['d'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dia)) $dia = $hoy;
    $dif = (strtotime($dia) - strtotime($hoy)) / 86400;
    if ($dif < -7 || $dif > 1) continue;

    $totalHoras = 0;
    foreach ((is_array($b['h'] ?? null) ? $b['h'] : []) as $h => $s) {
        $h = (int)$h; $s = max(0, min(USO_MAX_HORA, (int)$s));
        if ($h < 0 || $h > 23 || $s === 0) continue;
        $filasHoras[] = [$dia, $h, $s];
        $totalHoras += $s;
    }
    /* Lo de las apps no puede pasar de lo de las horas de ese bloque (es
       el mismo tiempo, contado de dos formas); sin horas (JS viejo con un
       envío roto), el tope del día. */
    $queda = $totalHoras ?: USO_MAX_DIA;
    $n = 0;
    foreach ((is_array($b['a'] ?? null) ? $b['a'] : []) as $k => $v) {
        $k = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string)$k));
        if ($k === '' || strlen($k) > 32 || !is_array($v)) continue;
        $s = max(0, min($queda, (int)($v[0] ?? 0)));
        $ap = max(0, min(200, (int)($v[1] ?? 0)));
        if ($s === 0 && $ap === 0) continue;
        $queda -= $s;
        $filasApps[] = [$dia, $k, $s, $ap];
        if (++$n >= 40) break;
    }
}
if (!$filasApps && !$filasHoras) jsonResponse(['ok' => true]);

try {
    melon_usoEsquema($pdo);
    $id = userIdByKeyUso($pdo, $u['key']);
    if (!$id) jsonError('Usuario no encontrado', 404);
    if ($filasApps) {
        $vals = []; $args = [];
        foreach ($filasApps as [$dia, $k, $s, $ap]) { $vals[] = '(?, ?, ?, ?, ?, ?)'; array_push($args, $id, $dia, $k, $plat, $s, $ap); }
        $pdo->prepare("INSERT INTO uso_apps (user_id, dia, app, plataforma, segundos, aperturas) VALUES " . implode(',', $vals) . "
                       ON DUPLICATE KEY UPDATE segundos = LEAST(" . USO_MAX_DIA . ", segundos + VALUES(segundos)),
                                               aperturas = aperturas + VALUES(aperturas)")->execute($args);
    }
    if ($filasHoras) {
        $vals = []; $args = [];
        foreach ($filasHoras as [$dia, $h, $s]) { $vals[] = '(?, ?, ?, ?)'; array_push($args, $id, $dia, $h, $s); }
        $pdo->prepare("INSERT INTO uso_horas (user_id, dia, hora, segundos) VALUES " . implode(',', $vals) . "
                       ON DUPLICATE KEY UPDATE segundos = LEAST(" . USO_MAX_HORA . ", segundos + VALUES(segundos))")->execute($args);
    }
    jsonResponse(['ok' => true]);
} catch (Throwable $e) {
    require_once dirname(__DIR__) . '/php/esquema.php';
    melon_esquemaRevisar($e);
    error_log('[uso] ' . $e->getMessage());
    jsonError('Error al guardar', 500);
}

function userIdByKeyUso(PDO $pdo, string $key): int {
    $st = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ? OR CONCAT('user', id) = ? LIMIT 1");
    $st->execute([$key, $key]);
    return (int)$st->fetchColumn();
}
