<?php
// ============================================================
// Returns & Replacements Routes
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../config/notify.php';

function applyReturnStockChange(
    PDO $pdo,
    string $organizationId,
    array $item,
    float $delta,
    string $returnNumber,
    string $locationId,
    string $userEmail,
    float $unitCost,
    string $movementLabel
): void {
    if (abs($delta) <= 0.000001) return;

    $itemStmt = $pdo->prepare('SELECT id, sku, name, quantity, unit_price, unit_cost FROM inventory_items WHERE id = ? AND organization_id = ? FOR UPDATE');
    $itemStmt->execute([$item['id'], $organizationId]);
    $lockedItem = $itemStmt->fetch();
    if (!$lockedItem) {
        throw new RuntimeException('Inventory item no longer exists');
    }

    if ($delta < 0) {
        $removeQuantity = -$delta;
        if (round((float)$lockedItem['quantity'] - $removeQuantity, 6) < 0) {
            throw new RuntimeException("Not enough {$lockedItem['sku']} stock on hand");
        }

        $batchesStmt = $pdo->prepare('
            SELECT id, on_hand_quantity
            FROM inventory_batches
            WHERE sku = ? AND organization_id = ? AND on_hand_quantity > 0
            ORDER BY received_date ASC, id ASC
            FOR UPDATE
        ');
        $batchesStmt->execute([$lockedItem['sku'], $organizationId]);
        $batches = $batchesStmt->fetchAll();
        $availableInBatches = array_sum(array_map(
            static fn(array $batch): float => (float)$batch['on_hand_quantity'],
            $batches
        ));

        if ($availableInBatches < $removeQuantity && (float)$lockedItem['quantity'] > $availableInBatches) {
            $unbatchedQuantity = (float)$lockedItem['quantity'] - $availableInBatches;
            if ($unbatchedQuantity > 0.000001) {
                $reconciliationBatchId = generateUuid();
                $batchCost = $unitCost > 0
                    ? $unitCost
                    : (float)($lockedItem['unit_cost'] ?? $lockedItem['unit_price'] ?? 0);
                $pdo->prepare('
                    INSERT INTO inventory_batches (id, organization_id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ')->execute([
                    $reconciliationBatchId,
                    $organizationId,
                    $lockedItem['sku'],
                    $lockedItem['id'],
                    'RECON-' . strtoupper(substr(str_replace('-', '', $reconciliationBatchId), 0, 12)),
                    $unbatchedQuantity,
                    $unbatchedQuantity,
                    $batchCost,
                ]);
                $batches[] = [
                    'id' => $reconciliationBatchId,
                    'on_hand_quantity' => $unbatchedQuantity,
                ];
                $availableInBatches += $unbatchedQuantity;
            }
        }

        if (round($availableInBatches - $removeQuantity, 6) < 0) {
            throw new RuntimeException("Not enough FIFO batch stock for {$lockedItem['sku']}");
        }

        $remaining = $removeQuantity;
        foreach ($batches as $batch) {
            if ($remaining <= 0.000001) break;
            $take = min((float)$batch['on_hand_quantity'], $remaining);
            $pdo->prepare('UPDATE inventory_batches SET on_hand_quantity = on_hand_quantity - ? WHERE id = ? AND organization_id = ?')
                ->execute([$take, $batch['id'], $organizationId]);
            $remaining -= $take;
        }
    } else {
        $batchStmt = $pdo->prepare('
            INSERT INTO inventory_batches (id, organization_id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $batchStmt->execute([
            generateUuid(),
            $organizationId,
            $lockedItem['sku'],
            $lockedItem['id'],
            'RET-' . strtoupper(bin2hex(random_bytes(4))),
            $delta,
            $delta,
            $unitCost > 0 ? $unitCost : (float)($lockedItem['unit_price'] ?? 0),
        ]);
    }

    $pdo->prepare('UPDATE inventory_items SET quantity = quantity + ?, last_updated = NOW() WHERE id = ? AND organization_id = ?')
        ->execute([$delta, $lockedItem['id'], $organizationId]);
    $pdo->prepare('
        INSERT INTO stock_movements (id, organization_id, item_id, item_name, change_amount, reason, location_id, user_email)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ')->execute([
        generateUuid(),
        $organizationId,
        $lockedItem['id'],
        $lockedItem['name'],
        $delta,
        $movementLabel . ': ' . $returnNumber,
        $locationId,
        $userEmail,
    ]);
}

function handleReturnRoutes(PDO $pdo, string $method, array $uriParts): void
{
    $auth = requireAuth($pdo);
    $organizationId = $auth['organization_id'];
    $id = $uriParts[1] ?? null;
    $subAction = $uriParts[2] ?? null;

    // Process Return: POST /api/returns/{id}/process
    if ($id && $subAction === 'process' && $method === 'POST') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot process returns', 403);

        $stmt = $pdo->prepare('SELECT * FROM returns WHERE id = ? AND organization_id = ?');
        $stmt->execute([$id, $organizationId]);
        $ret = $stmt->fetch();
        if (!$ret) jsonError('Return record not found', 404);
        if ($ret['status'] !== 'pending') jsonError('Return is already resolved or cancelled', 400);

        $pdo->beginTransaction();
        try {
            $sku = $ret['sku'];
            $qty = (float)$ret['quantity'];
            $locationId = $ret['location_id'];
            $resolution = $ret['resolution'];
            $returnUnitCost = (float)($ret['unit_cost'] ?? 0);

            // Find matching item
            $findItem = $pdo->prepare('SELECT id, name, quantity, unit_price FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
            $findItem->execute([$sku, $organizationId]);
            $item = $findItem->fetch();
            $replacementSku = $resolution === 'replace'
                ? (trim((string)($ret['replacement_sku'] ?? '')) ?: $sku)
                : $sku;
            $replacementItem = $item;
            if ($resolution === 'replace' && $replacementSku !== $sku) {
                $findReplacement = $pdo->prepare('SELECT id, name, quantity, unit_price FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
                $findReplacement->execute([$replacementSku, $organizationId]);
                $replacementItem = $findReplacement->fetch();
                if (!$item || !$replacementItem) {
                    throw new RuntimeException('Returned and replacement items must both exist in inventory');
                }
            }

            switch ($resolution) {
                case 'restock':
                case 'refund':
                    // A refund puts money back in the customer's hands, but that's
                    // a financial fact, not a statement about the physical item.
                    // By default the item comes back into sellable stock here --
                    // same treatment as an explicit "restock" resolution. If a
                    // returned item is actually damaged/unsellable, resolve it as
                    // write_off/supplier_credit instead, not refund.
                    if ($item) {
                        applyReturnStockChange(
                            $pdo,
                            $organizationId,
                            $item,
                            $qty,
                            $ret['return_number'],
                            $locationId,
                            $auth['email'] ?? 'system',
                            $returnUnitCost,
                            'Return Restocked'
                        );
                    } else {
                        throw new RuntimeException('Returned item no longer exists in inventory');
                    }
                    break;

                case 'write_off':
                case 'supplier_credit':
                    // If returning damaged stock or sending to supplier, write down if not already adjusted
                    if ($ret['return_type'] === 'damaged_stock' || $ret['return_type'] === 'supplier_return') {
                        if ($item) {
                            applyReturnStockChange(
                                $pdo,
                                $organizationId,
                                $item,
                                -$qty,
                                $ret['return_number'],
                                $locationId,
                                $auth['email'] ?? 'system',
                                $returnUnitCost,
                                "Return Written Off ({$resolution})"
                            );
                        } else {
                            throw new RuntimeException('Returned item no longer exists in inventory');
                        }
                    }
                    break;

                case 'replace':
                    if ($replacementSku === $sku) {
                        if (!$item) {
                            throw new RuntimeException('Returned item no longer exists in inventory');
                        }
                        applyReturnStockChange(
                            $pdo,
                            $organizationId,
                            $item,
                            $qty,
                            $ret['return_number'],
                            $locationId,
                            $auth['email'] ?? 'system',
                            $returnUnitCost,
                            'Replacement return restocked'
                        );
                        applyReturnStockChange(
                            $pdo,
                            $organizationId,
                            $item,
                            -$qty,
                            $ret['return_number'],
                            $locationId,
                            $auth['email'] ?? 'system',
                            $returnUnitCost,
                            'Replacement item shipped'
                        );
                    } else {
                        applyReturnStockChange(
                            $pdo,
                            $organizationId,
                            $item,
                            $qty,
                            $ret['return_number'],
                            $locationId,
                            $auth['email'] ?? 'system',
                            $returnUnitCost,
                            'Replacement return restocked'
                        );
                        applyReturnStockChange(
                            $pdo,
                            $organizationId,
                            $replacementItem,
                            -$qty,
                            $ret['return_number'],
                            $locationId,
                            $auth['email'] ?? 'system',
                            0,
                            'Replacement item shipped'
                        );
                    }
                    break;
            }

            // Mark Return as completed
            $upRet = $pdo->prepare('UPDATE returns SET status = "completed", resolved_at = NOW() WHERE id = ? AND organization_id = ?');
            $upRet->execute([$id, $organizationId]);

            // Log audit event
            $audit = $pdo->prepare('INSERT INTO audit_events (id, organization_id, event_type, entity_type, entity_id, sku, quantity_delta, unit_cost, actor_user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $audit->execute([
                generateUuid(),
                $organizationId,
                'return_processed',
                'return',
                $id,
                $sku,
                (in_array($resolution, ['restock', 'refund'], true) ? $qty : ($resolution === 'write_off' ? -$qty : 0)),
                $ret['unit_cost'],
                $auth['email'] ?? 'system'
            ]);

            $pdo->commit();

            $refundNote = $resolution === 'refund'
                ? ' Refund: GHC ' . number_format((float)$ret['refund_amount'], 2) . '.'
                : '';
            createNotification(
                $pdo,
                $auth['organization_id'],
                "Return processed: {$ret['return_number']}",
                "{$qty} x {$sku} - resolution: {$resolution}.{$refundNote} Processed by " . ($auth['email'] ?? 'system') . '.',
                $resolution === 'refund' ? 'warning' : 'info',
                'admin'
            );

            jsonSuccess(['status' => 'completed'], 200, 'Return processed successfully');
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError('Failed to process return: ' . $e->getMessage(), 500);
        }
    }

    // Cancel Return: POST /api/returns/{id}/cancel
    if ($id && $subAction === 'cancel' && $method === 'POST') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot cancel returns', 403);
        $stmt = $pdo->prepare('UPDATE returns SET status = "cancelled", resolved_at = NOW() WHERE id = ? AND organization_id = ? AND status = "pending"');
        $stmt->execute([$id, $organizationId]);
        jsonSuccess(null, 200, 'Return cancelled');
    }

    // Edit Return: PUT /api/returns/{id}
    if ($id && $subAction === null && in_array($method, ['PUT', 'PATCH'], true)) {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot edit returns', 403);

        $input = getJsonInput();
        $returnType = $input['return_type'] ?? '';
        $reason = $input['reason'] ?? '';
        $resolution = $input['resolution'] ?? '';
        $sku = trim((string)($input['sku'] ?? ''));
        $locationId = trim((string)($input['location_id'] ?? ''));
        $quantity = (float)($input['quantity'] ?? 0);

        if (
            !in_array($returnType, ['customer_return', 'damaged_stock', 'supplier_return'], true)
            || !in_array($reason, ['damaged', 'defective', 'wrong_item', 'expired', 'other'], true)
            || !in_array($resolution, ['replace', 'refund', 'restock', 'write_off', 'supplier_credit'], true)
            || $sku === ''
            || $locationId === ''
            || $quantity <= 0
        ) {
            jsonError('Return type, SKU, location, reason, resolution, and a valid quantity are required', 400);
        }

        $allowedResolutions = [
            'customer_return' => ['replace', 'refund', 'restock'],
            'damaged_stock' => ['write_off'],
            'supplier_return' => ['supplier_credit'],
        ];
        if (!in_array($resolution, $allowedResolutions[$returnType], true)) {
            jsonError('The selected resolution is not valid for this return type', 400);
        }
        if ($resolution === 'refund' && (float)($input['refund_amount'] ?? 0) <= 0) {
            jsonError('Refund amount must be greater than zero', 400);
        }
        requireOrganizationLocation($pdo, $locationId, $organizationId);
        if ($returnType === 'customer_return' && trim((string)($input['customer_name'] ?? '')) === '') {
            jsonError('Customer name is required for customer returns', 400);
        }
        if ($returnType === 'supplier_return' && empty($input['supplier_id'])) {
            jsonError('Supplier is required for supplier returns', 400);
        }
        $supplierId = $input['supplier_id'] ?? null;
        if ($supplierId !== null && $supplierId !== '') {
            $supplierStmt = $pdo->prepare('SELECT id FROM suppliers WHERE id = ? AND organization_id = ?');
            $supplierStmt->execute([$supplierId, $organizationId]);
            if (!$supplierStmt->fetchColumn()) jsonError('Supplier not found in this organization', 400);
        } else {
            $supplierId = null;
        }
        $replacementSku = $resolution === 'replace'
            ? trim((string)($input['replacement_sku'] ?? $sku))
            : null;
        if ($resolution === 'replace' && $replacementSku === '') {
            jsonError('Select a replacement item', 400);
        }

        $pdo->beginTransaction();
        try {
            $returnStmt = $pdo->prepare('SELECT * FROM returns WHERE id = ? AND organization_id = ? FOR UPDATE');
            $returnStmt->execute([$id, $organizationId]);
            $currentReturn = $returnStmt->fetch();
            if (!$currentReturn) {
                $pdo->rollBack();
                jsonError('Return record not found', 404);
            }

            $itemStmt = $pdo->prepare('SELECT id, sku, name, quantity, unit_price FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
            $itemStmt->execute([$sku, $organizationId]);
            $newItem = $itemStmt->fetch();
            if (!$newItem) {
                $pdo->rollBack();
                jsonError('Select an existing inventory item before saving this return', 400);
            }
            $newReplacementItem = $newItem;
            if ($replacementSku !== null && $replacementSku !== $sku) {
                $replacementItemStmt = $pdo->prepare('SELECT id FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
                $replacementItemStmt->execute([$replacementSku, $organizationId]);
                $newReplacementItem = $replacementItemStmt->fetch();
                if (!$newReplacementItem) {
                    $pdo->rollBack();
                    jsonError('Select an existing replacement item before saving this return', 400);
                }
            }

            $inventoryEffects = static function (array $return): array {
                $quantity = (float)$return['quantity'];
                if (in_array($return['resolution'], ['restock', 'refund'], true)) {
                    return [$return['sku'] => $quantity];
                }
                if (
                    in_array($return['resolution'], ['write_off', 'supplier_credit'], true)
                    && in_array($return['return_type'], ['damaged_stock', 'supplier_return'], true)
                ) {
                    return [$return['sku'] => -$quantity];
                }
                if ($return['resolution'] === 'replace') {
                    $replacementSkuForReturn = trim((string)($return['replacement_sku'] ?? '')) ?: $return['sku'];
                    $effects = [$return['sku'] => $quantity];
                    $effects[$replacementSkuForReturn] = ($effects[$replacementSkuForReturn] ?? 0) - $quantity;
                    return $effects;
                }
                return [];
            };

            if ($currentReturn['status'] === 'completed') {
                $oldEffects = $inventoryEffects($currentReturn);
                $newEffects = $inventoryEffects([
                    'return_type' => $returnType,
                    'sku' => $sku,
                    'replacement_sku' => $replacementSku,
                    'resolution' => $resolution,
                    'quantity' => $quantity,
                ]);
                $stockDeltas = [];
                foreach ($oldEffects as $effectSku => $effect) {
                    $stockDeltas[$effectSku] = [
                        'delta' => -$effect,
                        'location_id' => $currentReturn['location_id'],
                        'unit_cost' => (float)($currentReturn['unit_cost'] ?? 0),
                    ];
                }
                foreach ($newEffects as $effectSku => $effect) {
                    $stockDeltas[$effectSku] = [
                        'delta' => ($stockDeltas[$effectSku]['delta'] ?? 0) + $effect,
                        'location_id' => $locationId,
                        'unit_cost' => (float)($input['unit_cost'] ?? 0),
                    ];
                }
                ksort($stockDeltas);

                foreach ($stockDeltas as $deltaSku => $stockChange) {
                    $delta = $stockChange['delta'];
                    if (abs($delta) <= 0.000001) continue;

                    $deltaItemStmt = $pdo->prepare('SELECT id, name, quantity, unit_price FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
                    $deltaItemStmt->execute([$deltaSku, $organizationId]);
                    $deltaItem = $deltaItemStmt->fetch();
                    if (!$deltaItem) {
                        throw new RuntimeException("Inventory item {$deltaSku} no longer exists; the completed return cannot be corrected safely");
                    }
                    applyReturnStockChange(
                        $pdo,
                        $organizationId,
                        $deltaItem,
                        $delta,
                        $currentReturn['return_number'],
                        $stockChange['location_id'],
                        $auth['email'] ?? 'system',
                        $stockChange['unit_cost'],
                        'Return correction'
                    );
                    $pdo->prepare('
                        INSERT INTO audit_events (id, organization_id, event_type, entity_type, entity_id, sku, quantity_delta, unit_cost, actor_user_email)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ')->execute([
                        generateUuid(),
                        $organizationId,
                        'return_corrected',
                        'return',
                        $id,
                        $deltaSku,
                        $delta,
                        $stockChange['unit_cost'],
                        $auth['email'] ?? 'system',
                    ]);
                }
            }

            $updateStmt = $pdo->prepare('
                UPDATE returns SET
                    return_type = ?, inventory_item_id = ?, sku = ?, replacement_sku = ?, location_id = ?, quantity = ?,
                    unit_cost = ?, refund_amount = ?, refund_amount_estimated = ?, reason = ?,
                    resolution = ?, supplier_id = ?, customer_name = ?, notes = ?
                WHERE id = ? AND organization_id = ?
            ');
            $updateStmt->execute([
                $returnType,
                $newItem['id'],
                $sku,
                $replacementSku,
                $locationId,
                $quantity,
                (float)($input['unit_cost'] ?? 0),
                (float)($input['refund_amount'] ?? 0),
                (int)($input['refund_amount_estimated'] ?? $currentReturn['refund_amount_estimated']),
                $reason,
                $resolution,
                $supplierId,
                !empty($input['customer_name']) ? trim((string)$input['customer_name']) : null,
                !empty($input['notes']) ? trim((string)$input['notes']) : null,
                $id,
                $organizationId,
            ]);

            $pdo->commit();
            $fetch = $pdo->prepare('SELECT * FROM returns WHERE id = ? AND organization_id = ?');
            $fetch->execute([$id, $organizationId]);
            jsonSuccess($fetch->fetch(), 200, 'Return updated successfully');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError('Failed to update return: ' . $e->getMessage(), 500);
        }
    }

    // List Returns: GET /api/returns
    if ($method === 'GET') {
        $stmt = $pdo->prepare('
            SELECT r.*, l.name as location_name, s.name as supplier_name, i.name as item_name
            FROM returns r
            LEFT JOIN locations l ON l.id = r.location_id AND l.organization_id = r.organization_id
            LEFT JOIN suppliers s ON s.id = r.supplier_id AND s.organization_id = r.organization_id
            LEFT JOIN inventory_items i ON i.sku = r.sku AND i.organization_id = r.organization_id
            WHERE r.organization_id = ?
            ORDER BY r.created_at DESC
        ');
        $stmt->execute([$organizationId]);
        jsonSuccess($stmt->fetchAll());
    }

    // Create Return: POST /api/returns
    if ($method === 'POST') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot record returns', 403);
        $input = getJsonInput();
        $returnNumber = trim($input['return_number'] ?? ('RET-' . strtoupper(substr(uniqid(), -6))));
        $sku = trim($input['sku'] ?? '');
        $locationId = trim($input['location_id'] ?? '');
        $quantity = (float)($input['quantity'] ?? 1);
        $returnType = $input['return_type'] ?? 'customer_return';
        $reason = $input['reason'] ?? 'damaged';
        $resolution = $input['resolution'] ?? 'refund';
        $replacementSku = $resolution === 'replace'
            ? trim((string)($input['replacement_sku'] ?? $sku))
            : null;
        $unitCost = isset($input['unit_cost']) ? (float)$input['unit_cost'] : 0.00;
        $refundAmount = isset($input['refund_amount']) ? (float)$input['refund_amount'] : 0.00;
        $customerName = $input['customer_name'] ?? null;
        $supplierId = $input['supplier_id'] ?? null;
        $notes = $input['notes'] ?? null;

        if (empty($sku) || empty($locationId) || $quantity <= 0) {
            jsonError('SKU, location, and valid quantity are required', 400);
        }
        if (
            !in_array($returnType, ['customer_return', 'damaged_stock', 'supplier_return'], true)
            || !in_array($reason, ['damaged', 'defective', 'wrong_item', 'expired', 'other'], true)
            || !in_array($resolution, ['replace', 'refund', 'restock', 'write_off', 'supplier_credit'], true)
        ) {
            jsonError('Invalid return type, reason, or resolution', 400);
        }
        $allowedResolutions = [
            'customer_return' => ['replace', 'refund', 'restock'],
            'damaged_stock' => ['write_off'],
            'supplier_return' => ['supplier_credit'],
        ];
        if (!in_array($resolution, $allowedResolutions[$returnType], true)) {
            jsonError('The selected resolution is not valid for this return type', 400);
        }
        if ($resolution === 'refund' && $refundAmount <= 0) {
            jsonError('Refund amount must be greater than zero', 400);
        }
        requireOrganizationLocation($pdo, $locationId, $organizationId);
        if ($returnType === 'customer_return' && trim((string)$customerName) === '') {
            jsonError('Customer name is required for customer returns', 400);
        }
        if ($returnType === 'supplier_return' && empty($supplierId)) {
            jsonError('Supplier is required for supplier returns', 400);
        }
        if ($supplierId !== null && $supplierId !== '') {
            $supplierStmt = $pdo->prepare('SELECT id FROM suppliers WHERE id = ? AND organization_id = ?');
            $supplierStmt->execute([$supplierId, $organizationId]);
            if (!$supplierStmt->fetchColumn()) jsonError('Supplier not found in this organization', 400);
        } else {
            $supplierId = null;
        }

        // Find item
        $findItem = $pdo->prepare('SELECT id, unit_price FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
        $findItem->execute([$sku, $organizationId]);
        $item = $findItem->fetch();
        $invItemId = $item['id'] ?? null;
        if (!$item) {
            jsonError('Select an existing inventory item before saving this return', 400);
        }
        if ($resolution === 'replace') {
            if (!$item || $replacementSku === '') {
                jsonError('Select both the returned item and replacement item from inventory', 400);
            }
            if ($replacementSku !== $sku) {
                $findReplacement = $pdo->prepare('SELECT id FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
                $findReplacement->execute([$replacementSku, $organizationId]);
                if (!$findReplacement->fetch()) {
                    jsonError('Select an existing replacement item', 400);
                }
            }
        }

        if ($refundAmount <= 0 && $item && $resolution === 'refund') {
            $refundAmount = (float)$item['unit_price'] * $quantity;
        }

        $id = generateUuid();
        $stmt = $pdo->prepare('
            INSERT INTO returns (id, organization_id, return_number, return_type, inventory_item_id, sku, replacement_sku, location_id, quantity, unit_cost, refund_amount, refund_amount_estimated, reason, resolution, status, supplier_id, customer_name, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", ?, ?, ?, ?)
        ');

        $stmt->execute([
            $id,
            $organizationId,
            $returnNumber,
            $returnType,
            $invItemId,
            $sku,
            $replacementSku,
            $locationId,
            $quantity,
            $unitCost,
            $refundAmount,
            (int)($input['refund_amount_estimated'] ?? 0),
            $reason,
            $resolution,
            $supplierId,
            $customerName,
            $notes,
            $auth['email'] ?? 'system'
        ]);

        $fetch = $pdo->prepare('SELECT * FROM returns WHERE id = ? AND organization_id = ?');
        $fetch->execute([$id, $organizationId]);
        jsonSuccess($fetch->fetch(), 201, 'Return recorded');
    }

    jsonError('Method not allowed', 405);
}