# Passo 25 — Carga, falhas e restauração

**NO-GO em 23/12/2026.** Quatro verificações funcionais passaram e cinco cenários obrigatórios estão bloqueados. O painel apresentou latência elevada. Não há aceite de desempenho, continuidade ou capacidade de campanha.

Responsável pela execução assistida — Codex. Base Git a9aaa308adc72ff7e897ccd22a91653821f5bed9 com alterações locais, incluindo este harness ainda sem commit. Rodada consolidada iniciada às 18h57 UTC. [Evidências JSONL por cenário](P25-resultados.jsonl) com horário UTC, ambiente, comando individual, status e métricas ou causa do bloqueio. A saída 1 é esperada em NO-GO. Os resultados abaixo são da mesma rodada.

## Checklist

| Cenário | Resultado | Medição e limite da evidência |
|---|---|---|
| [ ] 100 jobs | BLOQUEADO | Docker indisponível. Sem medidas de fila ou entrega. |
| [ ] 500 jobs | BLOQUEADO | Docker indisponível. Sem medidas de fila ou entrega. |
| [ ] 1.400 jobs | BLOQUEADO | Docker indisponível. Sem medidas de fila ou entrega. |
| [ ] Morte durante aceite simulado | BLOQUEADO | Sem Redis e Horizon isolados. Recuperação e ausência de reenvio ainda não demonstradas. |
| [ ] Deploy com fila ativa | BLOQUEADO | Sem teste de reinício do Horizon. O ensaio planejado reinicia a mesma versão. |
| [x] Deadlock simulado | PASS | SQLSTATE 40001 e código 1205 injetados após INSERT. Duas tentativas, uma linha confirmada e uma passagem pelo marcador após a transação em 149,43 ms. Sem disputa real entre vítimas nem envio. |
| [x] Webhooks assinados | PASS | 4 processos, 200 chamadas em 3,567 s, 56,07/s, 100 reentregas, 100 mensagens recebidas e 100 protocolos. p50 47,06 ms, p95 287,11 ms, máximo 390,94 ms. Pico PHP de 26 MiB por processo. |
| [x] Painel funcional | PASS | 1.400 protocolos, 10 agentes em processos simultâneos, 5 páginas por agente, 50 leituras em 14,776 s, 3,38/s. p50 151,49 ms, p95 13.959,14 ms e máximo 14.257,02 ms. Pico PHP de 28 MiB por processo. |
| [x] Backup concorrente e restore SQL | PASS | 18 gravações entre as amostras antes e depois do backup de 1.846,54 ms. Restore em base separada, VERIFYONLY, CHECKDB, leitura de 4.096 linhas de preenchimento e decifragem de canal fictício. |
| [ ] Latência, RPO e RTO aceitos pelo negócio | PENDENTE | Definir limites, repetir sob carga sustentada e obter aceite de Operações. |

### Interpretação

Windows, PHP 8.4.28, SQL Server Standard Developer 17.0.1000.7, conexão local por memória compartilhada e RCSI ligado. Bases NexoLab aleatórias criadas por cenário e removidas após execução. Identidade integrada local, sem credenciais de clientes. Chave efêmera. Backups sintéticos ficam no diretório de backup da instância sob retenção do DBA.

Os testes de painel e webhook chamam os controllers com objetos Request. O painel usa dez identidades sintéticas com presença e contexto injetado. Os processos se sobrepuseram por 13,36 s. Não foram testados navegador, cookies, proxy, TLS, middleware de rota, Redis compartilhado ou HTTP de entrada. Cache em memória por processo e fila síncrona. O PASS verifica respostas e contagens. O p95 anterior de 3.266,45 ms na rodada preliminar já era alto. Investigar espera SQL, inicialização concorrente e consultas por página antes de definir capacidade. Não há causa comprovada.

**RPO observado de 335,299 ms** entre os carimbos SQL do último registro recuperado (20) e do último confirmado antes da parada (40). Perderam-se 20 registros do escritor sintético. As seis gravações anteriores ao início do backup estavam entre as 20 recuperadas. A sequência restaurada é contínua de 1 a 20. **RTO observado de 1.323,21 ms** do início de VERIFYONLY até a validação do banco restaurado e da chave. A medição não inclui detecção, troca de tráfego, retomada dos workers ou recuperação de Redis. O ensaio mede a base SQL com um escritor e carga de preenchimento, sem restauração conjunta dos serviços.

Antes da rodada consolidada, corrigimos a limpeza da conexão SQL, a criação das contas sintéticas do painel, a seleção de cache isolado, a verificação do retorno do webhook e a comparação numérica da sequência restaurada. A primeira base de deadlock foi removida após conferência de nome e conteúdo. A rodada consolidada registrou cleanup=true nos quatro ensaios SQL.

## Reprodução

Em backend-laravel, com Python 3.10+, Git, PHP 8.4 com pdo_sqlsrv, dependências Composer e SQL Server Developer/Express local dedicado ao laboratório. A conta local precisa poder criar e remover bases e efetuar backup e restore. Não usar instância de produção. No Windows desta rodada faltaram Docker CLI, WSL, pcntl e posix. Para os cinco cenários de Horizon, usar Docker Linux local, com acesso para baixar dependências e imagens públicas e autorização para os termos da imagem SQL Server Developer. Os contêineres de execução ficam em rede interna descartável sem portas publicadas.

```powershell
python tests/ops/p25-run.py | Tee-Object -FilePath ../docs/P25-nova-rodada.jsonl
python tests/ops/p25-run.py deadlock webhook panel backup
python tests/ops/p25-run.py 100 500 1400 kill deploy
php vendor/bin/pint --test
git -c core.safecrlf=false diff --check
```

Cada nome também pode ser usado sozinho. Rodadas parciais ficam em NO-GO por definição. Mesmo com nove PASS, o script retorna REVIEW para análise humana. Preservar o JSONL de cada rodada.

### O que ainda precisa ser comprovado

O modo p25 do horizon-smoke.php usa a preparação compartilhada de exercise.php. O smoke legado com flags desligadas só comprova drenagem. O laboratório Docker prepara SQL efêmero, Redis 7 e dois workers Horizon. A substituição de artisan existe apenas no contêiner de teste. As flags são liberadas somente no processo isolado após instalar Http::fake e bloquear requisições não simuladas. A imagem de produção e o artisan do repositório permanecem inalterados.

Medir do início do processamento até a drenagem, excluindo preparação. Exigir contagens de tentativas, recibos, terminais, requisições simuladas únicas, falhas, profundidade e itens ativos. A latência p95 do worker exclui tempo na fila. O cenário kill usa SIGKILL no próprio worker após registrar o aceite fictício. Exigir exatamente um item em revisão, uma falha e nenhum segundo envio. Deploy exige fila não vazia antes e depois da parada e processamento por novos workers. Repetir os testes com instância de homologação isolada e anexar evidência antes de reconsiderar a decisão. Nenhum desses cinco cenários foi validado em Docker nesta rodada.
