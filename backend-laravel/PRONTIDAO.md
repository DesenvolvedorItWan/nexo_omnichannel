# NEXO | Parecer de prontidão

## Resultado da validação atual — 23/12/2026

Base local `99f2f69` com as alterações de unificação e migração reproduzível. A rodada anterior teve 132 testes e 1.708 asserções. O Padrão Leal Moreira passou do rascunho 124 à primeira publicação ativa, v125. Os 124 rascunhos originais permanecem intactos. Três classificações preservadas. Nenhum canal existente na unidade local. [Backup, comportamento e reversão](FLUXOS.md).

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

No commit `99f2f69`, os seis jobs de push e do PR #1 passaram. No push, Playwright passou em 10 de 10 testes e PHPUnit registrou 131 testes e 1.692 asserções sem skips. [Correções e evidências do CI](../docs/FRONTEND-CI.md#correcoes-ci). A homologação externa continua separada.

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

20/12/2026, relógio local do laboratório. Revisão base c34a101 com alterações locais anteriores e desta etapa. Escopo de MMI e Leal Moreira.

**NO-GO para produção controlada e uso de dados reais. GO restrito ao laboratório com dados sintéticos.** A validação integrada precisa de infraestrutura de homologação, contas de teste autorizadas e aceite dos responsáveis. Não houve disparo externo, rotação de credenciais reais ou alteração da infraestrutura de produção. Não há aprovação registrada. Ver [matriz, ativação gradual e rollback](../HOMOLOGACAO.md).

## Achados e tratamento

| Prioridade de liberação | Evidência e correção | Limite e mitigação obrigatória |
| --- | --- | --- |
| Alta | Composer detectou 28 avisos em 7 pacotes. Atualizados Guzzle, PSR-7 e seis componentes Symfony no lock. Composer audit instalado e lock sem alertas. npm audit zerado. Adicionadas auditorias ao CI. | Compilar imagem limpa Linux e auditar imagem, SO, extensões e dependências antes de promover. Instalação Windows ignorou apenas pcntl e posix do Horizon. |
| Alta | A configuração permitia cookies sem Secure e escrita JSON sem Origin. ProductionBoundary exige HTTPS, Host e origem canônica, rejeita debug e aplica HSTS. Sessão cifrada, cookie de host, Secure, HttpOnly e SameSite=Lax. NexoSession requer Origin nas escritas e rejeita Sec-Fetch-Site cruzado. | Política de origem e JSON em vez de token CSRF tradicional para a API de sessão. Somente mesmo domínio. Testar proxy e cabeçalhos na borda. Não habilitar CORS amplo. Controle adicional de saída e de scripts contra XSS. |
| Alta | O middleware exige usuário ativo, unidade autorizada e dono nas ações administrativas. Comparação estrita de unidade, histórico por vínculo e serviço. Campanhas exigem perfil supervisor ou dono. Testes de conta desativada, unidade indevida, serviços e identidades de canais. | Dono é global. Restringir a TI nominal com MFA e revisar a necessidade de acesso às duas empresas. Homologar perfis, inclusive relatórios, exportação e troca de unidade. |
| Alta | Leituras concorrentes causaram erro de painel e deadlocks SQLSTATE 40001. O painel reconfirma o protocolo. Inbox usa trava transacional por evento e trava de contato antes de abrir protocolo. Calendário e serviço são reutilizados por requisição na mesa. | Duas rodadas finais sem falha. Repetir sob carga prolongada com a configuração de isolamento alvo. Laboratório usa READ_COMMITTED_SNAPSHOT. Não aplicar alteração de isolamento no servidor real sem análise do DBA. |
| Alta | Sem Redis acessível. Sem teste conjunto SQL, Redis e consumidores. | Bloquear produção. Repetir teste com AOF, Horizon e workers reais. Isolar filas restauradas até conciliação. Confirmar restauração das chaves e dos anexos no ambiente de contingência. |
| Alta | Possibilidade de IDs externos, mensagens de exceção e parâmetros sensíveis nos logs. Reduzidos campos de entrega, relatórios de exceções em produção e formato de acesso Apache da imagem. Respostas 5xx genéricas. | Antes de inserir dados reais verificar erros do Apache, proxy, APM, Horizon e failed_jobs com marcadores fictícios. Restringir acesso e retenção. Sem certificação de ausência total de dados sensíveis. |
| Alta | Uploads têm lista de formatos, finfo, limites, vínculo e entrega assinada. Imagem de até 5 MB e 24 MP, entrada Webchat até 3 MB. | A [política de uploads](SEGURANCA-OPERACIONAL.md) exige scanner em produção e rejeita arquivos em caso de indisponibilidade. Homologação com antivírus ativo ainda pendente. Links assinados são credenciais temporárias. Não registrar a URL. |

### Webhooks, limites e credenciais

MetaAdapter confere desafio e assinatura do corpo original por canal. Leadgen usa segredo global próprio. Webchat valida origem HTTPS, sessão e vínculo. Os limites por IP, conta e ativo verificado foram revistos na seção de validação operacional abaixo. O proxy deve substituir os cabeçalhos recebidos do cliente e restringir o acesso à origem.

Guardar segredos em cofre separado das cópias. Inventariar chave, serviço, responsável e expiração sem registrar valores. Rotacionar em ambiente isolado, validar leitura anterior com APP_PREVIOUS_KEYS, recifrar registros sob a nova chave, invalidar sessões e conferir filas cifradas e recuperação de backups antes de retirar a chave anterior. Em suspeita de comprometimento isolar ambiente, revogar o material exposto e avaliar a aceitação de assinaturas antigas. Rotacionar também tokens, verify tokens e segredos dos provedores com teste de desafio e assinatura. Não foi executada rotação real.

## Evidências locais

