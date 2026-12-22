<?php
/* ──────────────────────────────────────────────────────────────────────
   Aviso de objetos de evento en la tienda (23/12)
   ──────────────────────────────────────────────────────────────────────
   Cuando empieza una temporada de catalogo.json ("temporadas": Navidad…)
   o se le añade un objeto a mitad, el haro del escritorio
   (desktop-base.php) y el aviso del móvil (mobile.php) lo dicen con dos
   botones: "Ir a la tienda" y "Cerrar". Los dos lo dan por visto
   (assets/profile/api.php?action=evento-visto); sin pulsar ninguno,
   vuelve a salir en la siguiente carga. El push del primer día lo manda
   assets/push/cron.php.

   - No hay que escribir nada por evento: sale solo de catalogo.json.
   - Lo visto va por usuario, edición y objeto (tienda_evento_vistos): por
     objeto, para avisar también de lo que se añada después; por edición
     ("navidad-2026"), para que cada año se vuelva a avisar.
   - Lo que ya tiene comprado no cuenta como nuevo.
   - En dev las temporadas están siempre abiertas (tiendaTemporada) y dev y
     main comparten BD: lo visto en la build de dev, o fuera de fechas con
     el modo dev, va en una edición aparte ("dev-…"). Si no, quien lo
     probara en dev se quedaría sin el aviso de verdad.
   ────────────────────────────────────────────────────────────────────── */

require_once dirname(__DIR__) . '/tienda/catalogo.php';
require_once __DIR__ . '/modo-dev.php';

