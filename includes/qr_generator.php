<?php
// includes/qr_generator.php

require_once __DIR__ . '/../config/database.php';

// 1. Carrega a Lib de QR Code Manual (phpqrcode)
// Certifique-se de que a pasta libs/phpqrcode existe e contém qrlib.php
if (file_exists(__DIR__ . '/../libs/phpqrcode/qrlib.php')) {
    require_once __DIR__ . '/../libs/phpqrcode/qrlib.php';
}

// 2. Carrega a Lib do Mercado Pago
if (file_exists(__DIR__ . '/../libs/mp/MPPix.php')) {
    require_once __DIR__ . '/../libs/mp/MPPix.php';
}

/**
 * Formata o nome do aluno de forma inteligente para caber na mensagem do Pix
 */
function formatPixName($fullName, $maxLen = 32) {
    $fullName = trim(preg_replace('/\s+/', ' ', $fullName));
    if (mb_strlen($fullName, 'UTF-8') <= $maxLen) {
        return $fullName;
    }
    $parts = explode(' ', $fullName);
    if (count($parts) <= 2) {
        return mb_strimwidth($fullName, 0, $maxLen, '', 'UTF-8');
    }
    $first = $parts[0];
    $last = $parts[count($parts) - 1];
    
    // Tenta primeiro + segundo + último se couber
    if (count($parts) >= 3) {
        $candidate = $first . ' ' . $parts[1] . ' ' . $last;
        if (mb_strlen($candidate, 'UTF-8') <= $maxLen) {
            return $candidate;
        }
    }
    
    // Tenta primeiro + último
    $candidate = $first . ' ' . $last;
    if (mb_strlen($candidate, 'UTF-8') <= $maxLen) {
        return $candidate;
    }
    
    return mb_strimwidth($fullName, 0, $maxLen, '', 'UTF-8');
}

/**
 * Busca e formata o contexto completo do pagamento para identificação no Pix
 */
function getPaymentPixContext($paymentId, $pdo) {
    $stmtPay = $pdo->prepare("
        SELECT p.id, p.amount, p.studentId, p.referenceDate, p.dueDate,
               c.name as courseName, 
               u.email, u.firstName, u.lastName, u.cpf, u.age,
               u.guardianName, u.guardianCPF, u.guardianEmail
        FROM payments p
        JOIN users u ON p.studentId = u.id
        JOIN courses c ON p.courseId = c.id
        WHERE p.id = :pid
    ");
    $stmtPay->execute([':pid' => $paymentId]);
    $payment = $stmtPay->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        return null;
    }

    // Nome completo do aluno
    $studentFullName = trim(($payment['firstName'] ?? '') . ' ' . ($payment['lastName'] ?? ''));
    if (empty($studentFullName)) {
        $studentFullName = 'Aluno #' . $payment['studentId'];
    }

    // Dados do pagador (se for menor de idade e tiver dados do responsável cadastrados)
    $payerFirstName = $payment['firstName'];
    $payerLastName  = $payment['lastName'] ?? '';
    $payerCpf       = $payment['cpf'] ?? '';
    $payerEmail     = $payment['email'] ?? '';

    if (!empty($payment['age']) && $payment['age'] < 18 && !empty($payment['guardianName'])) {
        $guardianParts = preg_split('/\s+/', trim($payment['guardianName']));
        $payerFirstName = array_shift($guardianParts);
        $payerLastName  = implode(' ', $guardianParts);
        if (!empty($payment['guardianCPF'])) {
            $payerCpf = $payment['guardianCPF'];
        }
        if (!empty($payment['guardianEmail']) && filter_var($payment['guardianEmail'], FILTER_VALIDATE_EMAIL)) {
            $payerEmail = $payment['guardianEmail'];
        }
    }

    // Mês/Ano de referência da mensalidade
    $refDate = !empty($payment['referenceDate']) ? $payment['referenceDate'] : (!empty($payment['dueDate']) ? $payment['dueDate'] : date('Y-m-d'));
    $refMonth = date('m/Y', strtotime($refDate));

    // Formatação limpa dos campos
    $studentShort = formatPixName($studentFullName, 32);
    $courseShort  = rtrim(mb_strimwidth($payment['courseName'] ?? 'Curso', 0, 25, '', 'UTF-8'), " -:,");

    // Mensagem amigável para extrato e comprovante (Máx 140 caracteres pelo padrão Bacen)
    $description = "SGE #{$payment['id']} | Aluno: {$studentShort} | Curso: {$courseShort} | Ref: {$refMonth}";
    $description = mb_strimwidth(trim(preg_replace('/[\r\n\t]+/', ' ', $description)), 0, 140, '', 'UTF-8');

    return [
        'payment'         => $payment,
        'studentFullName' => $studentFullName,
        'studentShort'    => $studentShort,
        'courseShort'     => $courseShort,
        'refMonth'        => $refMonth,
        'description'     => $description,
        'payerFirstName'  => $payerFirstName,
        'payerLastName'   => $payerLastName,
        'payerCpf'        => $payerCpf,
        'payerEmail'      => $payerEmail
    ];
}

