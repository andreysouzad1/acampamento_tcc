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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'excluir') {
    verify_csrf();
    $idExcluir = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    if ($idExcluir) {
        $stmt = $conn->prepare('SELECT id FROM inscricoes WHERE id = ?');
        $stmt->bind_param('i', $idExcluir);
        $stmt->execute();
        $exists = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        $stmt = $conn->prepare('DELETE FROM inscricoes WHERE id = ?');
        $stmt->bind_param('i', $idExcluir);
        $stmt->execute();
        $stmt->close();
        if ($exists) {
            audit_event(
                $conn,
                'administrativo',
                (int) $_SESSION['usuario_id'],
                (string) $_SESSION['usuario_nome'],
                'Exclusão de inscrição',
                'Registro de inscrição ' . $idExcluir . ' excluído.',
                'sucesso'
            );
        }
        header('Location: dashboard.php');
        exit();
    }
}

// Consulta para buscar todas as inscrições ordenadas da mais recente para a mais antiga
$sql = "SELECT * FROM inscricoes ORDER BY id DESC";
$result = $conn->query($sql);

// Estatísticas Gerais
$total_inscritos = $result ? (int) $result->num_rows : 0;

// Pagamentos Pendentes / Confirmados
$sql_pendentes = "SELECT COUNT(*) as total FROM inscricoes WHERE status_pagamento = 'Pendente'";
$total_pendentes = (int) ($conn->query($sql_pendentes)->fetch_assoc()['total'] ?? 0);
$total_pagos = max(0, $total_inscritos - $total_pendentes);

// Estatísticas por Gênero (Compatível com Homem/Mulher)
$sql_genero = "SELECT genero, COUNT(*) as total FROM inscricoes GROUP BY genero";
$res_genero = $conn->query($sql_genero);
$totais_genero = [];
while ($g = $res_genero->fetch_assoc()) {
    $chaveGenero = t($g['genero'] ?? '');
    if ($chaveGenero !== '') {
        $totais_genero[$chaveGenero] = (int) ($g['total'] ?? 0);
    }
}

$fem = ($totais_genero['Feminino'] ?? 0)
     + ($totais_genero['Mulher'] ?? 0)
     + ($totais_genero['mulher'] ?? 0);

$masc = ($totais_genero['Masculino'] ?? 0)
      + ($totais_genero['Homem'] ?? 0)
      + ($totais_genero['homem'] ?? 0);

$perc_fem = $total_inscritos > 0 ? round(($fem / $total_inscritos) * 100) : 0;
$perc_masc = $total_inscritos > 0 ? round(($masc / $total_inscritos) * 100) : 0;

// Estatísticas por Bairro e Estado
$sql_bairros = "SELECT bairro, estado, COUNT(*) as total FROM inscricoes GROUP BY bairro, estado ORDER BY total DESC";
$res_bairros = $conn->query($sql_bairros);
$lista_bairros = [];
$maior_bairro_total = 1;

while ($b = $res_bairros->fetch_assoc()) {
    $bairroLimpo = t($b['bairro'] ?? '');
    $estadoLimpo = t($b['estado'] ?? '');

    $nome_bairro = $bairroLimpo !== '' ? $bairroLimpo : 'Não Informado';
    $nome_estado = $estadoLimpo !== '' ? $estadoLimpo : 'PR';

    $chave_localizacao = $nome_bairro . ' - ' . $nome_estado;
    $lista_bairros[$chave_localizacao] = (int) ($b['total'] ?? 0);
}

if (!empty($lista_bairros)) {
    $maior_bairro_total = max($lista_bairros);
}

// Estatísticas de Tamanhos de Camisetas
$sql_camisas = "SELECT tamanho_camiseta, COUNT(*) as total FROM inscricoes GROUP BY tamanho_camiseta";
$res_camisas = $conn->query($sql_camisas);
$totais_camisas = ['P' => 0, 'M' => 0, 'G' => 0, 'GG' => 0, 'G1' => 0, 'G2' => 0, 'G3' => 0];
while ($c = $res_camisas->fetch_assoc()) {
    $tamanho = t($c['tamanho_camiseta'] ?? '');
    if ($tamanho !== '' && isset($totais_camisas[$tamanho])) {
        $totais_camisas[$tamanho] = (int) ($c['total'] ?? 0);
    }
}

// Participantes com Restrições Alimentares
$sql_restricao = "SELECT COUNT(*) as total FROM inscricoes WHERE restricao_alimentar = 'Sim'";
$total_restricoes = (int) ($conn->query($sql_restricao)->fetch_assoc()['total'] ?? 0);

// Participantes com Alergias
$sql_alergia = "SELECT COUNT(*) as total FROM inscricoes WHERE alergia = 'Sim'";
$total_alergias = (int) ($conn->query($sql_alergia)->fetch_assoc()['total'] ?? 0);

