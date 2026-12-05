<?php
// includes/schema_upgrade.php
// Garante de forma idempotente que as colunas e ENUMs necessários para o Fechamento Letivo existam no banco.

function ensureAcademicClosingSchema(PDO $pdo) {
    try {
        // 1. Verifica ENUM de enrollments.status
        $stmtEnum = $pdo->query("
            SELECT COLUMN_TYPE 
            FROM INFORMATION_SCHEMA.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
              AND TABLE_NAME = 'enrollments' 
              AND COLUMN_NAME = 'status'
        ");
        $colType = $stmtEnum->fetchColumn();
        if ($colType && strpos($colType, "'Concluida'") === false) {
            $pdo->exec("ALTER TABLE `enrollments` MODIFY COLUMN `status` ENUM('Pendente','Aprovada','Concluida','Cancelada') NOT NULL DEFAULT 'Pendente'");
        }

        // 2. Verifica colunas ended_at e end_reason em enrollments
        $stmtCols = $pdo->query("
            SELECT COLUMN_NAME 
            FROM INFORMATION_SCHEMA.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
              AND TABLE_NAME = 'enrollments'
              AND COLUMN_NAME IN ('ended_at', 'end_reason')
        ");
        $existingEnrollCols = $stmtCols->fetchAll(PDO::FETCH_COLUMN);

        if (!in_array('ended_at', $existingEnrollCols)) {
            $pdo->exec("ALTER TABLE `enrollments` ADD COLUMN `ended_at` DATETIME DEFAULT NULL AFTER `customDueDay`");
        }
        if (!in_array('end_reason', $existingEnrollCols)) {
            $pdo->exec("ALTER TABLE `enrollments` ADD COLUMN `end_reason` ENUM('conclusao','transferencia','cancelamento') DEFAULT NULL AFTER `ended_at`");
        }

        // 3. Verifica coluna academic_year em courses
        $stmtCourseCol = $pdo->query("
            SELECT COUNT(*) 
            FROM INFORMATION_SCHEMA.COLUMNS 
            WHERE TABLE_SCHEMA = DATABASE() 
              AND TABLE_NAME = 'courses' 
              AND COLUMN_NAME = 'academic_year'
        ");
        if ((int)$stmtCourseCol->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `courses` ADD COLUMN `academic_year` INT(4) DEFAULT NULL AFTER `status`");
        }
    } catch (Exception $e) {
        // Falha silenciosa para não quebrar páginas caso o usuário do BD não tenha ALTER;
        // o arquivo migrations/2026_12_academic_closing.sql pode ser aplicado manualmente.
    }
}

function ensureAttendanceAlertsSchema(PDO $pdo) {
    try {
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        // Silencioso
    }
}

function ensureAcademicContentSchema(PDO $pdo) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `lesson_plans` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `course_id` int(11) DEFAULT NULL,
                `title` varchar(255) NOT NULL,
                `content` text NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_lp_teacher` (`teacher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        $pdo->exec("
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
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_ls_teacher_course` (`teacher_id`, `course_id`),
                KEY `idx_ls_dates` (`course_id`, `start_date`, `end_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        // Silencioso
    }
}

function ensureAcademicCalendarSchema(PDO $pdo) {
    try {
        $cols = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'system_settings'
              AND COLUMN_NAME IN ('active_academic_year','academic_year_start','academic_year_end','semester1_end','semester2_start')
        ")->fetchAll(PDO::FETCH_COLUMN);

        if (!in_array('active_academic_year', $cols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `active_academic_year` INT(4) DEFAULT NULL");
        }
        if (!in_array('academic_year_start', $cols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `academic_year_start` DATE DEFAULT NULL");
        }
        if (!in_array('academic_year_end', $cols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `academic_year_end` DATE DEFAULT NULL");
        }
        if (!in_array('semester1_end', $cols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `semester1_end` DATE DEFAULT NULL");
        }
        if (!in_array('semester2_start', $cols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `semester2_start` DATE DEFAULT NULL");
        }
    } catch (Exception $e) {
        // Silencioso
    }
}

function ensurePlanningGovernanceSchema(PDO $pdo) {
    try {
        // 1. Prazo global e obrigatoriedade em system_settings
        $sysCols = $pdo->query("
            SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_settings'
              AND COLUMN_NAME IN ('planning_open_date', 'planning_close_date', 'planning_required')
        ")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('planning_open_date', $sysCols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `planning_open_date` DATE DEFAULT NULL");
        }
        if (!in_array('planning_close_date', $sysCols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `planning_close_date` DATE DEFAULT NULL");
        }
        if (!in_array('planning_required', $sysCols)) {
            $pdo->exec("ALTER TABLE `system_settings` ADD COLUMN `planning_required` TINYINT(1) NOT NULL DEFAULT 0");
        }

        // 5. Alertas persistentes de planejamento (não somem até o professor enviar o planejamento)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_alerts` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `admin_id` int(11) DEFAULT NULL,
                `message` varchar(255) NOT NULL,
                `status` enum('pending','resolved') NOT NULL DEFAULT 'pending',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_pa_teacher_status` (`teacher_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Parecer geral da coordenação por turma/professor
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_course_reviews` (
                `course_id` int(11) NOT NULL,
                `teacher_id` int(11) NOT NULL,
                `general_notes` text DEFAULT NULL,
                `updated_by` int(11) DEFAULT NULL,
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`course_id`, `teacher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 2. Campos de aprovação/apontamento e envio (draft/ready) em lesson_schedule
        $lsCols = $pdo->query("
            SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lesson_schedule'
              AND COLUMN_NAME IN ('review_status', 'admin_notes', 'reviewed_at', 'reviewed_by', 'submission_status', 'submitted_at')
        ")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('review_status', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `review_status` ENUM('pending','approved','flagged') NOT NULL DEFAULT 'pending'");
        }
        if (!in_array('admin_notes', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `admin_notes` TEXT DEFAULT NULL");
        }
        if (!in_array('reviewed_at', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `reviewed_at` DATETIME DEFAULT NULL");
        }
        if (!in_array('reviewed_by', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `reviewed_by` INT(11) DEFAULT NULL");
        }
        if (!in_array('submission_status', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `submission_status` ENUM('draft','ready') NOT NULL DEFAULT 'draft'");
        }
        if (!in_array('submitted_at', $lsCols)) {
            $pdo->exec("ALTER TABLE `lesson_schedule` ADD COLUMN `submitted_at` DATETIME DEFAULT NULL");
        }

        // 3. Tabela de autorizações/novos prazos individuais
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `planning_extensions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `extended_until` date NOT NULL,
                `reason` varchar(255) DEFAULT NULL,
                `granted_by` int(11) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_pe_teacher_date` (`teacher_id`, `extended_until`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // 4. Tabela de datas importadas/personalizadas pelo professor (acumulativa, não sobrescreve)
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        // Silencioso
    }
}

function ensureGuardianPortalSchema(PDO $pdo) {
    try {
        $uCols = $pdo->query("
            SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
              AND COLUMN_NAME = 'guardian_user_id'
        ")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('guardian_user_id', $uCols)) {
            $pdo->exec("ALTER TABLE `users` ADD COLUMN `guardian_user_id` INT(11) DEFAULT NULL, ADD KEY `idx_users_guardian_uid` (`guardian_user_id`)");
        }

        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Exception $e) {
        // Silencioso
    }
}
?>
