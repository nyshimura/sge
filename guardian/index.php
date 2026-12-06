<?php
// guardian/index.php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/guardian_helper.php';

checkLogin();
ensureGuardianPortalSchema($pdo);

// Se estava atuando como filho e abriu guardian/index.php direto, restaura sessão do responsável
if (!empty($_SESSION['guardian_actor_id'])) {
    $_SESSION['user_id'] = (int)$_SESSION['guardian_actor_id'];
    $_SESSION['user_name'] = $_SESSION['guardian_actor_name'] ?? $_SESSION['user_name'];
    $_SESSION['user_role'] = $_SESSION['guardian_actor_role'] ?? 'guardian';
    $_SESSION['user_pic'] = $_SESSION['guardian_actor_pic'] ?? '';
    unset($_SESSION['guardian_actor_id'], $_SESSION['guardian_actor_name'], $_SESSION['guardian_actor_role'], $_SESSION['guardian_actor_pic']);
}

$guardianId = (int)$_SESSION['user_id'];
$stMe = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
$stMe->execute([$guardianId]);
$me = $stMe->fetch(PDO::FETCH_ASSOC);
if (!$me) {
    header("Location: ../login.php");
    exit;
}

$gFullName = trim(($me['firstName'] ?? '') . ' ' . ($me['lastName'] ?? ''));
$gEmail = trim((string)($me['email'] ?? ''));
$gCpf = trim((string)($me['cpf'] ?? ''));
$gPhone = trim((string)($me['phone'] ?? ''));

// Vincula automaticamente quaisquer novos filhos com o mesmo e-mail/CPF do responsável
linkChildrenToGuardian($pdo, $guardianId, $gEmail, $gCpf);

$feedback = '';

