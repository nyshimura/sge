<?php
// admin/financial.php
$pageTitle = "Gestão Financeira";
$isAjaxRepasses = (isset($_GET['ajax_repasses']) && $_GET['ajax_repasses'] === '1');
$isAjaxRecebiveis = (isset($_GET['ajax_recebiveis']) && $_GET['ajax_recebiveis'] === '1');
$isAjaxPost = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && $_POST['ajax'] === '1');
if ($isAjaxRepasses || $isAjaxRecebiveis || $isAjaxPost) {
    require_once '../config/database.php';
    require_once '../includes/functions.php';
    checkLogin();
} else {
    include '../includes/admin_header.php';
}
require_once '../includes/financial_helpers.php';
sge_ensure_financial_schema($pdo);

checkRole(['admin', 'superadmin']);

$currentUserId = (int)($_SESSION['user_id'] ?? 0);

// --- CONFIGURAÇÃO DE FILTROS ---
$scope = isset($_GET['scope']) ? $_GET['scope'] : 'period'; // 'period' | 'open_all'
$period = isset($_GET['period']) ? $_GET['period'] : (int)date('m');
$year = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
$courseFilter = isset($_GET['courseId']) ? (int)$_GET['courseId'] : 0;
$teacherFilter = isset($_GET['teacherId']) ? (int)$_GET['teacherId'] : 0;
$statusFilter = isset($_GET['status']) ? $_GET['status'] : 'ALL';
$methodFilter = isset($_GET['method']) ? $_GET['method'] : 'ALL';
$scholarshipFilter = isset($_GET['scholarship']) ? $_GET['scholarship'] : 'ALL';
$searchStudent = isset($_GET['q']) ? trim($_GET['q']) : '';
$activeTab = isset($_GET['tab']) && in_array($_GET['tab'], ['recebiveis', 'despesas', 'caixa', 'repasses', 'patrimonio'], true) ? $_GET['tab'] : 'recebiveis';

// --- DEFINIÇÃO DO INTERVALO DE DATAS ---
$startMonth = 1;
$endMonth = 12;
$periodLabel = "Ano de $year";

$mesesPT = [
    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
    5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'
];

if (is_numeric($period)) {
    $startMonth = max(1, min(12, (int)$period));
    $endMonth = $startMonth;
    $periodLabel = $mesesPT[$startMonth] . " de " . $year;
} else {
    switch ($period) {
        case 'Q1': $startMonth=1; $endMonth=3; $periodLabel="1º Trimestre de $year"; break;
        case 'Q2': $startMonth=4; $endMonth=6; $periodLabel="2º Trimestre de $year"; break;
        case 'Q3': $startMonth=7; $endMonth=9; $periodLabel="3º Trimestre de $year"; break;
        case 'Q4': $startMonth=10; $endMonth=12; $periodLabel="4º Trimestre de $year"; break;
        case 'S1': $startMonth=1; $endMonth=6; $periodLabel="1º Semestre de $year"; break;
        case 'S2': $startMonth=7; $endMonth=12; $periodLabel="2º Semestre de $year"; break;
        case 'ALL': default: $startMonth=1; $endMonth=12; $periodLabel="Ano de $year Completo"; break;
    }
}

$rangeStartDate = sprintf('%04d-%02d-01', $year, $startMonth);
$rangeEndDate = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $endMonth)));
$closingMonthParam = sprintf('%04d-%02d', $year, $endMonth);

