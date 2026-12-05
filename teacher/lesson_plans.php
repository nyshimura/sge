<?php
// teacher/lesson_plans.php
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/attendance_helper.php';

checkLogin();
checkRole(['teacher', 'admin', 'superadmin']);

ensureAcademicContentSchema($pdo);
ensureAcademicCalendarSchema($pdo);
ensurePlanningGovernanceSchema($pdo);

$teacherId = (int)$_SESSION['user_id'];
$feedback = '';

// Carrega o Calendário do Ano Letivo Ativo + Prazo de Planejamento
$calSettings = [];
try {
    $calSettings = $pdo->query("SELECT active_academic_year, academic_year_start, academic_year_end, semester1_end, semester2_start, planning_open_date, planning_close_date FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {}
$activeAcYear = !empty($calSettings['active_academic_year']) ? (int)$calSettings['active_academic_year'] : (int)date('Y');
$calYearStart = !empty($calSettings['academic_year_start']) ? $calSettings['academic_year_start'] : "$activeAcYear-01-01";
$calYearEnd   = !empty($calSettings['academic_year_end']) ? $calSettings['academic_year_end'] : "$activeAcYear-12-31";
$calSem1End   = !empty($calSettings['semester1_end']) ? $calSettings['semester1_end'] : "$activeAcYear-06-30";
$calSem2Start = !empty($calSettings['semester2_start']) ? $calSettings['semester2_start'] : "$activeAcYear-07-01";

$todayStr = date('Y-m-d');
$planOpenDate = $calSettings['planning_open_date'] ?? null;
$planCloseDate = $calSettings['planning_close_date'] ?? null;

$stmtExt = $pdo->prepare("SELECT extended_until FROM planning_extensions WHERE teacher_id = ? AND extended_until >= ? ORDER BY extended_until DESC LIMIT 1");
$stmtExt->execute([$teacherId, $todayStr]);
$activeExtUntil = $stmtExt->fetchColumn() ?: null;

$canEditPlanning = true;
$deadlineStatusText = 'Prazo de planejamento aberto.';
if ($planOpenDate && $todayStr < $planOpenDate) {
    $canEditPlanning = ($activeExtUntil !== null);
    $deadlineStatusText = 'O período de planejamento abre em ' . date('d/m/Y', strtotime($planOpenDate)) . '.';
} elseif ($planCloseDate && $todayStr > $planCloseDate) {
    if ($activeExtUntil) {
        $canEditPlanning = true;
        $deadlineStatusText = 'Prazo global encerrado, mas você possui autorização até ' . date('d/m/Y', strtotime($activeExtUntil)) . '.';
    } else {
        $canEditPlanning = false;
        $deadlineStatusText = 'Prazo encerrado em ' . date('d/m/Y', strtotime($planCloseDate)) . '. Solicite autorização à coordenação para um novo prazo.';
    }
} elseif ($planCloseDate) {
    $deadlineStatusText = 'Prazo aberto até ' . date('d/m/Y', strtotime($planCloseDate)) . '.';
}

// Cursos do professor
$stmtC = $pdo->prepare("SELECT DISTINCT c.id, c.name, c.schedule_json FROM courses c INNER JOIN course_teachers ct ON c.id = ct.courseId WHERE ct.teacherId = ? AND c.status = 'Aberto' ORDER BY c.name ASC");
$stmtC->execute([$teacherId]);
$myCourses = $stmtC->fetchAll(PDO::FETCH_ASSOC);
$coursesById = [];
foreach ($myCourses as $mc) {
    $coursesById[(int)$mc['id']] = $mc;
}

// Turma ativa (sempre 1 turma por vez no modo turma-a-turma)
$activeCourseId = isset($_REQUEST['cid']) ? (int)$_REQUEST['cid'] : 0;
if ($activeCourseId <= 0 || !isset($coursesById[$activeCourseId])) {
    $activeCourseId = !empty($myCourses) ? (int)$myCourses[0]['id'] : 0;
}

$semPreset = $_REQUEST['sem'] ?? ((int)date('m') <= 6 ? 'S1' : 'S2');
$schedMode = $_REQUEST['mode'] ?? '';

function executeSavePlanning(PDO $pdo, int $teacherId, int $targetCid, bool $canEditPlanning, array $post): array {
    if (!$canEditPlanning) {
        return ['ok' => false, 'type' => 'error', 'message' => '<strong>Prazo encerrado!</strong> Você só pode salvar alterações com autorização da coordenação.'];
    }
    $selectedPeriods = $post['selected_periods'] ?? [];
    $title = trim($post['title'] ?? '');
    $content = trim($post['content'] ?? '');
    $saveToBank = isset($post['save_to_bank']);
    $existingPlanId = !empty($post['preset_plan_id']) ? (int)$post['preset_plan_id'] : null;
    $confirmMultiApply = isset($post['confirm_multi_apply']);

    if ($targetCid <= 0) {
        return ['ok' => false, 'type' => 'error', 'message' => 'Nenhuma turma selecionada.'];
    }
    if ($title === '' || $content === '') {
        return ['ok' => false, 'type' => 'error', 'message' => 'Informe o Tema / Título e o Conteúdo do planejamento.'];
    }
    if (empty($selectedPeriods)) {
        return ['ok' => false, 'type' => 'error', 'message' => 'Marque ao menos uma data na tabela à esquerda.'];
    }
    if (count($selectedPeriods) > 1 && !$confirmMultiApply) {
        return ['ok' => false, 'type' => 'warning', 'message' => '<strong>Proteção ativada:</strong> Confirme antes de aplicar o mesmo conteúdo em várias datas.'];
    }

    try {
        $pdo->beginTransaction();
        $planIdToUse = $existingPlanId;
        $newModel = null;
        if ($saveToBank && !$planIdToUse) {
            $insBank = $pdo->prepare("INSERT INTO lesson_plans (teacher_id, course_id, title, content, created_at) VALUES (?, ?, ?, ?, NOW())");
            $insBank->execute([$teacherId, $targetCid, $title, $content]);
            $planIdToUse = (int)$pdo->lastInsertId();
            $newModel = ['id' => $planIdToUse, 'title' => $title, 'content' => $content];
        }

        $stmtFindExisting = $pdo->prepare("SELECT id FROM lesson_schedule WHERE teacher_id = ? AND course_id = ? AND start_date = ? AND end_date = ? LIMIT 1");
        $updSched = $pdo->prepare("
            UPDATE lesson_schedule
            SET plan_id = ?, period_type = ?, period_label = ?, title = ?, content = ?, review_status = 'pending', admin_notes = NULL
            WHERE id = ? AND teacher_id = ?
        ");
        $insSched = $pdo->prepare("
            INSERT INTO lesson_schedule (teacher_id, course_id, plan_id, period_type, period_label, start_date, end_date, title, content, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");

        $savedRanges = [];
        foreach ($selectedPeriods as $rawPer) {
            $parts = explode('|', $rawPer);
            if (count($parts) < 3) continue;
            $pStart = $parts[0];
            $pEnd = $parts[1];
            $pLabel = $parts[2];
            $pType = in_array($parts[3] ?? '', ['aula', 'semanal', 'quinzenal'], true) ? $parts[3] : 'semanal';

            $stmtFindExisting->execute([$teacherId, $targetCid, $pStart, $pEnd]);
            $existingId = $stmtFindExisting->fetchColumn();
            if ($existingId) {
                $updSched->execute([$planIdToUse, $pType, $pLabel, $title, $content, (int)$existingId, $teacherId]);
            } else {
                $insSched->execute([$teacherId, $targetCid, $planIdToUse, $pType, $pLabel, $pStart, $pEnd, $title, $content]);
            }
            $savedRanges[] = $pStart . '|' . $pEnd;
        }
        $pdo->commit();
        return [
            'ok' => true,
            'type' => 'success',
            'message' => '<strong>Rascunho salvo!</strong> Quando todas as quinzenas desta turma estiverem preenchidas, clique em <strong>Marcar Turma como PRONTO</strong>.',
            'saved_ranges' => $savedRanges,
            'title' => $title,
            'content' => $content,
            'plan_id' => $planIdToUse ?: '',
            'new_model' => $newModel
        ];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'type' => 'error', 'message' => 'Erro ao salvar: ' . htmlspecialchars($e->getMessage())];
    }
}

function renderSavedSchedulesCardBody(array $savedSchedules, string $courseName, int $activeCourseId): string {
    ob_start();
    ?>
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
        <div style="display:flex; align-items:center; gap:10px;">
            <?php if (!empty($savedSchedules)): ?>
                <input type="checkbox" onclick="toggleAllSavedSched(this.checked)" title="Selecionar todos os planejamentos">
            <?php endif; ?>
            <h4 style="margin:0; color:#0f172a;">Planejamento de <?php echo htmlspecialchars($courseName); ?> (<?php echo count($savedSchedules); ?>)</h4>
        </div>
        <button type="button" id="btnBulkDelSched" onclick="deleteSelectedSchedulesBulk()" style="display:none; background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; padding:6px 12px; border-radius:8px; font-size:0.8rem; font-weight:700; cursor:pointer;">
            <i class="fas fa-trash"></i> Excluir Selecionados (<span id="bulkSchedDelCount">0</span>)
        </button>
    </div>
    <?php if (empty($savedSchedules)): ?>
        <p style="margin:0; color:#64748b; font-size:0.88rem;">Importe as datas acima, clique em uma quinzena/semana à esquerda, preencha o conteúdo à direita e clique em Salvar.</p>
    <?php else: ?>
        <div style="display:flex; flex-direction:column; gap:10px;">
            <?php foreach ($savedSchedules as $ss):
                $rev = $ss['review_status'] ?? 'pending';
                $isReady = (($ss['submission_status'] ?? 'draft') === 'ready');
                $subPill = $isReady
                    ? '<span style="background:#e0f2fe; color:#0369a1; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700;">Pronto / Enviado</span>'
                    : '<span style="background:#f1f5f9; color:#475569; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700;">Rascunho (só você vê)</span>';
                $revPill = $rev === 'approved'
                    ? '<span style="background:#dcfce7; color:#15803d; padding:2px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-check"></i> Planejamento Aprovado</span>'
                    : ($rev === 'flagged'
                        ? '<span style="background:#fee2e2; color:#b91c1c; padding:2px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-flag"></i> Ajuste necessário</span>'
                        : ($isReady ? '<span style="background:#fef3c7; color:#b45309; padding:2px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;">Aguardando revisão</span>' : ''));
            ?>
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:12px 14px; border:1px solid <?php echo ($rev === 'flagged') ? '#fecaca' : (($rev === 'approved') ? '#bbf7d0' : '#e2e8f0'); ?>; background:<?php echo ($rev === 'flagged') ? '#fff5f5' : '#fff'; ?>; border-radius:10px;">
                    <div style="display:flex; gap:10px; align-items:flex-start;">
                        <input type="checkbox" class="saved-sched-chk" value="<?php echo $ss['id']; ?>" onchange="updateSavedSchedCount()" style="margin-top:4px;">
                        <div>
                            <span style="font-size:0.82rem; font-weight:700; color:#5b21b6; font-variant-numeric:tabular-nums;">
                                <?php echo date('d/m/Y', strtotime($ss['start_date'])); ?>
                                <?php if ($ss['end_date'] !== $ss['start_date']) echo ' – ' . date('d/m/Y', strtotime($ss['end_date'])); ?>
                            </span>
                            <span style="margin-left:6px;"><?php echo $subPill; ?></span>
                            <?php if ($revPill): ?><span style="margin-left:4px;"><?php echo $revPill; ?></span><?php endif; ?>
                            <div style="font-weight:700; color:#0f172a; margin-top:4px;"><?php echo htmlspecialchars($ss['title']); ?></div>
                            <?php if (!empty($ss['content'])): ?>
                                <div style="font-size:0.85rem; color:#475569; margin-top:2px; white-space:pre-line;"><?php echo htmlspecialchars($ss['content']); ?></div>
                            <?php endif; ?>
                            <?php if (!empty($ss['admin_notes'])): ?>
                                <div style="margin-top:6px; padding:6px 10px; border-radius:6px; background:#fef2f2; border:1px solid #fecaca; font-size:0.8rem; color:#991b1b;">
                                    <strong>Coordenação:</strong> <?php echo htmlspecialchars($ss['admin_notes']); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <form method="POST" id="delSchedForm_<?php echo $ss['id']; ?>" style="margin:0;">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="delete_schedule">
                        <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
                        <input type="hidden" name="schedule_id" value="<?php echo $ss['id']; ?>">
                        <button type="button" onclick="sgeConfirmModal('Remover planejamento?', 'Deseja excluir este item do planejamento?', () => document.getElementById('delSchedForm_<?php echo $ss['id']; ?>').submit())" style="border:1px solid #fecaca; background:#fef2f2; color:#b91c1c; padding:6px 9px; border-radius:6px; cursor:pointer;" title="Excluir">
                            <i class="fas fa-trash"></i>
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif;
    return ob_get_clean();
}

// --- ENDPOINT AJAX PARA SALVAR SEM RECARREGAR A PÁGINA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax']) && ($_POST['action'] ?? '') === 'save_planning') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrfToken()) {
        echo json_encode(['ok' => false, 'type' => 'error', 'message' => 'Token de segurança inválido.']);
        exit;
    }
    $res = executeSavePlanning($pdo, $teacherId, $activeCourseId, $canEditPlanning, $_POST);
    if ($res['ok']) {
        $stOne = $pdo->prepare("
            SELECT COUNT(*) as total,
                   SUM(CASE WHEN submission_status = 'draft' THEN 1 ELSE 0 END) as draft_cnt,
                   SUM(CASE WHEN submission_status = 'ready' THEN 1 ELSE 0 END) as ready_cnt,
                   SUM(CASE WHEN review_status = 'approved' THEN 1 ELSE 0 END) as approved_cnt,
                   SUM(CASE WHEN review_status = 'flagged' THEN 1 ELSE 0 END) as flagged_cnt
            FROM lesson_schedule
            WHERE teacher_id = ? AND course_id = ?
        ");
        $stOne->execute([$teacherId, $activeCourseId]);
        $stats = $stOne->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'draft_cnt' => 0, 'ready_cnt' => 0, 'approved_cnt' => 0, 'flagged_cnt' => 0];

        $stmtSched = $pdo->prepare("
            SELECT ls.*, c.name as course_name
            FROM lesson_schedule ls
            JOIN courses c ON ls.course_id = c.id
            WHERE ls.teacher_id = ? AND ls.course_id = ?
            ORDER BY ls.start_date ASC
        ");
        $stmtSched->execute([$teacherId, $activeCourseId]);
        $savedSchedules = $stmtSched->fetchAll(PDO::FETCH_ASSOC);

        $res['course_stats'] = [
            'course_id' => $activeCourseId,
            'total' => (int)$stats['total'],
            'draft_cnt' => (int)$stats['draft_cnt'],
            'ready_cnt' => (int)$stats['ready_cnt'],
            'approved_cnt' => (int)$stats['approved_cnt'],
            'flagged_cnt' => (int)$stats['flagged_cnt'],
        ];
        $res['saved_schedules_html'] = renderSavedSchedulesCardBody($savedSchedules, $coursesById[$activeCourseId]['name'], $activeCourseId);
    }
    echo json_encode($res);
    exit;
}

$pageTitle = "Planejamento de Aulas";
include '../includes/teacher_header.php';

// --- PROCESSAMENTO POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Token de segurança inválido.</div>';
    } else {
        $action = $_POST['action'];

        // A. Importar Datas do Semestre (acumulativo)
        if ($action === 'import_dates') {
            if (!in_array($schedMode, ['aula', 'semanal', 'quinzenal'], true)) {
                $feedback = '<div class="card-box" style="background:#fef3c7; color:#92400e; border-color:#fde68a; padding:14px;">Escolha se deseja importar <strong>Por Quinzena</strong>, <strong>Por Semana</strong> ou <strong>Por Dia de Aula</strong>.</div>';
            } else {
                if ($semPreset === 'S1') {
                    $impStart = $calYearStart; $impEnd = $calSem1End;
                } elseif ($semPreset === 'S2') {
                    $impStart = $calSem2Start; $impEnd = $calYearEnd;
                } elseif ($semPreset === 'ALL') {
                    $impStart = $calYearStart; $impEnd = $calYearEnd;
                } else {
                    $impStart = $_POST['start'] ?? $calYearStart;
                    $impEnd   = $_POST['end'] ?? $calYearEnd;
                }

                $refCourse = ($activeCourseId > 0 && isset($coursesById[$activeCourseId])) ? $coursesById[$activeCourseId] : null;
                $generated = getAcademicPeriodsExcludingRecess($pdo, $impStart, $impEnd, $schedMode, $refCourse);

                $insDate = $pdo->prepare("
                    INSERT IGNORE INTO teacher_planning_dates (teacher_id, period_type, period_label, start_date, end_date, created_at)
                    VALUES (?, ?, ?, ?, ?, NOW())
                ");
                $added = 0;
                foreach ($generated as $g) {
                    $insDate->execute([$teacherId, $schedMode, $g['label'], $g['start_date'], $g['end_date']]);
                    if ($insDate->rowCount() > 0) $added++;
                }
                $feedback = "<div class='card-box' style='background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;'><strong>$added nova(s) data(s)</strong> importada(s) e acrescentada(s) à sua lista!</div>";
            }
        }
        // B. Editar / Personalizar uma data importada
        elseif ($action === 'edit_imported_date') {
            $did = (int)($_POST['date_id'] ?? 0);
            $newStart = $_POST['new_start_date'] ?? '';
            $newEnd   = $_POST['new_end_date'] ?? '';
            if ($did > 0 && $newStart !== '' && $newEnd !== '' && $newStart <= $newEnd) {
                $newLabel = date('d/m', strtotime($newStart)) . ' a ' . date('d/m', strtotime($newEnd));
                $pdo->prepare("UPDATE teacher_planning_dates SET start_date = ?, end_date = ?, period_label = ?, period_type = 'personalizado' WHERE id = ? AND teacher_id = ?")
                    ->execute([$newStart, $newEnd, $newLabel, $did, $teacherId]);
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;">Período personalizado com sucesso!</div>';
            } else {
                $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Datas inválidas.</div>';
            }
        }
        // C. Excluir uma data importada
        elseif ($action === 'delete_imported_date') {
            $did = (int)($_POST['date_id'] ?? 0);
            if ($did > 0) {
                $pdo->prepare("DELETE FROM teacher_planning_dates WHERE id = ? AND teacher_id = ?")->execute([$did, $teacherId]);
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;">Data removida da lista.</div>';
            }
        }
        // C2. Excluir datas importadas em massa
        elseif ($action === 'delete_imported_dates_bulk') {
            $dIds = array_values(array_filter(array_map('intval', $_POST['date_ids'] ?? []), fn($v) => $v > 0));
            if (!empty($dIds)) {
                $ph = implode(',', array_fill(0, count($dIds), '?'));
                $stmtDelBulk = $pdo->prepare("DELETE FROM teacher_planning_dates WHERE teacher_id = ? AND id IN ($ph)");
                $stmtDelBulk->execute(array_merge([$teacherId], $dIds));
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;"><strong>' . count($dIds) . ' período(s)</strong> removido(s) da lista de datas.</div>';
            }
        }
        // D. Adicionar data manual
        elseif ($action === 'add_custom_date') {
            $cStart = $_POST['custom_start_date'] ?? '';
            $cEnd   = $_POST['custom_end_date'] ?? '';
            if ($cStart !== '' && $cEnd !== '' && $cStart <= $cEnd) {
                $cLabel = date('d/m', strtotime($cStart)) . ' a ' . date('d/m', strtotime($cEnd));
                $pdo->prepare("INSERT IGNORE INTO teacher_planning_dates (teacher_id, period_type, period_label, start_date, end_date, created_at) VALUES (?, 'personalizado', ?, ?, ?, NOW())")
                    ->execute([$teacherId, $cLabel, $cStart, $cEnd]);
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;">Período personalizado acrescentado!</div>';
            }
        }
        // E. Salvar Planejamento na Turma Ativa (como Rascunho)
        elseif ($action === 'save_planning') {
            $res = executeSavePlanning($pdo, $teacherId, $activeCourseId, $canEditPlanning, $_POST);
            if ($res['ok']) {
                $feedback = "<div class='card-box' style='background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;'>{$res['message']}</div>";
            } elseif ($res['type'] === 'warning') {
                $feedback = "<div class='card-box' style='background:#fef3c7; color:#92400e; border-color:#fde68a; padding:14px;'>{$res['message']}</div>";
            } else {
                $feedback = "<div class='card-box' style='background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;'>{$res['message']}</div>";
            }
        }
        // F. Excluir item salvo do planejamento
        elseif ($action === 'delete_schedule') {
            $sid = (int)($_POST['schedule_id'] ?? 0);
            if (!$canEditPlanning) {
                $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Prazo encerrado. Exclusão bloqueada sem autorização.</div>';
            } elseif ($sid > 0) {
                $pdo->prepare("DELETE FROM lesson_schedule WHERE id = ? AND teacher_id = ?")->execute([$sid, $teacherId]);
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;">Item removido do planejamento.</div>';
            }
        }
        // F2. Excluir múltiplos itens salvos do planejamento
        elseif ($action === 'delete_schedules_bulk') {
            $sIds = array_values(array_filter(array_map('intval', $_POST['schedule_ids'] ?? []), fn($v) => $v > 0));
            if (!$canEditPlanning) {
                $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Prazo encerrado. Exclusão bloqueada sem autorização.</div>';
            } elseif (!empty($sIds)) {
                $ph = implode(',', array_fill(0, count($sIds), '?'));
                $stmtDelS = $pdo->prepare("DELETE FROM lesson_schedule WHERE teacher_id = ? AND id IN ($ph)");
                $stmtDelS->execute(array_merge([$teacherId], $sIds));
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;"><strong>' . count($sIds) . ' planejamento(s)</strong> excluído(s).</div>';
            }
        }
        // G. Marcar ESTA TURMA como PRONTO
        elseif ($action === 'mark_course_ready') {
            if (!$canEditPlanning) {
                $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Prazo encerrado. Solicite autorização à coordenação para enviar.</div>';
            } elseif ($activeCourseId > 0) {
                $updReady = $pdo->prepare("UPDATE lesson_schedule SET submission_status = 'ready', submitted_at = NOW() WHERE teacher_id = ? AND course_id = ? AND submission_status = 'draft'");
                $updReady->execute([$teacherId, $activeCourseId]);
                $pdo->prepare("UPDATE planning_alerts SET status = 'resolved' WHERE teacher_id = ? AND status = 'pending'")->execute([$teacherId]);
                $feedback = '<div class="card-box" style="background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;"><strong>Turma marcada como PRONTA!</strong> A coordenação já pode revisar e aprovar este planejamento. Você também pode copiá-lo para outras turmas.</div>';
            }
        }
        // H. Copiar planejamento desta turma para outras turmas (sempre entra como RASCUNHO na turma destino)
        elseif ($action === 'copy_to_courses') {
            if (!$canEditPlanning) {
                $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Prazo encerrado. Solicite autorização à coordenação para importar para outras turmas.</div>';
            } else {
                $targetCids = array_values(array_unique(array_filter(array_map('intval', $_POST['target_course_ids'] ?? []), fn($v) => $v > 0 && $v !== $activeCourseId)));
                $overwriteExisting = isset($_POST['overwrite_existing']);
                if (empty($targetCids)) {
                    $feedback = '<div class="card-box" style="background:#fef3c7; color:#92400e; border-color:#fde68a; padding:14px;">Selecione ao menos uma turma de destino.</div>';
                } elseif (!$overwriteExisting) {
                    $feedback = '<div class="card-box" style="background:#fef3c7; color:#92400e; border-color:#fde68a; padding:14px;">Marque a opção <strong>Substituir períodos já preenchidos na turma destino</strong> para confirmar a importação.</div>';
                } else {
                    $stmtSrc = $pdo->prepare("SELECT * FROM lesson_schedule WHERE teacher_id = ? AND course_id = ? ORDER BY start_date ASC");
                    $stmtSrc->execute([$teacherId, $activeCourseId]);
                    $srcItems = $stmtSrc->fetchAll(PDO::FETCH_ASSOC);

                    if (empty($srcItems)) {
                        $feedback = '<div class="card-box" style="background:#fef3c7; color:#92400e; border-color:#fde68a; padding:14px;">Esta turma ainda não possui itens de planejamento para copiar.</div>';
                    } else {
                        try {
                            $pdo->beginTransaction();
                            $stmtChkDup = $pdo->prepare("SELECT id FROM lesson_schedule WHERE teacher_id = ? AND course_id = ? AND start_date = ? AND end_date = ? LIMIT 1");
                            $stmtUpdCopy = $pdo->prepare("
                                UPDATE lesson_schedule
                                SET plan_id = ?, period_type = ?, period_label = ?, title = ?, content = ?, submission_status = 'draft', review_status = 'pending', admin_notes = NULL
                                WHERE id = ? AND teacher_id = ?
                            ");
                            $stmtInsCopy = $pdo->prepare("
                                INSERT INTO lesson_schedule (teacher_id, course_id, plan_id, period_type, period_label, start_date, end_date, title, content, submission_status, review_status, created_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft', 'pending', NOW())
                            ");
                            $copiedCount = 0;
                            $skippedCount = 0;
                            foreach ($targetCids as $tCid) {
                                foreach ($srcItems as $si) {
                                    $pTypeCopy = in_array($si['period_type'] ?? '', ['aula', 'semanal', 'quinzenal'], true) ? $si['period_type'] : 'semanal';
                                    $stmtChkDup->execute([$teacherId, $tCid, $si['start_date'], $si['end_date']]);
                                    $existingTargetId = $stmtChkDup->fetchColumn();
                                    if ($existingTargetId === false) {
                                        $stmtInsCopy->execute([
                                            $teacherId, $tCid, $si['plan_id'] ?: null, $pTypeCopy, $si['period_label'],
                                            $si['start_date'], $si['end_date'], $si['title'], $si['content']
                                        ]);
                                        $copiedCount++;
                                    } elseif ($overwriteExisting) {
                                        $stmtUpdCopy->execute([
                                            $si['plan_id'] ?: null, $pTypeCopy, $si['period_label'],
                                            $si['title'], $si['content'], (int)$existingTargetId, $teacherId
                                        ]);
                                        $copiedCount++;
                                    } else {
                                        $skippedCount++;
                                    }
                                }
                            }
                            $pdo->commit();
                            $skipNote = $skippedCount > 0 ? " ($skippedCount já existente(s) mantido(s))." : '';
                            $feedback = "<div class='card-box' style='background:#ecfdf5; color:#166534; border-color:#bbf7d0; padding:14px;'><strong>$copiedCount período(s)</strong> importado(s) como <strong>Rascunho</strong> para " . count($targetCids) . " turma(s)!$skipNote Entre em cada turma para revisar e marcar como <strong>PRONTO</strong>.</div>";
                        } catch (Exception $e) {
                            if ($pdo->inTransaction()) $pdo->rollBack();
                            $feedback = '<div class="card-box" style="background:#fef2f2; color:#991b1b; border-color:#fecaca; padding:14px;">Erro ao importar para outras turmas: ' . htmlspecialchars($e->getMessage()) . '</div>';
                        }
                    }
                }
            }
        }
    }
}

// --- CARREGAMENTO DE DADOS ---
$activeTab = ($_GET['tab'] ?? 'planning') === 'logs' ? 'logs' : 'planning';

// Dashboard de status de planejamento por turma
$courseDashStats = [];
$stmtDash = $pdo->prepare("
    SELECT course_id,
           COUNT(*) as total,
           SUM(CASE WHEN submission_status = 'draft' THEN 1 ELSE 0 END) as draft_cnt,
           SUM(CASE WHEN submission_status = 'ready' THEN 1 ELSE 0 END) as ready_cnt,
           SUM(CASE WHEN review_status = 'approved' THEN 1 ELSE 0 END) as approved_cnt,
           SUM(CASE WHEN review_status = 'flagged' THEN 1 ELSE 0 END) as flagged_cnt
    FROM lesson_schedule
    WHERE teacher_id = ?
    GROUP BY course_id
");
$stmtDash->execute([$teacherId]);
foreach ($stmtDash->fetchAll(PDO::FETCH_ASSOC) as $ds) {
    $courseDashStats[(int)$ds['course_id']] = $ds;
}

// Datas importadas persistentes do professor
$stmtDates = $pdo->prepare("SELECT * FROM teacher_planning_dates WHERE teacher_id = ? ORDER BY start_date ASC, end_date ASC");
$stmtDates->execute([$teacherId]);
$periods = $stmtDates->fetchAll(PDO::FETCH_ASSOC);

// Modelos salvos para reutilização
$stmtPlans = $pdo->prepare("SELECT id, title, content FROM lesson_plans WHERE teacher_id = ? ORDER BY created_at DESC");
$stmtPlans->execute([$teacherId]);
$savedModels = $stmtPlans->fetchAll(PDO::FETCH_ASSOC);

// Planejamentos salvos APENAS da turma ativa
$savedSchedules = [];
if ($activeCourseId > 0) {
    $stmtSched = $pdo->prepare("
        SELECT ls.*, c.name as course_name
        FROM lesson_schedule ls
        JOIN courses c ON ls.course_id = c.id
        WHERE ls.teacher_id = ? AND ls.course_id = ?
        ORDER BY ls.start_date ASC
    ");
    $stmtSched->execute([$teacherId, $activeCourseId]);
    $savedSchedules = $stmtSched->fetchAll(PDO::FETCH_ASSOC);
}

$revCounts = ['approved' => 0, 'pending' => 0, 'flagged' => 0];
$draftCount = 0;
$readyCount = 0;
$plannedDatesMap = [];
$plannedContentMap = [];
foreach ($savedSchedules as $ss) {
    if (($ss['submission_status'] ?? 'draft') === 'ready') $readyCount++;
    else $draftCount++;
    $st = $ss['review_status'] ?? 'pending';
    if (isset($revCounts[$st])) $revCounts[$st]++;
    $k = $ss['start_date'] . '|' . $ss['end_date'];
    if (!isset($plannedDatesMap[$k]) || $st === 'flagged') {
        $plannedDatesMap[$k] = $st;
    }
    if (!isset($plannedContentMap[$k])) {
        $plannedContentMap[$k] = [
            'title' => $ss['title'],
            'content' => $ss['content'],
            'plan_id' => $ss['plan_id'] ?? ''
        ];
    }
}

// Histórico de Aulas Registradas
$logs = [];
if ($activeTab === 'logs') {
    $sqlLogs = "SELECT ll.*, c.name as course_name
                FROM lesson_logs ll
                JOIN courses c ON ll.course_id = c.id
                WHERE ll.teacher_id = :tid";
    $paramsLogs = [':tid' => $teacherId];
    if ($activeCourseId > 0) {
        $sqlLogs .= " AND ll.course_id = :cid";
        $paramsLogs[':cid'] = $activeCourseId;
    }
    $sqlLogs .= " ORDER BY ll.lesson_date DESC LIMIT 60";
    $stmtLogs = $pdo->prepare($sqlLogs);
    $stmtLogs->execute($paramsLogs);
    $logs = $stmtLogs->fetchAll(PDO::FETCH_ASSOC);
}
?>

<style>
    .lp-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
    .lp-tab {
        padding: 9px 18px; border-radius: 999px; border: 1px solid #e2e8f0; background: #fff;
        color: #475569; font-weight: 600; font-size: 0.88rem; text-decoration: none;
    }
    .lp-tab.active { background: var(--primary-color); border-color: var(--primary-color); color: #fff; }
    .course-dash-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 12px; margin-bottom: 18px; }
    .course-dash-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 13px 15px;
        text-decoration: none; color: #0f172a; transition: all 0.15s ease; display: flex; flex-direction: column; gap: 6px;
    }
    .course-dash-card:hover { border-color: var(--primary-color); transform: translateY(-2px); }
    .course-dash-card.active { border: 2px solid var(--primary-color); background: #faf5ff; box-shadow: 0 3px 10px rgba(142, 68, 173, 0.12); }
    .planner-split { display: grid; grid-template-columns: 360px 1fr; gap: 18px; align-items: start; }
    @media (max-width: 900px) { .planner-split { grid-template-columns: 1fr; } }
    .dates-table-wrap {
        border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; background: #fff; max-height: 440px; overflow-y: auto;
    }
    .dates-table { width: 100%; border-collapse: collapse; font-size: 0.82rem; }
    .dates-table th {
        background: #f8fafc; color: #475569; font-size: 0.72rem; text-transform: uppercase;
        padding: 9px 6px; border-bottom: 1px solid #e2e8f0; text-align: left; position: sticky; top: 0; z-index: 2;
    }
    .dates-table td { padding: 8px 6px; border-bottom: 1px solid #f1f5f9; font-variant-numeric: tabular-nums; }
    .dates-table tr.is-planned { background: #faf5ff; }
    .dates-table tr.is-flagged { background: #fee2e2 !important; }
    .dates-table tr.is-flagged:hover { background: #fecaca !important; }
    .dates-table tr:hover { background: #f8fafc; }
    .plan-badge {
        display: inline-block; background: #f3e8ff; color: #7e22ce; padding: 3px 9px;
        border-radius: 999px; font-size: 0.74rem; font-weight: 700;
    }
    .btn-mini-icon {
        background: none; border: none; padding: 3px 5px; cursor: pointer; font-size: 0.8rem; color: #64748b;
    }
    .btn-mini-icon:hover { color: #0f172a; }
</style>

<div class="page-container">
    <div class="section-header" style="margin-top:0; flex-wrap:wrap; gap:10px;">
        <h3 class="section-title"><i class="fas fa-book" style="color: var(--primary-color);"></i> Planejamento de Aulas</h3>
        <div class="lp-tabs">
            <a href="lesson_plans.php?tab=planning&cid=<?php echo $activeCourseId; ?>" class="lp-tab <?php echo $activeTab === 'planning' ? 'active' : ''; ?>">
                <i class="fas fa-calendar-alt"></i> Planejamento por Turma
            </a>
            <a href="lesson_plans.php?tab=logs&cid=<?php echo $activeCourseId; ?>" class="lp-tab <?php echo $activeTab === 'logs' ? 'active' : ''; ?>">
                <i class="fas fa-history"></i> Aulas Registradas
            </a>
        </div>
    </div>

    <div id="ajaxFeedbackArea"><?php echo $feedback; ?></div>

    <!-- DASHBOARD DE STATUS DAS TURMAS -->
    <div style="margin-bottom:8px; font-size:0.82rem; font-weight:700; color:#475569; text-transform:uppercase; letter-spacing:0.03em;">
        Minhas Turmas — Painel de Acompanhamento
    </div>
    <div class="course-dash-grid">
        <?php foreach ($myCourses as $mc):
            $cid = (int)$mc['id'];
            $ds = $courseDashStats[$cid] ?? ['total' => 0, 'draft_cnt' => 0, 'ready_cnt' => 0, 'approved_cnt' => 0, 'flagged_cnt' => 0];
            $tot = (int)$ds['total'];
            $isAct = ($cid === $activeCourseId);

            if ($tot === 0) {
                $pill = '<span style="background:#f1f5f9; color:#64748b; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;">Sem planejamento</span>';
            } elseif ((int)$ds['flagged_cnt'] > 0) {
                $pill = '<span style="background:#fee2e2; color:#b91c1c; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-flag"></i> Ajustar (' . (int)$ds['flagged_cnt'] . ')</span>';
            } elseif ((int)$ds['approved_cnt'] === $tot && (int)$ds['draft_cnt'] === 0) {
                $pill = '<span style="background:#dcfce7; color:#15803d; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-check-circle"></i> Aprovado (' . $tot . ')</span>';
            } elseif ((int)$ds['draft_cnt'] > 0) {
                $pill = '<span style="background:#fef3c7; color:#b45309; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;">Rascunho (' . $tot . ')</span>';
            } else {
                $pill = '<span style="background:#e0f2fe; color:#0369a1; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-paper-plane"></i> Pronto / Em revisão (' . $tot . ')</span>';
            }
        ?>
            <a href="lesson_plans.php?tab=<?php echo $activeTab; ?>&cid=<?php echo $cid; ?>" class="course-dash-card <?php echo $isAct ? 'active' : ''; ?>" data-course-id="<?php echo $cid; ?>">
                <strong style="font-size:0.94rem; color:#0f172a;"><?php echo htmlspecialchars($mc['name']); ?></strong>
                <div class="course-dash-pill"><?php echo $pill; ?></div>
            </a>
        <?php endforeach; ?>
    </div>

    <?php if ($activeTab === 'planning'): ?>
        <?php if ($activeCourseId <= 0): ?>
            <div class="card-box" style="text-align:center; padding:36px; color:#64748b;">Você ainda não possui turmas abertas atribuídas.</div>
        <?php else: ?>
            <!-- Banner da Turma Ativa + Prazo + Ações (PRONTO / Copiar) -->
            <div style="background:<?php echo $canEditPlanning ? '#f3e8ff' : '#fef2f2'; ?>; border:1px solid <?php echo $canEditPlanning ? '#e9d5ff' : '#fecaca'; ?>; color:<?php echo $canEditPlanning ? '#5b21b6' : '#991b1b'; ?>; padding:12px 16px; border-radius:10px; font-size:0.84rem; margin-bottom:14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <div style="font-weight:700; font-size:0.95rem; margin-bottom:2px;">
                        <i class="fas fa-chalkboard"></i> Turma selecionada: <?php echo htmlspecialchars($coursesById[$activeCourseId]['name']); ?>
                    </div>
                    <span><i class="fas fa-calendar-check"></i> Calendário <?php echo $activeAcYear; ?> (<?php echo date('d/m', strtotime($calYearStart)); ?>–<?php echo date('d/m', strtotime($calYearEnd)); ?>)</span>
                    <span style="margin:0 6px;">•</span>
                    <span><i class="fas <?php echo $canEditPlanning ? 'fa-unlock' : 'fa-lock'; ?>"></i> <?php echo htmlspecialchars($deadlineStatusText); ?></span>
                </div>
                <div id="courseBannerActions" data-can-copy="<?php echo (count($myCourses) > 1 && $canEditPlanning) ? '1' : '0'; ?>" data-can-edit="<?php echo $canEditPlanning ? '1' : '0'; ?>" style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <?php if (!empty($savedSchedules) && count($myCourses) > 1 && $canEditPlanning): ?>
                        <button type="button" onclick="openCopyCoursesModal()" style="background:#fff; color:#5b21b6; border:1px solid #c4b5fd; padding:7px 12px; border-radius:999px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                            <i class="fas fa-copy"></i> Copiar para Outras Turmas
                        </button>
                    <?php endif; ?>
                    <?php if ($draftCount > 0 && $canEditPlanning): ?>
                        <form method="POST" id="markReadyForm" style="margin:0;">
                            <?php echo csrfField(); ?>
                            <input type="hidden" name="action" value="mark_course_ready">
                            <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
                            <button type="button" onclick="sgeConfirmModal('Marcar turma como PRONTA?', 'O planejamento desta turma será enviado para a coordenação revisar e aprovar.', () => document.getElementById('markReadyForm').submit(), false)" style="background:#16a34a; color:#fff; border:none; padding:7px 14px; border-radius:999px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                <i class="fas fa-paper-plane"></i> Marcar Turma como PRONTO (<?php echo $draftCount; ?>)
                            </button>
                        </form>
                    <?php elseif ($readyCount > 0 && $draftCount === 0): ?>
                        <span style="background:#dcfce7; color:#15803d; padding:5px 11px; border-radius:999px; font-weight:700; font-size:0.78rem;">
                            <i class="fas fa-check-double"></i> Turma Pronta / Enviada
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <?php
            $stmtCourseReview = $pdo->prepare("SELECT general_notes FROM planning_course_reviews WHERE course_id = ? AND teacher_id = ? LIMIT 1");
            $stmtCourseReview->execute([$activeCourseId, $teacherId]);
            $courseGeneralNotes = $stmtCourseReview->fetchColumn() ?: '';
            if (trim($courseGeneralNotes) !== ''):
            ?>
            <div style="background:#fffbeb; border:1px solid #fde68a; border-left:4px solid #d97706; color:#92400e; padding:12px 16px; border-radius:10px; font-size:0.86rem; margin-bottom:14px;">
                <div style="font-weight:700; margin-bottom:4px;"><i class="fas fa-comment-alt"></i> Parecer Geral da Coordenação:</div>
                <div style="white-space:pre-line; color:#78350f;"><?php echo htmlspecialchars($courseGeneralNotes); ?></div>
            </div>
            <?php endif; ?>

            <!-- Barra Superior: Importar Datas -->
            <div class="card-box" style="padding:14px 18px; margin-bottom:18px;">
                <form method="POST" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="import_dates">
                    <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">

                    <div style="min-width:185px;">
                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:4px;">1. Semestre / Período</label>
                        <select name="sem" id="semPresetSelect" onchange="toggleCustomDates()" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-weight:600;">
                            <option value="S1" <?php echo ($semPreset === 'S1') ? 'selected' : ''; ?>>1º Semestre (<?php echo date('d/m', strtotime($calYearStart)) . ' – ' . date('d/m', strtotime($calSem1End)); ?>)</option>
                            <option value="S2" <?php echo ($semPreset === 'S2') ? 'selected' : ''; ?>>2º Semestre (<?php echo date('d/m', strtotime($calSem2Start)) . ' – ' . date('d/m', strtotime($calYearEnd)); ?>)</option>
                            <option value="ALL" <?php echo ($semPreset === 'ALL') ? 'selected' : ''; ?>>Ano Letivo Completo</option>
                            <option value="CUSTOM" <?php echo ($semPreset === 'CUSTOM') ? 'selected' : ''; ?>>Personalizado</option>
                        </select>
                    </div>

                    <div id="customDatesBox" style="display:<?php echo ($semPreset === 'CUSTOM') ? 'flex' : 'none'; ?>; gap:8px; align-items:flex-end;">
                        <div>
                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:4px;">Início</label>
                            <input type="date" name="start" value="<?php echo htmlspecialchars($calYearStart); ?>" style="padding:7px; border:1px solid #cbd5e1; border-radius:8px;">
                        </div>
                        <div>
                            <label style="display:block; font-size:0.78rem; font-weight:700; color:#475569; margin-bottom:4px;">Fim</label>
                            <input type="date" name="end" value="<?php echo htmlspecialchars($calYearEnd); ?>" style="padding:7px; border:1px solid #cbd5e1; border-radius:8px;">
                        </div>
                    </div>

                    <div style="min-width:230px;">
                        <label style="display:block; font-size:0.78rem; font-weight:700; color:#5b21b6; margin-bottom:4px;">2. Importar datas deste semestre por:</label>
                        <select name="mode" style="width:100%; padding:8px 10px; border:1px solid #d8b4fe; background:#faf5ff; border-radius:8px; font-weight:600;">
                            <option value="">-- Escolha: Quinzena ou Semana --</option>
                            <option value="quinzenal">Por Quinzena (Quinzenal)</option>
                            <option value="semanal">Por Semana (Semanal)</option>
                            <option value="aula">Por Dia de Aula</option>
                        </select>
                    </div>

                    <button type="submit" class="btn-primary" style="padding:9px 16px; display:inline-flex; align-items:center; gap:6px;">
                        <i class="fas fa-download"></i> Importar Datas
                    </button>
                </form>
            </div>

            <!-- Área Principal: Esquerda (Datas) + Direita (Conteúdo da Turma Ativa) -->
            <form method="POST" id="savePlanningForm">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="save_planning">
                <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">

                <div class="planner-split">
                    <!-- ESQUERDA: Datas Importadas / Personalizadas -->
                    <div class="card-box" style="padding:14px; margin:0;">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:6px; margin-bottom:8px;">
                            <strong style="font-size:0.88rem; color:#0f172a;">Datas (<?php echo count($periods); ?>)</strong>
                            <div style="display:flex; gap:6px; align-items:center;">
                                <button type="button" id="btnBulkDelDates" onclick="deleteSelectedDatesBulk()" style="display:none; background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; padding:4px 8px; border-radius:6px; font-size:0.75rem; font-weight:700; cursor:pointer;">
                                    <i class="fas fa-trash"></i> Excluir (<span id="bulkDateDelCount">0</span>)
                                </button>
                                <button type="button" onclick="openAddCustomDateModal()" style="background:#f3e8ff; color:#6b21a8; border:1px solid #d8b4fe; padding:4px 9px; border-radius:6px; font-size:0.76rem; font-weight:700; cursor:pointer;">
                                    + Data Manual
                                </button>
                            </div>
                        </div>
                        <div class="dates-table-wrap">
                            <table class="dates-table">
                                <thead>
                                    <tr>
                                        <th width="26"><input type="checkbox" onclick="toggleAllPeriods(this.checked)" title="Marcar todos"></th>
                                        <th>Data Inicial</th>
                                        <th>Data Final</th>
                                        <th width="52"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($periods)): ?>
                                        <tr><td colspan="4" style="text-align:center; padding:28px 14px; color:#64748b;">Escolha acima <strong>Por Quinzena</strong> ou <strong>Por Semana</strong> e clique em <strong>Importar Datas</strong>.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($periods as $per):
                                            $val = $per['start_date'] . '|' . $per['end_date'] . '|' . $per['period_label'] . '|' . $per['period_type'];
                                            $kRange = $per['start_date'] . '|' . $per['end_date'];
                                            $revSt = $plannedDatesMap[$kRange] ?? null;
                                            $isPlanned = ($revSt !== null);
                                            $savedInfo = $plannedContentMap[$kRange] ?? null;
                                            $rangeLabel = date('d/m/Y', strtotime($per['start_date'])) . ($per['end_date'] !== $per['start_date'] ? ' – ' . date('d/m/Y', strtotime($per['end_date'])) : '');
                                        ?>
                                        <tr class="<?php echo ($revSt === 'flagged') ? 'is-flagged' : ($isPlanned ? 'is-planned' : ''); ?>"
                                            data-range-key="<?php echo htmlspecialchars($kRange, ENT_QUOTES); ?>"
                                            data-range-label="<?php echo htmlspecialchars($rangeLabel, ENT_QUOTES); ?>"
                                            data-saved="<?php echo $savedInfo ? htmlspecialchars(json_encode($savedInfo), ENT_QUOTES) : ''; ?>">
                                            <td><input type="checkbox" name="selected_periods[]" value="<?php echo htmlspecialchars($val); ?>" data-date-id="<?php echo $per['id']; ?>" class="period-chk" onchange="updatePeriodCheckCount()"></td>
                                            <td onclick="selectSinglePeriodRow(this.parentElement)" style="cursor:pointer;" title="Clique para preencher ou editar este período">
                                                <?php echo date('d/m/Y', strtotime($per['start_date'])); ?>
                                                <div class="period-status-badge" style="margin-top:2px;">
                                                <?php if ($revSt === 'approved'): ?>
                                                    <span style="background:#dcfce7; color:#15803d; padding:1px 6px; border-radius:999px; font-size:0.68rem; font-weight:700;"><i class="fas fa-check"></i> Aprovado</span>
                                                <?php elseif ($revSt === 'flagged'): ?>
                                                    <span style="background:#fee2e2; color:#b91c1c; padding:1px 6px; border-radius:999px; font-size:0.68rem; font-weight:700;"><i class="fas fa-flag"></i> Ajustar</span>
                                                <?php elseif ($isPlanned): ?>
                                                    <span style="background:#dcfce7; color:#15803d; padding:1px 6px; border-radius:999px; font-size:0.68rem; font-weight:700;"><i class="fas fa-check"></i> Preenchido</span>
                                                <?php endif; ?>
                                                </div>
                                            </td>
                                            <td onclick="selectSinglePeriodRow(this.parentElement)" style="cursor:pointer;" title="Clique para preencher ou editar este período"><?php echo date('d/m/Y', strtotime($per['end_date'])); ?></td>
                                            <td style="text-align:right; white-space:nowrap;">
                                                <button type="button" class="btn-mini-icon" title="Personalizar datas" onclick="openEditDateModal(<?php echo $per['id']; ?>, '<?php echo $per['start_date']; ?>', '<?php echo $per['end_date']; ?>')">
                                                    <i class="fas fa-pen"></i>
                                                </button>
                                                <button type="button" class="btn-mini-icon" style="color:#dc2626;" title="Excluir data" onclick="deleteImportedDate(<?php echo $per['id']; ?>)">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- DIREITA: Conteúdo da Turma Ativa -->
                    <div class="card-box" style="margin:0;">
                        <div id="editingPeriodBanner" style="display:none; background:#eff6ff; border:1px solid #bfdbfe; color:#1e40af; padding:10px 12px; border-radius:8px; margin-bottom:14px; justify-content:space-between; align-items:center; gap:8px; font-size:0.85rem;">
                            <span><i class="fas fa-edit"></i> <strong id="editingPeriodLabel">Editando período</strong></span>
                            <button type="button" onclick="clearEditorSelection()" style="background:#fff; border:1px solid #93c5fd; color:#1d4ed8; padding:4px 10px; border-radius:6px; font-size:0.78rem; font-weight:600; cursor:pointer;">Limpar / Novo</button>
                        </div>

                        <?php if (!empty($savedModels)): ?>
                        <div style="margin-bottom:14px;">
                            <label style="display:block; font-size:0.84rem; font-weight:700; color:#581c87; margin-bottom:6px;">
                                <i class="fas fa-magic"></i> Reutilizar um modelo salvo (opcional):
                            </label>
                            <select name="preset_plan_id" onchange="applyPresetModel(this)" style="width:100%; padding:9px 12px; border:1px solid #d8b4fe; border-radius:8px; background:#faf5ff; font-size:0.9rem;">
                                <option value="">-- Escolher modelo salvo para preencher abaixo --</option>
                                <?php foreach ($savedModels as $sm): ?>
                                    <option value="<?php echo $sm['id']; ?>" data-title="<?php echo htmlspecialchars($sm['title'], ENT_QUOTES); ?>" data-content="<?php echo htmlspecialchars($sm['content'], ENT_QUOTES); ?>">
                                        <?php echo htmlspecialchars($sm['title']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.84rem; font-weight:700; color:#0f172a; margin-bottom:5px;">Tema / Conhecimento / Objetivo *</label>
                            <input type="text" name="title" id="planTitleInput" required placeholder="Ex: Fundamentos e Sequência Coreográfica" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box; font-size:0.94rem;">
                        </div>

                        <div style="margin-bottom:12px;">
                            <label style="display:block; font-size:0.84rem; font-weight:700; color:#0f172a; margin-bottom:5px;">Conteúdo / Procedimentos Didáticos / Atividades *</label>
                            <textarea name="content" id="planContentInput" rows="5" required placeholder="Descreva os conteúdos, exercícios, músicas ou critérios do período marcado..." style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box; font-family:inherit; font-size:0.9rem;"></textarea>
                        </div>

                        <div id="multiPeriodGuardBox" style="display:none; margin-top:12px; padding:12px; background:#fffbeb; border:1px solid #fde68a; border-radius:8px; font-size:0.84rem; color:#92400e;">
                            <div style="font-weight:700; margin-bottom:6px;"><i class="fas fa-shield-alt"></i> Proteção: <span id="multiGuardCount">0</span> datas marcadas</div>
                            <div style="margin-bottom:8px;">Para evitar aplicar o mesmo conteúdo em várias quinzenas por engano, deixe apenas <strong>1 data marcada</strong> para editar ou confirme abaixo:</div>
                            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:700; cursor:pointer; color:#78350f; margin:0;">
                                <input type="checkbox" name="confirm_multi_apply" id="confirmMultiApplyChk" value="1" onchange="updateSaveBtnState()">
                                <span>Sim, quero aplicar este mesmo conteúdo em todas as datas marcadas</span>
                            </label>
                        </div>

                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:14px;">
                            <label style="display:inline-flex; align-items:center; gap:6px; font-size:0.82rem; color:#475569; cursor:pointer; margin:0;">
                                <input type="checkbox" name="save_to_bank" value="1" checked>
                                <span>Guardar também como modelo reutilizável</span>
                            </label>
                            <button type="submit" id="btnSavePlanning" class="btn-primary" style="padding:11px 22px; <?php echo !$canEditPlanning ? 'opacity:0.5; cursor:not-allowed;' : ''; ?>" <?php echo !$canEditPlanning ? 'disabled' : ''; ?>>
                                <i class="fas fa-save"></i> <?php echo $canEditPlanning ? 'Salvar na Turma' : 'Prazo Encerrado'; ?>
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            <!-- Lista de Planejamentos já lançados nesta turma -->
            <div class="card-box" id="savedSchedulesCard" style="margin-top:22px;">
                <?php echo renderSavedSchedulesCardBody($savedSchedules, $coursesById[$activeCourseId]['name'], $activeCourseId); ?>
            </div>
        <?php endif; ?>

    <?php else: ?>
        <?php if (empty($logs)): ?>
            <div class="card-box" style="text-align:center; padding:42px; color:#64748b;">
                <i class="fas fa-clipboard-list fa-3x" style="opacity:0.25; margin-bottom:12px;"></i>
                <p style="margin:0;">Nenhuma aula com conteúdo registrado ainda para esta turma.</p>
            </div>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:12px;">
                <?php foreach ($logs as $lg): ?>
                    <div class="card-box" style="margin:0; padding:16px 20px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:8px; margin-bottom:6px;">
                            <div>
                                <span class="plan-badge"><?php echo htmlspecialchars($lg['course_name']); ?></span>
                                <strong style="margin-left:8px; color:#0f172a; font-size:1rem;"><?php echo htmlspecialchars($lg['title']); ?></strong>
                            </div>
                            <span style="font-size:0.82rem; color:#64748b; font-variant-numeric:tabular-nums;">
                                <i class="far fa-calendar"></i> <?php echo date('d/m/Y', strtotime($lg['lesson_date'])); ?>
                            </span>
                        </div>
                        <?php if (!empty($lg['content'])): ?>
                            <p style="margin:6px 0 10px 0; font-size:0.88rem; color:#475569; white-space:pre-line;"><?php echo htmlspecialchars($lg['content']); ?></p>
                        <?php endif; ?>
                        <a href="attendance.php?cid=<?php echo $lg['course_id']; ?>&date=<?php echo $lg['lesson_date']; ?>" style="font-size:0.8rem; color:var(--primary-color); font-weight:600; text-decoration:none;">
                            <i class="fas fa-edit"></i> Editar na Chamada
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Modal Copiar Planejamento para Outras Turmas -->
<div id="copyCoursesModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card-box" style="max-width:440px; width:100%; margin:0; padding:24px;">
        <h3 style="margin:0 0 8px 0; color:#0f172a;"><i class="fas fa-copy" style="color:var(--primary-color);"></i> Copiar para Outras Turmas</h3>
        <p style="margin:0 0 14px 0; font-size:0.85rem; color:#475569;">
            Os períodos desta turma serão copiados como <strong>Rascunho</strong> para as turmas marcadas abaixo. Depois, entre em cada turma para revisar e marcar como <strong>PRONTO</strong>.
        </p>
        <form method="POST" id="copyCoursesForm">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="copy_to_courses">
            <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
            <div style="max-height:180px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:8px; padding:10px; background:#f8fafc; display:flex; flex-direction:column; gap:8px; margin-bottom:12px;">
                <?php foreach ($myCourses as $mc): if ((int)$mc['id'] === $activeCourseId) continue; ?>
                    <label style="display:flex; align-items:center; gap:8px; font-size:0.88rem; cursor:pointer; margin:0;">
                        <input type="checkbox" name="target_course_ids[]" value="<?php echo $mc['id']; ?>" class="copy-target-chk">
                        <span><?php echo htmlspecialchars($mc['name']); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <label id="overwriteExistingLabel" style="display:flex; align-items:center; gap:8px; font-size:0.84rem; color:#475569; cursor:pointer; margin:0 0 12px 0; padding:8px 10px; border:1px solid #e2e8f0; border-radius:8px; background:#fff;">
                <input type="checkbox" name="overwrite_existing" id="overwriteExistingChk" value="1">
                <span>Substituir períodos já preenchidos na turma destino *</span>
            </label>
            <div id="copyModalError" style="display:none; background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; border-radius:8px; padding:8px 10px; font-size:0.82rem; font-weight:600; margin-bottom:12px;"></div>
            <div style="display:flex; gap:10px;">
                <button type="button" onclick="document.getElementById('copyCoursesModal').style.display='none'" style="flex:1; padding:10px; border:none; border-radius:8px; background:#e2e8f0; cursor:pointer; font-weight:600;">Cancelar</button>
                <button type="submit" class="btn-primary" style="flex:1;">Importar Rascunhos</button>
            </div>
        </form>
    </div>
</div>

<!-- Form auxiliar para excluir data importada -->
<form method="POST" id="deleteImportedDateForm" style="display:none;">
    <?php echo csrfField(); ?>
    <input type="hidden" name="action" value="delete_imported_date">
    <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
    <input type="hidden" name="date_id" id="deleteDateIdInput" value="">
</form>

<!-- Modal Personalizar Data -->
<div id="editDateModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card-box" style="max-width:380px; width:100%; margin:0; padding:22px;">
        <h3 style="margin:0 0 12px 0; color:#0f172a;">Personalizar Período</h3>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="edit_imported_date">
            <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
            <input type="hidden" name="date_id" id="editDateIdInput" value="">
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Data Inicial</label>
                <input type="date" name="new_start_date" id="editDateStartInput" required style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box;">
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Data Final</label>
                <input type="date" name="new_end_date" id="editDateEndInput" required style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box;">
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" onclick="document.getElementById('editDateModal').style.display='none'" style="flex:1; padding:9px; border:none; border-radius:8px; background:#e2e8f0; cursor:pointer; font-weight:600;">Cancelar</button>
                <button type="submit" class="btn-primary" style="flex:1;">Salvar</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Adicionar Data Manual -->
<div id="addDateModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card-box" style="max-width:380px; width:100%; margin:0; padding:22px;">
        <h3 style="margin:0 0 12px 0; color:#0f172a;">Adicionar Data Manual</h3>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="add_custom_date">
            <input type="hidden" name="cid" value="<?php echo $activeCourseId; ?>">
            <div style="margin-bottom:10px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Data Inicial</label>
                <input type="date" name="custom_start_date" required style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box;">
            </div>
            <div style="margin-bottom:16px;">
                <label style="display:block; font-size:0.82rem; font-weight:600; margin-bottom:4px;">Data Final</label>
                <input type="date" name="custom_end_date" required style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; box-sizing:border-box;">
            </div>
            <div style="display:flex; gap:10px;">
                <button type="button" onclick="document.getElementById('addDateModal').style.display='none'" style="flex:1; padding:9px; border:none; border-radius:8px; background:#e2e8f0; cursor:pointer; font-weight:600;">Cancelar</button>
                <button type="submit" class="btn-primary" style="flex:1;">Adicionar</button>
            </div>
        </form>
    </div>
</div>

<script>
const canEditByDeadline = <?php echo $canEditPlanning ? 'true' : 'false'; ?>;
const activeCourseId = <?php echo (int)$activeCourseId; ?>;

function openCopyCoursesModal() {
    const err = document.getElementById('copyModalError');
    const lbl = document.getElementById('overwriteExistingLabel');
    if (err) err.style.display = 'none';
    if (lbl) {
        lbl.style.borderColor = '#e2e8f0';
        lbl.style.background = '#fff';
        lbl.style.color = '#475569';
    }
    document.getElementById('copyCoursesModal').style.display = 'flex';
}
function toggleCustomDates() {
    const val = document.getElementById('semPresetSelect')?.value;
    const box = document.getElementById('customDatesBox');
    if (box) box.style.display = (val === 'CUSTOM') ? 'flex' : 'none';
}
function toggleAllPeriods(checked) {
    document.querySelectorAll('.period-chk').forEach(c => { c.checked = checked; });
    updatePeriodCheckCount();
}
function selectSinglePeriodRow(tr) {
    if (!tr) return;
    document.querySelectorAll('.period-chk').forEach(c => { c.checked = false; });
    const chk = tr.querySelector('.period-chk');
    if (chk) chk.checked = true;
    updatePeriodCheckCount();
}
function loadRowIntoEditor(tr) {
    const banner = document.getElementById('editingPeriodBanner');
    const lbl = document.getElementById('editingPeriodLabel');
    const rangeLabel = tr.getAttribute('data-range-label') || '';
    const savedRaw = tr.getAttribute('data-saved') || '';

    if (banner && lbl) {
        lbl.textContent = (savedRaw ? 'Editando planejamento: ' : 'Preenchendo período: ') + rangeLabel;
        banner.style.display = 'flex';
    }
    if (savedRaw) {
        try {
            const info = JSON.parse(savedRaw);
            document.getElementById('planTitleInput').value = info.title || '';
            document.getElementById('planContentInput').value = info.content || '';
        } catch (e) {}
    } else {
        document.getElementById('planTitleInput').value = '';
        document.getElementById('planContentInput').value = '';
        const presetSel = document.querySelector('select[name="preset_plan_id"]');
        if (presetSel) presetSel.value = '';
    }
}
function clearEditorSelection() {
    document.querySelectorAll('.period-chk').forEach(c => { c.checked = false; });
    document.getElementById('planTitleInput').value = '';
    document.getElementById('planContentInput').value = '';
    const banner = document.getElementById('editingPeriodBanner');
    if (banner) banner.style.display = 'none';
    updatePeriodCheckCount();
}
function updatePeriodCheckCount() {
    const checkedChks = Array.from(document.querySelectorAll('.period-chk:checked'));
    const cnt = checkedChks.length;
    const btn = document.getElementById('btnBulkDelDates');
    const lbl = document.getElementById('bulkDateDelCount');
    if (lbl) lbl.textContent = cnt;
    if (btn) btn.style.display = cnt > 0 ? 'inline-block' : 'none';

    const banner = document.getElementById('editingPeriodBanner');
    if (cnt === 1) {
        const tr = checkedChks[0].closest('tr');
        if (tr) loadRowIntoEditor(tr);
    } else if (banner) {
        banner.style.display = 'none';
    }

    const guardBox = document.getElementById('multiPeriodGuardBox');
    const guardCnt = document.getElementById('multiGuardCount');
    const guardChk = document.getElementById('confirmMultiApplyChk');
    if (cnt > 1) {
        if (guardCnt) guardCnt.textContent = cnt;
        if (guardBox) guardBox.style.display = 'block';
    } else {
        if (guardBox) guardBox.style.display = 'none';
        if (guardChk) guardChk.checked = false;
    }
    updateSaveBtnState();
}
function updateSaveBtnState() {
    const saveBtn = document.getElementById('btnSavePlanning');
    if (!saveBtn) return;
    if (!canEditByDeadline) {
        saveBtn.disabled = true;
        saveBtn.style.opacity = '0.5';
        saveBtn.style.cursor = 'not-allowed';
        return;
    }
    const cnt = document.querySelectorAll('.period-chk:checked').length;
    const guardChk = document.getElementById('confirmMultiApplyChk');
    const blocked = (cnt > 1 && !(guardChk && guardChk.checked));
    saveBtn.disabled = blocked;
    saveBtn.style.opacity = blocked ? '0.5' : '1';
    saveBtn.style.cursor = blocked ? 'not-allowed' : 'pointer';
}
function applyPresetModel(sel) {
    const opt = sel.options[sel.selectedIndex];
    if (!opt || !opt.value) return;
    document.getElementById('planTitleInput').value = opt.getAttribute('data-title') || '';
    document.getElementById('planContentInput').value = opt.getAttribute('data-content') || '';
}
function openEditDateModal(id, start, end) {
    document.getElementById('editDateIdInput').value = id;
    document.getElementById('editDateStartInput').value = start;
    document.getElementById('editDateEndInput').value = end;
    document.getElementById('editDateModal').style.display = 'flex';
}
function openAddCustomDateModal() {
    document.getElementById('addDateModal').style.display = 'flex';
}
function deleteImportedDate(id) {
    sgeConfirmModal('Remover data?', 'Remover este período da sua lista de datas?', () => {
        document.getElementById('deleteDateIdInput').value = id;
        document.getElementById('deleteImportedDateForm').submit();
    });
}
function deleteSelectedDatesBulk() {
    const chks = document.querySelectorAll('.period-chk:checked');
    if (chks.length === 0) return;
    sgeConfirmModal('Remover períodos?', 'Deseja remover os ' + chks.length + ' período(s) marcado(s) da lista de datas?', () => {
        const form = document.createElement('form');
        form.method = 'POST';
        form.style.display = 'none';
        const csrf = document.querySelector('#savePlanningForm input[name="csrf_token"]')?.value || '';
        form.innerHTML = '<input type="hidden" name="csrf_token" value="' + csrf + '"><input type="hidden" name="action" value="delete_imported_dates_bulk"><input type="hidden" name="cid" value="' + activeCourseId + '">';
        chks.forEach(c => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'date_ids[]';
            inp.value = c.getAttribute('data-date-id');
            form.appendChild(inp);
        });
        document.body.appendChild(form);
        form.submit();
    });
}
function toggleAllSavedSched(checked) {
    document.querySelectorAll('.saved-sched-chk').forEach(c => { c.checked = checked; });
    updateSavedSchedCount();
}
function updateSavedSchedCount() {
    const cnt = document.querySelectorAll('.saved-sched-chk:checked').length;
    const btn = document.getElementById('btnBulkDelSched');
    const lbl = document.getElementById('bulkSchedDelCount');
    if (lbl) lbl.textContent = cnt;
    if (btn) btn.style.display = cnt > 0 ? 'inline-block' : 'none';
}
function deleteSelectedSchedulesBulk() {
    const chks = document.querySelectorAll('.saved-sched-chk:checked');
    if (chks.length === 0) return;
    sgeConfirmModal('Excluir planejamentos?', 'Excluir os ' + chks.length + ' planejamento(s) selecionado(s)?', () => {
        const form = document.createElement('form');
        form.method = 'POST';
        form.style.display = 'none';
        const csrf = document.querySelector('#savePlanningForm input[name="csrf_token"]')?.value || '';
        form.innerHTML = '<input type="hidden" name="csrf_token" value="' + csrf + '"><input type="hidden" name="action" value="delete_schedules_bulk"><input type="hidden" name="cid" value="' + activeCourseId + '">';
        chks.forEach(c => {
            const inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'schedule_ids[]';
            inp.value = c.value;
            form.appendChild(inp);
        });
        document.body.appendChild(form);
        form.submit();
    });
}

function showPlanningFeedback(type, htmlMsg, updateTopArea = false) {
    const colors = {
        success: { bg: '#ecfdf5', color: '#166534', border: '#bbf7d0' },
        warning: { bg: '#fef3c7', color: '#92400e', border: '#fde68a' },
        error:   { bg: '#fef2f2', color: '#991b1b', border: '#fecaca' }
    };
    const c = colors[type] || colors.success;
    if (updateTopArea) {
        const area = document.getElementById('ajaxFeedbackArea');
        if (area) {
            area.innerHTML = `<div class="card-box" style="background:${c.bg}; color:${c.color}; border-color:${c.border}; padding:14px;">${htmlMsg}</div>`;
        }
    }
    let toast = document.getElementById('lpFloatingToast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'lpFloatingToast';
        toast.style.cssText = 'position:fixed; bottom:22px; right:22px; z-index:9998; max-width:360px; padding:12px 16px; border-radius:10px; box-shadow:0 10px 25px rgba(15,23,42,0.16); font-size:0.86rem; font-weight:600; transition:opacity 0.25s ease;';
        document.body.appendChild(toast);
    }
    toast.style.background = c.bg;
    toast.style.color = c.color;
    toast.style.border = '1px solid ' + c.border;
    toast.style.opacity = '1';
    toast.style.display = 'block';
    toast.innerHTML = htmlMsg;
    clearTimeout(window._lpToastTimer);
    window._lpToastTimer = setTimeout(() => {
        if (toast) toast.style.opacity = '0';
        setTimeout(() => { if (toast && toast.style.opacity === '0') toast.style.display = 'none'; }, 260);
    }, 3500);
}

function updateDashboardCardPill(stats) {
    const card = document.querySelector(`.course-dash-card[data-course-id="${stats.course_id}"] .course-dash-pill`);
    if (!card) return;
    const tot = stats.total;
    if (tot === 0) {
        card.innerHTML = '<span style="background:#f1f5f9; color:#64748b; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;">Sem planejamento</span>';
    } else if (stats.flagged_cnt > 0) {
        card.innerHTML = `<span style="background:#fee2e2; color:#b91c1c; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-flag"></i> Ajustar (${stats.flagged_cnt})</span>`;
    } else if (stats.approved_cnt === tot && stats.draft_cnt === 0) {
        card.innerHTML = `<span style="background:#dcfce7; color:#15803d; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-check-circle"></i> Aprovado (${tot})</span>`;
    } else if (stats.draft_cnt > 0) {
        card.innerHTML = `<span style="background:#fef3c7; color:#b45309; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;">Rascunho (${tot})</span>`;
    } else {
        card.innerHTML = `<span style="background:#e0f2fe; color:#0369a1; padding:3px 8px; border-radius:999px; font-size:0.74rem; font-weight:700;"><i class="fas fa-paper-plane"></i> Pronto / Em revisão (${tot})</span>`;
    }
}

function updateBannerActions(stats) {
    const box = document.getElementById('courseBannerActions');
    if (!box) return;
    const canCopy = box.getAttribute('data-can-copy') === '1';
    const canEdit = box.getAttribute('data-can-edit') === '1';
    const csrf = document.querySelector('#savePlanningForm input[name="csrf_token"]')?.value || '';
    let html = '';
    if (stats.total > 0 && canCopy) {
        html += `<button type="button" onclick="openCopyCoursesModal()" style="background:#fff; color:#5b21b6; border:1px solid #c4b5fd; padding:7px 12px; border-radius:999px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;"><i class="fas fa-copy"></i> Copiar para Outras Turmas</button>`;
    }
    if (stats.draft_cnt > 0 && canEdit) {
        html += `<form method="POST" id="markReadyForm" style="margin:0;">
            <input type="hidden" name="csrf_token" value="${csrf}">
            <input type="hidden" name="action" value="mark_course_ready">
            <input type="hidden" name="cid" value="${stats.course_id}">
            <button type="button" onclick="sgeConfirmModal('Marcar turma como PRONTA?', 'O planejamento desta turma será enviado para a coordenação revisar e aprovar.', () => document.getElementById('markReadyForm').submit(), false)" style="background:#16a34a; color:#fff; border:none; padding:7px 14px; border-radius:999px; font-weight:700; font-size:0.8rem; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                <i class="fas fa-paper-plane"></i> Marcar Turma como PRONTO (${stats.draft_cnt})
            </button>
        </form>`;
    } else if (stats.ready_cnt > 0 && stats.draft_cnt === 0) {
        html += `<span style="background:#dcfce7; color:#15803d; padding:5px 11px; border-radius:999px; font-weight:700; font-size:0.78rem;"><i class="fas fa-check-double"></i> Turma Pronta / Enviada</span>`;
    }
    box.innerHTML = html;
}

const saveFormEl = document.getElementById('savePlanningForm');
if (saveFormEl) {
    saveFormEl.addEventListener('submit', async function (e) {
        e.preventDefault();
        const saveBtn = document.getElementById('btnSavePlanning');
        const origHtml = saveBtn ? saveBtn.innerHTML : '';
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Salvando...';
        }
        try {
            const prevScrollY = window.scrollY;
            const fd = new FormData(saveFormEl);
            fd.append('ajax', '1');
            const resp = await fetch('lesson_plans.php', { method: 'POST', body: fd });
            const data = await resp.json();
            showPlanningFeedback(data.type || (data.ok ? 'success' : 'error'), data.message || 'Operação concluída.', false);
            if (data.ok) {
                const savedSet = new Set(data.saved_ranges || []);
                const payload = JSON.stringify({ title: data.title || '', content: data.content || '', plan_id: data.plan_id || '' });
                document.querySelectorAll('.dates-table tbody tr[data-range-key]').forEach(tr => {
                    if (savedSet.has(tr.getAttribute('data-range-key'))) {
                        tr.classList.remove('is-flagged');
                        tr.classList.add('is-planned');
                        tr.setAttribute('data-saved', payload);
                        const badge = tr.querySelector('.period-status-badge');
                        if (badge) {
                            badge.innerHTML = '<span style="background:#dcfce7; color:#15803d; padding:1px 6px; border-radius:999px; font-size:0.68rem; font-weight:700;"><i class="fas fa-check"></i> Preenchido</span>';
                        }
                    }
                });
                const checkedChks = document.querySelectorAll('.period-chk:checked');
                if (checkedChks.length === 1) {
                    const tr = checkedChks[0].closest('tr');
                    const lbl = document.getElementById('editingPeriodLabel');
                    if (tr && lbl) lbl.textContent = 'Editando planejamento: ' + (tr.getAttribute('data-range-label') || '');
                }
                if (data.new_model && data.new_model.id) {
                    const sel = document.querySelector('select[name="preset_plan_id"]');
                    if (sel && !sel.querySelector(`option[value="${data.new_model.id}"]`)) {
                        const opt = document.createElement('option');
                        opt.value = data.new_model.id;
                        opt.textContent = data.new_model.title;
                        opt.setAttribute('data-title', data.new_model.title);
                        opt.setAttribute('data-content', data.new_model.content);
                        sel.insertBefore(opt, sel.children[1] || null);
                    }
                }
                if (data.course_stats) {
                    updateDashboardCardPill(data.course_stats);
                    updateBannerActions(data.course_stats);
                }
                const listCard = document.getElementById('savedSchedulesCard');
                if (listCard && typeof data.saved_schedules_html === 'string') {
                    listCard.innerHTML = data.saved_schedules_html;
                }
            }
            window.scrollTo(0, prevScrollY);
        } catch (err) {
            showPlanningFeedback('error', 'Erro de conexão ao salvar o planejamento.', false);
        } finally {
            if (saveBtn) {
                saveBtn.innerHTML = origHtml;
                updateSaveBtnState();
            }
        }
    });
}

const copyCoursesFormEl = document.getElementById('copyCoursesForm');
const overwriteChkEl = document.getElementById('overwriteExistingChk');
const overwriteLblEl = document.getElementById('overwriteExistingLabel');
const copyModalErrEl = document.getElementById('copyModalError');

if (overwriteChkEl) {
    overwriteChkEl.addEventListener('change', function () {
        if (this.checked) {
            if (copyModalErrEl) copyModalErrEl.style.display = 'none';
            if (overwriteLblEl) {
                overwriteLblEl.style.borderColor = '#e2e8f0';
                overwriteLblEl.style.background = '#fff';
                overwriteLblEl.style.color = '#475569';
            }
        }
    });
}

if (copyCoursesFormEl) {
    copyCoursesFormEl.addEventListener('submit', function (e) {
        const anyCourse = document.querySelectorAll('.copy-target-chk:checked').length > 0;
        if (!anyCourse) {
            e.preventDefault();
            if (copyModalErrEl) {
                copyModalErrEl.textContent = 'Selecione ao menos uma turma de destino.';
                copyModalErrEl.style.display = 'block';
            }
            return;
        }
        if (!overwriteChkEl || !overwriteChkEl.checked) {
            e.preventDefault();
            if (overwriteLblEl) {
                overwriteLblEl.style.borderColor = '#dc2626';
                overwriteLblEl.style.background = '#fef2f2';
                overwriteLblEl.style.color = '#991b1b';
            }
            if (copyModalErrEl) {
                copyModalErrEl.textContent = 'Marque o checkbox "Substituir períodos já preenchidos na turma destino" para continuar.';
                copyModalErrEl.style.display = 'block';
            }
            if (overwriteChkEl) overwriteChkEl.focus();
        }
    });
}
</script>

<?php include '../includes/teacher_footer.php'; ?>
