-- ============================================================================
-- Migration Segura para Produção: Planejamento, Revisão, Chamadas e Calendário
-- Data: 2026-12-05
-- Regras:
--   1. NÃO apaga nem sobrescreve dados existentes em produção.
--   2. Idempotente: pode ser executada mais de uma vez com segurança.
--   3. Apenas cria tabelas novas, adiciona colunas ausentes e garante a linha
--      base de configurações em system_settings (id = 1).
-- ============================================================================

DELIMITER $$

DROP PROCEDURE IF EXISTS `sge_add_col_if_missing`$$
CREATE PROCEDURE `sge_add_col_if_missing`(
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

-- 1. Tabelas novas (somente cria se não existirem)
CREATE TABLE IF NOT EXISTS `attendance_alerts` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `course_id` int(11) NOT NULL,
    `teacher_id` int(11) NOT NULL,
    `admin_id` int(11) DEFAULT NULL,
    `pending_date` date DEFAULT NULL,
    `message` varchar(255) DEFAULT NULL,
    `status` enum('pending','snoozed','resolved') NOT NULL DEFAULT 'pending',
    `snoozed_until` datetime DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_teacher_status` (`teacher_id`, `status`),
    KEY `idx_course_date` (`course_id`, `pending_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attendance_justifications` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `course_id` int(11) NOT NULL,
    `teacher_id` int(11) NOT NULL,
    `attendance_date` date NOT NULL,
    `justification` text NOT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_course_att_date` (`course_id`, `attendance_date`),
    KEY `idx_aj_teacher` (`teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lesson_plans` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` int(11) NOT NULL,
    `course_id` int(11) DEFAULT NULL,
    `title` varchar(255) NOT NULL,
    `content` text NOT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_lp_teacher` (`teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lesson_logs` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `course_id` int(11) NOT NULL,
    `teacher_id` int(11) NOT NULL,
    `lesson_date` date NOT NULL,
    `plan_id` int(11) DEFAULT NULL,
    `title` varchar(255) NOT NULL,
    `content` text DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_course_date` (`course_id`, `lesson_date`),
    KEY `idx_ll_teacher` (`teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lesson_schedule` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` int(11) NOT NULL,
    `course_id` int(11) NOT NULL,
    `plan_id` int(11) DEFAULT NULL,
    `period_type` enum('aula','semanal','quinzenal') NOT NULL DEFAULT 'semanal',
    `period_label` varchar(80) NOT NULL,
    `start_date` date NOT NULL,
    `end_date` date NOT NULL,
    `title` varchar(255) NOT NULL,
    `content` text DEFAULT NULL,
    `review_status` enum('pending','approved','flagged') NOT NULL DEFAULT 'pending',
    `admin_notes` text DEFAULT NULL,
    `reviewed_at` datetime DEFAULT NULL,
    `reviewed_by` int(11) DEFAULT NULL,
    `submission_status` enum('draft','ready') NOT NULL DEFAULT 'draft',
    `submitted_at` datetime DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_ls_teacher_course` (`teacher_id`, `course_id`),
    KEY `idx_ls_dates` (`course_id`, `start_date`, `end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `planning_alerts` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` int(11) NOT NULL,
    `admin_id` int(11) DEFAULT NULL,
    `message` varchar(255) NOT NULL,
    `status` enum('pending','resolved') NOT NULL DEFAULT 'pending',
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_pa_teacher_status` (`teacher_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `planning_course_reviews` (
    `course_id` int(11) NOT NULL,
    `teacher_id` int(11) NOT NULL,
    `general_notes` text DEFAULT NULL,
    `updated_by` int(11) DEFAULT NULL,
    `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`course_id`, `teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `planning_extensions` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` int(11) NOT NULL,
    `extended_until` date NOT NULL,
    `reason` varchar(255) DEFAULT NULL,
    `granted_by` int(11) DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_pe_teacher_date` (`teacher_id`, `extended_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `teacher_planning_dates` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `teacher_id` int(11) NOT NULL,
    `period_type` enum('aula','semanal','quinzenal','personalizado') NOT NULL DEFAULT 'quinzenal',
    `period_label` varchar(80) NOT NULL,
    `start_date` date NOT NULL,
    `end_date` date NOT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `unique_teacher_range` (`teacher_id`, `start_date`, `end_date`),
    KEY `idx_tpd_teacher` (`teacher_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Colunas ausentes em tabelas existentes
ALTER TABLE `enrollments`
    MODIFY COLUMN `status` ENUM('Pendente','Aprovada','Concluida','Cancelada') NOT NULL DEFAULT 'Pendente';

CALL `sge_add_col_if_missing`('enrollments', 'ended_at', 'DATETIME DEFAULT NULL AFTER `customDueDay`');
CALL `sge_add_col_if_missing`('enrollments', 'end_reason', 'ENUM(\'conclusao\',\'transferencia\',\'cancelamento\') DEFAULT NULL AFTER `ended_at`');

CALL `sge_add_col_if_missing`('courses', 'academic_year', 'INT(4) DEFAULT NULL AFTER `status`');

CALL `sge_add_col_if_missing`('system_settings', 'active_academic_year', 'INT(4) DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'academic_year_start', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'academic_year_end', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'semester1_end', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'semester2_start', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'planning_open_date', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'planning_close_date', 'DATE DEFAULT NULL');
CALL `sge_add_col_if_missing`('system_settings', 'planning_required', 'TINYINT(1) NOT NULL DEFAULT 0');

CALL `sge_add_col_if_missing`('lesson_schedule', 'review_status', 'ENUM(\'pending\',\'approved\',\'flagged\') NOT NULL DEFAULT \'pending\'');
CALL `sge_add_col_if_missing`('lesson_schedule', 'admin_notes', 'TEXT DEFAULT NULL');
CALL `sge_add_col_if_missing`('lesson_schedule', 'reviewed_at', 'DATETIME DEFAULT NULL');
CALL `sge_add_col_if_missing`('lesson_schedule', 'reviewed_by', 'INT(11) DEFAULT NULL');
CALL `sge_add_col_if_missing`('lesson_schedule', 'submission_status', 'ENUM(\'draft\',\'ready\') NOT NULL DEFAULT \'draft\'');
CALL `sge_add_col_if_missing`('lesson_schedule', 'submitted_at', 'DATETIME DEFAULT NULL');

DROP PROCEDURE IF EXISTS `sge_add_col_if_missing`;

-- 3. Linhas mínimas necessárias (sem sobrescrever dados de produção)
INSERT IGNORE INTO `system_settings` (`id`) VALUES (1);
UPDATE `system_settings`
SET `active_academic_year` = COALESCE(`active_academic_year`, YEAR(CURDATE()))
WHERE `id` = 1;
