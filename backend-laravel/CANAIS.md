# Canais do NEXO

O catálogo reúne exclusivamente WhatsApp Cloud API, Instagram e Webchat. CV CRM e Sienge continuam em Integrações. Dialogflow continua na triagem.

## Contrato

O painel recebe `channels` e `integrations` de `GET /api/admin/company`. As projeções `numbers`, `connectors` e `business.lines` mantêm compatibilidade. A edição usa `POST /api/admin/company/business` para WhatsApp e `POST /api/admin/company/connectors` para os outros dois canais. A sessão define a unidade e o servidor valida o serviço.

`ChannelCatalog` identifica cada canal por unidade, tipo e ID original. A coluna `channel_key` é interna. O catálogo prioriza `nexo_channels` e inclui registros ausentes de `wa_numeros`, `nx_channel_<id>` e `itwan_connectors`. O painel grava os dois formatos na mesma transação. Durante a transição, use apenas o painel atualizado para alterar canais. A triagem, campanhas e distribuição ainda consultam as estruturas anteriores.

| Adaptador | Verificação | Capacidades |
| --- | --- | --- |
| WhatsApp | Desafio, assinatura, WABA e telefone | Texto, mídia, botões, listas, modelos, recibos de entrega e leitura |
| Instagram | Desafio, assinatura, conta e destinatário | Texto, imagem, áudio e vídeo |
| Webchat | Origem HTTPS permitida e sessão do visitante | Texto, imagens, anexos e consulta periódica |

Os adaptadores normalizam entradas para `Inbox`. As respostas externas continuam na fila `replies`. O Webchat publica a mensagem localmente para a próxima consulta. A prontidão indica apenas a presença dos campos exigidos. A verificação do webhook tem data própria. A expiração do token fica vazia quando desconhecida. O catálogo admite draft, active, disabled e error. O painel atual alterna active e disabled.

## Credenciais

A configuração privada é cifrada com Laravel Crypt e APP_KEY. Os campos públicos são selecionados explicitamente. A máscara indica presença. Campos de senha vazios preservam os valores atuais. Para Instagram, cada valor salvo no painel precede a chave correspondente do JSON NEXO_CONNECTOR_SECRETS no servidor. As chaves são NEXO_IG_<ID_EM_MAIÚSCULAS>_TOKEN, _SECRET e _VERIFY. O preenchimento inicial não copia segredos do ambiente. Quando unidades reutilizam o mesmo ID, configure as três credenciais por unidade no painel para evitar compartilhar o fallback global.

## Implantação e retorno

Faça backup do SQL Server e preserve a APP_KEY. Na pasta backend-laravel, aplique o esquema antes de liberar o novo código e reinicie os workers após a publicação.

```sh
php artisan migrate
php artisan nexo:channels-backfill
```

O comando aceita `--unit=ID`. Repetir insere somente ausências. Confira quantidades por unidade e tipo. Para retornar, pare as gravações, preserve a tabela cifrada, restaure as credenciais do Instagram no ambiente e volte o código e os workers juntos. A reversão da migration remove apenas nexo_channels. As credenciais do Instagram gravadas exclusivamente pelo painel se perdem se a tabela for removida sem backup.
