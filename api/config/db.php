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
        CREATE TABLE IF NOT EXISTS `customers` (
          `id` VARCHAR(36) NOT NULL,
          `full_name` VARCHAR(255) NOT NULL,
          `phone` VARCHAR(50) NOT NULL UNIQUE,
          `email` VARCHAR(255) NULL,
          `delivery_address` TEXT NULL,
          `first_purchase_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `last_purchase_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `idx_customers_phone` (`phone`)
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