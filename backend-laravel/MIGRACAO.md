# NEXO · React e Laravel

## Validação local

O PHP atende a interface e a API no mesmo endereço. O frontend do NEXO usa React em src/main.tsx e src/nexo.css. A compilação usa vite.config.ts na raiz. A aplicação compilada funciona sem iniciar o servidor Node.

Na raiz do projeto e com as dependências instaladas, use PowerShell.

```powershell
npm run build
.\backend-laravel\iniciar-local.ps1
```

Abra http://127.0.0.1:8184/ e entre com uma conta ativa da cópia importada. A primeira autenticação válida atualiza o hash antigo no destino. A sessão anterior não é reaproveitada. O servidor de desenvolvimento escuta apenas na máquina local. Não o publique na internet.

O script procura PHP 8.4 do WinGet ou aceita -Php com o caminho do executável. Usa o php.ini local em %LOCALAPPDATA%\ITWAN\Nexo\php84 se disponível e PHPRC não estiver definido. Habilite PDO SQLSRV, ODBC Microsoft, sodium, mbstring, fileinfo, curl e openssl. O ambiente local utiliza tabelas do SQL Server para sessão, cache e fila. Para validar um Redis já disponível e configurado, passe -Redis. O script desativa o envio de respostas externas nos dois modos. Não use configuração em cache de outro ambiente.

## Preparação do banco

Use um SQL Server de desenvolvimento e um banco dedicado. O repositório não contém dados de clientes ou contas locais. Para a instalação completa e os testes, consulte o [README](../README.md).

Para uma nova implantação, instale as dependências com composer install usando PHP 8.4 na pasta backend-laravel. Crie um .env privado a partir de .env.example. Configure um banco SQL Server exclusivo, APP_URL, APP_KEY e Redis. Gere APP_KEY com php artisan key:generate somente em uma instalação nova. A perda da chave impede recuperar credenciais já cifradas.

Aplique o esquema com `php artisan migrate`. Em uma base existente, confira o backup antes de aplicar novas migrações.

## Acesso local

O NEXO aceita apenas e-mail e senha de uma conta local ativa. Antes da atualização, confirme que os administradores conseguem entrar com senha. A migração 000020 remove a tabela de vínculos externos somente quando vazia. Se houver registros, exporte-os com segurança, confira as contas locais e faça a remoção autorizada dos vínculos antes de repetir a migração. A reversão recria a tabela vazia. Não altera contas nem senhas.

## Integrações e publicação

Sirva somente public/ por HTTPS com roteamento para index.php. Defina APP_DEBUG=false e cookies seguros. Use SESSION_DRIVER=redis, CACHE_STORE=redis, QUEUE_CONNECTION=redis e REDIS_CLIENT=predis. Execute php artisan horizon em processo supervisionado. Verifique persistência e expiração da sessão, filas, reinício dos workers e isolamento entre empresas.

Configure NEXO_PUBLIC_URL, NEXO_META_APP_ID, NEXO_META_CONFIG_ID, NEXO_META_APP_SECRET e NEXO_META_VERIFY_TOKEN no servidor. NEXO_CONNECTOR_SECRETS é um objeto JSON com chaves por conector. Para Instagram use NEXO_IG_<ID>_TOKEN, NEXO_IG_<ID>_VERIFY e NEXO_IG_<ID>_SECRET, com ID em maiúsculas. Preserve o parâmetro u nas URLs geradas por empresa. Não registre tokens em logs.

| Recurso | Caminho |
| --- | --- |
| WhatsApp | /api/whatsapp/webhook |
| Instagram | /nexo/instagram/{connector} |
| Leads | /nexo/leadgen |
| Webchat | /nexo/chat.js e /nexo/chat/{connector} |

Mantenha NEXO_ALLOW_DISPATCH=false até validar permissões, credenciais, empresa, número, destinatário de teste e retorno dos webhooks. Esse controle protege o envio de respostas. Operações administrativas da Meta com credenciais reais podem alterar a conta.

## Campanhas e fila

O painel nativo permite criar campanhas, registrar preferências e preparar lotes. Em produção, mantenha o agendador Laravel ativo a cada minuto com php artisan schedule:run e os processos de fila com php artisan horizon. Configure o Redis antes de ativar. O envio de marketing exige NEXO_ALLOW_DISPATCH=true e NEXO_ALLOW_CAMPAIGNS=true. Mantenha ambos desligados até homologar os canais. Somente lotes novos aprovados no painel nativo entram na rotina. Revise separadamente os lotes do sistema antigo antes do corte. Um envio sem confirmação fica para revisão manual, sem reenvio automático.

