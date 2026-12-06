-- ============================================================================
-- Migration: Auditoria de Edição no Histórico de Repasses (teacher_payouts)
-- Data: 2026-12-06
-- ============================================================================

DELIMITER $$

DROP PROCEDURE IF EXISTS `sge_pa_add_col_if_missing`$$
CREATE PROCEDURE `sge_pa_add_col_if_missing`(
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

CALL `sge_pa_add_col_if_missing`('teacher_payouts', 'updated_by', 'INT(11) NULL AFTER `notes`');
CALL `sge_pa_add_col_if_missing`('teacher_payouts', 'updated_at', 'DATETIME NULL AFTER `updated_by`');
CALL `sge_pa_add_col_if_missing`('teacher_payouts', 'edit_reason', 'VARCHAR(255) NULL AFTER `updated_at`');

DROP PROCEDURE IF EXISTS `sge_pa_add_col_if_missing`;

CREATE TABLE IF NOT EXISTS `teacher_payout_audit_logs` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `payout_id` INT(11) NOT NULL,
    `edited_by` INT(11) NOT NULL,
    `old_amount` DECIMAL(10,2) NOT NULL,
    `new_amount` DECIMAL(10,2) NOT NULL,
    `old_method` VARCHAR(50) NOT NULL,
    `new_method` VARCHAR(50) NOT NULL,
    `old_reference_month` VARCHAR(7) NOT NULL,
    `new_reference_month` VARCHAR(7) NOT NULL,
    `reason` VARCHAR(255) NOT NULL,
    `edited_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_tpal_payout` (`payout_id`),
    KEY `idx_tpal_edited_at` (`edited_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
