<?php
include 'config.php';

// Seguridad: Solo admin
if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
    header("Location: login.php");
    exit();
}

// BLINDAJE 1: Validar que ambos parámetros existan y forzar casteo a entero
if (isset($_GET['id']) && isset($_GET['prod'])) {
    $id_foto = (int) $_GET['id'];
    $id_producto = (int) $_GET['prod'];

    // BLINDAJE 2: Evitar ejecuciones nulas o negativas
    if ($id_foto <= 0 || $id_producto <= 0) {
        header("Location: admin_productos.php?error=parametros_invalidos");
        exit();
    }

    // 1. Obtener la ruta del archivo.
    // BLINDAJE 3: Validación Cruzada. Asegurar que esta foto REALMENTE pertenezca a este producto.
    $query = "SELECT ruta_imagen FROM productos_imagenes WHERE id = $id_foto AND id_producto = $id_producto";
    $consulta = mysqli_query($conexion, $query);

    if ($consulta && mysqli_num_rows($consulta) > 0) {
        $datos = mysqli_fetch_assoc($consulta);
        $ruta = trim($datos['ruta_imagen']);

        // BLINDAJE 4: Prevención de Path Traversal (Escalada de directorios)
        // Asegurarnos de que el archivo a borrar esté estrictamente dentro de nuestra zona de subidas permitida
        if (!empty($ruta) && strpos($ruta, 'uploads/') === 0) {
            
            // Borrar el archivo físico si existe, silenciando advertencias de sistema
            if (file_exists($ruta)) {
                @unlink($ruta);
            }
        }

        // 2. Borrar el registro de la base de datos (doble candado de seguridad)
        mysqli_query($conexion, "DELETE FROM productos_imagenes WHERE id = $id_foto AND id_producto = $id_producto");

        // Redirigir de vuelta a la edición del producto con bandera de éxito
        header("Location: editar_producto.php?id=$id_producto&msg=deleted_img");
        exit();
    } else {
        // Intento de manipulación detectado o imagen no existente
        header("Location: editar_producto.php?id=$id_producto&error=foto_no_encontrada");
        exit();
    }

} else {
    // Si faltan parámetros, expulsar a la raíz del panel
    header("Location: admin_productos.php");
    exit();
}
?>