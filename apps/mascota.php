<?php
/**
 * apps/mascota.php
 * Ventana de la mascota (iframe #mascota-window de desktop-base.php).
 *
 * - Huevo: vista previa, cuenta atrás, temperatura, «¿Qué saldrá del
 *   huevo?» y Dar calor.
 * - Mascota: ficha a la izquierda (sprite, ánimo, nivel y XP, 4 barras,
 *   rasgos, Acariciar/Bañar/Dormir/Alimentar, racha) y pestañas Estado
 *   (antojo, retos, diario), Despensa (comida, cocinar, mercado) y
 *   Juegos (Tenis y Escondite, que se juegan en el escritorio).
 *   Se pinta en JS desde api.php?action=estado (lo primero va en la
 *   página para no parpadear) y se repinta tras cada acción.
 */

@ini_set('display_errors', '0');
session_start();
require_once __DIR__ . '/../assets/config.php';
require_once __DIR__ . '/../assets/mobile-detect.php';
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../assets/themes/theme-helpers.php';
require_once __DIR__ . '/../assets/mascota/nucleo.php';
require_once __DIR__ . '/../assets/mascota/skins.php';

$_mascotaIsTablet = isTabletDevice();

/* ── Auth ─────────────────────────────────────────────────────── */
if (empty($_SESSION['user']) || !isset($loginUsers[$_SESSION['user']])) {
    http_response_code(403); echo 'No autorizado'; exit;
}
$userKey    = $_SESSION['user'];
$userLabel  = $loginUsers[$userKey]['label'];
$userId     = userIdByKey($userKey);
session_write_close();

/* ── Tema activo ──────────────────────────────────────────────── */
refreshActiveThemeCss($userKey, $userLabel);
$_ut         = loadUserThemes($userKey);
$activeTheme = !empty($_ut['active']) ? sanitizeThemeName($_ut['active']) : '';
$themeCssRel = '';
$themeClass  = '';
if ($activeTheme !== '' && isset(((array)$_ut['themes'])[$activeTheme])) {
    $themeClass  = themeCssClassName($activeTheme, $userLabel);
    $themeCssRel = '../' . themeCssRelPath($activeTheme, $userLabel);
    if (!file_exists(__DIR__ . '/' . $themeCssRel)) $themeCssRel = '';
}

/* ── Datos (los mismos que api.php?action=estado) ──────────────── */
mascotaEsquema($pdo);
$estado  = mascotaEstado($pdo, $userId);
$mascota = $estado['mascota'];
$isEgg   = !$mascota['eclosionado'];
$currentSkin = $mascota['skin'] ?: MASCOTA_SKIN_BASE;
/* Mientras es un huevo vivo se puede elegir qué mascota saldrá. */
$skinsHuevo = ($isEgg && $mascota['viva']) ? mascotaSkinsDelUsuario($pdo, $userId) : [];

