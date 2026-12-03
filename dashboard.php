<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/inscricao_schema.php';
initialize_auth($conn);
require_login($conn);
ensure_inscricao_medicamento_column($conn);

function h(?string $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function t(?string $value): string
{
    return trim((string) ($value ?? ''));
}

function mascarar_cpf(?string $cpf): string
{
    $limpo = t((string) ($cpf ?? ''));
    if ($limpo === '') {
        return '-';
    }

    $digitos = preg_replace('/\D+/', '', $limpo);
    if (strlen($digitos) === 11) {
        $p2 = substr($digitos, 3, 3);
        $p3 = substr($digitos, 6, 3);
        return '***.'.$p2.'.'.$p3.'-**';
    }

    return '***.XXX.XXX-**';
}

function formatar_cpf_completo(?string $cpf): string
{
    $limpo = t((string) ($cpf ?? ''));
    if ($limpo === '') {
        return '-';
    }

    $digitos = preg_replace('/\D+/', '', $limpo);
    if (strlen($digitos) === 11) {
        return substr($digitos, 0, 3) . '.'
             . substr($digitos, 3, 3) . '.'
             . substr($digitos, 6, 3) . '-'
             . substr($digitos, 9, 2);
    }

    return $limpo;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'revelar_cpf') {
    header('Content-Type: application/json; charset=UTF-8');
    verify_csrf();

    $idInscricao = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    if (!$idInscricao) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'mensagem' => 'ID inválido.']);
        exit();
    }

    $stmt = $conn->prepare('SELECT id, nome, cpf FROM inscricoes WHERE id = ?');
    $stmt->bind_param('i', $idInscricao);
    $stmt->execute();
    $registro = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$registro) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'mensagem' => 'Inscrição não encontrada.']);
        exit();
    }

    $cpfFormatado = formatar_cpf_completo((string) ($registro['cpf'] ?? ''));

    audit_event(
        $conn,
        'seguranca',
        (int) $_SESSION['usuario_id'],
        (string) $_SESSION['usuario_nome'],
        'Visualização de CPF completo',
        'CPF completo revelado no painel para inscrição ID ' . $idInscricao . ' (' . ($registro['nome'] ?? '') . ').',
        'sucesso'
    );

    echo json_encode([
        'ok' => true,
        'id' => $idInscricao,
        'cpf' => $cpfFormatado,
    ]);
    if (isset($conn)) {
        $conn->close();
    }
    exit();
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

// Pagamentos Pendentes
$sql_pendentes = "SELECT COUNT(*) as total FROM inscricoes WHERE status_pagamento = 'Pendente'";
$total_pendentes = (int) ($conn->query($sql_pendentes)->fetch_assoc()['total'] ?? 0);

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

