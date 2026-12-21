<?php
/* ──────────────────────────────────────────────────────────────────────
   Aviso de versión nueva (21/12)
   ──────────────────────────────────────────────────────────────────────
   Cuando changelog.md tiene una versión nueva (su último "# Alfa X.Y.Z":
   lo nuevo se escribe al final), el haro del escritorio (desktop-base.php)
   y el aviso del móvil (mobile.php) lo dicen con dos botones: "Ver
   changelog" (lo abre, con la última versión arriba) y "Cerrar". Los dos
   la dan por vista (assets/profile/api.php?action=novedad-vista); sin
   pulsar ninguno, vuelve a salir en la siguiente carga.

   - Lo visto va en usuarios.version_avisada (en la BD, no en el
     navegador: quien entra en el PC y en el móvil no lo ve dos veces).
     NULL = nunca avisado: le sale la versión actual.
   - Antes era version_vista, que al crearse se rellenaba a todos con la
     versión de ese momento, y por eso la Alfa 0.2.4 no se anunció. El
     22/12/2026 se cambió (decidido así): version_avisada empieza vacía,
     así que a todas las cuentas les sale la versión actual, y
     version_vista se borra. Solo pasa una vez (si version_avisada ya
     está, no se toca).
   - Cuenta creada después de subir la versión (fecha de changelog.md, que
     el deploy reescribe al cambiarlo): no hay update que contarle, se le
     da por vista sin aviso.
   ────────────────────────────────────────────────────────────────────── */

if (!function_exists('nov_version')) {

    function nov_archivo(): string { return dirname(__DIR__, 2) . '/changelog.md'; }

    /* "Alfa 0.2.4": el último título de nivel 1 (los "## …" no cuentan). */
    function nov_version(): string {
        static $v = null;
        if ($v !== null) return $v;
        $v = '';
        $txt = @file_get_contents(nov_archivo());
        if ($txt !== false && preg_match_all('/^#[ \t]+(.+?)[ \t]*\r?$/m', $txt, $m)) $v = mb_substr(trim(end($m[1])), 0, 40);
        return $v;
    }

    function nov_esquema(PDO $pdo): void {
        require_once __DIR__ . '/esquema.php';
        melon_esquema($pdo, 'novedades', __FILE__, function (PDO $pdo) {
            /* Solo la primera vez (si la columna ya está, no se toca: volver
               a vaciarla repetiría avisos ya vistos). */
            if ($pdo->query("SHOW COLUMNS FROM usuarios LIKE 'version_avisada'")->fetch()) return;
            $pdo->exec("ALTER TABLE usuarios ADD COLUMN version_avisada VARCHAR(40) NULL DEFAULT NULL");
            if ($pdo->query("SHOW COLUMNS FROM usuarios LIKE 'version_vista'")->fetch()) {
                $pdo->exec("ALTER TABLE usuarios DROP COLUMN version_vista");
            }
        });
    }

    /* La versión que hay que anunciarle, o null si no hay nada nuevo. */
    function nov_pendiente(PDO $pdo, string $userKey): ?string {
        $v = nov_version();
        if ($v === '' || $userKey === '') return null;
        try {
            nov_esquema($pdo);
            /* SELECT *: created_at no está en todas las BD viejas. */
            $st = $pdo->prepare("SELECT * FROM usuarios WHERE user_key = ?");
            $st->execute([$userKey]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r || (string)($r['version_avisada'] ?? '') === $v) return null;
            $subida = @filemtime(nov_archivo());
            if (!empty($r['created_at']) && $subida && strtotime((string)$r['created_at']) > $subida) {
                nov_marcar($pdo, $userKey);
                return null;
            }
            return $v;
        } catch (Throwable $e) {
            error_log('[novedades] ' . $e->getMessage());
            return null;
        }
    }

    function nov_marcar(PDO $pdo, string $userKey): void {
        nov_esquema($pdo);
        $pdo->prepare("UPDATE usuarios SET version_avisada = ? WHERE user_key = ?")->execute([nov_version(), $userKey]);
    }
}
