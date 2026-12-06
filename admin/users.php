<?php
// admin/users.php
$pageTitle = "Gestão de Usuários";
include '../includes/admin_header.php';

// --- 1. FILTROS ---
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$roleFilter = isset($_GET['role']) ? trim($_GET['role']) : 'ALL';
$courseFilter = isset($_GET['courseId']) ? (int)$_GET['courseId'] : 0;

// Contagens rápidas por perfil (para os cards/abas visuais)
$roleCounts = [
    'ALL' => 0,
    'student' => 0,
    'guardian' => 0,
    'teacher' => 0,
    'admin_group' => 0,
    'unassigned' => 0
];
try {
    $stmtStats = $pdo->query("SELECT role, COUNT(*) as qty FROM users GROUP BY role");
    foreach ($stmtStats->fetchAll(PDO::FETCH_ASSOC) as $st) {
        $q = (int)$st['qty'];
        $roleCounts['ALL'] += $q;
        if ($st['role'] === 'student') $roleCounts['student'] += $q;
        elseif ($st['role'] === 'guardian') $roleCounts['guardian'] += $q;
        elseif ($st['role'] === 'teacher') $roleCounts['teacher'] += $q;
        elseif (in_array($st['role'], ['admin', 'superadmin', 'contador'])) $roleCounts['admin_group'] += $q;
        else $roleCounts['unassigned'] += $q;
    }
} catch (Exception $e) {}

