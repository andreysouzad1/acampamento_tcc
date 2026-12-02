<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
initialize_auth($conn);
require_login($conn);

function h(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function t(?string $value): string
{
    return trim((string) ($value ?? ''));
}

function format_brl(float $valor): string
{
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

$isSuperAdmin = (($_SESSION['usuario_perfil'] ?? '') === 'SuperAdmin');
$podeFinanceiro = $isSuperAdmin || (function_exists('user_can_access_page') && user_can_access_page($conn, 'financeiro'));

if (!$podeFinanceiro) {
    header('Location: dashboard.php');
    exit();
}

// Valor padrão da inscrição (pode ser ajustado na interface e guardado na sessão)
if (!isset($_SESSION['valor_inscricao_padrao'])) {
    $_SESSION['valor_inscricao_padrao'] = 150.00;
}

$mensagemSucesso = '';
$mensagemErro = '';

// Ações via POST (Atualizar valor unitário ou alternar status de pagamento)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $acao = $_POST['acao'] ?? '';

    if ($acao === 'atualizar_valor') {
        $valorBruto = str_replace(['R$', ' ', '.'], '', (string) ($_POST['valor_unitario'] ?? ''));
        $valorBruto = str_replace(',', '.', $valorBruto);
        if (is_numeric($valorBruto) && (float) $valorBruto >= 0) {
            $_SESSION['valor_inscricao_padrao'] = round((float) $valorBruto, 2);
            $mensagemSucesso = 'Valor unitário da inscrição atualizado para ' . format_brl($_SESSION['valor_inscricao_padrao']) . '.';
        } else {
            $mensagemErro = 'Informe um valor numérico válido para a inscrição.';
        }
    } elseif ($acao === 'alterar_status') {
        $idInscricao = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        $novoStatus = ($_POST['novo_status'] ?? '') === 'Pago' ? 'Pago' : 'Pendente';

        if ($idInscricao) {
            $stmtNome = $conn->prepare('SELECT nome FROM inscricoes WHERE id = ?');
            $stmtNome->bind_param('i', $idInscricao);
            $stmtNome->execute();
            $resNome = $stmtNome->get_result()->fetch_assoc();
            $stmtNome->close();

            if ($resNome) {
                $stmtUpd = $conn->prepare('UPDATE inscricoes SET status_pagamento = ? WHERE id = ?');
                $stmtUpd->bind_param('si', $novoStatus, $idInscricao);
                $stmtUpd->execute();
                $stmtUpd->close();

                audit_event(
                    $conn,
                    'financeiro',
                    (int) $_SESSION['usuario_id'],
                    (string) $_SESSION['usuario_nome'],
                    'Alteração de status de pagamento',
                    'Inscrição ID ' . $idInscricao . ' (' . ($resNome['nome'] ?? '') . ') marcada como ' . $novoStatus . '.',
                    'sucesso'
                );

                $mensagemSucesso = 'Status de pagamento de ' . ($resNome['nome'] ?? 'inscrito') . ' atualizado para ' . $novoStatus . '.';
            } else {
                $mensagemErro = 'Inscrição não encontrada.';
            }
        }
    }
}

$valorUnitario = (float) $_SESSION['valor_inscricao_padrao'];

// Exportação CSV do relatório financeiro (contingência e prestação de contas)
if (isset($_GET['exportar']) && $_GET['exportar'] === 'csv') {
    $sqlExport = "SELECT id, nome, cpf, telefone, codigo_mala, status_pagamento FROM inscricoes ORDER BY status_pagamento DESC, nome ASC";
    $resExport = $conn->query($sqlExport);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="financeiro_acampamento_' . date('Y-m-d_His') . '.csv"');

    $out = fopen('php://output', 'w');
    // BOM UTF-8 para abrir corretamente no Excel
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
    fputcsv($out, ['ID', 'Nome', 'CPF', 'Telefone', 'Mala', 'Status Pagamento', 'Valor Inscricao (R$)'], ';');

    if ($resExport) {
        while ($r = $resExport->fetch_assoc()) {
            $status = ($r['status_pagamento'] ?? '') === 'Pendente' ? 'Pendente' : 'Pago';
            fputcsv($out, [
                (int) ($r['id'] ?? 0),
                $r['nome'] ?? '',
                $r['cpf'] ?? '',
                $r['telefone'] ?? '',
                $r['codigo_mala'] ?? '',
                $status,
                number_format($valorUnitario, 2, ',', '.'),
            ], ';');
        }
    }
    fclose($out);
    if (isset($conn)) {
        $conn->close();
    }
    exit();
}

// Consulta principal das inscrições
$sql = "SELECT * FROM inscricoes ORDER BY CASE WHEN status_pagamento = 'Pendente' THEN 0 ELSE 1 END, id DESC";
$result = $conn->query($sql);

$inscricoes = [];
$total_inscritos = 0;
$total_pagos = 0;
$total_pendentes = 0;

if ($result) {
    while ($row = $result->fetch_assoc()) {
        $inscricoes[] = $row;
        $total_inscritos++;
        if (($row['status_pagamento'] ?? '') === 'Pendente') {
            $total_pendentes++;
        } else {
            $total_pagos++;
        }
    }
}

// Cálculos Financeiros
$valor_total_previsto = $total_inscritos * $valorUnitario;
$valor_total_pago = $total_pagos * $valorUnitario;
$valor_total_pendente = $total_pendentes * $valorUnitario;

$perc_pago = $total_inscritos > 0 ? round(($total_pagos / $total_inscritos) * 100) : 0;
$perc_pendente = $total_inscritos > 0 ? round(($total_pendentes / $total_inscritos) * 100) : 0;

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
        'href' => 'financeiro.php',
        'icon' => '💰',
        'label' => 'Financeiro',
        'visible' => $podeFinanceiro,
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
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'financeiro.php'], $otherSidebarItems));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Financeiro - Acampamento "No Limite com Cristo"</title>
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
        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .btn-export {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 13px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            color: var(--text-primary);
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
            transition: background-color 0.15s, border-color 0.15s;
        }
        .btn-export:hover {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
        }

        .alert-banner {
            padding: 12px 15px;
            border-radius: 6px;
            margin-bottom: 18px;
            font-size: 13px;
            font-weight: 600;
        }
        .alert-success {
            background: rgba(21, 128, 61, 0.2);
            border: 1px solid rgba(34, 197, 94, 0.35);
            color: #86efac;
        }
        .alert-error {
            background: rgba(153, 27, 27, 0.22);
            border: 1px solid rgba(223, 25, 25, 0.45);
            color: #fecaca;
        }

        /* Métricas financeiras */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }
        .metric-card {
            background: var(--bg-card);
            padding: 18px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.35);
        }
        .metric-card h4 {
            margin: 0 0 8px 0;
            font-size: 11px;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.06em;
            font-weight: 700;
        }
        .metric-card .big-number {
            font-size: 25px;
            font-weight: 700;
            color: var(--text-primary);
        }
        .metric-sub {
            font-size: 11.5px;
            color: var(--text-muted);
            margin-top: 6px;
        }

        /* Painel de arrecadação e configuração de valor */
        .finance-overview-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.45fr) minmax(0, 1fr);
            gap: 16px;
            margin-bottom: 22px;
        }
        .panel-card {
            background: var(--bg-card);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.35);
        }
        .panel-card h3 {
            margin: 0 0 14px 0;
            font-size: 14px;
            color: var(--text-primary);
            font-weight: 700;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border-subtle);
        }
        .progress-bar-container {
            display: flex;
            height: 16px;
            border-radius: 8px;
            overflow: hidden;
            background: var(--bg-input);
            border: 1px solid var(--border-subtle);
            gap: 2px;
            margin-bottom: 12px;
        }
        .progress-paid {
            background: #22c55e;
            height: 100%;
        }
        .progress-pending {
            background: #f59e0b;
            height: 100%;
        }
        .finance-legend {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            font-size: 13px;
            font-weight: 600;
        }
        .legend-dot {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            margin-right: 6px;
        }

        .valor-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .valor-form input {
            flex: 1;
            min-width: 130px;
            padding: 8px 12px;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            font-size: 13px;
            background: var(--bg-input);
            color: var(--text-primary);
            outline: none;
        }
        .valor-form input:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }
        .btn-silver {
            padding: 8px 14px;
            border-radius: 6px;
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border: 1px solid #e2e8f0;
            color: #090b0f;
            font: inherit;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
        }
        .btn-silver:hover {
            background: #ffffff;
        }

        /* Filtros rápidos de status */
        .status-tabs {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }
        .btn-tab {
            background-color: var(--bg-elevated);
            color: var(--text-secondary);
            border: 1px solid var(--border-strong);
            padding: 7px 13px;
            border-radius: 6px;
            font: inherit;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
        }
        .btn-tab:hover {
            background-color: var(--bg-card-hover);
            color: var(--text-primary);
            border-color: var(--silver-highlight);
        }
        .btn-tab.is-active {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border-color: #e2e8f0;
            color: #090b0f;
            font-weight: 700;
        }

        /* Tabela */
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
        }
        .search-box input::placeholder {
            color: #5c6472;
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
            text-align: left;
            font-size: 13px;
            white-space: nowrap;
        }
        th {
            background: var(--bg-sidebar);
            color: var(--text-muted);
            padding: 12px 14px;
            font-weight: 700;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            border-bottom: 1px solid var(--border-subtle);
        }
        td {
            padding: 12px 14px;
            border-bottom: 1px solid var(--border-subtle);
            color: var(--text-secondary);
            vertical-align: middle;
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
        .badge-pending {
            background: rgba(217, 119, 6, 0.18);
            border: 1px solid rgba(245, 158, 11, 0.35);
            color: #fcd34d;
        }
        .badge-paid {
            background: rgba(21, 128, 61, 0.2);
            border: 1px solid rgba(34, 197, 94, 0.35);
            color: #86efac;
        }
        .codigo-badge {
            font-family: monospace;
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            padding: 3px 7px;
            border-radius: 4px;
            font-weight: 700;
            color: var(--text-primary);
        }

        .btn-acao {
            padding: 5px 10px;
            border-radius: 5px;
            font-family: inherit;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
        }
        .btn-confirmar {
            background: rgba(21, 128, 61, 0.24);
            color: #86efac;
            border: 1px solid rgba(34, 197, 94, 0.4);
        }
        .btn-confirmar:hover {
            background: rgba(21, 128, 61, 0.42);
            color: #ffffff;
        }
        .btn-pendente {
            background: rgba(217, 119, 6, 0.2);
            color: #fcd34d;
            border: 1px solid rgba(245, 158, 11, 0.38);
        }
        .btn-pendente:hover {
            background: rgba(217, 119, 6, 0.36);
            color: #ffffff;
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
            .finance-overview-grid {
                grid-template-columns: 1fr;
            }
            .search-box {
                width: 100%;
            }
            .search-box input {
                width: 100%;
            }
        }
    </style>
    <link rel="stylesheet" href="navigation.css">
</head>
<body>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Navegação lateral do sistema">
        <div>
            <div class="sidebar-top">
                <div class="sidebar-logo-box">
                    <img src="<?php echo h($logoPath); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
                </div>
                <div class="sidebar-brand-title">No Limite com Cristo</div>
                <div class="sidebar-brand-sub">Plataforma interna</div>
            </div>

            <nav class="sidebar-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a href="<?php echo h($item['href']); ?>" class="sidebar-link<?php echo $item['active'] ? ' active' : ''; ?>">
                        <span class="nav-icon" aria-hidden="true"><?php echo h($item['icon']); ?></span>
                        <span><?php echo h($item['label']); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="sidebar-footer">
            <div class="user-badge">
                <div class="user-badge-name"><?php echo h($nomeUsuario); ?></div>
                <div class="user-badge-role"><?php echo h($perfilUsuario); ?></div>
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
                    <img src="<?php echo h($logoPath); ?>" alt="Logo">
                    <span>No Limite com Cristo</span>
                </div>
                <button type="button" class="menu-toggle" id="menuToggle" aria-controls="sidebar" aria-expanded="false">
                    ☰ Menu
                </button>
            </div>

            <div class="page-header">
                <div>
                    <h1>Controle Financeiro</h1>
                    <p>Acompanhamento de arrecadação, pagamentos confirmados e pendências das inscrições</p>
                </div>
                <div class="header-actions">
                    <a href="financeiro.php?exportar=csv" class="btn-export">⬇ Exportar CSV</a>
                </div>
            </div>

            <?php if ($mensagemSucesso !== ''): ?>
                <div class="alert-banner alert-success"><?php echo h($mensagemSucesso); ?></div>
            <?php endif; ?>

            <?php if ($mensagemErro !== ''): ?>
                <div class="alert-banner alert-error"><?php echo h($mensagemErro); ?></div>
            <?php endif; ?>

            <div class="metrics-grid">
                <div class="metric-card">
                    <h4>Total Previsto (Bruto)</h4>
                    <div class="big-number"><?php echo h(format_brl($valor_total_previsto)); ?></div>
                    <span class="metric-sub"><?php echo $total_inscritos; ?> inscrição(ões) × <?php echo h(format_brl($valorUnitario)); ?></span>
                </div>

                <div class="metric-card">
                    <h4>Total Já Pago (Caixa)</h4>
                    <div class="big-number" style="color: #86efac;"><?php echo h(format_brl($valor_total_pago)); ?></div>
                    <span class="metric-sub"><strong style="color: #86efac;"><?php echo $total_pagos; ?></strong> inscrito(s) confirmado(s)</span>
                </div>

                <div class="metric-card">
                    <h4>Falta Receber (Pendente)</h4>
                    <div class="big-number" style="color: #fcd34d;"><?php echo h(format_brl($valor_total_pendente)); ?></div>
                    <span class="metric-sub"><strong style="color: #fcd34d;"><?php echo $total_pendentes; ?></strong> pagamento(s) aguardando</span>
                </div>

                <div class="metric-card">
                    <h4>Taxa de Arrecadação</h4>
                    <div class="big-number" style="color: var(--silver-highlight);"><?php echo $perc_pago; ?>%</div>
                    <span class="metric-sub">Adimplência atual do evento</span>
                </div>
            </div>

            <div class="finance-overview-grid">
                <div class="panel-card">
                    <h3>Progresso de Arrecadação</h3>
                    <div class="progress-bar-container">
                        <div class="progress-paid" style="width: <?php echo $perc_pago; ?>%;" title="Pago: <?php echo h(format_brl($valor_total_pago)); ?> (<?php echo $perc_pago; ?>%)"></div>
                        <div class="progress-pending" style="width: <?php echo $perc_pendente; ?>%;" title="Pendente: <?php echo h(format_brl($valor_total_pendente)); ?> (<?php echo $perc_pendente; ?>%)"></div>
                    </div>
                    <div class="finance-legend">
                        <div style="color: #86efac;">
                            <span class="legend-dot" style="background: #22c55e;"></span>
                            Pago: <strong><?php echo $total_pagos; ?></strong> (<?php echo h(format_brl($valor_total_pago)); ?> • <?php echo $perc_pago; ?>%)
                        </div>
                        <div style="color: #fcd34d;">
                            <span class="legend-dot" style="background: #f59e0b;"></span>
                            Pendente: <strong><?php echo $total_pendentes; ?></strong> (<?php echo h(format_brl($valor_total_pendente)); ?> • <?php echo $perc_pendente; ?>%)
                        </div>
                    </div>
                </div>

                <div class="panel-card">
                    <h3>Valor Unitário da Inscrição</h3>
                    <form method="post" class="valor-form">
                        <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                        <input type="hidden" name="acao" value="atualizar_valor">
                        <input
                            type="text"
                            name="valor_unitario"
                            value="<?php echo h(number_format($valorUnitario, 2, ',', '.')); ?>"
                            placeholder="Ex: 150,00"
                            aria-label="Valor unitário da inscrição em reais"
                            required
                        >
                        <button type="submit" class="btn-silver">Atualizar Valor</button>
                    </form>
                    <p class="metric-sub" style="margin-top: 10px;">
                        Base de cálculo aplicada sobre todas as inscrições ativas.
                    </p>
                </div>
            </div>

            <div class="status-tabs" role="group" aria-label="Filtrar inscrições por status financeiro">
                <button type="button" class="btn-tab is-active" onclick="filtrarPorStatus('todos', this)">Todos (<?php echo $total_inscritos; ?>)</button>
                <button type="button" class="btn-tab" onclick="filtrarPorStatus('Pendente', this)">Não Pagos / Pendentes (<?php echo $total_pendentes; ?>)</button>
                <button type="button" class="btn-tab" onclick="filtrarPorStatus('Pago', this)">Pagos (<?php echo $total_pagos; ?>)</button>
            </div>

            <div class="action-bar">
                <strong>Relação Financeira por Inscrito</strong>
                <div class="search-box">
                    <input type="text" id="searchInput" autocomplete="off" placeholder="Pesquisar por nome, CPF ou mala..." onkeyup="aplicarFiltros()">
                </div>
            </div>

            <div class="card-table">
                <table id="tabelaFinanceiro">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Nome</th>
                            <th>CPF</th>
                            <th>Telefone</th>
                            <th>Mala</th>
                            <th>Valor</th>
                            <th>Status</th>
                            <th style="text-align: center;">Ação Rápida</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($total_inscritos > 0): ?>
                            <?php foreach ($inscricoes as $row): ?>
                                <?php
                                    $isPendente = (($row['status_pagamento'] ?? '') === 'Pendente');
                                    $statusAtual = $isPendente ? 'Pendente' : 'Pago';
                                    $proximoStatus = $isPendente ? 'Pago' : 'Pendente';
                                ?>
                                <tr data-status="<?php echo h($statusAtual); ?>">
                                    <td><?php echo (int) ($row['id'] ?? 0); ?></td>
                                    <td><strong style="color: var(--text-primary);"><?php echo h($row['nome'] ?? ''); ?></strong></td>
                                    <td><?php echo h($row['cpf'] ?? ''); ?></td>
                                    <td><?php echo h(($row['telefone'] ?? '') !== '' ? $row['telefone'] : '-'); ?></td>
                                    <td><span class="codigo-badge"><?php echo h($row['codigo_mala'] ?? ''); ?></span></td>
                                    <td><strong style="color: var(--text-primary);"><?php echo h(format_brl($valorUnitario)); ?></strong></td>
                                    <td>
                                        <?php if ($isPendente): ?>
                                            <span class="badge badge-pending">Pendente</span>
                                        <?php else: ?>
                                            <span class="badge badge-paid">Pago</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: center;">
                                        <form method="post" style="display: inline;">
                                            <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                            <input type="hidden" name="acao" value="alterar_status">
                                            <input type="hidden" name="id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
                                            <input type="hidden" name="novo_status" value="<?php echo h($proximoStatus); ?>">
                                            <?php if ($isPendente): ?>
                                                <button type="submit" class="btn-acao btn-confirmar">Confirmar Pago</button>
                                            <?php else: ?>
                                                <button type="submit" class="btn-acao btn-pendente">Marcar Pendente</button>
                                            <?php endif; ?>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="8" style="text-align: center; padding: 30px; color: var(--text-muted);">Nenhuma inscrição encontrada na base de dados.</td>
                            </tr>
                        <?php endif; ?>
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

let statusSelecionado = 'todos';

function filtrarPorStatus(status, botao) {
    statusSelecionado = status;
    document.querySelectorAll('.btn-tab').forEach(btn => btn.classList.remove('is-active'));
    if (botao) {
        botao.classList.add('is-active');
    }
    aplicarFiltros();
}

function aplicarFiltros() {
    const input = document.getElementById('searchInput');
    const termo = input ? input.value.toLowerCase().trim() : '';
    const tabela = document.getElementById('tabelaFinanceiro');
    if (!tabela) return;

    const linhas = tabela.querySelectorAll('tbody tr');
    linhas.forEach(tr => {
        const statusLinha = tr.dataset.status || '';
        if (!statusLinha) return;

        const txtNome = (tr.cells[1]?.textContent || '').toLowerCase();
        const txtCpf = (tr.cells[2]?.textContent || '').toLowerCase();
        const txtMala = (tr.cells[4]?.textContent || '').toLowerCase();

        const matchTexto = termo === '' ||
            txtNome.includes(termo) ||
            txtCpf.includes(termo) ||
            txtMala.includes(termo);

        const matchStatus = statusSelecionado === 'todos' || statusLinha === statusSelecionado;

        tr.style.display = (matchTexto && matchStatus) ? '' : 'none';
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