<?php
include 'config.php';

// BLINDAJE 1: Verificar que el usuario esté logueado y la petición sea estrictamente POST
if (!isset($_SESSION['id_usuario']) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: login.php");
    exit();
}

// BLINDAJE 2: Casteo estricto del ID para prevenir inyecciones SQL
$user_id = (int) $_SESSION['id_usuario'];

// Captura segura de datos evitando warnings en PHP 8+ (Null Coalescing)
$pass_actual = $_POST['pass_actual'] ?? '';
$pass_nueva = $_POST['pass_nueva'] ?? '';

// BLINDAJE 3: Validar que no envíen campos vacíos
if (empty($pass_actual) || empty($pass_nueva)) {
    header("Location: perfil.php?error=pass_empty");
    exit();
}

// BLINDAJE 4: Validar longitud mínima de la nueva clave (ej. 8 caracteres para seguridad estándar)
if (strlen($pass_nueva) < 8) {
    header("Location: perfil.php?error=pass_short");
    exit();
}

// BLINDAJE 5: Asegurar que la nueva contraseña no sea exactamente igual a la actual
if ($pass_actual === $pass_nueva) {
    header("Location: perfil.php?error=pass_same");
    exit();
}

// 1. Obtener la contraseña guardada para comparar
$res = mysqli_query($conexion, "SELECT password FROM usuarios WHERE id = $user_id");

// Verificar que el usuario realmente existe en la BD
if ($res && mysqli_num_rows($res) > 0) {
    $u = mysqli_fetch_assoc($res);

    // 2. Verificar que la contraseña actual ingresada coincida con el hash de la BD
    if (password_verify($pass_actual, $u['password'])) {
        
        // Encriptar la NUEVA contraseña
        $pass_hash = password_hash($pass_nueva, PASSWORD_DEFAULT);

        // Actualizar en la base de datos
        $update_query = "UPDATE usuarios SET password = '$pass_hash' WHERE id = $user_id";
        
        if (mysqli_query($conexion, $update_query)) {
            
            // BLINDAJE 6: Regenerar el ID de sesión tras un cambio crítico (Prevención de Secuestro de Sesión)
            session_regenerate_id(true);
            
            header("Location: perfil.php?update=pass_success");
            exit();
        } else {
            // Fallo en el servidor/base de datos
            header("Location: perfil.php?error=db_error");
            exit();
        }
    } else {
        // La contraseña actual que ingresó es incorrecta
        header("Location: perfil.php?error=pass_incorrecta");
        exit();
    }
} else {
    // Anomalía extrema: Tiene sesión pero no existe en la BD
    session_destroy();
    header("Location: login.php?error=session_invalid");
    exit();
}
?>