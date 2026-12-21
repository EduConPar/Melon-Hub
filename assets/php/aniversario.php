<?php
/* ──────────────────────────────────────────────────────────────────────
   Aniversario de Melon (22 de diciembre, todos los años)
   ──────────────────────────────────────────────────────────────────────
   Quien entre en Melon Hub ese día (hora de Madrid), en el escritorio o
   en el móvil, puede recibir ANIV_PUNTOS puntos de autismo, una vez por
   año y cuenta. El de 2026 es el 6º: el número sale de ANIV_ORIGEN.
   - Los puntos NO se dan solos (cambiado el 22/12/2026, decidido así):
     la ventana pide el aviso a assets/profile/api.php?action=aniversario
     (haro en el PC, mToast en el móvil) con un único botón "Recibir", y
     el aviso vuelve a salir en cada carga hasta pulsarlo. "Recibir" llama
     a ?action=aniversario-recibir (aniv_recibir).
   - Con Melon Hub abierto de la víspera, el aviso se pide pasada la
     medianoche (aniv_espera = segundos que faltan, si es en las próximas
     24 h).
   - Los que se dieron solos al entrar, antes del botón (22/12/2026, hasta
     este cambio), se quitan (decidido así): son las filas con
     recibido = 0. aniv_devolver() borra la fila y resta los puntos (sin
     bajar de 0 si ya los ha gastado), así que vuelve a salirle el aviso
     con "Recibir". Lo hace la migración (una vez al desplegar) y, por si
     alguna se coló después, aniv_aviso con esa cuenta.
   Tabla aniversario_puntos: una fila por usuario y año (la clave impide
   cobrar dos veces aunque se pulse en varios sitios a la vez).
   ────────────────────────────────────────────────────────────────────── */

if (!function_exists('aniv_recibir')) {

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
                recibido TINYINT(1) NOT NULL DEFAULT 0,
                dado_en  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, anio)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            /* recibido = 1: con el botón. Las de antes quedan a 0. */
            if (!$pdo->query("SHOW COLUMNS FROM aniversario_puntos LIKE 'recibido'")->fetch()) {
                $pdo->exec("ALTER TABLE aniversario_puntos ADD COLUMN recibido TINYINT(1) NOT NULL DEFAULT 0 AFTER avisado");
            }
            aniv_devolver($pdo);
        });
    }

    /* Quita los puntos que se dieron solos (recibido = 0) y borra la fila,
       para que vuelva el aviso con "Recibir". Fila a fila: solo resta quien
       borra la fila, así no se resta dos veces aunque corra a la vez en dos
       peticiones. $uid: solo esa cuenta. */
    function aniv_devolver(PDO $pdo, int $uid = 0): void {
        $sql = "SELECT user_id, anio, puntos FROM aniversario_puntos WHERE recibido = 0" . ($uid ? " AND user_id = " . (int)$uid : "");
        $quitados = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $pdo->beginTransaction();
            try {
                $del = $pdo->prepare("DELETE FROM aniversario_puntos WHERE user_id = ? AND anio = ? AND recibido = 0");
                $del->execute([$f['user_id'], $f['anio']]);
                if ($del->rowCount()) {
                    $pdo->prepare("UPDATE usuarios SET autismo = GREATEST(autismo - ?, 0) WHERE id = ?")->execute([(int)$f['puntos'], $f['user_id']]);
                    $quitados[] = (int)$f['user_id'];
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
        if ($quitados) {
            error_log('[aniversario] puntos dados solos, quitados a ' . count($quitados) . ' cuentas');
            require_once __DIR__ . '/timbre.php';
            foreach ($quitados as $u) rt_saldo($u);
        }
    }

    /* "Recibir": da los puntos si es el día y aún no los tiene. true si
       los acaba de dar; false si ya los tenía; null si no es el día o
       falla. */
    function aniv_recibir(PDO $pdo, int $uid): ?bool {
        $anio = aniv_hoy();
        if (!$anio || $uid <= 0) return null;
        try {
            aniv_esquema($pdo);
            $pdo->beginTransaction();
            $st = $pdo->prepare("INSERT IGNORE INTO aniversario_puntos (user_id, anio, puntos, avisado, recibido) VALUES (?, ?, ?, 1, 1)");
            $st->execute([$uid, $anio, ANIV_PUNTOS]);
            $nuevo = $st->rowCount() > 0;
            if ($nuevo) $pdo->prepare("UPDATE usuarios SET autismo = autismo + ? WHERE id = ?")->execute([ANIV_PUNTOS, $uid]);
            $pdo->commit();
            if ($nuevo) {
                require_once __DIR__ . '/timbre.php';
                rt_saldo($uid);   /* los puntos de las ventanas abiertas */
            }
            return $nuevo;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[aniversario] ' . $e->getMessage());
            return null;
        }
    }

    /* El aviso con "Recibir" mientras no los haya recibido; si ya los
       tiene, nada. */
    function aniv_aviso(PDO $pdo, int $uid): ?array {
        $anio = aniv_hoy();
        if (!$anio || $uid <= 0) return null;
        $aviso = [
            'id'      => 'aniversario-' . $anio,
            'titulo'  => '¡' . ($anio - ANIV_ORIGEN) . 'º aniversario de Melon!',
        ];
        try {
            aniv_esquema($pdo);
            $st = $pdo->prepare("SELECT recibido FROM aniversario_puntos WHERE user_id = ? AND anio = ?");
            $st->execute([$uid, $anio]);
            $recibido = $st->fetchColumn();
            if ($recibido !== false && (int)$recibido) return null;
            if ($recibido !== false) aniv_devolver($pdo, $uid);   /* dados solos */
        } catch (Throwable $e) {
            error_log('[aniversario] ' . $e->getMessage());
            return null;
        }
        return $aviso + ['mensaje' => 'Gracias por celebrarlo con nosotros. Tienes un regalo de ' . ANIV_PUNTOS . ' puntos de autismo'];
    }
}
