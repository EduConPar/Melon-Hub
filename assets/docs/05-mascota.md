# 06 — Mascota

Sistema de mascota virtual tipo Tamagotchi/Shimeji con sprite animado. Cada usuario tiene 0 o 1 mascota activa. Las mascotas tienen:

- Nombre y "skin" (variante visual).
- Estadísticas (hambre, ánimo, energía, higiene), nivel, XP, rasgos y racha.
- Despensa, gustos por descubrir, recetas, retos del día y diario.
- Juegos en el escritorio (Tenis, Escondite) y preguntas con foco.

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

Lógica en `assets/mascota/nucleo.php` (esquema con `melon_esquema`, desgaste, día nuevo, XP, retos, racha) y catálogo en `assets/mascota/foods.php` (comidas, recetas, preguntas, retos, niveles, rasgos, juegos). Las acciones que cambian algo devuelven `m` (la mascota fresca), `cambios` (`{hambre, animo, energia, higiene}`) y `eventos` (`nivel`, `reto`, `racha`).

| Acción | Qué hace |
|---|---|
| `get`, `heartbeat` | Mascota (con desgaste aplicado) y `pregunta_lista` (si toca la pregunta del foco). `heartbeat` cada 5 min desde el escritorio. |
| `estado` | Todo lo de la ventana: mascota, despensa, gustos revelados, retos, diario, recetas, mercado, puntos, rasgos, siguiente desbloqueo. |
| `get-foods` | Comidas con cantidad en la despensa y gusto (bandeja rápida). |
| `feed` `{alimento}` | Gasta una de la despensa. Gusto: ±10/±5 de ánimo; antojo del día: ánimo ×2; lleno (hambre ≥ 95) se niega. |
| `acariciar`, `banar`, `dormir` | Ánimo (cada 5 min), +50 higiene (cada 1 h), +40 energía (cada 2 h, no si ya tiene ≥ 90). |
| `cocinar` `{a, b}` | Dos ingredientes → plato si hay receta (`sin_receta` si no). Receta nueva: 15 XP. |
| `comprar` `{item}` | Del mercado del día, con los puntos de la tienda (`usuarios.autismo`). |
| `juego-inicio` `{juego}` | `tenis` (−10 energía) o `escondite` (−5). Devuelve `token`, `nivel`, `record`. |
| `juego-fin` `{token, golpes}` / `{token, encontrados, mejor_ms}` | Valida con la duración de la partida y da ánimo, XP y puntos (tope 100 pts/día). Devuelve `premios`, `record`, resumen. |
| `pregunta` `{forzar?}`, `responder` `{clave, valor}`, `pregunta-luego` | Pregunta del foco (como mucho cada 2 h; «Ahora no» la aplaza 1 h). Responder da 20 XP. |
| `warm`, `hatch`, `break-egg`, `set-skin` | Huevo. |
| `rename`, `reset-death`, `delete` | Varios. `play` (viejo) responde 410. |

## Juego: cuidados y progresión

- **Barras**: hambre, ánimo, energía, higiene (0–100). Bajan por bloques de 10 min; con 24 h de hambre 0, muere.
- **Día nuevo**: ración de la despensa (3 cosas, 5 desde nivel 6), antojo (salado/dulce/fruta/bebida), 3 retos y entrada en el diario.
- **Gustos**: cada comida tiene un gusto oculto que se descubre al probarla.
- **Nivel**: XP por comer, cocinar, jugar, responder y retos. Niveles y desbloqueos en `MASCOTA_NIVELES` / `MASCOTA_DESBLOQUEOS` (nivel 3: pelotas con efecto; 4: escondites más difíciles; 5: Tenis rápido…).
- **Racha**: días seguidos cuidándola; cada 7, regalo de 2 × Tarta del molino.
- **Rasgos**: 3 al nacer (glotón, dormilón, juguetón, cariñoso, curioso…), con pequeños efectos.

## Escritorio: ventana, menú, bandeja y escenas

