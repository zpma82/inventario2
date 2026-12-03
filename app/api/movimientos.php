<?php
// =============================================================
// INVENTARIO IT -- API de movimientos
// GET  /api/movimientos.php?equipo_id=X  → historial de un equipo
// GET  /api/movimientos.php              → últimos 200 movimientos
// POST /api/movimientos.php              → registrar movimiento
//      tipo='separacion' + lineas[]      → distribuir en varias ubicaciones
//      tipo='ubicacion' + almacen_destino_id [+ cantidad_traslado] → trasladar unidades a OTRO almacén
// =============================================================
require_once 'config.php';
require_once __DIR__ . '/historial_lib.php';
require_once __DIR__ . '/almacen_lib.php';

$pdo    = getPDO();
$method = $_SERVER['REQUEST_METHOD'];
$ses    = almacenSesion($pdo);

if ($method === 'GET') {
    $equipo_id = isset($_GET['equipo_id']) ? (int)$_GET['equipo_id'] : null;

    $sql = "
        SELECT m.*,
               e.nombre  AS empleado,
               c.nombre  AS cliente,
               p.nombre  AS proveedor,
               CONCAT(IF(uo.almacen_id <> m.almacen_id, CONCAT(ao.codigo,':'), ''), uo.calle,'-',uo.lado,'-',uo.hueco,'-',uo.altura) AS ubicacion_origen,
               CONCAT(IF(u.almacen_id  <> m.almacen_id, CONCAT(an.codigo,':'), ''), u.calle,'-',u.lado,'-',u.hueco,'-',u.altura)     AS ubicacion_nueva
        FROM   movimientos m
        LEFT JOIN empleados   e  ON e.id  = m.empleado_id
        LEFT JOIN clientes    c  ON c.id  = m.cliente_id
        LEFT JOIN proveedores p  ON p.id  = m.proveedor_id
        LEFT JOIN ubicaciones uo ON uo.id = m.ubicacion_origen_id
        LEFT JOIN ubicaciones u  ON u.id  = m.ubicacion_id
        LEFT JOIN almacenes   ao ON ao.id = uo.almacen_id
        LEFT JOIN almacenes   an ON an.id = u.almacen_id
    ";
    $almL = almacenLectura($pdo, $ses);
    if ($equipo_id) {
        $stmt = $pdo->prepare($sql . " WHERE m.almacen_id = ? AND m.equipo_id = ? ORDER BY m.fecha DESC");
        $stmt->execute([$almL, $equipo_id]);
    } else {
        $stmt = $pdo->prepare($sql . " WHERE m.almacen_id = ? ORDER BY m.fecha DESC LIMIT 200");
        $stmt->execute([$almL]);
    }
    responder($stmt->fetchAll());

} elseif ($method === 'POST') {
    $d         = leerBody();
    $equipo_id = (int)($d['equipo_id'] ?? 0);
    $tipo      = $d['tipo'] ?? '';

    if (!$equipo_id) {
        responder(['error' => 'equipo_id requerido'], 400);
    }

    // Se mueve stock del almacén de trabajo y con ubicaciones de ese mismo almacén...
    $alm = almacenEscritura($ses, $pdo);
    almacenExigirEquipo($pdo, $equipo_id, $alm);

    // ...salvo en un TRASLADO a otro almacén (tipo 'ubicacion' + almacen_destino_id),
    // donde la ubicación nueva pertenece al almacén de destino.
    $almDest    = (int)($d['almacen_destino_id'] ?? 0);
    $esTraslado = $tipo === 'ubicacion' && $almDest > 0 && $almDest !== $alm;

    $idsUb = [];
    foreach (($d['lineas'] ?? []) as $l) { $idsUb[] = $l['id'] ?? 0; }
    if (!empty($d['ubicacion_id']) && !$esTraslado) $idsUb[] = $d['ubicacion_id'];
    almacenExigirUbicaciones($pdo, $idsUb, $alm);

    if ($esTraslado) {
        if (!in_array($ses['rol'] ?? '', ['admin', 'tecnico', 'usuario'], true)) {
            responder(['error' => 'Tu usuario no puede trasladar material entre almacenes'], 403);
        }
        if (!almacenExiste($pdo, $almDest)) responder(['error' => 'Almacén de destino no válido'], 400);
        if (empty($d['ubicacion_id'])) responder(['error' => 'Indica la ubicación de destino'], 400);
        almacenExigirUbicaciones($pdo, [$d['ubicacion_id']], $almDest);
    }

    // Copia del nombre y la serie: el historial se conserva aunque el equipo se elimine
    [$eqNombre, $eqSerie, $eqCat, $eqNotas] = historialInstantanea($pdo, $equipo_id);

    // ── Tipo especial: separación en múltiples ubicaciones ──────
    if ($tipo === 'separacion') {
        $lineas      = $d['lineas'] ?? [];
        $filaEstado  = $d['fila_estado'] ?? null;   // estado de la línea origen que se divide


        if (empty($lineas)) {
            responder(['error' => 'Debes indicar al menos una línea de ubicación'], 400);
        }

        // Stock de la línea origen (equipo + estado concreto)
        if ($filaEstado) {
            $q = $pdo->prepare("
                SELECT COALESCE(SUM(eu.cantidad), 0)
                FROM equipo_ubicaciones eu
                WHERE eu.equipo_id = ? AND eu.estado = ?
            ");
            $q->execute([$equipo_id, $filaEstado]);
        } else {
            // Fallback: stock total del equipo
            $q = $pdo->prepare("SELECT cantidad FROM equipos WHERE id = ?");
            $q->execute([$equipo_id]);
        }
        $stock = (int)$q->fetchColumn();

        $suma = array_sum(array_column($lineas, 'cantidad'));
        if ($suma !== $stock) {
            responder(['error' => "La suma de unidades ({$suma}) no coincide con el stock de esta línea ({$stock})"], 409);
        }

        $pdo->beginTransaction();
        try {
            // Capturar ubicación origen ANTES de borrar
            $qOrigSep = $filaEstado
                ? $pdo->prepare("SELECT ubicacion_id FROM equipo_ubicaciones WHERE equipo_id=? AND estado=? ORDER BY id LIMIT 1")
                : $pdo->prepare("SELECT ubicacion_id FROM equipos WHERE id=?");
            $filaEstado
                ? $qOrigSep->execute([$equipo_id, $filaEstado])
                : $qOrigSep->execute([$equipo_id]);
            $ubicOrigenSep = $qOrigSep->fetchColumn() ?: null;

            // Eliminar SOLO las líneas del estado origen de este equipo
            if ($filaEstado) {
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id = ? AND estado = ?")
                    ->execute([$equipo_id, $filaEstado]);
            } else {
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id = ?")
                    ->execute([$equipo_id]);
            }

            // Mapa explícito de estados: tolerante a NFD/NFC y mayúsculas
            $mapaEstados = [
                'activo'        => 'Activo',
                'en reparación' => 'En reparación',
                'en reparacion' => 'En reparación',
                'baja'          => 'Baja',
            ];

            // Validar y normalizar estados antes de tocar la BD
            $lineasNorm = [];
            foreach ($lineas as $l) {
                $uid  = (int)($l['id'] ?? 0);
                $cant = (int)($l['cantidad'] ?? 0);
                $estRaw  = trim((string)($l['estado'] ?? 'Activo'));
                $estNorm = $mapaEstados[mb_strtolower($estRaw, 'UTF-8')] ?? null;
                if ($estNorm === null) {
                    throw new Exception("Estado inválido: '{$estRaw}'. Permitidos: Activo, En reparación, Baja");
                }
                if ($uid > 0 && $cant > 0) {
                    $lineasNorm[] = ['uid' => $uid, 'cant' => $cant, 'est' => $estNorm];
                }
            }

            // Distribuir cada línea destino:
            // - Si ya existe (ubic+estado), sumar cantidad
            // - Si no existe, insertar nueva fila
            $stmtExiste = $pdo->prepare("
                SELECT id, cantidad FROM equipo_ubicaciones
                WHERE equipo_id = ? AND ubicacion_id = ? AND estado = ?
            ");
            $stmtSuma = $pdo->prepare("
                UPDATE equipo_ubicaciones SET cantidad = cantidad + ?
                WHERE equipo_id = ? AND ubicacion_id = ? AND estado = ?
            ");
            $stmtIns = $pdo->prepare("
                INSERT INTO equipo_ubicaciones (equipo_id, ubicacion_id, cantidad, estado)
                VALUES (?,?,?,?)
            ");
            foreach ($lineasNorm as $ln) {
                $stmtExiste->execute([$equipo_id, $ln['uid'], $ln['est']]);
                $existente = $stmtExiste->fetch();
                if ($existente) {
                    $stmtSuma->execute([$ln['cant'], $equipo_id, $ln['uid'], $ln['est']]);
                } else {
                    $stmtIns->execute([$equipo_id, $ln['uid'], $ln['cant'], $ln['est']]);
                }
            }

            // Recalcular cantidad total del equipo y ubicacion_id legacy
            $pdo->prepare("
                UPDATE equipos
                SET cantidad     = (SELECT COALESCE(SUM(cantidad),0) FROM equipo_ubicaciones WHERE equipo_id = ?),
                    ubicacion_id = (SELECT ubicacion_id FROM equipo_ubicaciones WHERE equipo_id = ? ORDER BY id LIMIT 1)
                WHERE id = ?
            ")->execute([$equipo_id, $equipo_id, $equipo_id]);

            // Historial: una fila por cada línea que cambia de ubicación,
            // con su cantidad (las unidades que se quedan en el origen no se registran)
            $stmtHist = $pdo->prepare("
                INSERT INTO movimientos (equipo_id, equipo_nombre, equipo_serie, equipo_categoria, equipo_notas, empleado_id, tipo, cantidad, ubicacion_origen_id, ubicacion_id, almacen_id)
                VALUES (?, ?, ?, ?, ?, ?, 'separacion', ?, ?, ?, ?)
            ");
            $movIds = [];
            foreach ($lineasNorm as $ln) {
                if ($ubicOrigenSep !== null && (int)$ln['uid'] === (int)$ubicOrigenSep) continue;
                $stmtHist->execute([$equipo_id, $eqNombre, $eqSerie, $eqCat, $eqNotas, $d['empleado_id'] ?? null, $ln['cant'], $ubicOrigenSep, $ln['uid'], $alm]);
                $movIds[] = (int)$pdo->lastInsertId();
            }
            // Si ninguna línea cambió de ubicación (p. ej. solo cambió el estado), dejar constancia igualmente
            if (!$movIds && !empty($lineasNorm)) {
                $stmtHist->execute([$equipo_id, $eqNombre, $eqSerie, $eqCat, $eqNotas, $d['empleado_id'] ?? null, array_sum(array_column($lineasNorm, 'cant')), $ubicOrigenSep, $lineasNorm[0]['uid'], $alm]);
                $movIds[] = (int)$pdo->lastInsertId();
            }

            $pdo->commit();
            historialCsvAnadir($pdo, $movIds);
            responder(['mensaje' => 'Separación de ubicaciones guardada'], 201);
        } catch (Exception $e) {
            $pdo->rollBack();
            responder(['error' => 'Error en la transacción: ' . $e->getMessage()], 500);
        }
        return;
    }

    // ── Traslado de una línea a otro almacén ─────────────────────
    if ($esTraslado) {
        trasladarEquipo($pdo, $d, $equipo_id, $alm, $almDest, [$eqNombre, $eqSerie, $eqCat, $eqNotas]);
        return;
    }

    // ── Tipos estándar: suma, resta, ubicacion ───────────────────
    if (!in_array($tipo, ['suma', 'resta', 'ubicacion'])) {
        responder(['error' => 'Tipo de movimiento inválido'], 400);
    }

    $filaEstado = $d['fila_estado'] ?? null;   // estado de la fila concreta

    if ($tipo !== 'ubicacion') {
        $cantidad = (int)($d['cantidad'] ?? 0);
        if ($cantidad < 1) responder(['error' => 'Cantidad inválida'], 400);

        if ($tipo === 'resta') {
            // Verificar stock de la fila concreta
            if ($filaEstado) {
                $q = $pdo->prepare("SELECT COALESCE(SUM(cantidad),0) FROM equipo_ubicaciones WHERE equipo_id=? AND estado=?");
                $q->execute([$equipo_id, $filaEstado]);
                $stockFila = (int)$q->fetchColumn();
                // Si no hay líneas en equipo_ubicaciones, caer al stock global
                if ($stockFila === 0) {
                    $q2 = $pdo->prepare("SELECT cantidad FROM equipos WHERE id=?");
                    $q2->execute([$equipo_id]);
                    $stockFila = (int)$q2->fetchColumn();
                }
            } else {
                $q = $pdo->prepare("SELECT cantidad FROM equipos WHERE id=?");
                $q->execute([$equipo_id]);
                $stockFila = (int)$q->fetchColumn();
            }
            if ($stockFila < $cantidad) {
                responder(['error' => "Stock insuficiente en esta línea. Disponible: {$stockFila} uds."], 409);
            }
        }
    } else {
        $cantidad = 0;
    }

    $pdo->beginTransaction();
    try {
        // Capturar ubicación origen ANTES de modificar
        if ($filaEstado) {
            $qOrig = $pdo->prepare("
                SELECT ubicacion_id FROM equipo_ubicaciones
                WHERE equipo_id=? AND estado=? ORDER BY id LIMIT 1
            ");
            $qOrig->execute([$equipo_id, $filaEstado]);
        } else {
            $qOrig = $pdo->prepare("SELECT ubicacion_id FROM equipos WHERE id=?");
            $qOrig->execute([$equipo_id]);
        }
        $ubicacionOrigenId = $qOrig->fetchColumn() ?: null;

        if ($tipo === 'suma') {
            // Sumar al equipo_ubicaciones de la fila concreta si existe, si no al total
            $cq = $pdo->prepare("SELECT COUNT(*) FROM equipo_ubicaciones WHERE equipo_id=?");
            $cq->execute([$equipo_id]);
            $nLineas = (int)$cq->fetchColumn();

            if ($nLineas >= 1 && $filaEstado) {
                // Sumar en la línea o líneas con ese estado
                $pdo->prepare("
                    UPDATE equipo_ubicaciones SET cantidad = cantidad + ?
                    WHERE equipo_id = ? AND estado = ?
                ")->execute([$cantidad, $equipo_id, $filaEstado]);
            } elseif ($nLineas === 1) {
                $pdo->prepare("UPDATE equipo_ubicaciones SET cantidad = cantidad + ? WHERE equipo_id = ?")
                    ->execute([$cantidad, $equipo_id]);
            }
            // Recalcular total en equipos
            $pdo->prepare("
                UPDATE equipos
                SET cantidad = (SELECT COALESCE(SUM(eu.cantidad),0) FROM equipo_ubicaciones eu WHERE eu.equipo_id = ?)
                WHERE id = ?
            ")->execute([$equipo_id, $equipo_id]);
            // Si no hay líneas en ubic, sumar directamente al total
            if ($nLineas === 0) {
                $pdo->prepare("UPDATE equipos SET cantidad = cantidad + ? WHERE id = ?")
                    ->execute([$cantidad, $equipo_id]);
            }

        } elseif ($tipo === 'resta') {
            $cq = $pdo->prepare("SELECT COUNT(*) FROM equipo_ubicaciones WHERE equipo_id=?");
            $cq->execute([$equipo_id]);
            $nLineas = (int)$cq->fetchColumn();

            if ($nLineas >= 1 && $filaEstado) {
                $pdo->prepare("
                    UPDATE equipo_ubicaciones SET cantidad = cantidad - ?
                    WHERE equipo_id = ? AND estado = ?
                ")->execute([$cantidad, $equipo_id, $filaEstado]);
                // Limpiar líneas en 0
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id=? AND cantidad<=0")
                    ->execute([$equipo_id]);
            } elseif ($nLineas === 1) {
                $pdo->prepare("UPDATE equipo_ubicaciones SET cantidad = cantidad - ? WHERE equipo_id = ?")
                    ->execute([$cantidad, $equipo_id]);
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id=? AND cantidad<=0")
                    ->execute([$equipo_id]);
            }
            // Recalcular total
            $pdo->prepare("UPDATE equipos SET cantidad = cantidad - ? WHERE id = ?")
                ->execute([$cantidad, $equipo_id]);

        } elseif ($tipo === 'ubicacion') {
            $uid = $d['ubicacion_id'] ?? null;

            if ($filaEstado) {
                // Cambiar ubicación solo de las líneas con este estado
                // Obtener cantidad total de las líneas de este estado
                $q = $pdo->prepare("SELECT COALESCE(SUM(cantidad),0) FROM equipo_ubicaciones WHERE equipo_id=? AND estado=?");
                $q->execute([$equipo_id, $filaEstado]);
                $cantFila = (int)$q->fetchColumn();
                if ($cantFila === 0) {
                    // Sin líneas propias: usar stock total
                    $q2 = $pdo->prepare("SELECT cantidad FROM equipos WHERE id=?");
                    $q2->execute([$equipo_id]);
                    $cantFila = (int)$q2->fetchColumn();
                }
                $cantidad = $cantFila;   // unidades que se mueven (para el historial)
                // Eliminar líneas de este estado
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id=? AND estado=?")
                    ->execute([$equipo_id, $filaEstado]);
                // Insertar la nueva línea
                if ($uid) {
                    // Borrar primero para evitar duplicados (ya se hizo DELETE arriba)
                    $pdo->prepare("
                        INSERT INTO equipo_ubicaciones (equipo_id, ubicacion_id, cantidad, estado)
                        VALUES (?,?,?,?)
                    ")->execute([$equipo_id, (int)$uid, $cantFila, $filaEstado]);
                }
            } else {
                // Sin estado específico: mover TODO el equipo
                $q = $pdo->prepare("SELECT cantidad FROM equipos WHERE id=?");
                $q->execute([$equipo_id]);
                $stock = (int)$q->fetchColumn();
                $cantidad = $stock;      // unidades que se mueven (para el historial)
                $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id=?")
                    ->execute([$equipo_id]);
                if ($uid) {
                    $estActual = $pdo->prepare("SELECT estado FROM equipos WHERE id=?");
                    $estActual->execute([$equipo_id]);
                    $est = $estActual->fetchColumn() ?: 'Activo';
                    $pdo->prepare("
                        INSERT INTO equipo_ubicaciones (equipo_id, ubicacion_id, cantidad, estado)
                        VALUES (?,?,?,?)
                    ")->execute([$equipo_id, (int)$uid, $stock, $est]);
                }
            }
            // Actualizar ubicacion_id legacy
            $pdo->prepare("
                UPDATE equipos
                SET ubicacion_id = (SELECT ubicacion_id FROM equipo_ubicaciones WHERE equipo_id=? ORDER BY id LIMIT 1)
                WHERE id=?
            ")->execute([$equipo_id, $equipo_id]);
        }

        $pdo->prepare("
            INSERT INTO movimientos (equipo_id, equipo_nombre, equipo_serie, equipo_categoria, equipo_notas, empleado_id, tipo, cantidad, cliente_id, proveedor_id, ubicacion_origen_id, ubicacion_id, almacen_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $equipo_id,
            $eqNombre,
            $eqSerie,
            $eqCat,
            $eqNotas,
            $d['empleado_id']  ?? null,
            $tipo,
            $cantidad,
            $d['cliente_id']   ?? null,
            $d['proveedor_id'] ?? null,
            $ubicacionOrigenId,
            $d['ubicacion_id'] ?? null,
            $alm,
        ]);
        $movId = (int)$pdo->lastInsertId();

        $pdo->commit();
        historialCsvAnadir($pdo, [$movId]);
        responder(['mensaje' => 'Movimiento registrado'], 201);
    } catch (Exception $e) {
        $pdo->rollBack();
        responder(['error' => 'Error en la transacción: ' . $e->getMessage()], 500);
    }
} else {
    responder(['error' => 'Método no permitido'], 405);
}

// =============================================================
// Traslado de una línea (equipo + estado) a OTRO almacén.
//
// Se mueven las unidades pedidas (cantidad_traslado; por defecto todas las
// de la línea) a la ubicación elegida del almacén de destino:
//  · si en el destino ya existe el mismo producto (nombre, categoría,
//    subcategoría y nº de serie) → se suman las unidades a ese equipo;
//  · si no existe y se traslada TODO el stock del equipo → el propio
//    equipo pasa al almacén de destino (conserva id, notas y datos);
//  · si no existe y en el origen quedan unidades (otras o de otros
//    estados) → se crea una copia del equipo en el destino con la parte
//    trasladada.
// En el historial quedan dos movimientos: uno en cada almacén.
// =============================================================
function trasladarEquipo(PDO $pdo, array $d, int $equipoId, int $almOrigen, int $almDest, array $inst): void {
    [$eqNombre, $eqSerie, $eqCat, $eqNotas] = $inst;
    $ubicDest = (int)$d['ubicacion_id'];

    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare("SELECT * FROM equipos WHERE id = ? FOR UPDATE");
        $q->execute([$equipoId]);
        $eq = $q->fetch();
        if (!$eq) throw new Exception('Equipo no encontrado');

        $estado = trim((string)($d['fila_estado'] ?? '')) ?: $eq['estado'];

        // Líneas de ubicación del estado que se traslada
        $q = $pdo->prepare("SELECT ubicacion_id, cantidad FROM equipo_ubicaciones WHERE equipo_id = ? AND estado = ? ORDER BY id");
        $q->execute([$equipoId, $estado]);
        $lineas = $q->fetchAll();
        $cant   = (int)array_sum(array_column($lineas, 'cantidad'));
        $ubicOrigen = $lineas ? (int)$lineas[0]['ubicacion_id'] : null;

        $q = $pdo->prepare("SELECT COUNT(*) FROM equipo_ubicaciones WHERE equipo_id = ?");
        $q->execute([$equipoId]);
        $totalLineas = (int)$q->fetchColumn();

        // Equipo sin líneas de ubicación: el stock es el total del equipo
        if ($totalLineas === 0 && $eq['estado'] === $estado) {
            $cant       = (int)$eq['cantidad'];
            $ubicOrigen = $eq['ubicacion_id'] ? (int)$eq['ubicacion_id'] : null;
        }
        if ($cant < 1) {
            $pdo->rollBack();
            responder(['error' => 'No hay unidades que trasladar en esta línea'], 409);
        }
        $sinLineas = ($totalLineas === 0);

        // Unidades a trasladar (por defecto, todas las de la línea)
        $pedido = (int)($d['cantidad_traslado'] ?? 0);
        if ($pedido > $cant) {
            $pdo->rollBack();
            responder(['error' => "Solo hay {$cant} uds en esta línea"], 409);
        }
        $mover     = $pedido > 0 ? $pedido : $cant;
        $muevoTodo = ($mover === $cant) && (($totalLineas - count($lineas)) === 0);   // el equipo se queda sin stock en el origen

        // ¿Existe ya el mismo producto en el almacén de destino?
        $q = $pdo->prepare("
            SELECT id FROM equipos
            WHERE  almacen_id = ? AND nombre = ?
              AND  categoria_id <=> ? AND subcategoria_id <=> ? AND numero_serie <=> ?
            LIMIT 1 FOR UPDATE
        ");
        $q->execute([$almDest, $eq['nombre'], $eq['categoria_id'], $eq['subcategoria_id'], $eq['numero_serie']]);
        $destId = (int)$q->fetchColumn();
        $destExistia = $destId > 0;

        if (!$destId) {
            if ($muevoTodo) {
                // El propio equipo cambia de almacén
                $pdo->prepare("UPDATE equipos SET almacen_id = ? WHERE id = ?")->execute([$almDest, $equipoId]);
                $destId = $equipoId;
            } else {
                // Copia del equipo en el destino (el stock se suma después)
                $pdo->prepare("
                    INSERT INTO equipos (almacen_id, nombre, categoria_id, subcategoria_id, numero_serie, estado,
                                         ubicacion_id, cantidad, fecha_alta, notas, proveedor_id, especificaciones, empleado_id)
                    SELECT ?, nombre, categoria_id, subcategoria_id, numero_serie, ?,
                           NULL, 0, fecha_alta, notas, proveedor_id, especificaciones, empleado_id
                    FROM   equipos WHERE id = ?
                ")->execute([$almDest, $estado, $equipoId]);
                $destId = (int)$pdo->lastInsertId();
            }
        }

        // Quitar las unidades del origen (en el caso 'el equipo se traslada entero' es el mismo equipo)
        if ($mover === $cant) {
            $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE equipo_id = ? AND estado = ?")
                ->execute([$equipoId, $estado]);
        } elseif ($lineas) {
            // Traslado parcial: se descuentan de las líneas de ese estado, por orden
            $q = $pdo->prepare("SELECT id, cantidad FROM equipo_ubicaciones WHERE equipo_id = ? AND estado = ? ORDER BY id");
            $q->execute([$equipoId, $estado]);
            $resto = $mover;
            foreach ($q->fetchAll() as $l) {
                if ($resto <= 0) break;
                $quita = min($resto, (int)$l['cantidad']);
                $resto -= $quita;
                if ($quita >= (int)$l['cantidad']) {
                    $pdo->prepare("DELETE FROM equipo_ubicaciones WHERE id = ?")->execute([$l['id']]);
                } else {
                    $pdo->prepare("UPDATE equipo_ubicaciones SET cantidad = cantidad - ? WHERE id = ?")->execute([$quita, $l['id']]);
                }
            }
        }

        // Añadir al destino: sumar si ya hay línea en esa ubicación y estado
        $q = $pdo->prepare("SELECT id FROM equipo_ubicaciones WHERE equipo_id = ? AND ubicacion_id = ? AND estado = ?");
        $q->execute([$destId, $ubicDest, $estado]);
        $lineaId = $q->fetchColumn();
        if ($lineaId) {
            $pdo->prepare("UPDATE equipo_ubicaciones SET cantidad = cantidad + ? WHERE id = ?")->execute([$mover, $lineaId]);
        } else {
            $pdo->prepare("INSERT INTO equipo_ubicaciones (equipo_id, ubicacion_id, cantidad, estado) VALUES (?,?,?,?)")
                ->execute([$destId, $ubicDest, $mover, $estado]);
        }

        // Notas / especificaciones de ese estado: se copian al equipo de destino si no tiene
        if ($destId !== $equipoId) {
            try {
                $pdo->prepare("
                    INSERT IGNORE INTO equipo_estado_info (equipo_id, estado, notas, especificaciones)
                    SELECT ?, estado, notas, especificaciones FROM equipo_estado_info WHERE equipo_id = ? AND estado = ?
                ")->execute([$destId, $equipoId, $estado]);
            } catch (Exception $e) { /* la tabla puede no existir en instalaciones antiguas */ }
        }

        // Recalcular cantidad total y ubicación 'legacy' de los equipos afectados
        $recalcular = function (int $id) use ($pdo) {
            $pdo->prepare("
                UPDATE equipos
                SET cantidad     = (SELECT COALESCE(SUM(cantidad),0) FROM equipo_ubicaciones WHERE equipo_id = ?),
                    ubicacion_id = (SELECT ubicacion_id FROM equipo_ubicaciones WHERE equipo_id = ? ORDER BY id LIMIT 1)
                WHERE id = ?
            ")->execute([$id, $id, $id]);
        };
        if ($destId === $equipoId) {
            $recalcular($equipoId);                       // el equipo se ha trasladado entero
        } else {
            if ($sinLineas) {                             // origen sin líneas: el stock es el total del equipo
                $pdo->prepare("UPDATE equipos SET cantidad = GREATEST(cantidad - ?, 0) WHERE id = ?")->execute([$mover, $equipoId]);
            } else {
                $recalcular($equipoId);
            }
            if ($destExistia) {
                $pdo->prepare("UPDATE equipos SET cantidad = cantidad + ?, ubicacion_id = COALESCE(ubicacion_id, ?) WHERE id = ?")
                    ->execute([$mover, $ubicDest, $destId]);
            } else {
                $recalcular($destId);
            }
        }

        // Historial: un movimiento en cada almacén
        $ins = $pdo->prepare("
            INSERT INTO movimientos (equipo_id, equipo_nombre, equipo_serie, equipo_categoria, equipo_notas, empleado_id,
                                     tipo, cantidad, ubicacion_origen_id, ubicacion_id, almacen_id)
            VALUES (?, ?, ?, ?, ?, ?, 'ubicacion', ?, ?, ?, ?)
        ");
        $movIds = [];
        foreach ([[$equipoId, $almOrigen], [$destId, $almDest]] as [$eid, $aid]) {
            $ins->execute([$eid, $eqNombre, $eqSerie, $eqCat, $eqNotas, $d['empleado_id'] ?? null,
                           $mover, $ubicOrigen, $ubicDest, $aid]);
            $movIds[] = (int)$pdo->lastInsertId();
        }

        $pdo->commit();
        historialCsvAnadir($pdo, $movIds);
        responder(['mensaje' => 'Material trasladado a otro almacén'], 201);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        responder(['error' => 'Error en la transacción: ' . $e->getMessage()], 500);
    }
}
