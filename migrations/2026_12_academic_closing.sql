-- Migration: Academic Year Closing & Safe Enrollment Completion
-- Date: 2026-12-05

ALTER TABLE `enrollments`
    MODIFY COLUMN `status` ENUM('Pendente','Aprovada','Concluida','Cancelada') NOT NULL DEFAULT 'Pendente',
    ADD COLUMN `ended_at` DATETIME DEFAULT NULL AFTER `customDueDay`,
    ADD COLUMN `end_reason` ENUM('conclusao','transferencia','cancelamento') DEFAULT NULL AFTER `ended_at`;

ALTER TABLE `courses`
    ADD COLUMN `academic_year` INT(4) DEFAULT NULL AFTER `status`;