// Participantes com Medicamento Controlado
$sql_med = "SELECT COUNT(*) as total FROM inscricoes WHERE medicamento_controlado = 'Sim'";
$total_med = (int) ($conn->query($sql_med)->fetch_assoc()['total'] ?? 0);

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
        'icon' => 'form',
        'label' => 'Nova Inscrição',
        'visible' => true,
    ],
    [
        'href' => 'dashboard.php',
        'icon' => 'dashboard',
        'label' => 'Painel Geral',
        'visible' => true,
    ],
    [
        'href' => 'comunicacao.php',
        'icon' => 'chat',
        'label' => 'Comunicação',
        'visible' => true,
    ],
    [
        'href' => 'buscar_mala.php',
        'icon' => 'luggage',
        'label' => 'Malas',
        'visible' => true,
    ],
    [
        'href' => 'enfermagem.php',
        'icon' => 'health',
        'label' => 'Enfermagem',
        'visible' => $podeEnfermagem,
    ],
    [
        'href' => 'cozinha.php',
        'icon' => 'kitchen',
        'label' => 'Cozinha',
        'visible' => $podeCozinha,
    ],
    [
        'href' => 'admin_usuarios.php',
        'icon' => 'users',
        'label' => 'Usuários',
        'visible' => $isSuperAdmin,
    ],
    [
        'href' => 'logs_auditoria.php',
        'icon' => 'shield',
        'label' => 'Auditoria',
        'visible' => $isSuperAdmin,
    ],
];

$otherSidebarItems = array_values(array_filter($otherSidebarItems, static fn(array $item): bool => $item['visible']));
usort($otherSidebarItems, static fn(array $a, array $b): int => strcoll($a['label'], $b['label']));

$sidebarItems = array_merge([
    [
        'href' => 'home.php',
        'icon' => 'home',
        'label' => 'Início',
        'active' => false,
    ],
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'dashboard.php'], $otherSidebarItems));

