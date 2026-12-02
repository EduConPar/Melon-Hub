<?php
/* ───────────────────────────────────────────────────────────
   GALERÍA CON COMUNIDAD — pestaña "Explorar" (apps/galeria.php)
   ───────────────────────────────────────────────────────────
   La galería personal sigue en el Google Drive de cada uno (todo en el
   navegador). Esto es lo que se comparte: obras publicadas (copia de una
   imagen del Drive), comentarios, favoritas y PREMIOS (también a las
   reseñas; definiciones en premios.php).

   GET   ?action=muro&modo=parati|amigos|tendencias|recientes|premiadas|favoritas
              [&cat=][&q=][&premio=][&autor=<user_key>][&pag=N]
   GET   ?action=resumen[&desde=<ts>]     barra lateral y de estado
   GET   ?action=obra&id=N                ventana de la obra
   GET   ?action=mis-publicadas           drive_id → obra (marca "Publicada")
   GET   ?action=artista&key=          perfil de artista (cabecera, premios, categorías)
   GET   ?action=premios-resena&id=&para=  premios de una reseña
   GET   ?action=premio-avisos            premios recibidos sin avisar (haro)
   POST  ?action=publicar                 multipart: imagen, mini + campos
   POST  ?action=despublicar   { id }
   POST  ?action=comentar      { id, texto }
   POST  ?action=borrar-comentario { id }
   POST  ?action=favorito      { id }
   POST  ?action=premiar       { objetivo: 'obra'|'resena', id, para?, tipo, mensaje? }
   ─────────────────────────────────────────────────────────── */
require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__, 2) . '/db.php';
require_once dirname(__DIR__) . '/php/esquema.php';
require_once dirname(__DIR__) . '/php/timbre.php';
require_once dirname(__DIR__) . '/social-helpers.php';
require_once __DIR__ . '/premios.php';
melon_esquemaVigilar();

$u       = requireAuth();
$userKey = $u['key'];
$action  = $_GET['action'] ?? '';
premios_esquema($pdo);

$st = $pdo->prepare('SELECT id FROM usuarios WHERE user_key = ?');
$st->execute([$userKey]);
$me = (int)$st->fetchColumn();
if (!$me) jsonError('Usuario no encontrado', 403);

const GAL_CATEGORIAS = [
    'ilustracion' => 'Ilustración', 'pixelart' => 'Pixel art', 'ocs' => 'OCs', 'fanart' => 'Fanart',
    'bocetos' => 'Bocetos', 'paisaje' => 'Paisaje', 'animacion' => 'Animación', 'fotografia' => 'Fotografía',
];
const GAL_POR_PAGINA = 40;
const GAL_DIR = 'uploads/galeria';

/* Amigos (amistad = dos filas en follows, ver notas/perfil.md). */
$amigos = mutualFollowerIds($pdo, $me);
$amigosSql = $amigos ? implode(',', array_map('intval', $amigos)) : '0';

/* Lo que puede ver $me: lo público, lo suyo y lo de sus amigos. */
$VISIBLE = "o.borrado_en IS NULL AND (o.visibilidad = 'todos' OR o.user_id = $me OR o.user_id IN ($amigosSql))";

function gal_post(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Método no permitido', 405);
}
function gal_foto(string $label): string {
    return function_exists('getUserImage') ? (string)getUserImage($label) : '';
}
function gal_autor(array $r): array {
    return ['key' => $r['user_key'], 'label' => $r['label'], 'img' => gal_foto($r['label'])];
}
/* "#Retrato #pixel art" → "retrato pixel art"? No: solo las palabras con
   #, en minúsculas, sin repetir, como mucho 10. */
