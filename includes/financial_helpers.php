<?php
// includes/financial_helpers.php
// Helpers compartilhados para tags de pagamento, bolsas/descontos e caixa físico.

if (!function_exists('sge_normalize_payment_method')) {
    function sge_normalize_payment_method(?string $method, ?string $status = null): string
    {
        $raw = strtolower(trim((string)$method));
        $st = strtolower(trim((string)$status));
        if ($raw === '' && $st === 'pago') {
            return 'legado';
        }
        // Cobranças em aberto antigas eram gravadas com 'Boleto' como placeholder padrão
        if ($raw === 'boleto' && $st !== 'pago') {
            return 'nao_informado';
        }
        $map = [
            'dinheiro'     => 'dinheiro',
            'cash'         => 'dinheiro',
            'especie'      => 'dinheiro',
            'espécie'      => 'dinheiro',
            'pix_manual'   => 'pix_manual',
            'pix manual'   => 'pix_manual',
            'pix'          => 'pix_manual',
            'mercadopago'  => 'mercadopago',
            'mercado_pago' => 'mercadopago',
            'mercado pago' => 'mercadopago',
            'mp'           => 'mercadopago',
            'cartao'       => 'cartao',
            'cartão'       => 'cartao',
            'card'         => 'cartao',
            'credito'      => 'cartao',
            'debito'       => 'cartao',
            'inter'        => 'inter',
            'banco_inter'  => 'inter',
            'isencao'      => 'isencao',
            'isenção'      => 'isencao',
            'bolsa'        => 'isencao',
            'boleto'       => 'boleto',
            'transferencia'=> 'transferencia',
            'legado'       => 'legado',
        ];
        return $map[$raw] ?? ($raw !== '' ? $raw : 'nao_informado');
    }
}

if (!function_exists('sge_payment_method_meta')) {
    function sge_payment_method_meta(?string $method, ?string $status = null): array
    {
        $key = sge_normalize_payment_method($method, $status);
        $catalog = [
            'dinheiro' => [
                'key' => 'dinheiro', 'label' => 'Dinheiro',
                'bg' => '#dcfce7', 'color' => '#166534', 'border' => '#bbf7d0',
                'icon' => 'fa-money-bill-wave',
            ],
            'pix_manual' => [
                'key' => 'pix_manual', 'label' => 'Pix',
                'bg' => '#ccfbf1', 'color' => '#0f766e', 'border' => '#99f6e4',
                'icon' => 'fa-qrcode',
            ],
            'mercadopago' => [
                'key' => 'mercadopago', 'label' => 'Mercado Pago',
                'bg' => '#e0f2fe', 'color' => '#0369a1', 'border' => '#bae6fd',
                'icon' => 'fa-bolt',
            ],
            'cartao' => [
                'key' => 'cartao', 'label' => 'Cartão',
                'bg' => '#e0e7ff', 'color' => '#4338ca', 'border' => '#c7d2fe',
                'icon' => 'fa-credit-card',
            ],
            'isencao' => [
                'key' => 'isencao', 'label' => 'Isenção',
                'bg' => '#f3e8ff', 'color' => '#7e22ce', 'border' => '#e9d5ff',
                'icon' => 'fa-award',
            ],
            'boleto' => [
                'key' => 'boleto', 'label' => 'Boleto',
                'bg' => '#fef3c7', 'color' => '#92400e', 'border' => '#fde68a',
                'icon' => 'fa-barcode',
            ],
            'transferencia' => [
                'key' => 'transferencia', 'label' => 'Transferência',
                'bg' => '#e2e8f0', 'color' => '#334155', 'border' => '#cbd5e1',
                'icon' => 'fa-exchange-alt',
            ],
            'inter' => [
                'key' => 'inter', 'label' => 'Inter (Legado)',
                'bg' => '#fff7ed', 'color' => '#9a3412', 'border' => '#fed7aa',
                'icon' => 'fa-university',
            ],
            'legado' => [
                'key' => 'legado', 'label' => 'Baixa Antiga',
                'bg' => '#f1f5f9', 'color' => '#475569', 'border' => '#e2e8f0',
                'icon' => 'fa-history',
            ],
            'nao_informado' => [
                'key' => 'nao_informado', 'label' => 'Aguardando',
                'bg' => '#f8fafc', 'color' => '#64748b', 'border' => '#e2e8f0',
                'icon' => 'fa-clock',
            ],
        ];
        return $catalog[$key] ?? [
            'key' => $key, 'label' => ucfirst($key),
            'bg' => '#f1f5f9', 'color' => '#475569', 'border' => '#e2e8f0',
            'icon' => 'fa-tag',
        ];
    }
}

