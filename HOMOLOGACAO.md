# Homologação do NEXO

## Resultado da validação atual — 23/12/2026

Base local `99f2f69` com as alterações de unificação e migração reproduzível. A rodada anterior teve 132 testes e 1.708 asserções. O Padrão Leal Moreira passou do rascunho 124 à primeira publicação ativa, v125. Os 124 rascunhos originais permanecem intactos. Três classificações preservadas. Nenhum canal existente na unidade local. [Backup, comportamento e reversão](backend-laravel/FLUXOS.md).

| Verificação local | Resultado |
|---|---|
| `npm run typecheck` e `npm run build` | Ambos passaram |
| `npm run smoke` | Playwright 10/10 |
| `php vendor/bin/phpunit --fail-on-skipped` | PHP 8.4.28 com ext-zip, SQL Server tempdb, 137 testes, 1.772 asserções e zero skips em 6 min 50 s |
| `php vendor/bin/pint --test` | Passou |
| `composer validate --strict` | Manifesto válido. Auditoria Composer sem avisos na rodada anterior |
| `npm audit --audit-level=high` | Zero vulnerabilidades |
| `git -c core.safecrlf=false diff --check` | Passou |

O dry-run de `nexo:flow-migrate-leal` encontrou a revisão 125, sem mudanças ou publicação prevista na unidade local. A aplicação ocorreu apenas em base sintética. Os testes cobriram confirmação do plano, backup cifrado verificado por leitura, criação sem fluxo prévio, serviços ausentes, duplicados ou divergentes, mapeamento, idempotência e preservação de vínculos WhatsApp, Instagram e Webchat. O teste Inbox → Engine → adaptador simulado repetiu quatro entradas e verificou quatro respostas, uma sessão e transferência para CX. Também foram validados horário, fila sem fluxo e restauração de versão publicada. A restauração mantém os contadores de IDs avançados. Não houve disparo externo. Faltam canais de homologação, validação assistida dos textos e decisões sobre CPF, contratos, consulta de empreendimentos e Dialogflow. Os resultados de CI abaixo são anteriores a esta mudança.

## GitHub Actions em Linux — 23/12/2026

No commit `99f2f69`, os seis jobs de push e do PR #1 passaram. No push, Playwright passou em 10 de 10 testes e PHPUnit registrou 131 testes e 1.692 asserções sem skips. [Correções e evidências do CI](docs/FRONTEND-CI.md#correcoes-ci). A homologação externa continua separada.

## Histórico da validação local em Windows — 23/12/2026

Base `c7da998`, com as alterações locais. Data do laboratório Windows. A validação é local, com SQL Server em `tempdb`, dados de teste e disparos desativados.

### Evidência histórica da base c7da998

