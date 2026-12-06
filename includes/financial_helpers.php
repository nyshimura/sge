<?php
// includes/financial_helpers.php
// Helpers compartilhados para tags de pagamento, bolsas/descontos e caixa físico.

if (!function_exists('sge_normalize_payment_method')) {
    function sge_normalize_payment_method(?string $method, ?string $status = null): string
    {
        $raw = strtolower(trim((string)$method));
        if ($raw === '' && strtolower(trim((string)$status)) === 'pago') {
            return 'legado';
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
        $hasDiscount = ($pct > 0.01) || ($base > 0 && $finalAmount < ($base - 0.01));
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
