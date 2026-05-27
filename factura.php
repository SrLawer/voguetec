<?php
session_start();
include 'config.php';

// SEGURIDAD: Si no es admin, fuera de aquí.
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    die("<div style='background:#000; color:#ef4444; font-family:monospace; padding:20px;'>[ SYS_ERROR ] ACCESO DENEGADO // REQUERIDO: ROOT_PRIVILEGES</div>");
}

// VALIDAR ID DEL PEDIDO
$id_pedido = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id_pedido <= 0) {
    die("<div style='background:#000; color:#ef4444; font-family:monospace; padding:20px;'>[ SYS_ERROR ] PARÁMETRO DE ORDEN INVÁLIDO O CORRUPTO.</div>");
}

// EXTRAER DATOS DEL PEDIDO Y DEL USUARIO
// (Se eliminó u.correo para evitar el error si tu tabla no tiene esa columna)
$query = "SELECT p.*, u.usuario FROM pedidos p JOIN usuarios u ON p.id_usuario = u.id WHERE p.id = $id_pedido";
$res = mysqli_query($conexion, $query);

// BLINDAJE: Si la consulta falla por sintaxis o columnas faltantes, muestra el error exacto de SQL
if (!$res) {
    $error_db = mysqli_error($conexion);
    die("<div style='background:#000; color:#ef4444; font-family:monospace; padding:20px;'>[ SYS_ERROR ] FALLO MATRIZ SQL: " . htmlspecialchars($error_db) . "</div>");
}

$pedido = mysqli_fetch_assoc($res);

if (!$pedido) {
    die("<div style='background:#000; color:#ef4444; font-family:monospace; padding:20px;'>[ SYS_ERROR ] REGISTRO NO ENCONTRADO EN LA BASE DE DATOS MATRIZ.</div>");
}

// PROCESAR DATOS
$detalles_arr = !empty($pedido['detalles']) ? json_decode($pedido['detalles'], true) : [];
$hash_id = strtoupper(substr(hash('crc32', $pedido['id'] . 'VTEC'), 0, 8));
$formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);

