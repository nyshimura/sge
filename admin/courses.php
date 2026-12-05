<?php
// admin/courses.php
$pageTitle = "Gestão de Cursos";
include '../includes/admin_header.php';

checkRole(['admin', 'superadmin']);

// --- 1. LÓGICA DE GERAÇÃO EM MASSA (CERTIFICADOS) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    
    // A. GERAR CERTIFICADOS
    if ($_POST['action'] === 'bulk_cert_generate') {
        $cId = (int)$_POST['course_id'];
        $count = 0;

        try {
            $stmtEligible = $pdo->prepare("SELECT studentId FROM enrollments WHERE courseId = ? AND status IN ('Aprovada', 'Concluida', 'Concluido', 'Ativo')");
            $stmtEligible->execute([$cId]);
            $students = $stmtEligible->fetchAll(PDO::FETCH_COLUMN);

            foreach ($students as $sid) {
                $check = $pdo->prepare("SELECT id FROM certificates WHERE student_id = ? AND course_id = ?");
                $check->execute([$sid, $cId]);
                
                if ($check->rowCount() == 0) {
                    $hash = hash('sha256', uniqid($sid . $cId . microtime(), true));
                    $ins = $pdo->prepare("INSERT INTO certificates (student_id, course_id, verification_hash, completion_date, generated_at) VALUES (?, ?, ?, NOW(), NOW())");
                    $ins->execute([$sid, $cId, $hash]);
                    $count++;
                }
            }
            
            header("Location: courses.php?view=$cId&msg=cert_generated&count=$count");
            exit;

        } catch (Exception $e) {
            $msgType = 'error';
        }
    }

    // B. CRIAR NOVO TERMO DE COMPROMISSO (EVENTO)
    elseif ($_POST['action'] === 'create_event_term') {
        $cId = (int)$_POST['course_id'];
        $title = trim($_POST['title']);
        $content = trim($_POST['content']);

        if (!empty($title) && !empty($content)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO event_terms (courseId, title, content) VALUES (?, ?, ?)");
                $stmt->execute([$cId, $title, $content]);
                header("Location: courses.php?view=$cId&msg=term_created");
                exit;
            } catch (Exception $e) {
                // Erro silencioso ou log
            }
        }
    }

    // C. MIGRAR ALUNO PARA OUTRA TURMA
    elseif ($_POST['action'] === 'migrate_student') {
        $sid = (int)($_POST['student_id'] ?? 0);
        $originCid = (int)($_POST['origin_course_id'] ?? 0);
        $targetCid = (int)($_POST['target_course_id'] ?? 0);
        $keepFinancial = isset($_POST['keep_financial']);
        $moveOpenPayments = isset($_POST['move_open_payments']);

        if ($sid > 0 && $originCid > 0 && $targetCid > 0 && $originCid !== $targetCid && verifyCsrfToken()) {
            require_once '../includes/schema_upgrade.php';
            require_once '../includes/enrollment_logic.php';
            ensureAcademicClosingSchema($pdo);

            try {
                $pdo->beginTransaction();

                $stmtOrig = $pdo->prepare("SELECT scholarshipPercentage, customMonthlyFee, customDueDay, billingStartDate FROM enrollments WHERE studentId = ? AND courseId = ?");
                $stmtOrig->execute([$sid, $originCid]);
                $orig = $stmtOrig->fetch(PDO::FETCH_ASSOC);

                $sch = ($keepFinancial && $orig) ? (float)$orig['scholarshipPercentage'] : 0.00;
                $cmf = ($keepFinancial && $orig) ? $orig['customMonthlyFee'] : null;
                $cdd = ($keepFinancial && $orig) ? $orig['customDueDay'] : null;
                $bstart = ($orig && !empty($orig['billingStartDate'])) ? $orig['billingStartDate'] : date('Y-m-d');

                $stmtCheck = $pdo->prepare("SELECT status FROM enrollments WHERE studentId = ? AND courseId = ?");
                $stmtCheck->execute([$sid, $targetCid]);
                $existingTarget = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                if (!$existingTarget) {
                    $ins = $pdo->prepare("INSERT INTO enrollments (studentId, courseId, status, billingStartDate, enrollmentDate, scholarshipPercentage, customMonthlyFee, customDueDay) VALUES (?, ?, 'Aprovada', ?, NOW(), ?, ?, ?)");
                    $ins->execute([$sid, $targetCid, $bstart, $sch, $cmf, $cdd]);
                } else {
                    $upd = $pdo->prepare("UPDATE enrollments SET status = 'Aprovada', ended_at = NULL, end_reason = NULL, scholarshipPercentage = ?, customMonthlyFee = ?, customDueDay = ? WHERE studentId = ? AND courseId = ?");
                    $upd->execute([$sch, $cmf, $cdd, $sid, $targetCid]);
                }

                // Encerra matrícula de origem sem multa
                concluirMatricula($pdo, $sid, $originCid, 'transferencia');

                // Opcionalmente transfere cobranças em aberto da turma antiga para a nova (sem duplicar referência)
                if ($moveOpenPayments) {
                    $stmtOpen = $pdo->prepare("SELECT id, referenceDate FROM payments WHERE studentId = ? AND courseId = ? AND status IN ('Pendente', 'Atrasado')");
                    $stmtOpen->execute([$sid, $originCid]);
                    $openRows = $stmtOpen->fetchAll(PDO::FETCH_ASSOC);

                    $stmtDup = $pdo->prepare("SELECT id FROM payments WHERE studentId = ? AND courseId = ? AND referenceDate = ?");
                    $stmtMove = $pdo->prepare("UPDATE payments SET courseId = ? WHERE id = ?");

                    foreach ($openRows as $pRow) {
                        $stmtDup->execute([$sid, $targetCid, $pRow['referenceDate']]);
                        if ($stmtDup->rowCount() === 0) {
                            $stmtMove->execute([$targetCid, $pRow['id']]);
                        }
                    }
                }

                $pdo->commit();
                header("Location: courses.php?view=$originCid&msg=migrated");
                exit;
            } catch (Exception $e) {
                $pdo->rollBack();
                header("Location: courses.php?view=$originCid&msg=migrate_error");
                exit;
            }
        } else {
            header("Location: courses.php?view=$originCid&msg=migrate_error");
            exit;
        }
    }
}

