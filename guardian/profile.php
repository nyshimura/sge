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
        $rg        = trim($_POST['rg'] ?? '');
        $address   = trim($_POST['address'] ?? '');
        $newPass   = trim($_POST['new_password'] ?? '');

        $profilePicture = null;
        if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === 0) {
            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            $ext = strtolower(pathinfo($_FILES['profile_pic']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, $allowed, true)) {
                $data = file_get_contents($_FILES['profile_pic']['tmp_name']);
                $mime = ($ext === 'jpg') ? 'jpeg' : $ext;
                $profilePicture = 'data:image/' . $mime . ';base64,' . base64_encode($data);
            } else {
                $feedback = '<div class="g-alert g-alert-err">Formato de imagem inválido. Use JPG, PNG ou WEBP.</div>';
            }
        }

        if ($feedback === '') {
            if ($firstName === '' || $lastName === '') {
                $feedback = '<div class="g-alert g-alert-err">Nome e sobrenome são obrigatórios.</div>';
            } elseif ($cpfRaw !== '' && !isValidCPF($cpfRaw)) {
                $feedback = '<div class="g-alert g-alert-err">CPF inválido. Verifique os 11 dígitos.</div>';
            } else {
                $cpfFmt = $cpfRaw !== '' ? formatCPF($cpfRaw) : null;
                $sql = "UPDATE users SET firstName = ?, lastName = ?, phone = ?, cpf = ?, rg = ?, address = ?";
                $params = [$firstName, $lastName, $phone !== '' ? $phone : null, $cpfFmt, $rg !== '' ? $rg : null, $address !== '' ? $address : null];
                if ($profilePicture !== null) {
                    $sql .= ", profilePicture = ?";
                    $params[] = $profilePicture;
                    $_SESSION['user_pic'] = $profilePicture;
                }
                $sql .= " WHERE id = ?";
                $params[] = $guardianId;

                $pdo->prepare($sql)->execute($params);
                $_SESSION['user_name'] = $firstName . ' ' . $lastName;

                if ($newPass !== '') {
                    if (strlen($newPass) < 6) {
                        $feedback = '<div class="g-alert g-alert-err">Dados salvos, mas a nova senha precisa ter no mínimo 6 caracteres.</div>';
                    } else {
                        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([password_hash($newPass, PASSWORD_DEFAULT), $guardianId]);
                        $feedback = '<div class="g-alert g-alert-ok">Perfil, foto e senha atualizados com sucesso!</div>';
                    }
                } else {
                    $feedback = '<div class="g-alert g-alert-ok">Perfil atualizado com sucesso!</div>';
                }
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
$userPic = !empty($me['profilePicture']) ? $me['profilePicture'] : ("https://api.dicebear.com/9.x/adventurer/svg?seed=" . urlencode($gFullName ?: 'SGE'));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Meu Perfil - <?php echo htmlspecialchars($schoolName); ?></title>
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
        .card-box-profile { background: #fff; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 32px; max-width: 820px; margin: 0 auto; }
        .profile-upload-wrapper { display: flex; flex-direction: column; align-items: center; margin-bottom: 28px; }
        .profile-img-preview { width: 132px; height: 132px; border-radius: 50%; object-fit: cover; border: 4px solid #fff; box-shadow: 0 4px 12px rgba(0,0,0,0.14); background: #f8f9fa; }
        .btn-upload-label { margin-top: 14px; background: #f0f2f5; color: #333; padding: 8px 18px; border-radius: 20px; font-size: 0.85rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; border: 1px solid #ddd; transition: 0.2s; }
        .btn-upload-label:hover { background: #e4e6eb; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; margin-bottom: 18px; }
        @media (max-width: 680px) { .form-grid { grid-template-columns: 1fr; } }
        .span-2 { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: #444; font-size: 0.88rem; }
        .form-control-profile { width: 100%; padding: 11px 13px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; font-size: 0.94rem; }
        .btn-save-profile { background: #27ae60; color: #fff; padding: 12px 28px; border: none; border-radius: 8px; cursor: pointer; font-weight: 700; font-size: 0.95rem; display: inline-flex; align-items: center; gap: 8px; }
        .btn-save-profile:hover { background: #219150; }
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
            <h2 style="margin:0; font-size:1.1rem; font-weight:600; color:#333;">Editar Meu Perfil</h2>
            <div class="user-info">
                <span class="header-user-name">Olá, <strong><?php echo htmlspecialchars(explode(' ', $gFullName)[0]); ?></strong></span>
                <img src="<?php echo $userPic; ?>" alt="Perfil" class="header-avatar">
                <a href="../logout.php" class="header-logout" title="Sair"><i class="fas fa-sign-out-alt"></i></a>
            </div>
        </div>

        <div class="content-wrapper">
            <?php echo $feedback; ?>
            <div class="card-box-profile">
                <form method="POST" enctype="multipart/form-data">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="save_profile">

                    <div class="profile-upload-wrapper">
                        <img src="<?php echo $userPic; ?>" id="preview" class="profile-img-preview" alt="Foto de Perfil">
                        <label for="profile_pic" class="btn-upload-label"><i class="fas fa-camera"></i> Alterar Foto</label>
                        <input type="file" id="profile_pic" name="profile_pic" accept="image/jpeg,image/png,image/webp" style="display:none;" onchange="previewImage(this)">
                    </div>

                    <h4 style="border-bottom: 2px solid #f1f2f6; padding-bottom: 12px; margin-bottom: 20px; color: #34495e; font-size: 1.1rem;">Dados Pessoais</h4>

                    <div class="form-grid">
                        <div class="form-group"><label>Nome *</label><input type="text" name="firstName" class="form-control-profile" required value="<?php echo htmlspecialchars($me['firstName'] ?? ''); ?>"></div>
                        <div class="form-group"><label>Sobrenome *</label><input type="text" name="lastName" class="form-control-profile" required value="<?php echo htmlspecialchars($me['lastName'] ?? ''); ?>"></div>
                        <div class="form-group"><label>E-mail</label><input type="email" class="form-control-profile" readonly style="background:#f1f5f9; color:#64748b; cursor:not-allowed;" value="<?php echo htmlspecialchars($me['email'] ?? ''); ?>"></div>
                        <div class="form-group"><label>Telefone / WhatsApp</label><input type="text" name="phone" class="form-control-profile" value="<?php echo htmlspecialchars($me['phone'] ?? ''); ?>"></div>
                        <div class="form-group"><label>CPF</label><input type="text" name="cpf" class="form-control-profile" maxlength="14" inputmode="numeric" placeholder="000.000.000-00" oninput="maskCPF(this)" value="<?php echo htmlspecialchars($me['cpf'] ?? ''); ?>"></div>
                        <div class="form-group"><label>RG</label><input type="text" name="rg" class="form-control-profile" value="<?php echo htmlspecialchars($me['rg'] ?? ''); ?>"></div>
                        <div class="form-group span-2"><label>Endereço Completo</label><input type="text" name="address" class="form-control-profile" value="<?php echo htmlspecialchars($me['address'] ?? ''); ?>"></div>
                        <div class="form-group span-2"><label>Nova Senha (deixe em branco para manter a atual)</label><input type="password" name="new_password" class="form-control-profile" minlength="6" placeholder="Mínimo 6 caracteres"></div>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; margin-top:24px; flex-wrap:wrap;">
                        <a href="index.php" style="color:#475569; text-decoration:none; font-weight:600; font-size:0.9rem;"><i class="fas fa-arrow-left"></i> Voltar ao Portal</a>
                        <button type="submit" class="btn-save-profile"><i class="fas fa-save"></i> Salvar Alterações</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
    function previewImage(input) {
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = e => { document.getElementById('preview').src = e.target.result; };
            reader.readAsDataURL(input.files[0]);
        }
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
