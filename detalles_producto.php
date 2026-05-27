<?php
include 'config.php';

// SOLUCIÓN BUG 3: Prevención de errores de sesión no inicializada
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$res = mysqli_query($conexion, "SELECT * FROM productos WHERE id = $id");
// SOLUCIÓN BUG 4: Validación de `$res` antes de usar el fetch
$p = $res ? mysqli_fetch_assoc($res) : null;

if (!$p) {
    header("Location: index.php");
    exit();
}

// Validación de Administrador para la interfaz
$es_admin = (isset($_SESSION['rol']) && $_SESSION['rol'] === 'admin');

// --- NUEVO: OBTENER VARIACIONES DE PRECIO Y STOCK ---
$res_variaciones = mysqli_query($conexion, "SELECT * FROM producto_variaciones WHERE id_producto = $id");
$variaciones_array = [];
$variaciones_db = [];

// BLINDAJE: Verificamos que la consulta no devuelva false (pasa si la tabla no existe)
if ($res_variaciones) {
    while ($var = mysqli_fetch_assoc($res_variaciones)) {
        $variaciones_db[] = $var;
        $variaciones_array[$var['nombre']] = [
            'precio' => (float)$var['precio'],
            'stock' => (int)$var['stock']
        ];
    }
}
$tiene_variaciones = count($variaciones_db) > 0;

// --- FIX DINÁMICO: ASIGNAR EL PRECIO BASE Y STOCK A LA PRIMERA VARIACIÓN ---
$stock_final = isset($p['stock']) ? (int)$p['stock'] : 0; // Solución al Warning en línea 1083

if ($tiene_variaciones) {
    $p['precio'] = $variaciones_db[0]['precio'];
    $stock_final = (int)$variaciones_db[0]['stock'];
}

// --- CONVERSIÓN AUTOMÁTICA DE MONEDA (USD A MXN) ---
$tasa_mxn = 17.00; // Valor de fallback (respaldo) por si la API falla

// Verificamos si no hay tasa guardada en sesión o si ya pasó más de 1 hora (3600 segundos)
if (!isset($_SESSION['tasa_mxn']) || (time() - ($_SESSION['tasa_time'] ?? 0) > 3600)) {
    // BLINDAJE: Añadimos un timeout estricto de 2 segundos para evitar que la página se cuelgue si la API falla.
    $ctx = stream_context_create(['http' => ['timeout' => 2]]);
    $api_json = @file_get_contents('https://open.er-api.com/v6/latest/USD', false, $ctx);
    
    if ($api_json !== false) {
        $api_data = json_decode($api_json, true);
        if (isset($api_data['rates']['MXN'])) {
            $_SESSION['tasa_mxn'] = $api_data['rates']['MXN'];
            $_SESSION['tasa_time'] = time();
        }
    }
}

// Aplicamos la tasa de la sesión si existe
if (isset($_SESSION['tasa_mxn'])) {
    $tasa_mxn = $_SESSION['tasa_mxn'];
}
$precio_mxn = $p['precio'] * $tasa_mxn;

// --- LÓGICA PARA ELIMINAR RESEÑA (SOLO ADMIN) ---
if (isset($_GET['del_reseña']) && $es_admin) {
    $id_reseña = (int) $_GET['del_reseña'];

    // Primero obtenemos las fotos para borrarlas del servidor
    $res_fotos = mysqli_query($conexion, "SELECT foto FROM reseñas WHERE id = $id_reseña");
    $reg_fotos = $res_fotos ? mysqli_fetch_assoc($res_fotos) : null;
    
    // SOLUCIÓN BUG 1: Prevención total de Path Traversal asegurando que el directorio real es intocable
    if ($reg_fotos && !empty($reg_fotos['foto'])) {
        $fotos_borrar = explode(',', $reg_fotos['foto']);
        $dir_base = realpath('uploads/reviews/');
        
        if ($dir_base) { // Garantizamos que el directorio base existe
            foreach ($fotos_borrar as $f_ruta) {
                $ruta_limpia = trim($f_ruta);
                if (!empty($ruta_limpia) && file_exists($ruta_limpia)) {
                    $ruta_real = realpath($ruta_limpia);
                    // Chequeo Categórico: Si la ruta resuelta NO inicia con el directorio base blindado, se rechaza
                    if ($ruta_real && strpos($ruta_real, $dir_base) === 0) {
                        unlink($ruta_real);
                    }
                }
            }
        }
    }

    mysqli_query($conexion, "DELETE FROM reseñas WHERE id = $id_reseña");
    header("Location: detalles_producto.php?id=$id&msg=reseña_eliminada");
    exit();
}

// OBTENER IMÁGENES DE LA GALERÍA
$res_galeria = mysqli_query($conexion, "SELECT * FROM productos_imagenes WHERE id_producto = $id");

// SOLUCIÓN BUG 4: Validación de `$res_galeria` contra datos nulos o vacíos
$total_imagenes_galeria = 1;
$todas_las_imagenes = [$p['imagen']];

if ($res_galeria && mysqli_num_rows($res_galeria) > 0) {
    $total_imagenes_galeria += mysqli_num_rows($res_galeria);
    while ($img_gal = mysqli_fetch_assoc($res_galeria)) {
        $todas_las_imagenes[] = $img_gal['ruta_imagen'];
    }
    mysqli_data_seek($res_galeria, 0); // Regresamos el puntero para que el HTML de abajo siga funcionando
}

// FUNCIÓN PARA CORREGIR EL ID DE YOUTUBE
function obtenerYoutubeID($url) {
    if (empty($url)) return '';
    if (strlen($url) == 11) return $url;
    
    $pattern = '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/i';
    if (preg_match($pattern, $url, $match)) {
        return $match[1];
    }
    return $url;
}

$video_id = obtenerYoutubeID($p['video_catwalk'] ?? '');

// --- LÓGICA DE RESEÑAS ACTUALIZADA PARA MÚLTIPLES FOTOS E ID DE USUARIO ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['enviar_reseña'])) {
    if (!isset($_SESSION['usuario'])) {
        header("Location: login.php");
        exit();
    }

    $user_res = $_SESSION['usuario'];
    $id_usuario = (int) ($_SESSION['id_usuario'] ?? 0); 
    $rating = (int) $_POST['rating'];
    
    // Validar rango de estrellas
    if($rating < 1) $rating = 1;
    if($rating > 5) $rating = 5;

    $comentario = mysqli_real_escape_string($conexion, trim($_POST['comentario']));
    $fotos_subidas = [];

    // VALIDACIÓN Y FIX DEL BUG DE RUTAS TRUNCADAS Y RCE (Remote Code Execution)
    if (isset($_FILES['fotos_reseña']) && is_array($_FILES['fotos_reseña']['name'])) {
        $dir = 'uploads/reviews/';
        if (!file_exists($dir))
            mkdir($dir, 0777, true);

        // Lista blanca estricta de extensiones permitidas
        $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        // Lista blanca de tipos MIME para doble capa de seguridad
        $allowed_mime_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

        $count = 0;
        foreach ($_FILES['fotos_reseña']['tmp_name'] as $key => $tmp_name) {
            if ($count >= 5) break; 
            
            if ($_FILES['fotos_reseña']['error'][$key] == 0 && !empty($tmp_name)) {
                $ext = strtolower(pathinfo($_FILES['fotos_reseña']['name'][$key], PATHINFO_EXTENSION));
                $ext = preg_replace('/[^a-z0-9]/', '', $ext); 
                
                // Obtenemos el tipo MIME real del archivo (ignora la extensión enviada por el usuario)
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime_type = finfo_file($finfo, $tmp_name);
                finfo_close($finfo);
                
                // BLINDAJE: Verificamos tanto la extensión como el tipo MIME (Evita subir "shell.php")
                if (in_array($ext, $allowed_exts) && in_array($mime_type, $allowed_mime_types)) {
                    // Genera un string de ~6 caracteres + el key + 2 números aleatorios
                    $nombre_corto = base_convert(time(), 10, 36) . $key . rand(10,99) . "." . $ext;
                    
                    if (move_uploaded_file($tmp_name, $dir . $nombre_corto)) {
                        $fotos_subidas[] = $dir . $nombre_corto;
                        $count++;
                    }
                }
            }
        }
    }

    $foto_ruta_db = implode(',', $fotos_subidas);
    
    // Escapar el usuario por seguridad (Inyección SQL de 2da etapa)
    $user_res_safe = mysqli_real_escape_string($conexion, $user_res);

    mysqli_query($conexion, "INSERT INTO reseñas (id_producto, id_usuario, usuario, estrellas, comentario, foto) 
                             VALUES ($id, $id_usuario, '$user_res_safe', $rating, '$comentario', '$foto_ruta_db')");
    header("Location: detalles_producto.php?id=$id&msg=reseña_ok");
    exit();
}

$query_reseñas = "SELECT r.*, u.usuario AS nombre_actual, u.foto_perfil, u.biografia, u.rol 
                  FROM reseñas r 
                  LEFT JOIN usuarios u ON (r.id_usuario = u.id OR r.usuario = u.usuario) 
                  WHERE r.id_producto = $id 
                  ORDER BY r.fecha DESC";
$reseñas = mysqli_query($conexion, $query_reseñas);

// --- LÓGICA DE PROMEDIO DE ESTRELLAS ---
// SOLUCIÓN BUG 4: Envolver operaciones críticas dependientes de la DB
$total_reseñas = 0;
$total_estrellas = 0;
$promedio_estrellas = 0;