// Cursos para o filtro
$coursesList = $pdo->query("SELECT id, name FROM courses ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Monta WHERE com Prepared Statements
$whereParts = ["1=1"];
$params = [];

if ($search !== '') {
    $whereParts[] = "(CONCAT(u.firstName, ' ', COALESCE(u.lastName, '')) LIKE :q OR u.email LIKE :q OR u.cpf LIKE :q OR u.phone LIKE :q)";
    $params[':q'] = '%' . $search . '%';
}

if ($roleFilter === 'student') {
    $whereParts[] = "u.role = 'student'";
} elseif ($roleFilter === 'guardian') {
    $whereParts[] = "u.role = 'guardian'";
} elseif ($roleFilter === 'teacher') {
    $whereParts[] = "u.role = 'teacher'";
} elseif ($roleFilter === 'admin_group') {
    $whereParts[] = "u.role IN ('admin', 'superadmin', 'contador')";
} elseif ($roleFilter === 'unassigned') {
    $whereParts[] = "u.role NOT IN ('student', 'guardian', 'teacher', 'admin', 'superadmin', 'contador')";
}

if ($courseFilter > 0) {
    $whereParts[] = "(EXISTS (SELECT 1 FROM enrollments e WHERE e.studentId = u.id AND e.courseId = :cid AND e.status = 'Aprovada') OR EXISTS (SELECT 1 FROM course_teachers ct WHERE ct.teacherId = u.id AND ct.courseId = :cid))";
    $params[':cid'] = $courseFilter;
}

$whereSql = "WHERE " . implode(" AND ", $whereParts);

// Paginação
$limit = 20;
$page = isset($_GET['p']) ? max(1, (int)$_GET['p']) : 1;
$start = ($page - 1) * $limit;

try {
    $stmtCount = $pdo->prepare("SELECT COUNT(*) FROM users u $whereSql");
    $stmtCount->execute($params);
    $total = (int)$stmtCount->fetchColumn();
    $pages = max(1, (int)ceil($total / $limit));
    if ($page > $pages) {
        $page = $pages;
        $start = ($page - 1) * $limit;
    }

    $sql = "SELECT u.id, u.firstName, u.lastName, u.email, u.phone, u.cpf, u.role, u.profilePicture, u.created_at,
                   (SELECT COUNT(*) FROM enrollments e WHERE e.studentId = u.id AND e.status = 'Aprovada') as active_courses
            FROM users u
            $whereSql
            ORDER BY u.id DESC
            LIMIT :start, :lim";
    $stmt = $pdo->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':start', $start, PDO::PARAM_INT);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $activeCoursesByUser = [];
    $inactiveEnrollmentsByUser = [];
    $childrenByGuardian = [];
    if (!empty($users)) {
        $uIds = array_map(fn($r) => (int)$r['id'], $users);
        $phU = implode(',', array_fill(0, count($uIds), '?'));
        $stEnr = $pdo->prepare("SELECT e.studentId, e.status, e.end_reason, e.ended_at, c.name FROM enrollments e JOIN courses c ON c.id = e.courseId WHERE e.studentId IN ($phU) ORDER BY e.enrollmentDate DESC, c.name ASC");
        $stEnr->execute($uIds);
        foreach ($stEnr->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $sid = (int)$er['studentId'];
            if ($er['status'] === 'Aprovada') {
                $activeCoursesByUser[$sid][] = $er['name'];
            } else {
                $inactiveEnrollmentsByUser[$sid][] = $er;
            }
        }

        // Busca filhos vinculados aos responsáveis listados
        $guardianRows = array_filter($users, fn($r) => $r['role'] === 'guardian');
        if (!empty($guardianRows)) {
            $gIds = array_map(fn($r) => (int)$r['id'], $guardianRows);
            $gEmails = array_values(array_unique(array_filter(array_map(fn($r) => strtolower(trim((string)$r['email'])), $guardianRows))));
            $conds = ["guardian_user_id IN (" . implode(',', array_fill(0, count($gIds), '?')) . ")"];
            $gParams = $gIds;
            if (!empty($gEmails)) {
                $conds[] = "LOWER(guardianEmail) IN (" . implode(',', array_fill(0, count($gEmails), '?')) . ")";
                $gParams = array_merge($gParams, $gEmails);
            }
            $stCh = $pdo->prepare("SELECT id, firstName, lastName, guardian_user_id, LOWER(COALESCE(guardianEmail,'')) AS g_email FROM users WHERE role = 'student' AND (" . implode(' OR ', $conds) . ") ORDER BY firstName ASC");
            $stCh->execute($gParams);
            $allChildren = $stCh->fetchAll(PDO::FETCH_ASSOC);
            foreach ($guardianRows as $gr) {
                $gid = (int)$gr['id'];
                $gEmail = strtolower(trim((string)$gr['email']));
                foreach ($allChildren as $ch) {
                    if ((int)$ch['guardian_user_id'] === $gid || ($gEmail !== '' && $ch['g_email'] === $gEmail)) {
                        $childrenByGuardian[$gid][(int)$ch['id']] = trim($ch['firstName'] . ' ' . ($ch['lastName'] ?? ''));
                    }
                }
            }
        }
    }
} catch (PDOException $e) {
    echo "<div class='content-wrapper'><div class='alert alert-danger'>Erro ao buscar usuários: " . htmlspecialchars($e->getMessage()) . "</div></div>";
    include '../includes/admin_footer.php';
    exit;
}

function buildUsersQueryUrl($overrides = []) {
    $base = [
        'search' => $_GET['search'] ?? '',
        'role' => $_GET['role'] ?? 'ALL',
        'courseId' => $_GET['courseId'] ?? 0,
        'p' => $_GET['p'] ?? 1
    ];
    $merged = array_merge($base, $overrides);
    return 'users.php?' . http_build_query($merged);
}
?>