/**
 * CLASSE PARA PIX MANUAL (BR Code)
 */
class PixPayload {
    const ID_PAYLOAD_FORMAT_INDICATOR = '00';
    const ID_MERCHANT_ACCOUNT_INFORMATION = '26';
    const ID_MERCHANT_ACCOUNT_INFORMATION_GUI = '00';
    const ID_MERCHANT_ACCOUNT_INFORMATION_KEY = '01';
    const ID_MERCHANT_ACCOUNT_INFORMATION_DESCRIPTION = '02';
    const ID_MERCHANT_CATEGORY_CODE = '52';
    const ID_TRANSACTION_CURRENCY = '53';
    const ID_TRANSACTION_AMOUNT = '54';
    const ID_COUNTRY_CODE = '58';
    const ID_MERCHANT_NAME = '59';
    const ID_MERCHANT_CITY = '60';
    const ID_ADDITIONAL_DATA_FIELD_TEMPLATE = '62';
    const ID_ADDITIONAL_DATA_FIELD_TEMPLATE_TXID = '05';
    const ID_CRC16 = '63';

    private $pixKey;
    private $description;
    private $merchantName;
    private $merchantCity;
    private $amount;
    private $txid;

    public function setPixKey($pixKey) { $this->pixKey = $pixKey; return $this; }
    public function setDescription($desc) { $this->description = mb_strimwidth($desc, 0, 40, '', 'UTF-8'); return $this; }
    public function setMerchantName($merchantName) { $this->merchantName = $merchantName; return $this; }
    public function setMerchantCity($merchantCity) { $this->merchantCity = $merchantCity; return $this; }
    public function setAmount($amount) { $this->amount = (string)number_format($amount, 2, '.', ''); return $this; }
    public function setTxid($txid) { $this->txid = $txid; return $this; }

    private function getValue($id, $value) {
        $size = str_pad(strlen($value), 2, '0', STR_PAD_LEFT);
        return $id . $size . $value;
    }

    private function getMerchantAccountInformation() {
        $gui = $this->getValue(self::ID_MERCHANT_ACCOUNT_INFORMATION_GUI, 'br.gov.bcb.pix');
        $key = $this->getValue(self::ID_MERCHANT_ACCOUNT_INFORMATION_KEY, $this->pixKey);
        $desc = !empty($this->description) ? $this->getValue(self::ID_MERCHANT_ACCOUNT_INFORMATION_DESCRIPTION, $this->description) : '';
        return $this->getValue(self::ID_MERCHANT_ACCOUNT_INFORMATION, $gui . $key . $desc);
    }

    private function getAdditionalDataFieldTemplate() {
        $txid = $this->getValue(self::ID_ADDITIONAL_DATA_FIELD_TEMPLATE_TXID, $this->txid ? $this->txid : '***');
        return $this->getValue(self::ID_ADDITIONAL_DATA_FIELD_TEMPLATE, $txid);
    }

    private function getCRC16($payload) {
        $payload .= self::ID_CRC16 . '04';
        $polinomio = 0x1021;
        $resultado = 0xFFFF;
        if (($length = strlen($payload)) > 0) {
            for ($offset = 0; $offset < $length; $offset++) {
                $resultado ^= (ord($payload[$offset]) << 8);
                for ($bitwise = 0; $bitwise < 8; $bitwise++) {
                    if (($resultado <<= 1) & 0x10000) $resultado ^= $polinomio;
                    $resultado &= 0xFFFF;
                }
            }
        }
        return strtoupper(str_pad(dechex($resultado), 4, '0', STR_PAD_LEFT));
    }

