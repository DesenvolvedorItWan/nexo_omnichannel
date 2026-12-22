# NEXO | Auditoria do Passo 1

Referências relativas a backend-laravel, com linhas da cópia local antes da intervenção, incluindo trabalho ainda não versionado. Controllers ficam em app/Http/Controllers, jobs em app/Jobs e adapters em app/Services/Channels.

## 1. Catálogo parcialmente adotado

SendCampaign.php:64,107 e SendUtility.php:47,66 consultavam linhas de Nexo.php:62-64 (app/Services), assim como app/Services/Marketing.php:41-42. Uma linha exclusiva do catálogo podia receber e responder via ChannelOrigin.php:19-36, mas faltar na seleção e no disparo. Os jobs já delegavam o envio. MetaGraph estava nos adapters WhatsAppAdapter.php:52 e InstagramAdapter.php:52. ChannelController.php:43 trata leadgen.

DeskController.php:69-71,139,226 ainda consultava dados antigos. app/Services/Inbox.php:44,54,72-75 já recebia o canal e usava nx_social para associar contato e sessão. Mantivemos essa associação. A mesa, seleção de linhas, campanhas e utilitários agora priorizam ChannelCatalog, com leitura compatível de wa_numeros e itwan_connectors.

## 2. Vínculo já existente

database/migrations/2026_12_19_000007_channel_messages.php:11-21 já inclui channel_id no protocolo e na mensagem. Outbound.php:72-106 e SendReply.php:15-27 conferem a origem na aplicação. Registros antigos podem ter vínculo nulo. Não há garantia de imutabilidade contra escrita SQL direta. Não duplicamos a migration.

## 3. Mídia parcial

WhatsAppAdapter.php:34-36 guardava referência, InstagramAdapter.php:37 usava marcador e WebchatAdapter.php:39 passava data URI ao histórico. Channel.php:58-66 não diferenciava suficientemente a entrada. Agora os canais Meta preservam metadados de tipo e informam limitações de entrada. Download de binários Meta segue pendente. Imagens novas do Webchat usam armazenamento criptografado e link assinado. O histórico antigo foi preservado.

## 4. Saúde e gestão

MetaAdapter.php:9-13 conferia presença de campos. ChannelCatalog.php:130-134 atualizava somente linhas existentes. As datas de database/migrations/2026_12_18_000006_nexo_channels.php:22-25 não eram expostas em Channel.php:58-66 e ../src/components/MetaBusiness.tsx:155. Agora o registro cria a entrada ausente com configuração criptografada. O painel mostra datas e permite conferir o identificador da conta na Meta. Isso não comprova permissão de envio. No Webchat a verificação é local.

MetaBusinessController.php:231-250,304-320 já permitia atualizar credenciais e ativação. Mantivemos a desativação reversível. Não implementamos exclusão física nem reconexão OAuth automática.

## 5. Cobertura parcial

tests/Feature/MessageFlowTest.php:56,86-114,120,141,165 já cobria inatividade, duplicidade, assinatura, falha e imagem Webchat. tests/Feature/ChannelsTest.php:102,140 cobria legado e consulta. tests/Feature/MarketingTest.php:56-57 dependia de linha antiga. Reforçamos os cenários sem cadastro legado, campanhas, anexos, saúde, registro e CORS.

## 6. Webchat

resources/js/webchat.js:8-11,32,40-46,69,79 e WebchatAdapter.php:60-80 mostram sessão por aba, consulta a cada quatro segundos e páginas de 20 por cursor. Aceitável para o MVP enquanto a carga permitir e não houver exigência de continuidade entre abas. Corrigimos cabeçalhos em erros após validação da origem. Origens recusadas continuam sem autorização CORS.

## Verificação

Antes, 20 testes e 232 asserções. Depois, 22 testes e 257 asserções. PHPUnit em PHP 8.4 com SQL Server de testes e Meta simulada. Typecheck, build, Composer strict e Pint executados antes e depois. Vite manteve o aviso de resolução de /itwan-glass.webp em execução. Sem homologação externa.
