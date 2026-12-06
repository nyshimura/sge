<?php
// includes/student_header.php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';

// Garante que é aluno
checkLogin();
checkRole(['student']); 

// Busca Nome da Escola
try {
    $stmtSettings = $pdo->query("SELECT name, profilePicture FROM school_profile WHERE id = 1");
    $school = $stmtSettings->fetch();
    $schoolName = $school['name'] ?? 'Portal do Aluno';
} catch (Exception $e) {
    $schoolName = 'Portal do Aluno';
}

// --- Lógica da Imagem de Perfil ---
$userPic = isset($_SESSION['user_pic']) && !empty($_SESSION['user_pic']) 
    ? $_SESSION['user_pic'] 
    : '../assets/img/default-user.png'; 

// Fallback se a imagem não existir fisicamente e não for base64
if (strpos($userPic, 'data:image') === false && !file_exists($userPic)) {
    $userPic = "https://ui-avatars.com/api/?name=".urlencode($_SESSION['user_name'])."&background=random&color=fff";
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Aluno - <?php echo htmlspecialchars($schoolName); ?></title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=3">
    <link rel="manifest" href="manifest.json?v=4">
    <meta name="theme-color" content="#27ae60">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Aluno SGE">
    <link rel="apple-touch-icon" href="../assets/img/pwa-student-192.png?v=4">
    <link rel="stylesheet" href="../assets/css/student.css?v=2.0">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body>
    
    <?php include 'student_sidebar.php'; ?>

    <div class="main-content">
        <div class="top-bar" style="display:flex; justify-content:space-between; align-items:center;">
            
            <h2 style="margin:0; font-size:1.1rem; font-weight:600; color:#333; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width: 60%;">
                <?php echo isset($pageTitle) ? $pageTitle : 'Painel do Aluno'; ?>
            </h2>
            
            <div class="user-info">
                <?php if (!empty($_SESSION['guardian_actor_id'])): ?>
                    <a href="../guardian/act_as.php?exit=1" style="background: #15803d; color: #fff; padding: 6px 12px; border-radius: 6px; text-decoration: none; font-size: 0.8rem; font-weight: bold; margin-right: 12px; display: inline-flex; align-items: center; gap: 6px;">
                        <i class="fas fa-users"></i> Voltar ao Painel do Responsável
                    </a>
                <?php elseif (isset($_SESSION['real_role']) && $_SESSION['real_role'] !== 'student'): ?>
                    <a href="../switch_role.php?role=<?php echo $_SESSION['real_role']; ?>" style="background: #e74c3c; color: #fff; padding: 5px 10px; border-radius: 4px; text-decoration: none; font-size: 0.8rem; font-weight: bold; margin-right: 15px;">
                        <i class="fas fa-undo"></i> Voltar ao Painel Principal
                    </a>
                <?php endif; ?>
                
                <a href="../student/profile.php" class="user-profile-link" title="Meu Perfil">
                    <span class="header-user-name">
                        Olá, <strong><?php echo htmlspecialchars(explode(' ', $_SESSION['user_name'])[0]); ?></strong>
                    </span>
                    <img src="<?php echo $userPic; ?>" alt="Perfil" class="header-avatar">
                </a>

                <a href="../logout.php" class="header-logout" title="Sair">
                    <i class="fas fa-sign-out-alt"></i>
                </a>
            </div>
        </div>
        

        <?php if (!empty($_SESSION['guardian_actor_id'])): ?>
            <div style="background:#ecfdf5; border-bottom:1px solid #bbf7d0; color:#166534; padding:10px 24px; font-size:0.86rem; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <span><i class="fas fa-user-shield"></i> <strong>Modo Responsável:</strong> Gerenciando <strong><?php echo htmlspecialchars($_SESSION['user_name']); ?></strong></span>
                <a href="../guardian/act_as.php?exit=1" style="color:#15803d; font-weight:700; text-decoration:none;"><i class="fas fa-exchange-alt"></i> Trocar de Filho / Voltar</a>
            </div>
        <?php endif; ?>

        <div class="content-wrapper">
