# P0 | Mesa de atendimento e recuperação local · 26/12/2026

**Decisão de operação — NO-GO para atendimento externo.** Esta rodada usa SQL Server Developer local, PHP 8.4.28, registros fictícios e saída desabilitada. Os ambientes de teste não leem a base da operação. O laboratório P25 cria uma base aleatória para cada ensaio. A suíte Laravel usa tempdb com prefixo próprio e rollback. Nenhum dado de clientes foi importado.

**Leitura rápida.** A versão entregue passou nas três rodadas locais preparadas, com P95 entre 1,41 e 1,67 s. A rodada a frio ficou em 7,05 s e permanece fora da meta. Consulte a seção de resultados com Carbon 3.17.0 para a comparação e o procedimento.

## Diagnóstico

O problema variava com a pressão de memória e com a primeira execução das consultas. A rodada anterior chegou a 18.795 ms de P95. Ao repetir a versão inicial nesta rodada, houve um pico de 268.200 KB solicitados pelas consultas e 128.840 KB concedidos simultaneamente. Foram observadas até dez solicitações aguardando concessão e 58 observações de RESOURCE_SEMAPHORE. O tempo de espera também oscilou com a compilação dos planos, criação de estatísticas e leituras frias. A amostragem não identifica causalidade exclusiva.

O laboratório lê somente contadores e tipos de espera de solicitações da base sintética a cada 200 ms. As observações somadas não representam duração nem número de eventos únicos. É necessário acesso às DMVs no SQL Server de laboratório. Não conceder esse acesso ao usuário da aplicação. O executor bloqueia dois laboratórios locais simultâneos pelo mesmo usuário Windows. O bloqueio foi exercitado e liberado pelo sistema operacional.

## O que mudou

- MessageScope passa apenas a prévia limitada, tipo reduzido e marcadores numéricos às funções de janela. A ordenação ainda usa data e ID, preservando desempate, contagem de não lidas, primeira resposta e última entrada. Os filtros por vínculo de canal, linha e escopo continuam antes da agregação.
- Uma página de identificadores entra como parâmetro JSON em OPENJSON, sem interpolação. A consulta mantém a mesma forma ao variar o tamanho da página. Requer SQL Server com nível de compatibilidade 130 ou superior. Não houve alteração de configuração na instância.
- DeskPages carrega apenas as colunas usadas, evita nova ordenação SQL sobre o resultado já paginado, reaplica autorização ao foco e revalida o protocolo ativo. A tabela social antiga só é lida se a página incluir vínculo legado. O resultado da mesa não é compartilhado entre usuários.
- O comando opcional php artisan nexo:desk-warm UNIDADE executa uma página representativa em modo de leitura, sem sessão, alteração de presença, despacho nem cache de dados. Usar antes da abertura depois de uma implantação, com a unidade de homologação no lugar de UNIDADE. Ele escolhe o primeiro vínculo por usuário e serviço e só retorna contagem e tempo. Se não houver itens naquela fila, não haverá preparação das prévias. Não substitui o teste de acesso com cada perfil. A reutilização do plano pelo SQL Server não é garantida.
- A preparação não é executada em toda requisição. Não limpe o cache global de planos para reproduzir este teste. O laboratório usa uma base separada a cada rodada.

## Como reproduzir no Windows

Executar a partir de backend-laravel, com PHP 8.4, pdo_sqlsrv, SQL Server Developer ou Express local e Python. O cenário da mesa executa cinco consultas de 50 itens em cada processo. O limite de dois segundos é uma meta proposta para o P95 do controlador, sem navegador nem rede. Registrar a primeira abertura além das demais. PASS do laboratório indica integridade, não valida o tempo de resposta. O executor agregado sai com NO-GO se nem todos os cenários obrigatórios forem executados com êxito.

```powershell
$env:NEXO_ALLOW_DISPATCH="false"
$env:NEXO_ALLOW_CAMPAIGNS="false"
$env:P25_HISTORY="1"
$env:P25_AGENTS="20"
$env:P25_WARM="0"
python tests/ops/p25-run.py panel
$env:P25_WARM="1"
python tests/ops/p25-run.py panel
python tests/ops/p25-run.py backup
python tests/ops/private-roundtrip.py
php -d memory_limit=512M vendor/bin/phpunit --do-not-cache-result tests/ops/LargePdfTest.php
```

## Recuperação, mídia e limites

