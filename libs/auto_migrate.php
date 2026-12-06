<?php
/**
 * libs/auto_migrate.php
 * Sistema de Atualização Robusto v2.0
 * - Download Seguro
 * - Extração Inteligente (detecta subpastas do GitHub)
 * - Migração de Banco idempotente (não quebra se já existir)
 */

// 1. Configurações de Ambiente
if (ob_get_length()) ob_clean(); // Limpa buffers anteriores
ob_start(); // Inicia novo buffer para garantir JSON puro no final

set_time_limit(600); // 10 minutos limite
ini_set('display_errors', 0); // Não mostrar erros na tela (quebra o JSON)
ini_set('memory_limit', '256M');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');

// --- CREDENCIAIS DO REPOSITÓRIO ---
define('GITHUB_USER',   'nyshimura');      
define('GITHUB_REPO',   'sge');  
define('GITHUB_BRANCH', 'main');             
define('GITHUB_TOKEN',  ''); // Deixe vazio se for repositório público

// 2. Conexão com Banco de Dados
$conn = null;
$dbConfigFile = __DIR__ . '/../config/database.php';

if (file_exists($dbConfigFile)) {
    require_once $dbConfigFile;
    if (isset($pdo)) $conn = $pdo;
}

// Array de Resposta Padrão
$response = [
    'success' => false,
    'update_available' => false,
    'logs' => [],
    'version_local' => '0.0.0',
    'version_remote' => '---'
];

function addLog(&$resp, $msg, $type = 'info') {
    $timestamp = date('H:i:s');
    $resp['logs'][] = ['msg' => "[$timestamp] $msg", 'type' => $type];
}

// --- FUNÇÕES DE VERSÃO ---
function getLocalVersion() {
    $path = __DIR__ . '/../package.json';
    clearstatcache(true, $path);
    return file_exists($path) ? (json_decode(file_get_contents($path), true)['version'] ?? '0.0.0') : '0.0.0';
}

function getRemoteVersion() {
    $url = "https://raw.githubusercontent.com/" . GITHUB_USER . "/" . GITHUB_REPO . "/" . GITHUB_BRANCH . "/package.json";
    
    $headers = [
        'User-Agent: PHP-Updater',
        'Cache-Control: no-cache'
    ];
    if (!empty(GITHUB_TOKEN)) {
        $headers[] = "Authorization: token " . GITHUB_TOKEN;
    }

    $c = false;
    // Tenta usar cURL primeiro (melhor para servidores em produção onde allow_url_fopen pode estar desativado)
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Evita erros de certificado em algumas hospedagens
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        $c = curl_exec($ch);
        curl_close($ch);
    } 
    
    // Se o cURL falhar ou não existir, usa file_get_contents como fallback
    if (!$c) {
        $opts = [
            'http' => [
                'method' => 'GET',
                'header' => $headers
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false
            ]
        ];
        $ctx = stream_context_create($opts);
        $c = @file_get_contents($url, false, $ctx);
    }

    return $c ? (json_decode($c, true)['version'] ?? null) : null;
}

