<?php
// includes/teacher_header.php
require_once '../config/database.php';
require_once '../includes/functions.php';

checkLogin();
checkRole(['teacher', 'admin', 'superadmin']); // Garante que é professor ou admin/coordenador que leciona

// 1. Busca Nome da Escola (Para o Título da Aba)
try {
    $stmtSettings = $pdo->query("SELECT name FROM school_profile WHERE id = 1");
    $school = $stmtSettings->fetch();
    $sysName = $school['name'] ?? 'Área do Professor';
} catch (Exception $e) {
    $sysName = 'Área do Professor';
}

// 2. Lógica da Imagem de Perfil
$userPic = isset($_SESSION['user_pic']) && !empty($_SESSION['user_pic']) 
    ? $_SESSION['user_pic'] 
    : '../assets/img/default-user.png'; 

// Fallback se a imagem não existir fisicamente e não for base64
if (strpos($userPic, 'data:image') === false && !file_exists($userPic)) {
    $userPic = "https://ui-avatars.com/api/?name=".urlencode($_SESSION['user_name'])."&background=random&color=fff";
}

// 3. Alertas para o Sininho (Planejamento + Chamadas)
$bellAlerts = [];
try {
    $tidBell = (int)$_SESSION['user_id'];
    // Alertas persistentes de planejamento
    $chkPa = $pdo->query("SHOW TABLES LIKE 'planning_alerts'")->rowCount();
    if ($chkPa > 0) {
        $stPa = $pdo->prepare("SELECT id, message, created_at FROM planning_alerts WHERE teacher_id = ? AND status = 'pending' ORDER BY created_at DESC");
        $stPa->execute([$tidBell]);
        foreach ($stPa->fetchAll(PDO::FETCH_ASSOC) as $pa) {
            $bellAlerts[] = [
                'type' => 'planning',
                'title' => 'Planejamento Pendente',
                'msg' => $pa['message'],
                'url' => 'lesson_plans.php'
            ];
        }
    }
    // Revisões de planejamento devolvidas pela coordenação
    $chkPcr = $pdo->query("SHOW TABLES LIKE 'planning_course_reviews'")->rowCount();
    $chkLsRev = $pdo->query("SHOW TABLES LIKE 'lesson_schedule'")->rowCount();
    if ($chkLsRev > 0) {
        $pcrJoin = ($chkPcr > 0)
            ? "LEFT JOIN planning_course_reviews pcr ON pcr.course_id = ls.course_id AND pcr.teacher_id = ls.teacher_id"
            : "";
        $pcrCol = ($chkPcr > 0) ? "MAX(pcr.general_notes) AS general_notes" : "NULL AS general_notes";
        $stRevBell = $pdo->prepare("
            SELECT ls.course_id, c.name AS course_name,
                   SUM(CASE WHEN ls.review_status = 'flagged' THEN 1 ELSE 0 END) AS flagged_cnt,
                   $pcrCol
            FROM lesson_schedule ls
            JOIN courses c ON c.id = ls.course_id
            $pcrJoin
            WHERE ls.teacher_id = ? AND ls.submission_status = 'draft'
            GROUP BY ls.course_id, c.name
            HAVING flagged_cnt > 0 OR (general_notes IS NOT NULL AND general_notes <> '')
        ");
        $stRevBell->execute([$tidBell]);
        foreach ($stRevBell->fetchAll(PDO::FETCH_ASSOC) as $rb) {
            $msgBell = !empty(trim((string)$rb['general_notes']))
                ? mb_strimwidth(trim((string)$rb['general_notes']), 0, 95, '...')
                : ((int)$rb['flagged_cnt'] . ' período(s) apontado(s) para ajuste.');
            $bellAlerts[] = [
                'type' => 'planning',
                'title' => 'Revisão de Planejamento: ' . $rb['course_name'],
                'msg' => $msgBell,
                'url' => 'lesson_plans.php?cid=' . (int)$rb['course_id']
            ];
        }
    }
    // Verifica se planejamento é obrigatório e professor ainda não tem nenhum salvo
    $stReq = $pdo->query("SELECT planning_required, planning_close_date FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!empty($stReq['planning_required'])) {
        $chkLs = $pdo->query("SHOW TABLES LIKE 'lesson_schedule'")->rowCount();
        $hasPlan = 0;
        if ($chkLs > 0) {
            $stHas = $pdo->prepare("SELECT COUNT(*) FROM lesson_schedule WHERE teacher_id = ?");
            $stHas->execute([$tidBell]);
            $hasPlan = (int)$stHas->fetchColumn();
        }
        if ($hasPlan === 0 && empty($bellAlerts)) {
            $bellAlerts[] = [
                'type' => 'planning',
                'title' => 'Planejamento Obrigatório',
                'msg' => !empty($stReq['planning_close_date']) ? 'Prazo até ' . date('d/m/Y', strtotime($stReq['planning_close_date'])) : 'Preencha seu planejamento de aulas.',
                'url' => 'lesson_plans.php'
            ];
        }
    }
    // Alertas de chamada da coordenação
    $chkAa = $pdo->query("SHOW TABLES LIKE 'attendance_alerts'")->rowCount();
    if ($chkAa > 0) {
        $stAa = $pdo->prepare("SELECT aa.course_id, aa.pending_date, aa.message, c.name as course_name FROM attendance_alerts aa JOIN courses c ON aa.course_id = c.id WHERE aa.teacher_id = ? AND (aa.status = 'pending' OR (aa.status = 'snoozed' AND aa.snoozed_until <= NOW())) ORDER BY aa.created_at DESC");
        $stAa->execute([$tidBell]);
        foreach ($stAa->fetchAll(PDO::FETCH_ASSOC) as $aa) {
            $bellAlerts[] = [
                'type' => 'attendance',
                'title' => 'Chamada: ' . $aa['course_name'],
                'msg' => $aa['message'],
                'url' => 'attendance.php?cid=' . $aa['course_id'] . ($aa['pending_date'] ? '&date=' . urlencode($aa['pending_date']) : '')
            ];
        }
    }
} catch (Exception $e) {}
$bellCount = count($bellAlerts);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Professor - <?php echo htmlspecialchars($sysName); ?></title>
    <link rel="icon" type="image/png" href="../assets/img/favicon.png?v=3">
    <link rel="manifest" href="manifest.json?v=4">
    <meta name="theme-color" content="#8e44ad">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="Professor SGE">
    <link rel="apple-touch-icon" href="../assets/img/pwa-teacher-192.png?v=4">
    <link rel="stylesheet" href="../assets/css/teacher.css?v=2.0"> 
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        .btn-switch-role {
            background: #2563eb; color: #fff; padding: 7px 12px; border-radius: 8px;
            text-decoration: none; font-size: 0.8rem; font-weight: 600;
            display: inline-flex; align-items: center; gap: 6px;
            white-space: nowrap; flex-shrink: 0; margin-right: 10px;
        }
        @media (max-width: 768px) {
            .top-bar { padding: 10px 14px !important; gap: 8px; }
            .btn-switch-role { padding: 0; width: 34px; height: 34px; justify-content: center; border-radius: 50%; margin-right: 6px; }
            .btn-switch-role .switch-label { display: none; }
            #teacherBellBtn { width: 34px !important; height: 34px !important; margin-right: 6px !important; flex-shrink: 0 !important; }
            .header-logout { margin-left: 8px !important; }
        }
    </style>
</head>
<body>
    
    <?php include 'teacher_sidebar.php'; ?>

    <div class="main-content">
        <div class="top-bar" style="display:flex; justify-content:space-between; align-items:center;">
            
            <h2 style="margin:0; font-size:1.05rem; font-weight:600; color:#333; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; flex:1; min-width:0;">
                <?php echo isset($pageTitle) ? $pageTitle : 'Painel do Professor'; ?>
            </h2>
            
            <div class="user-info" style="position:relative; display:flex; align-items:center; flex-shrink:0;">
                <button type="button" id="teacherBellBtn" onclick="toggleTeacherBell(event)" style="position:relative; background:#f3e8ff; color:#7e22ce; border:none; width:36px; height:36px; border-radius:50%; cursor:pointer; display:inline-flex; align-items:center; justify-content:center; margin-right:10px; flex-shrink:0;" title="Alertas e Notificações">
                    <i class="fas fa-bell"></i>
                    <?php if ($bellCount > 0): ?>
                        <span style="position:absolute; top:-4px; right:-4px; background:#dc2626; color:#fff; font-size:0.68rem; font-weight:700; min-width:18px; height:18px; border-radius:999px; display:flex; align-items:center; justify-content:center; padding:0 4px;"><?php echo $bellCount; ?></span>
                    <?php endif; ?>
                </button>

                <div id="teacherBellDropdown" style="display:none; position:absolute; top:46px; right:0; width:310px; max-width:90vw; background:#fff; border:1px solid #e2e8f0; border-radius:12px; box-shadow:0 10px 30px rgba(15,23,42,0.16); z-index:9999; overflow:hidden;">
                    <div style="padding:12px 14px; border-bottom:1px solid #f1f5f9; font-weight:700; color:#0f172a; display:flex; justify-content:space-between; align-items:center;">
                        <span>Alertas (<?php echo $bellCount; ?>)</span>
                    </div>
                    <?php if ($bellCount === 0): ?>
                        <div style="padding:20px; text-align:center; color:#64748b; font-size:0.85rem;">Nenhum alerta pendente!</div>
                    <?php else: ?>
                        <div style="max-height:280px; overflow-y:auto;">
                            <?php foreach ($bellAlerts as $ba): ?>
                                <a href="<?php echo htmlspecialchars($ba['url']); ?>" style="display:block; padding:11px 14px; border-bottom:1px solid #f1f5f9; text-decoration:none; color:#1e293b;">
                                    <div style="font-size:0.82rem; font-weight:700; color:<?php echo ($ba['type'] === 'planning') ? '#dc2626' : '#d97706'; ?>;">
                                        <i class="fas <?php echo ($ba['type'] === 'planning') ? 'fa-book' : 'fa-user-check'; ?>"></i> <?php echo htmlspecialchars($ba['title']); ?>
                                    </div>
                                    <div style="font-size:0.8rem; color:#475569; margin-top:2px;"><?php echo htmlspecialchars($ba['msg']); ?></div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <script>
                function toggleTeacherBell(e) {
                    e.stopPropagation();
                    const d = document.getElementById('teacherBellDropdown');
                    d.style.display = (d.style.display === 'block') ? 'none' : 'block';
                }
                document.addEventListener('click', function(e) {
                    const d = document.getElementById('teacherBellDropdown');
                    const b = document.getElementById('teacherBellBtn');
                    if (d && b && !d.contains(e.target) && !b.contains(e.target)) d.style.display = 'none';
                });
                </script>

                <a href="../switch_role.php?role=student" class="btn-switch-role" title="Acessar como Aluno">
                    <i class="fas fa-user-graduate"></i> <span class="switch-label">Acessar como Aluno</span>
                </a>
                
                <a href="../teacher/profile.php" class="user-profile-link" title="Meu Perfil">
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
        
        <div class="content-wrapper">

            <div class="page-container">
