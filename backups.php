<?php
require_once __DIR__ . '/conexao.php';
require_once __DIR__ . '/auth.php';
initialize_auth($conn);
require_superadmin($conn);

function backup_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function backup_remove_file(string $path): void
{
    if (is_file($path) && !unlink($path)) {
        error_log('Não foi possível remover um arquivo temporário do módulo de backup.');
    }
}

function backup_storage_directory(): string
{
    $configuredPath = getenv('BACKUP_DIR');
    $directory = $configuredPath !== false && trim($configuredPath) !== ''
        ? trim($configuredPath)
        : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'acampamento_tcc_backups';

    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Não foi possível preparar o diretório privado de backups.');
    }

    $resolvedDirectory = realpath($directory);
    if ($resolvedDirectory === false || !is_writable($resolvedDirectory)) {
        throw new RuntimeException('O diretório privado de backups não está disponível para gravação.');
    }

    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    $resolvedDocumentRoot = $documentRoot !== '' ? realpath($documentRoot) : false;
    if ($resolvedDocumentRoot !== false) {
        $publicPath = rtrim(str_replace('\\', '/', $resolvedDocumentRoot), '/') . '/';
        $backupPath = rtrim(str_replace('\\', '/', $resolvedDirectory), '/') . '/';
        if (stripos($backupPath, $publicPath) === 0) {
            throw new RuntimeException('BACKUP_DIR deve apontar para fora da pasta pública do site.');
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && !chmod($resolvedDirectory, 0700)) {
        throw new RuntimeException('Não foi possível restringir as permissões do diretório de backups.');
    }
    return $resolvedDirectory;
}

function backup_option_value(string $value): string
{
    return '"' . addcslashes($value, "\\\"") . '"';
}

function backup_mysql_option_file(string $directory): string
{
    $host = trim((string) (getenv('MYSQLHOST') ?: ($_ENV['MYSQLHOST'] ?? '')));
    $user = trim((string) (getenv('MYSQLUSER') ?: ($_ENV['MYSQLUSER'] ?? '')));
    $pass = (string) (getenv('MYSQLPASSWORD') ?: ($_ENV['MYSQLPASSWORD'] ?? ''));
    $port = (int) (getenv('MYSQLPORT') ?: ($_ENV['MYSQLPORT'] ?? 3306));

    if ($host === '' || $user === '') {
        throw new RuntimeException('Variáveis de conexão MySQL não configuradas para o cliente CLI.');
    }

    $path = tempnam($directory, '.mysql-client-');
    if ($path === false) {
        throw new RuntimeException('Não foi possível preparar a conexão segura com o cliente MySQL.');
    }

    $contents = "[client]\n"
        . 'host=' . backup_option_value($host) . "\n"
        . 'user=' . backup_option_value($user) . "\n"
        . 'password=' . backup_option_value($pass) . "\n"
        . 'port=' . $port . "\n";

    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        backup_remove_file($path);
        throw new RuntimeException('Não foi possível preparar a conexão segura com o cliente MySQL.');
    }
    if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
        backup_remove_file($path);
        throw new RuntimeException('Não foi possível proteger o arquivo temporário de conexão MySQL.');
    }
    return $path;
}

function backup_find_mysql_binary(string $name, string $environmentKey): ?string
{
    $configuredPath = getenv($environmentKey);
    $requestedName = $configuredPath !== false && trim($configuredPath) !== ''
        ? trim($configuredPath)
        : $name;

    if (is_file($requestedName)) {
        return $requestedName;
    }

    $candidates = [];
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = 'C:\\xampp\\mysql\\bin\\' . $name . '.exe';
        $candidates[] = __DIR__ . '\\mysql\\bin\\' . $name . '.exe';
    }

    $pathVariable = getenv('PATH') ?: '';
    foreach (explode(PATH_SEPARATOR, $pathVariable) as $pathEntry) {
        if ($pathEntry === '') {
            continue;
        }
        $candidates[] = rtrim($pathEntry, '\\/') . DIRECTORY_SEPARATOR . $requestedName;
        if (PHP_OS_FAMILY === 'Windows' && strtolower(pathinfo($requestedName, PATHINFO_EXTENSION)) !== 'exe') {
            $candidates[] = rtrim($pathEntry, '\\/') . DIRECTORY_SEPARATOR . $requestedName . '.exe';
        }
    }

    foreach ($candidates as $candidate) {
        if (is_file($candidate) && (PHP_OS_FAMILY === 'Windows' || is_executable($candidate))) {
            return $candidate;
        }
    }
    return null;
}

