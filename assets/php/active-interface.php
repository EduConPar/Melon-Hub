<?php
/* ──────────────────────────────────────────────────────────────────────
   active-interface.php
   ──────────────────────────────────────────────────────────────────────
   Helpers para el sistema de INTERFACES (looks completos de la app).

   - Cada interfaz vive en `assets/interfaces/<name>/` con:
       · style.css   — CSS overrides (vacío para la base Win98)
       · meta.json   — { name, label, description, tokens: { ... } }
       · preview.png — opcional, icono mostrado en Temas

   - La interfaz activa se persiste en una COOKIE `activeInterface` que
     el JS frontend (interface-loader.js) actualiza al cambiar y el PHP
     lee aquí para emitir el `<link>` correcto. Sin cookie → default
     'win98'.

   - SEGURIDAD: el nombre se sanitiza con preg_replace para evitar
     path-traversal. Cualquier valor no listado en la carpeta se
     ignora.
   ────────────────────────────────────────────────────────────────────── */

/* Resuelve la ruta absoluta a la carpeta de interfaces. */
function _interfacesDir(): string {
    /* dirname(__DIR__, 2) = raíz del proyecto (sube assets/php/ → /). */
    return dirname(__DIR__, 2) . '/assets/interfaces';
}

/* Lista todas las interfaces disponibles como
   [ [name, label, description, isDefault, previewRel, tokens], ... ]
   Lee meta.json de cada carpeta. */
function listInterfaces(): array {
    $base = _interfacesDir();
    if (!is_dir($base)) return [];
    $out = [];
    foreach (scandir($base) as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $dir = $base . '/' . $entry;
        if (!is_dir($dir)) continue;
        $metaFile = $dir . '/meta.json';
        $meta = [];
        if (is_file($metaFile)) {
            $raw = file_get_contents($metaFile);
            $j = json_decode($raw, true);
            if (is_array($j)) $meta = $j;
        }
        /* Detectar preview opcional. */
        $previewRel = '';
        foreach (['preview.png', 'preview.jpg', 'preview.gif'] as $p) {
            if (is_file($dir . '/' . $p)) {
                $previewRel = 'assets/interfaces/' . $entry . '/' . $p;
                break;
            }
        }
        $out[] = [
            'name'        => $entry,
            'label'       => $meta['label']       ?? $entry,
            'description' => $meta['description'] ?? '',
            'isDefault'   => !empty($meta['isDefault']),
            'preview'     => $previewRel,
            'tokens'      => $meta['tokens']      ?? new stdClass(),
        ];
    }
    usort($out, fn($a, $b) => strcasecmp($a['label'], $b['label']));
    return $out;
}

/* Variante per-user: oculta las interfaces "premium" (con fila en
   `tienda_items` categoria='interfaces' y precio>0) que el usuario NO
   haya comprado todavía.

   Lógica del gate:
     - Sin fila en tienda_items para ese slug → interfaz LIBRE, siempre se ve.
     - Fila con precio=0 → libre, siempre se ve.
     - Fila con precio>0 y compra en tienda_compras → se ve.
     - Fila con precio>0 y SIN compra → oculta.

   `win98` (no tiene fila) sigue siempre disponible. `kawaii` ("MelonOS
   Overdose") es premium: solo aparece tras comprarla. La que el user
   tenga activa cuando se gatea (active_interface_slug = 'kawaii') sigue
   funcionando — el shell la carga vía getActiveInterface(); solo deja
   de ofrecerse en la app de Temas. */
function listInterfacesForUser(PDO $pdo, ?int $userId): array {
    $all = listInterfaces();
    if ($userId === null) return $all;
    /* Slugs con fila en la tienda. Sin mirar `activo`: una interfaz
       premium quitada del catálogo (assets/tienda/catalogo.json) no pasa
       a ser gratis, solo deja de venderse; quien la compró la conserva. */
    $stmt = $pdo->prepare("SELECT slug, precio FROM tienda_items
                           WHERE categoria = 'interfaces' AND slug <> ''");
    $stmt->execute();
    $shopRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$shopRows) return $all;
    /* Compras del usuario indexadas por slug. */
    $stmt = $pdo->prepare("SELECT i.slug
                           FROM tienda_compras c
                           JOIN tienda_items i ON i.id = c.item_id
                           WHERE c.user_id = ? AND i.categoria = 'interfaces'");
    $stmt->execute([$userId]);
    $owned = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $s) $owned[$s] = true;
    /* Indexar items por slug para decidir gating. */
    $premiumBySlug = [];
    foreach ($shopRows as $r) {
        if ((int)$r['precio'] > 0) $premiumBySlug[$r['slug']] = true;
    }
    return array_values(array_filter($all, function($p) use ($premiumBySlug, $owned) {
        $slug = $p['name'];
        if (!isset($premiumBySlug[$slug])) return true; /* libre */
        return isset($owned[$slug]);
    }));
}

