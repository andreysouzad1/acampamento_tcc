<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
initialize_auth($conn);

if (!empty($_SESSION['logado'])) {
    header('Location: ' . default_user_page($conn, (int) $_SESSION['usuario_id'], (string) $_SESSION['usuario_perfil']));
    exit();
}

$erro = '';
$identificador = '';
$mensagemErro = 'Usuário ou senha inválidos. Verifique seus dados ou contate o administrador.';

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfInvalid = !csrf_is_valid();
    $identificador = strtolower((string) ($_POST['usuario'] ?? ''));
    $senha = (string) ($_POST['senha'] ?? '');
    $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'desconhecido'), 0, 45);

    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS tentativas FROM logs_auditoria
         WHERE tipo = 'login' AND status = 'falha' AND ip = ? AND criado_em >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 15 MINUTE)"
    );
    $stmt->bind_param('s', $ip);
    $stmt->execute();
    $rateLimited = (int) $stmt->get_result()->fetch_assoc()['tentativas'] >= 20;
    $stmt->close();

    $identificadorValido = strlen($identificador) >= 4
        && strlen($identificador) <= 254
        && !preg_match('/\s/', $identificador)
        && (filter_var($identificador, FILTER_VALIDATE_EMAIL)
            || preg_match('/^[a-z0-9._]+$/', $identificador));

    $user = null;
    if (!$csrfInvalid && !$rateLimited && $identificadorValido && $senha !== '') {
        $stmt = $conn->prepare(
            "SELECT id, usuario, senha, nome_completo, perfil, status, exige_troca_senha
             FROM usuarios WHERE usuario = ? OR email = ? LIMIT 1"
        );
        $stmt->bind_param('ss', $identificador, $identificador);
        $stmt->execute();
        $matches = $stmt->get_result();
        if ($matches->num_rows === 1) {
            $user = $matches->fetch_assoc();
        }
        $stmt->close();
    }

    $dummyHash = '$2y$10$Z7CatssNJ/qzoM5DxZu6judPatQiZW27d.kJu1X.8DhtqmPv4raJC';
    $passwordValid = password_verify($senha, $user['senha'] ?? $dummyHash);
    
    if (!$csrfInvalid && !$rateLimited && $user && $user['status'] === 'Ativo' && $passwordValid) {
        session_regenerate_id(true);
        $_SESSION['logado'] = true;
        $_SESSION['usuario_id'] = (int) $user['id'];
        $_SESSION['usuario_nome'] = $user['nome_completo'];
        $_SESSION['usuario_perfil'] = $user['perfil'];
        $_SESSION['ultima_atividade'] = time();

        $stmt = $conn->prepare('UPDATE usuarios SET ultimo_acesso = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->bind_param('i', $_SESSION['usuario_id']);
        $stmt->execute();
        $stmt->close();
        
        audit_event($conn, 'login', (int) $user['id'], $user['usuario'], 'Início de sessão', 'Autenticação realizada.', 'sucesso');
        $destino = (int) $user['exige_troca_senha'] === 1
            ? 'trocar_senha.php'
            : default_user_page($conn, (int) $user['id'], (string) $user['perfil']);
        header('Location: ' . $destino);
        exit();
    }

    audit_event(
        $conn,
        'login',
        $user ? (int) $user['id'] : null,
        $identificador !== '' ? substr($identificador, 0, 254) : '(vazio)',
        $csrfInvalid ? 'Solicitação de login inválida' : 'Tentativa de início de sessão',
        $csrfInvalid ? 'Token CSRF ausente ou expirado.' : 'Tentativa de autenticação.',
        'falha'
    );
    $erro = $mensagemErro;
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>Acesso corporativo - Acampamento "No Limite com Cristo"</title>
    <style>
        :root {
            color-scheme: dark;
            --bg-page: #050608;
            --bg-card: #0c0e12;
            --bg-input: #07080b;
            --border-subtle: #1e222b;
            --border-input: #272c38;
            --accent-red: #c81414;
            --accent-red-hover: #df1919;
            --text-primary: #f3f4f6;
            --text-secondary: #cbd5e1;
            --text-muted: #8b93a1;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            color: var(--text-secondary);
            background: var(--bg-page);
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        body {
            min-height: 100vh;
            margin: 0;
            display: grid;
            place-items: center;
            padding: 32px 18px;
            background: var(--bg-page);
            color: var(--text-secondary);
        }
        .shell {
            width: min(100%, 410px);
        }
        .brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            gap: 12px;
            margin-bottom: 12px;
        }
        .brand-logo-wrap {
            width: 100%;
            max-width: 220px;
            padding: 6px;
            border-radius: 8px;
            background: #000000;
            border: 1px solid var(--border-subtle);
        }
        .brand-logo {
            display: block;
            width: 100%;
            max-height: 150px;
            object-fit: contain;
        }
        .brand-subtitle {
            width: 100%;
            text-align: center;
            color: var(--text-muted);
            font-size: 11px;
            font-weight: 600;
            line-height: 1.4;
            letter-spacing: 0.12em;
            text-transform: uppercase;
        }
        .card {
            background: var(--bg-card);
            padding: 28px;
            border-radius: 8px;
            border: 1px solid var(--border-subtle);
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.55);
        }
        h1 {
            margin: 0 0 20px 0;
            color: var(--text-primary);
            font-size: 20px;
            font-weight: 600;
            letter-spacing: -0.01em;
        }
        .field {
            margin-bottom: 16px;
        }
        label {
            display: block;
            margin-bottom: 6px;
            color: var(--text-secondary);
            font-size: 13px;
            font-weight: 500;
        }
        input {
            width: 100%;
            height: 40px;
            padding: 0 12px;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            background: var(--bg-input);
            color: var(--text-primary);
            font: inherit;
            font-size: 13.5px;
            outline: none;
            transition: border-color .15s, box-shadow .15s;
        }
        input::placeholder {
            color: #5c6472;
        }
        input:focus {
            border-color: var(--accent-red);
            box-shadow: 0 0 0 2px rgba(200, 20, 20, 0.22);
        }
        .password-wrap {
            position: relative;
        }
        .password-wrap input {
            padding-right: 72px;
        }
        .toggle-password {
            position: absolute;
            top: 50%;
            right: 8px;
            transform: translateY(-50%);
            border: 0;
            padding: 4px 8px;
            border-radius: 4px;
            background: transparent;
            color: var(--text-muted);
            font: inherit;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            transition: color .15s, background .15s;
        }
        .toggle-password:hover {
            color: var(--text-primary);
            background: rgba(255, 255, 255, 0.05);
        }
        .error {
            margin-bottom: 18px;
            padding: 11px 14px;
            border-radius: 6px;
            border: 1px solid rgba(223, 25, 25, 0.45);
            background: rgba(153, 27, 27, 0.22);
            color: #fecaca;
            font-size: 13px;
            font-weight: 500;
            text-align: center;
        }
        .submit {
            width: 100%;
            height: 40px;
            margin-top: 6px;
            border: 0;
            border-radius: 6px;
            background: var(--accent-red);
            color: #ffffff;
            font: inherit;
            font-weight: 600;
            font-size: 13.5px;
            cursor: pointer;
            transition: background-color .15s;
        }
        .submit:hover {
            background: var(--accent-red-hover);
        }
        .reset-link {
            margin: 16px 0 0;
            text-align: center;
            font-size: 12.5px;
        }
        .reset-link a {
            color: var(--text-secondary);
            text-decoration: none;
            transition: color .15s;
        }
        .reset-link a:hover {
            color: var(--text-primary);
            text-decoration: underline;
        }
        .notice {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px solid var(--border-subtle);
            color: var(--text-muted);
            font-size: 11.5px;
            line-height: 1.45;
        }
        .notice-dot {
            color: var(--accent-red);
            line-height: 1.3;
        }
        .notice strong {
            color: var(--text-secondary);
        }
        @media (max-width: 480px) {
            body { padding: 20px 14px; }
            .brand-logo-wrap { max-width: 190px; }
            .brand-logo { max-height: 130px; }
            .card { padding: 20px; }
            h1 { font-size: 19px; }
        }
    </style>
    <link rel="stylesheet" href="site-theme.css">
