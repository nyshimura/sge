<?php
// admin/system_settings.php

// 1. INICIALIZAÇÃO
ob_start(); 
session_start();

require_once '../config/database.php';
include '../includes/admin_header.php';

// Garante permissão
checkRole(['admin', 'superadmin']);

// Inclui a lógica de renovação anual e schema do calendário
require_once '../includes/annual_renewal_logic.php';
require_once '../includes/schema_upgrade.php';
require_once '../includes/financial_helpers.php';
ensureAcademicCalendarSchema($pdo);
sge_ensure_financial_schema($pdo);

$msg = '';
$renewalResult = null; // Variável exclusiva para o Modal

// --- 2. PROCESSAMENTO DE REQUISIÇÕES ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    
    // A. Adicionar Recesso
    if (isset($_POST['add_recess'])) {
        $rName = $_POST['recess_name']; $rStart = $_POST['recess_start']; $rEnd = $_POST['recess_end'];
        if (!empty($rName) && !empty($rStart) && !empty($rEnd)) {
            try {
                $stmt = $pdo->prepare("INSERT INTO school_recess (name, start_date, end_date) VALUES (:name, :start, :end)");
                $stmt->execute([':name' => $rName, ':start' => $rStart, ':end' => $rEnd]);
                $msg = '<div class="alert alert-success">Recesso adicionado!</div>';
            } catch (PDOException $e) { $msg = '<div class="alert alert-danger">Erro: ' . $e->getMessage() . '</div>'; }
        }
    }
    
    // B. Excluir Recesso
    elseif (isset($_POST['delete_recess_id'])) {
        try {
            $pdo->prepare("DELETE FROM school_recess WHERE id = ?")->execute([(int)$_POST['delete_recess_id']]);
            $msg = '<div class="alert alert-success">Recesso removido!</div>';
        } catch (PDOException $e) { $msg = '<div class="alert alert-danger">Erro: ' . $e->getMessage() . '</div>'; }
    }

    // B2. Salvar Calendário do Ano Letivo Ativo
    elseif (isset($_POST['save_academic_calendar'])) {
        try {
            $aYear = !empty($_POST['active_academic_year']) ? (int)$_POST['active_academic_year'] : (int)date('Y');
            $yStart = !empty($_POST['academic_year_start']) ? $_POST['academic_year_start'] : null;
            $yEnd   = !empty($_POST['academic_year_end']) ? $_POST['academic_year_end'] : null;
            $s1End  = !empty($_POST['semester1_end']) ? $_POST['semester1_end'] : null;
            $s2Start = !empty($_POST['semester2_start']) ? $_POST['semester2_start'] : null;

            $stmtCal = $pdo->prepare("
                UPDATE system_settings 
                SET active_academic_year = ?, academic_year_start = ?, academic_year_end = ?, semester1_end = ?, semester2_start = ?
                WHERE id = 1
            ");
            $stmtCal->execute([$aYear, $yStart, $yEnd, $s1End, $s2Start]);
            $msg = '<div class="alert alert-success">Calendário do Ano Letivo salvo! Os professores já seguirão estas datas no Planejamento.</div>';
        } catch (PDOException $e) {
            $msg = '<div class="alert alert-danger">Erro ao salvar calendário: ' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    }

    // B3. Gerenciar Categorias Financeiras
    elseif (isset($_POST['fin_cat_action'])) {
        $fcAct = $_POST['fin_cat_action'];
        try {
            if ($fcAct === 'add') {
                $fcType = ($_POST['fin_cat_type'] ?? 'expense') === 'cash_inflow' ? 'cash_inflow' : 'expense';
                $fcName = trim($_POST['fin_cat_name'] ?? '');
                if ($fcName !== '') {
                    $stFc = $pdo->prepare("INSERT IGNORE INTO financial_categories (type, name, active) VALUES (?, ?, 1)");
                    $stFc->execute([$fcType, $fcName]);
                    $msg = '<div class="alert alert-success">Categoria "' . htmlspecialchars($fcName) . '" adicionada!</div>';
                }
            } elseif ($fcAct === 'toggle') {
                $fcId = (int)($_POST['fin_cat_id'] ?? 0);
                if ($fcId > 0) {
                    $pdo->prepare("UPDATE financial_categories SET active = IF(active = 1, 0, 1) WHERE id = ?")->execute([$fcId]);
                    $msg = '<div class="alert alert-success">Status da categoria atualizado!</div>';
                }
            } elseif ($fcAct === 'delete') {
                $fcId = (int)($_POST['fin_cat_id'] ?? 0);
                if ($fcId > 0) {
                    $pdo->prepare("DELETE FROM financial_categories WHERE id = ?")->execute([$fcId]);
                    $msg = '<div class="alert alert-success">Categoria removida!</div>';
                }
            }
        } catch (PDOException $e) {
            $msg = '<div class="alert alert-danger">Erro ao gerenciar categoria: ' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    }

    // C. GERAR NOVO ANO LETIVO (Totalmente Isolado)
    elseif (isset($_POST['action']) && $_POST['action'] === 'generate_year') {
        $targetYear = (int)$_POST['renew_year'];
        $renewalResult = generateAnnualInvoices($pdo, $targetYear);
    }

    // D. SALVAR CONFIGURAÇÕES GERAIS
    elseif (isset($_POST['action']) && $_POST['action'] === 'save_settings') {
        try {
            // 1. Atualiza System Settings (Configurações Gerais)
            $fields = [
                'site_url', 'language', 'timeZone', 'currencySymbol',
                'smtpServer', 'smtpPort', 'smtpUser', 'smtpPass', 
                'email_approval_subject', 'email_approval_body', 
                'email_reset_subject', 'email_reset_body',
                'email_reminder_subject', 'email_reminder_body',
                
                // Contratos
                'enrollmentContractText', 
                'term_text_adult', 
                'term_text_minor', 
                'certificate_template_text', 
                'imageTermsText', 
                
                'geminiApiKey', 'geminiApiEndpoint',
                'dbHost', 'dbUser', 'dbPass', 'dbName', 'dbPort',
                
                // Pagamentos (APIs)
                'mp_public_key', 'mp_access_token', 'mp_client_id', 'mp_client_secret',
                'inter_client_id', 'inter_client_secret'
            ];
            
            $sql = "UPDATE system_settings SET ";
            $params = [];
            foreach ($fields as $field) { $sql .= "$field = :$field, "; $params[":$field"] = $_POST[$field] ?? ''; }
            
            // Checkboxes
            $sql .= "enableTerminationFine = :enableTerminationFine, ";
            $params[':enableTerminationFine'] = isset($_POST['enableTerminationFine']) ? 1 : 0;
            
            $sql .= "mp_active = :mp_active, ";
            $params[':mp_active'] = isset($_POST['mp_active']) ? 1 : 0;

            $sql .= "inter_active = :inter_active, ";
            $params[':inter_active'] = isset($_POST['inter_active']) ? 1 : 0;

            $sql .= "inter_sandbox = :inter_sandbox, ";
            $params[':inter_sandbox'] = isset($_POST['inter_sandbox']) ? 1 : 0;

            // Campos Numéricos
            $sql .= "terminationFineMonths = :terminationFineMonths, ";
            $params[':terminationFineMonths'] = (int)($_POST['terminationFineMonths'] ?? 0);
            
            $sql .= "defaultDueDay = :defaultDueDay, ";
            $params[':defaultDueDay'] = (int)($_POST['defaultDueDay'] ?? 10);
            
            $sql .= "reminderDaysBefore = :reminderDaysBefore "; 
            $params[':reminderDaysBefore'] = (int)($_POST['reminderDaysBefore'] ?? 3);

            // Upload Imagem Certificado (Visual)
            if (isset($_FILES['certificate_bg']) && $_FILES['certificate_bg']['error'] == 0) {
                $allowed = ['jpg', 'jpeg', 'png'];
                $ext = strtolower(pathinfo($_FILES['certificate_bg']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, $allowed)) {
                    $data = file_get_contents($_FILES['certificate_bg']['tmp_name']);
                    $sql .= ", certificate_background_image = :cert_img";
                    $params[':cert_img'] = 'data:image/' . $ext . ';base64,' . base64_encode($data);
                }
            }

            // --- UPLOAD CERTIFICADOS INTER (CRT, KEY e WEBHOOK CA) ---
            $certDir = __DIR__ . '/../certs/';
            if (!is_dir($certDir)) mkdir($certDir, 0755, true);

            $ambiente = isset($_POST['inter_sandbox']) ? 'Sandbox' : 'Prod';

            // Arquivo .crt (Aplicação)
            if (isset($_FILES['inter_cert_file']) && $_FILES['inter_cert_file']['error'] == 0) {
                $fName = 'Inter_' . $ambiente . '_' . time() . '.crt'; 
                if (move_uploaded_file($_FILES['inter_cert_file']['tmp_name'], $certDir . $fName)) {
                    $sql .= ", inter_cert_file = :inter_crt";
                    $params[':inter_crt'] = $fName;
                }
            }
            // Arquivo .key (Chave Privada)
            if (isset($_FILES['inter_key_file']) && $_FILES['inter_key_file']['error'] == 0) {
                $fName = 'Inter_' . $ambiente . '_' . time() . '.key';
                if (move_uploaded_file($_FILES['inter_key_file']['tmp_name'], $certDir . $fName)) {
                    $sql .= ", inter_key_file = :inter_key";
                    $params[':inter_key'] = $fName;
                }
            }
            // Arquivo ca.crt (Webhook)
            if (isset($_FILES['inter_webhook_crt']) && $_FILES['inter_webhook_crt']['error'] == 0) {
                $fName = 'Inter_Webhook_CA_' . time() . '.crt';
                if (move_uploaded_file($_FILES['inter_webhook_crt']['tmp_name'], $certDir . $fName)) {
                    $sql .= ", inter_webhook_crt = :webhook_crt";
                    $params[':webhook_crt'] = $fName;
                }
            }

            $sql .= " WHERE id = 1"; 
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            // 2. Atualiza School Profile (Chave Pix Manual)
            if (isset($_POST['manual_pix_key'])) {
                $updSchool = $pdo->prepare("UPDATE school_profile SET pixKey = ? WHERE id = 1");
                $updSchool->execute([$_POST['manual_pix_key']]);
            }

            $msg = '<div class="alert alert-success">Configurações salvas com sucesso!</div>';
        } catch (PDOException $e) { $msg = '<div class="alert alert-danger">Erro: ' . $e->getMessage() . '</div>'; }
    }
}

// Carregar Dados
$settings = $pdo->query("SELECT * FROM system_settings WHERE id = 1")->fetch();
if (!$settings) {
    $pdo->query("INSERT INTO system_settings (id, site_url) VALUES (1, 'http://localhost')");
    $settings = $pdo->query("SELECT * FROM system_settings WHERE id = 1")->fetch();
}

$schoolProfile = $pdo->query("SELECT * FROM school_profile WHERE id = 1")->fetch();
$recessList = $pdo->query("SELECT * FROM school_recess ORDER BY start_date DESC")->fetchAll();
try {
    $idCardTemplates = $pdo->query("SELECT id, name FROM id_card_templates ORDER BY name ASC")->fetchAll();
} catch (Exception $e) { $idCardTemplates = []; }

// Placeholders
$placeholders = [
    'email_approval' => ['Geral' => ['{{aluno_nome}}', '{{responsavel_nome}}', '{{curso_nome}}', '{{link_contrato}}']],
    'email_reset' => ['Geral' => ['{{user_name}}', '{{reset_link}}']],
    'email_finance' => ['Geral' => ['{{aluno_nome}}', '{{responsavel_nome}}', '{{curso_nome}}', '{{valor}}', '{{vencimento}}', '{{pix_copia_cola}}']],
    'contract' => ['Geral' => [
        '{{aluno_nome}}', '{{aluno_cpf}}', '{{aluno_rg}}', '{{aluno_endereco}}',
        '{{responsavel_nome}}', '{{responsavel_cpf}}', '{{responsavel_rg}}',
        '{{contratante_nome}}', '{{contratante_cpf}}', '{{contratante_rg}}', '{{contratante_endereco}}',
        '{{curso_nome}}', '{{curso_mensalidade}}', '{{vencimento_dia}}', '{{clausula_financeira}}',
        '{{escola_nome}}', '{{escola_cnpj}}', '{{data_atual_extenso}}'
    ]],
    'certificate' => ['Geral' => [
        '{{aluno_nome}}', '{{aluno_cpf}}', '{{aluno_rg}}',
        '{{curso_nome}}', '{{curso_carga_horaria}}', '{{professor_nome}}',
        '{{escola_nome}}', '{{escola_cnpj}}', '{{data_conclusao}}', '{{data_emissao_extenso}}'
    ]]
];

function renderToolbar($targetId, $placeholderGroup = '') {
    global $placeholders;
    echo '<div class="rich-editor-shell" data-target="' . htmlspecialchars($targetId) . '">';
    echo '<div class="editor-toolbar">
            <button type="button" class="editor-btn" title="Negrito" onclick="execRichCmd(\''.$targetId.'\', \'bold\')"><b>B</b></button>
            <button type="button" class="editor-btn" title="Itálico" onclick="execRichCmd(\''.$targetId.'\', \'italic\')"><i>I</i></button>
            <button type="button" class="editor-btn" title="Sublinhado" onclick="execRichCmd(\''.$targetId.'\', \'underline\')"><u>U</u></button>
            <span class="toolbar-sep"></span>
            <button type="button" class="editor-btn" title="Título H2" onclick="execRichBlock(\''.$targetId.'\', \'H2\')">H2</button>
            <button type="button" class="editor-btn" title="Subtítulo H3" onclick="execRichBlock(\''.$targetId.'\', \'H3\')">H3</button>
            <button type="button" class="editor-btn" title="Parágrafo" onclick="execRichBlock(\''.$targetId.'\', \'P\')">P</button>
            <span class="toolbar-sep"></span>
            <button type="button" class="editor-btn" title="Lista com marcadores" onclick="execRichCmd(\''.$targetId.'\', \'insertUnorderedList\')"><i class="fas fa-list-ul"></i></button>
            <button type="button" class="editor-btn" title="Lista numerada" onclick="execRichCmd(\''.$targetId.'\', \'insertOrderedList\')"><i class="fas fa-list-ol"></i></button>
            <span class="toolbar-sep"></span>
            <button type="button" class="editor-btn" title="Alinhar à esquerda" onclick="execRichCmd(\''.$targetId.'\', \'justifyLeft\')"><i class="fas fa-align-left"></i></button>
            <button type="button" class="editor-btn" title="Centralizar" onclick="execRichCmd(\''.$targetId.'\', \'justifyCenter\')"><i class="fas fa-align-center"></i></button>
            <button type="button" class="editor-btn" title="Justificar" onclick="execRichCmd(\''.$targetId.'\', \'justifyFull\')"><i class="fas fa-align-justify"></i></button>
            <span class="toolbar-sep"></span>
            <button type="button" class="editor-btn" title="Quebra de linha" onclick="insertTagAtCursor(\''.$targetId.'\', \'<br>\')">BR</button>
            <button type="button" class="editor-btn" title="Limpar formatação" onclick="execRichCmd(\''.$targetId.'\', \'removeFormat\')"><i class="fas fa-eraser"></i></button>
            <button type="button" class="editor-btn editor-mode-btn" id="modeBtn_'.$targetId.'" onclick="toggleEditorMode(\''.$targetId.'\')" title="Alternar entre Editor Visual e Código HTML" style="margin-left:auto;">
                <i class="fas fa-code"></i> HTML
            </button>
          </div>';
    if ($placeholderGroup !== '' && !empty($placeholders[$placeholderGroup]['Geral'])) {
        echo '<div class="placeholder-bar">
                <span class="placeholder-bar-label"><i class="fas fa-tags"></i> Variáveis (clique para inserir):</span>
                <div class="placeholder-chips">';
        foreach ($placeholders[$placeholderGroup]['Geral'] as $tag) {
            $safeTag = htmlspecialchars($tag, ENT_QUOTES);
            echo '<button type="button" class="placeholder-chip" onclick="insertTagAtCursor(\''.$targetId.'\', \''.$safeTag.'\')" title="Inserir '.$safeTag.'">'.$safeTag.'</button>';
        }
        echo '</div></div>';
    }
    echo '<div id="visual_'.$targetId.'" class="rich-visual-box" contenteditable="true" spellcheck="true"></div>';
    echo '</div>';
}
?>

<div class="content-wrapper">
    <div class="page-header" style="margin-bottom: 18px;">
        <div class="page-title-group">
            <h3 style="margin:0;">Configurações do Sistema</h3>
        </div>
    </div>

    <?php echo $msg; ?>

    <div class="settings-tabs">
        <button class="settings-tab-link active" onclick="openTab(event, 'tab-geral')"><i class="fas fa-sliders-h"></i> Geral</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-calendario')"><i class="far fa-calendar-alt"></i> Calendário</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-email')"><i class="fas fa-envelope"></i> E-mail</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-docs')"><i class="fas fa-file-contract"></i> Docs</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-fin')"><i class="fas fa-wallet"></i> Financeiro</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-pagamentos')"><i class="fas fa-hand-holding-usd"></i> Pagamentos</button>
        <button class="settings-tab-link" onclick="openTab(event, 'tab-system')"><i class="fas fa-sync"></i> Sistema</button>
    </div>

    <form method="POST" action="" enctype="multipart/form-data">
        <input type="hidden" name="action" value="save_settings">
        
        <div id="tab-geral" class="tab-content active">
            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-globe"></i> Dados Básicos</h4>
                <div class="settings-grid"> <div class="span-2">
                        <div class="form-group">
                            <label>URL do Sistema</label>
                            <input type="text" name="site_url" class="form-control" value="<?php echo htmlspecialchars($settings['site_url']); ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Idioma</label>
                        <select name="language" class="form-control">
                            <option value="pt-BR" <?php echo $settings['language']=='pt-BR'?'selected':''; ?>>Português (BR)</option>
                            <option value="en-US" <?php echo $settings['language']=='en-US'?'selected':''; ?>>English (US)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Fuso Horário</label>
                        <input type="text" name="timeZone" class="form-control" value="<?php echo htmlspecialchars($settings['timeZone']); ?>">
                    </div>
                    <div class="form-group">
                        <label>Moeda</label>
                        <input type="text" name="currencySymbol" class="form-control" value="<?php echo htmlspecialchars($settings['currencySymbol']); ?>">
                    </div>

                </div>
                <div style="text-align: right;">
                    <button type="submit" class="btn-save btn-primary">Salvar Alterações</button>
                </div>
            </div>
        </div>

        <div id="tab-email" class="tab-content">
            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-server"></i> Servidor SMTP</h4>
                <div class="settings-grid">
                    <div class="form-group">
                        <label>Host SMTP</label>
                        <input type="text" name="smtpServer" class="form-control" value="<?php echo htmlspecialchars($settings['smtpServer']); ?>" placeholder="smtp.gmail.com">
                    </div>
                    <div class="form-group">
                        <label>Porta</label>
                        <input type="number" name="smtpPort" class="form-control" value="<?php echo htmlspecialchars($settings['smtpPort']); ?>" placeholder="587">
                    </div>
                    <div class="form-group">
                        <label>Usuário / E-mail</label>
                        <input type="text" name="smtpUser" class="form-control" value="<?php echo htmlspecialchars($settings['smtpUser']); ?>">
                    </div>
                    <div class="form-group">
                        <label>Senha</label>
                        <input type="password" name="smtpPass" class="form-control" value="<?php echo htmlspecialchars($settings['smtpPass']); ?>">
                    </div>
                </div>
            </div>

            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-envelope-open-text"></i> Modelos de E-mail</h4>
                
                <div class="form-group" style="margin-bottom: 20px;">
                    <label style="font-weight:bold; color:#3498db;">Aprovação de Matrícula - Assunto</label>
                    <input type="text" name="email_approval_subject" class="form-control" value="<?php echo htmlspecialchars($settings['email_approval_subject']); ?>">
                </div>
                <div class="form-group">
                    <label>Mensagem</label>
                    <?php renderToolbar('email_approval_body'); ?>
                    <textarea id="email_approval_body" name="email_approval_body" class="form-control has-toolbar" style="height:150px;"><?php echo htmlspecialchars($settings['email_approval_body']); ?></textarea>
                </div>

                <hr style="border:0; border-top:1px solid #eee; margin: 20px 0;">

                <div class="form-group" style="margin-bottom: 20px;">
                    <label style="font-weight:bold; color:#3498db;">Recuperação de Senha - Assunto</label>
                    <input type="text" name="email_reset_subject" class="form-control" value="<?php echo htmlspecialchars($settings['email_reset_subject']); ?>">
                </div>
                <div class="form-group">
                    <label>Mensagem</label>
                    <?php renderToolbar('email_reset_body'); ?>
                    <textarea id="email_reset_body" name="email_reset_body" class="form-control has-toolbar" style="height:150px;"><?php echo htmlspecialchars($settings['email_reset_body']); ?></textarea>
                </div>

                <div style="text-align: right; margin-top: 15px;">
                    <button type="submit" class="btn-save btn-primary">Salvar E-mails</button>
                </div>
            </div>
        </div>

        <div id="tab-docs" class="tab-content">
            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-file-signature"></i> Contrato de Matrícula (Geral)</h4>
                <div class="form-group">
                    <?php renderToolbar('enrollmentContractText', 'contract'); ?>
                    <textarea id="enrollmentContractText" name="enrollmentContractText" class="form-control has-toolbar rich-source-textarea" style="height: 300px; display:none;"><?php echo htmlspecialchars($settings['enrollmentContractText']); ?></textarea>
                </div>
            </div>

            <div class="section-block" style="margin-top: 20px;">
                <h4 class="section-title"><i class="fas fa-camera"></i> Termos de Uso de Imagem</h4>
                <div class="settings-grid">
                    <div class="span-2">
                        <div class="form-group">
                            <label style="font-weight:bold; color:#15803d;">Para Alunos Maiores (+18)</label>
                            <?php renderToolbar('term_text_adult', 'contract'); ?>
                            <textarea id="term_text_adult" name="term_text_adult" class="form-control has-toolbar rich-source-textarea" style="height: 220px; display:none;"><?php echo htmlspecialchars($settings['term_text_adult'] ?? ''); ?></textarea>
                        </div>
                    </div>
                    <div class="span-2">
                        <div class="form-group">
                            <label style="font-weight:bold; color:#b45309;">Para Alunos Menores (-18)</label>
                            <?php renderToolbar('term_text_minor', 'contract'); ?>
                            <textarea id="term_text_minor" name="term_text_minor" class="form-control has-toolbar rich-source-textarea" style="height: 220px; display:none;"><?php echo htmlspecialchars($settings['term_text_minor'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>
            </div>

            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-certificate"></i> Certificado</h4>
                <div class="settings-grid">
                    <div class="span-2">
                        <div class="form-group">
                            <label>Texto Padrão</label>
                            <?php renderToolbar('certificate_template_text', 'certificate'); ?>
                            <textarea id="certificate_template_text" name="certificate_template_text" class="form-control has-toolbar rich-source-textarea" style="height:180px; display:none;"><?php echo htmlspecialchars($settings['certificate_template_text']); ?></textarea>
                        </div>
                    </div>
                    <div class="span-2">
                        <div class="form-group">
                            <label>Imagem de Fundo (A4 Paisagem)</label>
                            <?php if (!empty($settings['certificate_background_image'])): ?>
                                <br><img src="<?php echo $settings['certificate_background_image']; ?>" style="height: 60px; border:1px solid #ccc; margin-bottom:5px;">
                            <?php endif; ?>
                            <input type="file" name="certificate_bg" class="form-control" accept="image/*">
                        </div>
                    </div>
                </div>
                <div style="text-align: right; margin-top: 15px;">
                    <button type="submit" class="btn-save btn-primary">Salvar Documentos</button>
                </div>
            </div>
        </div>

        <div id="tab-fin" class="tab-content">
            <div class="section-block">
                <h4 class="section-title"><i class="fas fa-coins"></i> Regras de Cobrança</h4>
                <div class="settings-grid">
                    <div class="form-group">
                        <label>Dia de Vencimento Padrão</label>
                        <input type="number" name="defaultDueDay" class="form-control" value="<?php echo $settings['defaultDueDay']; ?>" min="1" max="31">
                    </div>
                    <div class="form-group">
                        <label>Dias para Lembrete (Antes)</label>
                        <input type="number" name="reminderDaysBefore" class="form-control" value="<?php echo $settings['reminderDaysBefore']; ?>">
                    </div>
                    <div class="form-group">
                        <label>Meses p/ Multa Cancelamento</label>
                        <input type="number" name="terminationFineMonths" class="form-control" value="<?php echo $settings['terminationFineMonths']; ?>">
                    </div>
                    <div class="form-group" style="display: flex; align-items: flex-end; padding-bottom: 10px;">
                        <label style="cursor:pointer; display: flex; align-items: center; gap: 8px;">
                            <input type="checkbox" name="enableTerminationFine" value="1" <?php echo $settings['enableTerminationFine'] ? 'checked' : ''; ?> style="width:20px; height:20px;">
                            <span>Habilitar Multa Automática</span>
                        </label>
                    </div>
                </div>
                
                <hr style="margin:25px 0; border:0; border-top:1px solid #eee;">
                <h4 class="section-title"><i class="fas fa-envelope-open-text"></i> Personalizar E-mail de Cobrança</h4>
                
                <div class="form-group">
                    <label style="font-weight:bold; color:#3498db;">Assunto do E-mail</label>
                    <input type="text" name="email_reminder_subject" class="form-control" value="<?php echo htmlspecialchars($settings['email_reminder_subject']); ?>">
                </div>

                <div class="form-group">
                    <label>Corpo do E-mail</label>
                    <div style="margin-bottom:10px; font-size:0.85rem; color:#666;">
                        <strong>Tags disponíveis:</strong>
                        <?php foreach ($placeholders['email_finance']['Geral'] as $tag): ?>
                            <span style="background:#eee; padding:2px 6px; border-radius:4px; margin-right:5px; cursor:pointer;" onclick="insertTagAtCursor('email_reminder_body', '<?php echo $tag; ?>')" title="Inserir <?php echo $tag; ?>"><?php echo $tag; ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php renderToolbar('email_reminder_body'); ?>
                    <textarea id="email_reminder_body" name="email_reminder_body" class="form-control has-toolbar" style="height:200px;"><?php echo htmlspecialchars($settings['email_reminder_body']); ?></textarea>
                </div>
            </div>

            <div class="section-block highlight-card" style="margin-top: 20px;">
                <h4 class="section-title" style="color:#2c3e50; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                    <span><i class="fas fa-calendar-check" style="color: #2563eb;"></i> Virada de Ano Letivo &amp; Renovação Financeira</span>
                </h4>
                <p style="font-size:0.9rem; color:#475569; margin: 8px 0 14px 0;">
                    Encerre matrículas de quem não vai continuar (sem multa, preservando cobranças em aberto) e gere as mensalidades do próximo ano por curso ou para todos de uma vez.
                </p>
                <a href="academic_closing.php" class="btn-save" style="background:#2563eb; color:#fff; text-decoration:none; display:inline-flex; align-items:center; gap:8px;">
                    <i class="fas fa-arrow-right"></i> Abrir Virada de Ano Letivo
                </a>
            </div>
            <div style="text-align: right; margin-top: 15px;">
                <button type="submit" class="btn-save btn-primary">Salvar Regras</button>
            </div>
        </div>

        <div id="tab-pagamentos" class="tab-content">
            
            <div class="section-block" style="border-left: 4px solid #ff7900; background-color: #fffaf0;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <h4 class="section-title" style="color:#ff7900; margin:0;"><i class="fas fa-university"></i> Banco Inter (API v2)</h4>
                        
                        <label class="switch-label" style="font-size:0.8rem; margin-left: 15px;">
                            <input type="checkbox" name="inter_sandbox" value="1" <?php echo $settings['inter_sandbox'] ? 'checked' : ''; ?>>
                            <span class="slider-round" style="width:34px; height:20px;"></span> 
                            <span style="margin-left: 5px; color: #d35400;">Modo Sandbox (Teste)</span>
                        </label>
                        <style>
                            input:checked + .slider-round[style*="width:34px"] { background-color: #e67e22; }
                            input:checked + .slider-round[style*="width:34px"]:before { transform: translateX(14px); }
                        </style>
                    </div>

                    <label class="switch-label">
                        <input type="checkbox" id="check_inter" name="inter_active" value="1" <?php echo $settings['inter_active'] ? 'checked' : ''; ?> onchange="togglePaymentGateway('inter')">
                        <span class="slider-round"></span>
                        <span style="margin-left: 5px;">Ativar Integração</span>
                    </label>
                </div>
                <hr>
                <div class="settings-grid">
                    <div class="form-group"><label>Client ID</label><input type="text" name="inter_client_id" class="form-control" value="<?php echo htmlspecialchars($settings['inter_client_id'] ?? ''); ?>"></div>
                    <div class="form-group"><label>Client Secret</label><input type="password" name="inter_client_secret" class="form-control" value="<?php echo htmlspecialchars($settings['inter_client_secret'] ?? ''); ?>"></div>
                    
                    <div class="form-group">
                        <label>Certificado (.crt)</label>
                        <?php if(!empty($settings['inter_cert_file'])): ?> <small style="color:green;"><i class="fas fa-check"></i> Enviado</small> <?php endif; ?>
                        <input type="file" name="inter_cert_file" class="form-control" accept=".crt">
                    </div>
                    <div class="form-group">
                        <label>Chave (.key)</label>
                        <?php if(!empty($settings['inter_key_file'])): ?> <small style="color:green;"><i class="fas fa-check"></i> Enviado</small> <?php endif; ?>
                        <input type="file" name="inter_key_file" class="form-control" accept=".key">
                    </div>
                    
                    <div class="form-group span-2">
                        <label>Certificado Webhook (ca.crt) <small style="font-weight:normal; color:#666;">(Opcional para mTLS)</small></label>
                        <?php if(!empty($settings['inter_webhook_crt'])): ?> <small style="color:green;"><i class="fas fa-check"></i> Enviado</small> <?php endif; ?>
                        <input type="file" name="inter_webhook_crt" class="form-control" accept=".crt">
                    </div>
                </div>
                <small style="color:#d35400;">* Ao trocar entre Sandbox e Produção, lembre-se de atualizar o Client ID, Secret e reenviar os certificados.</small>
            </div>

            <div class="section-block" style="border-left: 4px solid #009ee3; background-color: #f0faff; margin-top: 20px;">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <h4 class="section-title" style="color:#009ee3; margin:0;"><i class="fas fa-handshake"></i> Mercado Pago</h4>
                    <label class="switch-label">
                        <input type="checkbox" id="check_mp" name="mp_active" value="1" <?php echo $settings['mp_active'] ? 'checked' : ''; ?> onchange="togglePaymentGateway('mp')">
                        <span class="slider-round"></span>
                        <span style="margin-left: 5px;">Ativar Integração</span>
                    </label>
                </div>
                <hr>
                <div class="settings-grid">
                    <div class="form-group"><label>Public Key</label><input type="text" name="mp_public_key" class="form-control" value="<?php echo htmlspecialchars($settings['mp_public_key']); ?>"></div>
                    <div class="form-group"><label>Access Token</label><input type="password" name="mp_access_token" class="form-control" value="<?php echo htmlspecialchars($settings['mp_access_token']); ?>"></div>
                    <div class="form-group"><label>Client ID</label><input type="text" name="mp_client_id" class="form-control" value="<?php echo htmlspecialchars($settings['mp_client_id']); ?>"></div>
                    <div class="form-group"><label>Client Secret</label><input type="password" name="mp_client_secret" class="form-control" value="<?php echo htmlspecialchars($settings['mp_client_secret']); ?>"></div>
                </div>
            </div>

            <div class="section-block" style="border-left: 4px solid #7f8c8d; margin-top: 20px;">
                <h4 class="section-title" style="color:#7f8c8d;"><i class="fas fa-qrcode"></i> Pix Manual / Estático</h4>
                <div class="form-group">
                    <label>Chave Pix (CPF, CNPJ, Email ou Aleatória)</label>
                    <input type="text" class="form-control" value="<?php echo htmlspecialchars($schoolProfile['pixKey'] ?? ''); ?>" readonly style="background-color: #e9ecef; cursor: not-allowed; color: #555;">
                    <small style="color:#666; font-size:0.85rem; margin-top:5px; display:block;"><i class="fas fa-lock"></i> Gerenciado no menu <strong>Perfil da Escola</strong>.</small>
                </div>
            </div>

            <div style="text-align: right; margin-top: 15px;">
                <button type="submit" class="btn-save btn-primary">Salvar Configurações de Pagamento</button>
            </div>
        </div>



        <div id="tab-system" class="tab-content">
            <div class="section-block" style="border-left: 4px solid #6f42c1; background-color: #f9f2ff;">
                <h4 class="section-title" style="color: #6f42c1;">
                    <i class="fas fa-sync-alt"></i> Atualização do Sistema
                </h4>
                <p style="color: #666; font-size: 0.9rem; margin-bottom: 15px;">
                    Verifica atualizações no GitHub e sincroniza o banco de dados. 
                    <strong>config/database.php</strong> é preservado.
                </p>

                <div style="display: flex; gap: 10px; align-items: center;">
                    <button type="button" 
                        onclick="openMigrationModal('check_db')" 
                        class="btn-primary" 
                        style="background-color: #6f42c1; color: white; border: none; padding: 10px 15px; border-radius: 4px; cursor: pointer; font-weight: bold; display: flex; align-items: center; gap: 5px;">
                        <i class="fas fa-cloud-download-alt"></i> <span>Buscar Atualizações</span>
                    </button>
                </div>
            </div>

            <?php $finCategories = $pdo->query("SELECT * FROM financial_categories ORDER BY type ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC); ?>
            <div class="section-block" style="border-left: 4px solid #0f766e; margin-top: 20px;">
                <h4 class="section-title" style="color: #0f766e;">
                    <i class="fas fa-tags"></i> Categorias Financeiras Personalizáveis
                </h4>
                <p style="color: #64748b; font-size: 0.88rem; margin-bottom: 14px;">
                    Personalize as categorias que aparecem em <strong>Despesas / Contas</strong> e nas <strong>Entradas Extras de Caixa</strong> (Bilheteria, Assessoria, Pró-labore, etc.).
                </p>

                <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:end; margin-bottom:16px;">
                    <div>
                        <label style="display:block; font-size:0.78rem; font-weight:600; color:#475569; margin-bottom:4px;">Tipo</label>
                        <select id="newFinCatType" class="form-control" style="min-width:190px;">
                            <option value="expense">Categoria de Despesa</option>
                            <option value="cash_inflow">Categoria de Entrada Extra</option>
                        </select>
                    </div>
                    <div style="flex:1; min-width:200px;">
                        <label style="display:block; font-size:0.78rem; font-weight:600; color:#475569; margin-bottom:4px;">Nome da Categoria</label>
                        <input type="text" id="newFinCatName" class="form-control" placeholder="Ex: Figurino / Oficina / Patrocínio">
                    </div>
                    <div>
                        <button type="button" onclick="addFinancialCategory()" style="background:#0f766e; color:#fff; border:none; padding:10px 16px; border-radius:6px; font-weight:600; cursor:pointer;">
                            <i class="fas fa-plus"></i> Adicionar Categoria
                        </button>
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap:14px;">
                    <?php foreach (['expense' => 'Despesas / Contas', 'cash_inflow' => 'Entradas Extras de Caixa'] as $tKey => $tLabel): ?>
                        <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px;">
                            <strong style="display:block; margin-bottom:8px; color:#0f172a; font-size:0.88rem;"><?php echo $tLabel; ?></strong>
                            <div style="display:flex; flex-direction:column; gap:6px;">
                                <?php foreach ($finCategories as $fc): if ($fc['type'] !== $tKey) continue; ?>
                                    <div style="display:flex; justify-content:space-between; align-items:center; background:#fff; border:1px solid #e2e8f0; padding:6px 10px; border-radius:6px; font-size:0.84rem;">
                                        <span style="<?php echo $fc['active'] ? '' : 'text-decoration:line-through; color:#94a3b8;'; ?>"><?php echo htmlspecialchars($fc['name']); ?></span>
                                        <div style="display:flex; gap:8px;">
                                            <button type="button" onclick="submitFinCatAction('toggle', <?php echo (int)$fc['id']; ?>)" style="border:none; background:none; cursor:pointer; font-weight:700; font-size:0.78rem; color:<?php echo $fc['active'] ? '#16a34a' : '#64748b'; ?>;">
                                                <?php echo $fc['active'] ? 'Ativa' : 'Inativa'; ?>
                                            </button>
                                            <button type="button" onclick="if(confirm('Remover esta categoria?')) submitFinCatAction('delete', <?php echo (int)$fc['id']; ?>)" style="border:none; background:none; cursor:pointer; color:#dc2626;" title="Remover">
                                                <i class="fas fa-trash-alt"></i>
                                            </button>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div id="tab-calendario" class="tab-content">
            <div class="section-block" style="border-left: 4px solid #2563eb;">
                <h4 class="section-title"><i class="fas fa-calendar-alt" style="color:#2563eb;"></i> Calendário do Ano Letivo Ativo</h4>
                <p style="font-size:0.86rem; color:#64748b; margin:-8px 0 16px 0;">
                    Define de que dia a que dia vai o ano letivo. O planejamento dos professores seguirá automaticamente estas datas e pulará os recessos cadastrados abaixo.
                </p>
                <div class="settings-grid">
                    <div class="form-group">
                        <label>Ano Letivo Ativo</label>
                        <input type="number" name="active_academic_year" class="form-control" min="2024" max="2050" value="<?php echo htmlspecialchars($settings['active_academic_year'] ?? date('Y')); ?>">
                    </div>
                    <div class="form-group">
                        <label>Início do Ano Letivo</label>
                        <input type="date" name="academic_year_start" class="form-control" value="<?php echo htmlspecialchars($settings['academic_year_start'] ?? (date('Y') . '-02-01')); ?>">
                    </div>
                    <div class="form-group">
                        <label>Fim do Ano Letivo</label>
                        <input type="date" name="academic_year_end" class="form-control" value="<?php echo htmlspecialchars($settings['academic_year_end'] ?? (date('Y') . '-12-15')); ?>">
                    </div>
                    <div class="form-group">
                        <label>Fim do 1º Semestre (opcional)</label>
                        <input type="date" name="semester1_end" class="form-control" value="<?php echo htmlspecialchars($settings['semester1_end'] ?? (date('Y') . '-06-30')); ?>">
                    </div>
                    <div class="form-group">
                        <label>Início do 2º Semestre (opcional)</label>
                        <input type="date" name="semester2_start" class="form-control" value="<?php echo htmlspecialchars($settings['semester2_start'] ?? (date('Y') . '-08-01')); ?>">
                    </div>
                </div>
                <div style="text-align: right; margin-top: 10px;">
                    <button type="submit" name="save_academic_calendar" class="btn-save btn-primary">Salvar Calendário Letivo</button>
                </div>
            </div>

            <div class="section-block">
                <h4 class="section-title"><i class="far fa-calendar-plus"></i> Novo Recesso/Feriado</h4>
                <div class="settings-grid">
                    <div class="span-2">
                        <div class="form-group">
                            <label>Nome do Evento</label>
                            <input type="text" name="recess_name" class="form-control" placeholder="Ex: Feriado Nacional">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Início</label>
                        <input type="date" name="recess_start" class="form-control">
                    </div>
                    <div class="form-group">
                        <label>Fim</label>
                        <input type="date" name="recess_end" class="form-control">
                    </div>
                </div>
                <div style="text-align: right;">
                    <button type="submit" name="add_recess" class="btn-save btn-primary">Adicionar ao Calendário</button>
                </div>
            </div>

            <div class="section-block" style="padding:0; overflow:hidden;">
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead style="background: #f8f9fa;">
                            <tr>
                                <th style="padding:15px;">Nome</th>
                                <th style="padding:15px;">Início</th>
                                <th style="padding:15px;">Fim</th>
                                <th style="padding:15px; text-align:right;">Ação</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($recessList) > 0): ?>
                                <?php foreach ($recessList as $rec): ?>
                                    <tr>
                                        <td style="padding:15px;"><?php echo htmlspecialchars($rec['name']); ?></td>
                                        <td style="padding:15px;"><?php echo date('d/m/Y', strtotime($rec['start_date'])); ?></td>
                                        <td style="padding:15px;"><?php echo date('d/m/Y', strtotime($rec['end_date'])); ?></td>
                                        <td style="padding:15px; text-align:right;">
                                            <button type="submit" name="delete_recess_id" value="<?php echo $rec['id']; ?>" style="background:none; border:none; color:#e74c3c; cursor:pointer;" onclick="return confirm('Remover?')"><i class="fas fa-trash"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="4" style="text-align:center; padding:20px; color:#999;">Nenhum registro.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </form>
    <form id="finCatActionForm" method="POST" style="display:none;">
        <input type="hidden" name="fin_cat_action" id="finCatActionInput">
        <input type="hidden" name="fin_cat_id" id="finCatIdInput">
        <input type="hidden" name="fin_cat_type" id="finCatTypeInput">
        <input type="hidden" name="fin_cat_name" id="finCatNameInput">
    </form>
</div>

<div id="migrationModal" class="modal-overlay" style="display: none; align-items: center; justify-content: center; z-index: 10000;">
    <div class="modal-card updater-modal-card">
        <div class="updater-header">
            <div style="display: flex; align-items: center; gap: 12px;">
                <div class="updater-icon-badge">
                    <i class="fas fa-sync-alt" id="updaterHeaderIcon"></i>
                </div>
                <div>
                    <h3 style="margin: 0; font-size: 1.1rem; font-weight: 700; color: #0f172a;">Atualização do Sistema</h3>
                    <p style="margin: 2px 0 0 0; font-size: 0.8rem; color: #64748b;">Sincronização de arquivos e banco de dados</p>
                </div>
            </div>
            <button type="button" id="btnCloseUpdaterTop" onclick="closeMigrationModal()" class="updater-close-btn" title="Fechar">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="updater-version-bar">
            <div class="updater-version-box">
                <span class="updater-version-label">Versão Local</span>
                <strong id="updaterLocalVersion" class="updater-version-value">—</strong>
            </div>
            <div class="updater-version-arrow">
                <i class="fas fa-arrow-right"></i>
            </div>
            <div class="updater-version-box">
                <span class="updater-version-label">Versão GitHub</span>
                <strong id="updaterRemoteVersion" class="updater-version-value">—</strong>
            </div>
            <div style="margin-left: auto;">
                <span id="updaterStatusPill" class="updater-status-pill status-idle">Aguardando</span>
            </div>
        </div>

        <div id="migrationStatusBanner" class="updater-banner" style="display: none;"></div>

        <div id="migrationContent" class="updater-log-box">
            <div class="updater-empty-state">
                <i class="fas fa-cloud-download-alt"></i>
                <span>Clique em "Verificar Agora" para buscar atualizações.</span>
            </div>
        </div>

        <div id="securityCheckArea" class="updater-security-box" style="display: none;">
            <div class="updater-warning-alert">
                <i class="fas fa-exclamation-triangle"></i>
                <div>
                    <strong>Recomendação crítica antes de atualizar:</strong>
                    <span>Faça um backup completo (arquivos + banco de dados). O processo altera arquivos do sistema.</span>
                </div>
            </div>

            <label class="updater-confirm-check">
                <input type="checkbox" id="chkConfirmUpdate" onchange="toggleInstallButton()">
                <span>Li o aviso e desejo atualizar o sistema agora.</span>
            </label>
        </div>

        <div class="updater-footer">
            <button type="button" id="btnCloseUpdater" onclick="closeMigrationModal()" class="updater-btn updater-btn-secondary">
                Fechar
            </button>
            <button type="button" id="btnAction" onclick="checkUpdate()" class="updater-btn updater-btn-primary">
                <i class="fas fa-search"></i> Verificar Agora
            </button>
        </div>
    </div>
</div>

<div id="renewConfirmModal" class="modal-overlay" style="display: none; animation: fadeIn 0.3s;">
    <div class="modal-card feedback-card">
        <div class="modal-icon-wrapper" style="background-color: #fef9e7; color: #f39c12;"><i class="fas fa-exclamation-triangle"></i></div>
        <h3 class="modal-h3" style="color: #f39c12;">Atenção!</h3>
        <div class="modal-body-content">Isso irá gerar cobranças para <b>TODOS</b> os alunos ativos para o ano selecionado.<br><br>Deseja realmente continuar?</div>
        <div class="modal-actions" style="display: flex; gap: 10px;">
            <button type="button" class="btn-modal-confirm" onclick="closeRenewModal()" style="background-color: #95a5a6; flex: 1;">Cancelar</button>
            <button type="button" class="btn-modal-confirm" onclick="confirmRenewSubmission()" style="background-color: #3498db; flex: 1;">Confirmar</button>
        </div>
    </div>
</div>

<?php if (isset($renewalResult)): 
    $isSuccess = ($renewalResult['type'] === 'success');
    $icon = $isSuccess ? 'fa-check-circle' : 'fa-times-circle';
    $color = $isSuccess ? '#27ae60' : '#c0392b';
    $bgColor = $isSuccess ? '#e8f5e9' : '#fdedec';
    $title = $isSuccess ? 'Processo Concluído!' : 'Atenção';
?>
<div id="feedbackModal" class="modal-overlay" style="display: flex; animation: fadeIn 0.3s;">
    <div class="modal-card feedback-card">
        <div class="modal-icon-wrapper" style="background-color: <?php echo $bgColor; ?>; color: <?php echo $color; ?>;"><i class="fas <?php echo $icon; ?>"></i></div>
        <h3 class="modal-h3" style="color: <?php echo $color; ?>;"><?php echo $title; ?></h3>
        <div class="modal-body-content"><?php echo $renewalResult['msg']; ?></div>
        <div class="modal-actions"><button type="button" class="btn-modal-confirm" onclick="document.getElementById('feedbackModal').remove()" style="background-color: <?php echo $color; ?>; width: 100%;">Entendido</button></div>
    </div>
</div>
<?php endif; ?>

<script>
function openTab(evt, tabName) {
    var i, tabcontent, tablinks;
    tabcontent = document.getElementsByClassName("tab-content");
    for (i = 0; i < tabcontent.length; i++) tabcontent[i].classList.remove("active");
    tablinks = document.getElementsByClassName("settings-tab-link");
    for (i = 0; i < tablinks.length; i++) tablinks[i].classList.remove("active");
    document.getElementById(tabName).classList.add("active");
    evt.currentTarget.classList.add("active");
}
document.addEventListener('DOMContentLoaded', function() {
    if (window.location.hash && window.location.hash.startsWith('#tab-')) {
        var targetId = window.location.hash.substring(1);
        var btn = document.querySelector('.settings-tab-link[onclick*="' + targetId + '"]');
        if (btn && document.getElementById(targetId)) {
            btn.click();
        }
    }
});

function togglePaymentGateway(gateway) {
    const checkInter = document.getElementById('check_inter');
    const checkMp = document.getElementById('check_mp');

    if (gateway === 'inter' && checkInter.checked) {
        checkMp.checked = false; 
    } else if (gateway === 'mp' && checkMp.checked) {
        checkInter.checked = false; 
    }
}

function isVisualMode(elementId) {
    var vis = document.getElementById('visual_' + elementId);
    return vis && vis.style.display !== 'none';
}

function syncVisualToTextarea(elementId) {
    var vis = document.getElementById('visual_' + elementId);
    var ta = document.getElementById(elementId);
    if (vis && ta && vis.style.display !== 'none') {
        ta.value = vis.innerHTML;
    }
}

function toggleEditorMode(elementId) {
    var vis = document.getElementById('visual_' + elementId);
    var ta = document.getElementById(elementId);
    var btn = document.getElementById('modeBtn_' + elementId);
    if (!vis || !ta) return;

    if (vis.style.display !== 'none') {
        ta.value = vis.innerHTML;
        vis.style.display = 'none';
        ta.style.display = 'block';
        if (btn) btn.innerHTML = '<i class="fas fa-eye"></i> Visual';
    } else {
        vis.innerHTML = ta.value;
        ta.style.display = 'none';
        vis.style.display = 'block';
        if (btn) btn.innerHTML = '<i class="fas fa-code"></i> HTML';
    }
}

function execRichCmd(elementId, cmd) {
    var vis = document.getElementById('visual_' + elementId);
    if (isVisualMode(elementId)) {
        vis.focus();
        document.execCommand(cmd, false, null);
        syncVisualToTextarea(elementId);
        return;
    }
    var map = { bold: ['<b>','</b>'], italic: ['<i>','</i>'], underline: ['<u>','</u>'], insertUnorderedList: ['<ul><li>','</li></ul>'], insertOrderedList: ['<ol><li>','</li></ol>'] };
    if (map[cmd]) wrapText(elementId, map[cmd][0], map[cmd][1]);
}

function execRichBlock(elementId, tag) {
    var vis = document.getElementById('visual_' + elementId);
    if (isVisualMode(elementId)) {
        vis.focus();
        document.execCommand('formatBlock', false, '<' + tag + '>');
        syncVisualToTextarea(elementId);
        return;
    }
    var low = tag.toLowerCase();
    wrapText(elementId, '<' + low + '>', '</' + low + '>');
}

function insertTagAtCursor(elementId, textToInsert) {
    var vis = document.getElementById('visual_' + elementId);
    var el = document.getElementById(elementId);
    if (isVisualMode(elementId)) {
        vis.focus();
        if (textToInsert === '<br>') {
            document.execCommand('insertHTML', false, '<br>');
        } else {
            document.execCommand('insertText', false, textToInsert);
        }
        syncVisualToTextarea(elementId);
        return;
    }
    var startPos = el.selectionStart; var endPos = el.selectionEnd; var text = el.value;
    el.value = text.substring(0, startPos) + textToInsert + text.substring(endPos, text.length);
    el.focus(); el.selectionStart = startPos + textToInsert.length; el.selectionEnd = startPos + textToInsert.length;
}

function wrapText(elementId, tagStart, tagEnd) {
    var el = document.getElementById(elementId);
    var startPos = el.selectionStart; var endPos = el.selectionEnd; var text = el.value;
    if (startPos !== endPos) {
        var selectedText = text.substring(startPos, endPos);
        var replacement = tagStart + selectedText + tagEnd;
        el.value = text.substring(0, startPos) + replacement + text.substring(endPos, text.length);
        el.focus(); el.selectionStart = startPos; el.selectionEnd = startPos + replacement.length;
    } else {
        insertTagAtCursor(elementId, tagStart + tagEnd);
        el.selectionStart = el.selectionStart - tagEnd.length; el.selectionEnd = el.selectionStart;
    }
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.rich-editor-shell').forEach(function(shell) {
        var tid = shell.getAttribute('data-target');
        var vis = document.getElementById('visual_' + tid);
        var ta = document.getElementById(tid);
        if (!vis || !ta) return;
        // Move textarea right inside the shell under the visual box
        shell.appendChild(ta);
        vis.innerHTML = ta.value;
        if (!ta.classList.contains('rich-source-textarea')) {
            ta.style.display = 'none';
        }
        vis.addEventListener('input', function() {
            ta.value = vis.innerHTML;
        });
    });

    var mainForm = document.querySelector('form[method="POST"]');
    if (mainForm) {
        mainForm.addEventListener('submit', function() {
            document.querySelectorAll('.rich-editor-shell').forEach(function(shell) {
                syncVisualToTextarea(shell.getAttribute('data-target'));
            });
        });
    }
});

