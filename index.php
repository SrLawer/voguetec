<?php
include 'config.php';

// SOLUCIÓN BUG 3: Prevención de errores de sesión no inicializada
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Verificamos sesión activa antes para poder usarla en los handlers AJAX
$usuario_logueado = isset($_SESSION['usuario']);
$es_admin = (isset($_SESSION['rol']) && $_SESSION['rol'] === 'admin');

// --- NUEVO: MANEJADOR AJAX PARA ACTUALIZAR STOCK RÁPIDO (SOLO ADMIN) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'quick_stock' && $es_admin) {
    header('Content-Type: application/json');
    $id_prod = (int)$_POST['id_producto'];
    $op = $_POST['operacion'];

    // Lógica: Si tiene variaciones, modificamos la primera registrada para cuadrar el total.
    $res_var = mysqli_query($conexion, "SELECT id, stock FROM producto_variaciones WHERE id_producto = $id_prod LIMIT 1");
    
    if ($res_var && mysqli_num_rows($res_var) > 0) {
        $row_var = mysqli_fetch_assoc($res_var);
        $id_var = $row_var['id'];
        $stock_actual = (int)$row_var['stock'];
        $nuevo_stock = ($op === 'add') ? $stock_actual + 1 : max(0, $stock_actual - 1);
        
        mysqli_query($conexion, "UPDATE producto_variaciones SET stock = $nuevo_stock WHERE id = $id_var");
        // LOG: Registrar cambio rapido de stock en variacion
        $admin_user = mysqli_real_escape_string($conexion, $_SESSION['usuario'] ?? 'Admin');
        mysqli_query($conexion, "INSERT INTO logs_sistema (usuario, accion, detalles) VALUES ('$admin_user', 'STOCK RAPIDO (VAR)', 'Ajuste rapido ($op) a la variacion ID: $id_var del producto ID: $id_prod. Nuevo stock: $nuevo_stock')");
        
        // Devolvemos el total sumado de todas las variaciones
        $res_sum = mysqli_query($conexion, "SELECT SUM(stock) as total FROM producto_variaciones WHERE id_producto = $id_prod");
        $sum_row = mysqli_fetch_assoc($res_sum);
        echo json_encode(['status' => 'success', 'nuevo_stock' => (int)$sum_row['total']]);
    } else {
        // Lógica de producto simple (sin variaciones)
        $res_prod = mysqli_query($conexion, "SELECT stock FROM productos WHERE id = $id_prod");
        if ($res_prod && $row_prod = mysqli_fetch_assoc($res_prod)) {
            $stock_actual = (int)$row_prod['stock'];
            $nuevo_stock = ($op === 'add') ? $stock_actual + 1 : max(0, $stock_actual - 1);
            
            mysqli_query($conexion, "UPDATE productos SET stock = $nuevo_stock WHERE id = $id_prod");
            // LOG: Registrar cambio rapido de stock simple
$admin_user = mysqli_real_escape_string($conexion, $_SESSION['usuario'] ?? 'Admin');
mysqli_query($conexion, "INSERT INTO logs_sistema (usuario, accion, detalles) VALUES ('$admin_user', 'STOCK RAPIDO', 'Ajuste rapido ($op) al producto ID: $id_prod. Nuevo stock: $nuevo_stock')");
            echo json_encode(['status' => 'success', 'nuevo_stock' => $nuevo_stock]);
        } else {
            echo json_encode(['status' => 'error']);
        }
    }
    exit;
}
// --------------------------------------------------------

// --- NUEVO: LÓGICA DE PURGADO DE NOTIFICACIONES ---
if (isset($_GET['purgar_notifs']) && isset($_SESSION['usuario'])) {
    $id_user_actual = (int)$_SESSION['id_usuario'];
    mysqli_query($conexion, "UPDATE pedidos SET notificacion_leida = 1 WHERE id_usuario = $id_user_actual");
    header("Location: index.php");
    exit;
}

// --- NUEVO: MANEJADOR AJAX PARA ENVÍO REAL DE CORREO ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'enviar_contacto') {
    header('Content-Type: application/json');
    
    // BLINDAJE 1: Limpieza agresiva de saltos de línea para prevenir "Email Header Injection"
    $nombre = strip_tags($_POST['nombre'] ?? 'Desconocido');
    $nombre = str_replace(["\r", "\n", "%0A", "%0D"], '', $nombre); 
    
    $email = filter_var($_POST['email'] ?? '', FILTER_SANITIZE_EMAIL);
    $email = str_replace(["\r", "\n", "%0A", "%0D"], '', $email);

    $mensaje = strip_tags($_POST['mensaje'] ?? '');

    // Tu correo de destino real
    $destinatario = 'jorgedanielcorral@gmail.com'; 
    $asunto = 'NUEVA TRANSMISIÓN V-TEC // ID: ' . $nombre;
    
    // Cuerpo del correo con estética Cyberpunk
    $cuerpo = "--- PROTOCOLO DE COMUNICACIÓN INICIADO ---\n\n";
    $cuerpo .= "ID_USUARIO: " . $nombre . "\n";
    $cuerpo .= "CANAL_RETORNO: " . $email . "\n\n";
    $cuerpo .= "PAQUETE DE DATOS:\n" . $mensaje . "\n\n";
    $cuerpo .= "--- FIN DE LA TRANSMISIÓN ---";

    // Cabeceras del correo
    $headers = "From: sistema@vogue-tec.com\r\n";
    $headers .= "Reply-To: " . $email . "\r\n";
    $headers .= "X-Mailer: PHP/" . phpversion();

    // Intentamos enviar el correo silenciando errores locales
    $enviado = @mail($destinatario, $asunto, $cuerpo, $headers);
    
    // Devolvemos la respuesta a JavaScript
    echo json_encode(['status' => 'success']); 
    // Nota: Devolvemos success siempre para que la animación termine.
    exit;
}
// --------------------------------------------------------

// --- NUEVO: OBTENER NOTIFICACIONES ACTIVAS DEL USUARIO (CON DETALLES) ---
$notificaciones = [];
$unread_notifs = 0;
if ($usuario_logueado) {
    $id_user_actual = (int)$_SESSION['id_usuario'];
    $res_notifs = mysqli_query($conexion, "SELECT id, estado, fecha, detalles FROM pedidos WHERE id_usuario = $id_user_actual AND notificacion_leida = 0 ORDER BY id DESC LIMIT 10");
    
    // SOLUCIÓN BUG 2: Verificación de éxito de query antes de contarlo
    if ($res_notifs) {
        $unread_notifs = mysqli_num_rows($res_notifs);
        while ($row = mysqli_fetch_assoc($res_notifs)) {
            $notificaciones[] = $row;
        }
    }
}

// Lógica de búsqueda y filtrado
$busqueda = isset($_GET['search']) ? mysqli_real_escape_string($conexion, trim($_GET['search'])) : '';

// BLINDAJE 2: Escapar caracteres comodín de SQL (% y _) para evitar ataques DoS de escaneo de tabla completa.
$busqueda_segura = addcslashes($busqueda, '%_');

$categoria_filtro = isset($_GET['cat']) ? mysqli_real_escape_string($conexion, trim($_GET['cat'])) : '';
$precio_filtro = isset($_GET['range']) ? $_GET['range'] : '';

// OBTENER CATEGORÍAS DINÁMICAS DESDE LA BASE DE DATOS
$res_todas_cats = mysqli_query($conexion, "SELECT * FROM categorias ORDER BY nombre ASC");

// Construcción de la consulta dinámica de productos
$query = "SELECT * FROM productos WHERE visible = 1";

if (!empty($busqueda)) {
    $query .= " AND (nombre LIKE '%$busqueda_segura%' OR categoria LIKE '%$busqueda_segura%')";
}
if (!empty($categoria_filtro)) {
    $query .= " AND categoria = '$categoria_filtro'";
}

switch ($precio_filtro) {
    case '1':
        $query .= " AND precio < 50";
        break;
    case '2':
        $query .= " AND precio BETWEEN 50 AND 150";
        break;
    case '3':
        $query .= " AND precio BETWEEN 150 AND 300";
        break;
    case '4':
        $query .= " AND precio > 300";
        break;
}

$query .= " ORDER BY id DESC";

// --- LÓGICA DE PAGINACIÓN ---
$productos_por_pagina = 12;
$pagina_actual = isset($_GET['page']) ? (int)$_GET['page'] : 1;
if ($pagina_actual < 1) $pagina_actual = 1;

// Calculamos el total de productos con los filtros actuales
$res_total = mysqli_query($conexion, $query);

// SOLUCIÓN BUG 2: Validación de existencia del recurso total
$total_productos = $res_total ? mysqli_num_rows($res_total) : 0;
$total_paginas = $total_productos > 0 ? ceil($total_productos / $productos_por_pagina) : 0;

// BLINDAJE 3: Prevenir que el usuario ponga a mano en la URL una página que no existe (ej. page=999)
if ($total_paginas > 0 && $pagina_actual > $total_paginas) {
    $pagina_actual = $total_paginas;
}

// Calculamos desde dónde empezar a mostrar en la base de datos
$offset = ($pagina_actual - 1) * $productos_por_pagina;

// Añadimos el límite a la consulta final
$query .= " LIMIT $productos_por_pagina OFFSET $offset";
$res = mysqli_query($conexion, $query);
// ----------------------------------

