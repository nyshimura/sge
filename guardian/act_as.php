<?php
// guardian/act_as.php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/guardian_helper.php';

checkLogin();
ensureGuardianPortalSchema($pdo);

// Sair do modo filho e voltar ao Painel do Responsável
if (isset($_GET['exit']) && $_GET['exit'] == '1') {
    if (!empty($_SESSION['guardian_actor_id'])) {
        $_SESSION['user_id'] = (int)$_SESSION['guardian_actor_id'];
        $_SESSION['user_name'] = $_SESSION['guardian_actor_name'] ?? $_SESSION['user_name'];
        $_SESSION['user_role'] = $_SESSION['guardian_actor_role'] ?? 'guardian';
        $_SESSION['user_pic'] = $_SESSION['guardian_actor_pic'] ?? '';
        unset($_SESSION['guardian_actor_id'], $_SESSION['guardian_actor_name'], $_SESSION['guardian_actor_role'], $_SESSION['guardian_actor_pic']);
    }
    header("Location: index.php");
    exit;
}

// Identifica quem é o responsável autenticado
$guardianId = !empty($_SESSION['guardian_actor_id']) ? (int)$_SESSION['guardian_actor_id'] : (int)$_SESSION['user_id'];

$stG = $pdo->prepare("SELECT id, firstName, lastName, email, cpf, role, profilePicture FROM users WHERE id = ? LIMIT 1");
$stG->execute([$guardianId]);
$gUser = $stG->fetch(PDO::FETCH_ASSOC);
if (!$gUser) {
    header("Location: ../login.php");
    exit;
}

$children = getGuardianChildren($pdo, $guardianId, (string)($gUser['email'] ?? ''), (string)($gUser['cpf'] ?? ''));
$childId = isset($_GET['child_id']) ? (int)$_GET['child_id'] : 0;
$targetChild = null;
foreach ($children as $ch) {
    if ((int)$ch['id'] === $childId) {
        $targetChild = $ch;
        break;
    }
}

if (!$targetChild) {
    header("Location: index.php?err=not_linked");
    exit;
}

// Guarda identidade do responsável na sessão (se ainda não guardada)
if (empty($_SESSION['guardian_actor_id'])) {
    $_SESSION['guardian_actor_id'] = (int)$gUser['id'];
    $_SESSION['guardian_actor_name'] = trim($gUser['firstName'] . ' ' . $gUser['lastName']);
    $_SESSION['guardian_actor_role'] = trim($gUser['role']);
    $_SESSION['guardian_actor_pic'] = $gUser['profilePicture'] ?? '';
}

// Troca contexto ativo para o filho selecionado
$_SESSION['user_id'] = (int)$targetChild['id'];
$_SESSION['user_name'] = trim($targetChild['firstName'] . ' ' . $targetChild['lastName']);
$_SESSION['user_role'] = 'student';
$_SESSION['user_pic'] = $targetChild['profilePicture'] ?? '';

$to = $_GET['to'] ?? 'index';
if ($to === 'catalog') {
    header("Location: ../student/catalog.php");
} elseif ($to === 'course' && !empty($_GET['cid'])) {
    header("Location: ../student/course_panel.php?cid=" . (int)$_GET['cid']);
} else {
    header("Location: ../student/index.php");
}
exit;
