<?php
/* ──────────────────────────────────────────────────────────────────────
   Cuándo está disponible el Melon Wrapped (decidido así, 2/12/2026):
   todo diciembre, hora de Madrid. En 2026 sale en cuanto se sube a main
   (ya es diciembre) y hasta el 31/12; los años siguientes, del 1 al 31
   de diciembre. Lo usan:
     · desktop-base.php → "Melon Wrapped AAAA..." en el menú Inicio y el
       aviso del haro (una vez por año y usuario);
     · assets/push/cron.php → aviso push del móvil (una vez por año).
   El Wrapped en sí (apps/wrapped.php) se puede abrir siempre: esto solo
   decide si se anuncia y si sale en el menú.
   ────────────────────────────────────────────────────────────────────── */

if (!function_exists('melon_wrappedAhora')) {
    function melon_wrappedAhora(): DateTime {
        return new DateTime('now', new DateTimeZone('Europe/Madrid'));
    }
    function melon_wrappedDisponible(): bool {
        return melon_wrappedAhora()->format('n') === '12';
    }
    /* Año del Wrapped que se anuncia (el de este diciembre). */
    function melon_wrappedAnio(): int {
        return (int)melon_wrappedAhora()->format('Y');
    }
}
