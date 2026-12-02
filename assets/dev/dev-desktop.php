<?php
/* ════════════════════════════════════════════════════════════════════
   SECCIÓN EXCLUSIVA DE DEV (escritorio)
   --------------------------------------------------------------------
   Todo lo que haya aquí solo se ve en la build de desarrollo o con el
   modo dev (assets/php/modo-dev.php). Se incluye desde desktop-base.php
   únicamente cuando melon_funcionesDev() es true, así que en producción
   solo lo ve un dev que se ha puesto el modo dev.

   Contiene:
     (El banner "Abrir Melon Wrapped" se quitó el 2/12/2026, pedido así:
     el Wrapped se abre desde el aviso del haro y el menú Inicio.)
     - Marca de agua "Melon Hub Dev Build" abajo, con poca opacidad.
     - Notificación de prueba del haro (botón "Probar" de Temas → Haros).

   ¿Quieres añadir MÁS cosas solo-dev? Añádelas aquí (o en otro archivo
   de assets/dev/ incluido igual) y compruébalas con melon_funcionesDev(),
   no con MELON_DEV_BUILD a pelo.
   ════════════════════════════════════════════════════════════════════ */
require_once dirname(__DIR__) . '/php/modo-dev.php';
if (!melon_funcionesDev()) return;
?>
<style>
    /* Marca de agua "Melon Hub Dev Build" abajo centrada, con poca
       opacidad. */
    #dev-build-watermark {
        position: fixed;
        bottom: 38px;                 /* por encima de la taskbar */
        left: 0;
        right: 0;
        text-align: center;
        z-index: 460;
        pointer-events: none;
        font-size: 11px;
        letter-spacing: 1px;
        color: #ffffff;
        opacity: 0.18;
        text-shadow: 0 1px 2px rgba(0,0,0,0.6);
        user-select: none;
    }
    body.is-tablet #dev-build-watermark { bottom: 56px; }
</style>

<div id="dev-build-watermark">Melon Hub Dev Build</div>

<script>
(function(){
    /* Icono de mascotas del escritorio (estático, solo-dev) → SPAWNEA la
       mascota en pantalla (huevo o bicho) y muestra el botón flotante ☰
       (desde el que se abre la gestión). Antes esto lo hacía el icono que
       se retiró; sin él la mascota nunca aparecía. El doble-tap en tablet
       ya se sintetiza globalmente como dblclick sobre .desktop-icon. */
    var pet = document.getElementById('mascota-desktop-icon');
    if (pet) {
        pet.addEventListener('dblclick', function(){
            if (window.MascotaEngine && typeof window.MascotaEngine.spawn === 'function') {
                window.MascotaEngine.spawn();
            } else if (typeof window.openMascotaWindow === 'function') {
                /* Fallback: si el engine no cargó, al menos abre la gestión. */
                window.openMascotaWindow();
            }
        });
    }
    /* Botón "Probar" de Temas → Haros: Temas va en un iframe y pide aquí
       una notificación informativa con el haro activo. Id distinto en
       cada pulsación: notifSystem no repite un id ya enseñado. */
    window.addEventListener('message', function(e){
        if (e.origin !== location.origin) return;
        if (!e.data || e.data.type !== 'dev-haro-test') return;
        if (!window.notifSystem) return;
        window.notifSystem.show({
            id:      'dev-haro-test-' + Date.now(),
            type:    'info',
            title:   'Notificación de prueba',
            message: 'Esto es una notificación de prueba del haro.',
            sentAt:  Math.floor(Date.now() / 1000)
        });
    });
})();
</script>
