# Atribuição de campanhas HSM

## Dados e implantação

Aplicar 2026_12_19_000009_campaign_origin antes de ativar o código e reiniciar os workers de campanhas e respostas. Configurar NEXO_ATTRIBUTION_HOURS com inteiro de 1 a 720. O padrão escolhido é 72 horas. Alterações só afetam novos envios. A janela de atribuição é independente da permissão de envio de mensagens. Os dois interruptores NEXO_ALLOW_CAMPAIGNS e NEXO_ALLOW_DISPATCH precisam estar ativos para disparar. Desativá-los não impede receber ou medir respostas.

A chave (scope_id, origin_send_id) em messages e atendimento_protocolos referencia logicamente campaign_sends. Cada registro fixa campanha, lote, modelo, início e limite em segundos UTC, além do hash de unidade, tipo, linha, WABA, phone_number_id e telefone. A tentativa template em send_attempts fornece o ID externo do HSM e o estado. O ID externo da mensagem recebida permanece em messages.external_message_id. A origem e a mensagem são gravadas na mesma transação de entrada, após o controle de duplicidade. O campo legado marketing_receipts.reply conserva somente a primeira resposta e não alimenta o novo funil.

A migração não infere origens retroativas. Registros anteriores permanecem na operação e nos totais legados. O rollback remove os novos vínculos e a tabela de origem. Faça backup se precisar preservar as atribuições antes de reverter.

## Regra conservadora

- Só vale uma referência explícita em context.id de mensagem WhatsApp reconhecida com assinatura validada. Conferir vínculo, identificador externo exato e único na linha, tentativa enviada, entregue ou lida e template quando context.template_name existir.
- O timestamp da Meta deve estar a partir do início da tentativa e antes do fim da janela. Atrasos de transporte não invalidam o horário do evento. Horário ausente, inválido ou mais de 60 segundos no futuro impede atribuição.
- Vários disparos sem referência são ambíguos. Mesmo um único disparo sem referência não prova causalidade. Não usamos último clique, palavras da mensagem ou telefone isoladamente. Uma resposta citando inequivocamente um envio pode ser atribuída mesmo com outros próximos.
- Anúncios, conflitos, referência desconhecida, horário inválido, evento não suportado ou fora da janela ficam separados por motivo. Se a resposta chegar antes da confirmação do ID da Meta, fica sem atribuição. Não há reconciliação retroativa automática.
- Somente a primeira mensagem de um novo protocolo define sua origem. Uma resposta direta durante um protocolo em andamento pertence ao envio citado, sem mudar a abertura. Saídas humanas e do bot herdam o vínculo do protocolo e não contam como respostas. Mensagens seguintes do cliente sem evidência não recebem crédito automático. Notas internas e avaliações tratadas fora do fluxo de conversa não entram no funil.

## Consultas e métricas

GET /api/admin/company/campaigns mantém a autorização por serviço. Cada lote inclui funnel. Com export=ID_DO_LOTE e exportLog habilitado, o CSV detalha as respostas diretas, envio, IDs externos, janela, protocolo e desfecho quando a origem coincide. Não some linhas do CSV para contar protocolos únicos. O resumo attribution da unidade, exclusivo do administrador, não depende dos filtros de lote ou serviço. As rotas de mensagens e protocolos da mesa mostram a origem conforme a permissão de leitura existente.

- Enviadas somam sent, delivered e read. Entregues incluem read. Tentativas bloqueadas, falhas e pendentes não contam como enviadas.
- Respostas contam mensagens diretas distintas. Taxa de resposta divide envios distintos respondidos por enviados. Conversão divide envios distintos que iniciaram protocolos por enviados. Conversão aqui significa abertura de atendimento, sem presumir venda.
- Abertos no período de rastreamento incluem os já encerrados. Em aberto é o saldo atual. Os resultados agrupam classificações de encerramento.
- Taxa de atribuição da unidade divide mensagens diretas por todas as entradas WhatsApp avaliadas. Sem denominador a taxa fica indefinida. Uma mensagem não atribuída não é distribuída pelos lotes. As estatísticas são acumuladas desde a implantação.