function render_nav_icon(string $type): string
{
    if ($type === 'dollar') {
        return '<span style="font-size:15px;font-weight:800;line-height:1;font-family:inherit;" aria-hidden="true">$</span>';
    }
    if ($type === 'clock') {
        return '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/></svg>';
    }

    $paths = [
        'home' => '<path d="M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5z"/>',
        'form' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm0 2.5L18.5 9H14V4.5zM8 13h8v1.5H8V13zm0 3.5h5.5V18H8v-1.5z"/>',
        'dashboard' => '<path d="M4 4h7v8H4V4zm9 0h7v5h-7V4zm0 7h7v9h-7v-9zM4 14h7v6H4v-6z"/>',
        'chat' => '<path d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H8l-4 4V6a2 2 0 0 1 2-2z"/>',
        'luggage' => '<path d="M9 4a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2h3a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h3V4zm2 2h2V4h-2v2zm-3 4v9h1.5v-9H8zm3.25 0v9h1.5v-9h-1.5zm3.25 0v9H16v-9h-1.5z"/>',
        'health' => '<path d="M9.5 3h5v6.5H21v5h-6.5V21h-5v-6.5H3v-5h6.5V3z"/>',
        'kitchen' => '<path d="M7 3v8.2a2.5 2.5 0 0 1-1.5 2.3V21H4v-7.5A2.5 2.5 0 0 1 2.5 11.2V3H4v6.5h1V3h2zm11 0a3 3 0 0 1 3 3v6h-2.5V21H17v-7.5h-1V6a3 3 0 0 1 2-3z"/>',
        'users' => '<path d="M16 11a3 3 0 1 0-3-3 3 3 0 0 0 3 3zm-8 0a2.5 2.5 0 1 0-2.5-2.5A2.5 2.5 0 0 0 8 11zm8 2c-2.33 0-7 1.17-7 3.5V19h14v-2.5c0-2.33-4.67-3.5-7-3.5zm-8 .5c-.29 0-.62.02-.97.05C5.56 13.73 3 14.64 3 16.5V19h4v-2.5c0-1.15.46-2.15 1.24-2.92-.08-.03-.16-.05-.24-.08z"/>',
        'shield' => '<path d="M12 2L4 5.5v6.2c0 5.1 3.4 9.8 8 11.3 4.6-1.5 8-6.2 8-11.3V5.5L12 2z"/>',
    ];
    $svg = $paths[$type] ?? $paths['dashboard'];
    return '<svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true">' . $svg . '</svg>';
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Painel Geral - Acampamento "No Limite com Cristo"</title>
    <style>
        :root {
            color-scheme: dark;
            --bg-page: #050608;
            --bg-sidebar: #090b0f;
            --bg-card: #0c0e12;
            --bg-card-hover: #11151d;
            --bg-elevated: #141821;
            --bg-input: #07080b;
            --border-subtle: #1d222d;
            --border-strong: #2c3445;
            --border-input: #252b38;
            --accent-red: #c81414;
            --accent-red-soft: rgba(200, 20, 20, 0.14);
            --accent-green-soft: rgba(21, 128, 61, 0.18);
            --silver-highlight: #e2e8f0;
            --silver-btn: #cbd5e1;
            --silver-btn-hover: #f8fafc;
            --text-primary: #f8fafc;
            --text-secondary: #cbd5e1;
            --text-muted: #8b95a5;
            --icon-neutral: #94a3b8;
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
            -webkit-font-smoothing: antialiased;
        }

        .app-shell {
            display: flex;
            min-height: 100vh;
        }

        /* Aba lateral */
        .sidebar {
            width: 238px;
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
            padding: 18px 14px 16px;
            border-bottom: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 8px;
        }
        .sidebar-logo-box {
            width: 100%;
            max-width: 138px;
            padding: 6px;
            border-radius: 8px;
            background: #000000;
            border: 1px solid var(--border-subtle);
        }
        .sidebar-logo-box img {
            display: block;
            width: 100%;
            max-height: 84px;
            object-fit: contain;
        }
        .sidebar-brand-title {
            color: var(--text-primary);
            font-size: 13px;
            font-weight: 700;
            line-height: 1.3;
            letter-spacing: -0.01em;
        }
        .sidebar-brand-sub {
            color: var(--text-muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 0.11em;
            text-transform: uppercase;
        }
        .sidebar-nav {
            padding: 12px 10px;
            display: flex;
            flex-direction: column;
            gap: 3px;
            flex: 1;
        }
        .sidebar-link {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 11px;
            border-radius: 6px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
            border: 1px solid transparent;
            transition: background-color 0.15s ease, color 0.15s ease, border-color 0.15s ease;
        }
        .sidebar-link .nav-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            flex-shrink: 0;
            color: var(--icon-neutral);
            transition: color 0.15s ease;
        }
        .sidebar-link:hover {
            background: var(--bg-elevated);
            color: var(--text-primary);
        }
        .sidebar-link:hover .nav-icon {
            color: var(--silver-highlight);
        }
        .sidebar-link.active {
            background: var(--accent-red-soft);
            color: var(--text-primary);
            border-color: rgba(200, 20, 20, 0.42);
            font-weight: 600;
        }
        .sidebar-link.active .nav-icon {
            color: #f87171;
        }

        .sidebar-footer {
            padding: 12px 10px;
            border-top: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            gap: 8px;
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
            padding: 8px 12px;
            border-radius: 6px;
            background: rgba(153, 27, 27, 0.18);
            border: 1px solid rgba(200, 20, 20, 0.35);
            color: #fca5a5;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .logout-link:hover {
            background: rgba(185, 28, 28, 0.32);
            color: #ffffff;
        }

        /* Área principal */
        .main-content {
            flex: 1;
            min-width: 0;
            padding: 24px 26px;
        }
        .container {
            width: 100%;
            max-width: 1540px;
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
            margin-bottom: 18px;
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

        /* Cabeçalho */
        .page-header {
            position: relative;
            background: linear-gradient(180deg, #11151e 0%, #090b0f 100%);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 20px 24px;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            overflow: hidden;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.35);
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
            font-size: 20px;
            color: var(--text-primary);
            margin: 0 0 4px 0;
            font-weight: 700;
            letter-spacing: -0.015em;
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
            flex-shrink: 0;
        }
        .header-counter {
            padding: 7px 12px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        .btn-nova-inscricao {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 6px;
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border: 1px solid #e2e8f0;
            color: #090b0f;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 700;
            white-space: nowrap;
            transition: background 0.15s ease;
        }
        .btn-nova-inscricao:hover {
            background: #ffffff;
        }

        /* Grade superior: KPIs + Indicadores */
        .overview-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.22fr);
            gap: 16px;
            margin-bottom: 20px;
            align-items: stretch;
        }
        .kpi-stack {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        .kpi-tile {
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 15px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.3);
            transition: border-color 0.15s ease, background-color 0.15s ease;
        }
        .kpi-tile:hover {
            border-color: var(--border-strong);
            background: var(--bg-card-hover);
        }
        .kpi-label {
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--text-muted);
            margin-bottom: 5px;
        }
        .kpi-value {
            font-size: 25px;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1.1;
            letter-spacing: -0.02em;
        }
        .kpi-meta {
            font-size: 11.5px;
            color: var(--text-muted);
            margin-top: 5px;
        }
        .kpi-icon-badge {
            width: 38px;
            height: 38px;
            border-radius: 8px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--icon-neutral);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .kpi-tile.is-alert .kpi-icon-badge {
            background: var(--accent-red-soft);
            border-color: rgba(200, 20, 20, 0.38);
            color: #f87171;
        }
        .kpi-tile.is-alert .kpi-value {
            color: #f87171;
        }
        .status-paid-text {
            color: #86efac;
        }

        /* Cartão analítico direito */
        .analytics-card {
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 16px 18px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.3);
        }
        .analytics-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            padding-bottom: 11px;
            margin-bottom: 14px;
            border-bottom: 1px solid var(--border-subtle);
        }
        .analytics-title {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.01em;
        }
        .topic-tabs {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .topic-tab {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 11px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--text-secondary);
            font: inherit;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }
        .topic-tab .tab-icon {
            display: inline-flex;
            align-items: center;
            color: var(--icon-neutral);
            transition: color 0.15s ease;
        }
        .topic-tab:hover {
            background: var(--bg-card-hover);
            color: var(--text-primary);
            border-color: var(--border-strong);
        }
        .topic-tab:hover .tab-icon {
            color: var(--silver-highlight);
        }
        .topic-tab.is-active {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
            color: var(--text-primary);
        }
        .topic-tab.is-active .tab-icon {
            color: var(--text-primary);
        }

        .panel-section {
            display: none;
        }
        .panel-section.is-visible {
            display: block;
        }

        .progress-bar-container {
            display: flex;
            height: 14px;
            border-radius: 7px;
            overflow: hidden;
            background: var(--bg-input);
            border: 1px solid var(--border-subtle);
            gap: 2px;
            margin-bottom: 12px;
        }
        .progress-fem {
            background: var(--silver-highlight);
            height: 100%;
        }
        .progress-masc {
            background: #64748b;
            height: 100%;
        }
        .gender-legend {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 12.5px;
            font-weight: 600;
        }
        .legend-item span {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            margin-right: 6px;
        }

        .shirt-grid {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 8px;
            text-align: center;
        }
        .shirt-box {
            background: var(--bg-sidebar);
            border: 1px solid var(--border-subtle);
            padding: 9px 6px;
            border-radius: 6px;
        }
        .shirt-box span {
            display: block;
            font-size: 11px;
            color: var(--text-muted);
            font-weight: 700;
            margin-bottom: 4px;
        }
        .shirt-box strong {
            font-size: 16px;
            color: var(--text-primary);
        }

        .neighborhood-list {
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-height: 148px;
            overflow-y: auto;
            padding-right: 4px;
        }
        .neighborhood-row {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .neighborhood-info {
            display: flex;
            justify-content: space-between;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .neighborhood-bar-bg {
            background: var(--bg-input);
            border: 1px solid var(--border-subtle);
            border-radius: 6px;
            height: 8px;
            width: 100%;
            overflow: hidden;
        }
        .neighborhood-bar-fill {
            background: linear-gradient(90deg, #64748b 0%, var(--silver-highlight) 100%);
            height: 100%;
            border-radius: 6px;
        }

        /* Faixa de tópicos operacionais */
        .topic-strip {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .topic-card {
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 13px 15px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            text-align: left;
            cursor: pointer;
            font: inherit;
            transition: background-color 0.15s ease, border-color 0.15s ease;
        }
        .topic-card-left {
            display: flex;
            align-items: center;
            gap: 11px;
            min-width: 0;
        }
        .topic-card-icon {
            width: 34px;
            height: 34px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--icon-neutral);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            transition: color 0.15s ease, background-color 0.15s ease, border-color 0.15s ease;
        }
        .topic-card-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary);
        }
        .topic-card-sub {
            font-size: 11.5px;
            color: var(--text-muted);
            margin-top: 2px;
        }
        .topic-card-count {
            font-size: 15px;
            font-weight: 700;
            color: var(--text-secondary);
            padding: 4px 10px;
            border-radius: 6px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            flex-shrink: 0;
        }
        .topic-card:hover {
            background: var(--bg-card-hover);
            border-color: var(--border-strong);
        }
        .topic-card:hover .topic-card-icon {
            color: var(--silver-highlight);
        }
        .topic-card.is-selected {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
            box-shadow: 0 0 0 1px rgba(226, 232, 240, 0.2);
        }
        .topic-card.is-selected .topic-card-icon {
            background: var(--bg-elevated);
            border-color: var(--silver-highlight);
            color: var(--text-primary);
        }
        .topic-card.is-selected .topic-card-count {
            color: var(--text-primary);
            border-color: var(--border-strong);
        }

        /* Tabela */
        .action-bar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: var(--bg-sidebar);
            padding: 12px 16px;
            border-radius: 8px 8px 0 0;
            border: 1px solid var(--border-subtle);
            border-bottom: none;
            gap: 15px;
            flex-wrap: wrap;
        }
        .action-bar-left {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .action-bar strong {
            font-size: 13.5px;
            color: var(--text-primary);
            letter-spacing: -0.01em;
        }
        .active-filter-pill {
            display: none;
            align-items: center;
            gap: 8px;
            padding: 4px 10px;
            border-radius: 999px;
            background: var(--bg-elevated);
            border: 1px solid var(--silver-highlight);
            color: var(--text-primary);
            font-size: 11.5px;
            font-weight: 600;
        }
        .active-filter-pill.is-visible {
            display: inline-flex;
        }
        .btn-clear-filter {
            background: none;
            border: 0;
            color: var(--text-primary);
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            padding: 0 2px;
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
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .search-box input::placeholder {
            color: #5c6472;
        }
        .search-box input:focus {
            border-color: var(--silver-highlight);
            box-shadow: 0 0 0 2px rgba(226, 232, 240, 0.12);
        }

        .card-table {
            background: var(--bg-card);
            border-radius: 0 0 8px 8px;
            border: 1px solid var(--border-subtle);
            overflow-x: auto;
            margin-bottom: 24px;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.35);
        }
        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 12.5px;
        }
        th {
            background: var(--bg-sidebar);
            color: var(--text-muted);
            padding: 10px 9px;
            font-weight: 700;
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid var(--border-subtle);
            white-space: nowrap;
        }
        td {
            padding: 10px 9px;
            border-bottom: 1px solid var(--border-subtle);
            color: var(--text-secondary);
            vertical-align: middle;
        }
        .col-nowrap {
            white-space: nowrap;
        }
        .col-desc {
            max-width: 175px;
            white-space: normal;
            line-height: 1.3;
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background-color: var(--bg-card-hover);
        }

        .badge {
            display: inline-block;
            padding: 3px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 700;
            line-height: 1.3;
        }
        .badge-pending {
            background: rgba(153, 27, 27, 0.22);
            border: 1px solid rgba(223, 25, 25, 0.42);
            color: #fecaca;
        }
        .badge-paid {
            background: var(--accent-green-soft);
            border: 1px solid rgba(34, 197, 94, 0.35);
            color: #86efac;
        }
        .badge-alert {
            background: rgba(153, 27, 27, 0.22);
            border: 1px solid rgba(223, 25, 25, 0.42);
            color: #fecaca;
        }
        .badge-normal {
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--text-muted);
        }
        .codigo-badge {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 11.5px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            padding: 2px 6px;
            border-radius: 4px;
            font-weight: 700;
            color: var(--text-primary);
            white-space: nowrap;
        }

        .acoes-wrap {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            white-space: nowrap;
        }
        .acoes-wrap form {
            margin: 0;
            display: inline-flex;
        }
        .btn-acao {
            padding: 4px 8px;
            border-radius: 5px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            display: inline-block;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }
        .btn-editar {
            background: var(--bg-elevated);
            color: var(--text-primary);
            border: 1px solid var(--border-strong);
        }
        .btn-editar:hover {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
        }
        .btn-excluir {
            background: rgba(153, 27, 27, 0.2);
            color: #fca5a5;
            border: 1px solid rgba(200, 20, 20, 0.4);
        }
        .btn-excluir:hover {
            background: rgba(185, 28, 28, 0.36);
            color: #ffffff;
        }
        button.btn-acao {
            cursor: pointer;
        }

        .system-footer {
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
            border-top: 1px solid var(--border-subtle);
            padding-top: 18px;
            margin-top: 28px;
        }

        @media (max-width: 1024px) {
            .overview-layout {
                grid-template-columns: 1fr;
            }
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
                padding: 16px 14px;
            }
            .page-header {
                flex-direction: column;
                align-items: flex-start;
                padding: 18px;
            }
            .topic-strip {
                grid-template-columns: 1fr;
            }
            .search-box {
                width: 100%;
            }
            .search-box input {
                width: 100%;
            }
        }

        @media (max-width: 640px) {
            .kpi-stack {
                grid-template-columns: 1fr;
            }
            .shirt-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr));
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
                    <img src="<?php echo htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8'); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
                </div>
                <div class="sidebar-brand-title">No Limite com Cristo</div>
                <div class="sidebar-brand-sub">Plataforma interna</div>
            </div>

            <nav class="sidebar-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a href="<?php echo htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8'); ?>" class="sidebar-link<?php echo $item['active'] ? ' active' : ''; ?>">
                        <span class="nav-icon"><?php echo render_nav_icon($item['icon']); ?></span>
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
                    <h1>Painel Geral de Gestão</h1>
                    <p>Visão consolidada das inscrições, métricas demográficas, alertas de saúde e base de dados</p>
                </div>
                <div class="header-actions">
                    <span class="header-counter"><?php echo $total_inscritos; ?> inscrito(s)</span>
                    <a href="formulario.php" class="btn-nova-inscricao">+ Nova Inscrição</a>
                </div>
            </div>

            <?php if (isset($erro_exclusao)): ?>
                <div style="background: rgba(153, 27, 27, 0.22); border: 1px solid rgba(223, 25, 25, 0.45); color: #fecaca; padding: 12px 15px; border-radius: 6px; margin-bottom: 20px; text-align: center; font-weight: 600;">
                    <?php echo h($erro_exclusao); ?>
                </div>
            <?php endif; ?>

            <section class="overview-layout" aria-label="Resumo de métricas e estatísticas">
                <div class="kpi-stack">
                    <div class="kpi-tile">
                        <div>
                            <div class="kpi-label">Total de Inscritos</div>
                            <div class="kpi-value"><?php echo $total_inscritos; ?></div>
                            <div class="kpi-meta">Pagos: <strong class="status-paid-text"><?php echo $total_pagos; ?></strong></div>
                        </div>
                        <div class="kpi-icon-badge"><?php echo render_nav_icon('users'); ?></div>
                    </div>

                    <div class="kpi-tile <?php echo $total_pendentes > 0 ? 'is-alert' : ''; ?>">
                        <div>
                            <div class="kpi-label">Pagamentos Pendentes</div>
                            <div class="kpi-value"><?php echo $total_pendentes; ?></div>
                            <div class="kpi-meta">Aguardando confirmação</div>
                        </div>
                        <div class="kpi-icon-badge"><?php echo render_nav_icon('dollar'); ?></div>
                    </div>

                    <div class="kpi-tile <?php echo $total_alergias > 0 ? 'is-alert' : ''; ?>">
                        <div>
                            <div class="kpi-label">Alergias Registradas</div>
                            <div class="kpi-value"><?php echo $total_alergias; ?></div>
                            <div class="kpi-meta">Atenção médica</div>
                        </div>
                        <div class="kpi-icon-badge"><?php echo render_nav_icon('health'); ?></div>
                    </div>

                    <div class="kpi-tile <?php echo $total_restricoes > 0 ? 'is-alert' : ''; ?>">
                        <div>
                            <div class="kpi-label">Restrições Alimentares</div>
                            <div class="kpi-value"><?php echo $total_restricoes; ?></div>
                            <div class="kpi-meta">Medicamentos: <strong style="color: var(--text-primary);"><?php echo $total_med; ?></strong></div>
                        </div>
                        <div class="kpi-icon-badge"><?php echo render_nav_icon('kitchen'); ?></div>
                    </div>
                </div>

                <div class="analytics-card">
                    <div class="analytics-top">
                        <h3 class="analytics-title" id="analyticsHeading">Distribuição por Gênero</h3>
                        <div class="topic-tabs" role="tablist" aria-label="Indicadores demográficos e de vestuário">
                            <button type="button" class="topic-tab is-active" data-panel="secao-genero" data-title="Distribuição por Gênero" onclick="selecionarIndicador('secao-genero', this)">
                                <span class="tab-icon"><?php echo render_nav_icon('users'); ?></span>
                                <span>Gênero</span>
                            </button>
                            <button type="button" class="topic-tab" data-panel="secao-bairros" data-title="Distribuição por Bairro - Estado" onclick="selecionarIndicador('secao-bairros', this)">
                                <span class="tab-icon"><?php echo render_nav_icon('dashboard'); ?></span>
                                <span>Bairros</span>
                            </button>
                            <button type="button" class="topic-tab" data-panel="secao-camisas" data-title="Controle de Tamanhos de Camisetas" onclick="selecionarIndicador('secao-camisas', this)">
                                <span class="tab-icon"><?php echo render_nav_icon('form'); ?></span>
                                <span>Camisetas</span>
                            </button>
                        </div>
                    </div>

                    <div id="secao-genero" class="panel-section is-visible">
                        <div class="progress-bar-container">
                            <div class="progress-fem" style="width: <?php echo $perc_fem; ?>%;" title="Mulheres: <?php echo $fem; ?> (<?php echo $perc_fem; ?>%)"></div>
                            <div class="progress-masc" style="width: <?php echo $perc_masc; ?>%;" title="Homens: <?php echo $masc; ?> (<?php echo $perc_masc; ?>%)"></div>
                        </div>
                        <div class="gender-legend">
                            <div class="legend-item" style="color: var(--silver-highlight);">
                                <span style="background: var(--silver-highlight);"></span> Mulheres: <strong><?php echo $fem; ?></strong> (<?php echo $perc_fem; ?>%)
                            </div>
                            <div class="legend-item" style="color: var(--text-secondary);">
                                <span style="background: #64748b;"></span> Homens: <strong><?php echo $masc; ?></strong> (<?php echo $perc_masc; ?>%)
                            </div>
                        </div>
                    </div>

                    <div id="secao-bairros" class="panel-section">
                        <div class="neighborhood-list">
                            <?php if (!empty($lista_bairros)): ?>
                                <?php foreach ($lista_bairros as $localizacao => $qtd): ?>
                                    <?php $largura_barra = $maior_bairro_total > 0 ? round(($qtd / $maior_bairro_total) * 100) : 0; ?>
                                    <div class="neighborhood-row">
                                        <div class="neighborhood-info">
                                            <span><?php echo h($localizacao); ?></span>
                                            <span><?php echo $qtd; ?></span>
                                        </div>
                                        <div class="neighborhood-bar-bg">
                                            <div class="neighborhood-bar-fill" style="width: <?php echo $largura_barra; ?>%;"></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p style="font-size: 13px; color: var(--text-muted); text-align: center; margin: 12px 0;">Nenhum bairro cadastrado.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div id="secao-camisas" class="panel-section">
                        <div class="shirt-grid">
                            <?php foreach ($totais_camisas as $tamanho => $quantidade): ?>
                                <div class="shirt-box">
                                    <span><?php echo h($tamanho); ?></span>
                                    <strong><?php echo $quantidade; ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </section>

            <div class="topic-strip" role="group" aria-label="Filtros rápidos por tópico">
                <button type="button" class="topic-card" data-filtro="medicamento" data-label="Medicamento Controlado" onclick="alternarFiltroTopico('medicamento', 'Medicamento Controlado', this)">
                    <div class="topic-card-left">
                        <span class="topic-card-icon"><?php echo render_nav_icon('clock'); ?></span>
                        <div>
                            <div class="topic-card-title">Medicamento Controlado</div>
                            <div class="topic-card-sub">Filtrar inscritos monitorados</div>
                        </div>
                    </div>
                    <span class="topic-card-count"><?php echo $total_med; ?></span>
                </button>

                <button type="button" class="topic-card" data-filtro="alergia" data-label="Alergias Registradas" onclick="alternarFiltroTopico('alergia', 'Alergias Registradas', this)">
                    <div class="topic-card-left">
                        <span class="topic-card-icon"><?php echo render_nav_icon('health'); ?></span>
                        <div>
                            <div class="topic-card-title">Alergias Registradas</div>
                            <div class="topic-card-sub">Filtrar casos com alerta médico</div>
                        </div>
                    </div>
                    <span class="topic-card-count"><?php echo $total_alergias; ?></span>
                </button>

                <button type="button" class="topic-card" data-filtro="pendente" data-label="Pagamento Pendente" onclick="alternarFiltroTopico('pendente', 'Pagamento Pendente', this)">
                    <div class="topic-card-left">
                        <span class="topic-card-icon"><?php echo render_nav_icon('dollar'); ?></span>
                        <div>
                            <div class="topic-card-title">Pagamento Pendente</div>
                            <div class="topic-card-sub">Filtrar pendências financeiras</div>
                        </div>
                    </div>
                    <span class="topic-card-count"><?php echo $total_pendentes; ?></span>
                </button>
            </div>

            <div class="action-bar">
                <div class="action-bar-left">
                    <strong>Base de Dados Completa - Inscrições</strong>
                    <span id="filtroAtivoBadge" class="active-filter-pill">
                        <span id="filtroAtivoTexto"></span>
                        <button type="button" class="btn-clear-filter" title="Limpar filtro" onclick="limparFiltroTopico()">×</button>
                    </span>
                </div>
                <div class="search-box">
                    <input type="text" id="searchInput" autocomplete="off" placeholder="Pesquisar por nome, CPF ou mala..." onkeyup="aplicarFiltrosTabela()">
                </div>
            </div>

            <div class="card-table">
                <table id="tabelaInscritos">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Nome</th>
                            <th>CPF</th>
                            <th>Gênero</th>
                            <th>Mala</th>
                            <th>Camisa</th>
                            <th>Restrição</th>
                            <th>Alergia</th>
                            <th>Med.</th>
                            <th>Status</th>
                            <th style="text-align: center;">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($total_inscritos > 0): ?>
                            <?php while ($row = $result->fetch_assoc()): ?>
                                <?php
                                    $medVal = (($row['medicamento_controlado'] ?? '') !== '') ? $row['medicamento_controlado'] : 'Não';
                                    $temMed = strcasecmp(t($medVal), 'Sim') === 0 ? '1' : '0';
                                    $temAlergia = (($row['alergia'] ?? '') === 'Sim') ? '1' : '0';
                                    $isPendente = (($row['status_pagamento'] ?? '') === 'Pendente') ? '1' : '0';
                                ?>
                                <tr data-med="<?php echo $temMed; ?>" data-alergia="<?php echo $temAlergia; ?>" data-pendente="<?php echo $isPendente; ?>">
                                    <td class="col-nowrap"><?php echo (int) ($row['id'] ?? 0); ?></td>
                                    <td><strong style="color: var(--text-primary);"><?php echo h($row['nome'] ?? ''); ?></strong></td>
                                    <td class="col-nowrap"><?php echo h($row['cpf'] ?? ''); ?></td>
                                    <td class="col-nowrap"><?php echo h($row['genero'] ?? ''); ?></td>
                                    <td class="col-nowrap"><span class="codigo-badge"><?php echo h($row['codigo_mala'] ?? ''); ?></span></td>
                                    <td class="col-nowrap"><strong style="color: var(--text-primary);"><?php echo h(($row['tamanho_camiseta'] ?? '') !== '' ? $row['tamanho_camiseta'] : '-'); ?></strong></td>

                                    <td class="col-desc">
                                        <?php if (($row['restricao_alimentar'] ?? '') === 'Sim'): ?>
                                            <span class="badge badge-alert">Sim: <?php echo h($row['descricao_alimentar'] ?? ''); ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-normal">Não</span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="col-desc">
                                        <?php if (($row['alergia'] ?? '') === 'Sim'): ?>
                                            <span class="badge badge-alert">Sim: <?php echo h($row['descricao_alergia'] ?? ''); ?></span>
                                        <?php else: ?>
                                            <span class="badge badge-normal">Não</span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="col-nowrap"><?php echo h($medVal); ?></td>

                                    <td class="col-nowrap">
                                        <?php if (($row['status_pagamento'] ?? '') === 'Pendente'): ?>
                                            <span class="badge badge-pending">Pendente</span>
                                        <?php else: ?>
                                            <span class="badge badge-paid">Pago</span>
                                        <?php endif; ?>
                                    </td>

                                    <td class="col-nowrap" style="text-align: center;">
                                        <div class="acoes-wrap">
                                            <a href="editar.php?id=<?php echo (int) ($row['id'] ?? 0); ?>" class="btn-acao btn-editar">Editar</a>
                                            <form method="post" onsubmit="return confirm('Tem certeza que deseja excluir o cadastro ID <?php echo (int) ($row['id'] ?? 0); ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                                <input type="hidden" name="acao" value="excluir">
                                                <input type="hidden" name="id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
                                                <button type="submit" class="btn-acao btn-excluir">Excluir</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="11" style="text-align: center; padding: 30px; color: var(--text-muted);">Nenhuma inscrição encontrada na base de dados.</td>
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

