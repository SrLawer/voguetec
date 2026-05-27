<?php
include 'config.php';

// SOLUCIÓN BUG 1: Iniciar sesión de manera segura antes de validar $_SESSION
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Verificación de seguridad
if (!isset($_SESSION['usuario']) || !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit();
}

// BLINDAJE: Forzar el ID a un número entero
$user_id = (int) $_SESSION['id_usuario'];
$query = "SELECT * FROM usuarios WHERE id = $user_id";
$res = mysqli_query($conexion, $query);

if (!$res || mysqli_num_rows($res) == 0) {
    session_destroy();
    header("Location: login.php?error=usuario_no_encontrado");
    exit();
}

$u = mysqli_fetch_assoc($res);

// --- SISTEMA CENTRALIZADO DE LOGS (ALERTAS) ---
$alerta_tipo = '';
$alerta_titulo = '';
$alerta_mensaje = '';

if (isset($_GET['update'])) {
    $update = htmlspecialchars($_GET['update'], ENT_QUOTES, 'UTF-8');
    $alerta_tipo = 'success';
    
    if ($update === 'success') {
        $alerta_titulo = 'SYSTEM_UPDATE // SUCCESS';
        $alerta_mensaje = 'Los parámetros del perfil han sido sincronizados correctamente.';
    } elseif ($update === 'pass_success') {
        $alerta_titulo = 'SECURITY_PROTOCOL // UPDATED';
        $alerta_mensaje = 'Credenciales de acceso reescritas en la matriz de forma segura.';
    }
} elseif (isset($_GET['error'])) {
    $error = htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8');
    $alerta_tipo = 'error';
    
    switch ($error) {
        // Errores de Contraseña
        case 'pass_incorrecta':
            $alerta_titulo = 'AUTH_ERROR // CRITICAL';
            $alerta_mensaje = 'Firma de seguridad actual denegada. Modificación bloqueada.';
            break;
        case 'pass_empty':
            $alerta_titulo = 'INPUT_ERROR // NULL';
            $alerta_mensaje = 'Protocolo abortado: Se detectaron parámetros de seguridad vacíos.';
            break;
        case 'pass_short':
            $alerta_titulo = 'SECURITY_WARNING // WEAK_KEY';
            $alerta_mensaje = 'La nueva clave no cumple con la entropía mínima (8 caracteres).';
            break;
        case 'pass_same':
            $alerta_titulo = 'LOGIC_ERROR // DUPLICATE';
            $alerta_mensaje = 'La nueva clave no puede ser idéntica a la firma actual.';
            break;
            
        // Errores de Perfil y Archivos
        case 'empty_name':
            $alerta_titulo = 'SYNTAX_ERROR // EMPTY_ALIAS';
            $alerta_mensaje = 'El Alias identificador no puede quedar en blanco.';
            break;
        case 'name_taken':
            $alerta_titulo = 'COLLISION_DETECTED // IN_USE';
            $alerta_mensaje = 'El Alias solicitado ya está asignado a otro nodo en la red.';
            break;
        case 'foto_pesada':
            $alerta_titulo = 'OVERFLOW_ERROR // PAYLOAD_LARGE';
            $alerta_mensaje = 'El peso del archivo supera los límites de memoria permitidos (2MB).';
            break;
        case 'foto_corrupta':
        case 'foto_invalida':
            $alerta_titulo = 'DATA_CORRUPTION // REJECTED';
            $alerta_mensaje = 'La firma interna del archivo no corresponde a un formato gráfico válido.';
            break;
        case 'db_error':
            $alerta_titulo = 'SYS_FAULT // DB_TIMEOUT';
            $alerta_mensaje = 'Fallo de conexión con el núcleo al intentar sobrescribir datos.';
            break;
        default:
            $alerta_titulo = 'UNKNOWN_ANOMALY // ABORT';
            $alerta_mensaje = 'Se ha detectado una anomalía no catalogada en el sistema.';
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="es" class="dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Mi Cuenta | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>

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
        });
    </script>

    <style>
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

        /* SCROLLBAR CMD BRUTALISTA */
        ::-webkit-scrollbar { width: 12px; background: #050505; border-left: 1px solid #1a1a1a; }
        ::-webkit-scrollbar-thumb { background: #1a1a1a; border: 1px solid #050505; }
        ::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        /* ESTILOS CMD EXTRAS */
        .crt-screen { position: relative; animation: crtFlicker 0.15s infinite alternate; }
        .crt-screen::before {
            content: " "; display: block; position: absolute; top: 0; left: 0; bottom: 0; right: 0;
            background: linear-gradient(to bottom, rgba(0,0,0,0) 50%, rgba(0,0,0,0.15) 50%);
            background-size: 100% 4px; z-index: 50; pointer-events: none;
        }
        @keyframes crtFlicker { 0% { opacity: 0.98; } 100% { opacity: 1; } }

        .cmd-green { color: #4ade80 !important; text-shadow: 0 0 8px rgba(74, 222, 128, 0.5); }
        .blinking-cursor-cmd::after { content: '█'; animation: blink 1s step-end infinite; color: #4ade80; margin-left: 5px; }

        /* Paneles Estilo HUD */
        .panel-container {
            background: rgba(8, 8, 8, 0.9);
            backdrop-filter: blur(12px);
            border: 1px solid #1a1a1a;
            box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); 
            transition: all 0.3s ease;
            position: relative;
        }

        .panel-container:hover {
            border-color: #333;
            box-shadow: 0 10px 50px -10px rgba(239, 68, 68, 0.1); 
        }

        /* Flujo de datos en bordes de paneles */
        @keyframes borderDataFlow {
            0% { border-color: #1a1a1a; box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); }
            5% { border-color: rgba(239, 68, 68, 0.5); box-shadow: 0 0 15px rgba(239, 68, 68, 0.2); }
            10% { border-color: #1a1a1a; box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); }
            100% { border-color: #1a1a1a; }
        }

        .panel-container {
            animation: borderDataFlow 8s infinite;
            animation-delay: calc(var(--panel-index) * 2s); 
        }

        /* Efecto Brackets (Esquinas) */
        .bracket-box::before, .bracket-box::after {
            content: ''; position: absolute; width: 15px; height: 15px;
            border-color: #ef4444; border-style: solid;
            transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20;
        }
        .bracket-box::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; }
        .bracket-box::after { bottom: -1px; right: -1px; border-width: 0 2px 2px 0; }
        .bracket-box:hover::before, .bracket-box:hover::after { width: 25px; height: 25px; opacity: 1; }

        /* Anillo Giratorio del Avatar */
        .rotating-ring {
            position: absolute; inset: -8px; border: 1px dashed rgba(239, 68, 68, 0.4);
            border-radius: 50%; animation: spin 15s linear infinite; pointer-events: none;
        }
        .group-hover\/avatar:hover .rotating-ring {
            border: 1px dashed rgba(239, 68, 68, 0.9); animation: spin 5s linear infinite;
            box-shadow: 0 0 15px rgba(239, 68, 68, 0.2);
        }
        @keyframes spin { 100% { transform: rotate(360deg); } }

        /* Código de Barras Falso */
        .css-barcode {
            background: repeating-linear-gradient(90deg, #333, #333 2px, transparent 2px, transparent 4px, #333 4px, #333 5px, transparent 5px, transparent 8px);
            height: 24px; width: 100%; opacity: 0.5;
        }

        /* Modales */
        .modal { display: none; background: rgba(3, 3, 3, 0.95); backdrop-filter: blur(10px); }
        .modal.active { display: flex; animation: fadeIn 0.2s ease-out forwards; }
        @keyframes fadeIn { from { opacity: 0; transform: scale(0.98); } to { opacity: 1; transform: scale(1); } }

        /* Inputs Brutalistas Flexbox Refactor */
        .terminal-input-wrapper {
            background: #000;
            border: 1px solid #262626;
            transition: all 0.2s ease;
            box-sizing: border-box;
        }
        
        .img-perfil { width: 100%; height: 100%; object-fit: cover; border-radius: 50%; border: 2px solid #1a1a1a; }

        /* EFECTO: DESGARRO DIGITAL CYBERPUNK */
        .cyber-glitch { position: relative; display: inline-block; }
        .cyber-glitch:hover { animation: cyberJitter 0.3s ease-in-out infinite alternate; }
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
        @keyframes cyberJitter { 0%, 100% { transform: skewX(0deg); } 20% { transform: skewX(-2deg); } 40% { transform: skewX(2deg); } 60% { transform: skewX(-1deg); } 80% { transform: skewX(1deg); } }

        /* ANIMACIÓN HACKER: Línea de escáner */
        .scanner-line {
            position: absolute; top: 0; left: 0; width: 100%; height: 2px;
            background: rgba(239, 68, 68, 0.5); box-shadow: 0 0 15px rgba(239, 68, 68, 1);
            animation: scan-vertical 4s linear infinite; z-index: 25; pointer-events: none; opacity: 0.7;
        }
        @keyframes scan-vertical { 0% { top: -10%; opacity: 0; } 10%, 90% { opacity: 0.7; } 100% { top: 110%; opacity: 0; } }

        /* Estilos de CropperJs */
        .cropper-view-box, .cropper-face { border-radius: 50%; }
        .cropper-view-box { outline: 0; box-shadow: 0 0 0 1px #ef4444, 0 0 0 5000px rgba(0, 0, 0, 0.85); }
        .cropper-container-box { width: 100%; height: 350px; background: #000; overflow: hidden; margin-bottom: 20px; display: none; border: 1px solid #262626; }

        /* Animación general */
        .reveal { animation: revealUp 0.6s cubic-bezier(0.2, 1, 0.3, 1) forwards; opacity: 0; transform: translateY(20px); }
        @keyframes revealUp { to { opacity: 1; transform: translateY(0); } }
        .no-scrollbar::-webkit-scrollbar { display: none; }
        .blinking-cursor::after { content: '█'; animation: blink 1s step-end infinite; color: #ef4444; margin-left: 5px; }
        @keyframes blink { 50% { opacity: 0; } }

        /* MODO CLARO */
        html.light-theme { filter: invert(1) hue-rotate(180deg) contrast(1.05); background-color: #ffffff; }
        html.light-theme img, html.light-theme canvas { filter: invert(1) hue-rotate(180deg); }
    </style>
</head>

<body class="antialiased min-h-screen flex flex-col relative z-10">

    <div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80 pointer-events-none"></div>

    <nav class="fixed top-0 left-0 w-full z-50 bg-[#050505]/90 backdrop-blur-md border-b border-neutral-900 shadow-[0_10px_30px_rgba(0,0,0,0.8)]">
        <div class="max-w-7xl mx-auto px-6 py-4 flex items-center justify-between">
            <a href="index.php" class="font-black italic text-2xl tracking-tighter text-white flex items-center gap-3 hover:scale-105 transition-transform">
                <span class="bg-red-600 text-white px-2 py-0.5 text-sm not-italic border border-red-500 shadow-[0_0_10px_rgba(239,68,68,0.5)]">V</span>
                OGUE-TEC
            </a>
            <div class="flex items-center gap-6">
                <button onclick="toggleTheme()" id="themeIcon" class="material-symbols-outlined text-lg text-neutral-500 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all" title="Cambiar Tema">
                    light_mode
                </button>
                <a href="index.php"
                    class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all flex items-center gap-2 group border border-neutral-800 px-3 py-1.5 hover:border-red-500/50 bg-[#0a0a0a]">
                    <span class="material-symbols-outlined text-sm group-hover:-translate-x-1 transition-transform">arrow_back</span>
                    Catálogo
                </a>
            </div>
        </div>
    </nav>

    <main class="mt-32 max-w-6xl mx-auto px-4 md:px-6 w-full flex-1 mb-20">

        <header class="mb-12 border-b border-neutral-900 pb-8 reveal" style="animation-delay: 0.1s">
            <div class="flex items-center gap-3 mb-2">
                <div class="w-2 h-2 bg-red-500 rounded-full animate-pulse shadow-[0_0_8px_rgba(239,68,68,0.8)]"></div>
                <p class="text-neutral-500 font-mono text-[10px] uppercase tracking-[0.3em]">Conexión Segura Establecida</p>
            </div>
            <h1 class="text-4xl md:text-6xl font-black uppercase tracking-tighter text-white cursor-default">
                Módulo <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Personal</span>
            </h1>
        </header>

        <?php if ($alerta_tipo === 'success'): ?>
            <div class="reveal border border-green-500/30 bg-[#050505] text-green-500 p-4 mb-8 text-[10px] font-mono uppercase tracking-widest flex items-start gap-4 shadow-[0_0_20px_rgba(34,197,94,0.1)] relative overflow-hidden" style="animation-delay: 0.2s">
                <div class="absolute left-0 top-0 bottom-0 w-1 bg-green-500"></div>
                <span class="material-symbols-outlined text-xl">verified_user</span>
                <div>
                    <p class="font-bold text-white mb-1"><?php echo $alerta_titulo; ?></p>
                    <p class="text-green-500/80"><?php echo $alerta_mensaje; ?></p>
                </div>
            </div>
        <?php elseif ($alerta_tipo === 'error'): ?>
            <div class="reveal border border-red-500/30 bg-[#050505] text-red-500 p-4 mb-8 text-[10px] font-mono uppercase tracking-widest flex items-start gap-4 shadow-[0_0_20px_rgba(239,68,68,0.2)] relative overflow-hidden" style="animation-delay: 0.2s">
                <div class="absolute left-0 top-0 bottom-0 w-1 bg-red-500"></div>
                <span class="material-symbols-outlined text-xl animate-pulse">warning</span>
                <div>
                    <p class="font-bold text-white mb-1"><?php echo $alerta_titulo; ?></p>
                    <p class="text-red-500/80"><?php echo $alerta_mensaje; ?></p>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8">

            <div class="lg:col-span-4 reveal" style="animation-delay: 0.3s">
                <div class="panel-container bracket-box p-0 flex flex-col relative h-full group/card overflow-hidden" style="--panel-index: 0;">
                    
                    <div class="scanner-line"></div>

                    <div class="bg-neutral-900 border-b border-neutral-800 p-3 flex justify-between items-center relative z-10">
                        <span class="text-[9px] font-mono uppercase text-neutral-500 tracking-widest">ID_CARD // VT-<?php echo date('Y'); ?></span>
                        <span class="material-symbols-outlined text-red-500 text-sm">contactless</span>
                    </div>

                    <div class="p-8 flex flex-col items-center text-center flex-1 bg-gradient-to-b from-transparent to-[#030303] relative z-10">
                        
                        <button onclick="toggleModal('editModal')"
                            class="absolute top-6 right-6 text-neutral-600 hover:text-white bg-black border border-neutral-800 p-2 opacity-100 lg:opacity-0 group-hover/card:opacity-100 transition-all hover:border-red-500 hover:shadow-[0_0_10px_rgba(239,68,68,0.5)] z-30"
                            title="Editar Perfil">
                            <span class="material-symbols-outlined text-sm block">edit</span>
                        </button>

                        <div class="w-32 h-32 mb-4 relative group/avatar cursor-pointer mt-2" onclick="toggleModal('editModal')">
                            <div class="rotating-ring"></div>
                            
                            <div class="absolute -inset-2 border-t-2 border-l-2 border-neutral-700 w-4 h-4 top-0 left-0 transition-colors group-hover/avatar:border-red-500"></div>
                            <div class="absolute -inset-2 border-b-2 border-r-2 border-neutral-700 w-4 h-4 bottom-0 right-0 transition-colors group-hover/avatar:border-red-500"></div>

                            <?php if (!empty($u['foto_perfil'])): 
                                $foto_url = htmlspecialchars($u['foto_perfil'], ENT_QUOTES, 'UTF-8');
                                $foto_url .= (strpos($foto_url, '?') !== false ? '&' : '?') . 't=' . time();
                            ?>
                                <img src="<?php echo $foto_url; ?>"
                                    class="img-perfil relative z-10 shadow-[0_0_20px_rgba(0,0,0,0.8)]" alt="Perfil">
                            <?php else: ?>
                                <div class="w-full h-full bg-[#050505] rounded-full flex items-center justify-center text-4xl font-black font-mono text-neutral-600 relative z-10 border-2 border-neutral-800 shadow-[0_0_20px_rgba(0,0,0,0.8)]">
                                    <?php echo htmlspecialchars(strtoupper(substr($u['usuario'], 0, 1)), ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            <?php endif; ?>

                            <div class="absolute inset-0 bg-black/70 rounded-full opacity-0 group-hover/avatar:opacity-100 flex flex-col items-center justify-center transition-opacity z-20 backdrop-blur-sm">
                                <span class="material-symbols-outlined text-white text-2xl mb-1">upload</span>
                                <span class="text-[8px] font-mono text-white tracking-widest uppercase">Escanear</span>
                            </div>
                        </div>

                        <h2 id="decoderName" class="text-2xl font-black uppercase tracking-tighter text-white dynamic-title cyber-glitch cursor-default mb-1" data-value="<?php echo htmlspecialchars($u['usuario'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars($u['usuario'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                        </h2>
                        
                        <div class="inline-flex items-center gap-2 mb-8 bg-[#000] border border-neutral-800 px-3 py-1 shadow-inner">
                            <span class="w-1.5 h-1.5 bg-green-500 rounded-sm animate-pulse shadow-[0_0_8px_rgba(34,197,94,0.8)]"></span>
                            <p class="text-[9px] text-green-500 font-mono uppercase tracking-widest">
                                ROL: <?php echo ($u['rol'] === 'admin') ? 'ADMIN_ROOT' : 'USER_ACTIVE'; ?>
                            </p>
                        </div>

                        <div class="mt-auto w-full space-y-3">
                            <button onclick="toggleModal('passModal')"
                                class="w-full flex items-center justify-between px-4 py-3 border border-neutral-800 bg-[#050505] text-[10px] font-mono uppercase tracking-widest hover:border-red-500 hover:text-red-500 transition-colors group">
                                <span class="flex items-center gap-3">
                                    <span class="material-symbols-outlined text-sm">key</span>
                                    Seguridad
                                </span>
                                <span class="material-symbols-outlined text-[10px] opacity-0 group-hover:opacity-100 transition-opacity">arrow_forward_ios</span>
                            </button>
                            <a href="logout.php"
                                class="w-full flex items-center justify-between px-4 py-3 bg-red-600/10 border border-red-500/30 text-red-500 font-mono text-[10px] uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all shadow-[0_0_15px_rgba(239,68,68,0.05)] hover:shadow-[0_0_20px_rgba(239,68,68,0.4)] group">
                                <span class="flex items-center gap-3 font-bold">
                                    <span class="material-symbols-outlined text-sm">power_settings_new</span>
                                    Desconectar
                                </span>
                                <span class="material-symbols-outlined text-[10px] opacity-0 group-hover:opacity-100 transition-opacity">arrow_forward_ios</span>
                            </a>
                        </div>
                    </div>

                    <div class="bg-black p-4 border-t border-neutral-900 mt-auto relative z-10 flex flex-col items-center">
                        <div class="css-barcode mb-1"></div>
                        <p class="text-[8px] font-mono text-neutral-600 tracking-[0.4em] uppercase w-full text-center truncate">UID: <?php echo md5((string)$u['id']); ?></p>
                    </div>
                </div>
            </div>

            <div class="lg:col-span-8 reveal" style="animation-delay: 0.4s">
                <div class="panel-container bracket-box p-8 md:p-12 h-full flex flex-col relative overflow-hidden" style="--panel-index: 1;">
                    
                    <span class="material-symbols-outlined absolute -bottom-10 -right-10 text-[15rem] text-neutral-900 opacity-20 pointer-events-none select-none">memory</span>

                    <div class="flex items-center justify-between mb-8 border-b border-neutral-900 pb-6 relative z-10">
                        <h3 class="text-[11px] font-mono font-bold uppercase tracking-[0.2em] text-white flex items-center gap-2">
                            <span class="material-symbols-outlined text-red-500 text-sm">terminal</span>
                            Registros del Sistema
                        </h3>
                        <button onclick="toggleModal('editModal')"
                            class="text-[10px] font-mono text-neutral-500 hover:text-white uppercase tracking-widest transition-colors flex items-center gap-2 group border border-neutral-800 px-3 py-1 bg-black hover:border-neutral-500">
                            Modificar <span class="material-symbols-outlined text-[12px] group-hover:translate-x-1 transition-transform text-red-500">arrow_forward</span>
                        </button>
                    </div>

                    <div class="space-y-8 flex-1 relative z-10">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
                            <div class="bg-black/50 border border-neutral-800 p-5 border-l-2 border-l-red-600 relative overflow-hidden group/data">
                                <div class="absolute inset-0 bg-gradient-to-r from-red-600/5 to-transparent opacity-0 group-hover/data:opacity-100 transition-opacity"></div>
                                <p class="text-[9px] text-neutral-500 uppercase font-mono tracking-[0.2em] mb-2 flex items-center gap-2">
                                    <span class="material-symbols-outlined text-[12px]">account_box</span> Alias Registrado
                                </p>
                                <p class="text-xl font-black text-white uppercase tracking-tighter pl-1 truncate"><?php echo htmlspecialchars($u['usuario'] ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                            </div>
                            
                            <div class="bg-black/50 border border-neutral-800 p-5 border-l-2 border-l-neutral-600 relative overflow-hidden group/data hover:border-l-white transition-colors">
                                <p class="text-[9px] text-neutral-500 uppercase font-mono tracking-[0.2em] mb-2 flex items-center gap-2">
                                    <span class="material-symbols-outlined text-[12px]">tag</span> ID de Cliente
                                </p>
                                <p class="text-xl font-mono text-white tracking-widest pl-1">
                                    #<?php echo str_pad($u['id'], 5, "0", STR_PAD_LEFT); ?>
                                </p>
                            </div>
                        </div>

                        <div class="pt-2">
                            <div class="flex items-center bg-[#0a0a0a] border border-b-0 border-neutral-800 px-4 py-2 rounded-t-sm">
                                <div class="flex gap-2">
                                    <div class="w-2.5 h-2.5 rounded-full bg-red-500/80"></div>
                                    <div class="w-2.5 h-2.5 rounded-full bg-yellow-500/80"></div>
                                    <div class="w-2.5 h-2.5 rounded-full bg-green-500/80"></div>
                                </div>
                                <p class="ml-4 text-[9px] text-neutral-400 font-mono uppercase tracking-[0.2em] flex-1 text-center pr-8">sys_log // bio_data.txt</p>
                            </div>
                            <div class="bg-[#000] p-6 border border-neutral-800 text-green-500 font-mono text-xs leading-relaxed min-h-[160px] shadow-inner relative group/term crt-screen">
                                <p class="text-green-500 mb-3 text-[10px] cmd-glow">> FETCHING USER DATA...</p>
                                <div class="pl-3 border-l border-green-900 text-green-400 blinking-cursor-cmd">
                                    <?php echo !empty($u['biografia']) ? nl2br(htmlspecialchars($u['biografia'], ENT_QUOTES, 'UTF-8')) : "<span class='text-green-800 italic'>[ Archivo vacío. No se encontraron registros descriptivos. ]</span>"; ?>
                                </div>
                                <div class="absolute bottom-2 right-4 text-[8px] text-green-900 font-mono">READ ONLY</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <footer class="mt-auto border-t border-neutral-900 bg-[#050505] py-10 px-8 text-center relative z-20">
        <div class="max-w-7xl mx-auto flex flex-col items-center gap-4">
            <h2 class="font-black uppercase text-3xl tracking-tighter text-white opacity-5 select-none">
                VOGUE-TEC
            </h2>
            <div class="text-[9px] font-mono uppercase tracking-[0.5em] text-neutral-600">
                VOGUE-TEC &copy; <?php echo date('Y'); ?> // SYSTEM: ON
            </div>
        </div>
    </footer>

    <div id="editModal" class="modal fixed inset-0 z-[100] items-center justify-center p-4">
        <div class="panel-container p-6 md:p-12 w-full max-w-4xl relative overflow-y-auto max-h-[90vh] border-t-4 border-t-red-600 crt-screen" onclick="event.stopPropagation()">

            <div class="absolute top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent opacity-50"></div>
            <div class="scanner-line"></div>

            <div class="flex justify-between items-center mb-8 border-b border-neutral-900 pb-6 relative z-10">
                <div>
                    <h2 class="text-2xl md:text-3xl font-black uppercase tracking-tighter text-white flex items-center gap-3">
                        <span class="material-symbols-outlined text-red-500 text-3xl hidden md:block">terminal</span>
                        Config <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Perfil</span>
                    </h2>
                    <p class="text-[9px] md:text-[10px] text-neutral-500 font-mono uppercase tracking-[0.2em] mt-2">> Sobrescribiendo parámetros</p>
                </div>
                <button onclick="toggleModal('editModal')"
                    class="text-neutral-500 hover:text-white transition-all p-2 border border-transparent hover:border-neutral-700 bg-black hover:bg-neutral-900">
                    <span class="material-symbols-outlined block">close</span>
                </button>
            </div>

            <form id="profileForm" action="actualizar_perfil.php" method="POST" enctype="multipart/form-data" class="space-y-8 relative z-10">

                <div class="flex flex-col items-center border border-dashed border-neutral-700 bg-[#000] p-6 hover:border-red-500 transition-colors group/upload relative overflow-hidden">
                    <div class="absolute top-2 left-2 text-[8px] font-mono text-neutral-600 tracking-widest hidden md:block">IMG_UPLOAD_MODULE</div>
                    
                    <div class="cropper-container-box w-full mt-4" id="cropperBox">
                        <img id="imageToCrop" src="">
                    </div>
                    
                    <div class="w-full text-center mt-2">
                        <label for="inputImage"
                            class="inline-flex items-center justify-center gap-3 bg-[#050505] border border-neutral-800 px-6 py-4 cursor-pointer hover:bg-white hover:text-black hover:border-white transition-all w-full shadow-none hover:shadow-[0_0_15px_rgba(255,255,255,0.2)]">
                            <span class="material-symbols-outlined text-[18px]">add_a_photo</span>
                            <span class="text-[10px] font-mono uppercase tracking-widest font-bold">Cargar Nueva Identidad Visual</span>
                        </label>
                        <input type="file" id="inputImage" name="foto_perfil" accept="image/jpeg, image/png, image/webp" class="hidden">
                    </div>
                    <input type="hidden" id="croppedImageData" name="cropped_image">
                </div>

                <div class="grid grid-cols-1 gap-8 items-start">
                    
                    <div class="space-y-2">
                        <div class="flex justify-between items-end px-1">
                            <label class="text-[10px] font-mono uppercase text-green-500 cmd-glow tracking-[0.2em]">> Alias_Público [STR]</label>
                            <span id="userCharCount" class="text-[9px] text-neutral-600 font-mono">0/15</span>
                        </div>
                        <div class="terminal-input-wrapper flex flex-col md:flex-row md:items-center focus-within:border-green-500 focus-within:shadow-[inset_0_0_20px_rgba(34,197,94,0.15)]">
                            <span class="px-4 py-3 md:py-4 pr-2 font-mono text-xs md:text-sm whitespace-nowrap select-none bg-black border-b border-neutral-800 md:border-b-0 md:border-r">
                                <span class="text-green-500 cmd-glow">v-tec@sys</span><span class="text-white">:</span><span class="text-blue-400">~/alias</span><span class="text-white">$</span>
                            </span>
                            <input type="text" id="userNameInput" name="nuevo_nombre" maxlength="15"
                                pattern="[a-zA-Z0-9_]+" title="Solo letras, números y guiones bajos (_)"
                                value="<?php echo htmlspecialchars($u['usuario'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                class="flex-1 bg-transparent text-white font-mono text-sm p-4 outline-none w-full tracking-widest focus:text-green-400" 
                                required autocomplete="off">
                        </div>
                    </div>

                    <div class="space-y-2">
                        <div class="flex justify-between items-end px-1">
                            <label class="text-[10px] font-mono uppercase text-green-500 cmd-glow tracking-[0.2em]">> Bloque_Memoria (Bio)</label>
                            <span id="bioCharCount" class="text-[9px] text-neutral-600 font-mono">0/200</span>
                        </div>
                        <div class="terminal-input-wrapper flex flex-col md:flex-row md:items-start focus-within:border-green-500 focus-within:shadow-[inset_0_0_20px_rgba(34,197,94,0.15)]">
                            <span class="px-4 py-3 md:py-4 pr-2 font-mono text-xs md:text-sm whitespace-nowrap select-none bg-black border-b border-neutral-800 md:border-b-0 md:border-r">
                                <span class="text-green-500 cmd-glow">v-tec@sys</span><span class="text-white">:</span><span class="text-blue-400">~/bio</span><span class="text-white">$</span>
                            </span>
                            <textarea id="biografiaInput" name="biografia" maxlength="200"
                                class="flex-1 bg-transparent text-white font-mono text-sm p-4 outline-none w-full min-h-[140px] resize-none leading-relaxed focus:text-green-400" 
                                placeholder="Escribe comandos..."><?php echo htmlspecialchars($u['biografia'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                    </div>
                </div>

                <div class="pt-4 border-t border-neutral-900">
                    <button type="submit"
                        class="w-full bg-red-600 text-white py-5 font-mono font-bold text-xs uppercase tracking-[0.2em] hover:bg-white hover:text-black hover:border-white transition-all flex items-center justify-center gap-3 border border-red-500 shadow-[0_0_15px_rgba(239,68,68,0.3)] hover:shadow-[0_0_25px_rgba(255,255,255,0.5)] group">
                        <span class="material-symbols-outlined text-sm group-hover:rotate-180 transition-transform duration-500">sync</span>
                        Ejecutar Sobrescritura
                    </button>
                </div>
            </form>
        </div>
    </div>

    <div id="passModal" class="modal fixed inset-0 z-[100] items-center justify-center p-4">
        <div class="panel-container bracket-box p-6 md:p-12 w-full max-w-2xl relative border-t-4 border-t-neutral-500 overflow-y-auto max-h-[90vh] crt-screen" onclick="event.stopPropagation()">

            <div class="scanner-line"></div>

            <div class="flex justify-between items-center mb-8 border-b border-neutral-900 pb-6 relative z-10">
                <div>
                    <h2 class="text-2xl font-black uppercase tracking-tighter text-white flex items-center gap-2">
                        <span class="material-symbols-outlined text-neutral-500">gpp_maybe</span>
                        Seguridad
                    </h2>
                    <p class="text-[9px] text-neutral-500 font-mono uppercase tracking-[0.2em] mt-1">> Encriptación de clave</p>
                </div>
                <button onclick="toggleModal('passModal')"
                    class="text-neutral-500 hover:text-white transition-colors p-2 border border-transparent hover:border-neutral-700 bg-black hover:bg-neutral-900">
                    <span class="material-symbols-outlined block text-sm">close</span>
                </button>
            </div>

            <form action="cambiar_pass.php" method="POST" class="space-y-6 relative z-10" onsubmit="return validarPassword(event)">
                <div class="bg-black p-4 md:p-6 border border-neutral-800 space-y-6">
                    
                    <div class="space-y-2">
                        <label class="block text-[10px] font-mono uppercase text-green-500 cmd-glow tracking-[0.2em] mb-2 px-1">> Clave_Actual [PWD]</label>
                        <div class="terminal-input-wrapper flex items-center focus-within:border-green-500 focus-within:shadow-[inset_0_0_20px_rgba(34,197,94,0.15)] relative">
                            <span class="px-4 py-4 pr-2 font-mono text-xs md:text-sm whitespace-nowrap select-none border-r border-neutral-800 hidden md:block">
                                <span class="text-green-500 cmd-glow">v-tec@sys</span><span class="text-white">:</span><span class="text-blue-400">~/auth</span><span class="text-white">$</span>
                            </span>
                            <span class="px-3 py-4 font-mono text-xs md:hidden text-green-500 border-r border-neutral-800">></span>
                            
                            <input type="password" id="inputPassActual" name="pass_actual" placeholder="••••••••" autocomplete="current-password"
                                class="flex-1 bg-transparent text-white font-mono text-sm p-4 pr-12 outline-none w-full tracking-widest focus:text-green-400" required>
                            <span class="material-symbols-outlined absolute right-4 text-neutral-500 cursor-pointer hover:text-white transition-colors select-none" onclick="togglePassVisibility('inputPassActual', this)">visibility</span>
                        </div>
                    </div>
                    
                    <div class="space-y-2 pt-4 border-t border-neutral-900">
                        <label class="block text-[10px] font-mono uppercase text-red-500 tracking-[0.2em] mb-2 px-1">> Nueva_Clave [PWD]</label>
                        <div class="terminal-input-wrapper !border-red-900 flex items-center focus-within:!border-red-500 focus-within:shadow-[inset_0_0_20px_rgba(239,68,68,0.15)] relative">
                            <span class="px-4 py-4 pr-2 font-mono text-xs md:text-sm whitespace-nowrap select-none border-r border-neutral-800 hidden md:block">
                                <span class="text-green-500 cmd-glow">v-tec@sys</span><span class="text-white">:</span><span class="text-blue-400">~/auth</span><span class="text-white">$</span>
                            </span>
                            <span class="px-3 py-4 font-mono text-xs md:hidden text-green-500 border-r border-neutral-800">></span>
                            
                            <input type="password" id="inputPassNueva" name="pass_nueva" placeholder="••••••••" autocomplete="new-password"
                                class="flex-1 bg-transparent text-white font-mono text-sm p-4 pr-12 outline-none w-full tracking-widest" required minlength="8" oninput="evaluarSeguridad()">
                            <span class="material-symbols-outlined absolute right-4 text-neutral-500 cursor-pointer hover:text-white transition-colors select-none" onclick="togglePassVisibility('inputPassNueva', this)">visibility</span>
                        </div>
                    </div>

                    <div class="bg-[#050505] border border-neutral-800 p-4">
                        <div class="flex justify-between items-center mb-3">
                            <span class="text-[8px] font-mono text-neutral-500 uppercase tracking-widest flex items-center gap-2">
                                <span class="material-symbols-outlined text-[12px]">analytics</span>
                                Diagnóstico
                            </span>
                            <span id="strengthText" class="text-[8px] font-mono font-bold text-neutral-600 uppercase tracking-widest">ESPERANDO DATOS</span>
                        </div>
                        
                        <div class="h-1 w-full bg-neutral-900 overflow-hidden mb-4 border border-neutral-800 rounded-full">
                            <div id="strengthBar" class="h-full w-0 bg-neutral-600 transition-all duration-500 ease-out"></div>
                        </div>

                        <div class="space-y-2 text-[9px] font-mono uppercase tracking-widest text-neutral-600 transition-colors">
                            <div id="req-len" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-len" class="material-symbols-outlined text-[12px]">close</span> Mínimo 8 Caracteres
                            </div>
                            <div id="req-up" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-up" class="material-symbols-outlined text-[12px]">close</span> 1 Letra Mayúscula [A-Z]
                            </div>
                            <div id="req-sym" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-sym" class="material-symbols-outlined text-[12px]">close</span> 1 Símbolo [!@#$%&...]
                            </div>
                        </div>
                    </div>

                    <div class="space-y-2 pt-2">
                        <label class="block text-[10px] font-mono uppercase text-neutral-500 tracking-[0.2em] mb-2 px-1">> Verificar_Clave [CHK]</label>
                        <div class="terminal-input-wrapper flex items-center focus-within:border-green-500 focus-within:shadow-[inset_0_0_20px_rgba(34,197,94,0.15)] relative">
                            <span class="px-4 py-4 pr-2 font-mono text-xs md:text-sm whitespace-nowrap select-none border-r border-neutral-800 hidden md:block">
                                <span class="text-green-500 cmd-glow">v-tec@sys</span><span class="text-white">:</span><span class="text-blue-400">~/auth</span><span class="text-white">$</span>
                            </span>
                            <span class="px-3 py-4 font-mono text-xs md:hidden text-green-500 border-r border-neutral-800">></span>

                            <input type="password" id="inputPassConfirm" name="pass_confirm" placeholder="Confirma encriptación" autocomplete="new-password"
                                class="flex-1 bg-transparent text-white font-mono text-sm p-4 pr-12 outline-none w-full tracking-widest focus:text-green-400" required minlength="8" oninput="limpiarErrorPass()">
                            <span class="material-symbols-outlined absolute right-4 text-neutral-500 cursor-pointer hover:text-white transition-colors select-none" onclick="togglePassVisibility('inputPassConfirm', this)">visibility</span>
                        </div>
                    </div>

                    <div id="error-msg-pass" class="hidden border border-red-500/30 bg-[#050505] text-red-500 p-3 mt-4 text-[9px] font-mono uppercase tracking-widest flex items-center gap-3 shadow-[0_0_15px_rgba(239,68,68,0.2)] relative overflow-hidden animate-pulse">
                        <div class="absolute left-0 top-0 bottom-0 w-1 bg-red-500"></div>
                        <span class="material-symbols-outlined text-base">gpp_bad</span>
                        <span><strong id="error-title-pass">[ ERROR CRÍTICO ]</strong><br><span id="error-desc-pass">Los hashes de seguridad no coinciden.</span></span>
                    </div>

                </div>

                <button type="submit"
                    class="w-full bg-white text-black py-4 font-mono font-bold text-[10px] uppercase tracking-[0.2em] hover:bg-red-600 hover:text-white transition-all mt-6 border border-white hover:border-red-600 shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_20px_rgba(239,68,68,0.5)] flex justify-center gap-2 items-center">
                    <span class="material-symbols-outlined text-[14px]">lock_reset</span>
                    Validar y Cambiar
                </button>
            </form>
        </div>
    </div>

    <script>
        // --- FUNCIÓN UNIFICADA TOGGLE PASSWORD ---
        function togglePassVisibility(inputId, iconElement) {
            const passInput = document.getElementById(inputId);
            if (passInput.type === 'password') {
                passInput.type = 'text';
                iconElement.innerText = 'visibility_off';
                iconElement.classList.add('text-red-500');
            } else {
                passInput.type = 'password';
                iconElement.innerText = 'visibility';
                iconElement.classList.remove('text-red-500');
            }
        }

        // --- SISTEMA DE SEGURIDAD HUD (MODAL DE CONTRASEÑA) ---
        function evaluarSeguridad() {
            const val = document.getElementById('inputPassNueva').value;
            const strengthBar = document.getElementById('strengthBar');
            const strengthText = document.getElementById('strengthText');
            
            const reqLen = document.getElementById('req-len');
            const reqUp = document.getElementById('req-up');
            const reqSym = document.getElementById('req-sym');
            const iconLen = document.getElementById('icon-len');
            const iconUp = document.getElementById('icon-up');
            const iconSym = document.getElementById('icon-sym');

            let score = 0;
            let meetsAll = true;

            limpiarErrorPass();

            // SOLUCIÓN BUG 3: Reiniciar todo correctamente cuando el input se vacía
            if (val.length === 0) {
                strengthBar.style.width = '0%';
                strengthText.innerText = 'ESPERANDO DATOS';
                strengthText.className = 'text-[8px] font-mono font-bold text-neutral-600 uppercase tracking-widest';
                reqLen.className = reqUp.className = reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-neutral-600';
                iconLen.innerText = 'close';
                iconUp.innerText = 'close';
                iconSym.innerText = 'close';
                return;
            }

            if (val.length >= 8) {
                score++; iconLen.innerText = 'check';
                reqLen.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false; iconLen.innerText = 'close';
                reqLen.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            if (/[A-Z]/.test(val)) {
                score++; iconUp.innerText = 'check';
                reqUp.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false; iconUp.innerText = 'close';
                reqUp.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            // SOLUCIÓN BUG 4: Ampliación de rango de símbolos 
            if (/[^A-Za-z0-9]/.test(val)) {
                score++; iconSym.innerText = 'check';
                reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false; iconSym.innerText = 'close';
                reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            if (val.length > 10) score += 0.5;
            if (/[a-z]/.test(val)) score += 0.5;
            if (/[0-9]/.test(val)) score += 0.5;

            let percentage = (score / 4.5) * 100;
            if (percentage > 100) percentage = 100;
            strengthBar.style.width = percentage + '%';

            if (meetsAll && percentage >= 80) {
                strengthBar.className = 'h-full bg-green-500 transition-all duration-500 ease-out shadow-[0_0_10px_rgba(34,197,94,0.8)]';
                strengthText.innerText = 'ÓPTIMO / SEGURO';
                strengthText.className = 'text-[8px] font-mono font-bold text-green-500 uppercase tracking-widest drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else if (meetsAll) {
                strengthBar.className = 'h-full bg-yellow-500 transition-all duration-500 ease-out shadow-[0_0_10px_rgba(234,179,8,0.8)]';
                strengthText.innerText = 'ESTABLE';
                strengthText.className = 'text-[8px] font-mono font-bold text-yellow-500 uppercase tracking-widest drop-shadow-[0_0_5px_rgba(234,179,8,0.5)]';
            } else {
                strengthBar.className = 'h-full bg-red-500 transition-all duration-500 ease-out shadow-[0_0_10px_rgba(239,68,68,0.8)]';
                strengthText.innerText = 'VULNERABLE';
                strengthText.className = 'text-[8px] font-mono font-bold text-red-500 uppercase tracking-widest drop-shadow-[0_0_5px_rgba(239,68,68,0.5)]';
            }
        }

        // --- VALIDAR CAMBIO DE CONTRASEÑA ANTES DEL SUBMIT ---
        function validarPassword(event) {
            const passNew = document.getElementById('inputPassNueva').value;
            const passConfirm = document.getElementById('inputPassConfirm').value;
            const errorMsg = document.getElementById('error-msg-pass');
            const confirmInput = document.getElementById('inputPassConfirm');
            const passInput = document.getElementById('inputPassNueva');
            const titleError = document.getElementById('error-title-pass');
            const descError = document.getElementById('error-desc-pass');

            const tieneMayuscula = /[A-Z]/.test(passNew);
            const tieneSimbolo = /[^A-Za-z0-9]/.test(passNew); // Adaptado al Regex Global
            const tieneLongitud = passNew.length >= 8;

            if (!tieneLongitud || !tieneMayuscula || !tieneSimbolo) {
                event.preventDefault();
                errorMsg.classList.remove('hidden');
                titleError.innerText = '[ PROTOCOLO DENEGADO ]';
                descError.innerHTML = 'La encriptación no cumple con los<br>requisitos mínimos de seguridad del sistema.';
                // SOLUCIÓN BUG 2: Aplicar setProperty con 'important' para vencer el override de Tailwind !border-red-900
                passInput.parentElement.style.setProperty('border-color', '#ef4444', 'important');
                passInput.focus();
                return false;
            }

            if (passNew !== passConfirm) {
                event.preventDefault(); 
                errorMsg.classList.remove('hidden');
                titleError.innerText = '[ ERROR DE INTEGRIDAD ]';
                descError.innerHTML = 'Los hashes de confirmación<br>no coinciden.';
                // SOLUCIÓN BUG 2: Aplicar setProperty con 'important'
                confirmInput.parentElement.style.setProperty('border-color', '#ef4444', 'important'); 
                confirmInput.focus(); 
                return false;
            }
            return true;
        }

        function limpiarErrorPass() {
            document.getElementById('error-msg-pass').classList.add('hidden');
            // SOLUCIÓN BUG 2: Limpieza adecuada del valor override
            document.getElementById('inputPassConfirm').parentElement.style.removeProperty('border-color'); 
            document.getElementById('inputPassNueva').parentElement.style.removeProperty('border-color');
        }

        // --- EFECTO MATRIZ / DESENCRIPTADO PARA EL NOMBRE DE USUARIO ---
        document.addEventListener("DOMContentLoaded", () => {
            const hackerTitle = document.getElementById("decoderName");
            if(hackerTitle) {
                const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789@#$%&*";
                let interval = null;
                
                const startDecoding = () => {
                    let iteration = 0;
                    const originalName = hackerTitle.dataset.value;
                    clearInterval(interval);
                    
                    interval = setInterval(() => {
                        hackerTitle.innerText = originalName
                            .split("")
                            .map((letter, index) => {
                                if(index < iteration) return originalName[index];
                                return letters[Math.floor(Math.random() * letters.length)];
                            })
                            .join("");
                        
                        if(iteration >= originalName.length) clearInterval(interval);
                        iteration += 1 / 3;
                    }, 30);
                };

                startDecoding();
                hackerTitle.addEventListener("mouseover", startDecoding);
            }
        });

        // Lógica Cropper.js intacta
        let cropper;
        const inputImage = document.getElementById('inputImage');
        const imageToCrop = document.getElementById('imageToCrop');
        const cropperBox = document.getElementById('cropperBox');
        const croppedImageData = document.getElementById('croppedImageData');
        const profileForm = document.getElementById('profileForm');

        function toggleModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.toggle('active');
                if (modal.classList.contains('active')) {
                    document.body.style.overflow = 'hidden';
                } else {
                    document.body.style.overflow = '';
                }
            }
        }

        if(inputImage) {
            inputImage.addEventListener('change', function (e) {
                const files = e.target.files;
                if (files && files.length > 0) {
                    const reader = new FileReader();
                    reader.onload = function (event) {
                        imageToCrop.src = event.target.result;
                        cropperBox.style.display = 'block';
                        if (cropper) cropper.destroy();
                        cropper = new Cropper(imageToCrop, {
                            aspectRatio: 1,
                            viewMode: 1,
                            background: false,
                            autoCropArea: 1,
                            responsive: true,
                            dragMode: 'move'
                        });
                    };
                    reader.readAsDataURL(files[0]);
                }
            });
        }

        if(profileForm) {
            profileForm.addEventListener('submit', function (e) {
                if (cropper) {
                    const canvas = cropper.getCroppedCanvas({
                        width: 500,
                        height: 500,
                        imageSmoothingEnabled: true,
                        imageSmoothingQuality: 'high',
                    });
                    croppedImageData.value = canvas.toDataURL('image/jpeg', 0.9);
                }
            });
        }

        // Contadores y límites CMD Style
        const bioInput = document.getElementById('biografiaInput');
        const bioCharCount = document.getElementById('bioCharCount');

        function updateBioCount() {
            if(bioInput && bioCharCount) {
                bioCharCount.innerText = `${bioInput.value.length}/200`;
                bioCharCount.style.color = bioInput.value.length >= 200 ? '#ef4444' : '#525252';
            }
        }
        if(bioInput) {
            bioInput.addEventListener('input', updateBioCount);
            updateBioCount(); // Init
        }

        const userInput = document.getElementById('userNameInput');
        const userCharCount = document.getElementById('userCharCount');

        function updateUserCount() {
            if(userInput && userCharCount) {
                userCharCount.innerText = `${userInput.value.length}/15`;
                userCharCount.style.color = userInput.value.length >= 15 ? '#ef4444' : '#525252';
            }
        }
        if(userInput) {
            userInput.addEventListener('input', updateUserCount);
            updateUserCount(); // Init
        }

        window.onclick = function (e) {
            if (e.target.classList.contains('modal')) {
                e.target.classList.remove('active');
                document.body.style.overflow = '';
            }
        }
    </script>
</body>

</html>