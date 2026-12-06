<?php
// includes/guardian_helper.php

/**
 * Retorna os filhos vinculados a um responsável (por guardian_user_id, guardianEmail ou guardianCPF).
 */
function getGuardianChildren(PDO $pdo, int $guardianId, string $guardianEmail = '', string $guardianCpf = ''): array {
    $conditions = ["u.guardian_user_id = ?"];
    $params = [$guardianId];

    $cleanEmail = strtolower(trim($guardianEmail));
    if ($cleanEmail !== '') {
        $conditions[] = "LOWER(TRIM(u.guardianEmail)) = ?";
        $params[] = $cleanEmail;
    }

    $cpfDigits = preg_replace('/\D/', '', $guardianCpf);
    if (strlen($cpfDigits) === 11) {
        $conditions[] = "REPLACE(REPLACE(REPLACE(COALESCE(u.guardianCPF, ''), '.', ''), '-', ''), ' ', '') = ?";
        $params[] = $cpfDigits;
    }

    $sql = "SELECT u.id, u.firstName, u.lastName, u.email, u.birthDate, u.age, u.profilePicture,
                   u.guardianName, u.guardianCPF, u.guardianEmail, u.guardianPhone, u.guardian_user_id
            FROM users u
            WHERE u.role = 'student' AND u.id <> ? AND (" . implode(' OR ', $conditions) . ")
            ORDER BY u.firstName ASC, u.lastName ASC";
    array_unshift($params, $guardianId);

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Vincula filhos existentes ao responsável recém-criado/logado.
 */
function linkChildrenToGuardian(PDO $pdo, int $guardianId, string $guardianEmail = '', string $guardianCpf = ''): int {
    $conditions = [];
    $params = [$guardianId, $guardianId];

    $cleanEmail = strtolower(trim($guardianEmail));
    if ($cleanEmail !== '') {
        $conditions[] = "LOWER(TRIM(guardianEmail)) = ?";
        $params[] = $cleanEmail;
    }

    $cpfDigits = preg_replace('/\D/', '', $guardianCpf);
    if (strlen($cpfDigits) === 11) {
        $conditions[] = "REPLACE(REPLACE(REPLACE(COALESCE(guardianCPF, ''), '.', ''), '-', ''), ' ', '') = ?";
        $params[] = $cpfDigits;
    }

    if (empty($conditions)) {
        return 0;
    }

    $sql = "UPDATE users
            SET guardian_user_id = ?
            WHERE role = 'student' AND id <> ? AND (guardian_user_id IS NULL OR guardian_user_id = 0)
              AND (" . implode(' OR ', $conditions) . ")";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * Se um e-mail ainda não tem conta própria em users.email, verifica se existe em users.guardianEmail.
 * Se existir, cria a conta de responsável sem senha definida, vincula os filhos, gera reset_token
 * e dispara o e-mail de definição de senha via PHPMailer.
 */
function provisionAndSendGuardianReset(PDO $pdo, string $email, string $baseLibPath = __DIR__ . '/../libs/phpmailer'): array {
    $cleanEmail = trim($email);
    if ($cleanEmail === '') {
        return ['found' => false, 'sent' => false];
    }

    $stFind = $pdo->prepare("
        SELECT id, guardianName, guardianCPF, guardianEmail, guardianPhone
        FROM users
        WHERE role = 'student' AND LOWER(TRIM(guardianEmail)) = LOWER(?)
        ORDER BY id DESC
        LIMIT 1
    ");
    $stFind->execute([$cleanEmail]);
    $child = $stFind->fetch(PDO::FETCH_ASSOC);
    if (!$child) {
        return ['found' => false, 'sent' => false];
    }

    $fullName = trim((string)($child['guardianName'] ?? 'Responsável'));
    if ($fullName === '') $fullName = 'Responsável';
    $parts = preg_split('/\s+/', $fullName, 2);
    $firstName = $parts[0] ?: 'Responsável';
    $lastName  = $parts[1] ?? '';

    $gCpf = !empty($child['guardianCPF']) ? trim($child['guardianCPF']) : null;
    $gPhone = !empty($child['guardianPhone']) ? trim($child['guardianPhone']) : null;
    $token = bin2hex(random_bytes(32));
    $expires = date('Y-m-d H:i:s', strtotime('+2 hours'));
    $avatarPic = function_exists('generateDicebearAvatar') ? generateDicebearAvatar($fullName) : null;

    $ins = $pdo->prepare("
        INSERT INTO users (firstName, lastName, email, phone, cpf, password_hash, reset_token, reset_token_expires_at, role, age, profilePicture, created_at)
        VALUES (?, ?, ?, ?, ?, '', ?, ?, 'guardian', 30, ?, NOW())
    ");
    $ins->execute([$firstName, $lastName, $cleanEmail, $gPhone, $gCpf, $token, $expires, $avatarPic]);
    $guardianId = (int)$pdo->lastInsertId();

    linkChildrenToGuardian($pdo, $guardianId, $cleanEmail, (string)$gCpf);

    $sent = false;
    $errMsg = '';
    try {
        $settings = $pdo->query("SELECT * FROM system_settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        if (!empty($settings['smtpServer']) && !empty($settings['smtpUser']) && file_exists($baseLibPath . '/PHPMailer.php')) {
            require_once $baseLibPath . '/Exception.php';
            require_once $baseLibPath . '/PHPMailer.php';
            require_once $baseLibPath . '/SMTP.php';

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

            $mail->setFrom($settings['smtpUser'], 'Portal do Responsável - SGE');
            $mail->addAddress($cleanEmail, $fullName);

            $siteUrl = rtrim((string)($settings['site_url'] ?? ''), '/');
            $link = ($siteUrl !== '' ? $siteUrl : '') . "/redefinir_senha.php?token=" . $token;

            $mail->isHTML(true);
            $mail->Subject = 'Defina sua senha - Portal do Responsável';
            $mail->Body    = "Olá <strong>" . htmlspecialchars($firstName) . "</strong>,<br><br>"
                           . "Identificamos seu cadastro como responsável financeiro no sistema.<br>"
                           . "Clique no link abaixo para definir sua senha e acompanhar seus filhos, mensalidades e matrículas:<br><br>"
                           . "<a href='{$link}'>{$link}</a><br><br>"
                           . "Este link expira em 2 horas.";
            $mail->AltBody = "Defina sua senha acessando: " . $link;
            $mail->send();
            $sent = true;
        }
    } catch (\Throwable $e) {
        $errMsg = $e->getMessage();
    }

    return ['found' => true, 'sent' => $sent, 'guardian_id' => $guardianId, 'error' => $errMsg];
}
