-- Add an optional replacement SKU to return records.
SET @col_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'returns'
      AND COLUMN_NAME = 'replacement_sku'
);

SET @sql = IF(
    @col_exists = 0,
    'ALTER TABLE `returns` ADD COLUMN `replacement_sku` VARCHAR(100) NULL AFTER `sku`',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
