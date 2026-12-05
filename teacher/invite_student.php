<?php
// teacher/invite_student.php
$pageTitle = "Cadastrar / Convidar Aluno";
include '../includes/teacher_header.php';
require_once '../libs/phpqrcode/qrlib.php';

$teacherId = (int)$_SESSION['user_id'];
$selectedCourseId = isset($_GET['cid']) ? (int)$_GET['cid'] : 0;

// Busca turmas abertas do professor (ou todas abertas se for admin)
$sqlCourses = "SELECT DISTINCT c.id, c.name FROM courses c
               INNER JOIN course_teachers ct ON c.id = ct.courseId
               WHERE ct.teacherId = :tid AND c.status = 'Aberto'
               ORDER BY c.name ASC";
$stmtC = $pdo->prepare($sqlCourses);
$stmtC->execute([':tid' => $teacherId]);
$myCourses = $stmtC->fetchAll(PDO::FETCH_ASSOC);

// Se for admin/superadmin sem vínculo direto em course_teachers, mostra todas as turmas abertas
if (empty($myCourses) && in_array($_SESSION['user_role'], ['admin', 'superadmin'])) {
    $myCourses = $pdo->query("SELECT id, name FROM courses WHERE status = 'Aberto' ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Monta URL base dinâmica (funciona em localhost e produção)
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/');
$inviteUrl = $scheme . '://' . $host . $baseDir . '/register_invite.php?tid=' . $teacherId;
if ($selectedCourseId > 0) {
    $inviteUrl .= '&cid=' . $selectedCourseId;
}

// Gera QR Code em PNG base64 usando phpqrcode local
ob_start();
QRcode::png($inviteUrl, null, QR_ECLEVEL_M, 8, 2);
$qrPng = ob_get_clean();
$qrBase64 = 'data:image/png;base64,' . base64_encode($qrPng);

$selectedCourseName = 'Cadastro Geral na Escola';
foreach ($myCourses as $mc) {
    if ((int)$mc['id'] === $selectedCourseId) {
        $selectedCourseName = $mc['name'];
        break;
    }
}
?>

<style>
    .invite-container { max-width: 680px; margin: 0 auto; }
    .qr-showcase {
        background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px;
        padding: 28px 24px; text-align: center; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.05);
    }
    .qr-frame {
        display: inline-block; padding: 14px; background: #fff; border: 2px solid #e9d5ff;
        border-radius: 16px; margin: 16px 0;
    }
    .qr-frame img { width: 230px; height: 230px; display: block; }
    .invite-actions { display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; margin-top: 16px; }
    .btn-invite {
        display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px;
        border-radius: 8px; font-weight: 600; font-size: 0.9rem; border: none; cursor: pointer; text-decoration: none;
    }
    @media print {
        .sidebar, .top-bar, .no-print, #pwaInstallBanner { display: none !important; }
        .main-content, .content-wrapper, .page-container { margin: 0 !important; padding: 0 !important; }
        .qr-showcase { border: none; box-shadow: none; }
    }
</style>

<div class="page-container">
    <div class="invite-container">
        <div class="section-header no-print" style="margin-top:0;">
            <h3 class="section-title"><i class="fas fa-qrcode" style="color: var(--primary-color);"></i> Cadastro Rápido de Aluno</h3>
        </div>

        <div class="card-box no-print" style="margin-bottom: 18px; padding: 18px;">
            <form method="GET" style="display:flex; flex-wrap:wrap; gap:12px; align-items:flex-end;">
                <div style="flex:1; min-width:220px;">
                    <label style="display:block; font-size:0.84rem; font-weight:700; color:#475569; margin-bottom:6px;">
                        Vincular aluno automaticamente à turma:
                    </label>
                    <select name="cid" onchange="this.form.submit()" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.95rem;">
                        <option value="0" <?php echo ($selectedCourseId === 0) ? 'selected' : ''; ?>>Apenas cadastro na escola (sem turma específica)</option>
                        <?php foreach ($myCourses as $c): ?>
                            <option value="<?php echo $c['id']; ?>" <?php echo ($selectedCourseId === (int)$c['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($c['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>

        <div class="qr-showcase">
            <span style="background:#f3e8ff; color:#7e22ce; padding:5px 12px; border-radius:999px; font-size:0.8rem; font-weight:700;">
                <?php echo htmlspecialchars($selectedCourseName); ?>
            </span>
            <h3 style="margin:12px 0 6px 0; color:#0f172a;">Peça para o aluno apontar a câmera</h3>
            <p style="margin:0; color:#64748b; font-size:0.9rem;">
                Ao escanear o QR Code abaixo, o aluno preenche os dados básicos e já entra direto no Portal do Aluno.
            </p>

            <div class="qr-frame">
                <img src="<?php echo $qrBase64; ?>" alt="QR Code de Cadastro">
            </div>

            <div class="no-print" style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px 12px; font-size:0.8rem; color:#475569; word-break:break-all; margin-bottom:10px;">
                <span id="inviteUrlText"><?php echo htmlspecialchars($inviteUrl); ?></span>
            </div>

            <div class="invite-actions no-print">
                <button type="button" class="btn-invite" style="background:var(--primary-color); color:#fff;" onclick="copyInviteLink(this)">
                    <i class="fas fa-copy"></i> Copiar Link
                </button>
                <a href="https://wa.me/?text=<?php echo urlencode("Olá! Faça seu cadastro na nossa escola por este link: " . $inviteUrl); ?>" target="_blank" class="btn-invite" style="background:#16a34a; color:#fff;">
                    <i class="fab fa-whatsapp"></i> Enviar no WhatsApp
                </a>
                <button type="button" class="btn-invite" style="background:#f1f5f9; color:#334155;" onclick="window.print()">
                    <i class="fas fa-print"></i> Imprimir
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function copyInviteLink(btn) {
    const url = document.getElementById('inviteUrlText').textContent.trim();
    navigator.clipboard.writeText(url).then(() => {
        const orig = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-check"></i> Copiado!';
        setTimeout(() => { btn.innerHTML = orig; }, 2000);
    });
}
</script>

<?php include '../includes/teacher_footer.php'; ?>
