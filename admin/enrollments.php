<?php
// admin/enrollments.php
ob_start();
session_start();
require_once '../config/database.php';
require_once '../includes/enrollment_logic.php'; // Usa a lógica central
require_once '../includes/schema_upgrade.php';
ensureGuardianPortalSchema($pdo);

ini_set('display_errors', 1); error_reporting(E_ALL);

// Configs básicas
$defaultDueDay = 10;
$fineMonths = 0;
try {
    $stmtConfig = $pdo->query("SELECT defaultDueDay, terminationFineMonths FROM system_settings WHERE id = 1");
    $sysConfig = $stmtConfig->fetch();
    if ($sysConfig) {
        $defaultDueDay = $sysConfig['defaultDueDay'] ?? 10;
        $fineMonths = (int)($sysConfig['terminationFineMonths'] ?? 0);
    }
} catch (Exception $e) {}

// PROCESSAMENTO POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $sid = (int)$_POST['student_id'];
    $cid = (int)$_POST['course_id'];

    try {
        $pdo->beginTransaction();

        if ($_POST['action'] === 'cancel_enrollment') {
            $monthlyFee = (float)$_POST['monthly_fee'];
            cancelarMatricula($pdo, $sid, $cid, $monthlyFee);
            $msgType = 'canceled';
        }
        elseif ($_POST['action'] === 'approve_enrollment') {
            $stmtE = $pdo->prepare("SELECT customMonthlyFee, scholarshipPercentage, customDueDay FROM enrollments WHERE studentId=:s AND courseId=:c");
            $stmtE->execute([':s'=>$sid, ':c'=>$cid]);
            $enroll = $stmtE->fetch();

            if ($enroll) {
                $finalFee = 0;
                if (!empty($enroll['customMonthlyFee']) && $enroll['customMonthlyFee'] > 0) {
                    $finalFee = $enroll['customMonthlyFee'];
                } else {
                    $stmtC = $pdo->prepare("SELECT monthlyFee FROM courses WHERE id = :id");
                    $stmtC->execute([':id' => $cid]);
                    $baseFee = (float)$stmtC->fetchColumn();
                    $scholarship = (float)$enroll['scholarshipPercentage'];
                    $finalFee = max(0, $baseFee - ($baseFee * ($scholarship / 100)));
                }
                $dueDay = !empty($enroll['customDueDay']) ? $enroll['customDueDay'] : $defaultDueDay;
                
                // Reativa usando a data de hoje como base
                reativarMatricula($pdo, $sid, $cid, $finalFee, $dueDay, date('Y-m-d'));
            }
            $msgType = 'approved';
        }
        elseif ($_POST['action'] === 'approve_course_change') {
            $reqId = (int)($_POST['req_id'] ?? 0);
            $stR = $pdo->prepare("SELECT * FROM course_change_requests WHERE id = ? AND status = 'pending' LIMIT 1");
            $stR->execute([$reqId]);
            $req = $stR->fetch(PDO::FETCH_ASSOC);
            if ($req) {
                $rSid = (int)$req['student_id'];
                $rCur = (int)$req['current_course_id'];
                $rDes = (int)$req['desired_course_id'];
                $chkEx = $pdo->prepare("SELECT COUNT(*) FROM enrollments WHERE studentId = ? AND courseId = ?");
                $chkEx->execute([$rSid, $rDes]);
                if ((int)$chkEx->fetchColumn() > 0) {
                    throw new Exception("O aluno já possui matrícula na turma de destino.");
                }
                $pdo->prepare("UPDATE enrollments SET courseId = ? WHERE studentId = ? AND courseId = ?")->execute([$rDes, $rSid, $rCur]);
                $pdo->prepare("UPDATE payments SET courseId = ? WHERE studentId = ? AND courseId = ? AND status IN ('Pendente', 'Atrasado')")->execute([$rDes, $rSid, $rCur]);
                $pdo->prepare("UPDATE course_change_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")->execute([(int)($_SESSION['user_id'] ?? 0), $reqId]);
            }
            $msgType = 'change_approved';
        }
        elseif ($_POST['action'] === 'reject_course_change') {
            $reqId = (int)($_POST['req_id'] ?? 0);
            $pdo->prepare("UPDATE course_change_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'")
                ->execute([(int)($_SESSION['user_id'] ?? 0), $reqId]);
            $msgType = 'change_rejected';
        }

        $pdo->commit();
        header("Location: enrollments.php?msg=$msgType");
        exit;

    } catch (Exception $e) {
        $pdo->rollBack();
        header("Location: enrollments.php?msg=error&err=" . urlencode($e->getMessage()));
        exit;
    }
}

