<?php
/**
 * assets/mascota/skins.php
 * Skins de mascota: cuáles tiene un usuario y qué frame enseñar de cada una.
 *
 * Una skin es una carpeta assets/mascota/skins/<slug>/ más un objeto de
 * catalogo.json con categoria "mascotas" y ese slug. Gabriel trae sus 46
 * frames (shimeN.png); las demás pueden traer solo algunas animaciones en
 * un meta.json y el motor (engine.js) usa las de gabriel para el resto.
 */

require_once dirname(__DIR__) . '/tienda/catalogo.php';

const MASCOTA_SKIN_BASE = 'gabriel';

function mascotaSkinDir(string $slug): string {
    return __DIR__ . '/skins/' . $slug;
}

/* Slug válido y con carpeta: lo que se puede guardar en mascotas.skin. */
function mascotaSkinExiste(string $slug): bool {
    return preg_match('/^[a-z0-9_-]+$/i', $slug) === 1 && is_dir(mascotaSkinDir($slug));
}

/* Primer frame de idle, relativo a assets/mascota/skins/. Es lo que sale
   en la vista previa de la app Mascota y en el selector del huevo. */
function mascotaSkinPreview(string $slug): string {
    if (!mascotaSkinExiste($slug)) $slug = MASCOTA_SKIN_BASE;
    $meta = @json_decode((string)@file_get_contents(mascotaSkinDir($slug) . '/meta.json'), true);
    $f = $meta['anims']['idle']['frames'][0] ?? '';
    if (is_string($f) && preg_match('/^[a-z0-9_.-]+\.png$/i', $f) && is_file(mascotaSkinDir($slug) . '/' . $f)) {
        return $slug . '/' . $f;
    }
    return $slug . '/shime1.png';
}

/* Skins que tiene el usuario: las gratis que siguen en el catálogo y las
   compradas (aunque ya no se vendan), igual que en Temas
   (assets/personalize/api.php → loadOwnedItems). Solo las que tienen
   carpeta. Gabriel siempre está, aunque falle la BD. */
function mascotaSkinsDelUsuario(PDO $pdo, int $uid): array {
    $filas = [];
    try {
        tiendaSyncCatalogo($pdo);
        $stmt = $pdo->prepare("
            SELECT i.slug, i.nombre
            FROM tienda_items i
            WHERE i.categoria = 'mascotas'
              AND ((i.precio = 0 AND i.activo = 1)
                   OR EXISTS (SELECT 1 FROM tienda_compras c WHERE c.user_id = ? AND c.item_id = i.id))
            ORDER BY i.orden ASC, i.id ASC");
        $stmt->execute([$uid]);
        $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable) {
        $filas = [];
    }
    $out = [];
    foreach ($filas as $f) {
        $slug = (string)($f['slug'] ?? '');
        if (!mascotaSkinExiste($slug) || isset($out[$slug])) continue;
        $out[$slug] = ['slug' => $slug, 'nombre' => (string)$f['nombre'], 'preview' => mascotaSkinPreview($slug)];
    }
    if (!isset($out[MASCOTA_SKIN_BASE])) {
        $out = [MASCOTA_SKIN_BASE => ['slug' => MASCOTA_SKIN_BASE, 'nombre' => 'Gabriel',
                'preview' => mascotaSkinPreview(MASCOTA_SKIN_BASE)]] + $out;
    }
    return array_values($out);
}

/**
 * Resuelve la skin que se usará para una mascota NUEVA, a partir de la
 * preferencia activa del usuario (gestionada desde la app de Temas en
 * la pestaña "Personalización → Mascotas").
 *
 *   user_settings.active_mascot = id (tienda_items.id)
 *     → tienda_items.slug         = slug
 *       → assets/mascota/skins/{slug}/ debe existir físicamente.
 *
 * Si algo falla (no hay preferencia, slug vacío, carpeta no existe,
 * etc.) caemos a 'gabriel' como skin por defecto — es la que viene
 * con el repo y siempre debería estar disponible.
 */
function resolvePreferredMascotSlug(PDO $pdo, int $userId): string {
    $fallback = 'gabriel';
    try {
        /* Sin mirar `activo`: una skin comprada y quitada luego del
           catálogo de la tienda se conserva. */
        $stmt = $pdo->prepare("
            SELECT t.slug
            FROM user_settings s
            JOIN tienda_items t
              ON t.id = CAST(s.value AS UNSIGNED)
             AND t.categoria = 'mascotas'
            WHERE s.user_id = ? AND s.key_name = 'active_mascot'
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $slug = (string)($stmt->fetchColumn() ?: '');
    } catch (Throwable) {
        /* Cualquier error de BD (tabla user_settings no existe en
           instalaciones viejas, JOIN sin match, etc.) → fallback. */
        $slug = '';
    }
    if ($slug === '') return $fallback;
    /* Sanitización defensiva: solo letras, números, guion y subrayado.
       Evita path traversal si algún slug viniese contaminado. */
    if (!preg_match('/^[a-z0-9_-]+$/i', $slug)) return $fallback;
    $skinDir = __DIR__ . '/skins/' . $slug;
    if (!is_dir($skinDir)) return $fallback;
    return $slug;
}

