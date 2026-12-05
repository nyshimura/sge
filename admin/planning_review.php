<?php
// admin/planning_review.php
$pageTitle = "Revisão e Prazos de Planejamento";
include '../includes/admin_header.php';

checkRole(['admin', 'superadmin']);

require_once '../includes/schema_upgrade.php';
ensureAcademicContentSchema($pdo);
ensurePlanningGovernanceSchema($pdo);

$adminId = (int)$_SESSION['user_id'];
$feedback = '';

$viewCid = isset($_REQUEST['view_cid']) ? (int)$_REQUEST['view_cid'] : 0;
$viewTid = isset($_REQUEST['view_tid']) ? (int)$_REQUEST['view_tid'] : 0;
$isDetailView = ($viewCid > 0 && $viewTid > 0);

// --- PROCESSAMENTO POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="alert alert-danger">Token de segurança inválido.</div>';
    } else {
        $action = $_POST['action'];

        // 1. Salvar Prazo Global e Obrigatoriedade
        if ($action === 'save_global_deadline') {
            $openDate = !empty($_POST['planning_open_date']) ? $_POST['planning_open_date'] : null;
            $closeDate = !empty($_POST['planning_close_date']) ? $_POST['planning_close_date'] : null;
            $isRequired = isset($_POST['planning_required']) ? 1 : 0;

            $stmtUpd = $pdo->prepare("UPDATE system_settings SET planning_open_date = ?, planning_close_date = ?, planning_required = ? WHERE id = 1");
            $stmtUpd->execute([$openDate, $closeDate, $isRequired]);
            $feedback = '<div class="alert alert-success"><strong>Configuração atualizada!</strong> Prazo e obrigatoriedade salvos.</div>';
        }
        // 1B. Enviar Alerta Persistente de Planejamento para Professor
        elseif ($action === 'send_planning_alert') {
            $targetTid = (int)($_POST['alert_teacher_id'] ?? 0);
            $alertMsg = trim($_POST['alert_message'] ?? '');
            if ($alertMsg === '') {
                $alertMsg = 'A coordenação solicita o preenchimento do seu Planejamento de Aulas dentro do prazo.';
            }

            $insPA = $pdo->prepare("INSERT INTO planning_alerts (teacher_id, admin_id, message, status, created_at) VALUES (?, ?, ?, 'pending', NOW())");
            if ($targetTid > 0) {
                $insPA->execute([$targetTid, $adminId, $alertMsg]);
                $feedback = '<div class="alert alert-success"><strong>Alerta enviado!</strong> O professor verá o aviso fixo no painel dele até enviar o planejamento.</div>';
            } else {
                $tIds = $pdo->query("
                    SELECT DISTINCT ct.teacherId
                    FROM course_teachers ct
                    JOIN courses c ON ct.courseId = c.id
                    WHERE c.status = 'Aberto'
                      AND ct.teacherId NOT IN (SELECT DISTINCT teacher_id FROM lesson_schedule WHERE submission_status = 'ready')
                ")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tIds as $tId) {
                    $insPA->execute([(int)$tId, $adminId, $alertMsg]);
                }
                $feedback = '<div class="alert alert-success"><strong>' . count($tIds) . ' alerta(s) enviado(s)!</strong> Professores sem envio verão o aviso no painel até concluírem.</div>';
            }
        }
        // 1C. Enviar Alerta em Massa para Turmas "Não Enviado" selecionadas nos cards
        elseif ($action === 'send_planning_alert_bulk') {
            $rawTargets = $_POST['alert_targets'] ?? [];
            $customMsg = trim($_POST['alert_message'] ?? '');
            $byTeacher = [];
            foreach ($rawTargets as $rt) {
                $parts = explode('|', $rt, 2);
                $tId = (int)($parts[0] ?? 0);
                $cName = trim($parts[1] ?? '');
                if ($tId > 0) {
                    if (!isset($byTeacher[$tId])) $byTeacher[$tId] = [];
                    if ($cName !== '' && !in_array($cName, $byTeacher[$tId], true)) {
                        $byTeacher[$tId][] = $cName;
                    }
                }
            }
            if (empty($byTeacher)) {
                $feedback = '<div class="alert alert-warning">Selecione ao menos um card de planejamento não enviado.</div>';
            } else {
                $insPA = $pdo->prepare("INSERT INTO planning_alerts (teacher_id, admin_id, message, status, created_at) VALUES (?, ?, ?, 'pending', NOW())");
                $sentCount = 0;
                foreach ($byTeacher as $tId => $cNames) {
                    $base = $customMsg !== '' ? $customMsg : 'A coordenação solicita o preenchimento e envio do planejamento';
                    $msgFinal = !empty($cNames) ? ($base . ' (' . implode(', ', $cNames) . ').') : $base;
                    $insPA->execute([(int)$tId, $adminId, mb_strimwidth($msgFinal, 0, 250, '...')]);
                    $sentCount++;
                }
                $feedback = '<div class="alert alert-success"><strong>Alerta enviado para ' . $sentCount . ' professor(es)!</strong> Eles verão o aviso no sininho e no painel inicial.</div>';
            }
        }
        // 2. Autorizar Novo Prazo Individual para Professor
        elseif ($action === 'grant_extension') {
            $tid = (int)($_POST['teacher_id'] ?? 0);
            $extUntil = $_POST['extended_until'] ?? '';
            $reason = trim($_POST['reason'] ?? '');

            if ($tid > 0 && $extUntil !== '') {
                $insExt = $pdo->prepare("INSERT INTO planning_extensions (teacher_id, extended_until, reason, granted_by, created_at) VALUES (?, ?, ?, ?, NOW())");
                $insExt->execute([$tid, $extUntil, $reason, $adminId]);
                $feedback = '<div class="alert alert-success"><strong>Autorização concedida!</strong> O professor poderá editar o planejamento até ' . date('d/m/Y', strtotime($extUntil)) . '.</div>';
            } else {
                $feedback = '<div class="alert alert-danger">Selecione o professor e a nova data limite.</div>';
            }
        }
        // 3. Aprovar item individual ("Em consonância")
        elseif ($action === 'approve_single') {
            $sid = (int)($_POST['schedule_id'] ?? 0);
            $notes = trim($_POST['admin_notes'] ?? '');
            if ($sid > 0) {
                $pdo->prepare("UPDATE lesson_schedule SET review_status = 'approved', admin_notes = ?, reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                    ->execute([$notes !== '' ? $notes : null, $adminId, $sid]);
                $feedback = '<div class="alert alert-success">Período aprovado (em consonância).</div>';
            }
        }
        // 4. Aprovar selecionados em massa
        elseif ($action === 'approve_bulk') {
            $ids = array_values(array_filter(array_map('intval', $_POST['schedule_ids'] ?? []), fn($v) => $v > 0));
            if (!empty($ids)) {
                $ph = implode(',', array_fill(0, count($ids), '?'));
                $stmtBulk = $pdo->prepare("UPDATE lesson_schedule SET review_status = 'approved', reviewed_at = NOW(), reviewed_by = ? WHERE id IN ($ph)");
                $stmtBulk->execute(array_merge([$adminId], $ids));
                $feedback = '<div class="alert alert-success"><strong>' . count($ids) . ' período(s)</strong> aprovado(s) com sucesso!</div>';
            }
        }
        // 4B. Aprovar toda a turma de uma vez
        elseif ($action === 'approve_course_all' && $viewCid > 0 && $viewTid > 0) {
            $sysTmp = $pdo->query("SELECT planning_close_date FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
            $closeTmp = $sysTmp['planning_close_date'] ?? '';
            $visTmp = (!empty($closeTmp) && date('Y-m-d') > $closeTmp) ? "1=1" : "(submission_status = 'ready' OR review_status = 'flagged')";
            $stmtAppAll = $pdo->prepare("UPDATE lesson_schedule SET review_status = 'approved', submission_status = 'ready', reviewed_at = NOW(), reviewed_by = ? WHERE course_id = ? AND teacher_id = ? AND $visTmp");
            $stmtAppAll->execute([$adminId, $viewCid, $viewTid]);
            if (array_key_exists('general_notes', $_POST)) {
                $gNotes = trim($_POST['general_notes'] ?? '');
                $pdo->prepare("
                    INSERT INTO planning_course_reviews (course_id, teacher_id, general_notes, updated_by, updated_at)
                    VALUES (?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE general_notes = VALUES(general_notes), updated_by = VALUES(updated_by), updated_at = NOW()
                ")->execute([$viewCid, $viewTid, $gNotes !== '' ? $gNotes : null, $adminId]);
            }
            $feedback = '<div class="alert alert-success"><strong>Planejamento aprovado!</strong> Todos os períodos desta turma foram marcados como em consonância.</div>';
            $viewCid = 0;
            $viewTid = 0;
            $isDetailView = false;
        }
        // 5. Marcar ou desmarcar quinzena/semana para ajuste (sem modal)
        elseif ($action === 'flag_item') {
            $sid = (int)($_POST['schedule_id'] ?? 0);
            if ($sid > 0) {
                $pdo->prepare("UPDATE lesson_schedule SET review_status = 'flagged', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                    ->execute([$adminId, $sid]);
                $feedback = '<div class="alert alert-warning">Período marcado para ajuste. Ele ficará destacado em outra cor para o professor.</div>';
            }
        }
        elseif ($action === 'unflag_item') {
            $sid = (int)($_POST['schedule_id'] ?? 0);
            if ($sid > 0) {
                $pdo->prepare("UPDATE lesson_schedule SET review_status = 'pending', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
                    ->execute([$adminId, $sid]);
                $feedback = '<div class="alert alert-success">Marcação de ajuste removida.</div>';
            }
        }
        // 6. Salvar Parecer Geral da Coordenação para a Turma (devolve para rascunho do professor)
        elseif ($action === 'save_general_notes' && $viewCid > 0 && $viewTid > 0) {
            $gNotes = trim($_POST['general_notes'] ?? '');
            $stmtGN = $pdo->prepare("
                INSERT INTO planning_course_reviews (course_id, teacher_id, general_notes, updated_by, updated_at)
                VALUES (?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE general_notes = VALUES(general_notes), updated_by = VALUES(updated_by), updated_at = NOW()
            ");
            $stmtGN->execute([$viewCid, $viewTid, $gNotes !== '' ? $gNotes : null, $adminId]);
            // Deixa de estar marcado como PRONTO para o professor poder ajustar e reenviar
            $pdo->prepare("UPDATE lesson_schedule SET submission_status = 'draft' WHERE course_id = ? AND teacher_id = ?")
                ->execute([$viewCid, $viewTid]);
            $feedback = '<div class="alert alert-warning"><strong>Parecer enviado ao professor!</strong> O planejamento voltou para ajuste (não está mais como Pronto) até o professor corrigir e reenviar.</div>';
            $viewCid = 0;
            $viewTid = 0;
            $isDetailView = false;
        }
    }
}

// --- CONFIGURAÇÕES DE PRAZO E VISIBILIDADE ---
$sys = $pdo->query("SELECT planning_open_date, planning_close_date, planning_required FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$openDateVal = $sys['planning_open_date'] ?? '';
$closeDateVal = $sys['planning_close_date'] ?? '';
$isRequiredVal = !empty($sys['planning_required']);

$isDeadlinePassed = (!empty($closeDateVal) && date('Y-m-d') > $closeDateVal);
$visibilityWhere = $isDeadlinePassed
    ? "1=1"
    : "(ls.submission_status = 'ready' OR ls.review_status = 'flagged' OR EXISTS (SELECT 1 FROM planning_course_reviews pcr2 WHERE pcr2.course_id = ls.course_id AND pcr2.teacher_id = ls.teacher_id AND pcr2.general_notes IS NOT NULL AND pcr2.general_notes <> ''))";

$teachersList = $pdo->query("SELECT DISTINCT u.id, u.firstName, u.lastName FROM users u JOIN course_teachers ct ON u.id = ct.teacherId ORDER BY u.firstName ASC")->fetchAll(PDO::FETCH_ASSOC);
$coursesList = $pdo->query("SELECT id, name FROM courses WHERE status = 'Aberto' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$activeExtensions = $pdo->query("
    SELECT pe.*, u.firstName, u.lastName
    FROM planning_extensions pe
    JOIN users u ON pe.teacher_id = u.id
    WHERE pe.extended_until >= CURDATE()
    ORDER BY pe.extended_until ASC
")->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
    .pr-toolbar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
    .pr-btn-outline {
        background: #fff; border: 1px solid #cbd5e1; color: #334155; padding: 8px 13px;
        border-radius: 8px; font-weight: 600; font-size: 0.84rem; cursor: pointer;
        display: inline-flex; align-items: center; gap: 6px; text-decoration: none;
    }
    .pr-btn-outline:hover { border-color: var(--primary-color); color: var(--primary-color); }
    .pr-course-grid {
        display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 14px;
    }
    .pr-course-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px;
        text-decoration: none; color: #0f172a; display: flex; flex-direction: column; gap: 10px;
        transition: all 0.15s ease; box-shadow: 0 1px 3px rgba(15,23,42,0.04);
    }
    .pr-course-card:hover {
        border-color: var(--primary-color); transform: translateY(-2px);
        box-shadow: 0 6px 16px rgba(15,23,42,0.08);
    }
    .pr-status-pill {
        display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px;
        border-radius: 999px; font-size: 0.76rem; font-weight: 700; width: fit-content;
    }
</style>

<div class="content-wrapper">
    <?php if ($isDetailView): ?>
        <?php
        $stmtInfo = $pdo->prepare("
            SELECT c.name AS course_name, u.firstName, u.lastName
            FROM courses c
            JOIN users u ON u.id = ?
            WHERE c.id = ?
            LIMIT 1
        ");
        $stmtInfo->execute([$viewTid, $viewCid]);
        $detailInfo = $stmtInfo->fetch(PDO::FETCH_ASSOC);

        $stmtItems = $pdo->prepare("
            SELECT ls.*
            FROM lesson_schedule ls
            WHERE ls.course_id = ? AND ls.teacher_id = ? AND $visibilityWhere
            ORDER BY ls.start_date ASC
        ");
        $stmtItems->execute([$viewCid, $viewTid]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $pendingInCourse = 0;
        $approvedInCourse = 0;
        $flaggedInCourse = 0;
        foreach ($items as $it) {
            if (($it['review_status'] ?? 'pending') === 'approved') $approvedInCourse++;
            elseif (($it['review_status'] ?? 'pending') === 'flagged') $flaggedInCourse++;
            else $pendingInCourse++;
        }
        $stTD = $pdo->prepare("SELECT COUNT(*) FROM teacher_planning_dates WHERE teacher_id = ?");
        $stTD->execute([$viewTid]);
        $teacherDatesCount = (int)$stTD->fetchColumn();
        $isMissingPlanning = empty($items);
        $isIncompletePlanning = (!$isMissingPlanning && $teacherDatesCount > 0 && count($items) < $teacherDatesCount);
        $isApprovedReadOnly = (!$isMissingPlanning && $approvedInCourse === count($items) && $flaggedInCourse === 0 && $pendingInCourse === 0 && !isset($_GET['reopen']));
        ?>
        <div class="page-header" style="margin-bottom: 16px;">
            <div class="page-title-group">
                <a href="planning_review.php" class="pr-btn-outline" style="margin-bottom:8px;">
                    <i class="fas fa-arrow-left"></i> Voltar para Turmas
                </a>
                <h3 style="margin:0;">
                    <?php echo htmlspecialchars($detailInfo['course_name'] ?? 'Turma'); ?>
                </h3>
                <p style="margin:4px 0 0 0; font-size:0.9rem; color:#475569;">
                    <i class="fas fa-chalkboard-teacher" style="color:var(--primary-color);"></i>
                    Professor(a): <strong><?php echo htmlspecialchars(trim(($detailInfo['firstName'] ?? '') . ' ' . ($detailInfo['lastName'] ?? ''))); ?></strong>
                    <span style="margin:0 8px; color:#cbd5e1;">•</span>
                    <span><?php echo count($items); ?> período(s) • <?php echo $approvedInCourse; ?> aprovado(s) • <?php echo $pendingInCourse; ?> aguardando</span>
                </p>
            </div>
            <div class="pr-toolbar">
                <?php if ($isMissingPlanning): ?>
                    <span class="pr-status-pill" style="background:#fef2f2; color:#b91c1c; padding:8px 14px; font-size:0.84rem;">
                        <i class="fas fa-exclamation-circle"></i> Sem planejamento enviado
                    </span>
                <?php elseif (!empty($items) && $flaggedInCourse > 0): ?>
                    <span class="pr-status-pill" style="background:#fee2e2; color:#b91c1c; padding:8px 14px; font-size:0.84rem;">
                        <i class="fas fa-flag"></i> <?php echo $flaggedInCourse; ?> período(s) apontado(s)
                    </span>
                <?php elseif ($isApprovedReadOnly): ?>
                    <span class="pr-status-pill" style="background:#dcfce7; color:#15803d; padding:8px 14px; font-size:0.84rem;">
                        <i class="fas fa-check-double"></i> Planejamento Aprovado
                    </span>
                    <a href="planning_review.php?view_cid=<?php echo $viewCid; ?>&view_tid=<?php echo $viewTid; ?>&reopen=1" class="pr-btn-outline">
                        <i class="fas fa-redo"></i> Reabrir Revisão
                    </a>
                <?php elseif (!empty($items)): ?>
                    <form method="POST" id="approveCourseAllForm" style="margin:0;">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="approve_course_all">
                        <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
                        <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
                        <button type="submit" class="btn-save" style="background:#16a34a; color:#fff; border:none; cursor:pointer;">
                            <i class="fas fa-check-circle"></i> Aprovar Planejamento
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <?php echo $feedback; ?>

        <?php if ($isIncompletePlanning): ?>
            <div class="alert alert-warning" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <div>
                    <i class="fas fa-exclamation-triangle"></i>
                    <strong>Planejamento incompleto:</strong> O professor enviou <strong><?php echo count($items); ?></strong> de <strong><?php echo $teacherDatesCount; ?></strong> período(s) cadastrado(s) para o semestre.
                </div>
            </div>
        <?php endif; ?>

        <div class="card-box" style="padding:0; overflow:hidden;">
            <div class="table-responsive">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>Período</th>
                            <th>Conteúdo Planejado</th>
                            <th>Situação</th>
                            <?php if (!$isApprovedReadOnly): ?>
                                <th style="text-align:right;">Apontar</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($items)): ?>
                            <tr>
                                <td colspan="<?php echo $isApprovedReadOnly ? 3 : 4; ?>" style="text-align:center; padding:36px; color:#64748b;">
                                    O professor ainda não marcou este planejamento como <strong>Pronto</strong><?php echo $isDeadlinePassed ? '' : ' (e o prazo global ainda não encerrou)'; ?>.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($items as $it):
                                $st = $it['review_status'] ?? 'pending';
                                $stBadge = $st === 'approved'
                                    ? '<span style="background:#dcfce7; color:#15803d; padding:4px 10px; border-radius:999px; font-size:0.78rem; font-weight:700;"><i class="fas fa-check"></i> Em consonância</span>'
                                    : ($st === 'flagged'
                                        ? '<span style="background:#fee2e2; color:#b91c1c; padding:4px 10px; border-radius:999px; font-size:0.78rem; font-weight:700;"><i class="fas fa-flag"></i> Apontado</span>'
                                        : '<span style="background:#fef3c7; color:#b45309; padding:4px 10px; border-radius:999px; font-size:0.78rem; font-weight:700;">Aguardando</span>');
                            ?>
                            <tr style="<?php echo ($st === 'flagged') ? 'background:#fff5f5;' : ''; ?>">
                                <td style="white-space:nowrap;">
                                    <strong><?php echo date('d/m/Y', strtotime($it['start_date'])); ?></strong>
                                    <?php if ($it['end_date'] !== $it['start_date']): ?>
                                        <div style="font-size:0.78rem; color:#64748b;">até <?php echo date('d/m/Y', strtotime($it['end_date'])); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <strong style="color:#0f172a; font-size:0.95rem;"><?php echo htmlspecialchars($it['title']); ?></strong>
                                    <?php if (!empty($it['content'])): ?>
                                        <div style="font-size:0.86rem; color:#475569; margin-top:4px; white-space:pre-line; line-height:1.45;"><?php echo htmlspecialchars($it['content']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;"><?php echo $stBadge; ?></td>
                                <?php if (!$isApprovedReadOnly): ?>
                                    <td style="text-align:right; white-space:nowrap;">
                                        <?php if ($st !== 'flagged'): ?>
                                            <button type="button" onclick="flagSingle(<?php echo $it['id']; ?>)" class="btn-save" style="background:#dc2626; color:#fff; border:none; padding:6px 11px; font-size:0.8rem; cursor:pointer;" title="Apontar que não está em consonância">
                                                <i class="fas fa-flag"></i> Apontar
                                            </button>
                                        <?php else: ?>
                                            <button type="button" onclick="unflagSingle(<?php echo $it['id']; ?>)" class="btn-save" style="background:#f1f5f9; color:#475569; border:1px solid #cbd5e1; padding:6px 11px; font-size:0.8rem; cursor:pointer;" title="Remover apontamento">
                                                Desmarcar
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php
        $stmtGNRead = $pdo->prepare("SELECT general_notes FROM planning_course_reviews WHERE course_id = ? AND teacher_id = ? LIMIT 1");
        $stmtGNRead->execute([$viewCid, $viewTid]);
        $generalNotesVal = $stmtGNRead->fetchColumn() ?: '';
        ?>
        <?php if ($isMissingPlanning): ?>
            <div class="card-box" style="margin-top:18px; border-left:4px solid #dc2626; background:#fef2f2;">
                <h4 style="margin:0 0 8px 0; font-size:0.98rem; color:#991b1b;">
                    <i class="fas fa-bell"></i> Alertar Professor (Planejamento Não Enviado)
                </h4>
                <p style="margin:0 0 10px 0; font-size:0.84rem; color:#7f1d1d;">
                    Nenhuma quinzena ou período foi enviado ainda para esta turma. Envie um alerta para o professor preencher e marcar como <strong>PRONTO</strong>.
                </p>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="send_planning_alert">
                    <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
                    <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
                    <input type="hidden" name="alert_teacher_id" value="<?php echo $viewTid; ?>">
                    <input type="text" name="alert_message" class="form-control" value="<?php echo htmlspecialchars('Favor preencher e enviar o planejamento da turma ' . ($detailInfo['course_name'] ?? '') . '.'); ?>" style="margin-bottom:10px;">
                    <div style="display:flex; justify-content:flex-end;">
                        <button type="submit" class="btn-save" style="background:#dc2626; color:#fff; border:none; padding:9px 18px; cursor:pointer;">
                            <i class="fas fa-bell"></i> Enviar Alerta ao Professor
                        </button>
                    </div>
                </form>
            </div>
        <?php elseif ($isApprovedReadOnly): ?>
            <div class="card-box" style="margin-top:18px; border-left:4px solid #16a34a; background:#f0fdf4;">
                <div style="font-weight:700; color:#15803d; font-size:0.95rem;">
                    <i class="fas fa-check-circle"></i> Este planejamento já está aprovado e em consonância.
                </div>
                <?php if (trim($generalNotesVal) !== ''): ?>
                    <div style="margin-top:8px; font-size:0.86rem; color:#166534; white-space:pre-line;">
                        <strong>Parecer registrado:</strong> <?php echo htmlspecialchars($generalNotesVal); ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="card-box" style="margin-top:18px; border-left:4px solid #6366f1;">
                <h4 style="margin:0 0 8px 0; font-size:0.98rem; color:#0f172a;">
                    <i class="fas fa-comment-alt" style="color:#6366f1;"></i> Parecer Geral da Coordenação
                </h4>
                <p style="margin:0 0 10px 0; font-size:0.84rem; color:#64748b;">
                    Escreva abaixo suas observações gerais sobre os períodos apontados ou sobre o planejamento desta turma.
                </p>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
                    <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
                    <textarea name="general_notes" class="form-control" rows="3" placeholder="Ex: Ajustar os objetivos das quinzenas marcadas em vermelho para alinhar com a mostra final..."><?php echo htmlspecialchars($generalNotesVal); ?></textarea>
                    <div style="margin-top:12px; display:flex; justify-content:flex-end; gap:10px; flex-wrap:wrap;">
                        <?php if ($isIncompletePlanning): ?>
                            <button type="submit" name="action" value="send_planning_alert" form="quickIncompleteAlertForm" class="btn-save" style="background:#dc2626; color:#fff; border:none; padding:9px 18px; cursor:pointer;">
                                <i class="fas fa-bell"></i> Alertar Professor (Incompleto)
                            </button>
                        <?php endif; ?>
                        <?php if ($flaggedInCourse > 0): ?>
                            <button type="submit" name="action" value="save_general_notes" class="btn-save" style="background:#d97706; color:#fff; border:none; padding:9px 18px; cursor:pointer;">
                                <i class="fas fa-undo"></i> Enviar para Revisão
                            </button>
                        <?php else: ?>
                            <button type="submit" name="action" value="approve_course_all" class="btn-save" style="background:#16a34a; color:#fff; border:none; padding:9px 18px; cursor:pointer;">
                                <i class="fas fa-check-circle"></i> Aprovar Planejamento
                            </button>
                        <?php endif; ?>
                    </div>
                </form>
                <?php if ($isIncompletePlanning): ?>
                    <form method="POST" id="quickIncompleteAlertForm" style="display:none;">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="send_planning_alert">
                        <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
                        <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
                        <input type="hidden" name="alert_teacher_id" value="<?php echo $viewTid; ?>">
                        <input type="hidden" name="alert_message" value="<?php echo htmlspecialchars('Seu planejamento da turma ' . ($detailInfo['course_name'] ?? '') . ' está incompleto (' . count($items) . ' de ' . $teacherDatesCount . ' períodos). Favor concluir e enviar.'); ?>">
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($isDeadlinePassed && !$isApprovedReadOnly):
            $stTeacherExt = $pdo->prepare("SELECT extended_until FROM planning_extensions WHERE teacher_id = ? AND extended_until >= CURDATE() ORDER BY extended_until DESC LIMIT 1");
            $stTeacherExt->execute([$viewTid]);
            $teacherActiveExt = $stTeacherExt->fetchColumn() ?: '';
        ?>
            <div class="card-box" style="margin-top:16px; border-left:4px solid #d97706; background:#fffbeb;">
                <h4 style="margin:0 0 6px 0; font-size:0.96rem; color:#92400e;">
                    <i class="fas fa-unlock-alt"></i> Prazo Global Encerrado — Estipular Novo Prazo
                </h4>
                <p style="margin:0 0 12px 0; font-size:0.84rem; color:#78350f;">
                    O prazo global encerrou em <?php echo date('d/m/Y', strtotime($closeDateVal)); ?>.
                    <?php if ($teacherActiveExt !== ''): ?>
                        Este professor já possui liberação ativa até <strong><?php echo date('d/m/Y', strtotime($teacherActiveExt)); ?></strong>.
                    <?php else: ?>
                        Libere uma nova data limite para que o professor consiga editar e reenviar o planejamento.
                    <?php endif; ?>
                </p>
                <form method="POST" style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="grant_extension">
                    <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
                    <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
                    <input type="hidden" name="teacher_id" value="<?php echo $viewTid; ?>">
                    <div style="min-width:170px;">
                        <label style="font-size:0.78rem; font-weight:700; color:#78350f; display:block; margin-bottom:4px;">Liberar até *</label>
                        <input type="date" name="extended_until" class="form-control" required min="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($teacherActiveExt); ?>">
                    </div>
                    <div style="flex:1; min-width:200px;">
                        <label style="font-size:0.78rem; font-weight:700; color:#78350f; display:block; margin-bottom:4px;">Observação (opcional)</label>
                        <input type="text" name="reason" class="form-control" placeholder="Ex: Novo prazo para concluir ou ajustar planejamento">
                    </div>
                    <button type="submit" class="btn-save" style="background:#d97706; color:#fff; border:none; padding:10px 18px; cursor:pointer;">
                        <i class="fas fa-calendar-plus"></i> Liberar Novo Prazo
                    </button>
                </form>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <?php
        // --- VISÃO GERAL: TURMA + PROFESSOR ---
        $filterStatus = $_GET['status'] ?? 'ALL'; // ALL | pending | approved | flagged | not_sent
        $filterTeacher = isset($_GET['tid']) ? (int)$_GET['tid'] : 0;
        $filterCourse = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;

        $sqlGroups = "
            SELECT c.id AS course_id, c.name AS course_name,
                   u.id AS teacher_id, u.firstName, u.lastName,
                   COUNT(ls.id) AS total_items,
                   SUM(CASE WHEN ls.review_status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt,
                   SUM(CASE WHEN ls.review_status = 'approved' THEN 1 ELSE 0 END) AS approved_cnt,
                   SUM(CASE WHEN ls.review_status = 'flagged' THEN 1 ELSE 0 END) AS flagged_cnt,
                   MAX(ls.submitted_at) AS last_submitted_at
            FROM courses c
            JOIN course_teachers ct ON c.id = ct.courseId
            JOIN users u ON ct.teacherId = u.id
            LEFT JOIN lesson_schedule ls
              ON ls.course_id = c.id
             AND ls.teacher_id = u.id
             AND $visibilityWhere
            WHERE c.status = 'Aberto'
            GROUP BY c.id, c.name, u.id, u.firstName, u.lastName
            ORDER BY
                CASE
                    WHEN SUM(CASE WHEN ls.review_status = 'flagged' THEN 1 ELSE 0 END) > 0 THEN 0
                    WHEN SUM(CASE WHEN ls.review_status = 'pending' THEN 1 ELSE 0 END) > 0 THEN 1
                    WHEN COUNT(ls.id) > 0 THEN 2
                    ELSE 3
                END ASC,
                c.name ASC, u.firstName ASC
        ";
        $allGroups = $pdo->query($sqlGroups)->fetchAll(PDO::FETCH_ASSOC);

        $kpiCounts = ['ALL' => 0, 'pending' => 0, 'approved' => 0, 'flagged' => 0];
        $filteredGroups = [];
        foreach ($allGroups as $g) {
            $tot = (int)$g['total_items'];
            $pend = (int)$g['pending_cnt'];
            $app = (int)$g['approved_cnt'];
            $flag = (int)$g['flagged_cnt'];

            if ($flag > 0) $gStatus = 'flagged';
            elseif ($pend > 0) $gStatus = 'pending';
            elseif ($tot > 0 && $app === $tot) $gStatus = 'approved';
            else $gStatus = 'not_sent';

            $g['group_status'] = $gStatus;

            $kpiCounts['ALL']++;
            if (isset($kpiCounts[$gStatus])) $kpiCounts[$gStatus]++;

            if ($filterTeacher > 0 && (int)$g['teacher_id'] !== $filterTeacher) continue;
            if ($filterCourse > 0 && (int)$g['course_id'] !== $filterCourse) continue;
            if ($filterStatus !== 'ALL' && $gStatus !== $filterStatus) continue;

            $filteredGroups[] = $g;
        }
        ?>

        <div class="page-header" style="margin-bottom: 16px;">
            <div class="page-title-group">
                <div>
                    <h3 style="margin:0;">Planejamentos &amp; Prazos</h3>
                    <p style="margin:4px 0 0 0; font-size:0.88rem; color:#64748b;">
                        Escolha uma turma abaixo para visualizar e aprovar o planejamento do professor.
                    </p>
                </div>
            </div>
            <div class="pr-toolbar">
                <button type="button" class="pr-btn-outline" onclick="document.getElementById('deadlineModal').style.display='flex'">
                    <i class="far fa-clock" style="color:#2563eb;"></i> Configurar Prazo
                </button>
                <button type="button" class="pr-btn-outline" onclick="document.getElementById('alertModal').style.display='flex'">
                    <i class="fas fa-bell" style="color:#dc2626;"></i> Alertar Professor
                </button>
                <button type="button" class="pr-btn-outline" onclick="document.getElementById('extensionModal').style.display='flex'">
                    <i class="fas fa-unlock-alt" style="color:#d97706;"></i> Liberar Novo Prazo
                </button>
            </div>
        </div>

        <?php echo $feedback; ?>

        <!-- Faixa compacta de resumo de prazo -->
        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:10px 14px; margin-bottom:16px; font-size:0.83rem; color:#475569; display:flex; flex-wrap:wrap; gap:12px; align-items:center; justify-content:space-between;">
            <div>
                <i class="far fa-calendar-alt" style="color:#2563eb;"></i>
                <strong>Prazo global:</strong>
                <?php if ($openDateVal || $closeDateVal): ?>
                    <?php echo $openDateVal ? date('d/m/Y', strtotime($openDateVal)) : 'Imediato'; ?> até <?php echo $closeDateVal ? date('d/m/Y', strtotime($closeDateVal)) : 'Sem limite'; ?>
                    <?php if ($isDeadlinePassed): ?><span style="color:#b91c1c; font-weight:700;"> (Encerrado)</span><?php endif; ?>
                <?php else: ?>
                    Sempre aberto
                <?php endif; ?>
                <span style="margin:0 8px; color:#cbd5e1;">•</span>
                <span><?php echo $isRequiredVal ? 'Preenchimento obrigatório' : 'Preenchimento opcional'; ?></span>
            </div>
            <?php if (!empty($activeExtensions)): ?>
                <div style="color:#92400e;">
                    <strong>Prazos individuais ativos:</strong>
                    <?php echo implode(' | ', array_map(fn($e) => htmlspecialchars(trim($e['firstName'])) . ' até ' . date('d/m', strtotime($e['extended_until'])), $activeExtensions)); ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- KPI Filter Cards por Turma -->
        <div class="kpi-filter-grid">
            <a href="planning_review.php?status=ALL&tid=<?php echo $filterTeacher; ?>&cid=<?php echo $filterCourse; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'ALL') ? 'active' : ''; ?>">
                <div><div class="kf-label">Todas as Turmas</div><div class="kf-count"><?php echo $kpiCounts['ALL']; ?></div></div>
                <div class="kf-icon" style="background:#f1f5f9; color:#334155;"><i class="fas fa-chalkboard"></i></div>
            </a>
            <a href="planning_review.php?status=pending&tid=<?php echo $filterTeacher; ?>&cid=<?php echo $filterCourse; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'pending') ? 'active' : ''; ?>">
                <div><div class="kf-label">Aguardando Revisão</div><div class="kf-count" style="color:#b45309;"><?php echo $kpiCounts['pending']; ?></div></div>
                <div class="kf-icon" style="background:#fef3c7; color:#b45309;"><i class="fas fa-hourglass-half"></i></div>
            </a>
            <a href="planning_review.php?status=approved&tid=<?php echo $filterTeacher; ?>&cid=<?php echo $filterCourse; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'approved') ? 'active' : ''; ?>">
                <div><div class="kf-label">Aprovadas</div><div class="kf-count" style="color:#15803d;"><?php echo $kpiCounts['approved']; ?></div></div>
                <div class="kf-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-check-circle"></i></div>
            </a>
            <a href="planning_review.php?status=flagged&tid=<?php echo $filterTeacher; ?>&cid=<?php echo $filterCourse; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'flagged') ? 'active' : ''; ?>">
                <div><div class="kf-label">Com Ajustes</div><div class="kf-count" style="color:#b91c1c;"><?php echo $kpiCounts['flagged']; ?></div></div>
                <div class="kf-icon" style="background:#fee2e2; color:#b91c1c;"><i class="fas fa-exclamation-triangle"></i></div>
            </a>
        </div>

        <!-- Filtros -->
        <form method="GET" class="unified-filter-bar">
            <input type="hidden" name="status" value="<?php echo htmlspecialchars($filterStatus); ?>">
            <div style="flex:1; min-width:200px;">
                <select name="tid" class="form-control" onchange="this.form.submit()" style="width:100%;">
                    <option value="0">Todos os Professores</option>
                    <?php foreach ($teachersList as $tl): ?>
                        <option value="<?php echo $tl['id']; ?>" <?php echo ($filterTeacher === (int)$tl['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars(trim($tl['firstName'] . ' ' . $tl['lastName'])); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="flex:1; min-width:200px;">
                <select name="cid" class="form-control" onchange="this.form.submit()" style="width:100%;">
                    <option value="0">Todas as Turmas</option>
                    <?php foreach ($coursesList as $cl): ?>
                        <option value="<?php echo $cl['id']; ?>" <?php echo ($filterCourse === (int)$cl['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cl['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($filterStatus !== 'ALL' || $filterTeacher > 0 || $filterCourse > 0): ?>
                <a href="planning_review.php" class="btn-save" style="background:#f1f5f9; color:#475569; text-decoration:none; padding:9px 14px;"><i class="fas fa-times"></i> Limpar</a>
            <?php endif; ?>
        </form>

        <!-- Grid de Turmas e Professores -->
        <?php if (empty($filteredGroups)): ?>
            <div class="card-box" style="text-align:center; padding:42px; color:#64748b;">
                Nenhuma turma encontrada para este filtro.
            </div>
        <?php else:
            $notSentTotal = 0;
            foreach ($filteredGroups as $fg) {
                if ($fg['group_status'] === 'not_sent') $notSentTotal++;
            }
        ?>
            <?php if ($notSentTotal > 0): ?>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px; padding:10px 14px; background:#fff; border:1px solid #e2e8f0; border-radius:10px;">
                    <label style="display:inline-flex; align-items:center; gap:8px; font-size:0.86rem; font-weight:600; color:#334155; cursor:pointer; margin:0;">
                        <input type="checkbox" id="chkAllNotSent" onchange="toggleAllNotSent(this.checked)">
                        <span>Selecionar todos não enviados (<?php echo $notSentTotal; ?>)</span>
                    </label>
                    <button type="button" id="btnBulkNotSentAlert" onclick="openBulkNotSentAlertModal()" class="btn-save" style="display:none; background:#dc2626; color:#fff; border:none; padding:7px 14px; font-size:0.82rem; cursor:pointer;">
                        <i class="fas fa-bell"></i> Alertar Selecionados (<span id="notSentSelCount">0</span>)
                    </button>
                </div>
            <?php endif; ?>

            <div class="pr-course-grid">
                <?php foreach ($filteredGroups as $g):
                    $st = $g['group_status'];
                    $tot = (int)$g['total_items'];
                    $pend = (int)$g['pending_cnt'];
                    $app = (int)$g['approved_cnt'];
                    $flag = (int)$g['flagged_cnt'];

                    if ($st === 'flagged') {
                        $pill = '<span class="pr-status-pill" style="background:#fee2e2; color:#b91c1c;"><i class="fas fa-flag"></i> Ajuste necessário (' . $flag . ')</span>';
                    } elseif ($st === 'pending') {
                        $pill = '<span class="pr-status-pill" style="background:#fef3c7; color:#b45309;"><i class="fas fa-hourglass-half"></i> Aguardando revisão (' . $pend . ')</span>';
                    } elseif ($st === 'approved') {
                        $pill = '<span class="pr-status-pill" style="background:#dcfce7; color:#15803d;"><i class="fas fa-check-circle"></i> Aprovado (' . $app . ')</span>';
                    } else {
                        $pill = '<span class="pr-status-pill" style="background:#f1f5f9; color:#64748b;"><i class="far fa-clock"></i> Não enviado</span>';
                    }
                    $cardUrl = 'planning_review.php?view_cid=' . (int)$g['course_id'] . '&view_tid=' . (int)$g['teacher_id'];
                ?>
                <div class="pr-course-card" style="cursor:pointer;" onclick="if (!event.target.closest('.no-card-nav')) window.location.href='<?php echo $cardUrl; ?>';">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:8px;">
                        <div style="display:flex; align-items:flex-start; gap:10px;">
                            <?php if ($st === 'not_sent'): ?>
                                <label class="no-card-nav" style="margin:2px 0 0 0; cursor:pointer; display:inline-flex; align-items:center;" title="Marcar para enviar alerta">
                                    <input type="checkbox" class="not-sent-chk" value="<?php echo (int)$g['teacher_id'] . '|' . htmlspecialchars($g['course_name'], ENT_QUOTES); ?>" onchange="updateNotSentAlertBtn()">
                                </label>
                            <?php endif; ?>
                            <div>
                                <div style="font-weight:700; font-size:1rem; color:#0f172a;"><?php echo htmlspecialchars($g['course_name']); ?></div>
                                <div style="font-size:0.85rem; color:#475569; margin-top:3px;">
                                    <i class="fas fa-user-tie" style="color:var(--primary-color);"></i>
                                    <?php echo htmlspecialchars(trim($g['firstName'] . ' ' . $g['lastName'])); ?>
                                </div>
                            </div>
                        </div>
                        <i class="fas fa-chevron-right" style="color:#94a3b8; margin-top:4px;"></i>
                    </div>
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-top:auto;">
                        <?php echo $pill; ?>
                        <?php if ($tot > 0): ?>
                            <span style="font-size:0.78rem; color:#64748b; font-weight:600;"><?php echo $tot; ?> período(s)</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Form auxiliar aprovação / apontamento unitário -->
<form method="POST" id="singleActionForm" style="display:none;">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" id="singleActionType" value="approve_single">
    <input type="hidden" name="view_cid" value="<?php echo $viewCid; ?>">
    <input type="hidden" name="view_tid" value="<?php echo $viewTid; ?>">
    <input type="hidden" name="schedule_id" id="singleActionId" value="">
</form>

<!-- Modal Configurar Prazo Global -->
<div id="deadlineModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#0f172a;"><i class="far fa-clock" style="color:#2563eb;"></i> Prazo Global &amp; Obrigatoriedade</h3>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="save_global_deadline">
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:12px;">
                <div>
                    <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Abertura</label>
                    <input type="date" name="planning_open_date" class="form-control" value="<?php echo htmlspecialchars($openDateVal); ?>">
                </div>
                <div>
                    <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Fechamento</label>
                    <input type="date" name="planning_close_date" class="form-control" value="<?php echo htmlspecialchars($closeDateVal); ?>">
                </div>
            </div>
            <label style="display:inline-flex; align-items:center; gap:6px; font-size:0.86rem; font-weight:600; color:#1e293b; cursor:pointer; margin-bottom:16px;">
                <input type="checkbox" name="planning_required" value="1" <?php echo $isRequiredVal ? 'checked' : ''; ?>>
                <span>Planejamento obrigatório para professores</span>
            </label>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('deadlineModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save btn-primary" style="flex:1;">Salvar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Alertar Professor -->
<div id="alertModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#0f172a;"><i class="fas fa-bell" style="color:#dc2626;"></i> Alertar Professor (Planejamento)</h3>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="send_planning_alert">
            <div style="margin-bottom:12px;">
                <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Destinatário</label>
                <select name="alert_teacher_id" class="form-control" style="width:100%;">
                    <option value="0">Todos que ainda não enviaram</option>
                    <?php foreach ($teachersList as $tl): ?>
                        <option value="<?php echo $tl['id']; ?>"><?php echo htmlspecialchars(trim($tl['firstName'] . ' ' . $tl['lastName'])); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:16px;">
                <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Recado (opcional)</label>
                <input type="text" name="alert_message" class="form-control" placeholder="Ex: Favor concluir o planejamento até sexta">
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('alertModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background:#dc2626; color:#fff; flex:1;">Enviar Alerta</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Liberar Novo Prazo Individual -->
<div id="extensionModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#0f172a;"><i class="fas fa-unlock-alt" style="color:#d97706;"></i> Liberar Novo Prazo (Individual)</h3>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="grant_extension">
            <div style="margin-bottom:12px;">
                <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Professor</label>
                <select name="teacher_id" class="form-control" required style="width:100%;">
                    <option value="">-- Selecione --</option>
                    <?php foreach ($teachersList as $tl): ?>
                        <option value="<?php echo $tl['id']; ?>"><?php echo htmlspecialchars(trim($tl['firstName'] . ' ' . $tl['lastName'])); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="margin-bottom:16px;">
                <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Liberar até</label>
                <input type="date" name="extended_until" class="form-control" required min="<?php echo date('Y-m-d'); ?>">
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('extensionModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background:#d97706; color:#fff; flex:1;">Autorizar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Alerta em Massa para Turmas Não Enviadas -->
<div id="bulkNotSentAlertModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#991b1b;"><i class="fas fa-bell"></i> Alertar Turmas Selecionadas</h3>
        <p style="font-size:0.86rem; color:#475569; margin-bottom:12px;">
            Será enviado um alerta no sininho e no painel inicial dos professores das <strong id="bulkNotSentModalCount">0</strong> turma(s) marcada(s).
        </p>
        <form method="POST" id="bulkNotSentAlertForm">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="send_planning_alert_bulk">
            <div id="bulkNotSentHiddenInputs"></div>
            <div style="margin-bottom:16px;">
                <label style="font-size:0.82rem; font-weight:700; display:block; margin-bottom:4px;">Mensagem do alerta (opcional)</label>
                <input type="text" name="alert_message" class="form-control" value="Favor preencher e enviar o planejamento pendente dentro do prazo">
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('bulkNotSentAlertModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background:#dc2626; color:#fff; flex:1;">Enviar Alertas</button>
            </div>
        </form>
    </div>
</div>

<script>
function toggleAllNotSent(checked) {
    document.querySelectorAll('.not-sent-chk').forEach(c => { c.checked = checked; });
    updateNotSentAlertBtn();
}
function updateNotSentAlertBtn() {
    const chks = document.querySelectorAll('.not-sent-chk:checked');
    const cnt = chks.length;
    const lbl = document.getElementById('notSentSelCount');
    const btn = document.getElementById('btnBulkNotSentAlert');
    const allChk = document.getElementById('chkAllNotSent');
    const totalChks = document.querySelectorAll('.not-sent-chk').length;
    if (lbl) lbl.textContent = cnt;
    if (btn) btn.style.display = cnt > 0 ? 'inline-flex' : 'none';
    if (allChk && totalChks > 0) allChk.checked = (cnt === totalChks);
}
function openBulkNotSentAlertModal() {
    const chks = document.querySelectorAll('.not-sent-chk:checked');
    if (chks.length === 0) return;
    const container = document.getElementById('bulkNotSentHiddenInputs');
    const countEl = document.getElementById('bulkNotSentModalCount');
    if (countEl) countEl.textContent = chks.length;
    if (container) {
        container.innerHTML = '';
        chks.forEach(c => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'alert_targets[]';
            inp.value = c.value;
            container.appendChild(inp);
        });
    }
    document.getElementById('bulkNotSentAlertModal').style.display = 'flex';
}
function flagSingle(id) {
    document.getElementById('singleActionType').value = 'flag_item';
    document.getElementById('singleActionId').value = id;
    document.getElementById('singleActionForm').submit();
}
function unflagSingle(id) {
    document.getElementById('singleActionType').value = 'unflag_item';
    document.getElementById('singleActionId').value = id;
    document.getElementById('singleActionForm').submit();
}
<?php if (!$isDetailView && $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
if (window.history && window.history.replaceState) {
    window.history.replaceState(null, '', 'planning_review.php');
}
<?php endif; ?>
</script>

<?php include '../includes/admin_footer.php'; ?>
