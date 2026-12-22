# Operação de canais do NEXO

## Implantação

Aplique a migration 2026_12_19_000010_channel_operations e publique o front compilado. Reinicie os workers persistentes e o Horizon para carregar o código. O rollback remove diagnósticos e auditoria. Preserve uma cópia antes de reverter. O canal arquivado fica desativado também nas estruturas anteriores.

## Rotina no painel

Em Canais de atendimento, selecione a unidade e o canal. Ativo indica disponibilidade administrativa. Configurado significa que os campos necessários estão preenchidos. O diagnóstico é o resultado do último teste sob demanda. Veja a data antes de confiar nele. Alterar as credenciais invalida o teste anterior. O histórico do último erro permanece depois de um teste bem-sucedido.

- WhatsApp consulta o identificador da linha na Graph API. Para renovar a autorização, abra Meta Business, conclua o Embedded Signup e depois selecione Reconectar e Aplicar autorização à linha. Exige a mesma WABA e o mesmo phone_number_id no inventário. A linha mantém sua identidade. Se a conta foi cadastrada manualmente, substitua o token no formulário. O retorno expires_in é usado quando fornecido.
- Instagram consulta a identidade do perfil via /me e compara user_id com a referência. A integração atual usa token manual. Obtenha o novo token do aplicativo e salve no canal. Preencha também o segredo e o token de verificação se mudaram. Os campos vazios mantêm as credenciais armazenadas. Para tokens manuais informe o vencimento conhecido em hora local. Sem data informada ou retornada, a expiração fica desconhecida.
- Webchat valida a configuração HTTPS local. Confirme o funcionamento enviando uma mensagem pelo site publicado. O teste de origem não prova que o widget está instalado.
- Diagnóstico válido confirma identidade, sem garantir permissões de envio ou entrega. Erros de conexão, permissão e limite de API aparecem separadamente. Expiração conhecida, revogação ou conta divergente bloqueiam envio. Credenciais de saída vencidas não desligam o recebimento assinado. Para interromper os dois sentidos, desative o canal.
- Remover exige confirmação. A restauração volta ao estado inativo. Confira os dados e teste antes de ativar. O histórico não é apagado. Uma chamada já aceita pelo provedor não pode ser cancelada por essa operação.

## Administração e auditoria

GET /api/admin/company lista channels. POST /api/admin/company/business requer sessão de administrador e campos unit, type, id e action. Ações health, activate, disable, archive (confirm booleano verdadeiro), restore, reconnect (WhatsApp) e audit. O painel consulta as últimas 30 ações por canal. O registro guarda unidade, canal, identificador do administrador, horário UTC e operação. Nomes dos campos alterados não incluem seus valores. A configuração manual continua em business com action line e em /api/admin/company/connectors. expiresAt usa UTC em ISO 8601 com segundos e Z.

## Webhooks e segurança

- WhatsApp usa /api/whatsapp/webhook?u=UNIDADE. Instagram usa /nexo/instagram/CANAL?u=UNIDADE. GET exige hub.mode subscribe e hub.verify_token compatível e devolve hub.challenge em texto. POST exige X-Hub-Signature-256 calculado com o segredo do app sobre o corpo original. O WhatsApp identifica linha e WABA. O Instagram valida a referência do perfil e o destinatário. Não altere os bytes no proxy.
- Webchat usa /nexo/chat/CANAL?u=UNIDADE com POST e OPTIONS. Origin deve coincidir com a origem configurada. A sessão do visitante continua obrigatória. Origin não substitui a autenticação da mesa.
- Não registre query strings de verificação, cabeçalhos de autorização, corpos ou respostas brutas do provedor em proxies, APM e logs externos. Use APP_DEBUG=false. Uma requisição não identificável não é creditada a um canal arbitrário.
- No envio, o NEXO reconfere o catálogo e preserva o controle de tentativa única. SafePost repete apenas com estatísticas cURL de DNS ou conexão (6 ou 7), sem resposta e zero bytes de requisição. Até duas novas tentativas, com espera de 150 e 300 ms mais variação aleatória. Sem essas evidências, inclusive timeout, 429 e 5xx, não há repetição automática do POST. Verifique o recibo antes de repetir manualmente.
