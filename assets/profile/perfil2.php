<?php
/* ──────────────────────────────────────────────────────────────────────
   PERFIL NUEVO (estilo Steam) — fase 1
   ──────────────────────────────────────────────────────────────────────
   Lo usa assets/profile/api.php (get-profile / view-user devuelven `v2`,
   y las acciones de comentarios, expositores y capturas).

   - Comentarios del muro (profile_comments): sustituyen a los posts. Los
     posts que ya había (y sus comentarios) pasan a comentarios del muro
     del dueño la primera vez que se carga su perfil; se borran "en
     blando" (deleted_at) para que esa copia no los vuelva a crear.
   - Expositores (profile_showcases): cada usuario elige cuáles y en qué
     orden. Huecos: 2 de serie + los comprados en la tienda (hueco 3, 4
     y 5, en orden). Tipos: media (Media favorita: juegos, películas,
     series, libros o música, uno por tipo; 3 elementos + mejoras
     media-<tipo>-4/5), shots, review, steam_rare, steam_ach (filas de 7
     logros + mejoras steam-rare|ach-fila-2/3, máximo 3 filas), game_feat (Juego
     destacado), playlist (Playlist destacada), text (Texto libre) y los
     de la Galería: gal_obras (Obras de la Galería: 3 obras + mejoras
     gal-obras-4/5), gal_feat (Obra destacada) y gal_artista (Artista de
     la Galería, sus números). Los de la Galería son gratis y solo
     enseñan lo que quien mira puede ver ("solo amigos" incluido).
     Reseña, Juego y Playlist destacada se compran en la tienda
     (PF2_PAID): sin comprar se guardan pero no salen. Los tipos viejos
     games / movies / series / books / music pasan a media al leerlos.
   - Capturas (profile_screenshots): imágenes de la Galería del usuario
     (su Google Drive). El navegador las hace públicas en Drive y aquí solo
     se guarda el enlace (drive_id + url), su pie de foto y el juego. Las
     primeras versiones guardaban la imagen subida (file/mime/data, en
     uploads/screenshots/ con copia en la BD); screenshot.php sigue
     sirviendo esas.
   - Medallas (bronce / plata / oro) y nivel con lo que ya se guarda:
     bronce 100 XP, plata +200, oro +300. El nivel sube cada vez más
     despacio: del 1 al 2 hacen falta 100 XP, del 2 al 3 otros 200, del
     3 al 4 otros 300… (pf2_nivel). Las medallas no dan puntos de autismo.
   ────────────────────────────────────────────────────────────────────── */

require_once dirname(__DIR__) . '/cache-helpers.php';   /* portadas de álbum en caché (find-album) */
require_once __DIR__ . '/steam.php';                     /* fase 2: horas y logros de Steam */
require_once __DIR__ . '/racha.php';                     /* racha diaria (fueguito) e invitaciones */

const PF2_BASE_SLOTS   = 2;
const PF2_SLOT_SLUGS   = ['expositor-hueco-3', 'expositor-hueco-4', 'expositor-hueco-5'];
const PF2_TYPES        = ['media', 'shots', 'review', 'steam_rare', 'steam_ach', 'game_feat', 'playlist', 'text', 'gal_obras', 'gal_feat', 'gal_artista'];
const PF2_FAV_CATS     = ['games', 'movies', 'series', 'books'];   /* catálogo de títulos (game-catalog) */
const PF2_MEDIA_CATS   = ['games', 'movies', 'series', 'books', 'music'];
const PF2_MEDIA_BASE   = 3;                                        /* + media-<tipo>-4 y -5 */
const PF2_MEDIA_MAX    = 5;
const PF2_ACH_ROW      = 7;                                        /* logros por fila */
const PF2_ACH_ROWS_MAX = 3;                                        /* 1 + steam-…-fila-2/3 (máximo 3 filas) */
const PF2_MAX_STEAM_ACH = PF2_ACH_ROW * PF2_ACH_ROWS_MAX;
/* Expositores que se compran en la tienda (tipo => slug). */
const PF2_PAID         = ['review' => 'expositor-resena', 'game_feat' => 'expositor-juego-destacado', 'playlist' => 'expositor-playlist'];
const PF2_MAX_FEAT_ACH = 8;
const PF2_MAX_TEXT     = 1000;
const PF2_PLAYLIST_TRACKS = 5;
const PF2_MAX_SHOTS    = 3;
const PF2_GAL_BASE     = 3;                                        /* Obras de la Galería: + gal-obras-4 y -5 */
const PF2_GAL_MAX      = 5;

/* Medallas: [clave, nombre, emoji, unidad, umbrales bronce/plata/oro].
   De dónde sale cada número: pf2_stats. "Veterano" va por años (365,
   730, 1095 días). Las no ganadas no se enseñan en el perfil. */
const PF2_MEDALS = [
    ['listen',  'Melómano',    '🎧', 'h escuchadas',           [100, 500, 1000]],
    ['reviews', 'Crítico',     '⭐', 'reseñas',                [10, 50, 100]],
    ['art',     'Artista',     '🎨', 'obras publicadas',       [5, 25, 100]],
    ['days',    'Veterano',    '📅', 'días en Melon Hub',      [365, 730, 1095]],
    ['games',   'Jugador',     '🎮', 'partidas ganadas',       [50, 250, 500]],
    ['spent',   'Derrochador', '💸', 'puntos de autismo gastados', [1000, 5000, 20000]],
];
const PF2_TIER_XP = [0, 100, 300, 600];   /* XP acumulada por nivel de medalla */
/* Dibujo de cada medalla (assets/img/Medallas/<base><nivel>.png, 64×64,
   un PNG por nivel: 1 bronce, 2 plata, 3 oro). Sin entrada aquí, el
   dibujo SVG + emoji de siempre. La de Tester es una sola imagen. */
const PF2_MEDAL_SPRITES = [
    'listen'  => 'MedallaMusica',
    'reviews' => 'MedallaResenas',
    'art'     => 'MedallaArte',
    'days'    => 'MedallaTiempo',
    'games'   => 'MedallaJuegos',
    'spent'   => 'MedallaPuntos',
];
const PF2_TESTER_SPRITE = 'assets/img/Medallas/MedallaTester.png';
/* Medalla única "Tester" (🖥️, color de acento): la lista se lleva a mano.
   Nombres de usuario de iniciar sesión, en minúsculas (usuarios.username).
   No da XP ni puntos y a quien no está en la lista no le sale. */
const PF2_TESTERS = [
];

