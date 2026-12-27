# NEXO · homologação local em Linux

O laboratório usa WSL2, Ubuntu 24.04, Docker Engine pelo socket Unix e uma cópia do snapshot local e89aca1c com ajustes de build e testes. O diretório no Linux é /root/nexo. O diretório do Windows permanece separado. Não há acesso ao banco persistente, publicação de portas ou importação de .env. A imagem contém dependências de produção. Nenhum teste autoriza tráfego de clientes.

## Repetição no PowerShell

Verifique o espaço livre da unidade C e a memória antes de iniciar. Reserve margem para a expansão do VHDX e do arquivo de paginação do Windows. Durante a compilação e o primeiro lote de testes usamos temporariamente 3 GiB, três processadores e swap desativada. Houve timeouts ao abrir sessões adicionais no WSL durante a carga. Para os ensaios finais da mesa, do scanner e de queda usamos 4 GiB, quatro processadores e 1 GiB de swap. O arquivo .wslconfig afeta todas as distribuições do usuário. Não substitua configurações existentes.

```powershell
wsl -l -v
Get-PSDrive C
wsl -d NEXO-Lab -u root --cd /root/nexo -- docker version
wsl -d NEXO-Lab -u root --cd /root/nexo -- bash backend-laravel/tests/ops/p0-linux.sh
```

O último comando aceita uma lista de cenários como argumentos. Os arquivos de evidência ficam no diretório /root/nexo-results.* indicado no início. Interrompa se faltar espaço. Após o término, confira docker ps -a e docker network ls antes de parar a distribuição com wsl --terminate NEXO-Lab. Não execute docker compose up no projeto da empresa.

- tls verifica HTTPS, HSTS, proteção de /up, cabeçalhos encaminhados e Reverb WSS com origem autorizada e rejeitada. Usa nginx com certificado efêmero em rede interna.
- health verifica a detecção local de heartbeat vencido e a parada e recuperação do Horizon e Redis. O teste do scheduler executa apenas o heartbeat com schedule:test. Não aciona serviços externos.
- restore usa SQL Developer, Redis AOF e armazenamento cifrado com uma barreira sem escritas. Inclui uma assinatura inerte e rejeição de base vencida.
- 100, 500, 1400, kill e deploy executam Horizon e Redis reais em redes internas separadas. O provedor é simulado. As flags reais ficam desligadas. Apenas o processo de teste habilita a lógica de fila em memória após instalar o fake HTTP.
- deadlock simula erro transitório. webhook exercita concorrência e repetição. panel e panel-warm comparam a mesa com 20 processos, 1.400 protocolos e 14 mil mensagens. O tempo é do controlador. PASS funcional não garante a meta proposta de P95 de 2 s.
- backup mede recuperação SQL com escritas concorrentes. O RTO medido não inclui o retorno de todos os serviços nem o restabelecimento da rede do cliente.
- O teste separado bash backend-laravel/tests/ops/p0-signatures.sh usa rede apenas para atualizar o ClamAV com freshclam. O scanner lê a base em volume temporário em modo somente leitura e sem rede.

Não confundir o snapshot base com um commit publicado. Para atualizar a cópia, revise os arquivos e o diff antes de transportar alterações. Nunca copie segredos ou diretórios de dados. Os scripts dependem de Docker local, Git, Bash, Python 3 e OpenSSL. As instalações e o build precisam de acesso aos repositórios de pacotes e imagens.

## Evidências de 26/12/2026 em Belém, 27/12 em UTC