// Funções de Modal e Migração
function openRenewModal() { document.getElementById('renewConfirmModal').style.display = 'flex'; }
function closeRenewModal() { document.getElementById('renewConfirmModal').style.display = 'none'; }
function confirmRenewSubmission() {
    var form = document.createElement("form");
    form.method = "POST";
    form.action = "";
    
    var inputAction = document.createElement("input");
    inputAction.type = "hidden";
    inputAction.name = "action";
    inputAction.value = "generate_year";
    form.appendChild(inputAction);

    var inputYear = document.createElement("input");
    inputYear.type = "hidden";
    inputYear.name = "renew_year";
    inputYear.value = document.getElementById('renew_year_input').value;
    form.appendChild(inputYear);

    document.body.appendChild(form);
    form.submit();
}

// --- JS DE ATUALIZAÇÃO (COM IDENTIDADE VISUAL SGE E STATUS CLARO) ---
let updateState = 'check'; // 'check' | 'install' | 'done'
let isUpdatingNow = false;

function setUpdaterStatus(label, pillClass, spinIcon = false) {
    const pill = document.getElementById('updaterStatusPill');
    const icon = document.getElementById('updaterHeaderIcon');
    if (pill) {
        pill.textContent = label;
        pill.className = 'updater-status-pill ' + pillClass;
    }
    if (icon) {
        icon.classList.toggle('fa-spin', !!spinIcon);
    }
}

