<?php
// admin/attendance_overview.php
$pageTitle = "Frequência das Turmas";
include '../includes/admin_header.php';

checkRole(['admin', 'superadmin']);

require_once '../includes/schema_upgrade.php';
require_once '../includes/attendance_helper.php';

ensureAttendanceAlertsSchema($pdo);

$feedback = '';

// --- ENVIO DE ALERTA PARA PROFESSOR ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_alert') {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="alert alert-danger">Token de segurança inválido.</div>';
    } else {
        $cid = (int)($_POST['course_id'] ?? 0);
        $tid = (int)($_POST['teacher_id'] ?? 0);
        $pDate = !empty($_POST['pending_date']) ? $_POST['pending_date'] : null;
        $msgText = trim($_POST['message'] ?? '');

        if ($cid > 0 && $tid > 0) {
            if ($msgText === '') {
                $msgText = $pDate
                    ? 'Por favor, faça a chamada pendente do dia ' . date('d/m/Y', strtotime($pDate)) . '.'
                    : 'Por favor, atualize as chamadas pendentes desta turma.';
            }
            $ins = $pdo->prepare("
                INSERT INTO attendance_alerts (course_id, teacher_id, admin_id, pending_date, message, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'pending', NOW())
            ");
            $ins->execute([$cid, $tid, (int)$_SESSION['user_id'], $pDate, $msgText]);
            $feedback = '<div class="alert alert-success"><strong>Lembrete enviado!</strong> O professor verá o aviso assim que entrar no sistema.</div>';
        }
    }
}

// --- ENVIO DE ALERTA EM MASSA ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send_bulk_alerts') {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="alert alert-danger">Token de segurança inválido.</div>';
    } else {
        $items = $_POST['bulk_items'] ?? []; // formato: "courseId|pendingDate"
        $customMsg = trim($_POST['bulk_message'] ?? '');
        $sentCount = 0;

        if (!empty($items) && is_array($items)) {
            $stmtTeachers = $pdo->prepare("SELECT teacherId FROM course_teachers WHERE courseId = ?");
            $ins = $pdo->prepare("
                INSERT INTO attendance_alerts (course_id, teacher_id, admin_id, pending_date, message, status, created_at)
                VALUES (?, ?, ?, ?, ?, 'pending', NOW())
            ");

            foreach ($items as $raw) {
                $parts = explode('|', $raw);
                $cid = (int)($parts[0] ?? 0);
                $pDate = !empty($parts[1]) ? $parts[1] : null;
                if ($cid <= 0) continue;

                $stmtTeachers->execute([$cid]);
                $tIds = $stmtTeachers->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tIds as $tid) {
                    $msgToSave = $customMsg !== ''
                        ? $customMsg
                        : ($pDate
                            ? 'Por favor, faça a chamada pendente do dia ' . date('d/m/Y', strtotime($pDate)) . '.'
                            : 'Por favor, atualize as chamadas pendentes desta turma.');
                    $ins->execute([$cid, (int)$tid, (int)$_SESSION['user_id'], $pDate, $msgToSave]);
                    $sentCount++;
                }
            }
            $feedback = "<div class='alert alert-success'><strong>$sentCount alerta(s) enviado(s) em massa!</strong> Os professores verão o aviso ao acessar o sistema.</div>";
        } else {
            $feedback = '<div class="alert alert-danger">Selecione ao menos uma turma com pendência para enviar o alerta.</div>';
        }
    }
}

// --- FILTROS ---
$filterStatus = $_GET['status'] ?? 'ALL'; // ALL | PENDING | OK
$filterCourse = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;
$filterTeacher = isset($_GET['tid']) ? (int)$_GET['tid'] : 0;
$filterMonth = isset($_GET['month']) ? (int)$_GET['month'] : (int)date('m');
$filterYear = isset($_GET['year']) ? (int)$_GET['year'] : (int)date('Y');
if ($filterMonth < 1 || $filterMonth > 12) $filterMonth = (int)date('m');

$monthsMap = [
    1 => 'Janeiro', 2 => 'Fevereiro', 3 => 'Março', 4 => 'Abril',
    5 => 'Maio', 6 => 'Junho', 7 => 'Julho', 8 => 'Agosto',
    9 => 'Setembro', 10 => 'Outubro', 11 => 'Novembro', 12 => 'Dezembro'
];

