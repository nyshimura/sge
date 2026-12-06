<?php
// includes/enrollment_logic.php

/**
 * Função para cancelar matrícula e aplicar regras de multa
 * CORREÇÃO: Mantém mês atual e gera multa a partir do próximo mês respeitando o dia de vencimento.
 */
function cancelarMatricula($pdo, $studentId, $courseId, $monthlyFee) {
    // 1. Busca configurações de multa no banco
    $stmt = $pdo->query("SELECT terminationFineMonths, enableTerminationFine FROM system_settings WHERE id = 1");
    $config = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $months = isset($config['terminationFineMonths']) ? (int)$config['terminationFineMonths'] : 0;
    $enabled = isset($config['enableTerminationFine']) ? (bool)$config['enableTerminationFine'] : false;

    // 2. Busca o dia de vencimento do aluno para gerar a multa na data certa
    $stmtEnroll = $pdo->prepare("SELECT customDueDay FROM enrollments WHERE studentId = ? AND courseId = ?");
    $stmtEnroll->execute([$studentId, $courseId]);
    $enrollData = $stmtEnroll->fetch();
    $dueDay = !empty($enrollData['customDueDay']) ? (int)$enrollData['customDueDay'] : 10; // Padrão dia 10 se não tiver

    // 3. Define a data de corte: PRIMEIRO DIA DO PRÓXIMO MÊS
    // Isso garante que cobranças do mês corrente (pendentes ou não) sejam preservadas.
    $cutoffDate = new DateTime('first day of next month');
    $cutoffStr = $cutoffDate->format('Y-m-d');

    // 4. Remove cobranças Pendentes APENAS do futuro (Próximo mês em diante)
    $del = $pdo->prepare("DELETE FROM payments WHERE studentId = ? AND courseId = ? AND status = 'Pendente' AND dueDate >= ?");
    $del->execute([$studentId, $courseId, $cutoffStr]);

    // 5. Gera a Multa (Se estiver habilitada)
    if ($enabled && $months > 0 && $monthlyFee > 0) {
        // A multa começa a contar a partir do mês de corte (próximo mês)
        $fineDate = clone $cutoffDate; 
        
        for ($i = 0; $i < $months; $i++) {
            // Calcula o vencimento exato (respeitando fim de mês, ex: dia 31 em fevereiro vira dia 28)
            $year = $fineDate->format('Y');
            $month = $fineDate->format('m');
            $lastDayOfMonth = (int)$fineDate->format('t');
            $dayToUse = min($dueDay, $lastDayOfMonth);
            
            $dueDate = "$year-$month-$dayToUse";
            
            // Cria a cobrança da multa
            $ins = $pdo->prepare("INSERT INTO payments (studentId, courseId, amount, dueDate, status, referenceDate, method, created_at) VALUES (?, ?, ?, ?, 'Pendente', ?, NULL, NOW())");
            
            // ReferenceDate usamos o dia 1 do mês da multa
            $refDate = $fineDate->format('Y-m-01');

            $ins->execute([
                $studentId,
                $courseId,
                $monthlyFee, // Valor da multa = mensalidade
                $dueDate,
                $refDate 
            ]);

            // Avança para o próximo mês
            $fineDate->modify('+1 month');
        }
    }
}

/**
 * Reativa a matrícula e gera parcelas DAQUI PRA FRENTE (Preservando o passado)
 */
function reativarMatricula($pdo, $studentId, $courseId, $finalFee, $dueDay, $billingStartDate = null) {
    // 1. Definições de Data de Corte (Mês Atual)
    $primeiroDiaMesAtual = date('Y-m-01');
    
    // Se a "Data de Início" vinda do banco for VELHA (antes de hoje),
    // forçamos o sistema a começar a gerar a partir deste mês.
    // Se for FUTURA (ex: matrícula agendada para mês que vem), respeitamos ela.
    if (!$billingStartDate || $billingStartDate < $primeiroDiaMesAtual) {
        $dataInicioEfetiva = $primeiroDiaMesAtual;
    } else {
        $dataInicioEfetiva = $billingStartDate;
    }

    // 2. Atualiza Status para 'Aprovada'
    $upd = $pdo->prepare("UPDATE enrollments SET status = 'Aprovada' WHERE studentId = :s AND courseId = :c");
    $upd->execute([':s' => $studentId, ':c' => $courseId]);

    // 3. LIMPEZA INTELIGENTE
    // Apaga apenas o que é Pendente E que vence DAQUI PRA FRENTE.
    $del = $pdo->prepare("DELETE FROM payments WHERE studentId = :s AND courseId = :c AND status = 'Pendente' AND dueDate >= :cutoff");
    $del->execute([':s' => $studentId, ':c' => $courseId, ':cutoff' => $dataInicioEfetiva]);

    // 4. Geração de Mensalidades (Apenas Futuras)
    if ($finalFee > 0.01) {
        $startObj = new DateTime($dataInicioEfetiva);
        $limitDate = new DateTime(date('Y-12-31')); // Até fim do ano

        // Ajuste: Se hoje é dia 20 e o vencimento é dia 10, a cobrança deste mês já "passou".
        if ((int)$startObj->format('d') > $dueDay) {
           $startObj->modify('first day of next month');
        }

        while ($startObj <= $limitDate) {
            $ano = $startObj->format('Y');
            $mes = $startObj->format('m');
            $lastDay = cal_days_in_month(CAL_GREGORIAN, $mes, $ano);
            $diaFixo = min($dueDay, $lastDay);
            
            $dueDate = "$ano-$mes-$diaFixo";
            $refDate = "$ano-$mes-01"; 

            // Verifica se JÁ EXISTE pagamento para não duplicar
            $check = $pdo->prepare("SELECT id FROM payments WHERE studentId=:s AND courseId=:c AND referenceDate=:ref");
            $check->execute([':s' => $studentId, ':c' => $courseId, ':ref' => $refDate]);

            if ($check->rowCount() == 0) {
                $ins = $pdo->prepare("INSERT INTO payments (studentId, courseId, amount, referenceDate, dueDate, status, created_at) VALUES (:s, :c, :a, :ref, :due, 'Pendente', NOW())");
                $ins->execute([
                    ':s' => $studentId, 
                    ':c' => $courseId, 
                    ':a' => $finalFee, 
                    ':ref' => $refDate, 
                    ':due' => $dueDate
                ]);
            }

            $startObj->modify('first day of next month');
        }
    }
}