// --- PROCESSAMENTO DE AÇÕES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $postAction = $_POST['action'];
    if (!verifyCsrfToken()) {
        $msgType = "danger";
        $msgContent = "Token de segurança inválido. Recarregue a página e tente novamente.";
    } elseif ($postAction === 'bulk_pay') {
        $activeTab = 'recebiveis';
        $ids = (!empty($_POST['payment_ids']) && is_array($_POST['payment_ids']))
            ? array_values(array_filter(array_map('intval', $_POST['payment_ids']), fn($v) => $v > 0))
            : [];
        $allowedMethods = ['dinheiro', 'pix_manual', 'mercadopago', 'cartao', 'isencao'];
        $payMethod = in_array($_POST['payment_method'] ?? '', $allowedMethods, true) ? $_POST['payment_method'] : 'dinheiro';
        $payNotes = trim($_POST['payment_notes'] ?? '');

        if (!empty($ids)) {
            $now = date('Y-m-d H:i:s');
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            try {
                $stmtBulk = $pdo->prepare("UPDATE payments SET status = 'Pago', paymentDate = ?, method = ?, settled_by = ?, settled_at = ?, notes = COALESCE(NULLIF(?, ''), notes) WHERE id IN ($placeholders) AND status != 'Pago'");
                $stmtBulk->execute(array_merge([date('Y-m-d'), $payMethod, $currentUserId, $now, $payNotes], $ids));
                $msgType = "success";
                $msgContent = "Baixa registrada com sucesso (" . count($ids) . " lançamento(s) via " . sge_payment_method_meta($payMethod)['label'] . ").";
            } catch (Exception $e) {
                $msgType = "danger";
                $msgContent = "Erro ao registrar baixa: " . htmlspecialchars($e->getMessage());
            }
        }
    } elseif ($postAction === 'add_expense') {
        $activeTab = 'despesas';
        $desc = trim($_POST['exp_description'] ?? '');
        $cat = trim($_POST['exp_category'] ?? 'Outros');
        $amt = (float)str_replace(',', '.', str_replace('.', '', $_POST['exp_amount'] ?? '0'));
        if ($amt <= 0 && is_numeric($_POST['exp_amount'] ?? null)) {
            $amt = (float)$_POST['exp_amount'];
        }
        $due = $_POST['exp_due_date'] ?? date('Y-m-d');
        $expStatus = ($_POST['exp_status'] ?? 'Pendente') === 'Pago' ? 'Pago' : 'Pendente';
        $expMethod = trim($_POST['exp_method'] ?? 'dinheiro');
        $expNotes = trim($_POST['exp_notes'] ?? '');

        if ($desc === '' || $amt <= 0) {
            $msgType = "danger";
            $msgContent = "Informe a descrição e um valor válido para a despesa.";
        } else {
            try {
                $paidAt = $expStatus === 'Pago' ? date('Y-m-d H:i:s') : null;
                $paidBy = $expStatus === 'Pago' ? $currentUserId : null;
                $stExp = $pdo->prepare("INSERT INTO financial_expenses (description, category, amount, due_date, paid_at, status, payment_method, created_by, paid_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stExp->execute([$desc, $cat, $amt, $due, $paidAt, $expStatus, $expStatus === 'Pago' ? $expMethod : null, $currentUserId, $paidBy, $expNotes]);
                $msgType = "success";
                $msgContent = "Despesa \"" . htmlspecialchars($desc) . "\" registrada com sucesso.";
            } catch (Exception $e) {
                $msgType = "danger";
                $msgContent = "Erro ao salvar despesa: " . htmlspecialchars($e->getMessage());
            }
        }
    } elseif ($postAction === 'pay_expense') {
        $activeTab = 'despesas';
        $expId = (int)($_POST['expense_id'] ?? 0);
        $expMethod = trim($_POST['exp_pay_method'] ?? 'dinheiro');
        if ($expId > 0) {
            $st = $pdo->prepare("UPDATE financial_expenses SET status = 'Pago', paid_at = NOW(), paid_by = ?, payment_method = ? WHERE id = ? AND status = 'Pendente'");
            $st->execute([$currentUserId, $expMethod, $expId]);
            $msgType = "success";
            $msgContent = "Despesa marcada como paga via " . sge_payment_method_meta($expMethod)['label'] . ".";
        }
    } elseif ($postAction === 'cancel_expense') {
        $activeTab = 'despesas';
        $expId = (int)($_POST['expense_id'] ?? 0);
        if ($expId > 0) {
            $st = $pdo->prepare("UPDATE financial_expenses SET status = 'Cancelado' WHERE id = ?");
            $st->execute([$expId]);
            $msgType = "success";
            $msgContent = "Despesa cancelada.";
        }
    } elseif ($postAction === 'add_cash_movement') {
        $activeTab = 'caixa';
        $movType = $_POST['mov_type'] ?? 'transferencia';
        $allowedTypes = ['entrada', 'saida', 'transferencia', 'deposito_banco'];
        if (!in_array($movType, $allowedTypes, true)) $movType = 'transferencia';
        $originBox = $_POST['origin_box'] ?? 'caixa_fisico';
        $destBox = $_POST['destination_box'] ?? null;
        if ($movType === 'deposito_banco') {
            $originBox = 'caixa_fisico';
            $destBox = 'conta_digital';
        } elseif ($movType === 'entrada' || $movType === 'saida') {
            $destBox = null;
        }
        $movAmt = (float)str_replace(',', '.', str_replace('.', '', $_POST['mov_amount'] ?? '0'));
        if ($movAmt <= 0 && is_numeric($_POST['mov_amount'] ?? null)) {
            $movAmt = (float)$_POST['mov_amount'];
        }
        $movDesc = trim($_POST['mov_description'] ?? '');
        $movCat = trim($_POST['mov_category'] ?? 'Outros');
        $movDate = !empty($_POST['mov_date']) ? ($_POST['mov_date'] . ' ' . date('H:i:s')) : date('Y-m-d H:i:s');
        $movNotes = trim($_POST['mov_notes'] ?? '');

        if ($movAmt <= 0 || $movDesc === '') {
            $msgType = "danger";
            $msgContent = "Informe descrição e valor válido para a movimentação de caixa.";
        } elseif ($movType === 'transferencia' && $originBox === $destBox) {
            $msgType = "danger";
            $msgContent = "Na transferência entre caixas, a origem e o destino precisam ser diferentes.";
        } else {
            $stMov = $pdo->prepare("INSERT INTO cash_movements (type, category, origin_box, destination_box, amount, description, movement_date, created_by, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stMov->execute([$movType, $movCat, $originBox, $destBox, $movAmt, $movDesc, $movDate, $currentUserId, $movNotes]);
            $msgType = "success";
            $msgContent = "Movimentação de caixa registrada com sucesso.";
        }
    } elseif ($postAction === 'add_recurring_expense') {
        $activeTab = 'despesas';
        $rDesc = trim($_POST['rec_description'] ?? '');
        $rCat = trim($_POST['rec_category'] ?? 'Pró-labore');
        $rAmt = (float)str_replace(',', '.', str_replace('.', '', $_POST['rec_amount'] ?? '0'));
        if ($rAmt <= 0 && is_numeric($_POST['rec_amount'] ?? null)) {
            $rAmt = (float)$_POST['rec_amount'];
        }
        $rDay = max(1, min(28, (int)($_POST['rec_due_day'] ?? 5)));
        $rMethod = trim($_POST['rec_method'] ?? 'pix_manual');
        if ($rDesc === '' || $rAmt <= 0) {
            $msgType = "danger";
            $msgContent = "Informe descrição e valor válido para a despesa fixa mensal.";
        } else {
            $stRec = $pdo->prepare("INSERT INTO recurring_expenses (description, category, amount, due_day, default_method, active, created_by) VALUES (?, ?, ?, ?, ?, 1, ?)");
            $stRec->execute([$rDesc, $rCat, $rAmt, $rDay, $rMethod, $currentUserId]);
            sge_generate_recurring_expenses_for_month($pdo, $closingMonthParam, $currentUserId);
            $msgType = "success";
            $msgContent = "Despesa fixa \"" . htmlspecialchars($rDesc) . "\" configurada e gerada para o mês atual.";
        }
    } elseif ($postAction === 'toggle_recurring_expense') {
        $activeTab = 'despesas';
        $rId = (int)($_POST['rec_id'] ?? 0);
        if ($rId > 0) {
            $pdo->prepare("UPDATE recurring_expenses SET active = IF(active = 1, 0, 1) WHERE id = ?")->execute([$rId]);
            $msgType = "success";
            $msgContent = "Status da despesa fixa atualizado.";
        }
    } elseif ($postAction === 'edit_recurring_expense') {
        $activeTab = 'despesas';
        $rId = (int)($_POST['rec_id'] ?? 0);
        $rDesc = trim($_POST['rec_description'] ?? '');
        $rCat = trim($_POST['rec_category'] ?? 'Pró-labore');
        $rAmt = (float)str_replace(',', '.', str_replace('.', '', $_POST['rec_amount'] ?? '0'));
        if ($rAmt <= 0 && is_numeric($_POST['rec_amount'] ?? null)) $rAmt = (float)$_POST['rec_amount'];
        $rDay = max(1, min(28, (int)($_POST['rec_due_day'] ?? 5)));
        $rMethod = trim($_POST['rec_method'] ?? 'pix_manual');

        if ($rId <= 0 || $rDesc === '' || $rAmt <= 0) {
            $msgType = "danger";
            $msgContent = "Informe descrição e valor válido para atualizar a despesa fixa.";
        } else {
            $pdo->prepare("UPDATE recurring_expenses SET description = ?, category = ?, amount = ?, due_day = ?, default_method = ? WHERE id = ?")
                ->execute([$rDesc, $rCat, $rAmt, $rDay, $rMethod, $rId]);
            // Atualiza apenas parcelas ainda pendentes de hoje em diante (nunca altera o passado nem pagas)
            $pdo->prepare("UPDATE financial_expenses SET description = ?, category = ?, amount = ?, payment_method = ? WHERE recurring_id = ? AND status = 'Pendente' AND due_date >= CURDATE()")
                ->execute([$rDesc, $rCat, $rAmt, $rMethod, $rId]);
            $msgType = "success";
            $msgContent = "Despesa fixa atualizada (válido para lançamentos de hoje em diante; histórico passado preservado).";
        }
    } elseif ($postAction === 'delete_recurring_expense') {
        $activeTab = 'despesas';
        $rId = (int)($_POST['rec_id'] ?? 0);
        if ($rId > 0) {
            $pdo->prepare("DELETE FROM recurring_expenses WHERE id = ?")->execute([$rId]);
            $msgType = "success";
            $msgContent = "Despesa fixa removida (lançamentos já gerados foram mantidos).";
        }
    } elseif ($postAction === 'add_patrimony_asset') {
        $activeTab = 'patrimonio';
        $pCode = trim($_POST['pat_code'] ?? '');
        $pName = trim($_POST['pat_name'] ?? '');
        $pCat = trim($_POST['pat_category'] ?? 'Instrumentos Musicais');
        $pSerial = trim($_POST['pat_serial'] ?? '');
        $pLoc = trim($_POST['pat_location'] ?? '');
        $pDate = !empty($_POST['pat_acq_date']) ? $_POST['pat_acq_date'] : date('Y-m-d');
        $pVal = (float)str_replace(',', '.', str_replace('.', '', $_POST['pat_acq_value'] ?? '0'));
        if ($pVal <= 0 && is_numeric($_POST['pat_acq_value'] ?? null)) $pVal = (float)$_POST['pat_acq_value'];
        $pRes = (float)str_replace(',', '.', str_replace('.', '', $_POST['pat_res_value'] ?? '0'));
        if ($pRes <= 0 && is_numeric($_POST['pat_res_value'] ?? null)) $pRes = (float)$_POST['pat_res_value'];
        $pLife = max(1, (int)($_POST['pat_life_months'] ?? 60));
        $pCond = in_array($_POST['pat_condition'] ?? '', ['Em uso', 'Em manutenção', 'Baixado'], true) ? $_POST['pat_condition'] : 'Em uso';
        $pNotes = trim($_POST['pat_notes'] ?? '');

        if ($pName === '' || $pVal <= 0) {
            $msgType = "danger";
            $msgContent = "Informe o nome do bem e o valor de aquisição.";
        } else {
            $stPat = $pdo->prepare("INSERT INTO patrimony_assets (patrimony_code, name, category, serial_number, location, acquisition_date, acquisition_value, residual_value, useful_life_months, condition_status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stPat->execute([$pCode ?: null, $pName, $pCat, $pSerial ?: null, $pLoc ?: null, $pDate, $pVal, min($pVal, max(0, $pRes)), $pLife, $pCond, $pNotes ?: null, $currentUserId]);
            $msgType = "success";
            $msgContent = "Bem \"" . htmlspecialchars($pName) . "\" adicionado ao patrimônio.";
        }
    } elseif ($postAction === 'update_patrimony_status') {
        $activeTab = 'patrimonio';
        $pId = (int)($_POST['pat_id'] ?? 0);
        $pCond = in_array($_POST['pat_new_status'] ?? '', ['Em uso', 'Em manutenção', 'Baixado'], true) ? $_POST['pat_new_status'] : 'Em uso';
        if ($pId > 0) {
            $pdo->prepare("UPDATE patrimony_assets SET condition_status = ? WHERE id = ?")->execute([$pCond, $pId]);
            $msgType = "success";
            $msgContent = "Situação do bem atualizada para $pCond.";
        }
    } elseif ($postAction === 'delete_patrimony_asset') {
        $activeTab = 'patrimonio';
        $pId = (int)($_POST['pat_id'] ?? 0);
        if ($pId > 0) {
            $pdo->prepare("DELETE FROM patrimony_assets WHERE id = ?")->execute([$pId]);
            $msgType = "success";
            $msgContent = "Bem removido do inventário.";
        }
    } elseif ($postAction === 'pay_teacher_payout') {
        $activeTab = 'repasses';
        $tId = (int)($_POST['payout_teacher_id'] ?? 0);
        $refMonth = preg_match('/^\d{4}-\d{2}$/', $_POST['payout_ref_month'] ?? '') ? $_POST['payout_ref_month'] : $closingMonthParam;
        $grossAmt = (float)($_POST['payout_gross_amount'] ?? 0);
        $paidAmt = (float)str_replace(',', '.', str_replace('.', '', $_POST['payout_amount'] ?? '0'));
        if ($paidAmt <= 0 && is_numeric($_POST['payout_amount'] ?? null)) {
            $paidAmt = (float)$_POST['payout_amount'];
        }
        $payMethod = ($_POST['payout_method'] ?? 'pix') === 'dinheiro' ? 'dinheiro' : 'pix';
        $pixKey = trim($_POST['payout_pix_key'] ?? '');
        $notes = trim($_POST['payout_notes'] ?? '');

        if ($tId <= 0 || $paidAmt <= 0) {
            $msgType = "danger";
            $msgContent = "Informe o profissional e um valor válido para o repasse.";
        } else {
            $receiptCode = 'REP-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $stPay = $pdo->prepare("INSERT INTO teacher_payouts (teacher_id, reference_month, gross_amount, paid_amount, payment_method, pix_key_used, paid_at, paid_by, receipt_code, notes) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)");
            $stPay->execute([$tId, $refMonth, $grossAmt, $paidAmt, $payMethod, $payMethod === 'pix' ? $pixKey : null, $currentUserId, $receiptCode, $notes]);
            $msgType = "success";
            $msgContent = "Repasse registrado com sucesso via " . ($payMethod === 'dinheiro' ? 'Dinheiro' : 'Pix') . " (Recibo: $receiptCode).";
        }
    } elseif ($postAction === 'edit_teacher_payout') {
        $activeTab = 'repasses';
        $pId = (int)($_POST['edit_payout_id'] ?? 0);
        $newRefMonth = preg_match('/^\d{4}-\d{2}$/', $_POST['edit_payout_ref_month'] ?? '') ? $_POST['edit_payout_ref_month'] : $closingMonthParam;
        $adjType = $_POST['edit_payout_adj_type'] ?? 'keep_amount';
        $inputAmt = (float)str_replace(',', '.', str_replace('.', '', $_POST['edit_payout_amount'] ?? '0'));
        if ($inputAmt <= 0 && is_numeric($_POST['edit_payout_amount'] ?? null)) $inputAmt = (float)$_POST['edit_payout_amount'];
        $newMethod = ($_POST['edit_payout_method'] ?? 'pix') === 'dinheiro' ? 'dinheiro' : 'pix';
        $newPixKey = trim($_POST['edit_payout_pix_key'] ?? '');
        $newNotes = trim($_POST['edit_payout_notes'] ?? '');
        $reason = trim($_POST['edit_payout_reason'] ?? '');

        if ($pId <= 0 || ($adjType !== 'keep_amount' && $inputAmt <= 0) || $reason === '') {
            $msgType = "danger";
            $msgContent = "Informe o motivo/descrição" . ($adjType !== 'keep_amount' ? " e um valor válido para o ajuste." : " da alteração.");
        } else {
            $stOld = $pdo->prepare("SELECT * FROM teacher_payouts WHERE id = ? LIMIT 1");
            $stOld->execute([$pId]);
            $oldRow = $stOld->fetch(PDO::FETCH_ASSOC);
            if (!$oldRow) {
                $msgType = "danger";
                $msgContent = "Repasse não encontrado.";
            } else {
                $oldAmt = (float)$oldRow['paid_amount'];
                if ($adjType === 'keep_amount') {
                    $newAmt = $oldAmt;
                } elseif ($adjType === 'addition') {
                    $newAmt = $oldAmt + $inputAmt;
                } elseif ($adjType === 'discount') {
                    $newAmt = max(0.0, $oldAmt - $inputAmt);
                } else {
                    $newAmt = $inputAmt;
                }

                if ($newAmt <= 0) {
                    $msgType = "danger";
                    $msgContent = "O valor final do repasse precisa ser maior que zero.";
                } else {
                    $newPaidAtRaw = trim($_POST['edit_payout_paid_at'] ?? '');
                    $newPaidAt = !empty($newPaidAtRaw) ? date('Y-m-d H:i:s', strtotime($newPaidAtRaw)) : $oldRow['paid_at'];

                    $pdo->prepare("INSERT INTO teacher_payout_audit_logs (payout_id, edited_by, old_amount, new_amount, old_method, new_method, old_reference_month, new_reference_month, reason, edited_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
                        ->execute([$pId, $currentUserId, $oldAmt, $newAmt, (string)$oldRow['payment_method'], $newMethod, (string)$oldRow['reference_month'], $newRefMonth, $reason]);

                    $pdo->prepare("UPDATE teacher_payouts SET reference_month = ?, paid_amount = ?, payment_method = ?, pix_key_used = ?, notes = ?, paid_at = ?, updated_by = ?, updated_at = NOW(), edit_reason = ? WHERE id = ?")
                        ->execute([$newRefMonth, $newAmt, $newMethod, $newMethod === 'pix' ? ($newPixKey ?: null) : null, $newNotes, $newPaidAt, $currentUserId, $reason, $pId]);

                    $msgType = "success";
                    $msgContent = ($adjType === 'keep_amount')
                        ? "Dados do repasse (meio/competência) atualizados sem alterar o valor."
                        : "Ajuste salvo no repasse e registrado no extrato do recibo.";
                }
            }
        }
    } elseif ($postAction === 'edit_payout_audit_item') {
        $activeTab = 'repasses';
        $logId = (int)($_POST['audit_log_id'] ?? 0);
        $pId = (int)($_POST['audit_payout_id'] ?? 0);
        $itemKind = ($_POST['audit_item_kind'] ?? 'addition') === 'discount' ? 'discount' : 'addition';
        $itemVal = (float)str_replace(',', '.', str_replace('.', '', $_POST['audit_item_amount'] ?? '0'));
        if ($itemVal <= 0 && is_numeric($_POST['audit_item_amount'] ?? null)) $itemVal = (float)$_POST['audit_item_amount'];
        $itemReason = trim($_POST['audit_item_reason'] ?? '');
        $itemAuditWhy = trim($_POST['audit_item_audit_reason'] ?? '');

        if ($logId <= 0 || $pId <= 0 || $itemVal <= 0 || $itemReason === '' || $itemAuditWhy === '') {
            $msgType = "danger";
            $msgContent = "Informe valor válido, descrição do extrato e o motivo da correção.";
        } else {
            $allLogs = $pdo->prepare("SELECT * FROM teacher_payout_audit_logs WHERE payout_id = ? ORDER BY id ASC");
            $allLogs->execute([$pId]);
            $rows = $allLogs->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $running = (float)$rows[0]['old_amount'];
                $updLog = $pdo->prepare("UPDATE teacher_payout_audit_logs SET old_amount = ?, new_amount = ?, reason = ?, edited_by = ?, edited_at = NOW() WHERE id = ?");
                foreach ($rows as $r) {
                    $curDiff = (float)$r['new_amount'] - (float)$r['old_amount'];
                    if ((int)$r['id'] === $logId) {
                        $curDiff = ($itemKind === 'discount') ? -$itemVal : $itemVal;
                        $rReason = $itemReason;
                    } else {
                        $rReason = $r['reason'];
                    }
                    $newRun = max(0.01, $running + $curDiff);
                    $updLog->execute([$running, $newRun, $rReason, $currentUserId, (int)$r['id']]);
                    $running = $newRun;
                }
                $pdo->prepare("UPDATE teacher_payouts SET paid_amount = ?, updated_by = ?, updated_at = NOW(), edit_reason = ? WHERE id = ?")
                    ->execute([$running, $currentUserId, $itemAuditWhy, $pId]);
                $msgType = "success";
                $msgContent = "Item do extrato corrigido com auditoria e total recalculado.";
            }
        }
    } elseif ($postAction === 'delete_payout_audit_item') {
        $activeTab = 'repasses';
        $logId = (int)($_POST['audit_log_id'] ?? 0);
        $pId = (int)($_POST['audit_payout_id'] ?? 0);
        $itemAuditWhy = trim($_POST['audit_item_audit_reason'] ?? '');

        if ($logId <= 0 || $pId <= 0 || $itemAuditWhy === '') {
            $msgType = "danger";
            $msgContent = "Informe o motivo da remoção do item para auditoria.";
        } else {
            $allLogs = $pdo->prepare("SELECT * FROM teacher_payout_audit_logs WHERE payout_id = ? ORDER BY id ASC");
            $allLogs->execute([$pId]);
            $rows = $allLogs->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $running = (float)$rows[0]['old_amount'];
                $updLog = $pdo->prepare("UPDATE teacher_payout_audit_logs SET old_amount = ?, new_amount = ?, edited_by = ?, edited_at = NOW() WHERE id = ?");
                $delLog = $pdo->prepare("DELETE FROM teacher_payout_audit_logs WHERE id = ? AND payout_id = ?");
                foreach ($rows as $r) {
                    if ((int)$r['id'] === $logId) {
                        $delLog->execute([$logId, $pId]);
                        continue;
                    }
                    $curDiff = (float)$r['new_amount'] - (float)$r['old_amount'];
                    $newRun = max(0.01, $running + $curDiff);
                    $updLog->execute([$running, $newRun, $currentUserId, (int)$r['id']]);
                    $running = $newRun;
                }
                $pdo->prepare("UPDATE teacher_payouts SET paid_amount = ?, updated_by = ?, updated_at = NOW(), edit_reason = ? WHERE id = ?")
                    ->execute([$running, $currentUserId, $itemAuditWhy, $pId]);
                $msgType = "success";
                $msgContent = "Item removido do extrato com auditoria e total recalculado.";
            }
        }
    }
}

// Alerta global de pendências de anos anteriores
$stmtPrevOpen = $pdo->query("SELECT COUNT(*) as qty, COALESCE(SUM(amount), 0) as total FROM payments WHERE status IN ('Pendente', 'Atrasado') AND YEAR(dueDate) < YEAR(CURRENT_DATE())");
$prevOpenSummary = $stmtPrevOpen->fetch(PDO::FETCH_ASSOC);

// --- CONSULTAS SQL ---
$paramsFilter = [':y' => $year, ':start' => $startMonth, ':end' => $endMonth];

// 1. DADOS PARA O GRÁFICO DE EVOLUÇÃO
$sqlChart = "SELECT 
                MONTH(p.dueDate) as month_num,
                SUM(p.amount) as total_expected,
                SUM(CASE WHEN p.status = 'Pago' THEN p.amount ELSE 0 END) as total_paid,
                SUM(CASE WHEN p.status = 'Atrasado' OR (p.status = 'Pendente' AND p.dueDate < CURRENT_DATE()) THEN p.amount ELSE 0 END) as total_late,
                SUM(CASE WHEN p.status = 'Pendente' AND p.dueDate >= CURRENT_DATE() THEN p.amount ELSE 0 END) as total_open
             FROM payments p
             LEFT JOIN course_teachers ct ON p.courseId = ct.courseId
             WHERE YEAR(p.dueDate) = :y 
             AND MONTH(p.dueDate) BETWEEN :start AND :end";

if ($courseFilter > 0) { $sqlChart .= " AND p.courseId = :cid"; $paramsFilter[':cid'] = $courseFilter; }
if ($teacherFilter > 0) { $sqlChart .= " AND ct.teacherId = :tid"; $paramsFilter[':tid'] = $teacherFilter; }

$sqlChart .= " GROUP BY MONTH(p.dueDate) ORDER BY MONTH(p.dueDate)";

$stmtChart = $pdo->prepare($sqlChart);
$stmtChart->execute($paramsFilter);
$chartDataRaw = $stmtChart->fetchAll(PDO::FETCH_ASSOC);

$monthsLabels = []; $dataPaid = []; $dataLate = []; $dataOpen = [];
$pt_months_short = [1=>'Jan',2=>'Fev',3=>'Mar',4=>'Abr',5=>'Mai',6=>'Jun',7=>'Jul',8=>'Ago',9=>'Set',10=>'Out',11=>'Nov',12=>'Dez'];
for ($m = $startMonth; $m <= $endMonth; $m++) {
    $found = false;
    $monthsLabels[] = $pt_months_short[$m];
    foreach ($chartDataRaw as $row) {
        if ($row['month_num'] == $m) {
            $dataPaid[] = $row['total_paid'];
            $dataLate[] = $row['total_late'];
            $dataOpen[] = $row['total_open'];
            $found = true;
            break;
        }
    }
    if (!$found) { $dataPaid[] = 0; $dataLate[] = 0; $dataOpen[] = 0; }
}

// 2. LISTA DETALHADA DE MENSALIDADES (COM BOLSAS E AUDITORIA DE BAIXA)
$sqlPay = "SELECT p.*, u.firstName, u.lastName, c.name as courseName,
                  c.monthlyFee AS standard_fee, e.customMonthlyFee, e.scholarshipPercentage,
                  su.firstName AS settledFirstName, su.lastName AS settledLastName
           FROM payments p
           JOIN users u ON p.studentId = u.id
           JOIN courses c ON p.courseId = c.id
           LEFT JOIN enrollments e ON e.studentId = p.studentId AND e.courseId = p.courseId
           LEFT JOIN users su ON su.id = p.settled_by";

$wherePay = [];
$paramsList = [];

if ($scope === 'open_all') {
    $periodLabel = "Todas as Cobranças em Aberto (Todos os Anos)";
    $wherePay[] = "p.status IN ('Pendente', 'Atrasado')";
} else {
    $wherePay[] = "YEAR(p.dueDate) = :y";
    $wherePay[] = "MONTH(p.dueDate) BETWEEN :start AND :end";
    $paramsList[':y'] = $year;
    $paramsList[':start'] = $startMonth;
    $paramsList[':end'] = $endMonth;
}

if ($statusFilter === 'OPEN') {
    $wherePay[] = "p.status IN ('Pendente', 'Atrasado')";
} elseif ($statusFilter === 'LATE') {
    $wherePay[] = "(p.status = 'Atrasado' OR (p.status = 'Pendente' AND p.dueDate < CURRENT_DATE()))";
} elseif ($statusFilter === 'PAID') {
    $wherePay[] = "p.status = 'Pago'";
}

if ($methodFilter !== 'ALL') {
    if ($methodFilter === 'pix_manual') {
        $wherePay[] = "LOWER(COALESCE(p.method,'')) IN ('pix_manual','pix','pix manual')";
    } elseif ($methodFilter === 'dinheiro') {
        $wherePay[] = "LOWER(COALESCE(p.method,'')) IN ('dinheiro','cash','especie','espécie')";
    } else {
        $wherePay[] = "LOWER(COALESCE(p.method,'')) = :mfilter";
        $paramsList[':mfilter'] = strtolower($methodFilter);
    }
}

if ($scholarshipFilter === 'ONLY_DISCOUNT') {
    $wherePay[] = "(COALESCE(e.scholarshipPercentage, 0) > 0 OR p.amount < COALESCE(NULLIF(e.customMonthlyFee, 0), c.monthlyFee))";
} elseif ($scholarshipFilter === 'EXEMPT') {
    $wherePay[] = "(p.amount <= 0.009 OR COALESCE(e.scholarshipPercentage, 0) >= 100)";
}

if ($searchStudent !== '') {
    $wherePay[] = "CONCAT(u.firstName, ' ', COALESCE(u.lastName, '')) LIKE :q";
    $paramsList[':q'] = '%' . $searchStudent . '%';
}

if ($courseFilter > 0) { $wherePay[] = "p.courseId = :cid"; $paramsList[':cid'] = $courseFilter; }
if ($teacherFilter > 0) {
    $sqlPay .= " JOIN course_teachers ct_filter ON p.courseId = ct_filter.courseId";
    $wherePay[] = "ct_filter.teacherId = :tid";
    $paramsList[':tid'] = $teacherFilter;
}

$sqlPay .= " WHERE " . implode(" AND ", $wherePay) . " ORDER BY p.dueDate ASC";
$stmt = $pdo->prepare($sqlPay);
$stmt->execute($paramsList);
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Quando o filtro for Isento (Bolsa 100%), inclui matrículas ativas 100% isentas que não geram cobrança em payments
if ($scholarshipFilter === 'EXEMPT' && ($methodFilter === 'ALL' || strtolower($methodFilter) === 'isento') && ($statusFilter === 'ALL' || $statusFilter === 'PAID')) {
    $exJoin = ($teacherFilter > 0) ? " JOIN course_teachers ct_ex ON e.courseId = ct_ex.courseId" : "";
    $exWhere = [
        "e.status IN ('Aprovada', 'Ativo')",
        "(COALESCE(e.scholarshipPercentage, 0) >= 100 OR (e.customMonthlyFee IS NOT NULL AND e.customMonthlyFee = 0 AND c.monthlyFee > 0))"
    ];
    $exParams = [];
    if ($searchStudent !== '') {
        $exWhere[] = "CONCAT(u.firstName, ' ', COALESCE(u.lastName, '')) LIKE :q";
        $exParams[':q'] = '%' . $searchStudent . '%';
    }
    if ($courseFilter > 0) {
        $exWhere[] = "e.courseId = :cid";
        $exParams[':cid'] = $courseFilter;
    }
    if ($teacherFilter > 0) {
        $exWhere[] = "ct_ex.teacherId = :tid";
        $exParams[':tid'] = $teacherFilter;
    }
    $existingKeys = [];
    foreach ($payments as $ep) {
        $existingKeys[((int)$ep['studentId']) . '-' . ((int)$ep['courseId'])] = true;
    }
    $sqlEx = "SELECT e.studentId, e.courseId, e.customMonthlyFee, e.scholarshipPercentage, e.customDueDay,
                     u.firstName, u.lastName, c.name AS courseName, c.monthlyFee AS standard_fee
              FROM enrollments e
              JOIN users u ON u.id = e.studentId
              JOIN courses c ON c.id = e.courseId
              $exJoin
              WHERE " . implode(" AND ", $exWhere) . "
              ORDER BY u.firstName ASC, c.name ASC";
    $stEx = $pdo->prepare($sqlEx);
    $stEx->execute($exParams);
    foreach ($stEx->fetchAll(PDO::FETCH_ASSOC) as $exRow) {
        $k = ((int)$exRow['studentId']) . '-' . ((int)$exRow['courseId']);
        if (isset($existingKeys[$k])) continue;
        $dueDay = min(28, max(1, (int)($exRow['customDueDay'] ?: 10)));
        $payments[] = [
            'id'                    => 0,
            'is_virtual_exempt'     => true,
            'studentId'             => (int)$exRow['studentId'],
            'courseId'              => (int)$exRow['courseId'],
            'firstName'             => $exRow['firstName'],
            'lastName'              => $exRow['lastName'],
            'courseName'            => $exRow['courseName'],
            'standard_fee'          => (float)$exRow['standard_fee'],
            'customMonthlyFee'      => $exRow['customMonthlyFee'],
            'scholarshipPercentage' => (float)$exRow['scholarshipPercentage'],
            'amount'                => 0.0,
            'dueDate'               => sprintf('%04d-%02d-%02d', $year, $startMonth, $dueDay),
            'status'                => 'Isento',
            'method'                => 'isento',
            'paymentDate'           => null,
            'settledFirstName'      => null,
        ];
    }
}

$renderRecebiveisContent = function () use ($periodLabel, $period, $year, $startMonth, $endMonth, $payments) {
    ?>
    <div id="recebiveisMeta" data-period="<?php echo htmlspecialchars((string)$period); ?>" data-year="<?php echo (int)$year; ?>" data-start-month="<?php echo (int)$startMonth; ?>" data-end-month="<?php echo (int)$endMonth; ?>"></div>
    <form method="POST" id="bulkForm">
        <?php echo csrfField(); ?>
        <input type="hidden" name="action" value="bulk_pay">
        <input type="hidden" name="payment_method" id="bulkMethodInput" value="dinheiro">
        <input type="hidden" name="payment_notes" id="bulkNotesInput" value="">
        <div class="ux-card" style="padding: 0; overflow: hidden; border-top-left-radius: 0;">
            <div style="padding:12px 18px; border-bottom:1px solid #e2e8f0; background:#f8fafc; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <h4 style="margin:0; color:#0f172a;">Mensalidades (<?php echo htmlspecialchars($periodLabel); ?>)</h4>
                    <small style="color:#64748b;"><?php echo count($payments); ?> lançamento(s) encontrado(s)</small>
                </div>
                <div class="fin-month-nav" style="display:inline-flex; align-items:center; gap:6px; background:#fff; border:1px solid #cbd5e1; padding:4px 8px; border-radius:8px;">
                    <button type="button" onclick="loadRecebiveisMonth(-1)" title="Mês anterior" style="background:#f1f5f9; border:none; width:28px; height:28px; border-radius:6px; cursor:pointer; color:#334155; display:inline-flex; align-items:center; justify-content:center;">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <span style="font-size:0.84rem; font-weight:700; color:#0f172a; min-width:130px; text-align:center;">
                        <?php echo htmlspecialchars($periodLabel); ?>
                    </span>
                    <button type="button" onclick="loadRecebiveisMonth(1)" title="Próximo mês" style="background:#f1f5f9; border:none; width:28px; height:28px; border-radius:6px; cursor:pointer; color:#334155; display:inline-flex; align-items:center; justify-content:center;">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                    <button type="button" onclick="loadRecebiveisAll()" title="Ver Ano Todo" style="background:<?php echo ($period === 'ALL') ? '#2563eb' : '#f1f5f9'; ?>; color:<?php echo ($period === 'ALL') ? '#fff' : '#334155'; ?>; border:none; padding:5px 9px; border-radius:6px; font-size:0.76rem; font-weight:600; cursor:pointer;">
                        Ano Todo
                    </button>
                </div>
            </div>
            <div class="table-responsive">
                <table class="fin-table">
                    <thead>
                        <tr>
                            <th width="36" style="text-align:center;"><input type="checkbox" id="selectAll"></th>
                            <th>Aluno / Turma / Venc.</th>
                            <th>Valor / Bolsa</th>
                            <th>Status / Meio</th>
                            <th width="90" style="text-align:center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if(count($payments) > 0): ?>
                            <?php foreach($payments as $p): ?>
                            <?php
                                $isVirtualExempt = !empty($p['is_virtual_exempt']);
                                $isLateRow = !$isVirtualExempt && ($p['status'] === 'Atrasado' || ($p['status'] === 'Pendente' && $p['dueDate'] < date('Y-m-d')));
                                $stClass = $isVirtualExempt ? 'st-exempt' : (($p['status'] == 'Pago') ? 'st-paid' : ($isLateRow ? 'st-late' : 'st-pending'));
                                $stLabel = $isVirtualExempt ? 'Isento' : (($p['status'] === 'Pendente' && $isLateRow) ? 'Atrasado' : $p['status']);
                            ?>
                            <tr>
                                <td style="text-align:center;"><?php if(!$isVirtualExempt && $p['status'] != 'Pago'): ?><input type="checkbox" name="payment_ids[]" value="<?php echo $p['id']; ?>" class="pay-check"><?php endif; ?></td>
                                <td>
                                    <strong style="display:block; color:#0f172a; line-height:1.25;"><?php echo htmlspecialchars($p['firstName'] . ' ' . $p['lastName']); ?></strong>
                                    <div style="display:flex; align-items:center; flex-wrap:wrap; gap:6px; margin-top:4px;">
                                        <span class="badge-course" style="font-size:0.72rem; white-space:normal;"><?php echo htmlspecialchars($p['courseName']); ?></span>
                                        <small style="color:#64748b; font-variant-numeric: tabular-nums;"><i class="far fa-calendar-alt"></i> <?php echo $isVirtualExempt ? 'Isento' : date('d/m/Y', strtotime($p['dueDate'])); ?></small>
                                    </div>
                                </td>
                                <td style="font-variant-numeric: tabular-nums;">
                                    <?php echo sge_render_discounted_amount((float)$p['amount'], (float)($p['standard_fee'] ?? 0), isset($p['customMonthlyFee']) ? (float)$p['customMonthlyFee'] : null, (float)($p['scholarshipPercentage'] ?? 0)); ?>
                                </td>
                                <td>
                                    <div style="display:flex; align-items:center; flex-wrap:wrap; gap:5px;">
                                        <span class="status-pill <?php echo $stClass; ?>" <?php echo $isVirtualExempt ? 'style="background:#f3e8ff; color:#7e22ce;"' : ''; ?>><?php echo $stLabel; ?></span>
                                        <?php echo sge_render_payment_tag($p['method'] ?? null, $p['status']); ?>
                                    </div>
                                </td>
                                <td style="text-align:center;">
                                    <?php if($isVirtualExempt): ?>
                                        <small style="color:#7e22ce; font-weight:600;">Bolsa 100%</small>
                                    <?php elseif($p['status'] != 'Pago'): ?>
                                        <button type="button" class="btn-icon" title="Confirmar Baixa" onclick="baixaIndividual(<?php echo $p['id']; ?>)"><i class="fas fa-check"></i></button>
                                    <?php else: ?>
                                        <small class="text-muted" title="<?php echo !empty($p['settledFirstName']) ? 'Baixa por ' . htmlspecialchars($p['settledFirstName']) : ''; ?>">
                                            <?php echo !empty($p['paymentDate']) ? date('d/m', strtotime($p['paymentDate'])) : 'Pago'; ?>
                                            <?php if(!empty($p['settledFirstName'])): ?><br><span style="font-size:0.7rem;">por <?php echo htmlspecialchars($p['settledFirstName']); ?></span><?php endif; ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align:center; padding: 30px; color:#999;">Nenhum lançamento encontrado para este filtro.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div id="bulkActions" class="bulk-bar">
            <span><b id="selectedCount">0</b> selecionados</span>
            <button type="button" class="btn-bulk" onclick="baixaEmMassa()">
                <i class="fas fa-check-double"></i> Baixar Selecionados
            </button>
        </div>
    </form>
    <?php
};

if ($isAjaxRecebiveis) {
    $renderRecebiveisContent();
    exit;
}

// 3. REPASSES (CÁLCULO + HISTÓRICO PAGO)
$sqlComm = "SELECT 
                u.id AS teacher_id, u.firstName, u.lastName, COALESCE(u.pix_key, '') AS pix_key, c.id AS course_id, c.name as courseName,
                ct.commissionRate,
                SUM(p.amount) as total_collected,
                (SUM(p.amount) * (ct.commissionRate / 100)) as commission_value
            FROM payments p
            JOIN course_teachers ct ON p.courseId = ct.courseId
            JOIN users u ON ct.teacherId = u.id
            JOIN courses c ON p.courseId = c.id
            WHERE p.status = 'Pago' 
            AND YEAR(COALESCE(p.paymentDate, p.dueDate)) = :y 
            AND MONTH(COALESCE(p.paymentDate, p.dueDate)) BETWEEN :start AND :end";

if ($courseFilter > 0) $sqlComm .= " AND p.courseId = :cid";
if ($teacherFilter > 0) $sqlComm .= " AND ct.teacherId = :tid";

$sqlComm .= " GROUP BY u.id, c.id, ct.commissionRate HAVING commission_value > 0";

$stmtComm = $pdo->prepare($sqlComm);
$stmtComm->execute($paramsFilter);
$commissions = $stmtComm->fetchAll(PDO::FETCH_ASSOC);

// Agrupa comissão por professor e cruza com teacher_payouts no período
$commByTeacher = [];
foreach ($commissions as $c) {
    $tid = (int)$c['teacher_id'];
    if (!isset($commByTeacher[$tid])) {
        $commByTeacher[$tid] = [
            'teacher_id' => $tid,
            'name' => trim($c['firstName'] . ' ' . $c['lastName']),
            'pix_key' => trim((string)($c['pix_key'] ?? '')),
            'courses' => [],
            'total_collected' => 0.0,
            'commission_total' => 0.0,
            'paid_total' => 0.0,
        ];
    }
    $commByTeacher[$tid]['courses'][] = $c['courseName'] . ' (' . number_format((float)$c['commissionRate'], 0) . '%)';
    $commByTeacher[$tid]['total_collected'] += (float)$c['total_collected'];
    $commByTeacher[$tid]['commission_total'] += (float)$c['commission_value'];
}

$stPayouts = $pdo->prepare("
    SELECT tp.*, u.firstName, u.lastName, pb.firstName AS paidByFirst, ub.firstName AS updatedByFirst
    FROM teacher_payouts tp
    JOIN users u ON u.id = tp.teacher_id
    LEFT JOIN users pb ON pb.id = tp.paid_by
    LEFT JOIN users ub ON ub.id = tp.updated_by
    WHERE DATE(tp.paid_at) BETWEEN :s AND :e
    ORDER BY tp.paid_at DESC
");
$stPayouts->execute([':s' => $rangeStartDate, ':e' => $rangeEndDate]);
$payoutHistory = $stPayouts->fetchAll(PDO::FETCH_ASSOC);

$totalPayoutsPaidPeriod = 0.0;
foreach ($payoutHistory as $phRow) {
    $totalPayoutsPaidPeriod += (float)$phRow['paid_amount'];
    $tid = (int)$phRow['teacher_id'];
    if (isset($commByTeacher[$tid])) {
        $commByTeacher[$tid]['paid_total'] += (float)$phRow['paid_amount'];
    }
}

$renderRepassesContent = function () use ($pdo, $periodLabel, $period, $year, $startMonth, $endMonth, $closingMonthParam, $commByTeacher, $payoutHistory) {
    $adjLogsByPayout = [];
    $baseAmountByPayout = [];
    if (!empty($payoutHistory)) {
        $pIds = array_map(fn($r) => (int)$r['id'], $payoutHistory);
        $phP = implode(',', array_fill(0, count($pIds), '?'));
        $stAdj = $pdo->prepare("SELECT id, payout_id, old_amount, new_amount, reason FROM teacher_payout_audit_logs WHERE payout_id IN ($phP) ORDER BY id ASC");
        $stAdj->execute($pIds);
        foreach ($stAdj->fetchAll(PDO::FETCH_ASSOC) as $al) {
            $pidKey = (int)$al['payout_id'];
            if (!isset($baseAmountByPayout[$pidKey])) {
                $baseAmountByPayout[$pidKey] = (float)$al['old_amount'];
            }
            $diff = (float)$al['new_amount'] - (float)$al['old_amount'];
            if (abs($diff) >= 0.01) {
                $adjLogsByPayout[$pidKey][] = [
                    'id'     => (int)$al['id'],
                    'kind'   => $diff > 0 ? 'addition' : 'discount',
                    'amount' => abs($diff),
                    'reason' => $al['reason'],
                ];
            }
        }
    }
    ?>
    <div id="repassesMeta" data-period="<?php echo htmlspecialchars((string)$period); ?>" data-year="<?php echo (int)$year; ?>" data-start-month="<?php echo (int)$startMonth; ?>" data-end-month="<?php echo (int)$endMonth; ?>" data-closing-month="<?php echo htmlspecialchars($closingMonthParam); ?>"></div>
    <div class="ux-card" style="padding: 0; overflow: hidden; margin-bottom: 18px;">
        <div style="padding:14px 18px; border-bottom:1px solid #e2e8f0; background:#f8fafc; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h4 style="margin:0; color:#0f172a;">Comissões Apuradas (<?php echo htmlspecialchars($periodLabel); ?>)</h4>
                <small style="color:#64748b;">Calculado sobre mensalidades pagas no período selecionado.</small>
            </div>
            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <div class="fin-month-nav" style="display:inline-flex; align-items:center; gap:6px; background:#fff; border:1px solid #cbd5e1; padding:4px 8px; border-radius:8px;">
                    <button type="button" onclick="loadRepassesMonth(-1)" title="Mês anterior" style="background:#f1f5f9; border:none; width:28px; height:28px; border-radius:6px; cursor:pointer; color:#334155; display:inline-flex; align-items:center; justify-content:center;">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <span style="font-size:0.84rem; font-weight:700; color:#0f172a; min-width:130px; text-align:center;">
                        <?php echo htmlspecialchars($periodLabel); ?>
                    </span>
                    <button type="button" onclick="loadRepassesMonth(1)" title="Próximo mês" style="background:#f1f5f9; border:none; width:28px; height:28px; border-radius:6px; cursor:pointer; color:#334155; display:inline-flex; align-items:center; justify-content:center;">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                    <button type="button" onclick="loadRepassesAll()" title="Ver Ano Todo" style="background:<?php echo ($period === 'ALL') ? '#2563eb' : '#f1f5f9'; ?>; color:<?php echo ($period === 'ALL') ? '#fff' : '#334155'; ?>; border:none; padding:5px 9px; border-radius:6px; font-size:0.76rem; font-weight:600; cursor:pointer;">
                        Ano Todo
                    </button>
                </div>
                <button type="button" class="btn-bulk" style="background:#16a34a; color:#fff; border:none; padding:8px 14px; border-radius:8px; font-size:0.84rem; font-weight:600; cursor:pointer;" onclick="openManualPayoutModal()">
                    <i class="fas fa-plus"></i> Registrar Repasse Manual (Pix / Dinheiro)
                </button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="fin-table">
                <thead>
                    <tr><th>Profissional</th><th>Cursos</th><th>Arrecadado</th><th>Comissão Bruta</th><th>Já Pago</th><th>Saldo a Repassar</th><th>Ação</th></tr>
                </thead>
                <tbody>
                    <?php if(!empty($commByTeacher)): ?>
                        <?php foreach($commByTeacher as $ctRow): ?>
                        <?php $remaining = max(0, $ctRow['commission_total'] - $ctRow['paid_total']); ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($ctRow['name']); ?></strong></td>
                            <td><small><?php echo htmlspecialchars(implode(', ', $ctRow['courses'])); ?></small></td>
                            <td>R$ <?php echo number_format($ctRow['total_collected'], 2, ',', '.'); ?></td>
                            <td><strong>R$ <?php echo number_format($ctRow['commission_total'], 2, ',', '.'); ?></strong></td>
                            <td style="color:#15803d;">R$ <?php echo number_format($ctRow['paid_total'], 2, ',', '.'); ?></td>
                            <td style="color:<?php echo $remaining > 0.01 ? '#b45309' : '#15803d'; ?>; font-weight:700;">
                                <?php echo $remaining > 0.01 ? 'R$ ' . number_format($remaining, 2, ',', '.') : 'Quitado ✓'; ?>
                            </td>
                            <td>
                                <?php if ($remaining > 0.01): ?>
                                    <button type="button" class="btn-bulk" style="background:#16a34a; color:#fff; border:none; padding:6px 12px; border-radius:6px; font-size:0.8rem; cursor:pointer;"
                                        onclick="openPayoutModal(<?php echo (int)$ctRow['teacher_id']; ?>, '<?php echo htmlspecialchars($ctRow['name'], ENT_QUOTES); ?>', <?php echo number_format($ctRow['commission_total'], 2, '.', ''); ?>, <?php echo number_format($remaining, 2, '.', ''); ?>, '<?php echo htmlspecialchars($ctRow['pix_key'], ENT_QUOTES); ?>')">
                                        <i class="fas fa-hand-holding-usd"></i> Pagar Repasse
                                    </button>
                                <?php else: ?>
                                    <span class="status-pill st-paid">Pago</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="7" style="text-align:center; padding: 30px; color:#64748b;">
                            Sem comissões apuradas para <strong><?php echo htmlspecialchars($periodLabel); ?></strong>.<br>
                            <small>Use as setas acima para navegar entre os meses, selecione <strong>Ano Todo</strong>, ou clique em <strong>Registrar Repasse Manual</strong>.</small>
                        </td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="ux-card" style="padding: 0; overflow: hidden;">
        <div style="padding:14px 18px; border-bottom:1px solid #e2e8f0; background:#f8fafc;">
            <h4 style="margin:0; color:#0f172a;">Histórico de Repasses Pagos (Pix e Dinheiro)</h4>
        </div>
        <div class="table-responsive">
            <table class="fin-table">
                <thead>
                    <tr><th>Data</th><th>Profissional</th><th>Competência</th><th>Meio</th><th>Valor Pago</th><th>Ações / Recibo</th></tr>
                </thead>
                <tbody>
                    <?php if (!empty($payoutHistory)): ?>
                        <?php foreach ($payoutHistory as $phRow): ?>
                            <tr>
                                <td>
                                    <?php echo date('d/m/Y H:i', strtotime($phRow['paid_at'])); ?>
                                    <?php if (!empty($phRow['paidByFirst'])): ?>
                                        <div style="font-size:0.72rem; color:#64748b;">por <?php echo htmlspecialchars($phRow['paidByFirst']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?php echo htmlspecialchars($phRow['firstName'] . ' ' . $phRow['lastName']); ?></strong></td>
                                <td><?php echo htmlspecialchars($phRow['reference_month']); ?></td>
                                <td><?php echo sge_render_payment_tag($phRow['payment_method'], 'Pago'); ?></td>
                                <td>
                                    <strong style="color:#15803d;">R$ <?php echo number_format((float)$phRow['paid_amount'], 2, ',', '.'); ?></strong>
                                    <?php if (!empty($phRow['updated_at'])): ?>
                                        <div style="font-size:0.72rem; color:#b45309; margin-top:2px;" title="Motivo: <?php echo htmlspecialchars($phRow['edit_reason'] ?? ''); ?>">
                                            <i class="fas fa-history"></i> Editado <?php echo date('d/m H:i', strtotime($phRow['updated_at'])); ?> por <?php echo htmlspecialchars($phRow['updatedByFirst'] ?? 'Admin'); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <?php $baseVal = $baseAmountByPayout[(int)$phRow['id']] ?? (float)$phRow['paid_amount']; ?>
                                    <button type="button" class="btn-icon" title="Corrigir repasse / extrato do recibo" style="margin-right:4px; color:#2563eb;"
                                        data-adj-logs="<?php echo htmlspecialchars(json_encode($adjLogsByPayout[(int)$phRow['id']] ?? []), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-base-amt="<?php echo number_format($baseVal, 2, ',', ''); ?>"
                                        data-paid-at="<?php echo date('Y-m-d\TH:i', strtotime($phRow['paid_at'])); ?>"
                                        data-receipt-code="<?php echo htmlspecialchars($phRow['receipt_code'] ?: ('#' . $phRow['id']), ENT_QUOTES); ?>"
                                        onclick="openEditPayoutModal(this, <?php echo (int)$phRow['id']; ?>, '<?php echo htmlspecialchars(str_replace(["\r", "\n"], ' ', trim($phRow['firstName'] . ' ' . $phRow['lastName'])), ENT_QUOTES); ?>', '<?php echo htmlspecialchars($phRow['reference_month'], ENT_QUOTES); ?>', '<?php echo number_format((float)$phRow['paid_amount'], 2, ',', ''); ?>', '<?php echo htmlspecialchars($phRow['payment_method'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars(str_replace(["\r", "\n"], ' ', (string)($phRow['pix_key_used'] ?? '')), ENT_QUOTES); ?>', '<?php echo htmlspecialchars(str_replace(["\r", "\n"], ' ', (string)($phRow['notes'] ?? '')), ENT_QUOTES); ?>')">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <a href="teacher_payout_receipt.php?id=<?php echo (int)$phRow['id']; ?>" target="_blank" class="badge-course" style="text-decoration:none;">
                                        <i class="fas fa-print"></i> <?php echo htmlspecialchars($phRow['receipt_code'] ?: ('#' . $phRow['id'])); ?>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="6" style="text-align:center; padding:30px; color:#999;">Nenhum repasse pago registrado neste período.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
};

if ($isAjaxRepasses) {
    $renderRepassesContent();
    exit;
}

// 4. DESPESAS DO PERÍODO (com geração automática das despesas fixas mensais)
sge_generate_recurring_expenses_for_month($pdo, date('Y-m'), $currentUserId);
if ($startMonth === $endMonth && $closingMonthParam !== date('Y-m')) {
    sge_generate_recurring_expenses_for_month($pdo, $closingMonthParam, $currentUserId);
}
$recurringExpenses = $pdo->query("SELECT * FROM recurring_expenses ORDER BY active DESC, due_day ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);

$stExpList = $pdo->prepare("
    SELECT fe.*, uc.firstName AS createdByFirst
    FROM financial_expenses fe
    LEFT JOIN users uc ON uc.id = fe.created_by
    WHERE (fe.due_date BETWEEN :s AND :e OR DATE(fe.paid_at) BETWEEN :s2 AND :e2)
    ORDER BY FIELD(fe.status, 'Pendente', 'Pago', 'Cancelado'), fe.due_date ASC
");
$stExpList->execute([':s' => $rangeStartDate, ':e' => $rangeEndDate, ':s2' => $rangeStartDate, ':e2' => $rangeEndDate]);
$expensesList = $stExpList->fetchAll(PDO::FETCH_ASSOC);

$totalExpensesPaid = 0.0;
$totalExpensesOpen = 0.0;
foreach ($expensesList as $exp) {
    if ($exp['status'] === 'Pago') $totalExpensesPaid += (float)$exp['amount'];
    elseif ($exp['status'] === 'Pendente') $totalExpensesOpen += (float)$exp['amount'];
}

// 5. CAIXA FÍSICO E MOVIMENTAÇÕES
$cashSummary = sge_get_physical_cash_summary($pdo, $rangeStartDate, $rangeEndDate);
$stMovList = $pdo->prepare("
    SELECT cm.*, u.firstName AS userFirst
    FROM cash_movements cm
    LEFT JOIN users u ON u.id = cm.created_by
    WHERE DATE(cm.movement_date) BETWEEN :s AND :e
    ORDER BY cm.movement_date DESC
");
$stMovList->execute([':s' => $rangeStartDate, ':e' => $rangeEndDate]);
$cashMovements = $stMovList->fetchAll(PDO::FETCH_ASSOC);

// 5b. PATRIMÔNIO & DEPRECIAÇÃO
$patrimonyAssets = $pdo->query("SELECT * FROM patrimony_assets ORDER BY FIELD(condition_status, 'Em uso', 'Em manutenção', 'Baixado'), acquisition_date DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$patTotalAcq = 0.0; $patTotalAccDep = 0.0; $patTotalBook = 0.0; $patMonthlyDep = 0.0;
foreach ($patrimonyAssets as &$pa) {
    $pa['dep'] = sge_calculate_asset_depreciation($pa);
    if ($pa['condition_status'] !== 'Baixado') {
        $patTotalAcq += (float)$pa['acquisition_value'];
        $patTotalAccDep += $pa['dep']['accumulated_depreciation'];
        $patTotalBook += $pa['dep']['current_book_value'];
        $patMonthlyDep += $pa['dep']['monthly_depreciation'];
    }
}
unset($pa);

// 6. TOTAIS GERAIS, BOLSAS E QUEBRA POR MEIO DE PAGAMENTO
$totalExpected = 0.0; $totalPaid = 0.0; $totalLate = 0.0;
$totalDiscountImpact = 0.0; $scholarshipStudents = [];
$paidByMethod = ['dinheiro' => 0.0, 'pix_manual' => 0.0, 'mercadopago' => 0.0, 'cartao' => 0.0, 'isencao' => 0.0, 'inter' => 0.0, 'legado' => 0.0];
$chartCourses = [];

foreach ($payments as $p) {
    $amt = (float)$p['amount'];
    $totalExpected += $amt;

    $discInfo = sge_compute_discount_info($amt, (float)($p['standard_fee'] ?? 0), isset($p['customMonthlyFee']) ? (float)$p['customMonthlyFee'] : null, (float)($p['scholarshipPercentage'] ?? 0));
    if ($discInfo['has_discount']) {
        $totalDiscountImpact += $discInfo['discount_amount'];
        $scholarshipStudents[(int)$p['studentId']] = true;
    }

    if ($p['status'] === 'Pago') {
        $totalPaid += $amt;
        $cName = $p['courseName'];
        $chartCourses[$cName] = ($chartCourses[$cName] ?? 0) + $amt;
        $mKey = sge_normalize_payment_method($p['method'] ?? null, $p['status']);
        if (!isset($paidByMethod[$mKey])) $paidByMethod[$mKey] = 0.0;
        $paidByMethod[$mKey] += $amt;
    }
    if ($p['status'] === 'Atrasado' || ($p['status'] === 'Pendente' && $p['dueDate'] < date('Y-m-d'))) {
        $totalLate += $amt;
    }
}

$totalCommissions = 0.0;
foreach ($commissions as $c) $totalCommissions += (float)$c['commission_value'];
$delinquencyRate = ($totalExpected > 0) ? ($totalLate / $totalExpected) * 100 : 0;
$netCashFlow = $totalPaid - $totalExpensesPaid - $totalPayoutsPaidPeriod;

$labelsCourses = array_keys($chartCourses);
$dataCourses = array_values($chartCourses);

$renderDespesasContent = function () use ($pdo, $totalExpensesOpen, $totalExpensesPaid, $recurringExpenses, $expensesList) {
    ?>
    <div class="ux-card" style="padding: 18px; margin-bottom: 16px;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:14px;">
            <div>
                <h4 style="margin:0; color:#0f172a;"><i class="fas fa-plus-circle" style="color:#2563eb;"></i> Lançar Despesa / Compra de Insumos</h4>
                <small style="color:#64748b;">Em aberto no período: <strong>R$ <?php echo number_format($totalExpensesOpen, 2, ',', '.'); ?></strong> · Pagas: <strong>R$ <?php echo number_format($totalExpensesPaid, 2, ',', '.'); ?></strong></small>
            </div>
        </div>
        <form method="POST" data-ajax-fin="1" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:10px; align-items:end;">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_expense">
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Descrição</label>
                <input type="text" name="exp_description" required placeholder="Ex: Papelaria / Energia" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Categoria</label>
                <select name="exp_category" class="fin-input">
                    <?php foreach (sge_get_expense_categories($pdo) as $catKey => $catLabel): ?>
                        <option value="<?php echo htmlspecialchars($catKey); ?>"><?php echo htmlspecialchars($catLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Valor (R$)</label>
                <input type="text" name="exp_amount" required placeholder="0,00" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Vencimento</label>
                <input type="date" name="exp_due_date" value="<?php echo date('Y-m-d'); ?>" required class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Situação</label>
                <select name="exp_status" class="fin-input" onchange="document.getElementById('expMethodWrap').style.display = (this.value === 'Pago') ? 'block' : 'none';">
                    <option value="Pago">Já Pago</option>
                    <option value="Pendente">A Pagar</option>
                </select>
            </div>
            <div id="expMethodWrap">
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Pago com</label>
                <select name="exp_method" class="fin-input">
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                    <option value="pix_manual">Pix</option>
                    <option value="cartao">Cartão</option>
                    <option value="boleto">Boleto</option>
                    <option value="transferencia">Transferência</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn-bulk" style="width:100%; background:#2563eb; color:#fff; border:none; padding:10px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-save"></i> Salvar Despesa
                </button>
            </div>
        </form>
    </div>

    <div class="ux-card" style="padding: 18px; margin-bottom: 16px; border-left: 4px solid #7c3aed;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
            <div>
                <h4 style="margin:0; color:#0f172a;"><i class="fas fa-calendar-check" style="color:#7c3aed;"></i> Despesas Fixas Mensais (Pró-labore, Aluguel, etc.)</h4>
                <small style="color:#64748b;">Contas cadastradas aqui são geradas automaticamente todo mês como "A Pagar". Ao editar o valor, vale de hoje em diante sem alterar o passado.</small>
            </div>
        </div>
        <form method="POST" data-ajax-fin="1" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap:10px; align-items:end; margin-bottom:14px;">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_recurring_expense">
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Descrição Fixa</label>
                <input type="text" name="rec_description" required placeholder="Ex: Pró-labore Direção" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Categoria</label>
                <select name="rec_category" class="fin-input">
                    <?php foreach (sge_get_expense_categories($pdo) as $catKey => $catLabel): ?>
                        <option value="<?php echo htmlspecialchars($catKey); ?>" <?php echo $catKey === 'Pró-labore' ? 'selected' : ''; ?>><?php echo htmlspecialchars($catLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Valor Fixo (R$)</label>
                <input type="text" name="rec_amount" required placeholder="0,00" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Dia Vencimento</label>
                <input type="number" name="rec_due_day" min="1" max="28" value="5" required class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Meio Padrão</label>
                <select name="rec_method" class="fin-input">
                    <option value="pix_manual">Pix</option>
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                    <option value="transferencia">Transferência</option>
                    <option value="boleto">Boleto</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn-bulk" style="width:100%; background:#7c3aed; color:#fff; border:none; padding:10px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-plus"></i> Fixar Mensal
                </button>
            </div>
        </form>

        <?php if (!empty($recurringExpenses)): ?>
        <div style="display:flex; flex-wrap:wrap; gap:8px;">
            <?php foreach ($recurringExpenses as $rec): ?>
                <div style="display:inline-flex; align-items:center; gap:8px; background:<?php echo $rec['active'] ? '#f5f3ff' : '#f1f5f9'; ?>; border:1px solid <?php echo $rec['active'] ? '#ddd6fe' : '#cbd5e1'; ?>; padding:6px 10px; border-radius:8px; font-size:0.82rem; opacity:<?php echo $rec['active'] ? '1' : '0.8'; ?>;">
                    <strong><?php echo htmlspecialchars($rec['description']); ?></strong>
                    <span class="badge-course" style="font-size:0.72rem;"><?php echo htmlspecialchars($rec['category']); ?></span>
                    <span>R$ <?php echo number_format((float)$rec['amount'], 2, ',', '.'); ?> (dia <?php echo (int)$rec['due_day']; ?>)</span>
                    <button type="button" onclick="openEditRecurringModal(<?php echo (int)$rec['id']; ?>, '<?php echo htmlspecialchars($rec['description'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars($rec['category'], ENT_QUOTES); ?>', '<?php echo number_format((float)$rec['amount'], 2, ',', ''); ?>', <?php echo (int)$rec['due_day']; ?>, '<?php echo htmlspecialchars($rec['default_method'], ENT_QUOTES); ?>')" style="border:none; background:transparent; cursor:pointer; color:#2563eb;" title="Editar valor/dados (vale de hoje em diante)">
                        <i class="fas fa-edit"></i>
                    </button>
                    <form method="POST" data-ajax-fin="1" style="display:inline;">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="toggle_recurring_expense">
                        <input type="hidden" name="rec_id" value="<?php echo (int)$rec['id']; ?>">
                        <button type="submit" style="border:none; background:<?php echo $rec['active'] ? '#dcfce7' : '#e2e8f0'; ?>; color:<?php echo $rec['active'] ? '#15803d' : '#475569'; ?>; padding:2px 8px; border-radius:999px; cursor:pointer; font-weight:700; font-size:0.75rem;" title="<?php echo $rec['active'] ? 'Pausar geração automática' : 'Reativar'; ?>">
                            <?php echo $rec['active'] ? 'Ativa' : 'Pausada'; ?>
                        </button>
                    </form>
                    <form method="POST" data-ajax-fin="1" style="display:inline;" onsubmit="return confirm('Remover esta despesa fixa?');">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="delete_recurring_expense">
                        <input type="hidden" name="rec_id" value="<?php echo (int)$rec['id']; ?>">
                        <button type="submit" style="border:none; background:transparent; cursor:pointer; color:#dc2626;" title="Excluir regra fixa"><i class="fas fa-trash-alt"></i></button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="ux-card" style="padding: 0; overflow: hidden;">
        <div class="table-responsive">
            <table class="fin-table">
                <thead>
                    <tr><th>Vencimento</th><th>Descrição</th><th>Categoria</th><th>Valor</th><th>Meio</th><th>Status</th><th width="140">Ações</th></tr>
                </thead>
                <tbody>
                    <?php if (!empty($expensesList)): ?>
                        <?php foreach ($expensesList as $exp): ?>
                            <tr>
                                <td><?php echo date('d/m/Y', strtotime($exp['due_date'])); ?></td>
                                <td><strong><?php echo htmlspecialchars($exp['description']); ?></strong></td>
                                <td><span class="badge-course"><?php echo htmlspecialchars($exp['category']); ?></span></td>
                                <td><strong>R$ <?php echo number_format((float)$exp['amount'], 2, ',', '.'); ?></strong></td>
                                <td><?php echo $exp['status'] === 'Pago' ? sge_render_payment_tag($exp['payment_method'] ?? 'dinheiro', 'Pago') : '—'; ?></td>
                                <td>
                                    <?php $eCls = $exp['status'] === 'Pago' ? 'st-paid' : ($exp['status'] === 'Cancelado' ? 'st-pending' : 'st-late'); ?>
                                    <span class="status-pill <?php echo $eCls; ?>"><?php echo htmlspecialchars($exp['status']); ?></span>
                                </td>
                                <td style="display:flex; gap:6px;">
                                    <?php if ($exp['status'] === 'Pendente'): ?>
                                        <button type="button" class="btn-icon" title="Pagar Despesa" onclick="openPayExpenseModal(<?php echo (int)$exp['id']; ?>, '<?php echo htmlspecialchars($exp['description'], ENT_QUOTES); ?>')"><i class="fas fa-check"></i></button>
                                        <form method="POST" data-ajax-fin="1" style="display:inline;" onsubmit="return confirm('Cancelar esta despesa?');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="cancel_expense">
                                            <input type="hidden" name="expense_id" value="<?php echo (int)$exp['id']; ?>">
                                            <button type="submit" class="btn-icon" style="color:#dc2626;" title="Cancelar"><i class="fas fa-times"></i></button>
                                        </form>
                                    <?php else: ?>
                                        <small class="text-muted"><?php echo !empty($exp['paid_at']) ? date('d/m/Y', strtotime($exp['paid_at'])) : '—'; ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="7" style="text-align:center; padding:30px; color:#999;">Nenhuma despesa lançada neste período.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
};

$renderCaixaContent = function () use ($pdo, $cashSummary, $paidByMethod, $cashMovements) {
    ?>
    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:16px; margin-bottom:16px;">
        <div class="ux-card" style="padding:18px; border-left:4px solid #16a34a;">
            <h4 style="margin:0 0 10px 0; color:#0f172a;"><i class="fas fa-money-bill-wave" style="color:#16a34a;"></i> Caixa Físico (Dinheiro Vivo)</h4>
            <div style="font-size:0.88rem; color:#334155; display:flex; flex-direction:column; gap:6px;">
                <div style="display:flex; justify-content:space-between;"><span>+ Mensalidades em dinheiro (período):</span><strong style="color:#15803d;">R$ <?php echo number_format($cashSummary['period']['in_tuition'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between;"><span>+ Reforços / Transf. recebidas:</span><strong>R$ <?php echo number_format($cashSummary['period']['in_movements'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between;"><span>− Repasses em dinheiro (professores):</span><strong style="color:#dc2626;">R$ <?php echo number_format($cashSummary['period']['out_payouts'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between;"><span>− Despesas em dinheiro (insumos/etc):</span><strong style="color:#dc2626;">R$ <?php echo number_format($cashSummary['period']['out_expenses'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between;"><span>− Transferências / Depósitos:</span><strong style="color:#dc2626;">R$ <?php echo number_format($cashSummary['period']['out_movements'], 2, ',', '.'); ?></strong></div>
                <hr style="border:none; border-top:1px solid #e2e8f0; margin:4px 0;">
                <div style="display:flex; justify-content:space-between; font-size:1rem;"><span><strong>Saldo Atual em Espécie:</strong></span><strong style="color:#0f766e;">R$ <?php echo number_format($cashSummary['current_balance'], 2, ',', '.'); ?></strong></div>
            </div>
        </div>

        <div class="ux-card" style="padding:18px; border-left:4px solid #2563eb;">
            <h4 style="margin:0 0 10px 0; color:#0f172a;"><i class="fas fa-tags" style="color:#2563eb;"></i> Entradas por Meio de Pagamento</h4>
            <div style="display:flex; flex-direction:column; gap:8px; font-size:0.88rem;">
                <div style="display:flex; justify-content:space-between; align-items:center;"><?php echo sge_render_payment_tag('dinheiro', 'Pago'); ?><strong>R$ <?php echo number_format($paidByMethod['dinheiro'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between; align-items:center;"><?php echo sge_render_payment_tag('pix_manual', 'Pago'); ?><strong>R$ <?php echo number_format($paidByMethod['pix_manual'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between; align-items:center;"><?php echo sge_render_payment_tag('mercadopago', 'Pago'); ?><strong>R$ <?php echo number_format($paidByMethod['mercadopago'], 2, ',', '.'); ?></strong></div>
                <div style="display:flex; justify-content:space-between; align-items:center;"><?php echo sge_render_payment_tag('cartao', 'Pago'); ?><strong>R$ <?php echo number_format($paidByMethod['cartao'], 2, ',', '.'); ?></strong></div>
                <?php if ($paidByMethod['inter'] > 0): ?>
                    <div style="display:flex; justify-content:space-between; align-items:center;"><?php echo sge_render_payment_tag('inter', 'Pago'); ?><strong>R$ <?php echo number_format($paidByMethod['inter'], 2, ',', '.'); ?></strong></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="ux-card" style="padding:18px; margin-bottom:16px;">
        <h4 style="margin:0 0 12px 0; color:#0f172a;"><i class="fas fa-exchange-alt" style="color:#0f766e;"></i> Transferência entre Caixas / Movimentação Manual</h4>
        <form method="POST" data-ajax-fin="1" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap:10px; align-items:end;">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_cash_movement">
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Tipo</label>
                <select name="mov_type" class="fin-input" onchange="toggleBoxSelectors(this.value)">
                    <option value="transferencia">Transferência entre Caixas</option>
                    <option value="deposito_banco">Depósito no Banco (Raro)</option>
                    <option value="entrada">Entrada Extra (Bilheteria / Assessoria)</option>
                    <option value="saida">Saída / Retirada Manual</option>
                </select>
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Categoria</label>
                <select name="mov_category" class="fin-input">
                    <?php foreach (sge_get_cash_inflow_categories($pdo) as $inKey => $inLabel): ?>
                        <option value="<?php echo htmlspecialchars($inKey); ?>"><?php echo htmlspecialchars($inLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div id="originBoxWrap">
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Caixa Origem</label>
                <select name="origin_box" class="fin-input">
                    <option value="caixa_fisico">Caixa Físico (Dinheiro)</option>
                    <option value="conta_digital">Conta Digital (Mercado Pago/Banco)</option>
                </select>
            </div>
            <div id="destBoxWrap">
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Caixa Destino</label>
                <select name="destination_box" class="fin-input">
                    <option value="conta_digital">Conta Digital (Mercado Pago/Banco)</option>
                    <option value="caixa_fisico">Caixa Físico (Dinheiro)</option>
                </select>
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Valor (R$)</label>
                <input type="text" name="mov_amount" required placeholder="0,00" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Data</label>
                <input type="date" name="mov_date" value="<?php echo date('Y-m-d'); ?>" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Motivo / Descrição</label>
                <input type="text" name="mov_description" required placeholder="Ex: Depósito / Troco" class="fin-input">
            </div>
            <div>
                <button type="submit" class="btn-bulk" style="width:100%; background:#0f766e; color:#fff; border:none; padding:10px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-check"></i> Registrar
                </button>
            </div>
        </form>
    </div>

    <div class="ux-card" style="padding:0; overflow:hidden;">
        <div class="table-responsive">
            <table class="fin-table">
                <thead>
                    <tr><th>Data</th><th>Tipo / Categoria</th><th>Origem → Destino</th><th>Descrição</th><th>Valor</th><th>Registrado por</th></tr>
                </thead>
                <tbody>
                    <?php if (!empty($cashMovements)): ?>
                        <?php foreach ($cashMovements as $cm): ?>
                            <tr>
                                <td><?php echo date('d/m/Y H:i', strtotime($cm['movement_date'])); ?></td>
                                <td>
                                    <span class="badge-course"><?php echo htmlspecialchars(strtoupper(str_replace('_', ' ', $cm['type']))); ?></span>
                                    <?php if (!empty($cm['category'])): ?>
                                        <div style="font-size:0.75rem; color:#475569; margin-top:2px;"><?php echo htmlspecialchars($cm['category']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($cm['origin_box']); ?><?php echo $cm['destination_box'] ? ' → ' . htmlspecialchars($cm['destination_box']) : ''; ?></td>
                                <td><?php echo htmlspecialchars($cm['description']); ?></td>
                                <td><strong>R$ <?php echo number_format((float)$cm['amount'], 2, ',', '.'); ?></strong></td>
                                <td><?php echo htmlspecialchars($cm['userFirst'] ?? 'Sistema'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="6" style="text-align:center; padding:30px; color:#999;">Nenhuma movimentação/transferência registrada neste período.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
};

$renderPatrimonioContent = function () use ($patrimonyAssets, $patTotalAcq, $patTotalAccDep, $patTotalBook, $patMonthlyDep) {
    ?>
    <div class="kpi-row" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); margin-bottom:16px;">
        <div class="kpi-card-fin blue">
            <label>Valor de Aquisição (Ativos)</label>
            <h3>R$ <?php echo number_format($patTotalAcq, 2, ',', '.'); ?></h3>
            <small><?php echo count($patrimonyAssets); ?> bem(ns) cadastrado(s)</small>
        </div>
        <div class="kpi-card-fin orange">
            <label>Depreciação Acumulada</label>
            <h3 style="color:#b45309;">R$ <?php echo number_format($patTotalAccDep, 2, ',', '.'); ?></h3>
            <small>Desgaste contábil acumulado</small>
        </div>
        <div class="kpi-card-fin green">
            <label>Valor Contábil Atual</label>
            <h3 style="color:#15803d;">R$ <?php echo number_format($patTotalBook, 2, ',', '.'); ?></h3>
            <small>Patrimônio líquido dos bens</small>
        </div>
        <div class="kpi-card-fin red">
            <label>Depreciação Mensal</label>
            <h3>R$ <?php echo number_format($patMonthlyDep, 2, ',', '.'); ?></h3>
            <small>Método linear (padrão CPC 27 / RFB)</small>
        </div>
    </div>

    <div class="ux-card" style="padding:18px; margin-bottom:16px; border-left:4px solid #2563eb;">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
            <div>
                <h4 style="margin:0; color:#0f172a;"><i class="fas fa-plus-circle" style="color:#2563eb;"></i> Cadastrar Bem / Equipamento no Patrimônio</h4>
                <small style="color:#64748b;">A depreciação é calculada automaticamente: <code>(Valor Compra − Valor Residual) ÷ Vida Útil (meses)</code>.</small>
            </div>
        </div>
        <form method="POST" data-ajax-fin="1" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(155px, 1fr)); gap:10px; align-items:end;">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_patrimony_asset">
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Tombo / Código</label>
                <input type="text" name="pat_code" placeholder="Ex: CCRN-001" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Equipamento / Bem *</label>
                <input type="text" name="pat_name" required placeholder="Ex: Caixa JBL / Violão" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Categoria</label>
                <select name="pat_category" class="fin-input" onchange="suggestAssetUsefulLife(this.value)">
                    <option value="Instrumentos Musicais">Instrumentos Musicais (10 anos)</option>
                    <option value="Áudio & Som">Áudio & Caixas de Som (10 anos)</option>
                    <option value="Microfones & Cabos">Microfones & Acessórios (5 anos)</option>
                    <option value="Informática / Eletrônicos">Informática / Eletrônicos (5 anos)</option>
                    <option value="Móveis & Estrutura">Móveis & Estrutura (10 anos)</option>
                    <option value="Figurino & Cenário">Figurino & Cenário (5 anos)</option>
                </select>
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Data Aquisição *</label>
                <input type="date" name="pat_acq_date" value="<?php echo date('Y-m-d'); ?>" required class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Valor Compra (R$) *</label>
                <input type="text" name="pat_acq_value" required placeholder="0,00" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Valor Residual (R$)</label>
                <input type="text" name="pat_res_value" value="0,00" class="fin-input" title="Valor estimado ao final da vida útil">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Vida Útil (meses)</label>
                <input type="number" name="pat_life_months" id="patLifeMonthsInput" min="1" max="600" value="120" required class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Localização / Sala</label>
                <input type="text" name="pat_location" placeholder="Ex: Sala 1 / Auditório" class="fin-input">
            </div>
            <div>
                <label style="font-size:0.78rem; font-weight:600; color:#475569;">Nº Série (opcional)</label>
                <input type="text" name="pat_serial" placeholder="S/N" class="fin-input">
            </div>
            <div>
                <button type="submit" class="btn-bulk" style="width:100%; background:#2563eb; color:#fff; border:none; padding:10px 14px; border-radius:8px; font-weight:600; cursor:pointer;">
                    <i class="fas fa-save"></i> Cadastrar Bem
                </button>
            </div>
        </form>
    </div>

    <div class="ux-card" style="padding:0; overflow:hidden;">
        <div class="table-responsive">
            <table class="fin-table">
                <thead>
                    <tr>
                        <th>Tombo / Bem</th>
                        <th>Categoria / Local</th>
                        <th>Aquisição</th>
                        <th>Depreciação / Mês</th>
                        <th>Acumulada (% Vida)</th>
                        <th>Valor Atual</th>
                        <th style="min-width:165px;">Estado</th>
                        <th width="70">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($patrimonyAssets)): ?>
                        <?php foreach ($patrimonyAssets as $pa):
                            $d = $pa['dep'];
                            $st = trim((string)$pa['condition_status']) !== '' ? $pa['condition_status'] : 'Em uso';
                            $rowBg = $st === 'Em manutenção' ? '#fffbeb' : ($st === 'Baixado' ? '#fef2f2' : 'transparent');
                            $badgeStyle = $st === 'Em uso'
                                ? 'background:#dcfce7; color:#15803d; border:1px solid #bbf7d0;'
                                : ($st === 'Em manutenção'
                                    ? 'background:#fef3c7; color:#b45309; border:1px solid #fde68a;'
                                    : 'background:#fee2e2; color:#b91c1c; border:1px solid #fecaca;');
                            $badgeIcon = $st === 'Em uso' ? 'fa-check-circle' : ($st === 'Em manutenção' ? 'fa-tools' : 'fa-ban');
                        ?>
                            <tr style="background:<?php echo $rowBg; ?>; <?php echo $st === 'Baixado' ? 'opacity:0.78;' : ''; ?>">
                                <td>
                                    <?php if (!empty($pa['patrimony_code'])): ?>
                                        <span class="badge-course" style="font-family:monospace;"><?php echo htmlspecialchars($pa['patrimony_code']); ?></span>
                                    <?php endif; ?>
                                    <strong><?php echo htmlspecialchars($pa['name']); ?></strong>
                                    <?php if (!empty($pa['serial_number'])): ?>
                                        <div style="font-size:0.74rem; color:#64748b;">S/N: <?php echo htmlspecialchars($pa['serial_number']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge-course"><?php echo htmlspecialchars($pa['category']); ?></span>
                                    <?php if (!empty($pa['location'])): ?>
                                        <div style="font-size:0.75rem; color:#64748b; margin-top:2px;"><i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($pa['location']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong>R$ <?php echo number_format((float)$pa['acquisition_value'], 2, ',', '.'); ?></strong>
                                    <div style="font-size:0.75rem; color:#64748b;"><?php echo date('d/m/Y', strtotime($pa['acquisition_date'])); ?> · <?php echo (int)$pa['useful_life_months']; ?>m</div>
                                </td>
                                <td style="color:#b45309; font-weight:600;">R$ <?php echo number_format($d['monthly_depreciation'], 2, ',', '.'); ?></td>
                                <td>
                                    <div>R$ <?php echo number_format($d['accumulated_depreciation'], 2, ',', '.'); ?> <small>(<?php echo number_format($d['depreciated_pct'], 0); ?>%)</small></div>
                                    <div style="height:5px; width:100px; background:#e2e8f0; border-radius:999px; overflow:hidden; margin-top:4px;">
                                        <div style="height:100%; width:<?php echo min(100, round($d['depreciated_pct'])); ?>%; background:#f59e0b;"></div>
                                    </div>
                                </td>
                                <td style="color:#15803d; font-weight:700;">R$ <?php echo number_format($d['current_book_value'], 2, ',', '.'); ?></td>
                                <td style="min-width:165px;">
                                    <div style="display:flex; flex-direction:column; gap:5px; align-items:flex-start;">
                                        <span style="display:inline-flex; align-items:center; gap:5px; padding:3px 9px; border-radius:999px; font-size:0.74rem; font-weight:700; <?php echo $badgeStyle; ?>">
                                            <i class="fas <?php echo $badgeIcon; ?>"></i> <?php echo htmlspecialchars($st); ?>
                                        </span>
                                        <form method="POST" data-ajax-fin="1" style="width:100%;">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="action" value="update_patrimony_status">
                                            <input type="hidden" name="pat_id" value="<?php echo (int)$pa['id']; ?>">
                                            <select name="pat_new_status" onchange="submitFinAjaxForm(this.form)" class="fin-input" style="padding:5px 8px; font-size:0.8rem; min-width:145px;">
                                                <option value="Em uso" <?php echo $st === 'Em uso' ? 'selected' : ''; ?>>Em uso</option>
                                                <option value="Em manutenção" <?php echo $st === 'Em manutenção' ? 'selected' : ''; ?>>Em manutenção</option>
                                                <option value="Baixado" <?php echo $st === 'Baixado' ? 'selected' : ''; ?>>Baixado</option>
                                            </select>
                                        </form>
                                    </div>
                                </td>
                                <td>
                                    <form method="POST" data-ajax-fin="1" style="display:inline;" onsubmit="return confirm('Excluir este bem do patrimônio?');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="action" value="delete_patrimony_asset">
                                        <input type="hidden" name="pat_id" value="<?php echo (int)$pa['id']; ?>">
                                        <button type="submit" class="btn-icon" style="color:#dc2626;" title="Excluir"><i class="fas fa-trash-alt"></i></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="8" style="text-align:center; padding:30px; color:#999;">Nenhum equipamento ou bem cadastrado no patrimônio ainda.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
};

if ($isAjaxPost) {
    ob_start();
    if ($activeTab === 'recebiveis') $renderRecebiveisContent();
    elseif ($activeTab === 'despesas') $renderDespesasContent();
    elseif ($activeTab === 'caixa') $renderCaixaContent();
    elseif ($activeTab === 'repasses') $renderRepassesContent();
    elseif ($activeTab === 'patrimonio') $renderPatrimonioContent();
    $tabHtml = ob_get_clean();
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'ok'      => ($msgType ?? 'success') !== 'danger',
        'msgType' => $msgType ?? 'success',
        'message' => $msgContent ?? 'Operação concluída.',
        'tab'     => $activeTab,
        'html'    => $tabHtml,
    ]);
    exit;
}
?>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<div class="content-wrapper">
    <div style="max-width: 1240px; margin: 0 auto;">

        <div class="financial-header profile-header">
            <div class="page-title">
                <h2>Gestão Financeira</h2>
                <p>Receitas, bolsas, caixa físico, despesas, repasses e fechamento mensal</p>
            </div>
            <div class="header-actions" style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="financial_closing.php?month=<?php echo urlencode($closingMonthParam); ?>" class="btn-bulk" style="background:#0f172a; color:#fff; text-decoration:none; padding:9px 15px; border-radius:8px; font-size:0.86rem; font-weight:600; display:inline-flex; align-items:center; gap:7px;">
                    <i class="fas fa-file-invoice-dollar"></i> Fechamento Mensal (Contador)
                </a>
                <a href="index.php" class="btn-back"><i class="fas fa-arrow-left"></i> Voltar</a>
            </div>
        </div>

        <?php if (!empty($prevOpenSummary['qty']) && (int)$prevOpenSummary['qty'] > 0): ?>
        <div class="ux-card" style="padding: 14px 18px; margin-bottom: 16px; border-left: 4px solid #dc2626; background: #fef2f2; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
            <div style="color: #991b1b; font-size: 0.92rem;">
                <i class="fas fa-exclamation-triangle"></i>
                <strong>Atenção:</strong> Existem <strong><?php echo (int)$prevOpenSummary['qty']; ?></strong> cobrança(s) em aberto de anos anteriores somando <strong style="font-variant-numeric: tabular-nums;">R$ <?php echo number_format((float)$prevOpenSummary['total'], 2, ',', '.'); ?></strong>.
            </div>
            <?php if ($scope !== 'open_all'): ?>
                <a href="financial.php?scope=open_all" class="btn-bulk" style="background: #dc2626; color: #fff; text-decoration: none; padding: 7px 14px; border-radius: 6px; font-size: 0.85rem; font-weight: 600;">
                    <i class="fas fa-search-dollar"></i> Ver Todas em Aberto
                </a>
            <?php else: ?>
                <a href="financial.php" class="btn-bulk" style="background: #475569; color: #fff; text-decoration: none; padding: 7px 14px; border-radius: 6px; font-size: 0.85rem; font-weight: 600;">
                    <i class="fas fa-calendar"></i> Voltar à Visão por Período
                </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="ux-card filter-card">
            <form method="GET" class="filter-bar" style="flex-wrap: wrap;">
                <input type="hidden" name="tab" id="filterTabInput" value="<?php echo htmlspecialchars($activeTab); ?>">
                <div class="filter-group">
                    <i class="fas fa-layer-group"></i>
                    <select name="scope" class="clean-select" onchange="this.form.submit()">
                        <option value="period" <?php echo ($scope === 'period') ? 'selected' : ''; ?>>Por Período</option>
                        <option value="open_all" <?php echo ($scope === 'open_all') ? 'selected' : ''; ?>>Em Aberto (Todos os Anos)</option>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="far fa-calendar-alt"></i>
                    <select name="period" class="clean-select" onchange="this.form.submit()" <?php echo ($scope === 'open_all') ? 'disabled' : ''; ?>>
                        <optgroup label="Visão Macro">
                            <option value="ALL" <?php echo ($period == 'ALL') ? 'selected' : ''; ?>>Ano Todo</option>
                            <option value="S1" <?php echo ($period == 'S1') ? 'selected' : ''; ?>>1º Semestre</option>
                            <option value="S2" <?php echo ($period == 'S2') ? 'selected' : ''; ?>>2º Semestre</option>
                        </optgroup>
                        <optgroup label="Trimestres">
                            <option value="Q1" <?php echo ($period == 'Q1') ? 'selected' : ''; ?>>1º Trimestre</option>
                            <option value="Q2" <?php echo ($period == 'Q2') ? 'selected' : ''; ?>>2º Trimestre</option>
                            <option value="Q3" <?php echo ($period == 'Q3') ? 'selected' : ''; ?>>3º Trimestre</option>
                            <option value="Q4" <?php echo ($period == 'Q4') ? 'selected' : ''; ?>>4º Trimestre</option>
                        </optgroup>
                        <optgroup label="Mensal">
                            <?php foreach($mesesPT as $num => $name){ $sel = ($period == $num) ? 'selected' : ''; echo "<option value='$num' $sel>$name</option>"; } ?>
                        </optgroup>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-history"></i>
                    <select name="year" class="clean-select" onchange="this.form.submit()" <?php echo ($scope === 'open_all') ? 'disabled' : ''; ?>>
                        <?php for($y=2024; $y<=2030; $y++){ $sel = ($y == $year) ? 'selected' : ''; echo "<option value='$y' $sel>$y</option>"; } ?>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-filter"></i>
                    <select name="status" class="clean-select" onchange="this.form.submit()">
                        <option value="ALL" <?php echo ($statusFilter === 'ALL') ? 'selected' : ''; ?>>Todos Status</option>
                        <option value="OPEN" <?php echo ($statusFilter === 'OPEN') ? 'selected' : ''; ?>>Em Aberto</option>
                        <option value="LATE" <?php echo ($statusFilter === 'LATE') ? 'selected' : ''; ?>>Atrasados</option>
                        <option value="PAID" <?php echo ($statusFilter === 'PAID') ? 'selected' : ''; ?>>Pagos</option>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-wallet"></i>
                    <select name="method" class="clean-select" onchange="this.form.submit()">
                        <option value="ALL" <?php echo ($methodFilter === 'ALL') ? 'selected' : ''; ?>>Todos Meios</option>
                        <option value="dinheiro" <?php echo ($methodFilter === 'dinheiro') ? 'selected' : ''; ?>>Dinheiro</option>
                        <option value="pix_manual" <?php echo ($methodFilter === 'pix_manual') ? 'selected' : ''; ?>>Pix</option>
                        <option value="mercadopago" <?php echo ($methodFilter === 'mercadopago') ? 'selected' : ''; ?>>Mercado Pago</option>
                        <option value="cartao" <?php echo ($methodFilter === 'cartao') ? 'selected' : ''; ?>>Cartão</option>
                        <option value="isencao" <?php echo ($methodFilter === 'isencao') ? 'selected' : ''; ?>>Isenção</option>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-award"></i>
                    <select name="scholarship" class="clean-select" onchange="this.form.submit()">
                        <option value="ALL" <?php echo ($scholarshipFilter === 'ALL') ? 'selected' : ''; ?>>Todas Matrículas</option>
                        <option value="ONLY_DISCOUNT" <?php echo ($scholarshipFilter === 'ONLY_DISCOUNT') ? 'selected' : ''; ?>>Com Bolsa/Desconto</option>
                        <option value="EXEMPT" <?php echo ($scholarshipFilter === 'EXEMPT') ? 'selected' : ''; ?>>Isentos (100%)</option>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-search"></i>
                    <input type="text" name="q" value="<?php echo htmlspecialchars($searchStudent); ?>" placeholder="Buscar aluno..." class="clean-select" style="min-width:130px;" onchange="this.form.submit()">
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group">
                    <i class="fas fa-book"></i>
                    <select name="courseId" class="clean-select" onchange="this.form.submit()">
                        <option value="0">Todos os Cursos</option>
                        <?php
                        $courses = $pdo->query("SELECT id, name FROM courses ORDER BY name ASC")->fetchAll();
                        foreach($courses as $c){ $sel = ($courseFilter == $c['id']) ? 'selected' : ''; echo "<option value='{$c['id']}' $sel>" . htmlspecialchars($c['name']) . "</option>"; }
                        ?>
                    </select>
                </div>

                <div class="filter-separator"></div>

                <div class="filter-group" style="flex-grow: 1;">
                    <i class="fas fa-user-tie"></i>
                    <select name="teacherId" class="clean-select" style="width: 100%;" onchange="this.form.submit()">
                        <option value="0">Todos os Profissionais</option>
                        <?php
                        $professionals = $pdo->query("SELECT DISTINCT u.id, u.firstName, u.lastName, u.role FROM users u JOIN course_teachers ct ON u.id = ct.teacherId ORDER BY u.firstName ASC")->fetchAll();
                        foreach($professionals as $prof){
                            $sel = ($teacherFilter == $prof['id']) ? 'selected' : '';
                            $roleLabel = ($prof['role'] !== 'teacher') ? " (".ucfirst($prof['role']).")" : "";
                            echo "<option value='{$prof['id']}' $sel>" . htmlspecialchars($prof['firstName'] . ' ' . $prof['lastName'] . $roleLabel) . "</option>";
                        }
                        ?>
                    </select>
                </div>
            </form>
        </div>

        <div class="kpi-row" style="grid-template-columns: repeat(auto-fit, minmax(185px, 1fr));">
            <div class="kpi-card-fin blue">
                <label>Previsto no Período</label>
                <h3>R$ <?php echo number_format($totalExpected, 2, ',', '.'); ?></h3>
                <small style="color:#6d28d9; font-weight:600;">
                    <i class="fas fa-award"></i> <?php echo count($scholarshipStudents); ?> bolsista(s) · R$ <?php echo number_format($totalDiscountImpact, 2, ',', '.'); ?> abatidos
                </small>
            </div>
            <div class="kpi-card-fin green">
                <label>Arrecadado</label>
                <h3>R$ <?php echo number_format($totalPaid, 2, ',', '.'); ?></h3>
                <small style="color:#15803d;">Dinheiro: R$ <?php echo number_format($paidByMethod['dinheiro'], 2, ',', '.'); ?> · Digital: R$ <?php echo number_format($totalPaid - $paidByMethod['dinheiro'], 2, ',', '.'); ?></small>
            </div>
            <div class="kpi-card-fin red">
                <label>Inadimplência</label>
                <h3 style="color: #e74c3c;">R$ <?php echo number_format($totalLate, 2, ',', '.'); ?></h3>
                <small style="color: #e74c3c;"><?php echo number_format($delinquencyRate, 1); ?>% do período</small>
            </div>
            <div class="kpi-card-fin orange">
                <label>Caixa Físico (Espécie)</label>
                <h3 style="color: <?php echo $cashSummary['current_balance'] >= 0 ? '#0f766e' : '#dc2626'; ?>;">R$ <?php echo number_format($cashSummary['current_balance'], 2, ',', '.'); ?></h3>
                <small>Saldo atual em dinheiro vivo</small>
            </div>
            <div class="kpi-card-fin" style="border-left-color: <?php echo $netCashFlow >= 0 ? '#2563eb' : '#dc2626'; ?>;">
                <label>Saldo Líquido (Período)</label>
                <h3 style="color: <?php echo $netCashFlow >= 0 ? '#1e40af' : '#dc2626'; ?>;">R$ <?php echo number_format($netCashFlow, 2, ',', '.'); ?></h3>
                <small>Entradas − Despesas − Repasses pagos</small>
            </div>
        </div>

        <div class="charts-row">
            <div class="ux-card" style="padding: 20px;">
                <h4 style="margin-top:0; color:#555;">Análise Financeira (<?php echo htmlspecialchars($periodLabel); ?>)</h4>
                <div style="height: 250px;"><canvas id="chartEvolucao"></canvas></div>
            </div>
            <div class="ux-card" style="padding: 20px;">
                <h4 style="margin-top:0; color:#555;">Receita por Curso</h4>
                <div style="height: 250px; display: flex; align-items: center; justify-content: center;">
                    <?php if(empty($dataCourses)): ?>
                        <p style="color:#999;">Sem dados pagos no período.</p>
                    <?php else: ?>
                        <canvas id="chartCursos"></canvas>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (isset($msgType)): ?><div class="alert-float alert-<?php echo $msgType; ?>" style="margin-bottom: 20px;"><i class="fas fa-info-circle"></i> <?php echo $msgContent; ?></div><?php endif; ?>

        <div class="tab-container">
            <button type="button" class="tab-btn <?php echo $activeTab === 'recebiveis' ? 'active' : ''; ?>" onclick="openTab(event, 'recebiveis')"><i class="fas fa-user-graduate"></i> Mensalidades</button>
            <button type="button" class="tab-btn <?php echo $activeTab === 'despesas' ? 'active' : ''; ?>" onclick="openTab(event, 'despesas')"><i class="fas fa-receipt"></i> Despesas / Contas</button>
            <button type="button" class="tab-btn <?php echo $activeTab === 'caixa' ? 'active' : ''; ?>" onclick="openTab(event, 'caixa')"><i class="fas fa-cash-register"></i> Fluxo de Caixa & Dinheiro Vivo</button>
            <button type="button" class="tab-btn <?php echo $activeTab === 'repasses' ? 'active' : ''; ?>" onclick="openTab(event, 'repasses')"><i class="fas fa-chalkboard-teacher"></i> Repasses (Comissões)</button>
            <button type="button" class="tab-btn <?php echo $activeTab === 'patrimonio' ? 'active' : ''; ?>" onclick="openTab(event, 'patrimonio')"><i class="fas fa-guitar"></i> Patrimônio & Depreciação</button>
        </div>

        <!-- ABA 1: MENSALIDADES -->
        <div id="recebiveis" class="tab-content <?php echo $activeTab === 'recebiveis' ? 'active' : ''; ?>">
            <?php $renderRecebiveisContent(); ?>
        </div>

        <!-- ABA 2: DESPESAS / CONTAS A PAGAR -->
        <div id="despesas" class="tab-content <?php echo $activeTab === 'despesas' ? 'active' : ''; ?>">
            <?php $renderDespesasContent(); ?>
        </div>

        <!-- ABA 3: FLUXO DE CAIXA & DINHEIRO VIVO -->
        <div id="caixa" class="tab-content <?php echo $activeTab === 'caixa' ? 'active' : ''; ?>">
            <?php $renderCaixaContent(); ?>
        </div>

        <!-- ABA 4: REPASSES (COMISSÕES + PAGAMENTOS PIX/DINHEIRO) -->
        <div id="repasses" class="tab-content <?php echo $activeTab === 'repasses' ? 'active' : ''; ?>">
            <?php $renderRepassesContent(); ?>
        </div>

        <!-- ABA 5: PATRIMÔNIO & DEPRECIAÇÃO -->
        <div id="patrimonio" class="tab-content <?php echo $activeTab === 'patrimonio' ? 'active' : ''; ?>">
            <?php $renderPatrimonioContent(); ?>
        </div>
    </div>
</div>

<!-- MODAL: CONFIRMAR BAIXA DE MENSALIDADE -->
<div id="confirmModal" class="modal-overlay" style="display: none;">
    <div class="modal-content-custom" style="max-width:440px; text-align:left;">
        <div class="modal-icon-wrapper" style="margin: 0 auto 12px auto;">
            <i class="fas fa-check-circle"></i>
        </div>
        <h3 style="text-align:center;">Confirmar Baixa</h3>
        <p id="modalMsgText" style="text-align:center; margin-bottom:16px;">Deseja realmente marcar este pagamento como <strong>PAGO</strong>?</p>
        <div style="margin-bottom:12px;">
            <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Forma de Pagamento</label>
            <select id="modalPayMethod" class="fin-input">
                <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                <option value="pix_manual">Pix Manual</option>
                <option value="mercadopago">Mercado Pago</option>
                <option value="cartao">Cartão</option>
                <option value="isencao">Isenção / Bolsa 100%</option>
            </select>
        </div>
        <div style="margin-bottom:18px;">
            <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Observação (opcional)</label>
            <input type="text" id="modalPayNotes" class="fin-input" placeholder="Ex: Recebido na secretaria">
        </div>
        <div class="modal-actions-custom">
            <button type="button" class="btn-modal-cancel" onclick="closeModal()">Cancelar</button>
            <button type="button" class="btn-modal-confirm" onclick="confirmPayment()">Confirmar Baixa</button>
        </div>
    </div>
</div>

<!-- MODAL: PAGAR DESPESA PENDENTE -->
<div id="payExpenseModal" class="modal-overlay" style="display:none;">
    <div class="modal-content-custom" style="max-width:420px; text-align:left;">
        <h3 style="margin-top:0;">Pagar Despesa</h3>
        <p id="payExpenseTitle" style="margin-bottom:14px;"></p>
        <form method="POST" data-ajax-fin="1">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="pay_expense">
            <input type="hidden" name="expense_id" id="payExpenseId">
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Pago com</label>
                <select name="exp_pay_method" class="fin-input">
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                    <option value="pix_manual">Pix</option>
                    <option value="cartao">Cartão</option>
                    <option value="boleto">Boleto</option>
                    <option value="transferencia">Transferência</option>
                </select>
            </div>
            <div class="modal-actions-custom">
                <button type="button" class="btn-modal-cancel" onclick="document.getElementById('payExpenseModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-modal-confirm">Confirmar Pagamento</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: PAGAR REPASSE AO PROFESSOR -->
<div id="payoutModal" class="modal-overlay" style="display:none;">
    <div class="modal-content-custom" style="max-width:450px; text-align:left;">
        <h3 style="margin-top:0;">Registrar Repasse ao Professor</h3>
        <p id="payoutTeacherLabel" style="margin-bottom:14px; font-weight:600; color:#0f172a;"></p>
        <form method="POST" data-ajax-fin="1">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="pay_teacher_payout">
            <input type="hidden" name="payout_teacher_id" id="payoutTeacherId">
            <input type="hidden" name="payout_gross_amount" id="payoutGrossAmount" value="0">
            <div id="payoutTeacherSelectWrap" style="margin-bottom:12px; display:none;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Profissional</label>
                <select id="payoutTeacherSelect" class="fin-input" onchange="onManualTeacherChange(this)">
                    <option value="" data-pix-key="">Selecione...</option>
                    <?php
                    $allProfs = $pdo->query("SELECT id, firstName, lastName, role, COALESCE(pix_key, '') AS pix_key FROM users WHERE role IN ('teacher','admin','superadmin') ORDER BY firstName ASC")->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($allProfs as $ap):
                    ?>
                        <option value="<?php echo (int)$ap['id']; ?>" data-pix-key="<?php echo htmlspecialchars($ap['pix_key'], ENT_QUOTES); ?>"><?php echo htmlspecialchars(trim($ap['firstName'] . ' ' . $ap['lastName'])); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Mês de Competência</label>
                <input type="month" name="payout_ref_month" id="payoutRefMonthInput" value="<?php echo htmlspecialchars($closingMonthParam); ?>" class="fin-input" required>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Valor a Repassar (R$)</label>
                <input type="text" name="payout_amount" id="payoutAmountInput" required class="fin-input">
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Meio do Repasse</label>
                <select name="payout_method" id="payoutMethodSelect" class="fin-input" onchange="onPayoutMethodChange()">
                    <option value="pix">Pix</option>
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                </select>
            </div>
            <div id="payoutPixKeyWrap" style="margin-bottom:12px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Chave Pix utilizada (opcional)</label>
                <input type="text" name="payout_pix_key" id="payoutPixKeyInput" class="fin-input" placeholder="CPF, e-mail, telefone ou aleatória">
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Observação (opcional)</label>
                <input type="text" name="payout_notes" class="fin-input" placeholder="Ex: Repasse referente ao mês">
            </div>
            <div class="modal-actions-custom">
                <button type="button" class="btn-modal-cancel" onclick="document.getElementById('payoutModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-modal-confirm">Registrar Repasse</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: EDITAR DESPESA FIXA MENSAL -->
<div id="editRecurringModal" class="modal-overlay" style="display:none;">
    <div class="modal-content-custom" style="max-width:450px; text-align:left;">
        <h3 style="margin-top:0;">Editar Despesa Fixa Mensal</h3>
        <p style="font-size:0.82rem; color:#64748b; margin-top:0;">A alteração passa a valer de hoje em diante, preservando histórico e meses já pagos.</p>
        <form method="POST" data-ajax-fin="1">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="edit_recurring_expense">
            <input type="hidden" name="rec_id" id="editRecId">
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Descrição</label>
                <input type="text" name="rec_description" id="editRecDesc" required class="fin-input">
            </div>
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Categoria</label>
                <select name="rec_category" id="editRecCat" class="fin-input">
                    <?php foreach (sge_get_expense_categories($pdo) as $catKey => $catLabel): ?>
                        <option value="<?php echo htmlspecialchars($catKey); ?>"><?php echo htmlspecialchars($catLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                <div>
                    <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Novo Valor (R$)</label>
                    <input type="text" name="rec_amount" id="editRecAmt" required class="fin-input">
                </div>
                <div>
                    <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Dia Vencimento</label>
                    <input type="number" name="rec_due_day" id="editRecDay" min="1" max="28" required class="fin-input">
                </div>
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Meio Padrão</label>
                <select name="rec_method" id="editRecMethod" class="fin-input">
                    <option value="pix_manual">Pix</option>
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                    <option value="transferencia">Transferência</option>
                    <option value="boleto">Boleto</option>
                </select>
            </div>
            <div class="modal-actions-custom">
                <button type="button" class="btn-modal-cancel" onclick="document.getElementById('editRecurringModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-modal-confirm">Salvar Alterações</button>
            </div>
        </form>
    </div>
</div>

<div id="finToast" style="display:none; position:fixed; top:20px; right:20px; z-index:10050; padding:12px 18px; border-radius:10px; font-weight:600; font-size:0.88rem; box-shadow:0 10px 25px rgba(15,23,42,0.18); max-width:380px;"></div>

<!-- MODAL: CORRIGIR REPASSE PAGO (COM AUDITORIA) -->
<div id="editPayoutModal" class="modal-overlay" style="display:none;">
    <div class="modal-content-custom" style="max-width:580px; max-height:90vh; overflow-y:auto; text-align:left;">
        <h3 style="margin-top:0;">Corrigir Repasse (Com Auditoria)</h3>
        <p id="editPayoutTeacherLabel" style="margin-bottom:10px; font-weight:600; color:#0f172a;"></p>
        <div style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:12px; margin-bottom:14px; font-size:0.82rem; color:#334155;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                <strong style="color:#0f172a; text-transform:uppercase; font-size:0.75rem; letter-spacing:0.04em;"><i class="fas fa-receipt"></i> Extrato do Recibo (Item por Item)</strong>
            </div>
            <div id="editPayoutReceiptBaseRow" style="display:flex; justify-content:space-between; padding:4px 0; border-bottom:1px dashed #cbd5e1;"></div>
            <div id="editPayoutExistingAdjWrap" style="display:none; margin:8px 0;">
                <div id="editPayoutExistingAdjList" style="display:flex; flex-direction:column; gap:8px;"></div>
            </div>
            <div id="editPayoutReceiptTotalRow" style="display:flex; justify-content:space-between; padding-top:6px; margin-top:4px; border-top:1px solid #cbd5e1; font-weight:700;"></div>
        </div>
        <strong style="display:block; font-size:0.82rem; color:#0f172a; margin-bottom:8px;"><i class="fas fa-sliders-h"></i> Alterar Dados do Pagamento ou Lançar Novo Ajuste</strong>
        <form method="POST" data-ajax-fin="1">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="edit_teacher_payout">
            <input type="hidden" name="edit_payout_id" id="editPayoutId">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:10px;">
                <div>
                    <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Competência</label>
                    <input type="month" name="edit_payout_ref_month" id="editPayoutRefMonth" required class="fin-input">
                </div>
                <div>
                    <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Data/Hora do Pagamento</label>
                    <input type="datetime-local" name="edit_payout_paid_at" id="editPayoutPaidAt" required class="fin-input">
                </div>
            </div>
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Tipo de Ajuste de Valor</label>
                <select name="edit_payout_adj_type" id="editPayoutAdjType" class="fin-input" onchange="onEditPayoutAdjTypeChange()">
                    <option value="keep_amount">Manter Valor (só alterar Meio/Data/Obs.)</option>
                    <option value="addition">+ Aditivo / Incremento</option>
                    <option value="discount">− Desconto</option>
                    <option value="set_total">Definir Novo Total Direto</option>
                </select>
            </div>
            <div id="editPayoutAmtWrap" style="margin-bottom:10px;">
                <label id="editPayoutAmtLabel" style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Valor do Aditivo (R$)</label>
                <input type="text" name="edit_payout_amount" id="editPayoutAmount" class="fin-input" oninput="updateEditPayoutPreview()">
                <small id="editPayoutPreview" style="display:block; margin-top:4px; color:#0f766e; font-weight:600;"></small>
            </div>
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Meio</label>
                <select name="edit_payout_method" id="editPayoutMethod" class="fin-input" onchange="document.getElementById('editPayoutPixWrap').style.display = (this.value === 'pix') ? 'block' : 'none';">
                    <option value="pix">Pix</option>
                    <option value="dinheiro">Dinheiro (Caixa Físico)</option>
                </select>
            </div>
            <div id="editPayoutPixWrap" style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Chave Pix</label>
                <input type="text" name="edit_payout_pix_key" id="editPayoutPixKey" class="fin-input">
            </div>
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#334155; margin-bottom:4px;">Observação</label>
                <input type="text" name="edit_payout_notes" id="editPayoutNotes" class="fin-input">
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; color:#b45309; margin-bottom:4px;">Descrição / Motivo do Ajuste * (aparece no extrato do recibo)</label>
                <input type="text" name="edit_payout_reason" id="editPayoutReason" required placeholder="Ex: Inclusão aluno presencial / Desconto de falta" class="fin-input">
            </div>
            <div class="modal-actions-custom">
                <button type="button" class="btn-modal-cancel" onclick="document.getElementById('editPayoutModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-modal-confirm">Salvar Correção</button>
            </div>
        </form>
    </div>
</div>

<style>
.fin-input { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box; background: #fff; }
.fin-table { width: 100%; border-collapse: collapse; }
.fin-table th, .fin-table td { padding: 11px 12px; vertical-align: middle; }
@media (max-width: 768px) {
    .fin-table th, .fin-table td { padding: 8px 6px; font-size: 0.82rem; }
    .fin-method-tag { font-size: 0.7rem !important; padding: 2px 7px !important; }
}
.modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px); }
.modal-content-custom { background: white; padding: 26px; border-radius: 12px; width: 92%; max-width: 420px; box-shadow: 0 10px 25px rgba(0,0,0,0.2); animation: fadeIn 0.25s ease; }
.modal-icon-wrapper { width: 56px; height: 56px; background: #e8f5e9; border-radius: 50%; display: flex; align-items: center; justify-content: center; }
.modal-icon-wrapper i { font-size: 28px; color: #27ae60; }
.modal-content-custom h3 { margin: 0 0 8px 0; color: #0f172a; }
.modal-content-custom p { color: #475569; line-height: 1.5; }
.modal-actions-custom { display: flex; justify-content: flex-end; gap: 10px; }
.btn-modal-cancel { background: #f1f5f9; color: #334155; border: none; padding: 10px 18px; border-radius: 6px; cursor: pointer; font-weight: 600; }
.btn-modal-confirm { background: #16a34a; color: white; border: none; padding: 10px 20px; border-radius: 6px; cursor: pointer; font-weight: 600; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }
</style>

<script>
    function openTab(evt, tabName) {
        var tabcontent = document.getElementsByClassName("tab-content");
        for (var i = 0; i < tabcontent.length; i++) { tabcontent[i].style.display = "none"; tabcontent[i].classList.remove("active"); }
        var tablinks = document.getElementsByClassName("tab-btn");
        for (var i = 0; i < tablinks.length; i++) { tablinks[i].classList.remove("active"); }
        document.getElementById(tabName).style.display = "block";
        document.getElementById(tabName).classList.add("active");
        if (evt && evt.currentTarget) evt.currentTarget.classList.add("active");
        var tabInp = document.getElementById('filterTabInput');
        if (tabInp) tabInp.value = tabName;
    }

    document.addEventListener("DOMContentLoaded", function() {
        var active = "<?php echo htmlspecialchars($activeTab); ?>";
        var tabs = ['recebiveis', 'despesas', 'caixa', 'repasses', 'patrimonio'];
        tabs.forEach(function(t) {
            var el = document.getElementById(t);
            if (el) el.style.display = (t === active) ? 'block' : 'none';
        });
    });

    function suggestAssetUsefulLife(cat) {
        const inp = document.getElementById('patLifeMonthsInput');
        if (!inp) return;
        const map = {
            'Instrumentos Musicais': 120,
            'Áudio & Som': 120,
            'Móveis & Estrutura': 120,
            'Microfones & Cabos': 60,
            'Informática / Eletrônicos': 60,
            'Figurino & Cenário': 60
        };
        inp.value = map[cat] || 60;
    }

    function bindRecebiveisCheckboxes() {
        const selectAll = document.getElementById('selectAll');
        const checkboxes = document.querySelectorAll('.pay-check');
        if (selectAll) {
            selectAll.addEventListener('change', function() {
                document.querySelectorAll('.pay-check').forEach(cb => cb.checked = this.checked);
                updateBulkBar();
            });
        }
        checkboxes.forEach(cb => cb.addEventListener('change', updateBulkBar));
        updateBulkBar();
    }

    function updateBulkBar() {
        const checked = document.querySelectorAll('.pay-check:checked');
        const bulkBar = document.getElementById('bulkActions');
        const countSpan = document.getElementById('selectedCount');
        if (countSpan) countSpan.innerText = checked.length;
        if (bulkBar) checked.length > 0 ? bulkBar.classList.add('visible') : bulkBar.classList.remove('visible');
    }

    document.addEventListener('DOMContentLoaded', bindRecebiveisCheckboxes);

    function stepMonthFromMeta(metaId, delta) {
        const meta = document.getElementById(metaId);
        let curMonth = parseInt(meta ? meta.dataset.period : '', 10);
        if (isNaN(curMonth) || curMonth < 1 || curMonth > 12) {
            curMonth = parseInt(meta ? meta.dataset.endMonth : '<?php echo (int)$endMonth; ?>', 10);
        }
        let curYear = parseInt(meta ? meta.dataset.year : '<?php echo (int)$year; ?>', 10);
        curMonth += delta;
        if (curMonth < 1) { curMonth = 12; curYear -= 1; }
        if (curMonth > 12) { curMonth = 1; curYear += 1; }
        return { period: String(curMonth), year: String(curYear) };
    }

    function fetchRecebiveisFragment(periodVal, yearVal) {
        const container = document.getElementById('recebiveis');
        if (!container) return;
        const form = document.querySelector('.filter-card form');
        const params = new URLSearchParams();
        params.set('ajax_recebiveis', '1');
        params.set('scope', 'period');
        params.set('period', periodVal);
        params.set('year', yearVal);
        if (form) {
            ['status', 'method', 'scholarship', 'q', 'courseId', 'teacherId'].forEach(name => {
                const el = form.querySelector(`[name="${name}"]`);
                if (el && el.value !== undefined) params.set(name, el.value);
            });
        }
        container.style.opacity = '0.6';
        fetch(`financial.php?${params.toString()}`, { credentials: 'same-origin' })
            .then(r => r.text())
            .then(html => {
                container.innerHTML = html;
                container.style.opacity = '1';
                bindRecebiveisCheckboxes();
            })
            .catch(() => { container.style.opacity = '1'; });
    }

    function loadRecebiveisMonth(delta) {
        const next = stepMonthFromMeta('recebiveisMeta', delta);
        fetchRecebiveisFragment(next.period, next.year);
    }

    function loadRecebiveisAll() {
        const meta = document.getElementById('recebiveisMeta');
        const curYear = meta ? meta.dataset.year : '<?php echo (int)$year; ?>';
        fetchRecebiveisFragment('ALL', String(curYear));
    }

    let paymentIdToConfirm = null;
    function baixaIndividual(id) {
        paymentIdToConfirm = id;
        document.getElementById('modalMsgText').innerHTML = "Deseja realmente marcar este pagamento como <strong>PAGO</strong>?";
        document.getElementById('confirmModal').style.display = 'flex';
    }
    function baixaEmMassa() {
        const checked = document.querySelectorAll('.pay-check:checked');
        if (checked.length === 0) { alert("Selecione pelo menos um item."); return; }
        paymentIdToConfirm = 'BULK';
        document.getElementById('modalMsgText').innerHTML = `Deseja marcar <strong>${checked.length} pagamentos</strong> selecionados como <strong>PAGOS</strong>?`;
        document.getElementById('confirmModal').style.display = 'flex';
    }
    function closeModal() {
        document.getElementById('confirmModal').style.display = 'none';
        paymentIdToConfirm = null;
    }
    function showFinToast(msg, type = 'success') {
        const toast = document.getElementById('finToast');
        if (!toast) return;
        const ok = (type !== 'danger');
        toast.style.background = ok ? '#f0fdf4' : '#fef2f2';
        toast.style.color = ok ? '#166534' : '#991b1b';
        toast.style.border = ok ? '1px solid #bbf7d0' : '1px solid #fecaca';
        toast.innerHTML = `<i class="fas ${ok ? 'fa-check-circle' : 'fa-exclamation-circle'}" style="margin-right:6px;"></i> ${msg}`;
        toast.style.display = 'block';
        clearTimeout(window._finToastTimer);
        window._finToastTimer = setTimeout(() => { toast.style.display = 'none'; }, 4000);
    }

    function submitFinAjaxForm(form) {
        if (!form) return;
        const fd = new FormData(form);
        fd.set('ajax', '1');
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) submitBtn.disabled = true;

        fetch('financial.php' + window.location.search, {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        })
        .then(r => r.json())
        .then(res => {
            if (submitBtn) submitBtn.disabled = false;
            if (res && res.tab && typeof res.html === 'string') {
                const container = document.getElementById(res.tab);
                if (container) container.innerHTML = res.html;
                if (res.tab === 'recebiveis') bindRecebiveisCheckboxes();
            }
            ['confirmModal', 'payExpenseModal', 'payoutModal', 'editRecurringModal', 'editPayoutModal'].forEach(id => {
                const m = document.getElementById(id);
                if (m) m.style.display = 'none';
            });
            if (res && res.message) showFinToast(res.message, res.msgType || 'success');
        })
        .catch(() => {
            if (submitBtn) submitBtn.disabled = false;
            showFinToast('Erro ao processar solicitação.', 'danger');
        });
    }

    document.addEventListener('submit', function(e) {
        const form = e.target;
        if (form && form.matches('form[data-ajax-fin="1"]')) {
            e.preventDefault();
            submitFinAjaxForm(form);
        }
    });

    let editPayoutCurrentBase = 0;

    function parseBrMoney(str) {
        if (!str) return 0;
        const clean = String(str).replace(/\./g, '').replace(',', '.').replace(/[^0-9.-]/g, '');
        const v = parseFloat(clean);
        return isNaN(v) ? 0 : v;
    }

    function onEditPayoutAdjTypeChange() {
        const type = document.getElementById('editPayoutAdjType').value;
        const wrap = document.getElementById('editPayoutAmtWrap');
        const lbl = document.getElementById('editPayoutAmtLabel');
        const inp = document.getElementById('editPayoutAmount');
        if (type === 'keep_amount') {
            wrap.style.display = 'none';
            inp.required = false;
            inp.value = '0';
        } else {
            wrap.style.display = 'block';
            inp.required = true;
            if (type === 'addition') {
                lbl.textContent = 'Valor do Aditivo / Incremento (R$)';
                inp.value = '';
                inp.placeholder = 'Ex: 50,00';
            } else if (type === 'discount') {
                lbl.textContent = 'Valor do Desconto (R$)';
                inp.value = '';
                inp.placeholder = 'Ex: 30,00';
            } else {
                lbl.textContent = 'Novo Valor Final (R$)';
                inp.value = editPayoutCurrentBase.toFixed(2).replace('.', ',');
            }
        }
        updateEditPayoutPreview();
    }

    function updateEditPayoutPreview() {
        const type = document.getElementById('editPayoutAdjType').value;
        const val = parseBrMoney(document.getElementById('editPayoutAmount').value);
        let finalVal = editPayoutCurrentBase;
        if (type === 'addition') finalVal = editPayoutCurrentBase + val;
        else if (type === 'discount') finalVal = Math.max(0, editPayoutCurrentBase - val);
        else if (type === 'set_total' && val > 0) finalVal = val;
        document.getElementById('editPayoutPreview').textContent =
            `Valor atual: R$ ${editPayoutCurrentBase.toFixed(2).replace('.', ',')} → Novo total no recibo: R$ ${finalVal.toFixed(2).replace('.', ',')}`;
    }

    function openEditPayoutModal(btn, id, name, refMonth, amt, method, pixKey, notes) {
        editPayoutCurrentBase = parseBrMoney(amt);
        const recCode = btn.getAttribute('data-receipt-code') || ('#' + id);
        const baseAmtStr = btn.getAttribute('data-base-amt') || amt;
        const paidAtVal = btn.getAttribute('data-paid-at') || '';

        document.getElementById('editPayoutId').value = id;
        document.getElementById('editPayoutTeacherLabel').textContent = `${name} · Recibo ${recCode}`;
        document.getElementById('editPayoutReceiptBaseRow').innerHTML =
            `<span>Valor Base Inicial</span><strong>R$ ${baseAmtStr}</strong>`;
        document.getElementById('editPayoutReceiptTotalRow').innerHTML =
            `<span>Total Líquido Pago</span><strong style="color:#15803d;">R$ ${editPayoutCurrentBase.toFixed(2).replace('.', ',')}</strong>`;
        document.getElementById('editPayoutRefMonth').value = refMonth;
        document.getElementById('editPayoutPaidAt').value = paidAtVal;
        document.getElementById('editPayoutAdjType').value = 'keep_amount';
        document.getElementById('editPayoutMethod').value = method;
        document.getElementById('editPayoutPixKey').value = pixKey || '';
        document.getElementById('editPayoutNotes').value = notes || '';
        document.getElementById('editPayoutReason').value = '';
        document.getElementById('editPayoutPixWrap').style.display = (method === 'pix') ? 'block' : 'none';
        onEditPayoutAdjTypeChange();

        // Renderiza ajustes existentes para edição rápida (sempre exigindo motivo)
        const adjWrap = document.getElementById('editPayoutExistingAdjWrap');
        const adjList = document.getElementById('editPayoutExistingAdjList');
        let logs = [];
        try { logs = JSON.parse(btn.getAttribute('data-adj-logs') || '[]'); } catch (e) {}
        if (logs.length > 0) {
            const csrfVal = document.querySelector('#editPayoutModal input[name="csrf_token"]')?.value || document.querySelector('input[name="csrf_token"]')?.value || '';
            adjList.innerHTML = logs.map(l => {
                const safeReason = String(l.reason || '').replace(/"/g, '&quot;');
                const amtStr = Number(l.amount).toFixed(2).replace('.', ',');
                return `
                    <form method="POST" data-ajax-fin="1" style="display:flex; flex-direction:column; gap:6px; background:#fff; padding:8px; border-radius:8px; border:1px solid #cbd5e1;">
                        <input type="hidden" name="csrf_token" value="${csrfVal}">
                        <input type="hidden" name="action" value="edit_payout_audit_item">
                        <input type="hidden" name="audit_log_id" value="${l.id}">
                        <input type="hidden" name="audit_payout_id" value="${id}">
                        <div style="display:grid; grid-template-columns:115px 95px 1fr; gap:6px;">
                            <select name="audit_item_kind" class="fin-input" style="padding:5px 6px; font-size:0.78rem;">
                                <option value="addition" ${l.kind === 'addition' ? 'selected' : ''}>+ Aditivo</option>
                                <option value="discount" ${l.kind === 'discount' ? 'selected' : ''}>− Desconto</option>
                            </select>
                            <input type="text" name="audit_item_amount" value="${amtStr}" required class="fin-input" style="padding:5px 6px; font-size:0.78rem;" title="Valor do ajuste">
                            <input type="text" name="audit_item_reason" value="${safeReason}" required class="fin-input" style="padding:5px 6px; font-size:0.78rem;" placeholder="Descrição no recibo">
                        </div>
                        <div style="display:flex; gap:6px; align-items:center;">
                            <input type="text" name="audit_item_audit_reason" required class="fin-input" style="padding:5px 8px; font-size:0.78rem; flex:1;" placeholder="Motivo desta correção/remoção * (auditoria)">
                            <button type="submit" onclick="this.form.querySelector('input[name=action]').value='edit_payout_audit_item';" style="background:#2563eb; color:#fff; border:none; padding:6px 10px; border-radius:6px; font-size:0.76rem; font-weight:600; cursor:pointer; white-space:nowrap;">
                                <i class="fas fa-save"></i> Corrigir
                            </button>
                            <button type="submit" onclick="if(!confirm('Remover este item do extrato do recibo?')) return false; this.form.querySelector('input[name=action]').value='delete_payout_audit_item';" style="background:#ef4444; color:#fff; border:none; padding:6px 8px; border-radius:6px; font-size:0.76rem; font-weight:600; cursor:pointer; white-space:nowrap;" title="Remover item">
                                <i class="fas fa-trash-alt"></i>
                            </button>
                        </div>
                    </form>
                `;
            }).join('');
            adjWrap.style.display = 'block';
        } else {
            adjList.innerHTML = '';
            adjWrap.style.display = 'none';
        }

        document.getElementById('editPayoutModal').style.display = 'flex';
    }

    function openEditRecurringModal(id, desc, cat, amt, day, method) {
        document.getElementById('editRecId').value = id;
        document.getElementById('editRecDesc').value = desc;
        document.getElementById('editRecCat').value = cat;
        document.getElementById('editRecAmt').value = amt;
        document.getElementById('editRecDay').value = day;
        document.getElementById('editRecMethod').value = method;
        document.getElementById('editRecurringModal').style.display = 'flex';
    }

    function confirmPayment() {
        const methodVal = document.getElementById('modalPayMethod').value;
        const notesVal = document.getElementById('modalPayNotes').value;
        if (paymentIdToConfirm === 'BULK') {
            document.getElementById('bulkMethodInput').value = methodVal;
            document.getElementById('bulkNotesInput').value = notesVal;
            submitFinAjaxForm(document.getElementById('bulkForm'));
        } else if (paymentIdToConfirm) {
            let form = document.createElement('form');
            let csrf = document.querySelector('#bulkForm input[name="csrf_token"]');
            if (csrf) {
                let cIn = document.createElement('input'); cIn.type = 'hidden'; cIn.name = 'csrf_token'; cIn.value = csrf.value;
                form.appendChild(cIn);
            }
            [['action','bulk_pay'], ['payment_ids[]', paymentIdToConfirm], ['payment_method', methodVal], ['payment_notes', notesVal]].forEach(([k,v]) => {
                let inp = document.createElement('input'); inp.type = 'hidden'; inp.name = k; inp.value = v;
                form.appendChild(inp);
            });
            submitFinAjaxForm(form);
        }
    }

    function openPayExpenseModal(id, title) {
        document.getElementById('payExpenseId').value = id;
        document.getElementById('payExpenseTitle').textContent = title;
        document.getElementById('payExpenseModal').style.display = 'flex';
    }

    let currentTeacherPixKey = '';

    function applyTeacherPixKey() {
        const methodSel = document.getElementById('payoutMethodSelect');
        const pixWrap = document.getElementById('payoutPixKeyWrap');
        const pixInput = document.getElementById('payoutPixKeyInput');
        if (!methodSel || !pixWrap || !pixInput) return;
        const isPix = (methodSel.value === 'pix');
        pixWrap.style.display = isPix ? 'block' : 'none';
        if (isPix) {
            pixInput.value = currentTeacherPixKey || '';
        }
    }

    function onPayoutMethodChange() {
        applyTeacherPixKey();
    }

    function onManualTeacherChange(sel) {
        document.getElementById('payoutTeacherId').value = sel.value;
        const opt = sel.options[sel.selectedIndex];
        currentTeacherPixKey = opt ? (opt.getAttribute('data-pix-key') || '') : '';
        applyTeacherPixKey();
    }

    function syncPayoutCompetenceFromMeta() {
        const meta = document.getElementById('repassesMeta');
        const refIn = document.getElementById('payoutRefMonthInput');
        if (meta && refIn && meta.dataset.closingMonth) {
            refIn.value = meta.dataset.closingMonth;
        }
    }

    function openPayoutModal(tid, name, gross, remaining, pixKey = '') {
        syncPayoutCompetenceFromMeta();
        document.getElementById('payoutTeacherSelectWrap').style.display = 'none';
        document.getElementById('payoutTeacherSelect').required = false;
        document.getElementById('payoutTeacherId').value = tid;
        document.getElementById('payoutGrossAmount').value = gross;
        document.getElementById('payoutTeacherLabel').textContent = name;
        document.getElementById('payoutAmountInput').value = Number(remaining).toFixed(2).replace('.', ',');
        currentTeacherPixKey = pixKey || '';
        document.getElementById('payoutMethodSelect').value = 'pix';
        applyTeacherPixKey();
        document.getElementById('payoutModal').style.display = 'flex';
    }

    function openManualPayoutModal() {
        syncPayoutCompetenceFromMeta();
        document.getElementById('payoutTeacherSelectWrap').style.display = 'block';
        document.getElementById('payoutTeacherSelect').required = true;
        document.getElementById('payoutTeacherSelect').value = '';
        document.getElementById('payoutTeacherId').value = '';
        document.getElementById('payoutGrossAmount').value = '0';
        document.getElementById('payoutTeacherLabel').textContent = 'Selecione o profissional e informe o valor do repasse';
        document.getElementById('payoutAmountInput').value = '';
        currentTeacherPixKey = '';
        document.getElementById('payoutMethodSelect').value = 'pix';
        applyTeacherPixKey();
        document.getElementById('payoutModal').style.display = 'flex';
    }

    function fetchRepassesFragment(periodVal, yearVal) {
        const container = document.getElementById('repasses');
        if (!container) return;
        const form = document.querySelector('.filter-card form');
        const cid = form ? (form.querySelector('select[name="courseId"]')?.value || '0') : '0';
        const tid = form ? (form.querySelector('select[name="teacherId"]')?.value || '0') : '0';
        container.style.opacity = '0.6';
        const url = `financial.php?ajax_repasses=1&scope=period&period=${encodeURIComponent(periodVal)}&year=${encodeURIComponent(yearVal)}&courseId=${encodeURIComponent(cid)}&teacherId=${encodeURIComponent(tid)}`;
        fetch(url, { credentials: 'same-origin' })
            .then(r => r.text())
            .then(html => {
                container.innerHTML = html;
                container.style.opacity = '1';
            })
            .catch(() => {
                container.style.opacity = '1';
            });
    }

    function loadRepassesMonth(delta) {
        const meta = document.getElementById('repassesMeta');
        let curMonth = parseInt(meta ? meta.dataset.period : '', 10);
        if (isNaN(curMonth) || curMonth < 1 || curMonth > 12) {
            curMonth = parseInt(meta ? meta.dataset.endMonth : '<?php echo (int)$endMonth; ?>', 10);
        }
        let curYear = parseInt(meta ? meta.dataset.year : '<?php echo (int)$year; ?>', 10);
        curMonth += delta;
        if (curMonth < 1) { curMonth = 12; curYear -= 1; }
        if (curMonth > 12) { curMonth = 1; curYear += 1; }
        fetchRepassesFragment(String(curMonth), String(curYear));
    }

    function loadRepassesAll() {
        const meta = document.getElementById('repassesMeta');
        const curYear = meta ? meta.dataset.year : '<?php echo (int)$year; ?>';
        fetchRepassesFragment('ALL', String(curYear));
    }

    function toggleBoxSelectors(type) {
        const dest = document.getElementById('destBoxWrap');
        if (dest) dest.style.display = (type === 'transferencia') ? 'block' : 'none';
    }

    window.onclick = function(event) {
        ['confirmModal', 'payExpenseModal', 'payoutModal', 'editRecurringModal', 'editPayoutModal'].forEach(id => {
            let m = document.getElementById(id);
            if (event.target === m) m.style.display = 'none';
        });
    }

    const ctxEvolucao = document.getElementById('chartEvolucao').getContext('2d');
    new Chart(ctxEvolucao, {
        type: 'bar',
        data: {
            labels: <?php echo json_encode($monthsLabels); ?>,
            datasets: [
                { label: 'Recebido (Pago)', data: <?php echo json_encode($dataPaid); ?>, backgroundColor: '#27ae60', borderRadius: 4 },
                { label: 'Inadimplente (Atrasado)', data: <?php echo json_encode($dataLate); ?>, backgroundColor: '#e74c3c', borderRadius: 4 },
                { label: 'A Receber (Aberto)', data: <?php echo json_encode($dataOpen); ?>, backgroundColor: '#bdc3c7', borderRadius: 4 }
            ]
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, grid: { color: '#f0f0f0' } }, x: { grid: { display: false } } }, plugins: { legend: { position: 'bottom' } } }
    });

    <?php if(!empty($dataCourses)): ?>
    const ctxCursos = document.getElementById('chartCursos').getContext('2d');
    new Chart(ctxCursos, {
        type: 'doughnut',
        data: {
            labels: <?php echo json_encode($labelsCourses); ?>,
            datasets: [{ data: <?php echo json_encode($dataCourses); ?>, backgroundColor: ['#3498db', '#9b59b6', '#f1c40f', '#e67e22', '#e74c3c', '#1abc9c'], borderWidth: 0 }]
        },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
    });
    <?php endif; ?>
</script>

<?php include '../includes/admin_footer.php'; ?>
