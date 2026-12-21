<?php
/* ──────────────────────────────────────────────
   MASCOTA — catálogo (comidas, recetas, preguntas, retos, niveles)
   ──────────────────────────────────────────────
   Lista única consumida por:
     - assets/mascota/nucleo.php y api.php (reglas del juego).
     - desktop-base.php (bandeja rápida de comida).
     - apps/mascota.php (ficha y pestañas).
   Añadir comidas aquí: las mascotas que ya existen reciben su gusto
   (aleatorio) la próxima vez que se cargan (asegurarGustos).

   Comida: cat = salado | dulce | fruta | bebida | cocinado.
     Efectos sobre las barras (0-100): hambre (saciedad), animo,
     energia, higiene. precio = puntos en el mercado (0 = no se vende).
     base = entra en la ración diaria gratis. */
const MASCOTA_FOODS = [
    /* Salado */
    'pan'         => ['nombre' => 'Pan',            'emoji' => '🍞', 'cat' => 'salado', 'hambre' => 10, 'animo' => 0,  'energia' => 0,  'higiene' => 0,  'precio' => 10, 'base' => true],
    'tortilla'    => ['nombre' => 'Tortilla',       'emoji' => '🍳', 'cat' => 'salado', 'hambre' => 30, 'animo' => 3,  'energia' => 0,  'higiene' => 0,  'precio' => 30],
    'hamburguesa' => ['nombre' => 'Hamburguesa',    'emoji' => '🍔', 'cat' => 'salado', 'hambre' => 30, 'animo' => 5,  'energia' => 0,  'higiene' => -3, 'precio' => 35],
    'pizza'       => ['nombre' => 'Pizza',          'emoji' => '🍕', 'cat' => 'salado', 'hambre' => 30, 'animo' => 5,  'energia' => 0,  'higiene' => -2, 'precio' => 35],
    'tacos'       => ['nombre' => 'Tacos',          'emoji' => '🌮', 'cat' => 'salado', 'hambre' => 25, 'animo' => 5,  'energia' => 0,  'higiene' => -3, 'precio' => 30],
    'sushi'       => ['nombre' => 'Sushi',          'emoji' => '🍣', 'cat' => 'salado', 'hambre' => 25, 'animo' => 5,  'energia' => 0,  'higiene' => 0,  'precio' => 40],
    'pasta'       => ['nombre' => 'Pasta',          'emoji' => '🍝', 'cat' => 'salado', 'hambre' => 30, 'animo' => 0,  'energia' => 5,  'higiene' => 0,  'precio' => 25],
    'arroz'       => ['nombre' => 'Arroz',          'emoji' => '🍚', 'cat' => 'salado', 'hambre' => 20, 'animo' => 0,  'energia' => 5,  'higiene' => 0,  'precio' => 15, 'base' => true],
    'queso'       => ['nombre' => 'Queso manchego', 'emoji' => '🧀', 'cat' => 'salado', 'hambre' => 20, 'animo' => 5,  'energia' => 0,  'higiene' => 0,  'precio' => 50, 'rara' => true],
    'jamon'       => ['nombre' => 'Jamón',          'emoji' => '🥓', 'cat' => 'salado', 'hambre' => 20, 'animo' => 5,  'energia' => 0,  'higiene' => 0,  'precio' => 50, 'rara' => true],
    'patatas'     => ['nombre' => 'Patatas fritas', 'emoji' => '🍟', 'cat' => 'salado', 'hambre' => 15, 'animo' => 5,  'energia' => 0,  'higiene' => -5, 'precio' => 20],
    'palomitas'   => ['nombre' => 'Palomitas',      'emoji' => '🍿', 'cat' => 'salado', 'hambre' => 10, 'animo' => 5,  'energia' => 0,  'higiene' => 0,  'precio' => 15],
    /* Dulce */
    'helado'      => ['nombre' => 'Helado',         'emoji' => '🍦', 'cat' => 'dulce',  'hambre' => 10, 'animo' => 10, 'energia' => 0,  'higiene' => -2, 'precio' => 25],
    'chocolate'   => ['nombre' => 'Chocolate',      'emoji' => '🍫', 'cat' => 'dulce',  'hambre' => 10, 'animo' => 10, 'energia' => 5,  'higiene' => 0,  'precio' => 25],
    'donut'       => ['nombre' => 'Donut',          'emoji' => '🍩', 'cat' => 'dulce',  'hambre' => 15, 'animo' => 10, 'energia' => 0,  'higiene' => 0,  'precio' => 25],
    'galletas'    => ['nombre' => 'Galletas',       'emoji' => '🍪', 'cat' => 'dulce',  'hambre' => 10, 'animo' => 8,  'energia' => 0,  'higiene' => 0,  'precio' => 15, 'base' => true],
    'tarta'       => ['nombre' => 'Tarta',          'emoji' => '🍰', 'cat' => 'dulce',  'hambre' => 15, 'animo' => 15, 'energia' => 0,  'higiene' => 0,  'precio' => 45],
    'caramelo'    => ['nombre' => 'Caramelo',       'emoji' => '🍬', 'cat' => 'dulce',  'hambre' => 5,  'animo' => 10, 'energia' => 5,  'higiene' => 0,  'precio' => 10],
    'flan'        => ['nombre' => 'Flan',           'emoji' => '🍮', 'cat' => 'dulce',  'hambre' => 15, 'animo' => 10, 'energia' => 0,  'higiene' => 0,  'precio' => 25],
    /* Fruta */
    'melon'       => ['nombre' => 'Melón',          'emoji' => '🍈', 'cat' => 'fruta',  'hambre' => 15, 'animo' => 10, 'energia' => 0,  'higiene' => 0,  'precio' => 20],
    'manzana'     => ['nombre' => 'Manzana',        'emoji' => '🍎', 'cat' => 'fruta',  'hambre' => 10, 'animo' => 3,  'energia' => 0,  'higiene' => 5,  'precio' => 10, 'base' => true],
    'platano'     => ['nombre' => 'Plátano',        'emoji' => '🍌', 'cat' => 'fruta',  'hambre' => 15, 'animo' => 3,  'energia' => 5,  'higiene' => 0,  'precio' => 10, 'base' => true],
    'sandia'      => ['nombre' => 'Sandía',         'emoji' => '🍉', 'cat' => 'fruta',  'hambre' => 15, 'animo' => 5,  'energia' => 5,  'higiene' => 0,  'precio' => 20],
    'fresas'      => ['nombre' => 'Fresas',         'emoji' => '🍓', 'cat' => 'fruta',  'hambre' => 10, 'animo' => 10, 'energia' => 0,  'higiene' => 0,  'precio' => 20],
    'uvas'        => ['nombre' => 'Uvas',           'emoji' => '🍇', 'cat' => 'fruta',  'hambre' => 10, 'animo' => 5,  'energia' => 0,  'higiene' => 0,  'precio' => 15],
    'naranja'     => ['nombre' => 'Naranja',        'emoji' => '🍊', 'cat' => 'fruta',  'hambre' => 10, 'animo' => 3,  'energia' => 5,  'higiene' => 0,  'precio' => 10],
    /* Bebidas */
    'leche'       => ['nombre' => 'Leche',          'emoji' => '🥛', 'cat' => 'bebida', 'hambre' => 5,  'animo' => 0,  'energia' => 10, 'higiene' => 0,  'precio' => 10, 'base' => true],
    'zumo'        => ['nombre' => 'Zumo',           'emoji' => '🧃', 'cat' => 'bebida', 'hambre' => 5,  'animo' => 3,  'energia' => 15, 'higiene' => 0,  'precio' => 15],
    'cafe'        => ['nombre' => 'Café',           'emoji' => '☕', 'cat' => 'bebida', 'hambre' => 0,  'animo' => -5, 'energia' => 25, 'higiene' => 0,  'precio' => 20],
    'te'          => ['nombre' => 'Té',             'emoji' => '🍵', 'cat' => 'bebida', 'hambre' => 0,  'animo' => 5,  'energia' => 15, 'higiene' => 0,  'precio' => 15],
    /* Cocinado: solo salen de una receta (precio 0 = no se venden). */
    'bocadillo_queso' => ['nombre' => 'Bocadillo de queso', 'emoji' => '🥪', 'cat' => 'cocinado', 'hambre' => 40, 'animo' => 10, 'energia' => 0,  'higiene' => 0, 'precio' => 0],
    'bocadillo_jamon' => ['nombre' => 'Bocadillo de jamón', 'emoji' => '🥪', 'cat' => 'cocinado', 'hambre' => 40, 'animo' => 10, 'energia' => 0,  'higiene' => 0, 'precio' => 0],
    'macedonia'       => ['nombre' => 'Macedonia',          'emoji' => '🥗', 'cat' => 'cocinado', 'hambre' => 25, 'animo' => 15, 'energia' => 10, 'higiene' => 5, 'precio' => 0],
    'batido_fresa'    => ['nombre' => 'Batido de fresa',    'emoji' => '🥤', 'cat' => 'cocinado', 'hambre' => 10, 'animo' => 15, 'energia' => 15, 'higiene' => 0, 'precio' => 0],
    'chocolate_cal'   => ['nombre' => 'Chocolate caliente', 'emoji' => '☕', 'cat' => 'cocinado', 'hambre' => 10, 'animo' => 20, 'energia' => 10, 'higiene' => 0, 'precio' => 0],
    'macarrones'      => ['nombre' => 'Macarrones con queso','emoji' => '🧀', 'cat' => 'cocinado', 'hambre' => 45, 'animo' => 10, 'energia' => 5,  'higiene' => 0, 'precio' => 0],
    'tarta_molino'    => ['nombre' => 'Tarta del molino',   'emoji' => '🎂', 'cat' => 'cocinado', 'hambre' => 30, 'animo' => 30, 'energia' => 10, 'higiene' => 0, 'precio' => 0, 'rara' => true],
];