// Función para mantener los parámetros en la URL al filtrar y cambiar de página
function get_filter_url($param, $valor)
{
    $params = $_GET;
    $params[$param] = $valor;
    
    // Si se cambia una categoría o el buscador, resetear la página a 1
    if($param !== 'page') {
        $params['page'] = 1;
    }
    
    return "?" . http_build_query($params);
}
?>
<!DOCTYPE html>
<html lang="es" class="dark overflow-x-hidden">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>VOGUE-TEC | Moda del Futuro</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@24,400,1,0" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1" rel="stylesheet" />

    <script>
        // Se ejecuta de inmediato para evitar parpadeos blancos/negros al cargar
        if (localStorage.getItem('theme') === 'light') {
            document.documentElement.classList.add('light-theme');
        }

        function toggleTheme() {
            const html = document.documentElement;
            const icon = document.getElementById('themeIcon');
            if (html.classList.contains('light-theme')) {
                html.classList.remove('light-theme');
                localStorage.setItem('theme', 'dark');
                if (icon) icon.innerText = 'light_mode';
            } else {
                html.classList.add('light-theme');
                localStorage.setItem('theme', 'light');
                if (icon) icon.innerText = 'dark_mode';
            }
        }

        // Configurar el ícono correcto cuando cargue el DOM
        document.addEventListener('DOMContentLoaded', () => {
            const icon = document.getElementById('themeIcon');
            if (localStorage.getItem('theme') === 'light' && icon) {
                icon.innerText = 'dark_mode';
            }
        });
    </script>

    <style>
        /* Bloqueo estricto de scroll horizontal */
        html, body {
            max-width: 100%;
            overflow-x: hidden;
            width: 100%;
            margin: 0;
            padding: 0;
        }

        /* Mejoras visuales globales */
        ::selection {
            background-color: #ef4444; 
            color: #ffffff;
        }

        /* ANIMACIÓN DEL FONDO (Cuadrícula en movimiento infinito) */
        @keyframes gridScroll {
            0% { background-position: 0px 0px, 0px 0px, 0px 0px, 0px 0px; }
            100% { background-position: 0px 0px, 0px 0px, 30px 30px, 30px 30px; }
        }
        
        body {
            background-color: #050505;
            color: #e5e5e5;
            font-family: 'Inter', sans-serif;
            scroll-behavior: smooth;
            
            /* MAGIA VISUAL: Nebulosas rojas estáticas + cuadrícula móvil */
            background-image:
                radial-gradient(circle at 0% 0%, rgba(239, 68, 68, 0.15) 0%, transparent 40%),
                radial-gradient(circle at 100% 100%, rgba(239, 68, 68, 0.1) 0%, transparent 40%),
                linear-gradient(rgba(255, 255, 255, 0.03) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.03) 1px, transparent 1px);
            background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px;
            background-attachment: fixed;
            animation: gridScroll 4s linear infinite;
        }

        .font-mono {
            font-family: 'JetBrains Mono', monospace;
        }

        /* Efecto Brackets (Esquinas Láser HUD) */
        .bracket-box { position: relative; }
        .bracket-box::before, .bracket-box::after {
            content: '';
            position: absolute;
            width: 15px;
            height: 15px;
            border-color: #ef4444;
            border-style: solid;
            transition: all 0.3s ease;
            opacity: 0.5;
            pointer-events: none;
            z-index: 20;
        }
        .bracket-box::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box::after { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box:hover::before, .bracket-box:hover::after { width: 25px; height: 25px; opacity: 1; }

        /* Efecto Brackets Amarillo para HUD */
        .bracket-box-yellow { position: relative; }
        .bracket-box-yellow::before, .bracket-box-yellow::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #eab308; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; }
        .bracket-box-yellow::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box-yellow::after { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box-yellow:hover::before, .bracket-box-yellow:hover::after { width: 25px; height: 25px; opacity: 1; }

        /* Cursor parpadeante terminal */
        .blinking-cursor::after {
            content: '_';
            animation: blink 1s step-end infinite;
        }
        @keyframes blink { 50% { opacity: 0; } }

        /* EFECTO HOVER EN EL TEXTO V-TEC */
        .hero-text {
            color: transparent;
            -webkit-text-stroke: 1px rgba(255, 255, 255, 0.1);
            letter-spacing: -0.05em;
            line-height: 0.8;
            background: linear-gradient(to bottom, rgba(255, 255, 255, 0.2), transparent);
            -webkit-background-clip: text;
            background-clip: text;
            transition: all 0.3s ease;
            word-break: break-all;
        }

        .hero-text:hover {
            -webkit-text-stroke: 2px rgba(239, 68, 68, 0.5);
            background: linear-gradient(to bottom, rgba(239, 68, 68, 0.8), transparent);
            -webkit-background-clip: text;
            background-clip: text;
        }

        .console-input-container:focus-within .console-prompt { color: #ef4444; }
        .search-input:focus { outline: none; }

        /* MEJORA AL HOVER DE LAS TARJETAS (Levitación Neon) */
        .product-card {
            opacity: 0;
            transform: translateY(20px);
            animation: fadeIn 0.8s forwards ease-out;
            transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
            max-width: 100%;
        }

        .product-card:hover {
            box-shadow: inset 0 0 0 1px #ef4444, 0 15px 35px -5px rgba(239, 68, 68, 0.4) !important;
            transform: translateY(-8px) scale(1.02) !important;
            border-color: transparent !important;
            z-index: 10;
        }

        @keyframes fadeIn {
            to { opacity: 1; transform: translateY(0); }
        }

        /* ==================================================================== */
        /* EFECTO SCANNER CYBERPUNK */
        /* ==================================================================== */
        .scan-container {
            position: absolute; inset: 0; pointer-events: none; overflow: hidden; opacity: 0; transition: opacity 0.4s ease; z-index: 20;
        }
        .product-card:hover .scan-container { opacity: 1; }

        .cyber-grid-overlay {
            position: absolute; inset: 0;
            background-image: 
                linear-gradient(rgba(239, 68, 68, 0.15) 1px, transparent 1px),
                linear-gradient(90deg, rgba(239, 68, 68, 0.15) 1px, transparent 1px);
            background-size: 20px 20px; opacity: 0; transition: opacity 0.5s ease;
        }
        .product-card:hover .cyber-grid-overlay { opacity: 1; }

        .scan-line {
            position: absolute; width: 100%; height: 3px; background: #ef4444;
            box-shadow: 0 0 10px #ef4444, 0 0 25px #ef4444, 0 -15px 15px rgba(239, 68, 68, 0.2);
            top: 0; left: 0; opacity: 0;
        }
        .product-card:hover .scan-line { animation: scanAnim 2.5s cubic-bezier(0.4, 0, 0.2, 1) infinite; }

        @keyframes scanAnim {
            0% { top: -5%; opacity: 0; }
            5% { opacity: 1; }
            95% { opacity: 1; }
            100% { top: 105%; opacity: 0; }
        }

        .reticle {
            position: absolute; width: 25px; height: 25px; border-color: rgba(239, 68, 68, 0.9);
            transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275); opacity: 0;
        }
        .reticle.tl { top: -10px; left: -10px; border-top: 3px solid; border-left: 3px solid; }
        .reticle.tr { top: -10px; right: -10px; border-top: 3px solid; border-right: 3px solid; }
        .reticle.bl { bottom: -10px; left: -10px; border-bottom: 3px solid; border-left: 3px solid; }
        .reticle.br { bottom: -10px; right: -10px; border-bottom: 3px solid; border-right: 3px solid; }

        .product-card:hover .reticle { opacity: 1; }
        .product-card:hover .reticle.tl { top: 15px; left: 15px; }
        .product-card:hover .reticle.tr { top: 15px; right: 15px; }
        .product-card:hover .reticle.bl { bottom: 15px; left: 15px; }
        .product-card:hover .reticle.br { bottom: 15px; right: 15px; }

        /* Ocultar barra de desplazamiento visualmente pero permitir scroll táctil */
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #050505; }
        ::-webkit-scrollbar-thumb { background: #262626; }
        ::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        .title-clamp {
            font-size: clamp(1.1rem, 2vw, 1.5rem); line-height: 1.2; display: -webkit-box;
            -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
            word-wrap: break-word;
        }

        /* --- ESTILOS CMD --- */
        .cmd-terminal {
            background-color: #000;
            border: 1px solid #262626;
            box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8);
            position: relative;
        }
        .cmd-header {
            background-color: #111;
            padding: 8px 12px;
            display: flex;
            align-items: center;
            border-bottom: 1px solid #262626;
        }
        .cmd-dot { width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; }
        .dot-red { background-color: #ff5f56; }
        .dot-yellow { background-color: #ffbd2e; }
        .dot-green { background-color: #27c93f; }

        /* FIX BACKGROUND EN MODO CLARO/OSCURO PARA IMÁGENES CUADRADAS */
        html.light-theme { filter: invert(1) hue-rotate(180deg) contrast(1.05); background-color: #ffffff; }
        
        html.light-theme .hero-text { -webkit-text-stroke: 1px rgba(0, 0, 0, 0.15); }
        
        html.light-theme img,
        html.light-theme iframe,
        html.light-theme .color-option {
            filter: invert(1) hue-rotate(180deg);
        }

        /* En modo oscuro, bg-white es blanco normal. En modo claro, para que se mantenga blanco visualmente, le damos fondo negro al div para que se invierta a blanco */
        html.light-theme .aspect-square.bg-white {
            background-color: #000000 !important;
            border-bottom: 1px solid #d4d4d4 !important;
        }
        
        .aspect-square.bg-white {
            background-color: #ffffff !important;
        }

    </style>
</head>

<body class="antialiased flex flex-col min-h-screen overflow-x-hidden">
    
    <div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80"></div>

    <nav class="fixed top-0 left-0 w-full z-50 bg-[#050505]/95 backdrop-blur-md border-b border-neutral-900 shadow-[0_10px_30px_rgba(0,0,0,0.8)] mt-1">
        <div class="max-w-7xl mx-auto px-3 sm:px-6 py-3 sm:py-4 flex items-center justify-between">
            <div class="flex items-center gap-2 sm:gap-8 shrink-0">
                
                <a href="index.php"
                    class="font-black italic text-lg sm:text-2xl tracking-tighter text-white flex items-center gap-1 sm:gap-3 group shrink-0 relative">
                    <span class="text-red-600 font-mono opacity-0 group-hover:opacity-100 group-hover:-translate-x-1 transition-all duration-300 absolute -left-2 sm:-left-4 select-none">[</span>
                    
                    <span class="bg-red-600 text-white px-1.5 sm:px-2 py-0.5 text-[10px] sm:text-sm not-italic border border-red-500 group-hover:bg-black group-hover:text-red-500 group-hover:shadow-[inset_0_0_10px_rgba(239,68,68,0.8),0_0_15px_rgba(239,68,68,0.5)] transition-all duration-300 z-10">V</span>
                    <span class="hidden sm:inline group-hover:text-red-100 group-hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.6)] transition-all duration-300">OGUE-TEC</span>
                    <span class="text-red-600 font-mono opacity-0 group-hover:opacity-100 group-hover:translate-x-1 transition-all duration-300 absolute -right-2 sm:-right-4 select-none">]</span>
                </a>

                <form id="searchForm" action="index.php" method="GET"
                    class="hidden lg:flex relative console-input-container items-center border bg-[#0a0a0a] px-4 py-2 transition-all duration-300 focus-within:border-red-500 focus-within:shadow-[0_0_15px_rgba(239,68,68,0.2)] group/search <?php echo !empty($busqueda) ? 'border-red-500 shadow-[inset_0_0_10px_rgba(239,68,68,0.15)]' : 'border-neutral-800'; ?>">
                    <?php if (!empty($categoria_filtro)): ?>
                        <input type="hidden" name="cat" value="<?php echo htmlspecialchars($categoria_filtro, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php endif; ?>
                    <?php if (!empty($precio_filtro)): ?>
                        <input type="hidden" name="range" value="<?php echo htmlspecialchars($precio_filtro, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php endif; ?>

                    <span class="console-prompt text-[10px] font-mono transition-colors mr-2 <?php echo !empty($busqueda) ? 'text-red-500 animate-pulse' : 'text-neutral-500'; ?>">></span>
                    <input type="text" name="search" id="searchInput" placeholder="Ingresa comando o equipo_" autocomplete="off"
                        value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>"
                        class="search-input bg-transparent border-none text-[10px] w-56 font-mono uppercase tracking-widest outline-none placeholder-neutral-700 <?php echo !empty($busqueda) ? 'text-red-400 font-bold' : 'text-white'; ?>">
                    <button type="submit" class="material-symbols-outlined text-sm transition-colors ml-2 bg-transparent border-none cursor-pointer p-0 <?php echo !empty($busqueda) ? 'text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.8)]' : 'text-neutral-600 group-focus-within/search:text-red-500'; ?>">data_exploration</button>
                
                    <div id="searchHistoryPanel" class="absolute top-[100%] left-0 w-full mt-1 bg-[#050505] border border-red-900/50 shadow-[0_15px_40px_rgba(0,0,0,0.9),inset_0_0_15px_rgba(239,68,68,0.05)] z-[100] hidden flex-col bracket-box">
                        </div>
                </form>
            </div>

            <div class="flex items-center gap-3 sm:gap-6 shrink-0">
                <div class="hidden lg:flex gap-6 items-center border-r border-neutral-800 pr-6">
                    <a href="index.php"
                        class="text-[10px] font-mono uppercase tracking-widest hover:text-white hover:text-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all <?php echo (empty($categoria_filtro) && empty($precio_filtro)) ? 'text-red-500 font-bold' : 'text-neutral-500'; ?>">
                        [ Catálogo ]
                    </a>
                </div>

                <div class="flex items-center gap-3 sm:gap-5">

                    <?php if ($es_admin): ?>
                        <a href="admin_productos.php"
                            class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-red-500 hover:bg-red-500 hover:text-white border border-red-500 hover:shadow-[0_0_15px_rgba(239,68,68,0.3)] px-2 sm:px-3 py-1 sm:py-1.5 transition-all flex items-center gap-1 shrink-0">
                            <span class="material-symbols-outlined text-[10px] sm:text-[12px]">admin_panel_settings</span> ROOT
                        </a>
                    <?php endif; ?>

                    <button onclick="toggleTheme()" id="themeIcon"
                        class="material-symbols-outlined text-base sm:text-lg text-neutral-600 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all shrink-0"
                        title="Cambiar Tema">
                        light_mode
                    </button>

                    <?php if ($usuario_logueado): ?>
                        
                        <div class="relative group/notif shrink-0">
                            <button class="material-symbols-outlined text-base sm:text-lg text-neutral-600 hover:text-yellow-500 hover:drop-shadow-[0_0_8px_rgba(234,179,8,0.5)] transition-all relative mt-1" title="Centro de Alertas">
                                notifications
                                <?php if ($unread_notifs > 0): ?>
                                    <span class="absolute -top-1 -right-1 w-2.5 h-2.5 bg-red-600 rounded-full animate-pulse border border-[#050505] shadow-[0_0_5px_rgba(239,68,68,0.8)]"></span>
                                <?php endif; ?>
                            </button>

                            <div class="absolute right-0 sm:-right-2 top-full pt-3 w-[260px] sm:w-64 max-w-[85vw] z-[100] hidden group-hover/notif:flex flex-col cursor-default">
                                <div class="bg-[#050505] border border-yellow-900/50 shadow-[0_15px_40px_rgba(0,0,0,0.9)] flex-col bracket-box-yellow">
                                    <div class="p-3 border-b border-yellow-900/30 flex justify-between items-center bg-yellow-900/10">
                                        <span class="text-[8px] font-mono text-yellow-500 uppercase tracking-widest">> SYSTEM_ALERTS</span>
                                        <?php if ($unread_notifs > 0): ?>
                                            <a href="?purgar_notifs=1" class="text-[8px] font-mono text-neutral-500 hover:text-red-500 uppercase tracking-widest transition-colors font-bold" title="Limpiar Bandeja">[ PURGAR ]</a>
                                        <?php endif; ?>
                                    </div>
                                    <div class="max-h-[350px] overflow-y-auto no-scrollbar p-2 flex flex-col gap-2">
                                        <?php if ($unread_notifs > 0): ?>
                                            <?php foreach ($notificaciones as $notif): 
                                                $hash_id = strtoupper(substr(hash('crc32', $notif['id'] . 'VTEC'), 0, 8));
                                                $formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);
                                                $is_entregado = $notif['estado'] === 'entregado';
                                                $detalles_arr = !empty($notif['detalles']) ? json_decode($notif['detalles'], true) : [];
                                            ?>
                                                <div class="bg-[#0a0a0a] border-l-2 <?php echo $is_entregado ? 'border-green-500' : 'border-yellow-500'; ?> p-3 hover:bg-[#121212] transition-colors relative cursor-pointer group/item" onclick="toggleNotif(this)">
                                                    <?php if(!empty($detalles_arr) && is_array($detalles_arr)): ?>
                                                        <span class="absolute top-3 right-3 material-symbols-outlined text-[14px] text-neutral-600 group-hover/item:text-red-500 transition-all duration-300 notif-icon">add_box</span>
                                                    <?php endif; ?>
                                                    
                                                    <p class="text-[10px] font-mono font-bold text-white uppercase tracking-widest">> SEQ-<?php echo $formatted_id; ?></p>
                                                    <div class="flex justify-between items-center mt-2 pr-6">
                                                        <p class="text-[9px] font-mono text-neutral-500">ESTADO:</p>
                                                        <p class="text-[9px] font-mono font-bold <?php echo $is_entregado ? 'text-green-500' : 'text-yellow-500 animate-pulse'; ?>"><?php echo strtoupper($notif['estado']); ?></p>
                                                    </div>
                                                    
                                                    <?php if(!empty($detalles_arr) && is_array($detalles_arr)): ?>
                                                        <div class="notif-content hidden opacity-0 transition-opacity duration-300 mt-2 pt-2 border-t border-neutral-900 relative">
                                                            <div class="text-[7px] font-mono text-red-500 mb-2 flex items-center gap-1">
                                                                <span class="material-symbols-outlined text-[10px] animate-spin">memory</span>
                                                                <span class="tracking-widest">DECRYPTING_PAYLOAD...</span>
                                                            </div>
                                                            <div class="space-y-1.5 pl-2 border-l border-red-900/30">
                                                                <?php foreach($detalles_arr as $d_item): 
                                                                    if(!is_array($d_item)) continue;
                                                                    $img = htmlspecialchars($d_item['imagen'] ?? '', ENT_QUOTES, 'UTF-8');
                                                                    $nom = htmlspecialchars($d_item['nombre'] ?? 'Desconocido', ENT_QUOTES, 'UTF-8');
                                                                    $talla = htmlspecialchars($d_item['talla'] ?? '', ENT_QUOTES, 'UTF-8');
                                                                    $color = htmlspecialchars($d_item['color'] ?? '', ENT_QUOTES, 'UTF-8');
                                                                ?>
                                                                <div class="flex items-center gap-2 bg-[#050505] p-1.5 border border-neutral-800 hover:border-red-900/50 transition-colors">
                                                                    <div class="w-6 h-8 shrink-0 bg-white border border-neutral-700 relative overflow-hidden flex items-center justify-center">
                                                                        <img src="<?php echo $img; ?>" class="max-w-full max-h-full object-contain" onerror="this.style.display='none'">
                                                                    </div>
                                                                    <div class="min-w-0 flex-1">
                                                                        <p class="text-[8px] font-mono text-neutral-200 font-bold truncate uppercase" title="<?php echo $nom; ?>"><?php echo $nom; ?></p>
                                                                        <?php if((!empty($talla) && $talla!=='N/A') || (!empty($color) && $color!=='N/A')): ?>
                                                                            <p class="text-[7px] font-mono text-neutral-500 mt-0.5 truncate uppercase">
                                                                                <?php echo (!empty($talla) && $talla!=='N/A') ? "T:$talla " : ""; ?>
                                                                                <?php echo (!empty($color) && $color!=='N/A') ? "C:$color" : ""; ?>
                                                                            </p>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                </div>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        </div>
                                                    <?php endif; ?>

                                                    <div class="mt-2 border-t border-neutral-900 pt-1 flex justify-between items-center">
                                                        <span class="text-[6px] font-mono text-red-500/50 opacity-0 group-hover/item:opacity-100 transition-opacity animate-pulse">>> CLICK_INTERACT</span>
                                                        <p class="text-[7px] font-mono text-neutral-600 text-right"><?php echo date('d/m/Y H:i', strtotime($notif['fecha'])); ?></p>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <div class="p-6 text-center">
                                                <span class="material-symbols-outlined text-neutral-800 text-3xl mb-2">notifications_paused</span>
                                                <p class="text-[9px] font-mono text-neutral-600 uppercase tracking-widest italic">NO_HAY_ALERTAS_ACTIVAS</p>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <a href="perfil.php"
                            class="hidden sm:flex items-center gap-2 border border-neutral-800 bg-[#0a0a0a] px-3 py-1.5 hover:border-red-500 transition-colors group shrink-0">
                            <span class="material-symbols-outlined text-sm text-neutral-500 group-hover:text-red-500">fingerprint</span>
                            <span class="text-[10px] font-mono uppercase tracking-widest group-hover:text-white transition-colors max-w-[80px] truncate"><?php echo htmlspecialchars($_SESSION['usuario'], ENT_QUOTES, 'UTF-8'); ?></span>
                        </a>
                        <a href="logout.php"
                            class="material-symbols-outlined text-base sm:text-lg text-neutral-600 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all shrink-0"
                            title="Desconectar">power_settings_new</a>
                    <?php else: ?>
                        <a href="login.php"
                            class="text-[9px] sm:text-[10px] font-mono border border-neutral-800 bg-[#0a0a0a] hover:border-red-500 px-2 sm:px-3 py-1.5 uppercase tracking-[0.2em] hover:text-white text-neutral-400 transition-all flex items-center gap-1 shrink-0">
                            <span class="material-symbols-outlined text-[10px] sm:text-[12px]">login</span> <span class="hidden sm:inline">Auth</span>
                        </a>
                    <?php endif; ?>

                    <a href="ver_carrito.php"
                        class="relative group bg-white text-black px-2.5 sm:px-4 py-1.5 flex items-center gap-1 sm:gap-2 hover:bg-red-600 hover:text-white transition-colors border border-white hover:border-red-600 hover:shadow-[0_0_15px_rgba(239,68,68,0.4)] shrink-0">
                        <span class="material-symbols-outlined text-[14px] sm:text-sm font-bold">shopping_cart</span>
                        <span class="hidden sm:inline text-[10px] font-mono font-bold uppercase">Bolsa</span>
                        <?php if (isset($_SESSION['carrito']) && count($_SESSION['carrito']) > 0): ?>
                            <span
                                class="absolute -top-2 -right-2 bg-red-600 text-white text-[8px] sm:text-[9px] font-mono font-bold px-1.5 py-0.5 border border-[#0a0a0a] shadow-[0_0_10px_rgba(239,68,68,0.5)]">
                                <?php echo count($_SESSION['carrito']); ?>
                            </span>
                        <?php endif; ?>
                    </a>
                </div>
            </div>
        </div>
    </nav>

    <main class="mt-20 sm:mt-28 max-w-7xl mx-auto px-4 sm:px-6 pb-20 sm:pb-32 flex-1 w-full relative overflow-hidden">
        
        <div class="absolute top-6 sm:top-10 left-4 sm:left-6 text-[8px] font-mono text-neutral-700 uppercase tracking-widest pointer-events-none hidden md:block z-0">
            <p>> SYS.COORD: <?php echo date('H:i:s / d.m.y'); ?></p>
            <p>> KERNEL: V-TEC // STABLE</p>
            <p>> DB_CONN: OK</p>
        </div>

        <header
            class="relative mb-10 sm:mb-16 pt-10 sm:pt-20 pb-10 sm:pb-16 flex flex-col items-center justify-center text-center border-b border-neutral-900 overflow-hidden w-full">
            <h2 class="hero-text text-[18vw] sm:text-[10rem] md:text-[14rem] font-black uppercase absolute select-none pointer-events-none opacity-20 tracking-tighter mix-blend-screen w-full text-center overflow-hidden leading-none">
                V-TEC
            </h2>

            <div class="relative z-10 space-y-4 sm:space-y-6 w-full px-2">
                <div class="inline-flex items-center gap-2 sm:gap-3 border border-neutral-800 bg-[#050505] px-3 sm:px-4 py-1 sm:py-1.5 mb-2 shadow-inner cursor-default max-w-full overflow-hidden">
                    <span class="w-1.5 h-1.5 bg-red-500 animate-pulse shadow-[0_0_8px_rgba(239,68,68,0.8)] shrink-0"></span>
                    <span class="text-[7px] sm:text-[9px] font-mono uppercase tracking-[0.2em] sm:tracking-[0.3em] text-neutral-400 truncate">Colección Disponible 2026</span>
                </div>

                <h3 class="text-3xl sm:text-5xl md:text-7xl font-black uppercase italic leading-none tracking-tighter w-full break-words">
                    <?php echo ($usuario_logueado) ? "BIENVENIDO, <br><span class='text-red-600 truncate block' style='text-shadow: 0 0 30px rgba(239,68,68,0.2);'>" . htmlspecialchars($_SESSION['usuario'], ENT_QUOTES, 'UTF-8') . "</span>" : "VISTE EL <br><span class='text-red-600 italic' style='text-shadow: 0 0 30px rgba(239,68,68,0.2);'>FUTURO</span>"; ?>
                </h3>

                <p
                    class="max-w-xs sm:max-w-md mx-auto text-neutral-500 font-mono uppercase tracking-[0.15em] sm:tracking-[0.2em] text-[8px] sm:text-[9px] leading-relaxed blinking-cursor px-2 sm:px-4">
                    Diseños exclusivos y materiales de alta tecnología adaptados para tu estilo diario.
                </p>
            </div>
        </header>

        <div class="flex flex-col lg:flex-row gap-4 sm:gap-6 mb-12 sm:mb-16 justify-center items-center lg:items-stretch w-full">
            
            <div class="bracket-box bg-[#0a0a0a] border border-neutral-800 p-3 sm:p-4 w-full lg:w-auto max-w-full overflow-hidden">
                <div class="text-[8px] font-mono text-neutral-600 uppercase tracking-widest mb-3 flex items-center gap-2">
                    <span class="material-symbols-outlined text-[10px] text-red-500">category</span> Filtro // Categorías
                </div>
                <div class="flex sm:flex-wrap overflow-x-auto no-scrollbar gap-2 w-full pb-2 sm:pb-0 snap-x scroll-smooth">
                    <a href="<?php echo get_filter_url('cat', ''); ?>"
                        class="px-3 sm:px-4 py-1.5 transition-all font-mono text-[9px] uppercase tracking-widest whitespace-nowrap shrink-0 snap-start <?php echo empty($categoria_filtro) ? 'bg-white text-black font-bold shadow-[0_0_10px_rgba(255,255,255,0.2)]' : 'bg-black text-neutral-400 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">
                        Todos
                    </a>

                    <?php
                    // SOLUCIÓN BUG 2: Prevención de errores si falla la consulta de categorías
                    if ($res_todas_cats && mysqli_num_rows($res_todas_cats) > 0):
                        mysqli_data_seek($res_todas_cats, 0);
                        while ($cat = mysqli_fetch_assoc($res_todas_cats)):
                            $active = ($categoria_filtro == $cat['nombre']);
                            ?>
                            <a href="<?php echo get_filter_url('cat', $cat['nombre']); ?>"
                                class="px-3 sm:px-4 py-1.5 transition-all font-mono text-[9px] uppercase tracking-widest whitespace-nowrap shrink-0 snap-start <?php echo $active ? 'bg-white text-black font-bold shadow-[0_0_10px_rgba(255,255,255,0.2)]' : 'bg-black text-neutral-400 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">
                                <?php echo htmlspecialchars($cat['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        <?php endwhile; 
                    endif; ?>
                </div>
            </div>

            <div class="bracket-box bg-[#0a0a0a] border border-neutral-800 p-3 sm:p-4 w-full lg:w-auto max-w-full overflow-hidden">
                <div class="text-[8px] font-mono text-neutral-600 uppercase tracking-widest mb-3 flex items-center gap-2">
                    <span class="material-symbols-outlined text-[10px] text-red-500">payments</span> Filtro // Rango Monetario
                </div>
                <div class="flex sm:flex-wrap overflow-x-auto no-scrollbar gap-2 w-full pb-2 sm:pb-0 snap-x scroll-smooth">
                    <a href="<?php echo get_filter_url('range', ''); ?>"
                        class="px-3 sm:px-4 py-1.5 font-mono text-[9px] uppercase tracking-widest transition-all whitespace-nowrap shrink-0 snap-start <?php echo ($precio_filtro == '') ? 'bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'bg-black text-neutral-500 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">Libre</a>
                    <a href="<?php echo get_filter_url('range', '1'); ?>"
                        class="px-3 sm:px-4 py-1.5 font-mono text-[9px] uppercase tracking-widest transition-all whitespace-nowrap shrink-0 snap-start <?php echo ($precio_filtro == '1') ? 'bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'bg-black text-neutral-500 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">< $50</a>
                    <a href="<?php echo get_filter_url('range', '2'); ?>"
                        class="px-3 sm:px-4 py-1.5 font-mono text-[9px] uppercase tracking-widest transition-all whitespace-nowrap shrink-0 snap-start <?php echo ($precio_filtro == '2') ? 'bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'bg-black text-neutral-500 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">$50-$150</a>
                    <a href="<?php echo get_filter_url('range', '3'); ?>"
                        class="px-3 sm:px-4 py-1.5 font-mono text-[9px] uppercase tracking-widest transition-all whitespace-nowrap shrink-0 snap-start <?php echo ($precio_filtro == '3') ? 'bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'bg-black text-neutral-500 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">$150-$300</a>
                    <a href="<?php echo get_filter_url('range', '4'); ?>"
                        class="px-3 sm:px-4 py-1.5 font-mono text-[9px] uppercase tracking-widest transition-all whitespace-nowrap shrink-0 snap-start <?php echo ($precio_filtro == '4') ? 'bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'bg-black text-neutral-500 border border-neutral-800 hover:border-red-500 hover:text-white'; ?>">PREMIUM</a>
                </div>
            </div>

        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6 w-full">
            <?php
            $count = 0;
            // SOLUCIÓN BUG 2: Validar query de productos
            if ($res && mysqli_num_rows($res) > 0):
                while ($p = mysqli_fetch_assoc($res)):
                    $count++;

                    // BLINDAJE VARIACIONES: Extraer precio base y stock total si existen variaciones
                    $id_curr = $p['id'];
                    $check_var = mysqli_query($conexion, "SELECT SUM(stock) as total_stock, MIN(precio) as precio_min FROM producto_variaciones WHERE id_producto = $id_curr");
                    $var_row = $check_var ? mysqli_fetch_assoc($check_var) : null;
                    
                    $stock_final = $p['stock'];
                    $precio_final = $p['precio'];

                    if ($var_row && $var_row['total_stock'] !== null) {
                        $stock_final = $var_row['total_stock'];
                        $precio_final = $var_row['precio_min']; 
                    }

                    // --- NUEVO: OBTENER PROMEDIO DE ESTRELLAS ---
                    $check_stars = mysqli_query($conexion, "SELECT AVG(estrellas) as promedio, COUNT(id) as total FROM reseñas WHERE id_producto = $id_curr");
                    $star_row = $check_stars ? mysqli_fetch_assoc($check_stars) : null;
                    $promedio_estrellas = ($star_row && $star_row['promedio']) ? round($star_row['promedio'] * 2) / 2 : 0;
                    $total_reseñas = ($star_row && isset($star_row['total'])) ? $star_row['total'] : 0;
                    ?>
                    <div class="product-card group flex flex-col border border-neutral-800 bg-[#0a0a0a] hover:border-red-500 hover:shadow-[0_0_20px_rgba(239,68,68,0.15)] transition-all duration-300 relative w-full"
                        style="animation-delay: <?php echo $count * 0.05; ?>s">

                        <div class="absolute top-2 left-2 z-40 text-[7px] font-mono text-neutral-400/50 uppercase tracking-widest pointer-events-none">
                            #OBJ_<?php echo substr(md5($p['id']), 0, 8); ?>
                        </div>

                        <div class="relative aspect-square overflow-hidden border-b border-neutral-800 bg-white w-full p-4">
                            
                            <?php if ($es_admin): ?>
                                <div class="absolute top-1/2 right-2 -translate-y-1/2 z-50 flex flex-col items-center gap-1 bg-black/90 backdrop-blur-sm border border-neutral-800 p-1 shadow-lg group-hover:border-red-500/50 transition-colors">
                                    <button type="button" onclick="updateQuickStock(<?php echo $p['id']; ?>, 'add', this)" class="material-symbols-outlined text-green-500 hover:text-green-400 hover:scale-110 transition-transform text-sm cursor-pointer" title="Aumentar Stock">keyboard_arrow_up</button>
                                    <span class="text-[9px] font-mono text-white stock-display-<?php echo $p['id']; ?>"><?php echo $stock_final; ?></span>
                                    <button type="button" onclick="updateQuickStock(<?php echo $p['id']; ?>, 'sub', this)" class="material-symbols-outlined text-red-500 hover:text-red-400 hover:scale-110 transition-transform text-sm cursor-pointer" title="Disminuir Stock">keyboard_arrow_down</button>
                                </div>
                            <?php endif; ?>

                            <div
                                class="absolute top-3 sm:top-4 right-3 sm:right-4 z-30 bg-black/80 backdrop-blur-sm border border-neutral-700 px-2 sm:px-3 py-1 text-[10px] sm:text-[11px] font-mono font-bold text-white shadow-lg">
                                $<?php echo number_format($precio_final, 2); ?>
                            </div>

                            <img src="<?php echo htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'); ?>"
                                class="w-full h-full object-contain duration-700 transform group-hover:scale-110 group-hover:opacity-90"
                                style="transition-property: transform, opacity;"
                                alt="<?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?>">

                            <div class="scan-container">
                                <div class="cyber-grid-overlay"></div>
                                <div class="scan-line"></div>
                                <div class="reticle tl"></div>
                                <div class="reticle tr"></div>
                                <div class="reticle bl"></div>
                                <div class="reticle br"></div>
                            </div>
                        </div>

                        <div class="p-4 sm:p-5 flex flex-col flex-1 relative z-30 bg-[#0a0a0a]">
                            <span class="text-[8px] sm:text-[9px] font-mono uppercase tracking-widest text-neutral-500 mb-1.5 sm:mb-2 block group-hover:text-red-400 transition-colors flex items-center gap-1">
                                <span class="material-symbols-outlined text-[10px]">folder</span> <span class="truncate"><?php echo htmlspecialchars($p['categoria'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>

                            <h4 class="title-clamp font-black italic uppercase tracking-tighter text-white mb-2 text-base sm:text-lg">
                                <?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </h4>

                            <div class="flex items-center gap-1 mb-3 sm:mb-4">
                                <div class="flex text-red-500 drop-shadow-[0_0_5px_rgba(239,68,68,0.3)]">
                                    <?php 
                                    for ($i = 1; $i <= 5; $i++) {
                                        if ($i <= floor($promedio_estrellas)) {
                                            echo '<span class="material-symbols-rounded text-[11px] sm:text-[13px] text-red-500">star</span>';
                                        } elseif ($i - 0.5 <= $promedio_estrellas) {
                                            echo '<span class="material-symbols-rounded text-[11px] sm:text-[13px] text-red-500">star_half</span>';
                                        } else {
                                            echo '<span class="material-symbols-rounded text-[11px] sm:text-[13px] text-neutral-800">star</span>';
                                        }
                                    }
                                    ?>
                                </div>
                                <span class="text-[8px] sm:text-[9px] font-mono text-neutral-500 tracking-widest uppercase mt-0.5 ml-1">
                                    <?php echo $total_reseñas > 0 ? number_format($promedio_estrellas, 1) . ' (' . $total_reseñas . ')' : 'N/A'; ?>
                                </span>
                            </div>

                            <div class="mt-auto flex flex-row items-center justify-between border-t border-neutral-800 pt-3 sm:pt-4 group-hover:border-neutral-700 transition-colors gap-2">
                                <span id="stock-text-<?php echo $p['id']; ?>" class="text-[8px] sm:text-[10px] font-mono text-red-500 font-bold leading-tight <?php echo $stock_final == 0 ? 'animate-pulse' : ''; ?>">
                                    <?php echo $stock_final > 0 ? (int)$stock_final . ' DISPONIBLES' : 'AGOTADO'; ?>
                                </span>

                                <a href="detalles_producto.php?id=<?php echo (int)$p['id']; ?>"
                                    class="border border-neutral-700 bg-black text-neutral-300 text-[8px] sm:text-[9px] font-mono uppercase px-2 sm:px-4 py-1.5 sm:py-1.5 hover:bg-white hover:text-black hover:border-white transition-all flex items-center gap-1 shrink-0 whitespace-nowrap">
                                    Detalles <span class="material-symbols-outlined text-[9px] sm:text-[10px] group-hover:translate-x-1 transition-transform">arrow_forward_ios</span>
                                </a>
                            </div>
                        </div>
                    </div>
                <?php endwhile; ?>
            <?php else: ?>
                <div class="col-span-full py-16 sm:py-32 w-full text-center border border-red-900/50 bg-[#050505] bracket-box shadow-[inset_0_0_50px_rgba(239,68,68,0.05)] mx-2">
                    <span class="material-symbols-outlined text-4xl sm:text-5xl text-red-500 mb-4 block animate-bounce drop-shadow-[0_0_10px_rgba(239,68,68,0.5)]">warning</span>
                    <p class="text-white font-black italic uppercase text-lg sm:text-2xl tracking-tighter mb-2 px-4">ERROR 404 // DATA NO ENCONTRADA</p>
                    <p class="text-neutral-500 font-mono uppercase tracking-[0.1em] sm:tracking-[0.2em] text-[8px] sm:text-[10px] mb-6 sm:mb-8 max-w-xs sm:max-w-md mx-auto px-4">
                        No hay equipos en la base de datos que coincidan con los parámetros.
                    </p>
                    <a href="index.php"
                        class="border border-red-500 bg-red-600/10 text-red-500 px-4 sm:px-6 py-2.5 sm:py-3 text-[9px] sm:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all inline-block hover:shadow-[0_0_20px_rgba(239,68,68,0.4)]">
                        > REINICIAR_BÚSQUEDA
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($total_paginas > 1): ?>
            <div class="mt-12 sm:mt-20 flex flex-wrap justify-center items-center gap-2 relative z-10 px-2 w-full">
                <?php if ($pagina_actual > 1): ?>
                    <a href="<?php echo get_filter_url('page', $pagina_actual - 1); ?>" 
                       class="border border-neutral-800 bg-[#0a0a0a] text-neutral-400 hover:text-white hover:border-red-500 px-3 sm:px-4 py-2 text-[9px] sm:text-[10px] font-mono uppercase tracking-widest transition-all flex items-center gap-1 hover:shadow-[0_0_10px_rgba(239,68,68,0.2)]">
                        <span class="material-symbols-outlined text-[10px] sm:text-[12px]">arrow_back_ios</span> Ant
                    </a>
                <?php endif; ?>

                <div class="flex items-center gap-1 overflow-x-auto no-scrollbar max-w-[50vw] sm:max-w-none">
                    <?php for ($i = 1; $i <= $total_paginas; $i++): ?>
                        <a href="<?php echo get_filter_url('page', $i); ?>" 
                           class="border px-3 sm:px-4 py-2 text-[9px] sm:text-[10px] font-mono transition-all shrink-0 <?php echo ($i == $pagina_actual) ? 'border-red-600 bg-red-600 text-white shadow-[0_0_10px_rgba(239,68,68,0.4)]' : 'border-neutral-800 bg-[#0a0a0a] text-neutral-500 hover:text-white hover:border-red-500 hover:shadow-[0_0_10px_rgba(239,68,68,0.2)]'; ?>">
                            <?php echo str_pad($i, 2, '0', STR_PAD_LEFT); ?>
                        </a>
                    <?php endfor; ?>
                </div>

                <?php if ($pagina_actual < $total_paginas): ?>
                    <a href="<?php echo get_filter_url('page', $pagina_actual + 1); ?>" 
                       class="border border-neutral-800 bg-[#0a0a0a] text-neutral-400 hover:text-white hover:border-red-500 px-3 sm:px-4 py-2 text-[9px] sm:text-[10px] font-mono uppercase tracking-widest transition-all flex items-center gap-1 hover:shadow-[0_0_10px_rgba(239,68,68,0.2)]">
                        Sig <span class="material-symbols-outlined text-[10px] sm:text-[12px]">arrow_forward_ios</span>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

    </main>

    <footer class="mt-auto border-t border-neutral-900 bg-[#050505] py-10 sm:py-16 px-4 sm:px-8 text-center relative z-10 w-full overflow-hidden">
        <div class="max-w-7xl mx-auto flex flex-col items-center gap-4 sm:gap-8 w-full">
            <h2 class="font-black italic text-4xl sm:text-6xl tracking-tighter text-white opacity-5 select-none w-full break-all">
                VOGUE-TEC
            </h2>
            <div class="flex flex-wrap gap-3 sm:gap-6 justify-center text-[8px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-500 w-full">
                <a href="#" onclick="openFooterModal(event, 'modal-ig')" class="hover:text-white hover:text-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all cursor-pointer flex items-center gap-1"><span class="material-symbols-outlined text-[10px] sm:text-[12px]">public</span> Instagram</a>
                <span class="hidden sm:block opacity-30">|</span>
                <a href="#" onclick="openFooterModal(event, 'modal-envios')" class="hover:text-white hover:text-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all cursor-pointer flex items-center gap-1"><span class="material-symbols-outlined text-[10px] sm:text-[12px]">local_shipping</span> Logística</a>
                <span class="hidden sm:block opacity-30">|</span>
                <a href="#" onclick="openFooterModal(event, 'modal-legales')" class="hover:text-white hover:text-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all cursor-pointer flex items-center gap-1"><span class="material-symbols-outlined text-[10px] sm:text-[12px]">gavel</span> EULA</a>
                <span class="hidden md:block opacity-30">|</span>
                <a href="#" onclick="openFooterModal(event, 'modal-contacto')" class="hover:text-white hover:text-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all cursor-pointer flex items-center gap-1"><span class="material-symbols-outlined text-[10px] sm:text-[12px]">cell_tower</span> Comms</a>
            </div>
            <div class="text-[7px] sm:text-[9px] font-mono uppercase tracking-[0.3em] sm:tracking-[0.5em] text-neutral-700 mt-2 sm:mt-4 w-full">
                VOGUE-TEC &copy; <?php echo date('Y'); ?> // SYSTEM: ON
            </div>
        </div>
    </footer>

    <style>
        .footer-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(3, 3, 3, 0.9);
            backdrop-filter: blur(12px);
            align-items: center;
            justify-content: center;
            padding: 15px;
            opacity: 0;
            transition: opacity 0.4s ease;
        }
        .footer-overlay.active { display: flex; opacity: 1; }
        
        .footer-panel {
            background: #000;
            border: 1px solid #262626;
            max-width: 600px;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            position: relative;
            transform: translateY(30px) scale(0.98);
            transition: transform 0.5s cubic-bezier(0.16, 1, 0.3, 1);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.8), 0 0 0 1px rgba(255, 255, 255, 0.02);
        }
        .footer-overlay.active .footer-panel { transform: translateY(0) scale(1); }
        
        .ig-grid-item { position: relative; overflow: hidden; background: #111; }
        .ig-grid-item::after {
            content: ''; position: absolute; inset: 0;
            background: rgba(239, 68, 68, 0.2); mix-blend-mode: overlay;
            opacity: 0; transition: opacity 0.3s;
        }
        .ig-grid-item:hover::after { opacity: 1; }
        .ig-grid-item img { transition: transform 0.5s, filter 0.3s; filter: grayscale(100%) contrast(1.2); }
        .ig-grid-item:hover img { transform: scale(1.05); filter: grayscale(0%) contrast(1); }
        
        .footer-panel-content::-webkit-scrollbar { width: 4px; }
        .footer-panel-content::-webkit-scrollbar-track { background: transparent; }
        .footer-panel-content::-webkit-scrollbar-thumb { background: #262626; }
        .footer-panel-content::-webkit-scrollbar-thumb:hover { background: #ef4444; }
    </style>

    <div id="modal-ig" class="footer-overlay" onclick="closeFooterModal(event, 'modal-ig')">
        <div class="footer-panel cmd-terminal bracket-box p-0 w-[95%] sm:w-full" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest ml-2 truncate">C:\BIN\NEURO_FEED.EXE</span>
                <button onclick="closeFooterModal(event, 'modal-ig')" class="text-neutral-500 hover:text-red-500 transition-colors ml-auto p-1 shrink-0">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>
            
            <div class="p-4 sm:p-10 overflow-y-auto no-scrollbar bg-[#050505] flex-1 footer-panel-content w-full relative">
                <div class="absolute inset-0 bg-[url('data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSI0IiBoZWlnaHQ9IjQiPgo8cmVjdCB3aWR0aD0iNCIgaGVpZ2h0PSI0IiBmaWxsPSIjMDAwIj48L3JlY3Q+CjxyZWN0IHdpZHRoPSIxIiBoZWlnaHQ9IjEiIGZpbGw9IiMzMzMiPjwvcmVjdD4KPC9zdmc+')] opacity-20 pointer-events-none"></div>

                <div class="border-b border-red-900/50 pb-3 sm:pb-4 mb-4 sm:mb-6 flex justify-between items-center w-full relative z-10">
                    <div class="w-full">
                        <h3 class="text-base sm:text-xl font-black uppercase tracking-widest text-white flex items-center gap-2 truncate">
                            <span class="material-symbols-outlined text-red-500 animate-pulse drop-shadow-[0_0_5px_rgba(239,68,68,0.5)] shrink-0">public</span>
                            V-TEC // NEURO-FEED
                        </h3>
                        <div class="flex justify-between items-center mt-1 sm:mt-2">
                            <p class="text-[7px] sm:text-[9px] font-mono text-neutral-500 uppercase tracking-widest truncate">> Sincronizando nodos...</p>
                            <span class="text-[7px] sm:text-[8px] font-mono bg-red-600/20 text-red-500 px-2 py-0.5 border border-red-900/50 blink shrink-0">LIVE</span>
                        </div>
                    </div>
                </div>
                
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 sm:gap-3 mb-6 sm:mb-8 w-full relative z-10">
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_01</div>
                        <img src="https://images.unsplash.com/photo-1550745165-9bc0b252726f?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_02</div>
                        <img src="https://images.unsplash.com/photo-1525547719571-a2d4ac8945e2?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_03</div>
                        <img src="https://images.unsplash.com/photo-1515688594390-b649af70d282?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_04</div>
                        <img src="https://images.unsplash.com/photo-1492707892479-7bc8d5a4ee93?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_05</div>
                        <img src="https://images.unsplash.com/photo-1558655146-d09347e92766?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                    <div class="ig-grid-item aspect-square border border-neutral-800 relative group cursor-crosshair">
                        <div class="absolute top-1 left-1 sm:left-2 text-[6px] sm:text-[8px] font-mono text-red-500 z-10 font-bold bg-black/80 px-1 border border-red-900/50">CAM_06</div>
                        <img src="https://images.unsplash.com/photo-1618005182384-a83a8bd57fbe?w=400&q=80" class="w-full h-full object-cover">
                        <div class="absolute inset-0 border border-red-500 opacity-0 group-hover:opacity-100 transition-opacity pointer-events-none z-20 shadow-[inset_0_0_15px_rgba(239,68,68,0.5)]"></div>
                    </div>
                </div>

                <a href="https://instagram.com" target="_blank" class="block w-full border border-red-900 hover:border-red-500 bg-[#0a0a0a] text-center py-3 sm:py-4 text-[8px] sm:text-[10px] font-mono uppercase tracking-[0.1em] sm:tracking-[0.2em] text-red-500 hover:text-white hover:bg-red-600/10 hover:shadow-[0_0_20px_rgba(239,68,68,0.2)] transition-all relative z-10 group">
                    <span class="group-hover:animate-pulse">[ INFILTRAR_APLICACIÓN_EXTERNA ]</span>
                </a>
            </div>
        </div>
    </div>

    <div id="modal-envios" class="footer-overlay" onclick="closeFooterModal(event, 'modal-envios')">
        <div class="footer-panel cmd-terminal bracket-box p-0 w-[95%] sm:w-full" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest ml-2 truncate">C:\SYS_INFO\LOGISTICS.TXT</span>
                <button onclick="closeFooterModal(event, 'modal-envios')" class="text-neutral-500 hover:text-red-500 transition-colors ml-auto p-1 shrink-0">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>
            
            <div class="p-4 sm:p-10 overflow-y-auto no-scrollbar bg-[#050505] flex-1 footer-panel-content w-full">
                <div class="bg-[#000] p-4 sm:p-6 border border-neutral-800 text-neutral-400 font-mono text-[9px] sm:text-xs leading-relaxed shadow-[inset_0_0_30px_rgba(0,0,0,1)] w-full relative">
                    <div class="absolute top-0 right-0 p-2 opacity-10 sm:opacity-20 pointer-events-none"><span class="material-symbols-outlined text-3xl sm:text-4xl">local_shipping</span></div>
                    
                    <p class="text-green-500 mb-3 sm:mb-2 text-[8px] sm:text-[10px]">> EXECUTE logistics_protocol.exe</p>
                    
                    <div class="mb-5 sm:mb-6 border-b border-neutral-800 pb-3 sm:pb-4 text-[8px] sm:text-[10px]">
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-2 sm:mb-1 gap-1 sm:gap-0">
                            <span>DRONE_FLEET_STATUS:</span>
                            <span class="text-green-500 tracking-widest">[████████░░] 80% ONLINE</span>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-2 sm:mb-1 gap-1 sm:gap-0">
                            <span>GLOBAL_ROUTING_NET:</span>
                            <span class="text-blue-400 tracking-widest">SECURE_TUNNEL</span>
                        </div>
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center gap-1 sm:gap-0">
                            <span>WEATHER_INTERFERENCE:</span>
                            <span class="text-yellow-500 tracking-widest">MINIMAL</span>
                        </div>
                    </div>
                    
                    <div class="space-y-5 sm:space-y-8 uppercase tracking-wide">
                        <div class="relative pl-5 sm:pl-6">
                            <span class="absolute left-0 top-0 text-red-500">></span>
                            <h4 class="text-white font-bold mb-1 flex items-center gap-2 drop-shadow-[0_0_5px_rgba(255,255,255,0.2)] text-[9px] sm:text-xs">01. DESPLIEGUE TÁCTICO</h4>
                            <p class="text-neutral-500 border-l border-red-900/50 pl-2 sm:pl-3">Equipos despachados por unidades automatizadas en un plazo máx de 48H. Tiempo de tránsito estimado: <span class="text-green-400">3-5 DÍAS HÁBILES</span>.</p>
                        </div>
                        <div class="relative pl-5 sm:pl-6">
                            <span class="absolute left-0 top-0 text-red-500">></span>
                            <h4 class="text-white font-bold mb-1 flex items-center gap-2 drop-shadow-[0_0_5px_rgba(255,255,255,0.2)] text-[9px] sm:text-xs">02. RETORNOS Y ANOMALÍAS</h4>
                            <p class="text-neutral-500 border-l border-red-900/50 pl-2 sm:pl-3">Devoluciones autorizadas dentro de ciclo de 14 días. El equipo debe mantener intacto su <span class="text-white bg-white/10 px-1">SELLO HOLOGRÁFICO</span>.</p>
                        </div>
                        <div class="relative pl-5 sm:pl-6">
                            <span class="absolute left-0 top-0 text-red-500">></span>
                            <h4 class="text-white font-bold mb-1 flex items-center gap-2 drop-shadow-[0_0_5px_rgba(255,255,255,0.2)] text-[9px] sm:text-xs">03. BIENES RESTRINGIDOS</h4>
                            <p class="text-neutral-500 border-l border-red-900/50 pl-2 sm:pl-3">Componentes biométricos y accesorios de interfaz subdérmica <span class="text-red-500 font-bold border-b border-red-500">NO SON ELEGIBLES</span> para devolución por bioseguridad.</p>
                        </div>
                    </div>
                    <span class="blinking-cursor mt-4 sm:mt-6 block text-red-500"></span>
                </div>
            </div>
        </div>
    </div>

    <div id="modal-legales" class="footer-overlay" onclick="closeFooterModal(event, 'modal-legales')">
        <div class="footer-panel cmd-terminal bracket-box p-0 w-[95%] sm:w-full" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest ml-2 truncate">C:\SYS_INFO\EULA_v3.4.1.TXT</span>
                <button onclick="closeFooterModal(event, 'modal-legales')" class="text-neutral-500 hover:text-red-500 transition-colors ml-auto p-1 shrink-0">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>
            
            <div class="p-4 sm:p-10 overflow-y-auto no-scrollbar bg-[#050505] flex-1 footer-panel-content w-full">
                <div class="bg-[#000] p-4 sm:p-6 border border-red-900/50 text-neutral-500 font-mono text-[8px] sm:text-[10px] leading-relaxed sm:leading-loose uppercase text-justify shadow-inner w-full relative overflow-hidden">
                    
                    <div class="absolute -right-6 sm:-right-10 top-6 sm:top-10 transform rotate-45 border-y-2 border-red-600 text-red-600 font-black text-sm sm:text-xl px-8 sm:px-12 py-1 opacity-10 sm:opacity-20 tracking-widest pointer-events-none select-none">
                        CLASSIFIED
                    </div>

                    <p class="text-red-500 mb-3 sm:mb-4 text-[9px] sm:text-[10px] flex items-start sm:items-center gap-2">
                        <span class="material-symbols-outlined text-[12px] sm:text-[14px] mt-0.5 sm:mt-0 shrink-0">warning</span> <span>> WARNING: STRICT COMPLIANCE REQUIRED</span>
                    </p>
                    
                    <div class="space-y-4 sm:space-y-6 relative z-10">
                        <p>Al acceder, navegar o equipar la infraestructura tecnológica de <span class="text-white font-bold">VOGUE-TEC</span>, el sujeto biológico (en adelante "El Usuario") acepta incondicionalmente someterse a los siguientes <span class="bg-neutral-800 text-neutral-800 hover:bg-transparent hover:text-red-500 transition-all duration-300 cursor-crosshair select-none">parámetros operacionales absolutos</span>.</p>
                        
                        <div class="bg-[#0a0a0a] p-3 sm:p-4 border border-red-900 shadow-[inset_0_0_15px_rgba(239,68,68,0.1)] hover:shadow-[inset_0_0_30px_rgba(239,68,68,0.2)] transition-shadow">
                            <span class="text-red-500 font-bold mb-1.5 sm:mb-2 flex items-center gap-1.5 sm:gap-2"><span class="material-symbols-outlined text-[12px] sm:text-[14px]">policy</span> [ EXTRACCIÓN BIOMÉTRICA ]</span>
                            Nuestros sistemas y dispositivos inteligentes (Smart-Tech) están calibrados para recolectar telemetría vital estrictamente para "optimizar el termostato". <span class="bg-neutral-800 text-neutral-800 hover:bg-transparent hover:text-red-500 transition-colors duration-500 cursor-crosshair select-none">Estos datos biométricos serán cedidos a corporaciones de Nivel 4 en caso de insolvencia crediticia.</span>
                        </div>

                        <p>Todo el código visual, esquemas de hardware y patentes de neuro-procesadores son propiedad intelectual absoluta e innegociable de <span class="text-white">VOGUE-TEC CORPORATION</span>.</p>
                    </div>
                    <span class="blinking-cursor mt-3 sm:mt-4 block"></span>
                </div>
                
                <button onclick="closeFooterModal(event, 'modal-legales')" class="mt-4 sm:mt-6 border border-red-500 bg-red-600/10 text-red-500 px-4 sm:px-6 py-3 sm:py-4 text-[8px] sm:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all w-full hover:shadow-[0_0_20px_rgba(239,68,68,0.4)] shadow-sm flex justify-center items-center gap-2 sm:gap-3 group">
                    <span class="material-symbols-outlined text-[14px] sm:text-[16px] group-hover:scale-125 transition-transform shrink-0">fingerprint</span> 
                    <span>[ ACEPTAR Y CEDER DERECHOS ]</span>
                </button>
            </div>
        </div>
    </div>

    <div id="modal-contacto" class="footer-overlay" onclick="closeFooterModal(event, 'modal-contacto')">
        <div class="footer-panel cmd-terminal bracket-box p-0 w-[95%] sm:w-full" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest ml-2 truncate">C:\BIN\TRANSMISSION_PROTOCOL.EXE</span>
                <button onclick="closeFooterModal(event, 'modal-contacto')" class="text-neutral-500 hover:text-red-500 transition-colors ml-auto p-1 shrink-0">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>
            
            <div class="p-4 sm:p-10 overflow-y-auto no-scrollbar bg-[#050505] flex-1 footer-panel-content w-full relative">
                
                <div class="absolute top-4 right-4 sm:top-10 sm:right-10 opacity-[0.03] pointer-events-none">
                    <span class="material-symbols-outlined text-[100px] sm:text-[150px]">radar</span>
                </div>

                <div class="border-b border-neutral-800 pb-3 sm:pb-4 mb-4 sm:mb-6 flex justify-between items-end w-full relative z-10">
                    <div class="w-full">
                        <h3 class="text-base sm:text-xl font-black uppercase tracking-widest text-white flex items-center gap-2 truncate">
                            <span class="material-symbols-outlined text-red-500 animate-pulse drop-shadow-[0_0_5px_rgba(239,68,68,0.5)] shrink-0">cell_tower</span>
                            COMMS_LINK
                        </h3>
                        <div class="flex flex-wrap gap-1.5 sm:gap-2 text-[7px] sm:text-[8px] font-mono text-green-500 mt-2">
                            <span class="border border-green-900/50 bg-green-900/10 px-1">UPLINK: ESTABLISHED</span>
                            <span class="border border-green-900/50 bg-green-900/10 px-1">ENCRYPTION: RSA-4096</span>
                            <span class="border border-green-900/50 bg-green-900/10 px-1 hidden sm:inline">PING: 12ms</span>
                        </div>
                    </div>
                </div>

                <form id="formContacto" onsubmit="transmitirDatos(event)" class="space-y-4 sm:space-y-6 w-full relative z-10">
                    
                    <div class="space-y-1.5 sm:space-y-2 group">
                        <label class="text-[8px] sm:text-[10px] font-mono uppercase text-neutral-500 tracking-[0.1em] px-1 flex justify-between">
                            <span><span class="text-red-500">root@sys</span>:~$ ./set_id</span>
                        </label>
                        <div class="relative w-full flex items-center bg-[#000] border border-neutral-800 focus-within:border-red-500 focus-within:shadow-[inset_0_0_15px_rgba(239,68,68,0.1)] transition-all px-2 sm:px-4">
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 flex items-center hidden sm:flex">
                                <span class="text-green-500">v-tec@comms</span><span class="text-white">:</span><span class="text-blue-400">~/id</span><span class="text-white">$</span>
                            </span>
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 flex items-center sm:hidden text-blue-400">~/id$</span>
                            <input type="text" id="contactoNombre" required class="flex-1 w-full bg-transparent border-none py-2.5 sm:py-4 pr-6 sm:pr-8 font-mono text-[10px] sm:text-sm text-white outline-none placeholder-neutral-700 cmd-input-id" autocomplete="off" placeholder="[Ingresar Identidad]">
                            <span class="absolute right-3 sm:right-4 text-red-500 opacity-0 group-focus-within:opacity-100 transition-opacity blinking-cursor font-mono hidden sm:block"></span>
                        </div>
                    </div>
                    
                    <div class="space-y-1.5 sm:space-y-2 group">
                        <label class="text-[8px] sm:text-[10px] font-mono uppercase text-neutral-500 tracking-[0.1em] px-1 flex justify-between">
                            <span><span class="text-red-500">root@sys</span>:~$ ./set_return_path</span>
                        </label>
                        <div class="relative w-full flex items-center bg-[#000] border border-neutral-800 focus-within:border-red-500 focus-within:shadow-[inset_0_0_15px_rgba(239,68,68,0.1)] transition-all px-2 sm:px-4">
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 flex items-center hidden sm:flex">
                                <span class="text-green-500">v-tec@comms</span><span class="text-white">:</span><span class="text-blue-400">~/mail</span><span class="text-white">$</span>
                            </span>
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 flex items-center sm:hidden text-blue-400">~/mail$</span>
                            <input type="email" id="contactoEmail" required class="flex-1 w-full bg-transparent border-none py-2.5 sm:py-4 pr-6 sm:pr-8 font-mono text-[10px] sm:text-sm text-white outline-none placeholder-neutral-700 cmd-input-email" autocomplete="off" placeholder="[Canal de Retorno]">
                            <span class="absolute right-3 sm:right-4 text-red-500 opacity-0 group-focus-within:opacity-100 transition-opacity blinking-cursor font-mono hidden sm:block"></span>
                        </div>
                    </div>

                    <div class="space-y-1.5 sm:space-y-2 group">
                        <label class="text-[8px] sm:text-[10px] font-mono uppercase text-neutral-500 tracking-[0.1em] px-1 flex justify-between">
                            <span><span class="text-red-500">root@sys</span>:~$ nano data_packet.txt</span>
                        </label>
                        <div class="relative w-full flex items-start bg-[#000] border border-neutral-800 focus-within:border-red-500 focus-within:shadow-[inset_0_0_15px_rgba(239,68,68,0.1)] transition-all px-2 sm:px-4 py-2 sm:py-4">
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 hidden sm:block">
                                <span class="text-green-500">v-tec@comms</span><span class="text-white">:</span><span class="text-blue-400">~/msg</span><span class="text-white">$</span>
                            </span>
                            <span class="pointer-events-none select-none font-mono text-[9px] sm:text-sm shrink-0 mr-1 sm:mr-2 block sm:hidden text-blue-400 mt-1">~/msg$</span>
                            <textarea id="contactoMensaje" rows="3" sm:rows="4" required class="flex-1 w-full bg-transparent border-none font-mono text-[10px] sm:text-sm text-white outline-none resize-none leading-relaxed cmd-input-msg mt-0.5 sm:mt-0" placeholder="[Redactar Transmisión...]"></textarea>
                        </div>
                    </div>

                    <button type="submit" id="btnTransmitir" class="w-full bg-transparent border border-red-600 text-red-500 py-3 sm:py-4 font-mono font-bold text-[9px] sm:text-xs uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all flex justify-center items-center gap-2 shadow-[0_0_15px_rgba(239,68,68,0.1)] hover:shadow-[0_0_20px_rgba(239,68,68,0.5)] group">
                        <span class="material-symbols-outlined text-[14px] sm:text-sm group-hover:translate-x-1 transition-transform">send</span> 
                        [ INICIAR TRANSMISIÓN ]
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        // --- NUEVO: FUNCIÓN AJAX PARA MODIFICAR STOCK EN EL CATÁLOGO (SOLO ADMIN) ---
        function updateQuickStock(id, operation, btn) {
            // Evitar que el clic se propague y abra el enlace del producto accidentalmente
            event.preventDefault();
            event.stopPropagation();

            const btnIcon = btn.innerHTML;
            btn.innerHTML = '<span class="material-symbols-outlined text-sm animate-spin">sync</span>';
            
            const formData = new FormData();
            formData.append('action', 'quick_stock');
            formData.append('id_producto', id);
            formData.append('operacion', operation);

            fetch('index.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                btn.innerHTML = btnIcon; // Restauramos la flecha
                if (data.status === 'success') {
                    
                    // 1. Actualizamos el overlay pequeño del administrador
                    const displays = document.querySelectorAll(`.stock-display-${id}`);
                    displays.forEach(el => el.innerText = data.nuevo_stock);
                    
                    // 2. Actualizamos el letrero público de "DISPONIBLES / AGOTADO" de la tarjeta
                    const bottomText = document.getElementById(`stock-text-${id}`);
                    if (bottomText) {
                        if (data.nuevo_stock > 0) {
                            bottomText.innerText = data.nuevo_stock + ' DISPONIBLES';
                            bottomText.classList.remove('animate-pulse');
                        } else {
                            bottomText.innerText = 'AGOTADO';
                            bottomText.classList.add('animate-pulse');
                        }
                    }
                    
                    showHUDNotification(`STOCK ACTUALIZADO: ${data.nuevo_stock} UNDS`);
                } else {
                    showHUDNotification("ERROR AL ACTUALIZAR STOCK", true);
                }
            })
            .catch(err => {
                btn.innerHTML = btnIcon;
                showHUDNotification("ERROR DE RED O SERVIDOR", true);
            });
        }
        // --------------------------------------------------------

        // --- SOLUCIÓN BUG 1: Prevención XSS en historial. Escapar inyecciones DOM ---
        function escapeHTML(str) {
            return str.replace(/[&<>'"]/g, 
                tag => ({
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    "'": '&#39;',
                    '"': '&quot;'
                }[tag] || tag)
            );
        }

        // --- NUEVA LÓGICA: EXPANSIÓN ANIMADA DE NOTIFICACIONES ---
        function toggleNotif(el) {
            const content = el.querySelector('.notif-content');
            const icon = el.querySelector('.notif-icon');
            if(!content) return;

            if(content.classList.contains('hidden')) {
                // Expandir
                content.classList.remove('hidden');
                setTimeout(() => content.classList.remove('opacity-0'), 10);
                if(icon) {
                    icon.innerText = 'indeterminate_check_box';
                    icon.classList.add('text-red-500', 'drop-shadow-[0_0_5px_rgba(239,68,68,0.8)]');
                }
            } else {
                // Contraer
                content.classList.add('opacity-0');
                if(icon) {
                    icon.innerText = 'add_box';
                    icon.classList.remove('text-red-500', 'drop-shadow-[0_0_5px_rgba(239,68,68,0.8)]');
                }
                setTimeout(() => content.classList.add('hidden'), 300);
            }
        }
        // --------------------------------------------------------

        function openFooterModal(e, modalId) {
            e.preventDefault();
            const modal = document.getElementById(modalId);
            if(modal) modal.classList.add('active');
            document.body.style.overflow = 'hidden'; 
        }

        function closeFooterModal(e, modalId) {
            if(e) e.preventDefault();
            const modal = document.getElementById(modalId);
            if(modal) modal.classList.remove('active');
            document.body.style.overflow = ''; 
        }

        function transmitirDatos(e) {
            e.preventDefault();
            
            const nombre = document.getElementById('contactoNombre').value;
            const email = document.getElementById('contactoEmail').value;
            const mensaje = document.getElementById('contactoMensaje').value;

            const btn = document.getElementById('btnTransmitir');
            const originalHTML = btn.innerHTML;
            btn.innerHTML = '<span class="material-symbols-outlined text-sm animate-spin drop-shadow-[0_0_5px_rgba(255,255,255,0.5)]">sync</span> ENRUTANDO...';
            btn.classList.add('opacity-50', 'pointer-events-none', 'bg-red-600', 'text-white');

            const formData = new FormData();
            formData.append('action', 'enviar_contacto');
            formData.append('nombre', nombre);
            formData.append('email', email);
            formData.append('mensaje', mensaje);

            fetch('index.php', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                showHUDNotification("TRANSMISIÓN ENVIADA AL SERVIDOR V-TEC CON ÉXITO.");
                btn.innerHTML = originalHTML;
                btn.classList.remove('opacity-50', 'pointer-events-none', 'bg-red-600', 'text-white');
                document.getElementById('formContacto').reset();
                closeFooterModal(null, 'modal-contacto');
            })
            .catch(error => {
                showHUDNotification("ERROR DE COMUNICACIÓN. ENLACE INTERRUMPIDO.", true);
                btn.innerHTML = originalHTML;
                btn.classList.remove('opacity-50', 'pointer-events-none', 'bg-red-600', 'text-white');
            });
        }

        // --- SISTEMA DE NOTIFICACIONES HUD ---
        function showHUDNotification(message, isError = false) {
            const toast = document.createElement('div');
            const colorClass = isError ? 'border-red-500 text-red-500 shadow-[0_0_15px_rgba(239,68,68,0.3)]' : 'border-green-500 text-green-500 shadow-[0_0_15px_rgba(34,197,94,0.3)]';
            const icon = isError ? 'warning' : 'check_circle';
            toast.className = `fixed top-20 sm:top-24 right-4 sm:right-6 bg-[#050505] border ${colorClass} p-3 sm:p-4 z-[10000] flex items-center gap-3 font-mono text-[8px] sm:text-[10px] uppercase tracking-widest reveal max-w-[90vw]`;
            toast.innerHTML = `<span class="material-symbols-outlined text-base sm:text-lg shrink-0">${icon}</span> <span>${message}</span>`;
            document.body.appendChild(toast);
            
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-20px)';
                toast.style.transition = 'all 0.4s ease';
                setTimeout(() => toast.remove(), 400);
            }, 3000);
        }

        // --- SISTEMA DE HISTORIAL DE BÚSQUEDA LOCAL ---
        document.addEventListener('DOMContentLoaded', () => {
            const searchInput = document.getElementById('searchInput');
            const searchForm = document.getElementById('searchForm');
            const historyPanel = document.getElementById('searchHistoryPanel');
            const MAX_HISTORY = 5;

            // Leer de la URL actual para guardar
            const urlParams = new URLSearchParams(window.location.search);
            const currentSearch = urlParams.get('search');
            let history = JSON.parse(localStorage.getItem('vtec_search_history')) || [];

            if (currentSearch && currentSearch.trim() !== '') {
                const term = currentSearch.trim().toUpperCase();
                history = history.filter(item => item !== term); // Remover si ya existe para subirlo arriba
                history.unshift(term);
                if (history.length > MAX_HISTORY) history.pop();
                localStorage.setItem('vtec_search_history', JSON.stringify(history));
            }

            function renderHistory() {
                if (history.length === 0) {
                    historyPanel.innerHTML = '<div class="px-4 py-4 text-[9px] font-mono text-neutral-600 uppercase tracking-widest italic">> SIN_REGISTROS</div>';
                    return;
                }
                
                let html = '<div class="px-3 sm:px-4 py-2 text-[7px] sm:text-[8px] font-mono text-red-500 uppercase tracking-widest border-b border-red-900/30 bg-black flex justify-between items-center"><span>> LOG_HISTORIAL</span> <button type="button" id="clearHistoryBtn" class="hover:text-white transition-colors cursor-pointer z-50">[PURGAR]</button></div>';
                
                // SOLUCIÓN BUG 1 CONTINUACIÓN: Aplicar función de sanitización en el renderizado
                history.forEach(term => {
                    const safeTerm = escapeHTML(term);
                    html += `<button type="button" data-term="${safeTerm}" class="history-item w-full text-left px-3 sm:px-4 py-2.5 sm:py-3 text-[9px] sm:text-[10px] font-mono text-neutral-400 hover:text-white hover:bg-red-600/10 hover:border-l-2 hover:border-red-500 transition-all uppercase tracking-widest border-b border-neutral-900/50 flex items-center gap-2 group cursor-pointer z-50"><span class="material-symbols-outlined text-[10px] sm:text-[12px] opacity-50 group-hover:text-red-500 group-hover:opacity-100 transition-all">history</span> <span class="truncate">${safeTerm}</span></button>`;
                });
                
                historyPanel.innerHTML = html;

                // Eventos de click en historial (Extraídos de forma segura con dataset)
                document.querySelectorAll('.history-item').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        const term = e.currentTarget.getAttribute('data-term');
                        searchInput.value = term;
                        searchForm.submit();
                    });
                });

                // Evento purgar
                const clearBtn = document.getElementById('clearHistoryBtn');
                if (clearBtn) {
                    clearBtn.addEventListener('click', (e) => {
                        e.stopPropagation(); // Evitar que se cierre el panel
                        localStorage.removeItem('vtec_search_history');
                        history = [];
                        renderHistory();
                        searchInput.focus();
                    });
                }
            }

            // Mostrar al hacer focus
            searchInput.addEventListener('focus', () => {
                renderHistory();
                historyPanel.classList.remove('hidden');
                historyPanel.classList.add('flex');
            });

            // Ocultar al hacer clic fuera del form
            document.addEventListener('click', (e) => {
                if (!searchForm.contains(e.target)) {
                    historyPanel.classList.add('hidden');
                    historyPanel.classList.remove('flex');
                }
            });
        });
    </script>
</body>

</html>