function selecionarIndicador(secaoId, botaoClicado) {
    document.querySelectorAll('.analytics-card .panel-section').forEach(sec => sec.classList.remove('is-visible'));
    document.querySelectorAll('.analytics-card .topic-tab').forEach(tab => tab.classList.remove('is-active'));

    const secao = document.getElementById(secaoId);
    if (secao) {
        secao.classList.add('is-visible');
    }
    if (botaoClicado) {
        botaoClicado.classList.add('is-active');
        const heading = document.getElementById('analyticsHeading');
        if (heading && botaoClicado.dataset.title) {
            heading.textContent = botaoClicado.dataset.title;
        }
    }
}

let filtroTopicoAtual = null;

function alternarFiltroTopico(chave, rotulo, cardClicado) {
    const jaSelecionado = filtroTopicoAtual === chave;
    document.querySelectorAll('.topic-strip .topic-card').forEach(card => card.classList.remove('is-selected'));

    const badge = document.getElementById('filtroAtivoBadge');
    const texto = document.getElementById('filtroAtivoTexto');

    if (jaSelecionado) {
        filtroTopicoAtual = null;
        if (badge) badge.classList.remove('is-visible');
    } else {
        filtroTopicoAtual = chave;
        if (cardClicado) cardClicado.classList.add('is-selected');
        if (texto) texto.textContent = 'Filtro: ' + rotulo;
        if (badge) badge.classList.add('is-visible');
    }

    aplicarFiltrosTabela();
}

