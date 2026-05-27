<?php
include 'config.php';

// SOLUCIÓN BUG 3: Asegurar que la sesión esté iniciada para leer datos del usuario
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// SEGURIDAD: Si no es admin, fuera de aquí.
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    header("Location: index.php");
    exit();
}

// BLINDAJE: Asegurar la variable de sesión para comparaciones seguras
$mi_id = $_SESSION['id_usuario'] ?? 0;
$nombre_usuario_log = $_SESSION['usuario'] ?? 'Admin Anonimo';

// --- FUNCIÓN UNIVERSAL DE INYECCIÓN DE LOGS (PERSISTENTE) ---
function registrarLog($conexion, $usuario, $accion, $detalles) {
    $u = mysqli_real_escape_string($conexion, $usuario);
    $a = mysqli_real_escape_string($conexion, $accion);
    $d = mysqli_real_escape_string($conexion, $detalles);
    mysqli_query($conexion, "INSERT INTO logs_sistema (usuario, accion, detalles) VALUES ('$u', '$a', '$d')");
}

// --- CONVERSIÓN AUTOMÁTICA DE MONEDA (USD A MXN) ---
$tasa_mxn = 17.00; // Valor de fallback
if (!isset($_SESSION['tasa_mxn']) || !isset($_SESSION['tasa_time']) || (time() - $_SESSION['tasa_time'] > 3600)) {
    $ctx = stream_context_create(['http' => ['timeout' => 2]]);
    $api_json = @file_get_contents('https://open.er-api.com/v6/latest/USD', false, $ctx);
    
    if ($api_json !== false) {
        $api_data = json_decode($api_json, true);
        if (json_last_error() === JSON_ERROR_NONE && isset($api_data['rates']['MXN'])) {
            $_SESSION['tasa_mxn'] = floatval($api_data['rates']['MXN']);
            $_SESSION['tasa_time'] = time();
        } else {
            $_SESSION['tasa_mxn'] = 17.00; // FIX: Almacenar fallback para evitar re-intentos fallidos en loop
            $_SESSION['tasa_time'] = time(); 
        }
    } else {
        $_SESSION['tasa_mxn'] = 17.00; // FIX: Almacenar fallback
        $_SESSION['tasa_time'] = time(); 
    }
}

if (isset($_SESSION['tasa_mxn'])) {
    $tasa_mxn = floatval($_SESSION['tasa_mxn']);
}

// --- LÓGICA DE BACKUP DE BASE DE DATOS (PROTEGIDA POR CONTRASEÑA ROOT) ---
if (isset($_POST['do_backup']) && $_POST['do_backup'] === 'true') {
    $root_pass = $_POST['root_password'] ?? '';
    $backup_auth = false;

    // Verificar contraseña del usuario con ID 1 (Admin Root)
    $res_admin = mysqli_query($conexion, "SELECT * FROM usuarios WHERE id = 1");
    if ($res_admin && $row_admin = mysqli_fetch_assoc($res_admin)) {
        // Soporta distintas columnas por si acaso (contraseña, password o pass)
        $hash = $row_admin['contraseña'] ?? $row_admin['password'] ?? $row_admin['pass'] ?? '';
        
        // FIX: Evitar vulnerabilidad de string vacío evaluado en bypass estricto
        if (!empty($root_pass) && !empty($hash) && (password_verify($root_pass, $hash) || $root_pass === $hash || md5($root_pass) === $hash)) {
            $backup_auth = true;
        }
    }

    if ($backup_auth) {
        registrarLog($conexion, $nombre_usuario_log, 'RESPALDO BD', 'Exportacion exitosa del esquema de base de datos estructural VOGUE-TEC.');
        $tables = array();
        $result = mysqli_query($conexion, "SHOW TABLES");
        while ($row = mysqli_fetch_row($result)) {
            $tables[] = $row[0];
        }

        $sqlScript = "-- VOGUE-TEC SYS_BACKUP\n";
        $sqlScript .= "-- FECHA_DUMP: " . date('Y-m-d H:i:s') . "\n\n";
        $sqlScript .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

        foreach ($tables as $table) {
            $result = mysqli_query($conexion, "SHOW CREATE TABLE `$table`");
            $row = mysqli_fetch_row($result);
            $sqlScript .= "\n\nDROP TABLE IF EXISTS `$table`;\n";
            $sqlScript .= $row[1] . ";\n\n";

            $result = mysqli_query($conexion, "SELECT * FROM `$table`");
            $columnCount = mysqli_num_fields($result);

            while ($row = mysqli_fetch_row($result)) {
                $sqlScript .= "INSERT INTO `$table` VALUES(";
                for ($j = 0; $j < $columnCount; $j++) {
                    if (isset($row[$j])) {
                        $escaped_val = mysqli_real_escape_string($conexion, $row[$j]);
                        $sqlScript .= '"' . $escaped_val . '"';
                    } else {
                        $sqlScript .= 'NULL';
                    }
                    if ($j < ($columnCount - 1)) {
                        $sqlScript .= ',';
                    }
                }
                $sqlScript .= ");\n";
            }
            $sqlScript .= "\n";
        }
        $sqlScript .= "SET FOREIGN_KEY_CHECKS=1;\n";

        $backup_file_name = 'vogue_tec_dump_' . date('Ymd_His') . '.sql';
        header('Content-Type: application/octet-stream');
        header('Content-Transfer-Encoding: Binary');
        header('Content-Disposition: attachment; filename=' . basename($backup_file_name));
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . strlen($sqlScript));
        if (ob_get_level()) { ob_clean(); } // FIX: Evitar notice corrompiendo el header del archivo SQL
        flush();
        echo $sqlScript;
        exit();
    } else {
        registrarLog($conexion, $nombre_usuario_log, 'FALLO BACKUP', 'Intento fallido de descargar copia de seguridad del sistema. Contraseña Invalida.');
        // Redirigir con error si la contraseña falla
        header("Location: admin_productos.php?error=bad_root_pass");
        exit();
    }
}

// --- LÓGICA DE VISIBILIDAD (INVENTARIO) ---
if (isset($_GET['toggle_vis'])) {
    $id_v = (int) $_GET['toggle_vis'];
    $res_v = mysqli_query($conexion, "SELECT nombre, visible FROM productos WHERE id = $id_v");
    if ($row_v = mysqli_fetch_assoc($res_v)) {
        $new_v = $row_v['visible'] == 1 ? 0 : 1;
        $txt_estado = $new_v == 1 ? 'VISIBLE' : 'OCULTO';
        mysqli_query($conexion, "UPDATE productos SET visible = $new_v WHERE id = $id_v");
        registrarLog($conexion, $nombre_usuario_log, 'VISIBILIDAD HW', "Cambio el estado del producto '" . $row_v['nombre'] . "' (ID: $id_v) a $txt_estado.");
        header("Location: admin_productos.php?tab=inventario&msg=vis_updated");
        exit();
    }
}

// --- LÓGICA DE PEDIDOS (CON DESCUENTO DE STOCK AUTOMÁTICO EXTREMO) ---
if (isset($_GET['toggle_pedido'])) {
    $id_p = (int) $_GET['toggle_pedido'];
    $res_p = mysqli_query($conexion, "SELECT estado, detalles FROM pedidos WHERE id = $id_p");
    
    if ($row_p = mysqli_fetch_assoc($res_p)) {
        $new_est = $row_p['estado'] === 'pendiente' ? 'entregado' : 'pendiente';
        registrarLog($conexion, $nombre_usuario_log, 'ESTADO PEDIDO', "Modifico el estado de la orden ID: $id_p a '" . strtoupper($new_est) . "'.");
        
        $detalles_arr = !empty($row_p['detalles']) ? json_decode($row_p['detalles'], true) : [];
        if (is_array($detalles_arr)) {
            foreach ($detalles_arr as $key => $item) {
                // Recuperar variables de forma segura
                $cant = (int)($item['cantidad'] ?? 1); 
                $talla = mysqli_real_escape_string($conexion, trim($item['talla'] ?? ''));
                $color = mysqli_real_escape_string($conexion, trim($item['color'] ?? ''));
                $nombre_prod = mysqli_real_escape_string($conexion, trim($item['nombre'] ?? ''));
                
                $id_prod = 0;

                // 1. Extraer ID del JSON si está estructurado
                if (!empty($item['id_producto'])) {
                    $id_prod = (int)$item['id_producto'];
                } elseif (!empty($item['id'])) {
                    $id_prod = (int)$item['id'];
                }

                // 2. BLINDAJE: Si el ID falla o es 0, buscar OBLIGATORIAMENTE por nombre en la BD
                if ($id_prod === 0 && !empty($nombre_prod)) {
                    $res_busca = mysqli_query($conexion, "SELECT id FROM productos WHERE nombre = '$nombre_prod' LIMIT 1");
                    if ($res_busca && $row_busca = mysqli_fetch_assoc($res_busca)) {
                        $id_prod = (int)$row_busca['id'];
                    }
                }
                
                // 3. Fallback: Intentar usar la llave del arreglo si resultó ser un ID numérico real
                if ($id_prod === 0 && is_numeric($key) && (int)$key > 0) {
                    $id_prod = (int)$key;
                }
                
                // EJECUCIÓN DE RESTA / SUMA DE INVENTARIO
                if ($id_prod > 0 && $cant > 0) {
                    $operador = ($new_est === 'entregado') ? '-' : '+';
                    
                    // A) Actualizar Stock General del Producto (Forzar validación numérica CAST)
                    mysqli_query($conexion, "UPDATE productos SET stock = GREATEST(0, CAST(stock AS SIGNED) $operador $cant) WHERE id = $id_prod");
                    registrarLog($conexion, $nombre_usuario_log, 'STOCK AUTO', "Ajuste automatico de stock general ($operador$cant) para producto ID: $id_prod por despacho de orden.");
                    
                    // B) Actualizar Stock de las Variaciones
                    $var_conds = [];
                    if (!empty($talla) && $talla !== 'N/A') {
                        $var_conds[] = "nombre LIKE '%$talla%'";
                    }
                    if (!empty($color) && $color !== 'N/A') {
                        $var_conds[] = "nombre LIKE '%$color%'";
                    }
                    
                    $variacion_actualizada = false;

                    if (!empty($var_conds)) {
                        $cond_sql = implode(" AND ", $var_conds);
                        mysqli_query($conexion, "UPDATE producto_variaciones SET stock = GREATEST(0, CAST(stock AS SIGNED) $operador $cant) WHERE id_producto = $id_prod AND ($cond_sql)");
                        if (mysqli_affected_rows($conexion) > 0) {
                            $variacion_actualizada = true;
                            registrarLog($conexion, $nombre_usuario_log, 'STOCK VARIACION', "Ajuste de stock en variacion ($cond_sql) del producto ID: $id_prod.");
                        }
                    }

                    // C) BLINDAJE VISUAL DE INVENTARIO: 
                    // Si el producto TIENE variaciones registradas en base de datos, el panel muestra la SUMA() de ellas.
                    // Si por algún error de nombre/talla no se logró restar ninguna en el paso "B", lo forzamos.
                    if (!$variacion_actualizada) {
                        $check_vars = mysqli_query($conexion, "SELECT id FROM producto_variaciones WHERE id_producto = $id_prod LIMIT 1");
                        if (mysqli_num_rows($check_vars) > 0) {
                            if ($operador === '-') {
                                // Restar a la primera variación que tenga stock suficiente
                                mysqli_query($conexion, "UPDATE producto_variaciones SET stock = GREATEST(0, CAST(stock AS SIGNED) - $cant) WHERE id_producto = $id_prod AND stock >= $cant LIMIT 1");
                                // Si no había ninguna con stock suficiente, le restamos a la primera por defecto (quedará en 0 por GREATEST)
                                if (mysqli_affected_rows($conexion) == 0) {
                                    mysqli_query($conexion, "UPDATE producto_variaciones SET stock = GREATEST(0, CAST(stock AS SIGNED) - $cant) WHERE id_producto = $id_prod LIMIT 1");
                                }
                            } else {
                                // Devolver (sumar) a la primera variación encontrada
                                mysqli_query($conexion, "UPDATE producto_variaciones SET stock = stock + $cant WHERE id_producto = $id_prod LIMIT 1");
                            }
                            registrarLog($conexion, $nombre_usuario_log, 'STOCK VARIACION FORCE', "Ajuste forzado en primera variacion encontrada por fallback para el producto ID: $id_prod.");
                        }
                    }
                }
            }
        }

        // Actualizar el estado en la base de datos
        mysqli_query($conexion, "UPDATE pedidos SET estado = '$new_est' WHERE id = $id_p");
        header("Location: admin_productos.php?tab=pedidos&msg=status_updated");
        exit();
    }
}

// --- LÓGICA DE USUARIOS ---
if (isset($_GET['del_user'])) {
    $id_u = (int) $_GET['del_user'];

    if ($id_u !== 1 && $id_u != $mi_id) {
        $res_u_name = mysqli_query($conexion, "SELECT usuario FROM usuarios WHERE id = $id_u");
        $u_name = ($res_u_name && $r_u = mysqli_fetch_assoc($res_u_name)) ? $r_u['usuario'] : 'Desconocido';
        
        mysqli_query($conexion, "DELETE FROM usuarios WHERE id = $id_u");
        registrarLog($conexion, $nombre_usuario_log, 'PURGAR USUARIO', "Elimino permanentemente al usuario '$u_name' (UID: $id_u) de la red.");
        header("Location: admin_productos.php?tab=usuarios&msg=user_deleted");
    } else {
        registrarLog($conexion, $nombre_usuario_log, 'VIOLACION SEGURIDAD', "Intento denegado de purgar usuario nucleo o sesion activa (UID: $id_u).");
        header("Location: admin_productos.php?tab=usuarios&error=protected_user");
    }
    exit();
}

if (isset($_GET['change_rol'])) {
    $id_u = (int) $_GET['change_rol'];
    $nuevo_rol = $_GET['rol'] ?? '';

    if (in_array($nuevo_rol, ['admin', 'user'])) {
        if ($id_u !== 1 && $id_u != $mi_id) {
            $rol_escapado = mysqli_real_escape_string($conexion, $nuevo_rol);
            $res_u_name = mysqli_query($conexion, "SELECT usuario FROM usuarios WHERE id = $id_u");
            $u_name = ($res_u_name && $r_u = mysqli_fetch_assoc($res_u_name)) ? $r_u['usuario'] : 'Desconocido';
            
            mysqli_query($conexion, "UPDATE usuarios SET rol = '$rol_escapado' WHERE id = $id_u");
            registrarLog($conexion, $nombre_usuario_log, 'ROL USUARIO', "Cambio el nivel de acceso de '$u_name' (UID: $id_u) a '" . strtoupper($nuevo_rol) . "'.");
            header("Location: admin_productos.php?tab=usuarios&msg=user_updated");
        } else {
            registrarLog($conexion, $nombre_usuario_log, 'VIOLACION SEGURIDAD', "Intento fallido de auto-modificarse o alterar privilegios de ROOT.");
            header("Location: admin_productos.php?tab=usuarios&error=self_mod");
        }
    }
    exit();
}

// --- LÓGICA DE CATEGORÍAS ---
if (isset($_POST['add_cat'])) {
    $nueva_cat = mysqli_real_escape_string($conexion, trim((string)($_POST['nombre_cat'] ?? '')));
    if (!empty($nueva_cat)) {
        mysqli_query($conexion, "INSERT INTO categorias (nombre) VALUES ('$nueva_cat')");
        registrarLog($conexion, $nombre_usuario_log, 'NUEVA CATEGORIA', "Registro la clasificacion tecnica: '" . strtoupper($nueva_cat) . "'.");
        header("Location: admin_productos.php?tab=categorias&msg=cat_added");
        exit();
    }
}

if (isset($_POST['edit_cat_id']) && isset($_POST['edit_cat_name'])) {
    $id_edit = (int) $_POST['edit_cat_id'];
    $nuevo_nom = mysqli_real_escape_string($conexion, trim((string)($_POST['edit_cat_name'] ?? '')));
    if (!empty($nuevo_nom)) {
        mysqli_query($conexion, "UPDATE categorias SET nombre = '$nuevo_nom' WHERE id = $id_edit");
        registrarLog($conexion, $nombre_usuario_log, 'EDITAR CATEGORIA', "Renombro la clasificacion ID: $id_edit a '" . strtoupper($nuevo_nom) . "'.");
        header("Location: admin_productos.php?tab=categorias&msg=cat_updated");
        exit();
    }
}

if (isset($_GET['del_cat'])) {
    $id_cat = (int) $_GET['del_cat'];
    $res_c_name = mysqli_query($conexion, "SELECT nombre FROM categorias WHERE id = $id_cat");
    $c_name = ($res_c_name && $r_c = mysqli_fetch_assoc($res_c_name)) ? $r_c['nombre'] : 'Desconocida';
    
    $del = @mysqli_query($conexion, "DELETE FROM categorias WHERE id = $id_cat");
    if ($del) {
        registrarLog($conexion, $nombre_usuario_log, 'BORRAR CATEGORIA', "Elimino la clasificacion '$c_name' (ID: $id_cat) del sistema.");
        header("Location: admin_productos.php?tab=categorias&msg=cat_deleted");
    } else {
        registrarLog($conexion, $nombre_usuario_log, 'FALLO BORRAR CAT', "Fallo de integridad al intentar borrar la clasificacion '$c_name' (ID: $id_cat) en uso.");
        header("Location: admin_productos.php?tab=categorias&error=cat_in_use");
    }
    exit();
}

