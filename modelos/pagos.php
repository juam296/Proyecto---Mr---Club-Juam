<?php
session_start();

header("Content-Type: application/json; charset=UTF-8");

require_once __DIR__ . '/../config/conexion.php';

function leerDatosPago()
{
    $datos = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        http_response_code(400);
        throw new Exception('Error al decodificar JSON: ' . json_last_error_msg());
    }
    return is_array($datos) ? $datos : [];
}

function calcularResumenPrestamo($prestamo, $cantidadPagos, $totalPagado)
{
    $totalPagar = round(
        (float) $prestamo['valorPrestamo'] *
        (1 + ((float) $prestamo['tasaInteres'] / 100)),
        2
    );
    $cuotaRegular = round($totalPagar / (int) $prestamo['numeroCuotas'], 2);
    $numeroCuota = $cantidadPagos < (int) $prestamo['numeroCuotas']
        ? $cantidadPagos + 1
        : null;
    $valorCuota = null;

    if ($numeroCuota !== null) {
        $valorCuota = $numeroCuota === (int) $prestamo['numeroCuotas']
            ? round($totalPagar - ($cuotaRegular * ((int) $prestamo['numeroCuotas'] - 1)), 2)
            : $cuotaRegular;
    }

    return [
        'totalPagar' => $totalPagar,
        'totalPagado' => round((float) $totalPagado, 2),
        'valorCuota' => $valorCuota,
        'numeroCuota' => $numeroCuota,
        'saldoPendiente' => max(0, round($totalPagar - (float) $totalPagado, 2))
    ];
}

