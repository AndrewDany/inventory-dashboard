-- ============================================================
-- Inventory Suite - Initial Seed Data
-- ============================================================

-- 0. Default workspace for the isolated development/SaaS database
INSERT INTO `organizations` (`id`, `name`, `slug`) VALUES
('org-default-0001', 'Inventory Suite Demo', 'inventory-suite-demo')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 1. Default Admin & Staff Users
-- Password for admin@inventory.local is: Admin@12345 (bcrypt hashed)
-- Password for demo@inventory.local is: Demo@12345 (bcrypt hashed)
INSERT INTO `users` (`id`, `email`, `password_hash`, `role`, `created_at`) VALUES
('u-admin-0001', 'admin@inventory.local', '$2y$12$YcwEVjAi2VWM3n3PG4sXru54Pikh7zj.OqivQc5DWeijPYBRG6vqO', 'admin', NOW()),
('u-demo-0002', 'demo@inventory.local', '$2y$12$JJ2FCDAmd3rOTpCm1XWNbOth9RBONZFnyCG7UwO3cWKTnG4Jqnqh6', 'demo', NOW())
ON DUPLICATE KEY UPDATE `email` = VALUES(`email`), `password_hash` = VALUES(`password_hash`);

INSERT INTO `profiles` (`id`, `user_id`, `full_name`, `avatar_url`) VALUES
('p-admin-0001', 'u-admin-0001', 'System Administrator', NULL),
('p-demo-0002', 'u-demo-0002', 'Demo User', NULL)
ON DUPLICATE KEY UPDATE `full_name` = VALUES(`full_name`);

INSERT INTO `organization_members` (`organization_id`, `user_id`, `role`) VALUES
('org-default-0001', 'u-admin-0001', 'owner'),
('org-default-0001', 'u-demo-0002', 'demo')
ON DUPLICATE KEY UPDATE `role` = VALUES(`role`);

-- 2. Default Locations
INSERT INTO `locations` (`id`, `organization_id`, `name`, `address`, `is_active`) VALUES
('loc-main-01', 'org-default-0001', 'Main Warehouse', 'Accra Central Industrial Area', 1),
('loc-branch-02', 'org-default-0001', 'North Branch Store', 'Kumasi Commercial Hub', 1),
('loc-dock-03', 'org-default-0001', 'Tema Port Receiving Dock', 'Tema Harbour Area', 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 3. Default Suppliers
INSERT INTO `suppliers` (`id`, `organization_id`, `name`, `contact_email`, `phone`, `address`) VALUES
('sup-001', 'org-default-0001', 'Global Tech Supplies Ltd', 'sales@globaltech.com', '+233 24 111 2222', 'Airport City, Accra'),
('sup-002', 'org-default-0001', 'Industrial Tools & Hardware', 'orders@industrialtools.com', '+233 20 333 4444', 'Heavy Industrial Area, Tema')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 4. Initial Budget Setting
INSERT INTO `budget_settings` (`id`, `organization_id`, `monthly_budget`) VALUES
(1, 'org-default-0001', 50000.00)
ON DUPLICATE KEY UPDATE `monthly_budget` = VALUES(`monthly_budget`);

-- 5. System Settings
INSERT INTO `system_settings` (`organization_id`, `key`, `value`) VALUES
('org-default-0001', 'currency_symbol', 'GHC'),
('org-default-0001', 'currency_name', 'Ghana Cedi'),
('org-default-0001', 'low_stock_threshold', '5'),
('org-default-0001', 'app_name', 'Inventory Suite')
ON DUPLICATE KEY UPDATE `value` = VALUES(`value`);
