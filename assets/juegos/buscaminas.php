<?php
/* ──────────────────────────────────────────────────────────────────────
   BUSCAMINAS (app Juegos; decidido así)
   ──────────────────────────────────────────────────────────────────────
   Tres modos:
     - Tablero del día: UNO, el mismo para todos, y la dificultad sale al
       azar cada día (bm_sorteo; Principiante 9×9/10, Intermedio 16×16/40,
       Experto 30×16/99). Un intento. Día en hora de Madrid, como
       Wordelon. Despejarlo da BM_NIVELES[base] (50 / 100 / 250); si pisas
       una mina, la parte proporcional al % despejado. El % son las
       casillas sin mina destapadas, sin contar la zona que ya sale
       abierta. La clasificación va por % y, a igualdad, por tiempo
       (bm_clasificacion): salen también los que no lo han completado. Al
       acabar el día, los 3 primeros se llevan BM_PREMIOS (+100 / +50 /
       +25), completo o no; se reparten la primera vez que alguien abre
       el Buscaminas otro día (bm_premiar), no hay cron.
     - Infinito: rondas BM_RONDAS; primero sube la dificultad y, ya en
       Experto, baja el tiempo. La ronda 1 da 1 punto y cada ronda superada
       después duplica lo acumulado (1, 2, 4, 8…). Lo de cada ronda va al
       saldo AL SUPERARLA y se sigue solo con la siguiente: perder (mina o
       tiempo) acaba la partida, pero no quita nada. Récord = la ronda más
       alta superada (de siempre).
     - Libre: se juega solo en el navegador (apps/juegos.php), no da
       puntos y aquí no pasa nada.
   Los tableros con puntos los lleva el SERVIDOR: las minas no llegan al
   navegador hasta que la partida acaba, el tiempo lo mide el servidor y
   cada clic es una petición (bm_jugar). Todos empiezan con una zona ya
   abierta y se pueden despejar sin adivinar (buscaminas-gen.php). El
   tiempo de los del día empieza al abrir el tablero.
   Vista para el navegador: una letra por casilla — '.' tapada, 'F'
   bandera, '0'…'8' número; al perder: 'M' mina, 'X' la que explotó,
   'W' bandera mal puesta; al ganar, las minas salen como 'F'.
   ────────────────────────────────────────────────────────────────────── */

require_once __DIR__ . '/buscaminas-gen.php';
require_once dirname(__DIR__) . '/php/esquema.php';   /* melon_esquema */

const BM_TZ = 'Europe/Madrid';
const BM_NIVELES = [
    1 => ['nombre' => 'Principiante', 'w' => 9,  'h' => 9,  'm' => 10, 'base' => 50],
    2 => ['nombre' => 'Intermedio',   'w' => 16, 'h' => 16, 'm' => 40, 'base' => 100],
    3 => ['nombre' => 'Experto',      'w' => 30, 'h' => 16, 'm' => 99, 'base' => 250],
];
const BM_PREMIOS = [100, 50, 25];
/* Los de antes de haber un solo tablero al día (solo entre los que lo
   despejaban): para los días de entonces que queden por repartir. */
const BM_PREMIOS_ANTES = [50, 30, 15];
/* Ronda => [ancho, alto, minas, segundos]. De la 10 en adelante: Experto
   y 30 s menos cada ronda (mínimo 120) (bm_ronda). */
const BM_RONDAS = [
    1 => [8, 8, 8, 150],
    2 => [9, 9, 10, 150],
    3 => [10, 10, 14, 180],
    4 => [12, 12, 20, 210],
    5 => [14, 14, 28, 240],
    6 => [16, 16, 40, 240],
    7 => [20, 16, 55, 300],
    8 => [24, 16, 70, 360],
    9 => [30, 16, 99, 420],
];
/* Lo acumulado se duplica sin tope de juego; esto solo evita desbordar las
   columnas INT (pendientes y el saldo), cosa que pasaría hacia la ronda 32. */
const BM_INF_MAX = 1000000000;

/* 'puntos' es lo que suma superar la ronda: como lo acumulado se duplica,
   1 en la primera y, después, tanto como se lleve (1, 1, 2, 4, 8…). */