function showUpdaterBanner(type, title, subtitle) {
    const banner = document.getElementById('migrationStatusBanner');
    if (!banner) return;
    const iconMap = {
        success: 'fa-check-circle',
        info: 'fa-info-circle',
        warning: 'fa-exclamation-circle',
        error: 'fa-times-circle'
    };
    banner.className = 'updater-banner updater-banner-' + type;
    banner.innerHTML = `
        <i class="fas ${iconMap[type] || 'fa-info-circle'}"></i>
        <div>
            <strong>${title}</strong>
            ${subtitle ? `<span>${subtitle}</span>` : ''}
        </div>
    `;
    banner.style.display = 'flex';
}

function hideUpdaterBanner() {
    const banner = document.getElementById('migrationStatusBanner');
    if (banner) banner.style.display = 'none';
}

function setActionButton(html, variantClass, disabled, clickHandler) {
    const btnAction = document.getElementById('btnAction');
    if (!btnAction) return;
    btnAction.style.display = 'inline-flex';
    btnAction.className = 'updater-btn ' + variantClass;
    btnAction.innerHTML = html;
    btnAction.disabled = !!disabled;
    btnAction.onclick = clickHandler || null;
}

function openMigrationModal(action) {
    const modal = document.getElementById('migrationModal');
    const content = document.getElementById('migrationContent');
    const secArea = document.getElementById('securityCheckArea');
    const chk = document.getElementById('chkConfirmUpdate');

    modal.style.display = 'flex';
    updateState = 'check';
    isUpdatingNow = false;
    secArea.style.display = 'none';
    chk.checked = false;
    hideUpdaterBanner();

    document.getElementById('updaterLocalVersion').textContent = '—';
    document.getElementById('updaterRemoteVersion').textContent = '—';
    setUpdaterStatus('Aguardando', 'status-idle', false);
    setActionButton('<i class="fas fa-search"></i> Verificar Agora', 'updater-btn-primary', false, checkUpdate);

    if (action === 'check_db') {
        checkUpdate();
    } else {
        content.innerHTML = '<div class="updater-empty-state"><i class="fas fa-cloud-download-alt"></i><span>Clique em "Verificar Agora" para buscar atualizações.</span></div>';
    }
}

