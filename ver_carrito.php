<?php
// ==============================================================================
// [ BACKEND PHP ] - 1. INICIALIZACIÓN Y CONFIGURACIÓN
// ==============================================================================
include 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$usuario_logueado = isset($_SESSION['usuario']);
$nombre_cliente_actual = htmlspecialchars($_SESSION['usuario'] ?? 'CLIENTE', ENT_QUOTES, 'UTF-8');

// ==============================================================================
// [ BACKEND PHP ] - 2. ACCIONES DEL CARRITO
// ==============================================================================
if (isset($_GET['action']) && $_GET['action'] === 'update_qty' && isset($_GET['id']) && isset($_GET['qty'])) {
    $id_upd = $_GET['id'];
    $qty_upd = min(10, max(1, (int)$_GET['qty']));
    if (isset($_SESSION['carrito'][$id_upd])) {
        $_SESSION['carrito'][$id_upd]['cantidad'] = $qty_upd;
    }
    header("Location: ver_carrito.php");
    exit;
}

if (isset($_GET['ocultar_pedido'])) {
    $id_ocultar = (int)$_GET['ocultar_pedido'];
    if ($usuario_logueado) {
        $id_user_actual = (int)$_SESSION['id_usuario'];
        mysqli_query($conexion, "UPDATE pedidos SET oculto_cliente = 1 WHERE id = $id_ocultar AND id_usuario = $id_user_actual");
    }
    header("Location: ver_carrito.php");
    exit;
}

// ==============================================================================
// [ BACKEND PHP ] - 3. PROCESAMIENTO AJAX (GUARDAR PEDIDO)
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'guardar_pedido') {
    header('Content-Type: application/json');
    if (!$usuario_logueado || empty($_SESSION['carrito'])) {
        echo json_encode(['status' => 'error', 'msg' => 'No autorizado']); exit;
    }
    $id_u = (int)$_SESSION['id_usuario'];
    $total_calc = 0;
    foreach($_SESSION['carrito'] as $it) {
        $total_calc += floatval($it['precio'] ?? 0) * intval($it['cantidad'] ?? 1);
    }
    $detalles_json = mysqli_real_escape_string($conexion, json_encode($_SESSION['carrito']));
    $direccion  = mysqli_real_escape_string($conexion, $_POST['direccion'] ?? '');
    $cp         = mysqli_real_escape_string($conexion, $_POST['cp'] ?? '');
    $telefono   = mysqli_real_escape_string($conexion, $_POST['telefono'] ?? '');
    $referencia = mysqli_real_escape_string($conexion, $_POST['referencia'] ?? '');
    $query_insert = "INSERT INTO pedidos (id_usuario, total, detalles, estado, direccion, cp, telefono, referencia, metodo_pago) VALUES ($id_u, $total_calc, '$detalles_json', 'pendiente', '$direccion', '$cp', '$telefono', '$referencia', 'whatsapp')";
    if(mysqli_query($conexion, $query_insert)) {
        $id_insertado = mysqli_insert_id($conexion);
        $hash_id = strtoupper(substr(hash('crc32', $id_insertado . 'VTEC'), 0, 8));
        $formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);
        unset($_SESSION['carrito']);
        echo json_encode(['status' => 'success', 'id_insertado' => $id_insertado, 'hash_id' => $formatted_id]);
    } else {
        echo json_encode(['status' => 'error', 'msg' => 'Error BD']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'guardar_pedido_tarjeta') {
    header('Content-Type: application/json');
    if (!$usuario_logueado || empty($_SESSION['carrito'])) {
        echo json_encode(['status' => 'error', 'msg' => 'No autorizado']); exit;
    }
    $id_u = (int)$_SESSION['id_usuario'];
    $total_calc = 0;
    foreach($_SESSION['carrito'] as $it) {
        $total_calc += floatval($it['precio'] ?? 0) * intval($it['cantidad'] ?? 1);
    }

    $card_last4  = preg_replace('/\D/', '', $_POST['card_last4']  ?? '');
    $card_tipo   = htmlspecialchars(trim($_POST['card_tipo']   ?? ''), ENT_QUOTES, 'UTF-8');
    $card_nombre = htmlspecialchars(trim($_POST['card_nombre'] ?? ''), ENT_QUOTES, 'UTF-8');

    $payload = $_SESSION['carrito'];
    $payload['__pago'] = [
        'metodo'      => 'tarjeta',
        'card_last4'  => $card_last4,
        'card_tipo'   => $card_tipo,
        'card_nombre' => $card_nombre,
    ];

    $detalles_json = mysqli_real_escape_string($conexion, json_encode($payload));
    $direccion     = mysqli_real_escape_string($conexion, $_POST['direccion']  ?? '');
    $cp            = mysqli_real_escape_string($conexion, $_POST['cp']         ?? '');
    $telefono      = mysqli_real_escape_string($conexion, $_POST['telefono']   ?? '');
    $referencia    = mysqli_real_escape_string($conexion, $_POST['referencia'] ?? '');

    $query_insert = "INSERT INTO pedidos (id_usuario, total, detalles, estado, direccion, cp, telefono, referencia, metodo_pago) VALUES ($id_u, $total_calc, '$detalles_json', 'pendiente', '$direccion', '$cp', '$telefono', '$referencia', 'tarjeta')";

    if(mysqli_query($conexion, $query_insert)) {
        $id_insertado = mysqli_insert_id($conexion);
        $hash_id      = strtoupper(substr(hash('crc32', $id_insertado . 'VTEC'), 0, 8));
        $formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);
        unset($_SESSION['carrito']);
        echo json_encode(['status' => 'success', 'id_insertado' => $id_insertado, 'hash_id' => $formatted_id]);
    } else {
        echo json_encode(['status' => 'error', 'msg' => 'Error BD: ' . mysqli_error($conexion)]);
    }
    exit;
}

// ==============================================================================
// [ BACKEND PHP ] - 4. CONSULTAS BDD Y API DE MONEDA
// ==============================================================================
$mis_pedidos = null;
if ($usuario_logueado) {
    $id_user_actual = (int)$_SESSION['id_usuario'];
    $mis_pedidos = mysqli_query($conexion, "SELECT * FROM pedidos WHERE id_usuario = $id_user_actual AND oculto_cliente = 0 ORDER BY id DESC LIMIT 15");
}

$whatsapp_numero = "526251143677";

$tasa_mxn = 17.00;
if (!isset($_SESSION['tasa_mxn']) || !isset($_SESSION['tasa_time']) || (time() - $_SESSION['tasa_time'] > 3600)) {
    $ctx = stream_context_create(['http' => ['timeout' => 2]]);
    $api_json = @file_get_contents('https://open.er-api.com/v6/latest/USD', false, $ctx);
    if ($api_json !== false) {
        $api_data = json_decode($api_json, true);
        if (json_last_error() === JSON_ERROR_NONE && isset($api_data['rates']['MXN'])) {
            $_SESSION['tasa_mxn'] = floatval($api_data['rates']['MXN']);
            $_SESSION['tasa_time'] = time();
        } else {
            $_SESSION['tasa_time'] = time();
        }
    } else {
        $_SESSION['tasa_time'] = time();
    }
}
if (isset($_SESSION['tasa_mxn'])) {
    $tasa_mxn = floatval($_SESSION['tasa_mxn']);
}
?>
<!DOCTYPE html>
<html lang="es" class="dark">

<head>
<meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Bolsa de Compra | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:opsz,wght,FILL,GRAD@20..48,100..700,0..1,-50..200" rel="stylesheet" />

    <script>
        if (localStorage.getItem('theme') === 'light') { document.documentElement.classList.add('light-theme'); }
        function toggleTheme() {
            const html = document.documentElement;
            const icon = document.getElementById('themeIcon');
            if (html.classList.contains('light-theme')) {
                html.classList.remove('light-theme'); localStorage.setItem('theme', 'dark'); if (icon) icon.innerText = 'light_mode';
            } else {
                html.classList.add('light-theme'); localStorage.setItem('theme', 'light'); if (icon) icon.innerText = 'dark_mode';
            }
        }
        document.addEventListener('DOMContentLoaded', () => {
            const icon = document.getElementById('themeIcon');
            if (localStorage.getItem('theme') === 'light' && icon) { icon.innerText = 'dark_mode'; }
        });
    </script>

