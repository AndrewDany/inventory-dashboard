-- ============================================================
-- Migration: Fix "no items" on production dashboard
-- Problem:   Users can log in but dashboard shows "No items yet"
--            because inventory_items have NULL or mismatched
--            organization_id vs what the JWT carries.
-- Fix:       Ensure org exists, add ALL users as members, and
--            backfill ALL inventory_items to org-default-0001.
-- Safe to re-run: uses ON DUPLICATE KEY / conditional logic.
-- ============================================================

-- Step 1: Ensure the org exists with the correct name
INSERT INTO `organizations` (`id`, `name`, `slug`, `status`)
VALUES ('org-default-0001', 'Sam-Dam Ventures', 'sam-dam-ventures', 'active')
ON DUPLICATE KEY UPDATE
    `name`   = 'Sam-Dam Ventures',
    `slug`   = 'sam-dam-ventures',
    `status` = 'active';

-- Step 2: Add ALL active users into organization_members
-- Oldest user (by created_at) becomes owner, rest become staff.
-- ON DUPLICATE KEY UPDATE is a no-op — safe for existing members.
INSERT INTO `organization_members` (`organization_id`, `user_id`, `role`, `status`)
SELECT
    'org-default-0001'  AS organization_id,
    u.id                AS user_id,
    CASE
        WHEN u.id = (SELECT id FROM users ORDER BY created_at ASC LIMIT 1)
        THEN 'owner'
        ELSE 'staff'
    END                 AS role,
    'active'            AS status
FROM `users` u
WHERE u.status = 'active'
ON DUPLICATE KEY UPDATE
    `status` = 'active';

-- Step 3: Backfill inventory_items — covers BOTH null and any stale org_id
-- This ensures ALL items are visible after login regardless of previous state.
UPDATE `inventory_items`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL
   OR `organization_id` NOT IN (SELECT `id` FROM `organizations`);

-- Step 4: Backfill other tenant tables (NULL rows only — safe)
UPDATE `customers`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `sales_orders`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `locations`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `suppliers`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `stock_movements`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `expenses`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

UPDATE `activity_logs`
SET `organization_id` = 'org-default-0001'
WHERE `organization_id` IS NULL;

-- Verify: run this SELECT after to confirm items are now visible
-- SELECT COUNT(*) AS item_count FROM inventory_items WHERE organization_id = 'org-default-0001';
