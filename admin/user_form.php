<?php
// admin/user_form.php
include '../includes/admin_header.php';

// Garante que apenas admins/superadmins acessem
checkRole(['admin', 'superadmin']);

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$action = $id ? "Editar Usuário" : "Novo Usuário";
$pageTitle = $action;

$firstName = '';
$lastName = '';
$email = '';
$role = 'student'; // Padrão
$role_title = '';
$phone = '';
$cpf = '';
$msg = '';

// Se for edição, busca dados
if ($id) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $user = $stmt->fetch();
    if (!$user) {
        echo "<div class='content-wrapper'>Usuário não encontrado.</div>";
        include '../includes/admin_footer.php';
        exit;
    }
    $firstName = $user['firstName'];
    $lastName = $user['lastName'];
    $email = $user['email'];
    $role = $user['role'];
    $role_title = $user['role_title'] ?? '';
    $phone = $user['phone'];
    $cpf = $user['cpf'];
}

// Processar Post
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $firstName = cleanInput($_POST['firstName']);
    $lastName = cleanInput($_POST['lastName']);
    $email = cleanInput($_POST['email']);
    $role = cleanInput($_POST['role']);
    $role_title = cleanInput($_POST['role_title'] ?? '');
    $phone = cleanInput($_POST['phone']);
    $cpf = cleanInput($_POST['cpf']);
    $password = $_POST['password']; 

    // 2. Gera Imagem (DiceBear) - Lógica adicionada conforme solicitado
    $seed = urlencode($firstName . ' ' . $lastName);
    $urlAvatar = "https://api.dicebear.com/9.x/adventurer/svg?seed=" . $seed;
    $svgData = @file_get_contents($urlAvatar);
    $base64Image = null;
    
    if ($svgData !== false) {
        $base64Image = 'data:image/svg+xml;base64,' . base64_encode($svgData);
    }

    if (empty($firstName) || empty($email)) {
        $msg = '<div style="color:red">Nome e Email são obrigatórios.</div>';
    } else {
        try {
            if ($id) {
                // UPDATE
                // Nota: Não atualizamos a imagem aqui para não sobrescrever uma foto personalizada que o usuário já tenha.
                $sql = "UPDATE users SET firstName = :fn, lastName = :ln, email = :em, role = :rl, role_title = :rt, phone = :ph, cpf = :cpf WHERE id = :id";
                $params = [
                    ':fn' => $firstName, ':ln' => $lastName, ':em' => $email, 
                    ':rl' => $role, ':rt' => $role_title, ':ph' => $phone, ':cpf' => $cpf, ':id' => $id
                ];
                
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);

                // Se digitou senha nova, atualiza
                if (!empty($password)) {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmtPass = $pdo->prepare("UPDATE users SET password_hash = :pass WHERE id = :id");
                    $stmtPass->execute([':pass' => $hash, ':id' => $id]);
                }

                $msg = '<div style="color:green; margin-bottom:15px; padding: 10px; background: #dff0d8; border-radius: 4px;">Usuário atualizado com sucesso!</div>';

            } else {
                // INSERT (Novo)
                if (empty($password)) {
                    $msg = '<div style="color:red">Senha é obrigatória para novos usuários.</div>';
                } else {
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    
                    // Adicionado campo 'profilePicture' na query
                    $sql = "INSERT INTO users (firstName, lastName, email, password_hash, role, role_title, phone, cpf, profilePicture, created_at) 
                            VALUES (:fn, :ln, :em, :pass, :rl, :rt, :ph, :cpf, :pic, NOW())";
                    
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute([
                        ':fn' => $firstName, 
                        ':ln' => $lastName, 
                        ':em' => $email, 
                        ':pass' => $hash, 
                        ':rl' => $role,
                        ':rt' => $role_title,
                        ':ph' => $phone, 
                        ':cpf' => $cpf,
                        ':pic' => $base64Image // Salva na coluna profilePicture
                    ]);
                    
                    $msg = '<div style="color:green; margin-bottom:15px; padding: 10px; background: #dff0d8; border-radius: 4px;">Usuário criado com sucesso! <a href="users.php">Voltar para lista</a></div>';
                    $id = $pdo->lastInsertId(); 
                }
            }

            // Se o perfil salvo for Responsável, sincroniza os alunos vinculados selecionados
            if (!empty($id) && $role === 'guardian' && isset($_POST['guardian_links_submitted'])) {
                $selectedKids = array_values(array_unique(array_filter(
                    array_map('intval', $_POST['linked_student_ids'] ?? []),
                    fn($sid) => $sid > 0 && $sid !== (int)$id
                )));

                if (empty($selectedKids)) {
                    $pdo->prepare("UPDATE users SET guardian_user_id = NULL WHERE role = 'student' AND guardian_user_id = ?")
                        ->execute([(int)$id]);
                } else {
                    $ph = implode(',', array_fill(0, count($selectedKids), '?'));
                    $pdo->prepare("UPDATE users SET guardian_user_id = NULL WHERE role = 'student' AND guardian_user_id = ? AND id NOT IN ($ph)")
                        ->execute(array_merge([(int)$id], $selectedKids));

                    $gFullName = trim($firstName . ' ' . $lastName);
                    $updKid = $pdo->prepare("
                        UPDATE users
                        SET guardian_user_id = ?,
                            guardianName = COALESCE(NULLIF(guardianName, ''), ?),
                            guardianEmail = COALESCE(NULLIF(guardianEmail, ''), ?),
                            guardianCPF = COALESCE(NULLIF(guardianCPF, ''), ?),
                            guardianPhone = COALESCE(NULLIF(guardianPhone, ''), ?)
                        WHERE id = ? AND role = 'student'
                          AND (guardian_user_id IS NULL OR guardian_user_id = 0 OR guardian_user_id = ?)
                          AND ((birthDate IS NOT NULL AND birthDate <> '0000-00-00' AND TIMESTAMPDIFF(YEAR, birthDate, CURDATE()) < 18) OR ((birthDate IS NULL OR birthDate = '0000-00-00') AND age IS NOT NULL AND age < 18))
                    ");
                    foreach ($selectedKids as $sid) {
                        $updKid->execute([(int)$id, $gFullName, $email, $cpf, $phone, $sid, (int)$id]);
                    }
                }
            }
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) { 
                $msg = '<div style="color:red">Este e-mail já está cadastrado.</div>';
            } else {
                $msg = '<div style="color:red">Erro: ' . $e->getMessage() . '</div>';
            }
        }
    }
}
?>