/* Devuelve el nombre de la interfaz activa (de la cookie o el default).
   Valida que la carpeta exista en disco; si no, cae a 'win98'. */
function getActiveInterface(): string {
    $name = $_COOKIE['activeInterface'] ?? '';
    $name = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$name);
    if ($name !== '' && is_dir(_interfacesDir() . '/' . $name) && is_file(_interfacesDir() . '/' . $name . '/style.css')) {
        return $name;
    }
    return 'win98';
}

/* Emite el <link> del CSS de la interfaz activa + el <script> init.js
   opcional si la interfaz lo trae. El path es relativo a la raíz del
   proyecto y debe ajustarse con un prefijo según desde dónde se llame
   (desktop-base.php → "" ; apps/X.php → "../" ;
   apps/mobile/X.php → "../../").

   init.js (opcional): si existe en la carpeta de la interfaz, se emite
   detrás del <link>. Lo usa Win7 para añadir `.active` a todas las
   `.window` y `.title-bar` que 7.css necesita para activar sus hovers
   Aero. Otras interfaces pueden añadirlo si necesitan init JS. */
function emitInterfaceCss(string $relPrefix = ''): void {
    $name   = getActiveInterface();
    $rel    = $relPrefix . 'assets/interfaces/' . $name . '/style.css';
    $cssAbs = dirname(__DIR__, 2) . '/assets/interfaces/' . $name . '/style.css';
    $cssV   = is_file($cssAbs) ? filemtime($cssAbs) : 0;
    echo '<link rel="stylesheet" id="active-interface-link" href="'
        . htmlspecialchars($rel) . '?v=' . $cssV . '">';

    /* Fuente elegida para esta interfaz (cookie melonFuente; la pone
       desktop-base.php desde la BD). Ver assets/php/fuentes.php. */
    $fuente = preg_replace('/[^a-z0-9_-]/', '', (string)($_COOKIE['melonFuente'] ?? ''));
    if ($fuente !== '') {
        require_once __DIR__ . '/fuentes.php';
        echo melonFuenteHead($fuente, $name);
    }

    /* init.js opcional. */
    $jsAbs = dirname(__DIR__, 2) . '/assets/interfaces/' . $name . '/init.js';
    if (is_file($jsAbs)) {
        $jsRel = $relPrefix . 'assets/interfaces/' . $name . '/init.js';
        $jsV   = filemtime($jsAbs);
        echo "\n    " . '<script src="' . htmlspecialchars($jsRel) . '?v=' . $jsV . '"></script>';
    }
}

/* ──────────────────────────────────────────────────────────────────────
   VISTA PREVIA desde la tienda (escritorio y móvil; decidido así)
   ──────────────────────────────────────────────────────────────────────
   El botón "Vista previa" de las interfaces y fuentes que no tienes pone
   la cookie `melonVistaPrevia` ("interfaz.<slug>" o "fuente.<slug>") y
   recarga. Mientras exista, desktop-base.php / mobile.php ponen esa
   interfaz o fuente en activeInterface / melonFuente EN VEZ de la de la
   BD (así todo lo que lee esas cookies, PHP y JS, la ve sin más cambios),
   y enseñan la barra "Vista previa: X" con Comprar y Salir. No se guarda
   nada en la BD: Salir borra la cookie y recarga, y el sync de la carcasa
   vuelve a poner las tuyas. Elegir interfaz o fuente en Temas también la
   quita (personalize api set-active-interface-slug / set-font). */
const MELON_VISTA_PREVIA_COOKIE = 'melonVistaPrevia';

/* La vista previa en curso: ['tipo' => 'interfaz'|'fuente', 'slug', 'nombre']
   o null si no hay o no es válida (interfaz sin carpeta, fuente que no
   está en el catálogo). */
