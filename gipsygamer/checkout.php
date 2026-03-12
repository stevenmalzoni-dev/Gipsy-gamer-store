<?php
// checkout.php
header('Content-Type: application/json; charset=utf-8');
session_start();

// En producción conviene no mostrar errores en pantalla.
// Para desarrollo pon ini_set('display_errors',1) y error_reporting(E_ALL).
ini_set('display_errors', 0);
error_reporting(E_ALL);

function errorJson($message, $code = 400) {
    http_response_code($code);
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        errorJson('Método no permitido. Use POST.', 405);
    }

    // ====== Soporte para JSON y para data de formulario ======
    $raw = file_get_contents('php://input');
    $input = null;

    // Si hay $_POST (form submit) preferirlo
    if (!empty($_POST)) {
        $input = $_POST;
        // Si carrito viene como JSON string, decodificarlo
        if (isset($input['carrito']) && is_string($input['carrito'])) {
            $decoded = json_decode($input['carrito'], true);
            if (is_array($decoded)) $input['carrito'] = $decoded;
        }
    } else {
        // Intentar parsear JSON raw
        if (!empty($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $input = $decoded;
            } else {
                // intentar parsear form-encoded por si el body viene así
                parse_str($raw, $parsed);
                if (!empty($parsed)) $input = $parsed;
            }
        }
    }

    if ($input === null) {
        errorJson('Datos de entrada inválidos o vacíos. Asegúrese de enviar JSON o form-data.', 400);
    }

    // ====== Campos requeridos (ajustar si algunos pueden faltar) ======
    $requiredFields = [
        'nombre_completo', 'email', 'direccion', 'ciudad', 'telefono',
        'numero_tarjeta', 'nombre_tarjeta', 'expiracion_tarjeta',
        // 'cvc_tarjeta', // NO se recomienda almacenar CVC en base de datos (por PCI)
        'carrito', 'total'
    ];

    foreach ($requiredFields as $field) {
        if (!isset($input[$field]) || $input[$field] === '' || $input[$field] === null) {
            errorJson("El campo $field es obligatorio.", 400);
        }
    }

    // Validar email
    if (!filter_var($input['email'], FILTER_VALIDATE_EMAIL)) {
        errorJson('Formato de email inválido.', 400);
    }

    // Validaciones simples de carrito y total
    if (!is_array($input['carrito'])) {
        // si viene como string JSON intentar decodificar
        $carritoDecoded = json_decode($input['carrito'], true);
        if (is_array($carritoDecoded)) {
            $input['carrito'] = $carritoDecoded;
        } else {
            errorJson('El campo carrito debe ser un array de items.', 400);
        }
    }

    $total = floatval($input['total']);
    if ($total <= 0) errorJson('Total inválido.', 400);

    // ====== Sanitizar / preparar variables ======
    $usuario_id = isset($_SESSION['user_id']) ? intval($_SESSION['user_id']) : 0; // 0 = invitado
    $nombre_completo = trim($input['nombre_completo']);
    $email = trim($input['email']);
    $direccion = trim($input['direccion']);
    $ciudad = trim($input['ciudad']);
    $telefono = trim($input['telefono']);
    $metodo_pago = 'tarjeta_credito';

    // Guardar SOLO últimos 4 dígitos de la tarjeta (y NO almacenar CVC por seguridad)
    $raw_numero = preg_replace('/\D/', '', $input['numero_tarjeta']);
    $numero_tarjeta_last4 = strlen($raw_numero) >= 4 ? substr($raw_numero, -4) : $raw_numero;
    $nombre_tarjeta = trim($input['nombre_tarjeta']);
    $expiracion_tarjeta = trim($input['expiracion_tarjeta']);
    // $cvc = trim($input['cvc_tarjeta']); // no almacenar

    $carrito = $input['carrito'];

    // ====== Conexión BD ======
    $servername = "localhost";
    $username = "root";
    $password_db = "";
    $dbname = "gipsy_gamer_store";

    $conn = new mysqli($servername, $username, $password_db, $dbname);
    if ($conn->connect_error) {
        errorJson('Error conectando a la base de datos: ' . $conn->connect_error, 500);
    }
    $conn->set_charset('utf8mb4');

    // ====== Transacción ======
    $conn->begin_transaction();

    try {
        // Insertar orden (NO almacenamos CVC ni número completo)
        $sql = "INSERT INTO ordenes (
            usuario_id, nombre_completo, email, direccion, ciudad, telefono,
            metodo_pago, numero_tarjeta_last4, nombre_tarjeta, expiracion_tarjeta, total
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

        $stmt = $conn->prepare($sql);
        if (!$stmt) throw new Exception("Error preparando orden: " . $conn->error);

        // tipos: i (usuario_id), s x9, d (total) -> "isssssssssd" (1 i + 9 s + 1 d = 11)
        $stmt->bind_param(
            "isssssssssd",
            $usuario_id, $nombre_completo, $email, $direccion, $ciudad, $telefono,
            $metodo_pago, $numero_tarjeta_last4, $nombre_tarjeta, $expiracion_tarjeta, $total
        );

        if (!$stmt->execute()) {
            throw new Exception("Error ejecutando inserción orden: " . $stmt->error);
        }

        $orden_id = $conn->insert_id;
        $stmt->close();

        // Insertar items
        $sql_item = "INSERT INTO orden_items (orden_id, producto_id, producto_nombre, producto_precio, cantidad) VALUES (?, ?, ?, ?, ?)";
        $stmt_item = $conn->prepare($sql_item);
        if (!$stmt_item) throw new Exception("Error preparando items: " . $conn->error);

        foreach ($carrito as $item) {
            // validar campos del item
            if (!isset($item['id']) || !isset($item['name']) || !isset($item['price'])) {
                throw new Exception("Item inválido en carrito.");
            }

            $producto_id = intval($item['id']);
            $producto_nombre = $item['name'];
            // normalizar precio (acepta formatos como "U$D 1,299.00" o "1299")
            $precio_raw = is_string($item['price']) ? str_replace(['U$D', 'U$', '$', ',', ' '], '', $item['price']) : $item['price'];
            $producto_precio = floatval($precio_raw);
            $cantidad = isset($item['quantity']) ? intval($item['quantity']) : (isset($item['qty']) ? intval($item['qty']) : 1);
            if ($cantidad <= 0) $cantidad = 1;

            $stmt_item->bind_param("iisdi", $orden_id, $producto_id, $producto_nombre, $producto_precio, $cantidad);
            if (!$stmt_item->execute()) {
                throw new Exception("Error insertando item: " . $stmt_item->error);
            }
        }

        $stmt_item->close();

        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => 'Compra realizada con éxito',
            'orden_id' => $orden_id
        ]);
        exit;

    } catch (Exception $ex) {
        $conn->rollback();
        error_log("Error checkout: " . $ex->getMessage());
        errorJson("Error procesando la orden: " . $ex->getMessage(), 500);
    }

} catch (Exception $e) {
    error_log("Error general checkout: " . $e->getMessage());
    errorJson($e->getMessage(), 500);
}
