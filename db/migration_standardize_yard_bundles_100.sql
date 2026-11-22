-- Standardize every priced yard bundle to 100 yards per bundle.
UPDATE `inventory_items`
SET `bundle_yards` = 100
WHERE `unit_of_measure` = 'yard'
  AND `bundle_price` IS NOT NULL;
