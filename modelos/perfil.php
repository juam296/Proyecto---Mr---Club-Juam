<?php

session_start();
header("Content-Type: application/json; charset=utf-8");

function responderPerfil($codigo, $datos) {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function validarCampoPerfil($datos, $campo, $maximo) {
    if (!isset($datos[$campo]) || !is_string($datos[$campo])) {
        throw new InvalidArgumentException("El campo {$campo} es obligatorio.");
    }

    $valor = trim($datos[$campo]);
    $longitud = preg_match_all('/./us', $valor);
    if ($valor === "" || $longitud === false || $longitud > $maximo) {
        throw new InvalidArgumentException("El campo {$campo} no es valido.");
    }
    return $valor;
}

if (!isset($_SESSION["documento"], $_SESSION["rol"])) {
    responderPerfil(401, ["success" => false, "message" => "Inicia sesión para consultar tu perfil."]);
}

$metodo = $_SERVER["REQUEST_METHOD"];
if (!in_array($metodo, ["GET", "PUT"], true)) {
    responderPerfil(405, ["success" => false, "message" => "Método HTTP no permitido."]);
}

require_once __DIR__ . "/../config/conexion.php";

try {
    $conexion = (new Conexion())->conectar();
    $documentoActual = (string) $_SESSION["documento"];

    if ($metodo === "GET") {
        $consulta = $conexion->prepare(
            "SELECT documento, nombres, apellidos, fechaNacimiento, genero,
                    direccionResidencia, ciudad, telefono, email
             FROM asociados
             WHERE documento = :documento"
        );
        $consulta->execute([":documento" => $documentoActual]);
        $perfil = $consulta->fetch(PDO::FETCH_ASSOC);

        if (!$perfil) {
            responderPerfil(404, ["success" => false, "message" => "No se encontró la información del perfil."]);
        }

        responderPerfil(200, ["success" => true, "perfil" => $perfil]);
    }

    $datosRecibidos = json_decode(file_get_contents("php://input"), true);
    if (!is_array($datosRecibidos) || json_last_error() !== JSON_ERROR_NONE) {
        responderPerfil(400, ["success" => false, "message" => "Los datos enviados no son válidos."]);
    }

    $datos = [
        "documento" => validarCampoPerfil($datosRecibidos, "documento", 20),
        "nombres" => validarCampoPerfil($datosRecibidos, "nombres", 50),
        "apellidos" => validarCampoPerfil($datosRecibidos, "apellidos", 50),
        "fechaNacimiento" => validarCampoPerfil($datosRecibidos, "fechaNacimiento", 10),
        "genero" => validarCampoPerfil($datosRecibidos, "genero", 20),
        "direccionResidencia" => validarCampoPerfil($datosRecibidos, "direccionResidencia", 100),
        "ciudad" => validarCampoPerfil($datosRecibidos, "ciudad", 50),
        "telefono" => validarCampoPerfil($datosRecibidos, "telefono", 20),
        "email" => validarCampoPerfil($datosRecibidos, "email", 100)
    ];

    if (!preg_match('/^[1-9]\d{0,18}$/', $datos["documento"])
        || (strlen($datos["documento"]) === 19 && strcmp($datos["documento"], "9223372036854775807") > 0)) {
        throw new InvalidArgumentException("El documento debe contener solo números y ser válido.");
    }
    if (!filter_var($datos["email"], FILTER_VALIDATE_EMAIL)) {
        throw new InvalidArgumentException("El correo electrónico no es válido.");
    }
    if (!in_array($datos["genero"], ["Femenino", "Masculino", "Otro"], true)) {
        throw new InvalidArgumentException("Selecciona un género válido.");
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $datos["fechaNacimiento"])) {
        throw new InvalidArgumentException("La fecha de nacimiento no es válida.");
    }
    $partesFecha = explode("-", $datos["fechaNacimiento"]);
    if (!checkdate((int) $partesFecha[1], (int) $partesFecha[2], (int) $partesFecha[0])) {
        throw new InvalidArgumentException("La fecha de nacimiento no es válida.");
    }

    $consulta = $conexion->prepare(
        "SELECT 1 FROM asociados
         WHERE (documento = :documento OR email = :email)
           AND documento <> :documentoActual
         LIMIT 1"
    );
    $consulta->execute([
        ":documento" => $datos["documento"],
        ":email" => $datos["email"],
        ":documentoActual" => $documentoActual
    ]);
    if ($consulta->fetchColumn()) {
        responderPerfil(409, ["success" => false, "message" => "El documento o correo ya está registrado por otro asociado."]);
    }

    $consulta = $conexion->prepare(
        "UPDATE asociados
         SET documento = :documento, nombres = :nombres, apellidos = :apellidos,
             fechaNacimiento = :fechaNacimiento, genero = :genero,
             direccionResidencia = :direccionResidencia, ciudad = :ciudad,
             telefono = :telefono, email = :email
         WHERE documento = :documentoActual"
    );
    $consulta->execute([
        ":documento" => $datos["documento"],
        ":nombres" => $datos["nombres"],
        ":apellidos" => $datos["apellidos"],
        ":fechaNacimiento" => $datos["fechaNacimiento"],
        ":genero" => $datos["genero"],
        ":direccionResidencia" => $datos["direccionResidencia"],
        ":ciudad" => $datos["ciudad"],
        ":telefono" => $datos["telefono"],
        ":email" => $datos["email"],
        ":documentoActual" => $documentoActual
    ]);

    $verificar = $conexion->prepare("SELECT 1 FROM asociados WHERE documento = :documento");
    $verificar->execute([":documento" => $datos["documento"]]);
    if (!$verificar->fetchColumn()) {
        responderPerfil(404, ["success" => false, "message" => "No se encontró la información del perfil."]);
    }

    $_SESSION["documento"] = $datos["documento"];
    responderPerfil(200, ["success" => true, "perfil" => $datos]);
} catch (InvalidArgumentException $error) {
    responderPerfil(400, ["success" => false, "message" => $error->getMessage()]);
} catch (PDOException $error) {
    error_log("Error al consultar el perfil del asociado: " . $error->getMessage());
    if ($error->getCode() === "23000") {
        responderPerfil(409, ["success" => false, "message" => "El documento o correo ya está registrado por otro asociado."]);
    }
    responderPerfil(500, ["success" => false, "message" => "No fue posible guardar los cambios del perfil."]);
}
