<?php
/* ──────────────────────────────────────────────────────────────────────
   imagen.php?f=<archivo> — imagen de una obra publicada (Explorar)
   ──────────────────────────────────────────────────────────────────────
   Normalmente las imágenes se sirven tal cual desde uploads/galeria/ (sin
   PHP). Si un despliegue ha borrado la carpeta, la página cae aquí
   (onerror) y se sacan de la copia de la BD, de paso volviendo a escribir
   el archivo. Se pide por el nombre del archivo, que lleva una parte al
   azar: igual de privado que el enlace directo.
   ────────────────────────────────────────────────────────────────────── */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__, 2) . '/db.php';

$f = basename((string)($_GET['f'] ?? ''));
if (!preg_match('/^\d+-[0-9a-f]{12}(-m)?\.(jpg|png|gif|webp)$/', $f)) { http_response_code(404); exit; }
$tipo = strpos($f, '-m.') !== false ? 'm' : 'f';
try {
    $st = $pdo->prepare("SELECT o.mime, d.data FROM galeria_obras o JOIN galeria_obras_datos d ON d.obra_id = o.id AND d.tipo = ?
                         WHERE o.borrado_en IS NULL AND " . ($tipo === 'm' ? 'o.mini' : 'o.archivo') . " = ?");
    $st->execute([$tipo, $f]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) { $row = null; }
if (!$row) { http_response_code(404); exit; }

$dir = dirname(__DIR__, 2) . '/uploads/galeria';
if (!is_dir($dir)) @mkdir($dir, 0775, true);
@file_put_contents("$dir/$f", $row['data']);
$mimes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];
header('Content-Type: ' . $mimes[pathinfo($f, PATHINFO_EXTENSION)]);
header('Cache-Control: public, max-age=2592000, immutable');
echo $row['data'];