if (!function_exists('sge_render_payment_tag')) {
    function sge_render_payment_tag(?string $method, ?string $status = null): string
    {
        $m = sge_payment_method_meta($method, $status);
        $label = htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8');
        $icon = htmlspecialchars($m['icon'], ENT_QUOTES, 'UTF-8');
        return sprintf(
            '<span class="fin-method-tag" style="display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;font-size:0.75rem;font-weight:700;background:%s;color:%s;border:1px solid %s;white-space:nowrap;"><i class="fas %s"></i> %s</span>',
            $m['bg'], $m['color'], $m['border'], $icon, $label
        );
    }
}

if (!function_exists('sge_compute_discount_info')) {
    function sge_compute_discount_info(float $finalAmount, ?float $courseFee, ?float $customFee = null, ?float $scholarshipPct = 0.0): array
    {
        $std = (float)($courseFee ?? 0);
        $cust = ($customFee !== null && (float)$customFee > 0) ? (float)$customFee : null;
        $pct = max(0.0, (float)($scholarshipPct ?? 0));

        // Base original: valor padrão do curso (ou customizado se curso for 0)
        $base = $std > 0 ? $std : ($cust ?? $finalAmount);
        if ($cust !== null && $cust > $base) {
            $base = $cust;
        }

        $isExempt = ($finalAmount <= 0.009) && ($base > 0 || $pct >= 99.9);
        $hasDiscount = ($base > 0 && $finalAmount < ($base - 0.01));
        $discountAmount = $hasDiscount ? max(0.0, $base - $finalAmount) : 0.0;

        return [
            'has_discount'    => $hasDiscount,
            'is_exempt'       => $isExempt,
            'original_amount' => $base,
            'final_amount'    => $finalAmount,
            'discount_amount' => $discountAmount,
            'scholarship_pct' => $pct,
        ];
    }
}

if (!function_exists('sge_render_discounted_amount')) {
    function sge_render_discounted_amount(float $finalAmount, ?float $courseFee, ?float $customFee = null, ?float $scholarshipPct = 0.0, string $amountStyle = ''): string
    {
        $info = sge_compute_discount_info($finalAmount, $courseFee, $customFee, $scholarshipPct);
        $finalStr = $info['is_exempt'] ? 'Isento' : ('R$ ' . number_format($finalAmount, 2, ',', '.'));
        if (!$info['has_discount']) {
            return '<strong style="' . htmlspecialchars($amountStyle, ENT_QUOTES, 'UTF-8') . '">' . $finalStr . '</strong>';
        }
        $origStr = 'R$ ' . number_format($info['original_amount'], 2, ',', '.');
        $badgeText = $info['is_exempt']
            ? 'Isento'
            : ($info['scholarship_pct'] > 0 ? ('Bolsa ' . rtrim(rtrim(number_format($info['scholarship_pct'], 1, ',', '.'), '0'), ',') . '%') : 'Desconto');
        return sprintf(
            '<div style="display:inline-flex;flex-direction:column;align-items:flex-start;line-height:1.25;">'
            . '<span style="text-decoration:line-through;color:#94a3b8;font-size:0.76rem;font-weight:500;">%s</span>'
            . '<div style="display:inline-flex;align-items:center;gap:6px;flex-wrap:wrap;">'
            . '<strong style="%s">%s</strong>'
            . '<span style="background:#f3e8ff;color:#7e22ce;border:1px solid #e9d5ff;padding:1px 6px;border-radius:999px;font-size:0.68rem;font-weight:700;">%s</span>'
            . '</div></div>',
            $origStr,
            htmlspecialchars($amountStyle, ENT_QUOTES, 'UTF-8'),
            $finalStr,
            htmlspecialchars($badgeText, ENT_QUOTES, 'UTF-8')
        );
    }
}