function toggleInstallButton() {
    const chk = document.getElementById('chkConfirmUpdate');
    if (updateState === 'install') {
        if (chk.checked) {
            setActionButton('<i class="fas fa-download"></i> Instalar Atualização', 'updater-btn-success', false, runRealUpdate);
        } else {
            setActionButton('<i class="fas fa-lock"></i> Confirme o Backup', 'updater-btn-muted', true, runRealUpdate);
        }
    }
}

function checkUpdate() {
    const content = document.getElementById('migrationContent');
    const secArea = document.getElementById('securityCheckArea');

    hideUpdaterBanner();
    secArea.style.display = 'none';
    setUpdaterStatus('Verificando...', 'status-running', true);
    setActionButton('<i class="fas fa-spinner fa-spin"></i> Verificando...', 'updater-btn-primary', true, null);
    content.innerHTML = '<div class="updater-empty-state"><i class="fas fa-circle-notch fa-spin" style="color:#2563eb;"></i><span>Consultando repositório no GitHub...</span></div>';

    fetch('../libs/auto_migrate.php?action=check')
    .then(response => response.json())
    .then(data => {
        document.getElementById('updaterLocalVersion').textContent = data.version_local || '—';
        document.getElementById('updaterRemoteVersion').textContent = data.version_remote || '—';
        renderLogs(data, content);

        if (data.update_available === true) {
            updateState = 'install';
            secArea.style.display = 'block';
            setUpdaterStatus('Atualização Disponível', 'status-warning', false);
            showUpdaterBanner('info', 'Nova versão disponível!', `Versão ${data.version_remote} pronta para instalação.`);
            toggleInstallButton();
        } else {
            updateState = 'done';
            setUpdaterStatus('Atualizado', 'status-success', false);
            showUpdaterBanner('success', 'Tudo em dia!', `O sistema já está na versão mais recente (${data.version_local || 'atual'}).`);
            setActionButton('<i class="fas fa-sync-alt"></i> Verificar Novamente', 'updater-btn-outline', false, checkUpdate);
        }
    })
    .catch(error => {
        setUpdaterStatus('Erro', 'status-error', false);
        showUpdaterBanner('error', 'Falha ao consultar atualizações', String(error));
        content.innerHTML = `<div class="updater-log-row log-error"><i class="fas fa-times-circle"></i><span>Erro de comunicação: ${error}</span></div>`;
        setActionButton('<i class="fas fa-redo"></i> Tentar Novamente', 'updater-btn-primary', false, checkUpdate);
    });
}