- `apps/mascota.php`: ficha (sprite, ánimo, nivel y XP, 4 barras, rasgos, Acariciar/Bañar/Dormir/Alimentar, racha) y pestañas **Estado** (antojo, retos, diario), **Despensa** (filtros, comida con efectos y gusto, cocinar, mercado) y **Juegos**. Se pinta en JS con `estado` y avisa al motor (`MascotaEngine.aplicar`).
- Menú ☰ (`desktop-base.php`, `menuMascota`): rejilla Alimentar, Jugar (→ Tenis / Escondite), Acariciar, Bañar, Dormir, Abrir ficha.
- **Bandeja rápida** (`#alimentar-window`): la despensa; se arrastra la comida hasta la mascota (o clic).
- `assets/mascota/escenas.js` (`window.MascotaEscenas`), cargado tras el motor:
  - **Tenis**: pelotas por el escritorio; clic cuando el aro se cierra = «¡Perfecto!» (+2). 3 vidas, cada golpe más rápido. Esc termina.
  - **Escondite**: al empezar se abren ventanas de la propia app (MelonArchive, Calendario, Temas, Companion, Fichas D&D, Juegos, Galería, Tienda; no Dibujo, que es colaborativo) como con doble clic en su icono, repartidas en una rejilla de 3×2 (2×2 en pantallas pequeñas) con tamaño y sitio al azar. Luego, pantalla negra con ruido de interruptor (WebAudio) y, al volver la luz, se ha escondido tras una de ellas, en un borde o bajo la barra de tareas. En cada ronda las ventanas cambian de sitio a oscuras. Al acabar se cierran con su botón (las que ya estaban abiertas vuelven a su sitio y tamaño). Pistas frío/caliente, 3 rondas de 10 s, fallar quita 2 s.
  - **Pregunta del foco**: de vez en cuando (si `pregunta_lista`), se apaga la luz, foco, zoom a la mascota y pregunta en voz baja; opciones, «Otra…» o «Ahora no».
  - Ventanas de fin de partida, subida de nivel y racha (en cola, nunca en mitad de una escena).
- `MascotaEngine` (motor): `aplicar(tipo, d)`, `floatText`, `jugar`, `preguntar`; `state.escena` lo quita del paseo mientras dura una escena.

## Sprite y animaciones

`assets/mascota/engine.js` (cargado por el escritorio) pinta la mascota en un `<img>` de 128×128 que va cambiando de frame. Cada skin es una carpeta `assets/mascota/skins/<slug>/`:

- **Gabriel** (la base) trae 46 PNG `shime1.png … shime46.png`; `CFG.ANIMS` dice qué frames forman cada animación (`idle`, `walk`, `sit`, `sad`, `dead`, `fall`, `bounce`, `drag`, `wall`, `ceiling`, `eat`, `play`).
- **Las demás** traen solo las animaciones que tengan y un `meta.json`:
  `{ "anims": { "idle": { "frames": ["idle1.png", …], "tick": 250 } } }` (`tick` = ms por frame). Las que falten se cogen de Gabriel.

Los frames son PNG transparentes de 128×128, mirando a la izquierda (el motor los voltea al ir a la derecha) y con los pies en la última fila. Para pasar un GIF: recortar, escalar a 128 de alto como mucho y centrar abajo (así se hizo `don-quixote`).

La vista previa de la app Mascota es el primer frame de `idle` (`mascotaSkinPreview()` en `assets/mascota/skins.php`).

## Compra y elección de skins

Las skins son objetos de `assets/tienda/catalogo.json` con `categoria: "mascotas"` y el slug de su carpeta. Las de precio 0 las tiene todo el mundo; las demás hay que comprarlas (la pestaña Mascotas de la tienda aún sale como "Coming soon").

Mientras la mascota es un **huevo**, la app Mascota (`apps/mascota.php`) enseña «¿Qué saldrá del huevo?» con las skins que tiene el usuario (`mascotaSkinsDelUsuario()`). Elegir una llama a `api.php?action=set-skin` (`{ skin }`), que solo funciona con un huevo vivo y una skin del usuario, y avisa al motor del escritorio. Al eclosionar la skin queda fija. Un huevo nuevo empieza con la preferida de Temas (`active_mascot`) o con Gabriel.

## Long-press / contextmenu en móvil

En tablet/táctil, mantener pulsada la mascota abre el menú contextual. Usa `assets/js/longpress.js` (util genérico).

## Iframe de la mascota en el escritorio

`apps/mascota.php` se carga en un iframe en `desktop-base.php`. El iframe queda persistente entre minimizaciones — la mascota sigue animándose en segundo plano.

## Diagnóstico

| Síntoma | Causa probable |
|---|---|
| Sprite no se ve, error 404 en frames | Skin con archivos faltantes. Revisa `assets/mascota/skins/<slug>/frames/`. |
| Estadísticas no bajan con el tiempo | Falta cron de "tick" que decremente hambre/energía cada N min. La app móvil lo recalcula al abrir. |
| No puedo crear segunda mascota | UNIQUE en `mascotas.user_id`. Solo 1 por user. Bórrala primero. |