// Exportação sincronizada em PDF (mesmo padrão das demais telas)
if (isset($_GET['exportar']) && $_GET['exportar'] === 'pdf') {
    $termoBusca = mb_strtolower(t((string) ($_GET['q'] ?? '')), 'UTF-8');

    $rowsPdf = [];
    if ($result && $total_inscritos > 0) {
        $result->data_seek(0);
        while ($r = $result->fetch_assoc()) {
            $nomeR = (string) ($r['nome'] ?? '');
            $cpfMascR = mascarar_cpf((string) ($r['cpf'] ?? ''));
            $malaR = (string) ($r['codigo_mala'] ?? '');

            if ($termoBusca !== '') {
                $matchNome = mb_strpos(mb_strtolower($nomeR, 'UTF-8'), $termoBusca, 0, 'UTF-8') !== false;
                $matchCpf = mb_strpos(mb_strtolower($cpfMascR, 'UTF-8'), $termoBusca, 0, 'UTF-8') !== false;
                $matchMala = mb_strpos(mb_strtolower($malaR, 'UTF-8'), $termoBusca, 0, 'UTF-8') !== false;
                if (!$matchNome && !$matchCpf && !$matchMala) {
                    continue;
                }
            }
            $rowsPdf[] = $r;
        }
    }

    if (function_exists('audit_event')) {
        audit_event(
            $conn,
            'contingencia',
            (int) $_SESSION['usuario_id'],
            (string) $_SESSION['usuario_nome'],
            'Exportação PDF do Painel Geral',
            'Relatório sincronizado exportado (' . count($rowsPdf) . ' registro(s))' . ($termoBusca !== '' ? ' com filtro "' . $termoBusca . '".' : '.'),
            'sucesso'
        );
    }
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Painel Geral - Acampamento "No Limite com Cristo"</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 12mm;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            color: #111827;
            background: #ffffff;
            font-size: 11px;
        }
        .pdf-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 10px 14px;
            background: #f3f4f6;
            border-bottom: 1px solid #d1d5db;
            margin-bottom: 14px;
        }
        .pdf-btn {
            padding: 7px 14px;
            border-radius: 5px;
            border: 1px solid #111827;
            background: #111827;
            color: #ffffff;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
            text-decoration: none;
        }
        .pdf-btn-sec {
            background: #ffffff;
            color: #111827;
        }
        .pdf-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            border-bottom: 2px solid #111827;
            padding-bottom: 8px;
            margin-bottom: 12px;
        }
        .pdf-header h1 {
            margin: 0 0 4px 0;
            font-size: 16px;
        }
        .pdf-meta {
            text-align: right;
            font-size: 10.5px;
            color: #374151;
        }
        .resumo-grid {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 8px;
            margin-bottom: 12px;
        }
        .resumo-box {
            border: 1px solid #d1d5db;
            border-radius: 4px;
            padding: 7px 9px;
            background: #f9fafb;
        }
        .resumo-box span {
            display: block;
            font-size: 9.5px;
            text-transform: uppercase;
            color: #4b5563;
            font-weight: 700;
        }
        .resumo-box strong {
            font-size: 14px;
            color: #111827;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #d1d5db;
            padding: 5px 6px;
            text-align: left;
            vertical-align: top;
        }
        th {
            background: #f3f4f6;
            font-size: 9.5px;
            text-transform: uppercase;
        }
        .alerta {
            color: #991b1b;
            font-weight: 700;
        }
        .pendente {
            color: #92400e;
            font-weight: 700;
        }
        .pago {
            color: #166534;
            font-weight: 700;
        }
        @media print {
            .pdf-toolbar { display: none; }
        }
    </style>