function runRealUpdate() {
    const content = document.getElementById('migrationContent');
    const secArea = document.getElementById('securityCheckArea');
    const chk = document.getElementById('chkConfirmUpdate');
    if (!chk.checked) return;

    isUpdatingNow = true;
    secArea.style.display = 'none';
    setUpdaterStatus('Instalando...', 'status-running', true);
    showUpdaterBanner('info', 'Atualização em andamento...', 'Baixando arquivos e executando migrações. Não feche esta janela.');
    setActionButton('<i class="fas fa-cog fa-spin"></i> Instalando...', 'updater-btn-primary', true, null);

    content.innerHTML += '<div class="updater-log-divider">Iniciando instalação da atualização</div>';
    content.scrollTop = content.scrollHeight;

    fetch('../libs/auto_migrate.php?action=perform_update')
    .then(response => response.json())
    .then(data => {
        isUpdatingNow = false;
        if (data.version_local) {
            document.getElementById('updaterLocalVersion').textContent = data.version_local;
        }
        renderLogs(data, content);

        if (data.success === true) {
            updateState = 'done';
            setUpdaterStatus('Concluído ✓', 'status-success', false);
            showUpdaterBanner(
                'success',
                'Atualização concluída com sucesso!',
                `Sistema atualizado para a versão ${data.version_local || data.version_remote || 'atual'}. Recarregue a página para aplicar as novidades.`
            );
            setActionButton('<i class="fas fa-redo"></i> Recarregar Página', 'updater-btn-success', false, () => window.location.reload());
        } else {
            setUpdaterStatus('Falhou', 'status-error', false);
            showUpdaterBanner('error', 'A atualização não foi concluída', 'Verifique os detalhes abaixo antes de tentar novamente.');
            setActionButton('<i class="fas fa-redo"></i> Tentar Novamente', 'updater-btn-primary', false, checkUpdate);
        }
    })
    .catch(error => {
        isUpdatingNow = false;
        setUpdaterStatus('Erro', 'status-error', false);
        showUpdaterBanner('error', 'Erro fatal durante a atualização', String(error));
        content.innerHTML += `<div class="updater-log-row log-error"><i class="fas fa-times-circle"></i><span>Erro fatal: ${error}</span></div>`;
        setActionButton('<i class="fas fa-redo"></i> Tentar Novamente', 'updater-btn-primary', false, checkUpdate);
    });
}