## Testes

Na pasta backend-laravel, execute php vendor/bin/phpunit com PHP 8.4 e PDO SQLSRV. Os testes usam tabelas com prefixo aleatório em transações no tempdb de um SQL Server de desenvolvimento e desfazem as alterações. Use uma conta de desenvolvimento com permissão de criação de tabelas temporárias nesse banco. Informe a conexão por variáveis de ambiente ou por um arquivo .env.testing privado. Veja o exemplo do README para autenticação integrada no Windows. Os testes simulam a Meta e usam cache em memória.

## Publicação em Linux

O Dockerfile usa Node apenas na etapa de compilação. O pacote de execução usa Apache com PHP 8.4, PDO SQLSRV, PCNTL e POSIX. O Compose declara web, Redis, Reverb, Horizon e agendador. A instância SQL Server é externa. A imagem e a configuração foram verificadas no laboratório Linux. Valide o conjunto de serviços no servidor de destino antes de habilitar tráfego.

1. Crie backend-laravel/.env.production a partir do exemplo da mesma pasta. Inclua NEXO_REDIS_PASSWORD nesse arquivo privado. Preserve APP_KEY para bases já importadas. Configure SQL Server acessível pelos contêineres, APP_URL e NEXO_PUBLIC_URL com HTTPS, SESSION_SECURE_COOKIE=true, REVERB_APP_ID, REVERB_APP_KEY e REVERB_APP_SECRET. Defina NEXO_WS_URL com a origem wss pública e REVERB_ALLOWED_ORIGINS com os nomes dos hosts da interface, sem esquema. Informe NEXO_TRUSTED_PROXIES somente com IPs dos proxies que sobrescrevem X-Forwarded-Proto.
2. Evite exportar NEXO_REDIS_PASSWORD com valor diferente no shell, pois a variável tem precedência sobre o arquivo. O Redis é interno e usa volume persistente. Não publique a porta 6379. Preserve os envios desligados.
3. Antes de iniciar, faça backup do SQL Server. Execute os comandos abaixo na raiz para validar a configuração, preparar a imagem e aplicar o esquema. Use banco de homologação no primeiro ensaio.

```sh
set -eu
python3 scripts/preflight.py
dc() { docker compose --env-file backend-laravel/.env.production -f compose.yaml "$@"; }
dc build web
dc up -d --no-build --wait redis signatures
dc run --rm --no-deps web php artisan migrate --force
dc up -d --no-build --wait
dc exec horizon php artisan horizon:status
dc exec scheduler php artisan schedule:list
```

4. Encaminhe o HTTP para 127.0.0.1:8184 e o WebSocket /app/ para 127.0.0.1:8185. Preserve o cabeçalho Host. Não publique a API interna /apps/ do Reverb. O painel Filas e infraestrutura consulta o estado dos serviços e oferece acesso ao Horizon quando ativo. As filas replies, campaigns e default usam processos separados.
5. Valide o acesso por perfil, o recebimento em duas abas, a parada e a retomada de filas, mensagens repetidas, entrega de mídia e consultas externas. Use credenciais de homologação. O simulador de triagem usa as regras locais e não envia mensagens.

## Desenvolvimento Windows

A extensão PCNTL e POSIX do Horizon exige um ambiente compatível. Para instalar o painel no Windows sem executar o supervisor, use PHP 8.4 com Composer e rode `composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix` em backend-laravel. Não use essas exceções na produção Linux. O script iniciar-local.ps1 inicia o Reverb de loopback quando NEXO_REALTIME=true e a porta 8185 está livre. A opção -Redis pressupõe um Redis acessível.

Para processar a fila local, configure CACHE_STORE, SESSION_DRIVER e QUEUE_CONNECTION como database também no terminal do worker e mantenha NEXO_ALLOW_DISPATCH e NEXO_ALLOW_CAMPAIGNS em false. Use `php artisan queue:work --queue=replies,default,campaigns --tries=1` no diretório Laravel. O servidor HTTP por si só não processa os trabalhos assíncronos.

## Fontes e triagem

Cadastre o endereço do CV CRM ou Sienge na tela Integrações. O servidor monta a URL oficial de consulta e compara o identificador da empresa com TENANT. Informe as chaves listadas na interface no objeto JSON NEXO_CONNECTOR_SECRETS. A prévia é válida por dez minutos. Contatos que conflitam com outro vínculo são ignorados. A ficha do Sienge exige vínculo único, telefone correspondente e titularidade do contrato.

