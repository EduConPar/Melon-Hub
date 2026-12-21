<?php
/* ──────────────────────────────────────────────────────────────────────
   Aniversario de Melon (22 de diciembre, todos los años)
   ──────────────────────────────────────────────────────────────────────
   Quien entre en Melon Hub ese día (hora de Madrid), en el escritorio o
   en el móvil, se lleva ANIV_PUNTOS puntos de autismo, una vez por año y
   cuenta. El de 2026 es el 6º: el número sale de ANIV_ORIGEN.
   - desktop-base.php y mobile.php llaman a aniv_dar() al cargar.
   - El aviso lo pide la ventana a assets/profile/api.php?action=aniversario
     (haro en el PC, mToast en el móvil): sale una vez, en el primero de
     los dos que pregunte. Esa acción también da los puntos: así los
     recibe quien ya tenía Melon Hub abierto al dar las doce
     (aniv_espera = segundos que faltan, si es en las próximas 24 h).
   Tabla aniversario_puntos: una fila por usuario y año (la clave impide
   cobrar dos veces aunque se abra en varios sitios a la vez).
   ────────────────────────────────────────────────────────────────────── */

if (!function_exists('aniv_dar')) {

    define('ANIV_PUNTOS', 1000);
    define('ANIV_DIA', '12-22');
    define('ANIV_ORIGEN', 2020);   /* 2026 = 6º aniversario */

    function aniv_ahora(): DateTime { return new DateTime('now', new DateTimeZone('Europe/Madrid')); }

    /* Año del aniversario si es hoy; 0 si no. */
    function aniv_hoy(): int {
        $d = aniv_ahora();
        return $d->format('m-d') === ANIV_DIA ? (int)$d->format('Y') : 0;
    }

    /* Para la página: 0 = es hoy; segundos que faltan si empieza en las
       próximas 24 h; null = no toca (no se pregunta nada al servidor). */
    function aniv_espera(): ?int {
        if (aniv_hoy()) return 0;
        $d = aniv_ahora();
        $falta = (new DateTime($d->format('Y') . '-' . ANIV_DIA . ' 00:00:00', $d->getTimezone()))->getTimestamp() - $d->getTimestamp();
        return $falta > 0 && $falta <= 86400 ? $falta : null;
    }

    function aniv_esquema(PDO $pdo): void {
        require_once __DIR__ . '/esquema.php';
        melon_esquema($pdo, 'aniversario', __FILE__, function (PDO $pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS aniversario_puntos (
                user_id  INT NOT NULL,
                anio     SMALLINT NOT NULL,
                puntos   INT NOT NULL,
                avisado  TINYINT(1) NOT NULL DEFAULT 0,
                dado_en  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, anio)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        });
    }

    /* Da los puntos si es el día y aún no los tiene. Nunca lanza: se llama
       al cargar el escritorio y no puede tirarlo. */
    function aniv_dar(PDO $pdo, int $uid): void {
        $anio = aniv_hoy();
        if (!$anio || $uid <= 0) return;
        try {
            aniv_esquema($pdo);
            $pdo->beginTransaction();
            $st = $pdo->prepare("INSERT IGNORE INTO aniversario_puntos (user_id, anio, puntos) VALUES (?, ?, ?)");
            $st->execute([$uid, $anio, ANIV_PUNTOS]);
            $nuevo = $st->rowCount() > 0;
            if ($nuevo) $pdo->prepare("UPDATE usuarios SET autismo = autismo + ? WHERE id = ?")->execute([ANIV_PUNTOS, $uid]);
            $pdo->commit();
            if ($nuevo) {
                require_once __DIR__ . '/timbre.php';
                rt_saldo($uid);   /* los puntos de las ventanas abiertas */
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[aniversario] ' . $e->getMessage());
        }
    }

    /* El aviso, una vez: se lo lleva la primera ventana que pregunta. */
    function aniv_aviso(PDO $pdo, int $uid): ?array {
        $anio = aniv_hoy();
        if (!$anio) return null;
        aniv_dar($pdo, $uid);
        try {
            $st = $pdo->prepare("UPDATE aniversario_puntos SET avisado = 1 WHERE user_id = ? AND anio = ? AND avisado = 0");
            $st->execute([$uid, $anio]);
            if (!$st->rowCount()) return null;
        } catch (Throwable $e) { return null; }
        return [
            'id'      => 'aniversario-' . $anio,
            'titulo'  => '¡' . ($anio - ANIV_ORIGEN) . 'º aniversario de Melon!',
            'mensaje' => 'Gracias por celebrarlo con nosotros. +' . ANIV_PUNTOS . ' puntos de autismo',
        ];
    }
}