$tasa_mxn = $_SESSION['tasa_mxn'] ?? 17.00;
$fecha_emision = date('d/m/Y H:i:s', strtotime($pedido['fecha']));
?>
<!DOCTYPE html>
<html lang="es" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>FACTURA_SEQ-<?php echo $formatted_id; ?> | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;700;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1" rel="stylesheet" />
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>

    <style>
        body { background-color: #050505; color: #e5e5e5; font-family: 'JetBrains Mono', monospace; overflow-x: hidden; }
        ::selection { background-color: #ef4444; color: #ffffff; }
        
        /* Contenedor del documento (Lo que se convertirá a PDF) */
        #invoice-document {
            background-color: #ffffff;
            color: #000000;
            width: 210mm; /* Tamaño A4 */
            min-height: 297mm;
            margin: 0 auto;
            padding: 20mm;
            box-shadow: 0 0 30px rgba(0,0,0,0.8);
            position: relative;
        }

        /* Estilos específicos para el PDF para asegurar que se vea como un reporte de terminal industrial */
        .pdf-border { border: 2px solid #000; }
        .pdf-border-b { border-bottom: 2px solid #000; }
        .pdf-border-t { border-top: 2px solid #000; }
        .pdf-border-dashed { border-bottom: 1px dashed #666; }
        
        .bg-black-print { background-color: #000 !important; color: #fff !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .text-red-print { color: #dc2626 !important; }

        .barcode { font-family: 'Courier New', Courier, monospace; font-size: 24px; letter-spacing: -2px; transform: scaleY(2); display: inline-block; }

        /* Loader de la pantalla oscura */
        .loader-overlay { position: fixed; inset: 0; background: #050505; z-index: 9999; display: flex; flex-direction: column; align-items: center; justify-content: center; transition: opacity 0.5s ease; }
        .cmd-cursor::after { content: '█'; animation: blinkBlock 1s step-start infinite; color: #ef4444; margin-left: 5px; }
        @keyframes blinkBlock { 50% { opacity: 0; } }
    </style>
</head>
<body class="antialiased min-h-screen py-10">

    <!-- PANTALLA DE CARGA DEL SISTEMA -->
    <div id="loader" class="loader-overlay">
        <span class="material-symbols-outlined text-red-500 text-6xl animate-pulse mb-4">picture_as_pdf</span>
        <h2 class="text-red-500 text-2xl font-black uppercase tracking-widest cmd-cursor">COMPILANDO_PAYLOAD</h2>
        <p class="text-neutral-500 text-xs mt-2 uppercase tracking-widest">Generando estructura PDF. Por favor, espere...</p>
    </div>

    <!-- CONTROLES SUPERIORES -->
    <div class="max-w-[210mm] mx-auto mb-6 flex justify-between items-center px-4">
        <button onclick="window.close()" class="border border-neutral-700 text-neutral-400 hover:text-white hover:border-white px-4 py-2 text-[10px] uppercase tracking-widest transition-all flex items-center gap-2">
            <span class="material-symbols-outlined text-[14px]">close</span> CERRAR PESTAÑA
        </button>
        <button onclick="generarPDF()" id="btnDownload" class="border border-red-700 bg-red-950/30 text-red-500 hover:bg-red-600 hover:text-white px-6 py-2 text-[10px] font-black uppercase tracking-widest transition-all shadow-[0_0_15px_rgba(239,68,68,0.3)] flex items-center gap-2">
            <span class="material-symbols-outlined text-[14px]">download</span> FORZAR DESCARGA MANUAL
        </button>
    </div>

    <!-- DOCUMENTO A RENDERIZAR EN PDF -->
    <div id="invoice-document" class="relative">
        
        <!-- MARCA DE AGUA -->
        <div class="absolute inset-0 flex items-center justify-center opacity-[0.03] pointer-events-none select-none z-0">
            <span class="text-[150px] font-black tracking-tighter rotate-[-45deg]">VOGUE-TEC</span>
        </div>

        <div class="relative z-10">
            <!-- CABECERA -->
            <div class="flex justify-between items-start pdf-border-b pb-6 mb-8">
                <div>
                    <h1 class="font-black italic text-4xl tracking-tighter text-black flex items-center gap-2">
                        <span class="bg-black-print text-white px-3 py-1 text-2xl not-italic">V</span>
                        OGUE-TEC
                    </h1>
                    <p class="text-[10px] text-neutral-600 mt-2 uppercase font-bold">DIVISION_HARDWARE // SISTEMA DE VENTAS</p>
                    <p class="text-[9px] text-neutral-500 uppercase mt-1">CUAUHTÉMOC, CHIHUAHUA, MX<br>CONTACTO@VOGUETEC.COM</p>
                </div>
                <div class="text-right">
                    <h2 class="text-3xl font-black uppercase tracking-widest text-red-print">FACTURA</h2>
                    <p class="text-[10px] font-bold mt-2">ORDEN: <span class="text-red-print">SEQ-<?php echo $formatted_id; ?></span></p>
                    <p class="text-[9px] text-neutral-600 mt-1">EMISIÓN: <?php echo $fecha_emision; ?></p>
                    <p class="text-[9px] text-neutral-600 mt-1">ESTADO: <span class="uppercase font-bold <?php echo $pedido['estado'] == 'entregado' ? 'text-green-600' : 'text-yellow-600'; ?>"><?php echo $pedido['estado']; ?></span></p>
                    <div class="mt-4 barcode text-black">
                        <?php 
                        // GENERADOR DE CÓDIGO DE BARRAS DINÁMICO
                        $barcode_visual = '';
                        for($i = 0; $i < strlen($hash_id); $i++) {
                            $val = ord($hash_id[$i]);
                            $barcode_visual .= ($val % 2 == 0) ? '||| ' : '| ';
                            if ($val % 3 == 0) $barcode_visual .= ' ';
                        }
                        echo trim($barcode_visual);
                        ?>
                    </div>
                </div>
            </div>

            <!-- DATOS DEL CLIENTE Y ENVÍO -->
            <div class="grid grid-cols-2 gap-8 mb-8">
                <div class="pdf-border p-4">
                    <span class="block bg-black-print text-white text-[9px] px-2 py-1 mb-3 uppercase tracking-widest inline-block">> TARGET_CLIENTE</span>
                    <p class="font-bold text-xs uppercase mb-1"><?php echo htmlspecialchars($pedido['usuario'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <p class="text-[10px] text-neutral-600 mb-1">UID: <?php echo str_pad($pedido['id_usuario'], 5, '0', STR_PAD_LEFT); ?></p>
                    <?php if (!empty($pedido['correo'])): ?>
                        <p class="text-[10px] text-neutral-600"><?php echo htmlspecialchars($pedido['correo'], ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endif; ?>
                </div>
                
                <div class="pdf-border p-4">
                    <span class="block bg-black-print text-white text-[9px] px-2 py-1 mb-3 uppercase tracking-widest inline-block">> REQ_LOCALIZACIÓN</span>
                    <?php if (!empty($pedido['direccion']) || !empty($pedido['telefono'])): ?>
                        <p class="text-[10px] font-bold uppercase mb-1">DIR: <span class="text-neutral-700 font-normal"><?php echo htmlspecialchars($pedido['direccion'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                        <p class="text-[10px] font-bold uppercase mb-1">C.P: <span class="text-neutral-700 font-normal"><?php echo htmlspecialchars($pedido['cp'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                        <p class="text-[10px] font-bold uppercase mb-1">TEL: <span class="text-neutral-700 font-normal"><?php echo htmlspecialchars($pedido['telefono'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                        <p class="text-[10px] font-bold uppercase">REF: <span class="text-neutral-700 font-normal"><?php echo htmlspecialchars($pedido['referencia'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                    <?php else: ?>
                        <p class="text-[10px] text-neutral-500 uppercase mt-2">SIN DATOS DE ENVÍO ESPECIFICADOS (POSIBLE COMPRA DIGITAL).</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- TABLA DE ARTÍCULOS -->
            <div class="mb-8">
                <span class="block text-[10px] font-bold uppercase tracking-widest mb-2">> PAYLOAD_DATA // ARTÍCULOS FACTURADOS</span>
                <table class="w-full text-left border-collapse pdf-border">
                    <thead>
                        <tr class="bg-black-print text-white">
                            <th class="p-2 text-[9px] font-normal tracking-widest uppercase">[_CANT]</th>
                            <th class="p-2 text-[9px] font-normal tracking-widest uppercase">[_DESCRIPCIÓN]</th>
                            <th class="p-2 text-[9px] font-normal tracking-widest uppercase text-center">[_SPECS]</th>
                            <th class="p-2 text-[9px] font-normal tracking-widest uppercase text-right">[_PRECIO_UNIT]</th>
                            <th class="p-2 text-[9px] font-normal tracking-widest uppercase text-right">[_SUBTOTAL]</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php 
                        $subtotal_usd = 0;
                        if (!empty($detalles_arr) && is_array($detalles_arr)):
                            foreach($detalles_arr as $d_item): 
                                if(!is_array($d_item)) continue;
                                $nom = htmlspecialchars($d_item['nombre'] ?? 'Desconocido', ENT_QUOTES, 'UTF-8');
                                $can = (int)($d_item['cantidad'] ?? 1);
                                $pre = (float)($d_item['precio'] ?? 0);
                                $talla = htmlspecialchars($d_item['talla'] ?? '', ENT_QUOTES, 'UTF-8');
                                $color = htmlspecialchars($d_item['color'] ?? '', ENT_QUOTES, 'UTF-8');
                                
                                $line_total = $can * $pre;
                                $subtotal_usd += $line_total;
                        ?>
                            <tr class="pdf-border-dashed">
                                <td class="p-3 text-[11px] font-bold text-center"><?php echo str_pad($can, 2, '0', STR_PAD_LEFT); ?></td>
                                <td class="p-3 text-[11px] font-bold uppercase"><?php echo $nom; ?></td>
                                <td class="p-3 text-[9px] text-center text-neutral-600">
                                    <?php 
                                    $specs = [];
                                    if(!empty($talla) && $talla !== 'N/A') {
                                        $specs[] = "<span style='display:inline-flex; align-items:center;'>T:&nbsp;<b>" . $talla . "</b></span>";
                                    }
                                    if(!empty($color) && $color !== 'N/A') {
                                        $specs[] = "<span style='display:inline-flex; align-items:center;'>C:&nbsp;<span style='display:inline-block; width:10px; height:10px; background-color:".$color."; border:1px solid #333; border-radius:1px; print-color-adjust: exact; -webkit-print-color-adjust: exact;'></span></span>";
                                    }
                                    echo !empty($specs) ? "<div style='display:flex; justify-content:center; align-items:center; gap:8px;'>" . implode("<span>|</span>", $specs) . "</div>" : '-';
                                    ?>
                                </td>
                                <td class="p-3 text-[10px] text-right">$<?php echo number_format($pre, 2); ?></td>
                                <td class="p-3 text-[11px] font-bold text-right">$<?php echo number_format($line_total, 2); ?></td>
                            </tr>
                        <?php 
                            endforeach; 
                        else:
                        ?>
                            <tr><td colspan="5" class="p-4 text-center text-[10px]">NO HAY DETALLES LEGIBLES EN ESTE PEDIDO.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- TOTALES -->
            <div class="flex justify-end mb-12">
                <div class="w-1/2 pdf-border">
                    <div class="flex justify-between p-3 pdf-border-dashed">
                        <span class="text-[10px] font-bold uppercase tracking-widest">SUBTOTAL (USD):</span>
                        <span class="text-[11px] font-bold">$<?php echo number_format($subtotal_usd, 2); ?></span>
                    </div>
                    <!-- Si tu sistema cobra envíos o impuestos, agrégalos aquí. Si el total base ya es el final, lo igualamos -->
                    <div class="flex justify-between p-3 bg-black-print text-white">
                        <span class="text-[12px] font-bold uppercase tracking-widest">TOTAL FINAL (USD):</span>
                        <span class="text-[14px] font-bold text-red-500">$<?php echo number_format($pedido['total'], 2); ?></span>
                    </div>
                    <div class="flex justify-between p-3 bg-neutral-100">
                        <span class="text-[9px] uppercase tracking-widest text-neutral-600">CONVERSIÓN A MXN (APROX):</span>
                        <span class="text-[10px] font-bold text-neutral-800">$<?php echo number_format($pedido['total'] * $tasa_mxn, 2); ?> MXN</span>
                    </div>
                </div>
            </div>

            <!-- FOOTER INDUSTRIAL -->
            <div class="pdf-border-t pt-4 mt-auto">
                <div class="flex justify-between items-end">
                    <div>
                        <p class="text-[8px] font-bold uppercase text-neutral-800">> ESTE DOCUMENTO ES UN COMPROBANTE VÁLIDO DE LA TRANSACCIÓN.</p>
                        <p class="text-[8px] uppercase text-neutral-500 mt-1">HASH VERIFICACIÓN: <?php echo hash('sha256', $pedido['id'] . $pedido['fecha'] . 'VTEC_SECURITY'); ?></p>
                        <p class="text-[8px] uppercase text-neutral-500 mt-1">TASA_CAMBIO_REF: 1 USD = <?php echo number_format($tasa_mxn, 2); ?> MXN</p>
                    </div>
                    <div class="text-right">
                        <span class="text-[10px] font-black tracking-widest bg-black-print text-white px-2 py-1">SYS_LOG // END_OF_FILE</span>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <script>
        function generarPDF(autoDownload = false) {
            const element = document.getElementById('invoice-document');
            const btn = document.getElementById('btnDownload');
            const originalText = btn.innerHTML;
            
            btn.innerHTML = '<span class="material-symbols-outlined text-[14px] animate-spin">sync</span> COMPILANDO...';
            btn.classList.add('opacity-50', 'cursor-not-allowed');
            btn.disabled = true;

            const opt = {
                margin:       0,
                filename:     'VOGUETEC_FACTURA_SEQ-<?php echo $formatted_id; ?>.pdf',
                image:        { type: 'jpeg', quality: 0.98 },
                html2canvas:  { scale: 2, useCORS: true, letterRendering: true },
                jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' }
            };

            html2pdf().set(opt).from(element).save().then(() => {
                btn.innerHTML = originalText;
                btn.classList.remove('opacity-50', 'cursor-not-allowed');
                btn.disabled = false;
                
                // Si fue auto-descarga (al abrir la página), ocultamos el loader de inmediato
                if(autoDownload) {
                    const loader = document.getElementById('loader');
                    loader.style.opacity = '0';
                    setTimeout(() => loader.style.display = 'none', 500);
                }
            }).catch(err => {
                console.error("Error al generar PDF: ", err);
                btn.innerHTML = '<span class="material-symbols-outlined text-[14px]">error</span> ERROR. REINTENTAR';
                btn.classList.remove('opacity-50', 'cursor-not-allowed');
                btn.disabled = false;
            });
        }

        // Auto-generar y descargar apenas termine de cargar la página y las fuentes
        window.onload = () => {
            setTimeout(() => {
                generarPDF(true);
            }, 800); // Pequeño delay para asegurar que la fuente JetBrains Mono cargue correctamente
        };
    </script>
</body>
</html>