- Windows, PHP 8.4.28, Laravel 13.47, SQL Server Developer local. Baseline PHPUnit 30 testes e 441 asserções. Final 33 testes e 457 asserções, 38,42 s, incluindo ProductionTest. Pint, composer validate --strict, typecheck, build e git diff --check aprovados.
- Flags efetivas da aplicação local desligadas. Credenciais globais de Meta, Dialogflow e conectores não configuradas no contexto verificado. Isso não exclui canais no banco. Não foram usados dados de clientes.
- [Execução PowerShell](tests/ops/lab.ps1) e [cenário Laravel](tests/ops/exercise.php). Cada rodada usa uma campanha aprovada sintética com 40 destinatários, quatro processos e quatro identidades de agente. Cada processo executa dez ciclos de job HSM com HTTP simulado, webhook assinado com contexto, nova sessão Webchat e leitura de painel. Há 160 operações por rodada. Tempos incluem acesso ao SQL. A geração da massa e o backup estão fora da janela de carga.
- São chamadas de serviço e controller, com fila síncrona, cache em memória e sem latência da Meta, sessões HTTP completas, workers Linux ou distribuição Redis. As quatro identidades consultam a mesa. Não são quatro operadores realizando atendimento completo. Não extrapolar a capacidade para produção. Redis local falhou na abertura da conexão. Docker e WSL indisponíveis.

| Operação | Rodada A p50 / p95 / máx. (ms) | Rodada B p50 / p95 / máx. (ms) |
| --- | --- | --- |
| HSM | 85,7 / 408,6 / 439,7 | 76,4 / 315,6 / 404,4 |
| Resposta WhatsApp | 45 / 170,7 / 233,5 | 50,3 / 123,8 / 201,4 |
| Webchat | 37,8 / 271,6 / 308,5 | 34,8 / 188,4 / 209,4 |
| Mesa | 102,7 / 816,9 / 847,7 | 92,1 / 912,1 / 1.828,9 |

Rodada A em 6,15 s, B em 6,48 s. Em ambas as rodadas houve 40 envios simulados, 40 respostas atribuídas, 40 entradas Webchat e 80 protocolos, antes e depois do restore. Uma rodada anterior à otimização teve p95 de 2.152,1 ms na mesa. Não há SLA ou pico comercial aprovado. Repetir com volume realista, perfis simultâneos, mídia, leituras, falha do broker e webhooks duplicados. Medir p99, sucesso, locks, backlog e tempo de drenagem.

### Recuperação

Backup físico COPY_ONLY com CHECKSUM após encerrar os escritores, VERIFYONLY, restauração em outra base, DBCC CHECKDB, conferência de contagens e decifragem da configuração sintética. Rodada A com 898 páginas e 3.530 ms entre início da verificação e conclusão da conferência. Rodada B com 890 páginas e 2.035 ms. Nenhuma base NexoLab permaneceu ativa. Arquivos sintéticos permanecem no diretório de backup do SQL Server sob a política de retenção do DBA. A chave efêmera foi descartada.

A diferença de contagens foi zero no ponto de corte. Não foi medido o intervalo de perda em uma falha com tráfego. Esses tempos não incluem provisionamento, recuperação de Redis, DNS, validação externa ou retomada do serviço. **RPO e RTO de produção não comprovados.** Proposta de 15 min e 60 min, respectivamente, sujeita ao aceite e ao [ensaio de recuperação conjunta](MIGRACAO.md).

## Operação e alertas

Compose configura stderr em JSON. Scheduler executa monitoramento a cada minuto para replies, media e default com limite inicial de 100 trabalhos. Campanhas têm medição própria de volume e progresso. O painel de operações inclui a fila de mídia. Horizon tem limites de espera de 30 s para replies, 60 s para media e default e 120 s para campaigns. Eventos de aplicação disponíveis para coleta incluem nexo.queue.busy, nexo.queue.failed, nexo.queue.monitor_unavailable, nexo.channel.fault, nexo.webhook.rejected, nexo.exception e nexo.message.delivery. Validar a entrega de alertas ao plantão com falhas provocadas no ambiente isolado. O registro de log sozinho não confirma notificação.

Acompanhar enviados, entregues, lidos, falhas, respostas atribuídas e não atribuídas, aberturas e encerramentos no funil de campanhas. Na mesa acompanhar fila, SLA, tempo de primeira resposta e encerramentos por serviço. Antes do piloto definir responsável, limites por volume e período, horário de cobertura e tempo máximo para resposta a incidentes. A conciliação deve conferir o relatório contra envios, tentativas e protocolos.