<style>
    .role-pills-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 18px; }
    .role-pill-card {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px;
        text-decoration: none; color: #1e293b; display: flex; align-items: center; justify-content: space-between;
        transition: all 0.15s ease; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
    }
    .role-pill-card:hover { transform: translateY(-2px); border-color: #94a3b8; }
    .role-pill-card.active { border-color: #2563eb; background: #eff6ff; box-shadow: 0 2px 8px rgba(37, 99, 235, 0.12); }
    .role-pill-card .rp-label { font-size: 0.78rem; font-weight: 700; text-transform: uppercase; color: #64748b; letter-spacing: 0.03em; }
    .role-pill-card.active .rp-label { color: #1d4ed8; }
    .role-pill-card .rp-count { font-size: 1.35rem; font-weight: 700; color: #0f172a; font-variant-numeric: tabular-nums; margin-top: 2px; }
    .role-pill-card .rp-icon { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 1rem; }

    .users-filter-bar {
        background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px;
        margin-bottom: 18px; display: flex; flex-wrap: wrap; gap: 12px; align-items: center;
    }
    .user-cell { display: flex; align-items: center; gap: 12px; }
    .user-avatar-sm {
        width: 38px; height: 38px; border-radius: 50%; object-fit: cover; flex-shrink: 0;
        background: #e2e8f0; color: #475569; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 0.85rem;
    }
    .badge-courses-cnt {
        background: #f1f5f9; color: #334155; padding: 3px 8px; border-radius: 999px; font-size: 0.76rem; font-weight: 600; font-variant-numeric: tabular-nums;
    }
    .badge-guardian { background: #ccfbf1; color: #0f766e; }
</style>

<div class="content-wrapper">
    <div class="page-header" style="margin-bottom: 18px;">
        <div class="page-title-group">
            <h3 style="margin:0;">Usuários Cadastrados</h3>
            <span class="badge-count" style="font-variant-numeric: tabular-nums;"><?php echo $total; ?></span>
        </div>
        <a href="user_form.php" class="btn-save btn-primary" style="text-decoration:none;">
            <i class="fas fa-plus" style="margin-right: 6px;"></i> Novo Usuário
        </a>
    </div>

    <!-- Cards de Filtro Rápido por Perfil -->
    <div class="role-pills-grid">
        <a href="<?php echo buildUsersQueryUrl(['role' => 'ALL', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'ALL') ? 'active' : ''; ?>">
            <div>
                <div class="rp-label">Todos</div>
                <div class="rp-count"><?php echo $roleCounts['ALL']; ?></div>
            </div>
            <div class="rp-icon" style="background:#f1f5f9; color:#334155;"><i class="fas fa-users"></i></div>
        </a>
        <a href="<?php echo buildUsersQueryUrl(['role' => 'student', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'student') ? 'active' : ''; ?>">
            <div>
                <div class="rp-label">Alunos</div>
                <div class="rp-count"><?php echo $roleCounts['student']; ?></div>
            </div>
            <div class="rp-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-user-graduate"></i></div>
        </a>
        <a href="<?php echo buildUsersQueryUrl(['role' => 'guardian', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'guardian') ? 'active' : ''; ?>">
            <div>
                <div class="rp-label">Responsáveis</div>
                <div class="rp-count"><?php echo $roleCounts['guardian']; ?></div>
            </div>
            <div class="rp-icon" style="background:#ccfbf1; color:#0f766e;"><i class="fas fa-user-friends"></i></div>
        </a>
        <a href="<?php echo buildUsersQueryUrl(['role' => 'teacher', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'teacher') ? 'active' : ''; ?>">
            <div>
                <div class="rp-label">Professores</div>
                <div class="rp-count"><?php echo $roleCounts['teacher']; ?></div>
            </div>
            <div class="rp-icon" style="background:#f3e8ff; color:#7e22ce;"><i class="fas fa-chalkboard-teacher"></i></div>
        </a>
        <a href="<?php echo buildUsersQueryUrl(['role' => 'admin_group', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'admin_group') ? 'active' : ''; ?>">
            <div>
                <div class="rp-label">Admins</div>
                <div class="rp-count"><?php echo $roleCounts['admin_group']; ?></div>
            </div>
            <div class="rp-icon" style="background:#dbeafe; color:#1d4ed8;"><i class="fas fa-user-shield"></i></div>
        </a>
        <?php if ($roleCounts['unassigned'] > 0 || $roleFilter === 'unassigned'): ?>
        <a href="<?php echo buildUsersQueryUrl(['role' => 'unassigned', 'p' => 1]); ?>" class="role-pill-card <?php echo ($roleFilter === 'unassigned') ? 'active' : ''; ?>" style="border-left: 4px solid #f59e0b;">
            <div>
                <div class="rp-label">Sem Perfil</div>
                <div class="rp-count" style="color:#b45309;"><?php echo $roleCounts['unassigned']; ?></div>
            </div>
            <div class="rp-icon" style="background:#fef3c7; color:#b45309;"><i class="fas fa-user-clock"></i></div>
        </a>
        <?php endif; ?>
    </div>

    <!-- Barra de Busca e Filtro por Turma -->
    <form method="GET" action="users.php" class="users-filter-bar">
        <input type="hidden" name="role" value="<?php echo htmlspecialchars($roleFilter); ?>">
        <div style="flex: 2; min-width: 220px; position: relative;">
            <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#94a3b8;"></i>
            <input type="text" name="search" class="form-control" placeholder="Buscar por nome, e-mail, CPF ou telefone..." value="<?php echo htmlspecialchars($search); ?>" style="padding-left: 36px; width: 100%; box-sizing: border-box;">
        </div>
        <div style="flex: 1; min-width: 200px;">
            <select name="courseId" class="form-control" onchange="this.form.submit()" style="width: 100%;">
                <option value="0">Todas as Turmas / Cursos</option>
                <?php foreach ($coursesList as $c): ?>
                    <option value="<?php echo $c['id']; ?>" <?php echo ($courseFilter === (int)$c['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($c['name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn-save btn-primary" style="padding: 9px 18px;">Filtrar</button>
        <?php if ($search !== '' || $roleFilter !== 'ALL' || $courseFilter > 0): ?>
            <a href="users.php" class="btn-save" style="background:#f1f5f9; color:#475569; text-decoration:none; padding: 9px 14px;">
                <i class="fas fa-times"></i> Limpar
            </a>
        <?php endif; ?>
    </form>

    <!-- Tabela de Usuários -->
    <div class="card-box" style="padding:0; overflow:hidden;">
        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th width="65">ID</th>
                        <th>Usuário</th>
                        <th>Contato / CPF</th>
                        <th>Perfil</th>
                        <th>Turmas / Vínculos</th>
                        <th style="text-align:right;">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($users as $u):
                        $fullName = trim($u['firstName'] . ' ' . ($u['lastName'] ?? ''));
                        $initials = mb_strtoupper(mb_substr($u['firstName'], 0, 1) . mb_substr($u['lastName'] ?? '', 0, 1));
                        $roleClass = 'badge-default';
                        $label = 'Sem Perfil';
                        switch ($u['role']) {
                            case 'student': $roleClass = 'badge-student'; $label = 'Aluno'; break;
                            case 'guardian': $roleClass = 'badge-guardian'; $label = 'Responsável'; break;
                            case 'teacher': $roleClass = 'badge-teacher'; $label = 'Professor'; break;
                            case 'admin': $roleClass = 'badge-admin'; $label = 'Admin'; break;
                            case 'contador': $roleClass = 'badge-teacher'; $label = 'Contador'; break;
                            case 'superadmin': $roleClass = 'badge-super'; $label = 'Super Admin'; break;
                        }
                    ?>
                    <tr>
                        <td class="text-muted">#<?php echo $u['id']; ?></td>
                        <td>
                            <div class="user-cell">
                                <?php if (!empty($u['profilePicture'])): ?>
                                    <img src="<?php echo htmlspecialchars($u['profilePicture']); ?>" class="user-avatar-sm" alt="">
                                <?php else: ?>
                                    <div class="user-avatar-sm"><?php echo htmlspecialchars($initials ?: 'U'); ?></div>
                                <?php endif; ?>
                                <div>
                                    <strong><?php echo htmlspecialchars($fullName); ?></strong>
                                    <div style="font-size:0.82rem; color:#64748b;"><?php echo htmlspecialchars($u['email']); ?></div>
                                </div>
                            </div>
                        </td>
                        <td style="font-size:0.84rem; color:#475569;">
                            <?php if (!empty($u['phone'])): ?>
                                <div><i class="fas fa-phone" style="width:14px; color:#94a3b8;"></i> <?php echo htmlspecialchars($u['phone']); ?></div>
                            <?php endif; ?>
                            <?php if (!empty($u['cpf'])): ?>
                                <div><i class="fas fa-id-card" style="width:14px; color:#94a3b8;"></i> <?php echo htmlspecialchars($u['cpf']); ?></div>
                            <?php endif; ?>
                            <?php if (empty($u['phone']) && empty($u['cpf'])): ?>
                                <span style="color:#cbd5e1;">-</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="role-badge <?php echo $roleClass; ?>"><?php echo $label; ?></span></td>
                        <td>
                            <?php
                                $uCourses = $activeCoursesByUser[(int)$u['id']] ?? [];
                                $uChildren = $childrenByGuardian[(int)$u['id']] ?? [];
                            ?>
                            <?php if ($u['role'] === 'guardian'): ?>
                                <?php if (!empty($uChildren)): ?>
                                    <div style="display:flex; flex-wrap:wrap; gap:4px; max-width:260px;">
                                        <?php foreach ($uChildren as $chId => $chName): ?>
                                            <a href="user_form.php?id=<?php echo (int)$chId; ?>" class="badge-courses-cnt" style="font-size:0.74rem; padding:2px 8px; background:#ccfbf1; color:#0f766e; text-decoration:none;" title="Ver aluno vinculado">
                                                <i class="fas fa-child" style="margin-right:3px;"></i><?php echo htmlspecialchars($chName); ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <span style="color:#94a3b8; font-size:0.78rem;">Sem filhos vinculados</span>
                                <?php endif; ?>
                            <?php elseif (!empty($uCourses)): ?>
                                <div style="display:flex; flex-wrap:wrap; gap:4px; max-width:250px;">
                                    <?php foreach ($uCourses as $cName): ?>
                                        <span class="badge-courses-cnt" style="font-size:0.74rem; padding:2px 8px;"><?php echo htmlspecialchars($cName); ?></span>
                                    <?php endforeach; ?>
                                </div>
                            <?php elseif ($u['role'] === 'student'): ?>
                                <?php $inact = $inactiveEnrollmentsByUser[(int)$u['id']] ?? []; ?>
                                <?php if (!empty($inact)): ?>
                                    <div style="display:flex; flex-direction:column; gap:3px; max-width:260px;">
                                        <?php foreach (array_slice($inact, 0, 2) as $ie):
                                            $st = $ie['status'];
                                            $bg = '#f1f5f9'; $fg = '#475569'; $txt = $st;
                                            if ($st === 'Cancelada') {
                                                $bg = '#fee2e2'; $fg = '#b91c1c';
                                                $reasonMap = ['cancelamento' => 'Cancelamento', 'transferencia' => 'Transferência', 'conclusao' => 'Conclusão'];
                                                $txt = 'Cancelada' . (!empty($ie['end_reason']) && isset($reasonMap[$ie['end_reason']]) ? ' (' . $reasonMap[$ie['end_reason']] . ')' : '');
                                            } elseif ($st === 'Pendente') {
                                                $bg = '#fef3c7'; $fg = '#b45309'; $txt = 'Matrícula pendente';
                                            } elseif ($st === 'Concluida') {
                                                $bg = '#e0f2fe'; $fg = '#0369a1'; $txt = 'Concluída';
                                            }
                                        ?>
                                            <span class="badge-courses-cnt" style="font-size:0.73rem; padding:2px 8px; background:<?php echo $bg; ?>; color:<?php echo $fg; ?>;" title="<?php echo !empty($ie['ended_at']) ? 'Em ' . date('d/m/Y', strtotime($ie['ended_at'])) : ''; ?>">
                                                <?php echo htmlspecialchars($txt . ': ' . $ie['name']); ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div style="display:flex; align-items:center; flex-wrap:wrap; gap:6px;">
                                        <span class="badge-courses-cnt" style="font-size:0.73rem; padding:2px 8px; background:#f1f5f9; color:#64748b;">Nunca matriculado</span>
                                        <a href="enrollment_form.php?sid=<?php echo (int)$u['id']; ?>" class="badge-courses-cnt" style="font-size:0.73rem; padding:2px 8px; background:#dcfce7; color:#15803d; text-decoration:none; border:1px solid #bbf7d0;" title="Matricular aluno em uma turma">
                                            <i class="fas fa-plus"></i> Atribuir Turma
                                        </a>
                                    </div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:#cbd5e1;">-</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="actions-cell" style="justify-content:flex-end;">
                                <?php if (in_array($u['role'], ['teacher', 'admin', 'superadmin'])): ?>
                                    <a href="../includes/generate_id_card_pdf.php?teacher_id=<?php echo $u['id']; ?>" target="_blank" class="btn-action" title="Carteirinha"><i class="fas fa-id-badge" style="color: #2563eb;"></i></a>
                                <?php elseif ($u['role'] === 'guardian'): ?>
                                    <a href="../includes/generate_id_card_pdf.php?guardian_id=<?php echo $u['id']; ?>" target="_blank" class="btn-action" title="Carteirinha do Responsável"><i class="fas fa-id-badge" style="color: #0284c7;"></i></a>
                                <?php endif; ?>
                                <a href="user_form.php?id=<?php echo $u['id']; ?>" class="btn-action btn-edit" title="Editar"><i class="fas fa-edit"></i></a>
                                <a href="#" class="btn-action btn-delete" title="Excluir" onclick="openDeleteModal(<?php echo $u['id']; ?>, '<?php echo htmlspecialchars(addslashes($u['firstName'])); ?>')"><i class="fas fa-trash"></i></a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>

                    <?php if (count($users) == 0): ?>
                        <tr><td colspan="6" class="empty-state" style="text-align:center; padding:36px; color:#64748b;">Nenhum usuário encontrado para os filtros aplicados.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($pages > 1): ?>
    <div class="pagination">
        <?php for ($i = 1; $i <= $pages; $i++): ?>
            <a href="<?php echo buildUsersQueryUrl(['p' => $i]); ?>"
               class="page-link <?php echo ($i == $page) ? 'active' : ''; ?>">
               <?php echo $i; ?>
            </a>
        <?php endfor; ?>
    </div>
    <?php endif; ?>
</div>

<div id="deleteModal" class="modal-overlay" style="display: none;">
    <div class="modal-card confirm-card" style="width: 90%; max-width: 400px; margin: auto;">
        <div class="modal-icon-wrapper">
            <i class="fas fa-user-times" style="color: #e74c3c;"></i>
        </div>
        <h3 class="modal-h3">Excluir Usuário?</h3>
        <p class="modal-p">
            Você está prestes a excluir o usuário <strong id="deleteUserName" style="color: #2c3e50;"></strong>.
            Esta ação é irreversível.
        </p>
        
        <div class="modal-check-wrapper">
            <div style="display: flex; align-items: center; gap: 10px;">
                <input type="checkbox" id="checkDeleteConfirm" class="modal-checkbox">
                <label for="checkDeleteConfirm" class="modal-label">Estou ciente e quero excluir.</label>
            </div>
        </div>

        <div class="modal-actions">
            <button type="button" class="btn-modal-cancel" onclick="closeDeleteModal()">Cancelar</button>
            <a href="#" id="btnRealDelete" class="btn-danger disabled">Confirmar Exclusão</a>
        </div>
    </div>
</div>

<script>
    const deleteModal = document.getElementById('deleteModal');
    const checkDelete = document.getElementById('checkDeleteConfirm');
    const btnRealDelete = document.getElementById('btnRealDelete');
    const deleteNameSpan = document.getElementById('deleteUserName');

    function openDeleteModal(id, name) {
        deleteNameSpan.innerText = name;
        btnRealDelete.href = "user_delete.php?id=" + id;
        checkDelete.checked = false;
        btnRealDelete.classList.add('disabled');
        btnRealDelete.style.pointerEvents = 'none';
        btnRealDelete.classList.remove('active-danger');
        deleteModal.style.display = 'flex';
    }

    function closeDeleteModal() {
        deleteModal.style.display = 'none';
    }

    checkDelete.addEventListener('change', function() {
        if (this.checked) {
            btnRealDelete.classList.remove('disabled');
            btnRealDelete.style.pointerEvents = 'auto';
            btnRealDelete.classList.add('active-danger');
        } else {
            btnRealDelete.classList.add('disabled');
            btnRealDelete.style.pointerEvents = 'none';
            btnRealDelete.classList.remove('active-danger');
        }
    });

    window.onclick = function(event) {
        if (event.target == deleteModal) closeDeleteModal();
    }
</script>

<?php include '../includes/admin_footer.php'; ?>
