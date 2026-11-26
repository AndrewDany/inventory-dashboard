-- Run this in phpMyAdmin SQL tab to diagnose the "no items" issue
-- Copy ALL of this and paste it, then click Go

SELECT 'ORGANIZATIONS' AS section, id, name, slug, status FROM organizations;

SELECT 'ITEM ORG DISTRIBUTION' AS section, organization_id, COUNT(*) AS item_count
FROM inventory_items
GROUP BY organization_id;

SELECT 'USER MEMBERSHIPS' AS section, u.email, om.organization_id, om.role, om.status
FROM organization_members om
JOIN users u ON u.id = om.user_id;

SELECT 'USERS' AS section, id, email, status FROM users;
