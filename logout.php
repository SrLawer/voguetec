<?php
// 1. Inicializar el enlace de sesión actual para poder rastrearlo y destruirlo
session_start();

// 2. BLINDAJE: Vaciar absolutamente todas las variables cargadas en memoria
$_SESSION = array();

// 3. BLINDAJE: Destrucción de "Cookie Zombie"
// Obligamos al navegador del cliente a borrar la cookie de sesión estableciendo su caducidad en el pasado
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// 4. Destruir la sesión físicamente en el motor de PHP (Servidor)
session_destroy();

// 5. BLINDAJE: Prevención del ataque del "Botón Atrás" (Cache-Control)
// Le ordenamos al navegador que purgue su caché para que nadie pueda retroceder a páginas seguras
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");
header("Expires: Thu, 01 Jan 1970 00:00:00 GMT"); // Fecha en el pasado

// 6. Redirigir al catálogo principal (Corte de transmisión exitoso)
header("Location: index.php");
exit();
?>