    public function getPayload() {
        $payload = $this->getValue(self::ID_PAYLOAD_FORMAT_INDICATOR, '01') .
                   $this->getMerchantAccountInformation() .
                   $this->getValue(self::ID_MERCHANT_CATEGORY_CODE, '0000') .
                   $this->getValue(self::ID_TRANSACTION_CURRENCY, '986') .
                   $this->getValue(self::ID_TRANSACTION_AMOUNT, $this->amount) .
                   $this->getValue(self::ID_COUNTRY_CODE, 'BR') .
                   $this->getValue(self::ID_MERCHANT_NAME, substr($this->merchantName, 0, 25)) .
                   $this->getValue(self::ID_MERCHANT_CITY, substr($this->merchantCity, 0, 15)) .
                   $this->getAdditionalDataFieldTemplate();

        return $payload . self::ID_CRC16 . '04' . $this->getCRC16($payload);
    }
}

/**
 * FUNÇÃO CENTRALIZADORA
 */
function generatePixForPayment($paymentId, $pdo) {
    // 1. Busca Configurações do Sistema (Mercado Pago)
    $settings = $pdo->query("SELECT * FROM system_settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    
    // 2. Busca Perfil da Escola (Chave Pix Manual e Nome)
    $school = $pdo->query("SELECT * FROM school_profile WHERE id = 1")->fetch(PDO::FETCH_ASSOC);

    // 3. Busca Dados Detalhados do Pagamento
    $ctx = getPaymentPixContext($paymentId, $pdo);
    if (!$ctx) {
        return ['success' => false, 'error' => 'Pagamento não encontrado.'];
    }

    $payment = $ctx['payment'];
    $desc = $ctx['description'];

    // --- CENÁRIO A: MERCADO PAGO ATIVO ---
    if (!empty($settings['mp_active']) && $settings['mp_active'] == 1 && !empty($settings['mp_access_token'])) {
        
        if (!class_exists('MPPix')) {
            return ['success' => false, 'error' => 'Biblioteca MPPix não encontrada.'];
        }

        $mp = new MPPix($settings['mp_access_token']);
        
        $email = filter_var($ctx['payerEmail'], FILTER_VALIDATE_EMAIL) ? $ctx['payerEmail'] : 'aluno@sistema.com';

        $result = $mp->createPayment(
            $payment['amount'], 
            $desc, 
            $email, 
            $ctx['payerFirstName'], 
            $payment['id'],
            $ctx['payerLastName'],
            $ctx['payerCpf']
        );

        if ($result['success']) {
            return [
                'success' => true,
                'type' => 'mp',
                'copia_e_cola' => $result['qr_code'],
                'qr_image_base64' => $result['qr_image'],
                'mp_id' => $result['mp_id']
            ];
        } else {
            return ['success' => false, 'error' => 'Erro MP: ' . $result['error']];
        }
    }

    // --- CENÁRIO B: PIX MANUAL (ESTÁTICO) ---
    
    // Busca a chave no perfil da escola (school_profile)
    $pixKey = !empty($school['pixKey']) ? $school['pixKey'] : ''; 
    
    if (empty($pixKey)) {
        return ['success' => false, 'error' => 'Chave PIX manual não configurada em Perfil da Escola e Mercado Pago inativo.'];
    }

    $merchantName = !empty($school['name']) ? substr($school['name'], 0, 25) : (!empty($school['schoolName']) ? substr($school['schoolName'], 0, 25) : 'Escola');
    $merchantCity = !empty($school['schoolCity']) ? substr($school['schoolCity'], 0, 15) : (!empty($school['city']) ? substr($school['city'], 0, 15) : 'SAO PAULO');
    $txId = 'SGE' . $payment['id'];

    // Gera o Payload (String Copia e Cola)
    $pixObj = (new PixPayload())
        ->setPixKey($pixKey)
        ->setDescription("SGE #{$payment['id']} " . $ctx['studentShort'])
        ->setMerchantName($merchantName)
        ->setMerchantCity($merchantCity)
        ->setAmount($payment['amount'])
        ->setTxid($txId);

    $payload = $pixObj->getPayload();

    // Gera a imagem PNG em Base64 usando phpqrcode
    $imageBase64 = null;
    if (class_exists('QRcode')) {
        ob_start(); 
        QRcode::png($payload, null, QR_ECLEVEL_M, 5); 
        $imageString = ob_get_contents(); 
        ob_end_clean();
        $imageBase64 = base64_encode($imageString);
    }

    return [
        'success' => true,
        'type' => 'static',
        'copia_e_cola' => $payload,
        'qr_image_base64' => $imageBase64 
    ];
}
?>