<div class="card-box">
    <?php echo $msg; ?>
    
    <form method="POST" action="">
        <div style="display: flex; gap: 20px;">
            <div class="form-group" style="flex: 1;">
                <label>Nome *</label>
                <input type="text" name="firstName" class="form-control" value="<?php echo htmlspecialchars($firstName); ?>" required>
            </div>
            <div class="form-group" style="flex: 1;">
                <label>Sobrenome</label>
                <input type="text" name="lastName" class="form-control" value="<?php echo htmlspecialchars($lastName); ?>">
            </div>
        </div>

        <div style="display: flex; gap: 20px;">
            <div class="form-group" style="flex: 2;">
                <label>E-mail *</label>
                <input type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($email); ?>" required>
            </div>
            <div class="form-group" style="flex: 1;">
                <label>Perfil de Acesso</label>
                <select name="role" class="form-control" id="roleSelect">
                    <option value="student" <?php echo $role == 'student' ? 'selected' : ''; ?>>Aluno</option>
                    <option value="guardian" <?php echo $role == 'guardian' ? 'selected' : ''; ?>>Responsável</option>
                    <option value="teacher" <?php echo $role == 'teacher' ? 'selected' : ''; ?>>Professor</option>
                    <option value="admin" <?php echo $role == 'admin' ? 'selected' : ''; ?>>Administrador</option>
                    <option value="contador" <?php echo $role == 'contador' ? 'selected' : ''; ?>>Contador (Fechamento)</option>
                    <option value="superadmin" <?php echo $role == 'superadmin' ? 'selected' : ''; ?>>Super Administrador</option>
                </select>
            </div>
        </div>

        <div style="display: flex; gap: 20px;" id="roleTitleRow">
            <div class="form-group" style="flex: 1;">
                <label>Cargo / Título Institucional</label>
                <input type="text" name="role_title" class="form-control" value="<?php echo htmlspecialchars($role_title); ?>" placeholder="Ex: Professor de Dança, Diretor, etc.">
                <small style="color:#777;">* Será impresso na carteirinha da equipe. Deixe vazio para usar o padrão.</small>
            </div>
        </div>

        <?php
            $allStudents = $pdo->prepare("
                SELECT id, firstName, lastName, email, age, birthDate, guardian_user_id, guardianEmail, guardianCPF
                FROM users
                WHERE role = 'student'
                  AND id <> ?
                  AND ((birthDate IS NOT NULL AND birthDate <> '0000-00-00' AND TIMESTAMPDIFF(YEAR, birthDate, CURDATE()) < 18)
                       OR ((birthDate IS NULL OR birthDate = '0000-00-00') AND age IS NOT NULL AND age < 18))
                  AND (guardian_user_id IS NULL OR guardian_user_id = 0 OR guardian_user_id = ?)
                ORDER BY firstName ASC, lastName ASC
            ");
            $allStudents->execute([(int)$id, (int)$id]);
            $studentList = $allStudents->fetchAll(PDO::FETCH_ASSOC);

            $cpfDigitsG = preg_replace('/\D/', '', (string)$cpf);
            $emailLowerG = strtolower(trim((string)$email));
            $linkedStudentIds = [];
            foreach ($studentList as $stRow) {
                $isLinked = (!empty($id) && (int)$stRow['guardian_user_id'] === (int)$id)
                    || ($emailLowerG !== '' && strtolower(trim((string)$stRow['guardianEmail'])) === $emailLowerG)
                    || (strlen($cpfDigitsG) === 11 && preg_replace('/\D/', '', (string)$stRow['guardianCPF']) === $cpfDigitsG);
                if ($isLinked) {
                    $linkedStudentIds[(int)$stRow['id']] = true;
                }
            }
        ?>
        <div id="guardianStudentsSection" style="display:<?php echo $role === 'guardian' ? 'block' : 'none'; ?>; background:#f0fdfa; border:1px solid #99f6e4; border-radius:8px; padding:14px 16px; margin-bottom:18px;">
            <input type="hidden" name="guardian_links_submitted" value="1">
            <strong style="color:#0f766e; display:block; margin-bottom:6px;"><i class="fas fa-user-friends"></i> Vincular Alunos ao Responsável</strong>
            <small style="color:#475569; display:block; margin-bottom:10px;">Selecione abaixo os alunos já cadastrados que ficarão vinculados a este responsável.</small>
            <input type="text" id="guardianStudentFilter" class="form-control" placeholder="Buscar aluno por nome ou e-mail..." style="margin-bottom:10px; font-size:0.86rem;" oninput="filterGuardianStudents(this.value)">
            <div id="guardianStudentsChecklist" style="max-height:220px; overflow-y:auto; background:#fff; border:1px solid #cbd5e1; border-radius:6px; padding:8px; display:flex; flex-direction:column; gap:6px;">
                <?php if (!empty($studentList)): ?>
                    <?php foreach ($studentList as $stRow):
                        $sid = (int)$stRow['id'];
                        $sName = trim($stRow['firstName'] . ' ' . ($stRow['lastName'] ?? ''));
                        $sEmail = (string)($stRow['email'] ?? '');
                        $checked = isset($linkedStudentIds[$sid]);
                    ?>
                        <label class="guardian-student-item" data-search="<?php echo htmlspecialchars(mb_strtolower($sName . ' ' . $sEmail)); ?>" style="display:flex; align-items:center; justify-content:space-between; gap:8px; padding:6px 8px; border-radius:6px; cursor:pointer; background:<?php echo $checked ? '#ecfdf5' : '#f8fafc'; ?>; border:1px solid <?php echo $checked ? '#6ee7b7' : '#e2e8f0'; ?>; margin:0;">
                            <span style="display:flex; align-items:center; gap:8px; font-size:0.86rem; color:#0f172a;">
                                <input type="checkbox" name="linked_student_ids[]" value="<?php echo $sid; ?>" <?php echo $checked ? 'checked' : ''; ?>>
                                <strong><?php echo htmlspecialchars($sName); ?></strong>
                                <span style="color:#64748b; font-size:0.78rem;"><?php echo htmlspecialchars($sEmail); ?></span>
                            </span>
                            <?php if ($checked): ?>
                                <a href="user_form.php?id=<?php echo $sid; ?>" target="_blank" style="font-size:0.75rem; color:#0f766e; text-decoration:none;" title="Abrir cadastro do aluno"><i class="fas fa-external-link-alt"></i></a>
                            <?php endif; ?>
                        </label>
                    <?php endforeach; ?>
                <?php else: ?>
                    <span style="color:#64748b; font-size:0.85rem;">Nenhum aluno cadastrado encontrado.</span>
                <?php endif; ?>
            </div>
        </div>
        
        <script>
            function toggleRoleTitle() {
                var role = document.getElementById('roleSelect').value;
                document.getElementById('roleTitleRow').style.display = (role === 'student') ? 'none' : 'flex';
                var gSec = document.getElementById('guardianStudentsSection');
                if (gSec) gSec.style.display = (role === 'guardian') ? 'block' : 'none';
            }
            function filterGuardianStudents(term) {
                var q = (term || '').toLowerCase().trim();
                document.querySelectorAll('#guardianStudentsChecklist .guardian-student-item').forEach(function(el) {
                    var txt = el.getAttribute('data-search') || '';
                    el.style.display = (q === '' || txt.indexOf(q) !== -1) ? 'flex' : 'none';
                });
            }
            document.getElementById('roleSelect').addEventListener('change', toggleRoleTitle);
            toggleRoleTitle(); // run on load
        </script>

        <div style="display: flex; gap: 20px;">
            <div class="form-group" style="flex: 1;">
                <label>CPF</label>
                <input type="text" name="cpf" class="form-control" value="<?php echo htmlspecialchars($cpf); ?>">
            </div>
            <div class="form-group" style="flex: 1;">
                <label>Telefone</label>
                <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($phone); ?>">
            </div>
        </div>

        <div class="form-group" style="background: #f9f9f9; padding: 15px; border-radius: 4px; border: 1px solid #eee;">
            <label>Senha <?php echo $id ? '(Deixe em branco para manter a atual)' : '*'; ?></label>
            <input type="password" name="password" class="form-control" autocomplete="new-password" placeholder="Digite apenas se quiser alterar ou criar">
        </div>

        <div style="margin-top: 20px;">
            <button type="submit" class="btn-save"><i class="fas fa-save"></i> Salvar Usuário</button>
            <a href="users.php" style="margin-left: 15px; color: #666; text-decoration: none;">Cancelar</a>
        </div>
    </form>
</div>

<?php include '../includes/admin_footer.php'; ?>