</head>
<body>
    <div class="pdf-toolbar">
        <div>
            <strong>Painel Geral — Relatório Sincronizado</strong>
            <?php if ($termoBusca !== ''): ?>
                <span>• Filtro: "<?php echo h($termoBusca); ?>"</span>
            <?php endif; ?>
        </div>
        <div style="display:flex;gap:8px;">
            <button type="button" class="pdf-btn" onclick="window.print()">Salvar / Imprimir PDF</button>
            <a href="dashboard.php<?php echo $termoBusca !== '' ? '?q=' . urlencode($termoBusca) : ''; ?>" class="pdf-btn pdf-btn-sec">Voltar</a>
        </div>
    </div>

    <div class="pdf-header">
        <div>
            <h1>Painel Geral de Gestão — Acampamento "No Limite com Cristo"</h1>
            <div>Base sincronizada de inscrições, métricas e alertas operacionais</div>
        </div>
        <div class="pdf-meta">
            <div><strong>Gerado em:</strong> <?php echo h(date('d/m/Y H:i')); ?></div>
            <div><strong>Responsável:</strong> <?php echo h((string) ($_SESSION['usuario_nome'] ?? 'Usuário')); ?></div>
            <div><strong>Registros:</strong> <?php echo count($rowsPdf); ?> de <?php echo $total_inscritos; ?></div>
        </div>
    </div>

    <div class="resumo-grid">
        <div class="resumo-box"><span>Total Inscritos</span><strong><?php echo $total_inscritos; ?></strong></div>
        <div class="resumo-box"><span>Pagamentos Pendentes</span><strong><?php echo $total_pendentes; ?></strong></div>
        <div class="resumo-box"><span>Uso de Medicamento</span><strong><?php echo $total_med; ?></strong></div>
        <div class="resumo-box"><span>Alergias Registradas</span><strong><?php echo $total_alergias; ?></strong></div>
        <div class="resumo-box"><span>Restrições Alimentares</span><strong><?php echo $total_restricoes; ?></strong></div>
    </div>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Nome</th>
                <th>CPF (Masc.)</th>
                <th>Gênero</th>
                <th>Mala</th>
                <th>Camisa</th>
                <th>Restrição</th>
                <th>Alergia</th>
                <th>Med.</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($rowsPdf)): ?>
                <?php foreach ($rowsPdf as $r): ?>
                    <?php
                        $medR = (($r['medicamento_controlado'] ?? '') !== '') ? (string) $r['medicamento_controlado'] : 'Não';
                        if ($medR === 'Sim' && trim((string) ($r['descricao_medicamento'] ?? '')) !== '') {
                            $medR .= ': ' . (string) $r['descricao_medicamento'];
                        }
                        $restR = (($r['restricao_alimentar'] ?? '') === 'Sim')
                            ? 'Sim: ' . (string) ($r['descricao_alimentar'] ?? '')
                            : 'Não';
                        $alerR = (($r['alergia'] ?? '') === 'Sim')
                            ? 'Sim: ' . (string) ($r['descricao_alergia'] ?? '')
                            : 'Não';
                        $stR = (($r['status_pagamento'] ?? '') === 'Pendente') ? 'Pendente' : 'Pago';
                    ?>
                    <tr>
                        <td><?php echo (int) ($r['id'] ?? 0); ?></td>
                        <td><strong><?php echo h((string) ($r['nome'] ?? '')); ?></strong></td>
                        <td><?php echo h(mascarar_cpf((string) ($r['cpf'] ?? ''))); ?></td>
                        <td><?php echo h((string) ($r['genero'] ?? '')); ?></td>
                        <td><?php echo h((string) ($r['codigo_mala'] ?? '')); ?></td>
                        <td><?php echo h((string) ($r['tamanho_camiseta'] ?? '-')); ?></td>
                        <td class="<?php echo ($r['restricao_alimentar'] ?? '') === 'Sim' ? 'alerta' : ''; ?>"><?php echo h($restR); ?></td>
                        <td class="<?php echo ($r['alergia'] ?? '') === 'Sim' ? 'alerta' : ''; ?>"><?php echo h($alerR); ?></td>
                        <td><?php echo h($medR); ?></td>
                        <td class="<?php echo $stR === 'Pendente' ? 'pendente' : 'pago'; ?>"><?php echo h($stR); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="10" style="text-align:center;padding:16px;">Nenhum registro encontrado para exportação.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>

    <script>
        window.addEventListener('load', () => {
            setTimeout(() => window.print(), 200);
        });
    </script>
</body>
</html>
    <?php
    if (isset($conn)) {
        $conn->close();
    }
    exit();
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
], array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'dashboard.php'], $otherSidebarItems));

