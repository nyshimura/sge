-- ============================================================================
-- Migration Segura: Gestão Financeira v2 (CCRN)
-- Data: 2026-12-06
-- Regras:
--   1. Idempotente: pode ser executada mais de uma vez com segurança.
--   2. Preserva todos os dados existentes em payments e demais tabelas.
-- ============================================================================

DELIMITER $$

DROP PROCEDURE IF EXISTS `sge_fin_add_col_if_missing`$$
CREATE PROCEDURE `sge_fin_add_col_if_missing`(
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

CALL `sge_fin_add_col_if_missing`('payments', 'settled_by', 'INT(11) NULL AFTER `method`');
CALL `sge_fin_add_col_if_missing`('payments', 'settled_at', 'DATETIME NULL AFTER `settled_by`');
CALL `sge_fin_add_col_if_missing`('payments', 'notes', 'TEXT NULL AFTER `settled_at`');
CALL `sge_fin_add_col_if_missing`('users', 'pix_key', 'VARCHAR(255) NULL AFTER `role_title`');

DROP PROCEDURE IF EXISTS `sge_fin_add_col_if_missing`;

CREATE TABLE IF NOT EXISTS `financial_expenses` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `description` VARCHAR(255) NOT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Outros',
    `amount` DECIMAL(10,2) NOT NULL,
    `due_date` DATE NOT NULL,
    `paid_at` DATETIME NULL,
    `status` ENUM('Pendente','Pago','Cancelado') NOT NULL DEFAULT 'Pendente',
    `payment_method` VARCHAR(50) NULL,
    `receipt_path` VARCHAR(255) NULL,
    `created_by` INT(11) NULL,
    `paid_by` INT(11) NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_exp_status_due` (`status`, `due_date`),
    KEY `idx_exp_paid_at` (`paid_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `teacher_payouts` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` INT(11) NOT NULL,
    `reference_month` VARCHAR(7) NOT NULL,
    `gross_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `paid_amount` DECIMAL(10,2) NOT NULL,
    `payment_method` VARCHAR(50) NOT NULL DEFAULT 'pix',
    `pix_key_used` VARCHAR(255) NULL,
    `paid_at` DATETIME NOT NULL,
    `paid_by` INT(11) NULL,
    `receipt_code` VARCHAR(64) NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_payout_teacher_month` (`teacher_id`, `reference_month`),
    KEY `idx_payout_paid_at` (`paid_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cash_movements` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `type` ENUM('entrada','saida','transferencia','deposito_banco') NOT NULL,
    `origin_box` VARCHAR(50) NOT NULL DEFAULT 'caixa_fisico',
    `destination_box` VARCHAR(50) NULL,
    `amount` DECIMAL(10,2) NOT NULL,
    `description` VARCHAR(255) NOT NULL,
    `movement_date` DATETIME NOT NULL,
    `created_by` INT(11) NULL,
    `notes` TEXT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cash_date_type` (`movement_date`, `type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `closing_access_logs` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `user_id` INT(11) NOT NULL,
    `reference_month` VARCHAR(7) NOT NULL,
    `action` VARCHAR(50) NOT NULL DEFAULT 'view_closing',
    `ip_address` VARCHAR(45) NULL,
    `accessed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_closing_user_month` (`user_id`, `reference_month`),
    KEY `idx_closing_accessed_at` (`accessed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
