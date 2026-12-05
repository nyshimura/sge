<?php
// admin/academic_closing.php
$pageTitle = "Virada de Ano Letivo";
include '../includes/admin_header.php';

checkRole(['admin', 'superadmin']);

require_once '../includes/schema_upgrade.php';
require_once '../includes/enrollment_logic.php';
require_once '../includes/annual_renewal_logic.php';

ensureAcademicClosingSchema($pdo);

$currentYear = (int)date('Y');
$nextYear = $currentYear + 1;
$courseFilter = isset($_GET['courseId']) ? (int)$_GET['courseId'] : 0;

$feedback = '';

// --- PROCESSAMENTO DE AÇÕES POST ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verifyCsrfToken()) {
        $feedback = '<div class="alert alert-danger">Sessão expirada. Recarregue a página e tente novamente.</div>';
    } else {
        $action = $_POST['action'];

        // 1. Encerrar matrículas de quem NÃO continua (sem multa, preservando cobranças em aberto)
        if ($action === 'conclude_enrollments') {
            $selected = $_POST['selected_enrollments'] ?? [];
            $count = 0;

            if (!empty($selected)) {
                try {
                    $pdo->beginTransaction();
                    foreach ($selected as $pair) {
                        $parts = explode(':', $pair);
                        if (count($parts) === 2) {
                            concluirMatricula($pdo, (int)$parts[0], (int)$parts[1], 'conclusao');
                            $count++;
                        }
                    }
                    $pdo->commit();
                    $feedback = "<div class='alert alert-success'><strong>Pronto!</strong> $count aluno(s) encerrado(s) sem multa. Todas as cobranças em aberto foram mantidas e eles não receberão faturas de $nextYear.</div>";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $feedback = '<div class="alert alert-danger">Erro ao encerrar matrículas: ' . htmlspecialchars($e->getMessage()) . '</div>';
                }
            } else {
                $feedback = '<div class="alert alert-danger">Marque ao menos um aluno que não vai continuar.</div>';
            }
        }

        // 2. Gerar cobranças do novo ano letivo (todos os cursos ou um curso específico)
        elseif ($action === 'generate_year') {
            $targetYear = (int)($_POST['renew_year'] ?? $nextYear);
            $targetCourseId = (int)($_POST['renew_course_id'] ?? 0);
            $renewalResult = generateAnnualInvoices($pdo, $targetYear, $targetCourseId);
            $cls = ($renewalResult['type'] === 'success') ? 'alert-success' : 'alert-danger';
            $extraLink = ($renewalResult['type'] === 'success')
                ? '<div style="margin-top:10px;"><a href="system_settings.php#tab-calendario" style="color:#1d4ed8; font-weight:700; text-decoration:underline;"><i class="far fa-calendar-alt"></i> Agora configure as datas de início/fim e os recessos de ' . $targetYear . ' em Configurações &rarr; Calendário</a></div>'
                : '';
            $feedback = "<div class='alert $cls'>" . $renewalResult['msg'] . $extraLink . "</div>";
        }

        // 3. Avançado: Transferir alunos selecionados para outra turma
        elseif ($action === 'promote_students') {
            $selected = $_POST['selected_enrollments'] ?? [];
            $targetCourseId = (int)($_POST['target_course_id'] ?? 0);
            $countPromoted = 0;

            if ($targetCourseId <= 0 || empty($selected)) {
                $feedback = '<div class="alert alert-danger">Marque os alunos na lista acima e escolha a nova turma.</div>';
            } else {
                try {
                    $pdo->beginTransaction();
                    $stmtCheck = $pdo->prepare("SELECT status FROM enrollments WHERE studentId = :sid AND courseId = :cid");
                    $stmtOrigin = $pdo->prepare("SELECT scholarshipPercentage, customMonthlyFee, customDueDay FROM enrollments WHERE studentId = :sid AND courseId = :cid");
                    $stmtInsert = $pdo->prepare("
                        INSERT INTO enrollments (studentId, courseId, status, billingStartDate, enrollmentDate, scholarshipPercentage, customMonthlyFee, customDueDay)
                        VALUES (:sid, :cid, 'Aprovada', :bstart, NOW(), :sch, :cmf, :cdd)
                    ");
                    $stmtReactivate = $pdo->prepare("
                        UPDATE enrollments 
                        SET status = 'Aprovada', ended_at = NULL, end_reason = NULL,
                            scholarshipPercentage = :sch, customMonthlyFee = :cmf, customDueDay = :cdd
                        WHERE studentId = :sid AND courseId = :cid
                    ");
                    $billingStart = sprintf('%04d-01-01', $nextYear);

                    foreach ($selected as $pair) {
                        $parts = explode(':', $pair);
                        if (count($parts) !== 2) continue;
                        $sid = (int)$parts[0];
                        $originCid = (int)$parts[1];
                        if ($originCid === $targetCourseId) continue;

                        $stmtOrigin->execute([':sid' => $sid, ':cid' => $originCid]);
                        $orig = $stmtOrigin->fetch(PDO::FETCH_ASSOC);
                        $sch = $orig ? (float)$orig['scholarshipPercentage'] : 0.00;
                        $cmf = $orig ? $orig['customMonthlyFee'] : null;
                        $cdd = $orig ? $orig['customDueDay'] : null;

                        $stmtCheck->execute([':sid' => $sid, ':cid' => $targetCourseId]);
                        $existing = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                        if (!$existing) {
                            $stmtInsert->execute([':sid' => $sid, ':cid' => $targetCourseId, ':bstart' => $billingStart, ':sch' => $sch, ':cmf' => $cmf, ':cdd' => $cdd]);
                            $countPromoted++;
                        } elseif ($existing['status'] !== 'Aprovada') {
                            $stmtReactivate->execute([':sid' => $sid, ':cid' => $targetCourseId, ':sch' => $sch, ':cmf' => $cmf, ':cdd' => $cdd]);
                            $countPromoted++;
                        }

                        concluirMatricula($pdo, $sid, $originCid, 'transferencia');
                    }
                    $pdo->commit();
                    $feedback = "<div class='alert alert-success'><strong>$countPromoted aluno(s)</strong> transferido(s) para a nova turma.</div>";
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $feedback = '<div class="alert alert-danger">Erro ao transferir: ' . htmlspecialchars($e->getMessage()) . '</div>';
                }
            }
        }

        // 4. Avançado: Encerrar turma antiga
        elseif ($action === 'close_course') {
            $cid = (int)($_POST['close_course_id'] ?? 0);
            if ($cid > 0) {
                $stmtClose = $pdo->prepare("UPDATE courses SET status = 'Encerrado', closed_by_admin_id = :aid, closed_date = NOW() WHERE id = :cid");
                $stmtClose->execute([':aid' => $_SESSION['user_id'], ':cid' => $cid]);
                $feedback = "<div class='alert alert-success'>Turma encerrada com segurança (histórico financeiro mantido).</div>";
            }
        }
    }
}

// --- DADOS PARA A TELA ---
$activeEnrollCount = (int)$pdo->query("SELECT COUNT(*) FROM enrollments WHERE status = 'Aprovada'")->fetchColumn();

$stmtOpenPrev = $pdo->prepare("SELECT COUNT(*) as qty, COALESCE(SUM(amount),0) as total FROM payments WHERE status IN ('Pendente', 'Atrasado') AND YEAR(dueDate) <= :cy");
$stmtOpenPrev->execute([':cy' => $currentYear]);
$openReceivables = $stmtOpenPrev->fetch(PDO::FETCH_ASSOC);

$allCourses = $pdo->query("SELECT id, name, status FROM courses ORDER BY status ASC, name ASC")->fetchAll(PDO::FETCH_ASSOC);
$openCourses = array_filter($allCourses, fn($c) => $c['status'] === 'Aberto');

$sqlActive = "SELECT e.studentId, e.courseId, u.firstName, u.lastName, c.name as courseName,
                     (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.studentId = e.studentId AND p.courseId = e.courseId AND p.status IN ('Pendente', 'Atrasado')) as openBalance
              FROM enrollments e
              JOIN users u ON e.studentId = u.id
              JOIN courses c ON e.courseId = c.id
              WHERE e.status = 'Aprovada'";
$paramsActive = [];
if ($courseFilter > 0) {
    $sqlActive .= " AND e.courseId = :cid";
    $paramsActive[':cid'] = $courseFilter;
}
$sqlActive .= " ORDER BY c.name ASC, u.firstName ASC";
$stmtActive = $pdo->prepare($sqlActive);
$stmtActive->execute($paramsActive);
$activeEnrollments = $stmtActive->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
    .simple-wrap { max-width: 960px; margin: 0 auto; }
    .simple-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 24px; margin-bottom: 22px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); }
    .step-title { display: flex; align-items: center; gap: 10px; margin: 0 0 8px 0; font-size: 1.15rem; color: #111827; }
    .step-circle { width: 28px; height: 28px; border-radius: 50%; background: #2563eb; color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem; font-weight: 700; flex-shrink: 0; }
    .step-desc { margin: 0 0 18px 0; color: #4b5563; font-size: 0.92rem; line-height: 1.5; }
    .num-tab { font-variant-numeric: tabular-nums; }
    .badge-debt { background: #fef2f2; color: #b91c1c; padding: 3px 9px; border-radius: 999px; font-size: 0.78rem; font-weight: 600; font-variant-numeric: tabular-nums; }
    .badge-ok { background: #ecfdf5; color: #047857; padding: 3px 9px; border-radius: 999px; font-size: 0.78rem; font-weight: 600; }
    .adv-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 18px; }
    .adv-box summary { cursor: pointer; font-weight: 600; color: #475569; font-size: 0.9rem; }
</style>

<div class="content-wrapper">
    <div class="simple-wrap">

        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
            <div>
                <h2 style="margin:0; color:#111827;">Virada de Ano Letivo (<?php echo $currentYear; ?> → <?php echo $nextYear; ?>)</h2>
                <p style="margin:4px 0 0 0; color:#6b7280; font-size:0.9rem;">Apenas 2 passos: tire quem não vai continuar e gere as mensalidades do novo ano.</p>
            </div>
            <?php if ((int)$openReceivables['qty'] > 0): ?>
                <a href="financial.php?scope=open_all" style="background:#fef2f2; color:#991b1b; border:1px solid #fecaca; padding:8px 14px; border-radius:8px; text-decoration:none; font-size:0.85rem; font-weight:600;">
                    <i class="fas fa-receipt"></i> <?php echo (int)$openReceivables['qty']; ?> faturas em aberto (R$ <?php echo number_format((float)$openReceivables['total'], 2, ',', '.'); ?>) — Ver no Financeiro
                </a>
            <?php endif; ?>
        </div>

        <?php echo $feedback; ?>

        <!-- PASSO 1 -->
        <div class="simple-card">
            <h3 class="step-title"><span class="step-circle">1</span> Quem NÃO vai continuar em <?php echo $nextYear; ?>?</h3>
            <p class="step-desc">
                Todos os alunos abaixo já ficam na mesma turma automaticamente. <strong>Marque apenas quem saiu ou concluiu</strong> para não gerar cobranças de <?php echo $nextYear; ?> para eles (sem multa e sem apagar o que está em aberto).
            </p>

            <div style="display:flex; flex-wrap:wrap; gap:10px; justify-content:space-between; margin-bottom:14px;">
                <input type="text" id="studentQuickSearch" class="form-control" placeholder="Buscar aluno..." style="max-width:260px;" oninput="filterClosingTable()">

                <form method="GET" style="margin:0;">
                    <select name="courseId" class="form-control" onchange="this.form.submit()" style="min-width:210px;">
                        <option value="0">Todas as Turmas</option>
                        <?php foreach ($allCourses as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo ($courseFilter === (int)$c['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <form method="POST" id="closingStudentsForm">
                <?php echo csrfField(); ?>

                <?php if (empty($activeEnrollments)): ?>
                    <div style="text-align:center; padding:28px; color:#6b7280; background:#f9fafb; border-radius:8px;">
                        Nenhum aluno ativo encontrado neste filtro.
                    </div>
                <?php else: ?>
                    <div style="max-height: 340px; overflow-y: auto; border: 1px solid #e5e7eb; border-radius: 8px; margin-bottom: 16px;">
                        <table class="custom-table" id="closingTable" style="margin:0;">
                            <thead style="position:sticky; top:0; background:#f8fafc; z-index:2;">
                                <tr>
                                    <th width="40"><input type="checkbox" onclick="toggleAllClosing(this.checked)" title="Marcar todos"></th>
                                    <th>Aluno</th>
                                    <th>Turma</th>
                                    <th>Financeiro</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activeEnrollments as $row):
                                    $fullName = trim($row['firstName'] . ' ' . $row['lastName']);
                                    $val = $row['studentId'] . ':' . $row['courseId'];
                                    $openBal = (float)$row['openBalance'];
                                ?>
                                <tr class="closing-row" data-search="<?php echo htmlspecialchars(mb_strtolower($fullName . ' ' . $row['courseName'])); ?>">
                                    <td><input type="checkbox" name="selected_enrollments[]" value="<?php echo $val; ?>" class="closing-chk" onchange="updateSelectedCount()"></td>
                                    <td><strong><?php echo htmlspecialchars($fullName); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['courseName']); ?></td>
                                    <td>
                                        <?php if ($openBal > 0): ?>
                                            <span class="badge-debt">R$ <?php echo number_format($openBal, 2, ',', '.'); ?> em aberto</span>
                                        <?php else: ?>
                                            <span class="badge-ok">Em dia</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                        <span id="selectedCounterText" style="font-size:0.88rem; color:#4b5563;">Nenhum aluno marcado para sair</span>
                        <button type="submit" name="action" value="conclude_enrollments" class="btn-save" style="background:#dc2626;" onclick="return confirm('Confirmar saída dos alunos marcados? Eles não receberão cobranças de <?php echo $nextYear; ?>, mas as faturas em aberto serão mantidas.')">
                            <i class="fas fa-user-minus"></i> Encerrar matrícula dos marcados
                        </button>
                    </div>
                <?php endif; ?>
            </form>
        </div>

        <!-- PASSO 2 -->
        <div class="simple-card" style="border-left: 5px solid #2563eb;">
            <h3 class="step-title"><span class="step-circle">2</span> Gerar mensalidades de <?php echo $nextYear; ?></h3>
            <p class="step-desc">
                Quando terminar o Passo 1, escolha se deseja gerar para <strong>todos os cursos de uma vez</strong> ou apenas para <strong>um curso específico</strong>. (Se já tiver gerado antes, o sistema não duplica.)
            </p>

            <form method="POST" style="display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
                <?php echo csrfField(); ?>
                <input type="hidden" name="action" value="generate_year">
                <div style="flex:1; min-width:220px;">
                    <label style="font-size:0.8rem; font-weight:700; display:block; margin-bottom:4px;">Aplicar em</label>
                    <select name="renew_course_id" class="form-control">
                        <option value="0" <?php echo ($courseFilter === 0) ? 'selected' : ''; ?>>Todos os Cursos de uma vez (<?php echo $activeEnrollCount; ?> ativos)</option>
                        <?php foreach ($allCourses as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo ($courseFilter === (int)$c['id']) ? 'selected' : ''; ?>>
                                Apenas: <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="width:120px;">
                    <label style="font-size:0.8rem; font-weight:700; display:block; margin-bottom:4px;">Ano</label>
                    <input type="number" name="renew_year" class="form-control num-tab" value="<?php echo $nextYear; ?>" min="2024" max="2050" required>
                </div>
                <button type="submit" class="btn-save" style="background:#2563eb; padding:11px 22px; font-size:0.95rem;" onclick="return confirm('Gerar as mensalidades do ano selecionado? Faturas já existentes não serão duplicadas.')">
                    <i class="fas fa-magic"></i> Gerar Mensalidades
                </button>
            </form>
        </div>

        <!-- OPÇÕES AVANÇADAS (RECOLHIDAS POR PADRÃO) -->
        <details class="adv-box">
            <summary><i class="fas fa-sliders-h"></i> Opções avançadas (só use se precisar mudar aluno de turma ou fechar uma turma antiga)</summary>
            <div style="margin-top:16px; display:grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap:16px;">
                <div>
                    <strong style="font-size:0.88rem; display:block; margin-bottom:6px;">Transferir marcados acima para outra turma</strong>
                    <div style="display:flex; gap:8px;">
                        <select name="target_course_id" form="closingStudentsForm" class="form-control">
                            <option value="0">-- Nova turma --</option>
                            <?php foreach ($openCourses as $oc): ?>
                                <option value="<?php echo $oc['id']; ?>"><?php echo htmlspecialchars($oc['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" form="closingStudentsForm" name="action" value="promote_students" class="btn-save" style="background:#475569; white-space:nowrap;">
                            Transferir
                        </button>
                    </div>
                </div>
                <div>
                    <strong style="font-size:0.88rem; display:block; margin-bottom:6px;">Encerrar uma turma inteira (arquivar)</strong>
                    <form method="POST" style="display:flex; gap:8px;">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="close_course">
                        <select name="close_course_id" class="form-control" required>
                            <option value="">-- Escolha a turma --</option>
                            <?php foreach ($openCourses as $oc): ?>
                                <option value="<?php echo $oc['id']; ?>"><?php echo htmlspecialchars($oc['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="btn-save" style="background:#475569; white-space:nowrap;" onclick="return confirm('Encerrar esta turma? O histórico financeiro será preservado.')">
                            Encerrar
                        </button>
                    </form>
                </div>
            </div>
        </details>

    </div>
</div>

<script>
function updateSelectedCount() {
    const count = document.querySelectorAll('.closing-chk:checked').length;
    const el = document.getElementById('selectedCounterText');
    if (!el) return;
    el.textContent = count === 0
        ? 'Nenhum aluno marcado para sair'
        : count + ' aluno(s) marcado(s) para sair';
}
function toggleAllClosing(checked) {
    document.querySelectorAll('#closingTable tbody tr.closing-row').forEach(row => {
        if (row.style.display !== 'none') {
            const chk = row.querySelector('.closing-chk');
            if (chk) chk.checked = checked;
        }
    });
    updateSelectedCount();
}
function filterClosingTable() {
    const q = (document.getElementById('studentQuickSearch').value || '').toLowerCase().trim();
    document.querySelectorAll('#closingTable tbody tr.closing-row').forEach(row => {
        const hay = row.getAttribute('data-search') || '';
        row.style.display = (!q || hay.includes(q)) ? '' : 'none';
    });
}
</script>

<?php include '../includes/admin_footer.php'; ?>
