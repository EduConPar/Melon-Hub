# 06 — Mascota

Sistema de mascota virtual tipo Tamagotchi/Shimeji con sprite animado. Cada usuario tiene 0 o 1 mascota activa. Las mascotas tienen:

- Nombre y "skin" (variante visual).
- Estadísticas (hambre, ánimo, energía).
- Gustos personalizados (comidas favoritas, actividades).
- Memoria de eventos recientes.
- Inventario de objetos.

## Tabla `mascotas`

| Columna | Tipo | Notas |
|---|---|---|
| `id` | INT PK | |
| `user_id` | INT FK UNIQUE | 1-a-1. |
| `nombre` | VARCHAR(80) | |
| `skin` | VARCHAR(40) | Slug del pack visual (`gabriel`, ...). |
| `hambre` | INT | 0-100. Baja con tiempo. |
| `animo` | INT | 0-100. |
| `energia` | INT | 0-100. |
| `nivel_amistad` | INT | Sube con interacciones. |
| `last_fed_at` | TIMESTAMP NULL | Para descomponer hambre. |
| `last_played_at` | TIMESTAMP NULL | |
| `created_at` | TIMESTAMP | |

## Tabla `mascota_gustos`

Preferencias del usuario para los menús de su mascota.

| Columna | Tipo | Notas |
|---|---|---|
| `user_id` | INT FK | |
| `category` | VARCHAR(40) | `comida`, `actividad`, `juguete`. |
| `key_name` | VARCHAR(60) | Slug del item. |
| `weight` | INT | Cuánto le gusta (1-10). |

## Tabla `mascota_memoria`

Eventos recientes que la mascota "recuerda" y usa para reaccionar.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | INT PK | |
| `user_id` | INT FK | |
| `event_type` | VARCHAR(40) | `fed`, `played`, `ignored`, `gifted`, `scolded`. |
| `payload` | TEXT JSON | Detalles del evento. |
| `created_at` | TIMESTAMP | |

Capped a las últimas N entradas por user (cron o purga manual).

## Tabla `mascota_objetos`

Inventario de items que el user ha conseguido para su mascota.

| Columna | Tipo | Notas |
|---|---|---|
| `id` | INT PK | |
| `user_id` | INT FK | |
| `item_slug` | VARCHAR(60) | |
| `qty` | INT | |
| `acquired_at` | TIMESTAMP | |

## API: `assets/mascota/api.php`

Acciones principales:

- `state` — devuelve mascota + estadísticas + gustos + objetos + skin actual.
- `create` — crea la mascota (nombre, skin). Una sola por user.
- `feed` — alimenta. Sube hambre, ajusta ánimo según gustos.
- `play` — juega. Baja energía, sube ánimo.
- `gift` — usar un objeto del inventario.
- `delete` — elimina la mascota (con confirmación).
- `update-gustos` — guarda preferencias del usuario.

## Sprite y animaciones

`assets/mascota/engine.js` (cargado por el escritorio) pinta la mascota en un `<img>` de 128×128 que va cambiando de frame. Cada skin es una carpeta `assets/mascota/skins/<slug>/`:

- **Gabriel** (la base) trae 46 PNG `shime1.png … shime46.png`; `CFG.ANIMS` dice qué frames forman cada animación (`idle`, `walk`, `sit`, `sad`, `dead`, `fall`, `bounce`, `drag`, `wall`, `ceiling`, `eat`, `play`).
- **Las demás** traen solo las animaciones que tengan y un `meta.json`:
  `{ "anims": { "idle": { "frames": ["idle1.png", …], "tick": 250 } } }` (`tick` = ms por frame). Las que falten se cogen de Gabriel.

Los frames son PNG transparentes de 128×128, mirando a la izquierda (el motor los voltea al ir a la derecha) y con los pies en la última fila. Para pasar un GIF: recortar, escalar a 128 de alto como mucho y centrar abajo (así se hizo `don-quixote`).

La vista previa de la app Mascota es el primer frame de `idle` (`mascotaSkinPreview()` en `assets/mascota/skins.php`).

## Compra y elección de skins

Las skins son objetos de `assets/tienda/catalogo.json` con `categoria: "mascotas"` y el slug de su carpeta. Las de precio 0 las tiene todo el mundo; las demás hay que comprarlas (la pestaña Mascotas de la tienda aún sale como "Coming soon").

Mientras la mascota es un **huevo**, la pestaña Estado de la app Mascota (`apps/mascota.php`) enseña «¿Qué saldrá del huevo?» con las skins que tiene el usuario (`mascotaSkinsDelUsuario()`). Elegir una llama a `api.php?action=set-skin` (`{ skin }`), que solo funciona con un huevo vivo y una skin del usuario, y avisa al motor del escritorio. Al eclosionar la skin queda fija. Un huevo nuevo empieza con la preferida de Temas (`active_mascot`) o con Gabriel.

## Long-press / contextmenu en móvil

En tablet/táctil, mantener pulsada la mascota abre el menú contextual (alimentar, jugar, regalar, info). Usa `assets/js/longpress.js` (util genérico).

## Iframe de la mascota en el escritorio

`apps/mascota.php` se carga en un iframe en `desktop-base.php`. El iframe queda persistente entre minimizaciones — la mascota sigue animándose en segundo plano.

## Diagnóstico

| Síntoma | Causa probable |
|---|---|
| Sprite no se ve, error 404 en frames | Skin con archivos faltantes. Revisa `assets/mascota/skins/<slug>/frames/`. |
| Estadísticas no bajan con el tiempo | Falta cron de "tick" que decremente hambre/energía cada N min. La app móvil lo recalcula al abrir. |
| No puedo crear segunda mascota | UNIQUE en `mascotas.user_id`. Solo 1 por user. Bórrala primero. |
