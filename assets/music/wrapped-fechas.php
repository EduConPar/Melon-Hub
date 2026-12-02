<?php
/* ──────────────────────────────────────────────────────────────────────
   Cuándo está disponible el Melon Wrapped (decidido así, 2/12/2026):
   todo diciembre, hora de Madrid. En 2026 sale en cuanto se sube a main
   (ya es diciembre) y hasta el 31/12; los años siguientes, del 1 al 31
   de diciembre. Lo usan:
     · desktop-base.php → "Melon Wrapped AAAA..." en el menú Inicio y el
       aviso del haro (una vez por año y usuario);
     · assets/push/cron.php → aviso push del móvil (una vez por año);
     · mobile.php → "Melon Wrapped AAAA" en Ajustes.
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
    /* ¿Lanzado para TODOS? (decidido el 2/12/2026: pasa a main SOLO DEV
       hasta que se pruebe allí; luego se pone true y sale a todos al
       subirlo). Mientras sea false:
         · menú Inicio, aviso del haro (desktop-base.php) y "Melon Wrapped
           AAAA" de Ajustes del móvil (mobile.php) solo con
           melon_funcionesDev() (build de dev, o main con "Modo dev");
         · el cron (assets/push/cron.php) no manda el push a nadie.
       AL LANZAR: cambiar a true (y nada más). */
    function melon_wrappedParaTodos(): bool {
        return false;
    }
    /* Año del Wrapped que se anuncia (el de este diciembre). */
    function melon_wrappedAnio(): int {
        return (int)melon_wrappedAhora()->format('Y');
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
