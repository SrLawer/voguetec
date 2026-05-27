<?php
// 1. BLINDAJE DE CABECERAS HTTP (Aplica a todo el sistema VOGUE-TEC)
header("X-Frame-Options: DENY"); // Previene ataques de Clickjacking
header("X-XSS-Protection: 1; mode=block"); // Fuerza el filtro XSS del navegador
header("X-Content-Type-Options: nosniff"); // Previene ataques de confusión de tipos MIME

// 2. BLINDAJE DE SESIONES (Previene robo de cookies y Session Fixation)
if (session_status() === PHP_SESSION_NONE) {
    // Configurar los parámetros de seguridad ANTES de iniciar la sesión
    ini_set('session.cookie_httponly', 1); // Hace la cookie invisible al JavaScript malicioso
    ini_set('session.use_only_cookies', 1); // Fuerza uso de cookies (desactiva paso de ID por URL)
    ini_set('session.cookie_samesite', 'Strict'); // Previene envíos de cookies desde sitios de terceros (CSRF)
    
    // NOTA PARA PRODUCCIÓN: 
    // Si subes tu página a un hosting real con certificado SSL/HTTPS, 
    // descomenta la siguiente línea para que la cookie solo viaje cifrada:
    // ini_set('session.cookie_secure', 1);
    
    session_start();
}

// 3. BLINDAJE DE BASE DE DATOS (Prevención de fuga de información)
// Apagar reportes automáticos para que los errores de MySQL no se impriman en el HTML
mysqli_report(MYSQLI_REPORT_OFF);

// Silenciar advertencias directas con '@'
$conexion = @mysqli_connect("127.0.0.1", "root", "", "tienda_vogue");
//$conexion = @mysqli_connect("82.180.161.117", "remotejob", "cB29Q:H0.0xQ", "voguetec");

// Manejo elegante y seguro si el servidor de base de datos cae
if (!$conexion) {
    // Opcional: Registrar el error real en los logs ocultos del servidor
    error_log("Fallo crítico de DB VOGUE-TEC: " . mysqli_connect_error());
    
    // Mostrar un mensaje seguro (HUD Style) y detener la carga de la página
    die("<div style='background:#050505; color:#ef4444; font-family:monospace; padding:20px; border:1px solid #ef4444; text-align:center;'>
            <strong>[ FATAL_ERROR ]</strong><br><br>
            Fallo de conexión con el nodo central de datos.<br>
            El sistema se ha detenido por seguridad.
         </div>");
}

// Establecer codificación segura para evitar problemas de truncamiento y caracteres raros
mysqli_set_charset($conexion, "utf8mb4");
?>