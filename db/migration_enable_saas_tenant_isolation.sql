-- One-time migration for the dedicated SaaS database only.
-- Do not run this against the existing client's separate production database.
-- This preserves a single-workspace database by assigning its existing rows
-- to the bootstrap organization; SaaS tenants are added separately.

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

INSERT INTO `organizations` (`id`, `name`, `slug`)
VALUES (
  'org-default-0001',
  COALESCE((SELECT `value` FROM `system_settings` WHERE `key` = 'company_name' LIMIT 1), 'Inventory Workspace'),
  'inventory-suite-demo'
)
ON DUPLICATE KEY UPDATE `id` = VALUES(`id`);

ALTER TABLE `locations` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `suppliers` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `inventory_items` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `stock_movements` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `inventory_batches` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `inventory_adjustments` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `purchase_orders` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `purchase_order_items` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `sales_orders` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `sales_order_items` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `sales_order_payments` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `returns` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `expenses` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `budget_settings` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `activity_logs` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `audit_events` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `notifications` ADD COLUMN `organization_id` VARCHAR(36) NULL;
SET @has_notification_audience = (
  SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
  WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'notifications' AND `COLUMN_NAME` = 'audience'
);
SET @add_notification_audience = IF(
  @has_notification_audience = 0,
  'ALTER TABLE `notifications` ADD COLUMN `audience` ENUM(''all'', ''admin'') NOT NULL DEFAULT ''admin''',
  'SELECT 1'
);
PREPARE notification_audience_statement FROM @add_notification_audience;
EXECUTE notification_audience_statement;
DEALLOCATE PREPARE notification_audience_statement;
ALTER TABLE `system_settings` ADD COLUMN `organization_id` VARCHAR(36) NULL;
ALTER TABLE `customers` ADD COLUMN `organization_id` VARCHAR(36) NULL;

UPDATE `locations` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `suppliers` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `inventory_items` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `stock_movements` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `inventory_batches` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `inventory_adjustments` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `purchase_orders` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `purchase_order_items` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `sales_orders` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `sales_order_items` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `sales_order_payments` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `returns` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `expenses` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `budget_settings` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `activity_logs` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `audit_events` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `notifications` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `system_settings` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;
UPDATE `customers` SET `organization_id` = 'org-default-0001' WHERE `organization_id` IS NULL;

CREATE TABLE IF NOT EXISTS `organization_members` (
  `organization_id` VARCHAR(36) NOT NULL,
  `user_id` VARCHAR(36) NOT NULL,
  `role` ENUM('owner', 'admin', 'staff', 'demo') NOT NULL DEFAULT 'staff',
  `status` ENUM('active', 'suspended', 'invited') NOT NULL DEFAULT 'active',
  `location_id` VARCHAR(36) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`organization_id`, `user_id`),
  KEY `idx_org_members_user` (`user_id`),
  CONSTRAINT `fk_org_members_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_org_members_location` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `organization_members` (`organization_id`, `user_id`, `role`, `status`, `location_id`)
SELECT
  'org-default-0001',
  u.`id`,
  CASE WHEN u.`role` = 'admin' THEN 'owner' ELSE u.`role` END,
  CASE WHEN u.`status` = 'suspended' THEN 'suspended' ELSE 'active' END,
  l.`id`
FROM `users` u
LEFT JOIN `profiles` p ON p.`user_id` = u.`id`
LEFT JOIN `locations` l ON l.`id` = p.`location_id` AND l.`organization_id` = 'org-default-0001'
ON DUPLICATE KEY UPDATE `role` = VALUES(`role`), `status` = VALUES(`status`), `location_id` = VALUES(`location_id`);

ALTER TABLE `locations` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_locations_organization` (`organization_id`), ADD CONSTRAINT `fk_locations_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `suppliers` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_suppliers_organization` (`organization_id`), ADD CONSTRAINT `fk_suppliers_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `inventory_items` DROP INDEX `sku`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_inventory_organization_sku` (`organization_id`, `sku`), ADD CONSTRAINT `fk_inventory_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `stock_movements` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_movements_organization_created` (`organization_id`, `created_at`), ADD CONSTRAINT `fk_movements_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `inventory_batches` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_batches_organization_sku` (`organization_id`, `sku`), ADD CONSTRAINT `fk_batches_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `inventory_adjustments` DROP INDEX `adjustment_number`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_adjustments_organization_number` (`organization_id`, `adjustment_number`), ADD CONSTRAINT `fk_adjustments_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `purchase_orders` DROP INDEX `po_number`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_po_organization_number` (`organization_id`, `po_number`), ADD CONSTRAINT `fk_po_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `purchase_order_items` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_poi_organization` (`organization_id`), ADD CONSTRAINT `fk_poi_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `sales_orders` DROP INDEX `so_number`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_so_organization_number` (`organization_id`, `so_number`), ADD CONSTRAINT `fk_so_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `sales_order_items` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_soi_organization` (`organization_id`), ADD CONSTRAINT `fk_soi_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `sales_order_payments` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_sop_organization` (`organization_id`), ADD CONSTRAINT `fk_sop_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `returns` DROP INDEX `return_number`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_returns_organization_number` (`organization_id`, `return_number`), ADD CONSTRAINT `fk_returns_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `expenses` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_expenses_organization_date` (`organization_id`, `date`), ADD CONSTRAINT `fk_expenses_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `budget_settings` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_budget_organization` (`organization_id`), ADD CONSTRAINT `fk_budget_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `activity_logs` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_activity_organization_created` (`organization_id`, `created_at`), ADD CONSTRAINT `fk_activity_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `audit_events` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_audit_organization_created` (`organization_id`, `created_at`), ADD CONSTRAINT `fk_audit_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `notifications` MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD KEY `idx_notifications_organization_read` (`organization_id`, `is_read`), ADD CONSTRAINT `fk_notifications_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `system_settings` DROP PRIMARY KEY, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD PRIMARY KEY (`organization_id`, `key`), ADD CONSTRAINT `fk_settings_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;
ALTER TABLE `customers` DROP INDEX `phone`, MODIFY `organization_id` VARCHAR(36) NOT NULL, ADD UNIQUE KEY `uq_customers_organization_phone` (`organization_id`, `phone`), ADD CONSTRAINT `fk_customers_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE;

-- This file is intentionally a one-time migration. Back up the dedicated SaaS database first.