function melonVistaPrevia(): ?array {
    static $cache = false;
    if ($cache !== false) return $cache;
    $cache = null;
    $raw = (string)($_COOKIE[MELON_VISTA_PREVIA_COOKIE] ?? '');
    if (!preg_match('/^(interfaz|fuente)\.([a-z0-9_-]+)$/', $raw, $m)) return null;
    [, $tipo, $slug] = $m;
    if ($tipo === 'interfaz') {
        if (!is_file(_interfacesDir() . '/' . $slug . '/style.css')) return null;
        /* Nombre: el de la tienda (catalogo.json); si no, el del meta.json. */
        $nombre = '';
        require_once dirname(__DIR__) . '/tienda/catalogo.php';
        foreach ((tiendaCatalogo()['objetos'] ?? []) as $o) {
            if ($o['categoria'] === 'interfaces' && $o['slug'] === $slug && empty($o['fuente'])) { $nombre = $o['nombre']; break; }
        }
        if ($nombre === '') {
            foreach (listInterfaces() as $p) if ($p['name'] === $slug) { $nombre = $p['label']; break; }
        }
        $cache = ['tipo' => 'interfaz', 'slug' => $slug, 'nombre' => $nombre ?: $slug];
    } else {
        require_once __DIR__ . '/fuentes.php';
        $todas = melonFuentes();
        if (!isset($todas[$slug])) return null;
        $cache = ['tipo' => 'fuente', 'slug' => $slug, 'nombre' => $todas[$slug]['nombre']];
    }
    return $cache;
}

/* Quita la vista previa (al elegir interfaz o fuente en Temas). */
function melonVistaPreviaQuitar(): void {
    if (!isset($_COOKIE[MELON_VISTA_PREVIA_COOKIE])) return;
    setcookie(MELON_VISTA_PREVIA_COOKIE, '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']),
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[MELON_VISTA_PREVIA_COOKIE]);
}

/* Barra de la carcasa (desktop-base.php / mobile.php) mientras dura la
   vista previa: "Vista previa: <nombre>" + Comprar (abre la tienda en la
   pestaña Interfaces; $comprarJs lo pone cada carcasa) + Salir (borra la
   cookie y recarga). Arriba y centrada, con los colores del tema. */
function melonVistaPreviaBarra(string $comprarJs): void {
    $vp = melonVistaPrevia();
    if (!$vp) return;
    $que = $vp['tipo'] === 'fuente' ? 'fuente' : 'interfaz';
    ?>
<style>
    /* .window: cada interfaz la pinta a su manera (bordes, esquinas…). */
    #mh-vista-previa.window {
        position: fixed; top: calc(env(safe-area-inset-top, 0px) + 6px); left: 50%; transform: translateX(-50%);
        z-index: 2147483000; display: flex; align-items: center; gap: 8px;
        max-width: calc(100vw - 16px); box-sizing: border-box; margin: 0;
        padding: 4px 6px 4px 10px; font-size: 12px;
        background: var(--win-bg); color: var(--text);
    }
    #mh-vista-previa .mh-vp-txt { flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    #mh-vista-previa button { flex: 0 0 auto; min-width: 0; min-height: 22px; padding: 0 10px; }
</style>
<div id="mh-vista-previa" class="window" role="status">
    <span class="mh-vp-txt">Vista previa (<?= $que ?>): <b><?= htmlspecialchars($vp['nombre']) ?></b></span>
    <button type="button" class="button" id="mh-vp-comprar">Comprar</button>
    <button type="button" class="button" id="mh-vp-salir">Salir</button>
</div>
<script>
(function () {
    /* En el móvil, debajo de la barra de título de la ventana principal
       (si no, tapa su ✕). */
    document.addEventListener('DOMContentLoaded', function () {
        var tb = document.querySelector('#melonWindow > .title-bar');
        if (tb) document.getElementById('mh-vista-previa').style.top = (tb.getBoundingClientRect().bottom + 4) + 'px';
    });
    document.getElementById('mh-vp-comprar').addEventListener('click', function () { <?= $comprarJs ?> });
    document.getElementById('mh-vp-salir').addEventListener('click', function () {
        document.cookie = '<?= MELON_VISTA_PREVIA_COOKIE ?>=; path=/; max-age=0; SameSite=Lax';
        location.reload();
    });
})();
</script>
    <?php
}
