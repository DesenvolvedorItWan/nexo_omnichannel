# Segurança operacional do painel e dos anexos

## Limites por minuto

O middleware `throttle:panel` cobre todos os grupos staff e admin de `routes/nexo.php`, incluindo o arquivo de atendimentos. Abrange as famílias `/api/conversas`, `contacts`, `desk-media`, `rede`, `customers`, `admin/desk-options`, `admin/dialogflow`, `admin/operations`, `admin/contact-labels`, `admin/flows`, `admin/agents` e `admin/company`. Os limites específicos de integração, mídia, login e webhook permanecem independentes.

| Variável | Padrão | Consumo |
|---|---:|---|
| NEXO_PANEL_READ | 360 | Métodos seguros, incluindo consultas e polling |
| NEXO_PANEL_WRITE | 90 | Demais métodos, inclusive consultas por POST |
| NEXO_PANEL_UPLOAD | 20 | Limite adicional para anexos dataUrl, planilhas sheet, asset/header de fluxo e mídia HSM |

A chave é derivada do usuário da sessão, compartilhada entre unidades e abas, com IP de contingência. Valor mínimo 1. Use cache Redis compartilhado e proxies confiáveis. Em HTTP 429, respeite Retry-After. Antes de elevar cotas, confira picos de polling, digitação e chamadas repetidas. Limite também tamanho e concorrência no proxy, pois o PHP pode receber o corpo antes do middleware.

## Arquivos novos

Configure NEXO_CLAMSCAN com o caminho absoluto de clamscan em todos os processos web e workers. O executável deve ser administrado pela infraestrutura, fora das pastas graváveis pelo aplicativo. A variável não instala o programa. Atualize a base de assinaturas e valide a versão, limites internos e capacidade para documentos de até 100 MB. Após mudar o ambiente, atualize o cache de configuração e reinicie os workers. Homologue com arquivo limpo, amostra de teste do antivírus e processo indisponível em ambiente isolado.

UploadScanner envia o conteúdo por entrada padrão, sem shell, sem nome do cliente e sem registrar saída. Apenas saída 0 permite continuar. Saída 1 bloqueia com 422, inclusive quando o scanner sinaliza limite excedido. Ausência, arquivo ilegível, timeout de 30 s ou falha operacional bloqueiam com 503. Só local e testing admitem variável vazia. O evento nexo.upload.rejected identifica missing, unreadable, unavailable ou detected. Investigue falhas repetidas antes de solicitar novo upload. Em ingestão assíncrona o arquivo não é persistido e vale o tratamento de falha da mídia recebida. Não há quarentena nem varredura retroativa.

- Mesa, Webchat e mídia recebida usam Media. O servidor verifica tamanho de até 6 MiB, MIME por conteúdo, assinatura binária e extensão compatível. Imagens têm teto de 5 MiB e 24 megapixels. Na mesa a extensão é obrigatória. Para entradas sem nome do provedor, o servidor deriva a extensão.
- Fluxos enviam bytes sem nome original e são armazenados por hash. Validam assinatura e tipo pelo conteúdo. Cabeçalho aceita JPG ou PNG de até 1 MiB.
- HSM exige extensão, assinatura e MIME compatíveis, com até 5 MB para imagens, 16 MB para MP4 e 100 MB para PDF. Mantém inspeção com ffprobe para vídeo.
- Planilhas CSV e XLSX de até 5 MB passam pelo scanner antes da leitura. CSV não possui assinatura mágica. O leitor de XLSX verifica a estrutura ZIP.

## Logs e retenção

Em produção mantenha APP_DEBUG=false. Delivery e CampaignDispatch registram estado, tipo de exceção, contagens e hashes de correlação quando necessários. Os jobs de mídia e bloqueio de template usam HMAC com chave da aplicação para mensagem e lote. Webhooks registram rota parametrizada e status. O limite de requisições usa IP pseudonimizado. Restrinja inclusive os hashes à operação autorizada.

Não registrar corpos, nomes de arquivos, mensagens de exceção externas, tokens, cookies, URLs assinadas, query strings, telefones, e-mails ou IDs externos brutos. Aplique a mesma filtragem ao proxy e APM. Filas com falha e backups devem ter acesso restrito e expurgo próprio.

Política para logs técnicos de rotina de 14 dias. No canal daily use LOG_DAILY_DAYS=14. O Compose usa stderr e exige configurar rotação e expurgo no coletor externo, inclusive réplicas. Confira o descarte e as permissões em cada implantação. A configuração Laravel não garante retenção no coletor.
