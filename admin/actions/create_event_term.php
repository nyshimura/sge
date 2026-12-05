<?php
// admin/actions/create_event_term.php

session_start();
require_once '../../config/database.php';

// 1. Verificação de Segurança (Apenas Admins)
if (!isset($_SESSION['user_role']) || !in_array($_SESSION['user_role'], ['admin', 'superadmin'])) {
    // Se não for admin, manda para login ou home
    header("Location: ../../index.php");
    exit;
}

// 2. Processa o Formulário
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // Coleta e limpa os dados
    $courseId  = isset($_POST['course_id']) ? (int)$_POST['course_id'] : 0;
    $courseIds = isset($_POST['course_ids']) && is_array($_POST['course_ids'])
        ? array_values(array_unique(array_filter(array_map('intval', $_POST['course_ids']), fn($v) => $v > 0)))
        : ($courseId > 0 ? [$courseId] : []);
    $title     = isset($_POST['title']) ? trim($_POST['title']) : '';
    $content   = isset($_POST['content']) ? trim($_POST['content']) : '';

    // Validação: Garante que nada está vazio
    if (!empty($courseIds) && !empty($title) && !empty($content)) {
        try {
            $pdo->beginTransaction();
            $sql = "INSERT INTO event_terms (courseId, title, content) VALUES (:cid, :title, :content)";
            $stmt = $pdo->prepare($sql);
            $count = 0;

            foreach ($courseIds as $cid) {
                $stmt->execute([
                    ':cid'     => $cid,
                    ':title'   => $title,
                    ':content' => $content
                ]);
                $count++;
            }

            $pdo->commit();
            $redirectCid = $courseId > 0 ? $courseId : $courseIds[0];
            header("Location: ../courses.php?view=$redirectCid&msg=term_created&count=$count");
            exit;

        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            header("Location: ../courses.php?view=$courseId&msg=error");
            exit;
        }
    } else {
        // Erro: Campos vazios
        header("Location: ../courses.php?view=$courseId&msg=error_empty");
        exit;
    }

} else {
    // Se tentar acessar o arquivo direto pela URL sem enviar POST
    header("Location: ../courses.php");
    exit;
}