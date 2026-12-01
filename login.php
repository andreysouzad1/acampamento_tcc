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
$logoPath = 'image_8d7dee.jpg';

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
            --bg-black: #000000;
            --bg-surface: #0c0d10;
            --bg-input: #050608;
            --red-bright: #ff1e1e;
            --red-core: #d60000;
            --red-deep: #8f0000;
            --silver-light: #ffffff;
            --silver-mid: #d4d7dc;
            --silver-dark: #8e959e;
            --border-metal: rgba(212, 215, 220, 0.18);
            font-family: 'Segoe UI', Arial, sans-serif;
            color: var(--silver-mid);
            background: var(--bg-black);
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
            background:
                radial-gradient(circle at 50% 12%, rgba(214, 0, 0, 0.22) 0%, rgba(143, 0, 0, 0.08) 34%, transparent 65%),
                radial-gradient(circle at 50% 100%, rgba(212, 215, 220, 0.06) 0%, transparent 50%),
                #000000;
            color: var(--silver-mid);
        }
        .shell {
            width: min(100%, 430px);
        }
        .brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 10px;
            margin-bottom: 20px;
        }
        .brand-logo-wrap {
            width: 100%;
            max-width: 250px;
            padding: 8px 12px;
            border-radius: 10px;
            background: #000000;
            border: 1px solid rgba(212, 215, 220, 0.16);
            box-shadow:
                0 12px 30px rgba(0, 0, 0, 0.9),
                0 0 24px rgba(214, 0, 0, 0.16);
        }
        .brand-logo {
            display: block;
            width: 100%;
            max-height: 165px;
            object-fit: contain;
        }
        .brand-tagline {
            display: inline-block;
            padding: 3px 12px;
            border-radius: 3px;
            background: linear-gradient(180deg, #f3f4f6 0%, #c7cbd1 55%, #9ca3af 100%);
            color: #000000;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.65);
        }
        .card {
            position: relative;
            background: linear-gradient(180deg, #111216 0%, #090a0d 100%);
            padding: 28px 30px;
            border-radius: 10px;
            border: 1px solid var(--border-metal);
            box-shadow:
                0 20px 44px rgba(0, 0, 0, 0.92),
                inset 0 1px 0 rgba(255, 255, 255, 0.12);
            overflow: hidden;
        }
        .card::before {
            content: "";
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--red-deep), var(--red-bright), var(--silver-mid), var(--red-bright), var(--red-deep));
        }
        h1 {
            margin: 0 0 20px 0;
            color: var(--silver-light);
            font-size: 21px;
            font-weight: 700;
            letter-spacing: -0.01em;
        }
        .field {
            margin-bottom: 16px;
        }
        label {
            display: block;
            margin-bottom: 6px;
            color: var(--silver-mid);
            font-size: 13px;
            font-weight: 600;
        }
        input {
            width: 100%;
            height: 40px;
            padding: 0 12px;
            border: 1px solid rgba(212, 215, 220, 0.22);
            border-radius: 6px;
            background: var(--bg-input);
            color: var(--silver-light);
            font: inherit;
            font-size: 13.5px;
            outline: none;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }
        input::placeholder {
            color: #6b7280;
        }
        input:focus {
            border-color: var(--red-bright);
            background: #020203;
            box-shadow: 0 0 0 3px rgba(214, 0, 0, 0.25);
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
            padding: 5px 8px;
            border-radius: 4px;
            background: transparent;
            color: var(--silver-dark);
            font: inherit;
            font-size: 12px;
            font-weight: 700;
            cursor: pointer;
            transition: color .2s, background .2s;
        }
        .toggle-password:hover {
            color: var(--silver-light);
            background: rgba(255, 255, 255, 0.08);
        }
        .error {
            margin-bottom: 18px;
            padding: 12px 14px;
            border-radius: 6px;
            border: 1px solid rgba(255, 30, 30, 0.45);
            background: rgba(143, 0, 0, 0.34);
            color: #ffd6d6;
            font-size: 13px;
            font-weight: 600;
            text-align: center;
        }
        .submit {
            width: 100%;
            height: 41px;
            margin-top: 6px;
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-radius: 6px;
            background: linear-gradient(180deg, var(--red-bright) 0%, var(--red-core) 52%, var(--red-deep) 100%);
            color: #ffffff;
            font: inherit;
            font-weight: 700;
            font-size: 14px;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            cursor: pointer;
            box-shadow:
                0 6px 18px rgba(214, 0, 0, 0.42),
                inset 0 1px 0 rgba(255, 255, 255, 0.3);
            transition: filter .2s, transform .15s, box-shadow .2s;
        }
        .submit:hover {
            filter: brightness(1.08);
            box-shadow:
                0 8px 22px rgba(255, 30, 30, 0.5),
                inset 0 1px 0 rgba(255, 255, 255, 0.38);
        }
        .submit:active {
            transform: translateY(1px);
        }
        .reset-link {
            margin: 16px 0 0;
            text-align: center;
            font-size: 12.5px;
        }
        .reset-link a {
            color: var(--silver-mid);
            text-decoration: none;
            font-weight: 600;
            transition: color .2s;
        }
        .reset-link a:hover {
            color: var(--red-bright);
            text-decoration: underline;
        }
        .notice {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px solid rgba(212, 215, 220, 0.12);
            color: var(--silver-dark);
            font-size: 11.5px;
            line-height: 1.45;
        }
        .notice-dot {
            color: var(--red-bright);
            line-height: 1.3;
        }
        .notice strong {
            color: var(--silver-light);
        }
        @media (max-width: 480px) {
            body { padding: 20px 14px; }
            .brand-logo-wrap { max-width: 210px; }
            .brand-logo { max-height: 135px; }
            .card { padding: 20px; }
            h1 { font-size: 19px; }
        }
    </style>
</head>
<body>
<main class="shell">
    <div class="brand" aria-label='Acampamento "No Limite com Cristo", acesso interno'>
        <div class="brand-logo-wrap">
            <img class="brand-logo" src="<?php echo escape_html($logoPath); ?>" alt='Logotipo Acampamento "No Limite com Cristo"'>
        </div>
        <div class="brand-tagline">Plataforma interna</div>
    </div>
    <section class="card" aria-labelledby="login-title">
        <h1 id="login-title">Entre na sua conta</h1>
        <?php if ($erro !== ''): ?>
            <div class="error" role="alert"><?php echo escape_html($erro); ?></div>
        <?php endif; ?>
        <form method="post" action="login.php" autocomplete="on">
            <input type="hidden" name="csrf_token" value="<?php echo escape_html(csrf_token()); ?>">
            <div class="field">
                <label for="usuario">Usuário ou e-mail corporativo</label>
                <input type="text" id="usuario" name="usuario" required minlength="4" maxlength="254"
                       value="<?php echo escape_html($identificador); ?>" placeholder="seu.usuario ou email@exemplo.com"
                       autocomplete="username" autocapitalize="none" spellcheck="false" inputmode="email">
            </div>
            <div class="field">
                <label for="senha">Senha</label>
                <div class="password-wrap">
                    <input type="password" id="senha" name="senha" required autocomplete="current-password" placeholder="Digite sua senha">
                    <button class="toggle-password" type="button" aria-controls="senha" aria-pressed="false">Mostrar</button>
                </div>
            </div>
            <button class="submit" type="submit">Entrar</button>
        </form>
        <p class="reset-link">
            <a href="redefinir_senha.php">Esqueci minha senha / Redefinir senha</a>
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