function backup_run_process(array $command, array $descriptors, string $errorPath): void
{
    $process = proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Não foi possível iniciar o cliente MySQL.');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    $exitCode = proc_close($process);
    $errorOutput = is_file($errorPath) ? trim((string) file_get_contents($errorPath)) : '';
    if ($exitCode !== 0) {
        throw new RuntimeException($errorOutput !== '' ? $errorOutput : 'O cliente MySQL encerrou com erro.');
    }
}

function backup_write_sql($file, string $sql): void
{
    $offset = 0;
    $length = strlen($sql);
    while ($offset < $length) {
        $written = fwrite($file, substr($sql, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('Não foi possível gravar o arquivo SQL.');
        }
        $offset += $written;
    }
}

function backup_write_with_php(mysqli $conn, string $path): void
{
    $file = fopen($path, 'wb');
    if ($file === false) {
        throw new RuntimeException('Não foi possível criar o arquivo SQL.');
    }

    try {
        backup_write_sql($file, "-- Backup lógico gerado pelo módulo administrativo.\n");
        backup_write_sql($file, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        backup_write_sql($file, "START TRANSACTION;\n\n");

        $objects = [];
        $result = $conn->query('SHOW FULL TABLES');
        while ($row = $result->fetch_row()) {
            $objects[] = ['name' => (string) $row[0], 'type' => (string) $row[1]];
        }
        $result->free();

        foreach ($objects as $object) {
            if (stripos($object['type'], 'VIEW') !== false) {
                $quotedView = '`' . str_replace('`', '``', $object['name']) . '`';
                backup_write_sql($file, 'DROP VIEW IF EXISTS ' . $quotedView . ";\n");
            }
        }
        backup_write_sql($file, "\n");

        $views = [];
        foreach ($objects as $object) {
            $tableName = $object['name'];
            $quotedName = '`' . str_replace('`', '``', $tableName) . '`';
            $createResult = $conn->query('SHOW CREATE TABLE ' . $quotedName);
            $createRow = $createResult->fetch_assoc();
            $createResult->free();
            $createSql = $createRow['Create Table'] ?? $createRow['Create View'] ?? null;
            if (!is_string($createSql) || $createSql === '') {
                throw new RuntimeException('Não foi possível ler a definição do objeto ' . $tableName . '.');
            }

            if (stripos($object['type'], 'VIEW') !== false) {
                $views[] = $createSql;
                continue;
            }

            backup_write_sql($file, 'DROP TABLE IF EXISTS ' . $quotedName . ";\n");
            backup_write_sql($file, $createSql . ";\n\n");

            $dataResult = $conn->query('SELECT * FROM ' . $quotedName, MYSQLI_USE_RESULT);
            while ($row = $dataResult->fetch_row()) {
                $values = [];
                foreach ($row as $value) {
                    $values[] = $value === null ? 'NULL' : "'" . $conn->real_escape_string((string) $value) . "'";
                }
                backup_write_sql(
                    $file,
                    'INSERT INTO ' . $quotedName . ' VALUES (' . implode(', ', $values) . ");\n"
                );
            }
            $dataResult->free();
            backup_write_sql($file, "\n");
        }

        foreach ($views as $viewSql) {
            backup_write_sql($file, $viewSql . ";\n\n");
        }

        $triggerResult = $conn->query('SHOW TRIGGERS');
        $triggers = [];
        while ($trigger = $triggerResult->fetch_assoc()) {
            $triggers[] = (string) $trigger['Trigger'];
        }
        $triggerResult->free();
        foreach ($triggers as $triggerName) {
            $quotedTrigger = '`' . str_replace('`', '``', $triggerName) . '`';
            $triggerDefinition = $conn->query('SHOW CREATE TRIGGER ' . $quotedTrigger)->fetch_assoc();
            $triggerSql = $triggerDefinition['SQL Original Statement'] ?? $triggerDefinition['Create Trigger'] ?? null;
            if (!is_string($triggerSql) || $triggerSql === '') {
                throw new RuntimeException('Não foi possível ler a definição de um gatilho.');
            }
            backup_write_sql($file, "DELIMITER $$\n" . $triggerSql . "$$\nDELIMITER ;\n\n");
        }

        backup_write_sql($file, "COMMIT;\nSET FOREIGN_KEY_CHECKS=1;\n");
    } finally {
        fclose($file);
    }
}

function backup_create(mysqli $conn, string $directory): string
{
    $fileName = 'backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.sql';
    $path = $directory . DIRECTORY_SEPARATOR . $fileName;
    $errorPath = tempnam($directory, '.mysql-error-');
    if ($errorPath === false) {
        throw new RuntimeException('Não foi possível preparar a geração do backup.');
    }

    try {
        $dumpBinary = backup_find_mysql_binary('mysqldump', 'MYSQLDUMP_PATH');
        if ($dumpBinary !== null) {
            $optionFile = backup_mysql_option_file($directory);
            try {
                $database = (string) $conn->query('SELECT DATABASE()')->fetch_row()[0];
                $command = [
                    $dumpBinary,
                    '--defaults-extra-file=' . $optionFile,
                    '--single-transaction',
                    '--routines',
                    '--triggers',
                    '--events',
                    '--default-character-set=utf8mb4',
                    $database
                ];
                backup_run_process(
                    $command,
                    [
                        0 => ['pipe', 'r'],
                        1 => ['file', $path, 'wb'],
                        2 => ['file', $errorPath, 'wb']
                    ],
                    $errorPath
                );
            } finally {
                backup_remove_file($optionFile);
            }
        } else {
            backup_write_with_php($conn, $path);
        }

        if (!is_file($path) || filesize($path) === 0) {
            throw new RuntimeException('O backup gerado está vazio.');
        }
        if (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0600)) {
            throw new RuntimeException('Não foi possível proteger o arquivo de backup.');
        }
        return $fileName;
    } catch (Throwable $exception) {
        backup_remove_file($path);
        throw $exception;
    } finally {
        backup_remove_file($errorPath);
    }
}

function backup_valid_filename(string $fileName): bool
{
    return preg_match('/\Abackup_[0-9]{8}_[0-9]{6}_[a-f0-9]{12}\.sql\z/', $fileName) === 1;
}

function backup_list_files(string $directory): array
{
    $backups = [];
    foreach (new DirectoryIterator($directory) as $entry) {
        if (!$entry->isFile() || $entry->isLink() || !backup_valid_filename($entry->getFilename())) {
            continue;
        }
        $backups[] = [
            'name' => $entry->getFilename(),
            'size' => $entry->getSize(),
            'modified' => $entry->getMTime()
        ];
    }
    usort($backups, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);
    return $backups;
}

function backup_execute_statement(mysqli $conn, string $statement): void
{
    $statement = trim($statement);
    if ($statement === '') {
        return;
    }

    $result = $conn->query($statement);
    if ($result instanceof mysqli_result) {
        $result->free();
    }
}

function backup_restore_with_php(mysqli $conn, string $path): void
{
    $file = fopen($path, 'rb');
    if ($file === false) {
        throw new RuntimeException('Não foi possível abrir o arquivo para restauração.');
    }

    $statement = '';
    $delimiter = ';';
    $quote = '';
    $inLineComment = false;
    $inBlockComment = false;
    $previous = '';
    $lineStart = true;

    try {
        while (($line = fgets($file)) !== false) {
            if ($lineStart && $quote === '' && !$inBlockComment
                && preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', rtrim($line, "\r\n"), $delimiterMatch) === 1) {
                $delimiter = $delimiterMatch[1];
                $lineStart = true;
                continue;
            }

            $lineLength = strlen($line);
            for ($index = 0; $index < $lineLength; $index++) {
                $character = $line[$index];
                $next = $index + 1 < $lineLength ? $line[$index + 1] : '';
                $statement .= $character;

                if ($inLineComment) {
                    if ($character === "\n") {
                        $inLineComment = false;
                    }
                    $previous = $character;
                    continue;
                }

                if ($inBlockComment) {
                    if ($previous === '*' && $character === '/') {
                        $inBlockComment = false;
                    }
                    $previous = $character;
                    continue;
                }

                if ($quote !== '') {
                    if ($character === '\\') {
                        $index++;
                        if ($index < $lineLength) {
                            $statement .= $line[$index];
                        }
                    } elseif ($character === $quote) {
                        if ($next === $quote) {
                            $statement .= $next;
                            $index++;
                        } else {
                            $quote = '';
                        }
                    }
                    $previous = $character;
                    continue;
                }

                if (($character === "'" || $character === '"' || $character === '`')) {
                    $quote = $character;
                } elseif ($character === '/' && $next === '*') {
                    $statement .= $next;
                    $index++;
                    $inBlockComment = true;
                } elseif ($character === '#' || ($character === '-' && $next === '-' && ($index + 2 >= $lineLength || ctype_space($line[$index + 2])))) {
                    if ($character === '-') {
                        $statement .= $next;
                        $index++;
                    }
                    $inLineComment = true;
                } elseif (substr($line, $index, strlen($delimiter)) === $delimiter) {
                    $statement = substr($statement, 0, -1);
                    backup_execute_statement($conn, $statement);
                    $statement = '';
                    $index += strlen($delimiter) - 1;
                }

                $previous = $character;
            }
            $lineStart = preg_match('/\A(?:\s|--[^\r\n]*|#[^\r\n]*|\/\*.*?\*\/)*\z/s', $statement) === 1;
        }
        if (trim($statement) !== '') {
            backup_execute_statement($conn, $statement);
        }
    } finally {
        fclose($file);
    }
}

function backup_restore(mysqli $conn, string $directory, string $path): void
{
    $mysqlBinary = backup_find_mysql_binary('mysql', 'MYSQL_PATH');
    if ($mysqlBinary === null) {
        backup_restore_with_php($conn, $path);
        return;
    }

    $optionFile = backup_mysql_option_file($directory);
    $errorPath = tempnam($directory, '.mysql-error-');
    if ($errorPath === false) {
        backup_remove_file($optionFile);
        throw new RuntimeException('Não foi possível preparar a restauração.');
    }
    try {
        $database = (string) $conn->query('SELECT DATABASE()')->fetch_row()[0];
        backup_run_process(
            [
                $mysqlBinary,
                '--defaults-extra-file=' . $optionFile,
                '--default-character-set=utf8mb4',
                $database
            ],
            [
                0 => ['file', $path, 'r'],
                1 => ['file', $errorPath, 'wb'],
                2 => ['file', $errorPath, 'ab']
            ],
            $errorPath
        );
    } finally {
        backup_remove_file($optionFile);
        backup_remove_file($errorPath);
    }
}

$mensagem = '';
$erro = '';
$directory = '';
try {
    $directory = backup_storage_directory();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        verify_csrf();
        $action = is_string($_POST['acao'] ?? null) ? $_POST['acao'] : '';
        $username = (string) ($_SESSION['usuario_nome'] ?? 'SuperAdmin');
        $userId = (int) $_SESSION['usuario_id'];

        if ($action === 'download') {
            $fileName = is_string($_POST['arquivo'] ?? null) ? $_POST['arquivo'] : '';
            if (!backup_valid_filename($fileName)) {
                http_response_code(400);
                exit('Arquivo de backup inválido.');
            }
            $path = $directory . DIRECTORY_SEPARATOR . $fileName;
            if (!is_file($path) || is_link($path) || !is_readable($path)) {
                http_response_code(404);
                exit('Backup não encontrado.');
            }
            audit_event($conn, 'backup', $userId, $username, 'Download de backup', 'Arquivo ' . $fileName . ' baixado.', 'sucesso');
            header('Content-Type: application/sql; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $fileName . '"');
            header('Content-Length: ' . (string) filesize($path));
            header('X-Content-Type-Options: nosniff');
            readfile($path);
            exit();
        }

        if ($action === 'gerar') {
            try {
                $fileName = backup_create($conn, $directory);
                audit_event($conn, 'backup', $userId, $username, 'Geração de backup', 'Arquivo ' . $fileName . ' gerado manualmente.', 'sucesso');
                header('Location: backups.php?resultado=gerado');
                exit();
            } catch (Throwable $exception) {
                audit_event($conn, 'backup', $userId, $username, 'Falha ao gerar backup', 'Não foi possível concluir a geração do backup.', 'falha');
                error_log('Falha ao gerar backup: ' . $exception->getMessage());
                $erro = 'Não foi possível gerar o backup. Verifique a configuração e os logs do servidor.';
            }
        } elseif ($action === 'restaurar') {
            $fileName = is_string($_POST['arquivo'] ?? null) ? $_POST['arquivo'] : '';
            if (!backup_valid_filename($fileName) || ($_POST['confirmacao'] ?? '') !== 'RESTAURAR') {
                audit_event($conn, 'backup', $userId, $username, 'Falha ao restaurar backup', 'Confirmação inválida ou arquivo não reconhecido.', 'falha');
                $erro = 'Confirme a restauração digitando RESTAURAR e selecione um backup válido.';
            } else {
                $path = $directory . DIRECTORY_SEPARATOR . $fileName;
                if (!is_file($path) || is_link($path) || !is_readable($path)) {
                    audit_event($conn, 'backup', $userId, $username, 'Falha ao restaurar backup', 'Arquivo selecionado indisponível.', 'falha');
                    $erro = 'O backup selecionado não foi encontrado.';
                } else {
                    try {
                        backup_restore($conn, $directory, $path);
                        audit_event($conn, 'backup', $userId, $username, 'Restauração de backup', 'Arquivo ' . $fileName . ' restaurado após confirmação explícita.', 'sucesso');
                        header('Location: backups.php?resultado=restaurado');
                        exit();
                    } catch (Throwable $exception) {
                        audit_event($conn, 'backup', $userId, $username, 'Falha ao restaurar backup', 'Falha ao processar o arquivo ' . $fileName . '.', 'falha');
                        error_log('Falha ao restaurar backup: ' . $exception->getMessage());
                        $erro = 'A restauração não foi concluída. A base pode ter sido parcialmente alterada; verifique os logs do servidor.';
                    }
                }
            }
        } else {
            $erro = 'Ação inválida.';
        }
    }
} catch (RuntimeException $exception) {
    error_log('Módulo de backup indisponível: ' . $exception->getMessage());
    $erro = $exception->getMessage();
}

if (($_GET['resultado'] ?? '') === 'gerado') {
    $mensagem = 'Backup gerado com sucesso.';
} elseif (($_GET['resultado'] ?? '') === 'restaurado') {
    $mensagem = 'Restauração concluída.';
}

$backups = $directory !== '' && is_dir($directory) ? backup_list_files($directory) : [];
$logoCandidates = ['assets/img/acampamento_img.png', 'acampamento_img.png'];
$logoPath = $logoCandidates[0];
foreach ($logoCandidates as $candidate) {
    if (is_file(__DIR__ . DIRECTORY_SEPARATOR . $candidate)) {
        $logoPath = $candidate;
        break;
    }
}
$nomeUsuario = (string) ($_SESSION['usuario_nome'] ?? 'Usuário');
$perfilUsuario = (string) ($_SESSION['usuario_perfil'] ?? '');
$otherSidebarItems = [
    ['href' => 'formulario.php', 'icon' => '📝', 'label' => 'Nova Inscrição', 'visible' => true],
    ['href' => 'dashboard.php', 'icon' => '📊', 'label' => 'Painel Geral', 'visible' => true],
    ['href' => 'comunicacao.php', 'icon' => '💬', 'label' => 'Comunicação', 'visible' => true],
    ['href' => 'buscar_mala.php', 'icon' => '🧳', 'label' => 'Malas', 'visible' => true],
    ['href' => 'enfermagem.php', 'icon' => '🩺', 'label' => 'Enfermagem', 'visible' => user_can_access_page($conn, 'enfermagem')],
    ['href' => 'cozinha.php', 'icon' => '🍽️', 'label' => 'Cozinha', 'visible' => user_can_access_page($conn, 'cozinha')],
    ['href' => 'admin_usuarios.php', 'icon' => '👥', 'label' => 'Usuários', 'visible' => true],
    ['href' => 'logs_auditoria.php', 'icon' => '🛡️', 'label' => 'Auditoria', 'visible' => true],
    ['href' => 'backups.php', 'icon' => '💾', 'label' => 'Backups', 'visible' => true],
];
$otherSidebarItems = array_values(array_filter($otherSidebarItems, static fn(array $item): bool => $item['visible']));
usort($otherSidebarItems, static fn(array $a, array $b): int => strcoll($a['label'], $b['label']));
$sidebarItems = array_merge(
    [['href' => 'home.php', 'icon' => '🏠', 'label' => 'Início', 'active' => false]],
    array_map(static fn(array $item): array => $item + ['active' => $item['href'] === 'backups.php'], $otherSidebarItems)
);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>Backups - Acampamento "No Limite com Cristo"</title>
    <link rel="stylesheet" href="navigation.css">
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
            --accent-red-soft: rgba(200, 20, 20, 0.16);
            --silver-highlight: #e2e8f0;
            --silver-btn: #cbd5e1;
            --silver-btn-hover: #f1f5f9;
            --text-primary: #f3f4f6;
            --text-secondary: #cbd5e1;
            --text-muted: #8b93a1;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
        }
        *, *::before, *::after { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: var(--bg-page); color: var(--text-secondary); }
        .app-shell { display: flex; min-height: 100vh; }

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
        .sidebar-logo-box img { display: block; width: 100%; max-height: 86px; object-fit: contain; }
        .sidebar-brand-title { color: var(--text-primary); font-size: 13px; font-weight: 700; line-height: 1.3; }
        .sidebar-brand-sub { color: var(--text-muted); font-size: 10.5px; font-weight: 600; letter-spacing: 0.1em; text-transform: uppercase; }
        .sidebar-nav { padding: 12px 10px; display: flex; flex-direction: column; gap: 4px; flex: 1; }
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
        .sidebar-link:hover { background: var(--bg-elevated); color: var(--text-primary); }
        .sidebar-link.active {
            background: var(--accent-red-soft);
            color: var(--text-primary);
            border-color: rgba(200, 20, 20, 0.45);
            font-weight: 600;
        }
        .nav-icon { width: 18px; text-align: center; font-size: 14px; flex-shrink: 0; }
        .sidebar-footer { padding: 12px 10px; border-top: 1px solid var(--border-subtle); display: flex; flex-direction: column; gap: 10px; }
        .user-badge { padding: 9px 11px; border-radius: 6px; background: var(--bg-card); border: 1px solid var(--border-subtle); }
        .user-badge-name { color: var(--text-primary); font-size: 12.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .user-badge-role { color: var(--text-muted); font-size: 11px; margin-top: 2px; }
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
        }
        .logout-link:hover { background: rgba(185, 28, 28, 0.36); color: #ffffff; }

        .main-content { flex: 1; min-width: 0; padding: 22px 20px; }
        .container { width: 100%; max-width: 1280px; margin: 0 auto; }
        .mobile-topbar { display: none; }
        .sidebar-backdrop { display: none; }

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
        .page-header h1 { font-size: 21px; color: var(--text-primary); margin: 0 0 6px 0; font-weight: 700; }
        .subtitle { margin: 0; font-size: 13px; color: var(--text-muted); }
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

        .card {
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 18px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.45);
        }
        .card h2 { font-size: 15px; color: var(--text-primary); margin: 0 0 10px; font-weight: 700; }
        .card p { color: var(--text-muted); font-size: 13px; line-height: 1.55; margin: 0 0 14px; }
        .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }

        button {
            border-radius: 6px;
            padding: 8px 14px;
            font: inherit;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            transition: background-color 0.15s, border-color 0.15s, color 0.15s;
        }
        .button-primary {
            background: linear-gradient(180deg, var(--silver-btn-hover) 0%, var(--silver-btn) 100%);
            border: 1px solid #e2e8f0;
            color: #090b0f;
        }
        .button-primary:hover { background: #ffffff; }
        .button-secondary {
            background: var(--bg-elevated);
            border: 1px solid var(--border-strong);
            color: var(--text-primary);
        }
        .button-secondary:hover { background: var(--bg-card-hover); border-color: var(--silver-highlight); }
        .button-danger {
            background: rgba(153, 27, 27, 0.24);
            border: 1px solid rgba(223, 25, 25, 0.45);
            color: #fecaca;
        }
        .button-danger:hover { background: rgba(185, 28, 28, 0.42); color: #ffffff; }

        select, input[type="text"] {
            width: 100%;
            max-width: 520px;
            padding: 9px 12px;
            border: 1px solid var(--border-input);
            border-radius: 6px;
            background: var(--bg-input);
            color: var(--text-primary);
            font-size: 13px;
        }
        label { display: block; margin: 14px 0 6px; font-size: 12.5px; font-weight: 600; color: var(--text-primary); }

        .alert { padding: 12px 15px; border-radius: 6px; margin-bottom: 18px; font-size: 13px; font-weight: 600; }
        .alert-success { background: rgba(21, 128, 61, 0.2); border: 1px solid rgba(34, 197, 94, 0.35); color: #86efac; }
        .alert-error { background: rgba(153, 27, 27, 0.25); border: 1px solid rgba(223, 25, 25, 0.45); color: #fecaca; }
        .warning { color: #fcd34d !important; }

        .table-wrap { overflow-x: auto; border: 1px solid var(--border-subtle); border-radius: 6px; }
        table { border-collapse: collapse; width: 100%; text-align: left; font-size: 12.5px; }
        th, td { padding: 10px 12px; border-bottom: 1px solid var(--border-subtle); white-space: nowrap; }
        th { background: var(--bg-sidebar); color: var(--text-muted); font-size: 10.5px; text-transform: uppercase; letter-spacing: 0.04em; }
        td { color: var(--text-secondary); }
        tbody tr:last-child td { border-bottom: 0; }
        tbody tr:hover { background: var(--bg-card-hover); }
        td form { margin: 0; }
        .empty { color: var(--text-muted); margin: 8px 0 0; }

        .system-footer {
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
            border-top: 1px solid var(--border-subtle);
            padding-top: 18px;
            margin-top: 28px;
        }

        @media (max-width: 900px) {
            .app-shell { display: block; }
            .sidebar { position: fixed; left: 0; top: 0; transform: translateX(-100%); width: 250px; }
            .sidebar.open { transform: translateX(0); }
            .sidebar-backdrop.open { display: block; position: fixed; inset: 0; z-index: 35; background: rgba(0, 0, 0, 0.65); }
            .main-content { padding: 18px 16px; }
            .mobile-topbar {
                display: flex;
                align-items: center;
                justify-content: space-between;
                background: var(--bg-sidebar);
                border: 1px solid var(--border-subtle);
                border-radius: 8px;
                padding: 10px 14px;
                margin-bottom: 20px;
            }
            .mobile-brand { display: flex; align-items: center; gap: 10px; color: var(--text-primary); font-size: 13.5px; font-weight: 700; }
            .mobile-brand img { width: 34px; height: 34px; object-fit: contain; border-radius: 4px; background: #000000; padding: 2px; border: 1px solid var(--border-subtle); }
            .menu-toggle { background: var(--bg-elevated); color: var(--text-primary); border: 1px solid var(--border-strong); border-radius: 6px; padding: 7px 11px; font: inherit; font-size: 12.5px; font-weight: 600; cursor: pointer; }
            .page-header { flex-direction: column; align-items: flex-start; padding: 20px; }
        }
    </style>
    <link rel="stylesheet" href="dashboard-layout.css">
</head>
<body>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="Navegação lateral do sistema">
        <div>
            <div class="sidebar-top">
                <div class="sidebar-logo-box"><img src="<?php echo backup_escape($logoPath); ?>" alt="Logotipo Acampamento No Limite com Cristo"></div>
                <div class="sidebar-brand-title">No Limite com Cristo</div>
                <div class="sidebar-brand-sub">Plataforma interna</div>
            </div>
            <nav class="sidebar-nav">
                <?php foreach ($sidebarItems as $item): ?>
                    <a href="<?php echo backup_escape($item['href']); ?>" class="sidebar-link<?php echo $item['active'] ? ' active' : ''; ?>">
                        <span class="nav-icon" aria-hidden="true"><?php echo backup_escape($item['icon']); ?></span>
                        <span><?php echo backup_escape($item['label']); ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>
        <div class="sidebar-footer">
            <div class="user-badge">
                <div class="user-badge-name"><?php echo backup_escape($nomeUsuario); ?></div>
                <div class="user-badge-role"><?php echo backup_escape($perfilUsuario); ?></div>
            </div>
            <a href="logout.php" class="logout-link"><span aria-hidden="true">↪</span> Sair</a>
        </div>
    </aside>
    <main class="main-content">
        <div class="container">
            <div class="mobile-topbar">
                <div class="mobile-brand"><img src="<?php echo backup_escape($logoPath); ?>" alt=""><span>No Limite com Cristo</span></div>
                <button type="button" class="menu-toggle" id="menuToggle" aria-controls="sidebar" aria-expanded="false">☰ Menu</button>
            </div>
            <header class="page-header">
                <div>
                    <h1>Backups do Banco de Dados</h1>
                    <p class="subtitle">Gere, baixe e restaure cópias SQL com acesso exclusivo de SuperAdmin</p>
                </div>
                <div class="header-counter"><?php echo count($backups); ?> backup(s)</div>
            </header>
            <?php if ($mensagem !== ''): ?><div class="alert alert-success" role="status"><?php echo backup_escape($mensagem); ?></div><?php endif; ?>
            <?php if ($erro !== ''): ?><div class="alert alert-error" role="alert"><?php echo backup_escape($erro); ?></div><?php endif; ?>

            <section class="card">
                <h2>Gerar Backup Manual</h2>
                <p>O sistema utiliza <code>mysqldump</code> quando disponível e gera o SQL por PHP como alternativa. Os arquivos ficam em diretório privado fora da raiz pública.</p>
                <form method="post" class="actions">
                    <input type="hidden" name="csrf_token" value="<?php echo backup_escape(csrf_token()); ?>">
                    <input type="hidden" name="acao" value="gerar">
                    <button class="button-primary" type="submit">Gerar backup agora</button>
                </form>
            </section>

            <section class="card">
                <h2>Backups Salvos</h2>
                <?php if ($backups === []): ?>
                    <p class="empty">Nenhum arquivo de backup disponível.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table>
                            <thead><tr><th>Arquivo</th><th>Gerado em</th><th>Tamanho</th><th>Ação</th></tr></thead>
                            <tbody>
                            <?php foreach ($backups as $backup): ?>
                                <tr>
                                    <td><strong style="color: var(--text-primary);"><?php echo backup_escape($backup['name']); ?></strong></td>
                                    <td><?php echo date('d/m/Y H:i:s', $backup['modified']); ?></td>
                                    <td><?php echo number_format($backup['size'] / 1048576, 2, ',', '.'); ?> MB</td>
                                    <td>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?php echo backup_escape(csrf_token()); ?>">
                                            <input type="hidden" name="acao" value="download">
                                            <input type="hidden" name="arquivo" value="<?php echo backup_escape($backup['name']); ?>">
                                            <button class="button-secondary" type="submit">Baixar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="card">
                <h2>Restaurar Backup</h2>
                <p class="warning"><strong>Atenção:</strong> a restauração executa o SQL do arquivo selecionado e pode substituir dados atuais. Gere um backup recente antes de continuar.</p>
                <?php if ($backups === []): ?>
                    <p class="empty">Gere um backup antes de restaurar.</p>
                <?php else: ?>
                    <form method="post" onsubmit="return confirm('A restauração pode substituir os dados atuais. Deseja continuar?');">
                        <input type="hidden" name="csrf_token" value="<?php echo backup_escape(csrf_token()); ?>">
                        <input type="hidden" name="acao" value="restaurar">
                        <label for="arquivo">Arquivo de backup</label>
                        <select id="arquivo" name="arquivo" required>
                            <?php foreach ($backups as $backup): ?>
                                <option value="<?php echo backup_escape($backup['name']); ?>"><?php echo backup_escape($backup['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="confirmacao">Digite RESTAURAR para confirmar</label>
                        <input id="confirmacao" name="confirmacao" type="text" autocomplete="off" required>
                        <div class="actions" style="margin-top: 16px;">
                            <button class="button-danger" type="submit">Restaurar backup selecionado</button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>

            <footer class="system-footer">
                Acampamento "No Limite com Cristo" • Plataforma interna de gestão
            </footer>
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
menuToggle.addEventListener('click', function () {
    setSidebarOpen(!sidebar.classList.contains('open'));
});
sidebarBackdrop.addEventListener('click', function () {
    setSidebarOpen(false);
});
document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape' && sidebar.classList.contains('open')) {
        setSidebarOpen(false);
    }
});
</script>
</body>
</html>