<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
initialize_auth($conn);
require_superadmin($conn);

$mensagem = '';
$erro = '';
$paginas = accessible_pages();

function paginas_solicitadas(array $disponiveis): array
{
    $solicitadas = $_POST['paginas'] ?? [];
    if (!is_array($solicitadas)) {
        return [];
    }
    return array_values(array_intersect(array_keys($disponiveis), array_filter($solicitadas, 'is_string')));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'criar') {
        $usuario = is_string($_POST['usuario'] ?? null) ? trim($_POST['usuario']) : '';
        $nome = is_string($_POST['nome_completo'] ?? null) ? trim($_POST['nome_completo']) : '';
        $email = is_string($_POST['email'] ?? null) ? strtolower(trim($_POST['email'])) : '';
        $senha = is_string($_POST['senha'] ?? null) ? $_POST['senha'] : '';
        $perfil = is_string($_POST['perfil'] ?? null) ? $_POST['perfil'] : 'Admin';
        $selecionadas = paginas_solicitadas($paginas);
        if (
            $usuario === '' || $nome === '' || strlen($senha) < 12 || strlen($senha) > 200
            || !in_array($perfil, ['Admin', 'SuperAdmin', 'Colaborador'], true)
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
        ) {
            $erro = 'Preencha os campos corretamente. A senha inicial deve ter pelo menos 12 caracteres.';
        } else {
            try {
                $hash = password_hash($senha, PASSWORD_DEFAULT);
                $conn->begin_transaction();
                $stmt = $conn->prepare("INSERT INTO usuarios (usuario, nome_completo, email, senha, perfil, status, exige_troca_senha) VALUES (?, ?, NULLIF(?, ''), ?, ?, 'Ativo', 1)");
                $stmt->bind_param('sssss', $usuario, $nome, $email, $hash, $perfil);
                $stmt->execute();
                $userId = (int) $conn->insert_id;
                $stmt->close();
                $permissionStmt = $conn->prepare('INSERT INTO permissoes_paginas (usuario_id, pagina) VALUES (?, ?)');
                foreach ($selecionadas as $pagina) {
                    $permissionStmt->bind_param('is', $userId, $pagina);
                    $permissionStmt->execute();
                }
                $permissionStmt->close();
                audit_event($conn, 'usuario', (int) $_SESSION['usuario_id'], $usuario, 'Criação de usuário', 'Novo usuário adicionado.', 'sucesso');
                $conn->commit();
                $mensagem = 'Usuário cadastrado com sucesso!';
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                $erro = 'Erro ao cadastrar usuário (verifique se o login ou e-mail já existem).';
            }
        }
    } elseif ($acao === 'permissoes') {
        $userId = filter_var($_POST['usuario_id'] ?? null, FILTER_VALIDATE_INT);
        $selecionadas = paginas_solicitadas($paginas);
        if (!$userId) {
            $erro = 'Usuário inválido.';
        } else {
            try {
                $conn->begin_transaction();
                $stmt = $conn->prepare('SELECT usuario, perfil FROM usuarios WHERE id = ? FOR UPDATE');
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$target) {
                    throw new RuntimeException('Usuário não encontrado.');
                }
                if ($target['perfil'] !== 'SuperAdmin') {
                    $stmt = $conn->prepare('DELETE FROM permissoes_paginas WHERE usuario_id = ?');
                    $stmt->bind_param('i', $userId);
                    $stmt->execute();
                    $stmt->close();
                    $permissionStmt = $conn->prepare('INSERT INTO permissoes_paginas (usuario_id, pagina) VALUES (?, ?)');
                    foreach ($selecionadas as $pagina) {
                        $permissionStmt->bind_param('is', $userId, $pagina);
                        $permissionStmt->execute();
                    }
                    $permissionStmt->close();
                }
                audit_event($conn, 'usuario', (int) $_SESSION['usuario_id'], $target['usuario'], 'Alteração de permissões', 'Permissões de páginas atualizadas.', 'sucesso');
                $conn->commit();
                $mensagem = 'Permissões atualizadas com sucesso.';
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                $erro = 'Não foi possível atualizar as permissões do usuário.';
            } catch (RuntimeException $e) {
                $conn->rollback();
                $erro = $e->getMessage();
            }
        }
    } elseif ($acao === 'status' || $acao === 'excluir') {
        $userId = filter_var($_POST['usuario_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$userId) {
            $erro = 'Usuário inválido.';
        } elseif ((int) $userId === (int) $_SESSION['usuario_id']) {
            $erro = 'Não é permitido alterar ou excluir o status da própria conta.';
        } else {
            try {
                $stmt = $conn->prepare('SELECT usuario, status FROM usuarios WHERE id = ?');
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $target = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$target) {
                    $erro = 'Usuário não encontrado.';
                } elseif ($acao === 'status') {
                    $novoStatus = $target['status'] === 'Ativo' ? 'Inativo' : 'Ativo';
                    $conn->begin_transaction();
                    $stmt = $conn->prepare('UPDATE usuarios SET status = ? WHERE id = ?');
                    $stmt->bind_param('si', $novoStatus, $userId);
                    $stmt->execute();
                    $stmt->close();
                    audit_event($conn, 'usuario', (int) $_SESSION['usuario_id'], $target['usuario'], 'Alteração de status', 'Status alterado para ' . $novoStatus . '.', 'sucesso');
                    $conn->commit();
                    $mensagem = 'Status do usuário atualizado.';
                } else {
                    $conn->begin_transaction();
                    $stmt = $conn->prepare('DELETE FROM usuarios WHERE id = ?');
                    $stmt->bind_param('i', $userId);
                    $stmt->execute();
                    $stmt->close();
                    audit_event($conn, 'usuario', (int) $_SESSION['usuario_id'], $target['usuario'], 'Exclusão de usuário', 'Conta removida pelo SuperAdmin.', 'sucesso');
                    $conn->commit();
                    $mensagem = 'Usuário excluído com sucesso.';
                }
            } catch (mysqli_sql_exception $e) {
                $conn->rollback();
                $erro = $acao === 'excluir'
                    ? 'Não foi possível excluir o usuário porque há registros vinculados ou uma restrição no banco de dados.'
                    : 'Não foi possível atualizar o status do usuário.';
            }
        }
    }
}

