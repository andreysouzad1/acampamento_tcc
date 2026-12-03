<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/inscricao_schema.php';
initialize_auth($conn);
require_login($conn);
ensure_inscricao_medicamento_column($conn);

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
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'formulario.php'], $otherSidebarItems));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Inscrição - Acampamento "No Limite com Cristo"</title>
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

        .section-card {
            width: 100%;
            background: var(--bg-card);
            padding: 22px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            margin-bottom: 22px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        .section-title {
            margin: 0 0 16px 0;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border-subtle);
            font-size: 15px;
            color: var(--text-primary);
            font-weight: 700;
        }

        .form-group {
            margin-bottom: 18px;
        }
        .form-group:last-child {
            margin-bottom: 0;
        }
        .form-row {
            display: flex;
            gap: 16px;
        }
        .form-row .form-group {
            flex: 1;
        }

        .endereco-grid-principal {
            display: grid;
            grid-template-columns: 170px minmax(0, 1fr) 130px;
            gap: 16px;
        }
        .endereco-grid-secundario {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .endereco-grid-localidade {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 115px;
            gap: 16px;
        }
        .endereco-grid-principal .form-group,
        .endereco-grid-secundario .form-group,
        .endereco-grid-localidade .form-group {
            margin-bottom: 16px;
        }
        .endereco-grid-localidade .form-group {
            margin-bottom: 0;
        }

        label {
            display: block;
            font-weight: 600;
            margin-bottom: 7px;
            color: var(--text-secondary);
            font-size: 13px;
        }
        input[type="text"],
        input[type="email"],
        input[type="date"],
        select {
            width: 100%;
            height: 40px;
            padding: 0 12px;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            background-color: var(--bg-input);
            color: var(--text-primary);
            font-size: 13px;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        input::placeholder {
            color: #5c6472;
        }
        input:focus, select:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }
        input:read-only {
            background-color: var(--bg-sidebar);
            color: var(--text-muted);
            border-color: var(--border-subtle);
            cursor: not-allowed;
        }

        .radio-group {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            margin-top: 6px;
        }
        .radio-group label {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-weight: 500;
            color: var(--text-secondary);
            cursor: pointer;
            margin-bottom: 0;
        }
        .radio-group input[type="radio"] {
            accent-color: var(--accent-red);
            cursor: pointer;
            margin: 0;
        }

        .tamanho-grid {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 8px;
        }
        .tamanho-item {
            flex: 1;
            min-width: 58px;
        }
        .tamanho-item input[type="checkbox"] {
            display: none;
        }
        .tamanho-item label {
            display: block;
            text-align: center;
            padding: 10px 0;
            border: 1px solid var(--border-strong);
            border-radius: 6px;
            background-color: var(--bg-elevated);
            color: var(--text-secondary);
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s ease;
            margin-bottom: 0;
        }
        .tamanho-item input[type="checkbox"]:checked + label {
            background-color: var(--accent-red);
            border-color: var(--accent-red-hover);
            color: #ffffff;
            box-shadow: 0 0 0 1px rgba(200, 20, 20, 0.35);
        }
        .tamanho-item label:hover {
            border-color: var(--silver-highlight);
            background-color: var(--bg-card-hover);
            color: var(--text-primary);
        }
        .tamanho-item input[type="checkbox"]:checked + label:hover {
            background-color: var(--accent-red-hover);
            border-color: var(--accent-red-hover);
            color: #ffffff;
        }

        .conditional-field {
            margin-top: 12px;
            padding-left: 15px;
            border-left: 3px solid var(--accent-red);
        }

        .btn-silver {
            width: 100%;
            height: 42px;
            padding: 0 16px;
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            color: #090b0f;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font: inherit;
            font-size: 13.5px;
            font-weight: 700;
            cursor: pointer;
            transition: background-color 0.15s, border-color 0.15s;
        }
        .btn-silver:hover {
            background: #ffffff;
            border-color: #ffffff;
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
            .form-row,
            .endereco-grid-principal,
            .endereco-grid-secundario,
            .endereco-grid-localidade {
                display: flex;
                flex-direction: column;
                gap: 0;
            }
            .endereco-grid-localidade .form-group:last-child {
                margin-bottom: 0;
            }
        }
    </style>
    <link rel="stylesheet" href="navigation.css">
    <link rel="stylesheet" href="site-theme.css">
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
                    <h1>Formulário de Inscrição</h1>
                    <p>Preencha os dados do campista para registrar uma nova participação</p>
                </div>
                <div class="header-counter">Nova inscrição</div>
            </div>

            <form id="formInscricao" action="processa.php" method="POST" autocomplete="on">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">

                <section class="section-card">
                    <h3 class="section-title">Dados do Campista</h3>

                    <div class="form-group">
                        <label for="nome">Nome Completo *</label>
                        <input type="text" id="nome" name="nome" autocomplete="name" placeholder="Insira o nome completo" required>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="cpf">CPF *</label>
                            <input type="text" id="cpf" name="cpf" maxlength="14" inputmode="numeric" autocomplete="off" oninput="mascaraCPF(this); validarCPF(this)" required placeholder="000.000.000-00" aria-describedby="cpf-status">
                            <small id="cpf-status" class="field-status" role="status" aria-live="polite"></small>
                        </div>
                        <div class="form-group">
                            <label for="data_nascimento">Data de Nascimento *</label>
                            <input type="date" id="data_nascimento" name="data_nascimento" autocomplete="bday" required>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label>Gênero *</label>
                            <div class="radio-group" style="padding-top: 6px;">
                                <label><input type="radio" name="genero" value="Mulher" required> Mulher</label>
                                <label><input type="radio" name="genero" value="Homem"> Homem</label>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="telefone">Telefone *</label>
                            <input type="tel" id="telefone" name="telefone" maxlength="15" inputmode="tel" autocomplete="tel" oninput="mascaraTelefone(this)" placeholder="(00) 00000-0000" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="email">E-mail *</label>
                        <input type="email" id="email" name="email" autocomplete="email" placeholder="email@exemplo.com" required>
                    </div>
                </section>

                <section class="section-card">
                    <h3 class="section-title">Endereço Residencial</h3>

                    <div class="endereco-grid-principal">
                        <div class="form-group">
                            <label for="cep">CEP *</label>
                            <input type="text" id="cep" name="cep" maxlength="9" inputmode="numeric" autocomplete="postal-code" oninput="mascaraCEP(this)" placeholder="00000-000" required aria-describedby="cep-status">
                        </div>
                        <div class="form-group">
                            <label for="rua">Rua / Logradouro *</label>
                            <input type="text" id="rua" name="rua" autocomplete="address-line1" placeholder="Preenchimento automático ou informe manualmente" required>
                        </div>
                        <div class="form-group">
                            <label for="numero">Número *</label>
                            <input type="text" id="numero" name="numero" autocomplete="address-line2" placeholder="Ex: 123" required>
                        </div>
                    </div>

                    <div class="endereco-grid-secundario">
                        <div class="form-group">
                            <label for="complemento">Complemento</label>
                            <input type="text" id="complemento" name="complemento" autocomplete="address-line2" placeholder="Apt, Bloco, Casa">
                        </div>
                        <div class="form-group">
                            <label for="bairro">Bairro *</label>
                            <input type="text" id="bairro" name="bairro" autocomplete="address-level3" placeholder="Preenchimento automático ou informe manualmente" required>
                        </div>
                    </div>

                    <div class="endereco-grid-localidade">
                        <div class="form-group">
                            <label for="cidade">Cidade *</label>
                            <input type="text" id="cidade" name="cidade" autocomplete="address-level2" placeholder="Preenchimento automático ou informe manualmente" required>
                        </div>
                        <div class="form-group">
                            <label for="estado">Estado (UF) *</label>
                            <input type="text" id="estado" name="estado" maxlength="2" autocomplete="address-level1" placeholder="UF" required>
                        </div>
                    </div>
                    <p id="cep-status" class="field-status" role="status" aria-live="polite"></p>
                </section>

                <section class="section-card">
                    <h3 class="section-title">Informações de Saúde e Tamanho</h3>

                    <div class="form-group">
                        <label>Faz uso de medicamento controlado?</label>
                        <div class="radio-group">
                            <label><input type="radio" name="medicamento_controlado" value="Sim" onclick="toggleCampo('medicamento', true)" required> Sim</label>
                            <label><input type="radio" name="medicamento_controlado" value="Não" onclick="toggleCampo('medicamento', false)"> Não</label>
                        </div>
                        <div id="grupo_descricao_medicamento" class="conditional-field" hidden>
                            <label for="descricao_medicamento" style="margin-top: 8px;">Qual medicamento e dosagem?</label>
                            <input type="text" id="descricao_medicamento" name="descricao_medicamento" maxlength="500" autocomplete="off" placeholder="Informe o medicamento e a dosagem">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Possui alguma restrição alimentar?</label>
                        <div class="radio-group">
                            <label><input type="radio" name="restricao_alimentar" value="Sim" onclick="toggleCampo('restricao', true)" required> Sim</label>
                            <label><input type="radio" name="restricao_alimentar" value="Não" onclick="toggleCampo('restricao', false)"> Não</label>
                        </div>
                        <div id="grupo_descricao_alimentar" class="conditional-field" style="display: none;">
                            <label for="descricao_alimentar" style="margin-top: 8px;">Qual restrição alimentar?</label>
                            <input type="text" id="descricao_alimentar" name="descricao_alimentar" maxlength="500" autocomplete="off" placeholder="Ex: Intolerância a lactose, vegetariano...">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Possui alguma alergia?</label>
                        <div class="radio-group">
                            <label><input type="radio" name="alergia" value="Sim" onclick="toggleCampo('alergia', true)" required> Sim</label>
                            <label><input type="radio" name="alergia" value="Não" onclick="toggleCampo('alergia', false)"> Não</label>
                        </div>
                        <div id="grupo_descricao_alergia" class="conditional-field" style="display: none;">
                            <label for="descricao_alergia" style="margin-top: 8px;">Qual alergia?</label>
                            <input type="text" id="descricao_alergia" name="descricao_alergia" maxlength="500" autocomplete="off" placeholder="Ex: Alergia a dipirona, camarão...">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Tamanho da Camiseta *</label>
                        <div class="tamanho-grid">
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_p" name="tamanho_camiseta" value="P" onclick="selecionarTamanho(this)">
                                <label for="tam_p">P</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_m" name="tamanho_camiseta" value="M" onclick="selecionarTamanho(this)">
                                <label for="tam_m">M</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_g" name="tamanho_camiseta" value="G" onclick="selecionarTamanho(this)">
                                <label for="tam_g">G</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_gg" name="tamanho_camiseta" value="GG" onclick="selecionarTamanho(this)">
                                <label for="tam_gg">GG</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_g1" name="tamanho_camiseta" value="G1" onclick="selecionarTamanho(this)">
                                <label for="tam_g1">G1</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_g2" name="tamanho_camiseta" value="G2" onclick="selecionarTamanho(this)">
                                <label for="tam_g2">G2</label>
                            </div>
                            <div class="tamanho-item">
                                <input type="checkbox" id="tam_g3" name="tamanho_camiseta" value="G3" onclick="selecionarTamanho(this)">
                                <label for="tam_g3">G3</label>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="section-card">
                    <h3 class="section-title">Contato de Emergência</h3>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="nome_contato_emergencia">Nome do Contato de Emergência *</label>
                            <input type="text" id="nome_contato_emergencia" name="nome_contato_emergencia" autocomplete="name" placeholder="Insira o nome do contato" required>
                        </div>
                        <div class="form-group">
                            <label for="contato_emergencia">Telefone de Emergência *</label>
                            <input type="tel" id="contato_emergencia" name="contato_emergencia" maxlength="15" inputmode="tel" autocomplete="tel" oninput="mascaraTelefone(this)" placeholder="(00) 00000-0000" required>
                        </div>
                    </div>
                </section>

                <button type="submit" class="btn-silver">Finalizar Inscrição</button>
                <p id="form-status" class="field-status" role="status" aria-live="polite"></p>
            </form>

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

    function mascaraCPF(input) {
        let valor = input.value.replace(/\D/g, "");
        if (valor.length > 11) valor = valor.substring(0, 11);
        valor = valor.replace(/(\d{3})(\d)/, "$1.$2");
        valor = valor.replace(/(\d{3})(\d)/, "$1.$2");
        valor = valor.replace(/(\d{3})(\d{1,2})$/, "$1-$2");
        input.value = valor;
    }

    function mascaraTelefone(input) {
        let valor = input.value.replace(/\D/g, "");
        if (valor.length > 11) valor = valor.substring(0, 11);

        if (valor.length > 10) {
            valor = valor.replace(/^(\d{2})(\d{5})(\d{4}).*/, "($1) $2-$3");
        } else if (valor.length > 5) {
            valor = valor.replace(/^(\d{2})(\d{4})(\d{0,4}).*/, "($1) $2-$3");
        } else if (valor.length > 2) {
            valor = valor.replace(/^(\d{2})(\d{0,5})/, "($1) $2");
        } else if (valor.length > 0) {
            valor = valor.replace(/^(\d*)/, "($1");
        }
        input.value = valor;
    }

    function mascaraCEP(input) {
        let valor = input.value.replace(/\D/g, "");
        if (valor.length > 8) valor = valor.substring(0, 8);
        valor = valor.replace(/^(\d{5})(\d)/, "$1-$2");
        input.value = valor;
    }

    const camposEndereco = ['rua', 'bairro', 'cidade', 'estado'].map(id => document.getElementById(id));
    const cepStatus = document.getElementById('cep-status');
    const cepInput = document.getElementById('cep');
    let cepTimer;
    let cepController;

    async function pesquisarCEP(valor) {
        const cep = valor.replace(/\D/g, '');
        if (cep.length !== 8) return;

        if (cepController) cepController.abort();
        cepController = new AbortController();
        const controller = cepController;
        const timeout = setTimeout(() => controller.abort(), 4000);
        const valoresAntesDaConsulta = camposEndereco.map(campo => campo.value);
        cepStatus.textContent = 'Consultando CEP...';
        try {
            const response = await fetch(`https://viacep.com.br/ws/${cep}/json/`, { signal: controller.signal });
            if (!response.ok) throw new Error('Falha na consulta de endereço.');
            const data = await response.json();
            if (controller !== cepController || cepInput.value.replace(/\D/g, '') !== cep) return;
            if (data.erro) throw new Error('CEP não encontrado.');

            const valoresEncontrados = [data.logradouro || '', data.bairro || '', data.localidade || '', data.uf || ''];
            camposEndereco.forEach((campo, index) => {
                if (campo.value === valoresAntesDaConsulta[index]) {
                    campo.value = valoresEncontrados[index];
                }
            });
            const precisaCompletar = camposEndereco.some(campo => campo.value === '');
            definirEnderecoManual(precisaCompletar);
            cepStatus.textContent = precisaCompletar
                ? 'Endereço parcial; complete os campos destacados manualmente.'
                : 'Endereço preenchido. Confira os dados e informe o número.';
        } catch (error) {
            if (controller !== cepController || cepInput.value.replace(/\D/g, '') !== cep) return;
            cepStatus.textContent = error.name === 'AbortError'
                ? 'A consulta demorou. Preencha o endereço manualmente.'
                : 'Não foi possível localizar o CEP. Preencha o endereço manualmente.';
        } finally {
            clearTimeout(timeout);
        }
    }

    cepInput.addEventListener('input', () => {
        clearTimeout(cepTimer);
        if (cepController) cepController.abort();
        const digits = cepInput.value.replace(/\D/g, '');
        if (digits.length === 8) {
            cepTimer = setTimeout(() => pesquisarCEP(cepInput.value), 300);
        } else {
            cepStatus.textContent = '';
        }
    });

    function toggleCampo(tipo, mostrar) {
        const campos = {
            medicamento: ['grupo_descricao_medicamento', 'descricao_medicamento'],
            restricao: ['grupo_descricao_alimentar', 'descricao_alimentar'],
            alergia: ['grupo_descricao_alergia', 'descricao_alergia']
        };
        const [grupoId, inputId] = campos[tipo];
        const grupo = document.getElementById(grupoId);
        const input = document.getElementById(inputId);
        grupo.hidden = !mostrar;
        grupo.style.display = mostrar ? 'block' : 'none';
        input.required = mostrar;
        input.disabled = !mostrar;
        if (!mostrar) input.value = '';
    }

    function selecionarTamanho(checkboxAtual) {
        let checkboxes = document.querySelectorAll('input[name="tamanho_camiseta"]');

        checkboxes.forEach(cb => {
            if (cb !== checkboxAtual) {
                cb.checked = false;
                cb.required = false;
            }
        });

        if (checkboxAtual.checked) {
            checkboxes.forEach(cb => cb.required = false);
        } else {
            checkboxes.forEach(cb => cb.required = true);
        }
    }

    document.addEventListener("DOMContentLoaded", function() {
        let checkboxes = document.querySelectorAll('input[name="tamanho_camiseta"]');
        checkboxes.forEach(cb => cb.required = true);
    });

    function validarCPF(input) {
        const cpf = input.value.replace(/\D/g, '');
        const status = document.getElementById('cpf-status');
        if (cpf.length < 11) {
            input.setCustomValidity('');
            status.textContent = '';
            return;
        }
        let valid = !/^(\d)\1{10}$/.test(cpf);
        for (let position = 9; valid && position < 11; position++) {
            let sum = 0;
            for (let index = 0; index < position; index++) {
                sum += Number(cpf[index]) * (position + 1 - index);
            }
            const digit = (sum * 10 % 11) % 10;
            valid = Number(cpf[position]) === digit;
        }
        input.setCustomValidity(valid ? '' : 'Informe um CPF válido.');
        status.textContent = valid ? '' : 'CPF inválido. Confira os dígitos informados.';
    }

    let formModificado = false;
    let enviadoComSucesso = false;
    let envioEmAndamento = false;

    const formulario = document.getElementById('formInscricao');
    const botaoEnvio = formulario.querySelector('button[type="submit"]');
    const formStatus = document.getElementById('form-status');
    document.querySelectorAll('input[name="medicamento_controlado"], input[name="restricao_alimentar"], input[name="alergia"]').forEach(radio => {
        radio.addEventListener('change', () => {
            const tipo = radio.name === 'medicamento_controlado' ? 'medicamento'
                : (radio.name === 'restricao_alimentar' ? 'restricao' : 'alergia');
            toggleCampo(tipo, radio.value === 'Sim');
        });
    });
    ['medicamento', 'restricao', 'alergia'].forEach(tipo => {
        const name = tipo === 'medicamento' ? 'medicamento_controlado'
            : (tipo === 'restricao' ? 'restricao_alimentar' : 'alergia');
        const selected = formulario.querySelector(`input[name="${name}"]:checked`);
        toggleCampo(tipo, selected ? selected.value === 'Sim' : false);
    });
    formulario.addEventListener('input', () => {
        formModificado = true;
    });

    formulario.addEventListener('submit', event => {
        if (envioEmAndamento) {
            event.preventDefault();
            return;
        }
        if (!formulario.checkValidity()) return;
        envioEmAndamento = true;
        enviadoComSucesso = true;
        botaoEnvio.disabled = true;
        botaoEnvio.textContent = 'Enviando inscrição...';
        formStatus.textContent = 'Registrando os dados. Aguarde a confirmação.';
    });

    window.addEventListener('beforeunload', (evento) => {
        if (formModificado && !enviadoComSucesso) {
            evento.preventDefault();
            evento.returnValue = '';
        }
    });
</script>

</body>
</html>
<?php
if (isset($conn)) {
    $conn->close();
}
?>