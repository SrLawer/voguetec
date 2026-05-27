<?php
include 'config.php';

// BLINDAJE 1: Evitar acceso directo si no es una petición POST
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: login.php");
    exit();
}

// Validar que exista el tipo de operación
if (!isset($_GET['type'])) {
    header("Location: login.php");
    exit();
}

$type = $_GET['type'];

// --- LÓGICA DE REGISTRO ---
if ($type == 'register') {
    // BLINDAJE 2: Prevención XSS y limpieza estricta
    $user_raw = trim(strip_tags($_POST['user'] ?? ''));
    $pass = $_POST['pass'] ?? '';

    $user = mysqli_real_escape_string($conexion, $user_raw);

    if (empty($user) || empty($pass)) {
        header("Location: login.php?error=empty_fields");
        exit();
    }

    // Opcional pero recomendado: Validar longitud mínima de contraseña
    if (strlen($pass) < 6) {
        header("Location: login.php?error=pass_short");
        exit();
    }

    // Encriptación segura (Bcrypt por defecto)
    $pass_hash = password_hash($pass, PASSWORD_DEFAULT);

    // Verificar si el usuario ya existe para evitar duplicados
    $check = mysqli_query($conexion, "SELECT id FROM usuarios WHERE usuario = '$user'");
    if (mysqli_num_rows($check) > 0) {
        header("Location: login.php?error=user_taken");
        exit();
    } else {
        // Insertar nuevo usuario con rol de cliente por defecto
        $sql = "INSERT INTO usuarios (usuario, password, rol) VALUES ('$user', '$pass_hash', 'user')";

        if (mysqli_query($conexion, $sql)) {
            $nuevo_id = mysqli_insert_id($conexion);

            // BLINDAJE 3: Prevenir Session Fixation
            session_regenerate_id(true);

            // Iniciamos la sesión automáticamente tras el registro
            $_SESSION['usuario'] = $user_raw; // Usamos el raw limpio, sin escapes SQL
            $_SESSION['rol'] = 'user';
            $_SESSION['id_usuario'] = $nuevo_id;

            // Redirección limpia al éxito
            header("Location: index.php?msg=registered");
            exit();
        } else {
            // BLINDAJE 4: No mostrar mysqli_error en producción
            header("Location: login.php?error=db_error");
            exit();
        }
    }
}

// --- LÓGICA DE LOGIN ---
if ($type == 'login') {
    // Limpieza básica para la consulta
    $user = mysqli_real_escape_string($conexion, trim(strip_tags($_POST['user'] ?? '')));
    $pass = $_POST['pass'] ?? '';

    if (empty($user) || empty($pass)) {
        header("Location: login.php?error=empty_fields");
        exit();
    }

    $res = mysqli_query($conexion, "SELECT * FROM usuarios WHERE usuario = '$user'");

    if ($u = mysqli_fetch_assoc($res)) {
        // Comparar la contraseña escrita con el hash almacenado
        if (password_verify($pass, $u['password'])) {

            // BLINDAJE 3: Prevenir Session Fixation
            session_regenerate_id(true);

            // Guardar datos en la sesión
            $_SESSION['usuario'] = $u['usuario'];
            $_SESSION['rol'] = $u['rol'];
            $_SESSION['id_usuario'] = $u['id'];

            // Redirección inteligente según el privilegio
            if ($u['rol'] == 'admin') {
                header("Location: admin_productos.php");
            } else {
                header("Location: index.php");
            }
            exit();

        } else {
            // BLINDAJE 5: Mensaje genérico contra enumeración de usuarios
            header("Location: login.php?error=invalid_credentials");
            exit();
        }
    } else {
        // BLINDAJE 5: Mensaje genérico contra enumeración de usuarios
        header("Location: login.php?error=invalid_credentials");
        exit();
    }
} else {
    // Si envían un type que no existe
    header("Location: login.php");
    exit();
}
?>