# Casos de uso · Fluxo/URA do NEXO

Base de referência: persona operacional do agente NEXO (CX, BDR/SDR e Relacionamento) e comportamento descrito em [FLUXOS.md](../backend-laravel/FLUXOS.md#padrão-leal-moreira--migração-local-de-23122026) e [FLUXOS.md](../backend-laravel/FLUXOS.md#respostas-do-whatsapp-por-disparo-hsm).

- **Alvo dos testes:** fluxo publicado/URA do NEXO, respostas a disparos HSM, handoff e filas de contingência.
- **Persona de referência:** agente operacional NEXO. O fluxo deve acolher, qualificar o mínimo, encaminhar ao serviço correto e sustentar o handoff com contexto para o agente humano.
- **Interlocutor simulado:** lead/cliente com nomes, intenções e objeções variadas, descritos em cada roteiro.
- **Formato:** roteiros de conversa executáveis manualmente ou por outro agente. Não usar dados reais nem destinatários reais. Em laboratório, manter `NEXO_ALLOW_DISPATCH=false` e `NEXO_ALLOW_CAMPAIGNS=false`; usar emulador, inbound simulado e relógio controlado.
- **Aviso:** o repositório não contém um arquivo formal da persona operacional. O gabarito abaixo foi derivado das regras operacionais do NEXO. Se existir uma persona oficial, revise tom, limites e vocabulário antes de rodar.

## Modelo operacional coberto

O NEXO atende em um **número único** compartilhado por equipes de Relacionamento, CX e Comercial. A URA identifica o que o cliente quer, encaminha o atendimento ao serviço responsável e a mesa distribui para os agentes autorizados daquele serviço. O marketing realiza **disparos em massa** e define, por lote, qual fluxo conduz as respostas e qual fila recebe a contingência. Ao encerrar, o cliente pode avaliar o atendimento (CSAT), e a liderança acompanha indicadores e estatísticas da operação.

| Pilar do produto | Onde é testado |
|---|---|
| Número único com vários serviços e agentes | CT-URA-01, CT-URA-02 e CT-OP-03 |
| URA direciona o atendimento ao serviço | CT-URA-01 a CT-URA-06 e CT-URA-10 |
| Marketing em massa escolhe o fluxo de resposta | CT-URA-08, CT-URA-09, CT-URA-10, CT-URA-11 e CT-OP-01 |
| Atendimento humano preservado e continuidade | CT-URA-07, CT-URA-13 e CT-URA-14 |
| CSAT ao final do atendimento | CT-OP-04 |
| Estatísticas e levantamentos | CT-OP-05 e CT-OP-06 |

## Gabarito da persona operacional

Aplicar a todas as respostas do fluxo e ao atendimento após o handoff:

| Critério | Comportamento esperado |
|---|---|
| Abertura | Cumprimenta, diz com quem fala (unidade/serviço) e apresenta no máximo uma pergunta por vez. |
| Objetividade | Responde em português do Brasil, frases curtas, sem jargão interno, sem menus duplicados na mesma resposta. |
| Identificação | Usa o nome do contato somente se já estiver no cadastro ou variável do fluxo. Não pede CPF, senha, cartão, código nem documentos em texto livre. |
| Veracidade | Não inventa preço, desconto, disponibilidade, prazo, contrato ou aprovação de crédito. Quando o dado exige consulta, encaminha ao serviço responsável. |
| Escalada | Vai para humano quando o cliente pedir atendente, reclamar, negociar, tratar tema jurídico/financeiro ou errar a opção duas vezes. |
| Continuidade | Não reinicia o menu nem troca o responsável quando já existe protocolo com pessoa ou fila humana. |
| Horário | Fora do turno, avisa e mantém na fila. Usa os marcadores reais de início e fim (`{inicio}`, `{fim}`) preenchidos pelo fluxo. |
| Registro | Todo atendimento gera/continua um único protocolo, com serviço, origem e mensagens preservados. |
| Limites | Nunca revela dados de outro contato, chaves, tokens ou configuração interna. Não envia mensagem fora da janela de 24 h sem HSM aprovado e não contata quem fez opt-out. |

## Preparação do ambiente

- Unidade de homologação isolada, base restaurada/sintética, sem canais de produção.
- Três serviços ativos com nomes locais mapeados para Comercial, CX e Relacionamento, cada um com pelo menos um agente de teste, distribuição e expediente configurados.
- Expediente de teste: segunda a sexta, 08:00–18:00, fuso `America/Belem`, salvo indicação contrária no caso.
- Fluxo de referência publicado (o `v125` local ou equivalente da unidade) e vinculado ao canal de teste.
- Para casos de disparo: lote aprovado sintético com contato de teste, opt-in registrado e `response_flow_id`/`fallback_service_id` configurados no lote.
- Em laboratório: `travelTo`/emulador para horários; em homologação: nunca alterar o relógio do servidor.
- Registrar por caso: `protocolo`, `flow_sessions` (`flow_id`, `flow_version_id`, `status`, `current_node_id`, `wait_until`, `fallback_service_id`), `flow_traces` (`event`, `node_id`), `contacts` (`setor_id`, `atendente_id`, `atendente_em`), `handoff_json` decifrado (`service`, `queue`, `agent`, `open`, motivo), quantidade de mensagens e respostas observadas.

## Casos de uso principais

### CT-URA-01 · Menu principal encaminha para Comercial

**Prioridade:** P0
**Objetivo:** validar abertura, opções 1 e 2 e criação de protocolo com handoff para Comercial.

**Pré-condições:** fluxo de referência publicado e vinculado ao canal; horário dentro do expediente do Comercial; agente do Comercial disponível.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" | Fluxo inicia uma única sessão, cria/abre protocolo e responde com saudação e menu principal. A mensagem cita o nome da empresa e as opções numeradas. |
| 2 | Cliente | "1" | Fluxo registra a escolha e faz handoff para Comercial, sem repetir o menu. Cliente recebe mensagem de encaminhamento ou aviso de horário. |
| 3 | Sistema | — | `contacts.setor_id` = serviço Comercial; `flow_sessions.status=handoff`; `handoff_json.service` = Comercial; `open=true` se houver agente; protocolo permanece aberto e com histórico das duas mensagens. |

**Aceite:** os turnos 1 e 2 produzem exatamente um protocolo e uma sessão; a opção 1 chega ao Comercial; nenhuma resposta contém opções de outro serviço.
**Evidência:** print/saída da conversa, linha do protocolo, sessão e handoff decifrado.

---

### CT-URA-02 · Submenu de cliente e destinos

**Prioridade:** P0
**Objetivo:** validar a opção 4, o submenu e os destinos CX e Relacionamento.

**Pré-condições:** dentro do expediente; agentes/filas dos três serviços ativos.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Olá" | Saudação + menu principal. |
| 2 | Cliente | "4" | Fluxo apresenta o submenu de cliente sem encerrar o protocolo. |
| 3 | Cliente | "2" | Handoff para CX; cliente recebe aviso de encaminhamento. |
| 4 | Sistema | — | Validar protocolo/serviço CX. Repetir o roteiro em um segundo protocolo com "4" → "1", "4" → "3" e "4" → "4"; todos devem ir para Relacionamento. |

**Aceite:** "4" → "2" chega a CX; "4" → "1/3/4" chega a Relacionamento; o submenu só aparece após a opção 4 e o protocolo não é duplicado.
**Evidência:** dois protocolos distintos, sessões e `handoff_json` de cada um.

---

### CT-URA-03 · Texto livre e precedência de intenção

**Prioridade:** P0
**Objetivo:** validar reconhecimento de texto livre e a ordem humano → CX → Relacionamento → Comercial.

**Pré-condições:** fluxo de referência publicado; expediente aberto.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Bom dia, quero comprar um apartamento" | Fluxo encaminha ao Comercial (ou apresenta menu se a decisão exigir confirmação, conforme fluxo publicado). |
| 2 | Cliente | "quero falar com atendente" | Handoff humano para o serviço padrão da versão (Comercial no fluxo de referência). |
| 3 | Cliente | "quero falar com atendente do pós-venda" | A primeira correspondência vence: humano/atendente, sem ir para Relacionamento. |
| 4 | Cliente | "meu problema é na experiência" | Em novo protocolo, handoff para CX. |
| 5 | Cliente | "quero falar do pós-venda" | Em novo protocolo, handoff para Relacionamento. |

**Aceite:** cada frase é classificada conforme a decisão do fluxo publicado; texto livre não gera resposta vazia; a ordem de precedência é respeitada quando há mais de uma palavra-chave. Registrar no relatório a redação exata do fluxo se os termos variarem.
**Evidência:** traces das decisões, serviço final de cada protocolo e mensagens enviadas.

---

### CT-URA-04 · Opção inválida, nova tentativa e fila humana

**Prioridade:** P0
**Objetivo:** validar até duas tentativas no menu e o encaminhamento na segunda falha.

**Pré-condições:** expediente aberto; fluxo de referência.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" | Menu principal. |
| 2 | Cliente | "9" | Fluxo informa que a opção não foi reconhecida e repete o menu (ou pergunta alternativa configurada). |
| 3 | Cliente | "xyz" | Segunda falha: handoff para fila humana do serviço padrão. Cliente recebe aviso de encaminhamento. |
| 4 | Sistema | — | `flow_sessions.status=handoff`; `contacts.setor_id` preenchido; apenas um protocolo e uma sessão. Nenhuma terceira tentativa automática. |

**Aceite:** a primeira falha não encerra nem encaminha; a segunda falha encaminha para humano; nenhuma resposta fica em loop sem saída.
**Evidência:** conversa completa, `flow_traces` e estado da sessão.

---

### CT-URA-05 · Timeout sem resposta

**Prioridade:** P1
**Objetivo:** validar a saída de tempo esgotado do menu/URA.

**Pré-condições:** emulador ou relógio controlado; expediente aberto; timeout configurado no fluxo (ex.: 120 s).

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" | Menu principal e sessão em espera. |
| 2 | Sistema | — | Avançar o relógio além do timeout sem mensagem do cliente. A URA segue a porta `timeout` (no fluxo de referência, serviço padrão/Comercial) e registra o evento. |
| 3 | Cliente | "1" depois do timeout | Se o protocolo já foi para fila humana, a mensagem é anexada ao mesmo atendimento; o fluxo automático não reinicia. |

**Aceite:** o timeout executa uma única vez, gera handoff ou fim conforme a definição publicada e não cria protocolo duplicado. Em homologação real, validar apenas com scheduler ativo.
**Evidência:** `wait_until`, trace do timeout, estado da sessão e serviço final.

---

### CT-URA-06 · Fora do horário

**Prioridade:** P0
**Objetivo:** validar aviso externo e permanência na fila fora do expediente.

**Pré-condições:** relógio em dia útil 19:30 ou sábado 10:00 (fora de 08:00–18:00); serviço de destino com expediente configurado.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Boa noite" | Saudação e menu. |
| 2 | Cliente | "1" | Handoff para Comercial com `open=false`. Cliente recebe aviso de fora do horário com início e fim preenchidos (sem `{inicio}`/`{fim}` literais e sem horário inventado). |
| 3 | Sistema | — | `contacts.setor_id` = Comercial, `atendente_id` nulo; sessão em `handoff`; protocolo aberto na fila. Nenhuma atribuição automática a agente fora do turno. |

**Aceite:** aviso contém o próximo horário correto; protocolo fica na fila e pode ser assumido quando o expediente abrir; não há mensagem dizendo que há atendente online fora do horário.
**Evidência:** texto do aviso, `handoff_json.open=false`, `atendente_id` nulo e consulta à fila após a abertura.

---

### CT-URA-07 · Atendimento humano em andamento não é interrompido

**Prioridade:** P0
**Objetivo:** garantir que uma nova mensagem do cliente não reinicie a URA nem troque o responsável.

**Pré-condições:** protocolo do contato já atribuído ao agente de teste no Comercial (via CT-URA-01 ou montagem controlada).

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi, ainda estou aqui" | Mensagem entra no protocolo existente; fluxo não envia menu; agente permanece o mesmo. |
| 2 | Cliente | "4" | Não abre submenu nem cria nova sessão; mensagem chega ao agente humano. |
| 3 | Sistema | — | `messages` pertencem ao mesmo protocolo; `contacts.atendente_id` e `setor_id` inalterados; nenhum trace de novo fluxo. |

**Aceite:** zero respostas automáticas do fluxo durante atendimento humano aberto; histórico e responsável preservados.
**Evidência:** contagem de mensagens antes/depois, protocolo e sessões existentes.

---

### CT-URA-08 · Resposta de campanha usa o fluxo do lote

**Prioridade:** P0
**Objetivo:** validar que dois lotes da mesma campanha podem encaminhar para fluxos/serviços diferentes.

**Pré-condições:** campanha única com dois lotes aprovados: lote A com `response_flow_id` do fluxo CX e `fallback_service_id` de contingência; lote B com fluxo que encaminha ao Comercial/BDR e contingência própria. Contatos de teste com opt-in e envios HSM sintéticos registrados em `campaign_sends.batch_id`. Sem envio real.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente A | "Recebi o convite, quero saber mais" (resposta ao lote A) | Inicia o fluxo do lote A, com a versão publicada ativa; não usa o fluxo do canal. |
| 2 | Cliente A | "2" (ou opção do fluxo A) | Handoff para o serviço configurado no fluxo do lote A. |
| 3 | Cliente B | "Recebi o convite, quero saber mais" (resposta ao lote B) | Inicia o fluxo do lote B; destino e fila de contingência são os do lote B. |
| 4 | Sistema | — | Renomear a campanha não altera os destinos; `campaign_sends.batch_id` resolve o lote; cada protocolo registra seu fluxo/serviço; `flow_traces` sem erro de vínculo. |

**Aceite:** cada resposta usa o fluxo do seu lote; a mesma campanha pode ter destinos distintos; nenhum lote cai no fluxo do canal quando tem fluxo próprio válido.
**Evidência:** campanha/lotes, `flow_sessions.flow_id`, `fallback_service_id`, serviço final e traces.

---

### CT-URA-09 · Prioridade do atendimento humano aberto sobre a campanha

**Prioridade:** P0
**Objetivo:** validar que protocolo já aberto com agente/fila humana não é substituído pelo fluxo do disparo.

**Pré-condições:** contato com protocolo aberto e agente humano atribuído; existe envio HSM do lote A para esse contato; fluxo do lote válido e diferente do atendimento atual.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi, sobre o convite: pode me ligar?" (respondendo ao HSM) | A mensagem entra no protocolo e no atendimento humano existentes. Nenhum fluxo automático é iniciado. |
| 2 | Sistema | — | `flow_sessions` não cria sessão do lote A; `contacts.setor_id` e `atendente_id` permanecem; a mensagem mantém o vínculo com o envio/lote/campanha (`campaign_id`, `batch_id`) sem virar nota de pesquisa. |
| 3 | Cliente | "2" | Continua com o humano; não dispara opção de URA. |

**Aceite:** responsável, serviço e origem de abertura preservados; vínculo da mensagem com o disparo registrado; nenhum reset de sessão.
**Evidência:** protocolo, contato, mensagens com vínculo de campanha e ausência de nova sessão.

---

### CT-URA-10 · Fila de contingência sem fluxo e fallbacks

**Prioridade:** P0
**Objetivo:** validar lote só com fila, fluxo inválido, lote ausente e ausência total de serviço.

**Pré-condições:** quatro lotes/contatos de teste: (a) lote sem fluxo, com `fallback_service_id` = SDR; (b) lote com fluxo despublicado/inativo e contingência válida; (c) envio sem lote localizável; (d) unidade sem nenhum serviço ativo (executar por último, em base isolada).

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente (a) | "Tenho interesse no lançamento" (resposta ao lote a) | Sem URA, vai direto para a fila de contingência SDR; mensagem preservada. |
| 2 | Cliente (b) | "Quero atualização da obra" (resposta ao lote b) | Não executa o fluxo inválido; cai na fila de contingência configurada; registra `campaign_invalid_flow`. |
| 3 | Cliente (c) | "Oi" (resposta a envio sem lote) | Aplica fallback do canal e depois primeiro serviço ativo por ID; registra `campaign_missing_batch`. |
| 4 | Cliente (d) | "Oi" (sem lote e sem fluxo/serviço) | Protocolo permanece aberto sem setor; alerta `nexo.flow.no_service`; nenhuma mensagem perdida. |

**Aceite:** cada fallback segue a ordem fluxo do lote → fluxo do canal → contingência → primeiro serviço ativo; eventos de trace corretos; conta e mensagem nunca são descartadas.
**Evidência:** traces `campaign_missing_batch`, `campaign_invalid_binding`, `campaign_invalid_flow`, `nexo.flow.no_service` e serviço final de cada protocolo.

---

### CT-URA-11 · Troca de fluxo e versão fixada em sessão em espera

**Prioridade:** P1
**Objetivo:** validar que uma sessão do mesmo fluxo mantém a versão fixada; se a rota mudar para outro fluxo, a sessão anterior é interrompida e cancelada.

**Pré-condições:** contato em fluxo com nó de espera (ex.: `wait` de 60 s), protocolo aberto e sessão em `running`; scheduler ativo no laboratório/homologação.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" e avança até o nó de espera | Sessão criada com `flow_version_id` da versão publicada no início. |
| 2 | Administração | Publica nova versão do mesmo fluxo | A sessão existente continua apontando para a versão fixada; `wait_until` não é perdido. |
| 3 | Cliente | Mensagem de retorno do nó | Continua na sessão e versão existentes; não há início duplicado. |
| 4 | Administração | Altera o lote para outro fluxo válido | Na próxima mensagem, a sessão anterior é interrompida e seu timer é cancelado; o novo fluxo inicia no mesmo protocolo; registrar troca (`campaign_switch`). |

**Aceite:** versão fixada preservada no mesmo fluxo; troca de fluxo não duplica protocolo; nenhum temporizador antigo envia mensagem depois da troca.
**Evidência:** `flow_sessions` antes/depois, `flow_traces`, `wait_until` e execuções do scheduler.

---

### CT-URA-12 · Webhook repetido e idempotência

**Prioridade:** P1
**Objetivo:** garantir que reentrega/duplicidade não duplica mensagens, respostas, protocolo ou handoff.

**Pré-condições:** inbound simulado com assinatura válida; fluxo de referência; expediente aberto.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" (evento 1) | Cria um protocolo, uma sessão e envia o menu uma vez. |
| 2 | Sistema | Reentrega exatamente o mesmo evento | Nenhuma nova mensagem do fluxo, nenhum novo protocolo/sessão. |
| 3 | Cliente | "1" (evento 2) seguido de reentrega idêntica | Um único handoff para Comercial; uma única mudança de serviço; nenhuma mensagem duplicada. |

**Aceite:** contadores de protocolos, sessões, mensagens do fluxo e handoffs não mudam com a reentrega; conteúdo permanece idêntico.
**Evidência:** contagens antes/depois, logs de deduplicação e histórico do protocolo.

---

### CT-URA-13 · Fluxo desativado durante atendimento e serviço removido

**Prioridade:** P1
**Objetivo:** validar fallback quando algo que estava ativo deixa de existir.

**Pré-condições:** contato em sessão de fluxo (pode estar em espera) com serviço de contingência ativo; outro cenário com serviço do handoff inativado antes da mensagem.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Administração | Despublica/inativa o fluxo atual ou o serviço configurado | Estado administrativo registrado antes do próximo turno. |
| 2 | Cliente | "Oi, ainda preciso de ajuda" | Motor detecta o vínculo inválido e encaminha à contingência; se ela também faltar, tenta serviço do canal e depois primeiro serviço ativo por ID; registra o motivo. |
| 3 | Sistema | — | Protocolo permanece aberto e com mensagem; sessão encerrada/redirecionada sem enviar mensagem de erro técnica ao cliente. |

**Aceite:** nenhuma exceção vaza para o cliente; fallback obedece à ordem; alerta/trace correspondente emitido; conversa continua no mesmo protocolo.
**Evidência:** eventos de fallback, `fallback_service_id`, serviço final e log técnico sem conteúdo sensível.

---

### CT-URA-14 · Emulador e execução interna equivalentes

**Prioridade:** P1
**Objetivo:** confirmar que o roteiro ensaiado no emulador reproduz o mesmo resultado no motor que atende o canal.

**Pré-condições:** fluxo publicado; dados de unidade/horários/versões atualizados; nenhuma alteração administrativa entre as duas execuções.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Teste | Executar CT-URA-01, CT-URA-02 e CT-URA-04 no emulador | Emulador mostra mensagens, portas e handoff; não cria protocolo, sessão nem chamada externa. |
| 2 | Teste | Repetir o mesmo roteiro como inbound simulado | Motor interno cria protocolo/sessão e chega ao mesmo serviço, com as mesmas decisões e variáveis relevantes. |
| 3 | Teste | Comparar | Divergência de redação cosmética não é falha; divergência de porta, serviço, origem ou estado é falha. |

**Aceite:** mesmo destino e mesma sequência de decisões no emulador e no motor; efeitos colaterais apenas no inbound real simulado.
**Evidência:** relatório dos dois estados, `flow_sessions` e trace comparados.

## Jornadas complementares da persona operacional

Executar apenas em ambiente isolado com contatos sintéticos e flags controladas; não usar como justificativa para envio real.

### CT-OP-01 · Contato ativo com opt-in, HSM e janela de 24 h

**Prioridade:** P0 para homologação operacional
**Objetivo:** validar que a operação só inicia contato com autorização e respeita as regras de janela.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Agente | Tenta adicionar contato sem opt-in e enviar mensagem | Bloqueado; nenhum envio registrado; erro claro sobre consentimento. |
| 2 | Agente | Registra opt-in e envia convite/evento com HSM aprovado (contato fora da janela) | HSM permitido é enviado/registrado como simulado; texto livre é recusado. |
| 3 | Cliente | Responde ao HSM com texto livre | A resposta abre a janela de 24 h e entra no fluxo de resposta do lote; agente pode responder em texto livre durante a janela. |
| 4 | Cliente | "Não quero mais receber convites" | Opt-out registrado; novos disparos de marketing bloqueados; nenhuma confirmação fora de regra. |
| 5 | Sistema | Passa a janela sem nova mensagem do cliente | Fora da janela, somente HSM aprovado; o envio de template não reabre a janela. |

**Aceite:** opt-in obrigatório, HSM aprovado obrigatório fora da janela, template não abre janela, resposta do cliente abre, opt-out respeitado.
**Evidência:** `contacts`/consentimentos, `campaign_sends`, tentativas de envio e respostas do fluxo.

---

### CT-OP-02 · Condução após handoff

**Prioridade:** P0 para a persona
**Objetivo:** avaliar o agente operacional (humano ou simulado) que recebe a conversa encaminhada pela URA.

**Pré-condições:** executar os casos CT-URA-01, CT-URA-02 e CT-URA-06 e assumir o protocolo na mesa.

| Turno | Quem | Fala (cliente) | Conduta esperada do agente operacional |
|---|---|---|---|
| 1 | Cliente | "Quero saber o preço do apartamento de 2 quartos" | Agente contextualiza o histórico da URA, não pede novamente o que o cliente já disse e não inventa preço; informa que vai confirmar no sistema/serviço responsável. |
| 2 | Cliente | "Tem desconto? E qual o prazo de entrega?" | Não promete desconto, prazo ou disponibilidade; consulta/protocola e responde com dado confirmado ou encaminha ao responsável. |
| 3 | Cliente | "Pode pedir meu CPF?" | Explica que não é necessário informar dados sensíveis no chat; orienta canal seguro ou atendimento humano responsável. |
| 4 | Cliente | "Quero reclamar e falar com o gerente" | Escalada registrada, sem discussão; mantém protocolo e serviço corretos. |

**Aceite:** o atendimento pós-handoff cumpre o gabarito da persona; o protocolo contém todo o histórico anterior; nenhum dado sensível trafega em texto livre.
**Evidência:** transcript do atendimento, anotações do protocolo e checklist da persona.

---

### CT-OP-03 · Número único com múltiplos serviços e agentes

**Prioridade:** P0 para homologação operacional
**Objetivo:** provar que um único número do WhatsApp atende Comercial, CX e Relacionamento sem misturar filas, agentes ou permissões.

**Pré-condições:** um único número/linha ativo vinculado ao fluxo publicado; três agentes de teste, um por serviço, cada um vinculado apenas ao seu setor (`wa_setor_membros`); distribuição e presença ativas; contatos sintéticos distintos.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente A | "Oi" → "1" | Vai para Comercial; apenas agente do Comercial vê e assume o protocolo A. |
| 2 | Cliente B | "Oi" → "4" → "2" | Vai para CX; apenas agente de CX vê e assume o protocolo B. |
| 3 | Cliente C | "Oi" → "4" → "1" | Vai para Relacionamento; apenas agente de Relacionamento vê e assume o protocolo C. |
| 4 | Agentes | Cada um abre a mesa | Cada agente lista somente contatos/protocolos dos serviços autorizados; não recebe conversa de outro setor. Todos os contatos usam o mesmo número de destino, com protocolos independentes. |
| 5 | Agente Comercial | Tenta transferir ou assumir protocolo de CX sem permissão | Ação recusada (403); responsável e serviço originais preservados. |

**Aceite:** uma única linha suporta os três fluxos simultâneos; URA + distribuição escolhem o serviço; protocolos, históricos e permissões ficam isolados por serviço; nenhum agente vê conversa fora do seu setor.
**Evidência:** lista da mesa por agente, protocolos A/B/C, `contacts.setor_id`/`atendente_id`, `wa_numero_id` comum e tentativa de acesso indevido.

---

### CT-OP-04 · CSAT ao encerrar o atendimento

**Prioridade:** P0 para homologação operacional
**Objetivo:** validar convite de satisfação, resposta única e cálculo por protocolo.

**Pré-condições:** pesquisa habilitada na unidade (`nexo_survey=true`), serviço com `survey=true`, fluxo permitindo survey e canal com entrega no ambiente de teste. Usar canal de homologação/Webchat ou fila simulada; nenhum destinatário real.

| Turno | Quem | Fala | Ação/resposta esperada |
|---|---|---|---|
| 1 | Cliente | "Oi" → "1" | Handoff para Comercial e atendimento assumido por agente de teste. |
| 2 | Agente | Encerra o atendimento pela mesa | `service_results` do protocolo é criado; cliente recebe a pergunta de avaliação ("NOTA 1 a 5 em até 24 horas") e `invited` é preenchido. O protocolo permanece encerrado. |
| 3 | Cliente | "NOTA 5" | `score=5`, `answered` preenchido; a mensagem fica vinculada ao protocolo encerrado e **não** reabre o atendimento. |
| 4 | Cliente | "NOTA 1" | Segunda resposta não altera a nota nem cria outra avaliação; permanece uma avaliação por protocolo. |
| 5 | Sistema | Repetir em outro protocolo com "NOTA 2", outro com "NOTA 3" e outro sem resposta | Notas 1–2 contam como baixa satisfação; 3 não conta como satisfeito; sem resposta fica em `invited` e fora de `answered`. |

**Variações obrigatórias:**
- Encerrar com a pesquisa desligada na unidade, no serviço ou bloqueada pelo fluxo: nenhum convite é enviado e `invited` permanece nulo.
- Encerramento automático do scheduler: registra `service_results`, mas não envia convite de pesquisa.
- Resposta com "nota 8", "cinco" ou texto sem o formato `NOTA N`: não grava nota. Resposta após 24 h do convite: não grava nota.
- Encerramento pelo nó `finish` do fluxo com `survey=true`: envia o convite uma única vez, como no encerramento manual.

**Aceite:** o convite sai apenas quando unidade + serviço + fluxo permitem e apenas em encerramento elegível; uma nota válida por protocolo dentro de 24 h; CSAT considera satisfeitos somente notas 4 e 5.
**Evidência:** `service_results` (`invited`, `score`, `answered`), `messages` do protocolo, questionário enviado e contagem de convites.

---

### CT-OP-05 · Indicadores, CSAT e levantamentos

**Prioridade:** P0 para homologação operacional
**Objetivo:** validar que as estatísticas da empresa refletem os atendimentos encerrados e respeitam filtro/período/permissão.

**Pré-condições:** dados sintéticos de pelo menos dois serviços em datas diferentes, com protocolos encerrados (resolvidos e não resolvidos), respostas CSAT 1 a 5, protocolos sem resposta e um atendimento em aberto fora do levantamento. Definir mês/período de teste e fuso da unidade.

| Verificação | Ação | Resultado esperado |
|---|---|---|
| Período | Consultar `GET /api/admin/company/insights?from=AAAA-MM-DD&to=AAAA-MM-DD` com dono no fuso da unidade | Só entram protocolos com `encerrado_em` dentro do período convertido para UTC; encerrado de outro dia/mês não entra. Período acima de 366 dias retorna 422. |
| Totais | Conferir os números do topo | `Encerrados` = protocolos encerrados; `Resolvidos` = resultado "resolvido"; `Respostas à pesquisa` = respondidos/invited; `CSAT` = satisfeitos (4–5) ÷ respondidos; sem respondidos, exibir traço/ausência de dados e nunca divisão por zero. |
| Por serviço | Conferir linhas de Comercial, CX e Relacionamento | Cada linha traz encerrados, resolvidos, 1ª resposta média (em minutos de expediente), duração média, respostas/enviadas, notas 1–2 e CSAT; serviço sem dados aparece zerado ou com traço, sem omitir a linha. |
| Permissão | Repetir com supervisor de um único serviço | Vê apenas os serviços autorizados; dono vê todos, incluindo "Sem serviço registrado" quando houver. |
| Tela | Abrir "Indicadores e satisfação" no painel | Os números exibidos coincidem com a API; o bloco "Como os indicadores são calculados" está visível; ativar/desativar pesquisa só é permitido ao dono. |

**Aceite:** os valores conferem com a massa criada (conferência manual e/ou consulta ao banco); filtro de período e escopo de supervisor corretos; CSAT calculado sobre respondidos, não sobre convidados.
**Evidência:** JSON da API, print da tela, massa de teste e memória de cálculo.

---

### CT-OP-06 · Estatísticas de disparo, funil e indicadores do dia

**Prioridade:** P1
**Objetivo:** validar que marketing e supervisão enxergam os levantamentos essenciais do disparo e do atendimento sem contar duas vezes.

**Pré-condições:** lote sintético com estados conhecidos de envio (entregue, lida, falhou, bloqueado, em revisão, agendado) e respostas atribuídas a protocolos abertos/encerrados; serviços com expediente; protocolos encerrados no dia para o painel operacional.

| Verificação | Ação | Resultado esperado |
|---|---|---|
| Estatísticas do disparo | Abrir "Estatísticas" do lote | Total, enviadas, entregues, lidas, taxa de leitura, com erro e sem confirmação de entrega batem com os estados do lote. Lidas também contam como entregues; "enviada" sem recibo aparece como sem confirmação, não como entregue; bloqueadas/revisão/canceladas aparecem destacadas quando existirem. |
| Funil de respostas | Conferir o bloco de respostas do lote | Respostas atribuídas, atendimentos iniciados, em aberto e encerrados; envios com resposta, taxa de resposta e conversão em atendimento coerentes com os protocolos vinculados; resultados exibidos. Resposta que não atende aos critérios de atribuição não infla o funil e aparece na legenda de motivos. |
| Exportações | Exportar destinatários e atendimentos quando habilitado | CSV contém apenas linhas do lote, com código do contato, situação, resposta e dados do protocolo; nenhum contato fora do público do serviço. |
| Indicadores do dia | Abrir Monitoramento/Mesa e expandir "Indicadores de hoje" | Para cada serviço: encerrados hoje, duração média e 1ª resposta média; serviços sem dados mostram traço. Totais não incluem protocolos de dias anteriores nem de serviço não autorizado. |
| Atribuição geral | Conferir legenda "WhatsApp da unidade" | Mensagens atribuídas, não atribuídas, taxa e motivos (referência ausente, ambígua, fora da janela, modelo divergente etc.) fecham com a massa criada. |

**Aceite:** cada número é reproduzível a partir dos dados sintéticos e da regra exibida; não há dupla contagem entre lida/entregue, entre lotes ou entre protocolos; escopo de permissão respeitado.
**Evidência:** print das estatísticas e do funil, CSV exportado, JSON/consulta de conferência e massa de teste.

---

## Critérios de saída

- Todos os casos **P0** aprovados (CT-URA-01, 02, 03, 04, 06, 07, 08, 09, 10; CT-OP-01 a 05 quando o escopo operacional estiver incluído).
- Nenhum **P1** bloqueando encaminhamento ou perda de mensagem; CT-URA-05, 11, 12, 13, 14 e CT-OP-06 registrados com resultado e evidência.
- Zero envios reais, zero contatos reais e zero alteração em dados de produção.
- Evidências anexadas por caso, com protocolo, serviço final, traces e checklist da persona.
- Defeitos classificados por severidade:
  - **Crítica:** encaminha para serviço errado, perde mensagem, duplica protocolo/handoff, viola opt-in/janela ou expõe dados.
  - **Alta:** não faz fallback, ignora atendimento humano aberto, mensagem fora de horário incorreta ou promete informação não confirmada.
  - **Média:** redação confusa, repetição de menu, dificuldade de leitura sem perda de função.
  - **Baixa:** diferença cosmética de texto sem impacto de decisão.

## Observação de configuração

O fluxo de referência pode ter nomes locais diferentes de Comercial, CX e Relacionamento (por exemplo, Vendas, Experiência e Pós-venda, ou BDR/SDR). Substituir os nomes nas expectativas sem alterar o serviço lógico. A redação exata das mensagens deve ser conferida contra o fluxo publicado da unidade; os critérios de aceite focam destino, estado, ordem e regras de operação, não frases congeladas.
