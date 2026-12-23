/* ──────────────────────────────────────────────────────────────────────
   Buscaminas de la app Juegos (apps/juegos.php; servidor en
   assets/juegos/buscaminas.php, reglas allí).
   Tres modos:
     - dia: tablero del día. Cada clic va al servidor (bm-jugar), que es
       el que sabe dónde están las minas y mide el tiempo.
     - inf: modo infinito, igual que el del día pero por rondas con
       cuenta atrás; al pasar una ronda se cobra y sale el recuadro con
       Salir / Continuar y una cuenta atrás: si no se elige, la siguiente
       empieza sola a los ESPERA_RONDA s (el tiempo de la ronda no corre).
     - libre: todo aquí, sin servidor ni puntos. El tablero se genera al
       primer clic, que nunca es mina (ni sus vecinas).
   El tablero se pinta siempre a partir de una "vista": una letra por
   casilla ('.' tapada, 'F' bandera, '0'…'8', 'M' mina, 'X' la que explotó,
   'W' bandera mal puesta), la misma que manda el servidor.
   Tablero del día: uno para todos, con la dificultad al azar (la dice el
   servidor). Al jugar, a la derecha, un ranking: en el del día, la
   clasificación entera (% despejado y, a igualdad, tiempo); en el
   infinito los 3 primeros y 5 a tu alrededor (pintaRankInf). Fotos con el
   marco de perfil (avatar()).
   Usa window.JG (api, show, fecha, PT) de apps/juegos.php.
   En el móvil (apps/mobile/juegos-mobile.php, JG.movil; decidido así,
   7/11): no hay clic derecho, así que botón de modo (⛏ destapar / 🚩
   bandera, .bm-modo) y además mantener pulsada una casilla = bandera; los
   tableros más anchos que altos (el Experto, 30×16) se pintan girados
   (16 de ancho y 30 de alto: mismo tablero, cada casilla guarda su índice
   de verdad en data-i) y las casillas son más grandes (se desliza si no
   cabe); el ranking va debajo del tablero (CSS del móvil).
   Zoom del tablero (21/12): botones − / + de la barra, Ctrl + rueda en el
   PC y pellizcar en el móvil. Multiplica el tamaño automático de las
   casillas y se recuerda en cada dispositivo (localStorage).
   ────────────────────────────────────────────────────────────────────── */
