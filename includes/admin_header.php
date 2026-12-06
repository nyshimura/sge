<?php
// includes/admin_header.php
require_once '../config/database.php';
require_once '../includes/functions.php';

// Garante que está logado
checkLogin();

// Permite 'admin' E 'superadmin' (ou papéis customizados como 'contador' na página de fechamento)
$allowedHeaderRoles = $allowedHeaderRoles ?? ['admin', 'superadmin'];
checkRole($allowedHeaderRoles);
$isAccountantUser = (strtolower(trim($_SESSION['user_role'] ?? '')) === 'contador');

// Busca configurações básicas (Nome da Escola)
try {
    $stmtSettings = $pdo->query("SELECT name FROM school_profile WHERE id = 1");
    $schoolSettings = $stmtSettings->fetch();
    $sysName = $schoolSettings['name'] ?? 'SGE System';
} catch (Exception $e) {
    $sysName = 'SGE System';
}

// Define a imagem de perfil (Sessão ou Padrão)
$userPic = isset($_SESSION['user_pic']) && !empty($_SESSION['user_pic']) 
    ? $_SESSION['user_pic'] 
    : '../assets/img/default-user.png'; // Caminho para uma imagem padrão, ou use URL externa se preferir

// Se a imagem da sessão não for base64 e não existir arquivo, usa fallback
if (strpos($userPic, 'data:image') === false && !file_exists($userPic)) {
    // Fallback: Avatar gerado por iniciais
    $userPic = "https://ui-avatars.com/api/?name=".urlencode($_SESSION['user_name'])."&background=random&color=fff";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin - <?php echo htmlspecialchars($sysName); ?></title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=3">
    <link rel="manifest" href="manifest.json?v=4">
    <meta name="theme-color" content="#1e293b">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Admin SGE">
    <link rel="apple-touch-icon" href="../assets/img/pwa-admin-192.png?v=4">
    <link rel="stylesheet" href="../assets/css/admin.css?v=2.0"> 
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .btn-switch-role {
            background: #2563eb !important; color: #fff !important; padding: 7px 12px; border-radius: 8px;
            text-decoration: none; font-size: 0.8rem; font-weight: 600;
            display: inline-flex; align-items: center; gap: 6px;
            white-space: nowrap; flex-shrink: 0; margin-right: 12px;
        }
        .btn-switch-role span, .btn-switch-role i { color: #fff !important; }
        @media (max-width: 768px) {
            .top-bar { padding: 10px 14px !important; gap: 8px; }
            .btn-switch-role { padding: 0; width: 34px; height: 34px; justify-content: center; border-radius: 50%; margin-right: 8px; }
            .btn-switch-role .btn-switch-role-text { display: none; }
        }
    </style>
</head>
<body>
    
    <?php if (!$isAccountantUser) { include 'admin_sidebar.php'; } ?>

    <div class="main-content" <?php echo $isAccountantUser ? 'style="margin-left:0; width:100%;"' : ''; ?>>
        
        <div class="top-bar" style="display:flex; justify-content:space-between; align-items:center;">
            <h2 style="margin:0; font-size:1.05rem; font-weight:600; color:#333; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; flex:1; min-width:0;">
                <?php echo isset($pageTitle) ? $pageTitle : 'Painel Administrativo'; ?>
            </h2>
            
            <div class="user-info" style="display:flex; align-items:center; flex-shrink:0;">
                <?php if (!$isAccountantUser): ?>
                <a href="../switch_role.php?role=student" class="btn-switch-role" title="Acessar como Aluno">
                    <i class="fas fa-user-graduate"></i> <span class="btn-switch-role-text">Acessar como Aluno</span>
                </a>
                <?php endif; ?>
                
                <a href="../admin/profile.php" class="user-profile-link" title="Meu Perfil">
                    <span class="header-user-name">
                        Olá, <strong><?php echo htmlspecialchars(explode(' ', $_SESSION['user_name'])[0]); // Mostra só o primeiro nome ?></strong>
                    </span>
                    <img src="<?php echo $userPic; ?>" alt="Perfil" class="header-avatar">
                </a>

                <a href="../logout.php" class="header-logout" title="Sair">
                    <i class="fas fa-sign-out-alt"></i>
                </a>
            </div>
        </div>
        
        <div class="content-wrapper">