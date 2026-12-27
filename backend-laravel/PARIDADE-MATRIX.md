# Passo 25 — Matriz de paridade funcional Matrix × NEXO

23/12/2026. Referência Matrix limitada às telas e aos relatos fornecidos. Total exige o mesmo cenário aceito nos dois produtos, parcial indica cobertura sem equivalência demonstrada ou incompleta e ausente indica lacuna no recorte avaliado. Nenhuma linha possui aceite bilateral. Responsáveis são papéis propostos. A única execução desta rodada foi MatrixImportTest com destino em memória. As demais referências indicam testes ou código para homologar.

| Funcionalidade | Matrix | NEXO | Paridade | Evidência/teste | Pendência | Responsável |
|---|---|---|---|---|---|---|
| Login e segregação | Agente, supervisor e ADM | Sessão e unidade | Parcial | NexoNativeTest | Comparar permissões das contas locais | Segurança |
| Contas e empresas | Conta por empresa | Empresa e unidade | Parcial | Nexo.php, NexoNativeTest | Homologar MMI e Leal com equivalentes fictícios | Administração |
| Agentes, perfis e pausas | Perfil, turno, balanceamento | Presença e capacidade | Parcial | PresenceTest | Validar retomada e supervisor restrito | Supervisão |
| Serviços e filas | Prioridade, carteira e horário | Distribuição e serviços | Parcial | Distribution.php, TeamController.php | Comparar concorrência e transbordo | Operações |
| Calendário e SLA | Grupo e turno | ServiceClock | Parcial | CalendarTest | Confirmar herança, feriados e suspensão | Supervisão |
| WhatsApp oficial | Linha e destino | Cloud API | Parcial | MessageFlowTest | Linha isolada, status e expiração | Integrações |
| Instagram | Canal solicitado | Adaptador e mensagens | Parcial | ChannelsTest | Escopos e anexos em conta de teste | Integrações |
| Webchat | Destino web | Widget, sessão e Reverb | Parcial | WebchatAdapter.php, Realtime.php | Origem autorizada, queda e reconexão | Infraestrutura |
| Outros canais | Ícones adicionais no painel | Fora dos três canais atuais | Ausente | Channel.php | Confirmar exclusão com negócio | Produto |
| Mesa e monitoramento | Acompanhar, transferir, encerrar | Mesa e supervisão | Parcial | DeskController.php, presence.spec.mjs | Roteiro agente e supervisor em paralelo | Atendimento |
| Contatos e classificação | Contatos e categorias | Códigos e etiquetas | Parcial | BusinessCodeTest, desktop.spec.mjs | Unificação, LGPD e categorias legadas | Dados |
| Histórico e protocolo | Conversas e resultados | Protocolos encerrados importáveis | Parcial | MatrixImportTest, MessageFlowTest | Conferir remetente e linha histórica por canal | QA |
| Mídias | Anexos de atendimento | Importador PDF, PNG e JPEG | Parcial | MatrixImportTest, Media.php | Áudio, vídeo, varredura real e arquivo íntegro | Segurança |
| Fluxos e URA | Editor visual e timeout | Editor, runtime e versões | Parcial | FlowEngineTest, flows.spec.mjs | Recriar e comparar ramos e handoff | Automação |
| Simulador e integrações de fluxo | Semântica a confirmar | Emulador e mocks | Parcial | FlowIntegrationTest | Conferir respostas e falhas | Automação |
| Importação do grafo Matrix | Exportação JSON relatada | Formato próprio NEXO | Ausente | MatrixPlan.php | Reconstruir e revisar o fluxo antes do corte | Automação |
| Dialogflow e fallback | Bot e encaminhamento | Integração opcional | Parcial | Dialogflow.php | Comparar intenções e fora de horário | Atendimento |
| Meta e HSM | Modelos vinculados a número | Rascunho, sincronização e mídia | Parcial | TemplateMediaTest, hsm.spec.mjs | Revisar WABA e aprovações sem envio | Marketing |
| Campanhas e agendamento | Repetição e conversa aberta | Planejamento, fila e reconciliação | Parcial | MarketingTest, CampaignDispatchTest | Comparar políticas, fuso e cancelamento | Marketing |
| Público e consentimento | Origem e opt-out a confirmar | Importação e bloqueio | Parcial | AudienceTest | Conciliar supressões e base de consentimento | Privacidade |
| Histórico de disparos no importador | Inventário a obter | Apenas cadastro da campanha | Ausente | MatrixPlan.php | Mapear lotes, comprovantes, atribuição e custo | Dados |
| Conversas abertas no corte | Filas em andamento | Importador exige encerramento | Ausente | MatrixPlan.php | Plano de drenagem ou transferência assistida | Operações |
| CV CRM e Sienge | Integrações solicitadas | Conectores inativos no ensaio | Parcial | SourcesController.php, MatrixImportTest | Contratos e vinculação por serviço | Integrações |
| Imobiliário e eventos | Necessidade comercial relatada | Projetos e campanhas | Parcial | MarketingTest | Demonstrar convites e confirmações | Comercial |
| CSAT, indicadores e exportação | Pesquisa e relatórios | Consultas e resultados | Parcial | InsightsController.php, DeskController.php | Comparar denominadores e CSV por perfil | BI |
| Segurança, auditoria e continuidade | Evidência Matrix pendente | Limites, scanner e rollback lógico | Parcial | NexoNativeTest, MatrixImportTest | Restore, retenção, permissões e carga SQL | Infraestrutura |

Para mudar uma linha para total, anexar caso, data, versão, entradas sintéticas, resultado dos dois lados, desvio, responsável e aceite. Ausências só podem sair do escopo com decisão registrada. Ver [procedimento](MATRIX-MIGRACAO.md).
