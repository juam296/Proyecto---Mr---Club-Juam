<?php
session_start();

header("Content-Type: application/json; charset=UTF-8");

function leerDatos() {
    $datos = json_decode(file_get_contents("php://input"), true);
    if(json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(400);
        throw new Exception("Error al decodificar JSON: " . json_last_error_msg());
    }
    return $datos;
}

function validarActividad($datos){

    $nombre = $datos['nombreActividad'] ?? null;
    $fecha = $datos['fechaEvento'] ?? null;
    $municipio = $datos['municipio'] ?? null;

    if(!is_string($nombre)|| trim($nombre) ==="" || strlen($nombre) > 100 || !is_string($municipio) || trim($municipio) === "" || strlen($municipio) > 50) {
        http_response_code(400);
        throw new Exception("Ingresa un nombre y municipio válidos");   
    }
    return[
        "nombreActividad" => trim($nombre),
        "fechaEvento" => $fecha,
        "municipio" => trim($municipio)
    ];
}

function validarId($id){
    $idActividad=filter_var($id,FILTER_VALIDATE_INT,["options" =>["min_range" => 1]]);
    if ($idActividad === false){
        http_response_code(400);
        throw new Exception ("El identificador de la actividad no es válido");
    }
    return $idActividad;
}

try{
    if (!isset($_SESSION["documento"],$_SESSION["rol"])) {
        http_response_code(401);
        throw new Exception("Inicia sesión para consultar las actividades.");
    }

    $metodo = $_SERVER["REQUEST_METHOD"];
    if (!IN_ARRAY($metodo, ["GET", "POST", "PUT", "DELETE"],true)){
        http_response_code(405);
        throw new Exception("Metodo HTTP no permitido");
    }

    if(in_array($metodo, ["PUT", "DELETE"], true) && strtolower($_SESSION["rol"]) !== "admin"){
        http_response_code(403);
        throw new Exception("No tienes permisos para realizar esta acción");
    }

    require_once __DIR__ . "/Actividad.php";
    $actividad = new Actividad();
    $conexion = (new Conexion())->conectar();

    $consultaAsociado = $conexion->prepare(
        "SELECT idAsociado FROM asociados WHERE documento = :documento"
    );
    $consultaAsociado->execute([':documento' => $_SESSION['documento']]);
    $idAsociadoSesion = $consultaAsociado->fetchColumn();

    switch($metodo){
        case "GET":
            $actividades = $actividad->obtenerActividades();
            foreach ($actividades as &$actividadItem) {
                $consultaParticipantes = $conexion->prepare(
                    "SELECT COUNT(*) FROM actividades_asociado WHERE idActividad = :idActividad"
                );
                $consultaParticipantes->execute([':idActividad' => $actividadItem['idActividad']]);
                $actividadItem['cantidadParticipantes'] = (int) $consultaParticipantes->fetchColumn();

                $participa = false;
                if ($idAsociadoSesion) {
                    $consultaParticipa = $conexion->prepare(
                        "SELECT 1 FROM actividades_asociado
                         WHERE idActividad = :idActividad AND idAsociado = :idAsociado"
                    );
                    $consultaParticipa->execute([
                        ':idActividad' => $actividadItem['idActividad'],
                        ':idAsociado' => $idAsociadoSesion
                    ]);
                    $participa = (bool) $consultaParticipa->fetchColumn();
                }
                $actividadItem['participa'] = $participa;
            }
            unset($actividadItem);
            $resultado= [
                "success" => true,
                "rol" => $_SESSION["rol"],
                "actividades" => $actividades
            ];
            http_response_code(200);
            break;
        case "POST":
            $datosRecibidos = leerDatos();
            $accion = $datosRecibidos['accion'] ?? null;

            if ($accion === 'participar') {
                if (!$idAsociadoSesion) {
                    http_response_code(400);
                    throw new Exception("No se encontró el asociado autenticado.");
                }
                $idActividad = validarId($datosRecibidos['idActividad'] ?? null);
                $actividadExistente = $actividad->obtenerActividadPorId($idActividad);
                if (!$actividadExistente) {
                    http_response_code(404);
                    throw new Exception("No se encontró la actividad.");
                }
                if (($actividadExistente['estado'] ?? 'Programada') === 'Finalizada') {
                    http_response_code(400);
                    throw new Exception("La actividad ya finalizó.");
                }

                $conexion->beginTransaction();
                $consultaParticipacion = $conexion->prepare(
                    "SELECT 1 FROM actividades_asociado
                     WHERE idActividad = :idActividad AND idAsociado = :idAsociado"
                );
                $consultaParticipacion->execute([
                    ':idActividad' => $idActividad,
                    ':idAsociado' => $idAsociadoSesion
                ]);
                if ($consultaParticipacion->fetchColumn()) {
                    $conexion->rollBack();
                    http_response_code(400);
                    throw new Exception("Ya estás registrado en esta actividad.");
                }
                $consultaRegistrar = $conexion->prepare(
                    "INSERT INTO actividades_asociado (idAsociado, idActividad)
                     VALUES (:idAsociado, :idActividad)"
                );
                $consultaRegistrar->execute([
                    ':idAsociado' => $idAsociadoSesion,
                    ':idActividad' => $idActividad
                ]);
                $conexion->commit();
                $resultado = [
                    "success" => true,
                    "mensaje" => "Participación registrada correctamente."
                ];
                http_response_code(201);
            } elseif ($accion === 'finalizar') {
                if ($_SESSION['rol'] !== 'admin') {
                    http_response_code(403);
                    throw new Exception("Solo el administrador puede finalizar actividades.");
                }
                $idActividad = validarId($datosRecibidos['idActividad'] ?? null);
                $totalRecaudado = filter_var(
                    $datosRecibidos['totalRecaudado'] ?? null,
                    FILTER_VALIDATE_FLOAT
                );
                if ($totalRecaudado === false || $totalRecaudado < 0) {
                    http_response_code(400);
                    throw new Exception("El total recaudado no es válido.");
                }

                $actividadExistente = $actividad->obtenerActividadPorId($idActividad);
                if (!$actividadExistente) {
                    http_response_code(404);
                    throw new Exception("No se encontró la actividad.");
                }
                if (($actividadExistente['estado'] ?? 'Programada') === 'Finalizada') {
                    http_response_code(400);
                    throw new Exception("La actividad ya fue finalizada.");
                }

                $conexion->beginTransaction();
                $consultaParticipantes = $conexion->prepare(
                    "SELECT idParticipacion FROM actividades_asociado WHERE idActividad = :idActividad"
                );
                $consultaParticipantes->execute([':idActividad' => $idActividad]);
                $participantes = $consultaParticipantes->fetchAll(PDO::FETCH_COLUMN);

                $fondoClub = $totalRecaudado * 0.5;
                $porParticipante = count($participantes) > 0
                    ? ($totalRecaudado * 0.5) / count($participantes)
                    : 0;

                $actualizarParticipante = $conexion->prepare(
                    "UPDATE actividades_asociado
                     SET valorRecibido = :valorRecibido
                     WHERE idActividad = :idActividad"
                );
                $actualizarParticipante->execute([
                    ':valorRecibido' => $porParticipante,
                    ':idActividad' => $idActividad
                ]);
                $actualizarActividad = $conexion->prepare(
                    "UPDATE actividades
                     SET totalRecaudado = :totalRecaudado,
                         fondoClub = :fondoClub,
                         estado = 'Finalizada'
                     WHERE idActividad = :idActividad"
                );
                $actualizarActividad->execute([
                    ':totalRecaudado' => $totalRecaudado,
                    ':fondoClub' => $fondoClub,
                    ':idActividad' => $idActividad
                ]);
                $conexion->commit();

                $resultado = [
                    "success" => true,
                    "mensaje" => "Actividad finalizada y fondos distribuidos.",
                    "fondoClub" => $fondoClub,
                    "porParticipante" => $porParticipante
                ];
                http_response_code(200);
            } else {
                if (strtolower($_SESSION["rol"]) !== "admin") {
                    http_response_code(403);
                    throw new Exception("Solo el administrador puede crear actividades.");
                }
                $datos = validarActividad(leerDatos());
                $actividad->guardar($datos);
                $resultado = [
                    "success" => true,
                    "message" => "Actividad creada exitosamente"
                ];
                http_response_code(201);
            }
            break;
        case "PUT":
            $datos=leerDatos();
            $datos["idActividad"]=validarId($datos["idActividad"] ?? null);
            $datos = array_merge($datos,validarActividad($datos));
            $datos["totalRecaudado"] = $datos["totalRecaudado"] ?? null;
            
            if(!$actividad->editar($datos)){
                http_response_code(404);
                throw new Exception("No se escontró la actividad");
            }
            $resultado = [
                "success" => true,
                "mensaje" => "Actividad actualizada correctamente"
            ];
            http_response_code(200);
            break;
        case "DELETE":
            $datos=leerDatos();
            $idActividad = validarId($datos["idActividad"] ?? null);
            
            if(!$actividad->eliminar($idActividad)){
                http_response_code(404);
                throw new Exception("No se escontró la actividad");
            }
            $resultado = [
                "success" => true,
                "mensaje" => "Actividad eliminada correctamente"
            ];
            http_response_code(200);
            break;
    }
    echo json_encode($resultado);
    
}catch(PDOException $e){
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Error en la base de datos: " . $e->getMessage()

    ]);
}catch (Exception $e) {
    echo json_encode([
        "success" => false,
        "message" => $e->getMessage()
    ]);
}