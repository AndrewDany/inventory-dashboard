ALTER TABLE `inventory_items`
  ADD COLUMN `bundle_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0,
  ADD COLUMN `yard_quantity` DECIMAL(12, 6) NOT NULL DEFAULT 0;

UPDATE `inventory_items`
SET `yard_quantity` = `quantity`
WHERE `unit_of_measure` = 'yard';