</head>
<body>
<main class="shell">
    <div class="brand" aria-label='Acampamento "No Limite com Cristo", acesso interno'>
        <div class="brand-logo-wrap">
            <img class="brand-logo" src="<?php echo escape_html($logoPath); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
        </div>
        <div class="brand-subtitle">Plataforma interna</div>
    </div>
    <section class="card" aria-labelledby="login-title">
        <h1 id="login-title">Entre na sua conta</h1>
        <?php if ($erro !== ''): ?>
            <div class="error" role="alert"><?php echo escape_html($erro); ?></div>
        <?php endif; ?>
        <form method="post" action="login.php" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
            <div class="field">
                <label for="usuario">Usuário ou e-mail corporativo</label>
                <input type="text" id="usuario" name="usuario" required minlength="4" maxlength="254"
                       value="<?php echo escape_html($identificador); ?>" placeholder="seu.usuario ou email@exemplo.com"
                       autocomplete="off" autocapitalize="none" spellcheck="false" inputmode="email">
            </div>
            <div class="field">
                <label for="senha">Senha</label>
                <div class="password-wrap">
                    <input type="password" id="senha" name="senha" required autocomplete="off" placeholder="Digite sua senha">
                    <button class="toggle-password" type="button" aria-controls="senha" aria-pressed="false">Mostrar</button>
                </div>
            </div>
            <button class="submit" type="submit">Entrar</button>
        </form>
        <p class="reset-link">
            <a href="redefinir_senha.php">Esqueci minha senha</a>
        </p>
        <div class="notice"><span class="notice-dot" aria-hidden="true">●</span><span><strong>Privacidade e segurança.</strong> Acesso restrito e monitorado conforme as diretrizes do sistema.</span></div>
    </section>
</main>
<script>
    const userField = document.getElementById('usuario');
    userField.addEventListener('input', () => {
        const start = userField.selectionStart;
        const end = userField.selectionEnd;
        userField.value = userField.value.toLowerCase().replace(/\s/g, '');
        userField.setSelectionRange(start, end);
    });
    document.querySelector('.toggle-password').addEventListener('click', event => {
        const button = event.currentTarget;
        const password = document.getElementById('senha');
        const visible = password.type === 'password';
        password.type = visible ? 'text' : 'password';
        button.textContent = visible ? 'Ocultar' : 'Mostrar';
        button.setAttribute('aria-pressed', visible ? 'true' : 'false');
    });
</script>
</body>
</html>
<?php $conn->close(); ?>