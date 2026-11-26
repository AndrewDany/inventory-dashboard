<?php
// ============================================================
// Database PDO Connection
// ============================================================

declare(strict_types=1);

$config = require __DIR__ . '/config.php';

// Allow override via a simple db_config.php file if present (useful on cPanel)
$localDbConfig = __DIR__ . '/db_config.php';
if (file_exists($localDbConfig)) {
    $custom = require $localDbConfig;
    if (is_array($custom)) {
        $config['db'] = array_merge($config['db'], $custom);
    }
}

foreach ([
    'host' => 'DB_HOST',
    'port' => 'DB_PORT',
    'database' => 'DB_NAME',
    'username' => 'DB_USER',
    'password' => 'DB_PASS',
] as $key => $environmentVariable) {
    $value = getenv($environmentVariable);
    if ($value !== false) {
        $config['db'][$key] = $value;
    }
}

$db = $config['db'];

$dsn = sprintf(
    'mysql:host=%s;port=%s;dbname=%s;charset=%s',
    $db['host'],
    $db['port'],
    $db['database'],
    $db['charset']
);

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $db['username'], $db['password'], $options);

    // Force this session's clock to UTC, which equals Ghana local time
    // (UTC+0, no daylight saving). Without this, NOW()/CURRENT_TIMESTAMP
    // defaults use the DB server's own system timezone, which may not
    // match Accra time and was causing login/logout timestamps (and
    // every other auto-timestamped record) to be off by several hours.
    $pdo->exec("SET time_zone = '+00:00'");

    // Ensure critical tables exist (auto-migration for cPanel/existing DBs)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `organizations` (
          `id` VARCHAR(36) NOT NULL,
          `name` VARCHAR(255) NOT NULL,
          `slug` VARCHAR(100) NOT NULL,
          `status` ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_organizations_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        INSERT INTO `organizations` (`id`, `name`, `slug`)
        VALUES ('org-default-0001', 'Primary Workspace', 'primary-workspace')
        ON DUPLICATE KEY UPDATE `id` = VALUES(`id`)
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `organization_members` (
          `organization_id` VARCHAR(36) NOT NULL,
          `user_id` VARCHAR(36) NOT NULL,
          `role` ENUM('owner', 'admin', 'staff', 'demo') NOT NULL DEFAULT 'staff',
          `status` ENUM('active', 'suspended', 'invited') NOT NULL DEFAULT 'active',
          `location_id` VARCHAR(36) NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`organization_id`, `user_id`),
          KEY `idx_org_members_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `app_migrations` (
          `migration_key` VARCHAR(100) NOT NULL,
          `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`migration_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $tenantTables = [
        'locations',
        'suppliers',
        'inventory_items',
        'stock_movements',
        'inventory_batches',
        'inventory_adjustments',
        'purchase_orders',
        'purchase_order_items',
        'sales_orders',
        'sales_order_items',
        'sales_order_payments',
        'returns',
        'expenses',
        'budget_settings',
        'activity_logs',
        'audit_events',
        'notifications',
        'system_settings',
        'customers',
    ];

    foreach ($tenantTables as $tableName) {
        $tableExists = $pdo->prepare("
            SELECT COUNT(*)
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        ");
        $tableExists->execute([$tableName]);
        if ((int)$tableExists->fetchColumn() === 0) {
            continue;
        }

        $columnExists = $pdo->prepare("
            SELECT COUNT(*)
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND COLUMN_NAME = 'organization_id'
        ");
        $columnExists->execute([$tableName]);
        if ((int)$columnExists->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `{$tableName}` ADD COLUMN `organization_id` VARCHAR(36) NULL");
        }

        $pdo->exec("UPDATE `{$tableName}` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL");
    }

    $bundleQuantityColumn = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'inventory_items'
          AND COLUMN_NAME = 'bundle_quantity'
    ");
    $bundleQuantityColumn->execute();
    if ((int)$bundleQuantityColumn->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `inventory_items`
            ADD COLUMN `bundle_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0
        ");
    }

    $yardQuantityColumn = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'inventory_items'
          AND COLUMN_NAME = 'yard_quantity'
    ");
    $yardQuantityColumn->execute();
    if ((int)$yardQuantityColumn->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `inventory_items`
            ADD COLUMN `yard_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0
        ");
        $pdo->exec("
            UPDATE `inventory_items`
            SET `yard_quantity` = `quantity`
            WHERE `unit_of_measure` = 'yard'
        ");
    } else {
        $pdo->exec("
            UPDATE `inventory_items`
            SET `yard_quantity` = `quantity`
            WHERE `unit_of_measure` = 'yard'
              AND `yard_quantity` = 0
              AND `bundle_quantity` = 0
              AND `quantity` > 0
        ");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `customers` (
          `id` VARCHAR(36) NOT NULL,
          `organization_id` VARCHAR(36) NOT NULL,
          `full_name` VARCHAR(255) NOT NULL,
          `phone` VARCHAR(50) NOT NULL,
          `email` VARCHAR(255) NULL,
          `delivery_address` TEXT NULL,
          `credit_limit` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
          `first_purchase_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `last_purchase_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_customers_organization_phone` (`organization_id`, `phone`),
          KEY `idx_customers_phone` (`organization_id`, `phone`),
          CONSTRAINT `fk_customers_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $discountColumn = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'sales_order_items'
          AND COLUMN_NAME = 'discount_amount'
    ");
    $discountColumn->execute();
    if ((int)$discountColumn->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `sales_order_items`
            ADD COLUMN `discount_amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 AFTER `unit_price`
        ");
    }

    $replacementSkuColumn = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'returns'
          AND COLUMN_NAME = 'replacement_sku'
    ");
    $replacementSkuColumn->execute();
    if ((int)$replacementSkuColumn->fetchColumn() === 0) {
        $pdo->exec("
            ALTER TABLE `returns`
            ADD COLUMN `replacement_sku` VARCHAR(100) NULL AFTER `sku`
        ");
    }

    $legacyTenantMigrationKey = 'move_legacy_tenant_data_to_sam_dam';
    $migrationCheck = $pdo->prepare("
        SELECT COUNT(*)
        FROM `app_migrations`
        WHERE `migration_key` = ?
    ");
    $migrationCheck->execute([$legacyTenantMigrationKey]);

    if ((int)$migrationCheck->fetchColumn() === 0) {
        // Prefer a workspace explicitly named for Sam-Dam. If the bootstrap
        // workspace is the only one, treat it as the sole client's workspace
        // rather than creating a separate SaaS/demo membership.
        $clientOrganizations = $pdo->query("
            SELECT `id`
            FROM `organizations`
            WHERE `status` = 'active'
              AND `id` <> 'org-default-0001'
              AND (
                LOWER(`name`) LIKE '%sam%dam%'
                OR LOWER(`slug`) LIKE '%sam%dam%'
              )
        ")->fetchAll(PDO::FETCH_COLUMN);

        if (count($clientOrganizations) === 0) {
            $activeOrganizations = $pdo->query("
                SELECT `id`
                FROM `organizations`
                WHERE `status` = 'active'
            ")->fetchAll(PDO::FETCH_COLUMN);
            if (count($activeOrganizations) === 1 && $activeOrganizations[0] === 'org-default-0001') {
                $pdo->exec("
                    UPDATE `organizations`
                    SET `name` = 'Sam-Dam Ventures'
                    WHERE `id` = 'org-default-0001'
                ");
                $clientOrganizations = ['org-default-0001'];
            }
        }

        if (count($clientOrganizations) === 1) {
            $clientOrganizationId = (string)$clientOrganizations[0];
            $pdo->beginTransaction();
            try {
                if ($clientOrganizationId !== 'org-default-0001') {
                    foreach ($tenantTables as $tableName) {
                        $tableExists = $pdo->prepare("
                            SELECT COUNT(*)
                            FROM information_schema.TABLES
                            WHERE TABLE_SCHEMA = DATABASE()
                              AND TABLE_NAME = ?
                        ");
                        $tableExists->execute([$tableName]);
                        if ((int)$tableExists->fetchColumn() === 0) {
                            continue;
                        }

                        $columnExists = $pdo->prepare("
                            SELECT COUNT(*)
                            FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = DATABASE()
                              AND TABLE_NAME = ?
                              AND COLUMN_NAME = 'organization_id'
                        ");
                        $columnExists->execute([$tableName]);
                        if ((int)$columnExists->fetchColumn() === 0) {
                            continue;
                        }

                        if ($tableName === 'system_settings') {
                            $pdo->prepare("
                                DELETE legacy_setting
                                FROM `system_settings` AS legacy_setting
                                INNER JOIN `system_settings` AS client_setting
                                  ON client_setting.`organization_id` = ?
                                 AND client_setting.`key` = legacy_setting.`key`
                                WHERE legacy_setting.`organization_id` = 'org-default-0001'
                            ")->execute([$clientOrganizationId]);
                        } elseif ($tableName === 'budget_settings') {
                            $pdo->prepare("
                                DELETE legacy_budget
                                FROM `budget_settings` AS legacy_budget
                                INNER JOIN `budget_settings` AS client_budget
                                  ON client_budget.`organization_id` = ?
                                WHERE legacy_budget.`organization_id` = 'org-default-0001'
                            ")->execute([$clientOrganizationId]);
                        }

                        $pdo->prepare("
                            UPDATE `{$tableName}`
                            SET `organization_id` = ?
                            WHERE `organization_id` = 'org-default-0001'
                        ")->execute([$clientOrganizationId]);
                    }

                    $pdo->exec("
                        DELETE FROM `organization_members`
                        WHERE `organization_id` = 'org-default-0001'
                    ");
                } else {
                    $pdo->exec("
                        DELETE FROM `organization_members`
                        WHERE `organization_id` = 'org-default-0001'
                          AND `role` = 'demo'
                    ");
                }

                $pdo->prepare("
                    INSERT INTO `app_migrations` (`migration_key`)
                    VALUES (?)
                ")->execute([$legacyTenantMigrationKey]);

                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
        }
    }
} catch (PDOException $e) {
    error_log('Database connection or initialization failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Database connection failed. Check the local DB_* settings in .env.local.'
    ]);
    exit;
}

return $pdo;