/* Catálogo para el JS (solo lo que pinta). */
$catalogo = [];
foreach (MASCOTA_FOODS as $slug => $f) {
    $catalogo[$slug] = ['n' => $f['nombre'], 'e' => $f['emoji'], 'c' => $f['cat'], 'p' => $f['precio'],
                        'h' => $f['hambre'], 'a' => $f['animo'], 'en' => $f['energia'], 'hi' => $f['higiene']];
}
$juegos = MASCOTA_JUEGOS;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <?php if ($_mascotaIsTablet): ?>
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <?php else: ?>
    <meta name="viewport" content="width=1024, user-scalable=yes">
    <?php endif; ?>
    <title>Mascota</title>
    <script src="../assets/js/icon-pack.js"></script>
    <?php require_once dirname(__DIR__) . "/assets/php/active-interface.php"; emitInterfaceCss("../"); ?>
    <script src="../assets/js/interface-loader.js?v=fs1"></script>
    <link rel="stylesheet" href="../assets/css/98.css">
    <link rel="stylesheet" href="../assets/css/tokens.css">
    <link rel="stylesheet" href="../assets/css/base.css">
    <?php if ($themeCssRel): ?>
    <link rel="stylesheet" id="active-theme-link" href="<?= htmlspecialchars($themeCssRel) ?>">
    <?php endif; ?>
    <style>
        /* Todo con los tokens del tema (--win-bg, --text, --input-bg,
           --btn-bg, --bezel-*, --accent…). */
        html, body {
            margin: 0; padding: 0; height: 100%; overflow: hidden;
            background: var(--win-bg, silver); color: var(--text, #000);
            font-size: 11px; font-family: 'Pixelated MS Sans Serif', 'ms_sans_serif', Tahoma, sans-serif;
        }
        * { box-sizing: border-box; }
        .rz { background: var(--btn-bg, silver); color: var(--text, #000);
              box-shadow: inset -1px -1px var(--bezel-dark-1, #0a0a0a), inset 1px 1px var(--bezel-light-1, #fff),
                          inset -2px -2px var(--bezel-dark-2, grey), inset 2px 2px var(--bezel-light-2, #dfdfdf); }
        .sk { background: var(--input-bg, #fff); color: var(--text, #000);
              box-shadow: inset 1px 1px var(--bezel-dark-2, grey), inset -1px -1px var(--bezel-light-1, #fff),
                          inset 2px 2px var(--bezel-dark-1, #0a0a0a), inset -2px -2px var(--bezel-light-2, #dfdfdf); }
        .muted { color: var(--text-muted, #666); }
        .h { font-weight: bold; margin: 0 0 4px; }
        .pix { image-rendering: pixelated; }
        /* 98.css pinta los botones con texto transparente + sombra: aquí
           el color sale del tema y el «activo» usa el acento. */
        button.mb { min-width: 0; min-height: 23px; padding: 0 8px; font-family: inherit; font-size: 11px;
                    color: transparent; text-shadow: 0 0 var(--btn-text, var(--text, #000)); background: var(--btn-bg, silver); }
        button.mb.on { background: var(--accent, #000080); text-shadow: 0 0 var(--accent-text, #fff); }
        button.mb:disabled { text-shadow: 1px 1px 0 var(--bezel-light-1, #fff); color: var(--text-muted, grey); }

        #app { display: flex; gap: 10px; padding: 8px; height: 100%; }
        #ficha { width: 210px; flex-shrink: 0; display: flex; flex-direction: column; gap: 8px; overflow-y: auto; }
        #lado { flex: 1; min-width: 0; display: flex; flex-direction: column; }

        .escena { height: 150px; position: relative; overflow: hidden; flex-shrink: 0;
                  background: linear-gradient(#bfe3ff 0 72%, #7cbf5a 72%) !important; }
        .escena img { position: absolute; left: 50%; bottom: 4px; width: 128px; margin-left: -64px; }
        .chip { position: absolute; top: 6px; padding: 2px 6px; }
        .bar { height: 12px; padding: 2px; flex: 1; }
        .bar > div { height: 100%; transition: width .4s; }
        .stat { display: flex; align-items: center; gap: 6px; }
        .stat > span:first-child { width: 46px; }
        .stat > span:last-child { width: 20px; text-align: right; }
        .rasgos { display: flex; gap: 4px; flex-wrap: wrap; }
        .rasgos span { padding: 2px 6px; }
        .acciones { display: grid; grid-template-columns: 1fr 1fr; gap: 4px; }

        /* Pestañas tipo carpeta */
        .tabs { display: flex; padding-left: 3px; margin-bottom: -2px; position: relative; z-index: 2; }
        .tabs button { min-width: 0; min-height: 0; padding: 4px 10px; margin-top: 2px; border-radius: 3px 3px 0 0;
                       font-family: inherit; font-size: 11px; color: transparent;
                       text-shadow: 0 0 var(--btn-text, var(--text, #000)); background: var(--btn-bg, silver);
                       box-shadow: inset -1px 0 var(--bezel-dark-1, #0a0a0a), inset 1px 1px var(--bezel-light-2, #dfdfdf),
                                   inset -2px 0 var(--bezel-dark-2, grey), inset 2px 2px var(--bezel-light-1, #fff); }
        .tabs button.sel { margin-top: 0; padding-bottom: 6px; background: var(--win-bg, silver); }
        .panel { flex: 1; min-height: 0; overflow-y: auto; padding: 10px; display: flex; flex-direction: column; gap: 9px;
                 position: relative; z-index: 1; background: var(--win-bg, silver) !important; }

        .reto { display: flex; align-items: center; gap: 8px; padding: 5px 8px; margin-bottom: 3px; }
        .reto .chk { width: 13px; height: 13px; display: inline-flex; align-items: center; justify-content: center; font-size: 10px; }
        .reto b { color: var(--accent, #000080); width: 56px; text-align: right; }
        .diario { padding: 6px 8px; display: flex; flex-direction: column; gap: 5px; line-height: 1.3; }

        .filtros { display: flex; gap: 3px; flex-wrap: wrap; align-items: center; }
        .comidas { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 5px; }
        .comida { padding: 5px 6px; display: flex; gap: 6px; align-items: flex-start; cursor: pointer; text-align: left;
                  border: 0; font-family: inherit; font-size: 11px; }
        .comida .emo { font-size: 22px; line-height: 1; width: 26px; text-align: center; }
        .comida .info { flex: 1; min-width: 0; line-height: 1.3; }
        .comida .top { display: flex; justify-content: space-between; gap: 4px; }
        .g-love { color: #b0105a; } .g-like { color: #1d7b1d; } .g-bad { color: #a01c1c; }
        .cocinar { padding: 6px 8px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
        /* 98.css pinta el select en blanco y, con foco, azul marino. */
        .cocinar select, .cocinar select:focus, #huevo input[type=text], #huevo input[type=text]:focus {
            max-width: 150px; background-color: var(--input-bg, #fff); color: var(--text, #000);
            box-shadow: inset 1px 1px var(--bezel-dark-2, grey), inset -1px -1px var(--bezel-light-1, #fff),
                        inset 2px 2px var(--bezel-dark-1, #0a0a0a), inset -2px -2px var(--bezel-light-2, #dfdfdf);
        }
        .cocinar select option { background: var(--input-bg, #fff); color: var(--text, #000); }
        .mercado { display: flex; gap: 5px; flex-wrap: wrap; }
        .mercado > div { flex: 1 1 150px; padding: 4px 6px; display: flex; align-items: center; gap: 6px; }

        .juego { padding: 8px 10px; }
        .juego.on { background: var(--accent, #000080) !important; color: var(--accent-text, #fff) !important; }
        .juego .top { display: flex; justify-content: space-between; }
        .preview { height: 170px; position: relative; overflow: hidden; flex-shrink: 0;
                   background: linear-gradient(#bfe3ff 0 75%, #6aa84f 75%) !important; }

        .msg { padding: 5px 8px; display: none; }
        .msg.ok { display: block; background: var(--accent, #000080) !important; color: var(--accent-text, #fff) !important; }
        .msg.error { display: block; background: var(--error-text, #c00) !important; color: #fff !important; }
        .dev { padding: 8px; }
        .dev h4 { margin: 0 0 4px; color: var(--error-text, #c00); font-size: 11px; }

        /* Huevo */
        #huevo { padding: 12px; display: flex; flex-direction: column; gap: 10px; height: 100%; overflow-y: auto; }
        .skin-grid { display: flex; gap: 8px; flex-wrap: wrap; }
        .skin-card { padding: 8px 14px; cursor: pointer; text-align: center; border: 0; font-family: inherit; font-size: 11px; }
        .skin-card.selected { background: var(--accent, #000080) !important; color: var(--accent-text, #fff) !important; }
        .skin-card img { width: 64px; height: 64px; display: block; margin: 0 auto 3px; image-rendering: pixelated; object-fit: contain; }

        /* Tableta / ventana estrecha: la ficha arriba. */
        @media (max-width: 620px) {
            #app { flex-direction: column; overflow-y: auto; }
            #ficha { width: auto; overflow: visible; }
            #lado { min-height: 420px; }
        }
        ::-webkit-scrollbar { width: 16px; height: 16px; }
        ::-webkit-scrollbar-track { background: var(--win-bg, silver); }
        ::-webkit-scrollbar-thumb { background: var(--btn-bg, silver);
            box-shadow: inset -1px -1px var(--bezel-dark-1, #0a0a0a), inset 1px 1px var(--bezel-light-1, #fff),
                        inset -2px -2px var(--bezel-dark-2, grey), inset 2px 2px var(--bezel-light-2, #dfdfdf); }
    </style>
</head>
<body class="<?= htmlspecialchars($themeClass) ?>">

<?php if ($isEgg): ?>
<!-- ══════════════════════ HUEVO ══════════════════════ -->
<div id="huevo">
    <?php if (!$mascota['viva']): ?>
    <div class="msg error" style="display:block;">El huevo se enfrió y murió…</div>
    <?php endif; ?>
    <div style="display:flex;gap:12px;align-items:flex-start;">
        <div class="sk" style="width:128px;height:128px;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
            <img src="../assets/mascota/huevo/huevo1.png" alt="huevo" class="pix" style="width:80px;height:80px;object-fit:contain;" draggable="false">
        </div>
        <div style="flex:1;">
            <div style="font-weight:bold;font-size:13px;">Huevo <span class="muted" style="font-size:10px;font-weight:normal;">(sin nombre — se elige al eclosionar)</span></div>
            <div class="muted" style="margin-top:2px;">
                <?php
                $secs = (int)$mascota['segundos_para_eclosion'];
                if ($secs <= 0) {
                    echo '<strong style="color:var(--accent,#080);">¡A punto de eclosionar!</strong>';
                } else {
                    echo 'Eclosiona en: <strong>';
                    if (intdiv($secs, 86400)) echo intdiv($secs, 86400) . 'd ';
                    if (intdiv($secs % 86400, 3600)) echo intdiv($secs % 86400, 3600) . 'h ';
                    echo intdiv($secs % 3600, 60) . 'm</strong>';
                }
                ?>
            </div>
            <div class="stat" style="margin-top:10px;">
                <span style="width:72px;">🔥 Temperatura</span>
                <div class="sk bar"><div id="fill-temperatura" style="width:<?= $mascota['temperatura'] ?>%;background:<?= $mascota['temperatura'] < 20 ? '#06f' : ($mascota['temperatura'] < 50 ? '#f93' : '#f60') ?>;"></div></div>
                <span id="val-temperatura" style="width:24px;text-align:right;"><?= $mascota['temperatura'] ?></span>
            </div>
            <p class="muted" style="font-size:10px;margin:6px 0 0;">Si la temperatura llega a 0 el huevo morirá. Dale calor regularmente.</p>
        </div>
    </div>

    <?php if ($skinsHuevo): ?>
    <!-- Qué mascota saldrá del huevo. Se puede cambiar hasta que
         eclosiona; después queda fija. -->
    <div>
        <div style="font-weight:bold;margin-bottom:2px;">¿Qué saldrá del huevo?</div>
        <div class="skin-grid" id="huevo-skin-grid">
            <?php foreach ($skinsHuevo as $sk): ?>
            <button type="button" class="rz skin-card<?= $sk['slug'] === $currentSkin ? ' selected' : '' ?>"
                    data-skin="<?= htmlspecialchars($sk['slug']) ?>" aria-pressed="<?= $sk['slug'] === $currentSkin ? 'true' : 'false' ?>">
                <img src="../assets/mascota/skins/<?= htmlspecialchars($sk['preview']) ?>" alt="" draggable="false">
                <span class="skin-name"><?= htmlspecialchars($sk['nombre']) ?></span>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="msg" id="msg-skin"></div>
    </div>
    <?php endif; ?>

    <div style="display:flex;gap:6px;">
        <?php if (!$mascota['viva']): ?>
        <button class="mb" id="btn-revivir">Revivir</button>
        <?php else: ?>
        <button class="mb" id="btn-warm">🔥 Dar calor</button>
        <?php endif; ?>
    </div>
    <div class="msg" id="msg-accion"></div>

    <div class="sk dev">
        <h4>⚠ Zona de testeo</h4>
        <?php if ($mascota['viva']): ?>
        <input type="text" id="dev-nombre" maxlength="30" placeholder="Nombre" style="width:120px;">
        <button class="mb" id="btn-force-hatch">🐣 Eclosionar (DEV)</button>
        <?php endif; ?>
        <button class="mb" id="btn-eliminar">Eliminar mascota</button>
        <div class="msg" id="msg-eliminar"></div>
    </div>
</div>

<?php else: ?>
<!-- ══════════════════════ MASCOTA ══════════════════════ -->
<div id="app">
    <div id="ficha"></div>
    <div id="lado">
        <div class="tabs" role="tablist">
            <button role="tab" data-tab="estado" class="sel">Estado</button>
            <button role="tab" data-tab="despensa">Despensa</button>
            <button role="tab" data-tab="juegos">Juegos</button>
        </div>
        <div class="rz panel" id="panel"></div>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    'use strict';
    var API = '../assets/mascota/api.php';
    var E   = <?= json_encode($estado, JSON_UNESCAPED_UNICODE) ?>;
    var CAT = <?= json_encode($catalogo, JSON_UNESCAPED_UNICODE) ?>;
    var CATS = <?= json_encode(MASCOTA_CATS, JSON_UNESCAPED_UNICODE) ?>;
    var JUEGOS = <?= json_encode($juegos, JSON_UNESCAPED_UNICODE) ?>;
    var SPRITE = '../assets/mascota/skins/' + <?= json_encode(mascotaSkinPreview($currentSkin)) ?>;
    var SPRITE2 = SPRITE.replace(/idle1\.png$/, 'idle3.png');

    function api(action, data, cb) {
        fetch(API + '?action=' + encodeURIComponent(action), data
            ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) }
            : { method: 'GET' })
            .then(function (r) { return r.json(); })
            .then(function (d) { cb(null, d || {}); })
            .catch(function (e) { cb(e, {}); });
    }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function msg(id, text, tipo) {
        var el = document.getElementById(id);
        if (!el) return;
        el.textContent = text;
        el.className = 'msg ' + (tipo || 'ok');
        clearTimeout(el._t);
        el._t = setTimeout(function () { el.className = 'msg'; }, 3500);
    }
    /* El motor del escritorio (ventana padre), si está. */
    function motor() { try { return window.parent && window.parent.MascotaEngine; } catch (_) { return null; } }
    /* Pasa la respuesta de una acción al escritorio: barras, textos
       «+N» sobre la mascota, subidas de nivel y retos. */
    function alMotor(tipo, d) {
        var me = motor();
        if (me && me.aplicar) { try { me.aplicar(tipo, d); } catch (_) {} }
    }

<?php if ($isEgg): ?>
    /* ═════════════ HUEVO ═════════════ */
    var grid = document.getElementById('huevo-skin-grid');
    if (grid) grid.addEventListener('click', function (ev) {
        var card = ev.target.closest('.skin-card');
        if (!card || card.classList.contains('selected') || card.disabled) return;
        var slug = card.getAttribute('data-skin');
        var cards = grid.querySelectorAll('.skin-card');
        cards.forEach(function (c) { c.disabled = true; });
        api('set-skin', { skin: slug }, function (err, d) {
            cards.forEach(function (c) { c.disabled = false; });
            if (d.ok) {
                cards.forEach(function (c) { c.classList.toggle('selected', c === card); c.setAttribute('aria-pressed', c === card ? 'true' : 'false'); });
                /* Para que, al eclosionar, el motor cargue las animaciones
                   de la nueva. */
                var me = motor();
                try { var st = me && me.getState(); if (st) { st.skin = slug; if (st.mascota) st.mascota.skin = slug; } } catch (_) {}
                msg('msg-skin', '¡Saldrá ' + card.querySelector('.skin-name').textContent + '!');
            } else msg('msg-skin', d.error || 'Error', 'error');
        });
    });
    var bw = document.getElementById('btn-warm');
    if (bw) bw.addEventListener('click', function () {
        api('warm', {}, function (err, d) {
            if (!d.ok) { msg('msg-accion', d.error || 'Error', 'error'); return; }
            document.getElementById('fill-temperatura').style.width = d.temperatura + '%';
            document.getElementById('val-temperatura').textContent = d.temperatura;
            msg('msg-accion', d.temperatura > 90 ? '¡Cálido y feliz!' : d.temperatura > 60 ? '¡Calor entregado!' : '¡Necesita más calor!');
            var me = motor();
            try { var s = me && me.getState(); if (s && s.mascota) s.mascota.temperatura = d.temperatura; } catch (_) {}
        });
    });
    var fh = document.getElementById('btn-force-hatch');
    if (fh) fh.addEventListener('click', function () {
        var nombre = (document.getElementById('dev-nombre').value || '').trim();
        if (!nombre) { msg('msg-eliminar', 'Escribe un nombre primero.', 'error'); document.getElementById('dev-nombre').focus(); return; }
        api('hatch', { nombre: nombre, dev: true }, function (err, d) {
            if (!d.ok) { msg('msg-eliminar', d.error || 'Error', 'error'); return; }
            /* hatched() hace la transición huevo → mascota en el
               escritorio (tocar solo el estado dejaba el huevo pintado). */
            var me = motor();
            try { if (me && me.hatched) me.hatched(d.mascota); } catch (_) {}
            msg('msg-eliminar', '¡' + nombre + ' ha nacido! Recargando…');
            setTimeout(function () { location.reload(); }, 700);
        });
    });
<?php endif; ?>

    /* Revivir y Eliminar (huevo y mascota). */
    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('button');
        if (!b) return;
        if (b.id === 'btn-revivir') {
            api('reset-death', {}, function (err, d) {
                if (d.ok) location.reload(); else msg('msg-accion', 'No se pudo revivir', 'error');
            });
        } else if (b.id === 'btn-eliminar') {
            if (b.dataset.confirmar !== '1') {
                /* Sin confirm(): segundo clic para confirmar. */
                b.dataset.confirmar = '1';
                b.textContent = '¿Seguro? Pulsa otra vez';
                setTimeout(function () { b.dataset.confirmar = ''; b.textContent = 'Eliminar mascota'; }, 4000);
                return;
            }
            api('delete', {}, function (err, d) {
                if (!d.ok) { msg('msg-eliminar', d.error || 'Error al eliminar', 'error'); return; }
                var me = motor();
                try { if (me && me.despawn) me.despawn(); } catch (_) {}
                setTimeout(function () { location.reload(); }, 500);
            });
        }
    });

<?php if (!$isEgg): ?>
    /* ═════════════ MASCOTA ═════════════ */
    var tab = 'estado', filtro = '';

    function animo(m) {
        if (!m.viva) return 'Muerto';
        if (m.hambre < 25) return 'Hambriento';
        if (m.energia < 20) return 'Cansado';
        if (m.higiene < 25) return 'Sucio';
        if (m.felicidad < 30) return 'Triste';
        if (m.felicidad >= 70) return 'Contento';
        return 'Tranquilo';
    }
    function barra(nombre, v, color) {
        return '<div class="stat"><span>' + nombre + '</span><div class="sk bar"><div style="width:' + v + '%;background:' + color + '"></div></div><span>' + v + '</span></div>';
    }

    function pintarFicha() {
        var m = E.mascota;
        var hambreCol = m.hambre > 60 ? '#2e7d32' : m.hambre > 30 ? '#d98a00' : '#c62828';
        var xpTramo = m.xp_siguiente ? (m.xp - m.xp_nivel) / (m.xp_siguiente - m.xp_nivel) * 100 : 100;
        var h = '';
        h += '<div class="sk escena"><img class="pix" src="' + SPRITE + '" alt="" draggable="false">' +
             '<span class="rz chip" style="left:6px">' + animo(m) + '</span>' +
             '<span class="rz chip" style="right:6px">Día ' + (m.edad + 1) + '</span></div>';
        h += '<div><div style="display:flex;justify-content:space-between"><b style="font-size:13px">' + esc(m.nombre) + '</b><span class="muted">Nivel ' + m.nivel + '</span></div>' +
             '<div class="sk bar" style="margin-top:3px;flex:none"><div style="width:' + xpTramo + '%;background:var(--accent,#000080)"></div></div>' +
             '<div class="muted" style="margin-top:2px">' + (m.xp_siguiente
                ? m.xp + ' / ' + m.xp_siguiente + ' XP' + (E.desbloqueo_siguiente ? ' · nivel ' + (m.nivel + 1) + ': ' + esc(E.desbloqueo_siguiente) : '')
                : m.xp + ' XP · nivel máximo') + '</div></div>';
        if (!m.viva) {
            h += '<div class="msg error" style="display:block">' + esc(m.nombre) + ' ha muerto de hambre…</div><button class="mb" id="btn-revivir">Revivir</button>';
        }
        h += '<div style="display:flex;flex-direction:column;gap:4px">' + barra('Hambre', m.hambre, hambreCol) + barra('Ánimo', m.felicidad, '#c2185b') +
             barra('Energía', m.energia, '#b06a00') + barra('Higiene', m.higiene, '#1f5fbf') + '</div>';
        h += '<div class="rasgos">' + (E.rasgos || []).map(function (r) { return '<span class="rz">' + esc(r) + '</span>'; }).join('') + '</div>';
        h += '<div class="acciones"><button class="mb" data-acc="acariciar">Acariciar</button><button class="mb" data-acc="banar">Bañar</button>' +
             '<button class="mb" data-acc="dormir">Dormir</button><button class="mb" data-acc="alimentar">Alimentar</button></div>';
        h += '<div class="msg" id="msg-ficha"></div>';
        h += '<div class="sk" style="padding:5px 6px;display:flex;justify-content:space-between"><span>Racha de cuidados</span><b>' + (m.racha % 7 || (m.racha ? 7 : 0)) + ' / 7 días</b></div>';
        document.getElementById('ficha').innerHTML = h;
    }

    var ANTOJOS = {
        salado: '«Me apetece algo salado… ¿unas patatas, una pizza?»',
        dulce:  '«Huele a algo dulce en algún sitio… ¿Me das algo dulce?»',
        fruta:  '«Hoy me pide el cuerpo fruta fresquita.»',
        bebida: '«Tengo sed… ¿me das algo de beber?»',
    };
    function hora(s) {
        var d = new Date(s.replace(' ', 'T')), hoy = new Date();
        var ayer = new Date(); ayer.setDate(hoy.getDate() - 1);
        if (d.toDateString() === hoy.toDateString()) return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2);
        if (d.toDateString() === ayer.toDateString()) return 'Ayer';
        return d.getDate() + '/' + (d.getMonth() + 1);
    }

    function pintarEstado() {
        var m = E.mascota;
        var h = '';
        h += '<div class="sk" style="padding:8px 10px;line-height:1.4">' + (ANTOJOS[m.antojo] || '') +
             '<div class="muted">Antojo de hoy: <b>' + esc((CATS[m.antojo] || m.antojo || '').toLowerCase()) + '</b> · si se lo das, el ánimo sube el doble</div></div>';
        h += '<div><div class="h">Retos de hoy</div>' + (E.retos || []).map(function (r) {
            return '<div class="sk reto"><span class="sk chk">' + (r.hecho ? '✓' : '') + '</span><span style="flex:1">' + esc(r.texto) +
                   '</span><span class="muted">' + r.progreso + '/' + r.meta + '</span><b>' + esc(r.premio) + '</b></div>';
        }).join('') + '</div>';
        h += '<div><div class="h">Diario</div><div class="sk diario">' + ((E.diario || []).map(function (e) {
            return '<div><b>' + hora(e.creado) + '</b> ' + esc(e.texto) + '</div>';
        }).join('') || '<span class="muted">Aún no ha pasado nada.</span>') + '</div></div>';
        h += '<div class="sk dev"><h4>⚠ Zona de testeo</h4><button class="mb" id="btn-pregunta-dev">Pregunta (DEV)</button> ' +
             '<button class="mb" id="btn-eliminar">Eliminar mascota</button><div class="msg" id="msg-eliminar"></div></div>';
        return h;
    }

    function gustoClase(g) {
        return g === 'Le encanta' ? 'g-love' : g === 'Le gusta' ? 'g-like' : (g === 'No le gusta' || g === 'Lo odia') ? 'g-bad' : 'muted';
    }
    function efectos(c) {
        var p = [];
        if (c.h) p.push((c.h > 0 ? '+' : '') + c.h + ' hambre');
        if (c.a) p.push((c.a > 0 ? '+' : '') + c.a + ' ánimo');
        if (c.en) p.push((c.en > 0 ? '+' : '') + c.en + ' energía');
        if (c.hi) p.push((c.hi > 0 ? '+' : '') + c.hi + ' higiene');
        return p.join(' · ');
    }
    function pintarDespensa() {
        var des = E.despensa || {};
        var h = '<div class="filtros"><button class="mb' + (filtro ? '' : ' on') + '" data-filtro="">Todo</button>' +
            Object.keys(CATS).map(function (k) { return '<button class="mb' + (filtro === k ? ' on' : '') + '" data-filtro="' + k + '">' + CATS[k] + '</button>'; }).join('') +
            '<span class="muted" style="margin-left:auto">' + (E.puntos || 0) + ' pts</span></div>';
        var items = Object.keys(des).filter(function (k) { return CAT[k] && (!filtro || CAT[k].c === filtro); });
        h += items.length ? '<div class="comidas">' + items.map(function (k) {
            var c = CAT[k], g = (E.gustos || {})[k];
            return '<button class="sk comida" data-comer="' + k + '" title="Dárselo"><span class="emo">' + c.e + '</span><span class="info">' +
                   '<span class="top"><b>' + esc(c.n) + '</b><span class="muted">x' + des[k] + '</span></span>' +
                   '<span class="muted" style="display:block">' + efectos(c) + '</span>' +
                   '<b class="' + (g ? gustoClase(g) : 'muted') + '">' + (g || '¿? Pruébalo') + '</b></span></button>';
        }).join('') + '</div>' : '<div class="sk" style="padding:10px" class="muted">No hay nada' + (filtro ? ' de esto' : '') + ' en la despensa. Mañana llega la ración del día, o compra algo en el mercado.</div>';
        /* Cocinar: dos ingredientes de la despensa. */
        var opts = Object.keys(des).filter(function (k) { return CAT[k] && CAT[k].c !== 'cocinado'; })
            .map(function (k) { return '<option value="' + k + '">' + CAT[k].e + ' ' + esc(CAT[k].n) + '</option>'; }).join('');
        var sabe = (E.recetas || []).map(function (r) { return CAT[r] ? CAT[r].n : r; });
        h += '<div class="sk cocinar"><b>Cocinar</b><select id="coc-a"><option value="">—</option>' + opts + '</select>+' +
             '<select id="coc-b"><option value="">—</option>' + opts + '</select><button class="mb" id="btn-cocinar">Cocinar</button>' +
             '<span class="muted" style="flex-basis:100%">' + (sabe.length ? 'Recetas que sabe: ' + esc(sabe.join(', ')) : 'Prueba a juntar dos cosas: algunas combinan.') + '</span></div>';
        h += '<div class="msg" id="msg-despensa"></div>';
        var fin = new Date(); fin.setHours(24, 0, 0, 0);
        var horas = Math.max(1, Math.round((fin - new Date()) / 3600000));
        h += '<div><div class="h">Mercado del día <span class="muted" style="font-weight:normal">· cambia en ' + horas + ' h</span></div><div class="mercado">' +
             (E.mercado || []).map(function (k) {
                 var c = CAT[k];
                 return '<div class="sk"><span style="font-size:18px">' + c.e + '</span><span style="flex:1">' + esc(c.n) + '</span>' +
                        '<button class="mb" data-comprar="' + k + '"' + (E.puntos < c.p ? ' disabled' : '') + '>' + c.p + ' pts</button></div>';
             }).join('') + '</div></div>';
        return h;
    }

    function pintarJuegos() {
        var m = E.mascota;
        var rec = function (j) {
            return j === 'tenis' ? (m.record_tenis ? 'Récord ' + m.record_tenis + ' golpes' : 'Sin récord todavía')
                                 : (m.record_escondite ? 'Mejor tiempo ' + (m.record_escondite / 1000).toFixed(1).replace('.', ',') + ' s' : 'Sin récord todavía');
        };
        var h = [['tenis', 'Te lanza pelotas por el escritorio: haz clic en cada una antes de que se te pase. Cada vez van más rápido.'],
                 ['escondite', 'Se apagan las luces y, cuando vuelven, se ha escondido por el escritorio. Encuéntralo antes de 10 s, en 3 rondas.']]
            .map(function (j, i) {
                return '<div class="' + (i ? 'sk' : 'rz on') + ' juego"><div class="top"><b style="font-size:13px">' + JUEGOS[j[0]].nombre +
                       '</b><span>−' + JUEGOS[j[0]].energia + ' energía</span></div><div style="margin-top:3px;line-height:1.35">' + j[1] +
                       '</div><div style="margin-top:3px" class="' + (i ? 'muted' : '') + '">' + rec(j[0]) + '</div></div>';
            }).join('');
        h += '<div class="sk preview"><div style="position:absolute;left:0;right:0;top:110px;height:2px;background:#fff"></div>' +
             '<img class="pix" src="' + SPRITE2 + '" style="position:absolute;left:38%;bottom:6px;width:96px" alt="">' +
             '<div style="position:absolute;left:66%;top:34px;width:34px;height:34px;border-radius:50%;background:#d7f04a;border:2px solid #0a0a0a"></div>' +
             '<div style="position:absolute;left:calc(66% - 10px);top:24px;width:54px;height:54px;border-radius:50%;border:2px dashed #fff"></div>' +
             '<span class="rz" style="position:absolute;left:6px;top:6px;padding:2px 6px">Vista previa</span></div>';
        var cansado = m.energia < 5 || !m.viva;
        h += '<div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap"><button class="mb on" data-jugar="tenis"' + (cansado ? ' disabled' : '') + '>Jugar al Tenis</button>' +
             '<button class="mb" data-jugar="escondite"' + (cansado ? ' disabled' : '') + '>Jugar al Escondite</button>' +
             '<span class="muted" style="margin-left:auto">Energía: ' + m.energia + '</span></div><div class="msg" id="msg-juegos"></div>';
        return h;
    }

    function pintar() {
        pintarFicha();
        document.querySelectorAll('.tabs button').forEach(function (b) { b.classList.toggle('sel', b.dataset.tab === tab); });
        var p = document.getElementById('panel');
        var top = p.scrollTop;
        p.innerHTML = tab === 'despensa' ? pintarDespensa() : tab === 'juegos' ? pintarJuegos() : pintarEstado();
        p.scrollTop = top;
    }
    function recargar(cb) {
        api('estado', null, function (err, d) { if (d.ok) { E = d; pintar(); } if (cb) cb(); });
    }

    document.querySelector('.tabs').addEventListener('click', function (ev) {
        var b = ev.target.closest('button[data-tab]');
        if (b) { tab = b.dataset.tab; pintar(); document.getElementById('panel').scrollTop = 0; }
    });

    document.getElementById('app').addEventListener('click', function (ev) {
        var b = ev.target.closest('button');
        if (!b || b.disabled) return;
        var me = motor();
        if (b.dataset.filtro !== undefined) { filtro = b.dataset.filtro; pintar(); return; }
        if (b.dataset.acc) {
            if (b.dataset.acc === 'alimentar') {
                /* La bandeja rápida del escritorio. */
                try { window.parent.openAlimentarWindow(); } catch (_) { tab = 'despensa'; pintar(); }
                return;
            }
            api(b.dataset.acc, {}, function (err, d) {
                if (!d.ok) { msg('msg-ficha', d.error || 'Error', 'error'); return; }
                alMotor(b.dataset.acc, d);
                if (b.dataset.acc === 'acariciar' && !(d.cambios && d.cambios.animo)) msg('msg-ficha', 'Le encanta, pero ya está contento.');
                recargar();
            });
            return;
        }
        if (b.dataset.comer) {
            api('feed', { alimento: b.dataset.comer }, function (err, d) {
                if (!d.ok) { msg('msg-despensa', d.error || 'Error', 'error'); return; }
                alMotor('feed', d);
                msg('msg-despensa', d.emoji + ' ' + d.nombre + ': ' + d.gusto.toLowerCase() + (d.antojo ? ' (¡era su antojo!)' : ''));
                recargar();
            });
            return;
        }
        if (b.id === 'btn-cocinar') {
            var a = document.getElementById('coc-a').value, c = document.getElementById('coc-b').value;
            api('cocinar', { a: a, b: c }, function (err, d) {
                if (!d.ok) { msg('msg-despensa', d.error || 'Error', 'error'); return; }
                alMotor('cocinar', d);
                recargar(function () { msg('msg-despensa', d.emoji + ' ' + d.nombre + (d.nueva ? ' — ¡receta nueva!' : '')); });
            });
            return;
        }
        if (b.dataset.comprar) {
            api('comprar', { item: b.dataset.comprar }, function (err, d) {
                if (!d.ok) { msg('msg-despensa', d.error || 'Error', 'error'); return; }
                recargar(function () { msg('msg-despensa', 'Comprado: ' + d.nombre + '.'); });
            });
            return;
        }
        if (b.dataset.jugar) {
            /* Los juegos son en el escritorio: se minimiza esta ventana. */
            if (!me || !me.jugar) { msg('msg-juegos', 'Abre la mascota en el escritorio para jugar.', 'error'); return; }
            me.jugar(b.dataset.jugar, function (err) {
                if (err) msg('msg-juegos', err, 'error');
            });
            return;
        }
        if (b.id === 'btn-pregunta-dev') {
            if (me && me.preguntar) me.preguntar(true);
        }
    });

    /* Al volver el foco (tras jugar, comer desde la bandeja…), refrescar. */
    window.addEventListener('focus', function () { recargar(); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) recargar(); });
    setInterval(recargar, 60000);
    /* El escritorio avisa cuando cambia algo fuera (bandeja, juegos). */
    window.mascotaRecargar = recargar;
    pintar();
<?php endif; ?>
})();
</script>
</body>
</html>