<style>
        /* === RESET BASE E IDENTIDAD === */
        *, *::before, *::after { box-sizing: border-box; }
        html, body { max-width: 100vw; overflow-x: hidden !important; width: 100%; margin: 0; padding: 0; }
        ::selection { background-color: #ef4444; color: #ffffff; }

        /* === SCANLINE OVERLAY === */
        body::after {
            content: " ";
            display: block;
            position: fixed;
            top: 0; left: 0; bottom: 0; right: 0;
            background: linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.25) 50%), 
                        linear-gradient(90deg, rgba(255, 0, 0, 0.06), rgba(0, 255, 0, 0.02), rgba(0, 0, 255, 0.06));
            z-index: 100;
            background-size: 100% 2px, 3px 100%;
            pointer-events: none;
            opacity: 0.2;
        }

        /* === GRID BACKGROUND === */
        @keyframes gridScroll {
            0%   { background-position: 0px 0px, 0px 0px, 0px 0px, 0px 0px; }
            100% { background-position: 0px 0px, 0px 0px, 30px 30px, 30px 30px; }
        }
        body {
            background-color: #050505;
            color: #e5e5e5;
            font-family: 'Inter', sans-serif;
            background-image: 
                radial-gradient(circle at 10% 10%, rgba(239, 68, 68, 0.1) 0%, transparent 40%), 
                radial-gradient(circle at 90% 90%, rgba(239, 68, 68, 0.05) 0%, transparent 40%), 
                linear-gradient(rgba(255, 255, 255, 0.02) 1px, transparent 1px), 
                linear-gradient(90deg, rgba(255, 255, 255, 0.02) 1px, transparent 1px);
            background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px;
            background-attachment: fixed;
            animation: gridScroll 4s linear infinite;
        }

        .font-mono { font-family: 'JetBrains Mono', monospace; }

        /* === CMD CURSOR === */
        .cmd-cursor::after {
            content: '█';
            animation: blinkBlock 1s step-start infinite;
            color: #ef4444;
            margin-left: 5px;
            display: inline-block;
            vertical-align: bottom;
        }
        @keyframes blinkBlock { 50% { opacity: 0; } }

        /* === STAGGER LOAD === */
        @keyframes printBlock {
            from { opacity: 0; transform: translateY(-10px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .stagger-load {
            opacity: 0;
            animation: printBlock 0.3s ease-out forwards;
        }

        /* === BRACKET BOXES === */
        .bracket-box { position: relative; }
        .bracket-box::before, .bracket-box::after {
            content: '';
            position: absolute;
            width: 15px; height: 15px;
            border-color: #ef4444;
            border-style: solid;
            transition: all 0.3s ease;
            opacity: 0.5;
            pointer-events: none;
            z-index: 1;
        }
        .bracket-box::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box::after  { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box:hover::before, .bracket-box:hover::after { width: 25px; height: 25px; opacity: 1; }

        .bracket-box-green { position: relative; }
        .bracket-box-green::before, .bracket-box-green::after {
            content: '';
            position: absolute;
            width: 15px; height: 15px;
            border-color: #22c55e;
            border-style: solid;
            transition: all 0.3s ease;
            opacity: 0.5;
            pointer-events: none;
            z-index: 1;
        }
        .bracket-box-green::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box-green::after  { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box-green:hover::before, .bracket-box-green:hover::after { width: 25px; height: 25px; opacity: 1; }

        /* === PANEL CONTAINER === */
        .panel-container {
            background: rgba(10,10,10,0.85);
            backdrop-filter: blur(10px);
            border: 1px solid #1a1a1a;
            box-shadow: 0 10px 40px -10px rgba(0,0,0,0.5);
            transition: all 0.3s ease;
        }

        /* === HOVER ZOOM === */
        .hover-zoom { overflow: hidden; position: relative; }
        .hover-zoom img {
            transition: transform 0.4s cubic-bezier(0.25, 0.46, 0.45, 0.94);
            will-change: transform;
        }
        .hover-zoom:hover img { transform: scale(1.15); }

        /* === NO SCROLLBAR === */
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .no-scrollbar { -ms-overflow-style: none; scrollbar-width: none; }

        /* === LIGHT THEME === */
        html.light-theme { filter: invert(1) hue-rotate(180deg) contrast(1.05); background-color: #ffffff; }
        html.light-theme img, html.light-theme .color-swatch { filter: invert(1) hue-rotate(180deg); }

        /* === CUSTOM SCROLLBAR (historial órdenes) === */
        .orders-scroll { max-height: 500px; overflow-y: auto; scrollbar-width: thin; scrollbar-color: #ef4444 #0a0a0a; }
        .orders-scroll::-webkit-scrollbar { width: 6px; }
        .orders-scroll::-webkit-scrollbar-track { background: #050505; border-left: 1px solid #1a1a1a; }
        .orders-scroll::-webkit-scrollbar-thumb { background: #333; border-radius: 0px; }
        .orders-scroll::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        /* === TARJETA 3D === */
        .card-scene {
            perspective: 1000px;
            width: 100%;
            max-width: 340px;
            height: 200px;
            margin: 0 auto;
        }
        .card-3d {
            width: 100%; height: 100%;
            position: relative;
            transform-style: preserve-3d;
            transition: transform 0.7s cubic-bezier(0.4,0.2,0.2,1);
            cursor: pointer;
        }
        .card-3d.flipped { transform: rotateY(180deg); }
        .card-face {
            position: absolute;
            width: 100%; height: 100%;
            backface-visibility: hidden;
            -webkit-backface-visibility: hidden;
            border-radius: 16px;
            padding: 22px 26px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 20px 60px rgba(0,0,0,0.8), inset 0 1px 0 rgba(255,255,255,0.1);
            overflow: hidden;
        }
        .card-front {
            background: linear-gradient(135deg, #1a0000 0%, #2d0000 30%, #1a0000 60%, #0a0000 100%);
            border: 1px solid rgba(239,68,68,0.3);
        }
        .card-front::before {
            content: '';
            position: absolute;
            top: -60px; right: -60px;
            width: 200px; height: 200px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(239,68,68,0.15) 0%, transparent 70%);
            pointer-events: none;
        }
        .card-front::after {
            content: '';
            position: absolute;
            bottom: -40px; left: -40px;
            width: 150px; height: 150px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(239,68,68,0.08) 0%, transparent 70%);
            pointer-events: none;
        }
        .card-back {
            background: linear-gradient(135deg, #0a0a0a 0%, #1a1a1a 50%, #0a0a0a 100%);
            border: 1px solid rgba(255,255,255,0.1);
            transform: rotateY(180deg);
        }
        .card-chip {
            width: 42px; height: 32px;
            background: linear-gradient(135deg, #d4a843 0%, #f0c860 40%, #b8922e 70%, #d4a843 100%);
            border-radius: 5px;
            border: 1px solid rgba(212,168,67,0.5);
            position: relative;
            overflow: hidden;
        }
        .card-chip::before { content: ''; position: absolute; top: 50%; left: 0; right: 0; height: 1px; background: rgba(0,0,0,0.3); }
        .card-chip::after  { content: ''; position: absolute; left: 50%; top: 0; bottom: 0; width: 1px; background: rgba(0,0,0,0.3); }
        .card-number-display { font-family: 'JetBrains Mono', monospace; font-size: 17px; letter-spacing: 3px; color: #fff; text-shadow: 0 0 10px rgba(239,68,68,0.4); }
        .card-label  { font-family: 'JetBrains Mono', monospace; font-size: 8px; letter-spacing: 2px; text-transform: uppercase; color: rgba(255,255,255,0.4); margin-bottom: 2px; }
        .card-value  { font-family: 'JetBrains Mono', monospace; font-size: 11px; letter-spacing: 1px; color: #fff; }
        .card-logo   { font-family: 'Inter', sans-serif; font-weight: 900; font-style: italic; font-size: 13px; color: rgba(239,68,68,0.9); letter-spacing: -0.5px; }
        .card-stripe { width: 100%; height: 42px; background: linear-gradient(180deg, #1a1a1a 0%, #111 50%, #1a1a1a 100%); margin-bottom: 16px; }
        .card-cvv-strip { background: rgba(255,255,255,0.9); color: #000; font-family: 'JetBrains Mono', monospace; font-size: 13px; letter-spacing: 3px; padding: 6px 12px; text-align: right; width: 100%; }
        .card-network-visa, .card-network-mc { display: flex; }
        .card-network-visa span:first-child, .card-network-mc span:first-child { width: 28px; height: 28px; border-radius: 50%; background: #eb001b; opacity: 0.9; }
        .card-network-visa span:last-child,  .card-network-mc span:last-child  { width: 28px; height: 28px; border-radius: 50%; background: #f79e1b; opacity: 0.9; margin-left: -12px; }

        /* === TABS DE PAGO === */
        .pay-tab { transition: all 0.2s ease; }
        .pay-tab.active      { background: rgba(239,68,68,0.15); border-color: rgba(239,68,68,0.6); color: #ef4444; }
        .pay-tab:not(.active){ background: transparent; border-color: rgba(255,255,255,0.1); color: #6b7280; }

        /* === HISTORIAL DE DIRECCIONES (posicionamiento correcto) === */
        .address-form-wrap { position: relative; }
        #addressHistoryPanel {
            position: absolute;
            top: 0; left: 0;
            width: 100%;
            background: #050505;
            border: 1px solid rgba(239,68,68,0.3);
            box-shadow: 0 15px 40px rgba(0,0,0,0.9), inset 0 0 15px rgba(239,68,68,0.05);
            z-index: 200;
            display: none;
            flex-direction: column;
        }
        #addressHistoryPanel.open { display: flex; }
    </style>
</head>

<body class="antialiased min-h-screen flex flex-col relative z-10">

<div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80 pointer-events-none"></div>

    <nav class="fixed top-0 left-0 w-full z-50 bg-[#0a0a0a]/80 backdrop-blur-md border-b border-neutral-900 shadow-[0_10px_30px_rgba(0,0,0,0.5)]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 py-4 flex items-center justify-between">
            <a href="index.php" class="font-black italic text-xl sm:text-2xl tracking-tighter text-white flex items-center gap-2 sm:gap-3 hover:scale-105 transition-transform group shrink-0">
                <span class="bg-red-600 text-white px-2 py-0.5 text-xs sm:text-sm not-italic border border-red-500 shadow-[0_0_10px_rgba(239,68,68,0.5)] group-hover:shadow-[0_0_15px_rgba(239,68,68,0.8)] transition-shadow">V</span>
                <span class="hidden sm:inline">OGUE-TEC</span>
            </a>
            <div class="flex items-center gap-3 sm:gap-6">
                <button onclick="toggleTheme()" id="themeIcon" class="material-symbols-outlined text-lg text-neutral-500 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all" title="Cambiar Tema">light_mode</button>
                <a href="index.php" class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all flex items-center gap-2 group border border-neutral-800 px-3 py-1.5 bg-[#0a0a0a] hover:border-red-500/50">
                    <span class="material-symbols-outlined text-sm group-hover:-translate-x-1 transition-transform">arrow_back</span>
                    <span class="hidden sm:inline">[ Volver ]</span>
                </a>
            </div>
        </div>
    </nav>

<main class="mt-28 sm:mt-32 max-w-7xl mx-auto px-4 sm:px-6 w-full flex-1 mb-20">

        <header class="mb-8 sm:mb-12 border-b border-neutral-900 pb-6 sm:pb-8 stagger-load" style="animation-delay: 0.1s">
            <div class="flex items-center gap-3 mb-2 cursor-default">
                <div class="w-3 h-3 bg-red-500 rounded-full animate-pulse shadow-[0_0_10px_rgba(239,68,68,0.7)] shrink-0"></div>
                <h1 class="text-3xl sm:text-4xl md:text-6xl font-black uppercase tracking-tighter text-white cmd-cursor">
                    Tu <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Bolsa</span>
                </h1>
            </div>
            <p class="text-neutral-500 font-mono text-[9px] sm:text-[10px] uppercase tracking-[0.2em] mt-3">
                &gt; Revisa tus dispositivos antes de finalizar la orden
            </p>
        </header>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-start">

<div class="lg:col-span-8 space-y-4 sm:space-y-6 min-w-0">
                <?php
                $total = 0;
                $hay_productos = isset($_SESSION['carrito']) && is_array($_SESSION['carrito']) && !empty($_SESSION['carrito']);

                if ($hay_productos):
                    $contador_animacion = 2;
                    foreach ($_SESSION['carrito'] as $indice => $item):
                        if (!is_array($item)) continue;

                        $precio_item   = floatval($item['precio'] ?? 0);
                        $cantidad_item = intval($item['cantidad'] ?? 1);
                        $subtotal_item = $precio_item * $cantidad_item;
                        $total        += $subtotal_item;

                        $nombre_item = $item['nombre'] ?? 'Desconocido';
                        $color_wa    = trim($item['color'] ?? '');
                        $talla_wa    = trim($item['talla'] ?? '');

                        $mostrar_talla = (!empty($talla_wa) && $talla_wa !== 'N/A' && strtolower($talla_wa) !== 'única');
                        $mostrar_color = (!empty($color_wa) && $color_wa !== 'N/A');

                        $specs_wa  = [];
                        if ($mostrar_talla) $specs_wa[] = "Specs: {$talla_wa}";
                        if ($mostrar_color) $specs_wa[] = "Acabado: {$color_wa}";
                        $extras_wa = !empty($specs_wa) ? " (" . implode(" | ", $specs_wa) . ")" : "";

                        $vista_imagen = htmlspecialchars($item['imagen'] ?? '', ENT_QUOTES, 'UTF-8');
                        $vista_nombre = htmlspecialchars($nombre_item, ENT_QUOTES, 'UTF-8');
                        $vista_talla  = htmlspecialchars($talla_wa, ENT_QUOTES, 'UTF-8');
                        $vista_color  = htmlspecialchars($color_wa, ENT_QUOTES, 'UTF-8');
                        $indice_seguro = urlencode((string)$indice);

                        $product_data = json_encode([
                            'nombre'   => $nombre_item,
                            'img'      => $vista_imagen,
                            'extras'   => $extras_wa,
                            'cantidad' => $cantidad_item,
                            'precio'   => number_format($precio_item, 2),
                            'subtotal' => number_format($subtotal_item, 2)
                        ]);
                        ?>

                        <div class="panel-container bracket-box p-3 sm:p-5 flex flex-row items-stretch gap-3 sm:gap-6 relative group border-l-2 border-l-transparent hover:border-l-red-600 stagger-load product-item-whatsapp"
                             data-product='<?php echo htmlspecialchars($product_data, ENT_QUOTES, 'UTF-8'); ?>'
                             style="animation-delay: <?php echo $contador_animacion * 0.1; ?>s">

                            <div class="w-20 sm:w-28 shrink-0 self-stretch bg-[#050505] border border-neutral-800 relative hover-zoom" style="min-height:80px;">
                                <img src="<?php echo $vista_imagen; ?>"
                                     class="w-full h-full object-cover opacity-80 group-hover:opacity-100 transition-opacity absolute inset-0"
                                     loading="lazy"
                                     onerror="this.src='https://placehold.co/400x600/1a1a1a/ef4444?text=ERROR'">
                                <div class="absolute bottom-1 left-1 bg-black/80 px-1 border border-neutral-800 text-[6px] sm:text-[7px] font-mono text-neutral-500 z-10">IDX_0<?php echo $contador_animacion - 1; ?></div>
                            </div>

                            <div class="flex-1 min-w-0 flex flex-col justify-between">
                                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-start gap-1 sm:gap-4">
                                    <div class="min-w-0 flex-1">
                                        <h3 class="text-sm sm:text-xl font-black uppercase tracking-tighter text-white mb-1 sm:mb-2 truncate">&gt; <?php echo $vista_nombre; ?></h3>
                                        <div class="flex flex-wrap items-center gap-2 sm:gap-4 text-[8px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-400">
                                            <?php if ($mostrar_talla || $mostrar_color): ?>
                                                <?php if ($mostrar_talla): ?>
                                                    <p class="flex items-center gap-1 sm:gap-2">Specs: <span class="text-white font-bold border border-neutral-700 bg-[#050505] px-1 sm:px-2 py-0.5 truncate max-w-[80px] sm:max-w-none"><?php echo $vista_talla; ?></span></p>
                                                <?php endif; ?>
                                                <?php if ($mostrar_talla && $mostrar_color): ?><span class="opacity-30 hidden sm:inline">|</span><?php endif; ?>
                                                <?php if ($mostrar_color): ?>
                                                    <p class="flex items-center gap-1 sm:gap-2">Acabado: <span class="inline-block w-3 h-3 sm:w-4 sm:h-4 border border-neutral-500 color-swatch shrink-0" style="background-color: <?php echo $vista_color; ?>;" title="<?php echo $vista_color; ?>"></span></p>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="border border-neutral-800 bg-[#050505] px-2 py-0.5 opacity-60">&gt; BASE_CONFIG</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="flex flex-row sm:flex-col justify-between sm:justify-start sm:items-end gap-1 mt-1 sm:mt-0 shrink-0">
                                        <p class="font-mono font-bold text-red-500 text-sm sm:text-xl drop-shadow-[0_0_5px_rgba(239,68,68,0.4)]">
                                            $<?php echo number_format($precio_item, 2); ?> <span class="text-[8px] sm:text-[10px] text-neutral-500 font-normal">USD</span>
                                        </p>
                                        <p class="font-mono font-bold text-neutral-400 text-[10px] sm:text-sm sm:border-r-2 border-neutral-800 sm:pr-2">
                                            $<?php echo number_format($precio_item * $tasa_mxn, 2); ?> <span class="text-[7px] sm:text-[9px] font-normal uppercase tracking-widest text-neutral-600">MXN</span>
                                        </p>
                                    </div>
                                </div>

                                <div class="flex justify-between items-center mt-3 sm:mt-4 border-t border-neutral-900 pt-3">
                                    <div class="flex items-center gap-2 sm:gap-3 border border-neutral-800 bg-[#050505] px-2 sm:px-3 py-1 sm:py-1.5 shadow-inner">
                                        <span class="text-[8px] sm:text-[9px] font-mono uppercase tracking-widest text-neutral-500 hidden sm:inline">CANT:</span>
                                        <a href="?action=update_qty&id=<?php echo $indice_seguro; ?>&qty=<?php echo max(1, $cantidad_item - 1); ?>"
                                           class="text-neutral-500 hover:text-red-500 transition-colors flex items-center justify-center p-1" title="Disminuir">
                                            <span class="material-symbols-outlined" style="font-size:14px;">remove</span>
                                        </a>
                                        <span class="text-[10px] sm:text-[12px] font-mono font-black text-white w-5 text-center select-none"><?php echo $cantidad_item; ?></span>
                                        <a href="?action=update_qty&id=<?php echo $indice_seguro; ?>&qty=<?php echo $cantidad_item + 1; ?>"
                                           class="text-neutral-500 hover:text-green-500 transition-colors flex items-center justify-center p-1" title="Aumentar">
                                            <span class="material-symbols-outlined" style="font-size:14px;">add</span>
                                        </a>
                                    </div>
                                    <a href="carrito_accion.php?a=eliminar&id=<?php echo $indice_seguro; ?>"
                                       class="text-neutral-600 hover:text-red-500 flex items-center gap-1 sm:gap-2 transition-colors border border-transparent hover:border-red-900/50 px-2 sm:px-3 py-1.5 hover:bg-red-950/20" title="Descartar Hardware">
                                        <span class="material-symbols-outlined" style="font-size:15px;">close</span>
                                        <span class="text-[8px] sm:text-[9px] font-mono font-bold uppercase tracking-widest hidden sm:block">[ Quitar ]</span>
                                    </a>
                                </div>
                            </div>
                        </div>
                        <?php $contador_animacion++; endforeach; else: ?>

                        <div class="panel-container bracket-box p-8 sm:p-20 text-center border-2 border-dashed border-neutral-800 stagger-load" style="animation-delay: 0.2s">
                            <span class="material-symbols-outlined text-4xl sm:text-6xl text-neutral-800 mb-4 sm:mb-6 block animate-pulse">memory</span>
                            <p class="text-neutral-500 font-mono uppercase tracking-[0.2em] text-[9px] sm:text-[10px] mb-6 sm:mb-8">&gt; SYS_MSG: Aún no has agregado ningún dispositivo a tu bolsa.</p>
                            <a href="index.php" class="inline-block bg-white text-black px-6 sm:px-8 py-3 sm:py-4 font-mono font-bold text-[9px] sm:text-[10px] uppercase tracking-[0.2em] hover:bg-red-600 hover:text-white transition-all border border-white hover:border-red-600 shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_20px_rgba(239,68,68,0.5)]">
                                [ Explorar Hardware ]
                            </a>
                        </div>
                <?php endif; ?>

<?php if ($usuario_logueado && $mis_pedidos && mysqli_num_rows($mis_pedidos) > 0): ?>
                    <div class="mt-8 sm:mt-12 stagger-load" style="animation-delay: 0.6s">
                        <div class="border-b border-neutral-900 pb-3 sm:pb-4 mb-4 sm:mb-6">
                            <h2 class="text-[10px] sm:text-[14px] font-mono font-bold uppercase tracking-[0.3em] text-white flex items-center gap-2">
                                <span class="material-symbols-outlined text-green-500 text-base sm:text-lg shrink-0">inventory</span>
                                Mis Órdenes Transmitidas
                            </h2>
                        </div>

                        <div class="orders-scroll space-y-4 sm:space-y-6 pr-2">
                            <?php while ($pedido = mysqli_fetch_assoc($mis_pedidos)):
                                $detalles_arr = !empty($pedido['detalles']) ? json_decode($pedido['detalles'], true) : [];
                                $hash_id      = strtoupper(substr(hash('crc32', $pedido['id'] . 'VTEC'), 0, 8));
                                $formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);
                                // Leer datos de tarjeta desde el JSON de detalles (__pago)
                                $pago_info    = is_array($detalles_arr) ? ($detalles_arr['__pago'] ?? []) : [];
                                $es_tarjeta   = ($pedido['metodo_pago'] ?? '') === 'tarjeta' || ($pago_info['metodo'] ?? '') === 'tarjeta';
                                $card_tipo_d  = htmlspecialchars($pago_info['card_tipo']  ?? '', ENT_QUOTES, 'UTF-8');
                                $card_last4_d = htmlspecialchars($pago_info['card_last4'] ?? '????', ENT_QUOTES, 'UTF-8');
                                if (is_array($detalles_arr)) unset($detalles_arr['__pago']);
                            ?>
                                <div class="panel-container bracket-box-green p-3 sm:p-6 flex flex-col border-l-2 border-l-green-600 hover:bg-[#0a0a0a] transition-colors group">

                                    <div class="flex flex-col sm:flex-row justify-between items-start gap-2 sm:gap-0">
                                        <div>
                                            <p class="font-bold text-white font-mono text-xs sm:text-base uppercase group-hover:text-green-400 transition-colors">&gt; SEQ-<?php echo $formatted_id; ?></p>
                                            <p class="text-[8px] sm:text-[9px] font-mono text-neutral-500">&gt; Emisión: <?php echo $pedido['fecha']; ?></p>
                                            <p class="text-[10px] sm:text-[11px] font-mono text-green-500 font-bold mt-1">
                                                $<?php echo number_format($pedido['total'], 2); ?> USD
                                                <span class="text-neutral-500 text-[8px] sm:text-[9px] font-normal"> // $<?php echo number_format($pedido['total'] * $tasa_mxn, 2); ?> MXN</span>
                                            </p>
                                            <?php if ($es_tarjeta): ?>
                                                <p class="text-[8px] font-mono text-neutral-500 mt-1 flex items-center gap-1">
                                                    <span class="material-symbols-outlined text-blue-400" style="font-size:11px;">credit_card</span>
                                                    <span class="text-blue-400 uppercase"><?php echo $card_tipo_d; ?></span>
                                                    &nbsp;···· <?php echo $card_last4_d; ?>
                                                </p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex flex-row sm:flex-col items-center sm:items-end gap-2 shrink-0">
                                            <span class="text-[9px] sm:text-[10px] font-mono uppercase px-2 sm:px-3 py-1 <?php echo $pedido['estado'] == 'entregado' ? 'bg-green-950/30 text-green-400 border border-green-900/50 shadow-[0_0_10px_rgba(34,197,94,0.2)]' : 'bg-yellow-950/30 text-yellow-400 border border-yellow-900/50 shadow-[0_0_10px_rgba(234,179,8,0.2)] animate-pulse'; ?>">
                                                <?php echo htmlspecialchars($pedido['estado'], ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                            
                                            <div class="flex items-center gap-2 mt-1 sm:mt-2">
                                                <a href="factura.php?id=<?php echo $pedido['id']; ?>" target="_blank"
                                                   class="text-[8px] font-mono text-neutral-500 hover:text-white transition-colors flex items-center gap-1 uppercase tracking-widest border border-transparent hover:border-neutral-500/50 px-1 py-0.5" title="Ver Factura en PDF">
                                                    <span class="material-symbols-outlined" style="font-size:11px;">receipt_long</span> [ Ticket ]
                                                </a>

                                                <?php if ($pedido['estado'] == 'entregado'): ?>
                                                    <a href="?ocultar_pedido=<?php echo $pedido['id']; ?>"
                                                       class="text-[8px] font-mono text-neutral-500 hover:text-red-500 transition-colors flex items-center gap-1 uppercase tracking-widest border border-transparent hover:border-red-900/50 px-1 py-0.5">
                                                        <span class="material-symbols-outlined" style="font-size:11px;">delete_sweep</span> [ Descartar ]
                                                    </a>
                                                <?php endif; ?>
                                            </div>

                                        </div>
                                    </div>

                                    <?php if(!empty($detalles_arr) && is_array($detalles_arr)): ?>
                                        <div class="mt-4 sm:mt-5 pt-3 sm:pt-4 border-t border-green-900/20">
                                            <span class="text-[7px] sm:text-[8px] font-mono uppercase text-green-600/70 tracking-widest mb-2 sm:mb-3 block">&gt; CARGA_ÚTIL (PAYLOAD)</span>
                                            <div class="flex flex-col gap-2">
                                                <?php foreach($detalles_arr as $d_item):
                                                    if(!is_array($d_item)) continue;
                                                    $img    = htmlspecialchars($d_item['imagen'] ?? '', ENT_QUOTES, 'UTF-8');
                                                    $nom    = htmlspecialchars($d_item['nombre'] ?? 'Desconocido', ENT_QUOTES, 'UTF-8');
                                                    $can    = (int)($d_item['cantidad'] ?? 1);
                                                    $pre    = (float)($d_item['precio'] ?? 0);
                                                    $talla  = htmlspecialchars($d_item['talla'] ?? '', ENT_QUOTES, 'UTF-8');
                                                    $color  = htmlspecialchars($d_item['color'] ?? '', ENT_QUOTES, 'UTF-8');
                                                ?>
                                                    <div class="flex items-start sm:items-center gap-3 sm:gap-4 bg-[#050505] border border-neutral-800 p-2 sm:p-3 hover:border-green-500/50 transition-colors">
                                                        <div class="w-10 h-14 sm:w-12 sm:h-12 shrink-0 bg-white border border-neutral-700 p-0.5 sm:p-1 flex justify-center items-center overflow-hidden">
                                                            <img src="<?php echo $img; ?>" class="max-w-full max-h-full object-contain" onerror="this.style.display='none'">
                                                        </div>
                                                        <div class="flex-1 min-w-0 flex flex-col sm:grid sm:grid-cols-12 gap-1 sm:gap-4 sm:items-center">
                                                            <div class="sm:col-span-5">
                                                                <p class="text-[9px] sm:text-[10px] font-mono text-neutral-200 font-bold truncate uppercase" title="<?php echo $nom; ?>"><?php echo $nom; ?></p>
                                                            </div>
                                                            <div class="sm:col-span-4 flex items-center gap-2 sm:gap-3">
                                                                <?php if((!empty($talla) && $talla!=='N/A') || (!empty($color) && $color!=='N/A')): ?>
                                                                    <?php if(!empty($talla) && $talla!=='N/A'): ?>
                                                                        <span class="text-[7px] sm:text-[8px] font-mono text-neutral-500 uppercase border border-neutral-800 bg-[#111] px-1 sm:px-1.5 py-0.5">T: <?php echo $talla; ?></span>
                                                                    <?php endif; ?>
                                                                    <?php if(!empty($color) && $color!=='N/A'): ?>
                                                                        <span class="flex items-center gap-1 text-[7px] sm:text-[8px] font-mono text-neutral-500 uppercase">
                                                                            C: <span class="inline-block w-2 h-2 sm:w-3 sm:h-3 rounded-full border border-neutral-500" style="background-color: <?php echo $color; ?>;" title="<?php echo $color; ?>"></span>
                                                                        </span>
                                                                    <?php endif; ?>
                                                                <?php else: ?>
                                                                    <span class="text-[7px] sm:text-[8px] font-mono text-neutral-600 uppercase italic">STD</span>
                                                                <?php endif; ?>
                                                            </div>
                                                            <div class="sm:col-span-3 text-left sm:text-right mt-1 sm:mt-0">
                                                                <p class="text-[8px] sm:text-[9px] font-mono text-neutral-400">
                                                                    <?php echo $can; ?>x <span class="text-white">$<?php echo number_format($pre, 2); ?></span>
                                                                </p>
                                                            </div>
                                                        </div>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    <?php endif; ?>

                                </div>
                            <?php endwhile; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

<div class="lg:col-span-4 min-w-0">
                <div class="panel-container bracket-box p-5 sm:p-8 lg:sticky lg:top-32 stagger-load" style="animation-delay: <?php echo $hay_productos ? '0.4s' : '0.3s'; ?>">

                    <div class="border-b border-neutral-900 pb-3 sm:pb-4 mb-4 sm:mb-6">
                        <span class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ 0x00F1 ] SYSTEM // ORDER_SUMMARY</span>
                        <h2 class="text-[10px] sm:text-[11px] font-mono font-bold uppercase tracking-[0.3em] text-white flex items-center gap-2 mt-2">
                            <span class="material-symbols-outlined text-red-500 text-sm shrink-0">receipt_long</span>
                            Resumen de la Orden
                        </h2>
                    </div>

                    <div class="space-y-3 sm:space-y-4 mb-6 sm:mb-8">
                        <div class="flex justify-between items-start text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-400">
                            <span>&gt; Subtotal</span>
                            <div class="text-right">
                                <span class="text-white block font-bold" id="totalUSD" data-val="<?php echo $total; ?>">$<?php echo number_format($total, 2); ?> USD</span>
                                <span class="text-neutral-600 text-[8px] sm:text-[9px] block mt-1" id="totalMXN" data-val="<?php echo $total * $tasa_mxn; ?>">$<?php echo number_format($total * $tasa_mxn, 2); ?> MXN</span>
                            </div>
                        </div>
                        <div class="flex justify-between items-center text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-400 mt-4 sm:mt-6">
                            <span>&gt; Costo de Envío</span>
                            <span class="text-green-500 font-bold border border-green-500/30 bg-green-500/10 px-2 py-0.5 shadow-[0_0_10px_rgba(34,197,94,0.2)]">GRATIS</span>
                        </div>
                        <div class="h-px bg-neutral-900 my-4 sm:my-6"></div>
                        <div class="flex flex-col sm:flex-row justify-between sm:items-end gap-2">
                            <span class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-500">&gt; Total a pagar</span>
                            <div class="flex flex-col items-start sm:items-end gap-1">
                                <span class="text-2xl sm:text-3xl font-black text-red-500 tracking-tighter leading-none drop-shadow-[0_0_8px_rgba(239,68,68,0.4)]">
                                    $<?php echo number_format($total, 2); ?> <span class="text-[10px] sm:text-sm font-mono text-neutral-500">USD</span>
                                </span>
                                <span class="text-sm sm:text-lg font-mono font-bold text-neutral-400 tracking-tight border-l-2 border-neutral-800 pl-2">
                                    $<?php echo number_format($total * $tasa_mxn, 2); ?> <span class="text-[7px] sm:text-[9px] font-normal uppercase tracking-widest text-neutral-600">MXN (Aprox)</span>
                                </span>
                            </div>
                        </div>
                        <p class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-600 mt-2">Impuestos incluidos // SIN_RECARGOS</p>
                    </div>

                    <?php if ($hay_productos): ?>
                        <?php if ($usuario_logueado): ?>

                            <div class="border-t border-neutral-900 pt-5 sm:pt-6 mb-5 sm:mb-6">
                                <span class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest block mb-3">&gt; MÉTODO_DE_PAGO</span>
                                <div class="grid grid-cols-2 gap-2 mb-5">
                                    <button type="button" id="tabWhatsapp" onclick="switchPayTab('whatsapp')"
                                        class="pay-tab active border px-3 py-2.5 font-mono font-bold text-[9px] uppercase tracking-widest flex items-center justify-center gap-2">
                                        <span class="material-symbols-outlined text-sm">chat</span> Efectivo
                                    </button>
                                    <button type="button" id="tabTarjeta" onclick="switchPayTab('tarjeta')"
                                        class="pay-tab border px-3 py-2.5 font-mono font-bold text-[9px] uppercase tracking-widest flex items-center justify-center gap-2">
                                        <span class="material-symbols-outlined text-sm">credit_card</span> Tarjeta
                                    </button>
                                </div>

                                <div class="bg-[#050505] border border-neutral-800 p-3 sm:p-4 hover:border-red-600 transition-colors mb-4">
                                    <div class="flex justify-between items-center mb-3 border-b border-neutral-900 pb-2">
                                        <span class="text-[7px] sm:text-[9px] font-mono uppercase text-red-500 tracking-widest">&gt; REQ_LOCALIZACIÓN</span>
                                        <button type="button" onclick="toggleAddressHistory()"
                                            class="text-[7px] sm:text-[8px] font-mono text-neutral-500 hover:text-white transition-colors flex items-center gap-1 bg-[#0a0a0a] border border-neutral-800 hover:border-red-500/50 px-2 py-1">
                                            <span class="material-symbols-outlined" style="font-size:11px;">history</span>
                                            <span class="hidden sm:inline">[ HISTORIAL_LOCALIDADES ]</span>
                                            <span class="sm:hidden">[ HISTORIAL ]</span>
                                        </button>
                                    </div>

                                    <div class="address-form-wrap">
                                        <div id="addressHistoryPanel" class="bracket-box"></div>

                                        <div class="space-y-3">
                                            <div>
                                                <div class="flex justify-between items-end mb-1">
                                                    <label class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; DIRECCIÓN_COMPLETA:</label>
                                                    <span id="dirCounter" class="text-[7px] sm:text-[8px] font-mono text-neutral-600">0/150</span>
                                                </div>
                                                <input type="text" id="envio_direccion" placeholder="Dirección (Calle, Número, Colonia)" autocomplete="off" maxlength="150"
                                                    oninput="updateCounter('envio_direccion','dirCounter',150)"
                                                    class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-2 sm:px-3 py-2 text-xs sm:text-[11px] font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700">
                                            </div>
                                            <div class="grid grid-cols-2 gap-3">
                                                <div>
                                                    <div class="flex justify-between items-end mb-1">
                                                        <label class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; C.P.:</label>
                                                        <span id="cpCounter" class="text-[7px] sm:text-[8px] font-mono text-neutral-600">0/10</span>
                                                    </div>
                                                    <input type="text" id="envio_cp" placeholder="31500" autocomplete="off" maxlength="10"
                                                        oninput="updateCounter('envio_cp','cpCounter',10)"
                                                        class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-2 sm:px-3 py-2 text-xs sm:text-[11px] font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700">
                                                </div>
                                                <div>
                                                    <div class="flex justify-between items-end mb-1">
                                                        <label class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; TELÉFONO:</label>
                                                        <span id="telCounter" class="text-[7px] sm:text-[8px] font-mono text-neutral-600">0/20</span>
                                                    </div>
                                                    <input type="tel" id="envio_telefono" placeholder="Teléfono" autocomplete="off" maxlength="20"
                                                        oninput="updateCounter('envio_telefono','telCounter',20)"
                                                        class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-2 sm:px-3 py-2 text-xs sm:text-[11px] font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700">
                                                </div>
                                            </div>
                                            <div>
                                                <div class="flex justify-between items-end mb-1">
                                                    <label class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; REFERENCIA:</label>
                                                    <span id="refCounter" class="text-[7px] sm:text-[8px] font-mono text-neutral-600">0/250</span>
                                                </div>
                                                <textarea id="envio_referencia" placeholder="Portón negro, frente al parque..." rows="2" maxlength="250"
                                                    oninput="updateCounter('envio_referencia','refCounter',250)"
                                                    class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-2 sm:px-3 py-2 text-xs sm:text-[11px] font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700 resize-none"></textarea>
                                            </div>
                                            <p class="text-[6px] sm:text-[7px] font-mono text-neutral-600 uppercase">&gt; Modifica los campos para registrar una nueva localidad automáticamente al procesar.</p>
                                        </div>
                                    </div>
                                </div>

                                <div id="panelWhatsapp">
                                    <button onclick="procesarOrden()"
                                        class="w-full bg-white text-black py-3 sm:py-4 font-mono font-bold text-[10px] sm:text-[11px] uppercase tracking-[0.2em] flex items-center justify-center gap-2 sm:gap-3 hover:bg-red-600 hover:text-white transition-all border border-white hover:border-red-600 group shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.5)]">
                                        <span class="material-symbols-outlined text-base sm:text-lg group-hover:-translate-y-1 transition-transform shrink-0">memory</span>
                                        [ Transmitir Orden ]
                                    </button>
                                    <a href="https://wa.me/<?php echo $whatsapp_numero; ?>?text=Hola,%20tengo%20una%20duda%20sobre%20mi%20pedido%20en%20VOGUE-TEC." target="_blank"
                                        class="w-full bg-[#050505] text-[#25D366] py-3 sm:py-4 mt-3 font-mono font-bold text-[10px] sm:text-[11px] uppercase tracking-[0.2em] flex items-center justify-center gap-2 sm:gap-3 hover:bg-[#25D366] hover:text-black transition-all border border-[#25D366]/30 hover:border-[#25D366] group shadow-[0_0_15px_rgba(37,211,102,0.05)] hover:shadow-[0_0_25px_rgba(37,211,102,0.4)]">
                                        <span class="material-symbols-outlined text-base sm:text-lg group-hover:-translate-y-1 transition-transform shrink-0">chat</span>
                                        [ Soporte WhatsApp ]
                                    </a>
                                    <p class="text-[7px] sm:text-[8px] font-mono uppercase text-center text-neutral-500 mt-4 tracking-widest flex items-center justify-center gap-1">
                                        <span class="material-symbols-outlined" style="font-size:10px;">lock</span>
                                        Tu orden será gestionada internamente.
                                    </p>
                                </div>

                                <div id="panelTarjeta" class="hidden">
                                    <button onclick="abrirModalTarjeta()"
                                        class="w-full bg-white text-black py-3 sm:py-4 font-mono font-bold text-[10px] sm:text-[11px] uppercase tracking-[0.2em] flex items-center justify-center gap-2 sm:gap-3 hover:bg-red-600 hover:text-white transition-all border border-white hover:border-red-600 group shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.5)]">
                                        <span class="material-symbols-outlined text-base sm:text-lg group-hover:-translate-y-1 transition-transform shrink-0">credit_card</span>
                                        [ Ingresar Datos de Tarjeta ]
                                    </button>
                                    <p class="text-[7px] sm:text-[8px] font-mono uppercase text-center text-neutral-500 mt-4 tracking-widest flex items-center justify-center gap-1">
                                        <span class="material-symbols-outlined" style="font-size:10px;">lock</span>
                                        Entorno simulado // Sin pasarela real.
                                    </p>
                                </div>
                            </div>

                        <?php else: ?>
                            <div class="space-y-4 border-t border-neutral-900 pt-5 sm:pt-6">
                                <div class="bg-red-950/20 border border-red-600/30 p-3 sm:p-4 text-center">
                                    <p class="text-[8px] sm:text-[9px] text-red-500 font-mono uppercase tracking-widest">&gt; AUTH_REQUERIDA: Inicia sesión para finalizar compra.</p>
                                </div>
                                <a href="login.php" class="w-full bg-red-600 text-white py-3 sm:py-4 font-mono font-bold text-[9px] sm:text-[10px] uppercase tracking-[0.2em] flex items-center justify-center gap-2 hover:bg-white hover:text-black transition-all border border-red-600 hover:border-white shadow-[0_0_15px_rgba(239,68,68,0.3)] hover:shadow-[0_0_20px_rgba(255,255,255,0.5)]">
                                    <span class="material-symbols-outlined" style="font-size:15px;">terminal</span>
                                    [ Ingresar a mi cuenta ]
                                </a>
                            </div>
                        <?php endif; ?>

                    <?php else: ?>
                        <button disabled class="w-full bg-[#050505] text-neutral-600 py-3 sm:py-4 font-mono font-bold text-[9px] sm:text-[10px] uppercase tracking-[0.2em] cursor-not-allowed border border-neutral-800">[ BOLSA_VACIA ]</button>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </main>

<footer class="mt-auto border-t border-neutral-900 bg-[#050505] py-8 sm:py-10 px-4 sm:px-8 text-center relative z-20 w-full">
        <div class="max-w-7xl mx-auto flex flex-col items-center gap-3 sm:gap-4">
            <h2 class="font-black uppercase text-2xl sm:text-3xl tracking-tighter text-white opacity-5 select-none">VOGUE-TEC</h2>
            <div class="text-[7px] sm:text-[9px] font-mono uppercase tracking-[0.5em] text-neutral-600 flex flex-wrap justify-center items-center gap-1 sm:gap-2">
                <span class="w-1 h-1 sm:w-1.5 sm:h-1.5 bg-red-500 rounded-full shrink-0"></span>
                <span>VOGUE-TEC &copy; <?php echo date('Y'); ?> // CHECKOUT_SYSTEM</span>
            </div>
        </div>
    </footer>

<div id="sysModal" class="fixed inset-0 z-[1000] hidden items-center justify-center bg-black/90 backdrop-blur-sm opacity-0 transition-opacity duration-300">
        <div class="panel-container bracket-box p-5 sm:p-8 max-w-sm w-[90%] transform scale-95 transition-transform duration-300 flex flex-col items-center text-center" id="sysModalContent">
            <div id="sysModalIcon" class="material-symbols-outlined text-4xl sm:text-5xl mb-3 sm:mb-4"></div>
            <h3 id="sysModalTitle" class="text-base sm:text-lg font-black uppercase tracking-widest text-white mb-2"></h3>
            <p  id="sysModalMsg"   class="text-[10px] sm:text-xs font-mono text-neutral-400 mb-2 leading-relaxed"></p>
            <div id="sysModalExtraBtns" class="mt-2 w-full hidden flex-col gap-2 mb-5 sm:mb-6"></div>
            <button id="sysModalBtn" class="border border-neutral-700 hover:border-white px-5 sm:px-6 py-2 text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-300 hover:text-white transition-all bg-black shadow-sm">
                [ ACEPTAR ]
            </button>
        </div>
    </div>

<div id="cardModal" class="fixed inset-0 z-[1100] items-center justify-center bg-black/95 backdrop-blur-md opacity-0 transition-opacity duration-300" style="display:none;">
        <div class="w-full max-w-md mx-auto px-4 flex flex-col gap-5 max-h-screen overflow-y-auto py-8">

            <div class="flex justify-between items-center">
                <div>
                    <span class="text-[7px] font-mono uppercase text-red-500 tracking-widest">&gt; CARD_PAYMENT_MODULE</span>
                    <h3 class="text-sm font-black uppercase tracking-widest text-white mt-1">Datos de Tarjeta</h3>
                </div>
                <button onclick="cerrarModalTarjeta()" class="material-symbols-outlined text-neutral-500 hover:text-red-500 transition-colors text-xl">close</button>
            </div>

            <div class="card-scene">
                <div class="card-3d" id="cardPreview">
                    <div class="card-face card-front">
                        <div class="flex justify-between items-start relative z-10">
                            <div class="card-chip"></div>
                            <div class="card-logo">VOGUE-TEC</div>
                        </div>
                        <div class="relative z-10">
                            <div class="card-number-display mb-4" id="previewNumber">•••• •••• •••• ••••</div>
                            <div class="flex justify-between items-end">
                                <div>
                                    <div class="card-label">Titular</div>
                                    <div class="card-value" id="previewName">NOMBRE APELLIDO</div>
                                </div>
                                <div class="text-right">
                                    <div class="card-label">Vence</div>
                                    <div class="card-value" id="previewExpiry">MM/AA</div>
                                </div>
                                <div id="previewNetwork" class="card-network-visa">
                                    <span></span><span></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card-face card-back">
                        <div class="card-stripe"></div>
                        <div class="px-4">
                            <div class="card-label mb-1">CVV</div>
                            <div class="card-cvv-strip" id="previewCvv">•••</div>
                        </div>
                        <div class="px-4 pb-2 mt-4">
                            <div class="card-label">Entorno de simulación // No se procesa cargo real</div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="panel-container bracket-box p-5 space-y-4">
                <div>
                    <div class="flex justify-between items-end mb-1">
                        <label class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; NÚMERO_TARJETA:</label>
                        <span id="cardNumCounter" class="text-[7px] font-mono text-neutral-600">0/19</span>
                    </div>
                    <input type="text" id="cardNumber" inputmode="numeric" placeholder="•••• •••• •••• ••••" maxlength="19" autocomplete="cc-number"
                        oninput="formatCardNumber(this); detectNetwork(this.value);"
                        onfocus="flipCard(false)"
                        class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-3 py-2.5 text-sm font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700 tracking-widest">
                </div>
                <div>
                    <div class="flex justify-between items-end mb-1">
                        <label class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">&gt; NOMBRE_TITULAR:</label>
                        <span id="cardNameCounter" class="text-[7px] font-mono text-neutral-600">0/26</span>
                    </div>
                    <input type="text" id="cardName" placeholder="Como aparece en la tarjeta" maxlength="26" autocomplete="cc-name"
                        oninput="updateCounter('cardName','cardNameCounter',26); document.getElementById('previewName').innerText = this.value.toUpperCase() || 'NOMBRE APELLIDO';"
                        onfocus="flipCard(false)"
                        class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-3 py-2.5 text-sm font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700 uppercase">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest block mb-1">&gt; VENCIMIENTO:</label>
                        <input type="text" id="cardExpiry" inputmode="numeric" placeholder="MM/AA" maxlength="5" autocomplete="cc-exp"
                            oninput="formatExpiry(this)"
                            onfocus="flipCard(false)"
                            class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-3 py-2.5 text-sm font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700">
                    </div>
                    <div>
                        <label class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest block mb-1">&gt; CVV:</label>
                        <input type="text" id="cardCvv" inputmode="numeric" placeholder="•••" maxlength="4" autocomplete="cc-csc"
                            oninput="this.value=this.value.replace(/\D/g,''); document.getElementById('previewCvv').innerText = this.value || '•••';"
                            onfocus="flipCard(true)"
                            onblur="flipCard(false)"
                            class="w-full bg-[#0a0a0a] border border-neutral-800 text-white px-3 py-2.5 text-sm font-mono focus:outline-none focus:border-red-500 transition-colors placeholder-neutral-700">
                    </div>
                </div>
                <div class="bg-yellow-950/20 border border-yellow-900/40 p-3 flex items-start gap-2">
                    <span class="material-symbols-outlined text-yellow-500 text-sm shrink-0 mt-0.5">info</span>
                    <p class="text-[8px] font-mono text-yellow-600 uppercase tracking-widest leading-relaxed">
                        Entorno de demostración. No se realiza ningún cargo real. Los datos clave NO se almacenan completos.
                    </p>
                </div>
                <button onclick="procesarOrdenTarjeta()"
                    class="w-full bg-white text-black py-3.5 font-mono font-bold text-[10px] uppercase tracking-[0.2em] flex items-center justify-center gap-2 hover:bg-red-600 hover:text-white transition-all border border-white hover:border-red-600 group shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.5)]">
                    <span class="material-symbols-outlined text-base group-hover:-translate-y-1 transition-transform shrink-0">lock</span>
                    [ Confirmar Pago en Línea ]
                </button>
            </div>
        </div>
    </div>

    <script>
// ==============================================================================
// [ JAVASCRIPT ] - 15. UTILIDADES
// ==============================================================================
        function updateCounter(inputId, counterId, max) {
            const input   = document.getElementById(inputId);
            const counter = document.getElementById(counterId);
            if (!input || !counter) return;
            const current = input.value.length;
            counter.innerText = `${current}/${max}`;
            counter.classList.toggle('text-red-500',     current >= max);
            counter.classList.toggle('text-neutral-600', current < max);
        }

        function updateAllCounters() {
            updateCounter('envio_direccion', 'dirCounter', 150);
            updateCounter('envio_cp',        'cpCounter',   10);
            updateCounter('envio_telefono',  'telCounter',  20);
            updateCounter('envio_referencia','refCounter', 250);
        }

        let reloadAfterModal = false;

        function showSysModal(type, title, message, reload = false, extraHtml = '') {
            reloadAfterModal = reload;
            const modal        = document.getElementById('sysModal');
            const content      = document.getElementById('sysModalContent');
            const icon         = document.getElementById('sysModalIcon');
            const titleEl      = document.getElementById('sysModalTitle');
            const msgEl        = document.getElementById('sysModalMsg');
            const extraContainer = document.getElementById('sysModalExtraBtns');

            content.classList.remove('bracket-box-green');
            icon.classList.remove('text-green-500','text-red-500','text-yellow-500');

            if (type === 'success') {
                content.classList.add('bracket-box-green');
                icon.classList.add('text-green-500');
                icon.innerText = 'check_circle';
            } else if (type === 'error') {
                icon.classList.add('text-red-500');
                icon.innerText = 'error';
            } else {
                icon.classList.add('text-yellow-500');
                icon.innerText = 'warning';
            }

            titleEl.innerText  = '> ' + title;
            msgEl.innerHTML    = message;

            if (extraHtml) {
                extraContainer.innerHTML = extraHtml;
                extraContainer.classList.remove('hidden');
                extraContainer.classList.add('flex');
            } else {
                extraContainer.innerHTML = '';
                extraContainer.classList.add('hidden');
                extraContainer.classList.remove('flex');
            }

            modal.classList.remove('hidden');
            modal.classList.add('flex');
            setTimeout(() => {
                modal.classList.remove('opacity-0');
                content.classList.remove('scale-95');
            }, 10);
        }

        document.getElementById('sysModalBtn').addEventListener('click', () => {
            const modal   = document.getElementById('sysModal');
            const content = document.getElementById('sysModalContent');
            modal.classList.add('opacity-0');
            content.classList.add('scale-95');
            setTimeout(() => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                if (reloadAfterModal) window.location.reload();
            }, 300);
        });

// ==============================================================================
// [ JAVASCRIPT ] - 16. TABS DE PAGO
// ==============================================================================
        function switchPayTab(tab) {
            const tabWa  = document.getElementById('tabWhatsapp');
            const tabTar = document.getElementById('tabTarjeta');
            const panWa  = document.getElementById('panelWhatsapp');
            const panTar = document.getElementById('panelTarjeta');
            if (tab === 'whatsapp') {
                tabWa.classList.add('active');    tabTar.classList.remove('active');
                panWa.classList.remove('hidden'); panTar.classList.add('hidden');
            } else {
                tabTar.classList.add('active');   tabWa.classList.remove('active');
                panTar.classList.remove('hidden');panWa.classList.add('hidden');
            }
        }

// ==============================================================================
// [ JAVASCRIPT ] - 17. MODAL TARJETA 3D
// ==============================================================================
        function abrirModalTarjeta() {
            const dir = (document.getElementById('envio_direccion') || {}).value?.trim() || '';
            const cp  = (document.getElementById('envio_cp')        || {}).value?.trim() || '';
            const tel = (document.getElementById('envio_telefono')  || {}).value?.trim() || '';
            const ref = (document.getElementById('envio_referencia')|| {}).value?.trim() || '';
            if (!dir || !cp || !tel || !ref) {
                showSysModal('error','Datos Incompletos','Por favor, completa TODOS los campos de envío (Dirección, C.P., Teléfono y Referencia) antes de ingresar los datos de tarjeta.', false);
                return;
            }
            const modal = document.getElementById('cardModal');
            modal.style.display = 'flex';
            setTimeout(() => modal.classList.remove('opacity-0'), 10);

            // Resetear campos
            ['cardNumber','cardName','cardExpiry','cardCvv'].forEach(id => {
                const el = document.getElementById(id);
                if (el) el.value = '';
            });
            document.getElementById('previewNumber').innerText = '•••• •••• •••• ••••';
            document.getElementById('previewName').innerText   = 'NOMBRE APELLIDO';
            document.getElementById('previewExpiry').innerText = 'MM/AA';
            document.getElementById('previewCvv').innerText    = '•••';
            document.getElementById('cardNumCounter').innerText  = '0/19';
            document.getElementById('cardNameCounter').innerText = '0/26';
            flipCard(false);
            detectNetwork('');
        }

        function cerrarModalTarjeta() {
            const modal = document.getElementById('cardModal');
            modal.classList.add('opacity-0');
            setTimeout(() => { modal.style.display = 'none'; }, 300);
        }

        document.getElementById('cardModal').addEventListener('click', function(e) {
            if (e.target === this) cerrarModalTarjeta();
        });

        function flipCard(toBack) {
            const card = document.getElementById('cardPreview');
            if (!card) return;
            toBack ? card.classList.add('flipped') : card.classList.remove('flipped');
        }

        function formatCardNumber(input) {
            let val       = input.value.replace(/\D/g,'').substring(0, 16);
            let formatted = val.match(/.{1,4}/g);
            input.value   = formatted ? formatted.join(' ') : val;
            document.getElementById('previewNumber').innerText = input.value || '•••• •••• •••• ••••';
            const raw = input.value.replace(/\s/g,'');
            const cnt = document.getElementById('cardNumCounter');
            cnt.innerText = raw.length + '/16';
            cnt.classList.toggle('text-red-500',     raw.length >= 16);
            cnt.classList.toggle('text-neutral-600', raw.length < 16);
        }

        function formatExpiry(input) {
            let val = input.value.replace(/\D/g,'').substring(0, 4);
            if (val.length >= 3) val = val.substring(0,2) + '/' + val.substring(2);
            input.value = val;
            document.getElementById('previewExpiry').innerText = input.value || 'MM/AA';
        }

        function detectNetwork(value) {
            const num   = value.replace(/\s/g,'');
            const netEl = document.getElementById('previewNetwork');
            let tipo    = 'VISA';
            if (/^4/.test(num)) {
                tipo = 'VISA'; netEl.className = 'card-network-visa'; netEl.innerHTML = '<span></span><span></span>';
            } else if (/^5[1-5]/.test(num) || /^2[2-7]/.test(num)) {
                tipo = 'MASTERCARD'; netEl.className = 'card-network-mc'; netEl.innerHTML = '<span></span><span></span>';
            } else if (/^3[47]/.test(num)) {
                tipo = 'AMEX'; netEl.className = ''; netEl.innerHTML = '<span style="font-size:10px;font-family:\'JetBrains Mono\',monospace;font-weight:bold;color:#d4d4d4;letter-spacing:2px;">AMEX</span>';
            } else {
                netEl.className = 'card-network-visa'; netEl.innerHTML = '<span></span><span></span>';
            }
            return tipo;
        }

// ==============================================================================
// [ JAVASCRIPT ] - 18. HISTORIAL DE LOCALIDADES
// ==============================================================================
        function initAddressHistory() {
            if (!document.getElementById('envio_direccion')) return;
            let history = JSON.parse(localStorage.getItem('vogue_address_history')) || [];
            if (history.length === 0 && localStorage.getItem('vogue_envio_dir')) {
                history.push({
                    dir: localStorage.getItem('vogue_envio_dir') || '',
                    cp:  localStorage.getItem('vogue_envio_cp')  || '',
                    tel: localStorage.getItem('vogue_envio_tel') || '',
                    ref: localStorage.getItem('vogue_envio_ref') || ''
                });
                localStorage.setItem('vogue_address_history', JSON.stringify(history));
            }
            if (history.length > 0) {
                const latest = history[0];
                const dirEl = document.getElementById('envio_direccion');
                if (dirEl && !dirEl.value) {
                    dirEl.value = latest.dir;
                    document.getElementById('envio_cp').value        = latest.cp;
                    document.getElementById('envio_telefono').value  = latest.tel;
                    document.getElementById('envio_referencia').value = latest.ref;
                }
            }
            renderAddressHistory();
            updateAllCounters();
        }

        function saveCurrentAddressToHistory(dir, cp, tel, ref) {
            let history = JSON.parse(localStorage.getItem('vogue_address_history')) || [];
            history = history.filter(item => item.dir.trim().toLowerCase() !== dir.trim().toLowerCase());
            history.unshift({dir, cp, tel, ref});
            if (history.length > 5) history.pop();
            localStorage.setItem('vogue_address_history', JSON.stringify(history));
        }

        function toggleAddressHistory() {
            const panel = document.getElementById('addressHistoryPanel');
            if (!panel) return;
            const isOpen = panel.classList.contains('open');
            if (isOpen) {
                panel.classList.remove('open');
            } else {
                renderAddressHistory();
                panel.classList.add('open');
            }
        }

        function selectAddress(index) {
            let history = JSON.parse(localStorage.getItem('vogue_address_history')) || [];
            if (history[index]) {
                const item = history[index];
                document.getElementById('envio_direccion').value   = item.dir;
                document.getElementById('envio_cp').value          = item.cp;
                document.getElementById('envio_telefono').value    = item.tel;
                document.getElementById('envio_referencia').value  = item.ref;
                updateAllCounters();
            }
            document.getElementById('addressHistoryPanel').classList.remove('open');
        }

        function clearAddressHistory(e) {
            e.stopPropagation();
            localStorage.removeItem('vogue_address_history');
            document.getElementById('envio_direccion').value   = '';
            document.getElementById('envio_cp').value          = '';
            document.getElementById('envio_telefono').value    = '';
            document.getElementById('envio_referencia').value  = '';
            updateAllCounters();
            renderAddressHistory();
        }

        function renderAddressHistory() {
            const panel   = document.getElementById('addressHistoryPanel');
            if (!panel) return;
            let history = JSON.parse(localStorage.getItem('vogue_address_history')) || [];

            if (history.length === 0) {
                panel.innerHTML = '<div style="padding:16px;font-size:9px;font-family:\'JetBrains Mono\',monospace;color:#525252;text-transform:uppercase;letter-spacing:0.1em;">&gt; SIN_REGISTROS_PREVIOS</div>';
                return;
            }

            let html = `<div style="padding:8px 16px;font-size:8px;font-family:'JetBrains Mono',monospace;color:#ef4444;text-transform:uppercase;letter-spacing:0.1em;border-bottom:1px solid rgba(239,68,68,0.2);background:#000;display:flex;justify-content:space-between;align-items:center;">
                <span>&gt; LOC_HISTORIAL</span>
                <button type="button" onclick="clearAddressHistory(event)" style="color:#6b7280;cursor:pointer;background:none;border:none;font-family:inherit;font-size:inherit;text-transform:uppercase;letter-spacing:inherit;padding:0;" onmouseover="this.style.color='#fff'" onmouseout="this.style.color='#6b7280'">[PURGAR]</button>
            </div>`;

            history.forEach((item, index) => {
                html += `<button type="button" onclick="selectAddress(${index})" style="width:100%;text-align:left;padding:10px 16px;font-size:9px;font-family:'JetBrains Mono',monospace;color:#a3a3a3;text-transform:uppercase;letter-spacing:0.05em;border:none;border-bottom:1px solid rgba(255,255,255,0.04);background:transparent;cursor:pointer;display:flex;flex-direction:column;gap:4px;" onmouseover="this.style.background='rgba(239,68,68,0.08)';this.style.color='#fff'" onmouseout="this.style.background='transparent';this.style.color='#a3a3a3'">
                    <span style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%;">${item.dir}</span>
                    <span style="font-size:8px;color:#525252;">C.P: ${item.cp || 'N/A'} | TEL: ${item.tel}</span>
                </button>`;
            });

            panel.innerHTML = html;
        }

        document.addEventListener('click', (e) => {
            const panel = document.getElementById('addressHistoryPanel');
            if (!panel) return;
            const toggleBtn = e.target.closest('[onclick="toggleAddressHistory()"]');
            if (!panel.contains(e.target) && !toggleBtn) {
                panel.classList.remove('open');
            }
        });

        document.addEventListener('DOMContentLoaded', initAddressHistory);

// ==============================================================================
// [ JAVASCRIPT ] - 19. PROCESAMIENTO AJAX (WHATSAPP)
// ==============================================================================
        async function procesarOrden() {
            const direccion  = document.getElementById('envio_direccion')?.value.trim() || '';
            const cp         = document.getElementById('envio_cp')?.value.trim()        || '';
            const telefono   = document.getElementById('envio_telefono')?.value.trim()  || '';
            const referencia = document.getElementById('envio_referencia')?.value.trim()|| '';

            if (!direccion || !cp || !telefono || !referencia) {
                showSysModal('error','Datos Incompletos','Por favor, completa TODOS los campos (Dirección, C.P., Teléfono y Referencia) para gestionar correctamente la entrega.', false);
                return;
            }
            saveCurrentAddressToHistory(direccion, cp, telefono, referencia);

            try {
                const formData = new FormData();
                formData.append('action',    'guardar_pedido');
                formData.append('direccion', direccion);
                formData.append('cp',        cp);
                formData.append('telefono',  telefono);
                formData.append('referencia',referencia);

                const response = await fetch('ver_carrito.php', { method: 'POST', body: formData });
                const result   = await response.json();

                if (result.status === 'success' && result.id_insertado) {
                    const seqId  = 'SEQ-' + (result.hash_id || 'DESCONOCIDO');
                    const waNum  = "<?php echo $whatsapp_numero; ?>";
                    const msgTxt = `Hola VOGUE-TEC, he confirmado mi orden por WhatsApp. Mi código de seguimiento es: ${seqId}. Quedo atento a las instrucciones.`;
                    const waUrl  = `https://wa.me/${waNum}?text=${encodeURIComponent(msgTxt)}`;
                    const waBtn  = `<a href="${waUrl}" target="_blank" onclick="setTimeout(() => window.location.reload(), 500)" class="w-full bg-[#25D366] text-black py-3 font-mono font-bold text-[9px] sm:text-[10px] uppercase tracking-widest text-center flex items-center justify-center gap-2 hover:bg-white transition-colors border border-[#25D366] shadow-[0_0_15px_rgba(37,211,102,0.2)]"><span class="material-symbols-outlined text-sm">chat</span> Notificar por WhatsApp</a>`;
                    showSysModal('success','¡Orden Confirmada!',`Tu pedido se registró correctamente.<br><br>Código de seguimiento:<br><span class="text-lg sm:text-xl text-white font-black drop-shadow-[0_0_5px_rgba(255,255,255,0.5)]">${seqId}</span>`, true, waBtn);
                } else {
                    showSysModal('error', 'Error BD', result.msg || 'Fallo desconocido en la base de datos.', false);
                }
            } catch (error) {
                showSysModal('error','Error Crítico','Fallo de comunicación con el servidor.', false);
            }
        }

// ==============================================================================
// [ JAVASCRIPT ] - 20. PROCESAMIENTO AJAX (TARJETA)
// ==============================================================================
        async function procesarOrdenTarjeta() {
            const direccion  = document.getElementById('envio_direccion')?.value.trim() || '';
            const cp         = document.getElementById('envio_cp')?.value.trim()        || '';
            const telefono   = document.getElementById('envio_telefono')?.value.trim()  || '';
            const referencia = document.getElementById('envio_referencia')?.value.trim()|| '';
            const rawNumber  = document.getElementById('cardNumber')?.value.replace(/\s/g,'') || '';
            const cardName   = document.getElementById('cardName')?.value.trim()        || '';
            const cardExpiry = document.getElementById('cardExpiry')?.value.trim()      || '';
            const cardCvv    = document.getElementById('cardCvv')?.value.trim()         || '';

            if (rawNumber.length < 13 || rawNumber.length > 16) { showSysModal('error','Número Inválido','El número de tarjeta debe tener entre 13 y 16 dígitos.', false); return; }
            if (!cardName)                                        { showSysModal('error','Titular Requerido','Falta el nombre completo del titular.', false); return; }
            if (!/^\d{2}\/\d{2}$/.test(cardExpiry))              { showSysModal('error','Vencimiento Inválido','Formato MM/AA incorrecto.', false); return; }
            if (cardCvv.length < 3)                               { showSysModal('error','CVV Incorrecto','El código de seguridad debe tener mínimo 3 dígitos.', false); return; }

            const card_last4 = rawNumber.slice(-4);
            const card_tipo  = detectNetwork(rawNumber);
            saveCurrentAddressToHistory(direccion, cp, telefono, referencia);

            try {
                const formData = new FormData();
                formData.append('action',      'guardar_pedido_tarjeta');
                formData.append('direccion',   direccion);
                formData.append('cp',          cp);
                formData.append('telefono',    telefono);
                formData.append('referencia',  referencia);
                formData.append('card_last4',  card_last4);
                formData.append('card_tipo',   card_tipo);
                formData.append('card_nombre', cardName);

                const response = await fetch('ver_carrito.php', { method: 'POST', body: formData });
                const result   = await response.json();

                if (result.status === 'success' && result.id_insertado) {
                    const seqId = 'SEQ-' + (result.hash_id || 'ERROR');
                    cerrarModalTarjeta();
                    showSysModal('success','¡Pago Aprobado!',`Tu pago en línea se procesó con éxito (Simulación).<br><br>Código de orden:<br><span class="text-lg sm:text-xl text-white font-black drop-shadow-[0_0_5px_rgba(255,255,255,0.5)]">${seqId}</span>`, true);
                } else {
                    cerrarModalTarjeta();
                    showSysModal('error', 'Error BD', result.msg || 'Fallo desconocido en la base de datos.', false);
                }
            } catch (error) {
                cerrarModalTarjeta();
                showSysModal('error','Error de Red','No hubo respuesta del servidor procesador.', false);
            }
        }
    </script>
</body>
</html>