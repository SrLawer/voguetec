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

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // --- PROTECCIÓN CONTRA EXCESO DE TAMAÑO ---
    if (empty($_POST)) {
        header("Location: admin_productos.php?error=archivos_muy_pesados");
        exit();
    }

    // 1. CAPTURA DE ID BLINDADA
    $id = (int) ($_POST['id_producto'] ?? $_POST['id'] ?? 0);
    if ($id <= 0) {
        header("Location: admin_productos.php?error=invalid_id");
        exit();
    }

    // 2. CAPTURA Y SANITIZACIÓN ESTRICTA
    $nombre = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['nombre'] ?? '')));
    $categoria = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['categoria'] ?? '')));
    $precio = filter_var($_POST['precio'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
    $stock = (int) ($_POST['stock'] ?? 0);
    $tallas = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['tallas'] ?? '')));
    $colores = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['colores'] ?? '')));
    $descripcion = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['descripcion'] ?? '')));

    $video_post = trim(strip_tags($_POST['video'] ?? $_POST['video_catwalk'] ?? ''));
    if (!empty($video_post) && !preg_match('/^[a-zA-Z0-9_-]{11}$/', $video_post)) {
        $video_post = '';
    }
    $video_catwalk = mysqli_real_escape_string($conexion, $video_post);

    $dir_subida = 'uploads/';
    if (!file_exists($dir_subida)) {
        mkdir($dir_subida, 0755, true);
    }
    $permitidos = ['jpg', 'jpeg', 'png', 'webp'];
    $mimes_permitidos = ['image/jpeg', 'image/png', 'image/webp'];
    $max_size = 2 * 1024 * 1024; // 2MB

    // 3. Obtener la ruta de la imagen actual
    $res = mysqli_query($conexion, "SELECT imagen FROM productos WHERE id = $id");
    if (mysqli_num_rows($res) == 0) {
        header("Location: admin_productos.php?error=not_found");
        exit();
    }
    $p = mysqli_fetch_assoc($res);
    $foto_ruta = $p['imagen'] ?? '';

    // 4. PROCESAR IMAGEN PRINCIPAL
    if (isset($_FILES['foto']) && $_FILES['foto']['error'] == 0) {
        if ($_FILES['foto']['size'] <= $max_size) {
            $tmp_name = $_FILES['foto']['tmp_name'];
            $ext = strtolower(pathinfo($_FILES['foto']['name'], PATHINFO_EXTENSION));
            $mime_type = mime_content_type($tmp_name);

            if (in_array($ext, $permitidos) && in_array($mime_type, $mimes_permitidos)) {
                $nueva_ruta = $dir_subida . time() . "_main_edit_" . bin2hex(random_bytes(4)) . "." . $ext;
                
                if (move_uploaded_file($tmp_name, $nueva_ruta)) {
                    if (!empty($foto_ruta) && file_exists($foto_ruta)) {
                        unlink($foto_ruta);
                    }
                    $foto_ruta = $nueva_ruta;
                }
            }
        } else {
            header("Location: admin_productos.php?error=main_foto_pesada");
            exit();
        }
    }

    // 5. ACTUALIZAR DATOS MAESTROS
    $sql = "UPDATE productos SET nombre='$nombre', categoria='$categoria', precio='$precio', stock='$stock', tallas='$tallas', colores='$colores', descripcion='$descripcion', imagen='$foto_ruta', video_catwalk='$video_catwalk' WHERE id=$id";

    if (mysqli_query($conexion, $sql)) {
        
        // LOG: Registrar edición
        registrarLog($conexion, $nombre_usuario_log, 'EDITAR PRODUCTO', "Actualizo detalles del hardware: '$nombre' (ID: $id).");

        // 6. PROCESAR GALERÍA
        if (isset($_FILES['fotos']) && !empty($_FILES['fotos']['name'][0])) {
            $total_fotos = count($_FILES['fotos']['name']);
            $limite = min($total_fotos, 10); 

            for ($i = 0; $i < $limite; $i++) {
                if ($_FILES['fotos']['error'][$i] == 0 && $_FILES['fotos']['size'][$i] <= $max_size) {
                    $tmp_gal = $_FILES['fotos']['tmp_name'][$i];
                    $ext_gal = strtolower(pathinfo($_FILES['fotos']['name'][$i], PATHINFO_EXTENSION));
                    $mime_gal = mime_content_type($tmp_gal);

                    if (in_array($ext_gal, $permitidos) && in_array($mime_gal, $mimes_permitidos)) {
                        $ruta_galeria = $dir_subida . time() . "_gal_edit_" . $i . "_" . bin2hex(random_bytes(2)) . "." . $ext_gal;
                        if (move_uploaded_file($tmp_gal, $ruta_galeria)) {
                            mysqli_query($conexion, "INSERT INTO productos_imagenes (id_producto, ruta_imagen) VALUES ('$id', '$ruta_galeria')");
                        }
                    }
                }
            }
        }

        // 7. ACTUALIZAR VARIACIONES
        mysqli_query($conexion, "DELETE FROM producto_variaciones WHERE id_producto = $id");
        if (isset($_POST['var_nombre']) && is_array($_POST['var_nombre'])) {
            $var_nombres = $_POST['var_nombre'];
            $var_precios = $_POST['var_precio'];
            $var_stocks  = $_POST['var_stock'];
            for ($v = 0; $v < count($var_nombres); $v++) {
                $v_nombre_raw = trim(strip_tags($var_nombres[$v] ?? ''));
                $v_nombre = mysqli_real_escape_string($conexion, empty($v_nombre_raw) ? 'Estándar' : $v_nombre_raw);
                $v_precio = filter_var($var_precios[$v] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                $v_stock  = (int)($var_stocks[$v] ?? 0);
                if (!empty($v_nombre)) {
                    mysqli_query($conexion, "INSERT INTO producto_variaciones (id_producto, nombre, precio, stock) VALUES ('$id', '$v_nombre', '$v_precio', '$v_stock')");
                }
            }
        }

        header("Location: admin_productos.php?msg=updated");
        exit();
    } else {
        header("Location: admin_productos.php?error=db_update_failed");
        exit();
    }
} else {
    header("Location: admin_productos.php");
    exit();
}
?>