function bm_ronda(int $r): array {
    if (isset(BM_RONDAS[$r])) [$w, $h, $m, $s] = BM_RONDAS[$r];
    else { $w = 30; $h = 16; $m = 99; $s = max(120, 420 - 30 * ($r - 9)); }
    return ['w' => $w, 'h' => $h, 'm' => $m, 'seg' => $s, 'puntos' => 1 << min(30, max(0, $r - 2))];
}

function bm_hoy(): string {
    return (new DateTime('now', new DateTimeZone(BM_TZ)))->format('Y-m-d');
}
function bm_ms(): int { return (int)floor(microtime(true) * 1000); }

/* Tablas: una vez por versión de este archivo (assets/php/esquema.php). */
function bm_ensure(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    melon_esquema($pdo, 'buscaminas', __FILE__, function (PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS bm_tableros (
            id     INT AUTO_INCREMENT PRIMARY KEY,
            w      TINYINT NOT NULL,
            h      TINYINT NOT NULL,
            minas  VARCHAR(600) NOT NULL,
            inicio SMALLINT NOT NULL,
            logico TINYINT NOT NULL DEFAULT 1,
            creado TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bm_dias (
            dia        DATE NOT NULL,
            nivel      TINYINT NOT NULL,
            tablero_id INT NOT NULL,
            premiado   TINYINT NOT NULL DEFAULT 0,
            PRIMARY KEY (dia, nivel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* Qué dificultad ha tocado cada día. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS bm_sorteo (
            dia   DATE PRIMARY KEY,
            nivel TINYINT NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bm_partidas (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            user_id    INT NOT NULL,
            modo       VARCHAR(4) NOT NULL,
            dia        DATE NULL,
            nivel      TINYINT NULL,
            ronda      INT NULL,
            tablero_id INT NOT NULL,
            abiertas   VARCHAR(600) NOT NULL,
            banderas   VARCHAR(600) NOT NULL,
            estado     VARCHAR(8) NOT NULL DEFAULT 'jugando',
            explotada  SMALLINT NULL,
            inicio_ms  BIGINT NOT NULL,
            fin_ms     BIGINT NULL,
            ms         INT NULL,
            puntos     INT NOT NULL DEFAULT 0,
            bonus      INT NOT NULL DEFAULT 0,
            UNIQUE KEY uq_dia (user_id, dia, nivel),
            INDEX idx_dia (dia, nivel, estado)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS bm_infinito (
            user_id    INT PRIMARY KEY,
            estado     VARCHAR(9) NOT NULL DEFAULT 'ninguna',
            ronda      INT NOT NULL DEFAULT 0,
            partida_id INT NULL,
            pendientes INT NOT NULL DEFAULT 0,
            mejor      INT NOT NULL DEFAULT 0,
            mejor_en   TIMESTAMP NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* Cuánto de 'pendientes' (lo ganado en la partida) está ya en el
           saldo (bm_infCobrar). */
        $pdo->exec("ALTER TABLE bm_infinito ADD COLUMN IF NOT EXISTS cobrado INT NOT NULL DEFAULT 0");
    });
}

function bm_sumarPuntos(PDO $pdo, int $uid, int $p): void {
    if ($p <= 0) return;
    $pdo->prepare("UPDATE usuarios SET autismo = autismo + ? WHERE id = ?")->execute([$p, $uid]);
    require_once dirname(__DIR__) . '/php/timbre.php';
    rt_saldo($uid);
}

function bm_nuevoTablero(PDO $pdo, int $w, int $h, int $m): int {
    $g = bm_generar($w, $h, $m);
    $pdo->prepare("INSERT INTO bm_tableros (w, h, minas, inicio, logico) VALUES (?,?,?,?,?)")
        ->execute([$w, $h, $g['minas'], $g['inicio'], $g['logico'] ? 1 : 0]);
    return (int)$pdo->lastInsertId();
}
function bm_tablero(PDO $pdo, int $id): array {
    $st = $pdo->prepare("SELECT * FROM bm_tableros WHERE id = ?");
    $st->execute([$id]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) throw new RuntimeException('Tablero no encontrado');
    $t['w'] = (int)$t['w']; $t['h'] = (int)$t['h']; $t['inicio'] = (int)$t['inicio'];
    $t['m'] = substr_count($t['minas'], '1');
    return $t;
}

/* Dificultad del día: al azar la primera vez que alguien la pide (si dos
   llegan a la vez, vale la del primero). No sale de la fecha porque el
   repo es público. */
function bm_nivelDia(PDO $pdo, string $dia): int {
    $st = $pdo->prepare("SELECT nivel FROM bm_sorteo WHERE dia = ?");
    $st->execute([$dia]);
    $nv = $st->fetchColumn();
    if ($nv !== false) return (int)$nv;
    $pdo->prepare("INSERT IGNORE INTO bm_sorteo (dia, nivel) VALUES (?,?)")->execute([$dia, array_rand(BM_NIVELES)]);
    $st->execute([$dia]);
    return (int)$st->fetchColumn();
}

/* Tablero del día de ese nivel (lo genera la primera vez; si dos llegan a
   la vez, gana el primero y el otro tablero queda suelto, sin más). */
function bm_tableroDia(PDO $pdo, string $dia, int $nivel): int {
    $st = $pdo->prepare("SELECT tablero_id FROM bm_dias WHERE dia = ? AND nivel = ?");
    $st->execute([$dia, $nivel]);
    $id = $st->fetchColumn();
    if ($id) return (int)$id;
    $n = BM_NIVELES[$nivel];
    $tid = bm_nuevoTablero($pdo, $n['w'], $n['h'], $n['m']);
    $pdo->prepare("INSERT IGNORE INTO bm_dias (dia, nivel, tablero_id) VALUES (?,?,?)")->execute([$dia, $nivel, $tid]);
    $st->execute([$dia, $nivel]);
    return (int)$st->fetchColumn();
}

/* Partida nueva sobre un tablero, con la zona de inicio ya abierta. */
function bm_crearPartida(PDO $pdo, int $uid, string $modo, int $tid, ?string $dia, ?int $nivel, ?int $ronda): int {
    $t = bm_tablero($pdo, $tid);
    $n = $t['w'] * $t['h'];
    $num = bm_numeros($t['minas'], $t['w'], $t['h']);
    $ab = str_repeat('0', $n);
    bm_abrir($num, $ab, $t['inicio'], $t['w'], $t['h']);
    $pdo->prepare("INSERT INTO bm_partidas (user_id, modo, dia, nivel, ronda, tablero_id, abiertas, banderas, inicio_ms)
                   VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute([$uid, $modo, $dia, $nivel, $ronda, $tid, $ab, str_repeat('0', $n), bm_ms()]);
    return (int)$pdo->lastInsertId();
}

function bm_partida(PDO $pdo, int $id, bool $bloquear = false): ?array {
    $st = $pdo->prepare("SELECT * FROM bm_partidas WHERE id = ?" . ($bloquear ? " FOR UPDATE" : ""));
    $st->execute([$id]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    return $p ?: null;
}

/* Casillas sin mina que ya salen abiertas y las que hay que destapar. */
function bm_porDestapar(array $t): array {
    $n = $t['w'] * $t['h'];
    $ab = str_repeat('0', $n);
    bm_abrir(bm_numeros($t['minas'], $t['w'], $t['h']), $ab, $t['inicio'], $t['w'], $t['h']);
    $ini = substr_count($ab, '1');
    return [$ini, $n - $t['m'] - $ini];
}
/* % despejado con un decimal, hacia abajo (100 solo si está entero). */
function bm_pct(int $abiertas, int $ini, int $total): float {
    return $total > 0 ? intdiv(max(0, $abiertas - $ini) * 1000, $total) / 10 : 100.0;
}

/* Lo que ve el navegador de una partida. */
function bm_vista(PDO $pdo, array $p): array {
    $t = bm_tablero($pdo, (int)$p['tablero_id']);
    $w = $t['w']; $h = $t['h']; $n = $w * $h;
    $num = bm_numeros($t['minas'], $w, $h);
    $v = '';
    $fin = $p['estado'] !== 'jugando';
    for ($i = 0; $i < $n; $i++) {
        $mina = $t['minas'][$i] === '1'; $flag = $p['banderas'][$i] === '1';
        if ($p['abiertas'][$i] === '1') { $v .= (string)$num[$i]; continue; }
        if ($fin && $p['estado'] === 'perdida') {
            if ($p['explotada'] !== null && (int)$p['explotada'] === $i) $v .= 'X';
            elseif ($mina) $v .= $flag ? 'F' : 'M';
            elseif ($flag) $v .= 'W';
            else $v .= '.';
            continue;
        }
        if ($fin && $p['estado'] === 'ganada' && $mina) { $v .= 'F'; continue; }
        $v .= $flag ? 'F' : '.';
    }
    $out = [
        'id'      => (int)$p['id'],
        'modo'    => $p['modo'],
        'w'       => $w, 'h' => $h, 'minas' => $t['m'],
        'vista'   => $v,
        'banderas'=> substr_count($p['banderas'], '1'),
        'estado'  => $p['estado'],
        'ms'      => $p['ms'] !== null ? (int)$p['ms'] : bm_ms() - (int)$p['inicio_ms'],
        'puntos'  => (int)$p['puntos'],
    ];
    if ($p['modo'] === 'dia') {
        $out['nivel'] = (int)$p['nivel'];
        $out['nombre'] = BM_NIVELES[(int)$p['nivel']]['nombre'];
        $out['base'] = BM_NIVELES[(int)$p['nivel']]['base'];
        $out['dia'] = $p['dia'];
        [$ini, $total] = bm_porDestapar($t);
        $out['pct'] = bm_pct(substr_count($p['abiertas'], '1'), $ini, $total);
    } else {
        $r = bm_ronda((int)$p['ronda']);
        $out['ronda'] = (int)$p['ronda'];
        $out['limite_ms'] = $r['seg'] * 1000;
        $out['restante_ms'] = max(0, (int)$p['inicio_ms'] + $r['seg'] * 1000 - bm_ms());
        $out['puntosRonda'] = $r['puntos'];
    }
    return $out;
}

/* ── Tablero del día ──────────────────────────────────────────────── */

/* Partida del día de este usuario (una al día), o null. */
function bm_miaDia(PDO $pdo, int $uid, string $dia): ?array {
    $st = $pdo->prepare("SELECT * FROM bm_partidas WHERE user_id = ? AND dia = ? AND modo = 'dia' ORDER BY id LIMIT 1");
    $st->execute([$uid, $dia]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* El tablero de hoy y cómo lo lleva este usuario. */
function bm_dia(PDO $pdo, int $uid): array {
    bm_premiar($pdo);
    $hoy = bm_hoy();
    $p = bm_miaDia($pdo, $uid, $hoy);
    $nv = $p ? (int)$p['nivel'] : bm_nivelDia($pdo, $hoy);
    $n = BM_NIVELES[$nv];
    $puesto = null;
    if ($p) foreach (bm_clasificacion($pdo, $hoy, $nv) as $k => $f) {
        if ($f['user_id'] === $uid) { $puesto = $k + 1; break; }
    }
    return [
        'dia'     => $hoy,
        'nivel'   => $nv, 'nombre' => $n['nombre'], 'w' => $n['w'], 'h' => $n['h'], 'm' => $n['m'], 'base' => $n['base'],
        'estado'  => $p ? $p['estado'] : 'nueva',
        'puesto'  => $puesto,
        'premios' => BM_PREMIOS,
        'partida' => $p ? bm_vista($pdo, $p) : null,   /* vista previa del menú */
    ];
}

/* Clasificación de un tablero del día: primero quien más ha despejado y, a
   igualdad, quien ha tardado menos (luego, quien acabó antes). Entran los
   que lo tienen a medias (su tiempo sigue corriendo) y los que pisaron
   una mina; no, los que no han destapado nada. Como el tablero es el
   mismo, ordenar por casillas abiertas es ordenar por %. */
function bm_clasificacion(PDO $pdo, string $dia, int $nivel): array {
    $st = $pdo->prepare("SELECT tablero_id FROM bm_dias WHERE dia = ? AND nivel = ?");
    $st->execute([$dia, $nivel]);
    $tid = (int)$st->fetchColumn();
    if (!$tid) return [];
    [$ini, $total] = bm_porDestapar(bm_tablero($pdo, $tid));
    $st = $pdo->prepare("SELECT id, user_id, estado, COALESCE(ms, ? - inicio_ms) AS t,
                                CHAR_LENGTH(REPLACE(abiertas, '0', '')) AS ab
                           FROM bm_partidas WHERE dia = ? AND nivel = ? AND modo = 'dia'
                         HAVING ab > ? OR estado = 'ganada'
                          ORDER BY ab DESC, t ASC, fin_ms ASC");
    $st->execute([bm_ms(), $dia, $nivel, $ini]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $out[] = ['id' => (int)$f['id'], 'user_id' => (int)$f['user_id'], 'estado' => $f['estado'],
                  'ms' => (int)$f['t'], 'pct' => bm_pct((int)$f['ab'], $ini, $total)];
    }
    return $out;
}

/* Abre (o retoma) el tablero del día. */
function bm_abrirDia(PDO $pdo, int $uid): array {
    $hoy = bm_hoy();
    $p = bm_miaDia($pdo, $uid, $hoy);
    if (!$p) {
        $nivel = bm_nivelDia($pdo, $hoy);
        $tid = bm_tableroDia($pdo, $hoy, $nivel);
        try { $p = bm_partida($pdo, bm_crearPartida($pdo, $uid, 'dia', $tid, $hoy, $nivel, null)); }
        catch (PDOException $e) {   /* doble clic: ya la creó la otra petición */
            $p = bm_miaDia($pdo, $uid, $hoy);
            if (!$p) throw $e;
        }
    }
    return bm_vista($pdo, $p);
}

/* Premios por puesto de los días que ya acabaron y no se han repartido. */
function bm_premiar(PDO $pdo): void {
    $st = $pdo->prepare("SELECT dia, nivel FROM bm_dias WHERE premiado = 0 AND dia < ?");
    $st->execute([bm_hoy()]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $pdo->beginTransaction();
        try {
            $l = $pdo->prepare("SELECT premiado FROM bm_dias WHERE dia = ? AND nivel = ? FOR UPDATE");
            $l->execute([$d['dia'], $d['nivel']]);
            if ((int)$l->fetchColumn() === 1) { $pdo->commit(); continue; }
            /* Sin sorteo = día de cuando había tres tableros: con las
               reglas de entonces (solo los que lo despejaron). */
            $s = $pdo->prepare("SELECT COUNT(*) FROM bm_sorteo WHERE dia = ?");
            $s->execute([$d['dia']]);
            $nuevo = (int)$s->fetchColumn() > 0;
            $premios = $nuevo ? BM_PREMIOS : BM_PREMIOS_ANTES;
            $tabla = bm_clasificacion($pdo, $d['dia'], (int)$d['nivel']);
            if (!$nuevo) $tabla = array_values(array_filter($tabla, fn($f) => $f['estado'] === 'ganada'));
            foreach (array_slice($tabla, 0, count($premios)) as $k => $p) {
                $pdo->prepare("UPDATE bm_partidas SET bonus = ? WHERE id = ?")->execute([$premios[$k], $p['id']]);
                bm_sumarPuntos($pdo, $p['user_id'], $premios[$k]);
            }
            $pdo->prepare("UPDATE bm_dias SET premiado = 1 WHERE dia = ? AND nivel = ?")->execute([$d['dia'], $d['nivel']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[buscaminas] premios: ' . $e->getMessage());
        }
    }
}

/* ── Jugar (del día o infinito) ───────────────────────────────────── */

/* Un clic: tipo abrir | acorde (sobre un número con sus banderas puestas,
   abre las vecinas) | bandera (pone o quita). Devuelve la vista y lo que
   ha pasado ('ganados' = puntos sumados ahora al saldo). */
function bm_jugar(PDO $pdo, int $uid, int $id, string $tipo, int $celda): array {
    $pdo->beginTransaction();
    try {
        $p = bm_partida($pdo, $id, true);
        if (!$p || (int)$p['user_id'] !== $uid) throw new InvalidArgumentException('Partida no encontrada');
        $ganados = 0;
        if ($p['estado'] === 'jugando' && $p['modo'] === 'inf' && bm_infCaducada($p)) {
            bm_infPerder($pdo, $uid, $p, null);
            $p = bm_partida($pdo, $id);
        }
        if ($p['estado'] !== 'jugando') {
            $pdo->commit();
            return ['partida' => bm_vista($pdo, $p), 'ganados' => 0];
        }
        $t = bm_tablero($pdo, (int)$p['tablero_id']);
        $w = $t['w']; $h = $t['h']; $n = $w * $h;
        if ($celda < 0 || $celda >= $n) throw new InvalidArgumentException('Casilla no válida');
        $num = bm_numeros($t['minas'], $w, $h);
        $ab = $p['abiertas']; $fl = $p['banderas'];
        $boom = null;

        if ($tipo === 'bandera') {
            if ($ab[$celda] !== '1') $fl[$celda] = $fl[$celda] === '1' ? '0' : '1';
        } else {
            $abrir = [];
            if ($tipo === 'abrir') {
                if ($ab[$celda] !== '1' && $fl[$celda] !== '1') $abrir[] = $celda;
            } elseif ($tipo === 'acorde') {
                if ($ab[$celda] === '1' && $num[$celda] > 0) {
                    $vec = bm_vecinas($celda, $w, $h);
                    $f = 0;
                    foreach ($vec as $v) if ($fl[$v] === '1') $f++;
                    if ($f === $num[$celda]) foreach ($vec as $v) if ($ab[$v] !== '1' && $fl[$v] !== '1') $abrir[] = $v;
                }
            }
            foreach ($abrir as $c) {
                if ($t['minas'][$c] === '1') { $boom = $c; break; }
                bm_abrir($num, $ab, $c, $w, $h);
            }
            /* Lo que se abre deja de tener bandera. */
            for ($i = 0; $i < $n; $i++) if ($ab[$i] === '1') $fl[$i] = '0';
        }
        $pdo->prepare("UPDATE bm_partidas SET abiertas = ?, banderas = ? WHERE id = ?")->execute([$ab, $fl, $id]);
        $p['abiertas'] = $ab; $p['banderas'] = $fl;

        $fin = bm_ms();
        if ($boom !== null) {
            if ($p['modo'] === 'dia') {
                /* Parte proporcional a lo despejado. */
                [$ini, $total] = bm_porDestapar($t);
                $base = BM_NIVELES[(int)$p['nivel']]['base'];
                $ganados = intdiv($base * max(0, substr_count($ab, '1') - $ini), max(1, $total));
                $pdo->prepare("UPDATE bm_partidas SET estado = 'perdida', explotada = ?, fin_ms = ?, ms = ?, puntos = ? WHERE id = ?")
                    ->execute([$boom, $fin, $fin - (int)$p['inicio_ms'], $ganados, $id]);
                bm_sumarPuntos($pdo, $uid, $ganados);
            } else {
                bm_infPerder($pdo, $uid, $p, $boom);
            }
        } elseif (substr_count($ab, '1') === $n - $t['m']) {
            $ms = $fin - (int)$p['inicio_ms'];
            if ($p['modo'] === 'dia') {
                $ganados = BM_NIVELES[(int)$p['nivel']]['base'];
                $pdo->prepare("UPDATE bm_partidas SET estado = 'ganada', fin_ms = ?, ms = ?, puntos = ? WHERE id = ?")
                    ->execute([$fin, $ms, $ganados, $id]);
                bm_sumarPuntos($pdo, $uid, $ganados);
            } else {
                /* Ronda superada: lo suyo, al saldo ya. Queda 'superada'
                   hasta que el navegador pide la siguiente (sigue solo). */
                $r = bm_ronda((int)$p['ronda']);
                $pdo->prepare("UPDATE bm_partidas SET estado = 'ganada', fin_ms = ?, ms = ?, puntos = ? WHERE id = ?")
                    ->execute([$fin, $ms, $r['puntos'], $id]);
                $pdo->prepare("UPDATE bm_infinito SET estado = 'superada', pendientes = LEAST(pendientes + ?, ?),
                                      mejor = GREATEST(mejor, ?), mejor_en = IF(? > mejor, NOW(), mejor_en)
                                WHERE user_id = ?")
                    ->execute([$r['puntos'], BM_INF_MAX, (int)$p['ronda'], (int)$p['ronda'], $uid]);
                $ganados = bm_infCobrar($pdo, $uid);
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    $res = ['partida' => bm_vista($pdo, bm_partida($pdo, $id)), 'ganados' => $ganados];
    if ($res['partida']['modo'] === 'inf') $res['infinito'] = bm_infEstado($pdo, $uid);
    return $res;
}

/* ── Infinito ─────────────────────────────────────────────────────── */

function bm_infCaducada(array $p): bool {
    return bm_ms() > (int)$p['inicio_ms'] + bm_ronda((int)$p['ronda'])['seg'] * 1000;
}

/* Pasa al saldo lo ganado en la partida que aún no esté cobrado y lo
   devuelve. Lo normal es que solo sea la ronda recién superada; las
   partidas de cuando se cobraba al retirarse se ponen al día aquí. El
   WHERE evita cobrarlo dos veces si llegan dos peticiones a la vez. */
function bm_infCobrar(PDO $pdo, int $uid): int {
    $f = bm_infFila($pdo, $uid);
    $p = (int)$f['pendientes'] - (int)$f['cobrado'];
    if ($p <= 0) return 0;
    $st = $pdo->prepare("UPDATE bm_infinito SET cobrado = pendientes WHERE user_id = ? AND pendientes = ? AND cobrado = ?");
    $st->execute([$uid, $f['pendientes'], $f['cobrado']]);
    if (!$st->rowCount()) return 0;
    bm_sumarPuntos($pdo, $uid, $p);
    return $p;
}

/* Se acabó: mina ($boom) o tiempo (null). Lo ganado no se pierde. */
function bm_infPerder(PDO $pdo, int $uid, array $p, ?int $boom): void {
    $fin = bm_ms();
    $pdo->prepare("UPDATE bm_partidas SET estado = 'perdida', explotada = ?, fin_ms = ?, ms = ? WHERE id = ?")
        ->execute([$boom, $fin, $fin - (int)$p['inicio_ms'], (int)$p['id']]);
    $pdo->prepare("UPDATE bm_infinito SET estado = 'perdida' WHERE user_id = ?")->execute([$uid]);
    bm_infCobrar($pdo, $uid);
}

function bm_infFila(PDO $pdo, int $uid, bool $bloquear = false): array {
    $pdo->prepare("INSERT IGNORE INTO bm_infinito (user_id) VALUES (?)")->execute([$uid]);
    $st = $pdo->prepare("SELECT * FROM bm_infinito WHERE user_id = ?" . ($bloquear ? " FOR UPDATE" : ""));
    $st->execute([$uid]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/* ¿El récord es de la partida en marcha (ha superado el que tenía)? Con
   él igualado pero sin pasar, no: ya había ganado esa ronda en una partida
   anterior (la actual empieza en su última ronda 1). Así el ranking de la
   derecha sabe si seguir enseñando el récord de antes. */
function bm_infBatido(PDO $pdo, int $uid, array $f): bool {
    $mejor = (int)$f['mejor'];
    $llevo = $f['estado'] === 'superada' ? (int)$f['ronda'] : (int)$f['ronda'] - 1;
    if ($mejor <= 0 || $llevo < $mejor) return false;
    $st = $pdo->prepare("SELECT 1 FROM bm_partidas WHERE user_id = ? AND modo = 'inf' AND estado = 'ganada' AND ronda >= ?
                            AND id < (SELECT MAX(id) FROM bm_partidas WHERE user_id = ? AND modo = 'inf' AND ronda = 1) LIMIT 1");
    $st->execute([$uid, $mejor, $uid]);
    return !$st->fetchColumn();
}

/* Estado del infinito: ninguna (sin partida), jugando, superada (entre
   una ronda y la siguiente), perdida (se puede empezar otra; 'retirada',
   de cuando se podía, es lo mismo). 'pendientes' = lo ganado en la
   partida (ya cobrado). */
function bm_infEstado(PDO $pdo, int $uid): array {
    $f = bm_infFila($pdo, $uid);
    /* Si se le acabó el tiempo con la ventana cerrada, se cierra aquí. */
    if ($f['estado'] === 'jugando' && $f['partida_id']) {
        $p = bm_partida($pdo, (int)$f['partida_id']);
        if ($p && $p['estado'] === 'jugando' && bm_infCaducada($p)) {
            bm_infPerder($pdo, $uid, $p, null);
            $f = bm_infFila($pdo, $uid);
        }
    }
    $out = [
        'estado'     => $f['estado'],
        'ronda'      => (int)$f['ronda'],
        'pendientes' => (int)$f['pendientes'],
        'mejor'      => (int)$f['mejor'],
        'batido'     => bm_infBatido($pdo, $uid, $f),
        'partida'    => $f['partida_id'] ? bm_vista($pdo, bm_partida($pdo, (int)$f['partida_id'])) : null,
    ];
    $sig = bm_ronda((int)$f['ronda'] + 1);
    $out['siguiente'] = ['ronda' => (int)$f['ronda'] + 1] + $sig;
    return $out;
}

/* Empezar desde la ronda 1 (si no hay una en marcha) o pasar a la
   siguiente tras superar una. */
function bm_infAvanzar(PDO $pdo, int $uid, bool $continuar): array {
    $pdo->beginTransaction();
    try {
        $f = bm_infFila($pdo, $uid, true);
        if ($continuar) {
            if ($f['estado'] !== 'superada') throw new InvalidArgumentException('No hay ninguna ronda superada');
            $ronda = (int)$f['ronda'] + 1;
            bm_infCobrar($pdo, $uid);
        } else {
            if (in_array($f['estado'], ['jugando', 'superada'], true)) throw new InvalidArgumentException('Ya tienes una partida en marcha');
            $ronda = 1;
            $pdo->prepare("UPDATE bm_infinito SET pendientes = 0, cobrado = 0 WHERE user_id = ?")->execute([$uid]);
        }
        $r = bm_ronda($ronda);
        $tid = bm_nuevoTablero($pdo, $r['w'], $r['h'], $r['m']);
        $pid = bm_crearPartida($pdo, $uid, 'inf', $tid, null, null, $ronda);
        $pdo->prepare("UPDATE bm_infinito SET estado = 'jugando', ronda = ?, partida_id = ? WHERE user_id = ?")
            ->execute([$ronda, $pid, $uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return bm_infEstado($pdo, $uid);
}

/* ── Rankings (menú y panel de la derecha al jugar) ───────────────── */

/* Datos públicos de unos usuarios: user_key (para el marco con
   data-marco-user), nombre y ruta de la foto (relativa a la raíz). */
function bm_usuarios(PDO $pdo, array $ids): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, label, user_key FROM usuarios WHERE id IN ($in)");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $label = (string)($u['label'] ?: $u['user_key']);
        $foto = function_exists('getUserImage') ? (string)getUserImage($label) : '';
        $out[(int)$u['id']] = ['key' => (string)$u['user_key'], 'nombre' => $label, 'foto' => $foto !== '' ? $foto : null];
    }
    return $out;
}

/* Récords del infinito de todos (ronda más alta superada), de mayor a
   menor; a igualdad, quien llegó antes. El navegador mete ahí la partida
   en marcha del que juega para ver a quién va adelantando. */
function bm_rankingInf(PDO $pdo, int $uid): array {
    $rows = $pdo->query("SELECT user_id, mejor FROM bm_infinito WHERE mejor > 0 ORDER BY mejor DESC, mejor_en ASC")->fetchAll(PDO::FETCH_ASSOC);
    $us = bm_usuarios($pdo, array_merge(array_column($rows, 'user_id'), [$uid]));
    $lista = [];
    foreach ($rows as $r) {
        if (!isset($us[(int)$r['user_id']])) continue;
        $lista[] = $us[(int)$r['user_id']] + ['valor' => (int)$r['mejor'], 'yo' => (int)$r['user_id'] === $uid];
    }
    return ['lista' => $lista, 'yo' => $us[$uid] ?? null];
}

/* Clasificación entera del tablero de hoy. */
function bm_rankingDia(PDO $pdo, int $uid): array {
    $hoy = bm_hoy();
    $p = bm_miaDia($pdo, $uid, $hoy);
    $filas = bm_clasificacion($pdo, $hoy, $p ? (int)$p['nivel'] : bm_nivelDia($pdo, $hoy));
    $us = bm_usuarios($pdo, array_column($filas, 'user_id'));
    $lista = [];
    foreach ($filas as $f) {
        if (!isset($us[$f['user_id']])) continue;
        $lista[] = $us[$f['user_id']] + ['pct' => $f['pct'], 'ms' => $f['ms'], 'estado' => $f['estado'], 'yo' => $f['user_id'] === $uid];
    }
    return ['lista' => $lista];
}
