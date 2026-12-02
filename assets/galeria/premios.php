<?php
/* ──────────────────────────────────────────────────────────────────────
   PREMIOS de la comunidad (obras de la Galería y reseñas)
   ──────────────────────────────────────────────────────────────────────
   Siete premios, todos a 100 puntos de autismo. Quien lo da paga los 100
   y quien lo recibe se los lleva enteros. Uno de cada tipo por persona y
   por obra / reseña (UNIQUE en la tabla): así no se puede "regar" a
   alguien de puntos con el mismo premio una y otra vez.

   Lo usan assets/galeria/api.php (dar premios, avisos) y
   assets/profile/api.php (premios de cada reseña en Melon reviews).
   Los dibujos de los premios están en assets/js/melon-premios.js.
   ────────────────────────────────────────────────────────────────────── */

const PREMIO_PRECIO = 100;

/* Orden = el de la ventana "Dar premio". */
const PREMIOS = [
    'gracioso' => 'Gracioso',
    'profundo' => 'Pensamientos profundos',
    'triste'   => 'Triste',
    'encanta'  => 'Me encanta',
    'hottake'  => 'Hot take',
    'lectora'  => 'Falta de comprensión lectora',
    'genio'    => 'GENIO',
];

/* Categorías de las obras (clave => nombre). Aquí y no en api.php porque
   también las usa el perfil (expositores de la Galería, perfil2.php). */
const GALERIA_CATEGORIAS = [
    'ilustracion' => 'Ilustración', 'pixelart' => 'Pixel art', 'ocs' => 'OCs', 'fanart' => 'Fanart',
    'bocetos' => 'Bocetos', 'paisaje' => 'Paisaje', 'animacion' => 'Animación', 'fotografia' => 'Fotografía',
];

/* Tablas de la Galería con comunidad y de los premios. Una vez por
   versión de este archivo (melon_esquema). */
function premios_esquema(PDO $pdo): void {
    require_once dirname(__DIR__) . '/php/esquema.php';
    melon_esquema($pdo, 'galeria-comunidad', __FILE__, function (PDO $pdo) {
        /* Obras publicadas. La imagen es una COPIA (la del Drive se puede
           borrar o mover sin que la obra se rompa): archivo en
           uploads/galeria/ y los bytes en galeria_obras_datos, por si un
           despliegue borra la carpeta (imagen.php la vuelve a escribir).
           Despublicar = borrado_en (no se borra la fila: los premios y
           comentarios siguen apuntando a ella). */
        $pdo->exec("CREATE TABLE IF NOT EXISTS galeria_obras (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            titulo VARCHAR(100) NOT NULL,
            descripcion TEXT NULL,
            categoria VARCHAR(20) NOT NULL DEFAULT 'ilustracion',
            etiquetas VARCHAR(300) NOT NULL DEFAULT '',
            oc_id INT NULL,
            visibilidad VARCHAR(10) NOT NULL DEFAULT 'todos',
            comentarios TINYINT NOT NULL DEFAULT 1,
            archivo VARCHAR(80) NOT NULL,
            mime VARCHAR(30) NOT NULL,
            mini VARCHAR(80) NOT NULL,
            ancho INT NOT NULL DEFAULT 0,
            alto INT NOT NULL DEFAULT 0,
            drive_id VARCHAR(100) NULL,
            vistas INT NOT NULL DEFAULT 0,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            borrado_en DATETIME NULL,
            INDEX (user_id), INDEX (creado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* tipo: 'f' imagen entera, 'm' miniatura del muro. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS galeria_obras_datos (
            obra_id INT NOT NULL,
            tipo CHAR(1) NOT NULL,
            data MEDIUMBLOB NOT NULL,
            PRIMARY KEY (obra_id, tipo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS galeria_comentarios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            obra_id INT NOT NULL,
            user_id INT NOT NULL,
            texto VARCHAR(1000) NOT NULL,
            premio_id INT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            borrado_en DATETIME NULL,
            INDEX (obra_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS galeria_favoritos (
            user_id INT NOT NULL,
            obra_id INT NOT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, obra_id),
            INDEX (obra_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* objetivo 'obra' → objetivo_id = galeria_obras.id;
           objetivo 'resena' → objetivo_id = list_item_reviews.item_id y
           para_id = el autor de la reseña (la reseña es item + usuario).
           avisado: el aviso del haro ya salió. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS melon_premios (
            id INT AUTO_INCREMENT PRIMARY KEY,
            de_id INT NOT NULL,
            para_id INT NOT NULL,
            objetivo VARCHAR(10) NOT NULL,
            objetivo_id INT NOT NULL,
            tipo VARCHAR(20) NOT NULL,
            mensaje VARCHAR(300) NOT NULL DEFAULT '',
            puntos INT NOT NULL DEFAULT 0,
            avisado TINYINT NOT NULL DEFAULT 0,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uno_por_tipo (de_id, objetivo, objetivo_id, para_id, tipo),
            INDEX (objetivo, objetivo_id),
            INDEX (para_id, avisado),
            INDEX (creado_en)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    });
}

/* Cuántos premios de cada tipo tiene cada objetivo.
   $claves: para 'obra' ids de obra; para 'resena' pares "itemId:userId".
   Devuelve [clave => [tipo => n]] (solo los que tienen alguno). */
function premios_resumen(PDO $pdo, string $objetivo, array $claves): array {
    $out = [];
    if (!$claves) return $out;
    if ($objetivo === 'obra') {
        $ids = array_values(array_unique(array_map('intval', $claves)));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT objetivo_id k, tipo, COUNT(*) n FROM melon_premios
                             WHERE objetivo = 'obra' AND objetivo_id IN ($ph) GROUP BY objetivo_id, tipo");
        $st->execute($ids);
    } else {
        $items = [];
        foreach ($claves as $c) { $items[(int)explode(':', (string)$c)[0]] = true; }
        $ids = array_keys($items);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT CONCAT(objetivo_id, ':', para_id) k, tipo, COUNT(*) n FROM melon_premios
                             WHERE objetivo = 'resena' AND objetivo_id IN ($ph) GROUP BY objetivo_id, para_id, tipo");
        $st->execute($ids);
    }
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['k']][$r['tipo']] = (int)$r['n'];
    return $out;
}

/* Qué premios ha dado ya $uid a esos objetivos (para marcar en la ventana
   los que ya no puede repetir). [clave => [tipo, …]] */
function premios_mios(PDO $pdo, int $uid, string $objetivo, array $claves): array {
    $out = [];
    if (!$claves || $uid <= 0) return $out;
    $ids = [];
    foreach ($claves as $c) $ids[(int)explode(':', (string)$c)[0]] = true;
    $ids = array_keys($ids);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT objetivo_id, para_id, tipo FROM melon_premios
                         WHERE de_id = ? AND objetivo = ? AND objetivo_id IN ($ph)");
    $st->execute(array_merge([$uid, $objetivo], $ids));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = $objetivo === 'obra' ? (string)$r['objetivo_id'] : $r['objetivo_id'] . ':' . $r['para_id'];
        $out[$k][] = $r['tipo'];
    }
    return $out;
}