// --- MIGRAÇÕES DE BANCO DE DADOS (LISTA COMPLETA) ---
function getMigrations() {
    return [
        // 1. Configurações e Pagamentos (Antigos)
        ['type'=>'col', 't'=>'system_settings', 'c'=>'term_text_adult', 'sql'=>"ALTER TABLE system_settings ADD COLUMN term_text_adult text DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'term_text_minor', 'sql'=>"ALTER TABLE system_settings ADD COLUMN term_text_minor text DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'mp_client_id', 'sql'=>"ALTER TABLE system_settings ADD COLUMN mp_client_id VARCHAR(255) NULL AFTER mp_access_token"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'mp_client_secret', 'sql'=>"ALTER TABLE system_settings ADD COLUMN mp_client_secret VARCHAR(255) NULL AFTER mp_client_id"],
        ['type'=>'col', 't'=>'payments', 'c'=>'method', 'sql'=>"ALTER TABLE `payments` ADD COLUMN `method` varchar(50) DEFAULT NULL AFTER `paymentDate`"],
        ['type'=>'col', 't'=>'courses', 'c'=>'thumbnail', 'sql'=>"ALTER TABLE courses ADD COLUMN thumbnail LONGTEXT DEFAULT NULL"],
        
        // 2. Tabelas Básicas
        ['type'=>'tbl', 't'=>'school_recess', 'sql'=>"CREATE TABLE IF NOT EXISTS school_recess (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"],
        ['type'=>'tbl', 't'=>'course_teachers', 'sql'=>"CREATE TABLE IF NOT EXISTS `course_teachers` (`id` int(11) NOT NULL AUTO_INCREMENT, `courseId` int(11) NOT NULL, `teacherId` int(11) NOT NULL, `commissionRate` decimal(5,2) DEFAULT 0.00, `createdAt` timestamp NULL DEFAULT current_timestamp(), PRIMARY KEY (`id`), KEY `courseId` (`courseId`), KEY `teacherId` (`teacherId`), CONSTRAINT `course_teachers_ibfk_1` FOREIGN KEY (`courseId`) REFERENCES `courses` (`id`) ON DELETE CASCADE, CONSTRAINT `course_teachers_ibfk_2` FOREIGN KEY (`teacherId`) REFERENCES `users` (`id`) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;"],

        // 3. NOVAS TABELAS DE EVENTOS (O que implementamos hoje)
        [
            'type' => 'tbl', 
            't' => 'event_terms', 
            'sql' => "CREATE TABLE IF NOT EXISTS `event_terms` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `courseId` int(11) NOT NULL,
                `title` varchar(255) NOT NULL,
                `content` longtext NOT NULL,
                `status` enum('active','concluded') NOT NULL DEFAULT 'active',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `courseId` (`courseId`),
                CONSTRAINT `event_terms_ibfk_1` FOREIGN KEY (`courseId`) REFERENCES `courses` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        [
            'type' => 'tbl', 
            't' => 'event_term_responses', 
            'sql' => "CREATE TABLE IF NOT EXISTS `event_term_responses` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `term_id` int(11) NOT NULL,
                `studentId` int(11) NOT NULL,
                `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
                `responded_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `term_id` (`term_id`),
                KEY `studentId` (`studentId`),
                CONSTRAINT `event_resp_ibfk_1` FOREIGN KEY (`term_id`) REFERENCES `event_terms` (`id`) ON DELETE CASCADE,
                CONSTRAINT `event_resp_ibfk_2` FOREIGN KEY (`studentId`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        // 4. Garante a coluna STATUS na tabela de eventos (caso a tabela já existisse sem ela)
        ['type'=>'col', 't'=>'event_terms', 'c'=>'status', 'sql'=>"ALTER TABLE `event_terms` ADD COLUMN `status` ENUM('active', 'concluded') NOT NULL DEFAULT 'active' AFTER `content`"],
        
        // 5. Carteirinhas (ID Cards)
        [
            'type' => 'tbl',
            't' => 'id_card_templates',
            'sql' => "CREATE TABLE IF NOT EXISTS `id_card_templates` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `name` varchar(150) NOT NULL,
                `background_image` longtext DEFAULT NULL,
                `template_text` text DEFAULT NULL,
                `orientation` char(1) NOT NULL DEFAULT 'L',
                `created_at` timestamp NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;"
        ],
        ['type'=>'col', 't'=>'id_card_templates', 'c'=>'orientation', 'sql'=>"ALTER TABLE `id_card_templates` ADD COLUMN `orientation` char(1) NOT NULL DEFAULT 'L'"],
        ['type'=>'col', 't'=>'courses', 'c'=>'id_card_template_id', 'sql'=>"ALTER TABLE `courses` ADD COLUMN `id_card_template_id` int(11) DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'teacher_id_card_template_id', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `teacher_id_card_template_id` int(11) DEFAULT NULL"],
        ['type'=>'col', 't'=>'users', 'c'=>'role_title', 'sql'=>"ALTER TABLE `users` ADD COLUMN `role_title` varchar(100) DEFAULT NULL"],

        // 6. Fechamento Letivo, Frequência e Planejamento (v2.1.0)
        ['type'=>'sql', 't'=>'enrollments', 'sql'=>"ALTER TABLE `enrollments` MODIFY COLUMN `status` ENUM('Pendente','Aprovada','Concluida','Cancelada') NOT NULL DEFAULT 'Pendente'"],
        ['type'=>'col', 't'=>'enrollments', 'c'=>'ended_at', 'sql'=>"ALTER TABLE `enrollments` ADD COLUMN `ended_at` DATETIME DEFAULT NULL AFTER `customDueDay`"],
        ['type'=>'col', 't'=>'enrollments', 'c'=>'end_reason', 'sql'=>"ALTER TABLE `enrollments` ADD COLUMN `end_reason` ENUM('conclusao','transferencia','cancelamento') DEFAULT NULL AFTER `ended_at`"],
        ['type'=>'col', 't'=>'courses', 'c'=>'academic_year', 'sql'=>"ALTER TABLE `courses` ADD COLUMN `academic_year` INT(4) DEFAULT NULL AFTER `status`"],

        ['type'=>'col', 't'=>'system_settings', 'c'=>'active_academic_year', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `active_academic_year` INT(4) DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'academic_year_start', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `academic_year_start` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'academic_year_end', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `academic_year_end` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'semester1_end', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `semester1_end` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'semester2_start', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `semester2_start` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'planning_open_date', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `planning_open_date` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'planning_close_date', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `planning_close_date` DATE DEFAULT NULL"],
        ['type'=>'col', 't'=>'system_settings', 'c'=>'planning_required', 'sql'=>"ALTER TABLE `system_settings` ADD COLUMN `planning_required` TINYINT(1) NOT NULL DEFAULT 0"],

        [
            'type' => 'tbl',
            't' => 'attendance_alerts',
            'sql' => "CREATE TABLE IF NOT EXISTS `attendance_alerts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'attendance_justifications',
            'sql' => "CREATE TABLE IF NOT EXISTS `attendance_justifications` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `course_id` int(11) NOT NULL,
                `teacher_id` int(11) NOT NULL,
                `attendance_date` date NOT NULL,
                `justification` text NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `unique_course_att_date` (`course_id`, `attendance_date`),
                KEY `idx_aj_teacher` (`teacher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'lesson_plans',
            'sql' => "CREATE TABLE IF NOT EXISTS `lesson_plans` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `course_id` int(11) DEFAULT NULL,
                `title` varchar(255) NOT NULL,
                `content` text NOT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_lp_teacher` (`teacher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'lesson_logs',
            'sql' => "CREATE TABLE IF NOT EXISTS `lesson_logs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'lesson_schedule',
            'sql' => "CREATE TABLE IF NOT EXISTS `lesson_schedule` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'review_status', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `review_status` ENUM('pending','approved','flagged') NOT NULL DEFAULT 'pending'"],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'admin_notes', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `admin_notes` TEXT DEFAULT NULL"],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'reviewed_at', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `reviewed_at` DATETIME DEFAULT NULL"],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'reviewed_by', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `reviewed_by` INT(11) DEFAULT NULL"],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'submission_status', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `submission_status` ENUM('draft','ready') NOT NULL DEFAULT 'draft'"],
        ['type'=>'col', 't'=>'lesson_schedule', 'c'=>'submitted_at', 'sql'=>"ALTER TABLE `lesson_schedule` ADD COLUMN `submitted_at` DATETIME DEFAULT NULL"],
        [
            'type' => 'tbl',
            't' => 'planning_alerts',
            'sql' => "CREATE TABLE IF NOT EXISTS `planning_alerts` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `admin_id` int(11) DEFAULT NULL,
                `message` varchar(255) NOT NULL,
                `status` enum('pending','resolved') NOT NULL DEFAULT 'pending',
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_pa_teacher_status` (`teacher_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'planning_course_reviews',
            'sql' => "CREATE TABLE IF NOT EXISTS `planning_course_reviews` (
                `course_id` int(11) NOT NULL,
                `teacher_id` int(11) NOT NULL,
                `general_notes` text DEFAULT NULL,
                `updated_by` int(11) DEFAULT NULL,
                `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
                PRIMARY KEY (`course_id`, `teacher_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'planning_extensions',
            'sql' => "CREATE TABLE IF NOT EXISTS `planning_extensions` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `teacher_id` int(11) NOT NULL,
                `extended_until` date NOT NULL,
                `reason` varchar(255) DEFAULT NULL,
                `granted_by` int(11) DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_pe_teacher_date` (`teacher_id`, `extended_until`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'teacher_planning_dates',
            'sql' => "CREATE TABLE IF NOT EXISTS `teacher_planning_dates` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        ['type'=>'sql', 't'=>'system_settings', 'sql'=>"INSERT IGNORE INTO `system_settings` (`id`) VALUES (1)"],
        ['type'=>'sql', 't'=>'system_settings', 'sql'=>"UPDATE `system_settings` SET `active_academic_year` = COALESCE(`active_academic_year`, YEAR(CURDATE())) WHERE `id` = 1"],

        // 7. Portal do Responsável & Solicitação de Mudança de Turma (v2.2.0)
        ['type'=>'col', 't'=>'users', 'c'=>'guardian_user_id', 'sql'=>"ALTER TABLE `users` ADD COLUMN `guardian_user_id` INT(11) DEFAULT NULL, ADD KEY `idx_users_guardian_uid` (`guardian_user_id`)"],
        [
            'type' => 'tbl',
            't' => 'course_change_requests',
            'sql' => "CREATE TABLE IF NOT EXISTS `course_change_requests` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],

        // 8. Gestão Financeira v2 (v2.3.0)
        ['type'=>'col', 't'=>'payments', 'c'=>'settled_by', 'sql'=>"ALTER TABLE `payments` ADD COLUMN `settled_by` INT(11) NULL AFTER `method`"],
        ['type'=>'col', 't'=>'payments', 'c'=>'settled_at', 'sql'=>"ALTER TABLE `payments` ADD COLUMN `settled_at` DATETIME NULL AFTER `settled_by`"],
        ['type'=>'col', 't'=>'payments', 'c'=>'notes', 'sql'=>"ALTER TABLE `payments` ADD COLUMN `notes` TEXT NULL AFTER `settled_at`"],
        ['type'=>'col', 't'=>'users', 'c'=>'pix_key', 'sql'=>"ALTER TABLE `users` ADD COLUMN `pix_key` VARCHAR(255) NULL AFTER `role_title`"],
        [
            'type' => 'tbl',
            't' => 'financial_expenses',
            'sql' => "CREATE TABLE IF NOT EXISTS `financial_expenses` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'teacher_payouts',
            'sql' => "CREATE TABLE IF NOT EXISTS `teacher_payouts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'cash_movements',
            'sql' => "CREATE TABLE IF NOT EXISTS `cash_movements` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ],
        [
            'type' => 'tbl',
            't' => 'closing_access_logs',
            'sql' => "CREATE TABLE IF NOT EXISTS `closing_access_logs` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `user_id` INT(11) NOT NULL,
                `reference_month` VARCHAR(7) NOT NULL,
                `action` VARCHAR(50) NOT NULL DEFAULT 'view_closing',
                `ip_address` VARCHAR(45) NULL,
                `accessed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_closing_user_month` (`user_id`, `reference_month`),
                KEY `idx_closing_accessed_at` (`accessed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ]
    ];
}

function runMigrations($conn, &$resp) {
    if (!$conn) {
        addLog($resp, "AVISO: Sem conexão com banco. Migrações puladas.", 'warning');
        return;
    }

    $migrations = getMigrations();
    addLog($resp, "Verificando " . count($migrations) . " migrações...", 'info');

    foreach ($migrations as $mig) {
        $table = $mig['t'];
        $sql   = $mig['sql'];
        $type  = $mig['type'];

        try {
            if ($type === 'col') {
                $col = $mig['c'];
                // Verifica se a tabela existe
                $stmtT = $conn->query("SHOW TABLES LIKE '$table'");
                if ($stmtT->rowCount() > 0) {
                    // Verifica se a coluna já existe
                    $stmtC = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$col'");
                    if ($stmtC->rowCount() == 0) {
                        $conn->exec($sql);
                        addLog($resp, "DB: Coluna '$col' criada em '$table'.", 'success');
                    }
                }
            } 
            elseif ($type === 'tbl') {
                // Tenta criar tabela (IF NOT EXISTS já resolve, mas o log ajuda)
                $stmtT = $conn->query("SHOW TABLES LIKE '$table'");
                if ($stmtT->rowCount() == 0) {
                    $conn->exec($sql);
                    addLog($resp, "DB: Tabela '$table' criada.", 'success');
                }
            }
            elseif ($type === 'sql') {
                $conn->exec($sql);
            }
        } catch (Exception $e) {
            // Loga erro mas não para o script (pode ser erro de sintaxe ou algo menor)
            addLog($resp, "Erro DB ($table): " . $e->getMessage(), 'warning');
        }
    }

    runSqlMigrationFiles($conn, $resp);
}

/**
 * Executa automaticamente arquivos SQL novos em /migrations/*.sql
 * (respeitando diretivas DELIMITER e registrando em schema_migrations).
 */
function runSqlMigrationFiles($conn, &$resp) {
    $migDir = dirname(__DIR__) . '/migrations';
    if (!is_dir($migDir)) return;

    $files = glob($migDir . '/*.sql');
    if (empty($files)) return;
    sort($files, SORT_STRING);

    try {
        $conn->exec("CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `filename` VARCHAR(255) NOT NULL,
            `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Exception $e) {
        addLog($resp, "Erro ao criar schema_migrations: " . $e->getMessage(), 'warning');
        return;
    }

    $applied = [];
    try {
        $rows = $conn->query("SELECT filename FROM `schema_migrations`")->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($rows)) $applied = array_flip($rows);
    } catch (Exception $e) {}

    foreach ($files as $filePath) {
        $fname = basename($filePath);
        if (isset($applied[$fname])) continue;

        $content = @file_get_contents($filePath);
        if ($content === false || trim($content) === '') continue;

        $delimiter = ';';
        $buffer = '';
        $hadError = false;
        $lines = preg_split("/\r\n|\n|\r/", $content);

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || strpos($trimmed, '--') === 0 || strpos($trimmed, '#') === 0) {
                continue;
            }
            if (preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $m)) {
                $delimiter = $m[1];
                continue;
            }
            $buffer .= $line . "\n";
            $bufTrimmed = rtrim($buffer);
            $dLen = strlen($delimiter);
            if ($dLen > 0 && strlen($bufTrimmed) >= $dLen && substr($bufTrimmed, -$dLen) === $delimiter) {
                $stmtSql = trim(substr($bufTrimmed, 0, -$dLen));
                $buffer = '';
                if ($stmtSql !== '') {
                    try {
                        $conn->exec($stmtSql);
                    } catch (Exception $e) {
                        $errInfo = ($e instanceof PDOException && is_array($e->errorInfo)) ? ($e->errorInfo[1] ?? 0) : 0;
                        if (!in_array((int)$errInfo, [1050, 1060, 1061], true)) {
                            $hadError = true;
                            addLog($resp, "Aviso SQL ($fname): " . $e->getMessage(), 'warning');
                        }
                    }
                }
            }
        }
        $leftover = trim($buffer);
        if ($leftover !== '') {
            try {
                $conn->exec($leftover);
            } catch (Exception $e) {
                $hadError = true;
                addLog($resp, "Aviso SQL ($fname): " . $e->getMessage(), 'warning');
            }
        }

        if (!$hadError) {
            try {
                $stRec = $conn->prepare("INSERT IGNORE INTO `schema_migrations` (`filename`) VALUES (?)");
                $stRec->execute([$fname]);
                addLog($resp, "DB: Arquivo '$fname' aplicado.", 'success');
            } catch (Exception $e) {}
        }
    }
}

// --- FUNÇÕES DE ARQUIVO ---
function deleteDirectory($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return unlink($dir);
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return rmdir($dir);
}

function recursiveCopy($src, $dst, &$resp) {
    $dir = opendir($src);
    @mkdir($dst, 0755, true);
    
    $copied = 0;
    while (($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            $srcPath = $src . '/' . $file;
            $dstPath = $dst . '/' . $file;
            
            // PROTEÇÃO: Não sobrescrever conexão nem certificados de produção
            if (strpos($dstPath, 'config/database.php') !== false || strpos($dstPath, '/certs') !== false || strpos($dstPath, '\\certs') !== false) {
                continue;
            }

            if (is_dir($srcPath)) {
                $copied += recursiveCopy($srcPath, $dstPath, $resp);
            } else {
                if (@copy($srcPath, $dstPath)) {
                    $copied++;
                } else {
                    addLog($resp, "Falha ao copiar: $file", 'error');
                }
            }
        }
    }
    closedir($dir);
    return $copied;
}

// --- FLUXO PRINCIPAL ---
$action = $_GET['action'] ?? 'check';

try {
    $local = getLocalVersion();
    $remote = getRemoteVersion();
    
    $response['version_local'] = $local;
    $response['version_remote'] = $remote ?: 'Erro';
    
    // Comparação simples de versão
    if ($remote && $remote !== $local) {
        $response['update_available'] = true;
    }

    if ($action == 'perform_update') {
        
        // 1. Download
        addLog($response, "Baixando atualização...", 'info');
        $zipUrl = "https://github.com/" . GITHUB_USER . "/" . GITHUB_REPO . "/archive/refs/heads/" . GITHUB_BRANCH . ".zip";
        $tempZip = __DIR__ . '/temp_update.zip';
        $extractPath = __DIR__ . '/temp_extract';
        
        if (file_exists($tempZip)) unlink($tempZip);
        if (is_dir($extractPath)) deleteDirectory($extractPath);

        // Download com Stream Context (importante para alguns servidores)
        $opts = ['http' => ['method' => 'GET', 'header' => ['User-Agent: PHP-Updater']]];
        if (!empty(GITHUB_TOKEN)) $opts['http']['header'][] = "Authorization: token " . GITHUB_TOKEN;
        
        $zipContent = @file_get_contents($zipUrl, false, stream_context_create($opts));
        
        if (!$zipContent) throw new Exception("Falha no download do GitHub.");
        file_put_contents($tempZip, $zipContent);

        // 2. Extração
        $zip = new ZipArchive;
        if ($zip->open($tempZip) === TRUE) {
            $zip->extractTo($extractPath);
            $zip->close();
            
            // 3. Localizar pasta raiz dentro do ZIP (GitHub cria uma pasta tipo 'sge-main')
            $sourceRoot = null;
            $files = scandir($extractPath);
            foreach ($files as $f) {
                if ($f != '.' && $f != '..' && is_dir("$extractPath/$f")) {
                    $sourceRoot = "$extractPath/$f";
                    break;
                }
            }

            if ($sourceRoot) {
                // 4. Copiar Arquivos
                $systemRoot = dirname(__DIR__); // Sobe um nível para a raiz do SGE
                addLog($response, "Aplicando arquivos...", 'info');
                $count = recursiveCopy($sourceRoot, $systemRoot, $response);
                addLog($response, "Arquivos atualizados: $count", 'success');
                
                // 5. Rodar Migrations
                runMigrations($conn, $response);
                
                // Limpa Opcache (pra garantir que o PHP leia os arquivos novos)
                if (function_exists('opcache_reset')) opcache_reset();

                // Atualiza versão local na resposta
                $response['version_local'] = getLocalVersion();

            } else {
                throw new Exception("Estrutura do ZIP inválida.");
            }
        } else {
            throw new Exception("Não foi possível abrir o arquivo ZIP.");
        }

        // Limpeza
        @unlink($tempZip);
        deleteDirectory($extractPath);
    }

    $response['success'] = true;

} catch (Exception $e) {
    $response['success'] = false;
    addLog($response, "Erro Fatal: " . $e->getMessage(), 'error');
}

// Finaliza Buffer e cospe JSON
ob_end_clean();
echo json_encode($response);
exit;