<?php
// teacher/index.php
$pageTitle = "Painel do Professor";
include '../includes/teacher_header.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/attendance_helper.php';

ensureAttendanceAlertsSchema($pdo);
ensureAcademicContentSchema($pdo);
ensurePlanningGovernanceSchema($pdo);

$teacherId = $_SESSION['user_id'];

// Ações de alerta (adiar sem bloquear)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['alert_action'], $_POST['alert_id'])) {
    $aid = (int)$_POST['alert_id'];
    if ($_POST['alert_action'] === 'snooze') {
        $pdo->prepare("UPDATE attendance_alerts SET status = 'snoozed', snoozed_until = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE id = ? AND teacher_id = ?")->execute([$aid, $teacherId]);
    } elseif ($_POST['alert_action'] === 'resolve') {
        $pdo->prepare("UPDATE attendance_alerts SET status = 'resolved' WHERE id = ? AND teacher_id = ?")->execute([$aid, $teacherId]);
    }
}

// --- 1. BUSCAR CURSOS (Titular OU Auxiliar) ---
// Mesma lógica de antes: Distinct + Left Join + Ordenação por Horário
$sqlCourses = "SELECT DISTINCT c.* FROM courses c
               INNER JOIN course_teachers ct ON c.id = ct.courseId
               WHERE ct.teacherId = :tid 
               AND c.status = 'Aberto'";

$stmt = $pdo->prepare($sqlCourses);
$stmt->execute([':tid' => $teacherId]);
$coursesRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Processamento: Contar Alunos e Ordenar por Horário
$myCourses = [];
$totalActiveStudents = 0; // Variável para o card de total de alunos

foreach ($coursesRaw as $course) {
    // Conta alunos com status 'Aprovada'
    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE courseId = :cid AND status = 'Aprovada'");
    $stmtCount->execute([':cid' => $course['id']]);
    $course['active_students'] = $stmtCount->fetchColumn();
    
    // Soma ao total geral
    $totalActiveStudents += $course['active_students'];

    // Descobre o primeiro horário para ordenação
    $firstTime = '23:59'; 
    $schedules = json_decode($course['schedule_json'] ?? '[]', true);
    if (is_array($schedules)) {
        foreach ($schedules as $s) {
            if (isset($s['start']) && $s['start'] < $firstTime) {
                $firstTime = $s['start'];
            }
        }
    }
    $course['sort_time'] = $firstTime;
    $myCourses[] = $course;
}

// Ordena o array de cursos pelo horário
usort($myCourses, function($a, $b) {
    return strcmp($a['sort_time'], $b['sort_time']);
});

// --- PENDÊNCIAS DE CHAMADA & ALERTAS DA COORDENAÇÃO ---
$pendMonth = isset($_GET['pend_month']) ? (int)$_GET['pend_month'] : (int)date('m');
$pendYear  = isset($_GET['pend_year']) ? (int)$_GET['pend_year'] : (int)date('Y');
if ($pendMonth < 0 || $pendMonth > 12) $pendMonth = (int)date('m');

$pendMonthsMap = [
    1=>'Janeiro', 2=>'Fevereiro', 3=>'Março', 4=>'Abril', 5=>'Maio', 6=>'Junho',
    7=>'Julho', 8=>'Agosto', 9=>'Setembro', 10=>'Outubro', 11=>'Novembro', 12=>'Dezembro'
];

$pendingItems = [];
foreach ($myCourses as $c) {
    if ((int)($c['active_students'] ?? 0) === 0) continue;
    $pDates = ($pendMonth === 0)
        ? getPendingAttendanceDates($pdo, $c, 180)
        : getPendingAttendanceDatesForMonth($pdo, $c, $pendMonth, $pendYear);

    foreach ($pDates as $d) {
        $pendingItems[] = [
            'course_id' => (int)$c['id'],
            'course_name' => $c['name'],
            'date' => $d,
            'is_today' => ($d === date('Y-m-d')),
            'is_past' => ($d < date('Y-m-d'))
        ];
    }
}
usort($pendingItems, fn($a, $b) => strcmp($b['date'], $a['date']));

