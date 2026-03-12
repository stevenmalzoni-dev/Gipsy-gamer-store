<?php
header('Content-Type: application/json');
session_start();

// Configurar para mostrar errores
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

    // Conexión a la base de datos
    $servername = "localhost";
    $username = "root";
    $password_db = ""; // Si tienes contraseña en XAMPP, colócala aquí
    $dbname = "gipsy_gamer_store";

    $conn = new mysqli($servername, $username, $password_db, $dbname);

    if ($conn->connect_error) {
        throw new Exception("Error conectando a la base de datos: " . $conn->connect_error);
    }

    // Validar y limpiar datos
$name = trim($input['nombre'] ?? '');
$email = trim($input['email'] ?? '');
$phone = trim($input['telefono'] ?? '');
$password = $input['password'] ?? '';
$confirm_password = $input['confirm_password'] ?? '';

    // Validaciones
    if (empty($name) || empty($email) || empty($phone) || empty($password)) {
        throw new Exception("Todos los campos son obligatorios");
    }

    if ($password !== $confirm_password) {
        throw new Exception("Las contraseñas no coinciden");
    }

if (!isset($input['acepta_terminos'])) {
    throw new Exception("Debes aceptar los términos y condiciones");
}

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new Exception("El email no es válido");
    }

    if (strlen($password) < 6) {
        throw new Exception("La contraseña debe tener al menos 6 caracteres");
    }

    // Verificar si el email ya existe
    $check_sql = "SELECT id FROM usuarios WHERE email = ?";
    $check_stmt = $conn->prepare($check_sql);

    if (!$check_stmt) {
        throw new Exception("Error en la verificación de email: " . $conn->error);
    }

    $check_stmt->bind_param("s", $email);
    $check_stmt->execute();
    $check_stmt->store_result();

    if ($check_stmt->num_rows > 0) {
        throw new Exception("Este email ya está registrado");
    }
    $check_stmt->close();

    // Hash de la contraseña
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
    $accept_terms = 1;
    $newsletter = isset($input['newsletter']) ? 1 : 0;

    // Insertar nuevo usuario
    $sql = "INSERT INTO usuarios (nombre, email, telefono, password, acepta_terminos, newsletter, fecha_registro) 
            VALUES (?, ?, ?, ?, ?, ?, NOW())";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        throw new Exception("Error preparando la consulta: " . $conn->error);
    }

    $stmt->bind_param("ssssii", $name, $email, $phone, $hashed_password, $accept_terms, $newsletter);

    if ($stmt->execute()) {
        // Obtener el ID del nuevo usuario
        $new_user_id = $stmt->insert_id;
        
        // Iniciar sesión automáticamente después del registro
        $_SESSION['user_id'] = $new_user_id;
        $_SESSION['user_name'] = $name;
        $_SESSION['user_email'] = $email;
        $_SESSION['logged_in'] = true;

        $response = [
            'success' => true,
            'message' => '¡Registro exitoso! Bienvenido a GIPSY GAMER STORE',
            'user_name' => $name
        ];
    } else {
        throw new Exception("Error al guardar en la base de datos: " . $stmt->error);
    }

    $stmt->close();
    $conn->close();

    echo json_encode($response);

} catch (Exception $e) {
    // Cerrar conexión si está abierta
    if (isset($conn)) {
        $conn->close();
    }
    
    $response = [
        'success' => false,
        'message' => $e->getMessage()
    ];
    echo json_encode($response);
}

exit;
?>