| Ensaio | Resultado | Observação |
| --- | --- | --- |
| Build Linux e proxy | PASS | PHP 8.4.29, SQL Developer 16.0.4335.5, Redis 7.4, HTTPS com HSTS, /up oculto, cabeçalho forjado recusado, WSS autorizado e origem alheia recusada |
| 100 jobs | PASS | 11,373 s, 8,79/s, P95 do job 202,8 ms |
| 500 jobs | PASS | 42,598 s, 11,74/s, P95 do job 201,4 ms |
| 1.400 jobs | PASS | 111,14 s, 12,6/s, P95 do job 218,5 ms |
| Reinício planejado | PASS | 96 ainda na fila, 100 conclusões, 100 chamadas únicas, 17,75 s |
| Webhook | PASS | 4 processos, 200 entradas em 2,951 s, 100 repetições, 100 mensagens e 100 protocolos, P95 de 120,74 ms |
| Backup SQL durante escritas | PASS | 10 escritas durante o backup, 13 de 31 marcadores recuperados, 18 posteriores ao ponto restaurado, RPO observado 305,078 ms, RTO observado 2,122 s, recibo recuperado duas vezes sem reenvio |
| Recuperação conjunta em pausa | PASS | 5,146 s para validar e restaurar o marcador SQL, Redis AOF e arquivo cifrado, sem perda do marcador |
| Mesa a frio | RISCO | 100 leituras sem erro, P95 6,622 s, primeira leitura P95 7,828 s, espera por compilação e consulta de prévias em MessageScope |
| Mesa preparada | PASS local | Aquecimento de 417 ms, 100 leituras sem erro, P95 1,118 s e máximo de 1,218 s |
| Assinaturas | PASS local com ressalva | FreshClam atualizou daily 28222, main 63, bytecode 339 e o scanner aceitou um anexo sintético limpo. Detecção testada com assinatura inerte separada. Motor 1.4.6 avisou que recomenda 1.4.7. Validar pacote atualizado antes de produção. |

O piloto deve preparar a mesa por unidade após as migrations e antes de abrir tráfego, conforme [procedimento de preparação](P0-MESA-26.md). A medição não inclui a interface do navegador. O ganho observado em dois bancos sintéticos independentes não garante latência após recompilação.

Na primeira rodada a recuperação sem rede encontrou erro de resolução de localhost. A repetição com TCP em 127.0.0.1 passou. O teste de webhook precisou da fixture JSON em montagem somente leitura. O Redis avisou sobre vm.overcommit_memory no host. Não alteramos parâmetros globais do kernel para ocultar o aviso. O FreshClam tentou notificar um clamd ausente. Removemos a diretiva de notificação da imagem, que usa clamscan diretamente. A atualização das assinaturas foi medida antes desse último ajuste.

As cargas de 100, 500 e 1.400 usaram dois workers sem chamadas duplicadas, sem jobs presos e sem falhas. Estas cargas e o reinício planejado foram medidos antes da correção da reconciliação. Os tempos excluem criação do banco e geração dos dados sintéticos.

## Recuperação e risco residual

A queda forçada do worker reproduziu uma falha intermitente de reconciliação. O SQL Server escolheu a consulta de paginação de CampaignDispatch como vítima do deadlock 1205. A correção aplica o backoff já existente apenas à leitura dos candidatos. A reparação de itens e as chamadas ao provedor continuam fora da repetição. O teste de injeção reproduziu duas leituras e confirmou uma inserção e um aceite. O teste de queda pós-correção registrou 99 conclusões, um item encaminhado para revisão, zero itens presos e 100 chamadas únicas em 69,095 s. Outra execução produziu as mesmas contagens, mas a substituição do arquivo do executor durante a rodada afetou a saída do Bash depois de gravar o PASS. A rodada limpa seguinte passou em 71,83 s com as mesmas contagens e código de saída zero. Nunca sincronizar scripts durante uma execução. [Métricas sanitizadas](P0-LINUX.json) incluem a falha 1205 antes da correção e ambas as rodadas limpas posteriores.

O observador local identificou o heartbeat vencido, a parada do Horizon e a parada do Redis. Verificou a recuperação dos três sinais. A entrega ao plantão, a perda de host e a recuperação de tráfego real não foram testadas. A suíte focada CampaignDispatchTest passou no Windows com 11 testes e 68 asserções. Pint passou nos quatro arquivos PHP alterados. O workflow de homologação manual inclui os novos testes, sem execução remota nesta rodada.

**NO-GO para produção.** Repetir a abertura a frio em infraestrutura dimensionada, validar o motor do scanner atualizado, DNS e certificados autorizados, alerta externo, recuperação completa com volumes e chaves de homologação, carga representativa e aceite de RPO e RTO. As contas reais, os provedores e o corte de tráfego ficam fora do laboratório.
