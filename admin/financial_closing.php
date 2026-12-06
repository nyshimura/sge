<?php
// admin/financial_closing.php
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/financial_helpers.php';
sge_ensure_financial_schema($pdo);

checkLogin();
$allowedHeaderRoles = ['admin', 'superadmin', 'contador'];
checkRole($allowedHeaderRoles);

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$currentUserRole = strtolower(trim($_SESSION['user_role'] ?? ''));
$isAccountant = ($currentUserRole === 'contador');

$monthParam = isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month']) ? $_GET['month'] : date('Y-m');
[$selYear, $selMonth] = array_map('intval', explode('-', $monthParam));
$startDate = sprintf('%04d-%02d-01', $selYear, $selMonth);
$endDate = date('Y-m-t', strtotime($startDate));

// Registra acesso do contador (para auditoria do Admin)
$exportAction = $_GET['export'] ?? '';
$logAction = ($exportAction === 'csv') ? 'export_csv' : 'view_closing';
if ($isAccountant) {
    try {
        $stLog = $pdo->prepare("INSERT INTO closing_access_logs (user_id, reference_month, action, ip_address, accessed_at) VALUES (?, ?, ?, ?, NOW())");
        $stLog->execute([$currentUserId, $monthParam, $logAction, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) {
        // Não bloqueia visualização se log falhar
    }
}

// Consultas consolidadas do mês
$stIn = $pdo->prepare("
    SELECT p.*, u.firstName, u.lastName, c.name AS courseName
    FROM payments p
    JOIN users u ON u.id = p.studentId
    JOIN courses c ON c.id = p.courseId
    WHERE p.status = 'Pago' AND DATE(COALESCE(p.paymentDate, p.dueDate)) BETWEEN :s AND :e
    ORDER BY COALESCE(p.paymentDate, p.dueDate) ASC
");
$stIn->execute([':s' => $startDate, ':e' => $endDate]);
$paidRows = $stIn->fetchAll(PDO::FETCH_ASSOC);

$stExp = $pdo->prepare("
    SELECT * FROM financial_expenses
    WHERE status = 'Pago' AND DATE(COALESCE(paid_at, due_date)) BETWEEN :s AND :e
    ORDER BY COALESCE(paid_at, due_date) ASC
");
$stExp->execute([':s' => $startDate, ':e' => $endDate]);
$expenseRows = $stExp->fetchAll(PDO::FETCH_ASSOC);

$stPayout = $pdo->prepare("
    SELECT tp.*, u.firstName, u.lastName
    FROM teacher_payouts tp
    JOIN users u ON u.id = tp.teacher_id
    WHERE DATE(tp.paid_at) BETWEEN :s AND :e
    ORDER BY tp.paid_at ASC
");
$stPayout->execute([':s' => $startDate, ':e' => $endDate]);
$payoutRows = $stPayout->fetchAll(PDO::FETCH_ASSOC);

$stMov = $pdo->prepare("
    SELECT * FROM cash_movements
    WHERE DATE(movement_date) BETWEEN :s AND :e
    ORDER BY movement_date ASC
");
$stMov->execute([':s' => $startDate, ':e' => $endDate]);
$movRows = $stMov->fetchAll(PDO::FETCH_ASSOC);

// Exportação CSV (UTF-8 com BOM para abrir acentos perfeitos no Excel)
if ($exportAction === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="fechamento_ccrn_' . $monthParam . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Tipo', 'Data', 'Descrição / Aluno / Profissional', 'Categoria / Curso', 'Meio de Pagamento', 'Valor (R$)'], ';');
    foreach ($paidRows as $r) {
        fputcsv($out, [
            'ENTRADA (Mensalidade)',
            date('d/m/Y', strtotime($r['paymentDate'] ?: $r['dueDate'])),
            trim($r['firstName'] . ' ' . $r['lastName']),
            $r['courseName'],
            sge_payment_method_meta($r['method'] ?? null, 'Pago')['label'],
            number_format((float)$r['amount'], 2, ',', '.')
        ], ';');
    }
    foreach ($expenseRows as $r) {
        fputcsv($out, [
            'SAIDA (Despesa)',
            date('d/m/Y', strtotime($r['paid_at'] ?: $r['due_date'])),
            $r['description'],
            $r['category'],
            sge_payment_method_meta($r['payment_method'] ?? 'dinheiro', 'Pago')['label'],
            '-' . number_format((float)$r['amount'], 2, ',', '.')
        ], ';');
    }
    foreach ($payoutRows as $r) {
        fputcsv($out, [
            'SAIDA (Repasse Professor)',
            date('d/m/Y', strtotime($r['paid_at'])),
            trim($r['firstName'] . ' ' . $r['lastName']),
            'Repasse ' . $r['reference_month'],
            sge_payment_method_meta($r['payment_method'], 'Pago')['label'],
            '-' . number_format((float)$r['paid_amount'], 2, ',', '.')
        ], ';');
    }
    foreach ($movRows as $r) {
        $labelType = ($r['type'] === 'entrada')
            ? ('ENTRADA EXTRA (' . ($r['category'] ?: 'Caixa') . ')')
            : ('MOVIMENTACAO CAIXA (' . strtoupper($r['type']) . ')');
        fputcsv($out, [
            $labelType,
            date('d/m/Y', strtotime($r['movement_date'])),
            $r['description'],
            $r['origin_box'] . ($r['destination_box'] ? ' -> ' . $r['destination_box'] : ''),
            $r['origin_box'] === 'caixa_fisico' ? 'Dinheiro' : 'Digital',
            number_format((float)$r['amount'], 2, ',', '.')
        ], ';');
    }
    fclose($out);
    exit;
}

$pageTitle = "Fechamento Mensal";
include '../includes/admin_header.php';

// Totais por meio de pagamento (incluindo entradas extras: Bilheteria, Assessoria, etc.)
$totIn = 0.0; $byMethod = [];
foreach ($paidRows as $r) {
    $amt = (float)$r['amount'];
    $totIn += $amt;
    $mKey = sge_normalize_payment_method($r['method'] ?? null, 'Pago');
    $byMethod[$mKey] = ($byMethod[$mKey] ?? 0.0) + $amt;
}
$extraInRows = [];
foreach ($movRows as $mr) {
    if ($mr['type'] === 'entrada') {
        $extraInRows[] = $mr;
        $amt = (float)$mr['amount'];
        $totIn += $amt;
        $mKey = ($mr['origin_box'] === 'caixa_fisico') ? 'dinheiro' : 'pix_manual';
        $byMethod[$mKey] = ($byMethod[$mKey] ?? 0.0) + $amt;
    }
}
$totExp = 0.0;
foreach ($expenseRows as $r) $totExp += (float)$r['amount'];
$totPayout = 0.0;
foreach ($payoutRows as $r) $totPayout += (float)$r['paid_amount'];
$netBalance = $totIn - $totExp - $totPayout;

$cashSummary = sge_get_physical_cash_summary($pdo, $startDate, $endDate);

// Resumo Patrimonial (para contabilidade)
$patAssets = $pdo->query("SELECT * FROM patrimony_assets WHERE condition_status != 'Baixado'")->fetchAll(PDO::FETCH_ASSOC);
$patAcqSum = 0.0; $patBookSum = 0.0; $patMonthDepSum = 0.0;
foreach ($patAssets as $pa) {
    $d = sge_calculate_asset_depreciation($pa, $endDate);
    $patAcqSum += (float)$pa['acquisition_value'];
    $patBookSum += $d['current_book_value'];
    $patMonthDepSum += $d['monthly_depreciation'];
}

// Último acesso do contador (exibido ao Admin)
$lastAccountantAccess = null;
if (!$isAccountant) {
    $stLastAcc = $pdo->prepare("
        SELECT cal.*, u.firstName, u.lastName
        FROM closing_access_logs cal
        JOIN users u ON u.id = cal.user_id
        WHERE cal.reference_month = ?
        ORDER BY cal.accessed_at DESC
        LIMIT 1
    ");
    $stLastAcc->execute([$monthParam]);
    $lastAccountantAccess = $stLastAcc->fetch(PDO::FETCH_ASSOC);
}
?>

<div style="max-width: 1140px; margin: 0 auto;">
    <div class="financial-header profile-header no-print" style="margin-bottom:16px;">
        <div class="page-title">
            <h2>Fechamento Mensal — <?php echo date('m/Y', strtotime($startDate)); ?></h2>
            <p><?php echo $isAccountant ? 'Portal do Contador (Somente Leitura)' : 'Relatório consolidado para envio ou conferência contábil'; ?></p>
        </div>
        <div class="header-actions" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
            <form method="GET" style="display:flex; gap:8px; align-items:center;">
                <input type="month" name="month" value="<?php echo htmlspecialchars($monthParam); ?>" onchange="this.form.submit()" style="padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.88rem;">
            </form>
            <a href="financial_closing.php?month=<?php echo urlencode($monthParam); ?>&export=csv" class="btn-bulk" style="background:#16a34a; color:#fff; text-decoration:none; padding:9px 14px; border-radius:8px; font-size:0.86rem; font-weight:600;">
                <i class="fas fa-file-excel"></i> Exportar Excel (CSV)
            </a>
            <button type="button" onclick="window.print()" class="btn-bulk" style="background:#2563eb; color:#fff; border:none; padding:9px 14px; border-radius:8px; font-size:0.86rem; font-weight:600; cursor:pointer;">
                <i class="fas fa-file-pdf"></i> Imprimir / Salvar PDF
            </button>
            <?php if (!$isAccountant): ?>
                <a href="financial.php" class="btn-back"><i class="fas fa-arrow-left"></i> Financeiro</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$isAccountant): ?>
    <div class="ux-card no-print" style="padding:12px 18px; margin-bottom:16px; border-left:4px solid <?php echo $lastAccountantAccess ? '#16a34a' : '#f59e0b'; ?>; background:#f8fafc; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
        <div style="font-size:0.9rem; color:#334155;">
            <i class="fas fa-user-check"></i>
            <?php if ($lastAccountantAccess): ?>
                <strong>Último acesso do contador neste mês:</strong>
                <?php echo htmlspecialchars(trim($lastAccountantAccess['firstName'] . ' ' . $lastAccountantAccess['lastName'])); ?>
                em <strong><?php echo date('d/m/Y \à\s H:i', strtotime($lastAccountantAccess['accessed_at'])); ?></strong>
                (<?php echo $lastAccountantAccess['action'] === 'export_csv' ? 'Exportou CSV' : 'Visualizou o fechamento'; ?>).
            <?php else: ?>
                <strong>Acesso do contador:</strong> O contador ainda não acessou o fechamento de <?php echo date('m/Y', strtotime($startDate)); ?>. Você pode exportar o PDF ou CSV acima para agilizar o envio.
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="kpi-row" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom:18px;">
        <div class="kpi-card-fin green"><label>Total de Entradas</label><h3>R$ <?php echo number_format($totIn, 2, ',', '.'); ?></h3><small><?php echo count($paidRows); ?> recebimento(s)</small></div>
        <div class="kpi-card-fin red"><label>Despesas Pagas</label><h3>R$ <?php echo number_format($totExp, 2, ',', '.'); ?></h3><small><?php echo count($expenseRows); ?> despesa(s)</small></div>
        <div class="kpi-card-fin orange"><label>Repasses Pagos</label><h3>R$ <?php echo number_format($totPayout, 2, ',', '.'); ?></h3><small><?php echo count($payoutRows); ?> repasse(s)</small></div>
        <div class="kpi-card-fin blue"><label>Resultado Líquido</label><h3 style="color:<?php echo $netBalance >= 0 ? '#15803d' : '#dc2626'; ?>;">R$ <?php echo number_format($netBalance, 2, ',', '.'); ?></h3><small>Caixa Físico atual: R$ <?php echo number_format($cashSummary['current_balance'], 2, ',', '.'); ?></small></div>
    </div>

    <div class="ux-card" style="padding:18px; margin-bottom:18px;">
        <h4 style="margin:0 0 12px 0;">Resumo por Meio de Pagamento (Entradas)</h4>
        <div style="display:flex; gap:12px; flex-wrap:wrap;">
            <?php if (!empty($byMethod)): ?>
                <?php foreach ($byMethod as $mKey => $mVal): ?>
                    <div style="border:1px solid #e2e8f0; border-radius:8px; padding:10px 14px; display:flex; align-items:center; gap:10px;">
                        <?php echo sge_render_payment_tag($mKey, 'Pago'); ?>
                        <strong>R$ <?php echo number_format($mVal, 2, ',', '.'); ?></strong>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <span style="color:#64748b;">Nenhuma entrada registrada neste mês.</span>
            <?php endif; ?>
        </div>
    </div>

    <div class="ux-card" style="padding:0; overflow:hidden; margin-bottom:18px;">
        <div style="padding:14px 18px; border-bottom:1px solid #e2e8f0; background:#f8fafc;">
            <h4 style="margin:0;">Detalhamento de Entradas (<?php echo count($paidRows); ?>)</h4>
        </div>
        <div class="table-responsive">
            <table class="fin-table">
                <thead><tr><th>Data</th><th>Aluno</th><th>Curso</th><th>Meio</th><th>Valor</th></tr></thead>
                <tbody>
                    <?php if (!empty($paidRows) || !empty($extraInRows)): ?>
                        <?php foreach ($paidRows as $r): ?>
                        <tr>
                            <td><?php echo date('d/m/Y', strtotime($r['paymentDate'] ?: $r['dueDate'])); ?></td>
                            <td><?php echo htmlspecialchars(trim($r['firstName'] . ' ' . $r['lastName'])); ?></td>
                            <td><?php echo htmlspecialchars($r['courseName']); ?></td>
                            <td><?php echo sge_render_payment_tag($r['method'] ?? null, 'Pago'); ?></td>
                            <td><strong>R$ <?php echo number_format((float)$r['amount'], 2, ',', '.'); ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php foreach ($extraInRows as $er): ?>
                        <tr>
                            <td><?php echo date('d/m/Y', strtotime($er['movement_date'])); ?></td>
                            <td><?php echo htmlspecialchars($er['description']); ?></td>
                            <td><span class="badge-course"><?php echo htmlspecialchars($er['category'] ?: 'Entrada Extra'); ?></span></td>
                            <td><?php echo sge_render_payment_tag($er['origin_box'] === 'caixa_fisico' ? 'dinheiro' : 'pix_manual', 'Pago'); ?></td>
                            <td><strong>R$ <?php echo number_format((float)$er['amount'], 2, ',', '.'); ?></strong></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5" style="text-align:center; padding:20px; color:#999;">Sem entradas pagas no mês.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="ux-card" style="padding:0; overflow:hidden; margin-bottom:18px;">
        <div style="padding:14px 18px; border-bottom:1px solid #e2e8f0; background:#f8fafc;">
            <h4 style="margin:0;">Despesas & Repasses Pagos</h4>
        </div>
        <div class="table-responsive">
            <table class="fin-table">
                <thead><tr><th>Data</th><th>Tipo</th><th>Descrição / Profissional</th><th>Meio</th><th>Valor</th></tr></thead>
                <tbody>
                    <?php if (empty($expenseRows) && empty($payoutRows)): ?>
                        <tr><td colspan="5" style="text-align:center; padding:20px; color:#999;">Sem saídas pagas no mês.</td></tr>
                    <?php else: ?>
                        <?php foreach ($expenseRows as $e): ?>
                            <tr>
                                <td><?php echo date('d/m/Y', strtotime($e['paid_at'] ?: $e['due_date'])); ?></td>
                                <td><span class="badge-course">Despesa (<?php echo htmlspecialchars($e['category']); ?>)</span></td>
                                <td><?php echo htmlspecialchars($e['description']); ?></td>
                                <td><?php echo sge_render_payment_tag($e['payment_method'] ?? 'dinheiro', 'Pago'); ?></td>
                                <td style="color:#dc2626;"><strong>− R$ <?php echo number_format((float)$e['amount'], 2, ',', '.'); ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php foreach ($payoutRows as $p): ?>
                            <tr>
                                <td><?php echo date('d/m/Y', strtotime($p['paid_at'])); ?></td>
                                <td><span class="badge-course">Repasse Professor</span></td>
                                <td><?php echo htmlspecialchars(trim($p['firstName'] . ' ' . $p['lastName'])); ?></td>
                                <td><?php echo sge_render_payment_tag($p['payment_method'], 'Pago'); ?></td>
                                <td style="color:#dc2626;"><strong>− R$ <?php echo number_format((float)$p['paid_amount'], 2, ',', '.'); ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if (!empty($patAssets)): ?>
    <div class="ux-card" style="padding:18px; margin-bottom:18px;">
        <h4 style="margin:0 0 10px 0;"><i class="fas fa-guitar" style="color:#2563eb;"></i> Patrimônio Imobilizado & Depreciação (<?php echo count($patAssets); ?> ativo(s))</h4>
        <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap:12px; font-size:0.9rem;">
            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 14px;">
                <span style="display:block; font-size:0.76rem; color:#64748b;">Valor Total de Aquisição</span>
                <strong>R$ <?php echo number_format($patAcqSum, 2, ',', '.'); ?></strong>
            </div>
            <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 14px;">
                <span style="display:block; font-size:0.76rem; color:#64748b;">Valor Contábil Líquido (até <?php echo date('m/Y', strtotime($endDate)); ?>)</span>
                <strong style="color:#15803d;">R$ <?php echo number_format($patBookSum, 2, ',', '.'); ?></strong>
            </div>
            <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 14px;">
                <span style="display:block; font-size:0.76rem; color:#92400e;">Quota de Depreciação Mensal</span>
                <strong style="color:#b45309;">R$ <?php echo number_format($patMonthDepSum, 2, ',', '.'); ?> / mês</strong>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<style>
@media print {
    .no-print, .sidebar, .top-bar { display: none !important; }
    .main-content { margin-left: 0 !important; width: 100% !important; }
    .ux-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; }
}
</style>

<?php include '../includes/admin_footer.php'; ?>
