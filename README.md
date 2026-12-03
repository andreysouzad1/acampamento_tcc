# tcc_acampamento

## Acesso interno e administração

- Não há auto-cadastro público. `cadastro.php` encaminha somente SuperAdmins para o controle de usuários.
- No primeiro acesso, a inicialização cria/migra as colunas de autenticação, cria a tabela de auditoria e semeia `admin` (perfil `SuperAdmin`) e `administrador` (perfil `AdminComum`). Defina `SUPERADMIN_SEED_PASSWORD` no ambiente do PHP antes de inicializar um banco novo. As senhas são armazenadas com `password_hash` e ambas as contas iniciais são obrigadas a definir uma nova senha no primeiro login.
- `admin_usuarios.php` permite ao SuperAdmin criar contas (senha inicial mínima de 12 caracteres), ativar/inativar ou excluir usuários, e configurar o acesso às páginas operacionais. As permissões são verificadas no servidor; SuperAdmins têm acesso total. `logs_auditoria.php` lista os eventos de login e as alterações administrativas.
- `backups.php` é exclusivo para SuperAdmin e permite gerar, baixar (com auditoria) e restaurar backups SQL após confirmação explícita. Os arquivos ficam por padrão em um diretório privado sob o diretório temporário do PHP; opcionalmente, configure `BACKUP_DIR` para um caminho gravável fora da raiz pública. `mysqldump` é usado quando disponível; sem ele, o sistema gera o SQL por PHP.
- As telas `enfermagem.php` e `cozinha.php` filtram as inscrições pelas informações de saúde/alimentação registradas. O acesso a esses módulos é concedido separadamente pelo SuperAdmin e não vem marcado por padrão ao criar usuários. O botão de sincronização consulta o MySQL novamente e baixa um PDF local, sem serviço externo; exportações são registradas na auditoria sem dados pessoais no detalhe.
- A redefinição em `redefinir_senha.php` usa tokens aleatórios de uso único, armazenados como hash e válidos por 30 minutos. Configure `APP_URL` (URL HTTPS pública da aplicação) e `SMTP_HOST`, `SMTP_PORT`, `SMTP_USERNAME`, `SMTP_PASSWORD` e `SMTP_FROM` para habilitar o envio das instruções por e-mail.
- Sessões expiram após 30 minutos de inatividade; formulários com alterações usam token CSRF. A auditoria é append-only, com triggers no banco que recusam atualização e exclusão.
- Para abrir a plataforma, configure `MYSQLHOST`, `MYSQLPORT`, `MYSQLUSER`, `MYSQLPASSWORD` e `MYSQLDATABASE` no ambiente do PHP e acesse `login.php`. Não mantenha senhas do banco no código-fonte. Use HTTPS em implantação real, restrinja os privilégios do usuário do banco e defina processo institucional de retenção, acesso e atendimento aos direitos dos titulares; estes controles técnicos, por si só, não constituem certificação de conformidade jurídica com a LGPD.

### Inscrições e pagamento

- `formulario.php` consulta o ViaCEP com tempo limite e mantém os campos de endereço editáveis se o serviço falhar. Na gravação, `processa.php` salva a inscrição e a auditoria em uma transação e redireciona imediatamente para a confirmação; a cobrança Pix é preparada depois, em `processa_pagamento.php`.
- A integração de pagamento usa o ambiente sandbox do Asaas e requer `ASAAS_API_KEY` no ambiente do PHP. O envio opcional do e-mail com os dados do Pix requer `SMTP_USER` e `SMTP_PASS`; sem essas variáveis, a inscrição e a cobrança continuam disponíveis na confirmação, sem envio de e-mail.
- A coluna `descricao_medicamento` é adicionada de forma idempotente quando o formulário ou a edição de inscrição é acessado, inclusive após restauração de um backup antigo.

### Especificação da tela de login

- Layout responsivo, minimalista e acessível em cinza, branco e azul-marinho, sem cadastro público ou login social.
- Identificação aceita usuário corporativo (`a-z`, números, ponto e sublinhado) ou e-mail; 4–254 caracteres, normalização para minúsculas e rejeição de espaços.
- Senha com controle mostrar/ocultar e mensagens de falha uniformes para reduzir enumeração de contas.
- Rodapé comunica que o acesso é restrito e monitorado conforme a LGPD.