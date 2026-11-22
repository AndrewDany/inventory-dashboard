<?php
// ============================================================
// Stock Movements, Batches & Adjustments Routes
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';
require_once __DIR__ . '/../config/notify.php';

function handleMovementRoutes(PDO $pdo, string $method): void
{
    $auth = requireAuth();
    if ($method !== 'GET') jsonError('Method not allowed', 405);

    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
    $stmt = $pdo->prepare('SELECT * FROM stock_movements ORDER BY created_at DESC LIMIT ?');
    $stmt->execute([$limit]);
    jsonSuccess($stmt->fetchAll());
}

function handleBatchRoutes(PDO $pdo, string $method, array $uriParts): void
{
    $auth = requireAuth();
    $id = $uriParts[1] ?? null;

    if ($id) {
        if ($method === 'PATCH' || $method === 'PUT') {
            if ($auth['role'] === 'demo') jsonError('Demo account cannot modify batches', 403);
            $input = getJsonInput();
            $stmt = $pdo->prepare('UPDATE inventory_batches SET on_hand_quantity = ?, unit_cost = ?, expiry_date = ?, updated_at = NOW() WHERE id = ?');
            $stmt->execute([
                (float)($input['on_hand_quantity'] ?? 0),
                (float)($input['unit_cost'] ?? 0.00),
                $input['expiry_date'] ?? null,
                $id
            ]);
            $fetch = $pdo->prepare('SELECT * FROM inventory_batches WHERE id = ?');
            $fetch->execute([$id]);
            jsonSuccess($fetch->fetch());
        }
    }

    if ($method === 'GET') {
        $stmt = $pdo->query('
            SELECT b.*, i.name as item_name, i.location_id
            FROM inventory_batches b
            LEFT JOIN inventory_items i ON i.sku = b.sku
            ORDER BY b.received_date DESC
        ');
        jsonSuccess($stmt->fetchAll());
    }

    jsonError('Method not allowed', 405);
}

function handleAdjustmentRoutes(PDO $pdo, string $method, array $uriParts = []): void
{
    $auth = requireAuth();

    if ($method === 'GET') {
        $stmt = $pdo->query('
            SELECT a.*, l.name as location_name, i.name as item_name
            FROM inventory_adjustments a
            LEFT JOIN locations l ON l.id = a.location_id
            LEFT JOIN inventory_items i ON i.sku = a.sku
            ORDER BY a.created_at DESC
        ');
        jsonSuccess($stmt->fetchAll());
    }

    if ($method === 'POST') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot record adjustments', 403);
        $input = getJsonInput();
        $sku = trim($input['sku'] ?? '');
        $locationId = trim($input['location_id'] ?? '');
        $quantityDelta = (float)($input['quantity_delta'] ?? 0);
        $reason = $input['reason'] ?? 'other';
        $notes = $input['notes'] ?? null;
        // Only used when quantityDelta > 0 (a new batch is being created).
        // Falls back to the item's current unit_price so a batch is never
        // created with a cost of 0 -- that would silently zero out COGS
        // for every unit sold from it later.
        $unitCost = isset($input['unit_cost']) ? (float)$input['unit_cost'] : null;

        if (empty($sku) || empty($locationId) || $quantityDelta === 0) {
            jsonError('SKU, location, and non-zero quantity delta are required', 400);
        }

        // Find matching item
        $itemStmt = $pdo->prepare('SELECT id, name, quantity, unit_price, unit_cost FROM inventory_items WHERE sku = ? LIMIT 1');
        $itemStmt->execute([$sku]);
        $item = $itemStmt->fetch();

        if (!$item) {
            jsonError("No inventory item found with SKU '$sku'", 404);
        }

        $adjId = generateUuid();
        $adjNumber = 'ADJ-' . strtoupper(substr(uniqid(), -6));

        $pdo->beginTransaction();
        try {
            // 1. Insert adjustment record
            $stmt = $pdo->prepare('
                INSERT INTO inventory_adjustments (id, adjustment_number, inventory_item_id, sku, location_id, quantity_delta, reason, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                $adjId,
                $adjNumber,
                $item['id'],
                $sku,
                $locationId,
                $quantityDelta,
                $reason,
                $notes,
                $auth['email'] ?? 'system'
            ]);

            // 2. Update inventory_items on_hand quantity
            $newQty = max(0, (float)$item['quantity'] + $quantityDelta);
            $updateItem = $pdo->prepare('UPDATE inventory_items SET quantity = ?, last_updated = NOW() WHERE id = ?');
            $updateItem->execute([$newQty, $item['id']]);

            // 2b. Keep inventory_batches in sync -- this was previously never
            // touched here, so any stock added or removed purely through an
            // adjustment silently desynced the FIFO ledger from the item's
            // real quantity. A later sale/fulfillment decrements batches, not
            // inventory_items directly, so a SKU with no matching batch
            // record looked like its stock "never moved" even though it did.
            if ($quantityDelta > 0) {
                // Adding stock: create a new batch for the added quantity,
                // same as Purchase Order receiving or the Add Item form does.
                $costForBatch = $unitCost ?? (float)($item['unit_cost'] ?? $item['unit_price'] ?? 0);
                $batchStmt = $pdo->prepare('
                    INSERT INTO inventory_batches (id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ');
                $batchStmt->execute([
                    generateUuid(),
                    $sku,
                    $item['id'],
                    'ADJ-' . strtoupper(substr(uniqid(), -6)),
                    $quantityDelta,
                    $quantityDelta,
                    $costForBatch,
                ]);
            } else {
                // Removing stock: FIFO-decrement existing batches, oldest first,
                // same pattern as ship/POS checkout. Caps at whatever is
                // actually on hand in batches -- if the ledger has already
                // drifted (e.g. from adjustments made before this fix), this
                // won't go negative or throw; it just removes what it can find.
                $rem = abs($quantityDelta);
                $batchesStmt = $pdo->prepare('SELECT id, on_hand_quantity FROM inventory_batches WHERE sku = ? AND on_hand_quantity > 0 ORDER BY received_date ASC');
                $batchesStmt->execute([$sku]);
                $batches = $batchesStmt->fetchAll();

                foreach ($batches as $b) {
                    if ($rem <= 0) break;
                    $take = min((float)$b['on_hand_quantity'], $rem);
                    $upB = $pdo->prepare('UPDATE inventory_batches SET on_hand_quantity = on_hand_quantity - ? WHERE id = ?');
                    $upB->execute([$take, $b['id']]);
                    $rem -= $take;
                }
            }

            // 3. Log stock movement
            $movStmt = $pdo->prepare('INSERT INTO stock_movements (id, item_id, item_name, change_amount, reason, location_id, user_email) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $movStmt->execute([
                generateUuid(),
                $item['id'],
                $item['name'],
                $quantityDelta,
                "Adjustment ($reason)" . ($notes ? ": $notes" : ''),
                $locationId,
                $auth['email'] ?? 'system'
            ]);

            // 4. Record audit event
            $auditStmt = $pdo->prepare('INSERT INTO audit_events (id, event_type, entity_type, entity_id, sku, quantity_delta, actor_user_email) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $auditStmt->execute([
                generateUuid(),
                'stock_adjustment',
                'inventory_item',
                $item['id'],
                $sku,
                $quantityDelta,
                $auth['email'] ?? 'system'
            ]);

            $pdo->commit();

            // Only reductions notify admins. Additions stay in the Audit Trail,
            // so loading opening stock doesn't flood the bell.
            if ($quantityDelta < 0) {
                createNotification(
                    $pdo,
                    "Stock reduced: {$item['name']} ({$sku})",
                    "{$adjNumber}: " . abs($quantityDelta) . " units removed (reason: {$reason}). New quantity: {$newQty}. By " . ($auth['email'] ?? 'system') . '.',
                    'warning',
                    'admin'
                );
            }

            jsonSuccess(['id' => $adjId, 'adjustment_number' => $adjNumber, 'new_quantity' => $newQty], 201, 'Adjustment recorded');
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError('Adjustment failed: ' . $e->getMessage(), 500);
        }
    }

    if ($method === 'PUT' || $method === 'PATCH') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot modify adjustments', 403);

        $id = $uriParts[1] ?? '';
        if ($id === '') jsonError('Adjustment ID is required', 400);

        $input = getJsonInput();
        $sku = trim($input['sku'] ?? '');
        $locationId = trim($input['location_id'] ?? '');
        $quantityDelta = (float)($input['quantity_delta'] ?? 0);
        $reason = $input['reason'] ?? '';
        $notes = $input['notes'] ?? null;
        $allowedReasons = ['manual_add', 'manual_remove', 'cycle_count', 'write_off', 'other'];

        if ($sku === '' || $locationId === '' || $quantityDelta === 0 || !is_finite($quantityDelta)) {
            jsonError('SKU, location, and a non-zero quantity change are required', 400);
        }
        if (!in_array($reason, $allowedReasons, true)) {
            jsonError('Invalid adjustment reason', 400);
        }

        $pdo->beginTransaction();
        try {
            $adjustmentStmt = $pdo->prepare('SELECT * FROM inventory_adjustments WHERE id = ? FOR UPDATE');
            $adjustmentStmt->execute([$id]);
            $adjustment = $adjustmentStmt->fetch();
            if (!$adjustment) {
                $pdo->rollBack();
                jsonError('Adjustment not found', 404);
            }

            $oldSku = $adjustment['sku'];
            $oldDelta = (float)$adjustment['quantity_delta'];
            $skus = array_values(array_unique([$oldSku, $sku]));
            $itemQuery = $pdo->prepare(
                'SELECT id, sku, name, quantity, unit_price, unit_cost
                 FROM inventory_items
                 WHERE sku IN (' . implode(',', array_fill(0, count($skus), '?')) . ')
                 ORDER BY id
                 FOR UPDATE'
            );
            $itemQuery->execute($skus);
            $items = [];
            foreach ($itemQuery->fetchAll() as $item) {
                $items[$item['sku']] = $item;
            }
            if (!isset($items[$oldSku]) || !isset($items[$sku])) {
                $pdo->rollBack();
                jsonError('The original or selected inventory item could not be found', 404);
            }

            $oldItem = $items[$oldSku];
            $newItem = $items[$sku];
            $deltas = [];
            if ($oldItem['id'] === $newItem['id']) {
                $deltas[$newItem['id']] = ['item' => $newItem, 'delta' => $quantityDelta - $oldDelta];
            } else {
                $deltas[$oldItem['id']] = ['item' => $oldItem, 'delta' => -$oldDelta];
                $deltas[$newItem['id']] = ['item' => $newItem, 'delta' => $quantityDelta];
            }

            foreach ($deltas as $change) {
                $resultingQuantity = (float)$change['item']['quantity'] + $change['delta'];
                if ($resultingQuantity < 0) {
                    $pdo->rollBack();
                    jsonError('This correction would reduce stock below zero', 409);
                }
            }

            $email = $auth['email'] ?? 'system';
            $updateItem = $pdo->prepare('UPDATE inventory_items SET quantity = ?, last_updated = NOW() WHERE id = ?');
            $insertBatch = $pdo->prepare(
                'INSERT INTO inventory_batches (id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $decrementBatch = $pdo->prepare('UPDATE inventory_batches SET on_hand_quantity = on_hand_quantity - ? WHERE id = ?');
            $movement = $pdo->prepare(
                'INSERT INTO stock_movements (id, item_id, item_name, change_amount, reason, location_id, user_email)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $audit = $pdo->prepare(
                'INSERT INTO audit_events (id, event_type, entity_type, entity_id, sku, quantity_delta, actor_user_email)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($deltas as $change) {
                $item = $change['item'];
                $delta = $change['delta'];
                if ($delta === 0.0) continue;

                $newQuantity = (float)$item['quantity'] + $delta;
                $updateItem->execute([$newQuantity, $item['id']]);

                if ($delta > 0) {
                    $cost = (float)($item['unit_cost'] ?? $item['unit_price'] ?? 0);
                    $insertBatch->execute([
                        generateUuid(),
                        $item['sku'],
                        $item['id'],
                        'ADJ-EDIT-' . $adjustment['adjustment_number'] . '-' . strtoupper(substr(uniqid(), -6)),
                        $delta,
                        $delta,
                        $cost,
                    ]);
                } else {
                    $remaining = abs($delta);
                    $batchStmt = $pdo->prepare(
                        'SELECT id, on_hand_quantity FROM inventory_batches
                         WHERE sku = ? AND on_hand_quantity > 0
                         ORDER BY received_date ASC
                         FOR UPDATE'
                    );
                    $batchStmt->execute([$item['sku']]);
                    foreach ($batchStmt->fetchAll() as $batch) {
                        if ($remaining <= 0) break;
                        $take = min((float)$batch['on_hand_quantity'], $remaining);
                        $decrementBatch->execute([$take, $batch['id']]);
                        $remaining -= $take;
                    }
                }

                $movementLocationId = $oldItem['id'] !== $newItem['id'] && $item['id'] === $oldItem['id']
                    ? $adjustment['location_id']
                    : $locationId;
                $movement->execute([
                    generateUuid(),
                    $item['id'],
                    $item['name'],
                    $delta,
                    'Adjustment correction (' . $adjustment['adjustment_number'] . '): ' . $reason . ($notes ? ': ' . $notes : ''),
                    $movementLocationId,
                    $email,
                ]);
                $audit->execute([
                    generateUuid(),
                    'stock_adjustment_edited',
                    'inventory_adjustment',
                    $id,
                    $item['sku'],
                    $delta,
                    $email,
                ]);
            }

            $updateAdjustment = $pdo->prepare(
                'UPDATE inventory_adjustments
                 SET inventory_item_id = ?, sku = ?, location_id = ?, quantity_delta = ?, reason = ?, notes = ?
                 WHERE id = ?'
            );
            $updateAdjustment->execute([
                $newItem['id'],
                $sku,
                $locationId,
                $quantityDelta,
                $reason,
                $notes,
                $id,
            ]);

            if (count(array_filter($deltas, static fn(array $change): bool => $change['delta'] !== 0.0)) === 0) {
                $audit->execute([
                    generateUuid(),
                    'stock_adjustment_edited',
                    'inventory_adjustment',
                    $id,
                    $sku,
                    0,
                    $email,
                ]);
            }

            $pdo->commit();
            jsonSuccess(['id' => $id, 'new_quantity' => (float)$newItem['quantity'] + ($deltas[$newItem['id']]['delta'] ?? 0)], 200, 'Adjustment updated');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            jsonError('Adjustment update failed: ' . $e->getMessage(), 500);
        }
    }

    jsonError('Method not allowed', 405);
}