// VIEW
$pageTitle = "Gestão de Matrículas";
include '../includes/admin_header.php';
if (function_exists('checkRole')) checkRole(['admin', 'superadmin']);

// Mensagens
$msg = '';
if (isset($_GET['msg'])) {
    if ($_GET['msg'] == 'approved') $msg = '<div class="alert alert-success">Matrícula <b>APROVADA/REATIVADA</b>! Financeiro ajustado. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    if ($_GET['msg'] == 'error') $msg = '<div class="alert alert-danger">Erro: '.htmlspecialchars($_GET['err'] ?? '').' <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    if ($_GET['msg'] == 'canceled') $msg = '<div class="alert alert-warning">Matrícula <b>CANCELADA</b>. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    if ($_GET['msg'] == 'change_approved') $msg = '<div class="alert alert-success"><b>Mudança de turma aprovada!</b> Matrícula e faturas pendentes transferidas. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    if ($_GET['msg'] == 'change_rejected') $msg = '<div class="alert alert-warning">Solicitação de mudança de turma <b>recusada</b>. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
}

// Filtros
$filterCourse = isset($_GET['course']) ? (int)$_GET['course'] : 0;
$filterStatus = isset($_GET['status']) ? $_GET['status'] : '';
$search = isset($_GET['search']) ? $_GET['search'] : '';
$where = "WHERE 1=1"; $params = [];
if ($filterCourse) { $where .= " AND e.courseId = :cid"; $params[':cid'] = $filterCourse; }
if ($filterStatus) { $where .= " AND e.status = :st"; $params[':st'] = $filterStatus; }
if ($search) { $where .= " AND (u.firstName LIKE :s OR u.lastName LIKE :s OR u.email LIKE :s)"; $params[':s'] = "%$search%"; }

$coursesList = $pdo->query("SELECT id, name FROM courses ORDER BY name ASC")->fetchAll();
$enrollCounts = ['ALL' => 0, 'Aprovada' => 0, 'Pendente' => 0, 'Concluida' => 0, 'Cancelada' => 0, 'UNENROLLED' => 0];
try {
    foreach ($pdo->query("SELECT status, COUNT(*) as qty FROM enrollments GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $ec) {
        $q = (int)$ec['qty'];
        $enrollCounts['ALL'] += $q;
        if (isset($enrollCounts[$ec['status']])) $enrollCounts[$ec['status']] += $q;
    }
    $enrollCounts['UNENROLLED'] = (int)$pdo->query("SELECT COUNT(*) FROM users u WHERE u.role = 'student' AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.studentId = u.id)")->fetchColumn();
} catch (Exception $e) {}

$enrollments = [];
$unenrolledStudents = [];
if ($filterStatus === 'UNENROLLED') {
    $uSql = "SELECT u.id, u.firstName, u.lastName, u.email, u.cpf, u.phone, u.profilePicture, u.created_at
             FROM users u
             WHERE u.role = 'student' AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.studentId = u.id)";
    $uParams = [];
    if ($search !== '') {
        $uSql .= " AND (CONCAT(u.firstName, ' ', COALESCE(u.lastName,'')) LIKE :s OR u.email LIKE :s OR u.cpf LIKE :s)";
        $uParams[':s'] = "%$search%";
    }
    $uSql .= " ORDER BY u.id DESC";
    $stU = $pdo->prepare($uSql);
    $stU->execute($uParams);
    $unenrolledStudents = $stU->fetchAll(PDO::FETCH_ASSOC);
} else {
    $sql = "SELECT e.*, u.firstName, u.lastName, u.email, u.profilePicture, c.name as courseName, c.monthlyFee as baseFee 
            FROM enrollments e JOIN users u ON e.studentId = u.id JOIN courses c ON e.courseId = c.id $where ORDER BY e.enrollmentDate DESC";
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    $enrollments = $stmt->fetchAll();

    // Quando busca por nome/email sem filtro de turma/status, inclui alunos sem matrícula para facilitar atribuição
    if ($search !== '' && $filterCourse === 0 && $filterStatus === '') {
        $stU = $pdo->prepare("SELECT u.id, u.firstName, u.lastName, u.email, u.cpf, u.phone, u.profilePicture, u.created_at
                              FROM users u
                              WHERE u.role = 'student'
                                AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.studentId = u.id)
                                AND (CONCAT(u.firstName, ' ', COALESCE(u.lastName,'')) LIKE :s OR u.email LIKE :s OR u.cpf LIKE :s)
                              ORDER BY u.firstName ASC LIMIT 20");
        $stU->execute([':s' => "%$search%"]);
        $unenrolledStudents = $stU->fetchAll(PDO::FETCH_ASSOC);
    }
}