if ($reseñas && mysqli_num_rows($reseñas) > 0) {
    $total_reseñas = mysqli_num_rows($reseñas);
    while ($r = mysqli_fetch_assoc($reseñas)) {
        $total_estrellas += $r['estrellas'];
    }
    // Redondear a la media estrella más cercana (ej: 4.3 -> 4.5, 4.1 -> 4.0)
    $promedio_crudo = $total_estrellas / $total_reseñas;
    $promedio_estrellas = round($promedio_crudo * 2) / 2;
    mysqli_data_seek($reseñas, 0); // Regresamos el puntero para que las tarjetas de abajo se sigan imprimiendo
}
?>
<!DOCTYPE html>
<html lang="es" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?> | VOGUE-TEC</title>
    
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Rounded:opsz,wght,FILL,GRAD@24,400,1,0" rel="stylesheet" />
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1" rel="stylesheet" />

    <script>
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

        document.addEventListener('DOMContentLoaded', () => {
            const icon = document.getElementById('themeIcon');
            if (localStorage.getItem('theme') === 'light' && icon) {
                icon.innerText = 'dark_mode';
            }

            // --- LÓGICA PARA ESCALAMIENTO DINÁMICO DEL TÍTULO ---
            const titleEl = document.querySelector('.dynamic-title');
            if (titleEl) {
                const length = titleEl.innerText.length;
                if (length > 60) {
                    titleEl.style.fontSize = 'clamp(1.2rem, 3vw, 2rem)';
                } else if (length > 30) {
                    titleEl.style.fontSize = 'clamp(1.5rem, 4vw, 2.8rem)';
                }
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

        /* ANIMACIÓN DEL FONDO INFINITO */
        @keyframes gridScroll {
            0% { background-position: 0px 0px, 0px 0px, 0px 0px, 0px 0px; }
            100% { background-position: 0px 0px, 0px 0px, 30px 30px, 30px 30px; }
        }

        body {
            background-color: #050505;
            color: #e5e5e5;
            font-family: 'Inter', sans-serif;
            overflow-x: hidden;
            background-image:
                radial-gradient(circle at 10% 10%, rgba(239, 68, 68, 0.05) 0%, transparent 40%),
                radial-gradient(circle at 90% 90%, rgba(239, 68, 68, 0.02) 0%, transparent 40%),
                linear-gradient(rgba(255, 255, 255, 0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.02) 1px, transparent 1px);
            background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px;
            background-attachment: fixed;
            animation: gridScroll 4s linear infinite;
        }

        .font-mono { font-family: 'JetBrains Mono', monospace; }

        /* --- SCROLLBAR PERSONALIZADO GLOBAL (COPIADO DE INDEX.PHP) --- */
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: #050505; }
        ::-webkit-scrollbar-thumb { background: #262626; }
        ::-webkit-scrollbar-thumb:hover { background: #ef4444; }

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

        /* FIX DE CURSOR PARPADEANTE CON EL TEMA ROJO VOGUE-TEC */
        .typewriter-content::after {
            content: '█';
            display: inline-block;
            width: 8px;
            background-color: transparent;
            color: #ef4444; /* Rojo para hacer match con el sitio */
            vertical-align: baseline;
            margin-left: 2px;
            animation: blinkCursor 1s step-end infinite;
        }

        /* MODIFICACIÓN PARA TEXTOS CONTINUOS MUY LARGOS */
        .typewriter-content, #mainDescOriginal {
            word-wrap: break-word;
            overflow-wrap: break-word;
            word-break: normal; /* Evita que las palabras se corten a la mitad */
            white-space: pre-wrap; /* Respeta saltos de línea y envuelve el texto correctamente */
        }

        @keyframes blinkCursor {
            0%, 100% { opacity: 1; }
            50% { opacity: 0; }
        }

        /* --- NUEVO: EFECTOS EXCLUSIVOS PARA LA TERMINAL VOGUE-TEC --- */
        .vtec-scanline {
            background: linear-gradient(to bottom, rgba(255,255,255,0), rgba(255,255,255,0) 50%, rgba(0,0,0,0.15) 50%, rgba(0,0,0,0.15));
            background-size: 100% 4px;
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 1;
        }
        
        .cmd-input-term {
            caret-color: #4ade80;
        }
        .cmd-input-term::placeholder {
            color: rgba(20, 83, 45, 0.8);
        }

        /* --- EFECTO BRACKETS (HUD) --- */
        .bracket-box { position: relative; }
        .bracket-box::before, .bracket-box::after {
            content: ''; position: absolute; width: 15px; height: 15px;
            border-color: #ef4444; border-style: solid;
            transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20;
        }
        .bracket-box::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box::after { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box:hover::before, .bracket-box:hover::after { width: 25px; height: 25px; opacity: 1; }

        .bracket-box-yellow { position: relative; }
        .bracket-box-yellow::before, .bracket-box-yellow::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #eab308; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; }
        .bracket-box-yellow::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box-yellow::after { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box-yellow:hover::before, .bracket-box-yellow:hover::after { width: 25px; height: 25px; opacity: 1; }

        .panel-container {
            background: rgba(10, 10, 10, 0.85);
            backdrop-filter: blur(10px);
            border: 1px solid #1a1a1a;
            box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.5); 
        }

        /* --- EFECTO ZOOM CON SEGUIMIENTO DE CURSOR (IMAGEN PRINCIPAL) --- */
        .mouse-zoom {
            overflow: hidden;
            position: relative;
            cursor: crosshair;
        }
        
        .mouse-zoom img {
            transition: transform 0.3s ease-out, transform-origin 0.1s linear;
            will-change: transform, transform-origin;
            transform-origin: center center;
            width: 100%;
            height: 100%;
        }

        .mouse-zoom:hover img {
            transform: scale(2.2);
        }

        /* --- EFECTO ZOOM SIMPLE (MINIATURAS) --- */
        .hover-zoom {
            overflow: hidden;
            position: relative;
        }
        
        .hover-zoom img {
            transition: transform 0.4s cubic-bezier(0.25, 0.46, 0.45, 0.94);
            will-change: transform;
        }

        .hover-zoom:hover img {
            transform: scale(1.15);
        }

        /* Efecto Glitch para Titulo */
        .glitch-hover:hover, .cyber-glitch:hover {
            animation: textGlitch 0.2s linear infinite;
        }
        @keyframes textGlitch {
            0% { transform: translate(0); text-shadow: 0 0 0 transparent; }
            20% { transform: translate(-1px, 1px); text-shadow: 1px -1px 0 rgba(239,68,68,0.5); }
            40% { transform: translate(-1px, -1px); text-shadow: -1px 1px 0 rgba(0,255,255,0.5); }
            60% { transform: translate(1px, 1px); text-shadow: 1px 1px 0 rgba(255,255,0,0.5); }
            80% { transform: translate(1px, -1px); text-shadow: -1px -1px 0 rgba(239,68,68,0.5); }
            100% { transform: translate(0); text-shadow: 0 0 0 transparent; }
        }

        .cyber-glitch { position: relative; display: inline-block; }
        .cyber-glitch:hover::before, .cyber-glitch:hover::after {
            content: attr(data-value); position: absolute; top: 0; left: 0; width: 100%; height: 100%; opacity: 0.8; pointer-events: none;
        }
        .cyber-glitch:hover::before { color: #ef4444; z-index: -1; animation: redScanTear 0.2s infinite linear alternate-reverse; }
        .cyber-glitch:hover::after { color: rgba(255, 255, 255, 0.3); z-index: -2; animation: whiteScanTear 0.25s infinite linear alternate-reverse; }

        @keyframes redScanTear {
            0% { clip-path: inset(20% 0 80% 0); transform: translate(-3px, 1px); }
            20% { clip-path: inset(60% 0 10% 0); transform: translate(3px, -1px); }
            40% { clip-path: inset(40% 0 50% 0); transform: translate(-3px, 2px); }
            60% { clip-path: inset(80% 0 5% 0); transform: translate(3px, -2px); }
            80% { clip-path: inset(10% 0 70% 0); transform: translate(-2px, 1px); }
            100% { clip-path: inset(30% 0 50% 0); transform: translate(2px, -1px); }
        }
        @keyframes whiteScanTear {
            0% { clip-path: inset(10% 0 60% 0); transform: translate(2px, -1px); }
            20% { clip-path: inset(30% 0 20% 0); transform: translate(-2px, 1px); }
            40% { clip-path: inset(70% 0 10% 0); transform: translate(1px, -2px); }
            60% { clip-path: inset(20% 0 50% 0); transform: translate(-1px, 2px); }
            80% { clip-path: inset(50% 0 30% 0); transform: translate(2px, 1px); }
            100% { clip-path: inset(5% 0 80% 0); transform: translate(-2px, -1px); }
        }

        /* Código de Barras Falso */
        .css-barcode {
            background: repeating-linear-gradient(90deg, #333, #333 2px, transparent 2px, transparent 4px, #333 4px, #333 5px, transparent 5px, transparent 8px);
            height: 24px; width: 100%; opacity: 0.5;
        }

        /* Selector de Especificaciones */
        .size-option {
            border: 1px solid #262626;
            background: #050505;
            color: #a3a3a3;
            transition: all 0.2s ease;
        }

        .size-option:hover {
            border-color: #ef4444;
            color: white;
            box-shadow: 0 0 10px rgba(239, 68, 68, 0.2);
        }

        .selected-size {
            background: #ef4444 !important;
            border-color: #ef4444 !important;
            color: white !important;
            font-weight: bold;
            box-shadow: 0 0 15px rgba(239, 68, 68, 0.4);
        }

        /* Selector de Color/Chasis */
        .color-option {
            border: 1px solid #262626;
            cursor: pointer;
            transition: transform 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .color-option:hover {
            transform: translateY(-2px);
            border-color: #ef4444;
            box-shadow: 0 5px 15px rgba(239, 68, 68, 0.3);
        }

        .selected-color {
            border-color: white !important;
            outline: 2px solid #ef4444;
            outline-offset: 2px;
        }

        /* Miniaturas de galería interactiva */
        .thumbnail {
            cursor: pointer;
            border: 1px solid #262626;
            transition: all 0.2s ease;
            opacity: 0.5;
        }

        .thumbnail:hover {
            opacity: 0.8;
            border-color: #ef4444;
        }

        .thumb-active {
            border-color: #ef4444 !important;
            opacity: 1 !important;
            box-shadow: 0 0 15px rgba(239, 68, 68, 0.3);
        }

        .reveal {
            animation: reveal 0.6s cubic-bezier(0.2, 1, 0.3, 1) forwards;
            opacity: 0;
            transform: translateY(20px);
        }

        @keyframes reveal {
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        #mainView {
            transition: opacity 0.3s ease;
        }

        /* FIX DE RENDIMIENTO MODALES Y SCROLL */
        .custom-modal {
            display: none;
            position: fixed; 
            inset: 0;
            z-index: 9999; 
            background: rgba(5, 5, 5, 0.98);
            backdrop-filter: blur(5px); 
            align-items: center;
            justify-content: center;
        }

        .custom-modal.active {
            display: flex;
            animation: fadeIn 0.2s ease;
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        /* Reseñas */
        .star-rating {
            display: inline-flex;
            flex-direction: row-reverse;
        }

        .star-rating input {
            display: none;
        }

        .star-rating label {
            color: #262626;
            cursor: pointer;
            font-size: 2rem;
            transition: color 0.2s;
        }

        .star-rating input:checked~label,
        .star-rating label:hover,
        .star-rating label:hover~label {
            color: #ef4444;
            text-shadow: 0 0 10px rgba(239, 68, 68, 0.5);
        }

        textarea { resize: none !important; }

        .preview-badge {
            position: absolute;
            top: -5px;
            right: -5px;
            background: #ef4444;
            border: 1px solid #000;
            width: 20px;
            height: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            z-index: 10;
        }

        .dynamic-title {
            font-size: clamp(2rem, 5vw, 4rem);
            word-wrap: break-word;
            hyphens: auto;
            line-height: 1.1;
            transition: font-size 0.3s ease;
        }

        .no-scrollbar::-webkit-scrollbar { display: none; }

        /* Scrollbars para terminales internas */
        .terminal-scroll::-webkit-scrollbar { width: 6px; height: 6px; }
        .terminal-scroll::-webkit-scrollbar-track { background: transparent; }
        .terminal-scroll::-webkit-scrollbar-thumb { background: #333; }
        .terminal-scroll::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        /* ----- CLASES MÁGICAS PARA MODO CLARO ----- */
        html.light-theme {
            filter: invert(1) hue-rotate(180deg) contrast(1.05);
            background-color: #ffffff;
        }

        html.light-theme img,
        html.light-theme iframe,
        html.light-theme .color-option {
            filter: invert(1) hue-rotate(180deg);
        }

        /* FIX FONDO BLANCO EN MODO CLARO PARA LAS TARJETAS DE PRODUCTOS */
        html.light-theme .keep-white-bg { background-color: #000000 !important; }
        
        /* MANTENER TERMINALES CMD OSCURAS EN MODO CLARO */
        html.light-theme .keep-dark-cmd { filter: invert(1) hue-rotate(180deg) !important; }

        /* ----- OCULTAR FLECHAS NATIVAS DEL INPUT NUMBER ----- */
        input[type="number"]::-webkit-inner-spin-button,
        input[type="number"]::-webkit-outer-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        input[type="number"] { appearance: textfield; }

        /* --- ESTILOS EXTRA PARA LA TERMINAL DE DESCRIPCIÓN (CRT) --- */
        .crt-effect { position: relative; }
        .crt-effect::before {
            content: " ";
            display: block;
            position: absolute;
            top: 0; left: 0; bottom: 0; right: 0;
            background: linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.25) 50%), linear-gradient(90deg, rgba(255, 0, 0, 0.06), rgba(0, 255, 0, 0.02), rgba(0, 0, 255, 0.06));
            z-index: 2;
            background-size: 100% 2px, 3px 100%;
            pointer-events: none;
        }
        .crt-effect::after {
            content: " ";
            display: block;
            position: absolute;
            top: 0; left: 0; bottom: 0; right: 0;
            background: rgba(0, 0, 0, 0.1);
            opacity: 0;
            z-index: 2;
            pointer-events: none;
            animation: crtFlicker 0.15s infinite;
        }
        @keyframes crtFlicker {
            0% { opacity: 0.05; }
            50% { opacity: 0.01; }
            100% { opacity: 0.08; }
        }
        .terminal-text-glow {
            text-shadow: 0 0 8px rgba(39, 201, 63, 0.6);
        }
        .cmd-boot-text {
            animation: bootSequence 2s steps(4, end) forwards;
            opacity: 0;
        }
        @keyframes bootSequence {
            0% { opacity: 0; }
            100% { opacity: 1; }
        }

        /* --- MEJORAS DE ENFOQUE GLOBAL EN COMPONENTES NATIVOS --- */
        input:focus, textarea:focus, select:focus, button:focus {
            outline: none;
        }
    </style>
</head>

<body class="p-4 sm:p-6 md:p-12 antialiased min-h-screen flex flex-col relative z-10">

    <div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80 pointer-events-none"></div>

    <div id="lightbox" class="custom-modal flex-col w-screen h-screen" onclick="closeLightboxArea(event)">
        <button onclick="closeLightboxForce()" class="absolute top-6 right-6 md:top-8 md:right-8 text-neutral-500 hover:text-red-500 transition-colors z-[10000] p-2 bg-black/50 border border-transparent hover:border-red-500/50 rounded-full">
            <span class="material-symbols-outlined text-3xl md:text-4xl block">close</span>
        </button>

        <div class="absolute inset-0 w-full h-full flex items-center justify-center flex-1 pointer-events-none px-4" id="lightboxContent">
            
            <button id="lbPrevBtn" onclick="navigateLightbox(-1, event)" class="absolute left-2 md:left-8 top-1/2 -translate-y-1/2 pointer-events-auto text-neutral-500 hover:text-red-500 hover:scale-110 transition-all z-[10000] p-2 md:p-4 drop-shadow-[0_0_15px_rgba(0,0,0,0.8)]">
                <span class="material-symbols-outlined text-5xl md:text-7xl">chevron_left</span>
            </button>

            <div class="relative group pointer-events-auto max-w-[85vw] max-h-[85vh] flex items-center justify-center">
                
                <div class="absolute -inset-4 md:-inset-6 border border-transparent pointer-events-none z-0">
                    <div class="absolute top-0 left-0 w-6 h-6 md:w-10 md:h-10 border-t-2 border-l-2 border-red-500 opacity-0 group-hover:opacity-100 transition-opacity duration-300 shadow-[-5px_-5px_15px_rgba(239,68,68,0.2)]"></div>
                    <div class="absolute top-0 right-0 w-6 h-6 md:w-10 md:h-10 border-t-2 border-r-2 border-red-500 opacity-0 group-hover:opacity-100 transition-opacity duration-300 shadow-[5px_-5px_15px_rgba(239,68,68,0.2)]"></div>
                    <div class="absolute bottom-0 left-0 w-6 h-6 md:w-10 md:h-10 border-b-2 border-l-2 border-red-500 opacity-0 group-hover:opacity-100 transition-opacity duration-300 shadow-[-5px_5px_15px_rgba(239,68,68,0.2)]"></div>
                    <div class="absolute bottom-0 right-0 w-6 h-6 md:w-10 md:h-10 border-b-2 border-r-2 border-red-500 opacity-0 group-hover:opacity-100 transition-opacity duration-300 shadow-[5px_5px_15px_rgba(239,68,68,0.2)]"></div>
                </div>

                <img id="lightboxImg" class="max-w-full max-h-[85vh] object-contain border border-neutral-800 bg-white shadow-[0_0_40px_rgba(0,0,0,1)] transition-opacity duration-300 relative z-10 p-4" src="" alt="" loading="lazy">
            </div>

            <button id="lbNextBtn" onclick="navigateLightbox(1, event)" class="absolute right-2 md:right-8 top-1/2 -translate-y-1/2 pointer-events-auto text-neutral-500 hover:text-red-500 hover:scale-110 transition-all z-[10000] p-2 md:p-4 drop-shadow-[0_0_15px_rgba(0,0,0,0.8)]">
                <span class="material-symbols-outlined text-5xl md:text-7xl">chevron_right</span>
            </button>
        </div>

        <div id="lightboxCounterContainer" class="absolute bottom-6 md:bottom-8 left-1/2 -translate-x-1/2 font-mono text-[10px] tracking-[0.3em] text-neutral-400 uppercase bg-[#050505] px-6 py-2 border border-neutral-800 shadow-[0_0_15px_rgba(0,0,0,0.8)] z-[10000] flex items-center gap-3">
            <span class="w-1.5 h-1.5 bg-red-500 rounded-full animate-pulse shadow-[0_0_5px_rgba(239,68,68,0.8)]"></span>
            <span>NODE_VIEW: <span id="lightboxCounter" class="text-white font-bold">1 / 1</span></span>
        </div>
    </div>
    
    <div id="userProfileModal" class="custom-modal" onclick="closeUserProfile()">
        <div class="panel-container bracket-box p-0 max-w-sm w-full relative overflow-hidden flex flex-col" onclick="event.stopPropagation()">
            <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center">
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">DOSSIER // DATA_USER</span>
                <button onclick="closeUserProfile()" class="text-neutral-500 hover:text-red-500 transition-colors">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>
            
            <div class="p-6 sm:p-8 flex flex-col items-center text-center mt-2 relative z-10 flex-1">
                <div class="w-24 h-24 sm:w-28 sm:h-28 rounded-full overflow-hidden border border-neutral-700 bg-[#050505] mb-4 sm:mb-6 relative hover-zoom">
                    <img id="modalUserAvatar" src="" class="w-full h-full object-cover hidden" loading="lazy">
                    <div id="modalUserInitial" class="w-full h-full flex items-center justify-center text-4xl font-black font-mono text-neutral-500 hidden"></div>
                </div>

                <h3 id="modalUserName" class="text-xl sm:text-2xl font-black uppercase tracking-tighter text-white mb-2 cyber-glitch" data-value=""></h3>

                <div class="inline-flex items-center gap-2 mb-6 sm:mb-8 border border-neutral-800 bg-[#050505] px-3 py-1 shadow-inner">
                    <span class="w-1.5 h-1.5 bg-green-500 rounded-full animate-pulse shadow-[0_0_8px_rgba(34,197,94,0.8)]"></span>
                    <span id="modalUserRol" class="text-[9px] font-mono uppercase tracking-[0.2em] text-neutral-400"></span>
                </div>

                <div class="w-full border-t border-neutral-900 pt-5 sm:pt-6 mb-4">
                    <p class="text-[9px] text-neutral-600 uppercase font-mono tracking-widest mb-3">> Biografía</p>
                    <div class="bg-[#000] p-4 border border-neutral-800 text-left crt-effect">
                        <p id="modalUserBio" class="text-[#27c93f] font-mono text-xs leading-relaxed uppercase tracking-wide terminal-text-glow typewriter-content"></p>
                    </div>
                </div>
            </div>

            <div class="bg-black p-4 border-t border-neutral-900 w-full relative z-10 flex flex-col items-center">
                <div class="css-barcode mb-1"></div>
                <p id="modalUserUID" class="text-[8px] font-mono text-neutral-600 tracking-[0.4em] uppercase">UID: AWAITING_DATA</p>
            </div>
            <div class="bg-red-600 h-1 w-full absolute bottom-0 left-0 z-20"></div>
        </div>
    </div>

    <div id="sizeGuideModal" class="custom-modal" onclick="toggleSizeGuide()">
        <div class="cmd-terminal bracket-box p-0 max-w-4xl w-full relative max-h-[90vh] flex flex-col" onclick="event.stopPropagation()">
            
            <div class="cmd-header z-10 shrink-0">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest ml-2">C:\SYS_INFO\TECH_SPECS.EXE</span>
                <button onclick="toggleSizeGuide()" class="text-neutral-500 hover:text-red-500 transition-colors ml-auto">
                    <span class="material-symbols-outlined text-[14px] block">close</span>
                </button>
            </div>

            <div id="techSpecsContent" class="bg-[#050505] p-5 sm:p-8 md:p-12 overflow-y-auto no-scrollbar relative z-10 flex-1">
                
                <p class="text-green-500 font-mono text-xs leading-relaxed uppercase tracking-wide mb-6">
                    <span class="text-white">C:\VOGUE-TEC\HARDWARE></span> <span id="cmdInitText" class="typewriter-content"></span>
                </p>

                <div id="specsDataContainer" class="opacity-0 transition-opacity duration-500">
                    <h2 class="text-xl sm:text-2xl font-black uppercase tracking-tighter mb-4 border-b border-neutral-800 pb-4">
                        Matriz de <span class="text-red-500">Gamas</span>
                    </h2>
                    <p class="text-xs font-mono text-neutral-400 mb-6 sm:mb-8 leading-relaxed">
                        > Consulta esta matriz referencial para identificar el segmento de rendimiento adecuado según el perfil de uso y las necesidades operativas. Los valores mostrados son estándares del sector actual.
                    </p>

                    <h2 class="text-xs sm:text-sm font-mono text-neutral-300 uppercase tracking-widest mb-3 sm:mb-4 flex items-center gap-2">
                        <span class="material-symbols-outlined text-red-500 text-lg">laptop_mac</span> Computadoras de Escritorio / Laptops
                    </h2>
                    <div class="border border-neutral-800 bg-[#050505] mb-8 sm:mb-10 overflow-x-auto">
                        <table class="w-full text-left text-[10px] sm:text-xs font-mono text-neutral-300 min-w-[500px] sm:min-w-[600px]">
                            <thead class="bg-[#0a0a0a] text-neutral-500 border-b border-neutral-800 uppercase tracking-wider">
                                <tr>
                                    <th class="p-3 sm:p-4 text-red-500">Clasificación</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800">Perfil de Uso Recomendado</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800 text-center">Almacenamiento</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800 text-center">RAM</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-800">
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Gama de Entrada</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Ofimática básica, navegación web, reproducción multimedia.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">256GB SSD</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">8GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Gama Media</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Diseño gráfico ligero, programación estudiantil, gaming casual.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">512GB NVMe</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">16GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Gama Alta</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Edición de video profesional, gaming AAA, modelado 3D estándar.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">1TB NVMe</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">32GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest text-red-400">Entusiasta / Ultra</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Entrenamiento IA, renderizado 3D complejo, servidores locales.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">2TB+ NVMe Gen4/5</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">64GB+</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <h3 class="text-xs sm:text-sm font-mono text-neutral-300 uppercase tracking-widest mb-3 sm:mb-4 flex items-center gap-2">
                        <span class="material-symbols-outlined text-red-500 text-lg">smartphone</span> Dispositivos Móviles / Tablets
                    </h3>
                    <div class="border border-neutral-800 bg-[#050505] overflow-x-auto">
                        <table class="w-full text-left text-[10px] sm:text-xs font-mono text-neutral-300 min-w-[500px] sm:min-w-[600px]">
                            <thead class="bg-[#0a0a0a] text-neutral-500 border-b border-neutral-800 uppercase tracking-wider">
                                <tr>
                                    <th class="p-3 sm:p-4 text-red-500">Clasificación</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800">Perfil de Uso Recomendado</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800 text-center">Almacenamiento</th>
                                    <th class="p-3 sm:p-4 border-l border-neutral-800 text-center">RAM</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-800">
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Básica (Lite)</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Mensajería, redes sociales, llamadas y apps esenciales.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">64GB - 128GB</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">4GB - 6GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Estándar (Base)</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Multitarea fluida, fotografía casual, streaming HD.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">256GB</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">8GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest">Avanzada (Pro)</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Juegos exigentes, fotografía computacional, grabación 4K.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">512GB</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">12GB</td>
                                </tr>
                                <tr class="hover:bg-neutral-900 transition-colors">
                                    <td class="p-3 sm:p-4 font-bold text-white uppercase tracking-widest text-red-400">Premium (Ultra/Max)</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800">Creación de contenido móvil, edición de video pesada, multitarea extrema.</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center font-bold">1TB+</td>
                                    <td class="p-3 sm:p-4 border-l border-neutral-800 text-center text-neutral-400">16GB+</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="bg-red-600 h-1 absolute bottom-0 inset-x-0 z-20 pointer-events-none"></div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto w-full relative">
        <nav class="mb-8 sm:mb-12 border-b border-neutral-900 pb-4 sm:pb-6 flex justify-between items-center relative z-10 gap-4">
            <a href="index.php" class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 hover:text-white transition-colors flex items-center gap-2 group bg-black/50 border border-neutral-800 px-3 py-2 backdrop-blur-sm hover:border-red-500/50 shrink-0">
                <span class="material-symbols-outlined text-sm group-hover:-translate-x-1 transition-transform">arrow_back</span>
                <span class="hidden sm:inline">Abortar_Inspección</span>
                <span class="sm:hidden">Volver</span>
            </a>

            <div class="flex items-center gap-3 w-auto justify-end shrink-0">
                <?php if ($es_admin): ?>
                    <a href="admin_productos.php" class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-red-500 hover:bg-red-500 hover:text-white border border-red-500 hover:shadow-[0_0_15px_rgba(239,68,68,0.3)] px-2 sm:px-3 py-1.5 transition-all flex items-center gap-1 shrink-0 bg-black/50 backdrop-blur-sm">
                        <span class="material-symbols-outlined text-[12px] sm:text-[14px]">admin_panel_settings</span> <span class="hidden sm:inline">ROOT</span><span class="sm:hidden">ROOT</span>
                    </a>
                <?php endif; ?>
                <button onclick="toggleTheme()" id="themeIcon" class="material-symbols-outlined text-lg text-neutral-500 hover:text-red-500 transition-colors bg-black/50 border border-neutral-800 p-2 backdrop-blur-sm shrink-0" title="Cambiar Tema">
                    light_mode
                </button>
            </div>
        </nav>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 sm:gap-12 lg:gap-20 items-start">

            <div class="space-y-6 reveal min-w-0" style="animation-delay: 0.1s">
                <div class="aspect-[4/5] sm:aspect-square lg:aspect-[4/5] bg-white border border-neutral-800 relative mouse-zoom cursor-pointer bracket-box keep-white-bg" onclick="openGalleryLightbox()" title="Haz clic para ver la galería completa">
                    <div class="absolute top-4 left-4 z-10 bg-red-600 text-white px-3 py-1 text-[9px] font-mono font-bold uppercase flex items-center gap-2 shadow-[0_0_15px_rgba(239,68,68,0.4)]">
                        <span class="w-1.5 h-1.5 bg-white rounded-full animate-pulse"></span>
                        Disponible
                    </div>
                    
                    <div class="absolute top-4 right-4 z-10 bg-black/60 text-white p-2 border border-neutral-700 opacity-0 transition-opacity duration-300 pointer-events-none" id="expandIcon">
                        <span class="material-symbols-outlined text-sm">fullscreen</span>
                    </div>

                    <img id="mainView" src="<?php echo htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-contain p-4" alt="<?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?>" loading="eager">
                </div>

                <div class="relative w-full group/slider min-w-0">
                    <?php if ($total_imagenes_galeria >= 7): ?>
                    <button type="button" onclick="scrollGallery(-1, 'mainGallery')" class="absolute left-0 top-1/2 -translate-y-1/2 z-10 bg-black/90 border border-neutral-800 text-neutral-400 w-8 h-12 flex items-center justify-center opacity-0 group-hover/slider:opacity-100 transition-all hover:border-red-500 hover:text-red-500 hover:shadow-[0_0_15px_#050505] hidden md:flex">
                        <span class="material-symbols-outlined">chevron_left</span>
                    </button>
                    <?php endif; ?>

                    <div id="mainGallery" class="flex flex-nowrap gap-3 sm:gap-4 overflow-x-auto pb-4 pt-2 no-scrollbar w-full min-w-0 snap-x snap-mandatory scroll-smooth relative">
                        <div onclick="changeView('<?php echo htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'); ?>', this)" class="thumbnail thumb-active flex-shrink-0 w-16 h-24 sm:w-20 sm:h-28 bg-white hover-zoom snap-start keep-white-bg">
                            <img src="<?php echo htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-contain p-2" loading="lazy">
                        </div>
                        <?php 
                        // SOLUCIÓN BUG 5: Evita Fatal Error/Warning al renderizar HTML si el query falló
                        if ($res_galeria && mysqli_num_rows($res_galeria) > 0):
                            mysqli_data_seek($res_galeria, 0);
                            while ($img_gal = mysqli_fetch_assoc($res_galeria)): 
                        ?>
                            <div onclick="changeView('<?php echo htmlspecialchars($img_gal['ruta_imagen'], ENT_QUOTES, 'UTF-8'); ?>', this)" class="thumbnail flex-shrink-0 w-16 h-24 sm:w-20 sm:h-28 bg-white hover-zoom snap-start keep-white-bg">
                                <img src="<?php echo htmlspecialchars($img_gal['ruta_imagen'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-contain p-2" loading="lazy">
                            </div>
                        <?php 
                            endwhile;
                        endif; 
                        ?>
                    </div>

                    <?php if ($total_imagenes_galeria >= 7): ?>
                    <button type="button" onclick="scrollGallery(1, 'mainGallery')" class="absolute right-0 top-1/2 -translate-y-1/2 z-10 bg-black/90 border border-neutral-800 text-neutral-400 w-8 h-12 flex items-center justify-center opacity-0 group-hover/slider:opacity-100 transition-all hover:border-red-500 hover:text-red-500 hover:shadow-[0_0_15px_#050505] hidden md:flex">
                        <span class="material-symbols-outlined">chevron_right</span>
                    </button>
                    <?php endif; ?>
                </div>

                <?php if (!empty($video_id)): ?>
                    <div class="panel-container bracket-box p-0 mt-6 sm:mt-8 overflow-hidden">
                        <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center z-10">
                            <span class="text-[8px] sm:text-[9px] font-mono uppercase text-red-500 tracking-widest flex items-center gap-2 drop-shadow-[0_0_8px_rgba(239,68,68,0.5)]">
                                <span class="material-symbols-outlined text-xs sm:text-sm">play_circle</span>
                                TRANSMISIÓN // HARDWARE_SHOWCASE
                            </span>
                        </div>
                        <div class="p-4 sm:p-6">
                            <div class="aspect-video bg-black border border-neutral-800 relative shadow-inner">
                                <iframe class="w-full h-full absolute inset-0" src="https://www.youtube.com/embed/<?php echo htmlspecialchars($video_id, ENT_QUOTES, 'UTF-8'); ?>?rel=0&modestbranding=1" frameborder="0" allowfullscreen loading="lazy"></iframe>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <div class="flex flex-col reveal" style="animation-delay: 0.2s">
                <div class="panel-container bracket-box p-0 overflow-hidden flex flex-col relative">
                    <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center z-10">
                        <span class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">OBJ_DETAIL // ID: <?php echo str_pad($id, 4, '0', STR_PAD_LEFT); ?></span>
                        <div class="flex items-center gap-1">
                            <span class="w-1.5 h-1.5 bg-green-500 rounded-full animate-pulse"></span>
                            <span class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">STATUS: ONLINE</span>
                        </div>
                    </div>

                    <div class="p-5 sm:p-8 md:p-10 relative z-10">
                        <div class="space-y-4 mb-6 sm:mb-8 border-b border-neutral-900 pb-6 sm:pb-8">
                            
                            <div class="flex items-center gap-2 mb-2">
                                <div class="flex text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.5)]">
                                    <?php 
                                    for ($i = 1; $i <= 5; $i++) {
                                        if ($i <= floor($promedio_estrellas)) {
                                            echo '<span class="material-symbols-rounded text-[14px] sm:text-[16px] text-red-500">star</span>';
                                        } elseif ($i - 0.5 <= $promedio_estrellas) {
                                            echo '<span class="material-symbols-rounded text-[14px] sm:text-[16px] text-red-500">star_half</span>';
                                        } else {
                                            echo '<span class="material-symbols-rounded text-[14px] sm:text-[16px] text-neutral-700">star</span>';
                                        }
                                    }
                                    ?>
                                </div>
                                <span class="text-[8px] sm:text-[9px] font-mono text-neutral-400 tracking-widest uppercase mt-0.5">
                                    <?php echo $total_reseñas > 0 ? number_format($promedio_estrellas, 1) . ' / 5.0 (' . $total_reseñas . ' REGISTROS)' : '[ SIN EVALUACIONES ]'; ?>
                                </span>
                            </div>

                            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-3 sm:gap-0">
                                <span class="text-neutral-500 font-mono text-[9px] sm:text-[10px] uppercase tracking-[0.3em] border border-neutral-800 bg-black/50 px-2 py-1 inline-block shadow-inner w-full sm:w-auto text-center sm:text-left">
                                    > Categoría // <?php echo htmlspecialchars($p['categoria'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                                
                                <button onclick="toggleSizeGuide()" class="text-[9px] sm:text-[10px] text-neutral-400 font-mono hover:text-red-500 hover:border-red-500/50 transition-all flex items-center gap-1 border border-neutral-800 bg-black/50 px-3 py-1 shadow-inner w-full sm:w-auto justify-center">
                                    <span class="material-symbols-outlined text-[14px]">memory</span>
                                    [ MATRIZ DE GAMAS ]
                                </button>
                            </div>

                            <h1 class="dynamic-title font-black uppercase tracking-tighter text-white glitch-hover cursor-default">
                                <?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </h1>

                            <div class="flex flex-col gap-2 mt-4">
                                <div class="flex items-end gap-3 sm:gap-4">
                                    <p id="displayPrecioUSD" class="text-2xl sm:text-3xl font-mono text-red-500 font-bold tracking-tight drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">
                                        $<?php echo number_format($p['precio'], 2); ?>
                                    </p>
                                    <span class="text-neutral-500 text-[10px] sm:text-xs font-mono uppercase pb-1 tracking-widest">USD</span>
                                </div>
                                <div class="flex items-end gap-2 sm:gap-3 border-l-2 border-neutral-800 pl-3">
                                    <p id="displayPrecioMXN" class="text-lg sm:text-xl font-mono text-neutral-400 font-bold tracking-tight">
                                        $<?php echo number_format($precio_mxn, 2); ?>
                                    </p>
                                    <span class="text-neutral-600 text-[8px] sm:text-[9px] font-mono uppercase pb-0.5 sm:pb-1 tracking-widest">MXN (Aprox)</span>
                                </div>
                            </div>
                        </div>

                        <?php if ($tiene_variaciones || !empty($p['tallas'])): ?>
                        <div class="mb-8 sm:mb-10">
                            <div class="mb-3 sm:mb-4">
                                <p class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-500">> Especificaciones_HW:</p>
                            </div>
                            <div class="flex flex-wrap gap-2 sm:gap-3">
                                <?php
                                if ($tiene_variaciones) {
                                    foreach ($variaciones_db as $v) {
                                        echo '<button onclick="selectSize(this)" data-spec="' . htmlspecialchars($v['nombre'], ENT_QUOTES, 'UTF-8') . '" class="size-option h-10 sm:h-12 min-w-[3rem] px-3 sm:px-4 font-mono text-[10px] sm:text-xs uppercase flex items-center justify-center">' . htmlspecialchars($v['nombre'], ENT_QUOTES, 'UTF-8') . '</button>';
                                    }
                                } else {
                                    $tallas = explode(',', $p['tallas']);
                                    foreach ($tallas as $t) {
                                        if(trim($t) == '') continue;
                                        echo '<button onclick="selectSize(this)" data-spec="' . htmlspecialchars(trim($t), ENT_QUOTES, 'UTF-8') . '" class="size-option h-10 sm:h-12 min-w-[3rem] px-3 sm:px-4 font-mono text-[10px] sm:text-xs uppercase flex items-center justify-center">' . htmlspecialchars(trim($t), ENT_QUOTES, 'UTF-8') . '</button>';
                                    }
                                }
                                ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($p['colores'])): ?>
                        <div class="mb-8 sm:mb-12">
                            <p class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-500">> Acabado_Chasis:</p>
                            <div class="flex flex-wrap gap-3 sm:gap-4">
                                <?php
                                $colores = explode(',', $p['colores']);
                                foreach ($colores as $c): 
                                    if(trim($c) == '') continue;
                                ?>
                                    <button onclick="selectColor(this, '<?php echo htmlspecialchars(trim($c), ENT_QUOTES, 'UTF-8'); ?>')" class="color-option w-8 h-8 sm:w-10 sm:h-10" style="background-color: <?php echo htmlspecialchars(trim($c), ENT_QUOTES, 'UTF-8'); ?>;" title="<?php echo htmlspecialchars(trim($c), ENT_QUOTES, 'UTF-8'); ?>"></button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="mb-8 sm:mb-10 flex flex-wrap items-center gap-3 sm:gap-4">
                            <label for="cantidad_prod" class="text-[9px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-500">> Unidades:</label>
                            
                            <div class="flex items-center border border-neutral-800 bg-[#050505] focus-within:border-red-500 focus-within:shadow-[0_0_10px_rgba(239,68,68,0.2)] transition-all">
                                <button type="button" onclick="cambiarCantidad(-1)" class="w-8 sm:w-10 py-1.5 sm:py-2 flex items-center justify-center text-neutral-500 hover:text-red-500 hover:bg-neutral-900 transition-all">
                                    <span class="material-symbols-outlined text-[16px] sm:text-[18px]">remove</span>
                                </button>
                                
                                <input type="number" id="cantidad_prod" value="1" min="1" max="10" 
                                    oninput="this.value = !!this.value && Math.abs(this.value) > 0 ? Math.min(parseInt(this.max) || 10, Math.abs(this.value)) : null;"
                                    onblur="if(!this.value || this.value < 1) this.value = 1;"
                                    class="w-10 sm:w-12 bg-transparent text-white font-mono text-[10px] sm:text-sm text-center outline-none">
                                
                                <button type="button" onclick="cambiarCantidad(1)" class="w-8 sm:w-10 py-1.5 sm:py-2 flex items-center justify-center text-neutral-500 hover:text-red-500 hover:bg-neutral-900 transition-all">
                                    <span class="material-symbols-outlined text-[16px] sm:text-[18px]">add</span>
                                </button>
                            </div>
                            
                            <div class="flex-1 min-w-[80px]">
                                <span class="text-[8px] md:text-[10px] font-mono text-red-500 font-bold leading-tight whitespace-nowrap <?php echo $stock_final == 0 ? 'animate-pulse' : ''; ?>" id="stockDisplay">
                                    <?php echo $stock_final > 0 ? (int)$stock_final . ' DISPONIBLES' : 'AGOTADO'; ?>
                                </span>
                            </div>
                        </div>

                        <button id="btnEjecutarCompra" onclick="addToCart(<?php echo $p['id']; ?>)" class="w-full bg-red-600 text-white border border-red-500 py-4 sm:py-5 font-mono font-bold text-[10px] sm:text-xs uppercase tracking-[0.2em] hover:bg-white hover:text-black hover:border-white transition-all flex items-center justify-center gap-2 sm:gap-3 shadow-[0_0_15px_rgba(239,68,68,0.3)] hover:shadow-[0_0_25px_rgba(255,255,255,0.5)] active:scale-95 cursor-pointer">
                            <span class="material-symbols-outlined text-base sm:text-lg">shopping_cart</span>
                            Ejecutar Compra
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <section class="mt-12 sm:mt-16 reveal" style="animation-delay: 0.25s">
            <div class="max-w-5xl mx-auto flex flex-col panel-container bracket-box p-0 relative keep-dark-cmd">
                
                <div class="bg-neutral-900 border-b border-neutral-800 px-3 sm:px-4 py-2 sm:py-3 flex justify-between items-center z-10">
                    <div class="flex items-center gap-2 sm:gap-3">
                        <span class="w-1.5 h-1.5 sm:w-2 sm:h-2 bg-red-500 rounded-sm animate-pulse shadow-[0_0_8px_rgba(239,68,68,0.8)]"></span>
                        <span class="text-[8px] sm:text-[10px] font-mono uppercase text-red-500 tracking-[0.1em] sm:tracking-[0.2em] font-bold truncate">SYS_TERM // SPEC_DATA</span>
                    </div>
                    <div class="flex gap-2 text-[7px] sm:text-[9px] font-mono text-neutral-500">
                        <span class="border border-neutral-700 px-1 sm:px-2 py-0.5 bg-black hidden sm:inline">SEC: VALID</span>
                        <span class="border border-neutral-700 px-1 sm:px-2 py-0.5 bg-black hidden md:inline">PORT: 443</span>
                    </div>
                </div>

                <div class="bg-[#020202] p-4 sm:p-6 md:p-10 overflow-y-auto h-[350px] sm:h-[450px] w-full flex flex-col terminal-scroll relative z-10 border-x border-b border-neutral-800">
                    <div class="vtec-scanline"></div>

                    <div class="relative z-10">
                        <div class="mb-6 sm:mb-8 font-mono text-[8px] sm:text-[10px] text-neutral-500 uppercase tracking-widest border-b border-neutral-800 pb-3 sm:pb-4">
                            <span class="text-red-500 font-bold">VOGUE-TEC DATA_CORE [v.2.4.1]</span><br>
                            ESTABLECIENDO CONEXIÓN CON NODO DE ESPECIFICACIONES... <span class="text-green-500">OK</span><br>
                            DESENCRIPTANDO PAQUETE DE DATOS... <span class="text-green-500">OK</span>
                        </div>

                        <div class="flex-1 w-full break-words text-[10px] sm:text-xs md:text-sm font-mono text-neutral-300 leading-relaxed">
                            <div class="mb-3 sm:mb-4 flex items-center gap-2">
                                <span class="text-red-500 font-bold">> root@vogue-tec:~#</span>
                                <span class="text-white">cat specs_database.txt</span>
                            </div>
                            <div class="pl-3 sm:pl-4 border-l border-neutral-800">
                               <span id="mainDescTypewriter" class="text-neutral-300 shadow-sm typewriter-content block w-full"></span>
                            </div>
                        </div>
                    </div>
                    <div id="mainDescOriginal" class="hidden"><?php echo nl2br(htmlspecialchars($p['descripcion'], ENT_QUOTES, 'UTF-8')); ?></div>
                </div>
            </div>
        </section>

        <section class="mt-16 sm:mt-24 pt-12 sm:pt-20 border-t border-neutral-900 reveal" style="animation-delay: 0.3s">
            <div class="flex flex-col md:flex-row justify-between items-start md:items-end mb-8 sm:mb-12 gap-4 sm:gap-6">
                <div>
                    <h2 class="text-2xl sm:text-3xl font-black uppercase tracking-tighter">Data <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Logs</span></h2>
                    <p class="text-neutral-500 font-mono text-[8px] sm:text-[10px] uppercase tracking-[0.2em] mt-1 sm:mt-2">Registros de interacción</p>
                </div>
                <?php if (isset($_SESSION['usuario'])): ?>
                    <button onclick="document.getElementById('formReseñaContainer').classList.toggle('hidden')" class="w-full sm:w-auto border border-neutral-700 text-neutral-300 px-4 sm:px-6 py-2.5 sm:py-3 text-[9px] sm:text-[10px] font-mono uppercase tracking-widest hover:bg-white hover:text-black hover:border-white transition-all hover:shadow-[0_0_15px_rgba(255,255,255,0.3)]">
                        Ingresar Registro
                    </button>
                <?php endif; ?>
            </div>

            <div id="formReseñaContainer" class="hidden panel-container bracket-box p-0 mb-12 sm:mb-16 max-w-2xl mx-auto overflow-hidden">
                <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center z-10">
                    <span class="text-[7px] sm:text-[8px] font-mono uppercase text-neutral-500 tracking-widest">INPUT // NEW_LOG</span>
                </div>
                <div class="p-5 sm:p-8">
                    <form id="reseñaForm" action="" method="POST" enctype="multipart/form-data" class="space-y-4 sm:space-y-6">
                        <div>
                            <label class="block text-[8px] sm:text-[10px] font-mono uppercase text-neutral-500 mb-2">> Calificación_Global</label>
                            <div class="star-rating">
                                <?php for ($i = 5; $i >= 1; $i--): ?>
                                    <input type="radio" id="st<?php echo $i; ?>" name="rating" value="<?php echo $i; ?>" required>
                                    <label for="st<?php echo $i; ?>" class="material-symbols-outlined">star</label>
                                <?php endfor; ?>
                            </div>
                        </div>
                        <div>
                            <label class="block text-[8px] sm:text-[10px] font-mono uppercase text-neutral-500 mb-2">> Paquete_Datos (Comentario)</label>
                            <textarea name="comentario" rows="3" sm:rows="4" required class="w-full bg-[#050505] border border-neutral-800 p-3 sm:p-4 font-mono text-xs sm:text-sm text-white outline-none focus:border-red-500 focus:shadow-[inset_0_0_15px_rgba(239,68,68,0.1)] transition-all placeholder-neutral-700" placeholder="Escribe el análisis del dispositivo..."></textarea>
                        </div>
                        <div class="space-y-4 border-t border-neutral-800 pt-4 sm:pt-6">
                            <label class="block w-full border border-dashed border-neutral-700 p-4 sm:p-6 text-center cursor-pointer hover:border-red-500 hover:bg-red-950/10 transition-all group">
                                <span class="material-symbols-outlined text-neutral-500 group-hover:text-red-500 block mb-2 text-2xl sm:text-3xl group-hover:scale-110 transition-transform">add_a_photo</span>
                                <span class="text-[8px] sm:text-[10px] font-mono uppercase tracking-widest text-neutral-400 group-hover:text-white">Añadir Archivos Gráficos (Máx. 5)</span>
                                <input type="file" id="fotos_reseña" name="fotos_reseña[]" accept=".jpg,.jpeg,.png,.webp,.avif,.gif" class="hidden" multiple onchange="previewImages(event)">
                            </label>
                            <div id="previewGrid" class="flex flex-wrap gap-2 sm:gap-3"></div>
                        </div>
                        <button type="submit" name="enviar_reseña" class="w-full bg-white text-black border border-white py-3 sm:py-4 font-mono font-bold text-[10px] sm:text-xs uppercase tracking-widest hover:bg-red-600 hover:text-white hover:border-red-600 transition-all hover:shadow-[0_0_20px_rgba(239,68,68,0.5)] active:scale-95">
                            Transmitir Registro
                        </button>
                    </form>
                </div>
                <div class="bg-red-600 h-1 w-full absolute bottom-0 left-0"></div>
            </div>

            <div class="columns-1 md:columns-2 lg:columns-3 gap-4 sm:gap-6">
                <?php if ($reseñas && mysqli_num_rows($reseñas) > 0): ?>
                    <?php while ($r = mysqli_fetch_assoc($reseñas)): ?>
                        <div class="panel-container bracket-box p-4 sm:p-6 flex flex-col relative group/card border border-neutral-800 hover:border-neutral-600 hover:shadow-[0_10px_30px_rgba(0,0,0,0.8)] transition-all break-inside-avoid mb-4 sm:mb-6">
                            <?php if ($es_admin): ?>
                                <button onclick="confirmarBorradoResena('?id=<?php echo $id; ?>&del_reseña=<?php echo $r['id']; ?>', '<?php echo htmlspecialchars($r['nombre_actual'] ?? $r['usuario'], ENT_QUOTES, 'UTF-8'); ?>')" class="absolute top-2 right-2 sm:top-4 sm:right-4 z-10 text-neutral-600 hover:text-white bg-red-600/20 border border-red-500/50 p-1 opacity-100 md:opacity-0 md:group-hover/card:opacity-100 transition-all hover:bg-red-600 hover:shadow-[0_0_10px_rgba(239,68,68,0.5)]">
                                    <span class="material-symbols-outlined text-sm block">delete</span>
                                </button>
                            <?php endif; ?>

                            <div class="flex justify-between items-start mb-3 sm:mb-4 border-b border-neutral-900 pb-3 sm:pb-4">
                                <div class="flex items-center gap-2 sm:gap-3 cursor-pointer group/user" onclick="openUserProfile(this)"
                                    data-user="<?php echo htmlspecialchars($r['nombre_actual'] ?? $r['usuario'], ENT_QUOTES, 'UTF-8'); ?>"
                                    data-foto="<?php echo htmlspecialchars($r['foto_perfil'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-bio="<?php echo htmlspecialchars($r['biografia'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    data-rol="<?php echo htmlspecialchars($r['rol'] ?? 'cliente', ENT_QUOTES, 'UTF-8'); ?>">

                                    <div class="w-8 h-8 sm:w-10 sm:h-10 rounded-full overflow-hidden border border-neutral-700 group-hover/user:border-red-500 transition-all bg-[#050505] flex-shrink-0 relative hover-zoom">
                                        <?php if (!empty($r['foto_perfil'])): ?>
                                            <img src="<?php echo htmlspecialchars($r['foto_perfil'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover" alt="Avatar" loading="lazy">
                                        <?php else: ?>
                                            <div class="w-full h-full flex items-center justify-center text-[12px] sm:text-[14px] font-black font-mono text-neutral-500">
                                                <?php echo htmlspecialchars(strtoupper(substr($r['nombre_actual'] ?? $r['usuario'], 0, 1)), ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="absolute inset-0 bg-black/40 flex items-center justify-center opacity-0 group-hover/user:opacity-100 transition-opacity z-10">
                                            <span class="material-symbols-outlined text-white text-[14px] sm:text-[16px]">visibility</span>
                                        </div>
                                    </div>

                                    <div>
                                        <span class="text-[9px] sm:text-[11px] font-mono font-bold uppercase tracking-widest text-white group-hover/user:text-red-500 group-hover/user:drop-shadow-[0_0_5px_rgba(239,68,68,0.5)] transition-all block">
                                            > <?php echo htmlspecialchars($r['nombre_actual'] ?? $r['usuario'], ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                        <p class="text-[7px] sm:text-[9px] font-mono text-neutral-600 mt-1 uppercase">
                                            <?php echo date('d.m.y', strtotime($r['fecha'])); ?> // LOG_VERIFIED
                                        </p>
                                    </div>
                                </div>

                                <div class="flex text-red-500 drop-shadow-[0_0_5px_rgba(239,68,68,0.3)] mt-1 md:mt-0">
                                    <?php for ($i = 1; $i <= 5; $i++) {
                                        if ($i <= $r['estrellas']) {
                                            echo '<span class="material-symbols-rounded text-[10px] sm:text-[12px] md:text-[14px] text-red-500">star</span>';
                                        } else {
                                            echo '<span class="material-symbols-rounded text-[10px] sm:text-[12px] md:text-[14px] text-neutral-700">star</span>';
                                        }
                                    } ?>
                                </div>
                            </div>

                            <p class="text-neutral-400 font-mono text-[10px] sm:text-xs mb-4 sm:mb-6 leading-relaxed">
                                "<?php echo htmlspecialchars($r['comentario'], ENT_QUOTES, 'UTF-8'); ?>"
                            </p>

                            <?php if (!empty($r['foto'])):
                                $fotos = array_values(array_filter(array_map('trim', explode(',', $r['foto']))));
                                $num_fotos = count($fotos);
                                if ($num_fotos > 0):
                            ?>
                                <div class="w-full mt-auto pt-3 sm:pt-4 border-t border-neutral-900">
                                    <?php if ($num_fotos == 1): ?>
                                        <div class="grid grid-cols-1 gap-1 h-24 sm:h-32 rounded border border-neutral-800 overflow-hidden">
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                        </div>
                                    <?php elseif ($num_fotos == 2): ?>
                                        <div class="grid grid-cols-2 gap-1 h-24 sm:h-32 rounded border border-neutral-800 overflow-hidden">
                                            <?php foreach($fotos as $f): ?>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php elseif ($num_fotos == 3): ?>
                                        <div class="grid grid-cols-2 gap-1 h-32 sm:h-40 rounded border border-neutral-800 overflow-hidden">
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group row-span-2">
                                                <img src="<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[1], ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[1], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[2], ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[2], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                        </div>
                                    <?php elseif ($num_fotos == 4): ?>
                                        <div class="grid grid-cols-2 gap-1 h-32 sm:h-40 rounded border border-neutral-800 overflow-hidden">
                                            <?php foreach($fotos as $f): ?>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8'); ?>')" class="cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php elseif ($num_fotos == 5): ?>
                                        <div class="grid grid-cols-6 grid-rows-2 gap-1 h-36 sm:h-48 rounded border border-neutral-800 overflow-hidden">
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>')" class="col-span-3 cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[0], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[1], ENT_QUOTES, 'UTF-8'); ?>')" class="col-span-3 cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[1], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[2], ENT_QUOTES, 'UTF-8'); ?>')" class="col-span-2 cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[2], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[3], ENT_QUOTES, 'UTF-8'); ?>')" class="col-span-2 cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[3], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                            <div onclick="openReviewLightbox('<?php echo htmlspecialchars($fotos[4], ENT_QUOTES, 'UTF-8'); ?>')" class="col-span-2 cursor-zoom-in hover-zoom w-full h-full bg-[#050505] relative group">
                                                <img src="<?php echo htmlspecialchars($fotos[4], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-cover group-hover:opacity-75 transition-opacity" loading="lazy">
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; endif; ?>
                        </div>
                    <?php endwhile; ?>
                <?php else: ?>
                    <div class="py-12 sm:py-16 text-center border border-dashed border-neutral-800 bg-[#0a0a0a] bracket-box break-inside-avoid w-full inline-block" style="column-span: all;">
                        <span class="material-symbols-outlined text-2xl sm:text-3xl text-neutral-700 mb-2 sm:mb-3 block">forum</span>
                        <p class="text-neutral-500 font-mono uppercase tracking-[0.2em] text-[8px] sm:text-[10px]">Sin registros en la base de datos.</p>
                    </div>
                <?php endif; ?>
            </div>
        </section>
    </main>

    <div id="sysAlertModal" class="custom-modal" onclick="closeSysAlert()">
        <div class="cmd-terminal bracket-box p-0 max-w-lg w-[90%] sm:w-full relative border border-red-500 shadow-[0_0_30px_rgba(239,68,68,0.3)] bg-black/95 keep-dark-cmd" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-red-900/50 bg-red-950/20">
                <div class="cmd-dot bg-red-600 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-red-400 tracking-widest ml-2">SYS_WARN // PROTOCOL_HALTED</span>
            </div>
            <div class="p-6 sm:p-8">
                <div class="flex items-center gap-3 sm:gap-4 mb-3 sm:mb-4">
                    <span class="material-symbols-outlined text-red-500 text-2xl sm:text-3xl">warning</span>
                    <h3 class="text-red-500 font-black uppercase tracking-widest text-base sm:text-lg">[ OPERACIÓN ABORTADA ]</h3>
                </div>
                <p id="sysAlertMessage" class="text-[10px] sm:text-xs font-mono text-neutral-300 leading-relaxed mb-5 sm:mb-6"></p>
                <div class="flex justify-end">
                    <button type="button" onclick="closeSysAlert()" class="border border-red-500 bg-red-600/10 text-red-500 px-4 sm:px-6 py-2 text-[8px] sm:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all shadow-sm">
                        [ RECONOCER_Y_CERRAR ]
                    </button>
                </div>
            </div>
            <div class="bg-red-600 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <div id="cmdAlertModal" class="custom-modal" onclick="closeCmdAlert()">
        <div class="cmd-terminal bracket-box p-0 max-w-lg w-[90%] sm:w-full relative shadow-[0_0_30px_rgba(255,189,46,0.3)] bg-black/95 keep-dark-cmd" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-yellow-900/50 bg-yellow-950/20">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-yellow-400 tracking-widest ml-2">SYS_REQ // INPUT_NEEDED</span>
            </div>
            <div class="p-6 sm:p-8">
                <p class="text-[#27c93f] font-mono text-[10px] sm:text-sm leading-relaxed uppercase tracking-wide terminal-text-glow">
                    <span class="text-white opacity-80">C:\VOGUE-TEC\CART></span> <span id="cmdAlertMessage" class="typewriter-content"></span>
                </p>
                <div class="flex justify-end mt-6 sm:mt-8 opacity-0 transition-opacity duration-300" id="cmdAlertBtnContainer">
                    <button type="button" onclick="closeCmdAlert()" class="border border-yellow-500 bg-yellow-600/10 text-yellow-500 px-4 sm:px-6 py-2 text-[8px] sm:text-[10px] font-mono uppercase tracking-widest hover:bg-yellow-500 hover:text-black transition-all shadow-sm">
                        [ ACATAR_Y_CERRAR ]
                    </button>
                </div>
            </div>
            <div class="bg-yellow-500 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <div id="confirmDeleteModal" class="custom-modal" onclick="closeConfirmDelete()">
        <div class="cmd-terminal bracket-box-yellow p-0 max-w-lg w-[90%] sm:w-full relative shadow-[0_0_30px_rgba(234,179,8,0.3)] bg-black/95 keep-dark-cmd" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-yellow-900/50 bg-yellow-950/20">
                <div class="cmd-dot dot-red"></div>
                <div class="cmd-dot dot-yellow animate-pulse"></div>
                <div class="cmd-dot dot-green"></div>
                <span class="text-[8px] font-mono uppercase text-yellow-400 tracking-widest ml-2">SYS_WARN // ACTION_REQUIRED</span>
            </div>
            <div class="p-6 sm:p-8">
                <div class="flex items-center gap-3 sm:gap-4 mb-3 sm:mb-4">
                    <span class="material-symbols-outlined text-yellow-500 text-2xl sm:text-3xl">delete_forever</span>
                    <h3 class="text-yellow-500 font-black uppercase tracking-widest text-base sm:text-lg">[ CONFIRMAR PURGADO ]</h3>
                </div>
                <p id="confirmDeleteMessage" class="text-[10px] sm:text-xs font-mono text-neutral-300 leading-relaxed mb-5 sm:mb-6"></p>
                <div class="flex justify-end gap-3 sm:gap-4 mt-6 sm:mt-8 opacity-0 transition-opacity duration-300" id="confirmDeleteBtnContainer">
                    <button type="button" onclick="closeConfirmDelete()" class="text-neutral-500 hover:text-white px-3 sm:px-4 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest transition-all">
                        [ ABORTAR ]
                    </button>
                    <a href="#" id="confirmDeleteActionBtn" class="border border-red-500 bg-red-600/10 text-red-500 px-4 sm:px-6 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all shadow-sm text-center">
                        [ EJECUTAR_PURGADO ]
                    </a>
                </div>
            </div>
            <div class="bg-yellow-500 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <script>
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

        // --- VARIABLES INYECTADAS DESDE PHP PARA DYNAMIC PRICING ---
        // BLINDAJE JSON: Evita errores si se introducen caracteres raros en la base de datos
        const variacionesData = <?php echo json_encode($variaciones_array, JSON_FORCE_OBJECT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const precioBaseUSD = <?php echo (float)$p['precio']; ?>;
        const tasaMXN = <?php echo $tasa_mxn; ?>;
        const stockBase = <?php echo (int)$p['stock']; ?>; // FIX: Inyección de stock original del producto

        // --- NUEVO LÓGICA DE BLOQUEO DE BOTÓN ---
        function updateCartState(stockActual) {
            const btnCompra = document.getElementById('btnEjecutarCompra');
            const inputContainer = document.getElementById('cantidad_prod') ? document.getElementById('cantidad_prod').parentElement : null;
            const displayStock = document.getElementById('stockDisplay');

            if (stockActual <= 0) {
                if(btnCompra) {
                    btnCompra.disabled = true;
                    btnCompra.innerHTML = '<span class="material-symbols-outlined text-lg">block</span> [ INVENTARIO AGOTADO ]';
                    btnCompra.className = "w-full bg-[#111] text-neutral-600 border border-neutral-800 py-4 sm:py-5 font-mono font-bold text-[10px] sm:text-xs uppercase tracking-[0.2em] transition-all flex items-center justify-center gap-2 sm:gap-3 cursor-not-allowed pointer-events-none";
                }
                if(inputContainer) {
                    inputContainer.classList.add('opacity-50', 'pointer-events-none');
                }
                if(displayStock) {
                    displayStock.innerHTML = 'AGOTADO';
                    displayStock.classList.add('animate-pulse');
                }
            } else {
                if(btnCompra) {
                    btnCompra.disabled = false;
                    btnCompra.innerHTML = '<span class="material-symbols-outlined text-base sm:text-lg">shopping_cart</span> Ejecutar Compra';
                    btnCompra.className = "w-full bg-red-600 text-white border border-red-500 py-4 sm:py-5 font-mono font-bold text-[10px] sm:text-xs uppercase tracking-[0.2em] hover:bg-white hover:text-black hover:border-white transition-all flex items-center justify-center gap-2 sm:gap-3 shadow-[0_0_15px_rgba(239,68,68,0.3)] hover:shadow-[0_0_25px_rgba(255,255,255,0.5)] active:scale-95 cursor-pointer";
                }
                if(inputContainer) {
                    inputContainer.classList.remove('opacity-50', 'pointer-events-none');
                }
                if(displayStock) {
                    displayStock.innerHTML = stockActual + ' DISPONIBLES';
                    displayStock.classList.remove('animate-pulse');
                }
            }
        }

        // --- NUEVA LÓGICA DE ALERTA CMD (MÁQUINA DE ESCRIBIR) ---
        function showCmdAlert(message) {
            const modal = document.getElementById('cmdAlertModal');
            const msgContainer = document.getElementById('cmdAlertMessage');
            const btnContainer = document.getElementById('cmdAlertBtnContainer');

            msgContainer.innerHTML = '';
            btnContainer.classList.remove('opacity-100');
            btnContainer.classList.add('opacity-0');

            modal.classList.add('active');
            document.body.style.overflow = 'hidden';

            // Ejecuta el efecto de máquina de escribir y luego muestra el botón
            setTimeout(() => {
                typeWriterEffect('cmdAlertMessage', message, 30, () => {
                    btnContainer.classList.remove('opacity-0');
                    btnContainer.classList.add('opacity-100');
                });
            }, 300);
        }

        function closeCmdAlert() {
            const modal = document.getElementById('cmdAlertModal');
            modal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // --- NUEVO SISTEMA DE ALERTA PERSONALIZADA ---
        function showSysAlert(message) {
            const modal = document.getElementById('sysAlertModal');
            const msgContainer = document.getElementById('sysAlertMessage');
            msgContainer.innerHTML = `<span class="text-red-400">> ERROR_CODE: MAX_FILE_SIZE</span><br><br>${message}<span class="cmd-cursor-block"></span>`;
            
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeSysAlert() {
            const modal = document.getElementById('sysAlertModal');
            modal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // --- LÓGICA PARA ESCALAMIENTO DINÁMICO DEL TÍTULO E INICIALIZACIÓN ---
        document.addEventListener('DOMContentLoaded', () => {
            // Chequeo de stock base inicial en caso de que el producto no tenga variaciones
            updateCartState(stockBase);

            // --- AUTO-SELECCIÓN DE LA PRIMERA ESPECIFICACIÓN ---
            const firstSizeOption = document.querySelector('.size-option');
            if (firstSizeOption) {
                firstSizeOption.click();
            }
        });

        // --- VARIABLES GLOBALES PARA LA GALERÍA PRINCIPAL ---
        const galleryImagesArray = <?php echo json_encode($todas_las_imagenes); ?>;
        let currentLightboxIndex = 0;
        let isGalleryMode = false;
        
        // --- MAGIA JS: Evita que la pantalla brinque al ocultar el scrollbar ---
        function setScrollbarPadding() {
            const scrollbarWidth = window.innerWidth - document.documentElement.clientWidth;
            document.body.style.paddingRight = scrollbarWidth + 'px';
            document.body.style.overflow = 'hidden';
        }
        function resetScrollbarPadding() {
            document.body.style.paddingRight = '0px';
            document.body.style.overflow = '';
        }

        // --- SOLUCIÓN BUG 2: EFECTO TYPEWRITER DIRECTO (SEGURO CONTRA DOM XSS) ---
        function typeWriterEffectDirect(el, text, speed, onComplete) {
            el.innerHTML = '';
            let i = 0;
            const formatted = text.replace(/<br\s*\/?>/gi, '\n');
            function type() {
                if (i < formatted.length) {
                    const char = formatted.charAt(i);
                    if (char === '\n') {
                        el.appendChild(document.createElement('br'));
                    } else {
                        el.appendChild(document.createTextNode(char));
                    }
                    i++;
                    
                    // FIX AUTOSCROLL
                    const scrollArea = document.getElementById('terminalScrollArea');
                    if (scrollArea) scrollArea.scrollTop = scrollArea.scrollHeight;
                    
                    setTimeout(type, speed);
                } else {
                    if (onComplete) onComplete();
                }
            }
            type();
        }

        // --- SOLUCIÓN BUG 2: ANIMACIÓN TYPEWRITER (SEGURO CONTRA DOM XSS) ---
        let specAnimationExecuted = false;

        function typeWriterEffect(elementId, text, baseSpeed = 20, onComplete = null) {
            const displayEl = document.getElementById(elementId);
            if (!displayEl || !text) return;
            
            const formattedText = text.replace(/<br\s*\/?>/gi, '\n');
            displayEl.innerHTML = '';
            
            // CÁLCULO DE VELOCIDAD DINÁMICA
            let dynamicSpeed = baseSpeed;
            const textLength = formattedText.length;
            
            if (textLength > 2000) dynamicSpeed = 1;      // Modo metralleta
            else if (textLength > 1000) dynamicSpeed = 3;  // Muy rápido
            else if (textLength > 500) dynamicSpeed = 8;   // Rápido
            
            let i = 0;

            function typeWriter() {
                if (i < formattedText.length) {
                    const char = formattedText.charAt(i);
                    if (char === '\n') {
                        displayEl.appendChild(document.createElement('br'));
                    } else {
                        displayEl.appendChild(document.createTextNode(char));
                    }
                    i++;
                    
                    // FIX AUTOSCROLL DURANTE LA DESCRIPCIÓN INICIAL
                    const scrollArea = document.getElementById('terminalScrollArea');
                    if (scrollArea && elementId === 'mainDescTypewriter') {
                        scrollArea.scrollTop = scrollArea.scrollHeight;
                    }
                    
                    setTimeout(typeWriter, dynamicSpeed);
                } else {
                    if(onComplete) onComplete();
                }
            }
            typeWriter();
        }

        // Ejecutar máquina de escribir para la descripción principal al cargar
        document.addEventListener('DOMContentLoaded', () => {
            const descOriginal = document.getElementById('mainDescOriginal');
            if(descOriginal) {
                setTimeout(() => {
                    typeWriterEffect('mainDescTypewriter', descOriginal.innerHTML, 15);
                }, 500); 
            }
        });

        // --- FUNCIONES DEL LIGHTBOX ---
        function openGalleryLightbox() {
            if (galleryImagesArray.length === 0) return;
            
            isGalleryMode = true;
            const currentSrc = document.getElementById('mainView').getAttribute('src');
            currentLightboxIndex = galleryImagesArray.indexOf(currentSrc);
            if (currentLightboxIndex === -1) currentLightboxIndex = 0;
            
            document.getElementById('lbPrevBtn').style.display = galleryImagesArray.length > 1 ? 'flex' : 'none';
            document.getElementById('lbNextBtn').style.display = galleryImagesArray.length > 1 ? 'flex' : 'none';
            document.getElementById('lightboxCounterContainer').style.display = 'flex';

            updateLightboxImage();
            
            setScrollbarPadding();
            document.getElementById('lightbox').classList.add('active');
        }

        function openReviewLightbox(src) {
            isGalleryMode = false;
            const lb = document.getElementById('lightbox');
            const img = document.getElementById('lightboxImg');
            
            document.getElementById('lbPrevBtn').style.display = 'none';
            document.getElementById('lbNextBtn').style.display = 'none';
            document.getElementById('lightboxCounterContainer').style.display = 'none';
            
            img.src = src;
            img.style.opacity = '1';
            
            setScrollbarPadding();
            lb.classList.add('active');
        }

        function navigateLightbox(direction, event) {
            if (event) event.stopPropagation();
            if (!isGalleryMode || galleryImagesArray.length <= 1) return;

            currentLightboxIndex += direction;
            
            if (currentLightboxIndex >= galleryImagesArray.length) currentLightboxIndex = 0;
            if (currentLightboxIndex < 0) currentLightboxIndex = galleryImagesArray.length - 1;

            updateLightboxImage();
        }

        function updateLightboxImage() {
            const img = document.getElementById('lightboxImg');
            const counter = document.getElementById('lightboxCounter');
            
            img.style.opacity = '0.3';
            setTimeout(() => {
                img.src = galleryImagesArray[currentLightboxIndex];
                counter.innerText = (currentLightboxIndex + 1) + ' / ' + galleryImagesArray.length;
                img.style.opacity = '1';
            }, 150);
        }

        function closeLightboxArea(event) {
            if (event.target.id === 'lightbox' || event.target.id === 'lightboxContent') {
                closeLightboxForce();
            }
        }

        function closeLightboxForce() {
            document.getElementById('lightbox').classList.remove('active');
            resetScrollbarPadding();
        }

        document.addEventListener('keydown', (e) => {
            const lightbox = document.getElementById('lightbox');
            if (lightbox.classList.contains('active')) {
                if (e.key === 'Escape') {
                    closeLightboxForce();
                } else if (isGalleryMode) {
                    if (e.key === 'ArrowRight') navigateLightbox(1);
                    if (e.key === 'ArrowLeft') navigateLightbox(-1);
                }
            }
        });

        const mainZoomArea = document.querySelector('.mouse-zoom');
        if(mainZoomArea) {
            mainZoomArea.addEventListener('mouseenter', () => {
                document.getElementById('expandIcon').style.opacity = '1';
            });
            mainZoomArea.addEventListener('mouseleave', () => {
                document.getElementById('expandIcon').style.opacity = '0';
            });
        }

        function scrollGallery(direction, galleryId) {
            const gallery = document.getElementById(galleryId);
            if(gallery) {
                const scrollAmount = 192; 
                gallery.scrollBy({ left: direction * scrollAmount, behavior: 'smooth' });
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            const zoomContainers = document.querySelectorAll('.mouse-zoom');
            
            zoomContainers.forEach(container => {
                let isTicking = false; 

                container.addEventListener('mousemove', function(e) {
                    if (!isTicking) {
                        window.requestAnimationFrame(() => {
                            const img = this.querySelector('img');
                            if(img) {
                                const rect = this.getBoundingClientRect();
                                const x = ((e.clientX - rect.left) / rect.width) * 100;
                                const y = ((e.clientY - rect.top) / rect.height) * 100;
                                img.style.transformOrigin = `${x}% ${y}%`;
                            }
                            isTicking = false;
                        });
                        isTicking = true;
                    }
                });

                container.addEventListener('mouseleave', function() {
                    const img = this.querySelector('img');
                    if(!img) return;
                    setTimeout(() => {
                        img.style.transformOrigin = 'center center';
                    }, 300); 
                });
            });
        });

        // --- FUNCIONES DEL PERFIL DE USUARIO MEJORADO ---
        function openUserProfile(element) {
            const user = element.getAttribute('data-user');
            const foto = element.getAttribute('data-foto');
            const bio = element.getAttribute('data-bio');
            const rol = element.getAttribute('data-rol');

            const nameEl = document.getElementById('modalUserName');
            nameEl.innerText = user;
            nameEl.setAttribute('data-value', user);

            document.getElementById('modalUserRol').innerText = 'MIEMBRO // ' + (rol === 'admin' ? 'ADMIN_ROOT' : 'USER_ACTIVE');
            
            const bioText = bio ? '> ' + bio : '> [ Archivo vacío. No se encontraron registros descriptivos. ]';
            typeWriterEffect('modalUserBio', bioText, 15);

            let hash = 0;
            for (let i = 0; i < user.length; i++) hash = user.charCodeAt(i) + ((hash << 5) - hash);
            const fakeUid = Math.abs(hash).toString(16).toUpperCase().padStart(8, '0');
            const uidEl = document.getElementById('modalUserUID');
            if(uidEl) uidEl.innerText = 'UID: ' + fakeUid;

            const avatarImg = document.getElementById('modalUserAvatar');
            const avatarInit = document.getElementById('modalUserInitial');

            if (foto && foto.trim() !== '') {
                avatarImg.src = foto;
                avatarImg.classList.remove('hidden');
                avatarInit.classList.add('hidden');
            } else {
                avatarImg.classList.add('hidden');
                avatarInit.innerText = user.charAt(0).toUpperCase();
                avatarInit.classList.remove('hidden');
            }

            document.getElementById('userProfileModal').classList.add('active');
        }

        function closeUserProfile() {
            document.getElementById('userProfileModal').classList.remove('active');
        }

        let selectedSize = null;
        let selectedColor = null;

        /**
         * Cambia la vista de la imagen principal.
         */
        function changeView(src, thumb) {
            const main = document.getElementById('mainView');
            main.style.opacity = '0.5';
            setTimeout(() => { main.src = src; main.style.opacity = '1'; }, 150);
            document.querySelectorAll('.thumbnail').forEach(el => el.classList.remove('thumb-active'));
            thumb.classList.add('thumb-active');
        }

        function selectSize(btn) {
            document.querySelectorAll('.size-option').forEach(el => el.classList.remove('selected-size'));
            btn.classList.add('selected-size');
            
            selectedSize = btn.getAttribute('data-spec') || btn.innerText.trim();

            let nuevoPrecioUSD = parseFloat(precioBaseUSD);
            let nuevoMaxStock = 10; 
            let stockReal = stockBase; 

            if (variacionesData && variacionesData[selectedSize]) {
                nuevoPrecioUSD = parseFloat(variacionesData[selectedSize].precio);
                stockReal = parseInt(variacionesData[selectedSize].stock);
                nuevoMaxStock = stockReal;
                if (nuevoMaxStock < 1) nuevoMaxStock = 1; 
            }

            const nuevoPrecioMXN = nuevoPrecioUSD * parseFloat(tasaMXN);

            const displayUSD = document.getElementById('displayPrecioUSD');
            const displayMXN = document.getElementById('displayPrecioMXN');
            const inputQty = document.getElementById('cantidad_prod');

            if (displayUSD) {
                displayUSD.innerHTML = '$' + nuevoPrecioUSD.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            }
            if (displayMXN) {
                displayMXN.innerHTML = '$' + nuevoPrecioMXN.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            }

            if (inputQty) {
                inputQty.max = nuevoMaxStock;
                if (parseInt(inputQty.value) > nuevoMaxStock) {
                    inputQty.value = nuevoMaxStock;
                }
            }

            updateCartState(stockReal);
        }

        function selectColor(btn, colorCode) {
            document.querySelectorAll('.color-option').forEach(el => el.classList.remove('selected-color'));
            btn.classList.add('selected-color');
            selectedColor = colorCode;
        }

        function toggleSizeGuide() {
            const modal = document.getElementById('sizeGuideModal');
            modal.classList.toggle('active');
            
            if(modal.classList.contains('active') && !specAnimationExecuted) {
                const container = document.getElementById('specsDataContainer');
                const cmdText = document.getElementById('cmdInitText');
                
                cmdText.innerHTML = '';
                container.classList.remove('opacity-100');
                container.classList.add('opacity-0');
                
                setTimeout(() => {
                    typeWriterEffect('cmdInitText', './LOAD_SPECS_MODULE', 30, () => {
                        setTimeout(() => {
                            container.classList.remove('opacity-0');
                            container.classList.add('opacity-100');
                            specAnimationExecuted = true;
                        }, 400); 
                    });
                }, 300); 
            }
        }

        function cambiarCantidad(cambio) {
            const input = document.getElementById('cantidad_prod');
            const maxValue = parseInt(input.max) || 10;
            let valorActual = parseInt(input.value) || 1;
            let nuevoValor = valorActual + cambio;
            
            if (nuevoValor >= 1 && nuevoValor <= maxValue) {
                input.value = nuevoValor;
            }
        }

        function addToCart(productId) {
            const hasTallas = <?php echo ($tiene_variaciones || !empty($p['tallas'])) ? 'true' : 'false'; ?>;
            const hasColors = <?php echo !empty($p['colores']) ? 'true' : 'false'; ?>;

            if (hasTallas && !selectedSize) {
                showCmdAlert("Por favor, selecciona una especificación antes de ejecutar la compra.");
                return;
            }
            if (hasColors && !selectedColor) {
                showCmdAlert("Por favor, selecciona un acabado de chasis antes de ejecutar la compra.");
                return;
            }
            
            let cantidad = document.getElementById('cantidad_prod') ? parseInt(document.getElementById('cantidad_prod').value) : 1;
            if (isNaN(cantidad) || cantidad < 1) cantidad = 1;
            
            const maxPermitido = document.getElementById('cantidad_prod') ? (parseInt(document.getElementById('cantidad_prod').max) || 10) : 10;
            if (cantidad > maxPermitido) cantidad = maxPermitido;
            
            window.location.href = `carrito_accion.php?a=add&id=${productId}&talla=${encodeURIComponent(selectedSize || '')}&color=${encodeURIComponent(selectedColor || '')}&cantidad=${cantidad}`;
        }

        // --- SISTEMA REESCRITO DE VALIDACIÓN DE RESEÑAS FRONTEND ---
        const MAX_SIZE_BYTES = 2 * 1024 * 1024; // 2MB
        let selectedFiles = [];

        function previewImages(event) {
            const grid = document.getElementById('previewGrid');
            const input = event.target;
            let files = Array.from(input.files);
            
            if (files.length > 5) {
                showSysAlert("Límite excedido. Has intentado adjuntar " + files.length + " imágenes.<br>El máximo permitido es de 5 archivos gráficos por registro. La selección ha sido cancelada.");
                
                input.value = ""; 
                grid.innerHTML = "";
                selectedFiles = [];
                return; 
            }

            for (let i = 0; i < files.length; i++) {
                if (files[i].size > MAX_SIZE_BYTES) {
                    showSysAlert(`El archivo <b>${files[i].name}</b> excede el peso estructural de 2MB.<br>Proceso abortado para proteger los recursos del servidor.`);
                    input.value = ''; 
                    grid.innerHTML = "";
                    selectedFiles = [];
                    return; 
                }
            }

            grid.innerHTML = "";
            selectedFiles = files;

            selectedFiles.forEach((file, index) => {
                const reader = new FileReader();
                reader.onload = function (e) {
                    const div = document.createElement('div');
                    div.className = "relative w-16 h-16 border border-neutral-700 hover-zoom";
                    div.innerHTML = `
                        <img src="${e.target.result}" class="w-full h-full object-cover">
                        <button type="button" onclick="removeSpecificImage(${index})" class="preview-badge text-white font-mono">X</button>`;
                    grid.appendChild(div);
                }
                reader.readAsDataURL(file);
            });
        }

        function removeSpecificImage(index) {
            const input = document.getElementById('fotos_reseña');
            const dt = new DataTransfer();
            selectedFiles.splice(index, 1);
            selectedFiles.forEach(file => dt.items.add(file));
            input.files = dt.files;
            
            const grid = document.getElementById('previewGrid');
            grid.innerHTML = "";
            selectedFiles.forEach((file, newIndex) => {
                const reader = new FileReader();
                reader.onload = function (e) {
                    const div = document.createElement('div');
                    div.className = "relative w-16 h-16 border border-neutral-700 hover-zoom";
                    div.innerHTML = `
                        <img src="${e.target.result}" class="w-full h-full object-cover">
                        <button type="button" onclick="removeSpecificImage(${newIndex})" class="preview-badge text-white font-mono">X</button>`;
                    grid.appendChild(div);
                }
                reader.readAsDataURL(file);
            });
        }

        const reviewForm = document.getElementById('reseñaForm');
        if (reviewForm) {
            reviewForm.addEventListener('submit', function(e) {
                const input = document.getElementById('fotos_reseña');
                if (input.files && input.files.length > 5) {
                    e.preventDefault(); 
                    showSysAlert(`Fallo de validación final: Detectadas más de 5 imágenes encoladas para envío.`);
                }
            });
        }
    </script>
</body>
</html>