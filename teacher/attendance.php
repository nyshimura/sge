<?php
// teacher/attendance.php
$pageTitle = "Realizar Chamada";
include '../includes/teacher_header.php';

$teacherId = $_SESSION['user_id'];
$courseId = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;
$dateParam = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');

// =================================================================================
// 1. LISTA DE SELEÇÃO (Se nenhum curso foi escolhido)
// =================================================================================
if ($courseId === 0) {
    // Busca cursos onde o professor é Titular ou Auxiliar
    $sqlList = "SELECT DISTINCT c.* FROM courses c
                INNER JOIN course_teachers ct ON c.id = ct.courseId
                WHERE ct.teacherId = :tid 
                AND c.status = 'Aberto'";
                
    $stmt = $pdo->prepare($sqlList);
    $stmt->execute([':tid' => $teacherId]);
    $coursesRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Ordenação PHP por horário de início (Lendo o JSON)
    $myCourses = [];
    foreach ($coursesRaw as $course) {
        $firstTime = '23:59';
        $schedules = json_decode($course['schedule_json'] ?? '[]', true);
        if (is_array($schedules)) {
            foreach ($schedules as $s) {
                if (isset($s['start']) && $s['start'] < $firstTime) $firstTime = $s['start'];
            }
        }
        $course['sort_time'] = $firstTime;
        $myCourses[] = $course;
    }
    
    // Ordena: Aulas mais cedo aparecem primeiro
    usort($myCourses, function($a, $b) {
        return strcmp($a['sort_time'], $b['sort_time']);
    });

    ?>
    <div class="page-container">
        <div class="section-header" style="margin-top:0;">
            <h3 class="section-title"><i class="fas fa-list-ul" style="color:var(--primary-color);"></i> Selecione uma Turma</h3>
        </div>

        <?php if(count($myCourses) == 0): ?>
            <div class="card-box" style="text-align:center; color:#888; padding:40px;">
                <i class="fas fa-chalkboard fa-3x" style="opacity:0.3; margin-bottom:15px;"></i>
                <p>Nenhuma turma encontrada.</p>
            </div>
        <?php else: ?>
            <div class="teacher-course-grid">
                <?php foreach($myCourses as $course): ?>
                    <a href="attendance.php?cid=<?php echo $course['id']; ?>" style="text-decoration:none; color:inherit;">
                        <div class="teacher-course-card">
                            <div class="tcc-header" style="background:var(--primary-color); color:white; border:none;">
                                <h4 style="margin:0; color:white;"><?php echo htmlspecialchars($course['name']); ?></h4>
                                <i class="fas fa-chevron-right"></i>
                            </div>
                            <div class="tcc-body" style="padding:15px;">
                                <small style="color:#666; display:block;">
                                    <i class="far fa-clock"></i> 
                                    <?php 
                                        $schedules = json_decode($course['schedule_json'] ?? '[]', true);
                                        $labels = [];
                                        if(is_array($schedules)) {
                                            foreach($schedules as $s) {
                                                $day = mb_substr($s['day_label'] ?? '', 0, 3);
                                                $time = $s['start'] ?? '';
                                                if($day && $time) $labels[] = "$day $time";
                                            }
                                        }
                                        echo empty($labels) ? 'A definir' : implode(', ', $labels);
                                    ?>
                                </small>
                            </div>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
    include '../includes/teacher_footer.php';
    exit;
}

// =================================================================================
// 2. TELA DE CHAMADA (Curso Selecionado)
// =================================================================================

// Validação de Segurança
$sqlCheck = "SELECT DISTINCT c.* FROM courses c 
             INNER JOIN course_teachers ct ON c.id = ct.courseId
             WHERE c.id = :cid 
             AND ct.teacherId = :tid
             AND c.status = 'Aberto'";

$stmt = $pdo->prepare($sqlCheck);
$stmt->execute([':cid' => $courseId, ':tid' => $teacherId]);
$course = $stmt->fetch();

if (!$course) {
    echo "<div class='page-container'><div class='card-box'>Curso não encontrado ou acesso negado.</div></div>";
    include '../includes/teacher_footer.php';
    exit;
}

