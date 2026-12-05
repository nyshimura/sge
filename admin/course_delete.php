<?php
// admin/course_delete.php
require_once '../config/database.php';
require_once '../includes/functions.php';

checkLogin();
checkRole(['admin', 'superadmin']);

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id) {
    try {
        // Verifica se o curso possui histórico financeiro, matrículas, presenças ou certificados.
        // Como o banco usa ON DELETE CASCADE, excluir um curso com histórico apagaria cobranças em aberto e pagas.
        $checks = [
            'pagamentos'   => "SELECT COUNT(*) FROM payments WHERE courseId = :id",
            'matrículas'   => "SELECT COUNT(*) FROM enrollments WHERE courseId = :id",
            'chamadas'     => "SELECT COUNT(*) FROM attendance WHERE courseId = :id",
            'certificados' => "SELECT COUNT(*) FROM certificates WHERE course_id = :id",
        ];

        $hasHistory = false;
        foreach ($checks as $sql) {
            $st = $pdo->prepare($sql);
            $st->execute([':id' => $id]);
            if ((int)$st->fetchColumn() > 0) {
                $hasHistory = true;
                break;
            }
        }

        if ($hasHistory) {
            header("Location: courses.php?msg=delete_blocked");
            exit;
        }

        $stmt = $pdo->prepare("DELETE FROM courses WHERE id = :id");
        $stmt->execute([':id' => $id]);
        
        header("Location: courses.php?msg=deleted");
        exit;
    } catch (PDOException $e) {
        die("Erro ao excluir curso: " . $e->getMessage() . "<br><a href='courses.php'>Voltar</a>");
    }
} else {
    header("Location: courses.php");
}
?>