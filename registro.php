<?php 
include 'config.php'; 

// SOLUCIÓN BUG 1: Iniciar sesión de manera segura antes de validar $_SESSION
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// BLINDAJE 1: Prevención de colisión de sesiones. 
// Si el usuario ya está autenticado, no tiene nada que hacer en el registro.
if (isset($_SESSION['usuario'])) {
    header("Location: index.php");
    exit();
}

// Lógica de captura segura de errores enviados por auth_controller.php
$error_registro = false;
$mensaje_error = "";

if (isset($_GET['error'])) {
    $error_registro = true;
    // Sanitizamos la entrada por seguridad (Prevención XSS DOM)
    $codigo_error = htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8');
    
    // Mapeo estricto de errores
    switch ($codigo_error) {
        case 'empty_fields':
            $mensaje_error = "Parámetros incompletos. El sistema requiere todos los datos.";
            break;
        case 'user_taken':
            $mensaje_error = "El Alias solicitado ya está asignado a otro nodo en la red.";
            break;
        case 'pass_short':
            $mensaje_error = "Nivel de encriptación débil. Mínimo 8 caracteres requeridos.";
            break;
        case 'db_error':
            $mensaje_error = "Fallo de conexión con el núcleo. Intente de nuevo.";
            break;
        default:
            $mensaje_error = "Anomalía de registro detectada.";
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="es" class="dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Crear Cuenta | VOGUE-TEC</title>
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
        /* ANIMACIÓN DEL FONDO INFINITO */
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
            Abortar_Registro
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
                <p class="text-neutral-400 text-[9px] font-mono uppercase tracking-[0.3em] blinking-cursor">Inicializando Nuevo Nódulo</p>
            </div>
        </div>

        <div class="panel-container bracket-box p-0 relative overflow-hidden flex flex-col">

            <div class="bg-neutral-900 border-b border-neutral-800 px-4 py-2 flex justify-between items-center relative z-10">
                <div class="flex gap-2">
                    <div class="w-2 h-2 rounded-full bg-red-500/50"></div>
                    <div class="w-2 h-2 rounded-full bg-yellow-500/50"></div>
                    <div class="w-2 h-2 rounded-full bg-green-500/50"></div>
                </div>
                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">SYS_REG // ROOT_ACCESS: PENDING</span>
            </div>

            <div class="p-8 md:p-10 relative z-10">
                <header class="mb-8 text-center border-b border-neutral-900 pb-6">
                    <h1 class="text-2xl font-black uppercase tracking-tighter text-white">
                        Crear <span class="text-red-500 drop-shadow-[0_0_10px_rgba(239,68,68,0.4)]">Identidad</span>
                    </h1>
                    <p class="text-neutral-500 text-[9px] font-mono uppercase tracking-widest mt-2">> Establece tus credenciales de acceso</p>
                </header>

                <?php if ($error_registro): ?>
                    <div class="border border-red-500/30 bg-[#050505] text-red-500 p-4 mb-6 text-[9px] font-mono uppercase tracking-widest flex items-start gap-4 shadow-[0_0_15px_rgba(239,68,68,0.2)] relative overflow-hidden animate-pulse">
                        <div class="absolute left-0 top-0 bottom-0 w-1 bg-red-500"></div>
                        <span class="material-symbols-outlined text-xl">gpp_bad</span>
                        <div>
                            <p class="font-bold text-white mb-1">[ PROTOCOLO DENEGADO ]</p>
                            <p class="text-red-500/80"><?php echo $mensaje_error; ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <form action="auth_controller.php?type=register" method="POST" class="space-y-6" onsubmit="return validarRegistro(event)">

                    <div class="input-group group">
                        <label class="block text-[9px] font-mono uppercase text-neutral-500 mb-2 tracking-widest px-1 flex justify-between">
                            <span>> Alias_De_Acceso</span>
                            <span class="text-neutral-700">[STR]</span>
                        </label>
                        <input type="text" name="user" placeholder="Ej. CyberPunk_99"
                            maxlength="15" pattern="[a-zA-Z0-9_]+" title="Solo letras, números y guiones bajos (_)"
                            class="custom-input w-full p-4 text-xs tracking-widest" required autocomplete="off">
                        <span class="material-symbols-outlined input-icon group-focus-within:text-red-500">person_add</span>
                    </div>

                    <div class="input-group group">
                        <label class="block text-[9px] font-mono uppercase text-neutral-500 mb-2 tracking-widest px-1 flex justify-between">
                            <span>> Clave_Encriptada</span>
                            <span class="text-neutral-700">[PWD]</span>
                        </label>
                        <input type="password" id="passInput" name="pass" placeholder="Mínimo 8 caracteres"
                            class="custom-input w-full p-4 text-xs tracking-widest" required minlength="8" oninput="evaluarSeguridad()" autocomplete="new-password">
                        <span class="material-symbols-outlined input-icon group-focus-within:text-red-500">lock</span>
                        <span class="material-symbols-outlined toggle-password hover:scale-110"
                            onclick="togglePassVisibility('passInput', this)">visibility</span>
                    </div>

                    <div class="bg-black/50 border border-neutral-800 p-4 -mt-2">
                        <div class="flex justify-between items-center mb-3">
                            <span class="text-[8px] font-mono text-neutral-500 uppercase tracking-widest flex items-center gap-2">
                                <span class="material-symbols-outlined text-[12px]">analytics</span>
                                Diagnóstico de cifrado
                            </span>
                            <span id="strengthText" class="text-[8px] font-mono font-bold text-neutral-600 uppercase tracking-widest">ESPERANDO DATOS</span>
                        </div>
                        
                        <div class="h-1 w-full bg-neutral-900 overflow-hidden mb-4 border border-neutral-800 rounded-full">
                            <div id="strengthBar" class="h-full w-0 bg-neutral-600 transition-all duration-500 ease-out"></div>
                        </div>

                        <div class="space-y-2 text-[9px] font-mono uppercase tracking-widest text-neutral-600 transition-colors">
                            <div id="req-len" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-len" class="material-symbols-outlined text-[12px]">close</span>
                                Mínimo 8 Caracteres
                            </div>
                            <div id="req-up" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-up" class="material-symbols-outlined text-[12px]">close</span>
                                1 Letra Mayúscula [A-Z]
                            </div>
                            <div id="req-sym" class="flex items-center gap-2 transition-colors duration-300">
                                <span id="icon-sym" class="material-symbols-outlined text-[12px]">close</span>
                                1 Símbolo [!@#$%&...]
                            </div>
                        </div>
                    </div>

                    <div class="input-group group">
                        <label class="block text-[9px] font-mono uppercase text-neutral-500 mb-2 tracking-widest px-1 flex justify-between">
                            <span>> Verificar_Clave</span>
                            <span class="text-neutral-700">[CHK]</span>
                        </label>
                        <input type="password" id="passConfirmInput" name="pass_confirm" placeholder="Confirma tu encriptación"
                            class="custom-input w-full p-4 text-xs tracking-widest" required minlength="8" oninput="limpiarError()" autocomplete="new-password">
                        <span class="material-symbols-outlined input-icon group-focus-within:text-red-500">lock</span>
                        <span class="material-symbols-outlined toggle-password hover:scale-110"
                            onclick="togglePassVisibility('passConfirmInput', this)">visibility</span>
                    </div>

                    <div id="error-msg" class="hidden border border-red-500/30 bg-[#050505] text-red-500 p-3 mt-4 text-[9px] font-mono uppercase tracking-widest flex items-center gap-3 shadow-[0_0_15px_rgba(239,68,68,0.2)] relative overflow-hidden animate-pulse">
                        <div class="absolute left-0 top-0 bottom-0 w-1 bg-red-500"></div>
                        <span class="material-symbols-outlined text-base">gpp_bad</span>
                        <span><strong id="error-title">[ ERROR CRÍTICO ]</strong><br><span id="error-desc">Los hashes de seguridad no coinciden.</span></span>
                    </div>

                    <div class="pt-6">
                        <button type="submit"
                            class="w-full bg-white text-black border border-white py-5 font-mono font-bold text-xs uppercase tracking-[0.2em] hover:bg-red-600 hover:text-white hover:border-red-600 transition-all flex items-center justify-center gap-3 group active:scale-95 shadow-[0_0_15px_rgba(255,255,255,0.2)] hover:shadow-[0_0_25px_rgba(239,68,68,0.5)]">
                            Generar Nódulo
                            <span class="material-symbols-outlined text-[16px] group-hover:rotate-180 transition-transform duration-500">sync</span>
                        </button>
                    </div>
                </form>

                <div class="mt-8 pt-6 border-t border-neutral-900 text-center">
                    <p class="text-neutral-500 text-[9px] font-mono uppercase tracking-[0.2em]">
                        ¿IDENTIDAD YA REGISTRADA?
                        <a href="login.php"
                            class="text-white hover:text-red-500 transition-colors ml-1 underline decoration-neutral-700 underline-offset-4 hover:decoration-red-500 block mt-2 md:inline md:mt-0">
                            > Ejecutar_Login.exe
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
        function togglePassVisibility(inputId, iconElement) {
            const passInput = document.getElementById(inputId);
            if (passInput.type === 'password') {
                passInput.type = 'text';
                iconElement.innerText = 'visibility_off';
            } else {
                passInput.type = 'password';
                iconElement.innerText = 'visibility';
            }
        }

        // --- LÓGICA DEL ESCÁNER DE SEGURIDAD HUD ---
        function evaluarSeguridad() {
            const val = document.getElementById('passInput').value;
            const strengthBar = document.getElementById('strengthBar');
            const strengthText = document.getElementById('strengthText');
            
            // Requisitos
            const reqLen = document.getElementById('req-len');
            const reqUp = document.getElementById('req-up');
            const reqSym = document.getElementById('req-sym');
            const iconLen = document.getElementById('icon-len');
            const iconUp = document.getElementById('icon-up');
            const iconSym = document.getElementById('icon-sym');

            let score = 0;
            let meetsAll = true;

            // Limpiar error al escribir
            limpiarError();

            // SOLUCIÓN BUG 3: Reiniciar texto Y también iconos cuando el input vuelve a estar vacío
            if (val.length === 0) {
                strengthBar.style.width = '0%';
                strengthText.innerText = 'ESPERANDO DATOS';
                strengthText.className = 'text-[8px] font-mono font-bold text-neutral-600 uppercase tracking-widest';
                
                reqLen.className = 'flex items-center gap-2 transition-colors duration-300 text-neutral-600';
                reqUp.className = 'flex items-center gap-2 transition-colors duration-300 text-neutral-600';
                reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-neutral-600';
                
                iconLen.innerText = 'close';
                iconUp.innerText = 'close';
                iconSym.innerText = 'close';
                return;
            }

            // 1. Longitud >= 8
            if (val.length >= 8) {
                score++;
                iconLen.innerText = 'check';
                reqLen.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false;
                iconLen.innerText = 'close';
                reqLen.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            // 2. Mayúscula
            if (/[A-Z]/.test(val)) {
                score++;
                iconUp.innerText = 'check';
                reqUp.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false;
                iconUp.innerText = 'close';
                reqUp.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            // 3. Símbolo Especial
            // SOLUCIÓN BUG 4: Uso de Regex expandida para abarcar cualquier símbolo estándar
            if (/[^A-Za-z0-9]/.test(val)) {
                score++;
                iconSym.innerText = 'check';
                reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-green-500 drop-shadow-[0_0_5px_rgba(34,197,94,0.5)]';
            } else {
                meetsAll = false;
                iconSym.innerText = 'close';
                reqSym.className = 'flex items-center gap-2 transition-colors duration-300 text-red-500';
            }

            // Puntos extra para la barra visual (si tiene minúsculas, números o es muy larga)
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

        // --- LÓGICA DEL FORMULARIO CON BLOQUEO INTELIGENTE ---
        function validarRegistro(event) {
            const pass = document.getElementById('passInput').value;
            const confirmPass = document.getElementById('passConfirmInput').value;
            const errorMsg = document.getElementById('error-msg');
            const confirmInput = document.getElementById('passConfirmInput');
            const passInput = document.getElementById('passInput');
            const titleError = document.getElementById('error-title');
            const descError = document.getElementById('error-desc');

            // 1. Validar si cumple todos los requisitos
            const tieneMayuscula = /[A-Z]/.test(pass);
            const tieneSimbolo = /[^A-Za-z0-9]/.test(pass); // Adaptado al Regex global
            const tieneLongitud = pass.length >= 8;

            if (!tieneLongitud || !tieneMayuscula || !tieneSimbolo) {
                event.preventDefault();
                errorMsg.classList.remove('hidden');
                titleError.innerText = '[ PROTOCOLO DENEGADO ]';
                descError.innerHTML = 'La encriptación no cumple con los<br>requisitos mínimos de seguridad del sistema.';
                passInput.style.borderColor = '#ef4444';
                passInput.focus();
                return false;
            }

            // 2. Validar que las contraseñas coincidan
            if (pass !== confirmPass) {
                event.preventDefault(); 
                errorMsg.classList.remove('hidden');
                titleError.innerText = '[ ERROR DE INTEGRIDAD ]';
                descError.innerHTML = 'Los hashes de confirmación<br>no coinciden.';
                confirmInput.style.borderColor = '#ef4444'; 
                confirmInput.focus(); 
                return false;
            }

            return true;
        }

        function limpiarError() {
            document.getElementById('error-msg').classList.add('hidden');
            document.getElementById('passConfirmInput').style.borderColor = ''; 
            document.getElementById('passInput').style.borderColor = '';
        }
    </script>

</body>

</html>