$buscaInicial = t((string) ($_GET['q'] ?? ''));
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
            width: 230px;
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
            padding: 16px 14px;
            border-bottom: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 8px;
        }
        .sidebar-logo-box {
            width: 100%;
            max-width: 140px;
            padding: 6px;
            border-radius: 8px;
            background: #000000;
            border: 1px solid var(--border-subtle);
        }
        .sidebar-logo-box img {
            display: block;
            width: 100%;
            max-height: 86px;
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
            padding: 12px 10px;
            display: flex;
            flex-direction: column;
            gap: 4px;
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
            padding: 12px 10px;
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
            padding: 22px 20px;
        }
        .container {
            width: 100%;
            max-width: 1580px;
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
            padding: 22px 24px;
            margin-bottom: 20px;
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
        .header-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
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
        .btn-pdf-sync {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 14px;
            border-radius: 6px;
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border: 1px solid #e2e8f0;
            color: #090b0f;
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
            transition: background-color 0.15s, border-color 0.15s;
        }
        .btn-pdf-sync:hover {
            background: #ffffff;
        }

        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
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
            font-size: 28px;
            font-weight: 700;
            color: var(--text-primary);
        }
        .metric-sub {
            font-size: 11.5px;
            color: var(--text-muted);
            margin-top: 6px;
        }

        .quick-filters {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 16px;
            flex-wrap: wrap;
        }
        .btn-quick {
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
        .btn-quick:hover {
            background-color: var(--bg-card-hover);
            color: var(--text-primary);
            border-color: var(--silver-highlight);
        }
        .btn-quick.is-active {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border-color: #e2e8f0;
            color: #090b0f;
            font-weight: 700;
        }

        .dynamic-panel {
            display: none;
            background: var(--bg-card);
            padding: 20px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            margin-bottom: 20px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        .panel-section {
            display: none;
        }
        .panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            margin-bottom: 16px;
            padding-bottom: 10px;
            border-bottom: 1px solid var(--border-subtle);
        }
        .panel-header h3 {
            margin: 0;
            font-size: 14px;
            color: var(--text-primary);
            font-weight: 700;
        }
        .panel-header span {
            font-weight: 500;
            font-size: 12px;
            color: var(--text-muted);
        }
        .btn-hide {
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
        .btn-hide:hover {
            background-color: var(--bg-card-hover);
            color: var(--text-primary);
        }

        .progress-bar-container {
            display: flex;
            height: 16px;
            border-radius: 8px;
            overflow: hidden;
            background: var(--bg-input);
            border: 1px solid var(--border-subtle);
            gap: 2px;
            margin-bottom: 10px;
        }
        .progress-fem {
            background: #ec4899;
            height: 100%;
        }
        .progress-masc {
            background: #1d4ed8;
            height: 100%;
        }
        .gender-legend {
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 13px;
            font-weight: 600;
        }
        .legend-item span {
            display: inline-block;
            width: 10px;
            height: 10px;
            border-radius: 50%;
            margin-right: 6px;
        }

        .shirt-grid {
            display: grid;
            grid-template-columns: repeat(7, minmax(0, 1fr));
            gap: 10px;
            text-align: center;
        }
        .shirt-box {
            background: var(--bg-sidebar);
            border: 1px solid var(--border-subtle);
            padding: 10px 8px;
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
            font-size: 17px;
            color: var(--text-primary);
        }

        .neighborhood-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .neighborhood-row {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }
        .neighborhood-info {
            display: flex;
            justify-content: space-between;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
        }
        .neighborhood-bar-bg {
            background: var(--bg-input);
            border: 1px solid var(--border-subtle);
            border-radius: 6px;
            height: 10px;
            width: 100%;
            overflow: hidden;
        }
        .neighborhood-bar-fill {
            background: linear-gradient(90deg, var(--accent-red) 0%, var(--silver-highlight) 100%);
            height: 100%;
            border-radius: 6px;
        }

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
            font-size: 12.5px;
        }
        th {
            background: var(--bg-sidebar);
            color: var(--text-muted);
            padding: 10px 8px;
            font-weight: 700;
            font-size: 10.5px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            border-bottom: 1px solid var(--border-subtle);
            white-space: nowrap;
        }
        td {
            padding: 9px 8px;
            border-bottom: 1px solid var(--border-subtle);
            color: var(--text-secondary);
            vertical-align: middle;
        }
        .col-nowrap {
            white-space: nowrap;
        }
        .col-nome {
            min-width: 140px;
            max-width: 190px;
            white-space: normal;
            line-height: 1.25;
        }
        .col-desc {
            max-width: 150px;
            white-space: normal;
            line-height: 1.25;
        }
        tbody tr:last-child td {
            border-bottom: 0;
        }
        tbody tr:hover {
            background-color: var(--bg-card-hover);
        }

        .cpf-cell {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
        }
        .cpf-valor {
            font-family: monospace;
            font-size: 12px;
            color: var(--text-secondary);
        }
        .btn-revelar-cpf {
            padding: 2px 6px;
            border-radius: 4px;
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            color: var(--silver-highlight);
            font-family: inherit;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
        }
        .btn-revelar-cpf:hover:not(:disabled) {
            background: var(--bg-card-hover);
            border-color: var(--silver-highlight);
            color: #ffffff;
        }
        .btn-revelar-cpf:disabled {
            opacity: 0.6;
            cursor: default;
        }

        .badge {
            display: inline-block;
            padding: 3px 7px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 700;
            line-height: 1.25;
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
        .badge-alert {
            background: rgba(153, 27, 27, 0.25);
            border: 1px solid rgba(223, 25, 25, 0.45);
            color: #fecaca;
        }
        .badge-normal {
            background: var(--bg-elevated);
            border: 1px solid var(--border-subtle);
            color: var(--text-muted);
        }
        .codigo-badge {
            font-family: monospace;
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
            gap: 4px;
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
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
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
            background: rgba(153, 27, 27, 0.24);
            color: #fecaca;
            border: 1px solid rgba(223, 25, 25, 0.45);
        }
        .btn-excluir:hover {
            background: rgba(185, 28, 28, 0.42);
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

        @media (max-width: 640px) {
            .shirt-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr));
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
                    <h1>Painel Geral de Gestão</h1>
                    <p>Acompanhe as métricas, restrições e base de dados completa das inscrições</p>
                </div>
                <div class="header-right">
                    <div class="header-counter"><?php echo (int) $total_inscritos; ?> inscrito(s)</div>
                    <a href="dashboard.php?exportar=pdf" id="btnExportarPdf" class="btn-pdf-sync">Sincronizar e Baixar PDF</a>
                </div>
            </div>

            <?php if (isset($erro_exclusao)): ?>
                <div style="background: rgba(153, 27, 27, 0.22); border: 1px solid rgba(223, 25, 25, 0.45); color: #fecaca; padding: 12px 15px; border-radius: 6px; margin-bottom: 20px; text-align: center; font-weight: 600;">
                    <?php echo h($erro_exclusao); ?>
                </div>
            <?php endif; ?>

            <div class="metrics-grid">
                <div class="metric-card">
                    <h4>Total de Inscritos</h4>
                    <div class="big-number"><?php echo (int) $total_inscritos; ?></div>
                    <span class="metric-sub">Pendentes: <strong style="color: #fcd34d;"><?php echo (int) $total_pendentes; ?></strong></span>
                </div>
                <div class="metric-card">
                    <h4>Uso de Medicamento</h4>
                    <div class="big-number" style="color: #c084fc;"><?php echo (int) $total_med; ?></div>
                    <span class="metric-sub">Participantes monitorados</span>
                </div>
                <div class="metric-card">
                    <h4>Alergias Registradas</h4>
                    <div class="big-number" style="color: #f87171;"><?php echo (int) $total_alergias; ?></div>
                    <span class="metric-sub">Requer atenção médica</span>
                </div>
                <div class="metric-card">
                    <h4>Restrições Alimentares</h4>
                    <div class="big-number" style="color: #fbbf24;"><?php echo (int) $total_restricoes; ?></div>
                    <span class="metric-sub">Avisos enviados à cozinha</span>
                </div>
            </div>

            <!-- Três botões compactos alinhados lado a lado -->
            <div class="quick-filters" aria-label="Atalhos de estatísticas">
                <button type="button" id="quick-genero" class="btn-quick" onclick="alternarSecao('secao-genero', this)">Gênero</button>
                <button type="button" id="quick-bairros" class="btn-quick" onclick="alternarSecao('secao-bairros', this)">Bairros</button>
                <button type="button" id="quick-camisas" class="btn-quick" onclick="alternarSecao('secao-camisas', this)">Camisetas</button>
            </div>

            <div id="painelDinamico" class="dynamic-panel">
                <div id="secao-genero" class="panel-section">
                    <div class="panel-header">
                        <h3>Distribuição por Gênero <span>(Compatível com Homem / Mulher)</span></h3>
                        <button type="button" class="btn-hide" onclick="ocultarPainel()">Ocultar</button>
                    </div>
                    <div class="progress-bar-container">
                        <div class="progress-fem" style="width: <?php echo $perc_fem; ?>%;" title="Mulheres: <?php echo $fem; ?> (<?php echo $perc_fem; ?>%)"></div>
                        <div class="progress-masc" style="width: <?php echo $perc_masc; ?>%;" title="Homens: <?php echo $masc; ?> (<?php echo $perc_masc; ?>%)"></div>
                    </div>
                    <div class="gender-legend">
                        <div class="legend-item" style="color: #f472b6;">
                            <span style="background: #ec4899;"></span> Mulheres: <strong><?php echo $fem; ?></strong> (<?php echo $perc_fem; ?>%)
                        </div>
                        <div class="legend-item" style="color: #93c5fd;">
                            <span style="background: #1d4ed8;"></span> Homens: <strong><?php echo $masc; ?></strong> (<?php echo $perc_masc; ?>%)
                        </div>
                    </div>
                </div>

                <div id="secao-bairros" class="panel-section">
                    <div class="panel-header">
                        <h3>Distribuição por Bairro - Estado</h3>
                        <button type="button" class="btn-hide" onclick="ocultarPainel()">Ocultar</button>
                    </div>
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
                    <div class="panel-header">
                        <h3>Controle de Tamanhos de Camisetas</h3>
                        <button type="button" class="btn-hide" onclick="ocultarPainel()">Ocultar</button>
                    </div>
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

            <div class="action-bar">
                <strong>Base de Dados Completa - Inscrições</strong>
                <div class="search-box">
                    <input type="text" id="searchInput" autocomplete="off" value="<?php echo h($buscaInicial); ?>" placeholder="Pesquisar por nome, CPF ou mala..." onkeyup="filtrarTabela()">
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
                                    $idInscricao = (int) ($row['id'] ?? 0);
                                    $cpfMascarado = mascarar_cpf((string) ($row['cpf'] ?? ''));
                                    $medVal = (($row['medicamento_controlado'] ?? '') !== '') ? (string) $row['medicamento_controlado'] : 'Não';
                                    if ($medVal === 'Sim' && trim((string) ($row['descricao_medicamento'] ?? '')) !== '') {
                                        $medVal .= ': ' . (string) $row['descricao_medicamento'];
                                    }
                                ?>
                                <tr>
                                    <td class="col-nowrap"><?php echo $idInscricao; ?></td>
                                    <td class="col-nome"><strong style="color: var(--text-primary);"><?php echo h($row['nome'] ?? ''); ?></strong></td>
                                    <td class="col-nowrap">
                                        <span class="cpf-cell">
                                            <span class="cpf-valor" id="cpf-text-<?php echo $idInscricao; ?>"><?php echo h($cpfMascarado); ?></span>
                                            <?php if ($cpfMascarado !== '-'): ?>
                                                <button
                                                    type="button"
                                                    class="btn-revelar-cpf"
                                                    id="btn-cpf-<?php echo $idInscricao; ?>"
                                                    onclick="revelarCpfAuditado(<?php echo $idInscricao; ?>, this)"
                                                    title="Revelar CPF completo (registrado em auditoria)"
                                                >
                                                    Revelar
                                                </button>
                                            <?php endif; ?>
                                        </span>
                                    </td>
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
                                            <a href="editar.php?id=<?php echo $idInscricao; ?>" class="btn-acao btn-editar">Editar</a>
                                            <form method="post" onsubmit="return confirm('Tem certeza que deseja excluir o cadastro ID <?php echo $idInscricao; ?>?');">
                                                <input type="hidden" name="csrf_token" value="<?php echo h(csrf_token()); ?>">
                                                <input type="hidden" name="acao" value="excluir">
                                                <input type="hidden" name="id" value="<?php echo $idInscricao; ?>">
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
const csrfTokenDashboard = <?php echo json_encode((string) csrf_token()); ?>;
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

async function revelarCpfAuditado(idInscricao, botao) {
    const alvo = document.getElementById('cpf-text-' + idInscricao);
    if (!alvo || !botao) return;

    const textoOriginalBotao = botao.textContent;
    botao.disabled = true;
    botao.textContent = '...';

    try {
        const formData = new URLSearchParams();
        formData.append('csrf_token', csrfTokenDashboard);
        formData.append('acao', 'revelar_cpf');
        formData.append('id', String(idInscricao));

        const resp = await fetch('dashboard.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: formData.toString()
        });

        const data = await resp.json();
        if (resp.ok && data && data.ok && data.cpf) {
            alvo.textContent = data.cpf;
            botao.textContent = 'Auditado';
        } else {
            botao.disabled = false;
            botao.textContent = textoOriginalBotao;
            alert((data && data.mensagem) ? data.mensagem : 'Não foi possível revelar o CPF.');
        }
    } catch (e) {
        botao.disabled = false;
        botao.textContent = textoOriginalBotao;
        alert('Erro de comunicação ao registrar visualização do CPF.');
    }
}

let secaoAtiva = null;

function alternarSecao(secaoId, botaoClicado) {
    const painel = document.getElementById('painelDinamico');
    const secao = document.getElementById(secaoId);
    const botoes = document.querySelectorAll('.btn-quick');

    if (secaoAtiva === secaoId) {
        ocultarPainel();
        return;
    }

    document.querySelectorAll('.panel-section').forEach(sec => sec.style.display = 'none');
    botoes.forEach(btn => btn.classList.remove('is-active'));

    if (secao) {
        secao.style.display = 'block';
    }
    if (painel) {
        painel.style.display = 'block';
    }
    if (botaoClicado) {
        botaoClicado.classList.add('is-active');
    }
    secaoAtiva = secaoId;
}

function ocultarPainel() {
    const painel = document.getElementById('painelDinamico');
    if (painel) {
        painel.style.display = 'none';
    }
    document.querySelectorAll('.panel-section').forEach(sec => sec.style.display = 'none');
    document.querySelectorAll('.btn-quick').forEach(btn => btn.classList.remove('is-active'));
    secaoAtiva = null;
}

function sincronizarLinkPdf(termo) {
    const btnPdf = document.getElementById('btnExportarPdf');
    if (!btnPdf) return;
    const base = 'dashboard.php?exportar=pdf';
    btnPdf.href = termo !== '' ? (base + '&q=' + encodeURIComponent(termo)) : base;
}

function filtrarTabela() {
    const input = document.getElementById('searchInput');
    const filter = input ? input.value.toLowerCase().trim() : '';
    sincronizarLinkPdf(filter);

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

        const match = filter === '' ||
            txtNome.includes(filter) ||
            txtCpf.includes(filter) ||
            txtMala.includes(filter);

        tr.style.display = match ? '' : 'none';
    });
}

if (document.getElementById('searchInput') && document.getElementById('searchInput').value.trim() !== '') {
    filtrarTabela();
}
</script>

</body>
</html>
<?php
if (isset($conn)) {
    $conn->close();
}
?>