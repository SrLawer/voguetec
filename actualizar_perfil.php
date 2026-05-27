<?php
include 'config.php';

// 1. Protección de seguridad: ¿Está el usuario logueado?
if (!isset($_SESSION['usuario']) || !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    // BLINDAJE 1: Casteo estricto del ID de sesión para evitar inyecciones
    $user_id = (int) $_SESSION['id_usuario'];
    $usuario_actual = $_SESSION['usuario'];

    // BLINDAJE 2: Prevención XSS. Limpiamos espacios y eliminamos etiquetas HTML/PHP
    $nuevo_nombre_raw = trim(strip_tags($_POST['nuevo_nombre'] ?? ''));
    $biografia_raw = trim(strip_tags($_POST['biografia'] ?? ''));

    // Preparación segura para SQL
    $nuevo_nombre = mysqli_real_escape_string($conexion, $nuevo_nombre_raw);
    $biografia = mysqli_real_escape_string($conexion, $biografia_raw);

    // --- VALIDACIONES DE USUARIO PRIMERO ---
    // (Ahorramos procesamiento de imágenes si el formulario es inválido)
    
    if (empty($nuevo_nombre)) {
        header("Location: perfil.php?error=empty_name");
        exit();
    }

    if ($nuevo_nombre !== $usuario_actual) {
        $check = mysqli_query($conexion, "SELECT id FROM usuarios WHERE usuario = '$nuevo_nombre' AND id != $user_id");
        if (mysqli_num_rows($check) > 0) {
            header("Location: perfil.php?error=name_taken");
            exit();
        }
    }

    // --- PROCESAMIENTO DE FOTO DE PERFIL ---
    $sql_foto = "";
    $dir_subida = 'uploads/';

    // BLINDAJE 3: Permisos seguros (0755 en lugar de 0777)
    if (!file_exists($dir_subida)) {
        mkdir($dir_subida, 0755, true);
    }

    // A. Prioridad: ¿Viene una imagen recortada en Base64?
    if (!empty($_POST['cropped_image'])) {
        $data = $_POST['cropped_image'];

        // BLINDAJE 4: Límite de tamaño del payload (Evitar DoS por agotamiento de RAM) ~ 5MB
        if (strlen($data) < 5242880) {
            if (preg_match('/^data:image\/(\w+);base64,/', $data, $type)) {
                $data = substr($data, strpos($data, ',') + 1);
                $data = base64_decode($data);

                if ($data !== false) {
                    $nombre_archivo = "vtec_user_" . $user_id . "_" . time() . ".jpg";
                    $ruta_completa = $dir_subida . $nombre_archivo;

                    if (file_put_contents($ruta_completa, $data)) {
                        // BLINDAJE 5: Verificar que lo guardado realmente se puede leer como imagen
                        if (@getimagesize($ruta_completa)) {
                            $sql_foto = ", foto_perfil = '$ruta_completa'";
                        } else {
                            // Si no es una imagen válida, la destruimos inmediatamente
                            unlink($ruta_completa);
                            header("Location: perfil.php?error=foto_corrupta");
                            exit();
                        }
                    }
                }
            }
        } else {
            header("Location: perfil.php?error=foto_pesada");
            exit();
        }
    }
    // B. Si no hay recorte pero se subió archivo de forma tradicional
    elseif (isset($_FILES['foto_perfil']) && $_FILES['foto_perfil']['error'] == 0) {
        // BLINDAJE 6: Verificar tamaño (Máximo 2MB)
        $max_size = 2 * 1024 * 1024;
        
        if ($_FILES['foto_perfil']['size'] <= $max_size) {
            $tmp_name = $_FILES['foto_perfil']['tmp_name'];
            $extension = strtolower(pathinfo($_FILES['foto_perfil']['name'], PATHINFO_EXTENSION));
            $permitidos = array('jpg', 'jpeg', 'png', 'webp');

            // BLINDAJE 7: Verificación del Mime Type REAL del archivo (evita renombrado malicioso)
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime_type = finfo_file($finfo, $tmp_name);
            finfo_close($finfo);

            $mimes_permitidos = ['image/jpeg', 'image/png', 'image/webp'];

            if (in_array($extension, $permitidos) && in_array($mime_type, $mimes_permitidos)) {
                $nombre_archivo = "vtec_user_" . $user_id . "_" . time() . "." . $extension;
                $ruta_completa = $dir_subida . $nombre_archivo;

                if (move_uploaded_file($tmp_name, $ruta_completa)) {
                    $sql_foto = ", foto_perfil = '$ruta_completa'";
                }
            } else {
                header("Location: perfil.php?error=foto_invalida");
                exit();
            }
        } else {
            header("Location: perfil.php?error=foto_pesada");
            exit();
        }
    }
    // ---------------------------------------

    // Actualización final en la Base de Datos
    $sql = "UPDATE usuarios SET usuario = '$nuevo_nombre', biografia = '$biografia' $sql_foto WHERE id = $user_id";

    if (mysqli_query($conexion, $sql)) {
        // Actualizar la variable de sesión con la versión SIN escapar (limpia)
        $_SESSION['usuario'] = $nuevo_nombre_raw;

        header("Location: perfil.php?update=success");
        exit();
    } else {
        // Fallback genérico en lugar de imprimir error directo en pantalla
        header("Location: perfil.php?error=db_error");
        exit();
    }
} else {
    header("Location: perfil.php");
    exit();
}
?>