if (!function_exists('evt_pendiente')) {

    function evt_ahora(): DateTime { return new DateTime('now', new DateTimeZone('Europe/Madrid')); }

    /* Temporadas con objetos a la venta ahora mismo:
       [['id', 'nombre', 'hasta', 'edicion', 'inicio' => 'AAAA-MM-DD', 'objetos' => […]], …].
       $soloFechas: sin contar las que solo están abiertas por ser dev. */
    function evt_abiertas(bool $soloFechas = false): array {
        $c = tiendaCatalogo();
        if (!$c) return [];
        $build = defined('MELON_DEV_BUILD') && MELON_DEV_BUILD;
        $out = [];
        foreach ($c['temporadas'] as $id => $t) {
            $id = (string)$id;
            $enFechas = tiendaEnFechas($t);
            if (!$enFechas && $soloFechas) continue;
            $objetos = array_values(array_filter($c['objetos'], fn($o) => $o['temporada'] === $id && $o['precio'] > 0
                && tiendaEnVenta($o['categoria'], $o['slug'])));
            if (!$objetos) continue;
            /* Una temporada que cruza el año es la del año en que empezó. */
            $d = evt_ahora();
            $anio = (int)$d->format('Y');
            if ($enFechas && $t['desde'] > $t['hasta'] && $d->format('m-d') <= $t['hasta']) $anio--;
            $out[] = [
                'id'      => $id,
                'nombre'  => $t['nombre'],
                'hasta'   => tiendaFechaTexto($t['hasta']),
                'edicion' => ($build || !$enFechas ? 'dev-' : '') . $id . '-' . $anio,
                'inicio'  => $anio . '-' . $t['desde'],
                'objetos' => $objetos,
            ];
        }
        return $out;
    }

    /* Con Melon Hub abierto de la víspera: segundos hasta que empiece una
       temporada, si es en las próximas 24 h; si no, null. */
    function evt_espera(): ?int {
        $c = tiendaCatalogo();
        $ahora = evt_ahora();
        $min = null;
        foreach ($c['temporadas'] ?? [] as $id => $t) {
            if (tiendaEnFechas($t)) continue;
            if (!array_filter($c['objetos'], fn($o) => $o['temporada'] === (string)$id && $o['precio'] > 0)) continue;
            /* El año que viene también: una que empiece el 1 de enero. */
            foreach ([0, 1] as $mas) {
                $ini = new DateTime(((int)$ahora->format('Y') + $mas) . '-' . $t['desde'] . ' 00:00:00', $ahora->getTimezone());
                $falta = $ini->getTimestamp() - $ahora->getTimestamp();
                if ($falta > 0 && $falta <= 86400 && ($min === null || $falta < $min)) $min = $falta;
            }
        }
        return $min;
    }

    function evt_esquema(PDO $pdo): void {
        require_once __DIR__ . '/esquema.php';
        melon_esquema($pdo, 'evento-tienda', __FILE__, function (PDO $pdo) {
            $pdo->exec("CREATE TABLE IF NOT EXISTS tienda_evento_vistos (
                user_id  INT NOT NULL,
                edicion  VARCHAR(80) NOT NULL,
                objeto   VARCHAR(125) NOT NULL,
                visto_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, edicion, objeto)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        });
    }

    function evt_uid(PDO $pdo, string $userKey): int {
        $st = $pdo->prepare("SELECT id FROM usuarios WHERE user_key = ?");
        $st->execute([$userKey]);
        return (int)$st->fetchColumn();
    }

    /* Sin decir cuántos son (decidido así). */
    function evt_texto(array $e): string {
        return 'Hay objetos exclusivos de ' . $e['nombre'] . '. Solo hasta el ' . $e['hasta'] . '.';
    }

    /* El aviso que hay que enseñarle, o null. Si hay dos temporadas a la
       vez, la otra sale en la siguiente carga. */
    function evt_pendiente(PDO $pdo, string $userKey): ?array {
        if ($userKey === '') return null;
        try {
            $abiertas = evt_abiertas();
            if (!$abiertas) return null;   /* casi todo el año: sin consultas */
            evt_esquema($pdo);
            $uid = evt_uid($pdo, $userKey);
            if (!$uid) return null;
            $st = $pdo->prepare("SELECT DISTINCT i.categoria, i.slug FROM tienda_compras c
                                   JOIN tienda_items i ON i.id = c.item_id WHERE c.user_id = ?");
            $st->execute([$uid]);
            $tiene = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $tiene[$r['categoria'] . '/' . $r['slug']] = true;
            foreach ($abiertas as $e) {
                $st = $pdo->prepare("SELECT objeto FROM tienda_evento_vistos WHERE user_id = ? AND edicion = ?");
                $st->execute([$uid, $e['edicion']]);
                $vistos = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
                $nuevos = array_values(array_filter($e['objetos'], function ($o) use ($vistos, $tiene) {
                    $k = $o['categoria'] . '/' . $o['slug'];
                    return !isset($vistos[$k]) && !isset($tiene[$k]);
                }));
                if (!$nuevos) continue;
                /* La pestaña con más objetos nuevos. */
                $cats = array_count_values(array_column($nuevos, 'categoria'));
                arsort($cats);
                return [
                    'edicion' => $e['edicion'],
                    'titulo'  => ($vistos ? 'Más objetos de ' . $e['nombre'] : $e['nombre']) . ' en la tienda',
                    'mensaje' => evt_texto($e),
                    'cat'     => (string)array_key_first($cats),
                ];
            }
        } catch (Throwable $e) {
            error_log('[evento-tienda] ' . $e->getMessage());
        }
        return null;
    }

    /* Da por visto todo lo que hay ahora en esa edición. */
    function evt_marcar(PDO $pdo, string $userKey, string $edicion): void {
        evt_esquema($pdo);
        $uid = evt_uid($pdo, $userKey);
        if (!$uid) return;
        foreach (evt_abiertas() as $e) {
            if ($e['edicion'] !== $edicion) continue;
            $st = $pdo->prepare("INSERT IGNORE INTO tienda_evento_vistos (user_id, edicion, objeto) VALUES (?, ?, ?)");
            foreach ($e['objetos'] as $o) $st->execute([$uid, $edicion, $o['categoria'] . '/' . $o['slug']]);
        }
    }
}
