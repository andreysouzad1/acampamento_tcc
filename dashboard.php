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
$perc_pagos = $total_inscritos > 0 ? round(($total_pagos / $total_inscritos) * 100) : 0;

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
    <meta name="color-scheme" content="light">
    <title>Painel Geral - Acampamento "No Limite com Cristo"</title>
    <style>
        :root {
            color-scheme: light;
            --bg-canvas: #f3f4f8;
            --bg-surface: #ffffff;
            --bg-subtle: #f8f9fb;
            --bg-hover: #f1f3f7;
            --border-light: #e5e7eb;
            --border-medium: #d1d5db;
            --ink-dark: #111318;
            --ink-charcoal: #1f242d;
            --ink-secondary: #4b5563;
            --ink-muted: #6b7280;
            --accent-red: #c81414;
            --accent-red-dark: #a60f0f;
            --accent-red-soft: rgba(200, 20, 20, 0.08);
            --accent-red-border: rgba(200, 20, 20, 0.24);
            --accent-green: #15803d;
            --accent-green-soft: rgba(21, 128, 61, 0.10);
            --accent-green-border: rgba(21, 128, 61, 0.25);
            --silver-pill: #e2e8f0;
            --shadow-card: 0 6px 20px rgba(17, 19, 24, 0.045);
            --shadow-soft: 0 2px 8px rgba(17, 19, 24, 0.04);
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            min-height: 100vh;
            background: var(--bg-canvas);
            color: var(--ink-charcoal);
            -webkit-font-smoothing: antialiased;
        }

        .app-shell {
            display: flex;
            min-height: 100vh;
        }

        /* Rail lateral compacto */
        .rail {
            width: 82px;
            flex-shrink: 0;
            background: var(--bg-surface);
            border-right: 1px solid var(--border-light);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            padding: 16px 10px;
            position: sticky;
            top: 0;
            height: 100vh;
            overflow-y: auto;
            z-index: 40;
            transition: transform 0.2s ease;
        }
        .rail-top {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 18px;
            width: 100%;
        }
        .rail-logo {
            width: 50px;
            height: 50px;
            border-radius: 14px;
            background: var(--ink-dark);
            border: 2px solid var(--border-light);
            padding: 4px;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            box-shadow: var(--shadow-soft);
        }
        .rail-logo img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        .rail-nav {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 6px;
            width: 100%;
        }
        .rail-link {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--ink-muted);
            text-decoration: none;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .rail-link:hover {
            background: var(--bg-hover);
            color: var(--ink-dark);
        }
        .rail-link.active {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }
        .rail-bottom {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding-top: 12px;
            border-top: 1px solid var(--border-light);
        }
        .rail-logout {
            width: 44px;
            height: 44px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--ink-secondary);
            text-decoration: none;
            font-size: 16px;
            font-weight: 700;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .rail-logout:hover {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }

        /* Área central + coluna direita */
        .main-workspace {
            flex: 1;
            min-width: 0;
            display: grid;
            grid-template-columns: minmax(0, 1fr) 310px;
            gap: 22px;
            padding: 24px 26px;
            max-width: 1640px;
            margin: 0 auto;
            width: 100%;
        }
        .center-column {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }
        .right-column {
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 18px;
        }

        .mobile-topbar {
            display: none;
            align-items: center;
            justify-content: space-between;
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 14px;
            padding: 10px 14px;
            box-shadow: var(--shadow-soft);
        }
        .mobile-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            color: var(--ink-dark);
            font-size: 13.5px;
            font-weight: 700;
        }
        .mobile-brand img {
            width: 34px;
            height: 34px;
            object-fit: contain;
            border-radius: 8px;
            background: var(--ink-dark);
            padding: 3px;
        }
        .menu-toggle {
            background: var(--bg-subtle);
            color: var(--ink-dark);
            border: 1px solid var(--border-medium);
            border-radius: 10px;
            padding: 7px 12px;
            font: inherit;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
        }
        .sidebar-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(17, 19, 24, 0.45);
            z-index: 35;
        }

        /* Cabeçalho superior */
        .top-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .page-title-group h1 {
            margin: 0;
            font-size: 26px;
            font-weight: 700;
            color: var(--ink-dark);
            letter-spacing: -0.02em;
            line-height: 1.15;
        }
        .page-title-group p {
            margin: 4px 0 0;
            font-size: 13px;
            color: var(--ink-muted);
        }
        .top-bar-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .search-pill {
            display: inline-flex;
            align-items: center;
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 12px;
            padding: 0 12px;
            height: 40px;
            width: 250px;
            box-shadow: var(--shadow-soft);
            transition: border-color 0.15s ease;
        }
        .search-pill:focus-within {
            border-color: var(--ink-charcoal);
        }
        .search-pill input {
            width: 100%;
            border: 0;
            background: transparent;
            outline: none;
            font: inherit;
            font-size: 13px;
            color: var(--ink-dark);
        }
        .search-pill input::placeholder {
            color: #9ca3af;
        }
        .btn-primary-dark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            height: 40px;
            padding: 0 16px;
            border-radius: 12px;
            background: var(--ink-dark);
            color: #ffffff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            white-space: nowrap;
            transition: background-color 0.15s ease;
        }
        .btn-primary-dark:hover {
            background: var(--accent-red);
        }

        /* Cartões base */
        .surface-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: var(--shadow-card);
        }

        /* Grade superior: 4 KPIs à esquerda + Painel visual à direita */
        .hero-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.15fr);
            gap: 16px;
            align-items: stretch;
        }
        .kpi-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }
        .kpi-box {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 16px;
            padding: 15px 16px;
            box-shadow: var(--shadow-card);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 10px;
        }
        .kpi-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .kpi-title {
            font-size: 11.5px;
            font-weight: 700;
            color: var(--ink-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .kpi-chip {
            width: 32px;
            height: 32px;
            border-radius: 10px;
            background: var(--bg-subtle);
            color: var(--ink-secondary);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .kpi-box.is-alert .kpi-chip {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }
        .kpi-number {
            font-size: 26px;
            font-weight: 700;
            color: var(--ink-dark);
            letter-spacing: -0.02em;
            line-height: 1.1;
        }
        .kpi-box.is-alert .kpi-number {
            color: var(--accent-red);
        }
        .kpi-sub {
            font-size: 11.5px;
            color: var(--ink-muted);
        }
        .text-paid {
            color: var(--accent-green);
            font-weight: 700;
        }

        /* Painel visual (Gênero / Bairros / Camisetas) */
        .chart-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 16px;
            padding: 18px 20px;
            box-shadow: var(--shadow-card);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }
        .chart-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }
        .chart-header h2 {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            color: var(--ink-dark);
        }
        .pill-switch {
            display: inline-flex;
            background: var(--bg-subtle);
            padding: 3px;
            border-radius: 10px;
            border: 1px solid var(--border-light);
            gap: 2px;
        }
        .pill-btn {
            border: 0;
            background: transparent;
            color: var(--ink-secondary);
            font: inherit;
            font-size: 12px;
            font-weight: 600;
            padding: 5px 10px;
            border-radius: 8px;
            cursor: pointer;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .pill-btn.active {
            background: var(--ink-dark);
            color: #ffffff;
        }

        .panel-section {
            display: none;
        }
        .panel-section.is-visible {
            display: block;
        }

        .bar-track {
            display: flex;
            height: 14px;
            border-radius: 999px;
            overflow: hidden;
            background: #eef0f4;
            gap: 3px;
            margin-bottom: 12px;
        }
        .bar-fem {
            background: var(--ink-dark);
            height: 100%;
        }
        .bar-masc {
            background: var(--accent-red);
            height: 100%;
        }
        .legend-line {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--ink-secondary);
        }
        .dot-marker {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            margin-right: 6px;
        }

        .sizes-row {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 8px;
            text-align: center;
        }
        .size-item {
            background: var(--bg-subtle);
            border: 1px solid var(--border-light);
            border-radius: 12px;
            padding: 9px 4px;
        }
        .size-item span {
            display: block;
            font-size: 11px;
            font-weight: 700;
            color: var(--ink-muted);
            margin-bottom: 3px;
        }
        .size-item strong {
            font-size: 15px;
            color: var(--ink-dark);
        }

        .bairro-scroll {
            display: flex;
            flex-direction: column;
            gap: 9px;
            max-height: 145px;
            overflow-y: auto;
            padding-right: 4px;
        }
        .bairro-meta {
            display: flex;
            justify-content: space-between;
            font-size: 12px;
            font-weight: 600;
            color: var(--ink-charcoal);
            margin-bottom: 3px;
        }
        .bairro-rail {
            height: 8px;
            background: #eef0f4;
            border-radius: 999px;
            overflow: hidden;
        }
        .bairro-fill {
            height: 100%;
            background: var(--accent-red);
            border-radius: 999px;
        }

        /* Cartões de filtro rápido */
        .quick-filters {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
        }
        .filter-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 16px;
            padding: 14px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            text-align: left;
            cursor: pointer;
            font: inherit;
            box-shadow: var(--shadow-card);
            transition: border-color 0.15s ease, transform 0.15s ease;
        }
        .filter-card:hover {
            border-color: var(--border-medium);
        }
        .filter-card.is-selected {
            border-color: var(--accent-red);
            background: #fffafa;
        }
        .filter-card-left {
            display: flex;
            align-items: center;
            gap: 11px;
            min-width: 0;
        }
        .filter-icon {
            width: 36px;
            height: 36px;
            border-radius: 11px;
            background: var(--bg-subtle);
            color: var(--ink-charcoal);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .filter-card.is-selected .filter-icon {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }
        .filter-title {
            font-size: 13px;
            font-weight: 700;
            color: var(--ink-dark);
        }
        .filter-sub {
            font-size: 11.5px;
            color: var(--ink-muted);
            margin-top: 2px;
        }
        .filter-badge {
            font-size: 14px;
            font-weight: 700;
            color: var(--ink-dark);
            background: var(--bg-subtle);
            padding: 4px 10px;
            border-radius: 10px;
            flex-shrink: 0;
        }
        .filter-card.is-selected .filter-badge {
            background: var(--accent-red);
            color: #ffffff;
        }

        /* Tabela principal */
        .table-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 16px;
            box-shadow: var(--shadow-card);
            overflow: hidden;
        }
        .table-toolbar {
            padding: 15px 20px;
            border-bottom: 1px solid var(--border-light);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .table-toolbar-left {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .table-toolbar h2 {
            margin: 0;
            font-size: 15px;
            font-weight: 700;
            color: var(--ink-dark);
        }
        .active-pill {
            display: none;
            align-items: center;
            gap: 7px;
            padding: 4px 11px;
            border-radius: 999px;
            background: var(--accent-red-soft);
            color: var(--accent-red);
            font-size: 12px;
            font-weight: 600;
        }
        .active-pill.is-visible {
            display: inline-flex;
        }
        .active-pill button {
            border: 0;
            background: none;
            color: inherit;
            font: inherit;
            font-weight: 700;
            cursor: pointer;
            padding: 0;
        }
        .table-scroll {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 12.5px;
        }
        th {
            background: var(--bg-subtle);
            color: var(--ink-muted);
            padding: 11px 10px;
            font-size: 10.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border-bottom: 1px solid var(--border-light);
            white-space: nowrap;
        }
        td {
            padding: 11px 10px;
            border-bottom: 1px solid var(--border-light);
            color: var(--ink-secondary);
            vertical-align: middle;
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background: var(--bg-subtle);
        }
        .col-nowrap {
            white-space: nowrap;
        }
        .col-desc {
            max-width: 170px;
            white-space: normal;
            line-height: 1.3;
        }

        .status-tag {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 700;
        }
        .tag-paid {
            background: var(--accent-green-soft);
            color: var(--accent-green);
        }
        .tag-pending {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }
        .tag-alert {
            background: var(--accent-red-soft);
            color: var(--accent-red);
        }
        .tag-muted {
            background: var(--bg-subtle);
            color: var(--ink-muted);
        }
        .mala-code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--ink-dark);
            background: var(--bg-subtle);
            border: 1px solid var(--border-light);
            padding: 2px 7px;
            border-radius: 7px;
            white-space: nowrap;
        }

        .row-actions {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
        }
        .row-actions form {
            margin: 0;
            display: inline-flex;
        }
        .btn-row {
            padding: 4px 9px;
            border-radius: 8px;
            font: inherit;
            font-size: 11px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.15s ease, color 0.15s ease;
        }
        .btn-row-edit {
            background: var(--bg-subtle);
            color: var(--ink-dark);
            border: 1px solid var(--border-light);
        }
        .btn-row-edit:hover {
            background: var(--bg-hover);
        }
        .btn-row-del {
            background: var(--accent-red-soft);
            color: var(--accent-red);
            border: 1px solid var(--accent-red-border);
        }
        .btn-row-del:hover {
            background: var(--accent-red);
            color: #ffffff;
        }

        /* Coluna lateral direita (inspirada na referência) */
        .profile-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 18px;
            padding: 22px 18px;
            text-align: center;
            box-shadow: var(--shadow-card);
        }
        .profile-avatar {
            width: 64px;
            height: 64px;
            border-radius: 50%;
            margin: 0 auto 10px;
            background: var(--ink-dark);
            color: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            font-weight: 700;
            border: 3px solid var(--accent-red);
        }
        .profile-name {
            font-size: 15px;
            font-weight: 700;
            color: var(--ink-dark);
            margin: 0;
        }
        .profile-role {
            font-size: 12px;
            color: var(--ink-muted);
            margin-top: 3px;
        }

        .summary-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 18px;
            padding: 18px;
            box-shadow: var(--shadow-card);
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .summary-card h3 {
            margin: 0 0 2px;
            font-size: 14px;
            font-weight: 700;
            color: var(--ink-dark);
        }
        .metric-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 10px 12px;
            border-radius: 12px;
            background: var(--bg-subtle);
            font-size: 12.5px;
        }
        .metric-row span {
            color: var(--ink-secondary);
            font-weight: 600;
        }
        .metric-row strong {
            color: var(--ink-dark);
            font-size: 13.5px;
        }
        .highlight-banner {
            background: var(--ink-dark);
            color: #ffffff;
            border-radius: 14px;
            padding: 15px;
            text-align: center;
        }
        .highlight-banner small {
            display: block;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #cbd5e1;
            margin-bottom: 4px;
        }
        .highlight-banner strong {
            font-size: 20px;
            font-weight: 700;
            color: #ffffff;
        }
        .highlight-banner span {
            display: block;
            font-size: 11.5px;
            color: #9ca3af;
            margin-top: 4px;
        }

        .help-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-light);
            border-radius: 18px;
            padding: 18px;
            text-align: center;
            box-shadow: var(--shadow-card);
        }
        .help-card h4 {
            margin: 0 0 6px;
            font-size: 14px;
            font-weight: 700;
            color: var(--ink-dark);
        }
        .help-card p {
            margin: 0 0 12px;
            font-size: 12px;
            color: var(--ink-muted);
            line-height: 1.45;
        }
        .btn-outline-action {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid var(--border-medium);
            color: var(--ink-dark);
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
            transition: background-color 0.15s ease;
        }
        .btn-outline-action:hover {
            background: var(--bg-subtle);
        }

        .system-footer {
            grid-column: 1 / -1;
            text-align: center;
            font-size: 12px;
            color: var(--ink-muted);
            padding-top: 8px;
        }

        @media (max-width: 1200px) {
            .main-workspace {
                grid-template-columns: minmax(0, 1fr);
            }
            .right-column {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                align-items: start;
            }
        }

        @media (max-width: 1024px) {
            .hero-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 860px) {
            .rail {
                position: fixed;
                left: 0;
                top: 0;
                transform: translateX(-100%);
            }
            .rail.open {
                transform: translateX(0);
            }
            .sidebar-backdrop.open {
                display: block;
            }
            .mobile-topbar {
                display: flex;
            }
            .main-workspace {
                padding: 16px 14px;
            }
            .quick-filters {
                grid-template-columns: 1fr;
            }
            .right-column {
                grid-template-columns: 1fr;
            }
            .search-pill {
                width: 100%;
            }
        }

        @media (max-width: 640px) {
            .kpi-grid {
                grid-template-columns: 1fr;
            }
            .sizes-row {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
        }
    </style>
    <link rel="stylesheet" href="navigation.css">
</head>
<body>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<div class="app-shell">
    <aside class="rail" id="sidebar" aria-label="Navegação lateral do sistema">
        <div class="rail-top">
            <a href="home.php" class="rail-logo" title='Acampamento "No Limite com Cristo"'>
                <img src="<?php echo htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8'); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
            </a>

            <nav class="rail-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a
                        href="<?php echo htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8'); ?>"
                        class="rail-link<?php echo $item['active'] ? ' active' : ''; ?>"
                        title="<?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?>"
                        aria-label="<?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?>"
                    >
                        <?php echo render_nav_icon($item['icon']); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>

        <div class="rail-bottom">
            <a href="logout.php" class="rail-logout" title="Sair" aria-label="Sair">↪</a>
        </div>
    </aside>

    <main class="main-workspace">
        <div class="center-column">
            <div class="mobile-topbar">
                <div class="mobile-brand">
                    <img src="<?php echo htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8'); ?>" alt="Logo">
                    <span>No Limite com Cristo</span>
                </div>
                <button type="button" class="menu-toggle" id="menuToggle" aria-controls="sidebar" aria-expanded="false">
                    ☰ Menu
                </button>
            </div>

            <header class="top-bar">
                <div class="page-title-group">
                    <h1>Painel Geral</h1>
                    <p><?php echo date('d/m/Y'); ?> • Visão geral das inscrições, saúde e organização</p>
                </div>

                <div class="top-bar-actions">
                    <div class="search-pill">
                        <input type="text" id="searchInput" autocomplete="off" placeholder="Buscar nome, CPF ou mala..." onkeyup="aplicarFiltrosTabela()">
                    </div>
                    <a href="formulario.php" class="btn-primary-dark">+ Nova Inscrição</a>
                </div>
            </header>

            <?php if (isset($erro_exclusao)): ?>
                <div style="background: var(--accent-red-soft); border: 1px solid var(--accent-red-border); color: var(--accent-red); padding: 12px 16px; border-radius: 12px; font-weight: 600;">
                    <?php echo h($erro_exclusao); ?>
                </div>
            <?php endif; ?>

            <section class="hero-grid" aria-label="Indicadores principais e gráficos">
                <div class="kpi-grid">
                    <div class="kpi-box">
                        <div class="kpi-top">
                            <span class="kpi-title">Inscritos</span>
                            <span class="kpi-chip"><?php echo render_nav_icon('users'); ?></span>
                        </div>
                        <div class="kpi-number"><?php echo $total_inscritos; ?></div>
                        <div class="kpi-sub">Pagos: <span class="text-paid"><?php echo $total_pagos; ?></span></div>
                    </div>

                    <div class="kpi-box <?php echo $total_pendentes > 0 ? 'is-alert' : ''; ?>">
                        <div class="kpi-top">
                            <span class="kpi-title">Pagamentos Pendentes</span>
                            <span class="kpi-chip"><?php echo render_nav_icon('dollar'); ?></span>
                        </div>
                        <div class="kpi-number"><?php echo $total_pendentes; ?></div>
                        <div class="kpi-sub">Aguardando confirmação</div>
                    </div>

                    <div class="kpi-box <?php echo $total_alergias > 0 ? 'is-alert' : ''; ?>">
                        <div class="kpi-top">
                            <span class="kpi-title">Alergias</span>
                            <span class="kpi-chip"><?php echo render_nav_icon('health'); ?></span>
                        </div>
                        <div class="kpi-number"><?php echo $total_alergias; ?></div>
                        <div class="kpi-sub">Atenção da enfermagem</div>
                    </div>

                    <div class="kpi-box <?php echo $total_restricoes > 0 ? 'is-alert' : ''; ?>">
                        <div class="kpi-top">
                            <span class="kpi-title">Restrições</span>
                            <span class="kpi-chip"><?php echo render_nav_icon('kitchen'); ?></span>
                        </div>
                        <div class="kpi-number"><?php echo $total_restricoes; ?></div>
                        <div class="kpi-sub">Med. controlados: <strong><?php echo $total_med; ?></strong></div>
                    </div>
                </div>

                <div class="chart-card">
                    <div class="chart-header">
                        <h2 id="analyticsHeading">Distribuição por Gênero</h2>
                        <div class="pill-switch" role="tablist" aria-label="Alternar gráfico">
                            <button type="button" class="pill-btn active" data-panel="secao-genero" data-title="Distribuição por Gênero" onclick="selecionarIndicador('secao-genero', this)">Gênero</button>
                            <button type="button" class="pill-btn" data-panel="secao-bairros" data-title="Distribuição por Bairro - Estado" onclick="selecionarIndicador('secao-bairros', this)">Bairros</button>
                            <button type="button" class="pill-btn" data-panel="secao-camisas" data-title="Tamanhos de Camisetas" onclick="selecionarIndicador('secao-camisas', this)">Camisetas</button>
                        </div>
                    </div>

                    <div id="secao-genero" class="panel-section is-visible">
                        <div class="bar-track">
                            <div class="bar-fem" style="width: <?php echo $perc_fem; ?>%;" title="Mulheres: <?php echo $fem; ?> (<?php echo $perc_fem; ?>%)"></div>
                            <div class="bar-masc" style="width: <?php echo $perc_masc; ?>%;" title="Homens: <?php echo $masc; ?> (<?php echo $perc_masc; ?>%)"></div>
                        </div>
                        <div class="legend-line">
                            <div><span class="dot-marker" style="background: var(--ink-dark);"></span>Mulheres: <strong><?php echo $fem; ?></strong> (<?php echo $perc_fem; ?>%)</div>
                            <div><span class="dot-marker" style="background: var(--accent-red);"></span>Homens: <strong><?php echo $masc; ?></strong> (<?php echo $perc_masc; ?>%)</div>
                        </div>
                    </div>

                    <div id="secao-bairros" class="panel-section">
                        <div class="bairro-scroll">
                            <?php if (!empty($lista_bairros)): ?>
                                <?php foreach ($lista_bairros as $localizacao => $qtd): ?>
                                    <?php $largura = $maior_bairro_total > 0 ? round(($qtd / $maior_bairro_total) * 100) : 0; ?>
                                    <div>
                                        <div class="bairro-meta">
                                            <span><?php echo h($localizacao); ?></span>
                                            <span><?php echo $qtd; ?></span>
                                        </div>
                                        <div class="bairro-rail">
                                            <div class="bairro-fill" style="width: <?php echo $largura; ?>%;"></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p style="font-size: 12.5px; color: var(--ink-muted); margin: 8px 0;">Nenhum bairro cadastrado.</p>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div id="secao-camisas" class="panel-section">
                        <div class="sizes-row">
                            <?php foreach ($totais_camisas as $tamanho => $quantidade): ?>
                                <div class="size-item">
                                    <span><?php echo h($tamanho); ?></span>
                                    <strong><?php echo $quantidade; ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </section>

            <section class="quick-filters" role="group" aria-label="Filtros rápidos">
                <button type="button" class="filter-card" data-filtro="medicamento" data-label="Medicamento Controlado" onclick="alternarFiltroTopico('medicamento', 'Medicamento Controlado', this)">
                    <div class="filter-card-left">
                        <span class="filter-icon"><?php echo render_nav_icon('clock'); ?></span>
                        <div>
                            <div class="filter-title">Medicamento Controlado</div>
                            <div class="filter-sub">Inscritos com horário/dose</div>
                        </div>
                    </div>
                    <span class="filter-badge"><?php echo $total_med; ?></span>
                </button>

                <button type="button" class="filter-card" data-filtro="alergia" data-label="Alergias Registradas" onclick="alternarFiltroTopico('alergia', 'Alergias Registradas', this)">
                    <div class="filter-card-left">
                        <span class="filter-icon"><?php echo render_nav_icon('health'); ?></span>
                        <div>
                            <div class="filter-title">Alergias Registradas</div>
                            <div class="filter-sub">Casos com alerta médico</div>
                        </div>
                    </div>
                    <span class="filter-badge"><?php echo $total_alergias; ?></span>
                </button>

                <button type="button" class="filter-card" data-filtro="pendente" data-label="Pagamento Pendente" onclick="alternarFiltroTopico('pendente', 'Pagamento Pendente', this)">
                    <div class="filter-card-left">
                        <span class="filter-icon"><?php echo render_nav_icon('dollar'); ?></span>
                        <div>
                            <div class="filter-title">Pagamento Pendente</div>
                            <div class="filter-sub">Pendências financeiras</div>
                        </div>
                    </div>
                    <span class="filter-badge"><?php echo $total_pendentes; ?></span>
                </button>
            </section>

            <section class="table-card" aria-label="Base de dados de inscrições">
                <div class="table-toolbar">
                    <div class="table-toolbar-left">
                        <h2>Inscrições</h2>
                        <span id="filtroAtivoBadge" class="active-pill">
                            <span id="filtroAtivoTexto"></span>
                            <button type="button" title="Limpar filtro" onclick="limparFiltroTopico()">×</button>
                        </span>
                    </div>
                    <span style="font-size: 12px; color: var(--ink-muted); font-weight: 600;"><?php echo $total_inscritos; ?> registro(s)</span>
                </div>

                <div class="table-scroll">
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
                                        $iniciais = mb_strtoupper(mb_substr(t($row['nome'] ?? 'A'), 0, 1, 'UTF-8'), 'UTF-8');
                                    ?>
                                    <tr data-med="<?php echo $temMed; ?>" data-alergia="<?php echo $temAlergia; ?>" data-pendente="<?php echo $isPendente; ?>">
                                        <td class="col-nowrap"><?php echo (int) ($row['id'] ?? 0); ?></td>
                                        <td><strong style="color: var(--ink-dark);"><?php echo h($row['nome'] ?? ''); ?></strong></td>
                                        <td class="col-nowrap"><?php echo h($row['cpf'] ?? ''); ?></td>
                                        <td class="col-nowrap"><?php echo h($row['genero'] ?? ''); ?></td>
                                        <td class="col-nowrap"><span class="mala-code"><?php echo h($row['codigo_mala'] ?? ''); ?></span></td>
                                        <td class="col-nowrap"><strong style="color: var(--ink-dark);"><?php echo h(($row['tamanho_camiseta'] ?? '') !== '' ? $row['tamanho_camiseta'] : '-'); ?></strong></td>

                                        <td class="col-desc">
                                            <?php if (($row['restricao_alimentar'] ?? '') === 'Sim'): ?>
                                                <span class="status-tag tag-alert">Sim: <?php echo h($row['descricao_alimentar'] ?? ''); ?></span>
                                            <?php else: ?>
                                                <span class="status-tag tag-muted">Não</span>
                                            <?php endif; ?>
                                        </td>

                                        <td class="col-desc">
                                            <?php if (($row['alergia'] ?? '') === 'Sim'): ?>
                                                <span class="status-tag tag-alert">Sim: <?php echo h($row['descricao_alergia'] ?? ''); ?></span>
                                            <?php else: ?>
                                                <span class="status-tag tag-muted">Não</span>
                                            <?php endif; ?>
                                        </td>

                                        <td class="col-nowrap"><?php echo h($medVal); ?></td>

                                        <td class="col-nowrap">
                                            <?php if (($row['status_pagamento'] ?? '') === 'Pendente'): ?>
                                                <span class="status-tag tag-pending">Pendente</span>
                                            <?php else: ?>
                                                <span class="status-tag tag-paid">Pago</span>
                                            <?php endif; ?>
                                        </td>

                                        <td class="col-nowrap" style="text-align: center;">
                                            <div class="row-actions">
                                                <a href="editar.php?id=<?php echo (int) ($row['id'] ?? 0); ?>" class="btn-row btn-row-edit">Editar</a>
                                                <form method="post" onsubmit="return confirm('Tem certeza que deseja excluir o cadastro ID <?php echo (int) ($row['id'] ?? 0); ?>?');">
                                                    <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                                    <input type="hidden" name="acao" value="excluir">
                                                    <input type="hidden" name="id" value="<?php echo (int) ($row['id'] ?? 0); ?>">
                                                    <button type="submit" class="btn-row btn-row-del">Excluir</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="11" style="text-align: center; padding: 32px; color: var(--ink-muted);">Nenhuma inscrição encontrada na base de dados.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <aside class="right-column" aria-label="Resumo operacional e equipe">
            <div class="profile-card">
                <div class="profile-avatar">
                    <?php echo h(mb_strtoupper(mb_substr(t($nomeUsuario) !== '' ? $nomeUsuario : 'U', 0, 1, 'UTF-8'), 'UTF-8')); ?>
                </div>
                <p class="profile-name"><?php echo h($nomeUsuario); ?></p>
                <div class="profile-role"><?php echo h($perfilUsuario); ?> • No Limite com Cristo</div>
            </div>

            <div class="summary-card">
                <h3>Resumo Operacional</h3>
                <div class="metric-row">
                    <span>Inscrições confirmadas</span>
                    <strong class="text-paid"><?php echo $total_pagos; ?></strong>
                </div>
                <div class="metric-row">
                    <span>Pagamentos pendentes</span>
                    <strong style="color: var(--accent-red);"><?php echo $total_pendentes; ?></strong>
                </div>
                <div class="metric-row">
                    <span>Medicamento controlado</span>
                    <strong><?php echo $total_med; ?></strong>
                </div>

                <div class="highlight-banner">
                    <small>Taxa de confirmação</small>
                    <strong><?php echo $perc_pagos; ?>%</strong>
                    <span><?php echo $total_pagos; ?> de <?php echo $total_inscritos; ?> inscritos pagos</span>
                </div>
            </div>

            <div class="help-card">
                <h4>Acesso rápido da equipe</h4>
                <p>Consulte malas, avisos de comunicação ou cuidados de enfermagem e cozinha.</p>
                <a href="buscar_mala.php" class="btn-outline-action">Consultar Malas</a>
            </div>
        </aside>

        <footer class="system-footer">
            Acampamento "No Limite com Cristo" • Plataforma interna de gestão
        </footer>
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
    document.querySelectorAll('.chart-card .panel-section').forEach(sec => sec.classList.remove('is-visible'));
    document.querySelectorAll('.chart-card .pill-btn').forEach(tab => tab.classList.remove('active'));

    const secao = document.getElementById(secaoId);
    if (secao) {
        secao.classList.add('is-visible');
    }
    if (botaoClicado) {
        botaoClicado.classList.add('active');
        const heading = document.getElementById('analyticsHeading');
        if (heading && botaoClicado.dataset.title) {
            heading.textContent = botaoClicado.dataset.title;
        }
    }
}

let filtroTopicoAtual = null;

function alternarFiltroTopico(chave, rotulo, cardClicado) {
    const jaSelecionado = filtroTopicoAtual === chave;
    document.querySelectorAll('.quick-filters .filter-card').forEach(card => card.classList.remove('is-selected'));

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
    document.querySelectorAll('.quick-filters .filter-card').forEach(card => card.classList.remove('is-selected'));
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