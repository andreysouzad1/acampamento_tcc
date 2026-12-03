<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');

require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/inscricao_schema.php';
require_login($conn);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
}

function h(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function renderErroBox(string $titulo, string $mensagem): void
{
    echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="dark"><link rel="stylesheet" href="site-theme.css"><title>'
        . h($titulo) . '</title></head><body><main class="form-result-card">'
        . '<h1>' . h($titulo) . '</h1><p>' . h($mensagem) . '</p>'
        . '<a class="btn-primary" href="formulario.php">Voltar ao formulário</a></main></body></html>';
}

ensure_inscricao_medicamento_column($conn);

function post_text(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function validaCPF($cpf): bool
{
    $cpf = preg_replace('/[^0-9]/', '', (string) $cpf);
    if (strlen($cpf) !== 11 || preg_match('/(\d)\1{10}/', $cpf)) {
        return false;
    }
    for ($t = 9; $t < 11; $t++) {
        for ($d = 0, $c = 0; $c < $t; $c++) {
            $d += (int) $cpf[$c] * (($t + 1) - $c);
        }
        $d = ((10 * $d) % 11) % 10;
        if ((int) $cpf[$c] !== $d) {
            return false;
        }
    }
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome = post_text('nome');
    $cpf = post_text('cpf');

    if (!validaCPF($cpf)) {
        renderErroBox(
            'Erro de Validação!',
            'O CPF informado é inválido ou incompleto. Confira os 11 dígitos e tente novamente.'
        );
        exit();
    }

    $data_nascimento = post_text('data_nascimento');
    $genero = post_text('genero');
    $telefone = post_text('telefone');
    $email = post_text('email');

    $cep = post_text('cep');
    $rua = post_text('rua');
    $numero = post_text('numero');
    $complemento = post_text('complemento');
    $bairro = post_text('bairro');
    $cidade = post_text('cidade');
    $estado = strtoupper(post_text('estado'));

    $medicamento_controlado = post_text('medicamento_controlado');
    $descricao_medicamento = post_text('descricao_medicamento');
    if ($medicamento_controlado !== 'Sim') {
        $descricao_medicamento = null;
    } elseif ($descricao_medicamento === '') {
        $descricao_medicamento = null;
    }
    $restricao_alimentar = post_text('restricao_alimentar');
    $descAlimRaw = post_text('descricao_alimentar');
    $descricao_alimentar = $descAlimRaw !== '' ? $descAlimRaw : null;

    $alergia = post_text('alergia');
    $descAlerRaw = post_text('descricao_alergia');
    $descricao_alergia = $descAlerRaw !== '' ? $descAlerRaw : null;

    $tamanho_camiseta = post_text('tamanho_camiseta');

    $contato_emergencia = post_text('contato_emergencia');
    $nome_contato_emergencia = post_text('nome_contato_emergencia');
    $requiredFields = [
        $nome,
        $data_nascimento,
        $genero,
        $telefone,
        $email,
        $cep,
        $rua,
        $numero,
        $bairro,
        $cidade,
        $estado,
        $restricao_alimentar,
        $alergia,
        $tamanho_camiseta,
        $contato_emergencia,
        $nome_contato_emergencia
    ];
    $birthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $data_nascimento);

    if (
        in_array('', $requiredFields, true)
        || !$birthDate
        || $birthDate->format('Y-m-d') !== $data_nascimento
        || $birthDate > new DateTimeImmutable('today')
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !in_array($genero, ['Mulher', 'Homem'], true)
        || !in_array($medicamento_controlado, ['Sim', 'Não'], true)
        || !in_array($restricao_alimentar, ['Sim', 'Não'], true)
        || !in_array($alergia, ['Sim', 'Não'], true)
        || !in_array($tamanho_camiseta, ['P', 'M', 'G', 'GG', 'G1', 'G2', 'G3'], true)
        || preg_match('/\A[A-Z]{2}\z/', $estado) !== 1
        || strlen(preg_replace('/\D+/', '', $cep)) !== 8
        || !in_array(strlen(preg_replace('/\D+/', '', $telefone)), [10, 11], true)
        || !in_array(strlen(preg_replace('/\D+/', '', $contato_emergencia)), [10, 11], true)
        || strlen((string) $descricao_medicamento) > 500
        || strlen((string) $descricao_alimentar) > 500
        || strlen((string) $descricao_alergia) > 500
        || ($medicamento_controlado === 'Sim' && $descricao_medicamento === null)
        || ($restricao_alimentar === 'Sim' && $descricao_alimentar === null)
        || ($alergia === 'Sim' && $descricao_alergia === null)
    ) {
        renderErroBox('Revise os dados', 'Preencha os campos obrigatórios e as descrições das condições selecionadas.');
        exit();
    }

    $codigo_mala = 'MALA-' . strtoupper(bin2hex(random_bytes(3)));
    $status_pagamento = 'Pendente';

    $sql = 'INSERT INTO inscricoes (
                nome, cpf, data_nascimento, genero, telefone, email,
                cep, rua, numero, complemento, bairro, cidade, estado,
                medicamento_controlado, descricao_medicamento, restricao_alimentar, descricao_alimentar,
                alergia, descricao_alergia, tamanho_camiseta,
                contato_emergencia, nome_contato_emergencia, status_pagamento, codigo_mala
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?,
                ?, ?, ?, ?
            )';

    try {
        $transactionStarted = $conn->begin_transaction();
        if (!$transactionStarted) {
            throw new RuntimeException('Não foi possível iniciar a transação do cadastro.');
        }
        $stmtInsert = $conn->prepare($sql);
        if ($stmtInsert === false) {
            throw new RuntimeException('Não foi possível preparar a gravação da inscrição.');
        }

        $stmtInsert->bind_param(
            'ssssssssssssssssssssssss',
            $nome,
            $cpf,
            $data_nascimento,
            $genero,
            $telefone,
            $email,
            $cep,
            $rua,
            $numero,
            $complemento,
            $bairro,
            $cidade,
            $estado,
            $medicamento_controlado,
            $descricao_medicamento,
            $restricao_alimentar,
            $descricao_alimentar,
            $alergia,
            $descricao_alergia,
            $tamanho_camiseta,
            $contato_emergencia,
            $nome_contato_emergencia,
            $status_pagamento,
            $codigo_mala
        );

        if ($stmtInsert->execute()) {
            $inscricao_id = $conn->insert_id;
            $stmtInsert->close();

            audit_event(
                $conn,
                'administrativo',
                (int) ($_SESSION['usuario_id'] ?? 0),
                (string) ($_SESSION['usuario_nome'] ?? ''),
                'Criação de inscrição',
                'Nova inscrição criada. Registro ' . $inscricao_id . '.',
                'sucesso'
            );
            $conn->commit();
            $transactionStarted = false;
            $_SESSION['inscricao_confirmacao'] = [
                'id' => (int) $inscricao_id,
                'codigo_mala' => $codigo_mala,
                'pagamento_token' => bin2hex(random_bytes(32))
            ];
            header('Location: confirmacao.php', true, 303);
            exit();
        } else {
            $dbError = $stmtInsert->error;
            $stmtInsert->close();
            throw new RuntimeException('Não foi possível salvar a inscrição: ' . $dbError);
        }
    } catch (Throwable $e) {
        if (!empty($transactionStarted)) {
            try {
                $conn->rollback();
            } catch (Throwable $rollbackError) {
                error_log('Falha ao reverter a inscrição: ' . $rollbackError->getMessage());
            }
        }
        error_log('Erro fatal em processa.php: ' . $e->getMessage() . ' em ' . $e->getFile() . ':' . $e->getLine());
        renderErroBox('Não foi possível concluir a inscrição', 'Revise os campos e tente novamente. Se o problema continuar, contate o administrador.');
    }
}