$usuarios = $conn->query("SELECT id, usuario, nome_completo, email, perfil, status, ultimo_acesso FROM usuarios ORDER BY id DESC");
$totalUsuarios = $usuarios ? (int) $usuarios->num_rows : 0;
$permissoesPorUsuario = [];
$permissionRows = $conn->query('SELECT usuario_id, pagina FROM permissoes_paginas');
while ($permission = $permissionRows->fetch_assoc()) {
    $permissoesPorUsuario[(int) $permission['usuario_id']][] = $permission['pagina'];
}

$logoCandidates = [
    'assets/img/acampamento_img.png',
    'acampamento_img.png',
];
$logoPath = $logoCandidates[0];
foreach ($logoCandidates as $candidate) {
    if (is_file(__DIR__ . '/' . $candidate)) {
        $logoPath = $candidate;
        break;
    }
}

$podeEnfermagem = user_can_access_page($conn, 'enfermagem');
$podeCozinha = user_can_access_page($conn, 'cozinha');
$isSuperAdmin = (($_SESSION['usuario_perfil'] ?? '') === 'SuperAdmin');
$nomeUsuario = (string) ($_SESSION['usuario_nome'] ?? 'Usuário');
$perfilUsuario = (string) ($_SESSION['usuario_perfil'] ?? '');