// --- AÇÕES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="g-alert g-alert-err">Token de segurança inválido.</div>';
    } else {
        $action = $_POST['action'];

        // 1. Cadastrar Novo Filho(a)
        if ($action === 'create_child') {
            $cFirst = trim($_POST['firstName'] ?? '');
            $cLast  = trim($_POST['lastName'] ?? '');
            $cBirth = $_POST['birthDate'] ?? '';
            $cEmail = trim($_POST['email'] ?? '');
            $cPass  = trim($_POST['password'] ?? '');
            $cCpf   = trim($_POST['cpf'] ?? '');

            if ($cFirst === '' || $cLast === '' || $cBirth === '' || $cEmail === '' || strlen($cPass) < 6) {
                $feedback = '<div class="g-alert g-alert-err">Preencha nome, sobrenome, data de nascimento, e-mail e senha (mínimo 6 caracteres).</div>';
            } elseif (!empty($cCpf) && !isValidCPF($cCpf)) {
                $feedback = '<div class="g-alert g-alert-err">O CPF informado para o aluno é inválido.</div>';
            } else {
                $chk = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                $chk->execute([$cEmail]);
                if ($chk->fetchColumn()) {
                    $feedback = '<div class="g-alert g-alert-err">Já existe um cadastro com este e-mail. Use a opção "Vincular Filho Existente".</div>';
                } else {
                    $dob = new DateTime($cBirth);
                    $age = (new DateTime())->diff($dob)->y;
                    $hash = password_hash($cPass, PASSWORD_DEFAULT);
                    $cCpfFmt = !empty($cCpf) ? formatCPF($cCpf) : null;
                    $childPic = generateDicebearAvatar($cFirst . ' ' . $cLast);

                    $ins = $pdo->prepare("
                        INSERT INTO users (firstName, lastName, email, cpf, password_hash, birthDate, age, role, profilePicture, guardianName, guardianCPF, guardianEmail, guardianPhone, guardian_user_id, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'student', ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $ins->execute([
                        $cFirst, $cLast, $cEmail, $cCpfFmt, $hash, $cBirth, $age, $childPic,
                        $gFullName, $gCpf !== '' ? $gCpf : null, $gEmail, $gPhone !== '' ? $gPhone : null, $guardianId
                    ]);
                    $feedback = '<div class="g-alert g-alert-ok"><strong>Filho(a) cadastrado(a) com sucesso!</strong> Já vinculado ao seu painel.</div>';
                }
            }
        }
        // 2. Vincular Filho Existente por e-mail
        elseif ($action === 'link_existing_child') {
            $childEmail = trim($_POST['child_email'] ?? '');
            if ($childEmail === '') {
                $feedback = '<div class="g-alert g-alert-err">Informe o e-mail do aluno.</div>';
            } else {
                $stC = $pdo->prepare("SELECT id, firstName, guardianEmail, guardianCPF FROM users WHERE role = 'student' AND LOWER(TRIM(email)) = LOWER(?) LIMIT 1");
                $stC->execute([$childEmail]);
                $found = $stC->fetch(PDO::FETCH_ASSOC);
                if (!$found) {
                    $feedback = '<div class="g-alert g-alert-err">Nenhum aluno encontrado com esse e-mail.</div>';
                } else {
                    $pdo->prepare("
                        UPDATE users
                        SET guardian_user_id = ?,
                            guardianEmail = COALESCE(NULLIF(guardianEmail, ''), ?),
                            guardianCPF = COALESCE(NULLIF(guardianCPF, ''), ?),
                            guardianName = COALESCE(NULLIF(guardianName, ''), ?)
                        WHERE id = ?
                    ")->execute([$guardianId, $gEmail, $gCpf !== '' ? $gCpf : null, $gFullName, (int)$found['id']]);
                    $feedback = '<div class="g-alert g-alert-ok"><strong>' . htmlspecialchars($found['firstName']) . '</strong> vinculado(a) ao seu painel!</div>';
                }
            }
        }
        // 3. Responder Termo de Evento de um filho diretamente
        elseif ($action === 'respond_event_term') {
            $tId = (int)($_POST['term_id'] ?? 0);
            $sId = (int)($_POST['student_id'] ?? 0);
            $respVal = ($_POST['response'] ?? '') === 'accepted' ? 'accepted' : (($_POST['response'] ?? '') === 'declined' ? 'declined' : '');
            $myChildren = getGuardianChildren($pdo, $guardianId, $gEmail, $gCpf);
            $allowedIds = array_map(fn($c) => (int)$c['id'], $myChildren);
            if ($tId > 0 && $respVal !== '' && in_array($sId, $allowedIds, true)) {
                $chkR = $pdo->prepare("SELECT id FROM event_term_responses WHERE term_id = ? AND studentId = ? LIMIT 1");
                $chkR->execute([$tId, $sId]);
                if ($chkR->fetchColumn()) {
                    $pdo->prepare("UPDATE event_term_responses SET status = ?, responded_at = NOW() WHERE term_id = ? AND studentId = ?")->execute([$respVal, $tId, $sId]);
                } else {
                    $pdo->prepare("INSERT INTO event_term_responses (term_id, studentId, status, responded_at) VALUES (?, ?, ?, NOW())")->execute([$tId, $sId, $respVal]);
                }
                $feedback = '<div class="g-alert g-alert-ok">' . ($respVal === 'accepted' ? 'Termo aceito com sucesso!' : 'Resposta de recusa registrada.') . '</div>';
            }
        }
        // 4. Assinar Termo de Uso de Imagem da matrícula do filho
        elseif ($action === 'sign_image_term') {
            $sId = (int)($_POST['student_id'] ?? 0);
            $cId = (int)($_POST['course_id'] ?? 0);
            $myChildren = getGuardianChildren($pdo, $guardianId, $gEmail, $gCpf);
            $allowedIds = array_map(fn($c) => (int)$c['id'], $myChildren);
            if ($sId > 0 && $cId > 0 && in_array($sId, $allowedIds, true)) {
                $pdo->prepare("UPDATE enrollments SET termsAcceptedAt = NOW() WHERE studentId = ? AND courseId = ?")
                    ->execute([$sId, $cId]);
                $feedback = '<div class="g-alert g-alert-ok"><strong>Termo de Uso de Imagem assinado!</strong></div>';
            }
        }
    }
}

$children = getGuardianChildren($pdo, $guardianId, $gEmail, $gCpf);
$childIds = array_map(fn($c) => (int)$c['id'], $children);

// Carrega estatísticas consolidadas dos filhos
$enrollmentsByChild = [];
$pendingPayments = [];
$exemptEnrollments = [];
$pendingEvents = [];
$pendingImageTerms = [];
$changeRequests = [];
$imageTermText = '';
try {
    $stTermSet = $pdo->query("SELECT term_text_minor, term_text_adult FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $imageTermText = trim((string)($stTermSet['term_text_minor'] ?? '')) ?: trim((string)($stTermSet['term_text_adult'] ?? '')) ?: 'Autorizo o uso de imagem do aluno para fins pedagógicos e institucionais da escola.';
} catch (Exception $e) {}
$totalPendingAmount = 0.0;
$totalActiveCourses = 0;

if (!empty($childIds)) {
    $ph = implode(',', array_fill(0, count($childIds), '?'));

    $stEn = $pdo->prepare("
        SELECT e.studentId, e.courseId, e.status, c.name AS course_name, c.id_card_template_id
        FROM enrollments e
        JOIN courses c ON c.id = e.courseId
        WHERE e.studentId IN ($ph) AND e.status IN ('Aprovada', 'Ativo', 'Pendente')
        ORDER BY c.name ASC
    ");
    $stEn->execute($childIds);
    foreach ($stEn->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sid = (int)$row['studentId'];
        if (!isset($enrollmentsByChild[$sid])) $enrollmentsByChild[$sid] = [];
        $enrollmentsByChild[$sid][] = $row;
        if ($row['status'] === 'Aprovada') $totalActiveCourses++;
    }

    require_once '../includes/financial_helpers.php';
    $stPay = $pdo->prepare("
        SELECT p.*, u.firstName, u.lastName, c.name AS course_name, c.monthlyFee AS standard_fee, e.customMonthlyFee, e.scholarshipPercentage
        FROM payments p
        JOIN users u ON u.id = p.studentId
        JOIN courses c ON c.id = p.courseId
        LEFT JOIN enrollments e ON e.studentId = p.studentId AND e.courseId = p.courseId
        WHERE p.studentId IN ($ph) AND p.status IN ('Pendente', 'Atrasado')
        ORDER BY p.dueDate ASC
    ");
    $stPay->execute($childIds);
    $pendingPayments = $stPay->fetchAll(PDO::FETCH_ASSOC);
    foreach ($pendingPayments as $pp) {
        $totalPendingAmount += (float)$pp['amount'];
    }

    $exemptEnrollments = [];
    try {
        $stEx = $pdo->prepare("
            SELECT u.firstName, u.lastName, c.name AS course_name
            FROM enrollments e
            JOIN users u ON u.id = e.studentId
            JOIN courses c ON c.id = e.courseId
            WHERE e.studentId IN ($ph)
              AND e.status IN ('Aprovada', 'Ativo')
              AND (COALESCE(e.scholarshipPercentage, 0) >= 100 OR (e.customMonthlyFee IS NOT NULL AND e.customMonthlyFee = 0 AND c.monthlyFee > 0))
            ORDER BY u.firstName ASC, c.name ASC
        ");
        $stEx->execute($childIds);
        $exemptEnrollments = $stEx->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    try {
        $stImgT = $pdo->prepare("
            SELECT e.studentId, e.courseId, c.name AS course_name, c.monthlyFee AS standard_fee,
                   e.customMonthlyFee, e.scholarshipPercentage, e.customDueDay,
                   u.firstName, u.lastName, u.age, u.cpf AS aluno_cpf, u.rg AS aluno_rg, u.address AS aluno_end,
                   u.guardianName, u.guardianCPF, u.guardianRG
            FROM enrollments e
            JOIN courses c ON c.id = e.courseId
            JOIN users u ON u.id = e.studentId
            WHERE e.studentId IN ($ph)
              AND e.status IN ('Aprovada', 'Ativo', 'Pendente')
              AND (e.termsAcceptedAt IS NULL OR e.termsAcceptedAt = '0000-00-00 00:00:00')
            ORDER BY u.firstName ASC, c.name ASC
        ");
        $stImgT->execute($childIds);
        $pendingImageTerms = $stImgT->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    try {
        $stEvt = $pdo->prepare("
            SELECT t.id AS term_id, t.title, t.content, t.courseId, c.name AS course_name, e.studentId, u.firstName, u.lastName
            FROM event_terms t
            JOIN courses c ON c.id = t.courseId
            JOIN enrollments e ON e.courseId = t.courseId AND e.status = 'Aprovada'
            JOIN users u ON u.id = e.studentId
            LEFT JOIN event_term_responses r ON r.term_id = t.id AND r.studentId = e.studentId
            WHERE e.studentId IN ($ph) AND t.status = 'active' AND (r.id IS NULL OR r.status = 'pending')
            ORDER BY t.created_at DESC
        ");
        $stEvt->execute($childIds);
        $pendingEvents = $stEvt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $stCcr = $pdo->prepare("
        SELECT r.*, u.firstName, u.lastName, c1.name AS current_course, c2.name AS desired_course
        FROM course_change_requests r
        JOIN users u ON u.id = r.student_id
        JOIN courses c1 ON c1.id = r.current_course_id
        JOIN courses c2 ON c2.id = r.desired_course_id
        WHERE r.student_id IN ($ph)
        ORDER BY r.created_at DESC
        LIMIT 15
    ");
    $stCcr->execute($childIds);
    $changeRequests = $stCcr->fetchAll(PDO::FETCH_ASSOC);
}

$schoolName = 'Portal do Responsável';
$schoolLogo = '';
try {
    $sp = $pdo->query("SELECT name, profilePicture FROM school_profile WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($sp) {
        $schoolName = $sp['name'] ?: $schoolName;
        $schoolLogo = $sp['profilePicture'] ?? '';
    }
} catch (Exception $e) {}

$userPic = !empty($me['profilePicture']) ? $me['profilePicture'] : ("https://api.dicebear.com/9.x/adventurer/svg?seed=" . urlencode($gFullName ?: 'SGE'));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Responsável - <?php echo htmlspecialchars($schoolName); ?></title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=3">
    <link rel="manifest" href="manifest.json?v=4">
    <meta name="theme-color" content="#0284c7">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Responsável SGE">
    <link rel="apple-touch-icon" href="../assets/img/pwa-guardian-192.png?v=4">
    <link rel="stylesheet" href="../assets/css/student.css?v=2.0">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .sidebar-logo-img { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; margin-right: 10px; background: #fff; border: 2px solid rgba(255,255,255,0.2); flex-shrink: 0; }
        .school-name-text { font-size: 0.96rem; font-weight: 700; line-height: 1.2; }
        .g-alert { padding: 13px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 0.9rem; font-weight: 600; }
        .g-alert-ok { background: #ecfdf5; color: #166534; border: 1px solid #bbf7d0; }
        .g-alert-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .g-children-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .g-child-card {
            background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 18px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04); display: flex; flex-direction: column; gap: 12px;
        }
        .g-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            padding: 9px 14px; border-radius: 8px; font-weight: 700; font-size: 0.84rem;
            text-decoration: none; cursor: pointer; border: none;
        }
        .g-btn-primary { background: #27ae60; color: #fff; }
        .g-btn-primary:hover { background: #219150; }
        .g-btn-outline { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
        .g-modal-overlay {
            display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.55);
            z-index: 9999; align-items: center; justify-content: center; padding: 16px;
        }
        .g-modal-card { background: #fff; border-radius: 14px; max-width: 460px; width: 100%; padding: 24px; box-shadow: 0 20px 45px rgba(0,0,0,0.2); }
        .g-field { margin-bottom: 12px; }
        .g-field label { display: block; font-size: 0.82rem; font-weight: 700; color: #334155; margin-bottom: 4px; }
        .g-field input { width: 100%; padding: 9px 11px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-size: 0.9rem; }
        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .dash-table { width: 100%; border-collapse: collapse; background: #fff; white-space: nowrap; }
        .dash-table th, .dash-table td { padding: 12px 14px; text-align: left; border-bottom: 1px solid #eee; }
        .dash-table th { background: #f8fafc; font-weight: 700; color: #475569; font-size: 0.8rem; text-transform: uppercase; }
    </style>
</head>
<body>
    <div class="sidebar">
        <div class="sidebar-header">
            <?php if (!empty($schoolLogo)): ?>
                <img src="<?php echo $schoolLogo; ?>" alt="Logo" class="sidebar-logo-img">
            <?php else: ?>
                <i class="fas fa-user-shield"></i>
            <?php endif; ?>
            <span class="school-name-text"><?php echo htmlspecialchars($schoolName); ?></span>
        </div>
        <ul class="sidebar-menu">
            <li><a href="index.php" class="active"><i class="fas fa-users"></i> <span>Meus Filhos</span></a></li>
            <?php if (($me['role'] ?? '') === 'student'): ?>
                <li><a href="../student/index.php"><i class="fas fa-graduation-cap"></i> <span>Meu Painel Aluno</span></a></li>
            <?php endif; ?>
            <li><a href="profile.php"><i class="fas fa-user-cog"></i> <span>Meu Perfil</span></a></li>
            <li class="mobile-logout"><a href="../logout.php"><i class="fas fa-sign-out-alt"></i> <span>Sair</span></a></li>
        </ul>
    </div>

    <div class="main-content">
        <div class="top-bar" style="display:flex; justify-content:space-between; align-items:center;">
            <h2 style="margin:0; font-size:1.1rem; font-weight:600; color:#333;">Portal do Responsável</h2>
            <div class="user-info">
                <span class="header-user-name">Olá, <strong><?php echo htmlspecialchars(explode(' ', $gFullName)[0]); ?></strong></span>
                <img src="<?php echo $userPic; ?>" alt="Perfil" class="header-avatar">
                <a href="../logout.php" class="header-logout" title="Sair"><i class="fas fa-sign-out-alt"></i></a>
            </div>
        </div>

        <div class="content-wrapper">
            <?php echo $feedback; ?>

            <!-- KPIs -->
            <div class="dashboard-stats" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 18px; margin-bottom: 26px;">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-child"></i></div>
                    <div class="stat-info"><h4>Filhos Vinculados</h4><p><?php echo count($children); ?></p></div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background:#e0f2fe; color:#0369a1;"><i class="fas fa-book-open"></i></div>
                    <div class="stat-info"><h4>Cursos Ativos</h4><p><?php echo $totalActiveCourses; ?></p></div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background:#fef3c7; color:#b45309;"><i class="fas fa-wallet"></i></div>
                    <div class="stat-info"><h4>Em Aberto</h4><p>R$ <?php echo number_format($totalPendingAmount, 2, ',', '.'); ?></p></div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon" style="background:#fee2e2; color:#b91c1c;"><i class="fas fa-file-signature"></i></div>
                    <div class="stat-info"><h4>Termos Pendentes</h4><p><?php echo count($pendingImageTerms) + count($pendingEvents); ?></p></div>
                </div>
            </div>

            <!-- Cabeçalho Meus Filhos + Botões -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <h3 style="margin:0; color:#0f172a;"><i class="fas fa-users" style="color:#27ae60;"></i> Meus Filhos</h3>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <?php
                    $childCardOptions = [];
                    foreach ($children as $chOpt) {
                        $chOptId = (int)$chOpt['id'];
                        foreach (($enrollmentsByChild[$chOptId] ?? []) as $ccOpt) {
                            if (!empty($ccOpt['id_card_template_id']) && in_array($ccOpt['status'], ['Aprovada', 'Ativo'])) {
                                $childCardOptions[] = [
                                    'student_id' => $chOptId,
                                    'course_id'  => (int)$ccOpt['courseId'],
                                    'label'      => trim($chOpt['firstName'] . ' ' . $chOpt['lastName']) . ' — ' . $ccOpt['course_name'],
                                ];
                            }
                        }
                    }
                    if (!empty($childCardOptions)): ?>
                        <button type="button" class="g-btn g-btn-outline" style="border-color:#7c3aed; color:#7c3aed;" onclick="document.getElementById('childCardModal').style.display='flex'">
                            <i class="fas fa-id-card"></i> Carteirinha do Filho
                        </button>
                    <?php endif; ?>
                    <button type="button" class="g-btn g-btn-outline" onclick="document.getElementById('linkChildModal').style.display='flex'">
                        <i class="fas fa-link"></i> Vincular Filho Existente
                    </button>
                    <button type="button" class="g-btn g-btn-primary" onclick="document.getElementById('createChildModal').style.display='flex'">
                        <i class="fas fa-user-plus"></i> Cadastrar Filho(a)
                    </button>
                </div>
            </div>

            <?php if (empty($children)): ?>
                <div class="card-box" style="text-align:center; padding:38px; color:#64748b;">
                    <i class="fas fa-child fa-3x" style="opacity:0.25; margin-bottom:10px;"></i>
                    <p style="margin:0 0 12px 0;">Nenhum filho vinculado ainda. Cadastre um novo aluno ou vincule um existente pelo e-mail.</p>
                </div>
            <?php else: ?>
                <div class="g-children-grid">
                    <?php foreach ($children as $ch):
                        $cid = (int)$ch['id'];
                        $chCourses = $enrollmentsByChild[$cid] ?? [];
                        $chPic = !empty($ch['profilePicture']) ? $ch['profilePicture'] : ("https://api.dicebear.com/9.x/adventurer/svg?seed=" . urlencode(trim($ch['firstName'] . ' ' . $ch['lastName'])));
                    ?>
                        <div class="g-child-card">
                            <div style="display:flex; align-items:center; gap:12px;">
                                <img src="<?php echo $chPic; ?>" alt="" style="width:48px; height:48px; border-radius:50%; object-fit:cover;">
                                <div>
                                    <div style="font-weight:700; font-size:1.02rem; color:#0f172a;"><?php echo htmlspecialchars(trim($ch['firstName'] . ' ' . $ch['lastName'])); ?></div>
                                    <div style="font-size:0.8rem; color:#64748b;"><?php echo htmlspecialchars($ch['email']); ?></div>
                                </div>
                            </div>
                            <div style="font-size:0.84rem; color:#334155;">
                                <?php if (empty($chCourses)): ?>
                                    <span style="color:#64748b;">Nenhuma matrícula ativa ainda.</span>
                                <?php else: ?>
                                    <?php foreach ($chCourses as $cc): ?>
                                        <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; padding:4px 0; border-bottom:1px dashed #e2e8f0; flex-wrap:wrap;">
                                            <span style="display:inline-block; background:#ecfdf5; color:#15803d; border:1px solid #bbf7d0; padding:2px 8px; border-radius:999px; font-size:0.76rem; font-weight:700;">
                                                <?php echo htmlspecialchars($cc['course_name']); ?>
                                            </span>
                                            <span style="display:inline-flex; gap:6px; flex-wrap:wrap;">
                                                <?php if (!empty($cc['id_card_template_id'])): ?>
                                                    <a href="../includes/generate_id_card_pdf.php?student_id=<?php echo $cid; ?>&course_id=<?php echo (int)$cc['courseId']; ?>" target="_blank" style="font-size:0.74rem; color:#7c3aed; font-weight:700; text-decoration:none;"><i class="fas fa-id-card"></i> Carteirinha</a>
                                                <?php endif; ?>
                                                <a href="../includes/generate_contract_pdf.php?cid=<?php echo (int)$cc['courseId']; ?>&sid=<?php echo $cid; ?>&type=contract" target="_blank" style="font-size:0.74rem; color:#15803d; font-weight:700; text-decoration:none;"><i class="fas fa-file-pdf"></i> Contrato</a>
                                                <a href="../includes/generate_contract_pdf.php?cid=<?php echo (int)$cc['courseId']; ?>&sid=<?php echo $cid; ?>&type=terms" target="_blank" style="font-size:0.74rem; color:#0369a1; font-weight:700; text-decoration:none;"><i class="fas fa-file-pdf"></i> Termo</a>
                                            </span>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <div style="display:flex; gap:8px; margin-top:auto; flex-wrap:wrap;">
                                <a href="act_as.php?child_id=<?php echo $cid; ?>" class="g-btn g-btn-primary" style="flex:1;">
                                    <i class="fas fa-sign-in-alt"></i> Gerenciar / Financeiro
                                </a>
                                <a href="act_as.php?child_id=<?php echo $cid; ?>&to=catalog" class="g-btn g-btn-outline" style="flex:1;">
                                    <i class="fas fa-plus"></i> Matricular
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Mensalidades Pendentes Consolidadas -->
            <div class="card-box" style="margin-bottom:20px;">
                <h4 style="margin:0 0 12px 0; color:#0f172a;"><i class="fas fa-barcode" style="color:#27ae60;"></i> Mensalidades em Aberto dos Filhos</h4>
                <?php if (!empty($exemptEnrollments)): ?>
                    <div style="margin-bottom:12px; padding:10px 14px; border-radius:8px; background:#f3e8ff; border:1px solid #d8b4fe; color:#6b21a8; font-size:0.84rem; font-weight:600;">
                        <i class="fas fa-award"></i> <strong>Bolsa 100% · Isento de mensalidade</strong> (sem geração de cobrança Pix):
                        <?php echo htmlspecialchars(implode(' · ', array_map(fn($ex) => trim($ex['firstName'] . ' ' . $ex['lastName']) . ' (' . $ex['course_name'] . ')', $exemptEnrollments))); ?>
                    </div>
                <?php endif; ?>
                <?php if (empty($pendingPayments)): ?>
                    <p style="margin:0; color:#64748b; font-size:0.88rem;">Nenhuma mensalidade pendente no momento.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="dash-table">
                            <thead>
                                <tr>
                                    <th>Aluno</th>
                                    <th>Curso</th>
                                    <th>Vencimento</th>
                                    <th>Valor</th>
                                    <th style="text-align:right;">Pagar</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pendingPayments as $pp): ?>
                                    <tr>
                                        <td><strong><?php echo htmlspecialchars(trim($pp['firstName'] . ' ' . $pp['lastName'])); ?></strong></td>
                                        <td><?php echo htmlspecialchars($pp['course_name']); ?></td>
                                        <td><?php echo date('d/m/Y', strtotime($pp['dueDate'])); ?></td>
                                        <td><?php echo sge_render_discounted_amount((float)$pp['amount'], (float)($pp['standard_fee'] ?? 0), isset($pp['customMonthlyFee']) ? (float)$pp['customMonthlyFee'] : null, (float)($pp['scholarshipPercentage'] ?? 0)); ?></td>
                                        <td style="text-align:right;">
                                            <a href="act_as.php?child_id=<?php echo (int)$pp['studentId']; ?>&to=course&cid=<?php echo (int)$pp['courseId']; ?>" class="g-btn g-btn-primary" style="padding:6px 12px; font-size:0.78rem;">
                                                <i class="fas fa-qrcode"></i> Gerar PIX
                                            </a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>

            <?php $totalTermsPend = count($pendingImageTerms) + count($pendingEvents); ?>
            <div class="card-box" style="margin-bottom:20px; <?php echo $totalTermsPend > 0 ? 'border-left:4px solid #f59e0b;' : ''; ?>">
                <h4 style="margin:0 0 12px 0; color:<?php echo $totalTermsPend > 0 ? '#92400e' : '#0f172a'; ?>;">
                    <i class="fas fa-file-signature" style="color:<?php echo $totalTermsPend > 0 ? '#d97706' : '#27ae60'; ?>;"></i> Termos Pendentes dos Filhos
                </h4>
                <?php if ($totalTermsPend === 0): ?>
                    <p style="margin:0; color:#64748b; font-size:0.88rem;">Nenhum termo pendente no momento.</p>
                <?php else: ?>
                    <?php
                    $mesesPt = [1=>'Janeiro',2=>'Fevereiro',3=>'Março',4=>'Abril',5=>'Maio',6=>'Junho',7=>'Julho',8=>'Agosto',9=>'Setembro',10=>'Outubro',11=>'Novembro',12=>'Dezembro'];
                    $dataExt = date('d') . ' de ' . $mesesPt[(int)date('m')] . ' de ' . date('Y');
                    foreach ($pendingImageTerms as $pit):
                        $pitAluno = trim($pit['firstName'] . ' ' . $pit['lastName']);
                        $pitResp  = trim((string)($pit['guardianName'] ?: $gFullName));
                        $pitCpf   = trim((string)($pit['guardianCPF'] ?: $gCpf));
                        $pitRg    = trim((string)($pit['guardianRG'] ?: ''));
                        $pitPh = [
                            '{{aluno_nome}}' => $pitAluno,
                            '{{aluno_cpf}}' => $pit['aluno_cpf'] ?? '',
                            '{{aluno_rg}}' => $pit['aluno_rg'] ?? '',
                            '{{responsavel_nome}}' => $pitResp,
                            '{{responsavel_cpf}}' => $pitCpf,
                            '{{contratante_nome}}' => $pitResp,
                            '{{contratante_cpf}}' => $pitCpf,
                            '{{contratante_rg}}' => $pitRg ?: 'Não informado',
                            '{{contratante_endereco}}' => $pit['aluno_end'] ?? '',
                            '{{aluno_endereco}}' => $pit['aluno_end'] ?? '',
                            '{{curso_nome}}' => $pit['course_name'],
                            '{{escola_nome}}' => $schoolName,
                            '{{data_atual_extenso}}' => $dataExt,
                        ];
                        $pitFormatted = strtr($imageTermText, $pitPh);
                        $pitFormatted = str_replace(['\\r\\n', '\\n', '\\r', '<br>', '<br/>'], "\n", $pitFormatted);
                        $pitFormatted = strip_tags($pitFormatted);
                    ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f1f5f9; gap:10px; flex-wrap:wrap;">
                            <div>
                                <strong><?php echo htmlspecialchars($pitAluno); ?></strong> — Termo de Uso de Imagem
                                <span style="font-size:0.8rem; color:#64748b;">(<?php echo htmlspecialchars($pit['course_name']); ?>)</span>
                            </div>
                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                <a href="../includes/generate_contract_pdf.php?cid=<?php echo (int)$pit['courseId']; ?>&sid=<?php echo (int)$pit['studentId']; ?>&type=terms" target="_blank" class="g-btn g-btn-outline" style="padding:6px 11px; font-size:0.78rem;">
                                    <i class="fas fa-file-pdf"></i> PDF
                                </a>
                                <button type="button" onclick='openImageTermModal(<?php echo (int)$pit["studentId"]; ?>, <?php echo (int)$pit["courseId"]; ?>, <?php echo htmlspecialchars(json_encode($pitAluno . " — " . $pit["course_name"]), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($pitFormatted), ENT_QUOTES); ?>)' class="g-btn g-btn-primary" style="padding:6px 12px; font-size:0.78rem;">
                                    <i class="fas fa-pen-nib"></i> Ler e Assinar
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($pendingEvents as $pe): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:10px 0; border-bottom:1px solid #f1f5f9; gap:10px; flex-wrap:wrap;">
                            <div>
                                <strong><?php echo htmlspecialchars(trim($pe['firstName'] . ' ' . $pe['lastName'])); ?></strong> — <?php echo htmlspecialchars($pe['title']); ?>
                                <span style="font-size:0.8rem; color:#64748b;">(<?php echo htmlspecialchars($pe['course_name']); ?>)</span>
                            </div>
                            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                                <button type="button" onclick='openTermModal(<?php echo (int)$pe["term_id"]; ?>, <?php echo (int)$pe["studentId"]; ?>, <?php echo htmlspecialchars(json_encode($pe["title"]), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($pe["content"] ?? ""), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode(trim($pe["firstName"] . " " . $pe["lastName"])), ENT_QUOTES); ?>)' class="g-btn g-btn-primary" style="padding:6px 12px; font-size:0.78rem;">
                                    <i class="fas fa-eye"></i> Ler e Responder
                                </button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if (!empty($changeRequests)): ?>
                <div class="card-box">
                    <h4 style="margin:0 0 10px 0; color:#0f172a;"><i class="fas fa-exchange-alt" style="color:#27ae60;"></i> Solicitações de Mudança de Turma</h4>
                    <?php foreach ($changeRequests as $cr):
                        $stColor = $cr['status'] === 'approved' ? '#15803d' : ($cr['status'] === 'rejected' ? '#b91c1c' : '#b45309');
                        $stText  = $cr['status'] === 'approved' ? 'Aprovada' : ($cr['status'] === 'rejected' ? 'Recusada' : 'Em análise');
                    ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid #f1f5f9; gap:10px; flex-wrap:wrap; font-size:0.86rem;">
                            <div>
                                <strong><?php echo htmlspecialchars($cr['firstName']); ?>:</strong>
                                <?php echo htmlspecialchars($cr['current_course']); ?> → <strong><?php echo htmlspecialchars($cr['desired_course']); ?></strong>
                            </div>
                            <span style="font-weight:700; color:<?php echo $stColor; ?>;"><?php echo $stText; ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Modal Assinar Termo de Uso de Imagem -->
    <div id="imageTermModal" class="g-modal-overlay">
        <div class="g-modal-card" style="max-width:560px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h3 style="margin:0; color:#0f172a; font-size:1.08rem;">Termo de Uso de Imagem</h3>
                <button type="button" onclick="document.getElementById('imageTermModal').style.display='none'" style="background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b;">&times;</button>
            </div>
            <div style="font-size:0.84rem; color:#475569; margin-bottom:10px;"><strong id="imgTermStudentCourse"></strong></div>
            <div id="imgTermFormattedBody" style="max-height:240px; overflow-y:auto; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px; font-size:0.88rem; color:#334155; white-space:pre-line; line-height:1.5; margin-bottom:16px;"></div>
            <form method="POST" style="display:flex; gap:8px; flex-wrap:wrap;">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="sign_image_term">
                <input type="hidden" name="student_id" id="imgTermStudentId" value="">
                <input type="hidden" name="course_id" id="imgTermCourseId" value="">
                <a id="imgTermPdfLink" href="#" target="_blank" class="g-btn g-btn-outline" style="flex:1;"><i class="fas fa-file-pdf"></i> Abrir PDF</a>
                <button type="button" onclick="document.getElementById('imageTermModal').style.display='none'" class="g-btn" style="background:#e2e8f0; color:#334155;">Cancelar</button>
                <button type="submit" class="g-btn g-btn-primary" style="flex:1.2;"><i class="fas fa-check"></i> Aceitar e Assinar</button>
            </form>
        </div>
    </div>

    <!-- Modal Ler e Responder Termo -->
    <div id="termReadModal" class="g-modal-overlay">
        <div class="g-modal-card" style="max-width:540px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h3 style="margin:0; color:#0f172a; font-size:1.08rem;" id="termModalTitle">Termo</h3>
                <button type="button" onclick="document.getElementById('termReadModal').style.display='none'" style="background:none; border:none; font-size:1.3rem; cursor:pointer; color:#64748b;">&times;</button>
            </div>
            <div style="font-size:0.84rem; color:#475569; margin-bottom:10px;">Aluno(a): <strong id="termModalStudent"></strong></div>
            <div id="termModalBody" style="max-height:240px; overflow-y:auto; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px; font-size:0.88rem; color:#334155; white-space:pre-line; margin-bottom:16px;"></div>
            <form method="POST" style="display:flex; gap:10px; flex-wrap:wrap;">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="respond_event_term">
                <input type="hidden" name="term_id" id="termModalId" value="">
                <input type="hidden" name="student_id" id="termModalStudentId" value="">
                <button type="submit" name="response" value="declined" class="g-btn" style="flex:1; background:#fef2f2; color:#b91c1c; border:1px solid #fecaca;">
                    <i class="fas fa-times"></i> Recusar
                </button>
                <button type="submit" name="response" value="accepted" class="g-btn g-btn-primary" style="flex:1;">
                    <i class="fas fa-check"></i> Aceitar Termo
                </button>
            </form>
        </div>
    </div>

    <!-- Modal Carteirinha do Filho -->
    <?php if (!empty($childCardOptions)): ?>
    <div id="childCardModal" class="g-modal-overlay">
        <div class="g-modal-card">
            <h3 style="margin:0 0 12px 0; color:#0f172a;"><i class="fas fa-id-card" style="color:#7c3aed;"></i> Emitir Carteirinha do Filho</h3>
            <div class="g-field">
                <label>Selecione o filho e o curso *</label>
                <select id="childCardSelect" style="width:100%; padding:10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.9rem;">
                    <?php foreach ($childCardOptions as $opt): ?>
                        <option value="../includes/generate_id_card_pdf.php?student_id=<?php echo (int)$opt['student_id']; ?>&course_id=<?php echo (int)$opt['course_id']; ?>">
                            <?php echo htmlspecialchars($opt['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:flex; gap:10px; margin-top:14px;">
                <button type="button" onclick="document.getElementById('childCardModal').style.display='none'" class="g-btn" style="flex:1; background:#e2e8f0; color:#334155;">Cancelar</button>
                <button type="button" onclick="var u=document.getElementById('childCardSelect').value; if(u) window.open(u, '_blank'); document.getElementById('childCardModal').style.display='none';" class="g-btn g-btn-primary" style="flex:1; background:#7c3aed;">
                    <i class="fas fa-file-pdf"></i> Gerar Carteirinha
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Modal Cadastrar Filho -->
    <div id="createChildModal" class="g-modal-overlay">
        <div class="g-modal-card">
            <h3 style="margin:0 0 12px 0; color:#0f172a;"><i class="fas fa-user-plus" style="color:#27ae60;"></i> Cadastrar Filho(a)</h3>
            <form method="POST">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="create_child">
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div class="g-field"><label>Nome *</label><input type="text" name="firstName" required></div>
                    <div class="g-field"><label>Sobrenome *</label><input type="text" name="lastName" required></div>
                </div>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px;">
                    <div class="g-field"><label>Nascimento *</label><input type="date" name="birthDate" required></div>
                    <div class="g-field"><label>CPF (opcional)</label><input type="text" name="cpf" maxlength="14" placeholder="000.000.000-00" oninput="maskCPF(this)"></div>
                </div>
                <div class="g-field"><label>E-mail do Aluno *</label><input type="email" name="email" required placeholder="aluno@email.com"></div>
                <div class="g-field"><label>Senha de Acesso (mín. 6) *</label><input type="password" name="password" minlength="6" required></div>
                <div style="display:flex; gap:10px; margin-top:14px;">
                    <button type="button" onclick="document.getElementById('createChildModal').style.display='none'" class="g-btn" style="flex:1; background:#e2e8f0; color:#334155;">Cancelar</button>
                    <button type="submit" class="g-btn g-btn-primary" style="flex:1;">Cadastrar</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Modal Vincular Filho Existente -->
    <div id="linkChildModal" class="g-modal-overlay">
        <div class="g-modal-card">
            <h3 style="margin:0 0 12px 0; color:#0f172a;"><i class="fas fa-link" style="color:#27ae60;"></i> Vincular Filho Existente</h3>
            <form method="POST">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="link_existing_child">
                <div class="g-field">
                    <label>E-mail cadastrado do aluno *</label>
                    <input type="email" name="child_email" required placeholder="email@aluno.com">
                </div>
                <div style="display:flex; gap:10px; margin-top:14px;">
                    <button type="button" onclick="document.getElementById('linkChildModal').style.display='none'" class="g-btn" style="flex:1; background:#e2e8f0; color:#334155;">Cancelar</button>
                    <button type="submit" class="g-btn g-btn-primary" style="flex:1;">Vincular</button>
                </div>
            </form>
        </div>
    </div>

    <!-- PWA: Registro do Service Worker e Banner de Instalação -->
    <div id="pwaInstallBanner" style="display:none; position:fixed; bottom:74px; left:12px; right:12px; max-width:420px; margin:0 auto; background:#ffffff; border:1px solid #bbf7d0; border-left:4px solid #27ae60; border-radius:12px; padding:12px 14px; box-shadow:0 8px 24px rgba(15,23,42,0.14); z-index:9998; align-items:center; justify-content:space-between; gap:10px;">
        <div style="font-size:0.84rem; color:#1e293b; line-height:1.35;">
            <strong style="display:block; color:#15803d;"><i class="fas fa-mobile-alt"></i> Instalar App do Responsável</strong>
            <span id="pwaInstallText">Tenha acesso rápido direto da tela inicial.</span>
        </div>
        <div style="display:flex; align-items:center; gap:6px; flex-shrink:0;">
            <button type="button" id="pwaInstallBtn" style="display:none; background:#27ae60; color:#fff; border:none; padding:7px 12px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer;">Instalar</button>
            <button type="button" onclick="dismissPwaBanner()" style="background:#f1f5f9; color:#475569; border:none; width:28px; height:28px; border-radius:8px; font-weight:700; cursor:pointer;" title="Fechar">&times;</button>
        </div>
    </div>

    <script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('./sw.js').catch(() => {});
        });
    }
    let deferredPwaPrompt = null;
    function dismissPwaBanner() {
        const b = document.getElementById('pwaInstallBanner');
        if (b) b.style.display = 'none';
        localStorage.setItem('sge_pwa_guardian_dismissed_at', String(Date.now()));
    }
    function shouldShowPwaBanner(key) {
        if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true) return false;
        const ts = parseInt(localStorage.getItem(key) || '0', 10);
        return !ts || (Date.now() - ts) > (6 * 60 * 60 * 1000);
    }
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPwaPrompt = e;
        if (!shouldShowPwaBanner('sge_pwa_guardian_dismissed_at')) return;
        const b = document.getElementById('pwaInstallBanner');
        const btn = document.getElementById('pwaInstallBtn');
        if (b && btn) {
            b.style.display = 'flex';
            btn.style.display = 'inline-block';
            btn.onclick = async () => {
                if (!deferredPwaPrompt) return;
                deferredPwaPrompt.prompt();
                await deferredPwaPrompt.userChoice;
                deferredPwaPrompt = null;
                b.style.display = 'none';
            };
        }
    });
    function openImageTermModal(studentId, courseId, label, formattedText) {
        document.getElementById('imgTermStudentId').value = studentId;
        document.getElementById('imgTermCourseId').value = courseId;
        document.getElementById('imgTermStudentCourse').textContent = label || '';
        document.getElementById('imgTermFormattedBody').textContent = formattedText || '';
        document.getElementById('imgTermPdfLink').href = '../includes/generate_contract_pdf.php?cid=' + courseId + '&sid=' + studentId + '&type=terms';
        document.getElementById('imageTermModal').style.display = 'flex';
    }
    function openTermModal(termId, studentId, title, content, studentName) {
        document.getElementById('termModalId').value = termId;
        document.getElementById('termModalStudentId').value = studentId;
        document.getElementById('termModalTitle').textContent = title || 'Termo';
        document.getElementById('termModalStudent').textContent = studentName || '';
        document.getElementById('termModalBody').textContent = content || '';
        document.getElementById('termReadModal').style.display = 'flex';
    }
    function maskCPF(input) {
        let v = (input.value || '').replace(/\D/g, '').slice(0, 11);
        v = v.replace(/(\d{3})(\d)/, '$1.$2');
        v = v.replace(/(\d{3})(\d)/, '$1.$2');
        v = v.replace(/(\d{3})(\d{1,2})$/, '$1-$2');
        input.value = v;
    }
    </script>
</body>
</html>