// --- LÓGICA DE BÚSQUEDA Y FILTRADO (INVENTARIO) ---
$search_inv = isset($_GET['search_inv']) ? mysqli_real_escape_string($conexion, trim($_GET['search_inv'])) : '';
$sort_inv = isset($_GET['sort_inv']) ? $_GET['sort_inv'] : 'id_desc';

$query_productos = "SELECT * FROM productos WHERE 1=1";

if (!empty($search_inv)) {
    $id_search = (int) $search_inv;
    $query_productos .= " AND (id = $id_search OR nombre LIKE '%$search_inv%')";
}

switch ($sort_inv) {
    case 'name_asc': $query_productos .= " ORDER BY nombre ASC"; break;
    case 'name_desc': $query_productos .= " ORDER BY nombre DESC"; break;
    case 'price_asc': $query_productos .= " ORDER BY precio ASC"; break;
    case 'price_desc': $query_productos .= " ORDER BY precio DESC"; break;
    case 'id_asc': $query_productos .= " ORDER BY id ASC"; break;
    case 'id_desc':
    default: $query_productos .= " ORDER BY id DESC"; break;
}

// --- LÓGICA DE BÚSQUEDA (USUARIOS) ---
$search_usr = isset($_GET['search_usr']) ? mysqli_real_escape_string($conexion, trim($_GET['search_usr'])) : '';
$query_usuarios = "SELECT * FROM usuarios WHERE 1=1";
if (!empty($search_usr)) {
    $id_search_usr = (int) $search_usr;
    $query_usuarios .= " AND (id = $id_search_usr OR usuario LIKE '%$search_usr%')";
}
$query_usuarios .= " ORDER BY id DESC";

// --- LÓGICA DE BÚSQUEDA (PEDIDOS) CON REVERSIÓN DE HASH ---
$search_ped = isset($_GET['search_ped']) ? mysqli_real_escape_string($conexion, trim($_GET['search_ped'])) : '';

// FIX: Modificado a LEFT JOIN e IFNULL. Protege pedidos si su cliente originario es borrado por el panel de administracion.
$query_pedidos = "SELECT p.*, IFNULL(u.usuario, 'Usuario Eliminado') as usuario FROM pedidos p LEFT JOIN usuarios u ON p.id_usuario = u.id WHERE 1=1";

if (!empty($search_ped)) {
    $search_upper = strtoupper($search_ped);
    $matched_id = -1;

    // Detectamos si el administrador está intentando buscar un código SEQ-XXXX-XXXX
    if (strpos($search_upper, 'SEQ-') !== false || strlen(str_replace('-', '', $search_upper)) == 8) {
        $clean_search = str_replace(['SEQ-', '-'], '', $search_upper);
        
        // Extraemos todos los IDs de la base de datos para simular su HASH dinámico y encontrar la coincidencia
        $all_ids_query = mysqli_query($conexion, "SELECT id FROM pedidos");
        while ($row_id = mysqli_fetch_assoc($all_ids_query)) {
            $test_hash = strtoupper(substr(hash('crc32', $row_id['id'] . 'VTEC'), 0, 8));
            if ($test_hash === $clean_search) {
                $matched_id = $row_id['id'];
                break; // Encontramos el ID real, rompemos el ciclo
            }
        }
    }

    // Si encontró el ID a través del HASH, busca ese ID específico
    if ($matched_id > 0) {
        $query_pedidos .= " AND p.id = $matched_id";
    } else {
        // Si no es un HASH válido, intenta buscar por ID numérico estándar, usuario o detalle del producto
        $numeric_fallback = (int) preg_replace('/[^0-9]/', '', $search_ped);
        $query_pedidos .= " AND (";
        if ($numeric_fallback > 0) {
            $query_pedidos .= " p.id = $numeric_fallback OR ";
        }
        $query_pedidos .= " IFNULL(u.usuario, 'Usuario Eliminado') LIKE '%$search_ped%' OR p.detalles LIKE '%$search_ped%')";
    }
}
$query_pedidos .= " ORDER BY p.id DESC";

// --- LÓGICA DE BÚSQUEDA Y EXTRACCIÓN CON FILTRO (LOGS) ---
$search_log = isset($_GET['search_log']) ? mysqli_real_escape_string($conexion, trim($_GET['search_log'])) : '';
$filter_log = isset($_GET['filter_log']) ? mysqli_real_escape_string($conexion, trim($_GET['filter_log'])) : '';
$date_from_log = isset($_GET['date_from_log']) ? mysqli_real_escape_string($conexion, trim($_GET['date_from_log'])) : '';
$date_to_log = isset($_GET['date_to_log']) ? mysqli_real_escape_string($conexion, trim($_GET['date_to_log'])) : '';

$query_logs = "SELECT * FROM logs_sistema WHERE 1=1";

if (!empty($search_log)) {
    $query_logs .= " AND (usuario LIKE '%$search_log%' OR accion LIKE '%$search_log%' OR detalles LIKE '%$search_log%')";
}
if (!empty($filter_log)) {
    $query_logs .= " AND accion = '$filter_log'";
}
if (!empty($date_from_log)) {
    $query_logs .= " AND fecha >= '$date_from_log 00:00:00'";
}
if (!empty($date_to_log)) {
    $query_logs .= " AND fecha <= '$date_to_log 23:59:59'";
}

$query_logs .= " ORDER BY id DESC";
$logs_sistema = mysqli_query($conexion, $query_logs);


// --- LÓGICA DE MÉTRICAS Y ANALÍTICAS (NUEVO TAB_METRICS) ---
$query_entregados = mysqli_query($conexion, "SELECT total, fecha, detalles FROM pedidos WHERE estado = 'entregado' ORDER BY fecha ASC");
$total_revenue = 0;
$total_orders = 0;
$productos_vendidos = [];
$ventas_por_fecha = [];

if ($query_entregados) {
    while ($row_pedido = mysqli_fetch_assoc($query_entregados)) {
        $total_orders++;
        $total_revenue += (float)$row_pedido['total'];
        
        // Agrupar ventas por fecha (YYYY-MM-DD)
        $date_only = date('Y-m-d', strtotime($row_pedido['fecha']));
        if(!isset($ventas_por_fecha[$date_only])) {
            $ventas_por_fecha[$date_only] = 0;
        }
        $ventas_por_fecha[$date_only] += (float)$row_pedido['total'];

        // Contar productos más vendidos
        $detalles = json_decode($row_pedido['detalles'], true);
        if (is_array($detalles)) {
            foreach ($detalles as $item) {
                $nombre = $item['nombre'] ?? 'Desconocido';
                $cant = (int)($item['cantidad'] ?? 1);
                if (!isset($productos_vendidos[$nombre])) {
                    $productos_vendidos[$nombre] = 0;
                }
                $productos_vendidos[$nombre] += $cant;
            }
        }
    }
}
arsort($productos_vendidos);
$top_productos = array_slice($productos_vendidos, 0, 5, true); // Top 5
$aov = $total_orders > 0 ? $total_revenue / $total_orders : 0; // Average Order Value

// Preparar datos para Chart.js
$chart_labels = array_keys($ventas_por_fecha);
$chart_data = array_values($ventas_por_fecha);
// Tomar los últimos 14 días registrados para no saturar la gráfica
$chart_labels = array_slice($chart_labels, -14);
$chart_data = array_slice($chart_data, -14);
// --- FIN MÉTRICAS ---


// FIX: Resolucion Fatal Error Access Null (Seguridad de variables en conteos rapidos)
$res_tot_p = mysqli_query($conexion, "SELECT COUNT(*) as total FROM productos");
$row_tot_p = $res_tot_p ? mysqli_fetch_assoc($res_tot_p) : null;
$total_productos = $row_tot_p['total'] ?? 0;

$res_tot_u = mysqli_query($conexion, "SELECT COUNT(*) as total FROM usuarios");
$row_tot_u = $res_tot_u ? mysqli_fetch_assoc($res_tot_u) : null;
$total_usuarios = $row_tot_u['total'] ?? 0;

$res_tot_pend = mysqli_query($conexion, "SELECT COUNT(*) as total FROM pedidos WHERE estado = 'pendiente'");
$row_tot_pend = $res_tot_pend ? mysqli_fetch_assoc($res_tot_pend) : null;
$total_pendientes = $row_tot_pend['total'] ?? 0;

$productos = mysqli_query($conexion, $query_productos);
$categorias = mysqli_query($conexion, "SELECT * FROM categorias ORDER BY nombre ASC");
$usuarios = mysqli_query($conexion, $query_usuarios);
$pedidos = mysqli_query($conexion, $query_pedidos);

// Consulta para llenar el dropdown de filtros de acciones en logs
$res_acciones = mysqli_query($conexion, "SELECT DISTINCT accion FROM logs_sistema ORDER BY accion ASC");