if (!function_exists('sge_get_physical_cash_summary')) {
    /**
     * Calcula entradas, saídas, transferências e saldo do Caixa Físico (dinheiro vivo).
     * Se $startDate/$endDate forem informados, calcula também o movimento do período,
     * mantendo $summary['current_balance'] como o saldo acumulado total em espécie.
     */
    function sge_get_physical_cash_summary(PDO $pdo, ?string $startDate = null, ?string $endDate = null): array
    {
        $hasRange = ($startDate !== null && $endDate !== null);
        $payWhere = $hasRange ? " AND DATE(COALESCE(paymentDate, dueDate)) BETWEEN :s AND :e" : "";
        $payoutWhere = $hasRange ? " AND DATE(paid_at) BETWEEN :s AND :e" : "";
        $expWhere = $hasRange ? " AND DATE(COALESCE(paid_at, due_date)) BETWEEN :s AND :e" : "";
        $movWhere = $hasRange ? " AND DATE(movement_date) BETWEEN :s AND :e" : "";
        $params = $hasRange ? [':s' => $startDate, ':e' => $endDate] : [];

        $calc = function (string $pw, string $pow, string $ew, string $mw, array $p) use ($pdo): array {
            $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'Pago' AND LOWER(COALESCE(method,'')) IN ('dinheiro','cash','especie','espécie') $pw");
            $st->execute($p);
            $inTuition = (float)$st->fetchColumn();

            $st = $pdo->prepare("SELECT COALESCE(SUM(paid_amount),0) FROM teacher_payouts WHERE LOWER(payment_method) IN ('dinheiro','cash','especie','espécie') $pow");
            $st->execute($p);
            $outPayouts = (float)$st->fetchColumn();

            $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM financial_expenses WHERE status = 'Pago' AND LOWER(COALESCE(payment_method,'')) IN ('dinheiro','cash','especie','espécie') $ew");
            $st->execute($p);
            $outExpenses = (float)$st->fetchColumn();

            $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE (type = 'entrada' AND origin_box = 'caixa_fisico') OR (type = 'transferencia' AND destination_box = 'caixa_fisico') $mw");
            $st->execute($p);
            $inMovements = (float)$st->fetchColumn();

            $st = $pdo->prepare("SELECT COALESCE(SUM(amount),0) FROM cash_movements WHERE (type IN ('saida','deposito_banco') AND origin_box = 'caixa_fisico') OR (type = 'transferencia' AND origin_box = 'caixa_fisico') $mw");
            $st->execute($p);
            $outMovements = (float)$st->fetchColumn();

            $balance = $inTuition + $inMovements - $outPayouts - $outExpenses - $outMovements;
            return [
                'in_tuition'   => $inTuition,
                'in_movements' => $inMovements,
                'out_payouts'  => $outPayouts,
                'out_expenses' => $outExpenses,
                'out_movements'=> $outMovements,
                'net'          => $balance,
            ];
        };

        $period = $calc($payWhere, $payoutWhere, $expWhere, $movWhere, $params);
        $total  = $hasRange ? $calc('', '', '', '', []) : $period;

        return [
            'period'          => $period,
            'current_balance' => $total['net'],
        ];
    }
}