/* Categorías en el orden de los filtros de la Despensa. */
const MASCOTA_CATS = ['salado' => 'Salado', 'dulce' => 'Dulce', 'fruta' => 'Fruta', 'bebida' => 'Bebidas', 'cocinado' => 'Cocinado'];

/* Recetas: dos ingredientes (en cualquier orden) → un plato. Se
   descubren probando combinaciones en "Cocinar". */
const MASCOTA_RECETAS = [
    ['pan', 'queso',       'bocadillo_queso'],
    ['pan', 'jamon',       'bocadillo_jamon'],
    ['manzana', 'platano', 'macedonia'],
    ['leche', 'fresas',    'batido_fresa'],
    ['leche', 'chocolate', 'chocolate_cal'],
    ['pasta', 'queso',     'macarrones'],
    ['tarta', 'fresas',    'tarta_molino'],
];

/* Preguntas que hace la mascota a escondidas (escena del foco). Sin
   opciones = solo respuesta escrita. La respuesta se guarda en
   mascota_memoria con la clave y la mascota la saca después. */
const MASCOTA_PREGUNTAS = [
    'comida_favorita'  => ['texto' => '¿Cuál es tu comida favorita?',                 'opciones' => ['Pizza', 'Sushi', 'Tortilla', 'Pasta']],
    'color_favorito'   => ['texto' => '¿Tienes un color favorito?',                    'opciones' => ['Rojo', 'Azul', 'Verde', 'Morado']],
    'cancion_favorita' => ['texto' => '¿Qué canción no te puedes sacar de la cabeza?', 'opciones' => []],
    'juego_favorito'   => ['texto' => '¿Cuál es tu juego favorito?',                   'opciones' => []],
    'mascota_favorita' => ['texto' => '¿Qué animal te gusta más?',                     'opciones' => ['Perros', 'Gatos', 'Pájaros', 'Peces']],
    'estacion'         => ['texto' => '¿Cuál es tu estación del año favorita?',        'opciones' => ['Primavera', 'Verano', 'Otoño', 'Invierno']],
    'horario'          => ['texto' => '¿Eres de madrugar o de trasnochar?',            'opciones' => ['Madrugar', 'Trasnochar', 'Depende del día']],
    'superpoder'       => ['texto' => 'Si pudieras tener un superpoder… ¿cuál?',       'opciones' => ['Volar', 'Ser invisible', 'Teletransportarme', 'Leer mentes']],
    'miedo'            => ['texto' => '¿Qué es lo que más miedo te da?',               'opciones' => ['Las arañas', 'Las alturas', 'La oscuridad', 'Hablar en público']],
    'desayuno'         => ['texto' => '¿Qué desayunas normalmente?',                   'opciones' => ['Algo dulce', 'Algo salado', 'Solo café', 'Nada']],
    'playa_montana'    => ['texto' => '¿Playa o montaña?',                             'opciones' => ['Playa', 'Montaña', 'Las dos']],
    'pelicula'         => ['texto' => '¿Cuál es la última película que te gustó?',     'opciones' => []],
];

