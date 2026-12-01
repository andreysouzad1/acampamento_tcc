<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/relatorio_setor.php';
initialize_auth($conn);
require_login($conn);

$erro = '';
$inscritos = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['acao'] ?? '') !== 'exportar_pdf') {
        http_response_code(400);
        $erro = 'Solicitação inválida.';
    } else {
        try {
            $inscritos = setor_inscritos($conn, 'enfermagem');
            $sincronizadoEm = new DateTimeImmutable();
            $registrosPdf = [];
            foreach ($inscritos as $inscrito) {
                $contato = trim((string) ($inscrito['nome_contato_emergencia'] ?? ''));
                $telefone = trim((string) ($inscrito['contato_emergencia'] ?? ''));
                $registrosPdf[] = [
                    'nome' => (string) $inscrito['nome'],
                    'campos' => [
                        'Idade / nascimento: ' . setor_data_nascimento($inscrito['data_nascimento'] ?? null),
                        'Medicamento controlado: ' . (setor_flag_ativa($inscrito['medicamento_controlado'] ?? null) ? 'Sim' : '—'),
                        'Restrição alimentar: ' . setor_descricao($inscrito['restricao_alimentar'] ?? null, $inscrito['descricao_alimentar'] ?? null),
                        'Alergias: ' . setor_descricao($inscrito['alergia'] ?? null, $inscrito['descricao_alergia'] ?? null),
                        'Contato de emergência: ' . trim($contato . ($contato !== '' && $telefone !== '' ? ' - ' : '') . $telefone)
                    ]
                ];
            }

            audit_event(
                $conn,
                'relatorio_setor',
                (int) $_SESSION['usuario_id'],
                (string) $_SESSION['usuario_nome'],
                'Exportação PDF - Enfermagem',
                'Relatório sincronizado; total de inscritos: ' . count($inscritos) . '.',
                'sucesso'
            );
            $pdf = setor_pdf_bytes('Enfermagem', $sincronizadoEm->format('d/m/Y H:i:s'), $registrosPdf);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="enfermagem-' . $sincronizadoEm->format('Ymd-His') . '.pdf"');
            header('Content-Length: ' . strlen($pdf));
            header('Cache-Control: no-store, private');
            echo $pdf;
            $conn->close();
            exit();
        } catch (mysqli_sql_exception $e) {
            error_log('Falha ao gerar relatório do setor de Enfermagem: ' . $e->getMessage());
            http_response_code(500);
            $erro = 'Não foi possível gerar o relatório. Tente novamente ou contate o administrador.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    try {
        $inscritos = setor_inscritos($conn, 'enfermagem');
    } catch (mysqli_sql_exception $e) {
        error_log('Falha ao consultar dados do setor de Enfermagem: ' . $e->getMessage());
        http_response_code(500);
        $erro = 'Não foi possível carregar os dados. Tente novamente ou contate o administrador.';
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
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'enfermagem.php'], $otherSidebarItems));
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Enfermagem - Acampamento "No Limite com Cristo"</title>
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
        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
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
        .header-actions form {
            margin: 0;
        }

        .btn-silver {
            height: 34px;
            padding: 0 14px;
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            color: #090b0f;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            font: inherit;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            transition: background-color 0.15s ease, border-color 0.15s ease;
            white-space: nowrap;
        }
        .btn-silver:hover {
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

        /* Barra de Ação e Pesquisa */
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
        .search-box input::placeholder {
            color: #5c6472;
        }
        .search-box input:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }

        /* Tabela igual ao padrão das demais telas */
        .card-table {
            background: var(--bg-card);
            border-radius: 0 0 8px 8px;
            border: 1px solid var(--border-subtle);
            overflow-x: auto;
            margin-bottom: 24px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        .card-table.standalone {
            border-radius: 8px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 13px;
        }
        th, td {
            padding: 12px 12px;
            border-bottom: 1px solid var(--border-subtle);
            text-align: left;
            vertical-align: top;
            font-size: 13px;
            line-height: 1.5;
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
        td:first-child {
            color: var(--text-primary);
            font-weight: 600;
        }
        td.col-idade {
            white-space: nowrap;
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background-color: var(--bg-card-hover);
        }
        .empty-state {
            color: var(--text-muted);
            text-align: center;
            padding: 28px 14px;
            font-size: 13px;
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
                    <h1>Equipe de Enfermagem</h1>
                    <p>Inscritos com medicamentos controlados, alergias ou restrições informadas</p>
                </div>
                <div class="header-actions">
                    <div class="header-counter"><?php echo count($inscritos); ?> inscrito(s)</div>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
                        <input type="hidden" name="acao" value="exportar_pdf">
                        <button class="btn-silver" type="submit">Sincronizar e Baixar PDF</button>
                    </form>
                </div>
            </div>

            <?php if ($erro !== ''): ?><div class="alert-error" role="alert"><?php echo escape_html($erro); ?></div><?php endif; ?>

            <?php if (!$inscritos): ?>
                <div class="card-table standalone">
                    <div class="empty-state">Nenhum inscrito corresponde aos critérios de enfermagem.</div>
                </div>
            <?php else: ?>
                <div class="action-bar">
                    <strong>Informações de Saúde</strong>
                    <div class="search-box">
                        <input type="text" id="filtroEnfermagem" placeholder="Pesquisar inscrito, alergia ou contato..." onkeyup="filtrarEnfermagem()">
                    </div>
                </div>
                <div class="card-table">
                    <table id="tabelaEnfermagem">
                        <thead>
                            <tr>
                                <th>Nome</th>
                                <th>Nascimento / Idade</th>
                                <th>Medicamento controlado</th>
                                <th>Restrição alimentar</th>
                                <th>Alergias</th>
                                <th>Contato de emergência</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($inscritos as $inscrito): ?>
                            <?php
                                $nomeInscrito = (string) ($inscrito['nome'] ?? '');
                                $nascimentoIdade = setor_data_nascimento($inscrito['data_nascimento'] ?? null);
                                $medicamentoAtivo = setor_flag_ativa($inscrito['medicamento_controlado'] ?? null);
                                $medicamentoTexto = $medicamentoAtivo ? 'Sim' : '—';
                                $restricaoAlimentar = setor_descricao($inscrito['restricao_alimentar'] ?? null, $inscrito['descricao_alimentar'] ?? null);
                                $alergiasTexto = setor_descricao($inscrito['alergia'] ?? null, $inscrito['descricao_alergia'] ?? null);
                                $contato = trim((string) ($inscrito['nome_contato_emergencia'] ?? ''));
                                $telefone = trim((string) ($inscrito['contato_emergencia'] ?? ''));
                                $contatoEmergencia = trim($contato . ($contato !== '' && $telefone !== '' ? ' - ' : '') . $telefone) ?: '—';
                                $textoBusca = mb_strtolower(
                                    $nomeInscrito . ' ' . $nascimentoIdade . ' ' . ($medicamentoAtivo ? 'sim medicamento controlado' : '') . ' ' . $restricaoAlimentar . ' ' . $alergiasTexto . ' ' . $contatoEmergencia,
                                    'UTF-8'
                                );
                            ?>
                            <tr data-busca="<?php echo htmlspecialchars($textoBusca, ENT_QUOTES, 'UTF-8'); ?>">
                                <td><?php echo escape_html($nomeInscrito); ?></td>
                                <td class="col-idade"><?php echo escape_html($nascimentoIdade); ?></td>
                                <td><?php echo escape_html($medicamentoTexto); ?></td>
                                <td><?php echo escape_html($restricaoAlimentar); ?></td>
                                <td><?php echo escape_html($alergiasTexto); ?></td>
                                <td><?php echo escape_html($contatoEmergencia); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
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

    function filtrarEnfermagem() {
        const input = document.getElementById("filtroEnfermagem");
        if (!input) return;
        const termo = input.value.toLowerCase();
        const linhas = document.querySelectorAll("#tabelaEnfermagem tbody tr");

        linhas.forEach(linha => {
            const dados = linha.getAttribute("data-busca");
            if (dados !== null) {
                linha.style.display = dados.includes(termo) ? "" : "none";
            }
        });
    }
</script>

</body>
</html>
<?php $conn->close(); ?>