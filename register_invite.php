<?php
// register_invite.php
session_start();
require_once 'config/database.php';

// Se já estiver logado como aluno, redireciona para o portal
if (isset($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'student') {
    header("Location: student/index.php");
    exit;
}

$cid = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;
$tid = isset($_GET['tid']) ? (int)$_GET['tid'] : 0;

// Dados da escola
$schoolName = 'Cadastro de Aluno';
$schoolLogo = '';
try {
    $prof = $pdo->query("SELECT name, profilePicture FROM school_profile WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($prof) {
        $schoolName = $prof['name'];
        $schoolLogo = $prof['profilePicture'];
    }
} catch (Exception $e) {}

// Busca todas as turmas abertas para o aluno poder escolher ou manter a sugestão
$openCourses = [];
try {
    $openCourses = $pdo->query("SELECT id, name FROM courses WHERE status = 'Aberto' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

// Dados do curso sugerido (se informado)
$course = null;
if ($cid > 0) {
    foreach ($openCourses as $oc) {
        if ((int)$oc['id'] === $cid) {
            $course = $oc;
            break;
        }
    }
    if (!$course) $cid = 0;
}

// Nome do professor que convidou (se informado)
$teacherName = '';
if ($tid > 0) {
    $stmtT = $pdo->prepare("SELECT firstName FROM users WHERE id = ? LIMIT 1");
    $stmtT->execute([$tid]);
    $teacherName = $stmtT->fetchColumn() ?: '';
}

$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName = trim($_POST['firstName'] ?? '');
    $lastName  = trim($_POST['lastName'] ?? '');
    $phone     = trim($_POST['phone'] ?? '');
    $email     = trim($_POST['email'] ?? '');
    $birthDate = trim($_POST['birthDate'] ?? '');
    $password  = trim($_POST['password'] ?? '');
    $postCid   = (int)($_POST['cid'] ?? 0);

    if ($firstName === '' || $lastName === '' || $email === '' || $birthDate === '' || $password === '') {
        $errorMsg = 'Por favor, preencha todos os campos obrigatórios.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errorMsg = 'Informe um e-mail válido.';
    } elseif (strlen($password) < 6) {
        $errorMsg = 'A senha deve ter pelo menos 6 caracteres.';
    } else {
        try {
            $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $stmtCheck->execute([$email]);
            if ($stmtCheck->rowCount() > 0) {
                $errorMsg = 'Este e-mail já está cadastrado. <a href="login.php" style="color:#15803d; font-weight:700;">Clique aqui para entrar</a>.';
            } else {
                $dob = new DateTime($birthDate);
                $age = (new DateTime())->diff($dob)->y;
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $pdo->beginTransaction();

                $insUser = $pdo->prepare("
                    INSERT INTO users (firstName, lastName, email, phone, password_hash, birthDate, age, role, created_at)
                    VALUES (:fn, :ln, :em, :ph, :pw, :bd, :age, 'student', NOW())
                ");
                $insUser->execute([
                    ':fn' => $firstName,
                    ':ln' => $lastName,
                    ':em' => $email,
                    ':ph' => $phone,
                    ':pw' => $hash,
                    ':bd' => $birthDate,
                    ':age' => $age
                ]);
                $newUserId = (int)$pdo->lastInsertId();

                // Se veio com turma no QR Code, cria pré-matrícula Pendente automaticamente
                if ($postCid > 0) {
                    $chkCourse = $pdo->prepare("SELECT id FROM courses WHERE id = ? AND status = 'Aberto'");
                    $chkCourse->execute([$postCid]);
                    if ($chkCourse->rowCount() > 0) {
                        $insEnroll = $pdo->prepare("INSERT INTO enrollments (studentId, courseId, status, enrollmentDate) VALUES (?, ?, 'Pendente', NOW())");
                        $insEnroll->execute([$newUserId, $postCid]);
                    }
                }

                $pdo->commit();

                // Login automático
                $_SESSION['user_id']   = $newUserId;
                $_SESSION['user_name'] = $firstName . ' ' . $lastName;
                $_SESSION['user_role'] = 'student';
                $_SESSION['real_role'] = 'student';
                $_SESSION['user_pic']  = '';

                header("Location: student/index.php");
                exit;
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errorMsg = 'Não foi possível concluir o cadastro: ' . htmlspecialchars($e->getMessage());
        }
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Cadastro do Aluno - <?php echo htmlspecialchars($schoolName); ?></title>
    <meta name="theme-color" content="#27ae60">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 16px; min-height: 100vh;
            font-family: 'Inter', 'Segoe UI', system-ui, sans-serif;
            background: #f8fafc; color: #0f172a;
            display: flex; align-items: center; justify-content: center;
        }
        .invite-card {
            width: 100%; max-width: 440px; background: #fff;
            border: 1px solid #e2e8f0; border-radius: 16px;
            padding: 28px 24px; box-shadow: 0 4px 20px rgba(15, 23, 42, 0.06);
        }
        .school-badge { text-align: center; margin-bottom: 18px; }
        .school-badge img { width: 64px; height: 64px; border-radius: 50%; object-fit: cover; border: 2px solid #dcfce7; margin-bottom: 8px; }
        .school-badge h2 { margin: 0; font-size: 1.25rem; color: #0f172a; }
        .context-pill {
            background: #ecfdf5; border: 1px solid #bbf7d0; color: #166534;
            padding: 10px 12px; border-radius: 10px; font-size: 0.85rem;
            margin-bottom: 18px; text-align: center; line-height: 1.4;
        }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
        .fg { margin-bottom: 14px; }
        .fg label { display: block; font-size: 0.82rem; font-weight: 600; color: #475569; margin-bottom: 5px; }
        .fg input {
            width: 100%; padding: 11px 12px; border: 1px solid #cbd5e1; border-radius: 8px;
            font-size: 0.95rem; font-family: inherit;
        }
        .fg input:focus { outline: 2px solid #27ae60; border-color: #27ae60; }
        .btn-submit {
            width: 100%; padding: 13px; background: #27ae60; color: #fff;
            border: none; border-radius: 10px; font-size: 1rem; font-weight: 700; cursor: pointer;
        }
        .btn-submit:hover { background: #219150; }
        .alert-err {
            background: #fef2f2; border: 1px solid #fecaca; color: #991b1b;
            padding: 10px 12px; border-radius: 8px; font-size: 0.86rem; margin-bottom: 14px;
        }
        .login-link { text-align: center; margin-top: 16px; font-size: 0.86rem; color: #64748b; }
        .login-link a { color: #27ae60; font-weight: 700; text-decoration: none; }
    </style>
</head>
<body>
    <div class="invite-card">
        <div class="school-badge">
            <?php if (!empty($schoolLogo)): ?>
                <img src="<?php echo htmlspecialchars($schoolLogo); ?>" alt="Logo">
            <?php endif; ?>
            <h2><?php echo htmlspecialchars($schoolName); ?></h2>
            <p style="margin:4px 0 0 0; font-size:0.88rem; color:#64748b;">Cadastro Rápido do Aluno</p>
        </div>

        <?php if ($course || $teacherName): ?>
        <div class="context-pill">
            <?php if ($teacherName): ?>
                <div><i class="fas fa-chalkboard-teacher"></i> Convite do(a) Prof. <strong><?php echo htmlspecialchars($teacherName); ?></strong></div>
            <?php endif; ?>
            <?php if ($course): ?>
                <div><i class="fas fa-graduation-cap"></i> Turma: <strong><?php echo htmlspecialchars($course['name']); ?></strong></div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($errorMsg): ?>
            <div class="alert-err"><?php echo $errorMsg; ?></div>
        <?php endif; ?>

        <form method="POST">
            <?php $selectedCid = isset($_POST['cid']) ? (int)$_POST['cid'] : $cid; ?>

            <div class="fg">
                <label>Turma de Interesse</label>
                <select name="cid" style="width:100%; padding:11px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.95rem; font-family:inherit; background:#fff;">
                    <option value="0" <?php echo ($selectedCid === 0) ? 'selected' : ''; ?>>Ainda não sei / Escolher depois no Portal</option>
                    <?php foreach ($openCourses as $oc): ?>
                        <option value="<?php echo $oc['id']; ?>" <?php echo ($selectedCid === (int)$oc['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($oc['name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($cid > 0): ?>
                    <small style="display:block; margin-top:4px; color:#15803d; font-size:0.78rem;">
                        <i class="fas fa-magic"></i> Turma sugerida pelo convite — você pode alterar se desejar.
                    </small>
                <?php endif; ?>
            </div>

            <div class="form-row">
                <div class="fg">
                    <label>Nome *</label>
                    <input type="text" name="firstName" required value="<?php echo htmlspecialchars($_POST['firstName'] ?? ''); ?>" placeholder="Ex: Maria">
                </div>
                <div class="fg">
                    <label>Sobrenome *</label>
                    <input type="text" name="lastName" required value="<?php echo htmlspecialchars($_POST['lastName'] ?? ''); ?>" placeholder="Ex: Silva">
                </div>
            </div>

            <div class="fg">
                <label>WhatsApp / Telefone</label>
                <input type="tel" name="phone" value="<?php echo htmlspecialchars($_POST['phone'] ?? ''); ?>" placeholder="(11) 99999-9999">
            </div>

            <div class="fg">
                <label>E-mail *</label>
                <input type="email" name="email" required value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" placeholder="seu@email.com">
            </div>

            <div class="fg">
                <label>Data de Nascimento *</label>
                <input type="date" name="birthDate" required value="<?php echo htmlspecialchars($_POST['birthDate'] ?? ''); ?>">
            </div>

            <div class="fg">
                <label>Crie uma Senha (mín. 6 dígitos) *</label>
                <input type="password" name="password" required minlength="6" placeholder="••••••">
            </div>

            <button type="submit" class="btn-submit">
                <i class="fas fa-check-circle"></i> Concluir Cadastro e Entrar
            </button>
        </form>

        <div class="login-link">
            Já tem conta? <a href="login.php">Entrar aqui</a>
        </div>
    </div>
</body>
</html>