$otherSidebarItems = [
    [
        'href' => 'formulario.php',
        'icon' => '📝',
        'label' => 'Nova Inscrição',
        'visible' => true,
    ],
    [
        'href' => 'dashboard.php',
        'icon' => '📊',
        'label' => 'Painel Geral',
        'visible' => true,
    ],
    [
        'href' => 'comunicacao.php',
        'icon' => '💬',
        'label' => 'Comunicação',
        'visible' => true,
    ],
    [
        'href' => 'buscar_mala.php',
        'icon' => '🧳',
        'label' => 'Malas',
        'visible' => true,
    ],
    [
        'href' => 'enfermagem.php',
        'icon' => '🩺',
        'label' => 'Enfermagem',
        'visible' => $podeEnfermagem,
    ],
    [
        'href' => 'cozinha.php',
        'icon' => '🍽️',
        'label' => 'Cozinha',
        'visible' => $podeCozinha,
    ],
    [
        'href' => 'admin_usuarios.php',
        'icon' => '👥',
        'label' => 'Usuários',
        'visible' => $isSuperAdmin,
    ],
    [
        'href' => 'logs_auditoria.php',
        'icon' => '🛡️',
        'label' => 'Auditoria',
        'visible' => $isSuperAdmin,
    ],
    [
        'href' => 'backups.php',
        'icon' => '💾',
        'label' => 'Backups',
        'visible' => $isSuperAdmin,
    ],
];

$otherSidebarItems = array_values(array_filter($otherSidebarItems, static fn(array $item): bool => $item['visible']));
usort($otherSidebarItems, static fn(array $a, array $b): int => strcoll($a['label'], $b['label']));

