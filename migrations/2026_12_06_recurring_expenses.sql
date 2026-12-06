-- ============================================================================
-- Migration: Despesas Fixas Mensais (Pró-labore) & Categorias de Caixa
-- Data: 2026-12-06
-- ============================================================================

CREATE TABLE IF NOT EXISTS `recurring_expenses` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `description` VARCHAR(255) NOT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Pró-labore',
    `amount` DECIMAL(10,2) NOT NULL,
    `due_day` TINYINT(2) NOT NULL DEFAULT 5,
    `default_method` VARCHAR(50) NOT NULL DEFAULT 'pix_manual',
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_by` INT(11) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rec_active` (`active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

DROP PROCEDURE IF EXISTS `sge_rec_add_col_if_missing`$$
CREATE PROCEDURE `sge_rec_add_col_if_missing`(
    IN p_table VARCHAR(64),
    IN p_column VARCHAR(64),
    IN p_definition TEXT
)
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM `INFORMATION_SCHEMA`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE()
          AND `TABLE_NAME` = p_table
          AND `COLUMN_NAME` = p_column
    ) THEN
        SET @sql_stmt = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
        PREPARE stmt FROM @sql_stmt;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END$$

DELIMITER ;

CALL `sge_rec_add_col_if_missing`('financial_expenses', 'recurring_id', 'INT(11) NULL AFTER `notes`');
CALL `sge_rec_add_col_if_missing`('financial_expenses', 'reference_month', 'VARCHAR(7) NULL AFTER `recurring_id`');
CALL `sge_rec_add_col_if_missing`('cash_movements', 'category', 'VARCHAR(80) NULL AFTER `type`');

DROP PROCEDURE IF EXISTS `sge_rec_add_col_if_missing`;