/**
 * Conclui a matrícula ao fim do ciclo/ano letivo SEM aplicar multa rescisória
 * e PRESERVANDO todas as cobranças em aberto e pagas do aluno.
 */
function concluirMatricula($pdo, $studentId, $courseId, $reason = 'conclusao') {
    $allowedReasons = ['conclusao', 'transferencia', 'cancelamento'];
    if (!in_array($reason, $allowedReasons)) {
        $reason = 'conclusao';
    }

    $stmt = $pdo->prepare("
        UPDATE enrollments 
        SET status = 'Concluida',
            ended_at = NOW(),
            end_reason = :reason
        WHERE studentId = :sid AND courseId = :cid
    ");
    $stmt->execute([
        ':reason' => $reason,
        ':sid' => $studentId,
        ':cid' => $courseId
    ]);
}

/**
 * Envia e-mail de notificação ao aluno e ao responsável (se houver)
 * quando uma nova matrícula é atribuída pela administração, orientando
 * o acesso ao portal para ler e aceitar o contrato e os termos.
 */
function sge_send_enrollment_notification_email(PDO $pdo, int $studentId, int $courseId, string $status = 'Aprovada'): bool {
    $libPath = __DIR__ . '/../libs/phpmailer';
    if (!file_exists($libPath . '/PHPMailer.php')) {
        return false;
    }

    try {
        $settings = $pdo->query("SELECT smtpServer, smtpPort, smtpUser, smtpPass FROM system_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (empty($settings['smtpServer']) || empty($settings['smtpUser'])) {
            return false;
        }

        $stStu = $pdo->prepare("SELECT firstName, lastName, email, guardianName, guardianEmail FROM users WHERE id = ? LIMIT 1");
        $stStu->execute([$studentId]);
        $stu = $stStu->fetch(PDO::FETCH_ASSOC);

        $stCourse = $pdo->prepare("SELECT name FROM courses WHERE id = ? LIMIT 1");
        $stCourse->execute([$courseId]);
        $courseName = (string)($stCourse->fetchColumn() ?: 'Curso CCRN');

        $schoolName = (string)($pdo->query("SELECT name FROM school_profile WHERE id = 1 LIMIT 1")->fetchColumn() ?: 'Centro Cultural Rebecca Nishimura');

        if (!$stu) return false;

        $recipients = [];
        if (!empty($stu['email']) && filter_var($stu['email'], FILTER_VALIDATE_EMAIL)) {
            $recipients[strtolower($stu['email'])] = trim($stu['firstName'] . ' ' . ($stu['lastName'] ?? ''));
        }
        if (!empty($stu['guardianEmail']) && filter_var($stu['guardianEmail'], FILTER_VALIDATE_EMAIL)) {
            $recipients[strtolower($stu['guardianEmail'])] = trim($stu['guardianName'] ?: 'Responsável');
        }
        if (empty($recipients)) return false;

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $portalUrl = $scheme . '://' . $host . '/login.php';
        $studentFullName = trim($stu['firstName'] . ' ' . ($stu['lastName'] ?? ''));

        require_once $libPath . '/Exception.php';
        require_once $libPath . '/PHPMailer.php';
        require_once $libPath . '/SMTP.php';

        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $settings['smtpServer'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $settings['smtpUser'];
        $mail->Password   = $settings['smtpPass'];
        $mail->SMTPSecure = ((int)($settings['smtpPort'] ?? 465) === 465)
            ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = (int)($settings['smtpPort'] ?? 465);
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom($settings['smtpUser'], $schoolName);
        foreach ($recipients as $addr => $rName) {
            $mail->addAddress($addr, $rName);
        }

        $mail->isHTML(true);
        $mail->Subject = "Confirmação de Matrícula - {$courseName} ({$schoolName})";
        $mail->Body    = "Olá,<br><br>"
                       . "Informamos que o(a) aluno(a) <strong>" . htmlspecialchars($studentFullName) . "</strong> foi vinculado(a) à turma <strong>" . htmlspecialchars($courseName) . "</strong> (Situação: <strong>" . htmlspecialchars($status) . "</strong>).<br><br>"
                       . "Para concluir a confirmação e manter o registro de ciência, acesse o portal abaixo para <strong>ler e aceitar o Contrato e os Termos</strong>:<br><br>"
                       . "<a href='" . htmlspecialchars($portalUrl) . "' style='display:inline-block;padding:10px 18px;background:#2563eb;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;'>Acessar Portal e Confirmar Termos</a><br><br>"
                       . "Atenciosamente,<br>" . htmlspecialchars($schoolName);
        $mail->AltBody = "O(a) aluno(a) {$studentFullName} foi vinculado(a) à turma {$courseName} ({$status}). Acesse {$portalUrl} para ler e aceitar o contrato e os termos.";
        $mail->send();
        return true;
    } catch (Exception $e) {
        return false;
    }
}
?>