Para Dialogflow ES, configure NEXO_DIALOGFLOW_FILES como objeto JSON que associa cada identificador interno de conta ao caminho absoluto de um JSON de conta de serviço. Em contêineres, monte esses arquivos separadamente como segredos somente leitura, fora de public. A opção fica desativada até a configuração. Quando ativada, o texto de triagem é enviado ao Google. Use o projeto correspondente e valide o tratamento de dados antes da ativação.

## Antes da troca definitiva

Validar Redis e Horizon no Linux, autenticação por e-mail e senha, canais, respostas de APIs reais, mídia, relatórios e distribuição avançada. Confira totais e reconcilie mensagens e lotes antes da troca.

## Atendimento e anexos

Aplique a migração 2026_12_18_000005_nexo_media antes de liberar o envio. O agente escolhe uma imagem, áudio, vídeo ou PDF de até 5 MB e confirma o envio. PDFs não estão disponíveis no Instagram. Cada arquivo fica cifrado no SQL Server com APP_KEY. Links temporários assinados expiram em 15 minutos e devem ser tratados como privados. Preserve a chave junto à estratégia de recuperação e dimensione o armazenamento e os backups. Não registre as assinaturas de URL nos logs do proxy.

A distribuição segue o relógio de Belém. A prioridade 1 vem primeiro. Em caso de empate vale a carga ou o rodízio do serviço. A carteira fixa aguarda o responsável. Configure grupos de horários, capacidade, disponibilidade e vínculo dos agentes. O agendador executa a revisão da fila e os prazos de pendência e encerramento a cada minuto. Mantenha automações de encerramento desligadas até a homologação.

HSM individual aceita modelos de utilidade aprovados em português sem parâmetros dinâmicos. O processamento usa a fila replies e exige envio externo habilitado. Campanhas de marketing continuam separadas.

## Recuperação consistente do NEXO

O ensaio local usa uma base SQL com empresas, canais, mensagens, mídias, histórico e campanhas. Não inclui bancos de terceiros. Para reproduzir em Windows isolado, usar PHP 8.4, sqlcmd, autenticação integrada com permissão de laboratório, configuração local de teste e o script tests/ops/lab.ps1. O script cria bases aleatórias NexoLab, usa READ_COMMITTED_SNAPSHOT e remove somente as bases criadas nessa execução. Não executar no servidor produtivo. O arquivo COPY_ONLY sintético fica no diretório de backup do SQL Server. A chave aleatória do laboratório é descartada. A decifragem é testada durante a execução. Não reutilizar essa cópia para recuperação real.

Para homologação, propor RPO máximo de 15 min e RTO de 60 min, sujeitos ao aceite do negócio. Usar modelo FULL, cópias completas e logs em intervalos menores que o RPO, retenção protegida, destino separado e testes periódicos. Monitorar a idade do último log recuperável. Definir um ponto UTC comum. Pausar escritores e filas, drenar transações, registrar último evento confirmado por fonte e obter backups com checksum de todas as bases relacionadas. Preservar versão da imagem, chaves atuais e anteriores no cofre, e inventário de filas e eventos em trânsito.

Restaurar em ambiente sem saída externa. Usar RESTORE VERIFYONLY, RESTORE DATABASE WITH MOVE e NORECOVERY, aplicar diferenciais e logs até o mesmo STOPAT, finalizar WITH RECOVERY e executar DBCC CHECKDB. Não usar REPLACE no banco ativo. Conferir por unidade os protocolos, chaves externas, campanhas, anexos decifrados e atribuições. Comparar o último evento recuperado com o corte e medir o tempo desde a indisponibilidade até a retomada validada. Confirmar que a imagem anterior entende o esquema.

Redis não é transacional com SQL. Recuperar a persistência em instância segregada, invalidar sessões e caches antigos, manter jobs em quarentena e conciliar com send_attempts, painel_envios, recibos do provedor e mensagens antes de reconstruir pendências. Distinguir tentativas em andamento de envios nunca iniciados. Conferir também as integrações externas sem reimportar em duplicidade. Validar a retomada e o rollback em ambiente semelhante ao real antes do go-live.

## Numeração de contatos e atendimentos

A migração `2026_12_21_000013_business_codes` complementa o esquema histórico de `database/nexo-schema.json`. Mantém as chaves e vínculos internos. Cada unidade tem duas sequências independentes a partir de 1. A coluna `code` é BIGINT positiva e única por `scope_id` em cada tabela. Os registros antigos seguem `created_at` para contatos e `aberto_em` para protocolos, em ordem crescente, datas inválidas ou ausentes por último e desempate pelo ID em ordem binária.