// --- PROCESSAR SALVAMENTO ---
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_attendance'])) {
    $attendanceDate = $_POST['attendance_date'];
    $absentStudents = isset($_POST['absent']) ? $_POST['absent'] : []; 
    $isPastSubmit = ($attendanceDate < date('Y-m-d'));
    $lateJustification = trim($_POST['late_justification'] ?? '');
    $lessonTitleCheck = trim($_POST['lesson_title'] ?? '');
    $lessonContentCheck = trim($_POST['lesson_content'] ?? '');

    require_once '../includes/schema_upgrade.php';
    ensureAttendanceAlertsSchema($pdo);
    ensureAcademicContentSchema($pdo);

    if ($lessonTitleCheck === '' || $lessonContentCheck === '') {
        $msg = "<div style='background:#f8d7da; color:#721c24; padding:15px; border-radius:8px; margin-bottom:20px; border:1px solid #f5c6cb;'><i class='fas fa-exclamation-triangle'></i> <strong>Conteúdo obrigatório:</strong> Informe o tema/título e o conteúdo trabalhado na aula para salvar a chamada.</div>";
    } elseif ($isPastSubmit && $lateJustification === '') {
        $msg = "<div style='background:#f8d7da; color:#721c24; padding:15px; border-radius:8px; margin-bottom:20px; border:1px solid #f5c6cb;'><i class='fas fa-exclamation-triangle'></i> <strong>Justificativa obrigatória:</strong> Como esta chamada é de uma data passada (" . date('d/m/Y', strtotime($attendanceDate)) . "), informe o motivo do atraso para a coordenação.</div>";
    } else {
        // Busca TODOS os alunos com matrícula APROVADA
        $stmtStudents = $pdo->prepare("SELECT studentId FROM enrollments WHERE courseId = :cid AND status = 'Aprovada'");
        $stmtStudents->execute([':cid' => $courseId]);
        $allStudents = $stmtStudents->fetchAll(PDO::FETCH_COLUMN);

        $pdo->beginTransaction();
        try {
            // Limpa registros anteriores desse dia para evitar duplicidade
            $stmtDel = $pdo->prepare("DELETE FROM attendance WHERE courseId = :cid AND date = :date");
            $stmtDel->execute([':cid' => $courseId, ':date' => $attendanceDate]);

            $stmtInsert = $pdo->prepare("INSERT INTO attendance (courseId, studentId, date, status) VALUES (:cid, :sid, :date, :status)");
            
            foreach ($allStudents as $sid) {
                // CORREÇÃO CRÍTICA: Se estiver no array de ausentes, salva 'Falta', senão 'Presente'
                $status = in_array($sid, $absentStudents) ? 'Falta' : 'Presente';
                
                $stmtInsert->execute([
                    ':cid' => $courseId, 
                    ':sid' => $sid, 
                    ':date' => $attendanceDate, 
                    ':status' => $status
                ]);
            }

            if ($isPastSubmit && $lateJustification !== '') {
                $stmtJust = $pdo->prepare("
                    INSERT INTO attendance_justifications (course_id, teacher_id, attendance_date, justification, created_at)
                    VALUES (?, ?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE teacher_id = VALUES(teacher_id), justification = VALUES(justification)
                ");
                $stmtJust->execute([$courseId, $teacherId, $attendanceDate, $lateJustification]);
            }
            
            $pdo->commit();
            $pdo->prepare("UPDATE attendance_alerts SET status = 'resolved' WHERE course_id = ? AND (pending_date = ? OR pending_date IS NULL)")->execute([$courseId, $attendanceDate]);

        // Salva conteúdo acadêmico da aula (se preenchido)
        $lessonTitle = trim($_POST['lesson_title'] ?? '');
        $lessonContent = trim($_POST['lesson_content'] ?? '');
        $lessonPlanId = !empty($_POST['lesson_plan_id']) ? (int)$_POST['lesson_plan_id'] : null;
        if ($lessonTitle !== '' || $lessonContent !== '') {
            if ($lessonTitle === '') $lessonTitle = 'Aula do dia ' . date('d/m/Y', strtotime($attendanceDate));
            $stmtLog = $pdo->prepare("
                INSERT INTO lesson_logs (course_id, teacher_id, lesson_date, plan_id, title, content, created_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE teacher_id = VALUES(teacher_id), plan_id = VALUES(plan_id), title = VALUES(title), content = VALUES(content)
            ");
            $stmtLog->execute([$courseId, $teacherId, $attendanceDate, $lessonPlanId, $lessonTitle, $lessonContent]);

            if (isset($_POST['save_as_plan']) && $lessonContent !== '') {
                $stmtNewPlan = $pdo->prepare("INSERT INTO lesson_plans (teacher_id, course_id, title, content, created_at) VALUES (?, ?, ?, ?, NOW())");
                $stmtNewPlan->execute([$teacherId, $courseId, $lessonTitle, $lessonContent]);
            }
        }

        $msg = "<div style='background:#d4edda; color:#155724; padding:15px; border-radius:8px; margin-bottom:20px; border:1px solid #c3e6cb;'><i class='fas fa-check-circle'></i> Chamada salva com sucesso!</div>";
        } catch (Exception $e) {
            $pdo->rollBack();
            $msg = "<div style='background:#f8d7da; color:#721c24; padding:15px; border-radius:8px; margin-bottom:20px; border:1px solid #f5c6cb;'>Erro ao salvar: " . $e->getMessage() . "</div>";
        }
    }
}

// --- REGRAS DE DATA E RECESSO ---
$isFuture = strtotime($dateParam) > strtotime(date('Y-m-d'));
$isPastDate = ($dateParam < date('Y-m-d'));
$recess = false;
try {
    $stmtRecess = $pdo->prepare("SELECT name FROM school_recess WHERE :date BETWEEN start_date AND end_date LIMIT 1");
    $stmtRecess->execute([':date' => $dateParam]);
    $recess = $stmtRecess->fetch();
} catch(Exception $e) {}

$dayOfWeekNum = date('w', strtotime($dateParam));
$daysMap = [0=>'dom', 1=>'seg', 2=>'ter', 3=>'qua', 4=>'qui', 5=>'sex', 6=>'sab'];
$currentDaySlug = $daysMap[$dayOfWeekNum];

$allowedDays = []; 
$scheduleData = json_decode($course['schedule_json'] ?? '[]', true);
if (is_array($scheduleData)) {
    foreach ($scheduleData as $s) if (isset($s['day_id'])) $allowedDays[] = $s['day_id'];
}
$isValidDay = in_array($currentDaySlug, $allowedDays);
$canTakeAttendance = !$isFuture && !$recess && $isValidDay;

// --- BUSCAR ALUNOS ---
// CORREÇÃO: Status 'Aprovada' na tabela enrollments
$sqlStudents = "SELECT u.id, u.firstName, u.lastName, u.profilePicture 
                FROM enrollments e 
                JOIN users u ON e.studentId = u.id 
                WHERE e.courseId = :cid AND e.status = 'Aprovada' 
                ORDER BY u.firstName ASC";
$stmt = $pdo->prepare($sqlStudents);
$stmt->execute([':cid' => $courseId]);
$students = $stmt->fetchAll();

// Buscar Status Existente (Para preencher os checkboxes)
$existingAttendance = [];
$existingLog = null;
$teacherPlans = [];
if ($canTakeAttendance) {
    $stmtAtt = $pdo->prepare("SELECT studentId, status FROM attendance WHERE courseId = :cid AND date = :date");
    $stmtAtt->execute([':cid' => $courseId, ':date' => $dateParam]);
    while ($row = $stmtAtt->fetch()) {
        $existingAttendance[$row['studentId']] = $row['status'];
    }

    require_once '../includes/schema_upgrade.php';
    ensureAcademicContentSchema($pdo);
    $stmtLogGet = $pdo->prepare("SELECT * FROM lesson_logs WHERE course_id = ? AND lesson_date = ? LIMIT 1");
    $stmtLogGet->execute([$courseId, $dateParam]);
    $existingLog = $stmtLogGet->fetch(PDO::FETCH_ASSOC);

    // Se ainda não há registro para o dia, busca sugestão do Cronograma do Semestre
    $scheduledSuggestion = null;
    if (!$existingLog) {
        $stmtSug = $pdo->prepare("SELECT * FROM lesson_schedule WHERE course_id = ? AND start_date <= ? AND end_date >= ? ORDER BY id DESC LIMIT 1");
        $stmtSug->execute([$courseId, $dateParam, $dateParam]);
        $scheduledSuggestion = $stmtSug->fetch(PDO::FETCH_ASSOC);
    }

    $stmtPl = $pdo->prepare("SELECT id, title, content FROM lesson_plans WHERE teacher_id = ? AND (course_id = ? OR course_id IS NULL) ORDER BY created_at DESC");
    $stmtPl->execute([$teacherId, $courseId]);
    $teacherPlans = $stmtPl->fetchAll(PDO::FETCH_ASSOC);

    $stmtSchedList = $pdo->prepare("SELECT id, plan_id, period_label, start_date, end_date, title, content FROM lesson_schedule WHERE teacher_id = ? AND course_id = ? ORDER BY start_date ASC");
    $stmtSchedList->execute([$teacherId, $courseId]);
    $courseScheduleItems = $stmtSchedList->fetchAll(PDO::FETCH_ASSOC);

    $existingJustification = '';
    if ($isPastDate) {
        ensureAttendanceAlertsSchema($pdo);
        $stJ = $pdo->prepare("SELECT justification FROM attendance_justifications WHERE course_id = ? AND attendance_date = ? LIMIT 1");
        $stJ->execute([$courseId, $dateParam]);
        $existingJustification = $stJ->fetchColumn() ?: '';
    }
}
?>

<style>
    .date-navigator { display: flex; align-items: center; justify-content: center; gap: 15px; background: #fff; padding: 20px; border-radius: 12px; border: 1px solid #eee; margin-bottom: 30px; box-shadow: 0 4px 15px rgba(0,0,0,0.03); }
    .date-display { font-size: 1.1rem; font-weight: bold; color: #333; display: flex; align-items: center; gap: 10px; position: relative; }
    .date-display input[type="date"] { border: none; font-family: inherit; font-size: inherit; font-weight: inherit; color: inherit; background: transparent; cursor: pointer; outline: none; }
    .btn-nav { background: #f4ecf7; border: none; width: 40px; height: 40px; border-radius: 50%; color: var(--primary-color); cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s; text-decoration: none; font-size: 1rem; }
    .btn-nav:hover { background: var(--primary-color); color: white; }
    
    .attendance-list { display: flex; flex-direction: column; gap: 10px; }
    .student-row { display: flex; align-items: center; justify-content: space-between; background: #fff; padding: 15px; border-radius: 10px; border: 1px solid #eee; transition: 0.2s; cursor: pointer; user-select: none; }
    .student-checkbox:checked + .student-row { background: #fff5f5; border-color: #ef9a9a; }
    .student-checkbox:checked + .student-row .status-text { color: #c62828; }
    .student-checkbox:checked + .student-row .icon-status { color: #c62828; transform: rotate(0deg); }
    .student-checkbox:checked + .student-row .icon-status::before { content: "\f00d"; } /* X */
    .student-checkbox:not(:checked) + .student-row .status-text { color: #2e7d32; }
    .student-checkbox:not(:checked) + .student-row .icon-status { color: #2e7d32; }
    .student-checkbox:not(:checked) + .student-row .icon-status::before { content: "\f00c"; } /* Check */
    .status-text::after { content: "Presente"; }
    .student-checkbox:checked + .student-row .status-text::after { content: "Falta"; } /* Alterado texto visual */
    .block-alert { text-align: center; padding: 40px; background: #fff; border-radius: 12px; border: 1px dashed #ccc; color: #777; }
    .block-icon { font-size: 3rem; margin-bottom: 15px; opacity: 0.4; }
    .student-info { display: flex; align-items: center; gap: 15px; }
    .student-avatar { width: 45px; height: 45px; border-radius: 50%; object-fit: cover; background: #eee; }
    .status-toggle { pointer-events: none; font-weight: bold; font-size: 0.9rem; display: flex; align-items: center; gap: 8px; }
</style>

<div class="page-container">
    <?php
        $fullDaysMap = [0=>'Domingo', 1=>'Segunda-feira', 2=>'Terça-feira', 3=>'Quarta-feira', 4=>'Quinta-feira', 5=>'Sexta-feira', 6=>'Sábado'];
        $dayNameFull = $fullDaysMap[$dayOfWeekNum] ?? '';
        $dateFormatted = date('d/m/Y', strtotime($dateParam));
        $isTodayDate = ($dateParam === date('Y-m-d'));
    ?>
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px;">
        <div>
            <a href="attendance.php" style="text-decoration: none; color: #777; font-size: 0.9rem;"><i class="fas fa-arrow-left"></i> Trocar Turma</a>
            <h2 style="margin: 5px 0 0 0; color: #2c3e50;"><?php echo htmlspecialchars($course['name']); ?></h2>
        </div>
        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
            <?php if ($isTodayDate): ?>
                <span style="background:#dcfce7; color:#15803d; padding:6px 12px; border-radius:999px; font-size:0.84rem; font-weight:700;">
                    <i class="far fa-calendar-check"></i> Chamada de Hoje • <?php echo $dayNameFull . ', ' . $dateFormatted; ?>
                </span>
            <?php elseif ($isPastDate): ?>
                <span style="background:#fef3c7; color:#92400e; border:1px solid #fde68a; padding:6px 12px; border-radius:999px; font-size:0.84rem; font-weight:700;">
                    <i class="fas fa-history"></i> Chamada Atrasada • <?php echo $dayNameFull . ', ' . $dateFormatted; ?>
                </span>
            <?php else: ?>
                <span style="background:#f1f5f9; color:#475569; padding:6px 12px; border-radius:999px; font-size:0.84rem; font-weight:700;">
                    <i class="far fa-calendar"></i> <?php echo $dayNameFull . ', ' . $dateFormatted; ?>
                </span>
            <?php endif; ?>
        </div>
    </div>

    <?php echo $msg; ?>

    <div class="date-navigator">
        <a href="?cid=<?php echo $courseId; ?>&date=<?php echo date('Y-m-d', strtotime($dateParam . ' -1 day')); ?>" class="btn-nav"><i class="fas fa-chevron-left"></i></a>
        <div class="date-display">
            <i class="far fa-calendar-alt"></i>
            <input type="date" value="<?php echo $dateParam; ?>" onchange="window.location.href='?cid=<?php echo $courseId; ?>&date='+this.value">
        </div>
        <a href="?cid=<?php echo $courseId; ?>&date=<?php echo date('Y-m-d', strtotime($dateParam . ' +1 day')); ?>" class="btn-nav"><i class="fas fa-chevron-right"></i></a>
    </div>

    <?php if ($isFuture): ?>
        <div class="block-alert">
            <div class="block-icon"><i class="fas fa-hourglass-half"></i></div>
            <h3>Data Futura</h3>
            <p>Não é possível realizar chamadas para dias que ainda não chegaram.</p>
        </div>
    <?php elseif ($recess): ?>
        <div class="block-alert" style="border-color: #ffeeba; background: #fff3cd; color: #856404;">
            <div class="block-icon"><i class="fas fa-umbrella-beach"></i></div>
            <h3>Recesso Escolar</h3>
            <p>Data inclusa no período: <strong><?php echo htmlspecialchars($recess['name']); ?></strong>.</p>
        </div>
    <?php elseif (!$isValidDay): ?>
        <div class="block-alert">
            <div class="block-icon"><i class="fas fa-calendar-times"></i></div>
            <h3>Dia sem Aula</h3>
            <p>Não há aula configurada para <strong><?php echo ucfirst($daysMap[$dayOfWeekNum]); ?>-feira</strong>.</p>
            <p style="font-size: 0.9rem;">Dias configurados: <?php 
                $labels = [];
                $daysLabelMap = ['dom'=>'Dom', 'seg'=>'Seg', 'ter'=>'Ter', 'qua'=>'Qua', 'qui'=>'Qui', 'sex'=>'Sex', 'sab'=>'Sab'];
                foreach($allowedDays as $d) $labels[] = $daysLabelMap[$d] ?? $d;
                echo empty($labels) ? 'Nenhum' : implode(', ', array_map('ucfirst', $labels));
            ?></p>
        </div>
    <?php else: ?>
        <form method="POST" action="">
            <input type="hidden" name="save_attendance" value="1">
            <input type="hidden" name="attendance_date" value="<?php echo $dateParam; ?>">

            <div class="card-box">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 15px;">
                    <div>
                        <h3 style="margin:0;"><i class="fas fa-user-check" style="color:var(--primary-color);"></i> Chamada — <?php echo $dayNameFull . ', ' . $dateFormatted; ?></h3>
                        <small style="color: <?php echo empty($existingAttendance) ? '#d97706' : '#059669'; ?>; font-weight: 600;">
                            <?php echo empty($existingAttendance) ? 'Chamada ainda não salva nesta data' : 'Chamada já registrada (editável)'; ?>
                        </small>
                    </div>
                    <div id="attendanceCounter" style="font-size: 0.85rem; font-weight: 600; color: #374151; background: #f3f4f6; padding: 6px 12px; border-radius: 999px; font-variant-numeric: tabular-nums;">
                        0 presentes • 0 faltas
                    </div>
                </div>

                <?php if (count($students) > 0): ?>
                <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-bottom: 16px;">
                    <input type="text" id="attSearchInput" placeholder="Buscar aluno..." oninput="filterAttendanceList()" style="flex:1; min-width: 180px; padding: 9px 12px; border: 1px solid #d1d5db; border-radius: 8px; font-size: 0.9rem;">
                    <div style="display: flex; gap: 8px;">
                        <button type="button" onclick="markAllAttendance(false)" style="padding: 8px 12px; border: 1px solid #a7f3d0; background: #ecfdf5; color: #065f46; border-radius: 8px; font-weight: 600; font-size: 0.82rem; cursor: pointer;">
                            <i class="fas fa-check-double"></i> Todos Presentes
                        </button>
                        <button type="button" onclick="markAllAttendance(true)" style="padding: 8px 12px; border: 1px solid #fecaca; background: #fef2f2; color: #991b1b; border-radius: 8px; font-weight: 600; font-size: 0.82rem; cursor: pointer;">
                            <i class="fas fa-times"></i> Todos Falta
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <div class="attendance-list">
                    <?php if (count($students) == 0): ?>
                        <p style="text-align:center; color:#999; padding:20px;">Nenhum aluno com matrícula 'Aprovada' nesta turma.</p>
                    <?php endif; ?>

                    <?php foreach ($students as $student): 
                        // Verifica se o aluno já estava com "Falta" no banco
                        $isAbsent = isset($existingAttendance[$student['id']]) && $existingAttendance[$student['id']] == 'Falta';
                        $studentFullName = trim($student['firstName'] . ' ' . $student['lastName']);
                    ?>
                        <input type="checkbox" name="absent[]" value="<?php echo $student['id']; ?>" id="st_<?php echo $student['id']; ?>" class="student-checkbox" style="display:none;" <?php echo $isAbsent ? 'checked' : ''; ?> onchange="updateAttendanceCounter()">
                        <label for="st_<?php echo $student['id']; ?>" class="student-row" data-name="<?php echo htmlspecialchars(mb_strtolower($studentFullName)); ?>">
                            <div class="student-info">
                                <?php if($student['profilePicture']): ?>
                                    <img src="<?php echo htmlspecialchars($student['profilePicture']); ?>" class="student-avatar">
                                <?php else: ?>
                                    <div class="student-avatar" style="display:flex; align-items:center; justify-content:center; color:#bbb;"><i class="fas fa-user"></i></div>
                                <?php endif; ?>
                                <div>
                                    <div style="font-weight:bold; color:#333;"><?php echo htmlspecialchars($student['firstName'] . ' ' . $student['lastName']); ?></div>
                                    <div style="font-size:0.8rem; color:#888;">#<?php echo $student['id']; ?></div>
                                </div>
                            </div>
                            <div class="status-toggle">
                                <span class="status-text"></span>
                                <i class="fas icon-status"></i>
                            </div>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div style="margin-top: 24px; padding: 18px; background: #faf5ff; border: 1px solid #e9d5ff; border-radius: 12px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
                        <h4 style="margin:0; color:#581c87; font-size:0.98rem;"><i class="fas fa-book-open"></i> Conteúdo da Aula *</h4>
                        <div style="display:flex; gap:8px; align-items:center;">
                            <?php if (!empty($courseScheduleItems) || !empty($teacherPlans)): ?>
                                <button type="button" onclick="openImportPlanModal()" style="background:var(--primary-color); color:#fff; border:none; padding:6px 12px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                    <i class="fas fa-calendar-alt"></i> Importar do Planejamento
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php
                        $prefillTitle = $_POST['lesson_title'] ?? ($existingLog['title'] ?? ($scheduledSuggestion['title'] ?? ''));
                        $prefillContent = $_POST['lesson_content'] ?? ($existingLog['content'] ?? ($scheduledSuggestion['content'] ?? ''));
                        $prefillPlanId = $existingLog['plan_id'] ?? ($scheduledSuggestion['plan_id'] ?? null);
                    ?>
                    <input type="hidden" name="lesson_plan_id" id="lessonPlanIdInput" value="<?php echo htmlspecialchars((string)$prefillPlanId); ?>">
                    <?php if ($scheduledSuggestion && !$existingLog): ?>
                        <div style="background:#ede9fe; color:#5b21b6; padding:6px 10px; border-radius:6px; font-size:0.78rem; margin-bottom:10px; font-weight:600;">
                            <i class="fas fa-calendar-check"></i> Sugestão carregada do seu Planejamento (<?php echo htmlspecialchars($scheduledSuggestion['period_label']); ?>)
                        </div>
                    <?php endif; ?>

                    <div style="margin-bottom:10px;">
                        <input type="text" name="lesson_title" id="lessonTitleInput" required value="<?php echo htmlspecialchars($prefillTitle); ?>" placeholder="Tema / Título da aula dada *..." style="width:100%; padding:9px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.9rem; box-sizing:border-box;">
                    </div>
                    <div style="margin-bottom:10px;">
                        <textarea name="lesson_content" id="lessonContentInput" rows="3" required placeholder="Descreva o que foi trabalhado em aula *..." style="width:100%; padding:9px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.88rem; box-sizing:border-box; font-family:inherit;"><?php echo htmlspecialchars($prefillContent); ?></textarea>
                    </div>
                    <label style="display:inline-flex; align-items:center; gap:6px; font-size:0.82rem; color:#475569; cursor:pointer;">
                        <input type="checkbox" name="save_as_plan" value="1">
                        <span>Salvar este conteúdo no meu banco de planejamentos para reutilizar depois</span>
                    </label>
                </div>

                <?php if ($isPastDate): ?>
                <div style="margin-top: 20px; padding: 16px; background: #fffbeb; border: 1px solid #fde68a; border-left: 4px solid #d97706; border-radius: 10px;">
                    <label style="display:block; font-weight:700; color:#92400e; font-size:0.9rem; margin-bottom:6px;">
                        <i class="fas fa-exclamation-triangle"></i> Justificativa do Atraso na Chamada *
                    </label>
                    <p style="margin:0 0 8px 0; font-size:0.82rem; color:#78350f;">
                        Como esta chamada é de uma data passada (<?php echo date('d/m/Y', strtotime($dateParam)); ?>), explique brevemente para a coordenação o motivo do atraso.
                    </p>
                    <textarea name="late_justification" rows="2" required placeholder="Ex: Estava sem internet no dia / evento externo..." style="width:100%; padding:9px 12px; border:1px solid #fcd34d; border-radius:8px; box-sizing:border-box; font-family:inherit; font-size:0.88rem;"><?php echo htmlspecialchars($_POST['late_justification'] ?? $existingJustification); ?></textarea>
                </div>
                <?php endif; ?>

                <div style="margin-top: 24px; text-align: right;">
                    <button type="submit" class="btn-primary" style="padding: 15px 30px; font-size: 1rem; width: 100%; max-width: 300px;"><i class="fas fa-save"></i> Salvar</button>
                </div>
            </div>
        </form>

        <!-- Modal Importar Conteúdo do Planejamento (Quinzena / Semana / Modelo) -->
        <div id="importPlanModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; align-items:center; justify-content:center; padding:16px;">
            <div class="card-box" style="max-width:600px; width:100%; margin:0; padding:22px; max-height:85vh; display:flex; flex-direction:column;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                    <h3 style="margin:0; color:#0f172a; font-size:1.1rem;"><i class="fas fa-calendar-alt" style="color:var(--primary-color);"></i> Selecionar Quinzena / Planejamento</h3>
                    <button type="button" onclick="closeImportPlanModal()" style="background:#f1f5f9; border:none; width:30px; height:30px; border-radius:8px; font-weight:700; cursor:pointer;">&times;</button>
                </div>
                <?php
                    $modalCurYm = date('Y-m');
                    $modalMonthsMap = [
                        1=>'Janeiro', 2=>'Fevereiro', 3=>'Março', 4=>'Abril', 5=>'Maio', 6=>'Junho',
                        7=>'Julho', 8=>'Agosto', 9=>'Setembro', 10=>'Outubro', 11=>'Novembro', 12=>'Dezembro'
                    ];
                ?>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                    <select id="importPlanMonthFilter" onchange="filterImportPlanModal()" style="padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem; font-weight:600;">
                        <option value="<?php echo $modalCurYm; ?>" selected>Mês corrente (<?php echo $modalMonthsMap[(int)date('m')] . '/' . date('Y'); ?>)</option>
                        <option value="ALL">Todos os meses</option>
                        <?php for ($m = 1; $m <= 12; $m++):
                            $ym = sprintf('%04d-%02d', (int)date('Y'), $m);
                            if ($ym === $modalCurYm) continue;
                        ?>
                            <option value="<?php echo $ym; ?>"><?php echo $modalMonthsMap[$m] . '/' . date('Y'); ?></option>
                        <?php endfor; ?>
                    </select>
                    <input type="text" id="importPlanSearchInput" oninput="filterImportPlanModal()" placeholder="Buscar tema ou conteúdo..." style="flex:1; min-width:160px; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                </div>
                <div style="overflow-y:auto; display:flex; flex-direction:column; gap:10px; padding-right:4px;">
                    <?php if (!empty($courseScheduleItems)): ?>
                        <div style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#64748b; margin-top:4px;">Planejamento desta Turma</div>
                        <?php foreach ($courseScheduleItems as $csi): ?>
                            <button type="button"
                                    class="import-plan-item"
                                    data-kind="schedule"
                                    data-start="<?php echo $csi['start_date']; ?>"
                                    data-end="<?php echo $csi['end_date']; ?>"
                                    data-search="<?php echo htmlspecialchars(mb_strtolower($csi['title'] . ' ' . ($csi['content'] ?? '')), ENT_QUOTES); ?>"
                                    onclick='selectPlanFromModal(<?php echo htmlspecialchars(json_encode(["plan_id" => $csi["plan_id"] ?? "", "title" => $csi["title"], "content" => $csi["content"]]), ENT_QUOTES); ?>)'
                                    style="text-align:left; background:#faf5ff; border:1px solid #e9d5ff; border-radius:10px; padding:12px; cursor:pointer; width:100%;">
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:4px;">
                                    <strong style="color:#581c87; font-size:0.92rem;"><?php echo htmlspecialchars($csi['title']); ?></strong>
                                    <span style="background:#ede9fe; color:#6b21a8; padding:2px 8px; border-radius:999px; font-size:0.74rem; font-weight:700; white-space:nowrap;">
                                        <?php echo date('d/m', strtotime($csi['start_date'])) . ' – ' . date('d/m', strtotime($csi['end_date'])); ?>
                                    </span>
                                </div>
                                <?php if (!empty($csi['content'])): ?>
                                    <div style="font-size:0.82rem; color:#475569;"><?php echo htmlspecialchars(mb_strimwidth($csi['content'], 0, 140, '...')); ?></div>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php if (!empty($teacherPlans)): ?>
                        <div style="font-size:0.75rem; font-weight:700; text-transform:uppercase; color:#64748b; margin-top:8px;">Modelos Reutilizáveis</div>
                        <?php foreach ($teacherPlans as $tp): ?>
                            <button type="button"
                                    class="import-plan-item"
                                    data-kind="model"
                                    data-search="<?php echo htmlspecialchars(mb_strtolower($tp['title'] . ' ' . ($tp['content'] ?? '')), ENT_QUOTES); ?>"
                                    onclick='selectPlanFromModal(<?php echo htmlspecialchars(json_encode(["plan_id" => $tp["id"], "title" => $tp["title"], "content" => $tp["content"]]), ENT_QUOTES); ?>)'
                                    style="text-align:left; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px; cursor:pointer; width:100%;">
                                <strong style="color:#0f172a; font-size:0.92rem; display:block; margin-bottom:3px;"><?php echo htmlspecialchars($tp['title']); ?></strong>
                                <?php if (!empty($tp['content'])): ?>
                                    <div style="font-size:0.82rem; color:#475569;"><?php echo htmlspecialchars(mb_strimwidth($tp['content'], 0, 140, '...')); ?></div>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    <div id="importPlanEmptyMsg" style="display:none; text-align:center; padding:24px; color:#64748b; font-size:0.86rem;">
                        Nenhum planejamento encontrado para este filtro. Tente selecionar <strong>Todos os meses</strong>.
                    </div>
                </div>
            </div>
        </div>

        <script>
            function openImportPlanModal() {
                document.getElementById('importPlanModal').style.display = 'flex';
                filterImportPlanModal();
            }
            function closeImportPlanModal() {
                document.getElementById('importPlanModal').style.display = 'none';
            }
            function filterImportPlanModal() {
                const ym = document.getElementById('importPlanMonthFilter')?.value || 'ALL';
                const q = (document.getElementById('importPlanSearchInput')?.value || '').toLowerCase().trim();
                const mStart = ym !== 'ALL' ? ym + '-01' : '';
                const mEnd = ym !== 'ALL' ? ym + '-31' : '';
                let visible = 0;

                document.querySelectorAll('.import-plan-item').forEach(btn => {
                    const kind = btn.getAttribute('data-kind');
                    const hay = btn.getAttribute('data-search') || '';
                    let ok = (!q || hay.includes(q));
                    if (ok && kind === 'schedule' && ym !== 'ALL') {
                        const s = btn.getAttribute('data-start') || '';
                        const e = btn.getAttribute('data-end') || '';
                        ok = (s <= mEnd && e >= mStart);
                    }
                    btn.style.display = ok ? 'block' : 'none';
                    if (ok) visible++;
                });

                const emptyEl = document.getElementById('importPlanEmptyMsg');
                if (emptyEl) emptyEl.style.display = visible === 0 ? 'block' : 'none';
            }
            function selectPlanFromModal(item) {
                document.getElementById('lessonTitleInput').value = item.title || '';
                document.getElementById('lessonContentInput').value = item.content || '';
                const pidEl = document.getElementById('lessonPlanIdInput');
                if (pidEl) pidEl.value = item.plan_id || '';
                closeImportPlanModal();
            }
            function updateAttendanceCounter() {
                const boxes = document.querySelectorAll('.student-checkbox');
                let absent = 0;
                boxes.forEach(b => { if (b.checked) absent++; });
                const present = boxes.length - absent;
                const el = document.getElementById('attendanceCounter');
                if (el) el.textContent = present + ' presentes • ' + absent + ' faltas';
            }
            function markAllAttendance(isAbsent) {
                document.querySelectorAll('.student-checkbox').forEach(b => {
                    const row = document.querySelector('label[for="' + b.id + '"]');
                    if (!row || row.style.display !== 'none') b.checked = isAbsent;
                });
                updateAttendanceCounter();
            }
            function filterAttendanceList() {
                const q = (document.getElementById('attSearchInput')?.value || '').toLowerCase().trim();
                document.querySelectorAll('.student-row').forEach(row => {
                    const name = row.getAttribute('data-name') || '';
                    row.style.display = (!q || name.includes(q)) ? 'flex' : 'none';
                });
            }
            function applyLessonPlan(sel) {
                const opt = sel.options[sel.selectedIndex];
                if (!opt || !opt.hasAttribute('data-title')) return;
                document.getElementById('lessonTitleInput').value = opt.getAttribute('data-title') || '';
                document.getElementById('lessonContentInput').value = opt.getAttribute('data-content') || '';
            }
            document.addEventListener('DOMContentLoaded', updateAttendanceCounter);
        </script>
    <?php endif; ?>
</div>

<?php include '../includes/teacher_footer.php'; ?>