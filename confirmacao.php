<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
require_login($conn);

function confirmacao_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (!user_can_access_page($conn, 'formulario')) {
    audit_event(
        $conn,
        'seguranca',
        (int) $_SESSION['usuario_id'],
        (string) $_SESSION['usuario_nome'],
        'Acesso negado à confirmação de inscrição',
        'Perfil sem permissão tentou acessar a confirmação.',
        'falha'
    );
    http_response_code(403);
    exit('Acesso não autorizado.');
}

$confirmation = $_SESSION['inscricao_confirmacao'] ?? null;
if (
    !is_array($confirmation)
    || (int) ($confirmation['id'] ?? 0) < 1
    || !is_string($confirmation['codigo_mala'] ?? null)
    || !is_string($confirmation['pagamento_token'] ?? null)
) {
    header('Location: formulario.php');
    exit();
}

$csrfToken = csrf_token();
$inscricaoId = (int) $confirmation['id'];
$codigoMala = $confirmation['codigo_mala'];
$paymentToken = $confirmation['pagamento_token'];
$nomeUsuario = (string) ($_SESSION['usuario_nome'] ?? 'Usuário');
$perfilUsuario = (string) ($_SESSION['usuario_perfil'] ?? '');
$isSuperAdmin = $perfilUsuario === 'SuperAdmin';
$otherSidebarItems = [
    ['href' => 'formulario.php', 'icon' => '📝', 'label' => 'Nova Inscrição', 'visible' => true],
    ['href' => 'dashboard.php', 'icon' => '📊', 'label' => 'Painel Geral', 'visible' => true],
    ['href' => 'comunicacao.php', 'icon' => '💬', 'label' => 'Comunicação', 'visible' => true],
    ['href' => 'buscar_mala.php', 'icon' => '🧳', 'label' => 'Malas', 'visible' => true],
    ['href' => 'enfermagem.php', 'icon' => '🩺', 'label' => 'Enfermagem', 'visible' => user_can_access_page($conn, 'enfermagem')],
    ['href' => 'cozinha.php', 'icon' => '🍽️', 'label' => 'Cozinha', 'visible' => user_can_access_page($conn, 'cozinha')],
    ['href' => 'admin_usuarios.php', 'icon' => '👥', 'label' => 'Usuários', 'visible' => $isSuperAdmin],
    ['href' => 'logs_auditoria.php', 'icon' => '🛡️', 'label' => 'Auditoria', 'visible' => $isSuperAdmin],
    ['href' => 'backups.php', 'icon' => '💾', 'label' => 'Backups', 'visible' => $isSuperAdmin]
];
$otherSidebarItems = array_values(array_filter($otherSidebarItems, static fn(array $item): bool => $item['visible']));
usort($otherSidebarItems, static fn(array $a, array $b): int => strcoll($a['label'], $b['label']));
$sidebarItems = array_merge(
    [['href' => 'home.php', 'icon' => '🏠', 'label' => 'Início', 'active' => false]],
    array_map(static fn(array $item): array => $item + ['active' => false], $otherSidebarItems)
);
$logoCandidates = ['assets/img/acampamento_img.png', 'acampamento_img.png'];
$logoPath = $logoCandidates[0];
foreach ($logoCandidates as $candidate) {
    if (is_file(__DIR__ . DIRECTORY_SEPARATOR . $candidate)) {
        $logoPath = $candidate;
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Inscrição confirmada - Acampamento</title>
    <link rel="stylesheet" href="site-theme.css">
</head>
<body>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Navegação lateral do sistema">
        <div>
            <div class="sidebar-top">
                <div class="sidebar-logo-box"><img src="<?php echo confirmacao_escape($logoPath); ?>" alt="Logotipo do acampamento"></div>
                <div class="sidebar-brand-title">No Limite com Cristo</div>
                <div class="sidebar-brand-sub">Plataforma interna</div>
            </div>
            <nav class="sidebar-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a href="<?php echo confirmacao_escape($item['href']); ?>" class="sidebar-link<?php echo $item['active'] ? ' active' : ''; ?>">
                        <span class="nav-icon" aria-hidden="true"><?php echo confirmacao_escape($item['icon']); ?></span>
                        <span><?php echo confirmacao_escape($item['label']); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>
        <div class="sidebar-footer">
            <div class="user-badge">
                <div class="user-badge-name"><?php echo confirmacao_escape($nomeUsuario); ?></div>
                <div class="user-badge-role"><?php echo confirmacao_escape($perfilUsuario); ?></div>
            </div>
            <a href="logout.php" class="logout-link"><span aria-hidden="true">↪</span> Sair</a>
        </div>
    </aside>
    <main class="main-content">
        <div class="container">
            <div class="mobile-topbar">
                <div class="mobile-brand"><img src="<?php echo confirmacao_escape($logoPath); ?>" alt=""><span>No Limite com Cristo</span></div>
                <button type="button" class="menu-toggle" id="menuToggle" aria-controls="sidebar" aria-expanded="false">☰ Menu</button>
            </div>
            <header class="page-header">
                <h1>Inscrição registrada com sucesso</h1>
                <p>Os dados foram salvos. A preparação do pagamento Pix acontece em segundo plano.</p>
            </header>
            <section class="section-card confirmation-card">
                <h2>Código de rastreio da bagagem</h2>
                <p class="confirmation-code"><?php echo confirmacao_escape($codigoMala); ?></p>
                <p id="payment-status" class="field-status" role="status" aria-live="polite">Preparando os dados do Pix...</p>
                <div id="payment-details" hidden>
                    <a id="invoice-link" class="btn-primary" href="#" target="_blank" rel="noopener noreferrer" hidden>Abrir pagamento</a>
                    <div id="pix-qr-container" hidden>
                        <p>QR Code Pix:</p>
                        <img id="pix-qr" alt="QR Code para pagamento Pix">
                    </div>
                    <div id="pix-payload-container" hidden>
                        <label for="pix-payload">Pix copia e cola</label>
                        <textarea id="pix-payload" readonly rows="4"></textarea>
                        <button type="button" class="btn-secondary" id="copy-pix">Copiar código Pix</button>
                    </div>
                </div>
                <button type="button" class="btn-secondary" id="retry-payment" hidden>Tentar preparar o Pix novamente</button>
                <p><a href="formulario.php">Fazer outra inscrição</a></p>
            </section>
            <footer class="system-footer">Acampamento "No Limite com Cristo" • Plataforma interna de gestão</footer>
        </div>
    </main>
</div>
<script>
const sidebar = document.getElementById('sidebar');
const sidebarBackdrop = document.getElementById('sidebarBackdrop');
const menuToggle = document.getElementById('menuToggle');
function setSidebarOpen(open) {
    sidebar.classList.toggle('open', open);
    sidebarBackdrop.classList.toggle('open', open);
    menuToggle.setAttribute('aria-expanded', String(open));
}
menuToggle.addEventListener('click', () => setSidebarOpen(!sidebar.classList.contains('open')));
sidebarBackdrop.addEventListener('click', () => setSidebarOpen(false));
document.addEventListener('keydown', event => {
    if (event.key === 'Escape' && sidebar.classList.contains('open')) setSidebarOpen(false);
});

const paymentStatus = document.getElementById('payment-status');
const retryButton = document.getElementById('retry-payment');
const paymentDetails = document.getElementById('payment-details');
let paymentInProgress = false;
async function preparePayment() {
    if (paymentInProgress) return;
    paymentInProgress = true;
    retryButton.hidden = true;
    paymentStatus.textContent = 'Preparando os dados do Pix...';
    const body = new URLSearchParams({
        csrf_token: <?php echo json_encode($csrfToken); ?>,
        inscricao_id: <?php echo json_encode((string) $inscricaoId); ?>,
        pagamento_token: <?php echo json_encode($paymentToken); ?>
    });
    try {
        const response = await fetch('processa_pagamento.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.mensagem || 'Pagamento temporariamente indisponível.');
        paymentStatus.textContent = result.mensagem;
        paymentDetails.hidden = false;
        if (result.invoiceUrl && /^https:\/\//i.test(result.invoiceUrl)) {
            const invoiceLink = document.getElementById('invoice-link');
            invoiceLink.href = result.invoiceUrl;
            invoiceLink.hidden = false;
        }
        if (result.encodedImage) {
            const qrContainer = document.getElementById('pix-qr-container');
            document.getElementById('pix-qr').src = 'data:image/png;base64,' + result.encodedImage;
            qrContainer.hidden = false;
        }
        if (result.payload) {
            const payloadContainer = document.getElementById('pix-payload-container');
            document.getElementById('pix-payload').value = result.payload;
            payloadContainer.hidden = false;
        }
    } catch (error) {
        paymentStatus.textContent = error.message || 'O pagamento não ficou disponível. A inscrição continua confirmada.';
        retryButton.hidden = false;
    } finally {
        paymentInProgress = false;
    }
}
retryButton.addEventListener('click', preparePayment);
document.getElementById('copy-pix').addEventListener('click', async () => {
    const payload = document.getElementById('pix-payload').value;
    try {
        await navigator.clipboard.writeText(payload);
        paymentStatus.textContent = 'Código Pix copiado.';
    } catch (error) {
        document.getElementById('pix-payload').select();
        paymentStatus.textContent = 'Selecione e copie o código Pix.';
    }
});
preparePayment();
</script>
</body>
</html>