A cópia SQL com escrita em paralelo preservou os seis registros anteriores ao backup e recuperou a sequência 1 a 17 de 35 até a parada. Dezoito gravações ficaram além do ponto restaurado. RPO observado de 346,116 ms e RTO do ensaio SQL de 2.076,33 ms, de VERIFYONLY até conferência da chave e do recibo. Uma resposta com aceite e recibo antecipado foi restaurada e reconciliada duas vezes. O estado final era lida, a outbox ficou vazia e não houve publicação de job ou requisição HTTP. Os arquivos .bak sintéticos ficam no diretório padrão de backup da instância sob retenção do DBA.

Um teste separado gravou, leu e restaurou arquivo criptografado em processos distintos usando diretórios descartáveis, chave efêmera e o caminho de unidade usado pelos fluxos. A cópia e leitura levaram 766 ms. Conferiu o hash, a separação de caminhos entre duas unidades e a rejeição de chave errada. Essa medição não deve ser somada ao RTO do SQL. O PDF de 100.000.000 de bytes foi salvo e recuperado com o mesmo hash e um byte adicional foi rejeitado. Foram 196 asserções e pico de 60 MiB do processo PHP. O teste levou 40,4 segundos incluindo a preparação. Sem scanner real, tráfego HTTP do upload, proxy ou Apache. O CI Linux agora inclui os testes de PDF e de arquivos entre processos.

Permanecem para o ambiente Linux isolado a execução do workflow NEXO P0 isolated, Redis/Horizon com 100, 500 e 1.400 jobs, queda e reinício, ClamAV com bases atualizadas, restauração conjunta e retomada com reconciliação. Também faltam validação de WSS atrás do proxy, observação de alertas externos e repetição do teste de latência com filas e histórico representativos na infraestrutura alvo. As provas locais não medem a experiência completa do navegador.

## Medições intermediárias antes do limite de memória

Rodadas consecutivas de uma versão intermediária da consulta com 20 processos, 1.400 protocolos, 14 mil mensagens e 100 leituras por rodada. Tempos em milissegundos. A coluna de preparação é medida separadamente e não foi somada ao tempo de cada leitura. As quatro medições usaram Carbon 3.15.2 antes da troca de dependência.

| Rodada | Preparação | P50 | P95 | P95 da primeira leitura | P95 das seguintes | Pico solicitado (KB) |
|---|---:|---:|---:|---:|---:|---:|
| Fria | Nenhuma | 627 | 7.569 | 8.713 | 1.090 | 39.512 |
| Preparada 1 | 415 | 423 | 1.429 | 2.189 | 879 | 40.800 |
| Preparada 2 | 380 | 452 | 1.019 | 1.081 | 608 | 45.528 |
| Preparada 3 | 498 | 371 | 1.656 | 2.289 | 624 | 42.928 |

Não foram observadas solicitações à espera de concessão de memória nessas quatro rodadas intermediárias. A primeira rodada instrumentada antes das alterações teve P95 de 2.740 ms e 10 solicitações esperando no pico. A preparação reduziu o risco de compilação simultânea mas não elimina arranque frio. Em dois dos três testes preparados, o P95 da primeira leitura excedeu a meta e o P95 geral ficou abaixo dela. Não extrapolar ganhos para um número garantido de usuários. Os tempos anteriores de 18,8 s e 28,6 s não foram usados como denominador para calcular melhoria.

Consulte [dados sintéticos sanitizados](P0-mesa-26.json). baseline26 identifica a consulta anterior. narrow26, stable26 e warm26 são experimentos intermediários. A série 26-release contém as quatro medições acima, a partir do índice zero. A versão de base é a referência recuperável f3bc2677 mais o diff da rodada. Não foram executadas alterações globais de memória, cache, paralelismo ou permissões no SQL Server.

## Dependências

