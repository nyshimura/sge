<?php
// guardian/profile.php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/guardian_helper.php';

checkLogin();
ensureGuardianPortalSchema($pdo);

if (!empty($_SESSION['guardian_actor_id'])) {
    $_SESSION['user_id'] = (int)$_SESSION['guardian_actor_id'];
    $_SESSION['user_name'] = $_SESSION['guardian_actor_name'] ?? $_SESSION['user_name'];
    $_SESSION['user_role'] = $_SESSION['guardian_actor_role'] ?? 'guardian';
    $_SESSION['user_pic'] = $_SESSION['guardian_actor_pic'] ?? '';
    unset($_SESSION['guardian_actor_id'], $_SESSION['guardian_actor_name'], $_SESSION['guardian_actor_role'], $_SESSION['guardian_actor_pic']);
}

$guardianId = (int)$_SESSION['user_id'];
$feedback = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_profile') {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="g-alert g-alert-err">Token de segurança inválido.</div>';
    } else {
        $firstName = trim($_POST['firstName'] ?? '');
        $lastName  = trim($_POST['lastName'] ?? '');
        $phone     = trim($_POST['phone'] ?? '');
        $cpfRaw    = trim($_POST['cpf'] ?? '');
        $newPass   = trim($_POST['new_password'] ?? '');

        if ($firstName === '' || $lastName === '') {
            $feedback = '<div class="g-alert g-alert-err">Nome e sobrenome são obrigatórios.</div>';
        } elseif ($cpfRaw !== '' && !isValidCPF($cpfRaw)) {
            $feedback = '<div class="g-alert g-alert-err">CPF inválido. Verifique os 11 dígitos.</div>';
        } else {
            $cpfFmt = $cpfRaw !== '' ? formatCPF($cpfRaw) : null;
            $pdo->prepare("UPDATE users SET firstName = ?, lastName = ?, phone = ?, cpf = ? WHERE id = ?")
                ->execute([$firstName, $lastName, $phone !== '' ? $phone : null, $cpfFmt, $guardianId]);
            $_SESSION['user_name'] = $firstName . ' ' . $lastName;

            if ($newPass !== '') {
                if (strlen($newPass) < 6) {
                    $feedback = '<div class="g-alert g-alert-err">Dados salvos, mas a nova senha precisa ter no mínimo 6 caracteres.</div>';
                } else {
                    $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash($newPass, PASSWORD_DEFAULT), $guardianId]);
                    $feedback = '<div class="g-alert g-alert-ok">Perfil e senha atualizados com sucesso!</div>';
                }
            } else {
                $feedback = '<div class="g-alert g-alert-ok">Perfil atualizado com sucesso!</div>';
            }
        }
    }
}

$stMe = $pdo->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
$stMe->execute([$guardianId]);
$me = $stMe->fetch(PDO::FETCH_ASSOC);

$schoolName = 'Portal do Responsável';
$schoolLogo = '';
try {
    $sp = $pdo->query("SELECT name, profilePicture FROM school_profile WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($sp) {
        $schoolName = $sp['name'] ?: $schoolName;
        $schoolLogo = $sp['profilePicture'] ?? '';
    }
} catch (Exception $e) {}

$gFullName = trim(($me['firstName'] ?? '') . ' ' . ($me['lastName'] ?? ''));
$userPic = !empty($me['profilePicture']) ? $me['profilePicture'] : "https://ui-avatars.com/api/?name=" . urlencode($gFullName) . "&background=27ae60&color=fff";
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Meu Perfil - <?php echo htmlspecialchars($schoolName); ?></title>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#27ae60">
    <link rel="stylesheet" href="../assets/css/student.css?v=2.0">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .sidebar-logo-img { width: 40px; height: 40px; border-radius: 50%; object-fit: cover; margin-right: 10px; background: #fff; border: 2px solid rgba(255,255,255,0.2); flex-shrink: 0; }
        .school-name-text { font-size: 0.96rem; font-weight: 700; line-height: 1.2; }
        .g-alert { padding: 13px 16px; border-radius: 10px; margin-bottom: 16px; font-size: 0.9rem; font-weight: 600; }
        .g-alert-ok { background: #ecfdf5; color: #166534; border: 1px solid #bbf7d0; }
        .g-alert-err { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .g-field { margin-bottom: 14px; }
        .g-field label { display: block; font-size: 0.84rem; font-weight: 700; color: #334155; margin-bottom: 5px; }
        .g-field input { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-size: 0.92rem; }
        .g-btn-primary { background: #27ae60; color: #fff; border: none; padding: 11px 20px; border-radius: 8px; font-weight: 700; cursor: pointer; font-size: 0.92rem; }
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
            <li><a href="index.php"><i class="fas fa-users"></i> <span>Meus Filhos</span></a></li>
            <li><a href="profile.php" class="active"><i class="fas fa-user-cog"></i> <span>Meu Perfil</span></a></li>
            <li class="mobile-logout"><a href="../logout.php"><i class="fas fa-sign-out-alt"></i> <span>Sair</span></a></li>
        </ul>
    </div>

    <div class="main-content">
        <div class="top-bar" style="display:flex; justify-content:space-between; align-items:center;">
            <h2 style="margin:0; font-size:1.1rem; font-weight:600; color:#333;">Meu Perfil (Responsável)</h2>
            <div class="user-info">
                <span class="header-user-name">Olá, <strong><?php echo htmlspecialchars(explode(' ', $gFullName)[0]); ?></strong></span>
                <img src="<?php echo $userPic; ?>" alt="Perfil" class="header-avatar">
                <a href="../logout.php" class="header-logout" title="Sair"><i class="fas fa-sign-out-alt"></i></a>
            </div>
        </div>

        <div class="content-wrapper">
            <?php echo $feedback; ?>
            <div class="card-box" style="max-width:620px;">
                <h3 style="margin:0 0 16px 0; color:#0f172a;"><i class="fas fa-id-card" style="color:#27ae60;"></i> Meus Dados</h3>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="save_profile">
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <div class="g-field"><label>Nome *</label><input type="text" name="firstName" required value="<?php echo htmlspecialchars($me['firstName'] ?? ''); ?>"></div>
                        <div class="g-field"><label>Sobrenome *</label><input type="text" name="lastName" required value="<?php echo htmlspecialchars($me['lastName'] ?? ''); ?>"></div>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <div class="g-field"><label>CPF</label><input type="text" name="cpf" maxlength="14" inputmode="numeric" placeholder="000.000.000-00" oninput="maskCPF(this)" value="<?php echo htmlspecialchars($me['cpf'] ?? ''); ?>"></div>
                        <div class="g-field"><label>Telefone</label><input type="text" name="phone" value="<?php echo htmlspecialchars($me['phone'] ?? ''); ?>"></div>
                    </div>
                    <div class="g-field"><label>E-mail</label><input type="email" readonly style="background:#f1f5f9; color:#64748b; cursor:not-allowed;" value="<?php echo htmlspecialchars($me['email'] ?? ''); ?>"></div>
                    <div class="g-field"><label>Nova Senha (deixe em branco para manter)</label><input type="password" name="new_password" minlength="6" placeholder="Mínimo 6 caracteres"></div>
                    <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; margin-top:16px;">
                        <a href="index.php" style="color:#475569; text-decoration:none; font-weight:600; font-size:0.9rem;"><i class="fas fa-arrow-left"></i> Voltar</a>
                        <button type="submit" class="g-btn-primary"><i class="fas fa-save"></i> Salvar Alterações</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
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