function buildEnrollQueryUrl($overrides = []) {
    $base = [
        'course' => $_GET['course'] ?? 0,
        'status' => $_GET['status'] ?? '',
        'search' => $_GET['search'] ?? ''
    ];
    return 'enrollments.php?' . http_build_query(array_merge($base, $overrides));
}
?>

<div class="content-wrapper">
    <?php echo $msg; ?>

    <?php
    $pendingChangeRequests = [];
    try {
        $pendingChangeRequests = $pdo->query("
            SELECT r.*, u.firstName, u.lastName, c1.name AS current_course, c2.name AS desired_course
            FROM course_change_requests r
            JOIN users u ON u.id = r.student_id
            JOIN courses c1 ON c1.id = r.current_course_id
            JOIN courses c2 ON c2.id = r.desired_course_id
            WHERE r.status = 'pending'
            ORDER BY r.created_at ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
    if (!empty($pendingChangeRequests)):
    ?>
    <div class="card-box" style="margin-bottom:18px; border-left:4px solid #f59e0b; background:#fffbeb;">
        <h4 style="margin:0 0 10px 0; color:#92400e;"><i class="fas fa-exchange-alt"></i> Solicitações de Mudança de Turma (<?php echo count($pendingChangeRequests); ?>)</h4>
        <?php foreach ($pendingChangeRequests as $pcr): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; padding:8px 0; border-bottom:1px solid #fde68a;">
                <div>
                    <strong><?php echo htmlspecialchars(trim($pcr['firstName'] . ' ' . $pcr['lastName'])); ?></strong>:
                    <span><?php echo htmlspecialchars($pcr['current_course']); ?></span> → <strong><?php echo htmlspecialchars($pcr['desired_course']); ?></strong>
                    <?php if (!empty($pcr['reason'])): ?>
                        <div style="font-size:0.82rem; color:#78350f;">Motivo: <?php echo htmlspecialchars($pcr['reason']); ?></div>
                    <?php endif; ?>
                </div>
                <div style="display:flex; gap:6px;">
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="action" value="approve_course_change">
                        <input type="hidden" name="student_id" value="<?php echo (int)$pcr['student_id']; ?>">
                        <input type="hidden" name="course_id" value="<?php echo (int)$pcr['current_course_id']; ?>">
                        <input type="hidden" name="req_id" value="<?php echo (int)$pcr['id']; ?>">
                        <button type="submit" class="btn-save" style="background:#16a34a; color:#fff; border:none; padding:6px 12px; font-size:0.8rem; cursor:pointer;"><i class="fas fa-check"></i> Aprovar Mudança</button>
                    </form>
                    <form method="POST" style="margin:0;">
                        <input type="hidden" name="action" value="reject_course_change">
                        <input type="hidden" name="student_id" value="<?php echo (int)$pcr['student_id']; ?>">
                        <input type="hidden" name="course_id" value="<?php echo (int)$pcr['current_course_id']; ?>">
                        <input type="hidden" name="req_id" value="<?php echo (int)$pcr['id']; ?>">
                        <button type="submit" class="btn-save" style="background:#dc2626; color:#fff; border:none; padding:6px 12px; font-size:0.8rem; cursor:pointer;"><i class="fas fa-times"></i> Recusar</button>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="page-header" style="margin-bottom: 18px;">
        <div class="page-title-group">
            <h3 style="margin:0;">Gestão de Matrículas</h3>
            <span class="badge-count" style="font-variant-numeric: tabular-nums;"><?php echo count($enrollments); ?></span>
        </div>
        <a href="enrollment_form.php" class="btn-save btn-primary" style="text-decoration:none;">
            <i class="fas fa-plus" style="margin-right: 6px;"></i> Nova Matrícula
        </a>
    </div>

    <div class="kpi-filter-grid">
        <a href="<?php echo buildEnrollQueryUrl(['status' => '']); ?>" class="kpi-filter-card <?php echo ($filterStatus === '') ? 'active' : ''; ?>">
            <div><div class="kf-label">Todas</div><div class="kf-count"><?php echo $enrollCounts['ALL']; ?></div></div>
            <div class="kf-icon" style="background:#f1f5f9; color:#334155;"><i class="fas fa-layer-group"></i></div>
        </a>
        <a href="<?php echo buildEnrollQueryUrl(['status' => 'Aprovada']); ?>" class="kpi-filter-card <?php echo ($filterStatus === 'Aprovada') ? 'active' : ''; ?>">
            <div><div class="kf-label">Aprovadas</div><div class="kf-count" style="color:#15803d;"><?php echo $enrollCounts['Aprovada']; ?></div></div>
            <div class="kf-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-check-circle"></i></div>
        </a>
        <a href="<?php echo buildEnrollQueryUrl(['status' => 'Pendente']); ?>" class="kpi-filter-card <?php echo ($filterStatus === 'Pendente') ? 'active' : ''; ?>">
            <div><div class="kf-label">Pendentes</div><div class="kf-count" style="color:#b45309;"><?php echo $enrollCounts['Pendente']; ?></div></div>
            <div class="kf-icon" style="background:#fef3c7; color:#b45309;"><i class="fas fa-clock"></i></div>
        </a>
        <a href="<?php echo buildEnrollQueryUrl(['status' => 'Concluida']); ?>" class="kpi-filter-card <?php echo ($filterStatus === 'Concluida') ? 'active' : ''; ?>">
            <div><div class="kf-label">Concluídas</div><div class="kf-count" style="color:#1d4ed8;"><?php echo $enrollCounts['Concluida']; ?></div></div>
            <div class="kf-icon" style="background:#dbeafe; color:#1d4ed8;"><i class="fas fa-graduation-cap"></i></div>
        </a>
        <a href="<?php echo buildEnrollQueryUrl(['status' => 'Cancelada']); ?>" class="kpi-filter-card <?php echo ($filterStatus === 'Cancelada') ? 'active' : ''; ?>">
            <div><div class="kf-label">Canceladas</div><div class="kf-count" style="color:#b91c1c;"><?php echo $enrollCounts['Cancelada']; ?></div></div>
            <div class="kf-icon" style="background:#fee2e2; color:#b91c1c;"><i class="fas fa-ban"></i></div>
        </a>
        <a href="<?php echo buildEnrollQueryUrl(['status' => 'UNENROLLED', 'course' => 0]); ?>" class="kpi-filter-card <?php echo ($filterStatus === 'UNENROLLED') ? 'active' : ''; ?>">
            <div><div class="kf-label">Sem Matrícula</div><div class="kf-count" style="color:#475569;"><?php echo $enrollCounts['UNENROLLED']; ?></div></div>
            <div class="kf-icon" style="background:#f1f5f9; color:#475569;"><i class="fas fa-user-plus"></i></div>
        </a>
    </div>

    <form method="GET" class="unified-filter-bar">
        <input type="hidden" name="status" value="<?php echo htmlspecialchars($filterStatus); ?>">
        <div style="flex: 2; min-width: 220px; position: relative;">
            <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#94a3b8;"></i>
            <input type="text" name="search" class="form-control" placeholder="Buscar aluno por nome ou e-mail..." value="<?php echo htmlspecialchars($search); ?>" style="width: 100%; padding-left: 36px; box-sizing: border-box;">
        </div>
        <div style="flex: 1; min-width: 200px;">
            <select name="course" class="form-control" style="width: 100%;" onchange="this.form.submit()">
                <option value="0">Todas as Turmas / Cursos</option>
                <?php foreach ($coursesList as $c): echo "<option value='{$c['id']}' ".($filterCourse==$c['id']?'selected':'').">".htmlspecialchars($c['name'])."</option>"; endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn-save btn-primary" style="padding: 9px 18px;">Filtrar</button>
        <?php if ($filterCourse > 0 || $filterStatus !== '' || $search !== ''): ?>
            <a href="enrollments.php" class="btn-save" style="background:#f1f5f9; color:#475569; text-decoration:none; padding: 9px 14px;"><i class="fas fa-times"></i> Limpar</a>
        <?php endif; ?>
    </form>
            <?php if ($search || $filterCourse || $filterStatus): ?><a href="enrollments.php" class="btn-clear" style="height:38px;width:38px;display:flex;align-items:center;justify-content:center;"><i class="fas fa-times"></i></a><?php endif; ?>
        </form>
    </div>

    <?php if (!empty($unenrolledStudents)): ?>
    <div class="card-box" style="padding: 0; overflow: hidden; margin-bottom: 18px; border-left: 4px solid #16a34a;">
        <div style="padding: 12px 18px; background: #f0fdf4; border-bottom: 1px solid #bbf7d0; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
            <strong style="color:#166534;"><i class="fas fa-user-plus"></i> Alunos sem matrícula (<?php echo count($unenrolledStudents); ?>)</strong>
            <small style="color:#15803d;">Pode ser um aluno pendente de turma ou responsável cadastrado como aluno — use "Atribuir Turma" ou "Editar Perfil".</small>
        </div>
        <div class="table-responsive">
            <table class="custom-table">
                <thead><tr><th>Aluno</th><th>Contato / CPF</th><th>Cadastro</th><th style="text-align:right;">Ação</th></tr></thead>
                <tbody>
                    <?php foreach ($unenrolledStudents as $us): ?>
                        <tr>
                            <td>
                                <strong><?php echo htmlspecialchars(trim($us['firstName'] . ' ' . ($us['lastName'] ?? ''))); ?></strong>
                                <div style="font-size:0.8rem; color:#64748b;"><?php echo htmlspecialchars($us['email']); ?></div>
                            </td>
                            <td style="font-size:0.84rem; color:#475569;">
                                <?php echo htmlspecialchars($us['phone'] ?: ($us['cpf'] ?: '-')); ?>
                            </td>
                            <td style="font-size:0.84rem; color:#64748b;">
                                <?php echo !empty($us['created_at']) ? date('d/m/Y', strtotime($us['created_at'])) : '-'; ?>
                            </td>
                            <td style="text-align:right; white-space:nowrap;">
                                <a href="user_form.php?id=<?php echo (int)$us['id']; ?>" class="btn-save" style="background:#f1f5f9; color:#334155; padding:6px 10px; font-size:0.82rem; text-decoration:none; display:inline-flex; align-items:center; gap:5px; margin-right:6px;" title="Ver ou corrigir perfil (ex: alterar para Responsável)">
                                    <i class="fas fa-user-edit"></i> Editar Perfil
                                </a>
                                <a href="enrollment_form.php?sid=<?php echo (int)$us['id']; ?>" class="btn-save btn-primary" style="background:#16a34a; padding:6px 12px; font-size:0.82rem; text-decoration:none; display:inline-flex; align-items:center; gap:5px;">
                                    <i class="fas fa-plus"></i> Atribuir Turma
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($filterStatus !== 'UNENROLLED'): ?>
    <div class="card-box" style="padding: 0; overflow: hidden;">
        <div class="table-responsive">
            <table class="custom-table">
                <thead><tr><th>Aluno</th><th>Curso</th><th>Início</th><th>Financeiro</th><th>Status</th><th style="text-align: right;">Ações</th></tr></thead>
                <tbody>
                    <?php if (count($enrollments) == 0): ?><tr><td colspan="6" class="empty-state">Nenhuma matrícula.</td></tr><?php else: ?>
                    <?php foreach ($enrollments as $e): 
                        $rawStatus = $e['status'];
                        // Normalização visual do status (se estiver vazio vira Pendente)
                        if(empty($rawStatus) || $rawStatus == 'Pendente') { $rawStatus = 'Pendente'; $statusColor = '#f39c12'; }
                        elseif($rawStatus == 'Aprovada' || $rawStatus == 'Ativo') $statusColor = '#27ae60';
                        elseif($rawStatus == 'Cancelada' || $rawStatus == 'Cancelado') { $rawStatus = 'Cancelada'; $statusColor = '#e74c3c'; }
                        elseif($rawStatus == 'Concluido') $statusColor = '#3498db';
                        else $statusColor = '#95a5a6';
                        
                        $statusText = ucfirst($rawStatus);
                        
                        $baseFee = (float)$e['baseFee'];
                        $finalFee = (!empty($e['customMonthlyFee']) && $e['customMonthlyFee'] > 0) ? (float)$e['customMonthlyFee'] : max(0, $baseFee - ($baseFee * ($e['scholarshipPercentage'] / 100)));
                        $finInfo = "R$ " . number_format($finalFee, 2, ',', '.');
                    ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($e['firstName'] . ' ' . $e['lastName']); ?></strong><br><small><?php echo htmlspecialchars($e['email']); ?></small></td>
                        <td><?php echo htmlspecialchars($e['courseName']); ?></td>
                        <td><?php echo date('d/m/Y', strtotime($e['enrollmentDate'])); ?></td>
                        <td><?php echo $finInfo; ?></td>
                        <td><span class="badge" style="background-color: <?php echo $statusColor; ?>;"><?php echo $statusText; ?></span></td>
                        <td style="text-align: right;">
                            <div class="actions-cell" style="justify-content: flex-end;">
                                <?php if($rawStatus == 'Pendente' || $rawStatus == 'Cancelada'): ?>
                                    <button class="btn-action btn-edit" style="color:#27ae60; border-color:#27ae60;" onclick="openApproveModal(<?php echo $e['studentId']; ?>, <?php echo $e['courseId']; ?>, '<?php echo addslashes($e['firstName']); ?>')"><i class="fas fa-check"></i></button>
                                <?php endif; ?>
                                <a href="enrollment_form.php?sid=<?php echo $e['studentId']; ?>&cid=<?php echo $e['courseId']; ?>" class="btn-action btn-edit" title="Editar"><i class="fas fa-edit"></i></a>
                                <?php if($rawStatus != 'Cancelada'): ?>
                                <a href="../includes/generate_id_card_pdf.php?student_id=<?php echo $e['studentId']; ?>&course_id=<?php echo $e['courseId']; ?>" target="_blank" class="btn-action btn-edit" title="Emitir Carteirinha" style="color:#3498db; border-color:#3498db;"><i class="fas fa-id-badge"></i></a>
                                <button class="btn-action btn-delete" title="Cancelar" onclick="openCancelModal(<?php echo $e['studentId']; ?>, <?php echo $e['courseId']; ?>, '<?php echo addslashes($e['firstName']); ?>', <?php echo $finalFee; ?>)"><i class="fas fa-trash"></i></button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php elseif (empty($unenrolledStudents)): ?>
        <div class="card-box" style="text-align:center; padding:30px; color:#64748b;">
            Nenhum aluno sem matrícula encontrado.
        </div>
    <?php endif; ?>
</div>

<div id="approveModal" class="modal-overlay" style="display: none;">
    <div class="modal-card confirm-card">
        <div class="modal-icon-wrapper" style="background:#e8f5e9;color:#27ae60;"><i class="fas fa-check-circle"></i></div>
        <h3 class="modal-h3">Aprovar / Reativar</h3>
        <p class="modal-p">Reativar: <strong id="approveInfo"></strong>?</p>
        <p class="modal-p" style="font-size:0.8rem;">O sistema irá gerar cobranças pendentes até o final do ano, <b>respeitando os meses já pagos</b>.</p>
        <form method="POST"><input type="hidden" name="action" value="approve_enrollment"><input type="hidden" name="student_id" id="approveSid"><input type="hidden" name="course_id" id="approveCid">
            <div class="modal-actions"><button type="button" class="btn-modal-cancel" onclick="closeModals()">Voltar</button><button type="submit" class="btn-modal-confirm" style="background:#27ae60;">Confirmar</button></div>
        </form>
    </div>
</div>

<div id="cancelModal" class="modal-overlay" style="display: none;">
    <div class="modal-card confirm-card" style="border-top:4px solid #c0392b;">
        <div class="modal-icon-wrapper" style="background-color:#fdedec;"><i class="fas fa-exclamation-triangle" style="color:#c0392b;"></i></div>
        <h3 class="modal-h3">Cancelar Matrícula?</h3>
        <p class="modal-p" id="cancelInfoText"></p>
        <form method="POST"><input type="hidden" name="action" value="cancel_enrollment"><input type="hidden" name="student_id" id="cancelSid"><input type="hidden" name="course_id" id="cancelCid"><input type="hidden" name="monthly_fee" id="cancelFee">
            <div class="modal-actions"><button type="button" class="btn-modal-cancel" onclick="closeModals()">Voltar</button><button type="submit" class="btn-modal-confirm active-danger">Cancelar e Multar</button></div>
        </form>
    </div>
</div>

<script>
    const fineMonthsConfig = <?php echo $fineMonths; ?>;
    function closeModals() { document.getElementById('cancelModal').style.display='none'; document.getElementById('approveModal').style.display='none'; }
    function openCancelModal(sid, cid, name, fee) {
        document.getElementById('cancelSid').value = sid; document.getElementById('cancelCid').value = cid; document.getElementById('cancelFee').value = fee;
        let msg = `Cancelar matrícula de <strong>${name}</strong>?`;
        if (fineMonthsConfig > 0 && fee > 0) {
            msg += `<br><br><div style="background:#fff5f5;padding:10px;border:1px solid #feb2b2;border-radius:5px;text-align:left;color:#c0392b;"><strong>⚠️ Multa Rescisória:</strong> ${(fee * fineMonthsConfig).toLocaleString('pt-BR',{style:'currency',currency:'BRL'})} (${fineMonthsConfig} meses).</div>`;
        }
        document.getElementById('cancelInfoText').innerHTML = msg;
        document.getElementById('cancelModal').style.display = 'flex';
    }
    function openApproveModal(sid, cid, name) {
        document.getElementById('approveSid').value = sid; document.getElementById('approveCid').value = cid; document.getElementById('approveInfo').innerText = name;
        document.getElementById('approveModal').style.display = 'flex';
    }
    window.onclick = function(e) { if(e.target.className === 'modal-overlay') closeModals(); }
</script>

<style>
    .table-responsive { width: 100%; overflow-x: auto; }
    .custom-table { width: 100%; border-collapse: separate; border-spacing: 0; min-width: 600px; }
    .custom-table th { background: #f8f9fa; padding: 12px; text-align: left; border-bottom: 2px solid #e9ecef; }
    .custom-table td { padding: 12px; border-bottom: 1px solid #e9ecef; vertical-align: middle; }

    .modal-overlay { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; display: flex; justify-content: center; align-items: center; }
    .modal-card { background: white; padding: 25px; border-radius: 8px; width: 90%; max-width: 400px; text-align: center; box-shadow: 0 5px 15px rgba(0,0,0,0.2); }
    .modal-icon-wrapper { width: 60px; height: 60px; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 15px; font-size: 1.5rem; }
    .modal-actions { display: flex; gap: 10px; justify-content: center; margin-top: 20px; }
    .btn-modal-cancel { background: #e0e0e0; color: #333; border: none; padding: 10px 20px; border-radius: 4px; cursor: pointer; font-weight: 600; }
    .btn-modal-confirm { background: #3498db; color: white; border: none; padding: 10px 20px; border-radius: 4px; cursor: pointer; font-weight: 600; }
    .active-danger { background: #c0392b !important; }
    .badge { padding: 4px 8px; border-radius: 4px; font-size: 0.75rem; font-weight: 700; color: white; }
    .btn-clear { background: #f1f1f1; border: 1px solid #ddd; border-radius: 4px; color: #666; }
</style>
<?php include '../includes/admin_footer.php'; ?>