function renderLogs(data, content) {
    if (updateState === 'check') content.innerHTML = '';

    if (data.logs && data.logs.length > 0) {
        data.logs.forEach(log => {
            let cls = 'log-info';
            let icon = 'fa-circle';
            if (log.type === 'success') { cls = 'log-success'; icon = 'fa-check-circle'; }
            if (log.type === 'error')   { cls = 'log-error'; icon = 'fa-times-circle'; }
            if (log.type === 'warning') { cls = 'log-warning'; icon = 'fa-exclamation-triangle'; }

            content.innerHTML += `<div class="updater-log-row ${cls}"><i class="fas ${icon}"></i><span>${log.msg}</span></div>`;
        });
    }
    content.scrollTop = content.scrollHeight;
}

function closeMigrationModal() {
    if (isUpdatingNow) return;
    document.getElementById('migrationModal').style.display = 'none';
}

function addFinancialCategory() {
    const name = document.getElementById('newFinCatName').value.trim();
    const type = document.getElementById('newFinCatType').value;
    if (!name) { alert('Informe o nome da categoria.'); return; }
    document.getElementById('finCatActionInput').value = 'add';
    document.getElementById('finCatTypeInput').value = type;
    document.getElementById('finCatNameInput').value = name;
    document.getElementById('finCatActionForm').submit();
}