/* Retos del día: se eligen 3 al azar (fijos para ese día). meta =
   veces que hay que hacerlo; premio en puntos de la tienda o XP. */
const MASCOTA_RETOS = [
    'antojo'    => ['texto' => 'Dale algo de su antojo',            'meta' => 1,  'pts' => 30, 'xp' => 0],
    'tenis'     => ['texto' => 'Devuelve 10 pelotas en Tenis',      'meta' => 10, 'pts' => 50, 'xp' => 0],
    'escondite' => ['texto' => 'Encuéntralo 3 veces en Escondite',  'meta' => 3,  'pts' => 40, 'xp' => 0],
    'caricias'  => ['texto' => 'Acarícialo 3 veces',                'meta' => 3,  'pts' => 20, 'xp' => 0],
    'bano'      => ['texto' => 'Dale un baño',                      'meta' => 1,  'pts' => 20, 'xp' => 0],
    'cocinar'   => ['texto' => 'Cocina algo',                       'meta' => 1,  'pts' => 30, 'xp' => 0],
    'comidas'   => ['texto' => 'Dale de comer 3 veces',             'meta' => 3,  'pts' => 25, 'xp' => 0],
];

/* XP total para llegar a cada nivel (índice 0 = nivel 1). */
const MASCOTA_NIVELES = [0, 80, 180, 320, 500, 700, 950, 1250, 1600, 2000, 2500, 3100];

/* Lo que desbloquea cada nivel (lo usan el mercado y los juegos). */
const MASCOTA_DESBLOQUEOS = [
    2 => 'Mercado: una comida más cada día',
    3 => 'Tenis: pelotas con efecto',
    4 => 'Escondite: escondites más difíciles',
    5 => 'Tenis: modo rápido desde el principio',
    6 => 'Ración diaria más grande',
];

/* Rasgos: 3 al azar al nacer. Algunos cambian un poco las reglas
   (nucleo.php → mascotaRasgo()). */
const MASCOTA_RASGOS = [
    'valiente'  => 'Valiente',  'gloton'     => 'Glotón',     'sonador'  => 'Soñador',
    'dormilon'  => 'Dormilón',  'jugueton'   => 'Juguetón',   'presumido' => 'Presumido',
    'curioso'   => 'Curioso',   'timido'     => 'Tímido',     'carinoso' => 'Cariñoso',
    'despistado' => 'Despistado',
];

/* Juegos del escritorio: energía que gastan. */
const MASCOTA_JUEGOS = [
    'tenis'     => ['nombre' => 'Tenis',     'energia' => 10],
    'escondite' => ['nombre' => 'Escondite', 'energia' => 5],
];
