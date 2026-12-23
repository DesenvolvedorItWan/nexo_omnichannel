# Integrações e mídia — ensaio isolado

23/12/2026. Ambiente local Windows com PHP 8.4.28, SQL Server tempdb, tabelas com prefixo aleatório em transação revertida, cache em memória, HTTP e transportes simulados. Nenhuma conta externa de teste foi fornecida para esta rodada. Não utilizar credenciais ou destinatários de produção.

## Controles e evidências

Valores abaixo são as chaves de habilitação. Todas as flags da tabela têm padrão false. Testes habilitam apenas o necessário em memória. A inclusão das flags NEXO_HSM_ADMIN, NEXO_ENTRA_ENABLED e NEXO_DIALOGFLOW_ENABLED exige revisão explícita ao atualizar instalações já configuradas. Manter acesso administrativo alternativo antes de alterar SSO. As rotas de entrada, consultas administrativas da Meta e verificações acionadas pelo operador têm controles próprios de assinatura, canal e credenciais. Desligar disparos não corta toda comunicação de rede. Para isolamento completo use também bloqueio de saída.

| Integração | Controle e credenciais necessárias | Contrato local e comportamento | Homologação pendente |
|---|---|---|---|
| WhatsApp oficial | NEXO_ALLOW_DISPATCH, token de linha, WABA, phone number ID, app secret e verify token | MessageFlowTest e CampaignDispatchTest. Graph 5 s para conexão e 15 s total. Webhook deduplicado. Resultado incerto vai para revisão. | Linha de laboratório e webhooks reais |
| Instagram | NEXO_ALLOW_DISPATCH e canal ativo com conta, token e segredo | ChannelsTest e MessageFlowTest. POST 12 s. SafePost admite até duas novas tentativas apenas em falha DNS/conexão sem transmissão. | Escopos, revogação e recibos |
| HSM | NEXO_HSM_ADMIN para sync e submit, NEXO_META_APP_ID e credenciais da linha. NEXO_ALLOW_CAMPAIGNS e dispatch para campanhas | TemplateMediaTest. Submissão única, estado CHECK persistido antes do POST. Sincronização transacional descarta duplicatas idênticas e rejeita conflitos. | Aprovação e rejeição efetivas, botões, limites, custo e amostra com conta de teste |
| Microsoft Entra | NEXO_ENTRA_ENABLED, ENTRA_TENANT_ID, ENTRA_CLIENT_ID, ENTRA_CLIENT_SECRET, callback e identidade local | NexoNativeTest. Código consumido uma vez, token 10 s e chaves 8 s, nega em falha | Login válido e expiração em tenant de teste |
| Dialogflow | NEXO_DIALOGFLOW_ENABLED, NEXO_DIALOGFLOW_FILES por unidade e serviço, projeto ativo. Nó separado NEXO_FLOW_BOT | NexoNativeTest e FlowIntegrationTest. OAuth e detectIntent 4 s cada no serviço nativo. Fallback local sem repetir POST | Reconhecimento e permissões do projeto |
| Genesys | NEXO_FLOW_GENESYS, NEXO_FLOW_HOSTS e conexão protegida | FlowIntegrationTest. POST com chave derivada da execução, sem retry automático | Confirmar suporte externo à chave e conciliar sessionId antes de repetir |
| Sheets | NEXO_FLOW_SHEETS, host Google autorizado, token, planilha e aba | FlowIntegrationTest. Leitura GET, validação de cabeçalho e mapeamento | Renovação do token e cota |
| REST | NEXO_FLOW_REST, NEXO_FLOW_HOSTS e autorização da conexão | FlowIntegrationTest. HTTPS, timeout do nó, GET com uma repetição para 502/503/504 ou conexão recusada. POST exige chave e não se repete | Validar idempotência no destino |
| MySQL | NEXO_FLOW_MYSQL, NEXO_FLOW_MYSQL_CA, host, PDO MySQL, conta de leitura. INSERT exige NEXO_FLOW_WRITE e usuário separado | FlowIntegrationTest. Plano parametrizado, timeout de conexão e limite de SELECT. Sem retry automático de INSERT | Testar TLS, driver e restrição única no destino. Timeout de conexão não limita toda escrita |

## Falhas, reconciliação e retenção

Após timeout de submissão HSM, sincronize a mesma WABA. Se a identidade não puder ser confirmada, mantenha CHECK e compare no provedor antes de intervir. Não force nova submissão. A rotina de campanhas reconcilia envios, não aprova templates. A recuperação de MediaOutbox roda a cada minuto e reagenda falhas de publicação em 120 s. Não há garantia de atomicidade distribuída para gravações em outros sistemas. Em falha local após escrita externa, congelar reexecução, consultar por chave de negócio no destino, reconciliar e registrar o resultado sem corpo ou segredo.

