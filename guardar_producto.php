<?php
include 'config.php';

if (session_status() === PHP_SESSION_NONE) { session_start(); }

// SEGURIDAD
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// DEFINIR VARIABLE PARA LOGS
$nombre_usuario_log = $_SESSION['usuario'] ?? 'Admin';

function registrarLog($conexion, $usuario, $accion, $detalles) {
    $u = mysqli_real_escape_string($conexion, $usuario);
    $a = mysqli_real_escape_string($conexion, $accion);
    $d = mysqli_real_escape_string($conexion, $detalles);
    mysqli_query($conexion, "INSERT INTO logs_sistema (usuario, accion, detalles) VALUES ('$u', '$a', '$d')");
}
// ... resto de tu código

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    
    // --- PROTECCIÓN CONTRA EXCESO DE TAMAÑO (POST MAX SIZE) ---
    if (empty($_POST)) {
        header("Location: admin_productos.php?error=archivos_muy_pesados");
        exit();
    }

    // 1. SANITIZACIÓN ESTRICTA
    $nombre = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['nombre'] ?? '')));
    $descripcion = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['descripcion'] ?? '')));
    $categoria = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['categoria'] ?? '')));
    $precio = filter_var($_POST['precio'] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
    $stock = (int) ($_POST['stock'] ?? 0);
    $tallas = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['tallas'] ?? '')));
    $colores = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['colores'] ?? '')));

    $video_post = trim(strip_tags($_POST['video'] ?? ''));
    if (!empty($video_post) && !preg_match('/^[a-zA-Z0-9_-]{11}$/', $video_post)) {
        $video_post = ''; 
    }
    $video = mysqli_real_escape_string($conexion, $video_post);

    $foto_ruta = "";
    $directorio_uploads = 'uploads/';

    if (!is_dir($directorio_uploads)) {
        mkdir($directorio_uploads, 0755, true);
    }

    // --- ACTUALIZACIÓN DE FORMATOS PERMITIDOS ---
    $permitidos = ['jpg', 'jpeg', 'png', 'webp', 'avif', 'gif'];
    $mimes_permitidos = [
        'image/jpeg', 
        'image/png', 
        'image/webp', 
        'image/avif', 
        'image/gif'
    ];
    $max_size = 2 * 1024 * 1024; // 2MB

    // 2. PROCESAR IMAGEN PRINCIPAL
    if (isset($_FILES['foto']) && $_FILES['foto']['error'] == 0) {
        if ($_FILES['foto']['size'] <= $max_size) {
            $tmp_name = $_FILES['foto']['tmp_name'];
            $ext = strtolower(pathinfo($_FILES['foto']['name'], PATHINFO_EXTENSION));

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime_type = finfo_file($finfo, $tmp_name);
            finfo_close($finfo);

            if (in_array($ext, $permitidos) && in_array($mime_type, $mimes_permitidos)) {
                $nombre_archivo = time() . "_main_" . bin2hex(random_bytes(4)) . "." . $ext;
                $ruta_destino = $directorio_uploads . $nombre_archivo;

                if (move_uploaded_file($tmp_name, $ruta_destino)) {
                    $foto_ruta = $ruta_destino;
                }
            }
        } else {
            header("Location: admin_productos.php?error=main_foto_pesada");
            exit();
        }
    }

    if (empty($foto_ruta)) {
        header("Location: admin_productos.php?error=foto_invalida");
        exit();
    }

    // 3. Insertar Producto Principal
    $sql = "INSERT INTO productos (nombre, descripcion, precio, imagen, video_catwalk, stock, categoria, tallas, colores) 
            VALUES ('$nombre', '$descripcion', '$precio', '$foto_ruta', '$video', '$stock', '$categoria', '$tallas', '$colores')";

    if (mysqli_query($conexion, $sql)) {
        // LOG: Registrar creación
        registrarLog($conexion, $nombre_usuario_log, 'CREAR PRODUCTO', "Inserto nuevo hardware: '$nombre' (ID: $id_producto).");
        $id_producto = mysqli_insert_id($conexion);

        // 4. PROCESAR GALERÍA
        if (isset($_FILES['fotos']) && !empty($_FILES['fotos']['name'][0])) {
            $total_fotos = count($_FILES['fotos']['name']);
            $limite = min($total_fotos, 10); 

            for ($i = 0; $i < $limite; $i++) {
                if ($_FILES['fotos']['error'][$i] == 0) {
                    if ($_FILES['fotos']['size'][$i] <= $max_size) {
                        $tmp_gal = $_FILES['fotos']['tmp_name'][$i];
                        $ext_gal = strtolower(pathinfo($_FILES['fotos']['name'][$i], PATHINFO_EXTENSION));

                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        $mime_gal = finfo_file($finfo, $tmp_gal);
                        finfo_close($finfo);

                        if (in_array($ext_gal, $permitidos) && in_array($mime_gal, $mimes_permitidos)) {
                            $nombre_galeria = time() . "_gal_" . $i . "_" . bin2hex(random_bytes(2)) . "." . $ext_gal;
                            $ruta_galeria = $directorio_uploads . $nombre_galeria;

                            if (move_uploaded_file($tmp_gal, $ruta_galeria)) {
                                mysqli_query($conexion, "INSERT INTO productos_imagenes (id_producto, ruta_imagen) 
                                               VALUES ('$id_producto', '$ruta_galeria')");
                            }
                        }
                    }
                }
            }
        }

        // =========================================================================
        // [ 0x00B5 ] SYSTEM // INYECCIÓN: GUARDAR VARIACIONES (DYNAMIC_PRICING)
        // =========================================================================
        if (isset($_POST['var_nombre']) && is_array($_POST['var_nombre'])) {
            $var_nombres = $_POST['var_nombre'];
            $var_precios = $_POST['var_precio'];
            $var_stocks  = $_POST['var_stock'];

            $total_variaciones = count($var_nombres);

            for ($v = 0; $v < $total_variaciones; $v++) {
                // Sanitización estricta por cada fila del formulario
                $v_nombre = mysqli_real_escape_string($conexion, trim(strip_tags($var_nombres[$v] ?? '')));
                $v_precio = filter_var($var_precios[$v] ?? '0', FILTER_SANITIZE_NUMBER_FLOAT, FILTER_FLAG_ALLOW_FRACTION);
                $v_stock  = (int)($var_stocks[$v] ?? 0);

                // Solo inyectar en la DB si el nombre de la variación no está vacío
                if (!empty($v_nombre)) {
                    $sql_var = "INSERT INTO producto_variaciones (id_producto, nombre, precio, stock) 
                                VALUES ('$id_producto', '$v_nombre', '$v_precio', '$v_stock')";
                    mysqli_query($conexion, $sql_var);
                }
            }
        }
        // =========================================================================

        header("Location: admin_productos.php?msg=cat_added");
        exit();
    } else {
        header("Location: admin_productos.php?error=db_insert_failed");
        exit();
    }
} else {
    header("Location: admin_productos.php");
    exit();
}
?>