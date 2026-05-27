<?php
session_start();
include 'config.php';

// SEGURIDAD: Solo el admin puede ver este formulario
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// BLINDAJE Y LÓGICA DE EDICIÓN: Obtener el ID de forma segura
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header("Location: admin_productos.php?error=invalid_id");
    exit();
}

$id_producto = (int) $_GET['id'];

// Consultar los datos actuales del producto
$query_prod = mysqli_query($conexion, "SELECT * FROM productos WHERE id = $id_producto");
if (mysqli_num_rows($query_prod) == 0) {
    // Si el producto no existe, abortar
    header("Location: admin_productos.php?error=not_found");
    exit();
}
$producto = mysqli_fetch_assoc($query_prod);

// OBTENER CATEGORÍAS DINÁMICAS
$res_cats = mysqli_query($conexion, "SELECT * FROM categorias ORDER BY nombre ASC");

// NÚCLEO NUEVO: OBTENER GALERÍA DE IMÁGENES SECUNDARIAS
$res_galeria = mysqli_query($conexion, "SELECT * FROM productos_imagenes WHERE id_producto = $id_producto");

// --- INYECCIÓN: OBTENER VARIACIONES EXISTENTES ---
$res_variaciones = mysqli_query($conexion, "SELECT * FROM producto_variaciones WHERE id_producto = $id_producto");
$variaciones_db = [];
if ($res_variaciones) {
    while ($var = mysqli_fetch_assoc($res_variaciones)) {
        $variaciones_db[] = $var;
    }
}
$tiene_variaciones = count($variaciones_db) > 0;
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Modificar Registro | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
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
        });
    </script>

    <style>
        /* --- BLOQUEO ESTRICTO DE SCROLL HORIZONTAL --- */
        html, body {
            max-width: 100vw;
            overflow-x: hidden !important;
            width: 100%;
            margin: 0;
            padding: 0;
        }

        ::selection {
            background-color: #ef4444; 
            color: #ffffff;
        }

        /* --- FILTRO CRT (Monitor Antiguo Hacker) --- */
        body::after {
            content: " ";
            display: block;
            position: fixed;
            top: 0; left: 0; bottom: 0; right: 0;
            background: linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.25) 50%), linear-gradient(90deg, rgba(255, 0, 0, 0.06), rgba(0, 255, 0, 0.02), rgba(0, 0, 255, 0.06));
            z-index: 100;
            background-size: 100% 2px, 3px 100%;
            pointer-events: none;
            opacity: 0.15;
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
                radial-gradient(circle at 10% 10%, rgba(239, 68, 68, 0.15) 0%, transparent 40%),
                radial-gradient(circle at 90% 90%, rgba(239, 68, 68, 0.1) 0%, transparent 40%),
                linear-gradient(rgba(255, 255, 255, 0.02) 1px, transparent 1px),
                linear-gradient(90deg, rgba(255, 255, 255, 0.02) 1px, transparent 1px);
            background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px;
            background-attachment: fixed;
            animation: gridScroll 4s linear infinite;
        }

        .font-mono { font-family: 'JetBrains Mono', monospace; }

        /* --- CURSOR CMD BLOQUE --- */
        .cmd-cursor::after {
            content: '█';
            animation: blinkBlock 1s step-start infinite;
            color: #ef4444;
            margin-left: 5px;
            display: inline-block;
            vertical-align: bottom;
        }

        .cmd-cursor-block {
            display: inline-block;
            width: 6px;
            height: 10px;
            background-color: currentColor;
            vertical-align: middle;
            margin-left: 3px;
            animation: blinkBlock 1s step-end infinite;
        }

        @keyframes blinkBlock { 50% { opacity: 0; } }

        /* --- CARGA SECUENCIAL TIPO TERMINAL --- */
        @keyframes printBlock {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .stagger-load {
            opacity: 0;
            animation: printBlock 0.3s ease-out forwards;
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

        .panel-container {
            background: rgba(10, 10, 10, 0.85);
            backdrop-filter: blur(10px);
            border: 1px solid #1a1a1a;
            box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); 
            position: relative;
            z-index: 10;
        }

        input[type="number"]::-webkit-inner-spin-button,
        input[type="number"]::-webkit-outer-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        input[type="number"] {
            -moz-appearance: textfield;
            appearance: textfield; 
        }

        .input-field {
            background: transparent;
            border: none;
            border-bottom: 1px solid #262626;
            color: white;
            font-family: 'JetBrains Mono', monospace;
            transition: all 0.2s ease;
        }

        .input-field:focus {
            outline: none;
            border-bottom-color: #ef4444;
            background: rgba(239, 68, 68, 0.02);
        }

        .label-text {
            font-size: 10px;
            font-family: 'JetBrains Mono', monospace;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: #737373;
            margin-bottom: 8px;
            display: flex;
            justify-content: space-between;
        }

        .upload-area {
            border: 1px dashed #262626;
            background: #0a0a0a;
            transition: all 0.2s ease;
            cursor: pointer;
        }

        .upload-area:hover {
            border-color: #ef4444;
            background: rgba(239, 68, 68, 0.02);
        }

        .color-node {
            width: 40px;
            height: 40px;
            border: 1px solid #262626;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: all 0.2s ease;
        }

        .color-node:hover {
            border-color: #ef4444;
        }

        .custom-color-input {
            opacity: 0;
            position: absolute;
            pointer-events: none;
            width: 0;
            height: 0;
        }

        .no-scrollbar::-webkit-scrollbar { display: none; }
        ::-webkit-scrollbar { width: 4px; height: 4px; }
        ::-webkit-scrollbar-track { background: #050505; }
        ::-webkit-scrollbar-thumb { background: #262626; }
        ::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        /* ----- ESTILOS MODAL Y CMD ----- */
        .modal { display: none; background: rgba(3, 3, 3, 0.95); backdrop-filter: blur(10px); }
        .modal.active { display: flex; animation: fadeIn 0.2s ease-out forwards; }
        @keyframes fadeIn { from { opacity: 0; transform: scale(0.98); } to { opacity: 1; transform: scale(1); } }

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

        /* ----- CLASES MÁGICAS PARA MODO CLARO ----- */
        html.light-theme {
            filter: invert(1) hue-rotate(180deg) contrast(1.05);
            background-color: #ffffff;
        }
        
        /* Des-invertir imágenes y muestras de color para que mantengan su tono real */
        html.light-theme img,
        html.light-theme .color-node,
        html.light-theme .color-swatch {
            filter: invert(1) hue-rotate(180deg);
        }
    </style>
</head>

<body class="p-6 md:p-12 min-h-screen relative z-10 pt-20">
    
    <div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80 pointer-events-none"></div>

    <div class="max-w-6xl mx-auto">
        
        <?php if (isset($_GET['msg']) && $_GET['msg'] === 'deleted_img'): ?>
            <div class="mb-8 panel-container bracket-box border-l-4 border-l-green-500 bg-green-950/20 p-4 flex items-center gap-4 animate-in fade-in duration-300">
                <span class="material-symbols-outlined text-green-500 text-lg">check_circle</span>
                <p class="text-xs font-mono tracking-widest text-green-400">> SYS_MSG: ARCHIVO GRÁFICO PURGADO DE LA BASE DE DATOS.</p>
            </div>
        <?php endif; ?>

        <?php if (isset($_GET['error']) && $_GET['error'] === 'foto_no_encontrada'): ?>
            <div class="mb-8 panel-container bracket-box border-l-4 border-l-red-500 bg-red-950/20 p-4 flex items-center gap-4 animate-in fade-in duration-300">
                <span class="material-symbols-outlined text-red-500 text-lg">warning</span>
                <p class="text-xs font-mono tracking-widest text-red-400">> SYS_ERROR: FALLO AL INTENTAR ELIMINAR EL ARCHIVO.</p>
            </div>
        <?php endif; ?>

        <header class="flex flex-col md:flex-row justify-between items-start md:items-end mb-12 gap-8 border-b border-neutral-900 pb-8">
            <div>
                <div class="flex items-center gap-3 mb-2 cursor-default">
                    <div class="w-3 h-3 bg-red-500 rounded-full animate-pulse shadow-[0_0_10px_rgba(239,68,68,0.7)]"></div>
                    <h1 class="text-3xl font-black tracking-widest uppercase cmd-cursor">Update<span class="text-red-500">_Target</span></h1>
                </div>
                <p class="text-neutral-500 font-mono text-[10px] uppercase tracking-[0.2em]">
                    SYSTEM_MODE: EDIT_HW // PROTOCOL v2.1 // ID: <?php echo str_pad($id_producto, 4, '0', STR_PAD_LEFT); ?>
                </p>
            </div>
            <div class="flex gap-3 mt-4 sm:mt-0 items-center">
                <button type="button" onclick="toggleTheme()" id="themeIcon" class="material-symbols-outlined text-lg text-neutral-500 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all mr-2" title="Cambiar Tema">
                    light_mode
                </button>
                <a href="admin_productos.php" class="px-5 py-2.5 border border-red-900/50 text-red-500 bg-red-950/10 text-xs font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white hover:border-red-600 hover:shadow-[0_0_15px_rgba(239,68,68,0.5)] transition-all shadow-sm">
                    [ Abortar ]
                </a>
            </div>
        </header>

        <form action="actualizar_producto.php" method="POST" enctype="multipart/form-data">
            <input type="hidden" name="id_producto" value="<?php echo $id_producto; ?>">
            
            <input type="hidden" name="stock" value="<?php echo htmlspecialchars($producto['stock'] ?? '0', ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="precio" id="hiddenBasePrice" value="<?php echo htmlspecialchars($producto['precio'] ?? '0', ENT_QUOTES, 'UTF-8'); ?>">

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 mb-8">
                <div class="lg:col-span-8 space-y-8">
                    
                    <div class="panel-container bracket-box p-8 stagger-load" style="animation-delay: 0.1s;">
                        <div class="border-b border-neutral-800 pb-2 mb-6 flex justify-between items-center">
                            <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ 0x00A1 ] SYSTEM // DATA_INPUT</span>
                            <span class="w-1.5 h-1.5 bg-yellow-500 rounded-full animate-pulse"></span>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                            <div class="md:col-span-2">
                                <label class="label-text">
                                    <span><span class="text-red-500">root@sys</span>:~$ ./set_model</span>
                                    <span id="nombreCounter" class="text-neutral-600">0/100</span>
                                </label>
                                <input type="text" name="nombre" id="nombreInput" placeholder="Modelo del dispositivo..."
                                    maxlength="100" oninput="updateCounter('nombreInput', 'nombreCounter', 100)"
                                    value="<?php echo htmlspecialchars($producto['nombre'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                    class="input-field w-full py-3 text-sm" required>
                            </div>
                            
                            <div class="md:col-span-2" id="catSelectWrapper">
                                <label class="label-text">
                                    <span><span class="text-red-500">root@sys</span>:~$ ./set_category</span>
                                </label>
                                <div class="relative w-full">
                                    <input type="text" name="categoria" id="categoriaInput" placeholder="[ SELECCIONAR_TIPO ]" required readonly
                                        class="input-field w-full py-3 text-sm cursor-pointer uppercase font-bold text-neutral-400 focus:text-white transition-colors"
                                        value="<?php echo htmlspecialchars($producto['categoria'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                        onclick="toggleCatDropdown()">
                                    <span class="material-symbols-outlined absolute right-2 top-1/2 -translate-y-1/2 text-neutral-600 pointer-events-none transition-transform duration-300" id="catArrow">arrow_drop_down</span>
                                    
                                    <div id="catDropdown" class="absolute left-0 right-0 top-full mt-2 bg-[#050505] border border-neutral-800 shadow-[0_15px_40px_rgba(239,68,68,0.15)] z-[100] hidden flex-col max-h-52 overflow-y-auto overflow-x-hidden no-scrollbar bracket-box">
                                        <?php mysqli_data_seek($res_cats, 0); ?>
                                        <?php while ($c = mysqli_fetch_assoc($res_cats)): ?>
                                            <?php $safe_cat = htmlspecialchars($c['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                            <div onclick="selectCategory('<?php echo $safe_cat; ?>')" class="px-5 py-3.5 text-[11px] font-mono text-neutral-400 hover:text-white hover:bg-red-600/10 hover:border-l-2 hover:border-red-500 transition-all cursor-pointer border-b border-neutral-900/50 uppercase tracking-widest flex items-center gap-3">
                                                <span class="material-symbols-outlined text-[14px] opacity-50 text-red-500">folder_open</span>
                                                <?php echo strtoupper($safe_cat); ?>
                                            </div>
                                        <?php endwhile; ?>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-8 pt-8 border-t border-neutral-900">
                            <div class="flex justify-between items-end mb-2 w-full">
                                <label class="text-[10px] font-mono uppercase text-neutral-500 tracking-[0.1em]">
                                    <span class="text-red-500">root@sys</span>:~$ nano specs.txt
                                </label>
                                <div class="flex items-center gap-3">
                                    <span id="descCounter" class="text-[9px] font-mono text-neutral-600">0/10000</span>
                                </div>
                            </div>
                            <textarea name="descripcion" id="descInput" rows="4" maxlength="10000"
                                placeholder="Escriba especificaciones técnicas, procesador, RAM, pantalla, batería..."
                                oninput="updateCounter('descInput', 'descCounter', 10000)"
                                class="input-field w-full py-3 text-sm resize-none leading-relaxed"><?php echo htmlspecialchars($producto['descripcion'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-8 items-stretch">
                        
                        <div class="panel-container bracket-box p-8 flex flex-col stagger-load" style="animation-delay: 0.2s;">
                            <div class="border-b border-neutral-800 pb-2 mb-6">
                                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ 0x00B2 ] SYSTEM // HW_VARIATIONS</span>
                            </div>
                            
                            <label class="label-text mb-4">
                                <span><span class="text-red-500">root@sys</span>:~$ ./set_variations -price -stock</span>
                            </label>

                            <div class="p-3 mb-6 border border-neutral-800 bg-[#050505] shadow-inner">
                                <p class="text-[9px] text-neutral-500 font-mono uppercase tracking-widest leading-relaxed">
                                    <span class="text-red-500">> INFO:</span> Define especificaciones dinámicas. <br>
                                    <span class="text-neutral-400">[Ej: 256GB - 16GB RAM -> $1141.36 -> 10 Unds]</span>
                                </p>
                            </div>

                            <div id="variationsContainer" class="space-y-3 mb-6 flex-1 overflow-y-auto max-h-[300px] pr-2 no-scrollbar">
                                
                                <?php if ($tiene_variaciones): ?>
                                    <?php foreach ($variaciones_db as $v): ?>
                                        <div class="flex flex-col xl:flex-row gap-3 items-start xl:items-center bg-[#050505]/50 p-4 border border-neutral-800/50 shadow-inner group">
                                            <div class="w-full xl:w-2/5">
                                                <input type="text" name="var_nombre[]" value="<?php echo htmlspecialchars($v['nombre'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Spec (Opcional)" class="input-field w-full py-2 text-[11px] font-mono">
                                            </div>
                                            <div class="relative flex items-center w-full xl:w-1/4">
                                                <span class="text-red-500 font-mono mr-2 text-[11px]">$</span>
                                                <input type="number" step="0.01" min="0" name="var_precio[]" value="<?php echo htmlspecialchars($v['precio'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Precio" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return (event.charCode >= 48 && event.charCode <= 57) || event.charCode === 46" oninput="if(this.value < 0) this.value = Math.abs(this.value); updateBasePrice();" required>
                                            </div>
                                            <div class="w-full xl:w-1/4">
                                                <input type="number" min="0" step="1" name="var_stock[]" value="<?php echo htmlspecialchars($v['stock'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Stock" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return event.charCode >= 48 && event.charCode <= 57" oninput="if(this.value < 0) this.value = Math.abs(this.value); this.value = Math.floor(this.value);" required>
                                            </div>
                                            <button type="button" onclick="this.parentElement.remove(); updateBasePrice();" class="w-full xl:w-auto text-neutral-600 hover:text-red-500 transition-colors py-2 xl:py-0 text-center border border-transparent hover:border-red-900 bg-black xl:bg-transparent mt-2 xl:mt-0" title="Eliminar Variación">
                                                <span class="material-symbols-outlined text-sm">close</span>
                                            </button>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="flex flex-col xl:flex-row gap-3 items-start xl:items-center bg-[#050505]/50 p-4 border border-neutral-800/50 shadow-inner group">
                                        <div class="w-full xl:w-2/5">
                                            <input type="text" name="var_nombre[]" placeholder="Spec (Opcional)" class="input-field w-full py-2 text-[11px] font-mono">
                                        </div>
                                        <div class="relative flex items-center w-full xl:w-1/4">
                                            <span class="text-red-500 font-mono mr-2 text-[11px]">$</span>
                                            <input type="number" step="0.01" min="0" name="var_precio[]" placeholder="Precio" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return (event.charCode >= 48 && event.charCode <= 57) || event.charCode === 46" oninput="if(this.value < 0) this.value = Math.abs(this.value); updateBasePrice();" required>
                                        </div>
                                        <div class="w-full xl:w-1/4">
                                            <input type="number" min="0" step="1" name="var_stock[]" placeholder="Stock" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return event.charCode >= 48 && event.charCode <= 57" oninput="if(this.value < 0) this.value = Math.abs(this.value); this.value = Math.floor(this.value);" required>
                                        </div>
                                        <button type="button" onclick="this.parentElement.remove(); updateBasePrice();" class="w-full xl:w-auto text-neutral-600 hover:text-red-500 transition-colors py-2 xl:py-0 text-center border border-transparent hover:border-red-900 bg-black xl:bg-transparent mt-2 xl:mt-0" title="Eliminar Variación">
                                            <span class="material-symbols-outlined text-sm">close</span>
                                        </button>
                                    </div>
                                <?php endif; ?>

                            </div>

                            <button type="button" onclick="addVariationRow()" class="mt-auto border border-neutral-800 bg-[#0a0a0a] text-neutral-500 px-5 py-2.5 text-[9px] font-mono uppercase tracking-widest hover:border-red-500 hover:text-red-400 transition-all shadow-sm flex items-center justify-center gap-2">
                                <span class="material-symbols-outlined text-[14px]">add</span>
                                [ ADD_TIER ]
                            </button>
                        </div>

                        <div class="panel-container bracket-box p-8 flex flex-col stagger-load" style="animation-delay: 0.3s;">
                            <div class="border-b border-neutral-800 pb-2 mb-6">
                                <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ 0x00C3 ] SYSTEM // CHASSIS_FINISH</span>
                            </div>
                            <label class="label-text mb-4">
                                <span><span class="text-red-500">root@sys</span>:~$ ./set_chassis_color -hex</span>
                            </label>
                            
                            <div class="p-3 mb-6 border border-neutral-800 bg-[#050505] shadow-inner">
                                <p class="text-[9px] text-neutral-500 font-mono uppercase tracking-widest leading-relaxed">
                                    <span class="text-red-500">> INFO:</span> Selecciona el color y presiona el botón para inyectarlo al sistema.
                                </p>
                            </div>

                            <div class="flex gap-4 items-center mb-6">
                                <input type="color" id="colorPicker" value="#ef4444" class="custom-color-input" oninput="updateTriggerColor(this.value)">
                                <div id="colorCircle" onclick="document.getElementById('colorPicker').click()" class="color-node bg-red-600 shadow-sm shrink-0">
                                    <span class="material-symbols-outlined text-white text-sm">palette</span>
                                </div>
                                <button type="button" onclick="addColor()" class="w-full border border-neutral-700 bg-black text-neutral-300 px-5 py-[11px] text-[9px] font-mono uppercase tracking-widest hover:bg-white hover:text-black hover:border-white transition-all shadow-sm">
                                    [ Push_Color ]
                                </button>
                            </div>
                            <div id="colorContainer" class="flex flex-wrap gap-2 p-3 border border-neutral-800 bg-[#050505] flex-1 min-h-[120px] items-start content-start overflow-y-auto no-scrollbar shadow-inner">
                            </div>
                            <input type="hidden" name="colores" id="coloresInput" value="<?php echo htmlspecialchars($producto['colores'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                        </div>

                    </div>
                </div>

                <div class="lg:col-span-4 space-y-8">
                    <div class="panel-container bracket-box p-8 flex flex-col h-full stagger-load" style="animation-delay: 0.4s;">
                        <div class="border-b border-neutral-800 pb-2 mb-6">
                            <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ 0x00D4 ] SYSTEM // MEDIA_ASSETS</span>
                        </div>
                        <label class="label-text mb-4">
                            <span><span class="text-red-500">root@sys</span>:~$ ./upload -img_front -update [max:2MB]</span>
                        </label>
                        <div class="relative flex-1 min-h-[350px]">
                            <input type="file" name="foto" id="fotoInput" class="hidden" accept=".jpg,.jpeg,.png,.webp,.avif,.gif">
                            <label for="fotoInput" class="upload-area w-full h-full flex flex-col items-center justify-center relative group p-2 shadow-inner">
                                <div id="uploadPlaceholder" class="text-center p-6 transition-all duration-300 hidden">
                                    <span class="material-symbols-outlined text-4xl text-red-600 mb-4 group-hover:scale-110 transition-transform drop-shadow-[0_0_10px_rgba(239,68,68,0.5)]">add_a_photo</span>
                                    <p class="text-[10px] font-mono uppercase tracking-widest text-neutral-500">Subir Render Frontal</p>
                                </div>
                                <img id="imgPreview" class="absolute inset-0 w-full h-full object-contain bg-white border border-neutral-800">
                            </label>
                        </div>

                        <div class="mt-8 pt-6 border-t border-neutral-900">
                            <label class="label-text">
                                <span><span class="text-red-500">root@sys</span>:~$ ./link_review_id</span>
                            </label>
                            <input type="text" name="video" placeholder="ID Video Review (ej. dQw4w9WgXcQ)" 
                                maxlength="11" pattern="[a-zA-Z0-9_-]{11}" title="Debe contener exactamente 11 caracteres (ID del video)"
                                value="<?php echo htmlspecialchars($producto['video_catwalk'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                class="input-field w-full py-3 text-sm">
                        </div>
                    </div>
                </div>
            </div>

            <div class="space-y-8">
                
                <?php if (mysqli_num_rows($res_galeria) > 0): ?>
                <div class="panel-container bracket-box p-8 stagger-load" style="animation-delay: 0.45s;">
                    <div class="border-b border-neutral-800 pb-2 mb-6">
                        <span class="text-[8px] font-mono uppercase text-neutral-500 tracking-widest">[ DATA_VOLUMES // ARCHIVOS_ALMACENADOS ]</span>
                    </div>
                    <label class="label-text mb-4">
                        <span><span class="text-red-500">root@sys</span>:~$ ./manage_gallery -purge</span>
                    </label>
                    
                    <div class="flex flex-wrap gap-4 mt-4">
                        <?php while ($img = mysqli_fetch_assoc($res_galeria)): ?>
                            <div class="relative w-28 h-28 border border-neutral-700 bg-[#050505] overflow-hidden group/stored hover:border-red-500 transition-colors shadow-sm">
                                <img src="<?php echo htmlspecialchars($img['ruta_imagen'], ENT_QUOTES, 'UTF-8'); ?>" class="w-full h-full object-contain bg-white group-hover/stored:opacity-30 group-hover/stored:blur-[2px] transition-all duration-300">
                                
                                <div class="absolute inset-0 flex flex-col items-center justify-center opacity-0 group-hover/stored:opacity-100 transition-opacity duration-300">
                                    <a href="eliminar_foto_galeria.php?id=<?php echo $img['id']; ?>&prod=<?php echo $id_producto; ?>" 
                                       onclick="return confirm('¿PURGAR ESTA IMAGEN DEL SISTEMA?');"
                                       class="flex flex-col items-center justify-center text-red-500 hover:text-red-400 transition-colors p-2 bg-black/50 border border-transparent hover:border-red-500 w-full h-full">
                                        <span class="material-symbols-outlined text-2xl mb-1 drop-shadow-[0_0_5px_rgba(239,68,68,0.5)]">delete_forever</span>
                                        <span class="text-[9px] font-mono uppercase tracking-widest font-bold">Purgar</span>
                                    </a>
                                </div>
                            </div>
                        <?php endwhile; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="panel-container bracket-box p-8 stagger-load" style="animation-delay: 0.5s;">
                    <label class="label-text mb-6">
                        <span><span class="text-red-500">root@sys</span>:~$ ./upload -gallery_hw [max:10|2MB/ea]</span>
                    </label>
                    <div class="relative mb-8">
                        <input type="file" name="fotos[]" id="galeriaInput" class="hidden" accept=".jpg,.jpeg,.png,.webp,.avif,.gif" multiple onchange="previewImages(event)">
                        <label for="galeriaInput" class="upload-area flex items-center justify-center gap-3 w-full p-6 group shadow-inner">
                            <span class="material-symbols-outlined text-neutral-500 group-hover:text-red-500 transition-colors">memory</span>
                            <span class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 group-hover:text-red-500 transition-colors">Adjuntar Tomas del Hardware (Máx. 10)</span>
                        </label>
                    </div>
                    <div id="galeriaPreview" class="flex flex-wrap gap-4 mt-8 empty:hidden"></div>
                </div>

                <button type="submit" class="w-full border border-yellow-500 bg-yellow-600/10 py-6 font-mono font-bold text-[11px] text-yellow-500 uppercase tracking-[0.4em] hover:bg-yellow-600 hover:text-black hover:shadow-[0_0_25px_rgba(234,179,8,0.6)] transition-all flex items-center justify-center gap-3 relative overflow-hidden group stagger-load" style="animation-delay: 0.6s;">
                    <div class="absolute inset-0 bg-yellow-600 translate-y-[100%] group-hover:translate-y-0 transition-transform duration-300 ease-in-out z-0"></div>
                    <span class="material-symbols-outlined text-lg relative z-10">system_update_alt</span>
                    <span class="relative z-10">./EXECUTE_UPDATE.sh</span>
                </button>
            </div>
        </form>
    </div>

    <div id="sysAlertModal" class="modal fixed inset-0 z-[200] items-center justify-center p-4">
        <div class="cmd-terminal bracket-box p-0 max-w-lg w-full relative border border-red-500 shadow-[0_0_30px_rgba(239,68,68,0.3)] bg-black/95" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-red-900/50 bg-red-950/20">
                <div class="cmd-dot bg-red-600 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-red-400 tracking-widest ml-2">SYS_WARN // PROTOCOL_HALTED</span>
            </div>
            <div class="p-8">
                <div class="flex items-center gap-4 mb-4">
                    <span class="material-symbols-outlined text-red-500 text-3xl">warning</span>
                    <h3 class="text-red-500 font-black uppercase tracking-widest text-lg">[ OPERACIÓN ABORTADA ]</h3>
                </div>
                <p id="sysAlertMessage" class="text-xs font-mono text-neutral-300 leading-relaxed mb-6"></p>
                <div class="flex justify-end">
                    <button type="button" onclick="closeSysAlert()" class="border border-red-500 bg-red-600/10 text-red-500 px-6 py-2 text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all shadow-sm">
                        [ RECONOCER_Y_CERRAR ]
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        // --- FUNCIÓN PUENTE: ACTUALIZA EL PRECIO BASE OCULTO AUTOMÁTICAMENTE ---
        function updateBasePrice() {
            const firstPriceInput = document.querySelector('input[name="var_precio[]"]');
            const hiddenPrice = document.getElementById('hiddenBasePrice');
            if (firstPriceInput && hiddenPrice) {
                hiddenPrice.value = firstPriceInput.value || 0;
            } else if (hiddenPrice) {
                hiddenPrice.value = 0;
            }
        }

        // Inicialización de datos existentes para el EDIT mode
        document.addEventListener('DOMContentLoaded', () => {
            // Actualizar contadores iniciales
            updateCounter('nombreInput', 'nombreCounter', 100);
            updateCounter('descInput', 'descCounter', 10000);

            // Cargar imagen existente en el preview
            const currentImagePath = "<?php echo htmlspecialchars(addslashes($producto['imagen'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>";
            const imgPreview = document.getElementById('imgPreview');
            const placeholder = document.getElementById('uploadPlaceholder');
            
            if (currentImagePath !== "") {
                imgPreview.src = currentImagePath;
                imgPreview.classList.remove('hidden');
                placeholder.classList.add('hidden');
            } else {
                imgPreview.classList.add('hidden');
                placeholder.classList.remove('hidden');
            }

            // Cargar colores existentes
            const savedColors = document.getElementById('coloresInput').value;
            if (savedColors) {
                selectedColors = savedColors.split(',').filter(c => c.trim() !== '');
                updateColorPreview();
            }
        });

        // --- SISTEMA DE PRECIOS DINÁMICOS / VARIACIONES ---
        function addVariationRow() {
            const container = document.getElementById('variationsContainer');
            const row = document.createElement('div');
            
            row.className = "flex flex-col xl:flex-row gap-3 items-start xl:items-center bg-[#050505]/50 p-4 border border-neutral-800/50 shadow-inner group stagger-load";
            row.style.animationDelay = "0s"; 
            
            row.innerHTML = `
                <div class="w-full xl:w-2/5">
                    <input type="text" name="var_nombre[]" placeholder="Spec (Opcional)" class="input-field w-full py-2 text-[11px] font-mono">
                </div>
                <div class="relative flex items-center w-full xl:w-1/4">
                    <span class="text-red-500 font-mono mr-2 text-[11px]">$</span>
                    <input type="number" step="0.01" min="0" name="var_precio[]" placeholder="Precio" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return (event.charCode >= 48 && event.charCode <= 57) || event.charCode === 46" oninput="if(this.value < 0) this.value = Math.abs(this.value); updateBasePrice();" required>
                </div>
                <div class="w-full xl:w-1/4">
                    <input type="number" min="0" step="1" name="var_stock[]" placeholder="Stock" class="input-field w-full py-2 text-[11px] font-mono" onkeypress="return event.charCode >= 48 && event.charCode <= 57" oninput="if(this.value < 0) this.value = Math.abs(this.value); this.value = Math.floor(this.value);" required>
                </div>
                <button type="button" onclick="this.parentElement.remove(); updateBasePrice();" class="w-full xl:w-auto text-neutral-600 hover:text-red-500 transition-colors py-2 xl:py-0 text-center border border-transparent hover:border-red-900 bg-black xl:bg-transparent mt-2 xl:mt-0" title="Eliminar Variación">
                    <span class="material-symbols-outlined text-sm">close</span>
                </button>
            `;
            
            container.appendChild(row);
            
            // Auto scroll al añadir
            container.scrollTop = container.scrollHeight;
        }

        // --- SISTEMA DEL SELECTOR PERSONALIZADO ---
        function toggleCatDropdown() {
            const dropdown = document.getElementById('catDropdown');
            const arrow = document.getElementById('catArrow');
            const input = document.getElementById('categoriaInput');
            
            if(dropdown.classList.contains('hidden')) {
                dropdown.classList.remove('hidden');
                dropdown.classList.add('flex');
                arrow.style.transform = 'translateY(-50%) rotate(180deg)';
                arrow.classList.add('text-red-500');
                input.style.borderBottomColor = '#ef4444';
            } else {
                closeCatDropdown();
            }
        }

        function closeCatDropdown() {
            const dropdown = document.getElementById('catDropdown');
            const arrow = document.getElementById('catArrow');
            const input = document.getElementById('categoriaInput');
            
            if(dropdown && !dropdown.classList.contains('hidden')) {
                dropdown.classList.add('hidden');
                dropdown.classList.remove('flex');
                arrow.style.transform = 'translateY(-50%) rotate(0deg)';
                arrow.classList.remove('text-red-500');
                input.style.borderBottomColor = '';
            }
        }

        function selectCategory(value) {
            const input = document.getElementById('categoriaInput');
            input.value = value.toUpperCase();
            // Disparar evento para que el navegador sepa que cambió (útil por si el required falla visualmente)
            input.dispatchEvent(new Event('input'));
            closeCatDropdown();
        }

        document.addEventListener('click', (e) => {
            const wrapper = document.getElementById('catSelectWrapper');
            if(wrapper && !wrapper.contains(e.target)) {
                closeCatDropdown();
            }
        });

        // --- NUEVO SISTEMA DE ALERTA PERSONALIZADA ---
        function showSysAlert(message) {
            const modal = document.getElementById('sysAlertModal');
            const msgContainer = document.getElementById('sysAlertMessage');
            msgContainer.innerHTML = `<span class="text-red-400">> ERROR_CODE: SYS_HALT</span><br><br>${message}<span class="cmd-cursor-block"></span>`;
            
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
        }

        function closeSysAlert() {
            const modal = document.getElementById('sysAlertModal');
            modal.classList.remove('active');
            document.body.style.overflow = '';
        }

        // Cierre de modales al dar clic afuera
        window.onclick = function (e) {
            if (e.target.classList.contains('modal')) {
                e.target.classList.remove('active');
                document.body.style.overflow = '';
            }
        }

        // Sistema de contadores
        function updateCounter(inputId, counterId, max) {
            const input = document.getElementById(inputId);
            const counter = document.getElementById(counterId);
            const current = input.value.length;
            counter.innerText = `${current}/${max}`;
            
            if (current >= max) {
                counter.classList.add('text-red-500');
                counter.classList.remove('text-neutral-600');
            } else {
                counter.classList.remove('text-red-500');
                counter.classList.add('text-neutral-600');
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            updateCounter('nombreInput', 'nombreCounter', 100);
            updateCounter('descInput', 'descCounter', 10000);
        });

        // Sistema de colores
        let selectedColors = [];
        function updateTriggerColor(color) { document.getElementById('colorCircle').style.backgroundColor = color; }

        function addColor() {
            const color = document.getElementById('colorPicker').value;
            const regexHex = /^#[0-9A-Fa-f]{6}$/i;
            
            if (regexHex.test(color) && !selectedColors.includes(color)) {
                selectedColors.push(color);
                updateColorPreview();
            }
        }

        function removeColor(index) {
            selectedColors.splice(index, 1);
            updateColorPreview();
        }

        function updateColorPreview() {
            const container = document.getElementById('colorContainer');
            const input = document.getElementById('coloresInput');
            container.innerHTML = '';
            selectedColors.forEach((color, index) => {
                container.innerHTML += `
                    <div class="relative group cursor-default">
                        <div class="w-8 h-8 border border-neutral-700 color-swatch" style="background-color: ${color}"></div>
                        <button type="button" onclick="removeColor(${index})" class="absolute -top-2 -right-2 bg-red-600 text-white w-4 h-4 text-[8px] font-mono flex items-center justify-center opacity-0 group-hover:opacity-100 transition-opacity border border-red-900 z-10 cursor-pointer">X</button>
                    </div>`;
            });
            input.value = selectedColors.join(',');
        }

        // Preview Imagen Principal y VALIDACIÓN DE PESO
        const fotoInput = document.getElementById('fotoInput');
        const imgPreview = document.getElementById('imgPreview');
        const placeholder = document.getElementById('uploadPlaceholder');
        const MAX_SIZE_BYTES = 2 * 1024 * 1024; // 2MB

        fotoInput.addEventListener('change', function () {
            const file = this.files[0];
            if (file) {
                // NUEVO BLINDAJE FRONTEND: Bloqueo de 2MB
                if (file.size > MAX_SIZE_BYTES) {
                    showSysAlert(`El archivo frontal <b>${file.name}</b> pesa demasiado.<br>Límite permitido: 2MB.<br>Por favor, comprime el archivo antes de inyectarlo al sistema.`);
                    this.value = ''; // Resetea el input para bloquear el envío
                    // Mantener la imagen previa visible si hay un error de peso
                    return;
                }

                const reader = new FileReader();
                reader.onload = function (e) {
                    imgPreview.src = e.target.result;
                    imgPreview.classList.remove('hidden');
                    placeholder.classList.add('hidden');
                }
                reader.readAsDataURL(file);
            }
        });

        // --- SISTEMA DE GALERÍA ESTRICTO CON LÍMITE DE 10 IMÁGENES Y VALIDACIÓN DE PESO ---
        let selectedFiles = []; 
        
        function previewImages(event) {
            const preview = document.getElementById('galeriaPreview');
            preview.innerHTML = '';
            
            let files = Array.from(event.target.files);
            const MAX_FILES = 10;
            
            // Verificación estricta 1: Límite de cantidad
            if (files.length > MAX_FILES) {
                showSysAlert(`Intentaste inyectar ${files.length} imágenes en bloque.<br>La base de datos solo admite un máximo de ${MAX_FILES} tomas secundarias por hardware.`);
                document.getElementById('galeriaInput').value = '';
                selectedFiles = [];
                return; // Cortar ejecución
            }

            // Verificación estricta 2: Límite de peso individual
            for (let i = 0; i < files.length; i++) {
                if (files[i].size > MAX_SIZE_BYTES) {
                    showSysAlert(`El archivo <b>${files[i].name}</b> en la galería excede el peso estructural de 2MB.<br>Proceso de galería abortado para proteger los recursos del servidor.`);
                    document.getElementById('galeriaInput').value = ''; // Vacía todo
                    selectedFiles = [];
                    return; // Cortar ejecución
                }
            }
            
            selectedFiles = files;
            
            selectedFiles.forEach((file, index) => {
                const reader = new FileReader();
                reader.onload = function (e) {
                    const div = document.createElement('div');
                    // Contenedor principal con hover de grupo adaptado al diseño de formulario original
                    div.className = "relative w-28 h-28 border border-neutral-700 bg-[#050505] overflow-hidden group/thumb cursor-pointer shadow-sm hover:border-red-500 transition-colors";
                    div.innerHTML = `
                        <img src="${e.target.result}" class="w-full h-full object-contain bg-white group-hover/thumb:opacity-30 group-hover/thumb:blur-[2px] transition-all duration-300">
                        
                        <div class="absolute inset-0 flex flex-col items-center justify-center opacity-0 group-hover/thumb:opacity-100 transition-opacity duration-300">
                            <button type="button" onclick="removeGalleryImage(${index})" class="flex flex-col items-center justify-center text-red-500 hover:text-red-400 transition-colors p-2 bg-black/50 border border-transparent hover:border-red-500 w-full h-full">
                                <span class="material-symbols-outlined text-2xl mb-1 drop-shadow-[0_0_5px_rgba(239,68,68,0.5)]">delete</span>
                                <span class="text-[9px] font-mono uppercase tracking-widest font-bold">Descartar</span>
                            </button>
                        </div>

                        <div class="absolute bottom-1 left-1 opacity-100 group-hover/thumb:opacity-0 transition-opacity duration-300 pointer-events-none">
                            <span class="text-[7px] font-mono uppercase bg-black px-1.5 py-0.5 text-neutral-400 border border-neutral-800">
                                NEW_0${index + 1}
                            </span>
                        </div>
                    `;
                    preview.appendChild(div);
                }
                reader.readAsDataURL(file);
            });
        }

        // Función para eliminar imágenes específicas de la galería
        function removeGalleryImage(index) {
            const input = document.getElementById('galeriaInput');
            const dt = new DataTransfer();
            
            selectedFiles.splice(index, 1);
            selectedFiles.forEach(file => dt.items.add(file));
            
            input.files = dt.files;
            previewImages({ target: { files: input.files } });
        }

        // Blindaje extra al ejecutar el formulario
        document.querySelector('form').addEventListener('submit', function(e) {
            updateBasePrice(); // Aseguramos inyectar el precio base antes de transmitir a la base de datos
            const input = document.getElementById('galeriaInput');
            if (input.files && input.files.length > 10) {
                e.preventDefault(); // Detiene el envío
                showSysAlert(`Fallo de validación final: Detectadas más de 10 imágenes encoladas para envío.`);
            }
        });
    </script>
</body>

</html>