$coursesRaw = $pdo->query("SELECT * FROM courses WHERE status = 'Aberto' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
$teachersList = $pdo->query("SELECT DISTINCT u.id, u.firstName, u.lastName FROM users u JOIN course_teachers ct ON u.id = ct.teacherId ORDER BY u.firstName ASC")->fetchAll(PDO::FETCH_ASSOC);

$overview = [];
$countWithPending = 0;
$countUpToDate = 0;

foreach ($coursesRaw as $c) {
    $cid = (int)$c['id'];

    $stmtT = $pdo->prepare("SELECT u.id, u.firstName, u.lastName FROM course_teachers ct JOIN users u ON ct.teacherId = u.id WHERE ct.courseId = ?");
    $stmtT->execute([$cid]);
    $cTeachers = $stmtT->fetchAll(PDO::FETCH_ASSOC);

    if ($filterTeacher > 0) {
        $hasT = false;
        foreach ($cTeachers as $t) {
            if ((int)$t['id'] === $filterTeacher) { $hasT = true; break; }
        }
        if (!$hasT) continue;
    }

    if ($filterCourse > 0 && $cid !== $filterCourse) continue;

    // Ignora turmas sem nenhum aluno ativo (Aprovada)
    $stmtActiveCnt = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE courseId = ? AND status = 'Aprovada'");
    $stmtActiveCnt->execute([$cid]);
    if ((int)$stmtActiveCnt->fetchColumn() === 0) continue;

    $stmtAttStats = $pdo->prepare("
        SELECT COUNT(DISTINCT date) as classes_given,
               SUM(CASE WHEN status = 'Presente' THEN 1 ELSE 0 END) as total_presences,
               COUNT(*) as total_marks
        FROM attendance
        WHERE courseId = ? AND MONTH(date) = ? AND YEAR(date) = ?
    ");
    $stmtAttStats->execute([$cid, $filterMonth, $filterYear]);
    $attStats = $stmtAttStats->fetch(PDO::FETCH_ASSOC);

    $totalMarks = (int)($attStats['total_marks'] ?? 0);
    $avgFreq = $totalMarks > 0 ? round(((int)$attStats['total_presences'] / $totalMarks) * 100) : null;

    $pendingDates = getPendingAttendanceDatesForMonth($pdo, $c, $filterMonth, $filterYear);
    $pendingQty = count($pendingDates);

    if ($pendingQty > 0) $countWithPending++;
    else $countUpToDate++;

    if ($filterStatus === 'PENDING' && $pendingQty === 0) continue;
    if ($filterStatus === 'OK' && $pendingQty > 0) continue;

    $overview[] = [
        'course' => $c,
        'teachers' => $cTeachers,
        'classes_given' => (int)($attStats['classes_given'] ?? 0),
        'avg_freq' => $avgFreq,
        'pending_dates' => $pendingDates
    ];
}

// Busca justificativas de chamadas em atraso no mês/ano filtrado
$sqlJust = "SELECT aj.*, c.name as course_name, u.firstName, u.lastName
            FROM attendance_justifications aj
            JOIN courses c ON aj.course_id = c.id
            JOIN users u ON aj.teacher_id = u.id
            WHERE MONTH(aj.attendance_date) = :m AND YEAR(aj.attendance_date) = :y";
$pJust = [':m' => $filterMonth, ':y' => $filterYear];
if ($filterCourse > 0) { $sqlJust .= " AND aj.course_id = :cid"; $pJust[':cid'] = $filterCourse; }
if ($filterTeacher > 0) { $sqlJust .= " AND aj.teacher_id = :tid"; $pJust[':tid'] = $filterTeacher; }
$sqlJust .= " ORDER BY aj.attendance_date DESC, aj.created_at DESC LIMIT 30";
$stmtJust = $pdo->prepare($sqlJust);
$stmtJust->execute($pJust);
$justifications = $stmtJust->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="content-wrapper">
    <div class="page-header" style="margin-bottom: 16px;">
        <div class="page-title-group">
            <div>
                <h3 style="margin:0;">Frequência das Turmas</h3>
                <p style="margin:4px 0 0 0; font-size:0.88rem; color:#64748b;">Veja quais turmas estão com chamadas em dia e envie alertas para os professores caso falte algum dia.</p>
            </div>
        </div>
        <button type="button" id="btnBulkAlertTop" class="btn-save" style="background:#d97706; color:#fff; border:none; cursor:pointer; display:none; align-items:center; gap:8px;" onclick="openBulkAlertModal()">
            <i class="fas fa-bullhorn"></i> Enviar Alerta em Massa (<span id="bulkSelectedCount">0</span>)
        </button>
    </div>

    <?php echo $feedback; ?>

    <!-- 3 Cards Simples de Filtro -->
    <div class="kpi-filter-grid">
        <a href="attendance_overview.php?status=ALL&month=<?php echo $filterMonth; ?>&year=<?php echo $filterYear; ?>&cid=<?php echo $filterCourse; ?>&tid=<?php echo $filterTeacher; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'ALL') ? 'active' : ''; ?>">
            <div><div class="kf-label">Todas as Turmas</div><div class="kf-count"><?php echo ($countWithPending + $countUpToDate); ?></div></div>
            <div class="kf-icon" style="background:#f1f5f9; color:#334155;"><i class="fas fa-chalkboard"></i></div>
        </a>
        <a href="attendance_overview.php?status=PENDING&month=<?php echo $filterMonth; ?>&year=<?php echo $filterYear; ?>&cid=<?php echo $filterCourse; ?>&tid=<?php echo $filterTeacher; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'PENDING') ? 'active' : ''; ?>">
            <div><div class="kf-label">Faltam Chamadas</div><div class="kf-count" style="color:#b45309;"><?php echo $countWithPending; ?></div></div>
            <div class="kf-icon" style="background:#fef3c7; color:#b45309;"><i class="fas fa-exclamation-triangle"></i></div>
        </a>
        <a href="attendance_overview.php?status=OK&month=<?php echo $filterMonth; ?>&year=<?php echo $filterYear; ?>&cid=<?php echo $filterCourse; ?>&tid=<?php echo $filterTeacher; ?>" class="kpi-filter-card <?php echo ($filterStatus === 'OK') ? 'active' : ''; ?>">
            <div><div class="kf-label">Tudo em Dia</div><div class="kf-count" style="color:#15803d;"><?php echo $countUpToDate; ?></div></div>
            <div class="kf-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-check-circle"></i></div>
        </a>
    </div>

    <!-- Filtros -->
    <form method="GET" class="unified-filter-bar">
        <input type="hidden" name="status" value="<?php echo htmlspecialchars($filterStatus); ?>">
        <div style="min-width:140px;">
            <select name="month" class="form-control" onchange="this.form.submit()" style="width:100%;">
                <?php foreach ($monthsMap as $mNum => $mLabel): ?>
                    <option value="<?php echo $mNum; ?>" <?php echo ($filterMonth === $mNum) ? 'selected' : ''; ?>><?php echo $mLabel; ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="min-width:100px;">
            <select name="year" class="form-control" onchange="this.form.submit()" style="width:100%;">
                <?php for ($y = 2024; $y <= 2030; $y++): ?>
                    <option value="<?php echo $y; ?>" <?php echo ($filterYear === $y) ? 'selected' : ''; ?>><?php echo $y; ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div style="flex:1; min-width:190px;">
            <select name="cid" class="form-control" onchange="this.form.submit()" style="width:100%;">
                <option value="0">Filtrar por Turma (Todas)</option>
                <?php foreach ($coursesRaw as $cr): ?>
                    <option value="<?php echo $cr['id']; ?>" <?php echo ($filterCourse === (int)$cr['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($cr['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex:1; min-width:200px;">
            <select name="tid" class="form-control" onchange="this.form.submit()" style="width:100%;">
                <option value="0">Filtrar por Professor (Todos)</option>
                <?php foreach ($teachersList as $tl): ?>
                    <option value="<?php echo $tl['id']; ?>" <?php echo ($filterTeacher === (int)$tl['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars(trim($tl['firstName'] . ' ' . $tl['lastName'])); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if ($filterStatus !== 'ALL' || $filterCourse > 0 || $filterTeacher > 0): ?>
            <a href="attendance_overview.php" class="btn-save" style="background:#f1f5f9; color:#475569; text-decoration:none; padding:9px 14px;"><i class="fas fa-times"></i> Limpar</a>
        <?php endif; ?>
    </form>

    <!-- Lista Clara -->
    <div class="card-box" style="padding:0; overflow:hidden;">
        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th width="36"><input type="checkbox" id="selectAllPending" onclick="toggleAllAlertRows(this.checked)" title="Selecionar todas com pendência"></th>
                        <th>Turma e Professor</th>
                        <th>Situação das Chamadas</th>
                        <th>Presença dos Alunos</th>
                        <th style="text-align:right;">O que fazer</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($overview)): ?>
                        <tr><td colspan="5" style="text-align:center; padding:32px; color:#64748b;">Nenhuma turma encontrada.</td></tr>
                    <?php else: ?>
                        <?php foreach ($overview as $item):
                            $c = $item['course'];
                            $pDates = $item['pending_dates'];
                            $pCount = count($pDates);
                            $firstTeacherId = !empty($item['teachers']) ? (int)$item['teachers'][0]['id'] : 0;
                            $teacherNames = empty($item['teachers'])
                                ? 'Sem professor vinculado'
                                : implode(', ', array_map(fn($t) => trim($t['firstName'] . ' ' . $t['lastName']), $item['teachers']));

                            $previewDates = array_map(fn($d) => date('d/m', strtotime($d)), array_slice($pDates, 0, 4));
                            $datesText = implode(', ', $previewDates) . ($pCount > 4 ? ' e mais ' . ($pCount - 4) : '');
                        ?>
                        <tr>
                            <td>
                                <?php if ($pCount > 0 && $firstTeacherId > 0): ?>
                                    <input type="checkbox" class="alert-row-chk" value="<?php echo $c['id'] . '|' . htmlspecialchars($pDates[0]); ?>" onchange="updateBulkAlertBtn()">
                                <?php endif; ?>
                            </td>
                            <td>
                                <a href="courses.php?view=<?php echo $c['id']; ?>" style="color:#0f172a; text-decoration:none; font-size:0.98rem;">
                                    <strong><?php echo htmlspecialchars($c['name']); ?></strong>
                                </a>
                                <div style="font-size:0.82rem; color:#64748b; margin-top:2px;">
                                    <i class="fas fa-chalkboard-teacher" style="margin-right:4px;"></i><?php echo htmlspecialchars($teacherNames); ?>
                                </div>
                            </td>
                            <td>
                                <?php if ($pCount === 0): ?>
                                    <span style="background:#dcfce7; color:#15803d; padding:4px 10px; border-radius:999px; font-size:0.8rem; font-weight:600;">
                                        <i class="fas fa-check"></i> Em dia (<?php echo $item['classes_given']; ?> aulas)
                                    </span>
                                <?php else: ?>
                                    <span style="background:#fef3c7; color:#b45309; padding:4px 10px; border-radius:999px; font-size:0.8rem; font-weight:700;">
                                        Faltam <?php echo $pCount; ?> chamada(s)
                                    </span>
                                    <div style="font-size:0.8rem; color:#92400e; margin-top:4px;">
                                        Dias: <strong><?php echo $datesText; ?></strong>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($item['avg_freq'] !== null):
                                    $fColor = $item['avg_freq'] >= 75 ? '#15803d' : '#b91c1c';
                                    $fBg = $item['avg_freq'] >= 75 ? '#dcfce7' : '#fee2e2';
                                ?>
                                    <span style="background:<?php echo $fBg; ?>; color:<?php echo $fColor; ?>; padding:4px 10px; border-radius:999px; font-weight:700; font-size:0.82rem;">
                                        <?php echo $item['avg_freq']; ?>% de presença
                                    </span>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:0.84rem;">Sem aulas lançadas</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <a href="courses.php?view=<?php echo $c['id']; ?>" class="btn-save" style="background:#f1f5f9; color:#334155; padding:7px 12px; font-size:0.82rem; text-decoration:none; margin-right:4px;">
                                    Ver Alunos
                                </a>
                                <?php if ($pCount > 0 && $firstTeacherId > 0): ?>
                                    <button type="button" class="btn-save" style="background:#d97706; color:#fff; padding:7px 12px; font-size:0.82rem; border:none; cursor:pointer;"
                                        onclick='openAlertModal(<?php echo $c["id"]; ?>, <?php echo htmlspecialchars(json_encode($c["name"]), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($item["teachers"]), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($pDates[0]), ENT_QUOTES); ?>)'>
                                        <i class="fas fa-bell"></i> Enviar Alerta
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Justificativas de Chamadas em Atraso -->
    <?php if (!empty($justifications)): ?>
    <div class="card-box" style="margin-top: 20px;">
        <h4 style="margin:0 0 12px 0; color:#0f172a; display:flex; align-items:center; gap:8px;">
            <i class="fas fa-comment-alt" style="color:#d97706;"></i> Justificativas de Chamadas em Atraso (<?php echo $monthsMap[$filterMonth] . '/' . $filterYear; ?>)
        </h4>
        <div style="display:flex; flex-direction:column; gap:10px;">
            <?php foreach ($justifications as $j): ?>
                <div style="padding:12px 14px; background:#fffbeb; border:1px solid #fde68a; border-radius:10px;">
                    <div style="display:flex; justify-content:space-between; flex-wrap:wrap; gap:8px; margin-bottom:4px;">
                        <strong style="color:#0f172a;">
                            <?php echo htmlspecialchars($j['course_name']); ?> — Prof. <?php echo htmlspecialchars(trim($j['firstName'] . ' ' . $j['lastName'])); ?>
                        </strong>
                        <span style="font-size:0.8rem; color:#92400e; font-weight:600; font-variant-numeric:tabular-nums;">
                            Aula de <?php echo date('d/m/Y', strtotime($j['attendance_date'])); ?>
                        </span>
                    </div>
                    <div style="font-size:0.88rem; color:#78350f;"><?php echo htmlspecialchars($j['justification']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- Modal Enviar Alerta ao Professor -->
<div id="alertTeacherModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#0f172a;"><i class="fas fa-bell" style="color:#d97706;"></i> Enviar Alerta ao Professor</h3>
        <p style="font-size:0.88rem; color:#475569; margin-bottom:14px;">
            Turma: <strong id="alertCourseName"></strong>
        </p>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="send_alert">
            <input type="hidden" name="course_id" id="alertCourseId" value="">
            <input type="hidden" name="pending_date" id="alertPendingDate" value="">

            <div class="form-group" style="margin-bottom:12px;">
                <label style="font-weight:600; font-size:0.84rem; display:block; margin-bottom:4px;">Para qual professor?</label>
                <select name="teacher_id" id="alertTeacherSelect" class="form-control" required></select>
            </div>

            <div class="form-group" style="margin-bottom:16px;">
                <label style="font-weight:600; font-size:0.84rem; display:block; margin-bottom:4px;">Recado (opcional)</label>
                <textarea name="message" id="alertMessageInput" class="form-control" rows="3" placeholder="Ex: Por favor, faça a chamada pendente desta turma."></textarea>
            </div>

            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('alertTeacherModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background:#d97706; flex:1;">Enviar Alerta</button>
            </div>
        </form>
    </div>
</div>

<script>
function openAlertModal(cid, courseName, teachers, latestDate) {
    document.getElementById('alertCourseId').value = cid;
    document.getElementById('alertCourseName').textContent = courseName;
    document.getElementById('alertPendingDate').value = latestDate || '';
    const sel = document.getElementById('alertTeacherSelect');
    sel.innerHTML = '';
    teachers.forEach(t => {
        const opt = document.createElement('option');
        opt.value = t.id;
        opt.textContent = (t.firstName + ' ' + (t.lastName || '')).trim();
        sel.appendChild(opt);
    });
    document.getElementById('alertMessageInput').value = '';
    document.getElementById('alertTeacherModal').style.display = 'flex';
}
function toggleAllAlertRows(checked) {
    document.querySelectorAll('.alert-row-chk').forEach(c => { c.checked = checked; });
    updateBulkAlertBtn();
}
function updateBulkAlertBtn() {
    const chks = document.querySelectorAll('.alert-row-chk:checked');
    const btn = document.getElementById('btnBulkAlertTop');
    const cnt = document.getElementById('bulkSelectedCount');
    if (cnt) cnt.textContent = chks.length;
    if (btn) btn.style.display = chks.length > 0 ? 'inline-flex' : 'none';
}
function openBulkAlertModal() {
    const chks = document.querySelectorAll('.alert-row-chk:checked');
    const container = document.getElementById('bulkItemsInputs');
    container.innerHTML = '';
    chks.forEach(c => {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'bulk_items[]';
        inp.value = c.value;
        container.appendChild(inp);
    });
    document.getElementById('bulkModalCount').textContent = chks.length;
    document.getElementById('bulkAlertModal').style.display = 'flex';
}
</script>

<!-- Modal Enviar Alerta em Massa -->
<div id="bulkAlertModal" class="modal-overlay" style="display:none;">
    <div class="modal-content" style="max-width:460px; width:95%;">
        <h3 style="margin-top:0; color:#0f172a;"><i class="fas fa-bullhorn" style="color:#d97706;"></i> Enviar Alerta em Massa</h3>
        <p style="font-size:0.88rem; color:#475569; margin-bottom:14px;">
            Você está enviando alerta para os professores de <strong id="bulkModalCount">0</strong> turma(s) selecionada(s).
        </p>
        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="send_bulk_alerts">
            <div id="bulkItemsInputs"></div>

            <div class="form-group" style="margin-bottom:16px;">
                <label style="font-weight:600; font-size:0.84rem; display:block; margin-bottom:4px;">Recado padrão (opcional)</label>
                <textarea name="bulk_message" class="form-control" rows="3" placeholder="Se deixar em branco, o sistema envia o aviso padrão com a data pendente de cada turma."></textarea>
            </div>

            <div style="display:flex; gap:10px;">
                <button type="button" class="btn-save" style="background:#94a3b8; flex:1;" onclick="document.getElementById('bulkAlertModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background:#d97706; flex:1;">Enviar Alertas</button>
            </div>
        </form>
    </div>
</div>

<?php include '../includes/admin_footer.php'; ?>