Dados de mídia ficam criptografados por unidade. No HSM, a escrita verifica SHA-256 dentro da transação e a leitura revalida tipo, bytes e hash. A prévia serve imagem da unidade, PDF e vídeo usam metadados. O cache de media ID dura um dia e o link assinado opcional dura 15 minutos. NEXO_HSM_LINK_FALLBACK e NEXO_HSM_TEST permanecem desligados. Cache e link expirados não apagam o arquivo. Não há expurgo automático geral comprovado. Definir prazo por finalidade, dependências de campanhas, retenção de backups e aprovação do responsável antes de eliminar anexos. Não remover partes de ativos em uso.

## Dependências e reprodução

Instalar FFmpeg incluindo ffprobe no PATH do PHP web e do worker. Instalar o módulo ZIP correspondente ao mesmo PHP 8.4. Em Windows habilitar extension=zip no php.ini exibido por php --ini. Em Debian com PHP empacotado instalar php8.4-zip e ffmpeg. Reiniciar processos persistentes. O Dockerfile compila zip e verifica ffprobe e ZipArchive no build. Repetir os comandos no worker implantado.

```powershell
ffprobe -version
php --ri zip
php -r 'exit(class_exists("ZipArchive") ? 0 : 1);'
php vendor/bin/phpunit --display-skipped --filter 'TemplateMediaTest|FlowIntegrationTest|NexoNativeTest|MessageFlowTest|ChannelsTest|test_xlsx|CampaignDispatchTest'
php vendor/bin/phpunit tests/ops/LargePdfTest.php
php vendor/bin/pint --test
```

XLSX requer ext-zip e ZipArchive. Na ausência da extensão o backend recusa XLSX e orienta CSV UTF-8. O teste de MP4 deve ser repetido sem ffprobe para conferir a mensagem de indisponibilidade. O teste de 100 MB usa um arquivo sintético com marcadores de PDF para exercitar a fronteira de tamanho e o armazenamento. Não avalia renderização, upload pela rede, tempo do proxy, ClamAV real ou a aceitação do documento pela Meta. Ver [regras HSM](META-TEMPLATES.md) e [política de segurança](SEGURANCA-OPERACIONAL.md).

## Evidência de carga local

Em 23/12/2026, o ensaio de armazenamento executado inicialmente junto com os contratos processou 100.000.000 bytes, 191 partes criptografadas e leitura com SHA-256 idêntico. O arquivo de 100.000.001 bytes foi recusado com 422. Tempo de ida e volta 323.287 ms sob concorrência, pico do processo 77.594.624 bytes. A execução concorrente da suíte ampla foi interrompida para evitar repetir essa carga. O caso pesado foi extraído para tests/ops/LargePdfTest.php. Use NEXO_FILE_METRICS=1 para registrar duração e memória. O valor mede escrita e reconstrução locais, sem upload externo. O worker de campanhas possui timeout de 50 s, portanto medir separadamente reconstrução, upload e tempo da fila antes de habilitar documentos grandes. Não aumentar timeout sem rever retry_after e as reservas.

A CLI local com ZIP habilitado encontrou ffprobe 2023-02-13-git-2296078397. Com PATH restrito, o teste de vídeo confirmou erro explícito sem ffprobe (1 teste, 2 asserções). Imagem Docker e workers implantados ainda não verificados. Não houve teste de login Microsoft válido nem envio a Meta, Instagram, Dialogflow, Genesys, Sheets, MySQL ou REST reais. Os testes usam fakes em processo, sem servidor HTTP ou banco MySQL externo. Os casos de conflito de catálogo, replay de callback e retomada de mídia não comprovam recuperação de toda falha possível em todos os fornecedores.

## Integrações e HSM — 23/12/2026

Rodada final isolada com PHP 8.4.28 e SQL Server local. Contratos selecionados passaram com 68 testes e 982 asserções em 41,587 s. LargePdfTest executado separadamente passou com 196 asserções, 15,562 s de gravação e leitura e pico de 60 MiB. A forte variação em relação aos 323,287 s concorrentes permanece risco de capacidade. Pint e diff --check passaram. Homologação externa e worker real pendentes. Sem autorização de produção. Consultar [matriz e comandos](INTEGRACOES-HOMOLOGACAO.md).
