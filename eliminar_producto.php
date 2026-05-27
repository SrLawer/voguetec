<?php
include 'config.php';

// Asegurar inicio de sesión
if (session_status() === PHP_SESSION_NONE) { session_start(); }

// SEGURIDAD: Solo admin
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// DEFINIR VARIABLE PARA LOGS
$nombre_usuario_log = $_SESSION['usuario'] ?? 'Admin';

// FUNCIÓN DE REGISTRO
function registrarLog($conexion, $usuario, $accion, $detalles) {
    $u = mysqli_real_escape_string($conexion, $usuario);
    $a = mysqli_real_escape_string($conexion, $accion);
    $d = mysqli_real_escape_string($conexion, $detalles);
    mysqli_query($conexion, "INSERT INTO logs_sistema (usuario, accion, detalles) VALUES ('$u', '$a', '$d')");
}

// BLINDAJE 1: Captura segura y validación estricta del ID
$id = (int) ($_GET['id'] ?? 0);

if ($id <= 0) {
    header("Location: admin_productos.php?error=invalid_id");
    exit();
}

// 1. Buscar la ruta de la imagen principal antes de borrar el registro
$res = mysqli_query($conexion, "SELECT nombre, imagen FROM productos WHERE id = $id");

if ($res && mysqli_num_rows($res) > 0) {
    $p = mysqli_fetch_assoc($res);
    $nombre_prod = $p['nombre'];

    // BLINDAJE 2: Prevención de Path Traversal para la imagen principal
    $ruta_principal = trim($p['imagen'] ?? '');
    if (!empty($ruta_principal) && strpos($ruta_principal, 'uploads/') === 0) {
        if (file_exists($ruta_principal)) {
            @unlink($ruta_principal);
        }
    }

    // BLINDAJE 3: PURGA PROFUNDA (Galería)
    $res_galeria = mysqli_query($conexion, "SELECT ruta_imagen FROM productos_imagenes WHERE id_producto = $id");
    if ($res_galeria) {
        while ($img = mysqli_fetch_assoc($res_galeria)) {
            $ruta_secundaria = trim($img['ruta_imagen'] ?? '');
            if (!empty($ruta_secundaria) && strpos($ruta_secundaria, 'uploads/') === 0) {
                if (file_exists($ruta_secundaria)) {
                    @unlink($ruta_secundaria);
                }
            }
        }
    }
    mysqli_query($conexion, "DELETE FROM productos_imagenes WHERE id_producto = $id");

    // BLINDAJE 4: PURGA PROFUNDA (Reseñas y sus fotos)
    $res_reseñas = mysqli_query($conexion, "SELECT foto FROM reseñas WHERE id_producto = $id");
    if ($res_reseñas) {
        while ($rev = mysqli_fetch_assoc($res_reseñas)) {
            if (!empty($rev['foto'])) {
                $fotos_rev = explode(',', $rev['foto']);
                foreach ($fotos_rev as $f_rev) {
                    $ruta_rev = trim($f_rev);
                    if (!empty($ruta_rev) && strpos($ruta_rev, 'uploads/reviews/') === 0) {
                        if (file_exists($ruta_rev)) {
                            @unlink($ruta_rev);
                        }
                    }
                }
            }
        }
    }
    mysqli_query($conexion, "DELETE FROM reseñas WHERE id_producto = $id");

    // BLINDAJE 5: PURGA DE VARIACIONES Y PRECIOS DINÁMICOS
    mysqli_query($conexion, "DELETE FROM producto_variaciones WHERE id_producto = $id");

    // 2. Finalmente, borrar el registro principal de la base de datos
    if (mysqli_query($conexion, "DELETE FROM productos WHERE id = $id")) {
        // LOG: Registrar eliminación
        registrarLog($conexion, $nombre_usuario_log, 'ELIMINAR PRODUCTO', "Purgó permanentemente el producto '$nombre_prod' (ID: $id) del inventario.");
        
        header("Location: admin_productos.php?msg=deleted");
        exit();
    }
} else {
    header("Location: admin_productos.php?error=not_found");
    exit();
}
?>