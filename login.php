<?php 
include 'config.php';

// SOLUCIÓN BUG 1: Iniciar sesión de manera segura antes de validar o destruir $_SESSION
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// BLINDAJE 1: Intercepción de estado. 
// Si el usuario viene de cambiar su contraseña, destruimos su sesión activa 
// para que no sea expulsado al index y pueda ver el mensaje de éxito.
if (isset($_GET['msg']) && $_GET['msg'] === 'pass_changed') {
    session_unset();
    session_destroy();
} elseif (isset($_SESSION['usuario'])) {
    // Si el usuario ya está logueado (y es una visita normal), expulsarlo al index
    header("Location: index.php");
    exit();
}

// Lógica de captura segura de errores
$error_login = false;
$mensaje_error = "";

if (isset($_GET['error'])) {
    $error_login = true;
    // Sanitizamos la entrada por seguridad (Prevención XSS DOM)
    $codigo_error = htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8');
    
    // Mapeo estricto de errores
    switch ($codigo_error) {
        case 'empty_fields':
            $mensaje_error = "Parámetros incompletos. Se requieren todos los campos.";
            break;
        case 'invalid_credentials':
            $mensaje_error = "Credenciales inválidas o no encontradas.";
            break;
        case 'db_error':
            $mensaje_error = "Fallo de conexión con el nodo central.";
            break;
        case 'session_invalid':
            $mensaje_error = "Sesión corrompida o caducada. Requiere reautenticación.";
            break;
        default:
            $mensaje_error = "Anomalía de autorización detectada.";
            break;
    }
}

// Lógica de captura segura de confirmaciones (Éxito)
$success_login = false;
$mensaje_success = "";