1. Suspenda gravações, filas e agendador. Garanta reentrega dos webhooks durante a janela. Faça backup consistente e estime espaço para o log de transações. O preenchimento inicial bloqueia as tabelas.
2. Publique a versão compatível e rode `php artisan migrate --force` no ambiente de destino antes de liberar os processos. Confira `php artisan migrate:status`. Por unidade e tipo, compare contagem, mínimo, máximo e quantidade distinta. Logo após a migração, em tabelas não vazias, o mínimo é 1 e o máximo corresponde à contagem e ao contador.
3. Reinicie os processos com a nova versão. Toda inclusão, inclusive importação, deve passar por `Nexo::add` e `BusinessCode::insert`. A leitura com UPDLOCK e HOLDLOCK, o avanço de `nexo_code_counters` e a inserção participam da mesma transação. Rollback desfaz o incremento. Exclusão pode deixar lacunas permanentes. Nunca reduza o contador ao máximo dos registros restantes.
4. Para reverter antes da abertura, pare os processos, confirme que esta migração é a última e execute `php artisan migrate:rollback --step=1` junto com a reversão da aplicação. O down apaga os códigos e contadores. Após publicar códigos, preserve o mapa de unidade, tipo, ID e código e o último valor de cada contador em backup protegido. Reconcilie também os códigos emitidos após o backup antes de reabrir. Reexecutar o preenchimento isoladamente pode renumerar registros e reutilizar códigos.

A API representa códigos como texto decimal para preservar a precisão no navegador. Use `code` no recurso correspondente, `contactCode` e `protocolCode` nos filtros específicos. Nas rotas de detalhe, referências decimais representam o código da unidade. IDs internos continuam necessários para vínculos. O código não substitui autorização. No agendamento por **Código do contato**, importe CSV UTF-8 com código e nome opcional separados por ponto e vírgula. A seleção por `codes` só resolve contatos do público permitido. IDs externos de CRM continuam independentes.

## Passo 25 — Matrix → NEXO · 23/12/2026

**Evidência isolada.** PHP 8.4.28 e PHPUnit 12.5.48, comando `php vendor/bin/phpunit tests/Feature/MatrixImportTest.php --colors=never` em backend-laravel. Passaram 5 testes e 82 asserções com fixture sintética e destino em memória. Três contatos em lotes de dois e um, repetição sem inserção, divergências por falta, alteração e excesso, rollback lógico e falha de lote. Conferência estática de campos, sem aplicar DDL. Nenhuma conexão a dados reais.

**Homologação integrada BLOQUEADA.** Faltam exportação Matrix homologada, credenciais e banco isolados, antivírus real, janela de manutenção, backup e prova de restauração. O teste em memória não comprova execução do adaptador SQL Server. Sem autorização de produção. [Roteiro e limites](MATRIX-MIGRACAO.md) e [matriz por módulo](PARIDADE-MATRIX.md).

## Login único e administração de empresas

Antes de publicar, faça backup, restrinja o acesso durante a atualização e confira os administradores cadastrados. A migração 000023 encerra as sessões antigas na próxima requisição. Com uma única empresa cadastrada, vincula os donos existentes a ela. Com várias empresas, o operador ITWAN deve revisar cada vínculo pendente antes de reabrir o acesso.

Na pasta backend-laravel, após conferir o banco de destino e as migrações pendentes, execute com PHP 8.4:

```sh
php artisan migrate:status
php artisan migrate
php artisan nexo:platform-user operador@example.org "Operador ITWAN"
```

Substitua o e-mail de exemplo por uma identidade exclusiva do operador. O comando solicita a senha em modo oculto e aplica a política de senhas do NEXO. O login comum abre automaticamente Empresas e acessos para esse operador. O painel permite criar empresas, vincular administradores pendentes, criar ou editar logins administrativos, suspender ou reativar administradores e conectar o Meta Business por unidade. O administrador da empresa cria agentes, supervisores e perfis e associa os serviços. A suspensão afeta todas as empresas da identidade e invalida suas sessões. Operadores ficam fora da lista de contas de clientes. A administração do Horizon via navegador fica bloqueada porque reúne tarefas de múltiplas empresas.

Para validar, entre com um administrador de cada empresa e confirme que a rede só lista as unidades da empresa correta. Confira os serviços de cada supervisor. Execute a suíte PlatformTest em tempdb isolado. Para reverter, mantenha o acesso restrito e restaure a versão anterior e seu backup correspondente. A versão anterior concede acesso global aos donos e exige nova revisão antes da reabertura.