/* ── Tablas (idempotente, una vez por petición) ───────────────────── */
function pf2_ensure(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    /* Una vez por versión de este archivo (melon_esquema), no en
       cada petición: ver .claude/notas/rendimiento.md. */
    require_once dirname(__DIR__) . '/php/esquema.php';
    melon_esquema($pdo, 'perfil-v2', __FILE__, function (PDO $pdo) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS profile_comments (
                id               INT AUTO_INCREMENT PRIMARY KEY,
                profile_user_id  INT NOT NULL,
                author_id        INT NOT NULL,
                text             TEXT NOT NULL,
                image_url        VARCHAR(2000) NULL,
                created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                deleted_at       TIMESTAMP NULL,
                from_post_id     INT NULL,
                from_pcomment_id INT NULL,
                UNIQUE KEY uq_from_post (from_post_id),
                UNIQUE KEY uq_from_pcomment (from_pcomment_id),
                INDEX idx_wall (profile_user_id, deleted_at, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE IF NOT EXISTS profile_showcases (
                user_id   INT NOT NULL,
                position  TINYINT NOT NULL,
                type      VARCHAR(20) NOT NULL,
                config    TEXT NULL,
                PRIMARY KEY (user_id, position)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("CREATE TABLE IF NOT EXISTS profile_screenshots (
                id          INT AUTO_INCREMENT PRIMARY KEY,
                user_id     INT NOT NULL,
                file        VARCHAR(80) NULL,
                mime        VARCHAR(30) NULL,
                data        MEDIUMBLOB NULL,
                drive_id    VARCHAR(80) NULL,
                url         VARCHAR(500) NULL,
                caption     VARCHAR(200) NOT NULL DEFAULT '',
                game_title  VARCHAR(200) NOT NULL DEFAULT '',
                created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user (user_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (Throwable $e) { /* sin permisos de CREATE: el resto degrada */ }
        /* Tablas de la primera versión (capturas subidas): columnas de Drive. */
        try {
            if (!$pdo->query("SHOW COLUMNS FROM profile_screenshots LIKE 'drive_id'")->fetch()) {
                $pdo->exec("ALTER TABLE profile_screenshots
                              MODIFY file VARCHAR(80) NULL, MODIFY mime VARCHAR(30) NULL,
                              ADD COLUMN drive_id VARCHAR(80) NULL, ADD COLUMN url VARCHAR(500) NULL");
            }
        } catch (Throwable $e) { /* ya estaba */ }
    });
    /* Fecha de alta (medalla Veterano y "En Melon Hub N días"). La tabla
       usuarios no tenía created_at y la consulta fallaba en silencio (0
       días). Se añade y a las cuentas de antes se les pone lo más viejo
       que se sabe de ellas (primera canción, mensaje, reseña, compra…);
       solo toca filas sin fecha, así que repetirlo no cambia nada. Las
       cuentas nuevas la llevan sola (DEFAULT CURRENT_TIMESTAMP). */
    melon_esquema($pdo, 'usuarios-alta', __FILE__, function (PDO $pdo) {
        $pdo->exec("ALTER TABLE usuarios ADD COLUMN IF NOT EXISTS created_at DATETIME NULL DEFAULT NULL");
        $fuentes = [
            "SELECT user_id u, MIN(played_at) f FROM music_plays GROUP BY user_id",
            "SELECT from_user_id u, MIN(sent_at) f FROM messages GROUP BY from_user_id",
            "SELECT user_id u, MIN(reviewed_at) f FROM list_item_reviews GROUP BY user_id",
            "SELECT user_id u, MIN(created_at) f FROM posts GROUP BY user_id",
            "SELECT follower_id u, MIN(created_at) f FROM follows GROUP BY follower_id",
            "SELECT user_id u, MIN(created_at) f FROM notifications GROUP BY user_id",
            "SELECT user_id u, MIN(creado_en) f FROM tienda_compras GROUP BY user_id",
            "SELECT author_id u, MIN(created_at) f FROM profile_comments GROUP BY author_id",
            "SELECT user_id u, MIN(created_at) f FROM profile_screenshots GROUP BY user_id",
            "SELECT user_id u, MIN(dia) f FROM wordelon_partidas GROUP BY user_id",
            "SELECT user_id u, MIN(dia) f FROM bm_partidas WHERE dia IS NOT NULL GROUP BY user_id",
            "SELECT user_id u, MIN(updated_at) f FROM user_settings GROUP BY user_id",
        ];
        $primero = [];
        foreach ($fuentes as $sql) {
            try {
                foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $u = (int)$r['u']; $f = (string)$r['f'];
                    if ($u > 0 && $f !== '' && $f > '2000' && (!isset($primero[$u]) || $f < $primero[$u])) $primero[$u] = $f;
                }
            } catch (Throwable $e) { /* esa tabla o columna no está en este entorno */ }
        }
        /* La mejor pista: desktops/<usuario>-desktop.php se escribe solo al
           registrarse (register-user.php) y el deploy no lo toca (está en
           .gitignore), así que su fecha es la del alta. Las de capi/angie
           van en git (fecha del deploy, más nueva): por eso se coge la más
           vieja de todas las pistas. */
        $raiz = dirname(__DIR__, 2) . '/desktops/';
        foreach ($pdo->query("SELECT id, username, label FROM usuarios WHERE created_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (array_unique([strtolower((string)$r['username']), strtolower((string)$r['label'])]) as $nom) {
                $t = $nom !== '' ? @filemtime($raiz . $nom . '-desktop.php') : false;
                if (!$t) continue;
                $f = date('Y-m-d H:i:s', $t);
                $u = (int)$r['id'];
                if (!isset($primero[$u]) || $f < $primero[$u]) $primero[$u] = $f;
            }
        }
        $st = $pdo->prepare("UPDATE usuarios SET created_at = ? WHERE id = ? AND created_at IS NULL");
        foreach ($primero as $u => $f) $st->execute([$f, $u]);
        $pdo->exec("UPDATE usuarios SET created_at = NOW() WHERE created_at IS NULL");
        $pdo->exec("ALTER TABLE usuarios MODIFY created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP");
    });
    /* Obras publicadas en Discord (medalla Artista): api.php
       (publish-discord) las apunta aquí, pero la tabla no la creaba nadie. */
    melon_esquema($pdo, 'webhook-posts', __FILE__, function (PDO $pdo) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS webhook_posts (
            message_id VARCHAR(40) PRIMARY KEY,
            user_id    INT NOT NULL,
            kind       VARCHAR(20) NOT NULL DEFAULT 'discord',
            channel_id VARCHAR(40) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user (user_id, kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    });
    /* El catálogo de la tienda, siempre (tiene su propia huella). */
    pf2_ensureStoreItems($pdo);
}

/* Los huecos de la tienda (pestaña "Perfil", expositor-hueco-3/4/5)
   están en assets/tienda/catalogo.json con el resto de objetos. */
function pf2_ensureStoreItems(PDO $pdo): void {
    require_once dirname(__DIR__) . '/tienda/catalogo.php';
    tiendaSyncCatalogo($pdo);
    tiendaEnsureGastos($pdo);   /* lo gastado, para la medalla Derrochador */
}

/* ── Posts → comentarios del muro (por usuario, idempotente) ──────── */
function pf2_migratePosts(PDO $pdo, int $uid): void {
    try {
        $pdo->prepare("INSERT IGNORE INTO profile_comments
                (profile_user_id, author_id, text, image_url, created_at, from_post_id)
            SELECT p.user_id, p.user_id, COALESCE(p.text, ''), p.image_url, p.created_at, p.id
              FROM posts p WHERE p.user_id = ?")->execute([$uid]);
        $pdo->prepare("INSERT IGNORE INTO profile_comments
                (profile_user_id, author_id, text, created_at, from_pcomment_id)
            SELECT p.user_id, c.user_id, c.text, c.created_at, c.id
              FROM post_comments c JOIN posts p ON p.id = c.post_id WHERE p.user_id = ?")->execute([$uid]);
    } catch (Throwable $e) { /* sin posts en este entorno */ }
}

/* ── Huecos ──────────────────────────────────────────────────────── */
/* Slugs comprados de la pestaña Perfil (huecos, expositores de pago y
   mejoras). Se recuerda por petición; `$fresh` lo vuelve a leer (tras
   guardar no hace falta: guardar no compra nada). */
function pf2_ownedSlugs(PDO $pdo, int $uid): array {
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    try {
        $st = $pdo->prepare("SELECT DISTINCT i.slug FROM tienda_compras c
                             JOIN tienda_items i ON i.id = c.item_id
                             WHERE c.user_id = ? AND i.slug IS NOT NULL");
        $st->execute([$uid]);
        return $cache[$uid] = array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN), true);
    } catch (Throwable $e) {
        return [];
    }
}

function pf2_slots(PDO $pdo, int $uid): int {
    $own = pf2_ownedSlugs($pdo, $uid);
    $n = 0;
    foreach (PF2_SLOT_SLUGS as $sl) if (isset($own[$sl])) $n++;
    return PF2_BASE_SLOTS + $n;
}

/* Lo comprado que cambia los expositores (`v2.perks`):
     unlocked  — tipo de pago => comprado;
     media     — tipo => cuántos elementos caben (3, 4 o 5);
     steamRows — steam_rare / steam_ach => filas de 7 logros (1 a 3);
     galObras  — cuántas obras caben en Obras de la Galería (3, 4 o 5). */
function pf2_perks(PDO $pdo, int $uid): array {
    $own = pf2_ownedSlugs($pdo, $uid);
    $unlocked = [];
    foreach (PF2_PAID as $type => $slug) $unlocked[$type] = isset($own[$slug]);
    $media = [];
    foreach (PF2_MEDIA_CATS as $cat) {
        $media[$cat] = PF2_MEDIA_BASE + (isset($own["media-$cat-4"]) ? 1 : 0) + (isset($own["media-$cat-5"]) ? 1 : 0);
    }
    $rows = [];
    foreach (['steam_rare' => 'rare', 'steam_ach' => 'ach'] as $type => $k) {
        $r = 1;
        for ($i = 2; $i <= PF2_ACH_ROWS_MAX; $i++) if (isset($own["steam-$k-fila-$i"])) $r++;
        $rows[$type] = $r;
    }
    $gal = PF2_GAL_BASE + (isset($own['gal-obras-4']) ? 1 : 0) + (isset($own['gal-obras-5']) ? 1 : 0);
    return ['unlocked' => $unlocked, 'media' => $media, 'steamRows' => $rows, 'galObras' => $gal];
}

/* ── Utilidades ──────────────────────────────────────────────────── */
function pf2_userRow(PDO $pdo, int $uid): ?array {
    $st = $pdo->prepare("SELECT id, user_key, username, label FROM usuarios WHERE id = ?");
    $st->execute([$uid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
function pf2_label(array $u): string { return (string)($u['label'] ?: $u['username'] ?: $u['user_key']); }
function pf2_avatar(array $u): string {
    return function_exists('getUserImage') ? (string)getUserImage(pf2_label($u)) : '';
}
function pf2_one(PDO $pdo, string $sql, array $args) {
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

/* ── Comentarios del muro ────────────────────────────────────────── */
function pf2_comments(PDO $pdo, int $profileUid, int $viewerUid): array {
    try {
        $st = $pdo->prepare("SELECT c.id, c.author_id, c.text, c.image_url, UNIX_TIMESTAMP(c.created_at) AS ts,
                                    u.user_key, u.username, u.label
                               FROM profile_comments c JOIN usuarios u ON u.id = c.author_id
                              WHERE c.profile_user_id = ? AND c.deleted_at IS NULL
                              ORDER BY c.created_at DESC, c.id DESC LIMIT 100");
        $st->execute([$profileUid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = [
                'id'        => (int)$r['id'],
                'authorKey' => $r['user_key'],
                'author'    => pf2_label($r),
                'avatar'    => pf2_avatar($r),
                'text'      => (string)$r['text'],
                'imageUrl'  => $r['image_url'] ?: null,
                'ts'        => (int)$r['ts'],
                /* Borra el dueño del muro (cualquiera) o quien lo escribió. */
                'canDelete' => $viewerUid === $profileUid || $viewerUid === (int)$r['author_id'],
            ];
        }
        return $out;
    } catch (Throwable $e) { return []; }
}

/* ── Medallas, nivel y actividad ─────────────────────────────────── */
/* Nivel con la XP total: del 1 al 2 cuestan 100, del 2 al 3 otros 200,
   del N al N+1 otros N×100. Devuelve [nivel, XP dentro de ese nivel]. */
function pf2_nivel(int $xp): array {
    $nivel = 1;
    while ($xp >= 100 * $nivel) { $xp -= 100 * $nivel; $nivel++; }
    return [$nivel, $xp];
}

/* ── Fechas de obtención de las medallas (medallas_fechas, ver
   assets/php/beta.php) ─────────────────────────────────────────────── */
function pf2_fechasMedallas(PDO $pdo, int $uid): array {
    try {
        require_once dirname(__DIR__) . '/php/beta.php';
        melon_betaEsquema($pdo);
        $st = $pdo->prepare("SELECT medalla, obtenida FROM medallas_fechas WHERE user_id = ?");
        $st->execute([$uid]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) {
        error_log('[medallas] ' . $e->getMessage());
        return [];
    }
}
/* Guarda la fecha (null = ahora) y devuelve la que queda guardada. */
function pf2_guardarFecha(PDO $pdo, int $uid, string $key, ?string $fecha): ?string {
    $fecha = $fecha ?: date('Y-m-d H:i:s');
    try {
        $pdo->prepare("INSERT IGNORE INTO medallas_fechas (user_id, medalla, obtenida) VALUES (?, ?, ?)")->execute([$uid, $key, $fecha]);
    } catch (Throwable $e) {
        error_log('[medallas] ' . $e->getMessage());
    }
    return $fecha;
}
/* Cuándo se cruzó el primer umbral, con los datos que hay (la canción con
   la que se llegó a las horas, la N-ésima reseña o victoria, el día que
   se cumplió el año…). Así las medallas que ya se tenían antes de guardar
   fechas salen con la suya y no con la de hoy. null si no se puede saber
   (entonces se guarda la de ahora). Las mismas cuentas que pf2_stats. */
function pf2_fechaUmbral(PDO $pdo, int $uid, string $key, int $th): ?string {
    if ($th < 1) return null;
    /* Filas [fecha, cantidad] de cada parte, cada una por su lado (si un
       juego o tabla no está, las demás valen); se ordenan y se suman. */
    $partes = function (array $sqls) use ($pdo, $uid): array {
        $out = [];
        foreach ($sqls as [$sql, $args]) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute($args);
                foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) if ($r[0]) $out[] = [(string)$r[0], (int)$r[1]];
            } catch (Throwable $_) { /* tabla que no existe aquí */ }
        }
        usort($out, fn($a, $b) => strcmp($a[0], $b[0]));
        return $out;
    };
    $cruce = function (array $filas, int $meta): ?string {
        $acc = 0;
        foreach ($filas as [$f, $n]) { $acc += $n; if ($acc >= $meta) return $f; }
        return null;
    };
    switch ($key) {
        case 'listen':
            return $cruce($partes([["SELECT played_at, IF(duration_s > 0, duration_s, 180) FROM music_plays WHERE user_id = ?", [$uid]]]), $th * 3600);
        case 'reviews':
            return $cruce($partes([["SELECT r.reviewed_at, 1 FROM list_item_reviews r JOIN list_items i ON i.id = r.item_id WHERE r.user_id = ?", [$uid]]]), $th);
        case 'art':
            return $cruce($partes([["SELECT created_at, 1 FROM webhook_posts WHERE user_id = ? AND kind = 'discord'", [$uid]]]), $th);
        case 'days':
            $f = pf2_one($pdo, "SELECT DATE_ADD(created_at, INTERVAL " . (int)$th . " DAY) FROM usuarios WHERE id = ?", [$uid]);
            return $f ? (string)$f : null;
        case 'games':
            return $cruce($partes([
                ["SELECT TIMESTAMP(dia), 1 FROM wordelon_partidas WHERE user_id = ? AND acertado = 1", [$uid]],
                ["SELECT FROM_UNIXTIME(COALESCE(fin_ms, inicio_ms) / 1000), 1 FROM bm_partidas WHERE user_id = ? AND estado = 'ganada'", [$uid]],
                ["SELECT FROM_UNIXTIME(fin / 1000), 1 FROM ajz_partidas WHERE estado = 'terminada' AND fin IS NOT NULL
                    AND ((blanco_id = ? AND resultado = '1-0') OR (negro_id = ? AND resultado = '0-1'))", [$uid, $uid]],
            ]), $th);
        case 'spent':
            return $cruce($partes([
                ["SELECT creado_en, precio FROM tienda_gastos WHERE user_id = ?", [$uid]],
                ["SELECT creado_en, precio FROM tienda_regalos WHERE from_user_id = ? AND estado NOT IN ('rechazado', 'devuelto')", [$uid]],
                ["SELECT FROM_UNIXTIME(fin / 1000), apuesta FROM ajz_partidas WHERE estado = 'terminada' AND apuesta > 0 AND fin IS NOT NULL
                    AND ((blanco_id = ? AND resultado = '0-1') OR (negro_id = ? AND resultado = '1-0'))", [$uid, $uid]],
            ]), $th);
    }
    return null;
}

/* Los valores de las medallas (horas escuchadas, reseñas, arte, días,
   partidas ganadas y puntos gastados) de VARIOS usuarios a la vez: cada
   parte es una consulta agrupada por usuario, así que cuesta lo mismo
   con 1 que con 30. Antes la lista de amigos llamaba a pf2_stats por
   cada amigo (unas 15 consultas por cabeza, la suma de todo lo que ha
   escuchado incluida) solo para sacar su nivel, y era lo que más tardaba
   al abrir un perfil. Cada parte va por separado: si un juego o una
   tabla no está, el resto se sigue contando. */
function pf2_valores(PDO $pdo, array $uids): array {
    $uids = array_values(array_unique(array_map('intval', $uids)));
    $vals = [];
    foreach ($uids as $u) $vals[$u] = ['listen' => 0, 'reviews' => 0, 'art' => 0, 'days' => 0, 'games' => 0, 'spent' => 0];
    if (!$uids) return $vals;
    $ph = implode(',', array_fill(0, count($uids), '?'));
    /* [clave, SQL que devuelve (usuario, cantidad), repeticiones de la lista de ids] */
    $partes = [
        /* Lo escuchado de verdad (el reproductor manda los segundos). */
        ['listen',  "SELECT user_id, SUM(IF(duration_s > 0, duration_s, 180)) FROM music_plays WHERE user_id IN ($ph) GROUP BY user_id", 1],
        /* Reseñas con estrellas que siguen en una lista (no las de cosas borradas). */
        ['reviews', "SELECT r.user_id, COUNT(*) FROM list_item_reviews r JOIN list_items i ON i.id = r.item_id WHERE r.user_id IN ($ph) GROUP BY r.user_id", 1],
        ['art',     "SELECT user_id, COUNT(*) FROM webhook_posts WHERE user_id IN ($ph) AND kind = 'discord' GROUP BY user_id", 1],
        ['days',    "SELECT id, GREATEST(0, DATEDIFF(NOW(), created_at)) FROM usuarios WHERE id IN ($ph)", 1],
        /* Ganadas: Wordelon acertado, Buscaminas ganada (diaria o ronda
           del infinito) y Ajedrez ganado (retos y torneos). */
        ['games',   "SELECT user_id, COUNT(*) FROM wordelon_partidas WHERE user_id IN ($ph) AND acertado = 1 GROUP BY user_id", 1],
        ['games',   "SELECT user_id, COUNT(*) FROM bm_partidas WHERE user_id IN ($ph) AND estado = 'ganada' GROUP BY user_id", 1],
        ['games',   "SELECT IF(resultado = '1-0', blanco_id, negro_id) g, COUNT(*) FROM ajz_partidas WHERE estado = 'terminada'
                       AND ((blanco_id IN ($ph) AND resultado = '1-0') OR (negro_id IN ($ph) AND resultado = '0-1')) GROUP BY g", 2],
        /* Gastados: compras de la tienda (tienda_gastos, una fila por
           compra), regalos enviados que no se devolvieron y apuestas de
           ajedrez perdidas. */
        ['spent',   "SELECT user_id, SUM(precio) FROM tienda_gastos WHERE user_id IN ($ph) GROUP BY user_id", 1],
        ['spent',   "SELECT from_user_id, SUM(precio) FROM tienda_regalos WHERE from_user_id IN ($ph) AND estado NOT IN ('rechazado', 'devuelto') GROUP BY from_user_id", 1],
        ['spent',   "SELECT IF(resultado = '0-1', blanco_id, negro_id) p, SUM(apuesta) FROM ajz_partidas WHERE estado = 'terminada' AND apuesta > 0
                       AND ((blanco_id IN ($ph) AND resultado = '0-1') OR (negro_id IN ($ph) AND resultado = '1-0')) GROUP BY p", 2],
    ];
    foreach ($partes as [$k, $sql, $veces]) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute($veces === 2 ? array_merge($uids, $uids) : $uids);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$u, $n]) {
                if (isset($vals[(int)$u])) $vals[(int)$u][$k] += (int)$n;
            }
        } catch (Throwable $e) { /* esa tabla no está en este entorno */ }
    }
    foreach ($vals as &$v) $v['listen'] = intdiv($v['listen'], 3600);
    unset($v);
    return $vals;
}

/* XP de las medallas con esos valores (la de Tester no da XP). */
function pf2_xp(array $vals): int {
    $xp = 0;
    foreach (PF2_MEDALS as [$key, , , , $th]) {
        $tier = 0;
        foreach ($th as $i => $t) if ($vals[$key] >= $t) $tier = $i + 1;
        $xp += PF2_TIER_XP[$tier];
    }
    return $xp;
}

function pf2_stats(PDO $pdo, int $uid): array {
    $vals = pf2_valores($pdo, [$uid])[$uid];
    $medals = [];
    $xp = 0;
    foreach (PF2_MEDALS as [$key, $name, $emoji, $unit, $th]) {
        $v = $vals[$key];
        $tier = 0;
        foreach ($th as $i => $t) if ($v >= $t) $tier = $i + 1;
        $xp += PF2_TIER_XP[$tier];
        $next = $tier < count($th) ? $th[$tier] : null;
        $prev = $tier > 0 ? $th[$tier - 1] : 0;
        $medals[] = [
            'key'      => $key,
            'name'     => $name,
            'emoji'    => $emoji,
            'unit'     => $unit,
            'value'    => $v,
            'tier'     => $tier,                 /* 0 = aún sin medalla */
            'next'     => $next,                 /* siguiente umbral (null = el último nivel) */
            'progress' => $next === null ? 100 : (int)floor(100 * max(0, $v - $prev) / max(1, $next - $prev)),
            'sprite'   => isset(PF2_MEDAL_SPRITES[$key]) && $tier > 0
                ? 'assets/img/Medallas/' . PF2_MEDAL_SPRITES[$key] . $tier . '.png' : null,
        ];
    }
    /* Fechas de obtención (medallas_fechas): la del primer nivel; subir de
       nivel no la cambia. La que falta se calcula una vez (cuándo se cruzó
       el umbral, pf2_fechaUmbral) y se guarda. */
    $fechas = pf2_fechasMedallas($pdo, $uid);
    foreach ($medals as $i => $m) {
        if ($m['tier'] < 1) continue;
        if (!isset($fechas[$m['key']])) {
            $th = 0;
            foreach (PF2_MEDALS as $def) if ($def[0] === $m['key']) $th = $def[4][0];
            $fechas[$m['key']] = pf2_guardarFecha($pdo, $uid, $m['key'], pf2_fechaUmbral($pdo, $uid, $m['key'], $th));
        }
        $medals[$i]['date'] = $fechas[$m['key']] ? substr($fechas[$m['key']], 0, 10) : null;
    }
    /* Tester: suscribirse al programa beta la da (assets/beta/api.php) y
       darse de baja no la quita; la lista a mano sigue valiendo. */
    $user = strtolower((string)pf2_one($pdo, "SELECT username FROM usuarios WHERE id = ?", [$uid]));
    $enLista = $user !== '' && in_array($user, array_map('strtolower', PF2_TESTERS), true);
    if ($enLista && !isset($fechas['tester'])) $fechas['tester'] = pf2_guardarFecha($pdo, $uid, 'tester', null);
    if ($enLista || isset($fechas['tester'])) {
        /* Siempre la primera de todas (pedido así), en el PC y en el móvil.
           La "mejor medalla" (pf2Mejor del móvil) la trata aparte. */
        array_unshift($medals, ['key' => 'tester', 'name' => 'Tester', 'emoji' => '🖥️', 'unit' => '', 'value' => 0,
                     'tier' => 1, 'next' => null, 'progress' => 100, 'unique' => true,
                     'desc' => 'Ayudó a probar Melon Hub', 'sprite' => PF2_TESTER_SPRITE,
                     'date' => $fechas['tester'] ? substr($fechas['tester'], 0, 10) : null]);
    }
    /* Premios recibidos (Galería y reseñas, assets/galeria/premios.php):
       como las medallas, solo los que tiene, en el orden de los tipos. Si
       la tabla aún no existe (nadie ha abierto la Galería), ninguno. */
    $premios = [];
    try {
        require_once dirname(__DIR__) . '/galeria/premios.php';
        $porTipo = [];
        $st = $pdo->prepare('SELECT tipo, COUNT(*) n FROM melon_premios WHERE para_id = ? GROUP BY tipo');
        $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $porTipo[$r['tipo']] = (int)$r['n'];
        foreach (PREMIOS as $k => $nombre) if (!empty($porTipo[$k])) $premios[] = ['key' => $k, 'name' => $nombre, 'n' => $porTipo[$k]];
    } catch (Throwable $e) {}
    [$level, $into] = pf2_nivel($xp);
    return [
        'level'   => $level,
        'xp'      => $xp,
        'xpInto'  => $into,              /* XP dentro del nivel actual */
        'xpNeed'  => 100 * $level,       /* XP que hace falta para el siguiente */
        'medals'  => $medals,
        'counts'  => [
            'reviews' => $vals['reviews'],
            'shots'   => (int)pf2_one($pdo, "SELECT COUNT(*) FROM profile_screenshots WHERE user_id = ?", [$uid]),
            'hours'   => $vals['listen'],
            'days'    => $vals['days'],
            'premios' => array_sum(array_column($premios, 'n')),
        ],
        'premios' => $premios,
    ];
}

/* ── Amigos (seguimiento mutuo) ──────────────────────────────────── */
function pf2_friends(PDO $pdo, int $uid): array {
    require_once dirname(__DIR__) . '/social-helpers.php';
    $ids = mutualFollowerIds($pdo, $uid);
    if (!$ids) return [];
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT id, user_key, username, label FROM usuarios WHERE id IN ($ph) ORDER BY label");
    $st->execute($ids);
    /* Última conexión (para "Última conexión: hace X"); el en línea y lo
       que escucha lo pone el navegador con la presencia de cada 20 s. */
    $vistos = [];
    try {
        $sp = $pdo->prepare("SELECT user_id, UNIX_TIMESTAMP(last_at) FROM user_presence WHERE user_id IN ($ph)");
        $sp->execute($ids);
        $vistos = $sp->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) { /* sin tabla de presencia */ }
    /* El nivel de todos de una vez (pf2_valores), no un pf2_stats entero
       por amigo. */
    $vals = pf2_valores($pdo, $ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = ['key' => $r['user_key'], 'label' => pf2_label($r), 'image' => pf2_avatar($r),
                  'level' => pf2_nivel(pf2_xp($vals[(int)$r['id']]))[0],
                  'lastSeen' => (int)($vistos[$r['id']] ?? 0)];
    }
    /* Como en Steam: de mayor a menor nivel (a igualdad, por nombre). */
    usort($out, fn($a, $b) => [$b['level'], mb_strtolower($a['label'])] <=> [$a['level'], mb_strtolower($b['label'])]);
    return $out;
}

/* ── Catálogo de juegos (los registrados en las reseñas/listas) ──────
   También el de películas, series y libros (sus "favoritos"). */
function pf2_gameCatalog(PDO $pdo, string $q, int $limit = 30, string $cat = 'games'): array {
    if (!in_array($cat, PF2_FAV_CATS, true)) return [];
    $q = trim($q);
    $args = [$cat];
    $where = "category = ? AND title <> ''";
    if ($q !== '') { $where .= " AND title LIKE ?"; $args[] = '%' . $q . '%'; }
    try {
        /* Un juego por título (sin distinguir mayúsculas); la imagen, la
           primera que haya. */
        $st = $pdo->prepare("SELECT MIN(title) AS title, MAX(NULLIF(image, '')) AS image, COUNT(*) AS n
                               FROM list_items WHERE $where
                              GROUP BY LOWER(title) ORDER BY n DESC, title LIMIT " . (int)$limit);
        $st->execute($args);
        return array_map(fn($r) => ['title' => $r['title'], 'image' => (string)$r['image']], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) { return []; }
}

/* Imagen de un juego (o película, serie, libro) por título: la del dueño
   o, si no tiene, cualquiera. */
function pf2_gameImage(PDO $pdo, int $uid, string $title, string $cat = 'games'): string {
    $img = pf2_one($pdo, "SELECT image FROM list_items WHERE owner_id = ? AND category = ? AND LOWER(title) = LOWER(?) AND image <> '' LIMIT 1", [$uid, $cat, $title]);
    if (!$img) $img = pf2_one($pdo, "SELECT image FROM list_items WHERE category = ? AND LOWER(title) = LOWER(?) AND image <> '' LIMIT 1", [$cat, $title]);
    return (string)($img ?: '');
}

/* Reseña del dueño de un item de su lista por categoría y título. */
function pf2_ownReview(PDO $pdo, int $uid, string $cat, string $title): ?array {
    try {
        $st = $pdo->prepare("SELECT i.id, i.title, i.image, i.artist, r.stars, r.comment
                               FROM list_items i
                               JOIN list_item_reviews r ON r.item_id = i.id AND r.user_id = ?
                              WHERE i.owner_id = ? AND i.category = ? AND LOWER(i.title) = LOWER(?) LIMIT 1");
        $st->execute([$uid, $uid, $cat, $title]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

/* ── Expositores ─────────────────────────────────────────────────── */
function pf2_cleanConfig(string $type, $cfg): array {
    $cfg = is_array($cfg) ? $cfg : [];
    switch ($type) {
        case 'media':
            /* Se guardan hasta 5 aunque solo quepan 3 (sin las mejoras salen
               los primeros; al comprarlas vuelven los demás). */
            $cat = in_array($cfg['cat'] ?? '', PF2_MEDIA_CATS, true) ? $cfg['cat'] : 'games';
            if ($cat === 'music') {
                return ['cat' => $cat, 'ids' => array_slice(array_values(array_unique(array_map('intval', (array)($cfg['ids'] ?? [])))), 0, PF2_MEDIA_MAX)];
            }
            $t = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 200), (array)($cfg['titles'] ?? [])), 'strlen'));
            return ['cat' => $cat, 'titles' => array_slice(array_values(array_unique($t)), 0, PF2_MEDIA_MAX)];
        case 'game_feat':
            $ach = array_values(array_unique(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 120), (array)($cfg['ach'] ?? [])), 'strlen')));
            return ['title' => mb_substr(trim((string)($cfg['title'] ?? '')), 0, 200), 'ach' => array_slice($ach, 0, PF2_MAX_FEAT_ACH)];
        case 'playlist':
            return ['id' => max(0, (int)($cfg['id'] ?? 0))];
        case 'text':
            $t = str_replace(["\r\n", "\r"], "\n", (string)($cfg['text'] ?? ''));
            return ['text' => mb_substr(trim($t), 0, PF2_MAX_TEXT)];
        case 'shots':
            return ['ids' => array_slice(array_values(array_unique(array_map('intval', (array)($cfg['ids'] ?? [])))), 0, PF2_MAX_SHOTS)];
        case 'review':
            $cat = in_array($cfg['category'] ?? '', ['movies', 'series', 'books', 'games', 'music'], true) ? $cfg['category'] : '';
            return ['category' => $cat, 'title' => mb_substr(trim((string)($cfg['title'] ?? '')), 0, 200)];
        case 'steam_rare':
        case 'gal_artista':
            return [];
        case 'gal_obras':
            /* Como Media favorita: se guardan hasta 5 aunque quepan 3. */
            return ['ids' => array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($cfg['ids'] ?? []))))), 0, PF2_GAL_MAX)];
        case 'gal_feat':
            return ['id' => max(0, (int)($cfg['id'] ?? 0))];
        case 'steam_ach':
            $items = [];
            foreach ((array)($cfg['items'] ?? []) as $it) {
                $app = (int)($it['appid'] ?? 0);
                $api = mb_substr(trim((string)($it['apiname'] ?? '')), 0, 120);
                /* game: nombre del juego (los que no están en su biblioteca no
                   lo traen de Steam; steam_picked). */
                $game = mb_substr(trim((string)($it['game'] ?? '')), 0, 200);
                if ($app > 0 && $api !== '') $items[$app . '|' . $api] = ['appid' => $app, 'apiname' => $api, 'game' => $game];
            }
            return ['items' => array_slice(array_values($items), 0, PF2_MAX_STEAM_ACH)];
    }
    return [];
}

/* Tipo + config limpios; los viejos (games, movies, series, books,
   music) pasan a Media favorita de ese tipo. null = tipo desconocido. */
function pf2_normShowcase(string $type, $cfg): ?array {
    $cfg = is_array($cfg) ? $cfg : [];
    if (in_array($type, PF2_MEDIA_CATS, true)) { $cfg['cat'] = $type; $type = 'media'; }
    if (!in_array($type, PF2_TYPES, true)) return null;
    return ['type' => $type, 'config' => pf2_cleanConfig($type, $cfg)];
}

/* Una Media favorita por tipo: si se repite, vale la primera. */
function pf2_dedupeMedia(array $list): array {
    $seen = [];
    $out = [];
    foreach ($list as $s) {
        if ($s['type'] === 'media') {
            if (isset($seen[$s['config']['cat']])) continue;
            $seen[$s['config']['cat']] = true;
        }
        $out[] = $s;
    }
    return $out;
}

function pf2_rawShowcases(PDO $pdo, int $uid): array {
    try {
        $st = $pdo->prepare("SELECT type, config FROM profile_showcases WHERE user_id = ? ORDER BY position");
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = pf2_normShowcase((string)$r['type'], json_decode((string)$r['config'], true));
            if ($n) $out[] = $n;
        }
        return pf2_dedupeMedia($out);
    } catch (Throwable $e) { return []; }
}

function pf2_saveShowcases(PDO $pdo, int $uid, array $list): array {
    $slots = pf2_slots($pdo, $uid);
    $clean = [];
    foreach ($list as $s) {
        $n = pf2_normShowcase((string)($s['type'] ?? ''), $s['config'] ?? []);
        if ($n) $clean[] = $n;
    }
    $clean = pf2_dedupeMedia($clean);
    if (count($clean) > $slots) {
        return ['ok' => false, 'error' => 'Solo tienes ' . $slots . ' huecos de expositor.'];
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM profile_showcases WHERE user_id = ?")->execute([$uid]);
        $ins = $pdo->prepare("INSERT INTO profile_showcases (user_id, position, type, config) VALUES (?, ?, ?, ?)");
        foreach ($clean as $i => $s) $ins->execute([$uid, $i, $s['type'], json_encode($s['config'], JSON_UNESCAPED_UNICODE)]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'No se pudieron guardar los expositores.'];
    }
    return ['ok' => true];
}

/* Expositores con sus datos ya listos para pintar. */
function pf2_showcases(PDO $pdo, int $uid, int $viewerUid = 0): array {
    $out = [];
    $raw = pf2_rawShowcases($pdo, $uid);
    /* Steam (fase 2): solo si está vinculado y hay clave. */
    $sid = steam_key() !== '' ? steam_idOf($pdo, $uid) : '';
    $owned = $sid !== '' ? steam_owned($sid) : null;
    $perks = pf2_perks($pdo, $uid);
    $favTitles = [];
    foreach ($raw as $s) {
        if ($s['type'] === 'media' && $s['config']['cat'] === 'games') $favTitles = array_slice($s['config']['titles'], 0, $perks['media']['games']);
    }
    $viewerUid = $viewerUid ?: $uid;
    /* Los logros de todos los juegos que van a salir, pedidos a Steam a
       la vez (steam_precalentar) antes de pintar uno a uno. Solo los de
       su biblioteca: los de fuera los busca steam_resolve, que ya va en
       paralelo. */
    if ($owned) {
        $apps = [];
        $titulo = function (string $t) use ($owned, &$apps) { if ($g = steam_match($owned, $t)) $apps[] = $g['appid']; };
        foreach ($raw as $s) {
            $c = $s['config'];
            if (isset(PF2_PAID[$s['type']]) && !$perks['unlocked'][$s['type']]) continue;
            if ($s['type'] === 'media' && $c['cat'] === 'games') foreach (array_slice($c['titles'], 0, $perks['media']['games']) as $t) $titulo($t);
            elseif ($s['type'] === 'game_feat' && $c['title'] !== '') $titulo($c['title']);
            elseif ($s['type'] === 'steam_ach') foreach ($c['items'] as $it) $apps[] = (int)$it['appid'];
            elseif ($s['type'] === 'steam_rare') {
                foreach ($favTitles as $t) $titulo($t);
                $top = $owned;
                usort($top, fn($a, $b) => $b['minutes'] <=> $a['minutes']);
                foreach (array_slice($top, 0, 10) as $g) if ($g['minutes'] > 0) $apps[] = $g['appid'];
            }
        }
        steam_precalentar($sid, $apps);
    }
    foreach ($raw as $s) {
        $cfg = $s['config'];
        $data = [];
        /* De pago sin comprar: se conserva lo elegido, pero sin datos (no
           sale; el dueño lo ve en Personalizar como bloqueado). */
        if (isset(PF2_PAID[$s['type']]) && !$perks['unlocked'][$s['type']]) {
            $out[] = ['type' => $s['type'], 'config' => $cfg, 'data' => [], 'locked' => true];
            continue;
        }
        /* Media favorita: se pinta como el tipo que tenga, con los
           elementos que quepan (3 + mejoras). */
        $kind = $s['type'];
        if ($kind === 'media') {
            $kind = $cfg['cat'];
            $lim = $perks['media'][$kind];
            if ($kind === 'music') $cfg['ids'] = array_slice($cfg['ids'], 0, $lim);
            else $cfg['titles'] = array_slice($cfg['titles'], 0, $lim);
        }
        switch ($kind) {
            case 'games':
                foreach ($cfg['titles'] as $t) {
                    $rev = pf2_ownReview($pdo, $uid, 'games', $t);
                    $data[] = [
                        'title' => $t,
                        'image' => pf2_gameImage($pdo, $uid, $t),
                        'stars' => $rev ? (float)$rev['stars'] : null,
                        /* null = sin Steam; inSteam false = no está en su biblioteca. */
                        'steam' => $sid !== '' ? steam_gameStats($sid, $owned, $t) : null,
                    ];
                }
                break;
            case 'movies':
            case 'series':
            case 'books':
                foreach ($cfg['titles'] as $t) {
                    $rev = pf2_ownReview($pdo, $uid, $kind, $t);
                    $data[] = [
                        'title' => $t,
                        'image' => pf2_gameImage($pdo, $uid, $t, $kind),
                        'stars' => $rev ? (float)$rev['stars'] : null,
                    ];
                }
                break;
            case 'game_feat':
                if ($cfg['title'] !== '') {
                    $rev = pf2_ownReview($pdo, $uid, 'games', $cfg['title']);
                    $data = [
                        'title'   => $cfg['title'],
                        'image'   => pf2_gameImage($pdo, $uid, $cfg['title']),
                        'stars'   => $rev ? (float)$rev['stars'] : null,
                        'comment' => $rev ? (string)$rev['comment'] : '',
                        /* null = sin Steam; inSteam false = no está en su biblioteca. */
                        'steam'   => $sid !== '' ? steam_featured($sid, $owned, $cfg['title'], $cfg['ach']) : null,
                    ];
                }
                break;
            case 'playlist':
                if ($cfg['id']) $data = pf2_playlist($pdo, $uid, $cfg['id']) ?? [];
                break;
            case 'text':
                if ($cfg['text'] !== '') $data = ['text' => $cfg['text']];
                break;
            case 'shots':
                if ($cfg['ids']) {
                    $ph = implode(',', array_fill(0, count($cfg['ids']), '?'));
                    $st = $pdo->prepare("SELECT id, caption, game_title, url FROM profile_screenshots WHERE user_id = ? AND id IN ($ph)");
                    $st->execute(array_merge([$uid], $cfg['ids']));
                    $byId = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byId[(int)$r['id']] = $r;
                    foreach ($cfg['ids'] as $id) {
                        if (!isset($byId[$id])) continue;
                        $data[] = ['id' => $id, 'url' => pf2_shotUrl($byId[$id]),
                                   'caption' => $byId[$id]['caption'], 'game' => $byId[$id]['game_title']];
                    }
                }
                break;
            case 'review':
                if ($cfg['category'] !== '' && $cfg['title'] !== '') {
                    $rev = pf2_ownReview($pdo, $uid, $cfg['category'], $cfg['title']);
                    if ($rev) $data = [
                        'category' => $cfg['category'],
                        'title'    => $rev['title'],
                        'artist'   => (string)($rev['artist'] ?? ''),
                        'image'    => (string)$rev['image'],
                        'stars'    => (float)$rev['stars'],
                        'comment'  => (string)$rev['comment'],
                    ];
                }
                break;
            case 'music':
                if ($cfg['ids']) {
                    $ph = implode(',', array_fill(0, count($cfg['ids']), '?'));
                    $st = $pdo->prepare("SELECT * FROM list_items WHERE owner_id = ? AND category = 'music' AND id IN ($ph)");
                    $st->execute(array_merge([$uid], $cfg['ids']));
                    $byId = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byId[(int)$r['id']] = $r;
                    foreach ($cfg['ids'] as $id) {
                        if (!isset($byId[$id])) continue;
                        $r = $byId[$id];
                        $data[] = [
                            'id'       => $id,
                            'title'    => $r['title'],
                            'artist'   => (string)($r['artist'] ?? ''),
                            'type'     => $r['music_type'] ?: 'song',
                            'ytId'     => (string)($r['yt_id'] ?? ''),
                            'ytPlaylistId'   => (string)($r['yt_playlist_id'] ?? ''),
                            'spotifyAlbumId' => (string)($r['spotify_album_id'] ?? ''),
                            /* Portada del ÁLBUM: la guardada si no es una
                               miniatura de YouTube; si no, la que find-album
                               dejó en caché. Sin ninguna, el navegador la
                               busca (find-album). */
                            'cover'    => pf2_albumCover($r),
                        ];
                    }
                }
                break;
            case 'gal_obras':
            case 'gal_feat':
            case 'gal_artista':
                $data = pf2_galeria($pdo, $uid, $viewerUid, $kind, $cfg, $perks['galObras']);
                break;
            case 'steam_rare':
                $data = $sid !== '' ? ['items' => steam_rarest($sid, $owned, $favTitles, PF2_ACH_ROW * $perks['steamRows']['steam_rare']),
                                       'totals' => steam_totals($owned)] : [];
                break;
            case 'steam_ach':
                /* Se guardan hasta 28; salen los que quepan en sus filas. */
                $data = $sid !== '' ? ['items' => array_slice(steam_picked($sid, $owned, $cfg['items']), 0, PF2_ACH_ROW * $perks['steamRows']['steam_ach']),
                                       'totals' => steam_totals($owned)] : [];
                break;
        }
        $out[] = ['type' => $s['type'], 'config' => $s['config'], 'data' => $data];
    }
    return $out;
}

/* ── Expositores de la Galería ──────────────────────────────────────
   Las obras publicadas en Explorar (assets/galeria/). Quien mira solo ve
   lo que vería en la Galería: lo público y, si es amigo (o el dueño), lo
   de "solo amigos". Despublicada o fuera de su vista = no sale. */
function pf2_galVisible(PDO $pdo, int $uid, int $viewerUid): string {
    static $cache = [];
    $k = "$uid|$viewerUid";
    if (!isset($cache[$k])) {
        require_once dirname(__DIR__) . '/social-helpers.php';
        $todo = $uid === $viewerUid || ($viewerUid > 0 && isMutualFollow($pdo, $viewerUid, $uid));
        $cache[$k] = 'o.borrado_en IS NULL' . ($todo ? '' : " AND o.visibilidad = 'todos'");
    }
    return $cache[$k];
}

function pf2_galeria(PDO $pdo, int $uid, int $viewerUid, string $kind, array $cfg, int $caben): array {
    try {
        require_once dirname(__DIR__) . '/galeria/premios.php';
        premios_esquema($pdo);
        $vis = pf2_galVisible($pdo, $uid, $viewerUid);
        $dir = 'uploads/galeria/';
        if ($kind === 'gal_obras') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM galeria_obras o WHERE o.user_id = ? AND $vis");
            $st->execute([$uid]);
            $total = (int)$st->fetchColumn();
            /* Las elegidas que quepan (3 + mejoras), en su orden; si alguna
               ya no se puede ver, sale la siguiente de las guardadas. */
            $ids = $cfg['ids'];
            if (!$ids) return ['items' => [], 'total' => $total];
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT o.id, o.titulo, o.mini, o.ancho, o.alto FROM galeria_obras o WHERE o.user_id = ? AND o.id IN ($ph) AND $vis");
            $st->execute(array_merge([$uid], $ids));
            $byId = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byId[(int)$r['id']] = $r;
            $ids = array_slice(array_values(array_filter($ids, fn($i) => isset($byId[$i]))), 0, $caben);
            $premios = premios_resumen($pdo, 'obra', $ids);
            $items = [];
            foreach ($ids as $id) {
                $r = $byId[$id];
                $items[] = ['id' => $id, 'titulo' => $r['titulo'], 'mini' => $dir . $r['mini'],
                            'premios' => (object)($premios[(string)$id] ?? [])];
            }
            return ['items' => $items, 'total' => $total];
        }
        if ($kind === 'gal_feat') {
            if (!$cfg['id']) return [];
            $st = $pdo->prepare("SELECT o.* FROM galeria_obras o WHERE o.id = ? AND o.user_id = ? AND $vis");
            $st->execute([$cfg['id'], $uid]);
            $o = $st->fetch(PDO::FETCH_ASSOC);
            if (!$o) return [];
            $id = (int)$o['id'];
            $oc = '';
            if ($o['oc_id']) {
                $st = $pdo->prepare('SELECT nombre FROM ocs WHERE id = ? AND user_id = ?');
                try { $st->execute([(int)$o['oc_id'], $uid]); $oc = (string)$st->fetchColumn(); } catch (Throwable $e) {}
            }
            $st = $pdo->prepare('SELECT COUNT(*) FROM galeria_comentarios WHERE obra_id = ? AND borrado_en IS NULL');
            $st->execute([$id]);
            $nCom = (int)$st->fetchColumn();
            $ult = null;
            if ($o['comentarios'] && $nCom) {
                $st = $pdo->prepare("SELECT c.texto, UNIX_TIMESTAMP(c.creado_en) ts, u.user_key, u.label, u.username
                                     FROM galeria_comentarios c JOIN usuarios u ON u.id = c.user_id
                                     WHERE c.obra_id = ? AND c.borrado_en IS NULL ORDER BY c.id DESC LIMIT 1");
                $st->execute([$id]);
                if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                    $ult = ['texto' => $r['texto'], 'ts' => (int)$r['ts'], 'key' => $r['user_key'],
                            'label' => pf2_label($r), 'img' => pf2_avatar($r)];
                }
            }
            return [
                'id' => $id, 'titulo' => $o['titulo'], 'descripcion' => (string)$o['descripcion'],
                'categoria' => GALERIA_CATEGORIAS[$o['categoria']] ?? $o['categoria'],
                'imagen' => $dir . $o['archivo'], 'mini' => $dir . $o['mini'],
                'ancho' => (int)$o['ancho'], 'alto' => (int)$o['alto'],
                'ts' => strtotime($o['creado_en']), 'vistas' => (int)$o['vistas'], 'oc' => $oc,
                'premios' => (object)(premios_resumen($pdo, 'obra', [$id])[(string)$id] ?? []),
                'misPremios' => premios_mios($pdo, $viewerUid, 'obra', [$id])[(string)$id] ?? [],
                'comentarios' => $o['comentarios'] ? $nCom : null, 'ultimo' => $ult,
                'mia' => $viewerUid === $uid,
            ];
        }
        /* gal_artista: sus números (de lo que quien mira puede ver; los
           premios dados son todos). */
        $st = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(o.vistas), 0) v, UNIX_TIMESTAMP(MIN(o.creado_en)) desde
                             FROM galeria_obras o WHERE o.user_id = ? AND $vis");
        $st->execute([$uid]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!(int)$t['n']) return [];
        $st = $pdo->prepare("SELECT COUNT(*) FROM melon_premios p JOIN galeria_obras o ON o.id = p.objetivo_id
                             WHERE p.objetivo = 'obra' AND o.user_id = ? AND $vis");
        $st->execute([$uid]);
        $enObras = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM melon_premios WHERE de_id = ?');
        $st->execute([$uid]);
        $dados = (int)$st->fetchColumn();
        $st = $pdo->prepare("SELECT o.categoria, COUNT(*) n FROM galeria_obras o WHERE o.user_id = ? AND $vis
                             GROUP BY o.categoria ORDER BY n DESC, MAX(o.id) DESC LIMIT 1");
        $st->execute([$uid]);
        $cat = $st->fetch(PDO::FETCH_ASSOC);
        return [
            'obras' => (int)$t['n'], 'vistas' => (int)$t['v'], 'premiosObras' => $enObras, 'premiosDados' => $dados,
            'desde' => (int)$t['desde'],
            'catFav' => $cat ? ['nombre' => GALERIA_CATEGORIAS[$cat['categoria']] ?? $cat['categoria'], 'n' => (int)$cat['n']] : null,
        ];
    } catch (Throwable $e) {
        return [];
    }
}

/* Mis obras publicadas (para elegir las de Obras de la Galería y la Obra
   destacada en Personalizar): todas, también las de "solo amigos". */
function pf2_myGalleryWorks(PDO $pdo, int $uid): array {
    try {
        require_once dirname(__DIR__) . '/galeria/premios.php';
        premios_esquema($pdo);
        $st = $pdo->prepare("SELECT id, titulo, mini, visibilidad FROM galeria_obras WHERE user_id = ? AND borrado_en IS NULL ORDER BY id DESC LIMIT 500");
        $st->execute([$uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $premios = premios_resumen($pdo, 'obra', array_column($rows, 'id'));
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int)$r['id'], 'titulo' => $r['titulo'], 'mini' => 'uploads/galeria/' . $r['mini'],
                      'amigos' => $r['visibilidad'] === 'amigos', 'premios' => (object)($premios[(string)$r['id']] ?? [])];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/* Playlist destacada: una propia o en la que colabora (si deja de
   serlo, o la borran, el expositor sale vacío). Nombre, portada (la suya
   o la miniatura de la primera canción, como el visor de playlists),
   número de canciones y las primeras, con las correcciones de canciones
   (song_album_overrides) como en las playlists. */
function pf2_playlist(PDO $pdo, int $uid, int $id): ?array {
    try {
        $st = $pdo->prepare("SELECT p.id, p.name, p.owner_id, u.user_key, u.username, u.label
                               FROM playlists p JOIN usuarios u ON u.id = p.owner_id
                              WHERE p.id = ? AND (p.owner_id = ? OR EXISTS (
                                    SELECT 1 FROM playlist_collaborators c WHERE c.playlist_id = p.id AND c.user_id = ?))");
        $st->execute([$id, $uid, $uid]);
        $pl = $st->fetch(PDO::FETCH_ASSOC);
        if (!$pl) return null;
        $image = '';
        try { $image = (string)pf2_one($pdo, "SELECT image_url FROM playlists WHERE id = ?", [$id]); } catch (Throwable $e) { /* sin columna aún */ }
        $count = (int)pf2_one($pdo, "SELECT COUNT(*) FROM playlist_tracks WHERE playlist_id = ?", [$id]);
        $st = $pdo->prepare("SELECT video_id AS videoId, title, artist, duration FROM playlist_tracks
                              WHERE playlist_id = ? ORDER BY position ASC LIMIT " . PF2_PLAYLIST_TRACKS);
        $st->execute([$id]);
        $tracks = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($tracks) {
            try {
                $vids = array_column($tracks, 'videoId');
                $ph = implode(',', array_fill(0, count($vids), '?'));
                $o = $pdo->prepare("SELECT video_id, new_video_id, song_title, song_artist FROM song_album_overrides WHERE video_id IN ($ph)");
                $o->execute($vids);
                $ov = [];
                foreach ($o->fetchAll(PDO::FETCH_ASSOC) as $r) $ov[(string)$r['video_id']] = $r;
                foreach ($tracks as &$t) {
                    $r = $ov[(string)$t['videoId']] ?? null;
                    if (!$r) continue;
                    if ((string)$r['song_title'] !== '')  $t['title']  = $r['song_title'];
                    if ((string)$r['song_artist'] !== '') $t['artist'] = $r['song_artist'];
                    if (strlen((string)$r['new_video_id']) === 11) $t['videoId'] = $r['new_video_id'];
                }
                unset($t);
            } catch (Throwable $e) { /* sin tabla de correcciones */ }
        }
        foreach ($tracks as &$t) $t['duration'] = (int)$t['duration'];
        unset($t);
        if ($image === '' && $tracks) $image = 'https://i.ytimg.com/vi/' . $tracks[0]['videoId'] . '/mqdefault.jpg';
        $own = (int)$pl['owner_id'] === $uid;
        return [
            'id'     => (int)$pl['id'],
            'name'   => (string)$pl['name'],
            'image'  => $image,
            'count'  => $count,
            /* De quién es, si no es suya (colabora en ella). */
            'owner'  => $own ? '' : pf2_label($pl),
            'tracks' => $tracks,
        ];
    } catch (Throwable $e) { return null; }
}

/* Playlists que puede elegir (propias y en las que colabora). */
function pf2_myPlaylists(PDO $pdo, int $uid): array {
    try {
        $st = $pdo->prepare("SELECT p.id FROM playlists p WHERE p.owner_id = ?
                              UNION SELECT c.playlist_id FROM playlist_collaborators c WHERE c.user_id = ?");
        $st->execute([$uid, $uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $pl = pf2_playlist($pdo, $uid, (int)$id);
            if ($pl) $out[] = $pl;
        }
        return $out;
    } catch (Throwable $e) { return []; }
}

/* URL de una captura: la de Drive (Galería) o, si es de las subidas de
   la primera versión, screenshot.php. */
function pf2_shotUrl(array $r): string {
    return !empty($r['url']) ? (string)$r['url'] : 'assets/profile/screenshot.php?id=' . (int)$r['id'];
}

/* Registra (o actualiza el pie y el juego de) capturas de la Galería, en
   el orden recibido. Devuelve las capturas con su id. */
function pf2_saveGalleryShots(PDO $pdo, int $uid, array $items): array {
    $out = [];
    $sel = $pdo->prepare("SELECT id FROM profile_screenshots WHERE user_id = ? AND drive_id = ? LIMIT 1");
    $upd = $pdo->prepare("UPDATE profile_screenshots SET caption = ?, game_title = ? WHERE id = ?");
    $ins = $pdo->prepare("INSERT INTO profile_screenshots (user_id, drive_id, url, caption, game_title) VALUES (?, ?, ?, ?, ?)");
    foreach (array_slice($items, 0, 20) as $it) {
        $drive = (string)($it['driveId'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{10,80}$/', $drive)) continue;
        $caption = mb_substr(trim((string)($it['caption'] ?? '')), 0, 200);
        $game    = mb_substr(trim((string)($it['game'] ?? '')), 0, 200);
        $url = 'https://drive.google.com/thumbnail?id=' . $drive . '&sz=w1920';
        $sel->execute([$uid, $drive]);
        $id = (int)$sel->fetchColumn();
        if ($id) $upd->execute([$caption, $game, $id]);
        else { $ins->execute([$uid, $drive, $url, $caption, $game]); $id = (int)$pdo->lastInsertId(); }
        $out[] = ['id' => $id, 'driveId' => $drive, 'url' => $url, 'caption' => $caption, 'game' => $game];
    }
    return $out;
}

function pf2_albumCover(array $item): string {
    $img = (string)($item['image'] ?? '');
    if ($img !== '' && !preg_match('#(ytimg\.com|youtube\.com|img\.youtube)#i', $img)) return $img;
    $vid = (string)($item['yt_id'] ?? '');
    if ($vid !== '') {
        $c = json_decode((string)cacheGet('album_track_v1_' . $vid), true);
        if (is_array($c) && !empty($c['albumImage'])) return (string)$c['albumImage'];
    }
    return '';
}

/* ── Todo junto (lo que añaden get-profile y view-user) ─────────────── */
function pf2_profile(PDO $pdo, int $uid, int $viewerUid): array {
    pf2_ensure($pdo);
    pf2_migratePosts($pdo, $uid);
    return [
        'slots'     => pf2_slots($pdo, $uid),
        'maxSlots'  => PF2_BASE_SLOTS + count(PF2_SLOT_SLUGS),
        'showcases' => pf2_showcases($pdo, $uid, $viewerUid),
        'perks'     => pf2_perks($pdo, $uid),
        'comments'  => pf2_comments($pdo, $uid, $viewerUid),
        'stats'     => pf2_stats($pdo, $uid),
        'friends'   => pf2_friends($pdo, $uid),
        'steam'     => steam_state($pdo, $uid),
        'racha'     => racha_estado($pdo, $uid, $uid === $viewerUid),
    ];
}