function gal_etiquetas(string $raw): string {
    preg_match_all('/#([\p{L}\p{N}_-]{1,30})/u', $raw, $m);
    $out = [];
    foreach ($m[1] as $t) { $t = mb_strtolower($t); if (!in_array($t, $out, true)) $out[] = $t; }
    return implode(' ', array_slice($out, 0, 10));
}
function gal_obraVisible(PDO $pdo, int $id, string $visible): ?array {
    $st = $pdo->prepare("SELECT o.*, u.user_key, u.label FROM galeria_obras o JOIN usuarios u ON u.id = o.user_id
                         WHERE o.id = ? AND $visible");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
function gal_tarjeta(array $r, array $premios): array {
    return [
        'id'        => (int)$r['id'],
        'titulo'    => $r['titulo'],
        'categoria' => $r['categoria'],
        'mini'      => GAL_DIR . '/' . $r['mini'],
        'imagen'    => GAL_DIR . '/' . $r['archivo'],
        'ancho'     => (int)$r['ancho'],
        'alto'      => (int)$r['alto'],
        'ts'        => (int)$r['ts'],
        'autor'     => gal_autor($r),
        'premios'   => (object)($premios[(string)$r['id']] ?? []),
        'visibilidad' => $r['visibilidad'] ?? 'todos',
    ];
}

try {
switch ($action) {

/* ── Muro ─────────────────────────────────────────────── */
case 'muro': {
    $modo   = $_GET['modo'] ?? 'parati';
    $cat    = $_GET['cat'] ?? '';
    $q      = trim((string)($_GET['q'] ?? ''));
    $premio = $_GET['premio'] ?? '';
    $autor  = (string)($_GET['autor'] ?? '');
    $pag    = max(0, (int)($_GET['pag'] ?? 0));

    $where = [$VISIBLE];
    $params = [];
    $join = '';
    if ($cat !== '' && isset(GAL_CATEGORIAS[$cat])) { $where[] = 'o.categoria = ?'; $params[] = $cat; }
    if ($premio !== '' && isset(PREMIOS[$premio])) {
        $where[] = "EXISTS (SELECT 1 FROM melon_premios p WHERE p.objetivo = 'obra' AND p.objetivo_id = o.id AND p.tipo = ?)";
        $params[] = $premio;
    }
    if ($q !== '') {
        $like = '%' . addcslashes(mb_strtolower(ltrim($q, '#')), '%_\\') . '%';
        $where[] = '(LOWER(o.titulo) LIKE ? OR o.etiquetas LIKE ? OR LOWER(u.label) LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    if ($autor !== '') { $where[] = 'u.user_key = ?'; $params[] = $autor; }
    if ($modo === 'amigos') $where[] = "o.user_id IN ($amigosSql)";
    if ($modo === 'favoritas') { $join = 'JOIN galeria_favoritos f ON f.obra_id = o.id AND f.user_id = ' . $me; }

    $np  = "(SELECT COUNT(*) FROM melon_premios p WHERE p.objetivo = 'obra' AND p.objetivo_id = o.id)";
    $np7 = "(SELECT COUNT(*) FROM melon_premios p WHERE p.objetivo = 'obra' AND p.objetivo_id = o.id AND p.creado_en >= NOW() - INTERVAL 7 DAY)";
    switch ($modo) {
        /* Para ti: lo más premiado y lo de tus amigos, sin enterrar lo nuevo
           (cada día de antigüedad resta lo que 1/3 de premio). */
        case 'parati':     $orden = "($np * 3 + IF(o.user_id IN ($amigosSql), 8, 0) - TIMESTAMPDIFF(HOUR, o.creado_en, NOW()) / 24) DESC, o.id DESC"; break;
        case 'tendencias': $orden = "$np7 DESC, o.id DESC"; break;
        case 'premiadas':  $orden = "$np DESC, o.id DESC"; break;
        case 'favoritas':  $orden = 'f.creado_en DESC'; break;
        default:           $orden = 'o.id DESC';
    }
    $sql = "SELECT o.id, o.titulo, o.categoria, o.mini, o.archivo, o.ancho, o.alto, o.visibilidad, UNIX_TIMESTAMP(o.creado_en) ts,
                   u.user_key, u.label
            FROM galeria_obras o JOIN usuarios u ON u.id = o.user_id $join
            WHERE " . implode(' AND ', $where) . "
            ORDER BY $orden
            LIMIT " . (GAL_POR_PAGINA + 1) . ' OFFSET ' . ($pag * GAL_POR_PAGINA);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $mas = count($rows) > GAL_POR_PAGINA;
    $rows = array_slice($rows, 0, GAL_POR_PAGINA);
    $premios = premios_resumen($pdo, 'obra', array_column($rows, 'id'));
    $obras = [];
    foreach ($rows as $r) $obras[] = gal_tarjeta($r, $premios);
    jsonResponse(['ok' => true, 'obras' => $obras, 'mas' => $mas]);
}

/* ── Barra lateral y barra de estado ──────────────────── */
case 'resumen': {
    $desde = max(0, (int)($_GET['desde'] ?? 0));
    $st = $pdo->prepare("SELECT COUNT(*) FROM galeria_obras o WHERE $VISIBLE AND o.user_id IN ($amigosSql) AND o.creado_en > FROM_UNIXTIME(?)");
    $st->execute([$desde ?: time() - 7 * 86400]);
    $nuevas = (int)$st->fetchColumn();
    $favs = (int)$pdo->query("SELECT COUNT(*) FROM galeria_favoritos f JOIN galeria_obras o ON o.id = f.obra_id WHERE f.user_id = $me AND $VISIBLE")->fetchColumn();
    $tot = $pdo->query("SELECT COUNT(*) n, COUNT(DISTINCT o.user_id) a FROM galeria_obras o WHERE $VISIBLE")->fetch(PDO::FETCH_ASSOC);
    /* Más premiados de la semana: premios recibidos por sus obras. */
    $top = [];
    foreach ($pdo->query("SELECT u.user_key, u.label, COUNT(*) n FROM melon_premios p JOIN usuarios u ON u.id = p.para_id
                          WHERE p.objetivo = 'obra' AND p.creado_en >= NOW() - INTERVAL 7 DAY
                          GROUP BY p.para_id ORDER BY n DESC, MAX(p.id) DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $top[] = gal_autor($r) + ['premios' => (int)$r['n']];
    }
    $dados = (int)$pdo->query("SELECT COUNT(*) FROM melon_premios WHERE de_id = $me AND creado_en >= NOW() - INTERVAL 7 DAY")->fetchColumn();
    $puntos = (int)$pdo->query("SELECT autismo FROM usuarios WHERE id = $me")->fetchColumn();
    jsonResponse(['ok' => true, 'nuevasAmigos' => $nuevas, 'favoritas' => $favs, 'obras' => (int)$tot['n'],
                  'artistas' => (int)$tot['a'], 'top' => $top, 'dadosSemana' => $dados, 'puntos' => $puntos,
                  'yo' => $userKey]);
}

/* ── Perfil de artista (sustituye al muro en Explorar) ── */
case 'artista': {
    $st = $pdo->prepare('SELECT id, user_key, label FROM usuarios WHERE user_key = ?');
    $st->execute([(string)($_GET['key'] ?? '')]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) jsonError('Ese artista no existe', 404);
    $uid = (int)$u['id'];
    /* Solo cuenta lo que $me puede ver (las de "solo amigos" no, si no lo son). */
    $st = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(o.vistas), 0) v, UNIX_TIMESTAMP(MIN(o.creado_en)) desde
                         FROM galeria_obras o WHERE o.user_id = ? AND $VISIBLE");
    $st->execute([$uid]);
    $tot = $st->fetch(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT o.categoria, COUNT(*) n FROM galeria_obras o WHERE o.user_id = ? AND $VISIBLE GROUP BY o.categoria ORDER BY n DESC");
    $st->execute([$uid]);
    $cats = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cats[$r['categoria']] = (int)$r['n'];
    /* Premios recibidos (obras y reseñas, como en la ventana de la obra) y dados. */
    $st = $pdo->prepare('SELECT tipo, COUNT(*) n FROM melon_premios WHERE para_id = ? GROUP BY tipo');
    $st->execute([$uid]);
    $porTipo = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $porTipo[$r['tipo']] = (int)$r['n'];
    $st = $pdo->prepare('SELECT COUNT(*) FROM melon_premios WHERE de_id = ?');
    $st->execute([$uid]);
    $dados = (int)$st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM melon_premios WHERE de_id = ? AND para_id = ?');
    $st->execute([$me, $uid]);
    $leHeDado = (int)$st->fetchColumn();
    /* Su obra más premiada (de las que puedo ver). */
    $np = "(SELECT COUNT(*) FROM melon_premios p WHERE p.objetivo = 'obra' AND p.objetivo_id = o.id)";
    $st = $pdo->prepare("SELECT o.id, o.titulo, o.categoria, o.mini, o.archivo, o.ancho, o.alto, o.visibilidad,
                                UNIX_TIMESTAMP(o.creado_en) ts, u.user_key, u.label, $np np
                         FROM galeria_obras o JOIN usuarios u ON u.id = o.user_id
                         WHERE o.user_id = ? AND $VISIBLE HAVING np > 0 ORDER BY np DESC, o.id DESC LIMIT 1");
    $st->execute([$uid]);
    $mejor = $st->fetch(PDO::FETCH_ASSOC);
    if ($mejor) $mejor = gal_tarjeta($mejor, premios_resumen($pdo, 'obra', [$mejor['id']]));
    /* Su frase del perfil de Melon Hub. */
    $frase = '';
    try {
        $st = $pdo->prepare('SELECT quote FROM profile WHERE user_id = ?');
        $st->execute([$uid]);
        $frase = (string)$st->fetchColumn();
    } catch (Throwable $e) {}
    jsonResponse(['ok' => true, 'artista' => gal_autor($u) + [
        'mio' => $uid === $me, 'frase' => $frase, 'obras' => (int)$tot['n'], 'vistas' => (int)$tot['v'],
        'desde' => $tot['desde'] !== null ? (int)$tot['desde'] : null, 'categorias' => (object)$cats,
        'premios' => (object)$porTipo, 'recibidos' => array_sum($porTipo), 'dados' => $dados,
        'leHeDado' => $leHeDado, 'mejor' => $mejor ?: null,
    ]]);
}

/* ── Una obra ─────────────────────────────────────────── */
case 'obra': {
    $id = (int)($_GET['id'] ?? 0);
    $o = gal_obraVisible($pdo, $id, $VISIBLE);
    if (!$o) jsonError('Esta obra ya no está publicada', 404);
    $duenoId = (int)$o['user_id'];
    $mia = $duenoId === $me;
    if (!$mia) { $pdo->prepare('UPDATE galeria_obras SET vistas = vistas + 1 WHERE id = ?')->execute([$id]); $o['vistas']++; }

    /* Las obras del mismo autor que puedo ver, para las flechas. */
    $st = $pdo->prepare("SELECT o.id FROM galeria_obras o WHERE o.user_id = ? AND $VISIBLE ORDER BY o.id DESC LIMIT 1000");
    $st->execute([$duenoId]);
    $suyas = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $pos = array_search($id, $suyas, true);

    $st = $pdo->prepare("SELECT COUNT(*) FROM melon_premios WHERE para_id = ?");
    $st->execute([$duenoId]);
    $recibidos = (int)$st->fetchColumn();

    $premios = premios_resumen($pdo, 'obra', [$id])[(string)$id] ?? [];
    $st = $pdo->prepare("SELECT u.user_key, u.label, MAX(p.id) ult FROM melon_premios p JOIN usuarios u ON u.id = p.de_id
                         WHERE p.objetivo = 'obra' AND p.objetivo_id = ? GROUP BY p.de_id ORDER BY ult DESC");
    $st->execute([$id]);
    $quienes = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $quienes[] = gal_autor($r);

    $st = $pdo->prepare("SELECT c.id, c.texto, UNIX_TIMESTAMP(c.creado_en) ts, u.user_key, u.label, p.tipo premio
                         FROM galeria_comentarios c JOIN usuarios u ON u.id = c.user_id
                         LEFT JOIN melon_premios p ON p.id = c.premio_id
                         WHERE c.obra_id = ? AND c.borrado_en IS NULL ORDER BY c.id DESC LIMIT 200");
    $st->execute([$id]);
    $coms = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $coms[] = ['id' => (int)$r['id'], 'texto' => $r['texto'], 'ts' => (int)$r['ts'], 'autor' => gal_autor($r),
                   'premio' => $r['premio'], 'borrable' => $mia || $r['user_key'] === $userKey];
    }

    $oc = null;
    if ($o['oc_id']) {
        $st = $pdo->prepare('SELECT id, nombre, foto_id FROM ocs WHERE id = ? AND user_id = ?');
        $st->execute([(int)$o['oc_id'], $duenoId]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            /* La ficha solo la ven el dueño y sus amigos (como en la pestaña OCs). */
            $oc = ['id' => (int)$r['id'], 'nombre' => $r['nombre'], 'foto' => $r['foto_id'], 'ficha' => isMutualFollow($pdo, $me, $duenoId)];
        }
    }
    $st = $pdo->prepare('SELECT 1 FROM galeria_favoritos WHERE user_id = ? AND obra_id = ?');
    $st->execute([$me, $id]);
    $fav = (bool)$st->fetchColumn();

    jsonResponse(['ok' => true, 'obra' => [
        'id' => $id, 'titulo' => $o['titulo'], 'descripcion' => (string)$o['descripcion'],
        'categoria' => $o['categoria'], 'etiquetas' => $o['etiquetas'] === '' ? [] : explode(' ', $o['etiquetas']),
        'imagen' => GAL_DIR . '/' . $o['archivo'], 'mini' => GAL_DIR . '/' . $o['mini'],
        'ancho' => (int)$o['ancho'], 'alto' => (int)$o['alto'],
        'ts' => strtotime($o['creado_en']), 'vistas' => (int)$o['vistas'],
        'visibilidad' => $o['visibilidad'], 'comentarios' => (bool)$o['comentarios'],
        'autor' => gal_autor($o) + ['obras' => count($suyas), 'premios' => $recibidos],
        'mia' => $mia, 'favorita' => $fav, 'oc' => $oc,
        'premios' => (object)$premios, 'quienes' => $quienes,
        'misPremios' => premios_mios($pdo, $me, 'obra', [$id])[(string)$id] ?? [],
        'comentariosLista' => $coms,
        'posicion' => $pos === false ? 0 : $pos + 1, 'total' => count($suyas),
        'anterior' => ($pos !== false && $pos > 0) ? $suyas[$pos - 1] : null,
        'siguiente' => ($pos !== false && $pos < count($suyas) - 1) ? $suyas[$pos + 1] : null,
    ]]);
}

case 'mis-publicadas': {
    $st = $pdo->prepare("SELECT drive_id, id FROM galeria_obras WHERE user_id = ? AND borrado_en IS NULL AND drive_id IS NOT NULL");
    $st->execute([$me]);
    jsonResponse(['ok' => true, 'publicadas' => (object)$st->fetchAll(PDO::FETCH_KEY_PAIR)]);
}

/* ── Publicar ─────────────────────────────────────────── */
case 'publicar': {
    gal_post();
    $titulo = trim(mb_substr(strip_tags((string)($_POST['titulo'] ?? '')), 0, 100));
    $desc   = trim(mb_substr(strip_tags((string)($_POST['descripcion'] ?? '')), 0, 2000));
    $cat    = (string)($_POST['categoria'] ?? '');
    $etiq   = gal_etiquetas((string)($_POST['etiquetas'] ?? ''));
    $vis    = ($_POST['visibilidad'] ?? '') === 'amigos' ? 'amigos' : 'todos';
    $coms   = ($_POST['comentarios'] ?? '1') === '0' ? 0 : 1;
    $drive  = preg_match('/^[A-Za-z0-9_-]{1,100}$/', (string)($_POST['drive_id'] ?? '')) ? (string)$_POST['drive_id'] : null;
    $ocId   = (int)($_POST['oc_id'] ?? 0);
    if ($titulo === '') jsonError('Ponle un título');
    if (!isset(GAL_CATEGORIAS[$cat])) jsonError('Elige una categoría');
    if ($ocId) {
        $st = $pdo->prepare('SELECT id FROM ocs WHERE id = ? AND user_id = ?');
        $st->execute([$ocId, $me]);
        if (!$st->fetchColumn()) $ocId = 0;
    }
    if ($drive) {
        $st = $pdo->prepare('SELECT id FROM galeria_obras WHERE user_id = ? AND drive_id = ? AND borrado_en IS NULL');
        $st->execute([$me, $drive]);
        if ($st->fetchColumn()) jsonError('Esa imagen ya está publicada');
    }

    /* La imagen entera (como mucho 8 MB) y la miniatura del muro (la hace
       el navegador). Solo imágenes de verdad: lo dice getimagesize, no la
       extensión ni el tipo que mande el navegador. */
    $tipos = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $leer = function (string $campo, int $max) use ($tipos) {
        $f = $_FILES[$campo] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) jsonError('Falta la imagen');
        if ($f['size'] > $max) jsonError('La imagen es demasiado grande');
        $info = @getimagesize($f['tmp_name']);
        if (!$info || !isset($tipos[$info['mime']])) jsonError('Eso no es una imagen válida');
        return ['bin' => file_get_contents($f['tmp_name']), 'mime' => $info['mime'], 'ext' => $tipos[$info['mime']], 'w' => (int)$info[0], 'h' => (int)$info[1]];
    };
    $img  = $leer('imagen', 8 * 1024 * 1024);
    $mini = $leer('mini', 1024 * 1024);

    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO galeria_obras (user_id, titulo, descripcion, categoria, etiquetas, oc_id, visibilidad, comentarios,
                       archivo, mime, mini, ancho, alto, drive_id) VALUES (?,?,?,?,?,?,?,?, '', ?, '', ?, ?, ?)")
        ->execute([$me, $titulo, $desc, $cat, $etiq, $ocId ?: null, $vis, $coms, $img['mime'], $img['w'], $img['h'], $drive]);
    $id = (int)$pdo->lastInsertId();
    /* Nombre con una parte al azar: las de "solo amigos" no se pueden
       sacar probando números. */
    $azar = bin2hex(random_bytes(6));
    $archivo = "$id-$azar.{$img['ext']}";
    $miniArch = "$id-$azar-m.{$mini['ext']}";
    $pdo->prepare('UPDATE galeria_obras SET archivo = ?, mini = ? WHERE id = ?')->execute([$archivo, $miniArch, $id]);
    $ins = $pdo->prepare('INSERT INTO galeria_obras_datos (obra_id, tipo, data) VALUES (?, ?, ?)');
    $ins->bindValue(1, $id, PDO::PARAM_INT); $ins->bindValue(2, 'f'); $ins->bindValue(3, $img['bin'], PDO::PARAM_LOB); $ins->execute();
    $ins->bindValue(1, $id, PDO::PARAM_INT); $ins->bindValue(2, 'm'); $ins->bindValue(3, $mini['bin'], PDO::PARAM_LOB); $ins->execute();
    $pdo->commit();

    $dir = dirname(__DIR__, 2) . '/' . GAL_DIR;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents("$dir/$archivo", $img['bin']);
    @file_put_contents("$dir/$miniArch", $mini['bin']);
    jsonResponse(['ok' => true, 'id' => $id, 'imagen' => GAL_DIR . '/' . $archivo]);
}

case 'despublicar': {
    gal_post();
    $id = (int)(jsonBody()['id'] ?? 0);
    $st = $pdo->prepare('SELECT archivo, mini FROM galeria_obras WHERE id = ? AND user_id = ? AND borrado_en IS NULL');
    $st->execute([$id, $me]);
    $o = $st->fetch(PDO::FETCH_ASSOC);
    if (!$o) jsonError('No es tuya o ya no está publicada', 404);
    /* La fila se queda (premios y comentarios apuntan a ella); la imagen
       se borra de verdad. El archivo del Drive no se toca. */
    $pdo->prepare('UPDATE galeria_obras SET borrado_en = NOW() WHERE id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM galeria_obras_datos WHERE obra_id = ?')->execute([$id]);
    $dir = dirname(__DIR__, 2) . '/' . GAL_DIR;
    @unlink("$dir/" . basename($o['archivo']));
    @unlink("$dir/" . basename($o['mini']));
    jsonResponse(['ok' => true]);
}

/* ── Comentarios y favoritas ──────────────────────────── */
case 'comentar': {
    gal_post();
    $b = jsonBody();
    $o = gal_obraVisible($pdo, (int)($b['id'] ?? 0), $VISIBLE);
    if (!$o) jsonError('Esta obra ya no está publicada', 404);
    if (!$o['comentarios']) jsonError('Esta obra no admite comentarios', 403);
    $texto = trim(mb_substr(strip_tags((string)($b['texto'] ?? '')), 0, 1000));
    if ($texto === '') jsonError('Escribe algo');
    $pdo->prepare('INSERT INTO galeria_comentarios (obra_id, user_id, texto) VALUES (?, ?, ?)')->execute([(int)$o['id'], $me, $texto]);
    jsonResponse(['ok' => true]);
}

case 'borrar-comentario': {
    gal_post();
    $id = (int)(jsonBody()['id'] ?? 0);
    /* El suyo, o cualquiera de una obra suya. */
    $st = $pdo->prepare('UPDATE galeria_comentarios c JOIN galeria_obras o ON o.id = c.obra_id
                         SET c.borrado_en = NOW() WHERE c.id = ? AND c.borrado_en IS NULL AND (c.user_id = ? OR o.user_id = ?)');
    $st->execute([$id, $me, $me]);
    if (!$st->rowCount()) jsonError('No se puede borrar', 403);
    jsonResponse(['ok' => true]);
}

case 'favorito': {
    gal_post();
    $o = gal_obraVisible($pdo, (int)(jsonBody()['id'] ?? 0), $VISIBLE);
    if (!$o) jsonError('Esta obra ya no está publicada', 404);
    $del = $pdo->prepare('DELETE FROM galeria_favoritos WHERE user_id = ? AND obra_id = ?');
    $del->execute([$me, (int)$o['id']]);
    if (!$del->rowCount()) $pdo->prepare('INSERT INTO galeria_favoritos (user_id, obra_id) VALUES (?, ?)')->execute([$me, (int)$o['id']]);
    jsonResponse(['ok' => true, 'favorita' => !$del->rowCount()]);
}

/* ── Premios ──────────────────────────────────────────── */
case 'premiar': {
    gal_post();
    $b = jsonBody();
    $objetivo = ($b['objetivo'] ?? '') === 'resena' ? 'resena' : 'obra';
    $id   = (int)($b['id'] ?? 0);
    $tipo = (string)($b['tipo'] ?? '');
    $msg  = trim(mb_substr(strip_tags((string)($b['mensaje'] ?? '')), 0, 300));
    if (!isset(PREMIOS[$tipo])) jsonError('Premio desconocido');

    /* A quién va y qué es (para el aviso). */
    if ($objetivo === 'obra') {
        $o = gal_obraVisible($pdo, $id, $VISIBLE);
        if (!$o) jsonError('Esta obra ya no está publicada', 404);
        $para = (int)$o['user_id'];
        $aviso = ['objetivo' => 'obra', 'obraId' => $id, 'titulo' => $o['titulo']];
    } else {
        $st = $pdo->prepare('SELECT id FROM usuarios WHERE user_key = ?');
        $st->execute([(string)($b['para'] ?? '')]);
        $para = (int)$st->fetchColumn();
        $st = $pdo->prepare('SELECT i.title, i.category, i.music_type FROM list_item_reviews r JOIN list_items i ON i.id = r.item_id
                             WHERE r.item_id = ? AND r.user_id = ? AND r.stars > 0');
        $st->execute([$id, $para]);
        $it = $st->fetch(PDO::FETCH_ASSOC);
        if (!$para || !$it) jsonError('Esa reseña ya no existe', 404);
        $aviso = ['objetivo' => 'resena', 'category' => $it['category'], 'itemTitle' => $it['title'], 'mtype' => (string)$it['music_type']];
    }
    if ($para === $me) jsonError('No puedes premiar lo tuyo');

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT autismo FROM usuarios WHERE id = ? FOR UPDATE');
        $st->execute([$me]);
        if ((int)$st->fetchColumn() < PREMIO_PRECIO) { $pdo->rollBack(); jsonError('No tienes puntos suficientes (cuesta ' . PREMIO_PRECIO . ')'); }
        try {
            $pdo->prepare('INSERT INTO melon_premios (de_id, para_id, objetivo, objetivo_id, tipo, mensaje, puntos) VALUES (?,?,?,?,?,?,?)')
                ->execute([$me, $para, $objetivo, $id, $tipo, $msg, PREMIO_PRECIO]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') { $pdo->rollBack(); jsonError('Ya le has dado ese premio'); }
            throw $e;
        }
        $premioId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE usuarios SET autismo = autismo - ? WHERE id = ?')->execute([PREMIO_PRECIO, $me]);
        $pdo->prepare('UPDATE usuarios SET autismo = autismo + ? WHERE id = ?')->execute([PREMIO_PRECIO, $para]);
        /* El mensaje de una obra sale en sus comentarios con la insignia. */
        if ($objetivo === 'obra' && $msg !== '') {
            $pdo->prepare('INSERT INTO galeria_comentarios (obra_id, user_id, texto, premio_id) VALUES (?,?,?,?)')->execute([$id, $me, $msg, $premioId]);
        }
        /* Campana del perfil (la pinta apps/perfil.php, tipo 'premio'). */
        $pdo->prepare("INSERT INTO notifications (user_id, type, from_user_id, payload, is_read) VALUES (?, 'premio', ?, ?, 0)")
            ->execute([$para, $me, json_encode($aviso + ['tipo' => $tipo, 'puntos' => PREMIO_PRECIO], JSON_UNESCAPED_UNICODE)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    rt_saldo($me);
    rt_saldo($para);
    rt_usuario($para, 'notif', 'premio');
    $st = $pdo->prepare('SELECT autismo FROM usuarios WHERE id = ?');
    $st->execute([$me]);
    jsonResponse(['ok' => true, 'puntos' => (int)$st->fetchColumn()]);
}

/* Premios de UNA reseña (la ventana de la reseña de un perfil,
   showReviewView en apps/perfil.php): los que tiene y los que le he dado. */
case 'premios-resena': {
    $id = (int)($_GET['id'] ?? 0);
    $st = $pdo->prepare('SELECT id FROM usuarios WHERE user_key = ?');
    $st->execute([(string)($_GET['para'] ?? '')]);
    $para = (int)$st->fetchColumn();
    $st = $pdo->prepare('SELECT 1 FROM list_item_reviews WHERE item_id = ? AND user_id = ? AND stars > 0');
    $st->execute([$id, $para]);
    if (!$para || !$st->fetchColumn()) jsonResponse(['ok' => true, 'existe' => false]);
    $clave = "$id:$para";
    jsonResponse(['ok' => true, 'existe' => true, 'mia' => $para === $me,
                  'premios' => (object)(premios_resumen($pdo, 'resena', [$clave])[$clave] ?? []),
                  'misPremios' => premios_mios($pdo, $me, 'resena', [$clave])[$clave] ?? []]);
}

/* Premios recibidos que aún no ha enseñado el haro (desktop-base.php,
   timbre 'premio'). Se marcan como avisados al darlos. */
case 'premio-avisos': {
    $st = $pdo->prepare("SELECT p.id, p.tipo, p.objetivo, p.objetivo_id, p.puntos, UNIX_TIMESTAMP(p.creado_en) ts,
                                u.user_key, u.label, o.titulo, i.title item
                         FROM melon_premios p JOIN usuarios u ON u.id = p.de_id
                         LEFT JOIN galeria_obras o ON p.objetivo = 'obra' AND o.id = p.objetivo_id
                         LEFT JOIN list_items i ON p.objetivo = 'resena' AND i.id = p.objetivo_id
                         WHERE p.para_id = ? AND p.avisado = 0 ORDER BY p.id LIMIT 10");
    $st->execute([$me]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($rows) {
        $ids = implode(',', array_map('intval', array_column($rows, 'id')));
        $pdo->exec("UPDATE melon_premios SET avisado = 1 WHERE id IN ($ids)");
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = ['id' => (int)$r['id'], 'tipo' => $r['tipo'], 'nombre' => PREMIOS[$r['tipo']] ?? $r['tipo'],
                  'objetivo' => $r['objetivo'], 'obraId' => $r['objetivo'] === 'obra' ? (int)$r['objetivo_id'] : null,
                  'titulo' => $r['objetivo'] === 'obra' ? (string)$r['titulo'] : (string)$r['item'],
                  'puntos' => (int)$r['puntos'], 'ts' => (int)$r['ts'], 'de' => gal_autor($r)];
    }
    jsonResponse(['ok' => true, 'avisos' => $out]);
}

default:
    jsonError('Acción desconocida');
}
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    melon_esquemaRevisar($e);
    error_log('[galeria] ' . $action . ': ' . $e->getMessage());
    jsonError('Error del servidor', 500);
}
