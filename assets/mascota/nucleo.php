<?php
/**
 * assets/mascota/nucleo.php
 * Reglas del juego de la mascota, compartidas por la API (api.php) y la
 * ventana (apps/mascota.php): esquema, desgaste de las barras con el
 * tiempo, cosas del día (ración, antojo, retos, racha), XP y niveles,
 * despensa, mercado y diario. Todo recibe ($pdo, $uid).
 */

require_once __DIR__ . '/foods.php';
require_once __DIR__ . '/../php/esquema.php';

/* ── Esquema ─────────────────────────────────────────────────────────
   Una vez por versión de este archivo (melon_esquema). Las tablas
   viejas (mascotas, mascota_memoria, mascota_gustos) se crean igual
   que antes; lo nuevo son columnas y 4 tablas. */
function mascotaEsquema(PDO $pdo): void {
    melon_esquema($pdo, 'mascota', __FILE__, function (PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascotas` (
            `user_id`      INT NOT NULL,
            `nombre`       VARCHAR(60)  NOT NULL DEFAULT 'Gabriel',
            `skin`         VARCHAR(40)  NOT NULL DEFAULT 'gabriel',
            `hambre`       TINYINT UNSIGNED NOT NULL DEFAULT 80,
            `felicidad`    TINYINT UNSIGNED NOT NULL DEFAULT 80,
            `temperatura`  TINYINT UNSIGNED NOT NULL DEFAULT 80,
            `edad`         INT          NOT NULL DEFAULT 0,
            `viva`         TINYINT(1)   NOT NULL DEFAULT 1,
            `eclosionado`  TINYINT(1)   NOT NULL DEFAULT 0,
            `ultima_vez`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `eclosion_at`  DATETIME     NULL,
            PRIMARY KEY (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_memoria` (
            `user_id` INT NOT NULL, `clave` VARCHAR(40) NOT NULL, `valor` VARCHAR(255) NOT NULL,
            `guardado_en` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`user_id`, `clave`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_gustos` (
            `user_id` INT NOT NULL, `alimento` VARCHAR(40) NOT NULL,
            `valor` TINYINT UNSIGNED NOT NULL DEFAULT 50, `revelado` TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`user_id`, `alimento`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* Columnas que se fueron añadiendo (instalaciones viejas). */
        $cols = [
            'mascota_gustos' => ['revelado' => "TINYINT(1) NOT NULL DEFAULT 0"],
            'mascotas' => [
                'eclosionado'      => "TINYINT(1) NOT NULL DEFAULT 1",
                'temperatura'      => "TINYINT UNSIGNED NOT NULL DEFAULT 80",
                'eclosion_at'      => "DATETIME NULL",
                /* Mecánicas de diciembre de 2026. */
                'energia'          => "TINYINT UNSIGNED NOT NULL DEFAULT 80",
                'higiene'          => "TINYINT UNSIGNED NOT NULL DEFAULT 80",
                'xp'               => "INT NOT NULL DEFAULT 0",
                'rasgos'           => "VARCHAR(80) NOT NULL DEFAULT ''",
                'nacio_at'         => "DATETIME NULL",
                'desgaste_at'      => "DATETIME NULL",
                'dia_actual'       => "DATE NULL",
                'antojo'           => "VARCHAR(12) NOT NULL DEFAULT ''",
                'racha'            => "INT NOT NULL DEFAULT 0",
                'racha_dia'        => "DATE NULL",
                'pts_juegos'       => "INT NOT NULL DEFAULT 0",
                'record_tenis'     => "INT NOT NULL DEFAULT 0",
                'record_escondite' => "INT NOT NULL DEFAULT 0",
                'ultima_pregunta'  => "DATETIME NULL",
                'ultimo_bano'      => "DATETIME NULL",
                'ultima_caricia'   => "DATETIME NULL",
                'ultimo_sueno'     => "DATETIME NULL",
                'despensa_ini'     => "TINYINT(1) NOT NULL DEFAULT 0",
            ],
        ];
        foreach ($cols as $tabla => $lista) {
            foreach ($lista as $col => $def) {
                if (!$pdo->query("SHOW COLUMNS FROM `$tabla` LIKE '$col'")->fetch()) {
                    $pdo->exec("ALTER TABLE `$tabla` ADD COLUMN `$col` $def");
                }
            }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_despensa` (
            `user_id` INT NOT NULL, `item` VARCHAR(40) NOT NULL, `qty` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`user_id`, `item`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_recetas` (
            `user_id` INT NOT NULL, `receta` VARCHAR(40) NOT NULL,
            PRIMARY KEY (`user_id`, `receta`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_retos` (
            `user_id` INT NOT NULL, `dia` DATE NOT NULL, `reto` VARCHAR(20) NOT NULL,
            `progreso` INT NOT NULL DEFAULT 0, `hecho` TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`user_id`, `dia`, `reto`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_diario` (
            `id` INT AUTO_INCREMENT PRIMARY KEY, `user_id` INT NOT NULL,
            `texto` VARCHAR(200) NOT NULL, `creado` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `user_creado` (`user_id`, `creado`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* Partidas de los juegos del escritorio: el servidor apunta cuándo
           empezó cada una para no dar premios a resultados imposibles. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS `mascota_partidas` (
            `token` CHAR(32) NOT NULL PRIMARY KEY, `user_id` INT NOT NULL,
            `juego` VARCHAR(12) NOT NULL, `inicio` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `terminada` TINYINT(1) NOT NULL DEFAULT 0, KEY `user_id` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }, true);
}

/* ── Pequeñas ayudas ─────────────────────────────────────────────── */
function mascotaClamp(int $v): int { return max(0, min(100, $v)); }

function mascotaRasgo(array $m, string $r): bool {
    return in_array($r, explode(',', (string)($m['rasgos'] ?? '')), true);
}

/* [nivel, xp del nivel actual, xp del siguiente (null en el máximo)] */
function mascotaNivel(int $xp): array {
    $n = 1;
    foreach (MASCOTA_NIVELES as $i => $min) if ($xp >= $min) $n = $i + 1;
    return [$n, MASCOTA_NIVELES[$n - 1], MASCOTA_NIVELES[$n] ?? null];
}

function mascotaDiario(PDO $pdo, int $uid, string $texto): void {
    $pdo->prepare("INSERT INTO mascota_diario (user_id, texto) VALUES (?, ?)")->execute([$uid, mb_substr($texto, 0, 200)]);
    /* Solo se enseñan las últimas: guardar 40 de sobra. */
    $pdo->prepare("DELETE FROM mascota_diario WHERE user_id = ? AND id NOT IN (
        SELECT id FROM (SELECT id FROM mascota_diario WHERE user_id = ? ORDER BY id DESC LIMIT 40) t)")
        ->execute([$uid, $uid]);
}

/* Puntos de la tienda (usuarios.autismo) + aviso al timbre para que el
   saldo se refresque en la tienda abierta. */
function mascotaSumarPuntos(PDO $pdo, int $uid, int $p): void {
    if ($p <= 0) return;
    $pdo->prepare("UPDATE usuarios SET autismo = autismo + ? WHERE id = ?")->execute([$p, $uid]);
    try { require_once dirname(__DIR__) . '/php/timbre.php'; rt_saldo($uid); } catch (Throwable) {}
}

function mascotaDarItem(PDO $pdo, int $uid, string $item, int $n = 1): void {
    if ($n === 0 || !isset(MASCOTA_FOODS[$item])) return;
    $pdo->prepare("INSERT INTO mascota_despensa (user_id, item, qty) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE qty = GREATEST(0, qty + VALUES(qty))")->execute([$uid, $item, $n]);
}

/* Quita una unidad; false si no había. */
function mascotaQuitarItem(PDO $pdo, int $uid, string $item): bool {
    $st = $pdo->prepare("UPDATE mascota_despensa SET qty = qty - 1 WHERE user_id = ? AND item = ? AND qty > 0");
    $st->execute([$uid, $item]);
    return $st->rowCount() > 0;
}

function mascotaDespensa(PDO $pdo, int $uid): array {
    $st = $pdo->prepare("SELECT item, qty FROM mascota_despensa WHERE user_id = ? AND qty > 0");
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $q) if (isset(MASCOTA_FOODS[$k])) $out[$k] = (int)$q;
    return $out;
}

/* Gustos 0-100 por comida; se generan al azar la primera vez que se
   necesita cada uno (también las comidas añadidas después). */
function asegurarGustos(PDO $pdo, int $uid): void {
    $st = $pdo->prepare("SELECT alimento FROM mascota_gustos WHERE user_id = ?");
    $st->execute([$uid]);
    $tiene = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    $ins = $pdo->prepare("INSERT IGNORE INTO mascota_gustos (user_id, alimento, valor) VALUES (?, ?, ?)");
    foreach (MASCOTA_FOODS as $slug => $_) {
        if (!isset($tiene[$slug])) $ins->execute([$uid, $slug, random_int(0, 100)]);
    }
}

/* Mercado del día: siempre el mismo para ese usuario y ese día. */
function mascotaMercado(int $uid, int $nivel): array {
    $vendibles = array_keys(array_filter(MASCOTA_FOODS, fn($f) => ($f['precio'] ?? 0) > 0 && empty($f['base'])));
    mt_srand(crc32($uid . '|' . date('Y-m-d') . '|mercado'));
    shuffle($vendibles);
    mt_srand();
    return array_slice($vendibles, 0, $nivel >= 2 ? 4 : 3);
}

/* Etiqueta del gusto (lo que se enseña al usuario una vez revelado). */
function mascotaGustoTexto(int $v): string {
    return $v >= 80 ? 'Le encanta' : ($v >= 60 ? 'Le gusta' : ($v >= 40 ? 'Normal' : ($v >= 20 ? 'No le gusta' : 'Lo odia')));
}

/* ── Retos, XP y racha ───────────────────────────────────────────────
   Las tres devuelven "eventos" para que el cliente los enseñe: el
   escritorio saca un aviso y textos flotantes. */
function mascotaDarXp(PDO $pdo, int $uid, int $xp, array &$eventos): void {
    if ($xp <= 0) return;
    $st = $pdo->prepare("SELECT xp FROM mascotas WHERE user_id = ?");
    $st->execute([$uid]);
    $antes = (int)$st->fetchColumn();
    $pdo->prepare("UPDATE mascotas SET xp = xp + ? WHERE user_id = ?")->execute([$xp, $uid]);
    [$n0] = mascotaNivel($antes);
    [$n1, , $sig] = mascotaNivel($antes + $xp);
    for ($n = $n0 + 1; $n <= $n1; $n++) {
        $eventos[] = ['tipo' => 'nivel', 'nivel' => $n, 'desbloqueo' => MASCOTA_DESBLOQUEOS[$n] ?? null,
                      'siguiente' => $sig, 'siguiente_desbloqueo' => MASCOTA_DESBLOQUEOS[$n + 1] ?? null];
        mascotaDiario($pdo, $uid, 'Subió al nivel ' . $n . '.');
    }
}

function mascotaReto(PDO $pdo, int $uid, string $reto, int $n, array &$eventos): void {
    if ($n <= 0 || !isset(MASCOTA_RETOS[$reto])) return;
    $def = MASCOTA_RETOS[$reto];
    $st = $pdo->prepare("SELECT progreso, hecho FROM mascota_retos WHERE user_id = ? AND dia = CURDATE() AND reto = ?");
    $st->execute([$uid, $reto]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || (int)$r['hecho']) return;
    $prog = min($def['meta'], (int)$r['progreso'] + $n);
    $hecho = $prog >= $def['meta'] ? 1 : 0;
    $pdo->prepare("UPDATE mascota_retos SET progreso = ?, hecho = ? WHERE user_id = ? AND dia = CURDATE() AND reto = ?")
        ->execute([$prog, $hecho, $uid, $reto]);
    if ($hecho) {
        mascotaSumarPuntos($pdo, $uid, $def['pts']);
        mascotaDarXp($pdo, $uid, $def['xp'], $eventos);
        $eventos[] = ['tipo' => 'reto', 'texto' => $def['texto'], 'pts' => $def['pts'], 'xp' => $def['xp']];
        mascotaDiario($pdo, $uid, 'Reto cumplido: ' . $def['texto'] . ' (+' . $def['pts'] . ' pts).');
    }
}

/* Cuenta el día para la racha (cualquier cuidado: comer, caricia,
   baño, dormir, jugar). Cada 7 días seguidos, regalo. */
function mascotaCuidado(PDO $pdo, int $uid, array &$eventos): void {
    $st = $pdo->prepare("SELECT racha, racha_dia FROM mascotas WHERE user_id = ?");
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || $r['racha_dia'] === date('Y-m-d')) return;
    $racha = ($r['racha_dia'] === date('Y-m-d', strtotime('-1 day'))) ? (int)$r['racha'] + 1 : 1;
    $pdo->prepare("UPDATE mascotas SET racha = ?, racha_dia = CURDATE() WHERE user_id = ?")->execute([$racha, $uid]);
    if ($racha % 7 === 0) {
        mascotaDarItem($pdo, $uid, 'tarta_molino', 2);
        $eventos[] = ['tipo' => 'racha', 'dias' => $racha, 'regalo' => '2 × Tarta del molino'];
        mascotaDiario($pdo, $uid, '¡' . $racha . ' días seguidos cuidándolo! Regalo: 2 × Tarta del molino.');
    }
}

/* ── Cargar la mascota ───────────────────────────────────────────────
   Devuelve la fila con el desgaste aplicado y las cosas del día al
   día. Con $crear, si no hay mascota crea un huevo (como antes en
   api.php → getMascota). */
function mascotaCargar(PDO $pdo, int $uid, bool $crear = true): ?array {
    $st = $pdo->prepare("SELECT * FROM mascotas WHERE user_id = ?");
    $st->execute([$uid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        if (!$crear) return null;
        require_once __DIR__ . '/skins.php';
        $slug = function_exists('resolvePreferredMascotSlug') ? resolvePreferredMascotSlug($pdo, $uid) : MASCOTA_SKIN_BASE;
        /* Huevo: nombre vacío (se elige al eclosionar), 3 días de
           incubación y temperatura 80 que baja 1 por hora. */
        $pdo->prepare("INSERT INTO mascotas (user_id, nombre, skin, hambre, felicidad, temperatura, edad, viva, eclosionado, eclosion_at)
                       VALUES (?, '', ?, 80, 80, 80, 0, 1, 0, DATE_ADD(NOW(), INTERVAL 3 DAY))")->execute([$uid, $slug]);
        $pdo->prepare("DELETE FROM mascota_gustos WHERE user_id = ?")->execute([$uid]);
        asegurarGustos($pdo, $uid);
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    }
    asegurarGustos($pdo, $uid);

    $now     = time();
    $isEgg   = !(int)($row['eclosionado'] ?? 1);
    $cambios = [];

    if ($isEgg && $row['viva']) {
        /* Huevo: temperatura −1 por hora desde la última vez. */
        $temp = max(0, (int)$row['temperatura'] - (int)floor(max(0, $now - strtotime($row['ultima_vez'])) / 3600));
        if ($temp !== (int)$row['temperatura']) {
            $cambios['temperatura'] = $temp;
            $cambios['ultima_vez']  = date('Y-m-d H:i:s');
            if ($temp <= 0) $cambios['viva'] = 0;
        }
    } elseif (!$isEgg && $row['viva']) {
        /* Desgaste por bloques de 10 minutos desde desgaste_at. Cada barra
           baja 1 punto cada tantos bloques; se cuenta con el número de
           bloque absoluto, así no se pierden los restos aunque se cargue
           a menudo:   hambre 1/30 min · ánimo 1/60 · energía 1/40 ·
           higiene 1/60. */
        $desde = $row['desgaste_at'] ? strtotime($row['desgaste_at']) : strtotime($row['ultima_vez']);
        $b0 = intdiv($desde, 600);
        $b1 = intdiv($now, 600);
        if ($b1 > $b0) {
            $baja = fn(int $cada) => intdiv($b1, $cada) - intdiv($b0, $cada);
            $cambios['hambre']      = max(0, (int)$row['hambre']    - $baja(3));
            $cambios['felicidad']   = max(0, (int)$row['felicidad'] - $baja(6));
            $cambios['energia']     = max(0, (int)$row['energia']   - $baja(4));
            $cambios['higiene']     = max(0, (int)$row['higiene']   - $baja(6));
            $cambios['desgaste_at'] = date('Y-m-d H:i:s', $b1 * 600);
        }
        /* Muere si lleva 24 h sin que nadie la cuide y con hambre 0. */
        $hambre = $cambios['hambre'] ?? (int)$row['hambre'];
        if ($hambre === 0 && $now - strtotime($row['ultima_vez']) >= 86400) $cambios['viva'] = 0;
    }
    if ($cambios) {
        $set = implode(', ', array_map(fn($k) => "`$k` = ?", array_keys($cambios)));
        $pdo->prepare("UPDATE mascotas SET $set WHERE user_id = ?")->execute([...array_values($cambios), $uid]);
        $row = array_merge($row, $cambios);
    }

    if (!$isEgg && $row['viva']) mascotaNuevoDia($pdo, $uid, $row);

    /* Tipos y campos calculados. */
    foreach (['user_id', 'hambre', 'felicidad', 'temperatura', 'edad', 'energia', 'higiene', 'xp', 'racha',
              'pts_juegos', 'record_tenis', 'record_escondite'] as $k) $row[$k] = (int)($row[$k] ?? 0);
    $row['viva']        = (bool)$row['viva'];
    $row['eclosionado'] = (bool)($row['eclosionado'] ?? 1);
    if ($row['eclosionado'] && !empty($row['nacio_at'])) {
        $row['edad'] = (int)floor(($now - strtotime($row['nacio_at'])) / 86400);
    }
    $row['segundos_para_eclosion'] = (!$row['eclosionado'] && !empty($row['eclosion_at']))
        ? max(0, strtotime($row['eclosion_at']) - $now) : null;
    [$row['nivel'], $row['xp_nivel'], $row['xp_siguiente']] = mascotaNivel($row['xp']);
    /* La racha está viva si se cuidó hoy o ayer. */
    if ($row['racha_dia'] && $row['racha_dia'] < date('Y-m-d', strtotime('-1 day'))) $row['racha'] = 0;
    return $row;
}

/* Lo que pasa una vez al día (la primera carga del día): ración,
   antojo, retos y el tope de puntos de los juegos a 0. También la
   despensa inicial y los rasgos de las mascotas que no los tienen. */
function mascotaNuevoDia(PDO $pdo, int $uid, array &$row): void {
    $hoy = date('Y-m-d');
    if (!(int)($row['despensa_ini'] ?? 0)) {
        foreach (['pan' => 2, 'manzana' => 2, 'leche' => 2, 'galletas' => 2, 'pizza' => 1, 'melon' => 1, 'queso' => 1, 'fresas' => 1] as $k => $n) {
            mascotaDarItem($pdo, $uid, $k, $n);
        }
        $pdo->prepare("UPDATE mascotas SET despensa_ini = 1 WHERE user_id = ?")->execute([$uid]);
        $row['despensa_ini'] = 1;
    }
    if (($row['rasgos'] ?? '') === '') {
        $r = array_rand(MASCOTA_RASGOS, 3);
        $row['rasgos'] = implode(',', $r);
        $pdo->prepare("UPDATE mascotas SET rasgos = ? WHERE user_id = ?")->execute([$row['rasgos'], $uid]);
    }
    if (($row['dia_actual'] ?? null) === $hoy) return;

    /* Ración diaria: unas cuantas cosas básicas gratis, para que nunca
       se quede sin comer aunque no haya puntos. */
    $base = array_keys(array_filter(MASCOTA_FOODS, fn($f) => !empty($f['base'])));
    $n = mascotaNivel((int)$row['xp'])[0] >= 6 ? 5 : 3;
    $racion = [];
    for ($i = 0; $i < $n; $i++) $racion[] = $base[array_rand($base)];
    foreach ($racion as $k) mascotaDarItem($pdo, $uid, $k, 1);
    $nombres = array_map(fn($k) => MASCOTA_FOODS[$k]['nombre'], $racion);

    $antojo = ['salado', 'dulce', 'fruta', 'bebida'][random_int(0, 3)];
    $retos  = array_rand(MASCOTA_RETOS, 3);
    $ins = $pdo->prepare("INSERT IGNORE INTO mascota_retos (user_id, dia, reto) VALUES (?, ?, ?)");
    foreach ($retos as $r) $ins->execute([$uid, $hoy, $r]);
    $pdo->prepare("DELETE FROM mascota_retos WHERE user_id = ? AND dia < DATE_SUB(CURDATE(), INTERVAL 7 DAY)")->execute([$uid]);

    $pdo->prepare("UPDATE mascotas SET dia_actual = ?, antojo = ?, pts_juegos = 0 WHERE user_id = ?")->execute([$hoy, $antojo, $uid]);
    $row['dia_actual'] = $hoy; $row['antojo'] = $antojo; $row['pts_juegos'] = 0;
    mascotaDiario($pdo, $uid, 'Ha llegado la ración del día: ' . implode(', ', $nombres) . '.');
}

/* ── Todo lo que enseña la ventana Mascota ───────────────────────── */
function mascotaEstado(PDO $pdo, int $uid): array {
    $m = mascotaCargar($pdo, $uid);
    $out = ['mascota' => $m];
    if (!$m['eclosionado']) return $out;

    $st = $pdo->prepare("SELECT alimento, valor, revelado FROM mascota_gustos WHERE user_id = ?");
    $st->execute([$uid]);
    $gustos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) {
        if ((int)$g['revelado']) $gustos[$g['alimento']] = mascotaGustoTexto((int)$g['valor']);
    }
    $st = $pdo->prepare("SELECT reto, progreso, hecho FROM mascota_retos WHERE user_id = ? AND dia = CURDATE()");
    $st->execute([$uid]);
    $retos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset(MASCOTA_RETOS[$r['reto']])) continue;
        $d = MASCOTA_RETOS[$r['reto']];
        $retos[] = ['reto' => $r['reto'], 'texto' => $d['texto'], 'meta' => $d['meta'], 'progreso' => (int)$r['progreso'],
                    'hecho' => (bool)$r['hecho'], 'premio' => $d['pts'] ? '+' . $d['pts'] . ' pts' : '+' . $d['xp'] . ' XP'];
    }
    $st = $pdo->prepare("SELECT texto, creado FROM mascota_diario WHERE user_id = ? ORDER BY id DESC LIMIT 8");
    $st->execute([$uid]);
    $diario = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT receta FROM mascota_recetas WHERE user_id = ?");
    $st->execute([$uid]);
    $recetas = $st->fetchAll(PDO::FETCH_COLUMN);
    $st = $pdo->prepare("SELECT autismo FROM usuarios WHERE id = ?");
    $st->execute([$uid]);

    $out += [
        'despensa'  => mascotaDespensa($pdo, $uid),
        'gustos'    => $gustos,
        'retos'     => $retos,
        'diario'    => $diario,
        'recetas'   => $recetas,
        'mercado'   => mascotaMercado($uid, $m['nivel']),
        'puntos'    => (int)$st->fetchColumn(),
        'rasgos'    => array_values(array_map(fn($r) => MASCOTA_RASGOS[$r] ?? $r, array_filter(explode(',', $m['rasgos'])))),
        'desbloqueo_siguiente' => MASCOTA_DESBLOQUEOS[$m['nivel'] + 1] ?? null,
    ];
    return $out;
}
