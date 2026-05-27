<?php
include 'config.php';

// Capturamos los datos de la URL de forma segura (Null Coalescing para PHP 8+)
$accion = $_GET['a'] ?? '';
$param_id = urldecode($_GET['id'] ?? ''); // Puede ser el ID numérico o la Llave Compuesta

if (!isset($_SESSION['carrito']) || !is_array($_SESSION['carrito'])) {
    $_SESSION['carrito'] = array();
}

// --- ACCIÓN: ELIMINAR ---
if ($accion === 'eliminar') {
    $llave_borrar = $param_id; // En este contexto, param_id es la llave del arreglo
    
    // BLINDAJE 1: Eliminación exacta, sin strpos peligrosos
    if (isset($_SESSION['carrito'][$llave_borrar])) {
        unset($_SESSION['carrito'][$llave_borrar]);
    }
    
    header("Location: ver_carrito.php");
    exit();
}

// --- ACCIÓN: AÑADIR ---
if ($accion === 'add') {
    // BLINDAJE 2: Casteo estricto del ID a número para la Base de Datos
    $id_db = (int) $param_id;
    
    if ($id_db <= 0) {
        header("Location: ver_carrito.php");
        exit();
    }

    // BLINDAJE 3: Sanitización extrema contra XSS y corrección de vacíos
    $talla_raw = trim(strip_tags($_GET['talla'] ?? ''));
    if ($talla_raw === '') {
        $talla_raw = 'Estándar'; // Si llega vacío, asumimos la variación por defecto
    }
    
    $color_raw = trim(strip_tags($_GET['color'] ?? ''));
    if ($color_raw === '') {
        $color_raw = 'N/A';
    }
    
    $talla = htmlspecialchars($talla_raw, ENT_QUOTES, 'UTF-8');
    $color = htmlspecialchars($color_raw, ENT_QUOTES, 'UTF-8');
    
    // Capturamos y sanitizamos la cantidad inicial
    $cantidad_nueva = max(1, (int)($_GET['cantidad'] ?? 1)); 

    // Consultamos la existencia real del producto maestro
    $res = mysqli_query($conexion, "SELECT id, nombre, precio, imagen, stock FROM productos WHERE id = $id_db");
    
    if ($res && $p = mysqli_fetch_assoc($res)) {
        
        // =================================================================================
        // FIX DINÁMICO: BUSCAR EL PRECIO Y STOCK REAL EN LA TABLA DE VARIACIONES
        // =================================================================================
        $talla_sql = mysqli_real_escape_string($conexion, $talla_raw);
        $res_var = mysqli_query($conexion, "SELECT precio, stock, nombre FROM producto_variaciones WHERE id_producto = $id_db AND nombre = '$talla_sql'");
        
        $encontro_variacion = false;

        if ($res_var && mysqli_num_rows($res_var) > 0) {
            $var_data = mysqli_fetch_assoc($res_var);
            // Si encuentra la especificación exacta, sobrescribe el precio y stock base con los reales
            $p['precio'] = $var_data['precio'];
            $p['stock'] = $var_data['stock'];
            $talla = htmlspecialchars($var_data['nombre'], ENT_QUOTES, 'UTF-8');
            $encontro_variacion = true;
        } else {
            // BLINDAJE EXTRA (FALLBACK): Si no coincide el nombre exacto, jalamos la primera variación disponible
            $res_var_fallback = mysqli_query($conexion, "SELECT precio, stock, nombre FROM producto_variaciones WHERE id_producto = $id_db LIMIT 1");
            if ($res_var_fallback && mysqli_num_rows($res_var_fallback) > 0) {
                $var_fallback_data = mysqli_fetch_assoc($res_var_fallback);
                $p['precio'] = $var_fallback_data['precio'];
                $p['stock'] = $var_fallback_data['stock'];
                $talla = htmlspecialchars($var_fallback_data['nombre'], ENT_QUOTES, 'UTF-8');
                $encontro_variacion = true;
            }
        }

        // BLINDAJE PARA PRODUCTOS LEGACY: Si el producto no tiene variaciones y su stock quedó en 0 por defecto, lo forzamos a 10 temporalmente para permitir la compra
        if (!$encontro_variacion && $p['stock'] <= 0) {
            $p['stock'] = 10; 
        }
        // =================================================================================

        $stock_disponible = (int)$p['stock'];
        
        // Solo guardamos si el stock resultante es mayor a 0
        if ($stock_disponible > 0) {
            
            // BLINDAJE DE LLAVE: Ciframos la talla y color para evitar que espacios o acentos rompan la sesión
            $llave = $id_db . '_' . md5($talla . $color); 
            
            // Verificamos cuánto tiene ya en el carrito de este mismo item exacto
            $cantidad_actual_en_carrito = isset($_SESSION['carrito'][$llave]) ? $_SESSION['carrito'][$llave]['cantidad'] : 0;
            
            $cantidad_final = $cantidad_actual_en_carrito + $cantidad_nueva;

            // BLINDAJE 4: Topar la cantidad según el inventario real (Anti-Sobreventa)
            if ($cantidad_final > $stock_disponible) {
                $cantidad_final = $stock_disponible;
            }

            // Lo guardamos en la sesión
            if ($cantidad_final > 0) {
                $_SESSION['carrito'][$llave] = array(
                    'id' => $p['id'],
                    'nombre' => htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'),
                    'precio' => filter_var($p['precio'], FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION),
                    'imagen' => htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'),
                    'talla' => $talla,
                    'color' => $color,
                    'cantidad' => $cantidad_final,
                    'stock_max' => $stock_disponible 
                );
            }
        }
    }
    header("Location: ver_carrito.php");
    exit();
}

// --- ACCIÓN: AUMENTAR (+) ---
if ($accion === 'aumentar') {
    $llave = $param_id;
    if (isset($_SESSION['carrito'][$llave])) {
        // Obtenemos el stock real guardado al añadir
        $stock_max = $_SESSION['carrito'][$llave]['stock_max'] ?? 999;
        
        // Solo aumenta si NO ha llegado al límite de existencias
        if ($_SESSION['carrito'][$llave]['cantidad'] < $stock_max) {
            $_SESSION['carrito'][$llave]['cantidad']++;
        }
    }
    header("Location: ver_carrito.php");
    exit();
}

// --- ACCIÓN: DISMINUIR (-) ---
if ($accion === 'disminuir') {
    $llave = $param_id;
    if (isset($_SESSION['carrito'][$llave]) && $_SESSION['carrito'][$llave]['cantidad'] > 1) {
        $_SESSION['carrito'][$llave]['cantidad']--;
    }
    header("Location: ver_carrito.php");
    exit();
}

// Fallback de seguridad si llega una acción no reconocida
header("Location: ver_carrito.php");
exit();
?>