function submitFinCatAction(action, id) {
    document.getElementById('finCatActionInput').value = action;
    document.getElementById('finCatIdInput').value = id;
    document.getElementById('finCatActionForm').submit();
}
</script>

<style>
    .highlight-card { border-left: 4px solid #3498db; background: #fdfdfd; }
    .btn-generate { background: #3498db; color: white; border: none; padding: 10px 15px; border-radius: 4px; cursor: pointer; font-weight: 600; height: 38px; }
    .btn-generate:hover { background: #2980b9; }
    .feedback-card { text-align: center; max-width: 450px !important; padding: 30px !important; border-top: 5px solid transparent; }
    .modal-body-content { margin: 15px 0 25px 0; font-size: 1rem; color: #555; line-height: 1.6; }
    @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
    @keyframes slideDown { from { transform: translateY(-20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
    .feedback-card { animation: slideDown 0.4s ease-out; }
    
    /* Estilos Switch */
    label.switch-label { position: relative; display: inline-flex; align-items: center; gap: 12px; cursor: pointer; font-weight: bold; color: #555; user-select: none; }
    label.switch-label input { opacity: 0; width: 0; height: 0; position: absolute; }
    .slider-round { position: relative; width: 42px; height: 24px; background-color: #ccc; transition: .4s; border-radius: 34px; }
    .slider-round:before { position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px; background-color: white; transition: .4s; border-radius: 50%; box-shadow: 0 2px 4px rgba(0,0,0,0.2); }
    label.switch-label input:checked ~ .slider-round { background-color: #27ae60; }
    label.switch-label input:checked ~ .slider-round:before { transform: translateX(18px); }

    /* Estilos do Modal de Atualização (Identidade SGE) */
    .updater-modal-card {
        width: 92%;
        max-width: 620px;
        background: #ffffff;
        color: #0f172a;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
        box-shadow: 0 20px 45px rgba(15, 23, 42, 0.18);
        overflow: hidden;
        animation: slideDown 0.25s ease-out;
    }
    .updater-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 18px 22px;
        border-bottom: 1px solid #e2e8f0;
        background: #ffffff;
    }
    .updater-icon-badge {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        background: #eff6ff;
        color: #2563eb;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.1rem;
        flex-shrink: 0;
    }
    .updater-close-btn {
        background: #f1f5f9;
        border: none;
        width: 32px;
        height: 32px;
        border-radius: 8px;
        color: #64748b;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        transition: background 0.15s, color 0.15s;
    }
    .updater-close-btn:hover { background: #e2e8f0; color: #0f172a; }
    .updater-version-bar {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 12px 22px;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
        flex-wrap: wrap;
    }
    .updater-version-box { display: flex; flex-direction: column; }
    .updater-version-label { font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; font-weight: 600; }
    .updater-version-value { font-size: 0.95rem; color: #0f172a; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
    .updater-version-arrow { color: #94a3b8; font-size: 0.85rem; }
    .updater-status-pill {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
    }
    .updater-status-pill.status-idle { background: #e2e8f0; color: #475569; }
    .updater-status-pill.status-running { background: #dbeafe; color: #1d4ed8; }
    .updater-status-pill.status-warning { background: #fef3c7; color: #b45309; }
    .updater-status-pill.status-success { background: #dcfce7; color: #15803d; }
    .updater-status-pill.status-error { background: #fee2e2; color: #b91c1c; }

    .updater-banner {
        display: flex;
        align-items: flex-start;
        gap: 12px;
        margin: 14px 22px 0 22px;
        padding: 12px 14px;
        border-radius: 8px;
        font-size: 0.88rem;
        line-height: 1.4;
    }
    .updater-banner i { font-size: 1.15rem; margin-top: 2px; flex-shrink: 0; }
    .updater-banner div { display: flex; flex-direction: column; gap: 2px; }
    .updater-banner span { font-size: 0.82rem; opacity: 0.92; }
    .updater-banner-success { background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; }
    .updater-banner-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; }
    .updater-banner-warning { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
    .updater-banner-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }

    .updater-log-box {
        height: 230px;
        overflow-y: auto;
        margin: 14px 22px;
        padding: 14px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        font-size: 0.85rem;
        line-height: 1.5;
    }
    .updater-empty-state {
        height: 100%;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 10px;
        color: #64748b;
        text-align: center;
    }
    .updater-empty-state i { font-size: 2rem; color: #94a3b8; }
    .updater-log-row {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        padding: 4px 0;
        color: #334155;
        word-break: break-word;
    }
    .updater-log-row i { margin-top: 3px; font-size: 0.82rem; flex-shrink: 0; }
    .updater-log-row.log-success { color: #15803d; }
    .updater-log-row.log-error { color: #b91c1c; font-weight: 600; }
    .updater-log-row.log-warning { color: #b45309; }
    .updater-log-row.log-info i { color: #64748b; font-size: 0.45rem; margin-top: 7px; }
    .updater-log-divider {
        margin: 10px 0 6px 0;
        padding-top: 8px;
        border-top: 1px dashed #cbd5e1;
        font-size: 0.78rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #2563eb;
    }

    .updater-security-box {
        margin: 0 22px 14px 22px;
        padding: 14px;
        background: #fef2f2;
        border: 1px solid #fecaca;
        border-radius: 8px;
    }
    .updater-warning-alert {
        display: flex;
        gap: 10px;
        color: #991b1b;
        font-size: 0.84rem;
        line-height: 1.4;
        margin-bottom: 10px;
    }
    .updater-warning-alert i { font-size: 1.05rem; margin-top: 2px; flex-shrink: 0; }
    .updater-warning-alert div { display: flex; flex-direction: column; gap: 2px; }
    .updater-confirm-check {
        display: flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        color: #7f1d1d;
        font-weight: 600;
        font-size: 0.86rem;
        user-select: none;
    }
    .updater-confirm-check input { width: 16px; height: 16px; accent-color: #16a34a; }

    .updater-footer {
        padding: 14px 22px;
        border-top: 1px solid #e2e8f0;
        background: #f8fafc;
        display: flex;
        justify-content: flex-end;
        gap: 10px;
    }
    .updater-btn {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 9px 18px;
        border-radius: 8px;
        border: none;
        font-size: 0.88rem;
        font-weight: 600;
        cursor: pointer;
        transition: filter 0.15s, opacity 0.15s;
    }
    .updater-btn:hover:not(:disabled) { filter: brightness(0.95); }
    .updater-btn:disabled { cursor: not-allowed; opacity: 0.75; }
    .updater-btn-primary { background: #2563eb; color: #ffffff; }
    .updater-btn-success { background: #16a34a; color: #ffffff; }
    .updater-btn-secondary { background: #e2e8f0; color: #334155; }
    .updater-btn-outline { background: #ffffff; color: #2563eb; border: 1px solid #cbd5e1; }
    .updater-btn-muted { background: #cbd5e1; color: #475569; }

    /* /ui-skills Alignment & Modern Rich Editor */
    .settings-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        background: #ffffff;
        padding: 10px 12px;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        margin-bottom: 18px;
        box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
    }
    .settings-tab-link {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 9px 15px;
        border-radius: 8px;
        border: 1px solid transparent;
        background: transparent;
        color: #475569;
        font-size: 0.88rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .settings-tab-link:hover { background: #f1f5f9; color: #0f172a; }
    .settings-tab-link.active { background: #2563eb; color: #ffffff; box-shadow: 0 2px 6px rgba(37, 99, 235, 0.25); }
    .section-block {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 22px 24px;
        margin-bottom: 18px;
        box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
    }
    .section-title {
        font-size: 1.02rem;
        font-weight: 700;
        color: #0f172a;
        margin: 0 0 16px 0;
        padding-bottom: 10px;
        border-bottom: 1px solid #f1f5f9;
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .section-title i { color: #2563eb; }
    .form-control {
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        padding: 9px 12px;
        font-size: 0.9rem;
        color: #0f172a;
        background: #ffffff;
        transition: border-color 0.15s, box-shadow 0.15s;
    }
    .form-control:focus {
        outline: none;
        border-color: #2563eb;
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
    }
    .btn-save.btn-primary {
        background: #2563eb;
        color: #ffffff;
        border: none;
        border-radius: 8px;
        padding: 10px 20px;
        font-size: 0.9rem;
        font-weight: 600;
        cursor: pointer;
    }
    .btn-save.btn-primary:hover { filter: brightness(0.94); }
    .rich-editor-shell {
        border: 1px solid #cbd5e1;
        border-radius: 10px;
        overflow: hidden;
        background: #ffffff;
    }
    .editor-toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 4px;
        padding: 8px 10px;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
    }
    .editor-btn {
        background: #ffffff;
        border: 1px solid #cbd5e1;
        color: #334155;
        border-radius: 6px;
        padding: 5px 9px;
        font-size: 0.8rem;
        font-weight: 600;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }
    .editor-btn:hover { background: #eff6ff; border-color: #93c5fd; color: #1d4ed8; }
    .toolbar-sep { width: 1px; height: 20px; background: #cbd5e1; margin: 0 4px; }
    .placeholder-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
        padding: 8px 10px;
        background: #f1f5f9;
        border-bottom: 1px solid #e2e8f0;
    }
    .placeholder-bar-label { font-size: 0.76rem; font-weight: 700; color: #475569; margin-right: 4px; }
    .placeholder-chips { display: flex; flex-wrap: wrap; gap: 5px; }
    .placeholder-chip {
        background: #ffffff;
        border: 1px solid #bfdbfe;
        color: #1d4ed8;
        font-family: monospace;
        font-size: 0.74rem;
        font-weight: 600;
        padding: 3px 8px;
        border-radius: 999px;
        cursor: pointer;
        transition: background 0.15s, color 0.15s;
    }
    .placeholder-chip:hover { background: #2563eb; color: #ffffff; border-color: #2563eb; }
    .rich-visual-box {
        min-height: 200px;
        max-height: 420px;
        overflow-y: auto;
        padding: 14px 16px;
        font-size: 0.92rem;
        line-height: 1.6;
        color: #0f172a;
        outline: none;
    }
    .rich-visual-box:focus { background: #fcfdff; }
    .rich-editor-shell textarea.has-toolbar {
        border: none !important;
        border-radius: 0 !important;
        font-family: monospace;
        font-size: 0.84rem;
        box-shadow: none !important;
    }
</style>

<?php include '../includes/admin_footer.php'; ?>