if (isset($_GET['msg'])) {
    $success_login = true;
    $codigo_msg = htmlspecialchars($_GET['msg'], ENT_QUOTES, 'UTF-8');
    
    // Mapeo estricto de mensajes de éxito
    switch ($codigo_msg) {
        case 'pass_changed':
            $mensaje_success = "Firma de seguridad actualizada. Ingrese con su nueva clave.";
            break;
        case 'registered':
            $mensaje_success = "Registro de nodo exitoso. Proceda a identificarse.";
            break;
        default:
            $mensaje_success = "Operación completada satisfactoriamente.";
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="es" class="dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Autorización | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap"
        rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1"
        rel="stylesheet" />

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
        /* ANIMACIÓN DEL FONDO INFINITO (Unificado con el ecosistema) */
        @keyframes gridScroll {
            0% { background-position: 0px 0px, 0px 0px, 0px 0px, 0px 0px; }
            100% { background-position: 0px 0px, 0px 0px, 30px 30px, 30px 30px; }
        }

        body {
            background-color: #050505;
            color: #e5e5e5;
            font-family: 'Inter', sans-serif;
            background-image:
                radial-gradient(circle at 10% 10%, rgba(239, 68, 68, 0.05) 0%, transparent 40%),
                radial-gradient(circle at 90% 90%, rgba(239, 68, 68, 0.02) 0%, transparent 40%),
                linear-gradient(rgba(255, 255, 255, 0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.02) 1px, transparent 1px);
            background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px;
            background-attachment: fixed;
            animation: gridScroll 4s linear infinite;
            overflow-x: hidden;
        }

        .font-mono {
            font-family: 'JetBrains Mono', monospace;
        }

        /* Paneles Estilo HUD */
        .panel-container {
            background: rgba(8, 8, 8, 0.85);
            backdrop-filter: blur(12px);
            border: 1px solid #1a1a1a;
            box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); 
            transition: all 0.3s ease;
            position: relative;
        }

        .panel-container:hover {
            border-color: #333;
            box-shadow: 0 10px 50px -10px rgba(239, 68, 68, 0.15); 
        }

        /* Efecto Brackets (Esquinas Láser) */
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

        .input-group {
            position: relative;
            display: flex;
            flex-direction: column;
        }

        /* Iconos de los inputs */
        .input-group span.material-symbols-outlined.input-icon {
            position: absolute;
            left: 16px;
            bottom: 14px;
            color: #525252;
            transition: all 0.3s ease;
            pointer-events: none;
            font-size: 18px;
            z-index: 10;
        }

        /* Inputs Brutalistas/Consola */
        .custom-input {
            background: #000 !important;
            border: 1px solid #262626 !important;
            color: white !important;
            padding-left: 44px !important;
            padding-right: 44px !important; /* SOLUCIÓN BUG 2: Prevenir traslape de texto con el icono del ojo */
            font-family: 'JetBrains Mono', monospace;
            transition: all 0.3s ease;
            position: relative;
        }

        .custom-input:focus {
            border-color: #ef4444 !important;
            outline: none;
            box-shadow: inset 0 0 15px rgba(239, 68, 68, 0.1);
        }

        .custom-input:focus~span.input-icon {
            color: #ef4444;
        }

        /* Estilo para el ojo de la contraseña */
        .toggle-password {
            position: absolute;
            right: 16px;
            bottom: 14px;
            color: #525252;
            cursor: pointer;
            transition: color 0.3s ease;
            font-size: 18px;
            z-index: 10;
        }

        .toggle-password:hover {
            color: #ffffff;
        }

        /* Animación de entrada */
        .reveal {
            animation: revealUp 0.8s cubic-bezier(0.2, 1, 0.3, 1) forwards;
            opacity: 0;
            transform: translateY(20px);
        }

        @keyframes revealUp {
            to { opacity: 1; transform: translateY(0); }
        }

        /* Efecto Glitch para Titulo */
        .glitch-hover:hover {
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

        /* Efecto de texto hueco para el título V-TEC */
        .brand-text {
            color: transparent;
            -webkit-text-stroke: 1px rgba(255, 255, 255, 0.3);
            background: linear-gradient(to bottom, #ffffff, transparent);
            -webkit-background-clip: text;
            background-clip: text;
        }

        /* Cursor parpadeante terminal */
        .blinking-cursor::after {
            content: '_';
            animation: blink 1s step-end infinite;
        }
        @keyframes blink { 50% { opacity: 0; } }

        /* ----- CLASES MÁGICAS PARA MODO CLARO ----- */
        html.light-theme {
            filter: invert(1) hue-rotate(180deg) contrast(1.05);
            background-color: #ffffff;
        }

        html.light-theme img {
            filter: invert(1) hue-rotate(180deg);
        }
    </style>
</head>

<body class="flex flex-col items-center justify-center min-h-screen p-6 relative">

    <nav class="absolute top-8 left-8 right-8 flex justify-between items-center z-50 max-w-7xl mx-auto">
        <a href="index.php"
            class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 hover:text-white transition-colors flex items-center gap-2 group bg-black/50 border border-neutral-800 px-3 py-2 backdrop-blur-sm hover:border-red-500/50">
            <span class="material-symbols-outlined text-sm group-hover:-translate-x-1 transition-transform">arrow_back</span>
            Abortar_Acceso
        </a>
        <button onclick="toggleTheme()" id="themeIcon"
            class="material-symbols-outlined text-lg text-neutral-500 hover:text-red-500 transition-colors bg-black/50 border border-neutral-800 p-2 backdrop-blur-sm"
            title="Cambiar Tema">
            light_mode
        </button>
    </nav>

    <div class="w-full max-w-md reveal relative z-10 mt-12">

        <div class="text-center mb-8">
            <h2 class="text-5xl font-black italic tracking-tighter uppercase brand-text mb-3 glitch-hover cursor-default">
                V-TEC
            </h2>
            <div class="flex items-center justify-center gap-3">
                <span class="w-1.5 h-1.5 bg-red-500 rounded-sm animate-pulse shadow-[0_0_8px_rgba(239,68,68,0.8)]"></span>
                <p class="text-neutral-400 text-[9px] font-mono uppercase tracking-[0.3em] blinking-cursor">Esperando Credenciales</p>
            </div>
        </div>

        <div class="panel-container bracket-box p-0 relative overflow-hidden flex flex-col">

            <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center relative z-10">
                <div class="flex gap-2">
                    <div class="w-2 h-2 rounded-full bg-red-500/50"></div>
                    <div class="w-2 h-2 rounded-full bg-yellow-500/50"></div>
                    <div class="w-2 h-2 rounded-full bg-green-500/50"></div>
                </div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">SYS_LOGIN // SECURE_PORT: 443</span>
            </div>

            <span class="material-symbols-outlined absolute top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 text-[15rem] text-neutral-900 opacity-20 pointer-events-none select-none z-0">fingerprint</span>

            <div class="p-8 md:p-10 relative z-10">
                <header class="mb-8 text-center border-b border-neutral-900 pb-6">
                    <h1 class="text-2xl font-black uppercase tracking-tighter text-white">
                        Validar <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Identidad</span>
                    </h1>
                    <p class="text-neutral-500 text-[9px] font-mono uppercase tracking-widest mt-2">> Sistema listo para autorización</p>
                </header>

                <?php if ($error_login): ?>
                    <div class="border border-red-500/30 bg-[#050505] text-red-500 p-4 mb-6 text-[9px] font-mono uppercase tracking-widest flex items-start gap-4 shadow-[0_0_15px_rgba(239,68,68,0.2)] relative overflow-hidden animate-pulse">
                        <div class="absolute left-0 top-0 bottom-0 w-1 bg-red-500"></div>
                        <span class="material-symbols-outlined text-xl">gpp_bad</span>
                        <div>
                            <p class="font-bold text-white mb-1">ACCESO DENEGADO</p>
                            <p class="text-red-500/80"><?php echo $mensaje_error; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($success_login): ?>
                    <div class="border border-green-500/30 bg-[#050505] text-green-500 p-4 mb-6 text-[9px] font-mono uppercase tracking-widest flex items-start gap-4 shadow-[0_0_15px_rgba(34,197,94,0.1)] relative overflow-hidden">
                        <div class="absolute left-0 top-0 bottom-0 w-1 bg-green-500"></div>
                        <span class="material-symbols-outlined text-xl">verified_user</span>
                        <div>
                            <p class="font-bold text-white mb-1">ACCIÓN CONFIRMADA</p>
                            <p class="text-green-500/80"><?php echo $mensaje_success; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <form action="auth_controller.php?type=login" method="POST" class="space-y-6">

                    <div class="input-group group">
                        <label class="block text-[9px] font-mono uppercase text-neutral-500 mb-2 tracking-widest px-1 flex justify-between">
                            <span>> Alias_Identificador</span>
                            <span class="text-neutral-700">[STR]</span>
                        </label>
                        <input type="text" name="user" placeholder="Escribe tu usuario"
                            class="custom-input w-full p-4 text-xs tracking-widest" required autofocus>
                        <span class="material-symbols-outlined input-icon group-focus-within:text-red-500">terminal</span>
                    </div>

                    <div class="input-group group">
                        <label class="block text-[9px] font-mono uppercase text-neutral-500 mb-2 tracking-widest px-1 flex justify-between">
                            <span>> Clave_Encriptada</span>
                            <span class="text-neutral-700">[PWD]</span>
                        </label>
                        <input type="password" id="passInput" name="pass" placeholder="••••••••"
                            class="custom-input w-full p-4 text-xs tracking-widest" required>
                        <span class="material-symbols-outlined input-icon group-focus-within:text-red-500">key</span>
                        <span class="material-symbols-outlined toggle-password hover:scale-110"
                            onclick="togglePassVisibility(event)">visibility</span>
                    </div>

                    <div class="pt-6">
                        <button type="submit"
                            class="w-full bg-red-600 text-white border border-red-500 py-5 font-mono font-bold text-xs uppercase tracking-[0.2em] hover:bg-white hover:text-black hover:border-white transition-all flex items-center justify-center gap-3 group active:scale-95 shadow-[0_0_15px_rgba(239,68,68,0.3)] hover:shadow-[0_0_25px_rgba(255,255,255,0.5)]">
                            Ejecutar Autorización
                            <span class="material-symbols-outlined text-[16px] group-hover:translate-x-1 transition-transform">login</span>
                        </button>
                    </div>
                </form>

                <div class="mt-8 pt-6 border-t border-neutral-900 text-center relative z-10">
                    <p class="text-neutral-500 text-[9px] font-mono uppercase tracking-[0.2em]">
                        ¿USUARIO NO DETECTADO?
                        <a href="registro.php"
                            class="text-white hover:text-red-500 transition-colors ml-1 underline decoration-neutral-700 underline-offset-4 hover:decoration-red-500 block mt-2 md:inline md:mt-0">
                            > Inicializar_Nódulo.exe
                        </a>
                    </p>
                </div>
            </div>
            
            <div class="bg-red-600 h-1 w-full absolute bottom-0 left-0"></div>
        </div>

        <p class="text-center mt-12 text-neutral-700 text-[9px] font-mono uppercase tracking-[0.4em] select-none">
            VOGUE-TEC &copy; 2026 // MODA + TECNOLOGÍA
        </p>
    </div>

    <script>
        function togglePassVisibility(event) {
            const passInput = document.getElementById('passInput');
            const icon = event.target;
            if (passInput.type === 'password') {
                passInput.type = 'text';
                icon.innerText = 'visibility_off';
                icon.classList.add('text-red-500'); // Opcional: cambio de color al revelar
            } else {
                passInput.type = 'password';
                icon.innerText = 'visibility';
                icon.classList.remove('text-red-500');
            }
        }
    </script>

</body>

</html>