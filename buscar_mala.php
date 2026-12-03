<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
initialize_auth($conn);
require_login($conn);

$inscricao = null;
$erro = "";
$sucesso_classe = "";

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['atualizar_classe'])) {
    verify_csrf();
    $id_inscricao = intval($_POST['id_inscricao']);
    $nova_classe = $conn->real_escape_string($_POST['classe_mala']);

    $sql_update = "UPDATE inscricoes SET classe_mala = '$nova_classe' WHERE id = $id_inscricao";
    if ($conn->query($sql_update) === TRUE) {
        $sucesso_classe = "Classe atualizada com sucesso!";
        audit_event(
            $conn,
            'administrativo',
            (int) $_SESSION['usuario_id'],
            (string) $_SESSION['usuario_nome'],
            'Alteração de classe de bagagem',
            'Classe da bagagem da inscrição ' . $id_inscricao . ' atualizada para ' . $nova_classe . '.',
            'sucesso'
        );
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST" && (!empty($_POST['busca']) || isset($_POST['id_inscricao']))) {
    verify_csrf();
    $termo_busca = isset($_POST['busca']) ? $_POST['busca'] : ($_POST['termo_pesquisa_atual'] ?? '');
    $busca_escape = $conn->real_escape_string($termo_busca);

    $busca_limpa = preg_replace('/[^0-9]/', '', $busca_escape);

    $sql = "SELECT * FROM inscricoes WHERE 
            (REPLACE(REPLACE(cpf, '.', ''), '-', '') LIKE '%$busca_limpa%' AND '$busca_limpa' != '') 
            OR codigo_mala = '$busca_escape' 
            OR nome LIKE '%$busca_escape%' 
            ORDER BY (nome = '$busca_escape') DESC, id DESC LIMIT 1";

    $result = $conn->query($sql);

    if ($result && $result->num_rows > 0) {
        $inscricao = $result->fetch_assoc();
    } else {
        $erro = "Nenhuma inscrição encontrada com esses dados.";
    }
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
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'buscar_mala.php'], $otherSidebarItems));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Rastreio de Malas - Acampamento "No Limite com Cristo"</title>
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

        /* Cabeçalho igual ao padrão das demais telas */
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

        /* Cartões Estruturais */
        .section-card {
            width: 100%;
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

        /* Formulário e Inputs */
        .form-group {
            margin-bottom: 16px;
        }
        label {
            font-weight: 600;
            display: block;
            margin-bottom: 7px;
            color: var(--text-secondary);
            font-size: 13px;
        }
        input[type="text"], select {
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
        input[type="text"]::placeholder {
            color: #5c6472;
        }
        input[type="text"]:focus, select:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }

        /* Botões Padronizados */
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
        .btn-silver {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            color: #090b0f;
            border: 1px solid #e2e8f0;
        }
        .btn-silver:hover {
            background: #ffffff;
            border-color: #ffffff;
        }
        .btn-update {
            background: var(--accent-red);
            color: #ffffff;
            border: none;
            margin-top: 12px;
        }
        .btn-update:hover {
            background: var(--accent-red-hover);
        }
        .btn-print {
            background: var(--bg-elevated);
            color: var(--text-primary);
            border: 1px solid var(--border-strong);
            margin-top: 15px;
        }
        .btn-print:hover {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
        }
        .btn-toggle {
            background-color: var(--bg-elevated);
            color: var(--text-secondary);
            border: 1px solid var(--border-strong);
            padding: 6px 11px;
            border-radius: 6px;
            font: inherit;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: background-color 0.15s, color 0.15s;
        }
        .btn-toggle:hover {
            background-color: var(--bg-card-hover);
            color: var(--text-primary);
        }

        /* Alertas */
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

        /* Grid de Resultado */
        .result-grid {
            display: grid;
            grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
            gap: 20px;
        }

        .info-list {
            font-size: 13px;
            line-height: 1.85;
            color: var(--text-secondary);
            background: var(--bg-sidebar);
            padding: 16px;
            border-radius: 6px;
            border: 1px solid var(--border-subtle);
            margin-bottom: 16px;
        }
        .info-list strong {
            color: var(--text-primary);
        }

        .badge {
            display: inline-block;
            padding: 2px 8px;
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

        /* Bloco da Etiqueta */
        .etiqueta-wrapper {
            text-align: center;
        }
        .etiqueta-bagagem {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            padding: 20px;
            border-radius: 6px;
            display: inline-block;
            width: 100%;
            max-width: 300px;
        }
        .etiqueta-header {
            font-size: 15px;
            font-weight: bold;
            color: #0f172a;
            margin-bottom: 8px;
            text-transform: uppercase;
        }
        .codigo-badge {
            font-family: monospace;
            background: #e2e8f0;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: bold;
            font-size: 14px;
            display: inline-block;
            margin: 5px 0;
            color: #0f172a;
        }
        .classe-badge {
            display: inline-block;
            background: #fee2e2;
            color: #b91c1c;
            padding: 3px 10px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: bold;
        }
        .qr-box {
            margin-top: 15px;
            padding: 10px;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            display: inline-block;
            background: #ffffff;
        }
        .qr-box img {
            display: block;
            margin: 0 auto;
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
        }

        @media (max-width: 768px) {
            .result-grid {
                grid-template-columns: 1fr;
            }
        }

        /* Impressão Exclusiva da Etiqueta */
        @media print {
            body {
                background-color: #ffffff;
                padding: 0;
            }
            body * {
                visibility: hidden;
            }
            .etiqueta-bagagem, .etiqueta-bagagem * {
                visibility: visible;
            }
            .etiqueta-bagagem {
                position: absolute;
                left: 50%;
                top: 0;
                transform: translateX(-50%);
                width: 100%;
                max-width: 350px;
                border: 2px solid #000000 !important;
                margin: 0;
                padding: 15px;
            }
            .btn-print {
                display: none !important;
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
                    <h1>Rastreio e Gestão de Bagagens</h1>
                    <p>Consulte participantes e gerencie etiquetas de identificação de malas</p>
                </div>
                <div class="header-counter"><?php echo $inscricao ? '1 selecionado' : 'Pronto para busca'; ?></div>
            </div>

            <?php if (!empty($erro)): ?>
                <div class="alert-error"><?php echo htmlspecialchars($erro, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <?php if (!empty($sucesso_classe)): ?>
                <div class="alert-success"><?php echo htmlspecialchars($sucesso_classe, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <!-- Card de Pesquisa -->
            <div class="section-card">
                <div class="card-header">
                    <h3>Localizar Participante</h3>
                    <span style="font-size: 12px; color: var(--text-muted);">Busca por CPF, Nome ou Código</span>
                </div>
                <form method="POST" action="" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="form-group">
                        <label for="busca">Dados do Participante:</label>
                        <input
                            type="text"
                            id="busca"
                            name="busca"
                            autocomplete="off"
                            autocapitalize="off"
                            autocorrect="off"
                            spellcheck="false"
                            readonly
                            onfocus="this.removeAttribute('readonly');"
                            required
                            placeholder="Ex: 000.000.000-00, Nome completo ou MALA-XXXX"
                            value="<?php echo isset($_POST['busca']) ? htmlspecialchars($_POST['busca'], ENT_QUOTES, 'UTF-8') : (isset($_POST['termo_pesquisa_atual']) ? htmlspecialchars($_POST['termo_pesquisa_atual'], ENT_QUOTES, 'UTF-8') : ''); ?>"
                        >
                    </div>
                    <button type="submit" class="btn btn-silver">Pesquisar Inscrição</button>
                </form>
            </div>

            <?php if ($inscricao): ?>
                <?php
                    $codigo_mala = $inscricao['codigo_mala'];
                    $classe_atual = $inscricao['classe_mala'];
                    $qrUrl = "https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=" . urlencode($inscricao['nome']);
                ?>

                <div class="result-grid">
                    <!-- Coluna 1: Dados do Inscrito e Controle de Classe -->
                    <div class="section-card">
                        <div class="card-header">
                            <h3>Dados e Classificação</h3>
                        </div>

                        <div class="info-list">
                            <strong>Inscrito:</strong> <?php echo htmlspecialchars($inscricao['nome'], ENT_QUOTES, 'UTF-8'); ?><br>
                            <strong>CPF:</strong> <?php echo htmlspecialchars($inscricao['cpf'], ENT_QUOTES, 'UTF-8'); ?><br>
                            <strong>Telefone:</strong> <?php echo htmlspecialchars($inscricao['telefone'], ENT_QUOTES, 'UTF-8'); ?><br>
                            <strong>Status Pagamento:</strong>
                            <?php if ($inscricao['status_pagamento'] == 'Pendente'): ?>
                                <span class="badge badge-pending">Pendente</span>
                            <?php else: ?>
                                <span class="badge badge-paid">Pago</span>
                            <?php endif; ?>
                        </div>

                        <form method="POST" action="" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                            <input type="hidden" name="id_inscricao" value="<?php echo (int) $inscricao['id']; ?>">
                            <input type="hidden" name="termo_pesquisa_atual" value="<?php echo htmlspecialchars($_POST['busca'] ?? ($_POST['termo_pesquisa_atual'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label for="classe_mala">Alterar Classe da Mala:</label>
                                <select name="classe_mala" id="classe_mala">
                                    <option value="Classe A" <?php if($classe_atual == 'Classe A') echo 'selected'; ?>>Classe A</option>
                                    <option value="Classe B" <?php if($classe_atual == 'Classe B') echo 'selected'; ?>>Classe B</option>
                                    <option value="Classe C" <?php if($classe_atual == 'Classe C') echo 'selected'; ?>>Classe C</option>
                                    <option value="Classe D" <?php if($classe_atual == 'Classe D') echo 'selected'; ?>>Classe D</option>
                                    <option value="Classe E" <?php if($classe_atual == 'Classe E') echo 'selected'; ?>>Classe E</option>
                                </select>
                            </div>
                            <button type="submit" name="atualizar_classe" class="btn btn-update">Atualizar Classe</button>
                        </form>
                    </div>

                    <!-- Coluna 2: Etiqueta de Bagagem -->
                    <div class="section-card">
                        <div class="card-header">
                            <h3>Etiqueta de Identificação</h3>
                            <button type="button" class="btn-toggle" onclick="toggleEtiqueta('etiqueta-box', this)">Ocultar</button>
                        </div>

                        <div id="etiqueta-box" class="etiqueta-wrapper">
                            <div class="etiqueta-bagagem">
                                <div class="etiqueta-header">Etiqueta de Bagagem</div>
                                <div style="font-size: 13px; color: #475569;">Código: <span class="codigo-badge"><?php echo htmlspecialchars($codigo_mala, ENT_QUOTES, 'UTF-8'); ?></span></div>
                                <div style="font-size: 13px; color: #475569; margin-top: 4px;">Classe: <span class="classe-badge"><?php echo htmlspecialchars($classe_atual, ENT_QUOTES, 'UTF-8'); ?></span></div>

                                <div class="qr-box">
                                    <img src="<?php echo htmlspecialchars($qrUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="QR Code Mala <?php echo htmlspecialchars($codigo_mala, ENT_QUOTES, 'UTF-8'); ?>">
                                </div>

                                <div>
                                    <button type="button" onclick="window.print()" class="btn btn-print">Imprimir Etiqueta</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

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

const buscaInput = document.getElementById('busca');
if (buscaInput) {
    buscaInput.addEventListener('input', function (e) {
        let value = e.target.value;
        let apenasNumeros = value.replace(/\D/g, '');

        if (apenasNumeros.length <= 11 && value.length > 0 && !isNaN(value.charAt(0))) {
            value = apenasNumeros.replace(/(\d{3})(\d)/, '$1.$2');
            value = value.replace(/(\d{3})(\d)/, '$1.$2');
            value = value.replace(/(\d{3})(\d{1,2})$/, '$1-$2');
            e.target.value = value;
        }
    });
}

function toggleEtiqueta(id, btn) {
    const el = document.getElementById(id);
    if (!el) return;
    if (el.style.display === 'none') {
        el.style.display = 'block';
        btn.textContent = 'Ocultar';
    } else {
        el.style.display = 'none';
        btn.textContent = 'Exibir';
    }
}
</script>

</body>
</html>
<?php
if (isset($conn)) {
    $conn->close();
}
?>