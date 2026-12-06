<?php
// admin/teacher_payout_receipt.php
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/financial_helpers.php';
sge_ensure_financial_schema($pdo);

checkLogin();
checkRole(['admin', 'superadmin', 'contador']);

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    die("Recibo inválido.");
}

$st = $pdo->prepare("
    SELECT tp.*, u.firstName, u.lastName, u.cpf AS teacher_cpf, u.email AS teacher_email,
           pb.firstName AS paidByFirst, pb.lastName AS paidByLast
    FROM teacher_payouts tp
    JOIN users u ON u.id = tp.teacher_id
    LEFT JOIN users pb ON pb.id = tp.paid_by
    WHERE tp.id = ?
");
$st->execute([$id]);
$payout = $st->fetch(PDO::FETCH_ASSOC);

if (!$payout) {
    die("Repasse não encontrado.");
}

// Busca histórico de ajustes para compor o extrato (aditivos/descontos) sem expor auditoria interna
$stLogs = $pdo->prepare("SELECT old_amount, new_amount, reason FROM teacher_payout_audit_logs WHERE payout_id = ? ORDER BY id ASC");
$stLogs->execute([$id]);
$adjLogs = array_values(array_filter($stLogs->fetchAll(PDO::FETCH_ASSOC), fn($l) => abs((float)$l['new_amount'] - (float)$l['old_amount']) >= 0.01));

$school = $pdo->query("SELECT name, profilePicture FROM school_profile WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$schoolName = $school['name'] ?? 'Centro Cultural Rebecca Nishimura';
$schoolLogo = !empty($school['profilePicture']) ? $school['profilePicture'] : '../assets/img/pwa-student-192.png';
$teacherName = trim($payout['firstName'] . ' ' . $payout['lastName']);
$methodLabel = strtolower($payout['payment_method']) === 'dinheiro' ? 'Dinheiro (Espécie)' : 'Pix';
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Recibo de Repasse - <?php echo htmlspecialchars($payout['receipt_code'] ?: ('#' . $payout['id'])); ?></title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=3">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background: #f1f5f9; color: #0f172a; margin: 0; padding: 30px; }
        .receipt-box { max-width: 720px; margin: 0 auto; background: #fff; border: 1px solid #cbd5e1; border-radius: 12px; padding: 32px; box-shadow: 0 10px 30px rgba(15, 23, 42, 0.08); }
        .top { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #e2e8f0; padding-bottom: 16px; margin-bottom: 20px; }
        .top h1 { margin: 0; font-size: 1.35rem; color: #0f172a; }
        .code { font-family: monospace; background: #eff6ff; color: #1d4ed8; padding: 5px 10px; border-radius: 6px; font-weight: 700; font-size: 0.9rem; }
        .amount-box { background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 16px; margin: 18px 0; display: flex; justify-content: space-between; align-items: center; }
        .amount-box strong { font-size: 1.5rem; color: #15803d; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 0.92rem; margin-bottom: 24px; }
        .field span { display: block; font-size: 0.75rem; color: #64748b; text-transform: uppercase; font-weight: 600; }
        .sign-line { margin-top: 48px; border-top: 1px solid #334155; width: 280px; padding-top: 6px; font-size: 0.85rem; color: #334155; }
        .actions { text-align: center; margin-top: 20px; }
        .btn { background: #2563eb; color: #fff; border: none; padding: 10px 20px; border-radius: 8px; cursor: pointer; font-weight: 600; font-size: 0.9rem; text-decoration: none; }
        @media print { body { background: #fff; padding: 0; } .receipt-box { box-shadow: none; border: none; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="receipt-box">
        <div class="top">
            <div style="display:flex; align-items:center; gap:14px;">
                <img src="<?php echo htmlspecialchars($schoolLogo); ?>" alt="Logo" style="height:54px; width:auto; object-fit:contain;">
                <div>
                    <h1><?php echo htmlspecialchars($schoolName); ?></h1>
                    <p style="margin:4px 0 0 0; color:#64748b; font-size:0.9rem;">Recibo de Repasse / Comissão Profissional</p>
                </div>
            </div>
            <div class="code"><?php echo htmlspecialchars($payout['receipt_code'] ?: ('REP-' . $payout['id'])); ?></div>
        </div>

        <p style="line-height:1.6;">
            Declaramos para os devidos fins que foi efetuado o repasse referente à competência <strong><?php echo htmlspecialchars($payout['reference_month']); ?></strong> para o(a) profissional <strong><?php echo htmlspecialchars($teacherName); ?></strong><?php echo !empty($payout['teacher_cpf']) ? ' (CPF: ' . htmlspecialchars($payout['teacher_cpf']) . ')' : ''; ?>.
        </p>

        <div class="amount-box">
            <span>Valor Total Pago</span>
            <strong>R$ <?php echo number_format((float)$payout['paid_amount'], 2, ',', '.'); ?></strong>
        </div>

        <?php if (!empty($adjLogs)): ?>
        <div style="border:1px solid #e2e8f0; border-radius:8px; padding:12px 16px; margin-bottom:20px; background:#f8fafc;">
            <div style="font-size:0.78rem; font-weight:700; color:#475569; text-transform:uppercase; margin-bottom:8px;">Extrato do Repasse</div>
            <table style="width:100%; border-collapse:collapse; font-size:0.88rem;">
                <tr>
                    <td style="padding:4px 0; color:#334155;">Valor Base Inicial</td>
                    <td style="padding:4px 0; text-align:right; font-weight:600;">R$ <?php echo number_format((float)$adjLogs[0]['old_amount'], 2, ',', '.'); ?></td>
                </tr>
                <?php foreach ($adjLogs as $al):
                    $diff = (float)$al['new_amount'] - (float)$al['old_amount'];
                    $isAdd = ($diff > 0);
                ?>
                <tr>
                    <td style="padding:4px 0; color:<?php echo $isAdd ? '#15803d' : '#dc2626'; ?>;">
                        <strong><?php echo $isAdd ? '+ Aditivo / Incremento' : '− Desconto'; ?>:</strong>
                        <?php echo htmlspecialchars($al['reason']); ?>
                    </td>
                    <td style="padding:4px 0; text-align:right; font-weight:700; color:<?php echo $isAdd ? '#15803d' : '#dc2626'; ?>;">
                        <?php echo ($isAdd ? '+ ' : '− ') . 'R$ ' . number_format(abs($diff), 2, ',', '.'); ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr style="border-top:1px solid #cbd5e1;">
                    <td style="padding:6px 0 0 0; font-weight:700;">Total Líquido Pago</td>
                    <td style="padding:6px 0 0 0; text-align:right; font-weight:700; color:#15803d;">R$ <?php echo number_format((float)$payout['paid_amount'], 2, ',', '.'); ?></td>
                </tr>
            </table>
        </div>
        <?php endif; ?>

        <div class="grid">
            <div class="field"><span>Meio de Pagamento</span><strong><?php echo htmlspecialchars($methodLabel); ?></strong></div>
            <div class="field"><span>Data/Hora do Pagamento</span><strong><?php echo date('d/m/Y H:i', strtotime($payout['paid_at'])); ?></strong></div>
            <?php if (!empty($payout['pix_key_used'])): ?>
                <div class="field"><span>Chave Pix Utilizada</span><strong><?php echo htmlspecialchars($payout['pix_key_used']); ?></strong></div>
            <?php endif; ?>
            <div class="field"><span>Registrado por</span><strong><?php echo htmlspecialchars(trim(($payout['paidByFirst'] ?? '') . ' ' . ($payout['paidByLast'] ?? '')) ?: 'Administração'); ?></strong></div>
            <?php if (!empty($payout['notes'])): ?>
                <div class="field" style="grid-column: span 2;"><span>Observações</span><strong><?php echo htmlspecialchars($payout['notes']); ?></strong></div>
            <?php endif; ?>
        </div>

        <div class="sign-line">
            <?php echo htmlspecialchars($teacherName); ?> — Recebido em <?php echo date('d/m/Y', strtotime($payout['paid_at'])); ?>
        </div>
    </div>
    <div class="actions">
        <button class="btn" onclick="window.print()">Imprimir / Salvar PDF</button>
    </div>
</body>
</html>
