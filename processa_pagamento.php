<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_login($conn);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, private');

function payment_json(int $status, array $response): void
{
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function asaas_request(string $method, string $endpoint, ?array $payload, string $apiKey): array
{
    $curl = curl_init('https://sandbox.asaas.com/api/v3/' . ltrim($endpoint, '/'));
    if ($curl === false) {
        throw new RuntimeException('Não foi possível preparar a comunicação com o serviço de pagamento.');
    }

    $headers = ['Content-Type: application/json', 'access_token: ' . $apiKey, 'User-Agent: TCC-Acampamento-Andrey'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ];
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);
    }
    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $curlError = curl_error($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    if ($responseBody === false) {
        throw new RuntimeException('Falha de comunicação com o serviço de pagamento: ' . $curlError);
    }
    $response = json_decode((string) $responseBody, true);
    if ($httpStatus < 200 || $httpStatus >= 300 || !is_array($response)) {
        throw new RuntimeException('O serviço de pagamento respondeu com HTTP ' . $httpStatus . '.');
    }
    return $response;
}

function send_payment_email(array $inscription, string $invoiceUrl): void
{
    $smtpUser = getenv('SMTP_USER') ?: ($_ENV['SMTP_USER'] ?? '');
    $smtpPassword = getenv('SMTP_PASS') ?: ($_ENV['SMTP_PASS'] ?? '');
    if ($smtpUser === '' || $smtpPassword === '') {
        return;
    }

    require_once __DIR__ . '/PHPMailer/Exception.php';
    require_once __DIR__ . '/PHPMailer/PHPMailer.php';
    require_once __DIR__ . '/PHPMailer/SMTP.php';

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = $smtpUser;
    $mail->Password = $smtpPassword;
    $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;
    $mail->Timeout = 6;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($smtpUser, 'Organização do Acampamento');
    $mail->addAddress((string) $inscription['email'], (string) $inscription['nome']);
    $mail->isHTML(true);
    $mail->Subject = 'Confirmação de Inscrição - Acampamento';
    $safeName = htmlspecialchars((string) $inscription['nome'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeBagCode = htmlspecialchars((string) $inscription['codigo_mala'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeInvoiceUrl = htmlspecialchars($invoiceUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mail->Body = '<p>Olá, ' . $safeName . '. Sua inscrição foi registrada.</p>'
        . '<p>Código da bagagem: <strong>' . $safeBagCode . '</strong></p>'
        . '<p><a href="' . $safeInvoiceUrl . '">Acessar pagamento Pix</a></p>';
    $mail->send();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    payment_json(405, ['ok' => false, 'mensagem' => 'Método não permitido.']);
    exit();
}
if (!csrf_is_valid()) {
    payment_json(403, ['ok' => false, 'mensagem' => 'Sessão expirada. Atualize a página e tente novamente.']);
    exit();
}
if (!user_can_access_page($conn, 'formulario')) {
    audit_event(
        $conn,
        'seguranca',
        (int) $_SESSION['usuario_id'],
        (string) $_SESSION['usuario_nome'],
        'Acesso negado ao processamento de pagamento',
        'Perfil sem permissão tentou processar um pagamento de inscrição.',
        'falha'
    );
    payment_json(403, ['ok' => false, 'mensagem' => 'Acesso não autorizado.']);
    exit();
}

$enrollmentId = filter_var($_POST['inscricao_id'] ?? null, FILTER_VALIDATE_INT);
$paymentToken = is_string($_POST['pagamento_token'] ?? null) ? $_POST['pagamento_token'] : '';
$confirmation = $_SESSION['inscricao_confirmacao'] ?? null;
if (
    !$enrollmentId || !is_array($confirmation)
    || (int) ($confirmation['id'] ?? 0) !== $enrollmentId
    || !is_string($confirmation['pagamento_token'] ?? null)
    || $paymentToken === ''
    || !hash_equals($confirmation['pagamento_token'], $paymentToken)
) {
    payment_json(403, ['ok' => false, 'mensagem' => 'Solicitação de pagamento inválida.']);
    exit();
}

$apiKey = getenv('ASAAS_API_KEY') ?: ($_ENV['ASAAS_API_KEY'] ?? '');
$actorId = (int) $_SESSION['usuario_id'];
$actorUsername = (string) $_SESSION['usuario_nome'];
if ($apiKey === '') {
    audit_event(
        $conn,
        'pagamento',
        $actorId,
        $actorUsername,
        'Pagamento indisponível',
        'A inscrição ' . $enrollmentId . ' foi confirmada, mas a integração não está configurada.',
        'falha'
    );
    payment_json(503, ['ok' => false, 'mensagem' => 'Inscrição confirmada. O pagamento está indisponível no momento; tente novamente mais tarde.']);
    exit();
}

session_write_close();

$lockName = 'inscricao_pagamento_' . $enrollmentId;
$lockAcquired = false;
$responseStatus = 200;
$response = ['ok' => false, 'mensagem' => 'Não foi possível preparar o pagamento. Tente novamente.'];

try {
    $lockStatement = $conn->prepare('SELECT GET_LOCK(?, 0)');
    $lockStatement->bind_param('s', $lockName);
    $lockStatement->execute();
    $lockAcquired = (int) $lockStatement->get_result()->fetch_row()[0] === 1;
    $lockStatement->close();
    if (!$lockAcquired) {
        $responseStatus = 409;
        $response['mensagem'] = 'O pagamento desta inscrição já está sendo preparado.';
    } else {
        $stmt = $conn->prepare(
            'SELECT id, nome, email, telefone, cpf, codigo_mala, asaas_id
             FROM inscricoes WHERE id = ? LIMIT 1'
        );
        $stmt->bind_param('i', $enrollmentId);
        $stmt->execute();
        $inscription = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$inscription) {
            $responseStatus = 404;
            $response['mensagem'] = 'A inscrição não foi encontrada.';
        } else {
            if (!empty($inscription['asaas_id'])) {
                $paymentId = (string) $inscription['asaas_id'];
                $payment = asaas_request('GET', 'payments/' . rawurlencode($paymentId), null, $apiKey);
            } else {
                $customer = asaas_request('POST', 'customers', [
                    'name' => (string) $inscription['nome'],
                    'email' => (string) $inscription['email'],
                    'phone' => (string) $inscription['telefone'],
                    'cpfCnpj' => preg_replace('/\D+/', '', (string) $inscription['cpf'])
                ], $apiKey);
                $customerId = is_string($customer['id'] ?? null) ? $customer['id'] : '';
                if ($customerId === '') {
                    throw new RuntimeException('O serviço de pagamento não retornou o identificador do cliente.');
                }

                $payment = asaas_request('POST', 'payments', [
                    'customer' => $customerId,
                    'billingType' => 'PIX',
                    'value' => 100.00,
                    'dueDate' => date('Y-m-d', strtotime('+3 days')),
                    'description' => 'Inscrição Acampamento - TCC'
                ], $apiKey);
                $paymentId = is_string($payment['id'] ?? null) ? $payment['id'] : '';
                if ($paymentId === '') {
                    throw new RuntimeException('O serviço de pagamento não retornou o identificador da cobrança.');
                }

                $update = $conn->prepare('UPDATE inscricoes SET asaas_id = ? WHERE id = ? AND (asaas_id IS NULL OR asaas_id = "")');
                $update->bind_param('si', $paymentId, $enrollmentId);
                $update->execute();
                $update->close();
                $payment['id'] = $paymentId;
            }

            $invoiceUrl = is_string($payment['invoiceUrl'] ?? null) ? $payment['invoiceUrl'] : '';
            $pix = asaas_request('GET', 'payments/' . rawurlencode($paymentId) . '/pixQrCode', null, $apiKey);
            $encodedImage = is_string($pix['encodedImage'] ?? null)
                && preg_match('/\A[A-Za-z0-9+\/=]+\z/', $pix['encodedImage']) === 1
                ? $pix['encodedImage']
                : '';
            $payload = is_string($pix['payload'] ?? null) ? $pix['payload'] : '';

            try {
                send_payment_email($inscription, $invoiceUrl);
            } catch (Throwable $mailError) {
                error_log('Falha ao enviar e-mail de confirmação: ' . $mailError->getMessage());
                audit_event(
                    $conn,
                    'pagamento',
                    $actorId,
                    $actorUsername,
                    'Falha no envio de e-mail de pagamento',
                    'Pagamento da inscrição ' . $enrollmentId . ' gerado; o e-mail não foi enviado.',
                    'falha'
                );
            }

            audit_event(
                $conn,
                'pagamento',
                $actorId,
                $actorUsername,
                'Pagamento Pix preparado',
                'Pagamento da inscrição ' . $enrollmentId . ' preparado.',
                'sucesso'
            );
            $response = [
                'ok' => true,
                'mensagem' => 'Pagamento Pix pronto.',
                'invoiceUrl' => $invoiceUrl,
                'encodedImage' => $encodedImage,
                'payload' => $payload
            ];
        }
    }
} catch (Throwable $exception) {
    error_log('Falha ao preparar pagamento da inscrição ' . $enrollmentId . ': ' . $exception->getMessage());
    try {
        audit_event(
            $conn,
            'pagamento',
            $actorId,
            $actorUsername,
            'Falha ao preparar pagamento',
            'Não foi possível preparar o pagamento da inscrição ' . $enrollmentId . '.',
            'falha'
        );
    } catch (Throwable $auditError) {
        error_log('Falha ao auditar erro de pagamento: ' . $auditError->getMessage());
    }
    $responseStatus = 502;
    $response['mensagem'] = 'Inscrição confirmada. Não foi possível preparar o Pix agora; você pode tentar novamente.';
} finally {
    if ($lockAcquired) {
        $release = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $release->bind_param('s', $lockName);
        $release->execute();
        $release->close();
    }
}

payment_json($responseStatus, $response);