$active_tab = isset($_GET['tab']) ? $_GET['tab'] : 'inventario';
?>
<!DOCTYPE html>
<html lang="es" class="overflow-x-hidden dark">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Administración | VOGUE-TEC</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;900&family=JetBrains+Mono:wght@400;700&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1" rel="stylesheet" />
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
    
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <script>
        if (localStorage.getItem('theme') === 'light') { document.documentElement.classList.add('light-theme'); }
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
            if (localStorage.getItem('theme') === 'light' && icon) { icon.innerText = 'dark_mode'; }
        });
    </script>

    <style>
        /* CSS ORIGINAL Y RESPONSIVO */
        html, body { max-width: 100vw; overflow-x: hidden !important; }
        ::selection { background-color: #ef4444; color: #ffffff; }
        body::after { content: " "; display: block; position: fixed; top: 0; left: 0; bottom: 0; right: 0; background: linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.25) 50%), linear-gradient(90deg, rgba(255, 0, 0, 0.06), rgba(0, 255, 0, 0.02), rgba(0, 0, 255, 0.06)); z-index: 100; background-size: 100% 2px, 3px 100%; pointer-events: none; opacity: 0.2; }
        @keyframes gridScroll { 0% { background-position: 0px 0px, 0px 0px, 0px 0px, 0px 0px; } 100% { background-position: 0px 0px, 0px 0px, 30px 30px, 30px 30px; } }
        body { background-color: #050505; color: #e5e5e5; font-family: 'Inter', sans-serif; background-image: radial-gradient(circle at 10% 10%, rgba(239, 68, 68, 0.1) 0%, transparent 40%), radial-gradient(circle at 90% 90%, rgba(239, 68, 68, 0.05) 0%, transparent 40%), linear-gradient(rgba(255, 255, 255, 0.02) 1px, transparent 1px), linear-gradient(90deg, rgba(255, 255, 255, 0.02) 1px, transparent 1px); background-size: 100vw 100vh, 100vw 100vh, 30px 30px, 30px 30px; background-attachment: fixed; animation: gridScroll 4s linear infinite; }
        .font-mono { font-family: 'JetBrains Mono', monospace; }
        .cmd-cursor::after { content: '█'; animation: blinkBlock 1s step-start infinite; color: #ef4444; margin-left: 5px; display: inline-block; vertical-align: bottom; }
        @keyframes blinkBlock { 50% { opacity: 0; } }
        @keyframes printLine { from { opacity: 0; transform: translateX(-15px); } to { opacity: 1; transform: translateX(0); } }
        .stagger-print { opacity: 0; animation: printLine 0.2s ease-out forwards; }
        .stagger-print:nth-child(1) { animation-delay: 0.05s; } .stagger-print:nth-child(2) { animation-delay: 0.10s; } .stagger-print:nth-child(3) { animation-delay: 0.15s; } .stagger-print:nth-child(4) { animation-delay: 0.20s; } .stagger-print:nth-child(5) { animation-delay: 0.25s; } .stagger-print:nth-child(6) { animation-delay: 0.30s; } .stagger-print:nth-child(7) { animation-delay: 0.35s; } .stagger-print:nth-child(8) { animation-delay: 0.40s; } .stagger-print:nth-child(9) { animation-delay: 0.45s; } .stagger-print:nth-child(10) { animation-delay: 0.50s; } .stagger-print:nth-child(n+11) { animation-delay: 0.55s; }
        .bracket-box { position: relative; } .bracket-box::before, .bracket-box::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #ef4444; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; } .bracket-box::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; } .bracket-box::after { bottom: 1px; right: 1px; border-width: 0 2px 2px 0; } .bracket-box:hover::before, .bracket-box:hover::after { width: 25px; height: 25px; opacity: 1; }
        .bracket-box-yellow { position: relative; } .bracket-box-yellow::before, .bracket-box-yellow::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #eab308; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; } .bracket-box-yellow::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; } .bracket-box-yellow::after { bottom: 1px; right: 1px; border-width: 0 2px 2px 0; } .bracket-box-yellow:hover::before, .bracket-box-yellow:hover::after { width: 25px; height: 25px; opacity: 1; }
        .bracket-box-green { position: relative; } .bracket-box-green::before, .bracket-box-green::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #22c55e; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; } .bracket-box-green::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; } .bracket-box-green::after { bottom: 1px; right: 1px; border-width: 0 2px 2px 0; } .bracket-box-green:hover::before, .bracket-box-green:hover::after { width: 25px; height: 25px; opacity: 1; }
        .bracket-box-blue { position: relative; } .bracket-box-blue::before, .bracket-box-blue::after { content: ''; position: absolute; width: 15px; height: 15px; border-color: #3b82f6; border-style: solid; transition: all 0.3s ease; opacity: 0.5; pointer-events: none; z-index: 20; } .bracket-box-blue::before { top: -1px; left: -1px; border-width: 2px 0 0 2px; } .bracket-box-blue::after { bottom: 1px; right: 1px; border-width: 0 2px 2px 0; } .bracket-box-blue:hover::before, .bracket-box-blue:hover::after { width: 25px; height: 25px; opacity: 1; }
        .panel-container { background: rgba(10, 10, 10, 0.85); backdrop-filter: blur(10px); border: 1px solid #1a1a1a; box-shadow: 0 10px 40px -10px rgba(0, 0, 0, 0.8); position: relative; z-index: 10; }
        .tab-btn { color: #737373; transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1); position: relative; overflow: hidden; } .tab-btn:hover { color: #ffffff; background-color: rgba(255, 255, 255, 0.02); } .tab-btn.active { color: #ef4444; font-weight: 900; } .tab-btn.active::after { content: ''; position: absolute; bottom: -1px; left: 0; width: 100%; height: 2px; background-color: #ef4444; box-shadow: 0 -2px 10px rgba(239, 68, 68, 0.5); animation: slideIn 0.3s ease-out forwards; }
        @keyframes slideIn { from { width: 0; opacity: 0; } to { width: 100%; opacity: 1; } }
        .product-row { transition: all 0.3s ease; } .product-row:hover { background-color: #121212; transform: translateX(4px); box-shadow: inset 2px 0 0 #ef4444, inset -2px 0 0 rgba(239,68,68,0.1), 0 0 15px rgba(239,68,68,0.05); }
        ::-webkit-scrollbar { width: 8px; height: 8px; } ::-webkit-scrollbar-track { background: #050505; border-left: 1px solid #1a1a1a; } ::-webkit-scrollbar-thumb { background: #333; border-radius: 0px; } ::-webkit-scrollbar-thumb:hover { background: #ef4444; }
        html.light-theme { filter: invert(1) hue-rotate(180deg) contrast(1.05); background-color: #ffffff; } html.light-theme img { filter: invert(1) hue-rotate(180deg); }
        .force-white-bg { background-color: #ffffff !important; object-fit: contain !important; }
        #inventoryTableContainer { transition: opacity 0.3s ease; }
        .grid-view table, .grid-view tbody { display: block; width: 100%; } .grid-view thead { display: none; } .grid-view tbody { display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); grid-auto-rows: 1fr; gap: 1.5rem; padding: 1.5rem; }
        @media (min-width: 1280px) { .grid-view tbody { grid-template-columns: repeat(5, 1fr); } }
        .grid-view tr.product-row { display: flex; flex-direction: column; justify-content: space-between; height: 100%; background-color: #0f0f0f; border: 1px solid #262626; padding: 1.5rem 1rem; align-items: center; text-align: center; position: relative; transform: translateY(0); animation: fadeInGrid 0.4s ease-out forwards; opacity: 0; box-shadow: none; }
        .grid-view tr.product-row:nth-child(1) { animation-delay: 0.05s; } .grid-view tr.product-row:nth-child(2) { animation-delay: 0.1s; } .grid-view tr.product-row:nth-child(3) { animation-delay: 0.15s; } .grid-view tr.product-row:nth-child(4) { animation-delay: 0.2s; } .grid-view tr.product-row:nth-child(5) { animation-delay: 0.25s; } .grid-view tr.product-row:nth-child(n+6) { animation-delay: 0.3s; }
        @keyframes fadeInGrid { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        .grid-view tr.product-row:hover { border-color: transparent !important; box-shadow: inset 0 0 0 1px #ef4444, 0 15px 35px -5px rgba(239, 68, 68, 0.4) !important; transform: translateY(-8px) scale(1.02) !important; z-index: 10; }
        .grid-view td { display: flex; flex-direction: column; align-items: center; justify-content: center; width: 100%; padding: 0 !important; border: none !important; text-align: center !important; }
        .grid-view td:nth-child(1) { flex-grow: 1; justify-content: flex-start; margin-bottom: 1rem; } .grid-view td:nth-child(1) .flex { flex-direction: column; align-items: center; gap: 0.75rem !important; width: 100%; }
        .grid-view td:nth-child(1) img { width: 140px !important; height: 180px !important; object-fit: contain !important; background-color: #ffffff !important; border: 2px solid transparent; transition: all 0.3s ease; }
        .grid-view tr.product-row:hover td:nth-child(1) img { border-color: #333; transform: scale(1.05); }
        .grid-view td:nth-child(1) .font-bold { display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; text-overflow: ellipsis; min-height: 2.5rem; line-height: 1.25rem; margin-top: 0.75rem; transition: color 0.2s ease; }
        .grid-view tr.product-row:hover td:nth-child(1) .font-bold { color: #fff; }
        .grid-view td:nth-child(2) span { display: inline-block; background: #1a1a1a; margin-top: auto; border-radius: 9999px; padding: 0.25rem 0.75rem; }
        .grid-view td:nth-child(3) { font-size: 1.35rem; font-weight: 900; margin: 0.75rem 0; color: #fff; text-shadow: 0 2px 4px rgba(0,0,0,0.5); }
        .grid-view td:nth-child(4) { border-top: 1px dashed #333 !important; width: 100%; padding-top: 0.75rem !important; margin-top: 0.5rem; } .grid-view td:nth-child(4)::before { content: "STOCK: "; color: #525252; font-family: 'JetBrains Mono'; font-size: 10px; }
        .grid-view td:nth-child(5) { margin-top: auto; width: 100%; } .grid-view td:nth-child(5) .flex { width: 100%; justify-content: space-evenly; background: #050505; padding: 0.75rem; margin-top: 0.5rem; border: 1px solid #1a1a1a; transition: all 0.3s ease; }
        .grid-view tr.product-row:hover td:nth-child(5) .flex { border-color: #333; background: #0a0a0a; }
        .material-symbols-outlined { transition: transform 0.2s cubic-bezier(0.4, 0, 0.2, 1); } a:hover .material-symbols-outlined, button:hover .material-symbols-outlined { transform: scale(1.2); }
        .tab-content { animation: fadeInTab 0.3s ease-out forwards; } @keyframes fadeInTab { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }
        .custom-modal { display: none; position: fixed; inset: 0; z-index: 9999; background: rgba(5, 5, 5, 0.98); backdrop-filter: blur(5px); align-items: center; justify-content: center; } .custom-modal.active { display: flex; animation: fadeIn 0.2s ease; }

        /* --- VISTA GRID FUTURISTA PARA PEDIDOS (SIMÉTRICO Y SIN BUGS) --- */
        #pedidosTableContainer { transition: opacity 0.3s ease; }
        
        .grid-view-pedidos table { 
            display: grid; 
            grid-template-columns: repeat(auto-fill, minmax(400px, 1fr)); 
            grid-auto-rows: 1fr;
            gap: 2rem; 
            padding: 1.5rem; 
            width: 100%; 
            border: none; 
            align-items: stretch;
        }
        .grid-view-pedidos thead { display: none; }
        
        .grid-view-pedidos tbody { 
            display: grid; 
            grid-template-columns: 1fr 1fr; 
            grid-template-rows: auto auto 1fr auto; 
            gap: 0;
            background: #0a0a0a; 
            border: 1px solid #262626; 
            border-top-width: 3px; 
            border-radius: 6px; 
            transition: all 0.3s ease; 
            min-height: 400px;
            height: 100%;
            padding: 1.5rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.5);
        }
        
        .grid-view-pedidos tbody.border-l-yellow-600 { border-top-color: #ca8a04; }
        .grid-view-pedidos tbody.border-l-green-600 { border-top-color: #16a34a; }
        .grid-view-pedidos tbody:hover { 
            border-color: #333; 
            border-top-color: #ef4444; 
            transform: translateY(-5px); 
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.8), 0 0 15px rgba(239,68,68,0.15); 
            z-index: 10; 
        }
        
        .grid-view-pedidos tr { display: contents; }
        .grid-view-pedidos td { border: none !important; padding: 0 !important; }
        
        .grid-view-pedidos td::before { 
            font-family: 'JetBrains Mono'; font-size: 8px; color: #666; letter-spacing: 1px; text-transform: uppercase; display: block; margin-bottom: 6px; 
        }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(1)::before { content: "ORDEN / FECHA:"; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(2)::before { content: "CLIENTE:"; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(3)::before { content: "TOTAL:"; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(4)::before { display: none; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(5)::before { display: none; }

        .grid-view-pedidos tr:nth-child(1) td:nth-child(1) { grid-column: 1 / 2; grid-row: 1; text-align: left; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(1) p { text-align: left; }
        
        .grid-view-pedidos tr:nth-child(1) td:nth-child(4) { grid-column: 2 / 3; grid-row: 1; justify-self: end; align-self: start; }
        
        .grid-view-pedidos tr:nth-child(1) td:nth-child(2) { grid-column: 1 / 2; grid-row: 2; margin-top: 1.5rem; text-align: left; }
        
        .grid-view-pedidos tr:nth-child(1) td:nth-child(3) { grid-column: 2 / 3; grid-row: 2; margin-top: 1.5rem; justify-self: end; text-align: right; }
        .grid-view-pedidos tr:nth-child(1) td:nth-child(3) span { text-align: right; }
        
        .grid-view-pedidos tr:nth-child(2) td { grid-column: 1 / -1; grid-row: 3; margin-top: 1.5rem; display: flex; flex-direction: column; height: 100%; min-height: 0; }
        
        .grid-view-pedidos tr:nth-child(1) td:nth-child(5) { grid-column: 1 / -1; grid-row: 4; margin-top: 1.5rem; border-top: 1px dashed #262626 !important; padding-top: 1.5rem !important; display: flex; justify-content: center; align-items: flex-end; }
        
        .grid-view-pedidos tr:nth-child(2) td > div { background: #050505; border: 1px solid #1a1a1a; border-radius: 4px; padding: 1rem; flex-grow: 1; display: flex; flex-direction: column; overflow: hidden; height: 100%; }
        
        .grid-view-pedidos .payload-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            grid-auto-rows: 1fr;
            gap: 0.5rem; 
            max-height: 180px; 
            overflow-y: auto; 
            padding-right: 0.5rem;
            align-items: stretch;
            align-content: start;
            scrollbar-width: thin;
            scrollbar-color: #ef4444 #1a1a1a;
        }
        .grid-view-pedidos .payload-grid::-webkit-scrollbar { width: 4px; }
        .grid-view-pedidos .payload-grid::-webkit-scrollbar-track { background: rgba(0,0,0,0.2); border-radius: 4px; }
        .grid-view-pedidos .payload-grid::-webkit-scrollbar-thumb { background: #333; border-radius: 4px; }
        .grid-view-pedidos .payload-grid::-webkit-scrollbar-thumb:hover { background: #ef4444; }

        .grid-view-pedidos .payload-item { 
            flex-direction: column !important; 
            align-items: flex-start !important; 
            padding: 0.75rem !important; 
            gap: 0.5rem !important; 
            text-align: center !important; 
            background: #000;
            border: 1px solid #1a1a1a;
            height: 100%;
            justify-content: space-between;
        }
        .grid-view-pedidos .payload-item .shrink-0 { width: 100% !important; height: 60px !important; background: transparent; border: none; margin-bottom: 0.25rem; }
        .grid-view-pedidos .payload-item img { object-fit: contain; width: 100%; height: 100%; margin: 0 auto; display: block; }
        .grid-view-pedidos .payload-item .min-w-0 { width: 100%; display: flex; flex-direction: column; align-items: center; text-align: center; flex-grow: 1; justify-content: space-between; }
        .grid-view-pedidos .payload-item p.truncate { white-space: normal; line-clamp: 2; -webkit-line-clamp: 2; display: -webkit-box; -webkit-box-orient: vertical; margin-bottom: 4px;}
        .grid-view-pedidos .payload-item .gap-2 { justify-content: center; width: 100%; }

        /* --- FIX PARA VISTA LISTA DE PEDIDOS --- */
        #pedidosTableContainer:not(.grid-view-pedidos) tbody { border-bottom: 2px solid #1a1a1a; }
        #pedidosTableContainer:not(.grid-view-pedidos) .payload-grid {
            display: flex;
            flex-wrap: wrap;
            gap: 1rem;
        }
        #pedidosTableContainer:not(.grid-view-pedidos) .payload-item {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            background: #0a0a0a;
            border: 1px solid #1a1a1a;
            padding: 0.5rem;
            width: calc(50% - 0.5rem);
        }
        @media (max-width: 768px) {
            #pedidosTableContainer:not(.grid-view-pedidos) .payload-item { width: 100%; }
            /* Responsividad de las cuadrículas en móviles pequeños */
            .grid-view tbody { grid-template-columns: repeat(auto-fill, minmax(140px, 1fr)); gap: 1rem; padding: 1rem; }
            .grid-view td:nth-child(1) img { width: 100px !important; height: 130px !important; }
            .grid-view-pedidos table { grid-template-columns: 1fr; padding: 0.5rem; gap: 1rem; }
            .grid-view-pedidos tbody { padding: 1rem; min-height: auto; }
        }
        #pedidosTableContainer:not(.grid-view-pedidos) .payload-item .shrink-0 {
            width: 32px !important;
            height: 32px !important;
            background: #fff;
            border: 1px solid #333;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
        }
        #pedidosTableContainer:not(.grid-view-pedidos) .payload-item img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }
    </style>
</head>

<body class="antialiased min-h-screen md:h-screen md:overflow-hidden flex flex-col overflow-x-hidden pt-28 md:pt-28 px-4 md:px-12 pb-6 md:pb-6">

    <div class="fixed top-0 left-0 w-full h-1 bg-gradient-to-r from-transparent via-red-600 to-transparent z-[60] opacity-80 pointer-events-none"></div>

    <nav class="fixed top-0 left-0 w-full z-50 bg-[#0a0a0a]/90 backdrop-blur-md border-b border-neutral-800 shadow-[0_4px_30px_rgba(0,0,0,0.5)]">
        <div class="max-w-7xl mx-auto px-4 md:px-6 py-4 flex items-center justify-between">
            <div class="flex items-center gap-4 md:gap-8">
                <a href="index.php" class="font-black italic text-xl md:text-2xl tracking-tighter text-white flex items-center gap-2 md:gap-3 group">
                    <span class="bg-red-600 text-white px-2 py-0.5 text-xs md:text-sm not-italic border border-red-500 group-hover:shadow-[0_0_15px_rgba(239,68,68,0.5)] transition-shadow">V</span>
                    <span class="hidden sm:inline">OGUE-TEC</span>
                </a>
            </div>

            <div class="flex items-center gap-4 md:gap-6">
                <div class="hidden lg:flex gap-6 items-center border-r border-neutral-800 pr-6">
                    <a href="index.php" class="text-[10px] font-mono uppercase tracking-widest text-neutral-500 hover:text-white hover:drop-shadow-[0_0_8px_rgba(255,255,255,0.5)] transition-all">
                        [ Volver a Tienda ]
                    </a>
                </div>
                <div class="flex items-center gap-3 md:gap-5">
                    <button onclick="toggleTheme()" id="themeIcon" class="material-symbols-outlined text-base md:text-lg text-neutral-600 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all" title="Cambiar Tema">light_mode</button>
                    <a href="logout.php" class="material-symbols-outlined text-base md:text-lg text-neutral-600 hover:text-red-500 hover:drop-shadow-[0_0_8px_rgba(239,68,68,0.5)] transition-all" title="Cerrar Sesión">logout</a>
                </div>
            </div>
        </div>
    </nav>

    <div class="max-w-7xl mx-auto w-full flex-1 flex flex-col relative z-10 md:min-h-0 md:overflow-hidden">

        <header class="flex flex-col lg:flex-row justify-between items-start lg:items-end mb-6 md:mb-6 gap-6 md:gap-8 border-b border-neutral-900 pb-6 shrink-0">
            <div>
                <div class="flex items-center gap-2 md:gap-3 mb-2 cursor-default">
                    <div class="w-2 h-2 md:w-3 md:h-3 bg-red-500 rounded-full animate-pulse shadow-[0_0_10px_rgba(239,68,68,0.7)]"></div>
                    <h1 class="text-2xl md:text-3xl font-black tracking-widest uppercase cmd-cursor">Admin<span class="text-red-500">_Panel</span></h1>
                </div>
                <p class="text-neutral-500 font-mono text-[8px] md:text-[10px] uppercase tracking-[0.2em] break-all">ID_AUTH:
                    <span class="text-neutral-300"><?php echo htmlspecialchars($_SESSION['usuario'] ?? 'ADMIN', ENT_QUOTES, 'UTF-8'); ?></span> // PERM: <span class="text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.8)] font-bold">ROOT</span></p>
            </div>

            <div class="flex flex-col sm:flex-row items-start sm:items-center gap-4 md:gap-6 w-full lg:w-auto">
                <div class="panel-container bracket-box flex gap-4 bg-[#0a0a0a] px-3 md:px-4 py-2 w-full sm:w-auto justify-between sm:justify-start">
                    <div class="text-right">
                        <div class="text-[8px] md:text-[9px] text-neutral-500 font-mono uppercase">Total_Hardware</div>
                        <div class="text-lg md:text-xl font-bold font-mono text-white"><?php echo str_pad($total_productos, 3, '0', STR_PAD_LEFT); ?></div>
                    </div>
                    <div class="w-px h-8 bg-neutral-800 self-center"></div>
                    <div class="text-right">
                        <div class="text-[8px] md:text-[9px] text-neutral-500 font-mono uppercase">Total_Usuarios</div>
                        <div class="text-lg md:text-xl font-bold font-mono text-white"><?php echo str_pad($total_usuarios, 3, '0', STR_PAD_LEFT); ?></div>
                    </div>
                </div>
                <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 w-full sm:w-auto mt-2 sm:mt-0">
                    <button onclick="showBackupModal()" class="w-full sm:w-auto bg-neutral-900 border border-neutral-700 px-4 md:px-5 py-2.5 text-[10px] md:text-xs font-mono text-neutral-300 uppercase tracking-widest hover:bg-blue-600 hover:text-white hover:border-blue-500 transition-all duration-300 flex items-center justify-center gap-2 shadow-[0_0_15px_rgba(0,0,0,0.4)] hover:shadow-[0_0_25px_rgba(37,99,235,0.5)]" title="Descargar copia de seguridad de la Base de Datos">
                        <span class="material-symbols-outlined text-[14px] md:text-[16px]">database</span> Backup_DB
                    </button>
                    <a href="admin_formulario.php" class="w-full sm:w-auto bg-red-600 border border-red-500 px-4 md:px-5 py-2.5 text-[10px] md:text-xs font-mono text-white uppercase tracking-widest hover:bg-white hover:text-black hover:border-white transition-all duration-300 flex items-center justify-center gap-2 shadow-[0_0_15px_rgba(239,68,68,0.4)] hover:shadow-[0_0_25px_rgba(255,255,255,0.5)]">
                        <span class="material-symbols-outlined text-[14px] md:text-[16px]">add</span> Añadir
                    </a>
                </div>
            </div>
        </header>

        <div class="panel-container bracket-box flex-1 flex flex-col mb-6 md:mb-0 overflow-hidden min-h-[500px] md:min-h-0">
            <div class="bg-neutral-900 border-b border-neutral-800 px-4 md:px-6 py-3 md:py-4 flex justify-between items-center shrink-0">
                <div class="flex items-center gap-3 md:gap-4">
                    <div class="flex gap-1.5 md:gap-2">
                        <div class="w-2 h-2 md:w-3 md:h-3 rounded-full bg-red-500/80"></div>
                        <div class="w-2 h-2 md:w-3 md:h-3 rounded-full bg-yellow-500/80"></div>
                        <div class="w-2 h-2 md:w-3 md:h-3 rounded-full bg-green-500/80"></div>
                    </div>
                    <span class="text-[7px] md:text-[9px] font-mono uppercase text-neutral-500 tracking-widest">SYSTEM // DASHBOARD_CONTROLS</span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-[7px] md:text-[9px] font-mono text-neutral-600 mr-2 opacity-50 hidden sm:block">[ 0x00A1 ]</span>
                    <span class="w-1.5 h-1.5 md:w-2 md:h-2 bg-green-500 rounded-full animate-pulse"></span>
                    <span class="text-[7px] md:text-[9px] font-mono uppercase text-green-500 tracking-widest">ONLINE</span>
                </div>
            </div>

            <div class="flex border-b border-neutral-800 overflow-x-auto no-scrollbar shrink-0 bg-[#050505]/80 w-full">
                <button onclick="switchTab('inventario')" id="btn-inventario" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap <?php echo $active_tab == 'inventario' ? 'active' : ''; ?>">[ TAB_INVENTARIO ]</button>
                <button onclick="switchTab('categorias')" id="btn-categorias" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap <?php echo $active_tab == 'categorias' ? 'active' : ''; ?>">[ TAB_CATEGORIAS ]</button>
                <button onclick="switchTab('usuarios')" id="btn-usuarios" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap <?php echo $active_tab == 'usuarios' ? 'active' : ''; ?>">[ TAB_USUARIOS ]</button>
                <button onclick="switchTab('pedidos')" id="btn-pedidos" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap flex items-center justify-center gap-2 <?php echo $active_tab == 'pedidos' ? 'active' : ''; ?>">
                    [ TAB_PEDIDOS ]
                    <?php if($total_pendientes > 0): ?>
                        <span id="badge-pedidos" class="relative flex h-3 w-3 md:h-4 md:w-4">
                            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-yellow-400 opacity-75"></span>
                            <span class="relative inline-flex rounded-full h-3 w-3 md:h-4 md:w-4 bg-yellow-500 text-black items-center justify-center text-[7px] md:text-[9px] font-black border border-black shadow-[0_0_10px_rgba(234,179,8,0.8)]"><?php echo $total_pendientes; ?></span>
                        </span>
                    <?php endif; ?>
                </button>
                <button onclick="switchTab('logs')" id="btn-logs" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap <?php echo $active_tab == 'logs' ? 'active' : ''; ?>">[ TAB_LOGS ]</button>
                
                <button onclick="switchTab('metrics')" id="btn-metrics" class="tab-btn shrink-0 px-4 md:px-8 py-3 md:py-5 text-[9px] md:text-[11px] uppercase font-mono tracking-widest whitespace-nowrap <?php echo $active_tab == 'metrics' ? 'active' : ''; ?>">[ TAB_METRICS ]</button>
            </div>

            <div class="flex-1 relative bg-transparent overflow-hidden">
                <div id="tab-inventario" class="tab-content <?php echo $active_tab == 'inventario' ? 'flex' : 'hidden'; ?> absolute inset-0 flex-col bg-[#0a0a0a]/90 z-10">
                    <div class="p-3 md:p-4 border-b border-neutral-800 shrink-0 bg-transparent relative z-50">
                        <form method="GET" action="admin_productos.php" class="flex flex-col sm:flex-row gap-3">
                            <input type="hidden" name="tab" value="inventario">
                            <div class="relative flex items-center border border-neutral-700 bg-black px-3 py-2 flex-1 focus-within:border-red-500 focus-within:ring-1 focus-within:ring-red-500/50 transition-all shadow-inner group/searchinv">
                                <span class="material-symbols-outlined text-sm transition-colors <?php echo !empty($search_inv) ? 'text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.8)]' : 'text-neutral-500 group-focus-within/searchinv:text-red-500'; ?>">search</span>
                                <span class="text-[8px] md:text-[10px] font-mono ml-2 hidden sm:flex items-center gap-1"><span class="text-green-500">root@sys</span><span class="text-neutral-400">:</span><span class="text-blue-400">~/inv</span><span class="text-neutral-400">$</span></span>
                                <input type="text" id="searchInvInput" name="search_inv" value="<?php echo htmlspecialchars($search_inv, ENT_QUOTES, 'UTF-8'); ?>" placeholder="BUSCAR NOMBRE / ID..." autocomplete="off" class="bg-transparent border-none text-[8px] md:text-[10px] w-full font-mono uppercase tracking-widest outline-none ml-2 text-white placeholder-neutral-600 <?php echo !empty($search_inv) ? 'text-red-400 font-bold' : ''; ?>">
                                <div id="searchHistoryPanelInv" class="absolute top-[100%] left-0 w-full mt-1 bg-[#050505] border border-red-900/50 shadow-[0_15px_40px_rgba(0,0,0,0.9),inset_0_0_15px_rgba(239,68,68,0.05)] z-[100] hidden flex-col bracket-box"></div>
                            </div>
                            <div class="flex gap-2 md:gap-3 w-full sm:w-auto">
                                <div class="relative flex-1 sm:flex-none flex items-center border border-neutral-700 bg-black px-2 md:px-3 py-0 hover:border-red-500 transition-colors shadow-inner z-50 cursor-pointer" id="sortSelectWrapper" onclick="toggleSortDropdown()">
                                    <span class="material-symbols-outlined text-sm text-neutral-500 mr-1 md:mr-2">sort</span>
                                    <input type="hidden" name="sort_inv" id="sortInvInput" value="<?php echo htmlspecialchars($sort_inv, ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="bg-transparent border-none text-[8px] md:text-[10px] font-mono uppercase tracking-widest text-white outline-none w-full py-2 flex items-center justify-between min-w-[90px] sm:min-w-[130px]">
                                        <span id="sortInvLabel" class="truncate max-w-[80px] md:max-w-none">
                                            <?php 
                                            $sort_labels = ['id_desc' => 'Más Recientes', 'id_asc' => 'Más Antiguos', 'price_desc' => 'Mayor Precio', 'price_asc' => 'Menor Precio', 'name_asc' => 'Nombre (A-Z)', 'name_desc' => 'Nombre (Z-A)'];
                                            echo $sort_labels[$sort_inv] ?? 'Más Recientes';
                                            ?>
                                        </span>
                                        <span class="material-symbols-outlined text-[12px] md:text-[14px] text-neutral-600 transition-transform duration-300 ml-1 md:ml-2" id="sortArrow">arrow_drop_down</span>
                                    </div>
                                    <div id="sortDropdown" class="absolute left-0 top-full mt-1 bg-[#050505] border border-neutral-800 shadow-[0_15px_40px_rgba(239,68,68,0.2)] z-[100] hidden flex-col w-full min-w-[130px] sm:min-w-[180px] max-h-52 overflow-y-auto overflow-x-hidden no-scrollbar bracket-box">
                                        <?php foreach($sort_labels as $val => $label): ?>
                                            <div onclick="event.stopPropagation(); selectSort('<?php echo $val; ?>', '<?php echo $label; ?>')" class="px-3 md:px-4 py-2.5 md:py-3 text-[8px] md:text-[10px] font-mono text-neutral-400 hover:text-white hover:bg-red-600/10 hover:border-l-2 hover:border-red-500 transition-all cursor-pointer border-b border-neutral-900/50 uppercase tracking-widest whitespace-nowrap flex items-center gap-2">
                                                <span class="material-symbols-outlined text-[10px] md:text-[12px] opacity-50 <?php echo ($sort_inv == $val) ? 'text-red-500 opacity-100' : ''; ?>"><?php echo ($sort_inv == $val) ? 'radio_button_checked' : 'radio_button_unchecked'; ?></span>
                                                <?php echo $label; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <button type="submit" class="border border-neutral-700 hover:border-red-500 hover:text-red-500 hover:bg-red-950/20 text-neutral-400 px-3 md:px-4 py-2 transition-all flex items-center justify-center bg-black shadow-sm" title="Filtrar"><span class="material-symbols-outlined text-sm">filter_list</span></button>
                                <button type="button" onclick="toggleViewMode()" id="viewToggleBtn" class="border border-neutral-700 hover:border-red-500 hover:text-red-500 hover:bg-red-950/20 text-neutral-400 px-3 md:px-4 py-2 transition-all flex items-center justify-center bg-black shadow-sm" title="Alternar Vista Visual"><span class="material-symbols-outlined text-sm" id="viewIcon">grid_view</span></button>
                                <button type="button" onclick="exportarPDF()" id="btnExportPDF" class="border border-neutral-700 hover:border-red-500 hover:text-red-500 hover:bg-red-950/20 text-neutral-400 px-3 md:px-4 py-2 transition-all flex items-center justify-center bg-black shadow-sm" title="Exportar a PDF"><span class="material-symbols-outlined text-sm">picture_as_pdf</span></button>
                            </div>
                        </form>
                    </div>

                    <div class="flex-1 overflow-y-auto overflow-x-auto p-0" id="inventoryTableContainer"> 
                        <table class="w-full text-left border-collapse min-w-[600px] md:min-w-[800px]">
                            <thead class="sticky top-0 bg-[#050505] z-10 shadow-[0_5px_10px_rgba(0,0,0,0.5)]">
                                <tr class="border-b border-neutral-800 bg-[#0f0f0f]/90 backdrop-blur-md">
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _IDENTIFICADOR ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _CLASIFICACIÓN ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap text-right">[ _PRECIO ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap text-center">[ _STOCK ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap text-center">[ _CMD ]</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-900/50">
                                <?php if (mysqli_num_rows($productos) > 0):
                                    while ($p = mysqli_fetch_assoc($productos)):
                                        $is_visible = !isset($p['visible']) || $p['visible'] == 1;
                                        $row_class = $is_visible ? '' : 'opacity-40 grayscale hover:grayscale-0 hover:opacity-100 transition-all border-l-2 border-l-yellow-600';
                                        $id_curr = $p['id'];
                                        $check_var = mysqli_query($conexion, "SELECT SUM(stock) as total_stock, MIN(precio) as precio_min FROM producto_variaciones WHERE id_producto = $id_curr");
                                        $var_row = $check_var ? mysqli_fetch_assoc($check_var) : null;
                                        $stock_final = $p['stock'];
                                        $precio_final = $p['precio'];
                                        if ($var_row && $var_row['total_stock'] !== null) {
                                            $stock_final = $var_row['total_stock'];
                                            $precio_final = $var_row['precio_min']; 
                                        }
                                        ?>
                                        <tr class="product-row stagger-print text-xs md:text-sm <?php echo $row_class; ?>">
                                            <td class="p-2 md:p-4">
                                                <div class="flex items-center">
                                                    <span class="text-[7px] md:text-[8px] font-mono text-neutral-700 mr-2 md:mr-4 hidden md:block select-none">0x<?php echo strtoupper(dechex($p['id'] * 1024)); ?></span>
                                                    <img src="<?php echo htmlspecialchars($p['imagen'], ENT_QUOTES, 'UTF-8'); ?>" class="w-10 h-14 md:w-12 md:h-16 object-contain border border-neutral-800 shadow-sm mr-3 md:mr-4 force-white-bg" style="min-width: 40px; min-height: 56px;" alt="Img">
                                                    <div>
                                                        <p class="font-bold tracking-wide uppercase text-neutral-200 text-[10px] md:text-xs line-clamp-2 leading-tight"><?php echo htmlspecialchars($p['nombre'], ENT_QUOTES, 'UTF-8'); ?></p>
                                                        <p class="text-[8px] md:text-[9px] font-mono text-neutral-600 mt-0.5">> ID: <?php echo str_pad($p['id'], 5, '0', STR_PAD_LEFT); ?></p>
                                                        <?php if (!$is_visible): ?>
                                                            <span class="text-[7px] md:text-[8px] bg-yellow-500/10 text-yellow-500 border border-yellow-500/20 px-1 py-0.5 mt-1 font-mono uppercase inline-block animate-pulse">FLAG_OCULTO</span>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="p-2 md:p-4"><span class="text-[8px] md:text-[10px] font-mono uppercase border border-neutral-800 bg-[#121212] px-2 py-1 text-neutral-400 shadow-[inset_0_0_5px_rgba(0,0,0,0.5)]"><?php echo htmlspecialchars($p['categoria'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                            <td class="p-2 md:p-4 text-right font-mono text-neutral-300 align-middle">
                                                <div class="inline-flex flex-col items-end justify-center w-full">
                                                    <div class="flex items-center justify-end w-full gap-1 md:gap-2">
                                                        <span class="text-[10px] md:text-xs text-neutral-500 font-normal">$</span> 
                                                        <span class="text-[10px] md:text-xs font-semibold text-right min-w-[50px] md:min-w-[65px] tracking-wider"><?php echo number_format($precio_final, 2); ?></span> 
                                                        <span class="text-[7px] md:text-[9px] text-neutral-500 font-normal w-[18px] md:w-[22px] text-left">USD</span>
                                                    </div>
                                                    <div class="flex items-center justify-end w-full gap-1 md:gap-2 mt-1">
                                                        <span class="text-[8px] md:text-[10px] text-neutral-600 font-normal">$</span> 
                                                        <span class="text-[8px] md:text-[10px] text-neutral-500 text-right min-w-[50px] md:min-w-[65px] tracking-wider"><?php echo number_format($precio_final * $tasa_mxn, 2); ?></span> 
                                                        <span class="text-[7px] md:text-[9px] text-neutral-600 font-normal w-[18px] md:w-[22px] text-left">MXN</span>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="p-2 md:p-4 text-center">
                                                <span class="font-mono text-[9px] md:text-[11px] px-2 py-1 <?php echo $stock_final < 5 ? 'bg-red-950/30 text-red-400 border border-red-900/50 shadow-[0_0_10px_rgba(239,68,68,0.2)]' : 'text-neutral-400 border border-transparent'; ?>"><?php echo str_pad($stock_final, 3, '0', STR_PAD_LEFT); ?></span>
                                            </td>
                                            <td class="p-2 md:p-4">
                                                <div class="flex justify-center gap-3 md:gap-5">
                                                    <a href="?tab=inventario&toggle_vis=<?php echo $p['id']; ?>" class="text-neutral-600 <?php echo $is_visible ? 'hover:text-yellow-500' : 'hover:text-green-500'; ?> transition-colors p-1" title="<?php echo $is_visible ? 'Ocultar Hardware' : 'Mostrar Hardware'; ?>"><span class="material-symbols-outlined text-base md:text-lg"><?php echo $is_visible ? 'visibility_off' : 'visibility'; ?></span></a>
                                                    <a href="editar_producto.php?id=<?php echo $p['id']; ?>" class="text-neutral-600 hover:text-white transition-colors p-1" title="Editar"><span class="material-symbols-outlined text-base md:text-lg">edit</span></a>
                                                    <a href="eliminar_producto.php?id=<?php echo $p['id']; ?>" onclick="event.preventDefault(); showConfirm('¿PURGAR ESTE HARDWARE DEFINITIVAMENTE DE LA BASE DE DATOS?', this.href);" class="text-neutral-600 hover:text-red-500 transition-colors p-1" title="Eliminar"><span class="material-symbols-outlined text-base md:text-lg">delete</span></a>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; else: ?>
                                    <tr>
                                        <td colspan="5" class="p-10 md:p-16 text-center text-neutral-600 font-mono text-[9px] md:text-[10px] uppercase tracking-widest bg-transparent">
                                            <span class="material-symbols-outlined text-3xl md:text-4xl block mb-2 opacity-50">inventory_2</span> NO SE ENCONTRARON REGISTROS CON ESTE CRITERIO.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="tab-categorias" class="tab-content <?php echo $active_tab == 'categorias' ? '' : 'hidden'; ?> absolute inset-0 overflow-y-auto overflow-x-hidden p-4 md:p-8 bg-[#0a0a0a]/90 z-10">
                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 md:gap-12">
                        <div class="lg:col-span-1 bg-[#0f0f0f] border border-neutral-800 p-4 md:p-6 shadow-lg h-fit relative">
                            <h2 class="text-xs md:text-sm font-mono text-neutral-400 uppercase tracking-widest mb-4 md:mb-6 flex items-center gap-2"><span class="material-symbols-outlined text-[16px] md:text-[18px]">sell</span> INPUT_CATEGORÍA</h2>
                            <form action="" method="POST" class="space-y-4 md:space-y-6">
                                <div class="relative">
                                    <div class="flex justify-end mb-1 md:mb-2"><span id="catAddCounter" class="text-[8px] md:text-[9px] font-mono text-neutral-600">0/30</span></div>
                                    <input type="text" id="addCatInput" name="nombre_cat" placeholder="NOMBRE DE CLASIFICACIÓN" maxlength="30" oninput="updateCounter('addCatInput', 'catAddCounter', 30)" class="w-full bg-[#050505] border border-neutral-800 p-2 md:p-3 text-[10px] md:text-sm font-mono uppercase text-white outline-none focus:border-red-500 transition-colors placeholder-neutral-700 shadow-inner" required>
                                </div>
                                <button type="submit" name="add_cat" class="w-full border border-neutral-700 bg-white text-black py-2 md:py-3 text-[9px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white hover:border-red-600 transition-all shadow-md hover:shadow-[0_0_15px_rgba(239,68,68,0.5)]">Registrar_Datos</button>
                            </form>
                        </div>
                        <div class="lg:col-span-2">
                            <h2 class="text-xs md:text-sm font-mono text-neutral-400 uppercase tracking-widest mb-4 md:mb-6 border-b border-neutral-800 pb-3 md:pb-4 flex items-center gap-2"><span class="material-symbols-outlined text-[16px] md:text-[18px]">account_tree</span> DATABASE // CLASIFICACIONES</h2>
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 md:gap-4">
                                <?php mysqli_data_seek($categorias, 0); while ($c = mysqli_fetch_assoc($categorias)): ?>
                                    <div class="border border-neutral-800 bg-[#0f0f0f] px-4 md:px-5 py-3 md:py-4 flex justify-between items-center hover:border-red-500/50 hover:bg-[#121212] hover:shadow-[0_0_10px_rgba(239,68,68,0.1)] transition-all group shadow-sm stagger-print overflow-hidden gap-2 md:gap-3">
                                        <span class="text-[10px] md:text-xs font-mono uppercase text-neutral-300 group-hover:text-red-400 transition-colors truncate flex-1" title="<?php echo htmlspecialchars($c['nombre'], ENT_QUOTES, 'UTF-8'); ?>">> <?php echo htmlspecialchars($c['nombre'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <div class="flex items-center gap-1 md:gap-2 shrink-0">
                                            <button type="button" onclick="editarCategoria(<?php echo $c['id']; ?>, '<?php echo htmlspecialchars(addslashes($c['nombre']), ENT_QUOTES, 'UTF-8'); ?>')" class="text-neutral-600 hover:text-yellow-500 transition-transform hover:scale-110 flex items-center bg-black/50 p-1" title="Editar"><span class="material-symbols-outlined text-[14px] md:text-[16px]">edit</span></button>
                                            <a href="?del_cat=<?php echo $c['id']; ?>&tab=categorias" onclick="event.preventDefault(); showConfirm('¿ELIMINAR ESTA CLASIFICACIÓN DEL SISTEMA?', this.href);" class="text-neutral-600 hover:text-red-500 transition-transform hover:scale-110 flex items-center bg-black/50 p-1" title="Eliminar"><span class="material-symbols-outlined text-[14px] md:text-[16px]">close</span></a>
                                        </div>
                                    </div>
                                <?php endwhile; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div id="tab-usuarios" class="tab-content <?php echo $active_tab == 'usuarios' ? 'flex' : 'hidden'; ?> absolute inset-0 flex-col bg-[#0a0a0a]/90 z-10">
                    <div class="p-3 md:p-4 border-b border-neutral-800 bg-[#0f0f0f] shrink-0">
                        <form method="GET" action="admin_productos.php" class="flex flex-col sm:flex-row gap-2 md:gap-3">
                            <input type="hidden" name="tab" value="usuarios">
                            <div class="relative flex items-center border border-neutral-700 bg-black px-3 py-2 flex-1 focus-within:border-red-500 focus-within:ring-1 focus-within:ring-red-500/50 transition-all shadow-inner group/searchusr">
                                <span class="material-symbols-outlined text-sm transition-colors <?php echo !empty($search_usr) ? 'text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.8)]' : 'text-neutral-500 group-focus-within/searchusr:text-red-500'; ?>">search</span>
                                <span class="text-[8px] md:text-[10px] font-mono ml-2 hidden sm:flex items-center gap-1"><span class="text-green-500">root@sys</span><span class="text-neutral-400">:</span><span class="text-blue-400">~/usr</span><span class="text-neutral-400">$</span></span>
                                <input type="text" id="searchUsrInput" name="search_usr" value="<?php echo htmlspecialchars($search_usr, ENT_QUOTES, 'UTF-8'); ?>" placeholder=" BUSCAR USUARIO O ID..." autocomplete="off" class="bg-transparent border-none text-[8px] md:text-[10px] w-full font-mono uppercase tracking-widest outline-none ml-2 text-white placeholder-neutral-600 <?php echo !empty($search_usr) ? 'text-red-400 font-bold' : ''; ?>">
                                <div id="searchHistoryPanelUsr" class="absolute top-[100%] left-0 w-full mt-1 bg-[#050505] border border-red-900/50 shadow-[0_15px_40px_rgba(0,0,0,0.9),inset_0_0_15px_rgba(239,68,68,0.05)] z-[100] hidden flex-col bracket-box"></div>
                            </div>
                            <button type="submit" class="border border-neutral-700 hover:border-red-500 hover:text-red-500 hover:bg-red-950/20 text-neutral-400 px-6 md:px-8 py-2 transition-all flex items-center justify-center bg-black text-[9px] md:text-[10px] font-mono uppercase tracking-widest shadow-sm">Ejecutar_Búsqueda</button>
                        </form>
                    </div>

                    <div class="flex-1 overflow-y-auto overflow-x-auto p-0">
                        <table class="w-full text-left border-collapse min-w-[500px] md:min-w-[800px]">
                            <thead class="sticky top-0 bg-[#050505] z-10 shadow-[0_5px_10px_rgba(0,0,0,0.5)]">
                                <tr class="border-b border-neutral-800 bg-[#0f0f0f]/90 backdrop-blur-md">
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _IDENTIDAD ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _NIVEL_ACCESO ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap text-center">[ _CMD ]</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-900/50">
                                <?php if (mysqli_num_rows($usuarios) > 0):
                                    while ($u = mysqli_fetch_assoc($usuarios)): ?>
                                        <tr class="product-row stagger-print <?php echo ($u['id'] == 1) ? 'bg-red-950/5 hover:bg-red-950/10 border-l-2 border-red-600' : ''; ?>">
                                            <td class="p-3 md:p-5">
                                                <div class="flex items-center gap-3 md:gap-4">
                                                    <span class="text-[7px] md:text-[8px] font-mono text-neutral-700 mr-2 hidden md:block select-none">0x<?php echo strtoupper(dechex($u['id'] * 2048)); ?></span>
                                                    <div class="w-8 h-8 md:w-10 md:h-10 border <?php echo ($u['id'] == 1) ? 'border-red-500 text-red-500 shadow-[0_0_10px_rgba(239,68,68,0.3)]' : 'border-neutral-700 text-neutral-400'; ?> flex items-center justify-center font-mono text-xs md:text-sm bg-black shadow-inner overflow-hidden shrink-0">
                                                        <?php if (!empty($u['foto_perfil'])): ?>
                                                            <img src="<?php echo htmlspecialchars($u['foto_perfil'], ENT_QUOTES, 'UTF-8'); ?>?t=<?php echo time(); ?>" class="w-full h-full object-cover" alt="Avatar">
                                                        <?php else: ?>
                                                            <?php echo strtoupper(substr(htmlspecialchars($u['usuario'], ENT_QUOTES, 'UTF-8'), 0, 1) ?: 'U'); ?>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div>
                                                        <p class="font-bold uppercase tracking-wide text-xs md:text-sm text-neutral-200">> <?php echo htmlspecialchars($u['usuario'], ENT_QUOTES, 'UTF-8'); ?></p>
                                                        <p class="text-[8px] md:text-[9px] font-mono text-neutral-600 mt-0.5">UID: <?php echo str_pad($u['id'], 4, '0', STR_PAD_LEFT); ?></p>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="p-3 md:p-5">
                                                <span class="text-[9px] md:text-[10px] font-mono uppercase px-2 md:px-3 py-1 <?php echo $u['rol'] == 'admin' ? 'bg-red-950/30 text-red-400 border border-red-900/50 shadow-[0_0_10px_rgba(239,68,68,0.2)]' : 'bg-[#121212] text-neutral-400 border border-neutral-800'; ?>">
                                                    <span class="material-symbols-outlined text-[10px] align-middle mr-1"><?php echo $u['rol'] == 'admin' ? 'admin_panel_settings' : 'person'; ?></span>
                                                    <?php echo htmlspecialchars(!empty($u['rol']) ? $u['rol'] : 'user', ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="p-3 md:p-5">
                                                <div class="flex justify-center gap-2 md:gap-3 flex-wrap">
                                                    <?php if ($u['id'] != 1 && $u['id'] != $mi_id): ?>
                                                        <?php $target_rol = ($u['rol'] == 'admin') ? 'user' : 'admin'; ?>
                                                        <?php $cmd_text = ($u['rol'] == 'admin') ? 'Revocar Admin' : 'Otorgar Admin'; ?>
                                                        <button onclick="confirmarRol(<?php echo $u['id']; ?>, '<?php echo htmlspecialchars($target_rol, ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars(addslashes($u['usuario']), ENT_QUOTES, 'UTF-8'); ?>')" class="px-2 md:px-3 py-1 md:py-1.5 border border-neutral-700 text-neutral-400 text-[8px] md:text-[9px] font-mono uppercase hover:bg-white hover:text-black hover:border-white transition-all shadow-sm">[ <?php echo $cmd_text; ?> ]</button>
                                                        <a href="?tab=usuarios&del_user=<?php echo $u['id']; ?>" onclick="event.preventDefault(); showConfirm('¿PURGAR ESTE USUARIO DEFINITIVAMENTE DE LA RED?', this.href);" class="px-2 md:px-3 py-1 md:py-1.5 border border-red-900/50 text-red-500 text-[8px] md:text-[9px] font-mono uppercase hover:bg-red-600 hover:text-white hover:shadow-[0_0_15px_rgba(239,68,68,0.5)] transition-all shadow-sm">Purgar</a>
                                                    <?php else: ?>
                                                        <span class="text-[8px] md:text-[9px] font-mono text-neutral-600 uppercase tracking-widest border border-red-500/20 px-2 md:px-3 py-1 md:py-1.5 bg-red-500/5 flex items-center gap-1 cursor-not-allowed"><span class="material-symbols-outlined text-[10px] md:text-[12px]">lock</span> <span class="hidden sm:inline"><?php echo ($u['id'] == 1) ? 'ROOT PROTEGIDO' : 'SESIÓN ACTUAL'; ?></span><span class="sm:hidden">PROTEGIDO</span></span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endwhile; else: ?>
                                    <tr>
                                        <td colspan="3" class="p-10 md:p-16 text-center text-neutral-600 font-mono text-[9px] md:text-[10px] uppercase tracking-widest bg-transparent">
                                            <span class="material-symbols-outlined text-3xl md:text-4xl block mb-2 opacity-50">group_off</span> NO SE ENCONTRARON USUARIOS EN LA RED.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="tab-pedidos" class="tab-content <?php echo $active_tab == 'pedidos' ? 'flex' : 'hidden'; ?> absolute inset-0 flex-col bg-[#0a0a0a]/90 z-10">
                    <div class="p-3 md:p-4 border-b border-neutral-800 bg-[#0f0f0f] shrink-0">
                        <form method="GET" action="admin_productos.php" class="flex flex-col sm:flex-row gap-3 items-center justify-between w-full">
                            <input type="hidden" name="tab" value="pedidos">
                            
                            <div class="flex items-center gap-2 md:gap-3 shrink-0 mb-2 sm:mb-0 w-full sm:w-auto justify-center sm:justify-start">
                                <span class="material-symbols-outlined text-yellow-500 text-xl md:text-2xl drop-shadow-[0_0_5px_rgba(234,179,8,0.5)]">receipt_long</span>
                                <span class="text-[10px] md:text-xs font-mono uppercase text-yellow-500 tracking-widest font-bold">DATABASE // PEDIDOS</span>
                            </div>
                            
                            <div class="flex flex-col sm:flex-row gap-2 md:gap-3 w-full flex-1 justify-end">
                                <div class="relative flex items-center border border-neutral-700 bg-black px-3 py-2 flex-1 w-full focus-within:border-yellow-500 focus-within:ring-1 focus-within:ring-yellow-500/50 transition-all shadow-inner group/searchped">
                                    <span class="material-symbols-outlined text-sm transition-colors <?php echo !empty($search_ped) ? 'text-yellow-500 drop-shadow-[0_0_8px_rgba(234,179,8,0.8)]' : 'text-neutral-500 group-focus-within/searchped:text-yellow-500'; ?>">search</span>
                                    <span class="text-[8px] md:text-[10px] font-mono ml-2 hidden sm:flex items-center gap-1"><span class="text-yellow-500">root@sys</span><span class="text-neutral-400">:</span><span class="text-blue-400">~/ord</span><span class="text-neutral-400">$</span></span>
                                    <input type="text" id="searchPedInput" name="search_ped" value="<?php echo htmlspecialchars($search_ped, ENT_QUOTES, 'UTF-8'); ?>" placeholder="BUSCAR SEQ-ID, CLIENTE..." autocomplete="off" class="bg-transparent border-none text-[8px] md:text-[10px] w-full font-mono uppercase tracking-widest outline-none ml-2 text-white placeholder-neutral-600 <?php echo !empty($search_ped) ? 'text-yellow-400 font-bold' : ''; ?>">
                                    <div id="searchHistoryPanelPed" class="absolute top-[100%] left-0 w-full mt-1 bg-[#050505] border border-yellow-900/50 shadow-[0_15px_40px_rgba(0,0,0,0.9),inset_0_0_15px_rgba(234,179,8,0.05)] z-[100] hidden flex-col bracket-box-yellow"></div>
                                </div>
                                <div class="flex gap-2 md:gap-3">
                                    <button type="submit" class="border border-neutral-700 hover:border-yellow-500 hover:text-yellow-500 hover:bg-yellow-950/20 text-neutral-400 px-3 md:px-4 py-2 transition-all flex items-center justify-center bg-black shadow-sm" title="Ejecutar_Búsqueda"><span class="material-symbols-outlined text-sm">filter_list</span></button>
                                    <button type="button" onclick="toggleViewModePedidos()" id="viewToggleBtnPedidos" class="border border-neutral-700 hover:border-yellow-500 hover:text-yellow-500 hover:bg-yellow-950/20 text-neutral-400 px-3 md:px-4 py-2 transition-all flex items-center justify-center bg-black shadow-sm" title="Alternar Vista Visual"><span class="material-symbols-outlined text-sm" id="viewIconPedidos">grid_view</span></button>
                                </div>
                            </div>
                        </form>
                    </div>

                    <div class="flex-1 overflow-y-auto overflow-x-auto p-0" id="pedidosTableContainer">
                        <table class="w-full text-left border-collapse min-w-[500px] md:min-w-[800px]">
                            <thead class="sticky top-0 bg-[#050505] z-10 shadow-[0_5px_10px_rgba(0,0,0,0.5)]">
                                <tr class="border-b border-neutral-800 bg-[#0f0f0f]/90 backdrop-blur-md">
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _PEDIDO_ID ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _CLIENTE ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _TOTAL ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _ESTADO ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap text-center">[ _CMD ]</th>
                                </tr>
                            </thead>
                            
                            <?php if (mysqli_num_rows($pedidos) > 0):
                                while ($p = mysqli_fetch_assoc($pedidos)): 
                                    $detalles_arr = !empty($p['detalles']) ? json_decode($p['detalles'], true) : [];
                                    
                                    $hash_id = strtoupper(substr(hash('crc32', $p['id'] . 'VTEC'), 0, 8));
                                    $formatted_id = substr($hash_id, 0, 4) . '-' . substr($hash_id, 4, 4);
                            ?>
                                <tbody class="border-b border-neutral-900/80 hover:bg-[#0a0a0a] transition-colors group <?php echo $p['estado'] == 'entregado' ? 'opacity-60 hover:opacity-100 border-l-green-600' : 'border-l-yellow-600'; ?>">
                                    <tr class="stagger-print">
                                        <td class="p-3 md:p-5">
                                            <p class="font-bold uppercase tracking-wide text-xs md:text-sm text-neutral-200">> SEQ-<?php echo $formatted_id; ?></p>
                                            <p class="text-[8px] md:text-[9px] font-mono text-neutral-600 mt-0.5"><?php echo $p['fecha']; ?></p>
                                        </td>
                                        <td class="p-3 md:p-5 font-mono text-neutral-300 text-[10px] md:text-base" data-label="CLIENTE:">> <?php echo htmlspecialchars($p['usuario'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td class="p-3 md:p-5 font-mono text-[10px] md:text-base" data-label="TOTAL:">
                                            <span class="text-red-500 font-bold block">$<?php echo number_format($p['total'], 2); ?> <span class="text-[8px] md:text-[9px] text-neutral-500 font-normal">USD</span></span>
                                            <span class="text-[8px] md:text-[9px] text-neutral-500 block mt-0.5">$<?php echo number_format($p['total'] * $tasa_mxn, 2); ?> MXN</span>
                                        </td>
                                        <td class="p-3 md:p-5" data-label="ESTADO:">
                                            <span class="text-[8px] md:text-[10px] font-mono uppercase px-2 md:px-3 py-1 <?php echo $p['estado'] == 'entregado' ? 'bg-green-950/30 text-green-400 border border-green-900/50 shadow-[0_0_10px_rgba(34,197,94,0.2)]' : 'bg-yellow-950/30 text-yellow-400 border border-yellow-900/50 shadow-[0_0_10px_rgba(234,179,8,0.2)] animate-pulse'; ?>">
                                                <?php echo htmlspecialchars($p['estado'], ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                        </td>
                                        <td class="p-3 md:p-5 text-center" data-label="ACCIÓN:">
                                            <div class="flex items-center justify-center gap-2 w-full flex-wrap">
                                                <a href="?tab=pedidos&toggle_pedido=<?php echo $p['id']; ?>" class="px-2 md:px-3 py-1 md:py-1.5 border <?php echo $p['estado'] == 'entregado' ? 'border-yellow-700 text-yellow-500 hover:bg-yellow-500' : 'border-green-700 text-green-500 hover:bg-green-500'; ?> text-[8px] md:text-[9px] font-mono uppercase hover:text-black transition-all shadow-sm whitespace-nowrap inline-block">
                                                    [ Marcar como <?php echo $p['estado'] == 'entregado' ? 'Pendiente' : 'Entregado'; ?> ]
                                                </a>
                                                <a href="factura.php?id=<?php echo $p['id']; ?>" target="_blank" class="px-2 md:px-3 py-1 md:py-1.5 border border-red-700 text-red-500 hover:bg-red-500 hover:text-white text-[8px] md:text-[9px] font-mono uppercase transition-all shadow-sm whitespace-nowrap inline-block" title="Generar Factura PDF">
                                                    <span class="material-symbols-outlined text-[10px] align-middle mr-0.5 md:mr-1">picture_as_pdf</span>
                                                    [ PDF ]
                                                </a>
                                            </div>
                                        </td>
                                    </tr>
                                    
                                    <?php if(!empty($detalles_arr) && is_array($detalles_arr)): ?>
                                    <tr class="stagger-print">
                                        <td colspan="5" class="px-3 md:px-5 pb-3 md:pb-5 pt-0">
                                            <div class="border border-neutral-900 bg-[#050505] p-3 md:p-4 shadow-inner w-full flex flex-col h-full">
                                                
                                                <?php if (!empty($p['direccion']) || !empty($p['telefono'])): ?>
                                                <div class="mb-3 md:mb-4 pb-2 md:pb-3 border-b border-yellow-900/20 w-full">
                                                    <span class="text-[7px] md:text-[8px] font-mono uppercase text-yellow-600/80 tracking-widest mb-2 block">> REQ_LOCALIZACIÓN // DATOS DE ENTREGA</span>
                                                    <div class="flex flex-col sm:flex-row gap-2 sm:gap-6 text-[8px] md:text-[9px] font-mono items-start">
                                                        <div class="flex-1 min-w-0 break-words w-full">
                                                            <p class="text-neutral-500 leading-relaxed">DIR: <span class="text-neutral-300"><?php echo htmlspecialchars($p['direccion'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                                                            <p class="text-neutral-500 mt-1">C.P: <span class="text-neutral-300"><?php echo htmlspecialchars($p['cp'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                                                        </div>
                                                        <div class="flex-1 min-w-0 break-words w-full">
                                                            <p class="text-neutral-500 leading-relaxed">TEL: <span class="text-neutral-300"><?php echo htmlspecialchars($p['telefono'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                                                            <p class="text-neutral-500 mt-1 leading-relaxed">REF: <span class="text-neutral-300"><?php echo htmlspecialchars($p['referencia'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></span></p>
                                                        </div>
                                                    </div>
                                                </div>
                                                <?php endif; ?>
                                                
                                                <span class="text-[7px] md:text-[8px] font-mono uppercase text-yellow-600/80 tracking-widest mb-2 md:mb-3 block">> PAYLOAD_DATA // ARTÍCULOS SOLICITADOS</span>
                                                <div class="payload-grid w-full">
                                                    <?php foreach($detalles_arr as $d_item): 
                                                        if(!is_array($d_item)) continue;
                                                        $img = htmlspecialchars($d_item['imagen'] ?? '', ENT_QUOTES, 'UTF-8');
                                                        $nom = htmlspecialchars($d_item['nombre'] ?? 'Desconocido', ENT_QUOTES, 'UTF-8');
                                                        $can = (int)($d_item['cantidad'] ?? 1);
                                                        $pre = (float)($d_item['precio'] ?? 0);
                                                        $talla = htmlspecialchars($d_item['talla'] ?? '', ENT_QUOTES, 'UTF-8');
                                                        $color = htmlspecialchars($d_item['color'] ?? '', ENT_QUOTES, 'UTF-8');
                                                    ?>
                                                        <div class="payload-item bg-[#0a0a0a] border border-neutral-800 hover:border-yellow-500/50 transition-colors">
                                                            <div class="shrink-0">
                                                                <img src="<?php echo $img; ?>" onerror="this.style.display='none'">
                                                            </div>
                                                            <div class="min-w-0">
                                                                <p class="text-[8px] md:text-[9px] font-mono text-neutral-200 font-bold truncate uppercase" title="<?php echo $nom; ?>"><?php echo $nom; ?></p>
                                                                <p class="text-[7px] md:text-[8px] font-mono text-neutral-500 mt-0.5">CANT: <span class="text-white"><?php echo $can; ?></span> <span class="opacity-50 mx-1">|</span> $<?php echo number_format($pre, 2); ?> USD</p>
                                                                <?php if((!empty($talla) && $talla!=='N/A') || (!empty($color) && $color!=='N/A')): ?>
                                                                    <div class="flex items-center gap-2 mt-1">
                                                                        <?php if(!empty($talla) && $talla!=='N/A'): ?>
                                                                            <span class="text-[6px] md:text-[7px] font-mono text-neutral-600 uppercase border border-neutral-800 bg-[#111] px-1">T: <?php echo $talla; ?></span>
                                                                        <?php endif; ?>
                                                                        
                                                                        <?php if(!empty($color) && $color!=='N/A'): ?>
                                                                            <span class="flex items-center gap-1 text-[6px] md:text-[7px] font-mono text-neutral-600 uppercase">
                                                                                C: <span class="inline-block w-2 h-2 md:w-2.5 md:h-2.5 rounded-full border border-neutral-500 shadow-sm" style="background-color: <?php echo $color; ?>;" title="<?php echo $color; ?>"></span>
                                                                            </span>
                                                                        <?php endif; ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                </tbody>
                            <?php endwhile; else: ?>
                                <tbody>
                                    <tr>
                                        <td colspan="5" class="p-10 md:p-16 text-center text-neutral-600 font-mono text-[9px] md:text-[10px] uppercase tracking-widest bg-transparent">
                                            <span class="material-symbols-outlined text-3xl md:text-4xl block mb-2 opacity-50">shopping_cart_off</span> SIN PEDIDOS REGISTRADOS.
                                        </td>
                                    </tr>
                                </tbody>
                            <?php endif; ?>
                        </table>
                    </div>
                </div>

                <div id="tab-logs" class="tab-content <?php echo $active_tab == 'logs' ? 'flex' : 'hidden'; ?> absolute inset-0 flex-col bg-[#0a0a0a]/90 z-10">
                    <div class="p-3 md:p-4 border-b border-neutral-800 shrink-0 bg-transparent relative z-50">
                        <form method="GET" action="admin_productos.php" class="flex flex-col sm:flex-row gap-3">
                            <input type="hidden" name="tab" value="logs">
                            <div class="relative flex items-center border border-neutral-700 bg-black px-3 py-2 flex-1 focus-within:border-blue-500 focus-within:ring-1 focus-within:ring-blue-500/50 transition-all shadow-inner group/searchlog">
                                <span class="material-symbols-outlined text-sm text-neutral-500 group-focus-within/searchlog:text-blue-500">search</span>
                                <span class="text-[8px] md:text-[10px] font-mono ml-2 hidden sm:flex items-center gap-1"><span class="text-blue-500">root@sys</span><span class="text-neutral-400">:</span><span class="text-yellow-400">~/logs</span><span class="text-neutral-400">$</span></span>
                                <input type="text" name="search_log" value="<?php echo htmlspecialchars($search_log, ENT_QUOTES, 'UTF-8'); ?>" placeholder="AUDITAR OPERADOR, ACCION, DESCRIPCION..." autocomplete="off" class="bg-transparent border-none text-[8px] md:text-[10px] w-full font-mono uppercase tracking-widest outline-none ml-2 text-white placeholder-neutral-600">
                            </div>
                            <div class="flex gap-2 md:gap-3 w-full sm:w-auto">
                                <div class="relative flex-1 sm:flex-none flex items-center border border-neutral-700 bg-black px-2 md:px-3 py-0 hover:border-blue-500 transition-colors shadow-inner z-50 cursor-pointer" id="filterLogWrapper" onclick="toggleLogFilterDropdown()">
                                    <span class="material-symbols-outlined text-sm text-neutral-500 mr-1 md:mr-2">filter_alt</span>
                                    <input type="hidden" name="filter_log" id="filterLogInput" value="<?php echo htmlspecialchars($filter_log, ENT_QUOTES, 'UTF-8'); ?>">
                                    <div class="bg-transparent border-none text-[8px] md:text-[10px] font-mono uppercase tracking-widest text-white outline-none w-full py-2 flex items-center justify-between min-w-[90px] sm:min-w-[130px]">
                                        <span id="filterLogLabel" class="truncate max-w-[80px] md:max-w-none">
                                            <?php echo empty($filter_log) ? 'TODAS LAS ACCIONES' : htmlspecialchars($filter_log, ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                        <span class="material-symbols-outlined text-[12px] md:text-[14px] text-neutral-600 transition-transform duration-300 ml-1 md:ml-2" id="filterLogArrow">arrow_drop_down</span>
                                    </div>
                                    <div id="filterLogDropdown" class="absolute left-0 top-full mt-1 bg-[#050505] border border-neutral-800 shadow-[0_15px_40px_rgba(59,130,246,0.2)] z-[100] hidden flex-col w-full min-w-[130px] sm:min-w-[180px] max-h-52 overflow-y-auto overflow-x-hidden no-scrollbar bracket-box-blue">
                                        <div onclick="event.stopPropagation(); selectLogFilter('', 'TODAS LAS ACCIONES')" class="px-3 md:px-4 py-2.5 md:py-3 text-[8px] md:text-[10px] font-mono text-neutral-400 hover:text-white hover:bg-blue-600/10 hover:border-l-2 hover:border-blue-500 transition-all cursor-pointer border-b border-neutral-900/50 uppercase tracking-widest whitespace-nowrap flex items-center gap-2">
                                            TODAS LAS ACCIONES
                                        </div>
                                        <?php if($res_acciones): while($row_acc = mysqli_fetch_assoc($res_acciones)): ?>
                                            <div onclick="event.stopPropagation(); selectLogFilter('<?php echo htmlspecialchars($row_acc['accion'], ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars($row_acc['accion'], ENT_QUOTES, 'UTF-8'); ?>')" class="px-3 md:px-4 py-2.5 md:py-3 text-[8px] md:text-[10px] font-mono text-neutral-400 hover:text-white hover:bg-blue-600/10 hover:border-l-2 hover:border-blue-500 transition-all cursor-pointer border-b border-neutral-900/50 uppercase tracking-widest whitespace-nowrap flex items-center gap-2">
                                                <?php echo htmlspecialchars($row_acc['accion'], ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                        <?php endwhile; endif; ?>
                                    </div>
                                </div>
                                <button type="submit" class="border border-neutral-700 hover:border-blue-500 hover:text-blue-500 hover:bg-blue-950/20 text-neutral-400 px-6 md:px-8 py-2 transition-all flex items-center justify-center bg-black text-[9px] md:text-[10px] font-mono uppercase tracking-widest shadow-sm">Auditar_Sistema</button>
                            </div>
                        </form>
                    </div>

                    <div class="flex-1 overflow-y-auto overflow-x-auto p-0">
                        <table class="w-full text-left border-collapse min-w-[600px] md:min-w-[800px]">
                            <thead class="sticky top-0 bg-[#050505] z-10 shadow-[0_5px_10px_rgba(0,0,0,0.5)]">
                                <tr class="border-b border-neutral-800 bg-[#0f0f0f]/90 backdrop-blur-md">
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _FECHA_Y_TIMESTAMP ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _OPERADOR_RESPONSABLE ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest whitespace-nowrap">[ _EVENTO_ACCION ]</th>
                                    <th class="p-3 md:p-5 font-semibold text-[8px] md:text-[10px] font-mono text-neutral-400 uppercase tracking-widest text-left">[ _DETALLES_OPERACIONALES ]</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-neutral-900/50">
                                <?php if (mysqli_num_rows($logs_sistema) > 0):
                                    while ($l = mysqli_fetch_assoc($logs_sistema)): 
                                        $accion_log = strtoupper($l['accion']);
                                        $bg_color = 'bg-neutral-900';
                                        $text_color = 'text-blue-400';
                                        $border_color = 'border-neutral-800';
                                        $shadow_color = 'shadow-[0_0_5px_rgba(59,130,246,0.1)]';

                                        if (strpos($accion_log, 'CREAR') !== false || strpos($accion_log, 'NUEVA') !== false) {
                                            $text_color = 'text-green-400';
                                            $shadow_color = 'shadow-[0_0_5px_rgba(34,197,94,0.1)]';
                                        } elseif (strpos($accion_log, 'EDITAR') !== false || strpos($accion_log, 'MODIFICAR') !== false || strpos($accion_log, 'ESTADO') !== false || strpos($accion_log, 'VISIBILIDAD') !== false || strpos($accion_log, 'STOCK') !== false) {
                                            $text_color = 'text-yellow-400';
                                            $shadow_color = 'shadow-[0_0_5px_rgba(234,179,8,0.1)]';
                                        } elseif (strpos($accion_log, 'ELIMINAR') !== false || strpos($accion_log, 'BORRAR') !== false || strpos($accion_log, 'PURGAR') !== false || strpos($accion_log, 'FALLO') !== false || strpos($accion_log, 'VIOLACION') !== false) {
                                            $text_color = 'text-red-400';
                                            $shadow_color = 'shadow-[0_0_5px_rgba(239,68,68,0.1)]';
                                        } elseif (strpos($accion_log, 'RESPALDO') !== false) {
                                            $text_color = 'text-purple-400';
                                            $shadow_color = 'shadow-[0_0_5px_rgba(168,85,247,0.1)]';
                                        }
                                    ?>
                                        <tr class="product-row stagger-print text-[10px] md:text-xs">
                                            <td class="p-3 md:p-5 font-mono text-neutral-500 whitespace-nowrap">> <?php echo $l['fecha']; ?></td>
                                            <td class="p-3 md:p-5 font-bold uppercase text-neutral-300"><?php echo htmlspecialchars($l['usuario'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td class="p-3 md:p-5 whitespace-nowrap">
                                                <span class="font-mono text-[8px] md:text-[10px] uppercase px-2 py-0.5 <?php echo "$bg_color $border_color $text_color $shadow_color"; ?>">
                                                    <?php echo htmlspecialchars($l['accion'], ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="p-3 md:p-5 font-mono text-neutral-400 text-left leading-relaxed select-all"><?php echo htmlspecialchars($l['detalles'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        </tr>
                                    <?php endwhile; else: ?>
                                    <tr>
                                        <td colspan="4" class="p-10 md:p-16 text-center text-neutral-600 font-mono text-[9px] md:text-[10px] uppercase tracking-widest bg-transparent">
                                            <span class="material-symbols-outlined text-3xl md:text-4xl block mb-2 opacity-50">gavel</span> HISTORIAL LIMPIO. NINGÚN COMANDO REGISTRADO BAJO ESTE CRITERIO.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div id="tab-metrics" class="tab-content <?php echo $active_tab == 'metrics' ? 'flex' : 'hidden'; ?> flex-col absolute inset-0 overflow-y-auto overflow-x-hidden p-4 md:p-8 bg-[#0a0a0a]/90 z-10">
                    
                    <div class="border-b border-neutral-800 pb-2 mb-6 flex justify-between items-center w-full">
                        <div class="flex items-center gap-3">
                            <span class="material-symbols-outlined text-red-500 drop-shadow-[0_0_8px_rgba(239,68,68,0.8)]">monitoring</span>
                            <span class="text-[10px] md:text-xs font-mono uppercase text-red-500 tracking-widest font-bold">[ 0x00E5 ] SYSTEM // SALES_ANALYTICS</span>
                        </div>
                        <span class="text-[7px] md:text-[9px] font-mono text-neutral-500 border border-neutral-800 px-2 py-1 bg-black">DATA_STREAM: SECURE</span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
                        <div class="bg-[#0f0f0f] border border-neutral-800 p-5 bracket-box shadow-sm group hover:border-green-500/50 transition-colors">
                            <div class="flex justify-between items-start mb-2">
                                <p class="text-[9px] md:text-[10px] font-mono text-neutral-500 uppercase tracking-widest group-hover:text-green-500 transition-colors">TOTAL_REVENUE</p>
                                <span class="material-symbols-outlined text-green-500 text-lg opacity-50 group-hover:opacity-100 transition-opacity">account_balance</span>
                            </div>
                            <p class="text-2xl md:text-3xl font-black font-mono text-white tracking-tighter">$<?php echo number_format($total_revenue, 2); ?> <span class="text-xs font-normal text-neutral-600">USD</span></p>
                            <p class="text-[8px] font-mono text-neutral-600 mt-2">> Ventas brutas liquidadas</p>
                        </div>
                        
                        <div class="bg-[#0f0f0f] border border-neutral-800 p-5 bracket-box-blue shadow-sm group hover:border-blue-500/50 transition-colors">
                            <div class="flex justify-between items-start mb-2">
                                <p class="text-[9px] md:text-[10px] font-mono text-neutral-500 uppercase tracking-widest group-hover:text-blue-500 transition-colors">TOTAL_ORDERS</p>
                                <span class="material-symbols-outlined text-blue-500 text-lg opacity-50 group-hover:opacity-100 transition-opacity">local_shipping</span>
                            </div>
                            <p class="text-2xl md:text-3xl font-black font-mono text-white tracking-tighter"><?php echo str_pad($total_orders, 3, '0', STR_PAD_LEFT); ?> <span class="text-xs font-normal text-neutral-600">UNITS</span></p>
                            <p class="text-[8px] font-mono text-neutral-600 mt-2">> Despachos finalizados</p>
                        </div>

                        <div class="bg-[#0f0f0f] border border-neutral-800 p-5 bracket-box-yellow shadow-sm group hover:border-yellow-500/50 transition-colors">
                            <div class="flex justify-between items-start mb-2">
                                <p class="text-[9px] md:text-[10px] font-mono text-neutral-500 uppercase tracking-widest group-hover:text-yellow-500 transition-colors">AVG_ORDER_VALUE</p>
                                <span class="material-symbols-outlined text-yellow-500 text-lg opacity-50 group-hover:opacity-100 transition-opacity">stacked_line_chart</span>
                            </div>
                            <p class="text-2xl md:text-3xl font-black font-mono text-white tracking-tighter">$<?php echo number_format($aov, 2); ?> <span class="text-xs font-normal text-neutral-600">USD</span></p>
                            <p class="text-[8px] font-mono text-neutral-600 mt-2">> Ticket promedio por cliente</p>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                        <div class="lg:col-span-2 bg-[#0f0f0f] border border-neutral-800 p-4 md:p-6 shadow-sm">
                            <p class="text-[9px] md:text-[10px] font-mono text-neutral-500 uppercase tracking-widest mb-6 border-b border-neutral-800 pb-2">> TIMELINE // ÚLTIMOS_MOVIMIENTOS</p>
                            <div class="relative w-full h-[250px] md:h-[300px]">
                                <?php if($total_orders > 0): ?>
                                    <canvas id="salesChart"></canvas>
                                <?php else: ?>
                                    <div class="absolute inset-0 flex flex-col items-center justify-center text-neutral-700">
                                        <span class="material-symbols-outlined text-4xl mb-2">show_chart</span>
                                        <p class="text-[10px] font-mono tracking-widest uppercase">DATOS INSUFICIENTES PARA RENDERIZAR</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="bg-[#0f0f0f] border border-neutral-800 p-4 md:p-6 shadow-sm flex flex-col">
                            <p class="text-[9px] md:text-[10px] font-mono text-neutral-500 uppercase tracking-widest mb-6 border-b border-neutral-800 pb-2">> RANKING // TOP_SELLERS</p>
                            
                            <div class="flex-1 space-y-4 overflow-y-auto no-scrollbar">
                                <?php if(!empty($top_productos)): ?>
                                    <?php 
                                    $max_vendido = max($top_productos);
                                    $rank = 1;
                                    foreach($top_productos as $nombre_prod => $cantidad): 
                                        $porcentaje = ($max_vendido > 0) ? ($cantidad / $max_vendido) * 100 : 0;
                                    ?>
                                        <div class="group cursor-default">
                                            <div class="flex justify-between items-end mb-1">
                                                <div class="flex items-center gap-2 overflow-hidden pr-2">
                                                    <span class="text-[8px] font-mono bg-neutral-900 text-neutral-500 px-1 border border-neutral-800">#0<?php echo $rank; ?></span>
                                                    <span class="text-[9px] md:text-[10px] font-mono text-neutral-300 truncate uppercase group-hover:text-white transition-colors" title="<?php echo $nombre_prod; ?>"><?php echo $nombre_prod; ?></span>
                                                </div>
                                                <span class="text-[10px] font-bold font-mono text-white shrink-0"><?php echo $cantidad; ?></span>
                                            </div>
                                            <div class="w-full bg-black border border-neutral-800 h-1.5 overflow-hidden">
                                                <div class="bg-red-500 h-full shadow-[0_0_10px_rgba(239,68,68,0.8)] transition-all duration-1000 ease-out" style="width: 0%;" data-target-width="<?php echo $porcentaje; ?>%"></div>
                                            </div>
                                        </div>
                                    <?php $rank++; endforeach; ?>
                                <?php else: ?>
                                    <div class="flex flex-col items-center justify-center h-full text-neutral-700 mt-10">
                                        <span class="material-symbols-outlined text-3xl mb-2">production_quantity_limits</span>
                                        <p class="text-[9px] font-mono tracking-widest uppercase text-center">EL INVENTARIO AÚN<br>NO REPORTA SALIDAS</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                </div>

            </div>
        </div>
    </div>
    
    <div id="backupModal" class="custom-modal" onclick="closeBackupModal()">
        <div class="cmd-terminal bracket-box-blue p-0 max-w-md w-[90%] sm:w-full relative border border-blue-500 shadow-[0_0_30px_rgba(59,130,246,0.3)] bg-black/95" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-blue-900/50 bg-blue-950/20">
                <div class="cmd-dot bg-blue-500 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-blue-500 tracking-widest ml-2">SYS_SEC // ROOT_AUTH_REQUIRED</span>
            </div>
            <div class="p-6 md:p-8">
                <div class="flex items-center gap-3 md:gap-4 mb-4 md:mb-6"><span class="material-symbols-outlined text-blue-500 text-2xl md:text-3xl">admin_panel_settings</span><h3 class="text-blue-500 font-black uppercase tracking-widest text-base md:text-lg">[ AUTENTICACIÓN ROOT ]</h3></div>
                <form method="POST" action="admin_productos.php">
                    <input type="hidden" name="do_backup" value="true">
                    <div class="space-y-3 md:space-y-4">
                        <label class="text-[8px] md:text-[10px] font-mono uppercase text-neutral-500 tracking-widest block">> INGRESE CONTRASEÑA DEL ADMIN:</label>
                        <input type="password" name="root_password" id="rootPassInput" class="w-full bg-[#050505] border border-neutral-700 p-2.5 md:p-3 text-xs md:text-sm font-mono text-white outline-none focus:border-blue-500 transition-colors shadow-inner" required>
                    </div>
                    <div class="flex justify-end gap-3 md:gap-4 mt-6 md:mt-8">
                        <button type="button" onclick="closeBackupModal()" class="text-neutral-500 hover:text-white px-3 md:px-4 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest transition-all">[ ABORTAR ]</button>
                        <button type="submit" class="border border-blue-500 bg-blue-600/10 text-blue-500 px-4 md:px-6 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-blue-500 hover:text-black transition-all shadow-sm">[ AUTORIZAR_DUMP ]</button>
                    </div>
                </form>
            </div>
            <div class="bg-blue-500 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <div id="editCatModal" class="custom-modal" onclick="closeEditCatModal()">
        <div class="cmd-terminal bracket-box-yellow p-0 max-w-md w-[90%] sm:w-full relative border border-yellow-500 shadow-[0_0_30px_rgba(234,179,8,0.3)] bg-black/95" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-yellow-900/50 bg-yellow-950/20">
                <div class="cmd-dot bg-yellow-500 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-yellow-500 tracking-widest ml-2">SYS_UPDATE // EDIT_CATEGORY</span>
            </div>
            <div class="p-6 md:p-8">
                <div class="flex items-center gap-3 md:gap-4 mb-4 md:mb-6"><span class="material-symbols-outlined text-yellow-500 text-2xl md:text-3xl">edit_note</span><h3 class="text-yellow-500 font-black uppercase tracking-widest text-base md:text-lg">[ RENAME_CLASS ]</h3></div>
                <div class="space-y-3 md:space-y-4">
                    <div class="flex justify-between items-end"><label class="text-[8px] md:text-[10px] font-mono uppercase text-neutral-500 tracking-widest">> NUEVO_NOMBRE:</label><span id="catEditCounter" class="text-[8px] md:text-[9px] font-mono text-neutral-600">0/30</span></div>
                    <input type="text" id="newCatNameInput" maxlength="30" oninput="updateCounter('newCatNameInput', 'catEditCounter', 30)" class="w-full bg-[#050505] border border-neutral-700 p-2.5 md:p-3 text-xs md:text-sm font-mono uppercase text-white outline-none focus:border-yellow-500 transition-colors shadow-inner" onkeypress="if(event.key === 'Enter') submitEditCat()">
                </div>
                <div class="flex justify-end gap-3 md:gap-4 mt-6 md:mt-8">
                    <button type="button" onclick="closeEditCatModal()" class="text-neutral-500 hover:text-white px-3 md:px-4 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest transition-all">[ ABORTAR ]</button>
                    <button type="button" onclick="submitEditCat()" class="border border-yellow-500 bg-yellow-600/10 text-yellow-500 px-4 md:px-6 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-yellow-500 hover:text-black transition-all shadow-sm">[ EJECUTAR ]</button>
                </div>
            </div>
            <div class="bg-yellow-500 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <div id="confirmModal" class="custom-modal" onclick="closeConfirm()">
        <div class="cmd-terminal bracket-box-yellow p-0 max-w-lg w-[90%] sm:w-full relative border border-yellow-500 shadow-[0_0_30px_rgba(234,179,8,0.3)] bg-black/95 keep-dark-cmd" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-yellow-900/50 bg-yellow-950/20">
                <div class="cmd-dot bg-yellow-500 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-yellow-500 tracking-widest ml-2">SYS_WARN // CONFIRMATION</span>
            </div>
            <div class="p-6 md:p-8">
                <div class="flex items-center gap-3 md:gap-4 mb-3 md:mb-4"><span class="material-symbols-outlined text-yellow-500 text-2xl md:text-3xl">warning</span><h3 class="text-yellow-500 font-black uppercase tracking-widest text-base md:text-lg">[ ACCIÓN REQUERIDA ]</h3></div>
                <p id="confirmMessage" class="text-[10px] md:text-xs font-mono text-neutral-300 leading-relaxed mb-5 md:mb-6"></p>
                <div class="flex justify-end gap-3 md:gap-4 mt-6 md:mt-8">
                    <button type="button" onclick="closeConfirm()" class="text-neutral-500 hover:text-white px-3 md:px-4 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest transition-all">[ CANCELAR ]</button>
                    <a href="#" id="confirmActionBtn" class="border border-yellow-500 bg-yellow-600/10 text-yellow-500 px-4 md:px-6 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-yellow-500 hover:text-black transition-all shadow-sm text-center">[ EJECUTAR ]</a>
                </div>
            </div>
            <div class="bg-yellow-500 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <div id="sysAlertModal" class="custom-modal" onclick="closeSysAlert()">
        <div class="cmd-terminal bracket-box p-0 max-w-lg w-[90%] sm:w-full relative border border-red-500 shadow-[0_0_30px_rgba(239,68,68,0.3)] bg-black/95 keep-dark-cmd" onclick="event.stopPropagation()">
            <div class="cmd-header shrink-0 border-b border-red-900/50 bg-red-950/20">
                <div class="cmd-dot bg-red-600 animate-pulse"></div>
                <span class="text-[8px] font-mono uppercase text-red-400 tracking-widest ml-2">SYS_ERROR // HALT</span>
            </div>
            <div class="p-6 md:p-8">
                <div class="flex items-center gap-3 md:gap-4 mb-3 md:mb-4"><span class="material-symbols-outlined text-red-500 text-2xl md:text-3xl">error</span><h3 class="text-red-500 font-black uppercase tracking-widest text-base md:text-lg">[ OPERACIÓN ABORTADA ]</h3></div>
                <p id="sysAlertMessage" class="text-[10px] md:text-xs font-mono text-neutral-300 leading-relaxed mb-5 md:mb-6"></p>
                <div class="flex justify-end">
                    <button type="button" onclick="closeSysAlert()" class="border border-red-500 bg-red-600/10 text-red-500 px-4 md:px-6 py-2 text-[8px] md:text-[10px] font-mono uppercase tracking-widest hover:bg-red-600 hover:text-white transition-all shadow-sm">[ RECONOCER_Y_CERRAR ]</button>
                </div>
            </div>
            <div class="bg-red-600 h-1 absolute bottom-0 inset-x-0 pointer-events-none"></div>
        </div>
    </div>

    <form id="editCatForm" method="POST" action="admin_productos.php?tab=categorias" class="hidden">
        <input type="hidden" name="edit_cat_id" id="editCatId">
        <input type="hidden" name="edit_cat_name" id="editCatName">
    </form>

    <script>
        function updateCounter(inputId, counterId, max) {
            const input = document.getElementById(inputId); const counter = document.getElementById(counterId);
            if(input && counter) {
                const current = input.value.length; counter.innerText = `${current}/${max}`;
                if (current >= max) { counter.classList.add('text-red-500'); counter.classList.remove('text-neutral-600'); } 
                else { counter.classList.remove('text-red-500'); counter.classList.add('text-neutral-600'); }
            }
        }
        document.addEventListener('DOMContentLoaded', () => { updateCounter('addCatInput', 'catAddCounter', 30); });

        function showSysAlert(message) {
            const modal = document.getElementById('sysAlertModal'); const msgContainer = document.getElementById('sysAlertMessage');
            msgContainer.textContent = message; msgContainer.innerHTML += '<span class="cmd-cursor"></span>';
            modal.classList.add('active'); document.body.style.overflow = 'hidden';
        }
        function closeSysAlert() { document.getElementById('sysAlertModal').classList.remove('active'); document.body.style.overflow = ''; }

        function showConfirm(message, actionUrl) {
            const modal = document.getElementById('confirmModal'); const msgContainer = document.getElementById('confirmMessage'); const actionBtn = document.getElementById('confirmActionBtn');
            msgContainer.textContent = message; msgContainer.innerHTML += '<span class="cmd-cursor"></span>'; actionBtn.href = actionUrl;
            modal.classList.add('active'); document.body.style.overflow = 'hidden';
        }
        function closeConfirm() { document.getElementById('confirmModal').classList.remove('active'); document.body.style.overflow = ''; }

        // --- FUNCIONES MODAL BACKUP ---
        function showBackupModal() {
            const modal = document.getElementById('backupModal');
            const input = document.getElementById('rootPassInput');
            modal.classList.add('active');
            document.body.style.overflow = 'hidden';
            setTimeout(() => input.focus(), 100);
        }
        function closeBackupModal() {
            document.getElementById('backupModal').classList.remove('active');
            document.body.style.overflow = '';
        }

        let currentEditCatId = null; let currentEditCatOriginalName = "";
        function editarCategoria(id, nombreActual) {
            currentEditCatId = id; currentEditCatOriginalName = nombreActual;
            const modal = document.getElementById('editCatModal'); const input = document.getElementById('newCatNameInput');
            input.value = nombreActual; updateCounter('newCatNameInput', 'catEditCounter', 30);
            modal.classList.add('active'); document.body.style.overflow = 'hidden';
            setTimeout(() => input.focus(), 100);
        }
        function closeEditCatModal() { document.getElementById('editCatModal').classList.remove('active'); document.body.style.overflow = ''; }
        function submitEditCat() {
            const nuevoNombre = document.getElementById('newCatNameInput').value.trim();
            if (nuevoNombre !== "" && nuevoNombre !== currentEditCatOriginalName) {
                document.getElementById('editCatId').value = currentEditCatId; document.getElementById('editCatName').value = nuevoNombre; document.getElementById('editCatForm').submit();
            } else if (nuevoNombre === currentEditCatOriginalName) { closeEditCatModal(); } 
            else { document.getElementById('newCatNameInput').focus(); }
        }

        function confirmarRol(id, rol, usuario) {
            const msg = `[SYS_WARN] ¿Forzar nivel de acceso de ${usuario.toUpperCase()} a ${rol.toUpperCase()}?`;
            const url = `admin_productos.php?tab=usuarios&change_rol=${id}&rol=${rol}`;
            showConfirm(msg, url);
        }

        function switchTab(tabId) {
            const url = new URL(window.location);
            url.searchParams.set('tab', tabId);
            window.history.pushState({}, '', url);

            ['inventario', 'categorias', 'usuarios', 'pedidos', 'logs', 'metrics'].forEach(id => {
                const el = document.getElementById('tab-' + id);
                const btn = document.getElementById('btn-' + id);
                if (el) { el.classList.remove('flex'); el.classList.add('hidden'); }
                if (btn) btn.classList.remove('active');
            });

            const activeEl = document.getElementById('tab-' + tabId);
            const activeBtn = document.getElementById('btn-' + tabId);

            if (activeEl) {
                activeEl.classList.remove('hidden');
                if (tabId === 'inventario' || tabId === 'usuarios' || tabId === 'pedidos' || tabId === 'logs' || tabId === 'metrics') {
                    activeEl.classList.add('flex');
                }
                void activeEl.offsetWidth; 
            }
            if (activeBtn) activeBtn.classList.add('active');

            // --- ANIMACIÓN PARA ELIMINAR NOTIFICACIÓN DE PEDIDOS AL ENTRAR A LA PESTAÑA ---
            if (tabId === 'pedidos') {
                const badge = document.getElementById('badge-pedidos');
                if (badge) {
                    badge.style.transition = "all 0.3s ease";
                    badge.style.transform = "scale(0)";
                    badge.style.opacity = "0";
                    setTimeout(() => badge.style.display = 'none', 300);
                }
            }
            
            // --- ANIMACIÓN PARA BARRAS DE PROGRESO EN MÉTRICAS ---
            if (tabId === 'metrics') {
                setTimeout(() => {
                    const bars = document.querySelectorAll('#tab-metrics div[data-target-width]');
                    bars.forEach(bar => {
                        bar.style.width = bar.getAttribute('data-target-width');
                    });
                }, 100);
            }
        }

        function toggleViewMode() {
            const container = document.getElementById('inventoryTableContainer'); const icon = document.getElementById('viewIcon');
            container.style.opacity = '0';
            setTimeout(() => {
                const isGrid = container.classList.toggle('grid-view');
                localStorage.setItem('inventoryView', isGrid ? 'grid' : 'list');
                icon.innerText = isGrid ? 'view_list' : 'grid_view';
                icon.style.transform = 'scale(0.8)'; setTimeout(() => icon.style.transform = 'scale(1)', 100);
                container.style.opacity = '1';
            }, 300);
        }

        function toggleViewModePedidos() {
            const container = document.getElementById('pedidosTableContainer'); 
            const icon = document.getElementById('viewIconPedidos');
            container.style.opacity = '0';
            setTimeout(() => {
                const isGrid = container.classList.toggle('grid-view-pedidos');
                localStorage.setItem('pedidosView', isGrid ? 'grid' : 'list');
                icon.innerText = isGrid ? 'view_list' : 'grid_view';
                icon.style.transform = 'scale(0.8)'; setTimeout(() => icon.style.transform = 'scale(1)', 100);
                container.style.opacity = '1';
            }, 300);
        }

        function toggleSortDropdown() {
            const dropdown = document.getElementById('sortDropdown'); const arrow = document.getElementById('sortArrow');
            if(dropdown.classList.contains('hidden')) { dropdown.classList.remove('hidden'); dropdown.classList.add('flex'); arrow.style.transform = 'rotate(180deg)'; arrow.classList.add('text-red-500'); } 
            else { closeSortDropdown(); }
        }
        function closeSortDropdown() {
            const dropdown = document.getElementById('sortDropdown'); const arrow = document.getElementById('sortArrow');
            if(dropdown && !dropdown.classList.contains('hidden')) { dropdown.classList.add('hidden'); dropdown.classList.remove('flex'); arrow.style.transform = 'rotate(0deg)'; arrow.classList.remove('text-red-500'); }
        }
        function selectSort(value, label) {
            document.getElementById('sortInvInput').value = value; document.getElementById('sortInvLabel').innerText = label;
            const dropdown = document.getElementById('sortDropdown'); const items = dropdown.querySelectorAll('div');
            items.forEach(item => {
                const icon = item.querySelector('.material-symbols-outlined');
                if (item.innerText.includes(label)) { icon.innerText = 'radio_button_checked'; icon.classList.add('text-red-500', 'opacity-100'); icon.classList.remove('opacity-50'); } 
                else { icon.innerText = 'radio_button_unchecked'; icon.classList.remove('text-red-500', 'opacity-100'); icon.classList.add('opacity-50'); }
            });
            closeSortDropdown();
        }
        document.addEventListener('click', (e) => { const wrapper = document.getElementById('sortSelectWrapper'); if(wrapper && !wrapper.contains(e.target)) { closeSortDropdown(); } });

        // --- FUNCIONES FILTRO LOGS ---
        function toggleLogFilterDropdown() {
            const dropdown = document.getElementById('filterLogDropdown');
            const arrow = document.getElementById('filterLogArrow');
            if(dropdown.classList.contains('hidden')) {
                dropdown.classList.remove('hidden'); dropdown.classList.add('flex');
                arrow.style.transform = 'rotate(180deg)'; arrow.classList.add('text-blue-500');
            } else {
                closeLogFilterDropdown();
            }
        }
        function closeLogFilterDropdown() {
            const dropdown = document.getElementById('filterLogDropdown');
            const arrow = document.getElementById('filterLogArrow');
            if(dropdown && !dropdown.classList.contains('hidden')) {
                dropdown.classList.add('hidden'); dropdown.classList.remove('flex');
                arrow.style.transform = 'rotate(0deg)'; arrow.classList.remove('text-blue-500');
            }
        }
        function selectLogFilter(value, label) {
            document.getElementById('filterLogInput').value = value;
            document.getElementById('filterLogLabel').innerText = label;
            closeLogFilterDropdown();
        }
        document.addEventListener('click', (e) => {
            const wrapper = document.getElementById('filterLogWrapper');
            if(wrapper && !wrapper.contains(e.target)) { closeLogFilterDropdown(); }
        });

        function exportarPDF() {
            const btn = document.getElementById('btnExportPDF'); const originalIcon = btn.innerHTML; const rows = document.querySelectorAll('#inventoryTableContainer tbody tr.product-row');
            if (rows.length === 0) { showSysAlert('[ ERROR ] No hay datos para compilar en la vista actual.'); return; }
            btn.innerHTML = '<span class="material-symbols-outlined text-sm animate-spin">sync</span>'; btn.disabled = true;

            let htmlContent = `<div style="font-family: 'Courier New', Courier, monospace; padding: 40px; color: #1a1a1a; background: #ffffff;"><div style="border-bottom: 2px solid #ef4444; padding-bottom: 10px; margin-bottom: 30px; display: flex; justify-content: space-between; align-items: flex-end;"><div><h1 style="color: #ef4444; margin: 0; font-size: 24px; font-weight: 900; text-transform: uppercase;">VOGUE-TEC // SYS_EXPORT</h1><p style="margin: 5px 0 0 0; font-size: 10px; color: #666; letter-spacing: 2px;">REPORTE MAESTRO DE INVENTARIO</p></div><div style="text-align: right; font-size: 10px; color: #666;"><strong>FECHA_DUMP:</strong> ${new Date().toLocaleString()}</div></div><table style="width: 100%; border-collapse: collapse; font-size: 11px; margin-bottom: 20px;"><thead><tr style="background-color: #050505; color: #fff; text-transform: uppercase; letter-spacing: 1px;"><th style="padding: 12px; border: 1px solid #333; text-align: center; width: 60px;">IMG</th><th style="padding: 12px; border: 1px solid #333; text-align: left;">[_IDENTIFICADOR] & INFO</th><th style="padding: 12px; border: 1px solid #333; text-align: center;">[_CLASE]</th><th style="padding: 12px; border: 1px solid #333; text-align: right;">[_PRECIO]</th><th style="padding: 12px; border: 1px solid #333; text-align: center;">[_STOCK]</th></tr></thead><tbody>`;

            rows.forEach(row => {
                const imgEl = row.querySelector('img'); const imgSrc = imgEl ? imgEl.src : '';
                const name = row.querySelector('.font-bold').innerText; const id = row.querySelector('.font-mono.text-neutral-600').innerText;
                const category = row.querySelector('td:nth-child(2) span').innerText; const price = row.querySelector('td:nth-child(3)').innerText;
                const stock = row.querySelector('td:nth-child(4) span').innerText;

                htmlContent += `<tr style="page-break-inside: avoid; border-bottom: 1px solid #e5e5e5;"><td style="padding: 10px; text-align: center; vertical-align: middle;"><img src="${imgSrc}" style="width: 45px; height: 60px; object-fit: contain; background-color: #ffffff; border: 1px solid #ccc; border-radius: 2px;" crossorigin="anonymous"></td><td style="padding: 10px; vertical-align: middle;"><strong style="font-size: 13px; color: #000;">${name}</strong><br><span style="color: #ef4444; font-size: 9px;">> ${id}</span></td><td style="padding: 10px; text-align: center; vertical-align: middle; font-weight: bold; color: #555;">${category}</td><td style="padding: 10px; text-align: right; vertical-align: middle; font-size: 13px;"><strong>${price}</strong></td><td style="padding: 10px; text-align: center; vertical-align: middle; font-weight: bold;">${stock}</td></tr>`;
            });

            htmlContent += `</tbody></table><p style="text-align: left; font-size: 9px; color: #999; margin-top: 30px; border-top: 1px dashed #ccc; padding-top: 10px;">Generado automáticamente por el panel administrativo. Documento estrictamente confidencial.</p></div>`;

            const ls_fecha = new Date().toISOString().split('T')[0].replace(/-/g, ''); const ls_unico = Math.floor(Math.random() * 1000);
            var opt = { margin: 10, filename: 'SYS_LOG_INVENTORY_' + ls_fecha + '_' + ls_unico + '.pdf', image: { type: 'jpeg', quality: 0.98 }, html2canvas: { scale: 2, useCORS: true }, jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' }, pagebreak: { mode: ['avoid-all', 'css', 'legacy'] } };

            const tempDiv = document.createElement('div'); tempDiv.innerHTML = htmlContent;
            html2pdf().set(opt).from(tempDiv).save().then(() => { btn.innerHTML = originalIcon; btn.disabled = false; }).catch(err => { console.error("Error al compilar PDF: ", err); showSysAlert("[ SYS_ERROR ] Ocurrió un error al generar el PDF."); btn.innerHTML = originalIcon; btn.disabled = false; });
        }

        // --- SISTEMA UNIVERSAL DE HISTORIAL DE BÚSQUEDA ---
        function initSearchHistory(inputId, panelId, storageKey, paramName, colorTheme) {
            const searchInput = document.getElementById(inputId);
            const historyPanel = document.getElementById(panelId);
            if (!searchInput || !historyPanel) return;
            
            const searchForm = searchInput.closest('form');
            const MAX_HISTORY = 5;
            
            const urlParams = new URLSearchParams(window.location.search);
            const currentSearch = urlParams.get(paramName);
            let history = JSON.parse(localStorage.getItem(storageKey)) || [];

            if (currentSearch && currentSearch.trim() !== '') {
                const term = currentSearch.trim().toUpperCase();
                history = history.filter(item => item !== term); 
                history.unshift(term);
                if (history.length > MAX_HISTORY) history.pop();
                localStorage.setItem(storageKey, JSON.stringify(history));
            }

            function renderHistory() {
                if (history.length === 0) {
                    historyPanel.innerHTML = '<div class="px-4 py-4 text-[9px] font-mono text-neutral-600 uppercase tracking-widest italic">> SIN_REGISTROS</div>';
                    return;
                }
                
                let colorHex = colorTheme === 'yellow' ? 'text-yellow-500' : 'text-red-500';
                let bgHover = colorTheme === 'yellow' ? 'hover:bg-yellow-600/10' : 'hover:bg-red-600/10';
                let borderHover = colorTheme === 'yellow' ? 'hover:border-l-2 hover:border-yellow-500' : 'hover:border-l-2 hover:border-red-500';
                let borderColor = colorTheme === 'yellow' ? 'border-yellow-900/30' : 'border-red-900/30';
                let textHover = colorTheme === 'yellow' ? 'group-hover:text-yellow-500' : 'group-hover:text-red-500';
                
                let html = `<div class="px-4 py-2 text-[8px] font-mono ${colorHex} uppercase tracking-widest border-b ${borderColor} bg-black flex justify-between items-center"><span>> LOG_HISTORIAL</span> <button type="button" class="clear-history-btn hover:text-white transition-colors cursor-pointer z-50">[PURGAR]</button></div>`;
                
                history.forEach(term => {
                    html += `<button type="button" class="history-item-btn w-full text-left px-4 py-3 text-[10px] font-mono text-neutral-400 hover:text-white ${bgHover} ${borderHover} transition-all uppercase tracking-widest border-b border-neutral-900/50 flex items-center gap-2 group cursor-pointer z-50"><span class="material-symbols-outlined text-[12px] opacity-50 ${textHover} group-hover:opacity-100 transition-all">history</span> ${term}</button>`;
                });
                
                historyPanel.innerHTML = html;

                historyPanel.querySelectorAll('.history-item-btn').forEach(btn => {
                    btn.addEventListener('click', (e) => {
                        const spanText = e.currentTarget.querySelector('span').innerText;
                        const term = e.currentTarget.innerText.replace(spanText, '').trim();
                        searchInput.value = term;
                        if(searchForm) searchForm.submit();
                    });
                });

                const clearBtn = historyPanel.querySelector('.clear-history-btn');
                if (clearBtn) {
                    clearBtn.addEventListener('click', (e) => {
                        e.stopPropagation(); 
                        localStorage.removeItem(storageKey);
                        history = [];
                        renderHistory();
                        searchInput.focus();
                    });
                }
            }

            searchInput.addEventListener('focus', () => {
                renderHistory();
                historyPanel.classList.remove('hidden');
                historyPanel.classList.add('flex');
            });

            document.addEventListener('click', (e) => {
                if (!searchInput.closest('.relative').contains(e.target)) {
                    historyPanel.classList.add('hidden');
                    historyPanel.classList.remove('flex');
                }
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            if (localStorage.getItem('inventoryView') === 'grid') { document.getElementById('inventoryTableContainer').classList.add('grid-view'); const icon = document.getElementById('viewIcon'); if (icon) icon.innerText = 'view_list'; }
            
            // Inicializar vista guardada para Pedidos
            if (localStorage.getItem('pedidosView') === 'grid') { 
                document.getElementById('pedidosTableContainer').classList.add('grid-view-pedidos'); 
                const iconPed = document.getElementById('viewIconPedidos'); 
                if (iconPed) iconPed.innerText = 'view_list'; 
            }
            
            // Inicializar Chart.js en la tab de Metrics
            const ctx = document.getElementById('salesChart');
            if (ctx) {
                const chartLabels = <?php echo json_encode($chart_labels); ?>;
                const chartData = <?php echo json_encode($chart_data); ?>;
                
                new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: chartLabels,
                        datasets: [{
                            label: 'Ingresos Totales (USD)',
                            data: chartData,
                            borderColor: '#ef4444',
                            backgroundColor: 'rgba(239, 68, 68, 0.15)',
                            borderWidth: 2,
                            pointBackgroundColor: '#000',
                            pointBorderColor: '#ef4444',
                            pointBorderWidth: 2,
                            pointRadius: 4,
                            pointHoverRadius: 6,
                            fill: true,
                            tension: 0.3
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                backgroundColor: 'rgba(5, 5, 5, 0.9)',
                                titleFont: { family: 'JetBrains Mono', size: 10 },
                                bodyFont: { family: 'JetBrains Mono', size: 12, weight: 'bold' },
                                bodyColor: '#ef4444',
                                borderColor: '#262626',
                                borderWidth: 1,
                                padding: 10,
                                displayColors: false,
                                callbacks: {
                                    label: function(context) {
                                        return '$' + context.parsed.y.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                grid: { color: '#1a1a1a', drawBorder: false },
                                ticks: { color: '#737373', font: { family: 'JetBrains Mono', size: 9 } }
                            },
                            y: {
                                grid: { color: '#1a1a1a', drawBorder: false },
                                ticks: {
                                    color: '#737373',
                                    font: { family: 'JetBrains Mono', size: 9 },
                                    callback: function(value) { return '$' + value; }
                                },
                                beginAtZero: true
                            }
                        },
                        interaction: { intersect: false, mode: 'index' }
                    }
                });
            }

            // Inicializar Historial Universal
            initSearchHistory('searchInvInput', 'searchHistoryPanelInv', 'vtec_hist_inv', 'search_inv', 'red');
            initSearchHistory('searchUsrInput', 'searchHistoryPanelUsr', 'vtec_hist_usr', 'search_usr', 'red');
            initSearchHistory('searchPedInput', 'searchHistoryPanelPed', 'vtec_hist_ped', 'search_ped', 'yellow');
            initSearchHistory('searchLogInput', 'searchHistoryPanelLog', 'vtec_hist_log', 'search_log', 'blue');

            // --- FIX: DETECTAR ALERTAS Y ERRORES DEL SISTEMA PARA UX ---
            const urlParamsCheck = new URLSearchParams(window.location.search);
            const errorType = urlParamsCheck.get('error');

            if (errorType) {
                let msg = '';
                if (errorType === 'bad_root_pass') msg = '[ ACCESO DENEGADO ] La contraseña del administrador ROOT es incorrecta. Operación abortada.';
                else if (errorType === 'cat_in_use') msg = '[ ERROR DE INTEGRIDAD ] No se puede purgar la categoría. Existen productos asignados a la misma.';
                else if (errorType === 'protected_user') msg = '[ OPERACIÓN DENEGADA ] Intento de purgar a un usuario del núcleo (ROOT).';
                else if (errorType === 'self_mod') msg = '[ OPERACIÓN DENEGADA ] No puede alterar sus propios privilegios de acceso.';
                
                if (msg) {
                    showSysAlert(msg);
                    window.history.replaceState({}, document.title, window.location.pathname + "?tab=" + urlParamsCheck.get('tab'));
                }
            }
        });
    </script>
</body>
</html>