<?php
/* ──────────────────────────────────────────────────────────────────────
   Cuándo está abierto el Melon Wrapped y quién lo ha visto ya
   (decidido así, 20/12/2026): cada año del 2 de diciembre (el día que
   salió en 2026) al 20 incluido, hora de Madrid; el 21 se quita solo. El
   de 2026 está cerrado: el siguiente sale el 2/12/2027. Lo usan:
     · desktop-base.php → "Melon Wrapped AAAA..." en el menú Inicio y el
       aviso del haro (hasta que se ve, en cualquier dispositivo);
     · assets/push/cron.php → aviso push del móvil (una vez por año);
     · mobile.php → "Melon Wrapped AAAA" en Ajustes;
     · apps/wrapped.php y wrapped-api.php?action=stats → fuera de esas
       fechas no se abre (melon_wrappedAbierto). Las escuchas se siguen
       apuntando todo el año.
   ────────────────────────────────────────────────────────────────────── */

if (!function_exists('melon_wrappedAhora')) {
    define('MELON_WRAPPED_DIA_INI', 2);         /* primer día de diciembre en que se ve */
    define('MELON_WRAPPED_DIA_FIN', 21);        /* día en que ya no está */
    define('MELON_WRAPPED_PRIMER_ANIO', 2027);  /* el de 2026 se cerró el 20/12/2026 */

    function melon_wrappedAhora(): DateTime {
        return new DateTime('now', new DateTimeZone('Europe/Madrid'));
    }
    /* $ahora: solo para las pruebas (en hora de Madrid). */
    function melon_wrappedDisponible(?DateTimeInterface $ahora = null): bool {
        $ahora = $ahora ?? melon_wrappedAhora();
        $dia = (int)$ahora->format('j');
        return (int)$ahora->format('Y') >= MELON_WRAPPED_PRIMER_ANIO
            && $ahora->format('n') === '12'
            && $dia >= MELON_WRAPPED_DIA_INI && $dia < MELON_WRAPPED_DIA_FIN;
    }
    /* ¿Lanzado para TODOS? (2/12/2026: primero en main solo para dev;
       lanzado a todos el mismo 2/12). Con false:
         · menú Inicio, aviso del haro (desktop-base.php) y "Melon Wrapped
           AAAA" de Ajustes del móvil (mobile.php) solo con
           melon_funcionesDev() (build de dev, o main con "Modo dev");
         · el cron (assets/push/cron.php) no manda el push a nadie.
       Para volver a esconderlo: false. */
    function melon_wrappedParaTodos(): bool {
        return true;
    }
    /* ¿Puede abrirlo este usuario ahora? En sus fechas, todos; fuera, solo
       con las funciones de dev (para probarlo durante el año con
       "Reenviar aviso del Wrapped"). */
    function melon_wrappedAbierto(PDO $pdo, string $userKey): bool {
        if (melon_wrappedDisponible() && melon_wrappedParaTodos()) return true;
        require_once dirname(__DIR__) . '/php/modo-dev.php';
        return melon_funcionesDev($pdo, $userKey);
    }
    /* Año del Wrapped que se anuncia (el de este diciembre). */
    function melon_wrappedAnio(): int {
        return (int)melon_wrappedAhora()->format('Y');
    }
    /* "2 de diciembre de 2027": cuándo sale el próximo (página cerrada). */
    function melon_wrappedProximo(?DateTimeInterface $ahora = null): string {
        $ahora = $ahora ?? melon_wrappedAhora();
        $anio = (int)$ahora->format('Y');
        if ((int)$ahora->format('nd') >= 1200 + MELON_WRAPPED_DIA_FIN) $anio++;
        return MELON_WRAPPED_DIA_INI . ' de diciembre de ' . max($anio, MELON_WRAPPED_PRIMER_ANIO);
    }

    /* ── Visto ───────────────────────────────────────────────────────
       En la CUENTA (tabla wrapped_vistos). Antes iba en el localStorage
       de cada navegador: al cambiar de dispositivo el haro lo volvía a
       anunciar. Lo apunta apps/wrapped.php al abrirse, así vale igual
       desde el haro, el menú Inicio, el aviso push o Ajustes. */
    function melon_wrappedVistosEsquema(PDO $pdo): void {
        require_once dirname(__DIR__) . '/php/esquema.php';
        melon_esquema($pdo, 'wrapped-vistos', __FILE__, function (PDO $pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS wrapped_vistos (
                user_id  INT NOT NULL,
                anio     SMALLINT NOT NULL,
                visto_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, anio)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        });
    }
    function melon_wrappedVisto(PDO $pdo, int $userId, int $anio): bool {
        try {
            melon_wrappedVistosEsquema($pdo);
            $st = $pdo->prepare("SELECT 1 FROM wrapped_vistos WHERE user_id = ? AND anio = ?");
            $st->execute([$userId, $anio]);
            return (bool)$st->fetchColumn();
        } catch (Throwable $e) {
            error_log('[wrapped] visto: ' . $e->getMessage());
            return false;
        }
    }
    function melon_wrappedMarcarVisto(PDO $pdo, int $userId, int $anio): void {
        try {
            melon_wrappedVistosEsquema($pdo);
            $pdo->prepare("INSERT IGNORE INTO wrapped_vistos (user_id, anio) VALUES (?, ?)")->execute([$userId, $anio]);
        } catch (Throwable $e) { error_log('[wrapped] marcar visto: ' . $e->getMessage()); }
    }

    /* El aviso push del Wrapped: lo usan el cron y el botón de dev
       "Reenviar aviso del Wrapped" de Ajustes del móvil (wrapped-api.php
       ?action=dev-push), para que el de prueba sea idéntico. $base =
       "<raíz>mobile.php?pwa=1#abrir=". */
    function melon_wrappedPushDatos(int $anio, string $base): array {
        return [
            'type'  => 'wrapped',
            'title' => '🎁 Tu Melon Wrapped ' . $anio . ' ya está aquí',
            'body'  => 'Repasa tu año en música: tus canciones, artistas y mucho más.',
            'tag'   => 'wrapped-' . $anio,
            'url'   => $base . 'wrapped',
        ];
    }
}
