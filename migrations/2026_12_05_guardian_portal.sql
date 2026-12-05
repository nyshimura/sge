-- Migration Segura para Produção: Portal do Responsável & Solicitação de Mudança de Turma
-- Data: 2026-12-05

DELIMITER $$
DROP PROCEDURE IF EXISTS `sge_add_col_if_missing_gp`$$
CREATE PROCEDURE `sge_add_col_if_missing_gp`(
    IN p_table VARCHAR(64),
    IN p_column VARCHAR(64),
    IN p_definition TEXT
)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM `INFORMATION_SCHEMA`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = p_table AND `COLUMN_NAME` = p_column
    ) THEN
        SET @sql_stmt = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
        PREPARE stmt FROM @sql_stmt;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END$$
DELIMITER ;

CALL `sge_add_col_if_missing_gp`('users', 'guardian_user_id', 'INT(11) DEFAULT NULL');
DROP PROCEDURE IF EXISTS `sge_add_col_if_missing_gp`;

CREATE TABLE IF NOT EXISTS `course_change_requests` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `student_id` int(11) NOT NULL,
    `requested_by` int(11) DEFAULT NULL,
    `current_course_id` int(11) NOT NULL,
    `desired_course_id` int(11) NOT NULL,
    `reason` text DEFAULT NULL,
    `status` enum('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    `admin_notes` varchar(255) DEFAULT NULL,
    `reviewed_by` int(11) DEFAULT NULL,
    `reviewed_at` datetime DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_ccr_student` (`student_id`),
    KEY `idx_ccr_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