try {
    if (!isset($_SESSION['documento'], $_SESSION['rol'])) {
        http_response_code(401);
        throw new Exception('Inicia sesión para consultar los pagos.');
    }

    $conexion = (new Conexion())->conectar();
    $metodo = $_SERVER['REQUEST_METHOD'];
    $rol = strtolower($_SESSION['rol']);

    if (!in_array($metodo, ['GET', 'POST'], true)) {
        http_response_code(405);
        throw new Exception('Método HTTP no permitido.');
    }

    if ($metodo === 'GET') {
        $filtroAsociado = $rol === 'admin' ? '' : ' WHERE a.documento = :documento';
        $sqlPrestamos = "SELECT p.idPrestamo, p.idAsociado, p.valorPrestamo,
                                p.tasaInteres, p.numeroCuotas, p.fechaPrestamo,
                                p.estado, CONCAT(a.nombres, ' ', a.apellidos) AS asociado,
                                COUNT(pc.idPago) AS cantidadPagos,
                                COALESCE(SUM(pc.valorCuota), 0) AS totalPagado,
                                DATE_ADD(COALESCE(MAX(pc.fechaPago), p.fechaPrestamo),
                                         INTERVAL 1 MONTH) AS siguientePago
                         FROM prestamos p
                         INNER JOIN asociados a ON a.idAsociado = p.idAsociado
                         LEFT JOIN pagos_cuotas pc ON pc.idPrestamo = p.idPrestamo"
                         . $filtroAsociado . "
                         GROUP BY p.idPrestamo, p.idAsociado, p.valorPrestamo,
                                  p.tasaInteres, p.numeroCuotas, p.fechaPrestamo,
                                  p.estado, a.nombres, a.apellidos
                         ORDER BY p.fechaPrestamo DESC";
        $consulta = $conexion->prepare($sqlPrestamos);
        $parametros = $rol === 'admin' ? [] : [':documento' => $_SESSION['documento']];
        $consulta->execute($parametros);
        $prestamos = $consulta->fetchAll(PDO::FETCH_ASSOC);

        foreach ($prestamos as &$prestamo) {
            $resumen = calcularResumenPrestamo(
                $prestamo,
                (int) $prestamo['cantidadPagos'],
                (float) $prestamo['totalPagado']
            );
            $prestamo = array_merge($prestamo, $resumen);
        }
        unset($prestamo);

        $sqlPagos = "SELECT pc.idPago, pc.valorCuota, pc.fechaPago,
                            pc.idPrestamo, p.valorPrestamo,
                            CONCAT(a.nombres, ' ', a.apellidos) AS asociado
                     FROM pagos_cuotas pc
                     INNER JOIN prestamos p ON p.idPrestamo = pc.idPrestamo
                     INNER JOIN asociados a ON a.idAsociado = p.idAsociado";
        if ($rol !== 'admin') {
            $sqlPagos .= " WHERE a.documento = :documento";
        }
        $sqlPagos .= " ORDER BY pc.fechaPago DESC, pc.idPago DESC";
        $consulta = $conexion->prepare($sqlPagos);
        $consulta->execute($parametros);

        $resultado = [
            'success' => true,
            'rol' => $rol,
            'prestamos' => $prestamos,
            'pagos' => $consulta->fetchAll(PDO::FETCH_ASSOC)
        ];
        echo json_encode($resultado);
        exit;
    }

    if ($rol === 'admin') {
        http_response_code(403);
        throw new Exception('El administrador solo puede consultar el historial de pagos.');
    }

    $datos = leerDatosPago();
    $idPrestamo = filter_var($datos['idPrestamo'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $valorCuota = filter_var($datos['valorCuota'] ?? null, FILTER_VALIDATE_FLOAT);
    $fechaPago = trim((string) ($datos['fechaPago'] ?? ''));

    if ($idPrestamo === false || $valorCuota === false || $valorCuota <= 0) {
        http_response_code(400);
        throw new Exception('El préstamo y el valor del pago son obligatorios.');
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaPago)) {
        http_response_code(400);
        throw new Exception('La fecha del pago no es válida.');
    }
    $partes = explode('-', $fechaPago);
    if (!checkdate((int) $partes[1], (int) $partes[2], (int) $partes[0])) {
        http_response_code(400);
        throw new Exception('La fecha del pago no es válida.');
    }

    $conexion->beginTransaction();
    $sql = "SELECT p.*, a.documento
            FROM prestamos p
            INNER JOIN asociados a ON a.idAsociado = p.idAsociado
            WHERE p.idPrestamo = :idPrestamo
            FOR UPDATE";
    $consulta = $conexion->prepare($sql);
    $consulta->execute([':idPrestamo' => $idPrestamo]);
    $prestamo = $consulta->fetch(PDO::FETCH_ASSOC);

    if (!$prestamo) {
        http_response_code(404);
        throw new Exception('No se encontró el préstamo.');
    }
    if ($prestamo['estado'] !== 'Aprobado' && $prestamo['estado'] !== 'En mora') {
        http_response_code(400);
        throw new Exception('Solo se pueden registrar pagos de préstamos aprobados.');
    }
    if ($rol !== 'admin' && (string) $prestamo['documento'] !== (string) $_SESSION['documento']) {
        http_response_code(403);
        throw new Exception('No puedes registrar pagos de otro asociado.');
    }

    $consulta = $conexion->prepare(
        "SELECT COUNT(*) AS cantidad,
                COALESCE(SUM(valorCuota), 0) AS pagado,
                DATE_ADD(COALESCE(MAX(fechaPago), :fechaPrestamo), INTERVAL 1 MONTH) AS siguientePago
         FROM pagos_cuotas WHERE idPrestamo = :idPrestamo"
    );
    $consulta->execute([
        ':fechaPrestamo' => $prestamo['fechaPrestamo'],
        ':idPrestamo' => $idPrestamo
    ]);
    $estadoPago = $consulta->fetch(PDO::FETCH_ASSOC);

    if ($fechaPago < $estadoPago['siguientePago']) {
        http_response_code(400);
        throw new Exception(
            'La próxima cuota se puede pagar desde el ' . $estadoPago['siguientePago'] . '.'
        );
    }

    if ((int) $estadoPago['cantidad'] >= (int) $prestamo['numeroCuotas']) {
        http_response_code(400);
        throw new Exception('El préstamo ya tiene todas sus cuotas registradas.');
    }

    $resumen = calcularResumenPrestamo(
        $prestamo,
        (int) $estadoPago['cantidad'],
        (float) $estadoPago['pagado']
    );
    if ($resumen['numeroCuota'] === null) {
        http_response_code(400);
        throw new Exception('El préstamo ya tiene todas sus cuotas registradas.');
    }
    if ((int) round($valorCuota * 100) !== (int) round($resumen['valorCuota'] * 100)) {
        http_response_code(400);
        throw new Exception(
            'El valor de la cuota ' . $resumen['numeroCuota'] .
            ' debe ser de ' . number_format($resumen['valorCuota'], 2, ',', '.') . '.'
        );
    }
    if (round($valorCuota, 2) > $resumen['saldoPendiente']) {
        http_response_code(400);
        throw new Exception('El pago excede el saldo pendiente del préstamo.');
    }

    $consulta = $conexion->prepare(
        "INSERT INTO pagos_cuotas (valorCuota, fechaPago, idPrestamo)
         VALUES (:valorCuota, :fechaPago, :idPrestamo)"
    );
    $consulta->execute([
        ':valorCuota' => $valorCuota,
        ':fechaPago' => $fechaPago,
        ':idPrestamo' => $idPrestamo
    ]);

    $nuevoPagado = round((float) $estadoPago['pagado'] + $valorCuota, 2);
    if ($nuevoPagado >= ($resumen['totalPagar'] - 0.01)) {
        $actualizar = $conexion->prepare(
            "UPDATE prestamos SET estado = 'Pagado' WHERE idPrestamo = :idPrestamo"
        );
        $actualizar->execute([':idPrestamo' => $idPrestamo]);
    }
    $conexion->commit();

    echo json_encode([
        'success' => true,
        'mensaje' => 'Pago registrado correctamente.'
    ]);
} catch (PDOException $e) {
    if (isset($conexion) && $conexion->inTransaction()) {
        $conexion->rollBack();
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Error en la base de datos: ' . $e->getMessage()
    ]);
} catch (Exception $e) {
    if (isset($conexion) && $conexion->inTransaction()) {
        $conexion->rollBack();
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