$sidebarItems = array_merge([
    [
        'href' => 'home.php',
        'icon' => '🏠',
        'label' => 'Início',
        'active' => false,
    ],
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'admin_usuarios.php'], $otherSidebarItems));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Gerenciar Usuários - Acampamento "No Limite com Cristo"</title>
    <style>
        :root {
            color-scheme: dark;
            --bg-page: #050608;
            --bg-sidebar: #090b0f;
            --bg-card: #0c0e12;
            --bg-card-hover: #12151d;
            --bg-elevated: #141820;
            --bg-input: #07080b;
            --border-subtle: #1e222b;
            --border-strong: #2d3444;
            --border-input: #272c38;
            --accent-red: #c81414;
            --accent-red-hover: #df1919;
            --accent-red-soft: rgba(200, 20, 20, 0.16);
            --silver-highlight: #e2e8f0;
            --silver-btn: #cbd5e1;
            --silver-btn-hover: #f1f5f9;
            --text-primary: #f3f4f6;
            --text-secondary: #cbd5e1;
            --text-muted: #8b93a1;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg-page);
            color: var(--text-secondary);
        }

        .app-shell {
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 256px;
            flex-shrink: 0;
            background: var(--bg-sidebar);
            border-right: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
            z-index: 40;
            transition: transform 0.2s ease;
        }

        .sidebar-top {
            padding: 18px 16px;
            border-bottom: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 10px;
        }
        .sidebar-logo-box {
            width: 100%;
            max-width: 148px;
            padding: 6px;
            border-radius: 8px;
            background: #000000;
            border: 1px solid var(--border-subtle);
        }
        .sidebar-logo-box img {
            display: block;
            width: 100%;
            max-height: 92px;
            object-fit: contain;
        }
        .sidebar-brand-title {
            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
            line-height: 1.3;
        }
        .sidebar-brand-sub {
            color: var(--text-muted);
            font-size: 10.5px;
            font-weight: 600;
            letter-spacing: 0.1em;
            text-transform: uppercase;
        }

        .sidebar-nav {
            padding: 14px 12px;
            display: flex;
            flex-direction: column;
            gap: 4px;
            flex: 1;
        }
        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 12px;
            border-radius: 6px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            border: 1px solid transparent;
            transition: background-color 0.15s, color 0.15s, border-color 0.15s;
        }
        .sidebar-link:hover {
            background: var(--bg-elevated);
            color: var(--text-primary);
        }
        .sidebar-link.active {
            background: var(--accent-red-soft);
            color: var(--text-primary);
            border-color: rgba(200, 20, 20, 0.45);
            font-weight: 600;
        }
        .nav-icon {
            width: 18px;
            text-align: center;
            font-size: 14px;
            flex-shrink: 0;
        }

        .sidebar-footer {
            padding: 12px;
            border-top: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .user-badge {
            padding: 9px 11px;
            border-radius: 6px;
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
        }
        .user-badge-name {
            color: var(--text-primary);
            font-size: 12.5px;
            font-weight: 600;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .user-badge-role {
            color: var(--text-muted);
            font-size: 11px;
            margin-top: 2px;
        }
        .logout-link {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 9px 12px;
            border-radius: 6px;
            background: rgba(153, 27, 27, 0.22);
            border: 1px solid rgba(223, 25, 25, 0.4);
            color: #fecaca;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            transition: background-color 0.15s, color 0.15s;
        }
        .logout-link:hover {
            background: rgba(185, 28, 28, 0.36);
            color: #ffffff;
        }

        .main-content {
            flex: 1;
            min-width: 0;
            padding: 28px 32px;
        }
        .container {
            width: 100%;
            max-width: 1160px;
            margin: 0 auto;
        }

        .mobile-topbar {
            display: none;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-sidebar);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 10px 14px;
            margin-bottom: 20px;
        }
        .mobile-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--text-primary);
            font-size: 13.5px;
            font-weight: 700;
        }
        .mobile-brand img {
            width: 34px;
            height: 34px;
            object-fit: contain;
            border-radius: 4px;
            background: #000000;
            padding: 2px;
            border: 1px solid var(--border-subtle);
        }
        .menu-toggle {
            background: var(--bg-elevated);
            color: var(--text-primary);
            border: 1px solid var(--border-strong);
            border-radius: 6px;
            padding: 7px 11px;
            font: inherit;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .sidebar-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.65);
            z-index: 35;
        }

        .page-header {
            position: relative;
            background: linear-gradient(180deg, #10141c 0%, #090b0f 100%);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 24px 28px;
            margin-bottom: 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            overflow: hidden;
        }
        .page-header::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 2px;
            background: linear-gradient(90deg, transparent, var(--accent-red), var(--silver-highlight), var(--accent-red), transparent);
        }
        .page-header h1 {
            font-size: 21px;
            color: var(--text-primary);
            margin: 0 0 6px 0;
            font-weight: 700;
            letter-spacing: -0.01em;
        }
        .page-header p {
            font-size: 13px;
            color: var(--text-muted);
            margin: 0;
        }
        .header-counter {
            flex-shrink: 0;
            padding: 7px 12px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .section-card {
            background: var(--bg-card);
            padding: 22px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            margin-bottom: 24px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        .section-card:last-child {
            margin-bottom: 0;
        }
        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
            border-bottom: 1px solid var(--border-subtle);
            padding-bottom: 12px;
        }
        .card-header h3 {
            margin: 0;
            font-size: 15px;
            color: var(--text-primary);
            font-weight: 700;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .form-group {
            margin-bottom: 0;
        }
        label {
            font-weight: 600;
            display: block;
            margin-bottom: 7px;
            color: var(--text-secondary);
            font-size: 13px;
        }
        input[type="text"],
        input[type="email"],
        input[type="password"],
        select {
            width: 100%;
            height: 40px;
            padding: 0 12px;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            font-size: 13px;
            background-color: var(--bg-input);
            color: var(--text-primary);
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        input::placeholder {
            color: #5c6472;
        }
        input:focus,
        select:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }

        .permissions-box {
            grid-column: 1 / -1;
            background: var(--bg-sidebar);
            border: 1px solid var(--border-subtle);
            border-radius: 6px;
            padding: 14px 16px;
        }
        .permissions-box legend {
            font-weight: 700;
            color: var(--text-primary);
            font-size: 13px;
            padding: 0 6px;
        }
        .permissions-list {
            display: flex;
            flex-wrap: wrap;
            gap: 12px 20px;
        }
        .permissions-list label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            margin: 0;
            font-weight: 500;
            font-size: 13px;
            color: var(--text-secondary);
            cursor: pointer;
        }
        .permissions-list input[type="checkbox"] {
            accent-color: var(--accent-red);
            cursor: pointer;
            margin: 0;
        }
        .helper-text {
            font-size: 12px;
            color: var(--text-muted);
            margin-top: 10px;
        }

        .btn {
            height: 40px;
            padding: 0 16px;
            border-radius: 6px;
            font: inherit;
            font-weight: 700;
            font-size: 13px;
            cursor: pointer;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
            width: 100%;
        }
        .btn:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }
        .btn-silver {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            color: #090b0f;
            border: 1px solid #e2e8f0;
        }
        .btn-silver:hover:not(:disabled) {
            background: #ffffff;
            border-color: #ffffff;
        }
        .btn-sm {
            height: auto;
            width: auto;
            padding: 6px 12px;
            font-size: 12px;
        }
        .btn-secondary {
            background: var(--bg-elevated);
            color: var(--text-secondary);
            border: 1px solid var(--border-strong);
        }
        .btn-secondary:hover:not(:disabled) {
            background: var(--bg-card-hover);
            color: var(--text-primary);
            border-color: var(--silver-highlight);
        }
        .btn-danger {
            background: rgba(153, 27, 27, 0.24);
            color: #fecaca;
            border: 1px solid rgba(223, 25, 25, 0.45);
        }
        .btn-danger:hover:not(:disabled) {
            background: rgba(185, 28, 28, 0.42);
            color: #ffffff;
        }
        .btn-save-perm {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            color: #090b0f;
            border: 1px solid #e2e8f0;
            height: auto;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 700;
            margin-top: 8px;
            width: 100%;
        }
        .btn-save-perm:hover:not(:disabled) {
            background: #ffffff;
            border-color: #ffffff;
        }

        .alert-error {
            background: rgba(153, 27, 27, 0.22);
            border: 1px solid rgba(223, 25, 25, 0.45);
            color: #fecaca;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            text-align: center;
            font-size: 13px;
            font-weight: 500;
        }
        .alert-success {
            background: rgba(21, 128, 61, 0.18);
            border: 1px solid rgba(34, 197, 94, 0.4);
            color: #bbf7d0;
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 20px;
            text-align: center;
            font-size: 13px;
            font-weight: 500;
        }

        .action-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: var(--bg-sidebar);
            padding: 13px 16px;
            border-radius: 8px 8px 0 0;
            border: 1px solid var(--border-subtle);
            border-bottom: none;
            gap: 15px;
            flex-wrap: wrap;
        }
        .action-bar strong {
            font-size: 14px;
            color: var(--text-primary);
        }
        .search-box input {
            padding: 8px 12px;
            width: 280px;
            max-width: 100%;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            font-size: 13px;
            outline: none;
            background: var(--bg-input);
            color: var(--text-primary);
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .search-box input:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }

        .card-table {
            background: var(--bg-card);
            border-radius: 0 0 8px 8px;
            border: 1px solid var(--border-subtle);
            overflow-x: auto;
            margin-bottom: 24px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--border-subtle);
            text-align: left;
            font-size: 13px;
            vertical-align: top;
        }
        th {
            background: var(--bg-sidebar);
            color: var(--text-muted);
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            white-space: nowrap;
        }
        td {
            color: var(--text-secondary);
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background-color: var(--bg-card-hover);
        }

        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 700;
        }
        .badge-active {
            background: rgba(21, 128, 61, 0.2);
            border: 1px solid rgba(34, 197, 94, 0.35);
            color: #86efac;
        }
        .badge-inactive {
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--text-muted);
        }
        .actions {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 7px;
        }
        .actions-row {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }
        .actions-row form {
            margin: 0;
        }
        details summary {
            font-size: 12px;
            font-weight: 700;
            color: var(--silver-highlight);
            cursor: pointer;
        }
        .perm-panel {
            margin-top: 8px;
            padding: 12px;
            background: var(--bg-sidebar);
            border: 1px solid var(--border-subtle);
            border-radius: 6px;
            min-width: 200px;
        }
        .perm-panel label {
            display: flex;
            align-items: center;
            gap: 7px;
            font-weight: 500;
            font-size: 12px;
            color: var(--text-secondary);
            margin-bottom: 5px;
            white-space: nowrap;
            cursor: pointer;
        }
        .perm-panel input[type="checkbox"] {
            accent-color: var(--accent-red);
            cursor: pointer;
            margin: 0;
        }
        .perm-panel small {
            display: block;
            font-size: 11px;
            color: var(--text-muted);
            margin-top: 6px;
        }

        .system-footer {
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
            border-top: 1px solid var(--border-subtle);
            padding-top: 18px;
            margin-top: 28px;
        }

        @media (max-width: 900px) {
            .sidebar {
                position: fixed;
                left: 0;
                top: 0;
                transform: translateX(-100%);
            }
            .sidebar.open {
                transform: translateX(0);
            }
            .sidebar-backdrop.open {
                display: block;
            }
            .mobile-topbar {
                display: flex;
            }
            .main-content {
                padding: 18px 16px;
            }
            .page-header {
                flex-direction: column;
                align-items: flex-start;
                padding: 20px;
            }
            .search-box {
                width: 100%;
            }
            .search-box input {
                width: 100%;
            }
        }

        @media (max-width: 768px) {
            .form-grid {
                grid-template-columns: 1fr;
            }
        }
    </style>
    <link rel="stylesheet" href="navigation.css">
    <link rel="stylesheet" href="dashboard-layout.css">
