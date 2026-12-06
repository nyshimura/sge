-- ============================================================================
-- Migration: Categorias Financeiras Personalizáveis & Patrimônio/Depreciação
-- Data: 2026-12-06
-- ============================================================================

CREATE TABLE IF NOT EXISTS `financial_categories` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `type` ENUM('expense','cash_inflow') NOT NULL DEFAULT 'expense',
    `name` VARCHAR(100) NOT NULL,
    `active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_type_name` (`type`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `financial_categories` (`type`, `name`, `active`) VALUES
('expense', 'Pró-labore', 1),
('expense', 'Assessoria Acadêmica', 1),
('expense', 'Eventos / Bilheteria', 1),
('expense', 'Imposto Funcultura', 1),
('expense', 'Insumos / Materiais', 1),
('expense', 'Aluguel / Condomínio', 1),
('expense', 'Água / Luz / Internet', 1),
('expense', 'Manutenção', 1),
('expense', 'Impostos / Taxas Gerais', 1),
('expense', 'Outros', 1),
('cash_inflow', 'Bilheteria de Evento', 1),
('cash_inflow', 'Assessoria Acadêmica', 1),
('cash_inflow', 'Troco / Reforço', 1),
('cash_inflow', 'Transferência / Depósito', 1),
('cash_inflow', 'Outros', 1);

CREATE TABLE IF NOT EXISTS `patrimony_assets` (
    `id` INT(11) NOT NULL AUTO_INCREMENT,
    `patrimony_code` VARCHAR(50) NULL,
    `name` VARCHAR(255) NOT NULL,
    `category` VARCHAR(100) NOT NULL DEFAULT 'Instrumentos Musicais',
    `serial_number` VARCHAR(100) NULL,
    `location` VARCHAR(120) NULL,
    `acquisition_date` DATE NOT NULL,
    `acquisition_value` DECIMAL(10,2) NOT NULL,
    `residual_value` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    `useful_life_months` INT(11) NOT NULL DEFAULT 60,
    `condition_status` ENUM('Em uso','Em manutenção','Baixado') NOT NULL DEFAULT 'Em uso',
    `notes` TEXT NULL,
    `created_by` INT(11) NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_patrimony_status` (`condition_status`),
    KEY `idx_patrimony_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
