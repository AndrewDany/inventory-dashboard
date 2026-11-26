<?php
// ============================================================
// Inventory Routes: List, Get, Create, Update, Delete, Bulk
// ============================================================

declare(strict_types=1);

require_once __DIR__ . '/../helpers/response.php';
require_once __DIR__ . '/../middleware/auth.php';

function handleInventoryRoutes(PDO $pdo, string $method, array $uriParts): void
{
    $id = $uriParts[1] ?? null;

    if ($id === 'images' && $method === 'GET') {
        $filename = $uriParts[2] ?? '';
        if (!preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z/i', $filename)) {
            jsonError('Image not found', 404);
        }

        $imagePath = __DIR__ . '/../storage/product-images/' . $filename;
        if (!is_file($imagePath)) jsonError('Image not found', 404);

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($imagePath);
        if (!in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            jsonError('Image not found', 404);
        }

        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . filesize($imagePath));
        header('Cache-Control: public, max-age=31536000, immutable');
        header('X-Content-Type-Options: nosniff');
        readfile($imagePath);
        exit;
    }

    if ($id && ($uriParts[2] ?? null) === 'image' && in_array($method, ['POST', 'DELETE'], true)) {
        $auth = requireAuth($pdo);
        $organizationId = $auth['organization_id'];
        if ($auth['role'] === 'demo') jsonError('Demo account cannot modify inventory', 403);

        $itemStmt = $pdo->prepare('SELECT id, image_url FROM inventory_items WHERE id = ? AND organization_id = ? LIMIT 1');
        $itemStmt->execute([$id, $organizationId]);
        $item = $itemStmt->fetch();
        if (!$item) jsonError('Item not found', 404);

        $imageDirectory = __DIR__ . '/../storage/product-images';
        $removePreviousImage = static function (?string $imageUrl) use ($imageDirectory): void {
            $filename = basename((string)(parse_url($imageUrl ?? '', PHP_URL_PATH) ?: ''));
            if (preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z/i', $filename)) {
                $path = $imageDirectory . DIRECTORY_SEPARATOR . $filename;
                if (is_file($path)) unlink($path);
            }
        };

        if ($method === 'DELETE') {
            $pdo->prepare('UPDATE inventory_items SET image_url = NULL, last_updated = NOW() WHERE id = ? AND organization_id = ?')->execute([$id, $organizationId]);
            $removePreviousImage($item['image_url'] ?? null);
            jsonSuccess(['image_url' => null], 200, 'Product image removed');
        }

        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            jsonError('Choose an image to upload', 400);
        }

        $upload = $_FILES['image'];
        if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            jsonError('Image upload failed', 400);
        }
        if (($upload['size'] ?? 0) > 5 * 1024 * 1024) {
            jsonError('Image must be 5 MB or smaller', 413);
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
        $allowedTypes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        if (!isset($allowedTypes[$mimeType]) || @getimagesize($upload['tmp_name']) === false) {
            jsonError('Use a valid JPG, PNG, WebP, or GIF image', 415);
        }

        if (!is_dir($imageDirectory) && !mkdir($imageDirectory, 0755, true) && !is_dir($imageDirectory)) {
            jsonError('Image storage is unavailable', 500);
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $allowedTypes[$mimeType];
        $destination = $imageDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            jsonError('Could not save the uploaded image', 500);
        }

        $imageUrl = '/api/inventory/images/' . $filename;
        try {
            $pdo->prepare('UPDATE inventory_items SET image_url = ?, last_updated = NOW() WHERE id = ? AND organization_id = ?')->execute([$imageUrl, $id, $organizationId]);
        } catch (Throwable $error) {
            unlink($destination);
            throw $error;
        }
        $removePreviousImage($item['image_url'] ?? null);

        jsonSuccess(['image_url' => $imageUrl], 200, 'Product image uploaded');
    }

    $auth = requireAuth($pdo);
    $organizationId = $auth['organization_id'];

    // Repair legacy cPanel databases before any inventory query executes.
    // This makes the dashboard resilient to databases that skipped the SaaS
    // tenant-isolation migration.
    $inventoryOrgColumn = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'inventory_items'
          AND COLUMN_NAME = 'organization_id'
    ");
    $inventoryOrgColumn->execute();
    if ((int)$inventoryOrgColumn->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `inventory_items`
            ADD COLUMN `organization_id` VARCHAR(36) NULL
        ");
    }

    $backfill = $pdo->prepare("
        UPDATE `inventory_items`
        SET `organization_id` = ?
        WHERE `organization_id` IS NULL
    ");
    $backfill->execute([$organizationId]);

    // Older single-client databases may have the tenant column but not the
    // organizations table. Detect that schema explicitly before querying it.
    $organizationsTableStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'organizations'
    ");
    $organizationsTableStmt->execute();
    $hasOrganizationsTable = (int)$organizationsTableStmt->fetchColumn() > 0;

    if (!$hasOrganizationsTable) {
        $legacyInventoryStmt = $pdo->prepare("
            UPDATE `inventory_items`
            SET `organization_id` = ?
            WHERE `organization_id` = 'org-default-0001'
              AND ? <> 'org-default-0001'
        ");
        $legacyInventoryStmt->execute([$organizationId, $organizationId]);
    } else {
        // Reassign bootstrap inventory only to Sam-Dam, not a SaaS/demo org.
        $organizationCountStmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM `organizations`
            WHERE `status` = 'active'
              AND `id` <> 'org-default-0001'
              AND (
                LOWER(`name`) LIKE '%sam%dam%'
                OR LOWER(`slug`) LIKE '%sam%dam%'
              )
        ");
        $organizationCountStmt->execute();
        if ((int)$organizationCountStmt->fetchColumn() === 1) {
            $legacyInventoryStmt = $pdo->prepare("
                UPDATE `inventory_items`
                SET `organization_id` = ?
                WHERE `organization_id` = 'org-default-0001'
                  AND ? <> 'org-default-0001'
            ");
            $legacyInventoryStmt->execute([$organizationId, $organizationId]);
        }
    }

    // Bulk Import endpoint: POST /api/inventory/bulk
    if ($id === 'bulk' && $method === 'POST') {
        if ($auth['role'] === 'demo') jsonError('Demo account cannot modify inventory', 403);
        $input = getJsonInput();
        $items = $input['items'] ?? [];

        if (!is_array($items) || count($items) === 0) {
            jsonError('No items provided for import', 400);
        }

        foreach ($items as $item) {
            $locationId = trim((string)($item['location_id'] ?? ''));
            if ($locationId !== '') {
                requireOrganizationLocation($pdo, $locationId, $organizationId);
            }
        }

        $insertedCount = 0;
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                INSERT INTO inventory_items (id, organization_id, name, sku, category, type, brand, color, size, unit_type, unit_of_measure, units_per_box, quantity, reorder_level, unit_price, unit_cost, supplier, location_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    name = VALUES(name),
                    category = VALUES(category),
                    type = VALUES(type),
                    brand = VALUES(brand),
                    color = VALUES(color),
                    size = VALUES(size),
                    quantity = VALUES(quantity),
                    unit_price = VALUES(unit_price),
                    unit_cost = VALUES(unit_cost),
                    supplier = VALUES(supplier),
                    location_id = VALUES(location_id),
                    last_updated = NOW()
            ');

            foreach ($items as $item) {
                $sku = isset($item['sku']) ? trim((string)$item['sku']) : '';
                if ($sku === '') {
                    $sku = 'SKU-' . strtoupper(str_replace('-', '', generateUuid()));
                }

                // Look up any existing row for this SKU BEFORE the upsert, so we
                // know the real previous quantity and item id -- needed to log
                // an accurate stock movement either way (new item or updated).
                $existingStmt = $pdo->prepare('SELECT id, quantity FROM inventory_items WHERE sku = ? AND organization_id = ? LIMIT 1');
                $existingStmt->execute([$sku, $organizationId]);
                $existing = $existingStmt->fetch();

                $itemId = $existing['id'] ?? generateUuid();
                $previousQty = (float)($existing['quantity'] ?? 0);
                $unitPrice = isset($item['unit_price']) ? (float)$item['unit_price'] : 0.00;
                // Same fallback reasoning as the single-item endpoint: prefer
                // a real cost if the CSV provides one, otherwise fall back
                // to unit_price rather than leaving margin undefined.
                $unitCost = isset($item['unit_cost']) ? (float)$item['unit_cost'] : $unitPrice;
                $quantity = (float)($item['quantity'] ?? 0);
                $itemName = $item['name'] ?? 'Unnamed Product';
                $locationId = isset($item['location_id']) ? trim((string)$item['location_id']) : '';
                $locationId = $locationId !== '' ? $locationId : null;

                $stmt->execute([
                    $itemId,
                    $organizationId,
                    $itemName,
                    $sku,
                    $item['category'] ?? null,
                    $item['type'] ?? null,
                    $item['brand'] ?? null,
                    $item['color'] ?? null,
                    $item['size'] ?? null,
                    $item['unit_type'] ?? 'unit',
                    $item['unit_of_measure'] ?? null,
                    isset($item['units_per_box']) ? (int)$item['units_per_box'] : null,
                    $quantity,
                    (float)($item['reorder_level'] ?? 0),
                    $unitPrice,
                    $unitCost,
                    $item['supplier'] ?? null,
                    $locationId,
                ]);
                $insertedCount++;

                $isNewRow = !$existing;
                $delta = $quantity - $previousQty;

                // Batch: only a genuine new row (with stock) gets an initial batch.
                if ($isNewRow && $quantity > 0) {
                    $batchStmt = $pdo->prepare('INSERT INTO inventory_batches (id, organization_id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $batchStmt->execute([
                        generateUuid(),
                        $organizationId,
                        $sku,
                        $itemId,
                        'BULK-' . strtoupper(substr(uniqid(), -6)),
                        $quantity,
                        $quantity,
                        $unitCost,
                    ]);
                }

                // Stock Movements: log for every item where the quantity actually
                // changed -- previously never logged at all for bulk import,
                // so a whole CSV of new stock was invisible on this page.
                if ($delta !== 0) {
                    $movStmt = $pdo->prepare('INSERT INTO stock_movements (id, organization_id, item_id, item_name, change_amount, reason, location_id, user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $movStmt->execute([
                        generateUuid(),
                        $organizationId,
                        $itemId,
                        $itemName,
                        $delta,
                        $isNewRow ? 'Bulk Import (new item)' : 'Bulk Import (quantity updated)',
                        $locationId,
                        $auth['email'] ?? 'system'
                    ]);
                }

                // Audit Trail: previously never logged at all for bulk import.
                $auditStmt = $pdo->prepare('INSERT INTO audit_events (id, organization_id, event_type, entity_type, entity_id, sku, quantity_delta, unit_cost, actor_user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $auditStmt->execute([
                    generateUuid(),
                    $organizationId,
                    $isNewRow ? 'bulk_import_created' : 'bulk_import_updated',
                    'inventory_item',
                    $itemId,
                    $sku,
                    $delta,
                    $unitCost,
                    $auth['email'] ?? 'system'
                ]);

                // Activity Log: nothing anywhere previously called this at all,
                // for any action in the app -- this is the first real write to it.
                $actStmt = $pdo->prepare('INSERT INTO activity_logs (id, organization_id, user_id, user_email, action, item_name, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                $actStmt->execute([
                    generateUuid(),
                    $organizationId,
                    $auth['sub'] ?? null,
                    $auth['email'] ?? 'system',
                    $isNewRow ? 'created' : 'updated',
                    $itemName,
                    'inventory_item',
                    $itemId,
                    json_encode(['sku' => $sku, 'quantity' => $quantity, 'source' => 'bulk_import'])
                ]);
            }

            $pdo->commit();
            jsonSuccess(['imported' => $insertedCount], 200, "Successfully imported $insertedCount items");
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonError('Bulk import failed: ' . $e->getMessage(), 500);
        }
    }

    // Single item operations by ID
    if ($id) {
        switch ($method) {
            case 'GET':
                $stmt = $pdo->prepare('SELECT * FROM inventory_items WHERE id = ? AND organization_id = ? LIMIT 1');
                $stmt->execute([$id, $organizationId]);
                $item = $stmt->fetch();
                if (!$item) jsonError('Item not found', 404);
                jsonSuccess($item);
                break;

            case 'PUT':
            case 'PATCH':
                if ($auth['role'] === 'demo') jsonError('Demo account cannot modify inventory', 403);
                $input = getJsonInput();
                
                // Fetch current item for logging delta
                $currentStmt = $pdo->prepare('SELECT * FROM inventory_items WHERE id = ? AND organization_id = ?');
                $currentStmt->execute([$id, $organizationId]);
                $current = $currentStmt->fetch();
                if (!$current) jsonError('Item not found', 404);
                $locationId = array_key_exists('location_id', $input)
                    ? (trim((string)$input['location_id']) !== '' ? trim((string)$input['location_id']) : null)
                    : $current['location_id'];
                if ($locationId !== null) {
                    requireOrganizationLocation($pdo, (string)$locationId, $organizationId);
                }

                $stmt = $pdo->prepare('
                    UPDATE inventory_items SET
                        name = ?,
                        sku = ?,
                        category = ?,
                        type = ?,
                        brand = ?,
                        color = ?,
                        size = ?,
                        unit_type = ?,
                        unit_of_measure = ?,
                        units_per_box = ?,
                        unit_cost = ?,
                        bundle_yards = ?,
                        bundle_price = ?,
                        bundle_cost = ?,
                        bundle_quantity = ?,
                        yard_quantity = ?,
                        cut_size_mm = ?,
                        quantity = ?,
                        reorder_level = ?,
                        unit_price = ?,
                        supplier = ?,
                        location_id = ?,
                        last_updated = NOW()
                    WHERE id = ? AND organization_id = ?
                ');

                $unitOfMeasure = $input['unit_of_measure'] ?? $current['unit_of_measure'];
                $newBundleQuantity = array_key_exists('bundle_quantity', $input)
                    ? (float)$input['bundle_quantity']
                    : (float)($current['bundle_quantity'] ?? 0);
                $newYardQuantity = array_key_exists('yard_quantity', $input)
                    ? (float)$input['yard_quantity']
                    : (float)($current['yard_quantity'] ?? 0);
                $newQty = isset($input['quantity'])
                    ? (float)$input['quantity']
                    : (float)$current['quantity'];

                if ($unitOfMeasure === 'yard') {
                    if (array_key_exists('bundle_quantity', $input) || array_key_exists('yard_quantity', $input)) {
                        $newQty = ($newBundleQuantity * 100) + $newYardQuantity;
                    } else {
                        if ($newQty >= $newBundleQuantity * 100) {
                            $newYardQuantity = $newQty - ($newBundleQuantity * 100);
                        } else {
                            $newBundleQuantity = 0;
                            $newYardQuantity = $newQty;
                        }
                    }
                } else {
                    $newBundleQuantity = 0;
                    $newYardQuantity = 0;
                }

                $stmt->execute([
                    $input['name'] ?? $current['name'],
                    $input['sku'] ?? $current['sku'],
                    $input['category'] ?? $current['category'],
                    $input['type'] ?? $current['type'] ?? null,
                    $input['brand'] ?? $current['brand'] ?? null,
                    $input['color'] ?? $current['color'] ?? null,
                    $input['size'] ?? $current['size'] ?? null,
                    $input['unit_type'] ?? $current['unit_type'],
                    $input['unit_of_measure'] ?? $current['unit_of_measure'],
                    isset($input['units_per_box']) ? (int)$input['units_per_box'] : $current['units_per_box'],
                    isset($input['unit_cost']) ? (float)$input['unit_cost'] : $current['unit_cost'],
                    ($unitOfMeasure === 'yard')
                        ? 100.0
                        : (isset($input['bundle_yards']) ? (float)$input['bundle_yards'] : $current['bundle_yards']),
                    isset($input['bundle_price']) ? (float)$input['bundle_price'] : $current['bundle_price'],
                    isset($input['bundle_cost']) ? (float)$input['bundle_cost'] : $current['bundle_cost'],
                    $newBundleQuantity,
                    $newYardQuantity,
                    isset($input['cut_size_mm']) ? (float)$input['cut_size_mm'] : $current['cut_size_mm'],
                    $newQty,
                    isset($input['reorder_level']) ? (float)$input['reorder_level'] : (float)$current['reorder_level'],
                    isset($input['unit_price']) ? (float)$input['unit_price'] : (float)$current['unit_price'],
                    $input['supplier'] ?? $current['supplier'],
                    $locationId,
                    $id,
                    $organizationId
                ]);

                // If quantity changed, record stock movement
                $delta = $newQty - (float)$current['quantity'];
                if ($delta !== 0) {
                    $movStmt = $pdo->prepare('INSERT INTO stock_movements (id, organization_id, item_id, item_name, change_amount, reason, location_id, user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                    $movStmt->execute([
                        generateUuid(),
                        $organizationId,
                        $id,
                        $input['name'] ?? $current['name'],
                        $delta,
                        'Inventory Update / Manual Edit',
                        $locationId,
                        $auth['email'] ?? 'system'
                    ]);
                }

                // Return updated item
                $fetchUpdated = $pdo->prepare('SELECT * FROM inventory_items WHERE id = ? AND organization_id = ?');
                $fetchUpdated->execute([$id, $organizationId]);
                jsonSuccess($fetchUpdated->fetch(), 200, 'Item updated successfully');
                break;

            case 'DELETE':
                if ($auth['role'] === 'demo') jsonError('Demo account cannot delete inventory', 403);
                $imageStmt = $pdo->prepare('SELECT image_url FROM inventory_items WHERE id = ? AND organization_id = ?');
                $imageStmt->execute([$id, $organizationId]);
                $imageUrl = $imageStmt->fetchColumn();
                $stmt = $pdo->prepare('DELETE FROM inventory_items WHERE id = ? AND organization_id = ?');
                $stmt->execute([$id, $organizationId]);
                $filename = basename((string)(parse_url((string)$imageUrl, PHP_URL_PATH) ?: ''));
                if (preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp|gif)\z/i', $filename)) {
                    $imagePath = __DIR__ . '/../storage/product-images/' . $filename;
                    if (is_file($imagePath)) unlink($imagePath);
                }
                jsonSuccess(null, 200, 'Item deleted successfully');
                break;

            default:
                jsonError('Method not allowed', 405);
        }
    }

    // Collection operations: /api/inventory
    switch ($method) {
        case 'GET':
            $stmt = $pdo->prepare('
                SELECT i.*
                FROM inventory_items i
                WHERE i.organization_id = ?
                ORDER BY i.name ASC
            ');
            $stmt->execute([$organizationId]);
            $items = $stmt->fetchAll();
            jsonSuccess($items);
            break;

        case 'POST':
            if ($auth['role'] === 'demo') jsonError('Demo account cannot add inventory', 403);
            $input = getJsonInput();
            $name = trim($input['name'] ?? '');
            $sku = trim($input['sku'] ?? '');

            if (empty($name)) {
                jsonError('Product name is required', 400);
            }
            $locationId = trim((string)($input['location_id'] ?? ''));
            $locationId = $locationId !== '' ? $locationId : null;
            if ($locationId !== null) {
                requireOrganizationLocation($pdo, $locationId, $organizationId);
            }

            $id = generateUuid();
            if ($sku === '') {
                $sku = 'SKU-' . strtoupper(str_replace('-', '', $id));
            }

            // Check SKU uniqueness
            $check = $pdo->prepare('SELECT id FROM inventory_items WHERE sku = ? AND organization_id = ?');
            $check->execute([$sku, $organizationId]);
            if ($check->fetch()) {
                jsonError("Item with SKU '$sku' already exists", 400);
            }

            $quantity = (float)($input['quantity'] ?? 0);
            $reorderLevel = (float)($input['reorder_level'] ?? 0);
            $unitPrice = isset($input['unit_price']) ? (float)$input['unit_price'] : 0.00;
            // What was actually paid for the initial stock, for accurate
            // P&L margin. Falls back to unit_price only for old clients
            // that don't send this field yet -- not because cost and
            // price are assumed equal.
            $unitCost = isset($input['unit_cost']) ? (float)$input['unit_cost'] : $unitPrice;

            $stmt = $pdo->prepare('
                INSERT INTO inventory_items (id, organization_id, name, sku, category, type, brand, color, size, unit_type, unit_of_measure, units_per_box, unit_cost, bundle_yards, bundle_price, bundle_cost, bundle_quantity, yard_quantity, cut_size_mm, quantity, reorder_level, unit_price, supplier, location_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');

            $stmt->execute([
                $id,
                $organizationId,
                $name,
                $sku,
                $input['category'] ?? null,
                $input['type'] ?? null,
                $input['brand'] ?? null,
                $input['color'] ?? null,
                $input['size'] ?? null,
                $input['unit_type'] ?? 'unit',
                $input['unit_of_measure'] ?? null,
                isset($input['units_per_box']) ? (int)$input['units_per_box'] : null,
                $unitCost,
                (($input['unit_of_measure'] ?? null) === 'yard') ? 100.0
                    : (isset($input['bundle_yards']) ? (float)$input['bundle_yards'] : null),
                isset($input['bundle_price']) ? (float)$input['bundle_price'] : null,
                isset($input['bundle_cost']) ? (float)$input['bundle_cost'] : null,
                isset($input['bundle_quantity']) ? (float)$input['bundle_quantity'] : 0,
                isset($input['yard_quantity']) ? (float)$input['yard_quantity'] : (($input['unit_of_measure'] ?? null) === 'yard' ? $quantity : 0),
                isset($input['cut_size_mm']) ? (float)$input['cut_size_mm'] : null,
                $quantity,
                $reorderLevel,
                $unitPrice,
                $input['supplier'] ?? null,
                $locationId,
            ]);

            // If initial quantity > 0, log stock movement & create initial batch
            if ($quantity > 0) {
                $movStmt = $pdo->prepare('INSERT INTO stock_movements (id, organization_id, item_id, item_name, change_amount, reason, location_id, user_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $movStmt->execute([
                    generateUuid(),
                    $organizationId,
                    $id,
                    $name,
                    $quantity,
                    'Initial Stock Setup',
                    $locationId,
                    $auth['email'] ?? 'system'
                ]);

                $batchStmt = $pdo->prepare('INSERT INTO inventory_batches (id, organization_id, sku, inventory_item_id, batch_code, initial_quantity, on_hand_quantity, unit_cost) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
                $batchStmt->execute([
                    generateUuid(),
                    $organizationId,
                    $sku,
                    $id,
                    'INIT-' . strtoupper(substr(uniqid(), -6)),
                    $quantity,
                    $quantity,
                    $unitCost
                ]);
            }

            $fetchNew = $pdo->prepare('SELECT * FROM inventory_items WHERE id = ? AND organization_id = ?');
            $fetchNew->execute([$id, $organizationId]);
            jsonSuccess($fetchNew->fetch(), 201, 'Product created successfully');
            break;

        default:
            jsonError('Method not allowed', 405);
    }
}