(function () {
    'use strict';
    var JG = window.JG;
    if (!JG) return;
    var $ = JG.$;
    var RAIZ = JG.RAIZ || '../';   /* de la página a la raíz de la web */
    var MOVIL = !!JG.movil;
    var NIVELES = {   /* modo libre */
        1: { nombre: 'Principiante', w: 9,  h: 9,  m: 10 },
        2: { nombre: 'Intermedio',   w: 16, h: 16, m: 40 },
        3: { nombre: 'Experto',      w: 30, h: 16, m: 99 }
    };
    /* Infinito: segundos entre rondas antes de seguir solo. Antes eran 2
       sin poder elegir (no daba tiempo a leer ni a irse); ahora el
       recuadro de "¡Ronda superada!" deja Salir o Continuar ya. */
    var ESPERA_RONDA = 10;
    var cuentaRonda = null;   /* setInterval de esa cuenta atrás */
    function pararCuenta() { if (cuentaRonda) clearInterval(cuentaRonda); cuentaRonda = null; }

    var juego = null;      /* { modo, w, h, minas, vista, estado, … } */
    var cola = Promise.resolve();   /* clics al servidor, de uno en uno */
    var reloj = null;      /* setInterval del contador */

    /* ── Utilidades ── */
    function tiempo(ms, decimas) {
        ms = Math.max(0, ms | 0);
        var s = Math.floor(ms / 1000);
        var t = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
        return decimas ? t + '.' + Math.floor((ms % 1000) / 100) : t;
    }
    function pct(v) { return String(v).replace('.', ',') + ' %'; }
    function esc(t) { var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
    function vecinas(i, w, h) {
        var x = i % w, y = Math.floor(i / w), out = [];
        for (var dy = -1; dy <= 1; dy++) for (var dx = -1; dx <= 1; dx++) {
            if (!dx && !dy) continue;
            var nx = x + dx, ny = y + dy;
            if (nx >= 0 && ny >= 0 && nx < w && ny < h) out.push(ny * w + nx);
        }
        return out;
    }
    function contar(str, ch) { var n = 0; for (var i = 0; i < str.length; i++) if (str[i] === ch) n++; return n; }

    /* ── Fotos y rankings ── */
    /* Foto con el marco de perfil (data-marco-user → melon-marcos.js). */
    function avatar(u) {
        var dentro = u && u.foto
            ? '<img src="' + RAIZ + esc(u.foto) + '" alt="">'
            : esc(((u && u.nombre) || '?').charAt(0).toUpperCase());
        return '<span class="mh-marco-av bm-av"' + (u && u.key ? ' data-marco-user="' + esc(u.key) + '"' : '') + '>' + dentro + '</span>';
    }
    /* Los 3 primeros llevan medalla (oro, plata, bronce). 'sub': segunda
       línea, pequeña, bajo el valor. Puesto 0: sin puesto. */
    function filaRank(puesto, u, valor, yo, sub) {
        var n = !puesto ? '<span class="bm-rk-n">-</span>' : puesto <= 3 ? '<i class="bm-rk-n bm-med m' + puesto + '">' + puesto + '</i>' : '<span class="bm-rk-n">' + puesto + '.</span>';
        return '<div class="bm-rk' + (yo ? ' yo' : '') + '">' + n + avatar(u) +
            '<span class="bm-rk-nom">' + esc(u.nombre) + '</span><span class="bm-rk-v">' + esc(valor) + (sub ? '<small>' + esc(sub) + '</small>' : '') + '</span></div>';
    }

    /* ── Menú ── */
    var diaInfo = null;    /* respuesta de bm-dia */

    function abrirMenu() {
        JG.show('jg-bm');
        pararReloj();
        pararCuenta();
        pararRankDia();
        $('bm-dia-info').textContent = 'Cargando…';
        $('bm-inf-box').innerHTML = '';
        JG.api('bm-dia').then(function (r) {
            if (!r || !r.ok) { $('bm-dia-info').textContent = 'No se ha podido cargar'; return; }
            $('bm-date').textContent = JG.fecha(r.dia);
            diaInfo = r;
            pintaDia();
            estadoPortada(r);
        }).catch(function () { $('bm-dia-info').textContent = 'Sin conexión'; });
        Promise.all([JG.api('bm-inf'), JG.api('bm-rank-inf')]).then(function (rs) {
            if (rs[0] && rs[0].ok) pintaInf(rs[0].infinito, rs[1] && rs[1].ok ? rs[1] : null);
        });
    }

    /* Tablero del día: la cuadrícula tapada si no se ha jugado, o como se
       dejó. */
    function pintaDia() {
        var r = diaInfo, p = r.partida, btn = $('bm-dia-jugar'), info = $('bm-dia-info'), est = $('bm-dia-estado');
        $('bm-dia-nombre').textContent = r.nombre;
        btn.disabled = false;
        if (!p) { est.textContent = 'Sin jugar'; info.textContent = ''; btn.textContent = 'Jugar'; }
        else if (p.estado === 'jugando') { est.textContent = 'A medias'; info.textContent = 'Lo has dejado a medias (' + pct(p.pct) + ').'; btn.textContent = 'Continuar'; }
        else {
            est.textContent = 'Hecho';
            info.textContent = (p.estado === 'ganada' ? 'Despejado en ' + tiempo(p.ms, true) : '¡Mina! · ' + pct(p.pct)) +
                (r.puesto ? ' · vas ' + r.puesto + '.º' : '') + ' · +' + p.puntos + ' puntos';
            btn.textContent = 'Ver';
        }
        pintaPrevia(r.w, r.h, p ? p.vista : null);
        /* Casillas tipo barra de estado: tamaño, minas y puntos. */
        $('bm-dia-campos').innerHTML =
            '<div class="bm-campo"><small>Tamaño</small><b>' + r.w + '×' + r.h + '</b></div>' +
            '<div class="bm-campo"><small>Minas</small><b>' + r.m + '</b></div>' +
            '<div class="bm-campo"><small>Puntos</small><b>' + r.base + '</b>' + JG.PT + '</div>';
    }

    function pintaPrevia(w, h, vista) {
        var b = $('bm-dia-prev');
        var giro = girado(w, h), cols = giro ? h : w;
        /* El hueco de la izquierda: lo que deja la columna de datos (~300).
           En el móvil, todo el ancho de la sección. */
        var ancho = MOVIL ? $('bm-dia-prev').parentNode.clientWidth - 12 : $('jg-bm').clientWidth - 340;
        /* Hasta 16 px: cabe con el Infinito y el Libre debajo. */
        var cs = Math.max(8, Math.min(16, Math.floor(ancho / cols)));
        b.style.setProperty('--cs', cs + 'px');
        b.style.gridTemplateColumns = 'repeat(' + cols + ', ' + cs + 'px)';
        var html = '';
        orden(w, h).forEach(function (i) {
            html += '<i class="' + claseCelda(vista ? vista[i] : '.') + '">' + (vista && /[1-8]/.test(vista[i]) ? vista[i] : '') + '</i>';
        });
        b.innerHTML = html;
    }
    /* Móvil: los tableros más anchos que altos, girados 90° a la derecha. */
    function girado(w, h) { return MOVIL && w > h; }
    /* Índice de verdad de cada casilla en el orden en que se pinta. */
    function orden(w, h) {
        var out = [], n = w * h;
        if (!girado(w, h)) { for (var i = 0; i < n; i++) out.push(i); return out; }
        /* Pintada en la fila x y la columna h-1-y (giro a la derecha). */
        for (var x = 0; x < w; x++) for (var c = 0; c < h; c++) out.push((h - 1 - c) * w + x);
        return out;
    }

    function pintaInf(inf, rank) {
        var box = $('bm-inf-box');
        var s = inf.siguiente;
        var yo = rank && rank.yo;
        var html = '<div class="bm-yo">' + avatar(yo || { nombre: '?' }) +
            '<div>Tu récord<br><span class="bm-contador">' + (inf.mejor ? '<b>' + inf.mejor + '</b>' + (inf.mejor === 1 ? 'ronda' : 'rondas') : '<b>0</b>rondas') + '</span></div></div>';
        html += '<div class="bm-inf-line">';
        if (inf.estado === 'jugando') html += 'Tienes una partida en la ronda ' + inf.ronda + ' (has ganado ' + inf.pendientes + ' puntos).';
        else if (inf.estado === 'superada') html += 'Has superado la ronda ' + inf.ronda + ' y has ganado <b>' + inf.pendientes + '</b> puntos.';
        html += '</div>';
        box.innerHTML = html;
        var btns = document.createElement('div');
        btns.className = 'bm-btns';
        if (inf.estado === 'jugando') btns.appendChild(boton('Seguir jugando', function () { jugarInf(inf); }));
        else if (inf.estado === 'superada') btns.appendChild(boton('Seguir: ronda ' + s.ronda + ' (' + s.w + '×' + s.h + ', ' + s.seg + ' s)', infContinuar));
        else btns.appendChild(boton('Empezar', function () { infEmpezar(); }));
        box.appendChild(btns);
        /* Los 5 mejores récords. */
        var top = $('bm-inf-top');
        var lista = rank ? rank.lista.slice(0, 5) : [];
        top.innerHTML = lista.length
            ? lista.map(function (u, k) { return filaRank(k + 1, u, 'ronda ' + u.valor, u.yo); }).join('')
            : '<div class="bm-rank-vacio">Nadie tiene récord todavía.</div>';
    }

    function boton(txt, fn) {
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = txt;
        b.addEventListener('click', fn);
        return b;
    }

    function estadoPortada(r) {
        $('jg-bm-state').textContent = !r.partida ? 'Sin jugar hoy' : r.partida.estado === 'jugando' ? 'A medias' : 'Hoy: hecho';
    }

    /* ── Ranking de la derecha al jugar ── */
    var rankDiaTimer = null;
    var rankInf = null;    /* bm-rank-inf: récords de todos */

    function pararRankDia() { if (rankDiaTimer) clearInterval(rankDiaTimer); rankDiaTimer = null; }

    /* Del día: todos, por % despejado y luego tiempo; los que siguen
       jugando salen "A medias" (se refresca cada 15 s). */
    function rankDia() {
        $('bmj-rank-tit').textContent = 'Clasificación de hoy';
        var cargar = function () {
            JG.api('bm-rank-dia').then(function (r) {
                if (!r || !r.ok) return;
                $('bmj-rank').innerHTML = r.lista.length
                    ? r.lista.map(function (u, k) { return filaRank(k + 1, u, pct(u.pct), u.yo, u.estado === 'jugando' ? 'A medias' : tiempo(u.ms, true)); }).join('')
                    : '<div class="bm-rank-vacio">Nadie ha destapado nada todavía.</div>';
            }).catch(function () {});
        };
        pararRankDia();
        cargar();
        rankDiaTimer = setInterval(cargar, 15000);
        return cargar;
    }

    /* Infinito: todos con su récord y, además, tú con las rondas que llevas
       en ESTA partida; los 3 primeros y luego 5 a tu alrededor (2 por
       encima, tú, 2 por debajo). A igualdad, tú debajo: no has superado a
       nadie hasta pasar su ronda.
       Tu récord sale siempre, aunque quede lejos, hasta que lo superas
       (inf.batido): entonces se quita y queda solo la partida, que ya es el
       récord. Mientras salen los dos, la partida va sin puesto (el tuyo es
       el del récord) para no correr el de los demás. */
    function pintaRankInf() {
        if (!rankInf || !juego || juego.modo !== 'inf') return;
        var p = juego.datos;
        var llevo = p.estado === 'ganada' ? p.ronda : p.ronda - 1;
        var yo = rankInf.yo || { nombre: 'Tú' };
        var inf = juego.inf || {};
        var conRecord = inf.mejor > 0 && !inf.batido;
        var lista = rankInf.lista.filter(function (u) { return !u.yo || conRecord; });
        var k = 0;
        while (k < lista.length && lista[k].valor >= llevo) k++;
        lista.splice(k, 0, Object.assign({}, yo, { valor: llevo, yo: true }));
        var fila = function (i) {
            var u = lista[i];
            if (i === k) return filaRank(conRecord ? 0 : i + 1, u, 'ronda ' + u.valor, true, p.estado === 'jugando' ? 'Jugando la ' + p.ronda : 'Esta partida');
            return filaRank(conRecord && i > k ? i : i + 1, u, 'ronda ' + u.valor, u.yo, u.yo ? 'Tu récord' : '');
        };
        var ini = k < 3 ? 3 : Math.max(3, k - 2);
        var fin = Math.min(lista.length, ini + 5);
        ini = Math.max(3, fin - 5);
        var html = '', antes = -1;
        lista.forEach(function (u, i) {
            if (i >= 3 && (i < ini || i >= fin) && !(u.yo && i !== k)) return;
            if (i > antes + 1) html += '<div class="bm-rk-sep">⋯</div>';
            html += fila(i);
            antes = i;
        });
        $('bmj-rank-tit').textContent = 'Ranking del infinito';
        $('bmj-rank').innerHTML = html;
    }

    /* ── Tablero ── */
    /* Lo que cabe en la zona del tablero (a la izquierda del ranking),
       dejando sitio para los contadores y el panel del final. */
    function tamCasilla(w, h) {
        var v = $('bmj-main');
        /* Móvil: todo el ancho y casillas grandes para el dedo; el alto
           no limita (la vista se desliza). */
        if (MOVIL) return Math.max(18, Math.min(36, Math.floor((v.clientWidth - 10) / w)));
        var anchoLibre = v.clientWidth - 8;
        var altoLibre = v.clientHeight - 150;
        return Math.max(14, Math.min(26, Math.floor(anchoLibre / w), Math.floor(altoLibre / h)));
    }

    function montarTablero() {
        var b = $('bmj-board');
        b.innerHTML = '';
        var cols = girado(juego.w, juego.h) ? juego.h : juego.w;
        /* El tamaño que cabe; el zoom lo multiplica (medir()). */
        juego.cols = cols;
        juego.base = tamCasilla(cols, girado(juego.w, juego.h) ? juego.w : juego.h);
        medir();
        b.parentNode.scrollLeft = 0;
        b.parentNode.scrollTop = 0;
        /* juego.els[i] = la casilla de verdad i (girada, en otro sitio). */
        juego.els = [];
        orden(juego.w, juego.h).forEach(function (i) {
            var c = document.createElement('i');
            c.dataset.i = i;
            b.appendChild(c);
            juego.els[i] = c;
        });
        pintar();
    }

    /* ── Zoom ── */
    var ZOOM_MIN = 0.5, ZOOM_MAX = 3, ZOOM_PASO = 0.25, ZOOM_CLAVE = 'melonBuscaminasZoom';
    var zoom = 1;
    try { var zGuardado = parseFloat(localStorage.getItem(ZOOM_CLAVE)); if (zGuardado >= ZOOM_MIN && zGuardado <= ZOOM_MAX) zoom = zGuardado; } catch (_) {}

    function pintaZoom() {
        Array.prototype.forEach.call(document.querySelectorAll('.bm-zoom-v'), function (el) { el.textContent = Math.round(zoom * 100) + '%'; });
    }
    /* Casillas = tamaño que cabe × zoom. Los contadores, del ancho del
       tablero (con su borde) mientras quepa en su zona. */
    function medir() {
        var b = $('bmj-board');
        var cs = Math.max(8, Math.round(juego.base * zoom));
        b.style.setProperty('--cs', cs + 'px');
        b.style.gridTemplateColumns = 'repeat(' + juego.cols + ', ' + cs + 'px)';
        document.querySelector('#bmj-main .bm-bar').style.width = Math.min(juego.cols * cs + 6, $('bmj-main').clientWidth) + 'px';
        pintaZoom();
    }
    /* Cambia el zoom dejando quieto el punto (px, py) de la pantalla (el
       ratón o el centro de los dedos); sin punto, el centro de lo que se
       ve del tablero. */
    function ponerZoom(z, px, py) {
        zoom = Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, z));
        try { localStorage.setItem(ZOOM_CLAVE, String(Math.round(zoom * 1000) / 1000)); } catch (_) {}
        if (!juego || !juego.base) { pintaZoom(); return; }
        var b = $('bmj-board'), wrap = b.parentNode, r = b.getBoundingClientRect();
        if (px == null) {
            var wr = wrap.getBoundingClientRect();
            px = (Math.max(wr.left, 0) + Math.min(wr.right, innerWidth)) / 2;
            py = (Math.max(wr.top, 0) + Math.min(wr.bottom, innerHeight)) / 2;
        }
        var fx = Math.min(1, Math.max(0, (px - r.left) / r.width));
        var fy = Math.min(1, Math.max(0, (py - r.top) / r.height));
        medir();
        r = b.getBoundingClientRect();
        wrap.scrollLeft += r.left + fx * r.width - px;
        wrap.scrollTop += r.top + fy * r.height - py;
        /* En el móvil lo que se desliza en vertical es la vista entera. */
        if (MOVIL) {
            r = b.getBoundingClientRect();
            $('jg-bm-juego').scrollTop += r.top + fy * r.height - py;
        }
    }
    /* Botones: al siguiente múltiplo de 25 %. */
    function pasoZoom(dir) {
        var n = dir > 0 ? Math.floor(zoom / ZOOM_PASO + 1e-6) + 1 : Math.ceil(zoom / ZOOM_PASO - 1e-6) - 1;
        ponerZoom(n * ZOOM_PASO);
    }

    function claseCelda(ch) {
        if (ch === '.') return 'bm-c t';
        if (ch === 'F') return 'bm-c t bm-flag';
        if (ch === 'M') return 'bm-c a bm-mina';
        if (ch === 'X') return 'bm-c a x bm-mina';
        if (ch === 'W') return 'bm-c a bm-mal';
        return 'bm-c a n' + ch;
    }

    function pintar() {
        var celdas = juego.els || $('bmj-board').children;
        var v = juego.vista;
        for (var i = 0; i < celdas.length; i++) {
            var ch = v[i], c = celdas[i], cls = claseCelda(ch);
            c.textContent = /[1-8]/.test(ch) ? ch : '';
            if (juego.pulsada === i && ch === '.') cls += ' p';
            c.className = cls;
        }
        $('bmj-minas').textContent = String(juego.minas - contar(v, 'F'));
    }

    /* Clics: izquierdo destapa (o, sobre un número, abre las vecinas si
       tiene sus banderas); derecho pone o quita bandera. */
    var modoBandera = false;   /* móvil: botón 🚩 */
    function enClic(e, derecho) {
        var c = e.target.closest('.bm-c');
        if (!c || !juego || juego.estado !== 'jugando') return;
        e.preventDefault();
        var i = +c.dataset.i, ch = juego.vista[i];
        /* Con el modo bandera, tocar un número sigue abriendo alrededor. */
        if (!derecho && modoBandera && (ch === '.' || ch === 'F')) derecho = true;
        if (derecho) {
            if (ch !== '.' && ch !== 'F') return;
            /* Al momento en pantalla; el servidor lo confirma detrás. */
            juego.vista = juego.vista.substring(0, i) + (ch === 'F' ? '.' : 'F') + juego.vista.substring(i + 1);
            pintar();
            accion('bandera', i);
        } else if (ch === '.') {
            juego.pulsada = i;
            pintar();
            accion('abrir', i);
        } else if (/[1-8]/.test(ch)) {
            accion('acorde', i);
        }
    }

    function accion(tipo, i) {
        if (juego.modo === 'libre') { libreAccion(tipo, i); return; }
        var id = juego.id;
        cola = cola.then(function () {
            return JG.api('bm-jugar', { id: id, tipo: tipo, celda: i }).then(function (r) {
                if (!juego || juego.id !== id) return;
                if (!r || !r.ok) return;
                recibir(r);
            }).catch(function () {});
        });
    }

    /* Respuesta del servidor (bm-jugar, bm-dia-abrir…). */
    function recibir(r) {
        var p = r.partida;
        juego = Object.assign(juego || {}, {
            modo: p.modo, id: p.id, w: p.w, h: p.h, minas: p.minas, vista: p.vista, estado: p.estado,
            pulsada: null, ms: p.ms, recibido: performance.now(), datos: p
        });
        if (r.infinito) juego.inf = r.infinito;
        pintar();
        if (juego.modo === 'inf') pintaRankInf();
        if (juego.modo === 'dia' && juego.estado !== 'jugando' && juego.rankCargar) juego.rankCargar();
        if (juego.estado === 'jugando') arrancarReloj(); else { pararReloj(); pintaReloj(); }
        /* Al acabar (o al abrir una ya acabada), el panel de abajo. */
        if (juego.estado !== 'jugando' && !$('bmj-end').classList.contains('on')) pintaFinal(r);
    }

    /* ── Reloj: del día y libre cuentan hacia arriba; infinito, la cuenta
       atrás de la ronda (al llegar a 0 se pregunta al servidor). ── */
    function arrancarReloj() {
        pararReloj();
        pintaReloj();
        reloj = setInterval(pintaReloj, 200);
    }
    function pararReloj() { if (reloj) clearInterval(reloj); reloj = null; }
    function pintaReloj() {
        if (!juego) return;
        var el = $('bmj-tiempo');
        var corre = juego.estado === 'jugando' ? performance.now() - juego.recibido : 0;
        if (juego.modo === 'inf') {
            var queda = (juego.estado === 'jugando' ? juego.datos.restante_ms - corre : juego.datos.restante_ms);
            el.textContent = tiempo(Math.ceil(Math.max(0, queda) / 1000) * 1000);
            el.classList.toggle('urge', queda < 20000);
            if (juego.estado === 'jugando' && queda <= 0 && !juego.preguntado) {
                juego.preguntado = true;
                JG.api('bm-inf').then(function (r) {
                    if (r && r.ok && r.infinito.partida && r.infinito.partida.id === juego.id) recibir({ partida: r.infinito.partida, infinito: r.infinito });
                });
            }
        } else if (juego.modo === 'libre') {
            el.classList.remove('urge');
            el.textContent = tiempo(juego.inicio ? (juego.fin || Date.now()) - juego.inicio : 0);
        } else {
            el.classList.remove('urge');
            el.textContent = tiempo(juego.ms + corre);
        }
    }

    function abrirJuego(titulo, sub, nueva, conRanking) {
        pararRankDia();
        pararCuenta();
        $('bmj-side').style.display = conRanking ? '' : 'none';
        $('bmj-rank').innerHTML = '';
        JG.show('jg-bm-juego');
        $('bmj-title').textContent = titulo;
        $('bmj-sub').textContent = sub || '';
        $('bmj-nueva').style.display = nueva ? '' : 'none';
        $('bmj-end').classList.remove('on');
        $('bmj-end').innerHTML = '';
        $('bmj-info').textContent = '';
    }

    /* ── Final de partida ── */
    function pintaFinal(r) {
        var e = $('bmj-end'), p = juego.datos, html = '';
        e.innerHTML = '';
        if (juego.modo === 'dia') {
            html = (juego.estado === 'ganada' ? '<b>¡Despejado en ' + tiempo(p.ms, true) + '!</b>' : '<b>¡Mina!</b> Has despejado el ' + pct(p.pct)) +
                '<br>+' + p.puntos + ' ' + JG.PT + ' puntos de Autismo' +
                '<br>Los 3 primeros de hoy se llevan +100, +50 y +25 al acabar el día.';
            e.innerHTML = html;
        } else if (juego.modo === 'inf') {
            var inf = juego.inf || r.infinito;
            if (juego.estado === 'ganada' && inf) {
                var s = inf.siguiente;
                $('bmj-info').textContent = 'Ganado: ' + inf.pendientes;
                e.innerHTML = '<b>¡Ronda ' + p.ronda + ' superada!</b> +' + p.puntosRonda + ' ' + JG.PT +
                    '<br>Siguiente: ronda ' + s.ronda + ' (' + s.w + '×' + s.h + ', ' + s.seg + ' s)' +
                    '<br>Continuarás automáticamente en <b class="bm-cuenta">' + ESPERA_RONDA + '</b> s';
                /* Salir = al menú: la partida queda "superada" y desde allí
                   se sigue con "Seguir: ronda N". Lo ganado ya está cobrado. */
                var bs = document.createElement('div');
                bs.className = 'bm-btns';
                bs.appendChild(boton('Salir', function () { pararCuenta(); juego = null; abrirMenu(); }));
                bs.appendChild(boton('Continuar', function () { pararCuenta(); infContinuar(); }));
                e.appendChild(bs);
                /* Sigue sola, si no se ha ido de la partida mientras. */
                var id = juego.id, quedan = ESPERA_RONDA, num = e.querySelector('.bm-cuenta');
                pararCuenta();
                cuentaRonda = setInterval(function () {
                    if (!juego || juego.id !== id || !num.isConnected) { pararCuenta(); return; }
                    quedan--;
                    num.textContent = quedan;
                    if (quedan <= 0) { pararCuenta(); infContinuar(); }
                }, 1000);
            } else if (juego.estado === 'perdida') {
                var como = contar(juego.vista, 'X') ? '¡Mina!' : '¡Se acabó el tiempo!';
                e.innerHTML = '<b>' + como + '</b><br>' + (inf && inf.pendientes ? 'Has ganado ' + inf.pendientes + ' ' + JG.PT + ' puntos en esta partida.' : 'No has pasado ninguna ronda.') +
                    (inf ? '<br>Récord: ronda ' + inf.mejor : '');
                var b2 = document.createElement('div');
                b2.className = 'bm-btns';
                b2.appendChild(boton('Volver a empezar', infEmpezar));
                e.appendChild(b2);
            }
        } else {
            e.innerHTML = juego.estado === 'ganada'
                ? '<b>¡Despejado en ' + tiempo(juego.fin - juego.inicio, true) + '!</b>'
                : '<b>¡Mina!</b>';
            var b3 = document.createElement('div');
            b3.className = 'bm-btns';
            b3.appendChild(boton('Otra', function () { jugarLibre(juego.nivel); }));
            e.appendChild(b3);
        }
        e.classList.add('on');
    }

    /* ── Del día ── */
    function abrirDia() {
        var n = diaInfo;
        juego = null;
        abrirJuego(n.nombre + ' del día', n.w + '×' + n.h + ', ' + n.m + ' minas', false, true);
        $('bmj-board').innerHTML = '';
        var cargarRank = rankDia();
        JG.api('bm-dia-abrir', {}).then(function (r) {
            if (!r || !r.ok) { $('bmj-info').textContent = (r && r.error) || 'No se ha podido abrir'; return; }
            juego = { rankCargar: cargarRank };
            recibir(r);
            montarTablero();
        });
    }

    /* ── Infinito ── */
    function jugarInf(inf) {
        if (!inf.partida) return;
        juego = null;
        var p = inf.partida;
        abrirJuego('Infinito · Ronda ' + p.ronda, p.w + '×' + p.h + ', ' + p.minas + ' minas · ' + p.puntosRonda + (p.puntosRonda === 1 ? ' punto' : ' puntos'), false, true);
        $('bmj-info').textContent = 'Ganado: ' + inf.pendientes;
        recibir({ partida: p, infinito: inf });
        montarTablero();
        /* Récords de los demás: se piden al empezar cada ronda. */
        JG.api('bm-rank-inf').then(function (r) { if (r && r.ok) { rankInf = r; pintaRankInf(); } }).catch(function () {});
    }
    function infEmpezar() { infPedir('bm-inf-empezar'); }
    function infContinuar() { infPedir('bm-inf-continuar'); }
    function infPedir(accion) {
        $('bmj-end').innerHTML = 'Preparando el tablero…';
        JG.api(accion, {}).then(function (r) {
            if (!r || !r.ok) { $('bmj-end').textContent = (r && r.error) || 'No se ha podido'; $('bmj-end').classList.add('on'); return; }
            jugarInf(r.infinito);
        }).catch(function () { $('bmj-end').textContent = 'Sin conexión'; $('bmj-end').classList.add('on'); });
    }

    /* ── Libre (todo aquí) ── */
    function jugarLibre(nivel) {
        var n = NIVELES[nivel];
        abrirJuego('Libre · ' + n.nombre, n.w + '×' + n.h + ', ' + n.m + ' minas · sin puntos', true, false);
        juego = {
            modo: 'libre', nivel: nivel, w: n.w, h: n.h, minas: n.m, estado: 'jugando',
            vista: new Array(n.w * n.h + 1).join('.'), mapa: null, inicio: 0, fin: 0
        };
        montarTablero();
        arrancarReloj();
    }

    function libreGenerar(primera) {
        var w = juego.w, h = juego.h, n = w * h;
        var prohibidas = {}; prohibidas[primera] = 1;
        vecinas(primera, w, h).forEach(function (v) { prohibidas[v] = 1; });
        var libres = [];
        for (var i = 0; i < n; i++) if (!prohibidas[i]) libres.push(i);
        for (var k = libres.length - 1; k > 0; k--) { var j = Math.floor(Math.random() * (k + 1)); var t = libres[k]; libres[k] = libres[j]; libres[j] = t; }
        var mina = new Array(n).fill(false);
        libres.slice(0, juego.minas).forEach(function (i) { mina[i] = true; });
        juego.mapa = mina.map(function (m, i) {
            if (m) return -1;
            return vecinas(i, w, h).filter(function (v) { return mina[v]; }).length;
        });
        juego.inicio = Date.now();
    }

    function libreAccion(tipo, i) {
        var w = juego.w, h = juego.h, v = juego.vista.split('');
        if (tipo === 'bandera') return;   /* ya pintada en enClic */
        if (!juego.mapa) libreGenerar(i);
        var abrir = [];
        if (tipo === 'abrir') abrir = [i];
        else if (tipo === 'acorde') {
            var vec = vecinas(i, w, h);
            var f = vec.filter(function (x) { return v[x] === 'F'; }).length;
            if (f === juego.mapa[i]) abrir = vec.filter(function (x) { return v[x] === '.'; });
        }
        var boom = -1;
        abrir.forEach(function (c) {
            if (boom >= 0) return;
            if (juego.mapa[c] < 0) { boom = c; return; }
            var pila = [c];
            while (pila.length) {
                var x = pila.pop();
                if (v[x] !== '.' && v[x] !== 'F') continue;
                v[x] = String(juego.mapa[x]);
                if (juego.mapa[x] === 0) vecinas(x, w, h).forEach(function (y) { if (v[y] === '.' || v[y] === 'F') pila.push(y); });
            }
        });
        juego.pulsada = null;
        if (boom >= 0) {
            for (var k = 0; k < v.length; k++) {
                var m = juego.mapa[k] < 0;
                if (k === boom) v[k] = 'X';
                else if (m && v[k] === '.') v[k] = 'M';
                else if (!m && v[k] === 'F') v[k] = 'W';
            }
            juego.estado = 'perdida';
        } else {
            var tapadas = v.filter(function (c) { return c === '.' || c === 'F'; }).length;
            if (tapadas === juego.minas) {
                for (var q = 0; q < v.length; q++) if (v[q] === '.') v[q] = 'F';
                juego.estado = 'ganada';
            }
        }
        juego.vista = v.join('');
        if (juego.estado !== 'jugando') { juego.fin = Date.now(); pararReloj(); pintaReloj(); }
        pintar();
        if (juego.estado !== 'jugando') pintaFinal({});
    }

    /* Tema oscuro: si el fondo de ventana del tema es oscuro, los
       números van con colores más claros (clase jg-oscuro, juegos.php). */
    function revisarOscuro() {
        var c = getComputedStyle(document.body).getPropertyValue('--win-bg').trim();
        var m = /^#?([0-9a-f]{6}|[0-9a-f]{3})$/i.exec(c), r, g, b;
        if (m) {
            var h = m[1].length === 3 ? m[1].replace(/./g, '$&$&') : m[1];
            r = parseInt(h.substr(0, 2), 16); g = parseInt(h.substr(2, 2), 16); b = parseInt(h.substr(4, 2), 16);
        } else {
            var rgb = /(\d+)\D+(\d+)\D+(\d+)/.exec(getComputedStyle(document.body).backgroundColor) || [0, 192, 192, 192];
            r = +rgb[1]; g = +rgb[2]; b = +rgb[3];
        }
        document.body.classList.toggle('jg-oscuro', (0.299 * r + 0.587 * g + 0.114 * b) < 110);
    }
    revisarOscuro();
    /* Al cambiar de tema en vivo (desktop-base.php cambia la clase). */
    new MutationObserver(revisarOscuro).observe(document.body, { attributes: true, attributeFilter: ['class', 'style'] });

    /* ── Eventos ── */
    var board = $('bmj-board');
    var largoHecho = false;    /* el clic que llega al soltar tras mantener */
    var finPellizco = 0;       /* móvil: el toque que suelta un pellizco no cuenta */
    board.addEventListener('click', function (e) {
        if (largoHecho) { largoHecho = false; e.preventDefault(); return; }
        if (Date.now() - finPellizco < 400) { e.preventDefault(); return; }
        enClic(e, false);
    });
    board.addEventListener('contextmenu', function (e) {
        /* En el móvil, el mantener pulsado lo lleva el temporizador de abajo. */
        if (MOVIL) { e.preventDefault(); return; }
        enClic(e, true);
    });
    if (MOVIL) {
        /* Mantener pulsada una casilla (450 ms) = bandera; si el dedo se
           mueve (deslizar el tablero), nada. */
        var largo = null, desde = null;
        var cancelar = function () { if (largo) clearTimeout(largo); largo = null; };
        board.addEventListener('pointerdown', function (e) {
            var c = e.target.closest('.bm-c');
            if (!c) return;
            largoHecho = false;
            desde = { x: e.clientX, y: e.clientY };
            cancelar();
            largo = setTimeout(function () {
                largo = null;
                largoHecho = true;
                enClic({ target: c, preventDefault: function () {} }, true);
                if (navigator.vibrate) try { navigator.vibrate(20); } catch (_) {}
            }, 450);
        });
        board.addEventListener('pointermove', function (e) {
            if (largo && desde && Math.abs(e.clientX - desde.x) + Math.abs(e.clientY - desde.y) > 10) cancelar();
        });
        board.addEventListener('pointerup', cancelar);
        board.addEventListener('pointercancel', cancelar);
        /* Pellizcar con dos dedos = zoom (el del navegador está quitado con
           touch-action en el CSS del móvil). Ni bandera ni destapar. */
        var pinza = null;
        var distancia = function (t) { return Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY) || 1; };
        var wrapTablero = board.parentNode;
        wrapTablero.addEventListener('touchstart', function (e) {
            if (e.touches.length !== 2) return;
            cancelar();
            pinza = { d: distancia(e.touches), z: zoom };
        }, { passive: true });
        wrapTablero.addEventListener('touchmove', function (e) {
            if (!pinza || e.touches.length !== 2) return;
            e.preventDefault();
            var t = e.touches;
            ponerZoom(pinza.z * distancia(t) / pinza.d, (t[0].clientX + t[1].clientX) / 2, (t[0].clientY + t[1].clientY) / 2);
        }, { passive: false });
        var soltar = function (e) {
            if (!pinza || e.touches.length >= 2) return;
            pinza = null;
            finPellizco = Date.now();
        };
        wrapTablero.addEventListener('touchend', soltar);
        wrapTablero.addEventListener('touchcancel', soltar);
        /* Botón de modo: ⛏ destapar / 🚩 bandera. */
        Array.prototype.forEach.call(document.querySelectorAll('.bm-modo [data-m]'), function (b) {
            b.addEventListener('click', function () {
                modoBandera = b.dataset.m === '1';
                Array.prototype.forEach.call(document.querySelectorAll('.bm-modo [data-m]'), function (x) {
                    x.classList.toggle('on', x === b);
                    x.setAttribute('aria-pressed', x === b ? 'true' : 'false');
                });
            });
        });
    }
    /* Zoom: botones − / + y, en el PC, Ctrl + rueda sobre el tablero
       (también el pellizco del panel táctil, que llega así). */
    Array.prototype.forEach.call(document.querySelectorAll('.bm-zoom [data-z]'), function (b) {
        b.addEventListener('click', function () { pasoZoom(+b.dataset.z); });
    });
    pintaZoom();
    board.parentNode.addEventListener('wheel', function (e) {
        if (!e.ctrlKey) return;
        e.preventDefault();
        ponerZoom(zoom * Math.exp(-e.deltaY * 0.0015), e.clientX, e.clientY);
    }, { passive: false });
    $('jg-open-bm').addEventListener('click', abrirMenu);
    $('jg-open-bm').addEventListener('keydown', function (e) { if (e.key === 'Enter') abrirMenu(); });
    $('bm-back').addEventListener('click', function () { JG.show('jg-home'); });
    $('bmj-back').addEventListener('click', function () {
        juego = null; abrirMenu();
    });
    $('bm-dia-jugar').addEventListener('click', function () { if (diaInfo) abrirDia(); });
    $('bmj-nueva').addEventListener('click', function () { if (juego && juego.modo === 'libre') jugarLibre(juego.nivel); });
    $('bm-libre-jugar').addEventListener('click', function () { jugarLibre(+$('bm-libre-nivel').value); });
    $('bm-help').addEventListener('click', function () { $('bm-modal').classList.add('on'); });
    $('bm-modal-x').addEventListener('click', function () { $('bm-modal').classList.remove('on'); });
    $('bm-modal-ok').addEventListener('click', function () { $('bm-modal').classList.remove('on'); });

    /* Rótulo de la portada (sin jugar / a medias / hecho). */
    JG.api('bm-dia').then(function (r) { if (r && r.ok) estadoPortada(r); }).catch(function () {});
})();
