-- Preserve the per-unit POS discount separately from the discounted unit_price
-- so sale invoices and admin reprints can show an accurate discount breakdown.
-- Safe to re-run on MySQL versions that support ADD COLUMN IF NOT EXISTS.

ALTER TABLE `sales_order_items`
  ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12, 2) NOT NULL DEFAULT 0.00 AFTER `unit_price`;

DESCRIBE `sales_order_items`;