Referências de revisão incluem [proteção de origem da OWASP](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html), [rotação de chaves do Laravel](https://laravel.com/docs/13.x/encryption) e [verificação de backups do SQL Server](https://learn.microsoft.com/en-us/sql/t-sql/statements/restore-statements-verifyonly-transact-sql?view=sql-server-ver17).

## Passo 8 — ciclo de disparo HSM

A revisão encontrou uma transação externa no job anterior que já protegia a criação da tentativa. A proteção agora existe também em `Delivery::scheduled`. A reconciliação cobre inconsistências legadas e interrupções após o commit. Não houve envio real.

| Estado do item | Regra operacional |
| --- | --- |
| agendado | Somente lote aprovado, vencido, dentro das regras de horário e sem tentativa ou marcador anterior pode avançar até o HTTP. Pausa e espera pelo horário são intencionais. |
| enfileirado | Uma reserva SQL com UUID precede a publicação. Prazo inicial de 120 s, estendido para 24 h após publicar. O lock Laravel usa unidade, envio e geração, com TTL de 24 h. Uma geração substituída perde a autorização mesmo que o job antigo reapareça. |
| processando | Lote em leitura compartilhada, destinatário bloqueado para atualização, tentativa única, marcador e origem gravados na mesma transação. HTTP só após commit. Prazo de 180 s para a execução, acima do timeout de 50 s do Horizon. |
| Enviada, Entregue, Lida ou Falhou | Confirmação com ID externo. O painel e a tentativa são atualizados juntos. A reconciliação reconstitui recibos compatíveis quando há dados suficientes. |
| revisar | Tentativa abandonada, resposta incerta, dados conflitantes ou falha sem confirmação. Nenhuma repetição automática. Conferir o provedor e a linha antes de autorizar qualquer nova operação. |
| bloqueado ou cancelado | Sem redisparo automático. Cancelar não desfaz uma chamada já iniciada. |

A recuperação de reserva expirada só devolve o item à agenda sem evidência de tentativa. O comando `php artisan nexo:campanhas-reconciliar` roda por minuto, inclusive com as flags desligadas. O evento `nexo.campaign.reconciled` contém apenas contagens. O evento `nexo.campaign.sql_retry` contém o número da repetição. Operações locais transacionais usam até três repetições para 40001 ou 1205 com espera de 50, 100 e 200 ms mais variação de até 25 ms. O job mantém uma execução no Horizon. Perder a confirmação após a Meta aceitar uma mensagem exige revisão humana.

`NEXO_CAMPAIGN_QUEUE_LIMIT` tem padrão 200. Cada ciclo publica no máximo 250 itens e respeita a capacidade livre observada na fila campaigns. Zero interrompe novas publicações. A medição é uma amostra da fila, dependente do cache compartilhado para exclusão entre schedulers.

### Evidência desta revisão

- PHPUnit em SQL Server com dados descartáveis passou de 33 testes e 457 asserções para 41 testes e 510 asserções. Pint aprovado. Falha injetada após inserir a tentativa e antes de atualizar o painel, tentativa antiga órfã, callback após falha, reconciliação repetida, reserva vencida, perda do lock de cache, geração obsoleta, flags, marcador anterior, lote ausente e rollback da migration.
- Fila simulada com 1.400 jobs. Com limite 200 ficaram zero vagas. Ao mudar o limite para 1.401 entrou exatamente um job. A expiração isolada do lock de cache não gerou nova publicação.
- Duas bases SQL Server descartáveis, uma com READ_COMMITTED_SNAPSHOT ligado e outra desligado. Em cada base dois processos PHP sincronizados disputaram o mesmo item. Uma chamada HTTP simulada, uma tentativa, uma origem e um recibo. HTTP 504 seguido de nova execução produziu uma chamada e estado revisar. A prova de deadlock em tabela separada exigiu três execuções para dois commits. Erro permanente 42000 simulado propagado na primeira execução.
- Redis local falhou na verificação de escrita e leitura. A disputa usou processos PHP diretos. Continuam pendentes a drenagem real pelo Horizon, perda do broker, reinício de workers, latência e capacidade sustentada. Sem liberação para produção.

## Validação operacional de canais e infraestrutura

**NO-GO para produção.** As evidências abaixo complementam as anteriores. Não houve homologação com credenciais de clientes.

### Diagnóstico por canal

- Habilitado indica autorização administrativa e ausência de arquivamento. Configurado exige os campos da modalidade. Conectado exige habilitação, configuração completa e teste de identidade válido para Meta. No Webchat exige uma entrada da origem autorizada. Saudável exige também teste válido ou local e ausência de erro posterior à evidência positiva. Os indicadores representam a última observação, sem garantia de disponibilidade contínua.
- O painel informa pré-requisitos, último teste, último webhook, erro e expiração. Arquivar preserva os atendimentos. Restaurar mantém o canal desabilitado até reativação. Reconectar renova o token da linha e preserva segredo e verificador personalizados, salvo alteração explícita.
- Webchat valida a origem antes do throttle da rota. Respostas 422, 429 e 500 de origem válida preservam CORS. Origens desconhecidas não recebem autorização. Se o catálogo não puder ser lido, a origem não é confirmada e o navegador não recebe liberação.
- Meta continua síncrona. Assinatura do corpo bruto e vínculo com o ativo antecedem a aplicação do limite da linha. O aceite sucede a persistência. Falha interna de ingestão retorna 503 com Retry-After. Uma entrega parcial pode voltar inteira, com deduplicação por evento e processamento monotônico dos recibos. Instagram guarda a impressão digital da leitura por remetente e canal mesmo quando chega antes da resposta HTTP. A ordem de chegada de mensagens independentes ainda depende do provedor.
- Anexos entram na tabela `nexo_media_outbox` com payload cifrado na transação da mensagem. A publicação remove apenas a parte aceita. Scheduler verifica pendências por minuto, inclusive após indisponibilidade da fila. Uma interrupção entre publicação e exclusão pode repetir o job. O consumidor verifica a parte pendente sob lock antes de gravar. URLs expiradas e perda de dados já aceitos pelo Redis continuam riscos externos.

### Dimensionamento inicial

| Proteção | Limite inicial por minuto |
| --- | --- |
| WhatsApp e Instagram | 12.000 por IP, 1.200 rejeições por IP e 6.000 por ativo verificado |
| Login local | 20 por conta e IP, 120 por IP, além da trava existente por conta |
| Mídia com assinatura | 600 por IP, 2.400 por unidade, 1.800 por linha vinculada |
| Webchat | 180 por IP |

Com 1.400 destinatários e três mudanças de estado, há até 4.200 notificações nessa hipótese. O provedor pode agrupar eventos, reenviar ou produzir outras notificações. Os limites contam requisições. Medir padrões reais atrás do NAT, tamanho dos corpos, latência e saturação antes de revisar esses valores. Respostas 429 incluem Retry-After. Logs registram rota e identificador derivado do IP, sem conteúdo, tokens ou telefone.

A fila campaigns registra `nexo.queue.peak` acima de 1.800 itens e `nexo.queue.stalled` após 180 s de trabalho aguardando ou reservado sem conclusão observada. A contagem começa na primeira amostra. Jobs apenas diferidos não disparam o alerta de parada. O listener de conclusão acompanha drenagem, não entrega da mensagem. Correlacionar com `nexo.queue.failed`, itens em revisão e indicadores da Meta. Monitorar a própria ausência de execução do scheduler externamente.

### Ensaios locais

- Rajada sintética de recibos repetidos e fora de ordem, limites reduzidos para provocar 429, falha de persistência com 503, segunda linha independente, isolamento por unidade, recuperação de anexos e leitura antecipada do Instagram.
- Playwright com Chromium headless sobre o build de produção, API simulada, login inválido e válido, navegação para filas, conferência de 1.400 itens e logout. As sessões reais são cobertas separadamente em PHP.
- Reverb local em loopback com chave efêmera, conexão WebSocket e ping/pong. Redis local indisponível. Naquela rodada local, Docker e Horizon Linux ficaram pendentes. Os testes de fumaça posteriores estão registrados no início deste documento.
- Backup sintético COPY_ONLY com CHECKSUM, VERIFYONLY, restore em base separada e DBCC CHECKDB. 962 páginas, 1.554 ms de verificação e restauração no laboratório. Antes e depois foram 40 disparos simulados, 40 respostas atribuídas, 40 entradas Webchat, 80 protocolos e decifragem válida. Sem base NexoLab ativa ao final. Backup sintético sujeito à retenção do SQL Server. A validação não mede RPO/RTO de produção nem recuperação conjunta do Redis.

### Fechamento da execução local

PHP 8.4.28 com SQL Server, 50 testes PHPUnit e 618 asserções aprovadas. Houve uma falha transitória IMSSP do driver ODBC na montagem de uma base de teste. A repetição integral passou sem alterar ou excluir esse teste. Pint, validação estrita e auditoria do lock do Composer, typecheck, build Vite, auditoria npm e smoke Playwright passaram. Arquivos YAML foram lidos localmente. A execução remota e a imagem Linux foram validadas posteriormente no commit `99f2f69`.

A publicação dos anexos foi testada com fila indisponível simulada. A primeira tentativa retorna 503 e mantém o dado cifrado. A recuperação e a reentrega do mesmo webhook preservam uma mensagem e uma publicação no cenário testado. A medição com 1.400 jobs continua distinta do ensaio de 40 atendimentos. Não houve teste local de 1.400 transmissões reais, nem autorização para fazê-lo.

## Contatos e protocolos com códigos por unidade

O SQL Server mantém duas sequências por unidade em `nexo_code_counters`. A migração 000013 preserva IDs, referências de mensagens e vínculos de campanha. A API e os CSVs usam códigos decimais. A mesa e o histórico consultam contato e protocolo separadamente.

A suíte completa no PHP 8.4.28 passou com 53 testes e 680 asserções. Pint, typecheck, build e smoke Chromium passaram. A corrida em SQL Server isolado com dois processos gerou 50 contatos e 50 protocolos, de 1 a 50, tanto com RCSI ON quanto OFF. O smoke usou API simulada. A concorrência testada cobre a alocação, sem medir a capacidade da implantação real.

Segue pendente medir a janela de bloqueio e validar a migração na base de destino. O preenchimento inicial exige uma pausa nas escritas. Consulte [migração e recuperação](MIGRACAO.md) e [homologação](../HOMOLOGACAO.md). Não houve alteração na base de produção nem disparo externo nesta validação.

## Motor de fluxos versionados

O [núcleo de fluxos](FLUXOS.md) foi integrado à Inbox e ao Outbound. A migração 000014 cria definições, versões, sessões, recibos de entrada, globais e traces. O painel permite selecionar uma publicação nos três canais. O cadastro dos grafos e a simulação são feitos pela API administrativa.

A suíte completa passou com 59 testes e 796 asserções. Em seguida foi incluído o cenário de capacidade do agente e reversão da migração. O conjunto final de FlowEngineTest passou com 7 testes e 127 asserções, incluindo esse cenário. Não somar as duas execuções, pois seis testes são comuns. Pint, typecheck, build e smoke Chromium passaram. A corrida com dois processos em SQL Server produziu uma sessão e um recibo, com RCSI ON e OFF.

O ambiente de destino ainda requer migração, conferência de scheduler, serviço humano de contingência, validação dos textos e paridade assistida. Configurar um fluxo publicado ou serviço humano no canal. A versão testada usa texto alternativo para voz, sinaliza retenção por metadado e restringe HSM a UTILITY simples. Não houve envio externo nem aprovação para produção.

## Editor visual de fluxos

O menu administrativo Fluxos usa React Flow 13.1 e grava pelo contrato de versões do Laravel. Sem migração adicional após a 000014. A edição cria revisões de rascunho. Publicação e vínculo ao canal são ações distintas. O cliente envia o número de revisão para detectar gravações simultâneas. O arquivo de cabeçalho da URA precisa de disco privado persistente, compartilhado pelos processos da mesma instalação e incluído no backup.

Evidência local desta etapa em PHP 8.4.28 e SQL Server com bancos de teste isolados por prefixo. PHPUnit passou com 62 testes e 835 asserções. Pint, TypeScript, build e os dois cenários de Chromium passaram. O navegador usou APIs simuladas. A leitura do catálogo nas duas unidades locais encontrou 11 componentes e três serviços em cada uma. Nenhum fluxo foi publicado nessas unidades e nenhum canal real foi alterado.

Antes de liberar para clientes, executar a conferência integrada em [homologação](../HOMOLOGACAO.md). Ver [operação do editor](FLUXOS.md) para semântica dos componentes, recuperação de versões e limites dos modelos de mensagem.

## Passo 15 · Integrações do motor de fluxos

**Sem liberação de produção.** Registro administrativo em Fluxos → Conexões, cifrado pelo Nexo por unidade. Flags de REST, bot, MySQL, escrita, Sheets, IA e Genesys desligadas por padrão. Code bloqueado por ausência de sandbox. O simulador não realiza chamadas. Consulte [operação e contratos](FLUXOS-INTEGRACOES.md).

Evidências locais com mocks incluem isolamento, permissões, erros, timeout, mapeamentos, proteção do JSON, IPs reservados, limites de resposta, repetição de GET e fallback local. O Playwright verificou o campo de segredo, descarte ao fechar, Code desabilitado e a exigência visual de idempotência no POST.

Pendências para qualquer ativação incluem credenciais restritas, allowlist de saída, renovação de tokens Google, driver pdo_mysql e certificado, contrato de custo e privacidade da IA, gateway Genesys não homologado, auditoria do proxy e APM, latência sob carga e deduplicação externa. A retomada assíncrona depende do scheduler. Em caso de erro, inativar a conexão, desabilitar sua flag, recarregar a configuração, reiniciar processos persistentes e acompanhar os ramos locais. Reconciliar efeitos remotos antes de repetir qualquer gravação.

## HSM com mídia — 21/12/2026

PHP 8.4, SQL Server de teste, PHPUnit com 85 testes e 1.266 asserções aprovados. TemplateMediaTest cobre 7 cenários com 64 asserções, incluindo MP4 com ffprobe temporário, autorização, amostra, cache, link assinado, rejeição e suspensão após agendamento. Meta simulada com Http::fake. Pint, typecheck e build aprovados. Dois testes Playwright de navegação passaram, sem cobertura visual específica do formulário HSM.

Pendente antes de liberar: migrar base de destino com backup, instalar ffprobe local nos workers, validar imagem Docker e proxy, carga com PDF de 100 MB, política de antivírus e retenção, testar criação e entrega em linha isolada autorizada. Manter flags de disparo e teste desligadas. Ver META-TEMPLATES.md em backend-laravel. Sem autorização de produção.

## Calendário de expediente da unidade

ServiceClock avalia instantes no fuso IANA nx_timezone (America/Belem por padrão). A API administrativa GET /api/admin/agents informa timezone, defaultShift, openNow e nextOpen. A tela atualiza a lista a cada minuto. A prévia é do grupo salvo. POST /api/admin/agents/shifts grava configuração e auditoria criptografada nx_hours_audit_* na mesma transação. Alterar o fuso afeta todos os grupos da unidade.

A distribuição e a tomada manual escolhem o primeiro turno definido entre agente, perfil, serviço e padrão da unidade. Grupo inativo fecha o turno. Sem turno aplicável, manter em fila humana. Triagem, handoff e SLA usam o serviço ou padrão. Um nó de horário pode escolher explicitamente o grupo. Um agente de plantão pode ter expediente diferente da triagem. O emulador de fluxo aceita data e hora.

Prioridade por dia civil em ordem decrescente
1. Data exata.
2. Intervalo inclusivo.
3. Recorrência anual por mês e dia da data de referência. 29/02 só vale em ano bissexto.
4. Semana, domingo 0 até sábado 6. Início incluso e fim exclusivo. Um fim anterior ao início continua no dia seguinte. Sobreposições incluindo a virada da semana são inválidas.

Exceção vazia de horas fecha o dia, inclusive a madrugada de um turno anterior. Horário especial substitui o dia com um único período sem virada. Criar duas exceções para atravessar meia-noite. Busca da próxima abertura limitada a 380 dias. O SLA soma segundos de expediente e exibe minutos completos. Alterações recalculam com as regras atuais, sem histórico de vigência. Automações de fila e pendência usam tempo corrido. O fechamento de turno configurado afeta fila sem responsável. Uma conversa atribuída continua disponível.

A precedência individual sobre perfil já existia em Distribution::policy e foi testada no NEXO. A referência pública https://matrixgo.ai/configurando-horarios-e-pausas-no-omini/ não permitiu confirmar de forma independente a precedência no Matrix. Agendamento de campanhas e filtros de BI permanecem com os fusos próprios.

Verificação local do calendário com PHP 8.4 e SQL Server de teste. PHPUnit passou com 90 testes e 1.295 asserções, incluindo 5 testes de calendário com 29 asserções. Pint, typecheck e build aprovados. Sem migração da base operacional ou homologação em navegador.

## Presença e capacidade dos agentes

A mesa atualiza wa_presenca ao consultar o painel. Online requer disponibilidade manual e sinal nos últimos 90 segundos. Uma sessão sem sinal fica offline. Indisponível é a opção manual. Pausa requer tipo, motivo e duração. Suspensão requer gestor, motivo e duração. O prazo vai de 1 a 10.080 minutos. A distribuição ignora bloqueios expirados imediatamente e o próximo heartbeat registra a expiração. Retirar uma suspensão conserva a preferência de disponibilidade. Pausa e suspensão bloqueiam novas atribuições e preservam conversas existentes. Suspensão não revoga o acesso à conta. Desabilitar o agente bloqueia o acesso operacional.

A administração define tipos de pausa em Perfis de agentes. O agente abre o controle de presença na mesa. A gestão suspende ou libera em Monitoramento ou Agentes da supervisão. O supervisor precisa abranger todos os serviços e contas do alvo, além de respeitar o vínculo nominal. O cargo real do usuário determina o acesso. O perfil operacional não eleva privilégios. Mudanças de agente e perfil usam revisão da unidade e retornam 409 em conflito. Recarregar antes de reaplicar.

Capacidade limita conversas abertas simultâneas. O limite receptivo adicional conta cada recebimento por distribuição, tomada manual ou transferência em um minuto de relógio UTC. A virada de minuto reinicia a cota. Inícios ativos usam o limite de saída. Zero em um limite individual bloqueia a respectiva entrada. Os limites legados inbound e outbound continuam aplicados sobre a carga aberta. A reserva exige transação e bloqueia o usuário até a gravação. A prioridade individual prevalece sobre a do perfil. Desligar o balanceamento exclui a distribuição automática.

Dados adicionais ficam em settings criptografadas por unidade, incluindo nx_block_, nx_cycle_, nx_break_types, nx_presence_log_ e nx_policy_log_. Não há migração estrutural. As notificações aparecem na mesa. Supervisores com restrição de linhas não acessam campanhas gerais enquanto o catálogo de campanhas não tiver segregação completa por linha. Não remover as restrições para contornar essa limitação. Para reverter, interromper distribuição e workers, preservar backup e registrar os agentes bloqueados como indisponíveis antes de voltar a uma versão que ignore bloqueios.

Verificação da gestão de agentes em 22/12/2026. Suíte completa com 95 testes e 1.335 asserções aprovados, Pint, typecheck e build aprovados. Dois testes de fumaça Playwright passaram, incluindo suspensão no monitoramento administrativo com API simulada. O teste de códigos agora registra disponibilidade durante turno válido antes da abertura manual. O ensaio separado de concorrência no SQL Server confirmou uma vaga ocupada entre dois processos. Sem disparos reais.

## Serviços, distribuição e SLA de primeira resposta

A coluna Código e o CSV usam wa_setores.ordem. A API convertia NULL em 0 e o formulário usava zero como valor inicial. O campo code no formulário é o código externo, independente. A migration 000017 conserva números positivos únicos por unidade. Em duplicatas mantém o primeiro por criação e ID, preenchendo os demais e os números ausentes ou não positivos acima do maior valor existente. Não altera IDs ou vínculos. O cadastro continua gerando o próximo número dentro do bloqueio da unidade. A tela mostra um traço se receber uma linha legada sem número.

A conta operacional corresponde ao scope_id da unidade. A distribuição automática, inclusive reserva automática pelo Flow, requer a chave ligada da conta e serviço ativo com balanceamento. Um serviço legado sem configuração segue ativo e balanceável. Assumir manualmente exige permissão, disponibilidade, vínculo, linha autorizada, expediente, carteira e capacidade. A chave de distribuição automática não proíbe assumir manualmente. Transferir a uma fila fechada é permitido somente quando o destino aceita transferência fora do horário. Atribuições pessoais continuam bloqueadas fora do turno efetivo.

A fila ordena prioridade de retorno, abertura e ID. A escolha do agente considera retorno ao último responsável quando habilitado, prioridade individual ou herdada, carga ou rotação, sequência de rotação e ID. O lote avalia de 1 a 100 candidatos por ciclo, 25 por padrão. nx_queue_offset é salvo na transação e avança sobre candidatos que permaneceram na fila. A lista é dinâmica. Alterações simultâneas podem deslocar um item para a próxima varredura. Não há prazo máximo de drenagem garantido. A reserva trava o usuário e a atribuição revalida o contato e protocolo. Pendências ficam fora da fila. Ao liberar ou trocar de serviço, a pendência e a antiga prioridade são removidas. Abertura original continua sendo a base do SLA.

ServiceClock contabiliza minutos de expediente inclusive em pendência até o primeiro registro humano. O calendário usado é o do serviço atual, sem reconstrução da vigência histórica. No limite inclusive, sla_violation e sla_alert são gravados uma vez cada por protocolo. O scheduler e as operações de resposta, transferência de serviço e encerramento manual observam os limites. Os eventos não reiniciam o prazo de inatividade. A contagem de fila separa espera e pendência. Atrasos incluem todos os abertos sem primeira resposta. Alertas são um subconjunto dos atrasos. A lista administrativa atualiza em 30 segundos. Indicadores de primeira resposta usam segundos úteis, duração e automações usam tempo corrido.

O encerramento manual exige classificação, observação quando habilitada e respostas ao formulário. A mensagem final depende da configuração da conta e do canal. Pesquisa depende da conta, do serviço e de eventual veto do fluxo. Flags externas permanecem desligadas nos testes.

Validação local de serviços em 22/12/2026. PHPUnit passou com 98 testes e 1.356 asserções. Pint, typecheck, build e git diff --check passaram. Playwright passou nos dois cenários com API simulada. A tela de serviços mostrou atrasos, as nove abas sem transbordamento no tamanho testado e o campo de SLA acessível. Sem migração da base operacional ou envio real.

## Mesa, monitoramento e histórico paginados

GET /api/conversas/painel retorna paging com page, size, total e contagens de fila e pendências do escopo permitido. Padrão de 50, máximo de 100. A área, status, serviço, agente, canal, campanha, período e pesquisa são aplicados antes da página. O horário de corte segue a unidade. O parâmetro focus mantém a conversa selecionada acessível durante atualizações, respeitando o mesmo escopo. Pode retornar um contato extra. O filtro de atrasos percorre candidatos sem resposta para calcular o expediente por serviço. Não usar o tempo da listagem simples como estimativa desse filtro.

O monitoramento usa summary=1 para contar protocolos abertos por agente, com detalhes paginados ao selecionar uma pessoa. O histórico administrativo aceita scope=open ou closed. A exportação consulta novamente a listagem filtrada em blocos de até 100, deduplica por identidade e cancela se a contagem divergir. A paginação não congela uma fotografia do banco. Uma mudança de ordenação durante a consulta pode deslocar resultados. O CSV é gerado na memória do navegador. Um protocolo selecionado ainda carrega sua linha do tempo completa.

A mesa usa bilhete de canal privado, atualização por consulta após o evento, reconexão progressiva e polling de contingência. A atualização substitui a lista de mensagens. A confirmação do provedor com ID de envio não implica entrega ou leitura. Webhooks conhecidos mantêm a progressão de estado. Eventos desconhecidos não indicam entrega. Notificações de mudança de filtro ou página não devem ser interpretadas como novos atendimentos.

A rota desk-media exige sessão, assinatura relativa de 15 minutos, unidade, autorização atual do contato e protocolo e vínculo do arquivo à mensagem e ao canal. Links de provedor e visitante continuam com assinatura temporária de portador. Evitar registrar URLs assinadas. Arquivos criptografados, limite geral de 6 MiB, imagens de até 5 MiB e 24 megapixels. Tipos JPEG, PNG, WebP, PDF, MP4, MP3, OGG e M4A sujeitos à validação do serviço Media. Não foi comprovada proteção antivírus. O legado de imagem embutida permanece compatível.

Resultado local da revisão da mesa. PHPUnit em PHP 8.4 e SQL Server com 99 testes e 1.376 asserções aprovados. Pint, typecheck, build e três testes Playwright passaram. Sem disparos reais.


## Interface administrativa em desktop

A central reúne classificação de contatos, categoria de atendimento e classificação de atendimento. Cada aba mantém o próprio rascunho enquanto a tela permanece aberta. Salvar envia somente a lista ativa ao endpoint existente. Os identificadores anteriores permanecem disponíveis. Não houve migração de dados.

O menu administrativo agrupa integrações e infraestrutura. Horários explicam a prioridade individual, perfil, serviço e unidade. Ativar um canal autoriza seu uso e não comprova conexão. A confirmação depende do diagnóstico. O login aprovado permanece intacto.

Imobiliário permanece disponível. Antes de restringir por perfil, propõe-se medir acessos agregados por módulo e perfil durante 30 dias e validar as tarefas com os responsáveis. Qualquer restrição futura deve ser reversível, aplicada também na API e preservar os dados.

Verificação local concluída com typecheck e build aprovados, 6 de 6 testes Playwright passando. As verificações de layout cobriram 1024×768, 1440×900 e 1920×1080 com dados simulados.


## Templates HSM e prévia de campanhas

O editor e a revisão de disparos usam WhatsAppPreview. O editor mantém português do Brasil (pt_BR), conforme TemplateRules. Permite Marketing e Utilidade. Disparos de campanha restringem a seleção aos modelos de marketing compatíveis, aprovados e sincronizados na linha escolhida. A aprovação e o job continuam sujeitos à validação no servidor.

A origem da prévia é a amostra local validada ou o arquivo privado da campanha. Imagens usam URL local temporária durante a edição. Para reabrir arquivos, POST /api/admin/company/meta/media/preview exige sessão administrativa e unidade correspondente. Retorna o nome e, apenas para imagem, os bytes revalidados em data URI sem cache. Não cria link público. Vídeo mostra representação com ícone e PDF mostra cartão com nome. O avatar usa a inicial do remetente. Horário e entrega são ilustrativos. Modelos importados sem amostra local exibem representação genérica até a seleção da mídia.

Na edição, mudança de linha ou modelo desvincula mídia e variáveis incompatíveis. A revisão preserva o conteúdo salvo e bloqueia aprovação divergente. A conferência no retorno à janela consulta o catálogo do NEXO. Mudanças no provedor precisam ser sincronizadas. O alerta de custo não estima tarifas reais.

Resultado local de HSM e campanhas — typecheck e build passaram, Playwright 9/9 incluindo invalidação durante upload, PHPUnit de mídia e marketing 9/9 (121 asserções), Pint aprovado nos arquivos PHP alterados. Sem envio à Meta.


## Destinatários de campanhas HSM

O agendamento oferece entrada manual, planilha e seleção no CV CRM ou Sienge. A consulta ao diretório é paginada em blocos de 100. Abrir um lote recupera também os contatos selecionados ainda visíveis no serviço. A seleção por telefone exige DDI e usa libphonenumber para validar o plano de numeração e o formato internacional E.164, com até 15 dígitos e sinal de mais opcional. O banco recebe dígitos. Use ponto e vírgula ou quebra de linha entre telefones formatados. Espaços podem separar números completos. Uma entrada inválida gera ocorrência em vez de truncamento.

O modelo CSV UTF-8 com BOM usa ponto e vírgula. O cabeçalho inclui telefone, codigo, nome, variavel_1 até a última variável do HSM e outras_informacoes. Preencher telefone ou código. Se ambos forem fornecidos, devem identificar o mesmo cadastro. O código é da unidade. Colunas adicionais aceitam nomes simples com letras, algarismos, espaços e sublinhados. Selecione a origem de cada variável no editor. Não insira fórmulas ou links. São aceitas até 40 colunas, 200 caracteres por célula e nomes de até 180 caracteres. O XLSX admite uma aba, requer OpenSpout 5.16.2, ZIP, DOM, XMLReader, Fileinfo e PHP 8.4. A verificação da estrutura do ZIP limita o tamanho expandido a 24 MB e rejeita referências externas, macros e fórmulas. Arquivos de importação têm limite de 5 MB, sujeito aos limites do servidor HTTP e do PHP.

NEXO_AUDIENCE_LIMIT define o teto de linhas e mensagens entre 1.400 e 5.000, com padrão 5.000. Repetições manuais são removidas. As demais origens seguem manter, ignorar ou recusar. Manter permite até 20 cópias por contato. Linhas repetidas com informações diferentes precisam ser corrigidas antes de manter cópias. A aprovação grava alvos e envios em blocos de 100 dentro da transação. A fila mantém o controle de vazão independente. Dados individuais ficam cifrados em nexo_recipient_data. Em cada job, colunas são literais, campos do contato são resolvidos pelo serviço de modelos e a mídia vem do HSM aprovado. O servidor confere novamente contato, autorização, linha, expediente configurado e modelo.

A consulta externa usa as páginas de 50 registros de SourcesController, credenciais por unidade/serviço no servidor e os vínculos itwan_external_links. A seleção por página expira em 10 minutos. A prévia cifrada da lista dura 20 minutos. Confirme somente após revisar os dados. A confirmação cria os novos contatos elegíveis e registra as autorizações declaradas mesmo se a edição for abandonada. Nomes dos contatos existentes só são alterados na aprovação, com opção expressa. O evento registra ator, serviço, campanha e origem. A referência e a lista de contatos ficam cifradas. O primeiro salvamento vincula o evento ao lote. O descarte do rascunho não revoga consentimento. A declaração exige evidência da autorização, sem inferência pelo simples cadastro. Descadastros prevalecem no WhatsApp de toda a unidade, inclusive entre linhas. O canal e a conta de origem permanecem sujeitos às regras existentes de atribuição por referência e à janela NEXO_ATTRIBUTION_HOURS, por padrão 72 horas.

A unificação administrativa exige telefone, serviço e linha idênticos. O vínculo cliente_id retira o duplicado do público sem apagar as mensagens ou mudar os protocolos históricos. As consultas de atendimento aberto consideram os vínculos. CSAT é contado por protocolo. A migração 000018 adiciona o histórico de importações, o vínculo da decisão de marketing e os valores individuais. Antes de reverter, pause as campanhas e preserve o backup conjunto com a chave de criptografia. O rollback da migração remove esses metadados. Não retome lotes com mapeamento sem restaurar os valores.

Evidências históricas da seleção de destinatários

- SQL Server em tempdb com prefixo por teste, PHPUnit 112/112 e 1.495 asserções, memória de pico da suíte de 110 MB. Pint passou nos arquivos PHP tocados.
- Entrada manual, CV CRM e Sienge foram exercitados até 1.400 contatos por origem. CSV chegou à aprovação, 1.400 alvos, 1.400 envios e 1.400 jobs simulados. Um job foi conferido com HTTP falso. XLSX foi validado com arquivo pequeno e bloqueio de fórmula.
- Composer validate --strict e audit --locked passaram após atualização de league/commonmark para 2.11.1. A instalação local Windows dispensou os requisitos pcntl e posix do Horizon. Use o ambiente Linux com essas extensões para os workers.
- Para executar localmente com o perfil PHP ITWAN/Nexo, reinicie o servidor PHP após habilitar ZIP e upload_max_filesize de 5M. Em uma atualização de ambiente, instale o lock e aplique a migração antes de abrir o agendamento.
- Interface verificada com typecheck, build e Playwright 10/10. O fluxo de CSV valida o download, a declaração inicialmente desmarcada, a exigência de referência e a substituição de variável na prévia.

## Passo 25 — Matrix → NEXO · 23/12/2026

**Evidência isolada.** PHP 8.4.28 e PHPUnit 12.5.48, comando `php vendor/bin/phpunit tests/Feature/MatrixImportTest.php --colors=never` em backend-laravel. Passaram 5 testes e 82 asserções com fixture sintética e destino em memória. Três contatos em lotes de dois e um, repetição sem inserção, divergências por falta, alteração e excesso, rollback lógico e falha de lote. Conferência estática de campos, sem aplicar DDL. Nenhuma conexão a dados reais.

**Homologação integrada BLOQUEADA.** Faltam exportação Matrix homologada, credenciais e banco isolados, antivírus real, janela de manutenção, backup e prova de restauração. O teste em memória não comprova execução do adaptador SQL Server. Sem autorização de produção. [Roteiro e limites](MATRIX-MIGRACAO.md) e [matriz por módulo](PARIDADE-MATRIX.md).

## Integrações e HSM — 23/12/2026

Rodada final isolada com PHP 8.4.28 e SQL Server local. Contratos selecionados passaram com 68 testes e 982 asserções em 41,587 s. LargePdfTest executado separadamente passou com 196 asserções, 15,562 s de gravação e leitura e pico de 60 MiB. A forte variação em relação aos 323,287 s concorrentes permanece risco de capacidade. Pint e diff --check passaram. Homologação externa e worker real pendentes. Sem autorização de produção. Consultar [matriz e comandos](INTEGRACOES-HOMOLOGACAO.md).

## Roteamento de respostas por disparo HSM • 24/12/2026

Cada lote pode ter seu próprio fluxo e fila de contingência, respeitando a unidade e os serviços autorizados. A campanha agrupa disparos e não define o destino. A aprovação congela o vínculo do lote. A prévia lista destinos diretos da versão publicada. O processamento usa a atribuição existente por envio e mantém o atendimento humano em curso. Consulte [Fluxos](FLUXOS.md#respostas-de-campanhas-do-whatsapp) para implantação, alertas e reversão.

Antes da liberação, aplique a migração das rotas de resposta, reinicie os workers e confirme uma fila ativa por unidade. Valide na homologação o vínculo com o fluxo publicado da operação. Os testes locais usam dados sintéticos e HTTP simulado. Nenhum envio comercial foi habilitado.

## Estabilização P0 · 25/12/2026

[Resultados da rodada local, implantação e rollback](../docs/ESTABILIZACAO-P0.md). Mantido **NO-GO** para clientes. A execução isolada do Redis/Horizon em Linux, a validação das assinaturas do ClamAV e a recuperação completa seguem pendentes. Não habilitar envios.

## Mesa com 20 agentes · 26/12/2026

[Diagnóstico de memória, preparação da mesa, resultados e recuperação](../docs/P0-MESA-26.md). A abertura a frio continua sujeita à degradação. A execução local não autoriza clientes reais nem habilita disparos.


## Homologação local em Linux · 26/12/2026

[Resultados e limitações do laboratório WSL2 e Docker](../docs/P0-LINUX.md). A indisponibilidade local anterior do Linux foi superada. Cargas de 100, 500 e 1.400 jobs com HTTP simulado, reinício, recuperação de worker, proxy, alertas locais, webhooks e restauração exercitados. O teste com 20 agentes ficou em 6,62 s de P95 a frio e 1,12 s após preparação. NO-GO para produção.