if (!function_exists('sge_ensure_financial_schema')) {
    /**
     * Garante que as tabelas e colunas do módulo financeiro v2 existam
     * mesmo se o auto_migrate antigo tiver rodado em memória durante um self-update.
     */
    function sge_ensure_financial_schema(PDO $pdo): void
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;

        try {
            $hasClosing = $pdo->query("SHOW TABLES LIKE 'closing_access_logs'")->rowCount() > 0;
            $hasRecurring = $pdo->query("SHOW TABLES LIKE 'recurring_expenses'")->rowCount() > 0;
            $hasCats = $pdo->query("SHOW TABLES LIKE 'financial_categories'")->rowCount() > 0;
            $hasPatrimony = $pdo->query("SHOW TABLES LIKE 'patrimony_assets'")->rowCount() > 0;
            $hasPayoutAudit = $pdo->query("SHOW TABLES LIKE 'teacher_payout_audit_logs'")->rowCount() > 0;
            $hasSettledBy = $pdo->query("SHOW COLUMNS FROM `payments` LIKE 'settled_by'")->rowCount() > 0;
            $hasPixKey = $pdo->query("SHOW COLUMNS FROM `users` LIKE 'pix_key'")->rowCount() > 0;
            $hasCashCat = $pdo->query("SHOW COLUMNS FROM `cash_movements` LIKE 'category'")->rowCount() > 0;
            $patColType = '';
            if ($hasPatrimony) {
                $patColInfo = $pdo->query("SHOW COLUMNS FROM `patrimony_assets` LIKE 'condition_status'")->fetch(PDO::FETCH_ASSOC);
                $patColType = strtolower((string)($patColInfo['Type'] ?? ''));
            }
            if ($hasClosing && $hasRecurring && $hasCats && $hasPatrimony && $hasPayoutAudit && strpos($patColType, 'varchar') !== false && $hasSettledBy && $hasPixKey && $hasCashCat) {
                return;
            }
        } catch (Exception $e) {
            return;
        }

        $ddls = [
            "CREATE TABLE IF NOT EXISTS `financial_expenses` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `teacher_payouts` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `cash_movements` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `closing_access_logs` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `user_id` INT(11) NOT NULL,
                `reference_month` VARCHAR(7) NOT NULL,
                `action` VARCHAR(50) NOT NULL DEFAULT 'view_closing',
                `ip_address` VARCHAR(45) NULL,
                `accessed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_closing_user_month` (`user_id`, `reference_month`),
                KEY `idx_closing_accessed_at` (`accessed_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `recurring_expenses` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `financial_categories` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `type` ENUM('expense','cash_inflow') NOT NULL DEFAULT 'expense',
                `name` VARCHAR(100) NOT NULL,
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_type_name` (`type`, `name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `patrimony_assets` (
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
                `condition_status` VARCHAR(40) NOT NULL DEFAULT 'Em uso',
                `notes` TEXT NULL,
                `created_by` INT(11) NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_patrimony_status` (`condition_status`),
                KEY `idx_patrimony_cat` (`category`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `teacher_payout_audit_logs` (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($ddls as $sql) {
            try { $pdo->exec($sql); } catch (Exception $e) {}
        }

        // Semeia categorias padrão se tabela estiver vazia
        try {
            $cntCat = (int)$pdo->query("SELECT COUNT(*) FROM `financial_categories`")->fetchColumn();
            if ($cntCat === 0) {
                $pdo->exec("INSERT IGNORE INTO `financial_categories` (`type`, `name`, `active`) VALUES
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
                    ('cash_inflow', 'Outros', 1)");
            }
        } catch (Exception $e) {}

        $cols = [
            ['payments', 'settled_by', "ALTER TABLE `payments` ADD COLUMN `settled_by` INT(11) NULL AFTER `method`"],
            ['payments', 'settled_at', "ALTER TABLE `payments` ADD COLUMN `settled_at` DATETIME NULL AFTER `settled_by`"],
            ['payments', 'notes', "ALTER TABLE `payments` ADD COLUMN `notes` TEXT NULL AFTER `settled_at`"],
            ['users', 'pix_key', "ALTER TABLE `users` ADD COLUMN `pix_key` VARCHAR(255) NULL AFTER `role_title`"],
            ['financial_expenses', 'recurring_id', "ALTER TABLE `financial_expenses` ADD COLUMN `recurring_id` INT(11) NULL AFTER `notes`"],
            ['financial_expenses', 'reference_month', "ALTER TABLE `financial_expenses` ADD COLUMN `reference_month` VARCHAR(7) NULL AFTER `recurring_id`"],
            ['cash_movements', 'category', "ALTER TABLE `cash_movements` ADD COLUMN `category` VARCHAR(80) NULL AFTER `type`"],
            ['teacher_payouts', 'updated_by', "ALTER TABLE `teacher_payouts` ADD COLUMN `updated_by` INT(11) NULL AFTER `notes`"],
            ['teacher_payouts', 'updated_at', "ALTER TABLE `teacher_payouts` ADD COLUMN `updated_at` DATETIME NULL AFTER `updated_by`"],
            ['teacher_payouts', 'edit_reason', "ALTER TABLE `teacher_payouts` ADD COLUMN `edit_reason` VARCHAR(255) NULL AFTER `updated_at`"],
        ];
        foreach ($cols as [$tbl, $col, $sql]) {
            try {
                if ($pdo->query("SHOW COLUMNS FROM `$tbl` LIKE '$col'")->rowCount() === 0) {
                    $pdo->exec($sql);
                }
            } catch (Exception $e) {}
        }

        // Garante condition_status em VARCHAR(40) para evitar rejeição de acentos em ENUM
        try {
            $patCol = $pdo->query("SHOW COLUMNS FROM `patrimony_assets` LIKE 'condition_status'")->fetch(PDO::FETCH_ASSOC);
            if ($patCol && stripos((string)$patCol['Type'], 'enum') !== false) {
                $pdo->exec("ALTER TABLE `patrimony_assets` MODIFY COLUMN `condition_status` VARCHAR(40) NOT NULL DEFAULT 'Em uso'");
                $pdo->exec("UPDATE `patrimony_assets` SET `condition_status` = 'Em manutenção' WHERE `condition_status` = '' OR `condition_status` LIKE 'Em manuten%'");
            }
        } catch (Exception $e) {}
    }
}

if (!function_exists('sge_get_financial_categories')) {
    function sge_get_financial_categories(?PDO $pdo = null, string $type = 'expense'): array
    {
        $defaults = ($type === 'cash_inflow')
            ? ['Bilheteria de Evento', 'Assessoria Acadêmica', 'Troco / Reforço', 'Transferência / Depósito', 'Outros']
            : ['Pró-labore', 'Assessoria Acadêmica', 'Eventos / Bilheteria', 'Imposto Funcultura', 'Insumos / Materiais', 'Aluguel / Condomínio', 'Água / Luz / Internet', 'Manutenção', 'Impostos / Taxas Gerais', 'Outros'];

        if ($pdo instanceof PDO) {
            try {
                $st = $pdo->prepare("SELECT name FROM financial_categories WHERE type = ? AND active = 1 ORDER BY id ASC");
                $st->execute([$type]);
                $rows = $st->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($rows)) {
                    $out = [];
                    foreach ($rows as $r) $out[$r] = $r;
                    return $out;
                }
            } catch (Exception $e) {}
        }

        $out = [];
        foreach ($defaults as $d) $out[$d] = $d;
        return $out;
    }
}

if (!function_exists('sge_get_expense_categories')) {
    function sge_get_expense_categories(?PDO $pdo = null): array
    {
        return sge_get_financial_categories($pdo, 'expense');
    }
}

if (!function_exists('sge_get_cash_inflow_categories')) {
    function sge_get_cash_inflow_categories(?PDO $pdo = null): array
    {
        return sge_get_financial_categories($pdo, 'cash_inflow');
    }
}

if (!function_exists('sge_calculate_asset_depreciation')) {
    /**
     * Calcula depreciação linear (padrão contábil CPC 27 / Receita Federal):
     * Depreciação Mensal = (Valor Aquisição - Valor Residual) / Vida Útil (meses)
     */
    function sge_calculate_asset_depreciation(array $asset, ?string $refDate = null): array
    {
        $acqVal = max(0.0, (float)($asset['acquisition_value'] ?? 0));
        $resVal = max(0.0, min($acqVal, (float)($asset['residual_value'] ?? 0)));
        $lifeMonths = max(1, (int)($asset['useful_life_months'] ?? 60));
        $status = (string)($asset['condition_status'] ?? 'Em uso');

        $depreciableBase = max(0.0, $acqVal - $resVal);
        $monthlyDep = $depreciableBase / $lifeMonths;

        $acqDateStr = $asset['acquisition_date'] ?? date('Y-m-d');
        $refTs = $refDate ? strtotime($refDate) : time();
        $acqTs = strtotime($acqDateStr);
        $monthsElapsed = 0;

        if ($acqTs !== false && $refTs !== false && $refTs >= $acqTs) {
            $d1 = new DateTime(date('Y-m-d', $acqTs));
            $d2 = new DateTime(date('Y-m-d', $refTs));
            $diff = $d1->diff($d2);
            $monthsElapsed = ($diff->y * 12) + $diff->m;
        }

        $effectiveMonths = min($lifeMonths, max(0, $monthsElapsed));
        $accumulatedDep = min($depreciableBase, $monthlyDep * $effectiveMonths);
        $bookValue = max($resVal, $acqVal - $accumulatedDep);
        $depPct = $depreciableBase > 0 ? min(100.0, ($accumulatedDep / $depreciableBase) * 100.0) : 0.0;
        $isFullyDep = ($effectiveMonths >= $lifeMonths) || ($depreciableBase > 0 && $accumulatedDep >= $depreciableBase - 0.01);

        return [
            'monthly_depreciation'     => ($status === 'Baixado' || $isFullyDep) ? 0.0 : $monthlyDep,
            'nominal_monthly_dep'      => $monthlyDep,
            'months_elapsed'           => $effectiveMonths,
            'remaining_months'         => max(0, $lifeMonths - $effectiveMonths),
            'accumulated_depreciation' => $accumulatedDep,
            'current_book_value'       => ($status === 'Baixado') ? 0.0 : $bookValue,
            'depreciated_pct'          => $depPct,
            'is_fully_depreciated'     => $isFullyDep,
        ];
    }
}

if (!function_exists('sge_generate_recurring_expenses_for_month')) {
    /**
     * Gera automaticamente os lançamentos pendentes do mês (YYYY-MM) para cada despesa fixa ativa,
     * sem duplicar registros já existentes naquela competência.
     */
    function sge_generate_recurring_expenses_for_month(PDO $pdo, string $yearMonth, int $userId = 0): int
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $yearMonth)) {
            return 0;
        }
        try {
            $recs = $pdo->query("SELECT * FROM recurring_expenses WHERE active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($recs)) return 0;

            [$y, $m] = array_map('intval', explode('-', $yearMonth));
            $daysInMonth = (int)date('t', strtotime($yearMonth . '-01'));
            $created = 0;

            $chk = $pdo->prepare("SELECT id FROM financial_expenses WHERE recurring_id = ? AND reference_month = ? AND status != 'Cancelado' LIMIT 1");
            $ins = $pdo->prepare("INSERT INTO financial_expenses (description, category, amount, due_date, status, payment_method, created_by, notes, recurring_id, reference_month) VALUES (?, ?, ?, ?, 'Pendente', ?, ?, ?, ?, ?)");

            foreach ($recs as $r) {
                $rid = (int)$r['id'];
                $chk->execute([$rid, $yearMonth]);
                if ($chk->fetchColumn()) {
                    continue;
                }
                $day = max(1, min($daysInMonth, (int)$r['due_day']));
                $dueDate = sprintf('%04d-%02d-%02d', $y, $m, $day);
                $ins->execute([
                    $r['description'],
                    $r['category'],
                    (float)$r['amount'],
                    $dueDate,
                    $r['default_method'] ?: 'pix_manual',
                    $userId ?: null,
                    'Gerado automaticamente (despesa fixa mensal)',
                    $rid,
                    $yearMonth,
                ]);
                $created++;
            }
            return $created;
        } catch (Exception $e) {
            return 0;
        }
    }
}