function limparFiltroTopico() {
    filtroTopicoAtual = null;
    document.querySelectorAll('.topic-strip .topic-card').forEach(card => card.classList.remove('is-selected'));
    const badge = document.getElementById('filtroAtivoBadge');
    if (badge) badge.classList.remove('is-visible');
    aplicarFiltrosTabela();
}

function aplicarFiltrosTabela() {
    const input = document.getElementById('searchInput');
    const filter = input ? input.value.toLowerCase().trim() : '';
    const table = document.getElementById('tabelaInscritos');
    if (!table) return;

    const linhas = table.querySelectorAll('tbody tr');
    linhas.forEach(tr => {
        const tdNome = tr.cells[1];
        const tdCpf = tr.cells[2];
        const tdMala = tr.cells[4];

        if (!tdNome && !tdCpf && !tdMala) return;

        const txtNome = tdNome ? (tdNome.textContent || '').toLowerCase() : '';
        const txtCpf = tdCpf ? (tdCpf.textContent || '').toLowerCase() : '';
        const txtMala = tdMala ? (tdMala.textContent || '').toLowerCase() : '';

        const matchBusca = filter === '' ||
            txtNome.includes(filter) ||
            txtCpf.includes(filter) ||
            txtMala.includes(filter);

        let matchTopico = true;
        if (filtroTopicoAtual === 'medicamento') {
            matchTopico = tr.dataset.med === '1';
        } else if (filtroTopicoAtual === 'alergia') {
            matchTopico = tr.dataset.alergia === '1';
        } else if (filtroTopicoAtual === 'pendente') {
            matchTopico = tr.dataset.pendente === '1';
        }

        tr.style.display = (matchBusca && matchTopico) ? '' : 'none';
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