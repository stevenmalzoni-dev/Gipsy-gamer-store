<?php
header('Content-Type: application/json');
session_start();

ini_set('display_errors', 0);
error_reporting(E_ALL);

try {
    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        throw new Exception("Método no permitido. Use POST.");
    }

    // Leer el input JSON
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Si no viene por JSON, intentar con POST normal
    if ($input === null) {
        $input = $_POST;
    }

    // Verificar campos obligatorios
    if (!isset($input['email']) || !isset($input['password'])) {
        throw new Exception("Email y contraseña son obligatorios");
    }

    $email = trim($input['email']);
    $password = $input['password'];

    if (empty($email) || empty($password)) {
        throw new Exception("Todos los campos son obligatorios");
    }

    // Validar formato email
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception("El formato del email no es válido");
    }

    // Conexión a la base de datos
    $servername = "localhost";
    $username = "root";
    $password_db = ""; // Si tienes contraseña en XAMPP, va aquí
    $dbname = "gipsy_gamer_store";

    $conn = new mysqli($servername, $username, $password_db, $dbname);

    if ($conn->connect_error) {
        throw new Exception("Error conectando a la base de datos: " . $conn->connect_error);
    }

    // Buscar usuario
    $sql = "SELECT id, nombre, email, password FROM usuarios WHERE email = ?";
    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new Exception("Error preparando la consulta: " . $conn->error);
    }

    $stmt->bind_param("s", $email);
    
    if (!$stmt->execute()) {
        throw new Exception("Error ejecutando la consulta: " . $stmt->error);
    }

    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        throw new Exception("Usuario no encontrado");
    }

    $user = $result->fetch_assoc();

    // Verificar contraseña
    if (!password_verify($password, $user['password'])) {
        throw new Exception("Contraseña incorrecta");
    }

    // Login exitoso
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['user_name'] = $user['nombre'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['logged_in'] = true;

    $response = [
        'success' => true,
        'message' => '¡Bienvenido ' . $user['nombre'] . '!',
        'user_name' => $user['nombre']
    ];

    $stmt->close();
    $conn->close();

    echo json_encode($response);

} catch (Exception $e) {
    $response = [
        'success' => false,
        'message' => $e->getMessage()
    ];
    echo json_encode($response);
}

exit;
?>