| Diretório | Comando | Resultado |
|---|---|---|
| Raiz | `npm run typecheck` | Passou |
| Raiz | `npm run build` | Passou |
| Raiz | `npm run smoke` | Playwright 10/10 |
| backend-laravel | `php vendor/bin/phpunit --display-skipped` | 112 testes, 1.495 asserções, nenhum skip |
| backend-laravel | `php vendor/bin/pint --test` | Passou no backend completo |
| backend-laravel | `composer validate --strict` | Passou |
| backend-laravel | `composer audit` | Nenhum aviso após atualizar OpenSpout de 4.33.0 para 5.16.2 ([GHSA-84qc-g7hh-cwgg](https://github.com/openspout/openspout/security/advisories/GHSA-84qc-g7hh-cwgg)) |
| Raiz | `npm audit` | 0 vulnerabilidades |
| Raiz | `git -c core.safecrlf=false diff --check` | Passou |

O editor exige HSM de marketing aprovado e sincronizado na linha para salvar e revisar. A mensagem é somente leitura. Rascunhos antigos de texto livre exigem seleção de HSM para novo salvamento. O teste de campanha em `smoke/hsm.spec.mjs` verifica o bloqueio inicial e a prévia após selecionar o modelo.

### Ambiente e bloqueios

Nenhum dos nove gates ficou bloqueado. O perfil local de PHP 8.4.28 já continha `extension=zip`. Para reproduzir no PowerShell deste laboratório, em `backend-laravel`, com SQL Server local de teste e autenticação integrada:

```powershell
$env:PHPRC = Join-Path $env:LOCALAPPDATA 'ITWAN/Nexo/php84'
$env:Path = "$env:TEMP/nexo-hsm-tools/node_modules/@ffprobe-installer/win32-x64;$env:LOCALAPPDATA/Microsoft/WinGet/Packages/PHP.PHP.8.4_Microsoft.Winget.Source_8wekyb3d8bbwe;$env:Path"
$env:DB_USERNAME = 'null'
$env:DB_PORT = 'null'
$env:DB_HOST = 'localhost'
$env:DB_TRUST_SERVER_CERTIFICATE = 'true'
$env:NEXO_ALLOW_DISPATCH = 'false'
$env:NEXO_ALLOW_CAMPAIGNS = 'false'
php --ri zip
php vendor/bin/phpunit --display-skipped
```

Houve timeouts temporários no Packagist. A resolução usou metadados locais, o pacote foi baixado e a auditoria final foi online. Na instalação Windows foram dispensadas somente as extensões Unix pcntl e posix do Horizon, com scripts desativados. Os workers Linux e integrações reais continuam fora desta rodada.

### Evidências históricas

A rodada anterior informada registrou 112 testes, 1.491 asserções e um skip em `tests/Feature/AudienceTest.php:125` por ausência de ZipArchive. A leitura XLSX ficou sem cobertura naquela execução. O Pint falhava em `app/Services/Flows/Graph.php`. A correção importou ValidationException com `use` e manteve a mesma classe. Os números nas etapas abaixo pertencem às respectivas rodadas anteriores.

---

## Verificação de uma cópia limpa

1. Execute a instalação e os testes do [README](README.md) com SQL Server exclusivo de desenvolvimento. Confira os códigos de saída de npm, Composer, Pint e PHPUnit.
2. Confira se `git status --short` continua vazio após gerar os arquivos locais. Não inclua bancos, tokens, chaves ou arquivos de clientes.
3. Execute na raiz os comandos abaixo em um host Docker com Bash. O teste de inicialização usa uma chave descartável e não exige acesso a canais externos.

```sh
docker build -t nexo-local .
docker run -d --name nexo-check -p 127.0.0.1:8184:80 \
  -e APP_KEY="base64:$(openssl rand -base64 32)" \
  -e APP_ENV=production -e APP_URL=https://nexo.invalid -e NEXO_TRUSTED_PROXIES=127.0.0.1 -e SESSION_DRIVER=array -e CACHE_STORE=array -e QUEUE_CONNECTION=sync nexo-local
docker exec nexo-check curl --retry 15 --retry-connrefused --retry-delay 2 -fsS http://127.0.0.1/up
test "$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8184/up)" = 404
docker exec nexo-check curl -fsS -H 'Host: nexo.invalid' -H 'X-Forwarded-Proto: https' http://127.0.0.1/
docker logs nexo-check
docker rm -f nexo-check
```

## Antes da liberação

- Valide em Linux a persistência do Redis, a execução das filas no Horizon e o recebimento de eventos pelo Reverb.
- Confira o acesso de administrador, supervisor e agente em duas empresas e serviços distintos.
- Use apenas contas de homologação para WhatsApp, Instagram, Webchat, CV CRM, Sienge e Dialogflow. Mantenha disparos e campanhas desativados até autorização específica.
- Registre a revisão do Git, o ambiente, o resultado e as falhas sem dados pessoais ou segredos. Não confunda o teste de inicialização da imagem com a homologação dos canais.

## Parecer da revisão em 20/12/2026

**NO-GO para produção e para dados reais de MMI e Leal Moreira.** Liberado tecnicamente apenas para ensaios isolados com dados fictícios. [Achados, métricas e recuperação](backend-laravel/PRONTIDAO.md). A imagem de verificação usa production com chave descartável e simula o proxy em loopback. A implantação real exige HTTPS.

| Integração | Evidência disponível | Condição de aceite ainda pendente |
| --- | --- | --- |
| SQL Server | Parcial. SQL Server Developer local, migrações, concorrência, backup e restauração física | Repetir com TLS validado, usuário mínimo, volume, versão e isolamento reais |
| Redis e Horizon | Falhou a conexão local com Redis. Docker e WSL indisponíveis | Redis com persistência, autenticação, monitoramento, reinício de workers, teste de queda e recuperação |
| Reverb e Webchat | Parcial. Testes de sessão, mídia e origem. Ensaio anterior de reconexão local com Chrome e mensagens simuladas | WSS no domínio permitido, CORS, reconexão, dois visitantes e rejeição de outro domínio |
| WhatsApp e HSM | Assinatura, simulação de envio, atribuição e recibos em testes | Linha de homologação, opt-in, template aprovado, entrega, leitura, resposta, atendimento, encerramento e opt-out |
| Instagram | Testes simulados de perfil, leitura e mídia | Conta de teste, OAuth/permissões, webhook da conta correta e renovação |
| CV CRM | Contrato simulado, falha transitória e importação por serviço. Sem homologação externa | Importar lead fictício duas vezes, conferir deduplicação, autorização e unidade |
| Sienge | Consulta simulada e vínculo filtrado. Sem homologação externa | Conferir contrato fictício e bloquear acesso cruzado de empresa e de serviço |
| Dialogflow | Intenção e timeout simulados com token de teste em cache. Sem homologação externa | Validar intenções, fallback, indisponibilidade, transbordo e horário de atendimento |

Para cada integração registrar ticket, data UTC, ambiente, versão da imagem, cenário, responsável, resultado esperado e observado, ID sintético e evidência sem conteúdo de cliente. Não anexar arquivos de ambiente, URLs assinadas, headers, dumps ou tokens.

## Checklist para ativação

- [x] Conferir bloqueios de envio e campanha, construir a interface e verificar o código com testes locais.
- [x] Realizar ensaio SQL isolado com carga sintética e restauração para outra base.
- [ ] Congelar revisão e imagem reproduzíveis. Validar Docker, TLS, proxies permitidos, Redis, Horizon, Reverb, monitoramento e alertas na infraestrutura alvo.
- [ ] Aprovar a matriz por empresa e serviço para administrador, supervisor e agente. Validar uma conta real de teste de cada perfil contra as duas empresas. O administrador dono tem acesso global por desenho.
- [ ] Concluir a tabela acima. Aprovar RPO, RTO, vazão, latência e teste prolongado com o pico comercial previsto, incluindo falhas de provedor e filas.
- [ ] Validar retenção, antivírus, rotação de segredos e recuperação com dados anonimizados, conciliando envios e verificando mídia.
- [ ] Formalizar aceite do responsável de TI, segurança, operação de cada empresa e responsável pelo rollback. Registrar nomes, janela, ticket e versão. **Aprovações pendentes.**

## Ativação gradual proposta

1. Isolar a implantação piloto, sua base, filas, contas e credenciais das duas empresas. As flags são globais. Não usar uma instância compartilhada para liberar somente uma empresa. Travar saída no provedor ou firewall até o piloto. Bloquear lotes anteriores, verificar agendamentos vencidos e impedir que dois sistemas consumam o mesmo webhook.
2. Iniciar com NEXO_ALLOW_DISPATCH=false e NEXO_ALLOW_CAMPAIGNS=false. Conferir webhooks, filas e histórico. Webchat continua publicando localmente. Essas flags não desativam consultas, testes de credenciais ou outros conectores.
3. Após autorização, habilitar somente DISPATCH no piloto de teste. Incluir apenas números internos com consentimento. Revisar também modelos de utilidade, que dependem de DISPATCH. Validar agente, mídia e respostas na mesma linha.
4. Habilitar também CAMPAIGNS apenas após aprovar lista, remetente e conteúdo. Proposta de lotes de 1, 10 e 50, com conciliação e aceite entre lotes. Não aumentar volume se houver falhas desconhecidas, atraso crescente ou divergência de atribuição.
5. Aplicar cada alteração na fonte de configuração e recriar processos web, scheduler e Horizon com o mesmo ambiente. Regerar cache de configuração se utilizado. Confirmar as duas flags efetivas em cada processo sem imprimir o ambiente. Uma edição em disco não interrompe jobs já iniciados.

## Rollback

1. Em caso de vazamento, duplicidade, canal errado, falha de conciliação ou perda de fila, parar a expansão imediatamente. Bloquear saída no provedor ou rede, pausar scheduler e Horizon, desativar ambas as flags e recriar processos. Resguardar eventos de entrada em armazenamento durável ou retornar indisponibilidade para reentrega quando suportada.
2. Registrar horário de corte, IDs internos, lotes e trabalhos em trânsito. Salvar backup do estado atual e logs sanitizados. Preservar filas em quarentena. Não executar retry geral, flush do Redis, migrate:fresh ou rollback destrutivo.
3. Repor imagem e configuração anteriores se compatíveis com o esquema. Em caso de corrupção, restaurar cópias paralelas conforme MIGRACAO.md. Após conciliar, apontar aplicação para o conjunto validado. Manter a origem intacta até o aceite.
4. Testar login, isolamento, protocolos, anexos, recebimento e relatórios com saída bloqueada. Reprocessar só itens comprovadamente ausentes, preservando os IDs. Envios de resultado incerto exigem conferência no provedor. Uma mensagem já entregue não pode ser desfeita por restauração.
5. Registrar perda, tempo de indisponibilidade, aprovação e causa. Retomar pelo primeiro lote apenas com autorização renovada.

## Disparo HSM — validação complementar do Passo 8

Executar em `backend-laravel` com ambiente local de teste, SQL Server local e autenticação integrada. O laboratório exige permissão para criar e excluir suas próprias bases descartáveis. Usa dados sintéticos, HTTP simulado e bloqueio de chamadas externas.

```powershell
php vendor/bin/phpunit
php vendor/bin/pint --test
./tests/ops/lab.ps1 -CampaignRace -Rcsi ON
./tests/ops/lab.ps1 -CampaignRace -Rcsi OFF
```

- [x] Concorrência com dois processos e recuperação de deadlock com RCSI ligado e desligado. Uma chamada simulada por envio disputado em cada modo. Resposta 504 permanece em revisão.
- [x] Fila simulada com 1.400 jobs, limite de publicação, perda de lock, recuperação de tentativa e execução idempotente da reconciliação. Ver [evidências e prazos](backend-laravel/PRONTIDAO.md).
- [ ] Validar Redis e cache compartilhado. O teste local de Redis falhou. Repetir em homologação isolada com o broker real e dois workers Horizon, Meta simulada e saída externa bloqueada. Registrar fila inicial, pico, p95, tempo de drenagem, quantidade por ID e estados finais.
- [ ] Interromper o broker durante a publicação e matar um worker após o commit. Verificar recuperação da reserva sem tentativa e revisão do resultado incerto. Repetir o comando duas vezes e confirmar zero correções na segunda execução em estado estável.

### Implantação e retorno

1. Manter `NEXO_ALLOW_DISPATCH=false` e `NEXO_ALLOW_CAMPAIGNS=false`, pausar o scheduler, drenar ou isolar a fila antiga, encerrar os workers e salvar o ponto de recuperação. Evitar versões mistas.
2. Aplicar a migration `2026_12_20_000011_campaign_reservations`, publicar o código e renovar o cache de configuração. Rodar `php artisan nexo:campanhas-reconciliar` duas vezes. Conferir itens em revisão com evidência da Meta sem divulgar dados de contato. Não executar retry em massa.
3. Reiniciar workers e scheduler com as flags desligadas. Conferir a execução por minuto e as contagens. Só liberar um lote controlado após o ensaio pendente e aprovação operacional. O limite de fila controla novas publicações, sem interromper jobs já publicados.
4. Para voltar, bloquear os envios, parar scheduler e workers, preservar a fila isolada e reconciliar os itens em trânsito após o prazo. Preferir manter as colunas aditivas. Se for necessário reverter a migration, confirmar que é a última aplicada e executar seu rollback isolado. A reversão coloca reservas enfileiradas em revisão. Restaurar a versão compatível sem reintroduzir jobs antigos. Conferir novamente os resultados incertos antes da retomada.

## Preparação do ambiente controlado

Na raiz, copie [o modelo](backend-laravel/.env.production.example) para `backend-laravel/.env.production` somente no servidor. Preencha os campos vazios, substitua os domínios de exemplo e restrinja a leitura do arquivo. Não registre o conteúdo do ambiente, a saída expandida do Compose ou URLs assinadas.

- Defina APP_KEY estável, APP_URL e NEXO_PUBLIC_URL com HTTPS canônico, APP_ENV=production e APP_DEBUG=false. Configure DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME e DB_PASSWORD para SQL Server com certificado confiável. Mantenha DB_ENCRYPT=yes e DB_TRUST_SERVER_CERTIFICATE=false.
- Defina NEXO_REDIS_PASSWORD no arquivo usado na interpolação do Compose. O Compose configura sessão, cache e filas. Defina REVERB_APP_ID, REVERB_APP_KEY, REVERB_APP_SECRET, REVERB_ALLOWED_ORIGINS e NEXO_WS_URL com WSS. As variáveis opcionais de Meta, CV CRM, Sienge e Dialogflow ficam apenas no servidor.
- NEXO_TRUSTED_PROXIES recebe o IP ou CIDR restrito do salto que chega ao PHP. Sem lista, cabeçalhos encaminhados são ignorados. A configuração rejeita curingas e redes /0. Mantenha NEXO_TRUSTED_HEADERS=for,proto. Só inclua port se o proxy definir a porta canônica. A aplicação ignora X-Forwarded-Host. Restrinja a porta de origem ao proxy e configure-o para substituir os cabeçalhos do cliente. Se houver Cloudflare, primeiro valide o remetente e resolva o IP no gateway.
- No proxy TLS, bloqueie /up e encaminhe Host canônico, X-Forwarded-Proto=https e X-Forwarded-For com o endereço real já validado. O healthcheck usa GET local de 127.0.0.1 para 127.0.0.1 sem cabeçalhos encaminhados. Esse teste verifica o processo web, não o estado do SQL Server ou do Redis.
- Execute `./production.ps1 config --quiet` ou `docker compose --env-file backend-laravel/.env.production config --quiet` com Compose 2.24 ou superior. O script interrompe o processo se faltar o arquivo. Não ativar NEXO_ALLOW_DISPATCH ou NEXO_ALLOW_CAMPAIGNS.
- Antes de receber anexos, aplique a migration `2026_12_20_000012_media_outbox`. Para reverter, suspenda a entrada e drene a tabela. Se houver pendências, o rollback é bloqueado. Preserve APP_KEY e chaves anteriores até concluir a recuperação.

### Credenciais e serviços

Para CV CRM e Sienge, use NEXO_CONNECTOR_SECRETS com JSON indexado por unidade e destino. O caminho é `units.<unidade>.services.<serviço>` ou `units.<unidade>.default`. Cada objeto contém as chaves ITWAN exibidas na configuração, incluindo TENANT. A configuração específica prevalece em bloco. Migre chaves planas desses dois conectores antes da publicação, pois só funcionam fora de produção. Os demais consumidores dessa variável continuam com suas chaves próprias. Valide o domínio contra TENANT e confirme o serviço no painel. GET de consulta admite uma repetição em erro de conexão, 502, 503 ou 504. Credenciais inválidas exigem correção.

Em NEXO_DIALOGFLOW_FILES, a chave da unidade aponta para o arquivo de conta de serviço ou um objeto com caminhos por ID de serviço e `default`. Monte os arquivos somente para leitura, fora do diretório público, nos processos que usam a integração. Confira o projeto no painel. Triagem sem serviço usa o padrão da unidade. O POST detectIntent não é repetido após timeout. A triagem local permanece disponível.

### Evidências e próximas verificações

- [x] Testes PHP para proxy autorizado e desconhecido, host, HTTPS, /up, limites, Retry-After, logs e alertas de fila, CORS de erro, reconexão e recibos repetidos. Ver [resultados técnicos](backend-laravel/PRONTIDAO.md).
- [x] Na raiz, `npm run typecheck`, `npm run build`, `npx playwright install chromium --only-shell` e `npm run smoke`. No Linux do CI, instalar também as dependências com --with-deps. O teste usa a UI compilada e intercepta a API.
- [x] Em backend-laravel, `python tests/ops/reverb-smoke.py` com PHP 8.4 e websockets 15 a 17. Conexão local efêmera e ping/pong. Backup e restore SQL repetidos com o laboratório sintético.
- [ ] Executar os workflows no Linux. O CI inclui auditorias, smoke de imagem production e ensaio Redis/Horizon com 1.400 jobs sintéticos e disparos bloqueados. Esse ensaio verifica a drenagem sem consultar a Meta. Continuam necessários o teste de interrupção, a persistência e a carga com processamento completo.
- [ ] Validar proxy TLS e WSS reais, distribuição dos IPs sob NAT, alarmes entregues ao plantão, autenticação e telas com API real isolada, integrações externas, varredura de anexos e recuperação conjunta. Preservar os critérios de aprovação e rollback das seções anteriores.

## Códigos numéricos por unidade

- [x] SQL Server isolado com dois processos simultâneos e 25 pares por processo. Executar em `backend-laravel` com `.\tests\ops\lab.ps1 -CodeRace -Rcsi ON` e repetir com `-Rcsi OFF`. Ambos produziram os códigos de 1 a 50 em cada sequência, sem duplicatas.
- [x] Chromium com API simulada via `npm run smoke` após o build. Filtro do histórico, códigos de contato e protocolo e leitura do arquivo CSV baixado sem identificadores internos nas colunas exportadas.
- [x] Cobertura automatizada de criação manual, mesa, webhook simulado, leads, importação em lote, seleção de campanha, unidades independentes, rollback, exclusão e preenchimento determinístico.
- [ ] Antes da implantação, ensaiar com cópia representativa da base de destino, medir bloqueio e conferir amostras de históricos e campanhas antigas. Seguir [procedimento de migração](backend-laravel/MIGRACAO.md). Nenhum disparo real é necessário.

## Motor de fluxos do NEXO

- [x] Banco isolado. Migração, reversão e reaplicação preservando protocolos. Dois processos sobre a mesma mensagem, em SQL Server com RCSI ligado e desligado, produziram um recibo e uma sessão por execução. Repetir com `tests/ops/lab.ps1 -CodeRace -Rcsi ON` e `OFF` em backend-laravel.
- [x] Testes PHP com requisições externas simuladas. Cobertura dos três canais, URA, erro e timeout, versão fixada, fallback por inativação, redirecionamentos, horários, retorno de pendência, capacidade, modelo UTILITY e rejeição de catálogo desatualizado. Conferir `tests/Feature/FlowEngineTest.php`.
- [x] Typecheck, build e smoke geral do Chromium com API simulada. O smoke cobre autenticação e navegação. O seletor de fluxo ainda precisa de conferência visual nos três canais.
- [ ] Em homologação, configurar ao menos um serviço ativo na unidade e testar a jornada real com scheduler e workers. Monitorar sessões vencidas, fila humana e avisos fora do horário.
- [ ] Conferir paridade com atendimento anterior, principalmente intenções na primeira mensagem, empreendimentos e textos personalizados. Confirmar as hipóteses de voz, retenção, fim e finalização com o responsável da operação antes de desativar o legado.
- [ ] Validar a entrega do HSM aprovado em linha controlada e o comportamento do canal ao expirar a janela. Nenhum envio externo fez parte dos testes.

O [contrato do motor](backend-laravel/FLUXOS.md) descreve os limites, o procedimento de importação e o recuo.

## Editor de fluxos · Passo 13

- [x] `npm run typecheck`, `npm run build` e `npm run smoke`. Dois cenários Playwright aprovados na interface construída, em Chromium com API simulada e chamadas externas bloqueadas.
- [x] No editor, arrastar mensagem e URA, conectar início, opção, inválido e tempo de espera, alterar o destino no painel, conferir rótulo, editar decisão, duplicar por teclado, desfazer, refazer, copiar, colar, agrupar, ajustar zoom, salvar, reabrir e comparar a definição inteira. Publicar, simular transferência, criar segundo fluxo pelo modelo imobiliário e vincular o primeiro no formulário Webchat.
- [x] `php vendor/bin/pint --test` e `php vendor/bin/phpunit --no-progress` no backend. 62 testes, 835 asserções. Casos incluem conflito de revisão, restauração como rascunho mantendo publicação, limites de referência, variáveis e sinônimos, rejeição de ciclo fechado, opções da URA, arquivo PNG cifrado, rejeição de SVG e destino sem publicação.
- [x] Leitura local do catálogo administrativo das duas unidades sem alterar dados. A interface compilada respondeu HTTP 200. Não houve mensagens para clientes reais.
- [ ] Em unidade isolada, abrir duas sessões de administrador no navegador com API Laravel real, validar conflito de gravação e recuperar uma versão anterior. Conferir exportação e importação com arquivo de cabeçalho na unidade de destino.
- [ ] Conferir visualmente os três formulários de canal com uma publicação ativa e depois inativa, incluindo o aviso de utilização. Ensaiar botões, pesquisa e retorno para fila apenas em linhas de teste autorizadas. Confirmar armazenamento compartilhado e restauração de imagens. Não habilitar produção com base apenas nos mocks.

A referência funcional e as hipóteses estão em [FLUXOS.md](backend-laravel/FLUXOS.md).

## Componentes avançados de fluxos · Passo 14

Ver [contratos e limites do editor e do motor](backend-laravel/FLUXOS-AVANCADOS.md). Sem alteração de esquema. Não houve envio externo nem alteração das flags do ambiente.

- [x] PHP 8.4.28 e SQL Server tempdb isolado. `php vendor/bin/phpunit` passou com 70 testes e 930 asserções. AdvancedFlowTest inclui 8 testes e 95 asserções com HTTP simulado e bloqueio de chamadas sem mock.
- [x] Coleta por webhook assinado com máscara, persistência cifrada, expurgo e simulação redigida. Upload vinculado ao protocolo e canal, arquivo inválido, isolamento, validações, expiração da espera e entradas inválidas.
- [x] Lista dinâmica congelada, precedência das decisões, categorização e auditoria, grupo visual, retorno, fim, navegação pelos cartões e indisponibilidade do catálogo. Teste do payload de catálogo com SKU e bloqueio após desvinculação.
- [x] `php vendor/bin/pint --test`, `npm run typecheck`, `npm run build` e `npm run smoke` passaram. Playwright executou dois cenários com API simulada. O editor incluiu seleção de regex, segunda regra, segunda página de cartões e catálogo desabilitado.
- [ ] Confirmar estoque, SKU, WABA e permissões com conta de teste autorizada. Validar botões, anexos e alternativas textuais nos clientes reais dos três canais. Catálogo permanece desligado.
- [ ] Validar em homologação o processamento assíncrono de anexos, expiração das URLs, execução diária do expurgo e política de retenção de mídias e backups. Confirmar a sincronização da fonte administrativa de opções.
- [ ] Validar com a operação as hipóteses de contador, retorno sequencial e grupo visual. Voz, consulta livre de API e carrossel nativo não fazem parte desta implementação.

## Conexões e integrações · Passo 15

Consulte [contratos e configuração](backend-laravel/FLUXOS-INTEGRACOES.md). Testes locais em PHP 8.4.28 com SQL Server tempdb, transportes substituídos e nenhum envio externo. Sem ativação das integrações no ambiente.

- [x] PHPUnit completo com 76 testes e 1.130 asserções. FlowIntegrationTest com 6 testes e 200 asserções.
- [x] REST, bot, MySQL, Sheets e Genesys com sucesso, falha, timeout, retorno inválido e mapeamento. Dialogflow ES simulado com contexto e baixa confiança. Saída local para erro e Code recusado.
- [x] Controle administrativo, escopo de unidade, armazenamento cifrado, proteção de segredos no JSON e em erros, POST com chave, espera assíncrona, filtro de IPs, tamanho de resposta, repetição somente de GET e planos MySQL parametrizados.
- [x] Pint, typecheck, build e dois cenários Playwright com APIs simuladas. Verificados descarte de credencial, botão Code e seletor de idempotência.
- [ ] Validar DNS e TLS em ambiente restrito, tempo de retomada do scheduler e falhas depois de gravação externa. Verificar deduplicação no provedor.
- [ ] Instalar pdo_mysql em homologação e validar certificado, permissões e timeout. Manter escrita bloqueada até autorização.
- [ ] Validar Sheets e Dialogflow com credenciais de teste, escopos mínimos e renovação de token. Homologar o gateway genérico e eventual uso de voz.
- [ ] Homologar Genesys Mobile Service com o fornecedor.

O conector de IA generativa foi retirado após a rodada histórica. Nenhum provedor substituto foi habilitado. Ao atualizar, recarregue a configuração e reinicie os workers. Revise versões com componentes indisponíveis antes de reativar seus fluxos. Conexões antigas ficam ocultas e bloqueadas, com os dados originais preservados.

## Passo 16 · Emulador

- [x] PHPUnit completo em SQL Server isolado com 78 testes e 1.202 asserções. Testadas opções, inválido, timeout, relógio dentro e fora do horário, transferência e isolamento. REST simulado com sucesso, erro, timeout e mocks desligados, sem invocar o transporte. Verificada ausência de novos protocolos, mensagens e sessões.
- [x] Pint, TypeScript, build e dois cenários Playwright aprovados. A UI com API simulada percorreu as quatro abas, trocou o canal, alterou o status de 200 para 503, repetiu a conversa e baixou nexo-trace.json.
- [ ] Homologar os fluxos da empresa com responsáveis pelos serviços. A emulação mostra destino previsto e não reserva agentes nem valida entrega de canal. Ver [diferenças em relação ao Matrix](backend-laravel/FLUXOS.md).

## HSM com mídia — 21/12/2026

PHP 8.4, SQL Server de teste, PHPUnit com 85 testes e 1.266 asserções aprovados. TemplateMediaTest cobre 7 cenários com 64 asserções, incluindo MP4 com ffprobe temporário, autorização, amostra, cache, link assinado, rejeição e suspensão após agendamento. Meta simulada com Http::fake. Pint, typecheck e build aprovados. Dois testes Playwright de navegação passaram, sem cobertura visual específica do formulário HSM.

Pendente antes de liberar: migrar base de destino com backup, instalar ffprobe local nos workers, validar imagem Docker e proxy, carga com PDF de 100 MB, política de antivírus e retenção, testar criação e entrega em linha isolada autorizada. Manter flags de disparo e teste desligadas. Ver META-TEMPLATES.md em backend-laravel. Sem autorização de produção.

## Calendário e expediente

- Fazer backup de nexo_settings e da chave. Aplicar 000016_calendar com gravação de horários suspensa. Datas string passam a exceções fechadas. A leitura aceita os dois formatos. O rollback converte datas fechadas em strings e preserva regras avançadas que o código antigo não interpreta. Antes de retornar à aplicação anterior, restaurar a configuração compatível do backup.
- Conferir em Grupos de horário o fuso da unidade, o grupo padrão e as exceções migradas. Testar como administrador e conferir a auditoria nx_hours_audit_*. Confirmar com a operação se agentes de plantão podem assumir conversas enquanto a triagem informa serviço fechado.
- Homologar em navegador a alteração de fuso e a abertura da fila com scheduler ativo, atendimento já atribuído, notificação de próxima abertura e SLA atravessando feriado. Conferir mensagens personalizadas de ausência que mencionem horários fixos. Validar a precedência em uma conta Matrix autorizada antes de declarar paridade.

Verificação local do calendário com PHP 8.4 e SQL Server de teste. PHPUnit passou com 90 testes e 1.295 asserções, incluindo 5 testes de calendário com 29 asserções. Pint, typecheck e build aprovados. Sem migração da base operacional ou homologação em navegador.

## Presença, supervisão e capacidade

- SQL Server de teste com cinco testes de presença e 39 asserções. Verificados pausa e expiração, perda de sinal, suspensão e liberação, restrição entre contas e serviços, capacidade zero, limite por minuto, revisão desatualizada, auditoria e permissões de atendimento.
- Concorrência executada com APP_ENV=testing e php tests/ops/agent-race.php em tempdb, tabelas temporárias com prefixo aleatório e chave descartável. Dois processos disputaram a única vaga. Uma conversa foi atribuída. O ensaio valida a reserva transacional, sem simular carga de produção.
- Homologar com duas sessões reais, troca de turno e queda de conexão. Conferir notificações, revisão simultânea e políticas de retenção de motivos de pausa. Conferir a restrição do painel de campanhas para supervisores vinculados a linhas específicas antes de implantar.

Verificação da gestão de agentes em 22/12/2026. Suíte completa com 95 testes e 1.335 asserções aprovados, Pint, typecheck e build aprovados. Dois testes de fumaça Playwright passaram, incluindo suspensão no monitoramento administrativo com API simulada. O teste de códigos agora registra disponibilidade durante turno válido antes da abertura manual. O ensaio separado de concorrência no SQL Server confirmou uma vaga ocupada entre dois processos. Sem disparos reais.

## Serviços, fila e SLA

- Antes da atualização, salvar backup, pausar workers e alterações cadastrais. Aplicar 000017_service_order, comparar a numeração dos serviços e o CSV por unidade. O rollback restaura os valores salvos apenas se o número atribuído pela migration continuar inalterado. Não há renumeração de PKs.
- SQL Server local com registros sintéticos de ordem nula, zero e duplicada. Conferidos rollback, distribuição da conta e serviço, prioridade de retorno, carteira fixa, turno fechado, pendência e retomada, bloqueio de transferência e de encerramento incompleto. Com meta de cinco minutos, 299 segundos ainda não violam o SLA, 300 registram a violação e 360 registram o alerta de seis minutos. A pendência expirou no décimo minuto mesmo com os eventos. Reexecução sem eventos duplicados.
- Dois processos disputaram a mesma vaga no ensaio de reserva em tempdb. Um foi aceito. O teste de retomada da fila usa nova instância sobre dados persistidos. Não houve encerramento forçado de worker nem carga prolongada com Horizon.
- Validar em homologação a distribuição de várias equipes, os prazos reais do scheduler e a ordem de entrega de mensagem final e pesquisa. Medir a varredura de SLA com muitos protocolos abertos. O tamanho de lote limita a distribuição, não a verificação de expiração.

Validação local de serviços em 22/12/2026. PHPUnit passou com 98 testes e 1.356 asserções. Pint, typecheck, build e git diff --check passaram. Playwright passou nos dois cenários com API simulada. A tela de serviços mostrou atrasos, as nove abas sem transbordamento no tamanho testado e o campo de SLA acessível. Sem migração da base operacional ou envio real.

## Volume e recuperação da mesa

- SQL Server tempdb com 1.400 protocolos sintéticos na unidade. Página padrão de 50, contagem geral, interseção vazia entre páginas 1 e 2, última página, pesquisa e canal, não lidos, separado um encerrado e 1.399 abertos. Última página dos abertos com 49. Acesso ao arquivo administrativo negado ao agente.
- Teste de mídia com provedor simulado. A sessão da unidade de origem abriu o anexo e a mesma URL foi recusada após troca de unidade. Testes de recibos duplicados e fora de ordem mantidos.
- Playwright no build com API e WebSocket simulados. Queda do canal, bilhete indisponível, atualização por polling, recuperação, dois refresh consecutivos e uma única mensagem visível. Exportação de CSV com filtro de protocolo e verificação de escopo.
- Pendente em infraestrutura de homologação: medir latência p95, uso de memória e planos SQL com mensagens reais anonimizadas, vários agentes, exportação grande e filtro de atraso. Testar Reverb por proxy TLS, renovação dos links expirados e antivírus. O ensaio funcional com 1.400 registros não comprova capacidade de produção.

Resultado local da revisão da mesa. PHPUnit em PHP 8.4 e SQL Server com 99 testes e 1.376 asserções aprovados. Pint, typecheck, build e três testes Playwright passaram. Sem disparos reais.


## Interface administrativa em desktop

Executar na raiz `npm run typecheck`, `npm run build` e `npm run smoke`. Se 4196 estiver ocupada, definir NEXO_SMOKE_PORT com uma porta local livre. O cenário smoke/desktop.spec.mjs usa Chromium e APIs simuladas, sem gravar em contas reais.

- Conferir acesso exclusivo por e-mail e senha, recusa de conta inativa e encerramento de sessão.
- Percorrer as nove abas de Serviços com setas e Home, verificar foco visível e Tab para o formulário.
- Alternar entre listas da central, verificar conservação das edições e envio exclusivo de contactClasses ao salvar contatos.
- Conferir formulários de agentes, perfis, horários e contatos. Em Canais, verificar ativo sem conexão confirmada, abrir credenciais e acessar a autorização por teclado sem acioná-la.

As capturas em test-results/desktop-desktop-ITWAN-* são substituídas a cada execução. Os testes verificam geometria e foco, sem comparação automática pixel a pixel. Para validar no ambiente integrado, repetir com nomes longos, dados reais autorizados e os perfis da operação.

Verificação local concluída com typecheck e build aprovados, 6 de 6 testes Playwright passando. As verificações de layout cobriram 1024×768, 1440×900 e 1920×1080 com dados simulados.


## Templates HSM e prévia de campanhas

1. Rodar npm run typecheck, npm run build e npm run smoke na raiz. O arquivo smoke/hsm.spec.mjs usa respostas simuladas, bloqueia acesso externo e verifica os quatro cabeçalhos, variáveis, rodapé, respostas rápidas e arquivo recusado. Confere o cartão de documento também em 390 × 844.
2. Em Disparos agendados, conferir filtro por linha, imagem local, valor fixo e perda de compatibilidade do cabeçalho. Simular rejeição com a confirmação aberta e verificar bloqueio tanto do agendamento quanto da confirmação. Nenhuma aprovação real faz parte deste teste.
3. No backend, executar php vendor/bin/phpunit --filter "TemplateMediaTest|MarketingTest". Conferir proteção por unidade da consulta de prévia e validação real dos arquivos no servidor. Os bytes de vídeo e PDF do navegador simulam upload e não comprovam decodificação.
4. Em homologação assistida futura, validar sincronização, motivo de rejeição disponível, amostra aceita pela Meta e aparência nos aplicativos de destino. Não ativar disparos para executar a suíte local.

Resultado local de HSM e campanhas — typecheck e build passaram, Playwright 9/9 incluindo invalidação durante upload, PHPUnit de mídia e marketing 9/9 (121 asserções), Pint aprovado nos arquivos PHP alterados. Sem envio à Meta.


## Destinatários de campanhas HSM

Em ambiente isolado, habilite ext-zip, confirme a configuração de tamanho no PHP e aplique a migração 000018. Para o navegador use npm run typecheck, npm run build e npm run smoke. Para o SQL Server, use php vendor/bin/phpunit com a configuração de testes. Não execute campanhas de teste em uma fila compartilhada.

- Conferir a lista manual com DDI, espaços, quebras de linha, duplicados, DDI inválido e 1.400 números. Confirmar que o limite configurado rejeita excesso.
- Baixar CSV do HSM. Conferir telefone ou código, nome, variável adicional, erro por linha e ausência de consentimento. Testar XLSX com dados simples e fórmula bloqueada. A suíte usa arquivos sintéticos.
- Em cada conector, testar 28 páginas de 50 contatos, escopo do serviço e vínculo externo com respostas simuladas. Em homologação real ainda será necessário verificar paginação do tenant, credenciais, limites dos provedores e latência.
- Conferir a declaração desmarcada, exigir evidência para novos consentimentos, verificar descadastro e retirada antes da aprovação. Confirmar bloqueio de agente sem permissão e de outra unidade.
- Verificar reabertura do rascunho, valores cifrados, 1.400 alvos, 1.400 envios e 1.400 jobs em fila falsa. Executar um job com HTTP simulado e conferir o valor individual no payload. Não interpretar estes números como desempenho de entrega da Meta.
- Conferir os limites de 2 e 72 horas, resposta ambígua e reentrega. Conferir CSAT único após unificação e conservação das mensagens do protocolo.
- Antes do uso real, confirmar com o responsável pela autorização a referência, quem pode declarar em lote e a retenção dos documentos comprobatórios. Validar separadamente o teto de 5.000 e cópias divergentes. As provas de volume usam 1.400 registros.

Evidências históricas da seleção de destinatários

- SQL Server em tempdb com prefixo por teste, PHPUnit 112/112 e 1.495 asserções, memória de pico da suíte de 110 MB. Pint passou nos arquivos PHP tocados.
- Entrada manual, CV CRM e Sienge foram exercitados até 1.400 contatos por origem. CSV chegou à aprovação, 1.400 alvos, 1.400 envios e 1.400 jobs simulados. Um job foi conferido com HTTP falso. XLSX foi validado com arquivo pequeno e bloqueio de fórmula.
- Composer validate --strict e audit --locked passaram após atualização de league/commonmark para 2.11.1. A instalação local Windows dispensou os requisitos pcntl e posix do Horizon. Use o ambiente Linux com essas extensões para os workers.
- Para executar localmente com o perfil PHP ITWAN/Nexo, reinicie o servidor PHP após habilitar ZIP e upload_max_filesize de 5M. Em uma atualização de ambiente, instale o lock e aplique a migração antes de abrir o agendamento.
- Interface verificada com typecheck, build e Playwright 10/10. O fluxo de CSV valida o download, a declaração inicialmente desmarcada, a exigência de referência e a substituição de variável na prévia.

## Passo 25 — Matrix → NEXO · 23/12/2026

**Evidência isolada.** PHP 8.4.28 e PHPUnit 12.5.48, comando `php vendor/bin/phpunit tests/Feature/MatrixImportTest.php --colors=never` em backend-laravel. Passaram 5 testes e 82 asserções com fixture sintética e destino em memória. Três contatos em lotes de dois e um, repetição sem inserção, divergências por falta, alteração e excesso, rollback lógico e falha de lote. Conferência estática de campos, sem aplicar DDL. Nenhuma conexão a dados reais.

**Homologação integrada BLOQUEADA.** Faltam exportação Matrix homologada, credenciais e banco isolados, antivírus real, janela de manutenção, backup e prova de restauração. O teste em memória não comprova execução do adaptador SQL Server. Sem autorização de produção. [Roteiro e limites](backend-laravel/MATRIX-MIGRACAO.md) e [matriz por módulo](backend-laravel/PARIDADE-MATRIX.md).

## Passo 25 — Carga e caos, 23/12/2026

**NO-GO.** Quatro ensaios funcionais passaram em SQL local isolado. As três cargas Horizon, morte de worker e reinício estão bloqueados. Painel com p95 de 13,96 s. RPO SQL observado de 335,299 ms e RTO de 1.323,21 ms. Ver [relatório e limitações](docs/P25-HOMOLOGACAO.md) e [registros por cenário](docs/P25-resultados.jsonl).

## Integrações e HSM — 23/12/2026

Rodada final isolada com PHP 8.4.28 e SQL Server local. Contratos selecionados passaram com 68 testes e 982 asserções em 41,587 s. LargePdfTest executado separadamente passou com 196 asserções, 15,562 s de gravação e leitura e pico de 60 MiB. A forte variação em relação aos 323,287 s concorrentes permanece risco de capacidade. Pint e diff --check passaram. Homologação externa e worker real pendentes. Sem autorização de produção. Consultar [matriz e comandos](backend-laravel/INTEGRACOES-HOMOLOGACAO.md).

## Histórico anterior à correção por lote • 24/12/2026

Validação local com PHP 8.4.28, SQL Server em tempdb com prefixos isolados, HTTP simulado e interfaces com fixtures. Não houve importação de formatos externos nem disparo real.

- `php vendor/bin/phpunit --display-skipped` passou com 148 testes, 1.996 asserções e zero skips em 4 min 11,837 s. A execução final em processo novo substitui a rodada intermediária que carregou classes de revisões diferentes.
- `MarketingTest` cobre HSM de marketing, webhook assinado, CX/BDR/SDR como serviços de teste, fila sem fluxo, herança do canal, mudança de sessão em espera, protocolo humano, fluxo e serviço inativos, contexto ausente ou expirado, vínculo inválido e webhook repetido.
- `npm run typecheck`, `npm run build` e `npm run smoke` passaram. Os 11 testes do Playwright incluem seleção e prévia em 1024, 1440 e 1920 px.
- `php vendor/bin/pint --test`, `composer validate --strict`, `composer audit`, `npm audit` e `git -c core.safecrlf=false diff --check` passaram. As duas auditorias reportaram zero vulnerabilidades conhecidas.
- Pendente em ambiente persistente autorizado: aplicar a [migração e o procedimento operacional](backend-laravel/FLUXOS.md#respostas-de-campanhas-do-whatsapp), verificar serviços por disparo e homologar sem destinatários reais.

## Roteamento por disparo HSM • 24/12/2026

Esta rodada substitui o comportamento anterior. A campanha guarda apenas nome, descrição e conta. Configure as respostas em **Marketing → Disparos agendados → Agendamento**. A rota aprovada pertence ao lote e é resolvida pelo identificador do lote no envio atribuído. A sessão mantém a fila nas esperas.

| Verificação local | Resultado |
|---|---|
| `php vendor/bin/phpunit --display-skipped` | 150 testes, 2.037 asserções, zero skips em 3 min 45,494 s |
| `php vendor/bin/phpunit --filter MarketingTest` | 19 testes, 392 asserções |
| `php vendor/bin/phpunit --filter same_campaign_routes` | 1 teste, 14 asserções, dois lotes com fluxos e filas independentes após espera |
| `php vendor/bin/pint --test`, `composer validate --strict` | Passaram |
| `npm run typecheck`, `npm run build`, `npm run smoke` | Passaram. Playwright 11/11, incluindo card, detalhes, revisão e edição em 1024, 1440 e 1920 px |
| `composer audit`, `npm audit` | Nenhum aviso de vulnerabilidade conhecido |
| `git -c core.safecrlf=false diff --check` | Passou |

Os subconjuntos acima já estão na suíte completa. PHP 8.4.28 e SQL Server tempdb isolado, dados sintéticos e HTTP simulado. Testes incluíram edição de campanha, revisão vencida, congelamento após aprovação, destinos inválidos, duplicata, atendimento humano, herança do canal e lote ausente. Nenhum envio real.

A migration 000019 ainda não constava no banco local persistente consultado. Foi ajustada antes da aplicação. A implantação persistente continua pendente. Consulte [Fluxos](backend-laravel/FLUXOS.md#respostas-de-campanhas-do-whatsapp).

## Estabilização P0 · 25/12/2026

[Resultados da rodada local, implantação e rollback](docs/ESTABILIZACAO-P0.md). Mantido **NO-GO** para clientes. A execução isolada do Redis/Horizon em Linux, a validação das assinaturas do ClamAV e a recuperação completa seguem pendentes. Não habilitar envios.

## Mesa com 20 agentes · 26/12/2026

[Diagnóstico de memória, preparação da mesa, resultados e recuperação](docs/P0-MESA-26.md). A abertura a frio continua sujeita à degradação. A execução local não autoriza clientes reais nem habilita disparos.


## Homologação local em Linux · 26/12/2026

[Resultados e limitações do laboratório WSL2 e Docker](docs/P0-LINUX.md). A indisponibilidade local anterior do Linux foi superada. Cargas de 100, 500 e 1.400 jobs com HTTP simulado, reinício, recuperação de worker, proxy, alertas locais, webhooks e restauração exercitados. O teste com 20 agentes ficou em 6,62 s de P95 a frio e 1,12 s após preparação. NO-GO para produção.