</head>
<body>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Navegação lateral do sistema">
        <div>
            <div class="sidebar-top">
                <div class="sidebar-logo-box">
                    <img src="<?php echo htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8'); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
                </div>
                <div class="sidebar-brand-title">No Limite com Cristo</div>
                <div class="sidebar-brand-sub">Plataforma interna</div>
            </div>

            <nav class="sidebar-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a href="<?php echo htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8'); ?>" class="sidebar-link<?php echo $item['active'] ? ' active' : ''; ?>">
                        <span class="nav-icon" aria-hidden="true"><?php echo htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="sidebar-footer">
            <div class="user-badge">
                <div class="user-badge-name"><?php echo htmlspecialchars($nomeUsuario, ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="user-badge-role"><?php echo htmlspecialchars($perfilUsuario, ENT_QUOTES, 'UTF-8'); ?></div>
            </div>
            <a href="logout.php" class="logout-link">
                <span aria-hidden="true">↪</span>
                <span>Sair</span>
            </a>
        </div>
    </aside>

    <main class="main-content">
        <div class="container">
            <div class="mobile-topbar">
                <div class="mobile-brand">
                    <img src="<?php echo htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo">
                    <span>No Limite com Cristo</span>
                </div>
                <button type="button" class="menu-toggle" id="menuToggle" aria-controls="sidebar" aria-expanded="false">
                    ☰ Menu
                </button>
            </div>

            <div class="page-header">
                <div>
                    <h1>Gerenciamento de Usuários do Sistema</h1>
                    <p>Cadastre novos acessos, defina permissões por tela e gerencie contas ativas</p>
                </div>
                <div class="header-counter"><?php echo $totalUsuarios; ?> usuário(s)</div>
            </div>

            <?php if (!empty($erro)): ?>
                <div class="alert-error" role="alert"><?php echo escape_html($erro); ?></div>
            <?php endif; ?>

            <?php if (!empty($mensagem)): ?>
                <div class="alert-success"><?php echo escape_html($mensagem); ?></div>
            <?php endif; ?>

            <!-- Card de Cadastro -->
            <div class="section-card">
                <div class="card-header">
                    <h3>Cadastrar Novo Acesso</h3>
                    <span style="font-size: 12px; color: var(--text-muted);">Acesso exclusivo SuperAdmin</span>
                </div>

                <form method="post" class="form-grid" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
                    <input type="hidden" name="acao" value="criar">

                    <div class="form-group">
                        <label for="nome_completo">Nome Completo</label>
                        <input id="nome_completo" type="text" name="nome_completo" autocomplete="off" required>
                    </div>

                    <div class="form-group">
                        <label for="usuario">Nome de Usuário (login)</label>
                        <input id="usuario" type="text" name="usuario" autocomplete="off" required>
                    </div>

                    <div class="form-group">
                        <label for="email">E-mail</label>
                        <input id="email" type="email" name="email" autocomplete="off" required maxlength="254">
                    </div>

                    <div class="form-group">
                        <label for="senha">Senha Inicial</label>
                        <input id="senha" type="password" name="senha" required minlength="12" maxlength="200" autocomplete="new-password">
                    </div>

                    <div class="form-group">
                        <label for="perfil">Perfil</label>
                        <select id="perfil" name="perfil">
                            <option value="Admin">Admin</option>
                            <option value="SuperAdmin">SuperAdmin</option>
                            <option value="Colaborador">Colaborador</option>
                        </select>
                    </div>

                    <div class="form-group" style="display: flex; align-items: flex-end;">
                        <button type="submit" class="btn btn-silver">Salvar Usuário</button>
                    </div>

                    <fieldset class="permissions-box">
                        <legend>Permissões de Acesso (Páginas / Telas)</legend>
                        <div class="permissions-list">
                            <?php foreach ($paginas as $pagina => $rotulo): ?>
                                <label>
                                    <input type="checkbox" name="paginas[]" value="<?php echo escape_html($pagina); ?>"
                                        <?php echo in_array($pagina, ['enfermagem', 'cozinha'], true) ? '' : 'checked'; ?>>
                                    <?php echo escape_html($rotulo); ?>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="helper-text">As telas de Enfermagem e Cozinha exigem autorização explícita. SuperAdmins mantêm acesso total.</div>
                    </fieldset>
                </form>
            </div>

            <!-- Listagem de Usuários -->
            <div class="action-bar">
                <strong>Usuários Cadastrados</strong>
                <div class="search-box">
                    <input type="text" id="filtroUsuarios" autocomplete="off" placeholder="Pesquisar usuário, nome ou perfil..." onkeyup="filtrarUsuarios()">
                </div>
            </div>

            <div class="card-table">
                <table id="tabelaUsuarios">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Usuário</th>
                            <th>Nome</th>
                            <th>Perfil</th>
                            <th>Status</th>
                            <th>Último Acesso</th>
                            <th>Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($row = $usuarios->fetch_assoc()): ?>
                            <?php
                                $userId = (int) $row['id'];
                                $textoBusca = mb_strtolower(
                                    $userId . ' ' . ($row['usuario'] ?? '') . ' ' . ($row['nome_completo'] ?? '') . ' ' . ($row['email'] ?? '') . ' ' . ($row['perfil'] ?? '') . ' ' . ($row['status'] ?? ''),
                                    'UTF-8'
                                );
                            ?>
                            <tr data-busca="<?php echo htmlspecialchars($textoBusca, ENT_QUOTES, 'UTF-8'); ?>">
                                <td><?php echo $userId; ?></td>
                                <td><strong style="color: var(--text-primary);"><?php echo escape_html($row['usuario']); ?></strong></td>
                                <td><?php echo escape_html($row['nome_completo']); ?></td>
                                <td><?php echo escape_html($row['perfil']); ?></td>
                                <td>
                                    <span class="badge <?php echo $row['status'] === 'Ativo' ? 'badge-active' : 'badge-inactive'; ?>">
                                        <?php echo escape_html($row['status']); ?>
                                    </span>
                                </td>
                                <td><?php echo escape_html($row['ultimo_acesso'] ?? 'Nunca'); ?></td>
                                <td class="actions">
                                    <details>
                                        <summary>Permissões</summary>
                                        <form method="post" class="perm-panel">
                                            <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
                                            <input type="hidden" name="acao" value="permissoes">
                                            <input type="hidden" name="usuario_id" value="<?php echo $userId; ?>">
                                            <?php foreach ($paginas as $pagina => $rotulo): ?>
                                                <label>
                                                    <input type="checkbox" name="paginas[]" value="<?php echo escape_html($pagina); ?>"
                                                        <?php echo $row['perfil'] === 'SuperAdmin' || in_array($pagina, $permissoesPorUsuario[$userId] ?? [], true) ? 'checked' : ''; ?>
                                                        <?php echo $row['perfil'] === 'SuperAdmin' ? 'disabled' : ''; ?>>
                                                    <?php echo escape_html($rotulo); ?>
                                                </label>
                                            <?php endforeach; ?>
                                            <?php if ($row['perfil'] === 'SuperAdmin'): ?>
                                                <small>Acesso total para SuperAdmin.</small>
                                            <?php endif; ?>
                                            <button type="submit" class="btn btn-save-perm">Salvar permissões</button>
                                        </form>
                                    </details>
                                    <div class="actions-row">
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
                                            <input type="hidden" name="acao" value="status">
                                            <input type="hidden" name="usuario_id" value="<?php echo $userId; ?>">
                                            <button type="submit" class="btn btn-sm btn-secondary" <?php echo $userId === (int) $_SESSION['usuario_id'] ? 'disabled' : ''; ?>>
                                                <?php echo $row['status'] === 'Ativo' ? 'Inativar' : 'Ativar'; ?>
                                            </button>
                                        </form>
                                        <form method="post" onsubmit="return confirm('Confirma a exclusão permanente deste usuário? Esta ação não pode ser desfeita.');">
                                            <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
                                            <input type="hidden" name="acao" value="excluir">
                                            <input type="hidden" name="usuario_id" value="<?php echo $userId; ?>">
                                            <button type="submit" class="btn btn-sm btn-danger" <?php echo $userId === (int) $_SESSION['usuario_id'] ? 'disabled' : ''; ?>>Excluir</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>

            <footer class="system-footer">
                Acampamento "No Limite com Cristo" • Plataforma interna de gestão
            </footer>
        </div>
    </main>
</div>

<script>
const sidebar = document.getElementById('sidebar');
const backdrop = document.getElementById('sidebarBackdrop');
const toggleBtn = document.getElementById('menuToggle');

function setSidebarOpen(open) {
    sidebar.classList.toggle('open', open);
    backdrop.classList.toggle('open', open);
    if (toggleBtn) {
        toggleBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
}

if (toggleBtn) {
    toggleBtn.addEventListener('click', () => {
        setSidebarOpen(!sidebar.classList.contains('open'));
    });
}

if (backdrop) {
    backdrop.addEventListener('click', () => setSidebarOpen(false));
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && sidebar.classList.contains('open')) {
        setSidebarOpen(false);
    }
});

function filtrarUsuarios() {
    const input = document.getElementById('filtroUsuarios');
    if (!input) return;
    const termo = input.value.toLowerCase();
    const linhas = document.querySelectorAll('#tabelaUsuarios tbody tr');

    linhas.forEach(linha => {
        const dados = linha.getAttribute('data-busca');
        if (dados !== null) {
            linha.style.display = dados.includes(termo) ? '' : 'none';
        }
    });
}
</script>

</body>
</html>
<?php
if (isset($conn)) {
    $conn->close();
}
?>