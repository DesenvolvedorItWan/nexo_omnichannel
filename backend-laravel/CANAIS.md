# Canais do NEXO

O catálogo reúne exclusivamente WhatsApp Cloud API, Instagram e Webchat. CV CRM e Sienge continuam em Integrações. Dialogflow continua na triagem.

## Contrato

O painel recebe `channels` e `integrations` de `GET /api/admin/company`. As projeções `numbers`, `connectors` e `business.lines` mantêm compatibilidade. A edição usa `POST /api/admin/company/business` para WhatsApp e `POST /api/admin/company/connectors` para os outros dois canais. A sessão define a unidade e o servidor valida o serviço.

`ChannelCatalog` identifica cada canal por unidade, tipo e ID original. A coluna `channel_key` é interna. O catálogo prioriza `nexo_channels` e inclui registros ausentes de `wa_numeros`, `nx_channel_<id>` e `itwan_connectors`. O painel grava os dois formatos na mesma transação. Durante a transição, use apenas o painel atualizado para alterar canais. A triagem, campanhas e distribuição ainda consultam as estruturas anteriores.

| Adaptador | Verificação | Capacidades |
| --- | --- | --- |
| WhatsApp | Desafio, assinatura, WABA e telefone | Texto, mídia, botões, listas, modelos, recibos de entrega e leitura |
| Instagram | Desafio, assinatura, conta e destinatário | Texto, imagem, áudio e vídeo |
| Webchat | Origem HTTPS permitida e sessão do visitante | Texto, imagens, anexos, Reverb e consulta periódica de contingência |

Os adaptadores normalizam entradas para `Inbox`. As respostas externas continuam na fila `replies`. O Webchat persiste a mensagem localmente e sinaliza pelo Reverb após a confirmação da transação. Consulte [Mesa, histórico e Webchat](EXPERIENCIA-OMNICHANNEL.md). A prontidão indica apenas a presença dos campos exigidos. A verificação do webhook tem data própria. A expiração do token fica vazia quando desconhecida. O catálogo admite draft, active, disabled e error. O painel atual alterna active e disabled.

## Credenciais

A configuração privada é cifrada com Laravel Crypt e APP_KEY. Os campos públicos são selecionados explicitamente. A máscara indica presença. Campos de senha vazios preservam os valores atuais. Para Instagram, cada valor salvo no painel precede a chave correspondente do JSON NEXO_CONNECTOR_SECRETS no servidor. As chaves são NEXO_IG_<ID_EM_MAIÚSCULAS>_TOKEN, _SECRET e _VERIFY. O preenchimento inicial não copia segredos do ambiente. Quando unidades reutilizam o mesmo ID, configure as três credenciais por unidade no painel para evitar compartilhar o fallback global.

## Implantação e retorno

Faça backup do SQL Server e preserve a APP_KEY. Na pasta backend-laravel, aplique o esquema antes de liberar o novo código e reinicie os workers após a publicação.

```sh
php artisan migrate
php artisan nexo:channels-backfill
```

O comando aceita `--unit=ID`. Repetir insere somente ausências. Confira quantidades por unidade e tipo. Para retornar, pare as gravações, preserve a tabela cifrada, restaure as credenciais do Instagram no ambiente e volte o código e os workers juntos. A reversão da migration remove apenas nexo_channels. As credenciais do Instagram gravadas exclusivamente pelo painel se perdem se a tabela for removida sem backup.

## Mensagens e entrega

Aplique \`php artisan migrate\` antes de liberar o código e reiniciar os workers. Na troca, pause entradas e esvazie a fila antiga. O protocolo e as mensagens passam a guardar o tipo, o ID do canal e um resumo da origem que inclui unidade, conta do provedor e destinatário. Protocolos antigos sem vínculo aguardam a próxima entrada autenticada. Um job antigo sem origem comprovada é bloqueado.

Cada adaptador valida a requisição, produz \`InboundMessage\` e envia \`OutboundMessage\`. O serviço Inbox registra a entrada e mantém triagem, fila e protocolo. Outbound verifica a origem antes de enfileirar e novamente no worker. No Webchat a publicação local é síncrona. NEXO_ALLOW_DISPATCH controla os provedores externos.

| Estado | Significado |
| --- | --- |
| received | Entrada autenticada e gravada |
| queued | Saída registrada e aguardando confirmação |
| sent | Provedor aceitou e retornou ID, ou mensagem publicada no Webchat |
| delivered | Recibo de entrega do WhatsApp |
| read | Recibo de leitura do WhatsApp |
| failed | Erro do provedor ou falha técnica |
| blocked | Origem divergente, canal inativo ou envio impedido por política |

A identidade de entrada combina unidade, canal e ID externo. O Webchat inclui a sessão. O índice de tentativas impede nova transmissão automática do mesmo ID local. Recibos repetidos ou atrasados não rebaixam a leitura. O sistema não infere entrega ou leitura a partir do aceite.

Consulte \`nexo_send_attempts\` por \`scope_id\`, \`kind\` e \`local_id\`. O log estruturado \`nexo.message.delivery\` registra o motivo e os identificadores, sem corpo ou credenciais. Em queda abrupta após o envio e antes da confirmação, confira as tentativas pendentes no provedor antes de reenviar. Uma interrupção sem callback pode deixar a tentativa em queued.

### Exemplos fictícios para testes

- [WhatsApp](tests/Fixtures/Channels/whatsapp.json) e [recibo](tests/Fixtures/Channels/receipt.json) em POST /api/whatsapp/webhook?u=alpha.
- [Instagram](tests/Fixtures/Channels/instagram.json) em POST /nexo/instagram/{connector}?u=alpha.
- [Webchat](tests/Fixtures/Channels/webchat.json) em POST /nexo/chat/{connector}?u=alpha. Use Origin https://example.org. Para consultar a conversa, envie apenas session e cursor.

Nos dois canais Meta, assine os bytes exatos do JSON com o segredo do canal em X-Hub-Signature-256. Veja [MessageFlowTest](tests/Feature/MessageFlowTest.php). Para executar somente esses cenários com o banco de testes configurado, use \`php vendor/bin/phpunit tests/Feature/MessageFlowTest.php\`.

## Destino por fluxo

Consulte o [motor de fluxos](FLUXOS.md). O catálogo expõe `flow_id` nas configurações dos três canais. O campo é validado na gravação da linha ou conector. Uma sessão aberta continua na versão fixada mesmo quando muda o destino. O serviço da fila é escolhido no handoff. Se o fluxo ficar indisponível, a conversa nova segue para atendimento humano e gera alerta. Mantenha ao menos um serviço ativo por unidade.