$adminAlerts = [];
try {
    $stmtAlerts = $pdo->prepare("
        SELECT aa.*, c.name as course_name
        FROM attendance_alerts aa
        JOIN courses c ON aa.course_id = c.id
        WHERE aa.teacher_id = ?
          AND (aa.status = 'pending' OR (aa.status = 'snoozed' AND aa.snoozed_until <= NOW()))
        ORDER BY aa.created_at DESC
    ");
    $stmtAlerts->execute([$teacherId]);
    $adminAlerts = $stmtAlerts->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Alertas persistentes de Planejamento (não podem ser adiados até o professor enviar)
$planningAlerts = [];
$planningRevisions = [];
$planningRequiredMissing = false;
$planningCloseStr = null;
try {
    $stPA = $pdo->prepare("SELECT * FROM planning_alerts WHERE teacher_id = ? AND status = 'pending' ORDER BY created_at DESC");
    $stPA->execute([$teacherId]);
    $planningAlerts = $stPA->fetchAll(PDO::FETCH_ASSOC);

    $chkPcrDash = $pdo->query("SHOW TABLES LIKE 'planning_course_reviews'")->rowCount();
    $pcrJoinDash = ($chkPcrDash > 0)
        ? "LEFT JOIN planning_course_reviews pcr ON pcr.course_id = ls.course_id AND pcr.teacher_id = ls.teacher_id"
        : "";
    $pcrColDash = ($chkPcrDash > 0) ? "MAX(pcr.general_notes) AS general_notes" : "NULL AS general_notes";
    $stRevDash = $pdo->prepare("
        SELECT ls.course_id, c.name AS course_name,
               SUM(CASE WHEN ls.review_status = 'flagged' THEN 1 ELSE 0 END) AS flagged_cnt,
               $pcrColDash
        FROM lesson_schedule ls
        JOIN courses c ON c.id = ls.course_id
        $pcrJoinDash
        WHERE ls.teacher_id = ? AND ls.submission_status = 'draft'
        GROUP BY ls.course_id, c.name
        HAVING flagged_cnt > 0 OR (general_notes IS NOT NULL AND general_notes <> '')
        ORDER BY c.name ASC
    ");
    $stRevDash->execute([$teacherId]);
    $planningRevisions = $stRevDash->fetchAll(PDO::FETCH_ASSOC);

    $stSysP = $pdo->query("SELECT planning_required, planning_close_date FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $planningCloseStr = $stSysP['planning_close_date'] ?? null;
    if (!empty($stSysP['planning_required'])) {
        $stCntP = $pdo->prepare("SELECT COUNT(*) FROM lesson_schedule WHERE teacher_id = ?");
        $stCntP->execute([$teacherId]);
        if ((int)$stCntP->fetchColumn() === 0) {
            $planningRequiredMissing = true;
        }
    }
} catch (Exception $e) {}

// --- 2. CALCULAR COMISSÕES DO MÊS ATUAL (NOVO) ---
$currentMonth = date('m');
$currentYear = date('Y');

// Query que soma: (Valor Pago * Taxa%) para pagamentos deste mês
$sqlComm = "SELECT SUM(p.amount * (ct.commissionRate / 100)) 
            FROM payments p
            JOIN courses c ON p.courseId = c.id
            JOIN course_teachers ct ON c.id = ct.courseId AND ct.teacherId = :tid
            WHERE p.status = 'Pago'
            AND MONTH(p.paymentDate) = :month
            AND YEAR(p.paymentDate) = :year
            AND ct.commissionRate > 0";

$stmtComm = $pdo->prepare($sqlComm);
$stmtComm->execute([
    ':tid' => $teacherId,
    ':month' => $currentMonth,
    ':year' => $currentYear
]);

// Se retornar null (sem pagamentos), assume 0.00
$commissionValue = $stmtComm->fetchColumn() ?: 0.00;

// Nome do mês para exibição (opcional, para ficar bonito no card)
$monthNames = [1=>'Jan', 2=>'Fev', 3=>'Mar', 4=>'Abr', 5=>'Mai', 6=>'Jun', 7=>'Jul', 8=>'Ago', 9=>'Set', 10=>'Out', 11=>'Nov', 12=>'Dez'];
$curMonthName = $monthNames[(int)$currentMonth];
?>

<div class="dashboard-stats">
    
    <div class="stat-card">
        <div class="stat-icon"><i class="fas fa-chalkboard"></i></div>
        <div class="stat-info">
            <h4>Minhas Turmas</h4>
            <p><?php echo count($myCourses); ?></p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon" style="color: #27ae60; background: #e8f5e9;"><i class="fas fa-users"></i></div>
        <div class="stat-info">
            <h4>Alunos Ativos</h4>
            <p><?php echo $totalActiveStudents; ?></p>
        </div>
    </div>
    
    <div class="stat-card">
        <div class="stat-icon" style="color: #f39c12; background: #fff8e1;"><i class="fas fa-coins"></i></div>
        <div class="stat-info">
            <h4>Comissões (<?php echo $curMonthName; ?>)</h4>
            <p>R$ <?php echo number_format($commissionValue, 2, ',', '.'); ?></p>
        </div>
    </div>
</div>

<!-- ALERTA DE REVISÃO DE PLANEJAMENTO SOLICITADA PELA COORDENAÇÃO -->
<?php if (!empty($planningRevisions)): ?>
<div class="card-box" style="border: 2px solid #d97706; background: #fffbeb; margin-bottom: 18px; padding: 18px 20px;">
    <div style="font-weight:800; color:#92400e; font-size:1.02rem; display:flex; align-items:center; gap:8px; margin-bottom:10px;">
        <i class="fas fa-edit"></i> Planejamento Devolvido para Revisão da Coordenação
    </div>
    <div style="display:flex; flex-direction:column; gap:10px;">
        <?php foreach ($planningRevisions as $pr): ?>
            <div style="background:#fff; border:1px solid #fde68a; border-radius:10px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div style="flex:1; min-width:220px;">
                    <div style="font-weight:700; color:#0f172a; font-size:0.95rem;">
                        <?php echo htmlspecialchars($pr['course_name']); ?>
                        <?php if ((int)$pr['flagged_cnt'] > 0): ?>
                            <span style="background:#fee2e2; color:#b91c1c; padding:2px 8px; border-radius:999px; font-size:0.74rem; font-weight:700; margin-left:6px;">
                                <?php echo (int)$pr['flagged_cnt']; ?> período(s) apontado(s)
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty(trim((string)$pr['general_notes']))): ?>
                        <div style="font-size:0.86rem; color:#78350f; margin-top:4px; white-space:pre-line;">
                            <strong>Parecer:</strong> <?php echo htmlspecialchars($pr['general_notes']); ?>
                        </div>
                    <?php endif; ?>
                </div>
                <a href="lesson_plans.php?cid=<?php echo (int)$pr['course_id']; ?>" style="background:#d97706; color:#fff; padding:9px 16px; border-radius:8px; text-decoration:none; font-weight:700; font-size:0.86rem; white-space:nowrap;">
                    <i class="fas fa-arrow-right"></i> Revisar Agora
                </a>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- ALERTA PERSISTENTE DE PLANEJAMENTO (INCOMODA ATÉ O PROFESSOR PREENCHER) -->
<?php if (!empty($planningAlerts) || $planningRequiredMissing): ?>
<div class="card-box" style="border: 2px solid #dc2626; background: #fef2f2; margin-bottom: 18px; padding: 18px 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
    <div>
        <div style="font-weight:800; color:#991b1b; font-size:1.02rem; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-exclamation-triangle"></i>
            <?php echo !empty($planningAlerts) ? 'Atenção: Planejamento Solicitado pela Coordenação!' : 'Planejamento Obrigatório Pendente!'; ?>
        </div>
        <div style="font-size:0.88rem; color:#7f1d1d; margin-top:4px;">
            <?php
                if (!empty($planningAlerts)) {
                    echo htmlspecialchars($planningAlerts[0]['message']);
                } else {
                    echo 'Você ainda não enviou seu planejamento de aulas.' . ($planningCloseStr ? ' Prazo até ' . date('d/m/Y', strtotime($planningCloseStr)) . '.' : '');
                }
            ?>
        </div>
    </div>
    <a href="lesson_plans.php" style="background:#dc2626; color:#fff; padding:10px 18px; border-radius:8px; text-decoration:none; font-weight:700; font-size:0.88rem; white-space:nowrap;">
        <i class="fas fa-book"></i> Fazer Planejamento Agora
    </a>
</div>
<?php endif; ?>

<!-- ALERTAS DA COORDENAÇÃO -->
<?php if (!empty($adminAlerts)): ?>
<div class="card-box" style="border-left: 4px solid #d97706; background: #fffbeb; margin-bottom: 18px; padding: 16px 20px;">
    <div style="font-weight:700; color:#92400e; margin-bottom:10px; display:flex; align-items:center; gap:8px;">
        <i class="fas fa-bell"></i> Lembretes da Coordenação
    </div>
    <div style="display:flex; flex-direction:column; gap:10px;">
        <?php foreach ($adminAlerts as $al): ?>
            <div style="background:#fff; border:1px solid #fde68a; border-radius:10px; padding:10px 14px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <strong style="color:#0f172a;"><?php echo htmlspecialchars($al['course_name']); ?></strong>
                    <div style="font-size:0.86rem; color:#475569;"><?php echo htmlspecialchars($al['message']); ?></div>
                </div>
                <div style="display:flex; gap:8px; align-items:center;">
                    <a href="attendance.php?cid=<?php echo $al['course_id']; ?><?php echo $al['pending_date'] ? '&date=' . urlencode($al['pending_date']) : ''; ?>" class="btn-primary" style="padding:6px 12px; font-size:0.82rem;">
                        <i class="fas fa-user-check"></i> Fazer Chamada
                    </a>
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="alert_id" value="<?php echo $al['id']; ?>">
                        <button type="submit" name="alert_action" value="snooze" style="background:#f1f5f9; color:#475569; border:none; padding:6px 10px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer;">
                            Adiar 24h
                        </button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- CHAMADAS PENDENTES (COM FILTROS E OPÇÃO DE ADIAR) -->
<div id="pendingCallsPanel" class="card-box" style="margin-bottom: 24px; padding: 18px 20px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:12px;">
        <div>
            <h4 style="margin:0; color:#0f172a; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-clipboard-check" style="color:var(--primary-color);"></i>
                Chamadas Pendentes
                <?php if (count($pendingItems) === 0): ?>
                    <span style="background:#dcfce7; color:#15803d; padding:3px 10px; border-radius:999px; font-size:0.78rem; font-weight:700;">Tudo em dia!</span>
                <?php else: ?>
                    <span id="pendingCountBadge" style="background:#fef3c7; color:#b45309; padding:3px 10px; border-radius:999px; font-size:0.78rem; font-weight:700; font-variant-numeric:tabular-nums;"><?php echo count($pendingItems); ?></span>
                <?php endif; ?>
            </h4>
        </div>
        <form method="GET" style="display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin:0;">
            <select name="pend_month" onchange="this.form.submit()" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.82rem; font-weight:600;">
                <option value="0" <?php echo ($pendMonth === 0) ? 'selected' : ''; ?>>Últimos 6 meses</option>
                <?php foreach ($pendMonthsMap as $mNum => $mLabel): ?>
                    <option value="<?php echo $mNum; ?>" <?php echo ($pendMonth === $mNum) ? 'selected' : ''; ?>><?php echo $mLabel; ?></option>
                <?php endforeach; ?>
            </select>
            <select name="pend_year" onchange="this.form.submit()" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.82rem; font-weight:600;" <?php echo ($pendMonth === 0) ? 'disabled' : ''; ?>>
                <?php for ($y = 2024; $y <= 2030; $y++): ?>
                    <option value="<?php echo $y; ?>" <?php echo ($pendYear === $y) ? 'selected' : ''; ?>><?php echo $y; ?></option>
                <?php endfor; ?>
            </select>
            <?php if (!empty($pendingItems)): ?>
                <select id="pendCourseFilter" onchange="filterPendingCalls()" style="padding:6px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.82rem;">
                    <option value="0">Todas as turmas</option>
                    <?php foreach ($myCourses as $mc): ?>
                        <option value="<?php echo $mc['id']; ?>"><?php echo htmlspecialchars($mc['name']); ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" onclick="snoozeAllPendingToday()" style="background:#f1f5f9; color:#475569; border:none; padding:6px 10px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer;" title="Oculta estes avisos até amanhã sem bloquear a chamada do dia">
                    <i class="far fa-clock"></i> Adiar alertas hoje
                </button>
            <?php endif; ?>
        </form>
    </div>

    <?php if (empty($pendingItems)): ?>
        <p style="margin:0; color:#15803d; font-size:0.88rem;">Nenhuma chamada pendente encontrada para este período.</p>
    <?php else: ?>
        <div id="pendingCallsList" style="display:flex; flex-direction:column; gap:8px; max-height:260px; overflow-y:auto;">
            <?php foreach ($pendingItems as $pi): ?>
                <div class="pending-call-row"
                     data-cid="<?php echo $pi['course_id']; ?>"
                     data-key="<?php echo $pi['course_id'] . '_' . $pi['date']; ?>"
                     style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; padding:10px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px;">
                    <div style="font-size:0.88rem;">
                        <strong><?php echo htmlspecialchars($pi['course_name']); ?></strong>
                        <span style="color:#64748b; margin-left:6px; font-variant-numeric:tabular-nums;">
                            <i class="far fa-calendar"></i> <?php echo date('d/m/Y', strtotime($pi['date'])); ?>
                            <?php if ($pi['is_today']): ?>
                                <strong style="color:var(--primary-color);">(Hoje)</strong>
                            <?php elseif ($pi['is_past']): ?>
                                <span style="color:#b45309; font-size:0.78rem; font-weight:600;">(Atrasada)</span>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div style="display:flex; gap:6px; align-items:center;">
                        <a href="attendance.php?cid=<?php echo $pi['course_id']; ?>&date=<?php echo $pi['date']; ?>" class="btn-primary" style="padding:5px 12px; font-size:0.8rem;">
                            Lançar Chamada
                        </a>
                        <button type="button" onclick="snoozeSinglePending('<?php echo $pi['course_id'] . '_' . $pi['date']; ?>', this)" style="background:#fff; color:#64748b; border:1px solid #cbd5e1; padding:5px 9px; border-radius:8px; font-size:0.78rem; cursor:pointer;" title="Adiar lembrete por hoje">
                            Adiar
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div id="pendingSnoozedNote" style="display:none; font-size:0.84rem; color:#64748b; margin-top:6px;">
            Alertas adiados por hoje. <a href="javascript:void(0)" onclick="clearSnoozedPending()" style="color:var(--primary-color); font-weight:600;">Mostrar novamente</a>
        </div>
    <?php endif; ?>
</div>

<script>
function getSnoozedPending() {
    const today = new Date().toISOString().slice(0, 10);
    const saved = JSON.parse(localStorage.getItem('sge_snoozed_calls_' + today) || '[]');
    return Array.isArray(saved) ? saved : [];
}
function saveSnoozedPending(list) {
    const today = new Date().toISOString().slice(0, 10);
    localStorage.setItem('sge_snoozed_calls_' + today, JSON.stringify(list));
}
function snoozeSinglePending(key) {
    const list = getSnoozedPending();
    if (!list.includes(key)) list.push(key);
    saveSnoozedPending(list);
    filterPendingCalls();
}
function snoozeAllPendingToday() {
    const list = getSnoozedPending();
    document.querySelectorAll('.pending-call-row').forEach(r => {
        const k = r.getAttribute('data-key');
        if (k && !list.includes(k)) list.push(k);
    });
    saveSnoozedPending(list);
    filterPendingCalls();
}
function clearSnoozedPending() {
    const today = new Date().toISOString().slice(0, 10);
    localStorage.removeItem('sge_snoozed_calls_' + today);
    filterPendingCalls();
}
function filterPendingCalls() {
    const cid = document.getElementById('pendCourseFilter')?.value || '0';
    const snoozed = getSnoozedPending();
    let visible = 0;
    let hiddenBySnooze = 0;
    document.querySelectorAll('.pending-call-row').forEach(row => {
        const rCid = row.getAttribute('data-cid');
        const rKey = row.getAttribute('data-key');
        if (snoozed.includes(rKey)) {
            row.style.display = 'none';
            hiddenBySnooze++;
            return;
        }
        const show = (cid === '0' || rCid === cid);
        row.style.display = show ? 'flex' : 'none';
        if (show) visible++;
    });
    const badge = document.getElementById('pendingCountBadge');
    if (badge) badge.textContent = visible;
    const note = document.getElementById('pendingSnoozedNote');
    if (note) note.style.display = hiddenBySnooze > 0 ? 'block' : 'none';
}
document.addEventListener('DOMContentLoaded', filterPendingCalls);
</script>

<div class="section-header">
    <h3 class="section-title"><i class="fas fa-book-open" style="color: var(--primary-color);"></i> Gerenciar Turmas</h3>
    <a href="invite_student.php" class="btn-primary" style="padding: 8px 14px; font-size: 0.85rem; display: inline-flex; align-items: center; gap: 6px;">
        <i class="fas fa-qrcode"></i> Cadastrar Aluno (QR)
    </a>
</div>

<?php if(count($myCourses) == 0): ?>
    <div class="card-box" style="text-align:center; padding:50px; color:#888;">
        <i class="fas fa-chalkboard-teacher fa-3x" style="opacity:0.3; margin-bottom:15px;"></i>
        <p>Você ainda não possui turmas atribuídas.</p>
    </div>
<?php else: ?>
    <div class="teacher-course-grid">
        <?php foreach($myCourses as $course): ?>
            <div class="teacher-course-card">
                <div class="tcc-header">
                    <div>
                        <h4 style="margin:0; color:#333; font-size:1.1rem;"><?php echo htmlspecialchars($course['name']); ?></h4>
                        <small style="color:#777;">
                            <i class="far fa-calendar-alt"></i> 
                            <?php 
                                // Exibe dias e horários formatados
                                $daysText = "A definir";
                                $schedules = json_decode($course['schedule_json'] ?? '[]', true);
                                if (is_array($schedules) && count($schedules) > 0) {
                                    $labels = [];
                                    foreach ($schedules as $sched) {
                                        $label = $sched['day_label'] ?? '';
                                        $shortDay = mb_substr($label, 0, 3); 
                                        $time = $sched['start'] ?? '';
                                        if($label && $time) $labels[] = "$shortDay $time";
                                    }
                                    if (!empty($labels)) {
                                        $daysText = implode(', ', $labels);
                                    }
                                }
                                echo $daysText;
                            ?>
                        </small>
                    </div>
                    <span style="background:var(--primary-color); color:white; padding:4px 10px; border-radius:999px; font-size:0.78rem; font-weight:600; white-space:nowrap; flex-shrink:0; display:inline-flex; align-items:center; gap:4px; line-height:1.2; font-variant-numeric:tabular-nums;">
                        <?php echo $course['active_students']; ?> <?php echo ($course['active_students'] == 1) ? 'Aluno' : 'Alunos'; ?>
                    </span>
                </div>
                
                <div class="tcc-body">
                    <p style="color:#666; font-size:0.9rem; margin:0;">
                        <?php 
                        if (!empty($course['description'])) {
                            echo substr(strip_tags($course['description']), 0, 80) . '...'; 
                        } else {
                            echo "Sem descrição.";
                        }
                        ?>
                    </p>
                </div>
                
                <div class="tcc-actions">
                    <a href="attendance.php?cid=<?php echo $course['id']; ?>" class="btn-action btn-fill">
                        <i class="fas fa-user-check"></i> Chamada
                    </a>
                    <a href="course_details.php?cid=<?php echo $course['id']; ?>" class="btn-action btn-outline">
                        <i class="fas fa-eye"></i> Detalhes
                    </a>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php include '../includes/teacher_footer.php'; ?>