O Composer encontrou dois avisos no Carbon 3.15.2, relativos a [conversão de datas localizadas](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-5cvh-686p-h46c) e [interpretação de intervalos](https://github.com/CarbonPHP/carbon/security/advisories/GHSA-3hfg-7jjg-93f8). O único pacote atualizado nesta etapa foi nesbot/carbon para 3.17.0. As extensões pcntl e posix foram ignoradas somente para a instalação local no Windows. Continuam exigidas na imagem Linux.

## Resultado da versão local com Carbon 3.17.0

**Valem as medições 26-cap para a versão entregue.** As rodadas 26-release e 26-carbon são intermediárias. A primeira repetição com a dependência atualizada, antes do limite de memória por consulta, encontrou forte pressão no servidor. O P95 frio foi 28.770,83 ms com até 20 consultas aguardando memória. O P95 preparado foi 2.123,60 ms. Não há evidência para atribuir isso à dependência. A capacidade da máquina e a memória disponível variaram.

Foi aplicado MAX_GRANT_PERCENT=0.5 à contagem, paginação da mesa e consulta de prévias da página. O valor é percentual da referência do pool e não uma reserva fixa de RAM. É uma escolha para estas consultas, a validar na infraestrutura alvo. O [manual de dicas de consulta do SQL Server](https://learn.microsoft.com/en-us/sql/t-sql/queries/hints-transact-sql-query?view=sql-server-ver17) explica que o pool padrão fornece ao menos o mínimo necessário e um pool personalizado pode rejeitar uma consulta sem esse mínimo. Antes de liberar, comparar planos, concessões, operações em tempdb e leituras no pool utilizado pela empresa. Limitar a concessão pode gerar gravações temporárias. Nenhum parâmetro global foi alterado.

| Execução 26-cap | Preparação em ms | P50 em ms | P95 em ms | P95 da primeira leitura em ms | P95 das seguintes em ms | Pico solicitado em KB | Máximo de consultas esperando concessão |
|---|---:|---:|---:|---:|---:|---:|---:|
| 0 · fria | Nenhuma | 621 | 7.054 | 7.415 | 3.981 | 18.944 | 9 |
| 1 · preparada | 524 | 494 | 1.460 | 1.912 | 1.061 | 25.120 | 12 |
| 2 · preparada | 477 | 498 | 1.412 | 1.656 | 985 | 23.744 | 8 |
| 3 · preparada | 1.033 | 524 | 1.666 | 1.876 | 846 | 30.400 | 11 |

As quatro rodadas totalizam 400 leituras da mesa sem erro funcional. Cada rodada começou em base isolada. No ensaio frio houve 474 observações de espera de compilação de plano. A execução sem preparação não atende à meta. O pico de memória solicitado caiu nas amostras, mas sob pressão ainda houve espera. Não extrapolar uma melhora percentual estável, não confundir média de percentis com P95 agregado nem apresentar preparação como obrigatória para integridade dos dados.

### Procedimento de implantação assistida

1. Restaurar cópia sintética em ambiente isolado. Confirmar versão do SQL Server, nível de compatibilidade e pool de recursos. Manter as duas flags de despacho desligadas e saída para provedores bloqueada.
2. Depois das migrations, com o mesmo PHP e configuração do serviço, executar `php artisan nexo:desk-warm UNIDADE` para cada unidade de homologação relevante. Substituir UNIDADE pelo identificador autorizado. A preparação é explícita, sem agendamento automático ou gravação de presença. Contagem zero indica ausência de amostra para prévias.
3. Abrir o acesso de teste por etapas. Medir P95 da primeira leitura separadamente. Se houver espera persistente, segurar expansão do piloto. Capturar métricas de memória e compilação, plano real e IO de tempdb, sem registrar textos de clientes. Repetir após reinício e mudança de estatísticas. Não limpar caches globais.
4. Para desfazer só esta rodada, voltar à imagem correspondente ao snapshot anterior f3bc2677 em ambiente isolado, conservando as correções de dependências na versão a implantar. Nenhum esquema novo foi exigido além da migration 000021 da rodada anterior. Não reabrir envios por causa de um rollback da mesa.

### Validação complementar

A auditoria do Composer voltou a zero avisos após instalar Carbon 3.17.0. Passaram também composer validate --strict, npm audit --audit-level=high, typecheck, build e Playwright com API simulada (11/11). Corrigido o namespace do teste de PDF para corresponder à pasta tests/ops. O teste de mapa de classes com composer dump-autoload -o --strict-psr --dry-run e o teste de PDF com as 196 asserções foram repetidos com a versão instalada. O último ensaio do PDF levou 15,2 s no total, com 60 MiB de pico. Não atribuir essa diferença ao Carbon, pois a carga do computador não era controlada.

Após a última mudança de consulta, a execução completa de php vendor/bin/phpunit --do-not-cache-result --display-skipped passou com 158 testes e 2.136 asserções, sem skips, em 2 min 36,957 s. Pico de 120 MiB. Pint --test e diff --check passaram. Nenhum envio real ou alteração no banco persistente.
