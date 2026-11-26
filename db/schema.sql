-- ============================================================
-- Inventory Suite - Complete MySQL Database Schema (InnoDB)
-- Compatible with MySQL 5.7+, MySQL 8.0+, MariaDB 10.3+ (cPanel / phpMyAdmin)
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

-- ------------------------------------------------------------
-- 1. Users & Authentication
-- ------------------------------------------------------------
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

CREATE TABLE IF NOT EXISTS `users` (
  `id` VARCHAR(36) NOT NULL,
  `email` VARCHAR(255) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin', 'staff', 'demo') NOT NULL DEFAULT 'staff',
  `status` ENUM('active', 'suspended') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `profiles` (
  `id` VARCHAR(36) NOT NULL,
  `user_id` VARCHAR(36) NOT NULL UNIQUE,
  `full_name` VARCHAR(255) NULL,
  `avatar_url` TEXT NULL,
  `location_id` VARCHAR(36) NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  CONSTRAINT `fk_profiles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 2. Locations & Suppliers
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `locations` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `address` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_locations_organization` (`organization_id`),
  CONSTRAINT `fk_locations_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `suppliers` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `contact_email` VARCHAR(255) NULL,
  `phone` VARCHAR(100) NULL,
  `address` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_suppliers_organization` (`organization_id`),
  CONSTRAINT `fk_suppliers_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- ------------------------------------------------------------
-- 3. Inventory Items Catalog
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `inventory_items` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `sku` VARCHAR(100) NOT NULL,
  `category` VARCHAR(100) NULL,
  `type` VARCHAR(100) NULL,
  `brand` VARCHAR(100) NULL,
  `color` VARCHAR(50) NULL,
  `size` VARCHAR(50) NULL,
  `image_url` VARCHAR(500) NULL,
  `unit_type` ENUM('unit', 'box', 'weight') NOT NULL DEFAULT 'unit',
  `unit_of_measure` VARCHAR(50) NULL,
  `units_per_box` INT NULL DEFAULT NULL,
  `unit_cost` DECIMAL(12, 2) NULL DEFAULT NULL,
  `bundle_yards` DECIMAL(12, 4) NULL DEFAULT NULL,
  `bundle_price` DECIMAL(12, 2) NULL DEFAULT NULL,
  `bundle_cost` DECIMAL(12, 2) NULL DEFAULT NULL,
  `bundle_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `yard_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `cut_size_mm` DECIMAL(8, 2) NULL DEFAULT NULL,
  `quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `reorder_level` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `unit_price` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `supplier` VARCHAR(255) NULL,
  `location_id` VARCHAR(36) NULL,
  `last_updated` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_organization_sku` (`organization_id`, `sku`),
  KEY `idx_inventory_category` (`category`),
  KEY `idx_inventory_location` (`location_id`),
  CONSTRAINT `fk_inventory_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_inventory_location` FOREIGN KEY (`location_id`) REFERENCES `locations` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 4. Stock Movements Audit
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `item_id` VARCHAR(36) NULL,
  `item_name` VARCHAR(255) NOT NULL,
  `change_amount` DECIMAL(12, 6) NOT NULL,
  `reason` VARCHAR(255) NULL,
  `location_id` VARCHAR(36) NULL,
  `user_email` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_movements_organization_created` (`organization_id`, `created_at`),
  KEY `idx_movements_item` (`item_id`),
  KEY `idx_movements_created` (`created_at`),
  CONSTRAINT `fk_movements_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 5. FIFO Batches
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `inventory_batches` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `sku` VARCHAR(100) NOT NULL,
  `inventory_item_id` VARCHAR(36) NULL,
  `batch_code` VARCHAR(100) NOT NULL,
  `initial_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `on_hand_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `unit_cost` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `expiry_date` DATE NULL,
  `received_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batches_organization_sku` (`organization_id`, `sku`),
  KEY `idx_batches_on_hand` (`on_hand_quantity`),
  KEY `idx_batches_received` (`received_date`),
  CONSTRAINT `fk_batches_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 6. Inventory Adjustments
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `inventory_adjustments` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `adjustment_number` VARCHAR(100) NOT NULL,
  `status` VARCHAR(50) NOT NULL DEFAULT 'completed',
  `inventory_item_id` VARCHAR(36) NULL,
  `sku` VARCHAR(100) NOT NULL,
  `replacement_sku` VARCHAR(100) NULL,
  `location_id` VARCHAR(36) NOT NULL,
  `quantity_delta` DECIMAL(12, 6) NOT NULL,
  `reason` ENUM('manual_add', 'manual_remove', 'cycle_count', 'write_off', 'other') NOT NULL,
  `notes` TEXT NULL,
  `created_by` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_adjustments_organization_number` (`organization_id`, `adjustment_number`),
  KEY `idx_adjustments_created` (`organization_id`, `created_at`),
  CONSTRAINT `fk_adjustments_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 7. Purchase Orders (Procurement)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `purchase_orders` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `po_number` VARCHAR(100) NOT NULL,
  `supplier_id` VARCHAR(36) NULL,
  `status` ENUM('draft', 'ordered', 'received', 'cancelled') NOT NULL DEFAULT 'ordered',
  `notes` TEXT NULL,
  `created_by` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_po_organization_number` (`organization_id`, `po_number`),
  KEY `idx_po_supplier` (`organization_id`, `supplier_id`),
  KEY `idx_po_status` (`status`),
  CONSTRAINT `fk_po_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_po_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchase_order_items` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `po_id` VARCHAR(36) NOT NULL,
  `sku` VARCHAR(100) NOT NULL,
  `inventory_item_id` VARCHAR(36) NULL,
  `quantity_ordered` DECIMAL(12, 6) NOT NULL,
  `quantity_received` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `unit_cost` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'GHC',
  PRIMARY KEY (`id`),
  KEY `idx_poi_po_id` (`po_id`),
  KEY `idx_poi_organization` (`organization_id`),
  CONSTRAINT `fk_poi_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_poi_po` FOREIGN KEY (`po_id`) REFERENCES `purchase_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 8. Sales Orders & Point of Sale
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sales_orders` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `so_number` VARCHAR(100) NOT NULL,
  `status` ENUM('draft', 'confirmed', 'shipped', 'cancelled') NOT NULL DEFAULT 'confirmed',
  `notes` TEXT NULL,
  `customer_name` VARCHAR(255) NULL,
  `customer_phone` VARCHAR(50) NULL,
  `customer_id` VARCHAR(36) NULL,
  `is_preorder` TINYINT(1) NOT NULL DEFAULT 0,
  `fulfillment_method` ENUM('pickup', 'delivery') NOT NULL DEFAULT 'pickup',
  `delivery_address` TEXT NULL,
  `deposit_amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `amount_paid` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `due_date` DATE NULL,
  `created_by` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_so_organization_number` (`organization_id`, `so_number`),
  KEY `idx_so_status` (`status`),
  KEY `idx_so_preorder` (`is_preorder`),
  KEY `idx_so_customer` (`customer_id`),
  KEY `idx_so_due_date` (`organization_id`, `due_date`),
  CONSTRAINT `fk_so_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales_order_items` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `so_id` VARCHAR(36) NOT NULL,
  `sku` VARCHAR(100) NOT NULL,
  `inventory_item_id` VARCHAR(36) NULL,
  `quantity_ordered` DECIMAL(12, 6) NOT NULL,
  `quantity_shipped` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  `unit_price` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00,
  `sale_unit` VARCHAR(30) NULL,
  `unit_cost` DECIMAL(12, 2) NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'GHC',
  PRIMARY KEY (`id`),
  KEY `idx_soi_so_id` (`so_id`),
  KEY `idx_soi_organization` (`organization_id`),
  CONSTRAINT `fk_soi_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_soi_so` FOREIGN KEY (`so_id`) REFERENCES `sales_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales_order_payments` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `so_id` VARCHAR(36) NOT NULL,
  `amount` DECIMAL(12, 2) NOT NULL,
  `payment_method` VARCHAR(100) NOT NULL DEFAULT 'Cash',
  `received_by` VARCHAR(255) NULL,
  `paid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sop_so_id` (`so_id`),
  KEY `idx_sop_organization` (`organization_id`),
  KEY `idx_sop_paid_at` (`paid_at`),
  CONSTRAINT `fk_sop_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sop_so` FOREIGN KEY (`so_id`) REFERENCES `sales_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 9. Returns & Replacements
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `returns` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `return_number` VARCHAR(100) NOT NULL,
  `return_type` ENUM('customer_return', 'damaged_stock', 'supplier_return') NOT NULL,
  `inventory_item_id` VARCHAR(36) NULL,
  `sku` VARCHAR(100) NOT NULL,
  `replacement_sku` VARCHAR(100) NULL,
  `location_id` VARCHAR(36) NOT NULL,
  `quantity` DECIMAL(12, 6) NOT NULL,
  `unit_cost` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `refund_amount` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `refund_amount_estimated` TINYINT(1) NOT NULL DEFAULT 0,
  `reason` ENUM('damaged', 'defective', 'wrong_item', 'expired', 'other') NOT NULL,
  `resolution` ENUM('replace', 'refund', 'restock', 'write_off', 'supplier_credit') NOT NULL,
  `status` ENUM('pending', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  `reference_so_id` VARCHAR(36) NULL,
  `supplier_id` VARCHAR(36) NULL,
  `customer_name` VARCHAR(255) NULL,
  `notes` TEXT NULL,
  `created_by` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `resolved_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_returns_organization_number` (`organization_id`, `return_number`),
  KEY `idx_returns_status` (`organization_id`, `status`),
  KEY `idx_returns_created` (`organization_id`, `created_at`),
  CONSTRAINT `fk_returns_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 10. Expenses & Financial Controls
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `expenses` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `date` DATE NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `description` TEXT NOT NULL,
  `amount` DECIMAL(12, 2) NOT NULL,
  `payment_method` VARCHAR(100) NULL,
  `vendor` VARCHAR(255) NULL,
  `receipt_url` TEXT NULL,
  `created_by` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_expenses_date` (`organization_id`, `date`),
  KEY `idx_expenses_category` (`organization_id`, `category`),
  CONSTRAINT `fk_expenses_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `budget_settings` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `organization_id` VARCHAR(36) NOT NULL,
  `monthly_budget` DECIMAL(12, 2) NOT NULL DEFAULT 50000.00,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budget_organization` (`organization_id`),
  CONSTRAINT `fk_budget_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 11. Activity Logs, Audit Trail & System Settings
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `user_id` VARCHAR(36) NULL,
  `user_email` VARCHAR(255) NULL,
  `action` VARCHAR(255) NOT NULL,
  `item_name` VARCHAR(255) NULL,
  `entity_type` VARCHAR(100) NULL,
  `entity_id` VARCHAR(100) NULL,
  `details` JSON NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_created` (`organization_id`, `created_at`),
  CONSTRAINT `fk_activity_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_events` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `event_type` VARCHAR(100) NOT NULL,
  `entity_type` VARCHAR(100) NULL,
  `entity_id` VARCHAR(100) NULL,
  `sku` VARCHAR(100) NULL,
  `quantity_delta` DECIMAL(12, 6) NULL DEFAULT 0,
  `unit_cost` DECIMAL(12, 2) NULL DEFAULT 0.00,
  `actor_user_email` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_created` (`organization_id`, `created_at`),
  KEY `idx_audit_sku` (`organization_id`, `sku`),
  CONSTRAINT `fk_audit_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `notifications` (
  `id` VARCHAR(36) NOT NULL,
  `organization_id` VARCHAR(36) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `message` TEXT NOT NULL,
  `type` ENUM('info', 'warning', 'danger', 'success') NOT NULL DEFAULT 'info',
  `audience` ENUM('all', 'admin') NOT NULL DEFAULT 'admin',
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_read` (`organization_id`, `is_read`),
  CONSTRAINT `fk_notifications_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `organization_id` VARCHAR(36) NOT NULL,
  `key` VARCHAR(100) NOT NULL,
  `value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`organization_id`, `key`),
  CONSTRAINT `fk_settings_organization` FOREIGN KEY (`organization_id`) REFERENCES `organizations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 12. Customers Directory
-- ------------------------------------------------------------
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

SET FOREIGN_KEY_CHECKS = 1;