// ==========================================
// === NOVA LÓGICA: VISÃO GERAL DO CURSO ===
// ==========================================
$viewId = isset($_GET['view']) ? (int)$_GET['view'] : 0;

if ($viewId > 0):
    $stmt = $pdo->prepare("SELECT * FROM courses WHERE id = ?");
    $stmt->execute([$viewId]);
    $course = $stmt->fetch();

    if (!$course) { echo "<script>window.location='courses.php';</script>"; exit; }

    $stmtT = $pdo->prepare("SELECT ct.*, u.firstName, u.lastName FROM course_teachers ct JOIN users u ON ct.teacherId = u.id WHERE ct.courseId = ?");
    $stmtT->execute([$viewId]);
    $teachers = $stmtT->fetchAll();

    $sqlS = "SELECT e.status as enrollStatus, u.id as studentId, u.firstName, u.lastName, u.cpf,
             (SELECT id FROM certificates WHERE student_id = u.id AND course_id = e.courseId LIMIT 1) as has_cert,
             (SELECT COUNT(*) FROM attendance a WHERE a.courseId = e.courseId AND a.studentId = u.id) as att_total,
             (SELECT COUNT(*) FROM attendance a WHERE a.courseId = e.courseId AND a.studentId = u.id AND a.status = 'Presente') as att_present
             FROM enrollments e 
             JOIN users u ON e.studentId = u.id 
             WHERE e.courseId = ? 
             ORDER BY u.firstName ASC";
    $stmtS = $pdo->prepare($sqlS);
    $stmtS->execute([$viewId]);
    $students = $stmtS->fetchAll();

    $stmtGiven = $pdo->prepare("SELECT COUNT(DISTINCT date) FROM attendance WHERE courseId = ?");
    $stmtGiven->execute([$viewId]);
    $totalClassesGiven = (int)$stmtGiven->fetchColumn();
    
    // Busca Termos já criados para mostrar (opcional, mas útil)
    $stmtTerms = $pdo->prepare("SELECT * FROM event_terms WHERE courseId = ? AND status = 'active' ORDER BY created_at DESC");
    $stmtTerms->execute([$viewId]);
    $existingTerms = $stmtTerms->fetchAll();

    // Busca outras turmas abertas para modal de migração
    $stmtOtherCourses = $pdo->prepare("SELECT id, name FROM courses WHERE id != ? AND status = 'Aberto' ORDER BY name ASC");
    $stmtOtherCourses->execute([$viewId]);
    $otherOpenCourses = $stmtOtherCourses->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
    /* ================= MOBILE (Padrão) ================= */
    
    .course-header {
        display: grid;
        grid-template-areas: 
            "title back"
            "actions actions";
        grid-template-columns: 1fr auto; 
        gap: 15px 10px; 
        margin-bottom: 20px;
        align-items: center;
    }

    .course-title {
        grid-area: title;
        margin: 0;
        font-size: 1.2rem;
        line-height: 1.2;
    }

    .btn-back-wrapper { grid-area: back; }
    .btn-back {
        padding: 5px 12px;
        font-size: 0.85rem;
        background: #95a5a6;
        text-decoration: none;
        color: white;
        border-radius: 4px;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        white-space: nowrap;
    }

    /* Botões de Ação: Ajustado para wrap se forem muitos */
    .primary-actions {
        grid-area: actions;
        display: flex;
        flex-wrap: wrap; /* Permite quebrar linha no mobile */
        gap: 10px;
        width: 100%;
    }
    
    .primary-actions .btn-save {
        flex: 1; 
        min-width: 140px; /* Garante tamanho mínimo */
        justify-content: center;
        text-align: center;
        padding: 10px;
        font-size: 0.9rem;
    }

    .course-details-grid {
        display: grid;
        grid-template-columns: 1fr;
        gap: 20px;
    }

    .responsive-table-wrapper {
        width: 100%;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .custom-table { min-width: 600px; }


    /* ================= DESKTOP ================= */
    @media (min-width: 768px) {
        .course-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .course-title { margin-right: auto; }
        .primary-actions {
            width: auto;
            margin-right: 10px;
            flex-wrap: nowrap;
        }
        .primary-actions .btn-save {
            flex: none;
            padding: 8px 15px;
        }
        .btn-back-wrapper { order: 2; }
        .btn-back { padding: 8px 15px; font-size: 0.9rem; }
        .course-details-grid { grid-template-columns: 300px 1fr; }
    }
</style>

<div class="content-wrapper">
    
    <?php if(isset($_GET['msg'])): ?>
        <?php if($_GET['msg'] == 'cert_generated'): ?>
            <div class="alert alert-success" style="margin-bottom: 20px; padding: 15px; border-radius: 8px; background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="fas fa-check-circle"></i> <strong><?php echo (int)$_GET['count']; ?></strong> certificados gerados.</div>
                <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
            </div>
        <?php elseif($_GET['msg'] == 'term_created'): ?>
            <?php $tCount = isset($_GET['count']) ? (int)$_GET['count'] : 1; ?>
            <div class="alert alert-success" style="margin-bottom: 20px; padding: 15px; border-radius: 8px; background-color: #d1ecf1; color: #0c5460; border: 1px solid #bee5eb; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="fas fa-file-signature"></i> Novo termo de compromisso criado em <strong><?php echo $tCount; ?> turma(s)</strong>! Os alunos verão na área deles.</div>
                <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
            </div>
        <?php elseif($_GET['msg'] == 'migrated'): ?>
            <div class="alert alert-success" style="margin-bottom: 20px; padding: 15px; border-radius: 8px; background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="fas fa-exchange-alt"></i> Aluno migrado para a nova turma com sucesso (sem multa rescisória).</div>
                <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
            </div>
        <?php elseif($_GET['msg'] == 'migrate_error'): ?>
            <div class="alert alert-danger" style="margin-bottom: 20px; padding: 15px; border-radius: 8px; background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; display: flex; align-items: center; justify-content: space-between;">
                <div><i class="fas fa-exclamation-triangle"></i> Não foi possível migrar o aluno. Verifique a turma de destino selecionada.</div>
                <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <div class="course-header">
        
        <h3 class="course-title">
            <i class="fas fa-book-open"></i> <?php echo htmlspecialchars($course['name']); ?>
        </h3>
        
        <div class="btn-back-wrapper">
            <a href="courses.php" class="btn-back"><i class="fas fa-arrow-left"></i> Voltar</a>
        </div>

        <div class="primary-actions">
            <button onclick="openTermModal()" class="btn-save" style="background:#8e44ad; color:white; border:none; cursor:pointer; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-file-contract"></i> Novo Compromisso
            </button>

            <button onclick="openBulkCertModal()" class="btn-save" style="background:#f39c12; color:white; border:none; cursor:pointer; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-certificate"></i> Certificados
            </button>

            <a href="course_form.php?id=<?php echo $viewId; ?>" class="btn-save" style="background:#3498db; text-decoration:none; display:flex; align-items:center; gap:8px;">
                <i class="fas fa-edit"></i> Editar
            </a>
        </div>

    </div>

    <div class="course-details-grid">
        <div class="card-box">
            <div style="height: 200px; overflow: hidden; border-radius: 8px; margin-bottom: 15px; background: #eee;">
                <?php if($course['thumbnail']): ?>
                    <img src="<?php echo $course['thumbnail']; ?>" style="width:100%; height:100%; object-fit:cover;">
                <?php else: ?>
                    <div style="display:flex; align-items:center; justify-content:center; height:100%; color:#ccc;"><i class="fas fa-image fa-3x"></i></div>
                <?php endif; ?>
            </div>
            
            <div style="font-size: 0.95rem;">
                <p style="margin-bottom: 8px;"><strong>Status:</strong> 
                    <span style="padding: 2px 8px; border-radius: 4px; background: <?php echo ($course['status']=='Aberto'||$course['status']=='active')?'#d4edda':'#f8d7da'; ?>; color: <?php echo ($course['status']=='Aberto'||$course['status']=='active')?'#155724':'#721c24'; ?>;">
                        <?php echo $course['status']; ?>
                    </span>
                </p>
                <p style="margin-bottom: 8px;"><strong>Mensalidade:</strong> R$ <?php echo number_format($course['monthlyFee'], 2, ',', '.'); ?></p>
                <p style="margin-bottom: 8px;"><strong>Carga Horária:</strong> <?php echo $course['carga_horaria'] ?: '-'; ?></p>
            </div>

            <hr style="border:0; border-top:1px solid #eee; margin:15px 0;">
            
            <h4 style="margin-bottom: 10px; font-size: 1rem;">Termos Ativos</h4>
            <?php if(empty($existingTerms)): ?>
                <div style="color: #999; font-size: 0.85rem;">Nenhum evento criado.</div>
            <?php else: ?>
                <ul style="list-style: none; padding: 0; font-size: 0.85rem;">
                    <?php foreach($existingTerms as $term): ?>
                        <li style="margin-bottom: 5px; padding: 5px; background: #f9f9f9; border-left: 3px solid #8e44ad;">
                            <?php echo htmlspecialchars($term['title']); ?>
                            <small style="display:block; color:#777;"><?php echo date('d/m/Y', strtotime($term['created_at'])); ?></small>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <hr style="border:0; border-top:1px solid #eee; margin:15px 0;">

            <h4 style="margin-bottom: 10px; font-size: 1rem;">Professores</h4>
            <?php if(empty($teachers)): ?>
                <div style="color: #999; font-size: 0.9rem;">Nenhum atribuído.</div>
            <?php else: ?>
                <?php foreach($teachers as $t): ?>
                    <div style="font-size:0.9rem; margin-bottom:5px; display:flex; align-items:center;">
                        <i class="fas fa-user-tie" style="color: #3498db; margin-right: 8px;"></i>
                        <?php echo $t['firstName'].' '.$t['lastName']; ?> 
                        <span style="color: #777; font-size: 0.8rem; margin-left: 5px;">(<?php echo $t['commissionRate']; ?>%)</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="card-box" style="padding:0; overflow:hidden;">
            <div style="padding:15px 20px; border-bottom: 1px solid #eee; background: #fcfcfc; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                <h4 style="margin:0; font-size: 1rem;"><i class="fas fa-users"></i> Alunos Matriculados (<?php echo count($students); ?>)</h4>
                <a href="attendance_overview.php?cid=<?php echo $viewId; ?>" style="font-size:0.82rem; color:#2563eb; text-decoration:none; font-weight:600;">
                    <i class="fas fa-user-check"></i> <?php echo $totalClassesGiven; ?> aula(s) registrada(s) &rarr; Ver Frequência
                </a>
            </div>
            
            <div class="responsive-table-wrapper">
                <table class="custom-table" style="width:100%">
                    <thead>
                        <tr>
                            <th style="padding-left:20px;">Nome</th>
                            <th>CPF</th>
                            <th>Status</th>
                            <th>Frequência</th>
                            <th>Certificado</th>
                            <th style="text-align:right; padding-right:20px;">Ação</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($students as $s):
                            $attTot = (int)($s['att_total'] ?? 0);
                            $attPres = (int)($s['att_present'] ?? 0);
                            $attPct = $attTot > 0 ? round(($attPres / $attTot) * 100) : null;
                        ?>
                        <tr>
                            <td style="padding-left:20px;"><strong><?php echo $s['firstName'].' '.$s['lastName']; ?></strong></td>
                            <td><?php echo $s['cpf']; ?></td>
                            <td>
                                <?php 
                                    $color = ($s['enrollStatus'] == 'Aprovada' || $s['enrollStatus'] == 'Concluida' || $s['enrollStatus'] == 'Concluido') ? '#27ae60' : '#f39c12';
                                    echo "<span style='color:$color; font-weight:bold; font-size:0.85rem;'>{$s['enrollStatus']}</span>";
                                ?>
                            </td>
                            <td>
                                <?php if ($attPct !== null):
                                    $fBg = $attPct >= 75 ? '#dcfce7' : '#fee2e2';
                                    $fClr = $attPct >= 75 ? '#15803d' : '#b91c1c';
                                ?>
                                    <span style="background:<?php echo $fBg; ?>; color:<?php echo $fClr; ?>; padding:2px 8px; border-radius:999px; font-size:0.78rem; font-weight:700;" title="<?php echo $attPres; ?>/<?php echo $attTot; ?> presenças">
                                        <?php echo $attPct; ?>%
                                    </span>
                                <?php else: ?>
                                    <span style="color:#94a3b8;">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if($s['has_cert']): ?>
                                    <span style="color:#27ae60; font-size:0.85rem;"><i class="fas fa-check"></i> Emitido</span>
                                <?php else: ?>
                                    <span style="color:#ccc;">-</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:right; padding-right:20px; white-space:nowrap;">
                                <?php if($s['enrollStatus'] == 'Aprovada' && !empty($otherOpenCourses)): ?>
                                    <button type="button" class="btn-save" style="padding: 5px 10px; font-size: 0.8rem; background: #2563eb; margin-right: 4px; border: none; cursor: pointer;" onclick="openMigrateModal(<?php echo $s['studentId']; ?>, '<?php echo htmlspecialchars(addslashes($s['firstName'].' '.$s['lastName']), ENT_QUOTES); ?>')">
                                        <i class="fas fa-exchange-alt"></i> Migrar
                                    </button>
                                <?php endif; ?>
                                <a href="enrollment_form.php?sid=<?php echo $s['studentId']; ?>&cid=<?php echo $viewId; ?>" class="btn-save" style="padding: 5px 10px; font-size: 0.8rem; background: #3498db; text-decoration: none;">
                                    <i class="fas fa-cog"></i> Gerenciar
                                </a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if(empty($students)): ?>
                            <tr><td colspan="5" style="text-align:center; padding:30px; color:#999;">Nenhum aluno matriculado neste curso.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<div id="bulkCertModal" class="modal-overlay" style="display: none;">
    <div class="modal-content" style="max-width: 450px; text-align: center; width: 90%;">
        <div style="margin-bottom: 15px;"><i class="fas fa-award" style="font-size: 3rem; color: #f39c12;"></i></div>
        <h3 style="margin-bottom: 10px; color: #333;">Gerar Certificados em Massa?</h3>
        <p style="color: #666; margin-bottom: 20px; font-size: 0.95rem; line-height: 1.5;">
            Esta ação irá gerar certificados automaticamente para <strong>todos</strong> os alunos deste curso com matrícula <strong>Aprovada</strong> ou <strong>Concluída</strong>.
            <br><small style="color: #888;">* Alunos que já possuem certificado serão ignorados.</small>
        </p>
        <form method="POST">
            <input type="hidden" name="action" value="bulk_cert_generate">
            <input type="hidden" name="course_id" value="<?php echo $viewId; ?>">
            <div style="text-align: left; background: #fdf8e4; padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #fae5b0;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <input type="checkbox" id="checkBulkCert" style="width: 20px; height: 20px; cursor: pointer;">
                    <label for="checkBulkCert" style="font-size: 0.9rem; color: #8a6d3b; cursor: pointer; user-select: none; font-weight: 600;">Estou ciente e desejo gerar os certificados.</label>
                </div>
            </div>
            <div class="modal-actions" style="justify-content: center; flex-wrap: wrap; gap: 10px;">
                <button type="button" class="btn-save" style="background: #95a5a6; flex: 1;" onclick="document.getElementById('bulkCertModal').style.display='none'">Cancelar</button>
                <button type="submit" id="btnConfirmBulkCert" class="btn-save btn-disabled" style="background: #f39c12; opacity: 0.6; pointer-events: none; cursor: not-allowed; flex: 1;">Confirmar</button>
            </div>
        </form>
    </div>
</div>

<div id="termModal" class="modal-overlay" style="display: none;">
    <div class="modal-content" style="max-width: 600px; width: 95%;">
        <div style="margin-bottom: 15px; text-align: center;">
            <i class="fas fa-file-contract" style="font-size: 2.5rem; color: #8e44ad;"></i>
        </div>
        <h3 style="margin-bottom: 5px; color: #333; text-align: center;">Criar Termo de Compromisso</h3>
        <p style="color: #666; font-size: 0.9rem; text-align: center; margin-bottom: 20px;">Isso irá disponibilizar um termo para todos os alunos deste curso assinarem.</p>
        
        <form action="actions/create_event_term.php" method="POST">
            <input type="hidden" name="action" value="create_event_term">
            <input type="hidden" name="course_id" value="<?php echo $viewId; ?>">
            
            <div class="form-group">
                <label style="font-weight: bold; color: #555;">Título do Evento / Termo</label>
                <input type="text" name="title" class="form-control" placeholder="Ex: Apresentação de Final de Ano 2024" required style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
            </div>

            <div class="form-group" style="margin-top: 15px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                    <label style="font-weight: bold; color: #555; margin:0;">Vincular às Turmas</label>
                    <div style="display:flex; gap:8px; font-size:0.78rem;">
                        <button type="button" onclick="toggleTermCourses(true)" style="background:#f3f4f6; border:1px solid #d1d5db; padding:3px 8px; border-radius:4px; cursor:pointer;">Selecionar Todas</button>
                        <button type="button" onclick="toggleTermCourses(false)" style="background:#f3f4f6; border:1px solid #d1d5db; padding:3px 8px; border-radius:4px; cursor:pointer;">Somente Esta</button>
                    </div>
                </div>
                <div style="max-height:130px; overflow-y:auto; border:1px solid #ddd; border-radius:6px; padding:8px 10px; background:#fafafa; display:flex; flex-direction:column; gap:6px;">
                    <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:600; color:#1f2937; margin:0;">
                        <input type="checkbox" name="course_ids[]" value="<?php echo $viewId; ?>" class="term-course-chk" data-current="1" checked>
                        <span><?php echo htmlspecialchars($course['name']); ?> (Turma atual)</span>
                    </label>
                    <?php foreach($otherOpenCourses as $oc): ?>
                        <label style="display:flex; align-items:center; gap:8px; cursor:pointer; color:#374151; margin:0;">
                            <input type="checkbox" name="course_ids[]" value="<?php echo $oc['id']; ?>" class="term-course-chk">
                            <span><?php echo htmlspecialchars($oc['name']); ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="form-group" style="margin-top: 15px;">
                <label style="font-weight: bold; color: #555;">Conteúdo do Termo</label>
                <textarea name="content" class="form-control" rows="6" required style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 4px; font-family: sans-serif; line-height: 1.5;">Eu, aluno(a) regularmente matriculado(a), declaro estar ciente e de acordo com a minha participação no evento mencionado, comprometendo-me a comparecer aos ensaios e apresentações nas datas estipuladas.</textarea>
                <small style="color: #888;">* O aluno terá opção de "Aceitar" ou "Declinar" este termo.</small>
            </div>

            <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px;">
                <button type="button" class="btn-save" style="background: #95a5a6; flex: 1;" onclick="document.getElementById('termModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background: #8e44ad; flex: 1;">Criar e Notificar</button>
            </div>
        </form>
    </div>
</div>

<div id="migrateModal" class="modal-overlay" style="display: none;">
    <div class="modal-content" style="max-width: 480px; width: 95%;">
        <div style="margin-bottom: 12px; text-align: center;">
            <i class="fas fa-exchange-alt" style="font-size: 2.2rem; color: #2563eb;"></i>
        </div>
        <h3 style="margin-bottom: 6px; color: #333; text-align: center;">Migrar Aluno de Turma</h3>
        <p style="color: #666; font-size: 0.9rem; text-align: center; margin-bottom: 18px;">
            Aluno: <strong id="migrateStudentName" style="color:#111;"></strong>
        </p>

        <form method="POST">
            <?php echo csrfField(); ?>
            <input type="hidden" name="action" value="migrate_student">
            <input type="hidden" name="origin_course_id" value="<?php echo $viewId; ?>">
            <input type="hidden" name="student_id" id="migrateStudentId" value="">

            <div class="form-group">
                <label style="font-weight: bold; color: #555; display:block; margin-bottom:6px;">Turma de Destino</label>
                <select name="target_course_id" class="form-control" required style="width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px;">
                    <option value="">-- Selecione a nova turma --</option>
                    <?php foreach($otherOpenCourses as $oc): ?>
                        <option value="<?php echo $oc['id']; ?>"><?php echo htmlspecialchars($oc['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="margin-top: 14px; background: #f8fafc; padding: 12px; border-radius: 8px; border: 1px solid #e2e8f0; display: flex; flex-direction: column; gap: 8px; font-size: 0.86rem; color: #334155;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0;">
                    <input type="checkbox" name="keep_financial" value="1" checked>
                    <span>Manter bolsa (%) e dia de vencimento na nova turma</span>
                </label>
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; margin:0;">
                    <input type="checkbox" name="move_open_payments" value="1" checked>
                    <span>Transferir cobranças em aberto desta turma para a nova</span>
                </label>
            </div>

            <div class="modal-actions" style="margin-top: 20px; display: flex; gap: 10px;">
                <button type="button" class="btn-save" style="background: #95a5a6; flex: 1;" onclick="document.getElementById('migrateModal').style.display='none'">Cancelar</button>
                <button type="submit" class="btn-save" style="background: #2563eb; flex: 1;">Confirmar Migração</button>
            </div>
        </form>
    </div>
</div>

<script>
    function openMigrateModal(studentId, studentName) {
        document.getElementById('migrateStudentId').value = studentId;
        document.getElementById('migrateStudentName').textContent = studentName;
        document.getElementById('migrateModal').style.display = 'flex';
    }
    function openBulkCertModal() {
        document.getElementById('bulkCertModal').style.display = 'flex';
        document.getElementById('checkBulkCert').checked = false;
        const btn = document.getElementById('btnConfirmBulkCert');
        btn.style.opacity = '0.6'; btn.style.pointerEvents = 'none'; btn.style.cursor = 'not-allowed'; btn.classList.add('btn-disabled');
    }

    function openTermModal() {
        document.getElementById('termModal').style.display = 'flex';
    }

    function toggleTermCourses(selectAll) {
        document.querySelectorAll('.term-course-chk').forEach(chk => {
            chk.checked = selectAll ? true : (chk.getAttribute('data-current') === '1');
        });
    }

    document.getElementById('checkBulkCert').addEventListener('change', function() {
        const btn = document.getElementById('btnConfirmBulkCert');
        if(this.checked) {
            btn.style.opacity = '1'; btn.style.pointerEvents = 'auto'; btn.style.cursor = 'pointer'; btn.classList.remove('btn-disabled');
        } else {
            btn.style.opacity = '0.6'; btn.style.pointerEvents = 'none'; btn.style.cursor = 'not-allowed'; btn.classList.add('btn-disabled');
        }
    });
</script>

<?php else: 
// ==========================================
// === MODO LISTAGEM ===
// ==========================================

$msg = '';
if (isset($_GET['msg'])) {
    if ($_GET['msg'] == 'deleted') {
        $msg = '<div class="alert alert-success">Curso excluído com sucesso! <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    } elseif ($_GET['msg'] == 'delete_blocked') {
        $msg = '<div class="alert alert-danger"><strong>Exclusão bloqueada por segurança:</strong> Este curso possui histórico financeiro (pagamentos pagos ou em aberto), matrículas, chamadas ou certificados. Para não perder esses dados, edite o curso e altere o status para <strong>Encerrado</strong>. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    } elseif ($_GET['msg'] == 'error') {
        $msg = '<div class="alert alert-danger">Erro ao processar a solicitação. <span class="alert-close" onclick="this.parentElement.remove();">&times;</span></div>';
    }
}

$search = isset($_GET['search']) ? cleanInput($_GET['search']) : '';
$filterTeacher = isset($_GET['teacher']) ? (int)$_GET['teacher'] : 0;
$filterCourseStatus = isset($_GET['status']) ? $_GET['status'] : '';
$where = "WHERE 1=1";
$params = [];

if ($search) { $where .= " AND (c.name LIKE :search OR c.description LIKE :search)"; $params[':search'] = "%$search%"; }
if ($filterTeacher) { $where .= " AND ct.teacherId = :tid"; $params[':tid'] = $filterTeacher; }
if ($filterCourseStatus !== '') { $where .= " AND c.status = :cst"; $params[':cst'] = $filterCourseStatus; }

$courseStats = ['ALL' => 0, 'Aberto' => 0, 'Encerrado' => 0];
try {
    foreach ($pdo->query("SELECT status, COUNT(*) as qty FROM courses GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $cs) {
        $q = (int)$cs['qty'];
        $courseStats['ALL'] += $q;
        if (isset($courseStats[$cs['status']])) $courseStats[$cs['status']] += $q;
    }
} catch (Exception $e) {}

try {
    $stmtProf = $pdo->query("SELECT id, firstName, lastName FROM users WHERE role IN ('teacher', 'admin', 'superadmin') ORDER BY firstName ASC");
    $allTeachers = $stmtProf->fetchAll();

    $sql = "SELECT c.*, GROUP_CONCAT(TRIM(CONCAT(u.firstName, ' ', COALESCE(u.lastName, ''))) ORDER BY ct.id ASC SEPARATOR '|||') as teachers_list
            FROM courses c 
            LEFT JOIN course_teachers ct ON c.id = ct.courseId
            LEFT JOIN users u ON ct.teacherId = u.id
            $where GROUP BY c.id ORDER BY c.id DESC";
            
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $courses = $stmt->fetchAll();
} catch (PDOException $e) {
    $courses = [];
}
?>

<div class="content-wrapper">
    <?php echo $msg; ?>

    <div class="page-header" style="margin-bottom: 18px;">
        <div class="page-title-group">
            <h3 style="margin: 0;">Cursos e Turmas</h3>
            <span class="badge-count" style="font-variant-numeric: tabular-nums;"><?php echo count($courses); ?></span>
        </div>
        <div style="display:flex; gap:10px; align-items:center;">
            <div class="view-toggles">
                <button class="view-btn active" id="btnGrid" onclick="switchView('grid')" title="Cards"><i class="fas fa-th-large"></i></button>
                <button class="view-btn" id="btnList" onclick="switchView('list')" title="Lista"><i class="fas fa-list"></i></button>
            </div>
            <a href="course_form.php" class="btn-save btn-primary" style="text-decoration:none;">
                <i class="fas fa-plus" style="margin-right:6px;"></i> Novo Curso
            </a>
        </div>
    </div>

    <div class="kpi-filter-grid">
        <a href="courses.php?teacher=<?php echo $filterTeacher; ?>&search=<?php echo urlencode($search); ?>" class="kpi-filter-card <?php echo ($filterCourseStatus === '') ? 'active' : ''; ?>">
            <div><div class="kf-label">Todos</div><div class="kf-count"><?php echo $courseStats['ALL']; ?></div></div>
            <div class="kf-icon" style="background:#f1f5f9; color:#334155;"><i class="fas fa-graduation-cap"></i></div>
        </a>
        <a href="courses.php?status=Aberto&teacher=<?php echo $filterTeacher; ?>&search=<?php echo urlencode($search); ?>" class="kpi-filter-card <?php echo ($filterCourseStatus === 'Aberto') ? 'active' : ''; ?>">
            <div><div class="kf-label">Abertos</div><div class="kf-count" style="color:#15803d;"><?php echo $courseStats['Aberto']; ?></div></div>
            <div class="kf-icon" style="background:#dcfce7; color:#15803d;"><i class="fas fa-door-open"></i></div>
        </a>
        <a href="courses.php?status=Encerrado&teacher=<?php echo $filterTeacher; ?>&search=<?php echo urlencode($search); ?>" class="kpi-filter-card <?php echo ($filterCourseStatus === 'Encerrado') ? 'active' : ''; ?>">
            <div><div class="kf-label">Encerrados</div><div class="kf-count" style="color:#475569;"><?php echo $courseStats['Encerrado']; ?></div></div>
            <div class="kf-icon" style="background:#f1f5f9; color:#475569;"><i class="fas fa-archive"></i></div>
        </a>
    </div>

    <form method="GET" action="" class="unified-filter-bar">
        <input type="hidden" name="status" value="<?php echo htmlspecialchars($filterCourseStatus); ?>">
        <div style="flex: 2; min-width: 220px; position: relative;">
            <i class="fas fa-search" style="position:absolute; left:12px; top:50%; transform:translateY(-50%); color:#94a3b8;"></i>
            <input type="text" name="search" class="form-control" placeholder="Buscar curso..." value="<?php echo htmlspecialchars($search); ?>" style="padding-left: 36px; width: 100%; box-sizing: border-box;">
        </div>
        <div style="flex: 1; min-width: 200px;">
            <select name="teacher" class="form-control" style="width: 100%;" onchange="this.form.submit()">
                <option value="0">Todos os Professores</option>
                <?php foreach ($allTeachers as $t): ?>
                    <option value="<?php echo $t['id']; ?>" <?php echo $filterTeacher == $t['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($t['firstName'] . ' ' . $t['lastName']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn-save btn-primary" style="padding: 9px 18px;">Filtrar</button>
        <?php if ($search || $filterTeacher || $filterCourseStatus !== ''): ?>
            <a href="courses.php" class="btn-save" style="background:#f1f5f9; color:#475569; text-decoration:none; padding: 9px 14px;"><i class="fas fa-times"></i> Limpar</a>
        <?php endif; ?>
    </form>

    <?php if (count($courses) == 0): ?>
        <div class="card-box" style="text-align: center; padding: 40px;"><p style="color: #999;">Nenhum curso encontrado.</p></div>
    <?php else: ?>
        <div id="viewGrid" class="stats-grid" style="grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));">
            <?php foreach ($courses as $c): 
                $profName = '<span style="color:orange">Sem professor</span>';
                if (!empty($c['teachers_list'])) {
                    $profsArray = explode('|||', $c['teachers_list']);
                    $safeProfs = array_map('htmlspecialchars', $profsArray);
                    $profName = implode(', ', $safeProfs);
                }
            ?>
                <div class="card-box" style="padding: 0; overflow: hidden; display: flex; flex-direction: column; cursor:pointer; transition: transform 0.2s;" onclick="window.location='?view=<?php echo $c['id']; ?>'">
                    <div style="height: 150px; overflow: hidden; background: #eee; position: relative;">
                        <?php if (!empty($c['thumbnail'])): ?><img src="<?php echo $c['thumbnail']; ?>" style="width: 100%; height: 100%; object-fit: cover;"><?php else: ?><div style="display: flex; align-items: center; justify-content: center; height: 100%; color: #aaa;"><i class="fas fa-image fa-3x"></i></div><?php endif; ?>
                        <span style="position: absolute; top: 10px; right: 10px; padding: 5px 10px; border-radius: 4px; font-size: 0.75rem; font-weight: bold; color: white; background: <?php echo ($c['status'] == 'Aberto' || $c['status'] == 'active') ? '#27ae60' : '#e74c3c'; ?>;"><?php echo ucfirst($c['status']); ?></span>
                    </div>
                    <div style="padding: 20px; flex-grow: 1; display: flex; flex-direction: column;">
                        <h4 style="margin: 0 0 10px 0; color: #2c3e50; font-size: 1.1rem;"><?php echo htmlspecialchars($c['name']); ?></h4>
                        <div style="font-size: 0.85rem; color: #555; margin-bottom: 15px;">
                            <div style="margin-bottom: 5px; line-height: 1.4;"><i class="fas fa-chalkboard-teacher"></i> <strong>Prof:</strong> <?php echo $profName; ?></div>
                            <div style="margin-top: 5px;"><i class="fas fa-tag"></i> <strong>R$</strong> <?php echo number_format($c['monthlyFee'], 2, ',', '.'); ?></div>
                        </div>
                        <div style="display: flex; gap: 10px; border-top: 1px solid #eee; padding-top: 15px; margin-top: auto;">
                            <a href="course_form.php?id=<?php echo $c['id']; ?>" onclick="event.stopPropagation();" style="flex: 1; text-align: center; color: #3498db; text-decoration: none; font-weight: bold; padding: 8px; border: 1px solid #3498db; border-radius: 4px; transition: 0.3s; font-size: 0.9rem;">Editar</a>
                            <button type="button" style="flex: 1; text-align: center; color: #e74c3c; background:white; cursor:pointer; font-weight: bold; padding: 8px; border: 1px solid #e74c3c; border-radius: 4px; transition: 0.3s; font-size: 0.9rem;" onclick="event.stopPropagation(); openDeleteModal(<?php echo $c['id']; ?>, '<?php echo htmlspecialchars(addslashes($c['name'])); ?>')">Excluir</button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
        <div id="viewList" class="courses-list-view" style="display:none; width: 100%; overflow-x: auto;">
            <table class="custom-table" style="min-width: 800px;">
                <thead><tr><th width="60">Img</th><th>Curso</th><th>Professores</th><th>Carga</th><th>Valor</th><th>Vagas</th><th>Status</th><th style="text-align: right;">Ações</th></tr></thead>
                <tbody>
                    <?php foreach ($courses as $c): 
                        $profName = '<span style="color:orange">Sem professor</span>';
                        if (!empty($c['teachers_list'])) { $profsArray = explode('|||', $c['teachers_list']); $safeProfs = array_map('htmlspecialchars', $profsArray); $profName = implode(', ', $safeProfs); }
                    ?>
                    <tr>
                        <td><?php if (!empty($c['thumbnail'])): ?><img src="<?php echo $c['thumbnail']; ?>" class="table-thumb"><?php else: ?><div class="table-thumb" style="display: flex; align-items: center; justify-content: center; color: #ccc;"><i class="fas fa-image"></i></div><?php endif; ?></td>
                        <td><a href="?view=<?php echo $c['id']; ?>" style="color:inherit; text-decoration:none;"><strong><?php echo htmlspecialchars($c['name']); ?></strong></a></td>
                        <td style="max-width: 200px; font-size: 0.9rem;"><?php echo $profName; ?></td>
                        <td><?php echo htmlspecialchars($c['carga_horaria'] ?? '-'); ?></td>
                        <td style="color: #27ae60; font-weight: bold;">R$ <?php echo number_format($c['monthlyFee'], 2, ',', '.'); ?></td>
                        <td><?php echo $c['totalSlots'] ? $c['totalSlots'] : '∞'; ?></td>
                        <td><span style="padding: 3px 8px; border-radius: 10px; font-size: 0.75rem; font-weight: bold; color: white; background: <?php echo ($c['status'] == 'Aberto' || $c['status'] == 'active') ? '#27ae60' : '#e74c3c'; ?>;"><?php echo ucfirst($c['status']); ?></span></td>
                        <td style="text-align: right; white-space: nowrap;">
                            <a href="?view=<?php echo $c['id']; ?>" style="color: #2c3e50; font-size: 1.1rem; text-decoration:none; margin-right:10px;" title="Ver Detalhes"><i class="fas fa-eye"></i></a>
                            <a href="course_form.php?id=<?php echo $c['id']; ?>" style="color: #3498db; font-size: 1.1rem; text-decoration:none;" title="Editar"><i class="fas fa-edit"></i></a>
                            <a href="#" style="color: #e74c3c; font-size: 1.1rem; text-decoration:none;" class="action-gap" title="Excluir" onclick="openDeleteModal(<?php echo $c['id']; ?>, '<?php echo htmlspecialchars(addslashes($c['name'])); ?>')"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div id="deleteModal" class="modal-overlay" style="display: none;">
    <div class="modal-content" style="width: 90%; max-width: 400px;">
        <div class="modal-title"><i class="fas fa-exclamation-triangle"></i> Atenção</div>
        <p>Você está prestes a excluir o curso:</p>
        <h4 id="deleteCourseName" style="color: #333; margin: 10px 0;"></h4>
        <p style="font-size: 0.9rem; color: #666; margin-top: 10px;">Isso apagará permanentemente o curso, matrículas e histórico financeiro associado. Essa ação é irreversível.</p>
        <div style="margin-top: 15px; text-align: left; background: #f9f9f9; padding: 10px; border-radius: 4px;">
            <label style="display: flex; align-items: center; cursor: pointer;">
                <input type="checkbox" id="confirmCheck" onchange="toggleDeleteButton()" style="margin-right: 10px; width: 18px; height: 18px;">
                <span style="font-size: 0.9rem;">Estou ciente e quero excluir.</span>
            </label>
        </div>
        <div class="modal-actions" style="margin-top: 20px;">
            <button class="btn-save" style="background: #95a5a6; flex: 1;" onclick="closeDeleteModal()">Cancelar</button>
            <a href="#" id="deleteLink" class="btn-save btn-disabled" style="background: #e74c3c; flex: 1; text-align: center;">Excluir</a>
        </div>
    </div>
</div>

<script>
    function switchView(viewType) {
        const grid = document.getElementById('viewGrid'); const list = document.getElementById('viewList');
        const btnGrid = document.getElementById('btnGrid'); const btnList = document.getElementById('btnList');
        if (!grid || !list) return;
        if (viewType === 'list') {
            grid.style.display = 'none'; list.style.display = 'block';
            btnGrid.classList.remove('active'); btnList.classList.add('active');
            localStorage.setItem('coursesViewMode', 'list');
        } else {
            grid.style.display = 'grid'; list.style.display = 'none';
            btnList.classList.remove('active'); btnGrid.classList.add('active');
            localStorage.setItem('coursesViewMode', 'grid');
        }
    }
    document.addEventListener('DOMContentLoaded', () => {
        const savedView = localStorage.getItem('coursesViewMode');
        if (savedView === 'list') switchView('list'); else switchView('grid');
    });

    function openDeleteModal(id, name) {
        const modal = document.getElementById('deleteModal');
        const nameSpan = document.getElementById('deleteCourseName');
        const btnDelete = document.getElementById('deleteLink');
        const checkbox = document.getElementById('confirmCheck');
        nameSpan.innerText = name;
        btnDelete.href = "course_delete.php?id=" + id;
        checkbox.checked = false;
        btnDelete.classList.add('btn-disabled'); btnDelete.style.pointerEvents = 'none'; btnDelete.style.opacity = '0.6';
        modal.style.display = 'flex';
    }
    function closeDeleteModal() { document.getElementById('deleteModal').style.display = 'none'; }
    function toggleDeleteButton() {
        const checkbox = document.getElementById('confirmCheck');
        const btnDelete = document.getElementById('deleteLink');
        if (checkbox.checked) { btnDelete.classList.remove('btn-disabled'); btnDelete.style.pointerEvents = 'auto'; btnDelete.style.opacity = '1';
        } else { btnDelete.classList.add('btn-disabled'); btnDelete.style.pointerEvents = 'none'; btnDelete.style.opacity = '0.6'; }
    }
    window.onclick = function(event) {
        const modal = document.getElementById('deleteModal');
        const bulkModal = document.getElementById('bulkCertModal');
        const termModal = document.getElementById('termModal');
        const migrateModal = document.getElementById('migrateModal');
        if (event.target == modal) closeDeleteModal();
        if (bulkModal && event.target == bulkModal) bulkModal.style.display = 'none';
        if (termModal && event.target == termModal) termModal.style.display = 'none';
        if (migrateModal && event.target == migrateModal) migrateModal.style.display = 'none';
    }
</script>

<?php include '../includes/admin_footer.php'; ?>