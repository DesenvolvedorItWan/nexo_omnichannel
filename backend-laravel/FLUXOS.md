# Fluxos de atendimento do NEXO

## Contrato e configuração

O núcleo roda em PHP no Laravel. O registro de componentes em `App\Services\Flows\Graph` define tipos, prefixos, portas, rótulos, regras e valores iniciais. Somente o registro do servidor pode escolher um método do Runner. Não há execução de código informado no grafo. O contrato é próprio do NEXO. As decisões de operação abaixo são hipóteses locais a homologar com a equipe.

A API exige sessão administrativa da unidade selecionada. O cabeçalho `x-nexo-unidade` seleciona uma unidade autorizada. Todos os caminhos da tabela são relativos a `/api/admin/flows`.

| Método | Caminho | Uso |
| --- | --- | --- |
| GET | / | Lista fluxos, registro de componentes e nomes das globais |
| POST | / | Cria rascunho com name, description opcional e definition opcional |
| PUT | /{id} | Salva novo rascunho sem alterar a publicação vigente |
| GET | /{id}/versions | Versões paginadas com definição, estado e checksum |
| POST | /{id}/publish | Valida e publica a última definição ou a fornecida |
| POST | /{id}/activate ou /{id}/deactivate | Altera a disponibilidade para novos protocolos |
| POST | /{id}/duplicate ou /{id}/archive | Copia para rascunho ou arquiva preservando versões e sessões |
| POST | /validate ou /simulate | Valida definition. Simulação aceita variables e inputs, sem gravação de mensagens e sem chamar provedores |
| PUT | /globals | Salva name, type, value e active. Tipos text, flow e agent. Referências precisam pertencer à unidade |

A primeira publicação ativa o fluxo. Republicar após desativar mantém o fluxo inativo. Em Canais, escolha **Tipo de destino → Flow** e selecione a publicação. WhatsApp, Instagram e Webchat aceitam `flow_id`. Uma referência vazia remove o vínculo. Preservar o campo omitido evita perder o destino em outras operações de configuração. O vínculo explícito habilita a execução do novo motor. O seletor Flow exige uma publicação ativa. Canais antigos podem manter o destino anterior.

### Exemplo mínimo para criar um rascunho

```json
{
  "name": "Boas-vindas",
  "definition": {
    "nodes": [
      {"id":"@inicio","type":"start","position":{"x":0,"y":0},"config":{}},
      {"id":"@boas","type":"message","position":{"x":250,"y":0},"config":{"text":"Olá, {#primeiro_nome}! Seu protocolo é {#protocolo}."}},
      {"id":"@fila","type":"end","position":{"x":500,"y":0},"config":{}}
    ],
    "edges": [
      {"id":"a","source":"@inicio","source_port":"next","target":"@boas"},
      {"id":"b","source":"@boas","source_port":"next","target":"@fila"}
    ],
    "groups": []
  }
}
```

Use apelidos com @ para nós novos. Salve os IDs definitivos devolvidos pelo servidor em cada edição. O servidor preserva os maiores sufixos por tipo e rejeita a reintrodução de IDs apagados. Em grupos, informe id, title, node_ids e collapsed opcional. A publicação exige um início, todos os nós alcançáveis e uma conexão por saída. Há até 200 nós e 500 conexões. A entrada padrão é in. Label é descritivo. Condition fica reservado e uma condição não vazia na aresta é recusada. Use decision.

## Comportamento dos componentes

| Tipo | Hipótese aplicada |
| --- | --- |
| start | Uma saída next. A primeira mensagem fica em entrada. Para classificar o primeiro texto use decision antes da URA. |
| message | text, delay em segundos, mode text ou voice, retention, hsm e force. Voz usa texto alternativo obrigatório, sem síntese. Retenção marca metadados para consulta e mantém o histórico normal, sem excluir ou bloquear mensagens. |
| ura | text e options com valores literais. Ignora caixa e espaços externos. As portas option_1 em diante seguem a ordem da lista. Grava a escolha em variable, padrão opcao. A próxima mensagem responde à URA. Repete até retries de 0 a 3, então segue invalid. Timeout segue timeout. |
| decision | variable, operator e value. eq e ne comparam texto exato, contains ignora caixa, gt, gte, lt e lte requerem números. Saídas yes e else. |
| set | Atribui o value renderizado à variable da sessão. |
| redirect | flow_id fixo ou variable com ID de fluxo publicado da unidade. Substitui o destino sem pilha de retorno e fixa a versão de destino ao entrar. |
| hours | shift de itwan_work_hours, ou horário padrão da empresa. Saídas inside e outside. Fuso America/Belem. |
| wait | seconds entre 1 e 604800. Mensagens durante a espera permanecem no histórico e atualizam entrada sem antecipar a execução. |
| handoff | service obrigatório, agent opcional, message no horário e away fora. Valida serviço, vínculo, permissão, presença, capacidade e turno. Agente indisponível mantém a conversa na fila do serviço. |
| finish | Encerra o protocolo com resultado encerrado. |
| end | Encerra só a automação e encaminha para a fila padrão. |

HSM usa o nome de um modelo UTILITY simples aprovado em pt_BR, sem parâmetros nem cabeçalho, no catálogo da linha WhatsApp. O motor verifica o modelo na seleção e o worker verifica novamente antes de transmitir. force prioriza o HSM mesmo dentro da janela. Sem force, usa HSM quando não há texto ou a janela expirou. Não há envio de marketing pelo motor. Os envios seguem Outbound, o canal de origem e NEXO_ALLOW_DISPATCH. Texto fora da janela sem modelo compatível gera encaminhamento de segurança. Um aviso de horário bloqueado não deve impedir a fila humana.

## Variáveis

Use `{#nome}`, `{#primeiro_nome}`, `{#empreendimento}`, `{#canal}`, `{#dia}`, `{#hora}`, `{#protocolo}`, `{#contato_codigo}` e `{#entrada}`. Empreendimento vem do campo empreendimento do dossiê. Valores ficam sem espaços externos. Ausência simples produz texto vazio. Operação numérica ou data inválida gera erro controlado. Exemplos válidos incluem `{#nome|LOWER|UCWORDS}`, `{#valor|MONEY}`, `{#cadastro|DATE}`, `{#nome|UPPER}`, `{#nome|UCFIRST}`, `{#doc|CPF}` e `{#empresa|CNPJ}`. Máscaras não validam dígitos verificadores.

CALC aceita uma operação binária com +, -, * ou /. Exemplos são `{$CALC({#valor} * 2)}`, `{$TRUNC(12.349,2)}` e `{$DATE(2026-12-21,d/m/Y)}`. Use ponto decimal e data ISO ou today. Sem expressões aninhadas. Não use CALC para escrituração financeira. Globais textuais e conteúdo das sessões e transferências são cifrados com a chave Laravel. As definições são administrativas e não devem conter segredos ou dados de clientes.

## Execução e operação

Inbox mantém deduplicação por evento externo, políticas keep, agent, offline, queue e flow e grava a mensagem antes da automação. O banco bloqueia contato, protocolo e sessão nessa ordem. O índice filtrado impede duas sessões abertas para o mesmo protocolo na unidade. O recibo de entrada usa protocolo e ID interno da mensagem. Cada versão é imutável e tem checksum SHA-256. Desativar ou arquivar não interrompe sessões fixadas. Uma intervenção humana encerra a sessão automática.

O limite é de 50 passos por entrada e 500 por sessão. Cada espera, atraso ou timeout dura no máximo sete dias. O scheduler executa `php artisan nexo:flows-resume` a cada minuto, portanto a retomada pode atrasar até o próximo ciclo ou mais sob carga. Na simulação, envie null em inputs para avançar um prazo. A simulação verifica o caminho lógico. A disponibilidade efetiva do agente e o catálogo HSM são verificados na execução.

O snapshot cifrado de handoff registra nó, fluxo, versão, protocolo, canal, variáveis, instante, fila e agente. Traces guardam identificadores técnicos e eventos por 30 dias. O comando de retomada também executa a limpeza. Falhas e fluxo inativo em atendimento novo geram alerta nexo.flow.fallback. A prioridade é serviço do canal e, se indisponível, primeiro serviço ativo por ID. Sem nenhum serviço, o protocolo continua aberto sem setor e nexo.flow.no_service exige ação administrativa. Monitore ainda nexo.flow.resume_failed. Não registre conteúdo de mensagens nem valores de globais nos logs.

## Padrão Leal Moreira — migração local de 23/12/2026

Na base local Nexo_itwan_1217, unidade `uni_735b47f86d7a`, o fluxo `flow_474b0982-9793-4d09-924e-f958955d9ae2` estava inativo, sem versão publicada e com 124 rascunhos. A primeira publicação é a v125 (`ver_1db6a345-b946-4b2b-a0e4-5418f4a270bf`), criada com FlowStore e revisão esperada 124. Os 124 JSON originais foram comparados após a operação. Backup externo em `%USERPROFILE%/Nexo-backups/leal-99f2f69/`. O arquivo backup.json contém histórico, configurações cifradas e vínculos, graph.json é o rascunho 124 e published-125.json registra a publicação. Proteja a pasta e mantenha a chave da aplicação separada.

O executável tem 45 nós e 95 ligações. Preserva início, as duas URAs com seus textos, opções e posições, e destinos de serviço. Os blocos incompletos de CPF, contrato REST, contadores, mensagens pendentes e terceira URA continuam no histórico v124, fora da execução. Não há consulta dinâmica a empreendimentos, prefixo projectInfo nem chamada automática ao Dialogflow. O nó Robô exige conexão própria. Termos desconhecidos seguem o menu e a fila humana.

| Entrada | Destino |
|---|---|
| 1 ou 2 no início | Comercial |
| 3, atendimento, atendente, humano ou timeout | Serviço padrão desta versão, Comercial |
| 4 | Submenu de cliente |
| 1, 3 ou 4 no submenu | Relacionamento |
| 2 no submenu | CX |
| Texto livre | Decisões contains sobre entrada, na ordem humano, CX, Relacionamento e Comercial. A primeira correspondência vence, inclusive por substring. |
| Opção inválida | Uma nova tentativa no menu correspondente. Na segunda falha, fila humana. |

O handoff usa o calendário do serviço ou da unidade. O turno migrado vai de segunda a sexta das 08h às 18h no fuso da unidade. Fora do turno há aviso e fila. Sem calendário não há atribuição automática. Para os marcadores {inicio} e {fim} usa-se o primeiro intervalo semanal do grupo. A próxima abertura considera as exceções.

### Publicação reproduzível em outra unidade

A v125 é a referência funcional. O número pertence ao histórico local. Em uma unidade sem fluxo, o mesmo menu nasce como v1. A empresa e a unidade precisam estar ativas, com as tabelas migradas e três serviços distintos e ativos. Não são necessários tokens de provedores. Não copie IDs de outra base.

O comando aceita `local` e `testing`. Em `homologacao` ou `staging`, adicione `--homologacao` nas duas chamadas. Produção é recusada. Desligue `NEXO_ALLOW_DISPATCH` e `NEXO_ALLOW_CAMPAIGNS`, confira a configuração efetiva e pause alterações administrativas na unidade. Faça também um backup do banco antes de iniciar a janela de manutenção.

No diretório backend-laravel, substitua UNIDADE pelo ID de destino e execute a simulação.

```bash
php artisan nexo:flow-migrate-leal UNIDADE --dry-run
```

Se os nomes locais forem diferentes, use o mapa nas duas chamadas. Por padrão são Relacionamento, CX e Comercial. O nome da empresa vem da conta e pode ser ajustado com `--company`. As opções recebem nomes, nunca IDs.

```bash
php artisan nexo:flow-migrate-leal UNIDADE --company="Leal Moreira" --cx="Experiência" --relacionamento="Pós-venda" --comercial="Vendas" --dry-run
```

Confira `unit`, `revision`, `publish`, `services`, `settings`, `remove_source` e `channels` no JSON. O marcador `@nova-publicacao` indica o fluxo que ainda será criado. Se `changes` for falso, encerre. Com alterações, use o valor de `plan` em lugar de PLANO e repita as mesmas opções da simulação.

```bash
php artisan nexo:flow-migrate-leal UNIDADE --apply=PLANO --confirm=UNIDADE
```

O plano depende da unidade, do ambiente, da configuração, do grafo e dos dados lidos. Mudanças relevantes invalidam a aprovação. A simulação não grava registros ou arquivos de backup. Na aplicação, antes da primeira gravação, o sistema cria um arquivo exclusivo cifrado em `storage/app/private/flow-migrations/menu_*.enc`, sincroniza e confirma a leitura com a chave da aplicação. Guarde o caminho `backup` do relatório, uma cópia protegida fora do servidor e a chave separadamente. A operação de banco é transacional. Se qualquer etapa falhar, nada é aplicado e o arquivo de backup criado nessa execução é removido; o backup permanece apenas após a aplicação bem-sucedida. Repita o dry-run após a aplicação. Com zero mudanças não há novo arquivo ou versão.

- `MenuUpgrade` monta o menu com os serviços da unidade. No rascunho de origem, exige as duas URAs de quatro opções e resolve os nós de handoff pelo serviço, independentemente da numeração. A publicação ativa é preservada. Fluxo duplicado, inativo previamente publicado, arquivado, serviço ausente, repetido, inativo ou divergente exigem revisão. Um rascunho incompatível não deve ser descartado.
- `MenuSettings` transfere listas e respostas ausentes para `nx_desk_options` e mantém os valores já editados. O expediente vai para `itwan_work_hours` e `nx_default_shift` sem substituir um padrão existente. Na instalação nova sem configuração de origem ou grupos, o modelo usa segunda a sexta, 08h–18h. Na migração completa, a chave antiga é removida na mesma transação após haver fluxo ativo ou publicação nova; `nexo:flow-bindings` preserva `leal_atendimento`. A API administrativa das listas é `/api/admin/desk-options`.
- `MenuBindings` limpa `destination`, marca `routing_migrated` e preserva vínculos existentes no catálogo, nas configurações WhatsApp e nos conectores Instagram e Webchat. Divergências de vínculo interrompem a operação. Integrações de outros tipos ficam intactas. Para migrar somente configurações e vínculos use `nexo:flow-bindings` com o mesmo ciclo de simulação e confirmação. Sem publicação ativa, canais sem destino seguem para atendimento humano. Esse comando converte as configurações suportadas, mas preserva `leal_atendimento`; use o comando completo para publicar o rascunho e remover a chave antiga.
- Os blocos incompletos da v124, CPF, contrato, consulta dinâmica de empreendimentos, projectInfo e Dialogflow automático ficam fora desta conversão. O motor não lê a configuração antiga durante o atendimento.

### Reversão

1. Suspenda alterações e novos ingressos da unidade. Registre a versão vigente e confira sessões abertas. Em Fluxos, use Histórico para restaurar a versão publicada anterior como rascunho, simule e publique novamente. Os contadores de IDs permanecem monotônicos. Sessões existentes continuam fixadas na versão original até encerramento ou transferência.
2. Se era a primeira publicação, desative o fluxo e encaminhe os canais a um serviço ativo. Na base local o rascunho 124 só serve para recuperar a edição. Não publique os blocos pendentes.
3. Para desfazer configurações e vínculos, abra o arquivo cifrado em cópia isolada com a chave original, usando `Crypt::decryptString` e decodificação JSON sem despejar o conteúdo em logs. Confira `unit`, `flow`, `versions`, `settings`, `channels` e `lines`. Restaure apenas os campos alterados da unidade após comparar com o relatório e preservar edições posteriores. Para canais criados pelo backfill, preserve o histórico e desative o vínculo novo. O arquivo é um recorte operacional, não substitui o backup integral. A restauração de configurações é manual. Não remova tabelas ou versões.
4. Verifique a fila, o calendário, as respostas rápidas e os destinos com contatos sintéticos antes de retomar a operação.

## Editor visual e operação administrativa

O menu **Atendimento e automação → Fluxos** é exclusivo do administrador. A lista mostra o código, o nome, a disponibilidade, os canais configurados, a contagem de sessões abertas e a data de atualização. O raio significa testar no simulador. Esta interpretação é uma hipótese do NEXO sobre a referência visual do Matrix. O simulador reproduz o percurso no servidor sem enfileirar mensagens, atualizar contatos ou confirmar a disponibilidade do agente. Ele pode ler os valores das variáveis globais da unidade. Não use essas variáveis para credenciais.

### Desenho

A interface usa [React Flow](https://reactflow.dev/learn/concepts/core-concepts), distribuído sob licença MIT. Consulte as referências de [arrastar e soltar](https://reactflow.dev/examples/interaction/drag-and-drop) e [agrupamento](https://reactflow.dev/learn/layouting/sub-flows). O contrato persistido é o grafo do NEXO. O banco guarda posições absolutas e o canvas converte os filhos de um grupo para coordenadas relativas.

- Comece em branco, escolha Triagem simples, Vendas imobiliárias ou Suporte, clone uma versão existente ou importe um JSON. Confira os serviços sugeridos pelo modelo antes de publicar. Modelos não criam serviços automaticamente.
- Arraste da paleta e conecte uma saída à entrada do destino. Soltar outra conexão na mesma saída substitui o caminho. Selecione uma aresta para alterar o destino. Início → Mensagem não tem campos adicionais. Em decisão simples, Opção usa a condição verdadeira e Padrão segue a saída else.
- Selecione vários componentes com Ctrl ou Shift. Ctrl+D duplica, Ctrl+C copia, Ctrl+X recorta, Ctrl+V cola, Delete exclui, Ctrl+Z desfaz e Ctrl+Y refaz. Ctrl+S salva. A área de transferência é local ao editor. Diferentemente da ajuda do Matrix citada como referência, copiamos também configurações e ligações internas da seleção, com novos identificadores. O início é único.
- Grupos organizam visualmente os componentes, permitem mover o conjunto e recolher o conteúdo. Não modificam o fluxo de execução. A rotação atua apenas na moldura ou anotação. As notas usam grupos sem filhos com o campo note. O bloqueio é uma facilidade de edição. As permissões continuam no servidor.
- O download usa um envelope com schema igual a `nexo.flow/1`, name e definition. O importador limita o arquivo a 2 MB, interpreta JSON e grava um rascunho validado. Não inclua credenciais. O arquivo não transporta os binários do cabeçalho. Para outra unidade, reenvie a imagem e ajuste serviços, horários, agentes, referências e globais.

### Revisão e publicação

O editor salva após 1,4 segundo sem alterações. A cada gravação, envia revision com o número que abriu. O servidor bloqueia o fluxo e devolve HTTP 409 se outra revisão já foi criada. Em caso de conflito, baixe o trabalho local e reabra a versão atual. A API anterior continua aceitando gravações sem revision para compatibilidade. Integrações novas devem enviar a revisão. Um rascunho pode estar desconectado ou sem alguns campos. A publicação rejeita componentes sem destino, componentes inacessíveis, variáveis desconhecidas, opções ou sinônimos duplicados, caminhos sem saída e ciclos de redirecionamento fixo ao fluxo publicado. Destinos dinâmicos continuam protegidos pelos limites do motor.

No histórico, compare IDs e mudanças de conteúdo, posição, grupos e conexões com a versão aberta. Restaurar envia restore com o ID da versão de origem e cria outro rascunho, preservando o maior contador. A aba Edição de mensagens salva somente no rascunho. A aba Variáveis globais aceita nomes iniciados por letra ASCII e permite filtrar por código, nome, valor, estado, data e tipo. O valor textual fica cifrado em disco e aparece ao administrador autorizado.

### Semântica das propriedades

- URA aceita até 30 opções e sinônimos separados por vírgula. O número é o valor canônico. Ocultar tira a opção da apresentação e mantém o reconhecimento. A alternativa substitui a pergunta nas tentativas adicionais. Na Cloud API, até três botões visíveis com títulos distintos e texto de até 1024 caracteres usam o formato interativo. Os demais casos usam texto. Arquivos PNG/JPEG de até 1 MB são recebidos como JSON em POST /api/admin/flows/header, validados e cifrados no disco local por unidade. Na execução, o cabeçalho é uma mensagem de mídia separada. Compartilhe esse volume entre processos e inclua-o no backup.
- A espera com zero segundos prossegue imediatamente. As demais esperas seguem o scheduler. Setar variáveis processa as linhas de cima para baixo. Redirecionar por variável requer o ID de um fluxo ativo. Ir para abre a definição de destino em consulta, com o início destacado.
- O transbordo por variável usa o ID de outro serviço ativo da unidade quando a fila está em horário e não houve atribuição direta. Prioridade usa a fila prioritária existente. A pesquisa do serviço configura o encerramento pelo agente. Finalização pode registrar tipo, categoria e tags no contexto do protocolo e solicitar uma pesquisa. As tags de finalização não reclassificam automaticamente o cadastro do contato.
- A simulação não garante entrega de mídia, botões, HSM ou pesquisa. Voz, retenção e as demais hipóteses do motor permanecem como descritas acima. Não há importação de formatos do Matrix nem execução de scripts de terceiros.

## Componentes avançados · Passo 14

Consulte [nós, coleta protegida, compatibilidade e operação](FLUXOS-AVANCADOS.md).

## Conexões por unidade · Passo 15

Consulte [contratos, credenciais, limites de operação e comportamento dos nós](FLUXOS-INTEGRACOES.md).

## Emulador · Passo 16

Em Fluxos, use Testar na lista ou no editor. O emulador valida a definição da versão aberta e inicia uma conversa fictícia. A execução é administrativa e restrita à unidade atual. Para mudar de conta, selecione outra unidade autorizada no NEXO e abra o fluxo correspondente. O vínculo de unidade é conferido no servidor.

- **Configurações** permite trocar canal, nome fictício, código, telefone de teste, empreendimento e hora de Belém. Iniciar conversa aplica as mudanças e reinicia a sequência. O horário simulado é local à execução. Avançar tempo usa o vencimento da espera ou do menu e recalcula dia e hora.
- **Conversa** mostra o estado, o nó atual, as saídas percorridas, as mensagens, a espera e o destino da transferência. O motivo destaca a última ramificação relevante antes do serviço. Confira o percurso completo para desvios intermediários. O serviço é o destino configurado. Disponibilidade, capacidade, reserva de agente e transbordo efetivo dependem da operação ao vivo e não são executados.
- **Requisições** exibe método, domínio com caminho oculto, status e duração fictícios. Edite o JSON e clique em Aplicar e repetir conversa. Todas as visitas ao mesmo nó no mesmo fluxo usam a mesma resposta. Use o formato normalizado do adaptador, por exemplo {"results":[{"email":"teste@example.org"}]}. REST aplica o filtro antes do mapeamento. Status fora de 2xx segue erro. Tempo igual ou superior ao limite segue timeout. O mock pode testar conexões cadastradas mesmo com flags externas desligadas. Desmarcar Usar mocks bloqueia as integrações e segue erro. Nunca há opção de transmissão real. Clientes antigos da API que omitem useMocks continuam em modo bloqueado.
- **Variáveis** apresenta sistema, globais ativas da unidade, entradas de teste e resultados de fluxo e integrações. Campos sem valor são destacados. A coleta protegida mantém a máscara. Use somente dados fictícios. Respostas e mocks permanecem na memória da tela para repetição.
- **Exportar trace JSON** baixa nexo.trace/1 com canal, sequência de nós, horários, saídas, resultados técnicos e motivo de handoff. Não inclui o conteúdo das conversas, o contato, os valores de variáveis, os corpos de resposta ou as credenciais. O arquivo ainda contém IDs internos e domínios, portanto é de uso interno.

### Diferenças em relação ao Matrix Go

As quatro abas seguem a referência visual. O contrato e o JSON são próprios do NEXO. Cada interação reproduz o histórico desde o início com o motor local, até 30 entradas, sem criar protocolo, sessão persistida, atendimento, disparo ou chamada de rede a provedores. A reprodução lê os dados atuais da unidade, inclusive globais, horários e versões de redirecionamentos. Não é uma gravação imutável. O emulador não envia HSM, não renderiza o cliente nativo do canal, não agenda jobs e não processa uploads reais. As durações são fornecidas pelo usuário e não medem latência. Não se presume equivalência com a execução interna do Matrix.

## Respostas do WhatsApp por disparo HSM

Em **Marketing → Disparos agendados → Agendamento**, configure **Fluxo de resposta** e **Fila de contingência**. Dois disparos da mesma campanha podem encaminhar para equipes diferentes. O cadastro da campanha guarda apenas nome, descrição e conta. Renomear a campanha não altera os disparos.

O agendamento oferece os fluxos publicados e ativos da unidade cujos serviços de transferência direta estão ativos e autorizados para o operador. A prévia mostra os destinos diretos. Decisões, horários e transbordos por variável podem mudar o destino efetivo. O resumo fica visível no card, nos detalhes e na revisão.

### Persistência e aprovação

- A API de agendamentos expõe `responseFlows` e `fallbackServices` e retorna o par `response_flow_id` e `fallback_service_id` em cada lote. A ação `save` aceita ambos no nível superior. Omitir ambos preserva a rota existente. Enviar ambos nulos restaura a herança do canal. Um fluxo próprio exige uma fila ativa. Também é possível indicar apenas a fila.
- A gravação valida unidade, permissões e destinos e exige a revisão atual do rascunho. Vínculo inválido retorna 422. Revisão vencida ou tentativa de editar um lote aprovado retorna 409. A aprovação revalida e congela os IDs. Reabrir só é possível pelas regras existentes, antes do processamento, e exige nova aprovação.
- A entrada resolve `campaign_sends.batch_id` → `marketing_batches.id` na unidade do envio. A rota fica no lote, fora do JSON de rascunho. Os IDs aprovados permanecem fixos. Uma nova sessão usa a versão publicada ativa do fluxo escolhido.

### Ordem de atendimento

1. O webhook deduplica a entrada e aplica a [regra de atribuição](ATRIBUICAO-HSM.md). Sem referência segura, com ambiguidade ou janela expirada, o atendimento segue a rotina normal do canal. Uma resposta atribuída não vira nota de pesquisa.
2. Se o protocolo já tem agente ou fila humana, mantém o responsável, o serviço e a origem de abertura. Uma pendência é retomada. A mensagem guarda sua própria referência ao envio, que aponta para lote e campanha.
3. Para as demais respostas atribuídas, o fluxo do disparo precede o fluxo do canal. Uma sessão do mesmo fluxo mantém a versão fixada. Se o fluxo mudar, a sessão automática anterior fica interrompida e seu temporizador é cancelado. Tudo continua no mesmo protocolo.
4. Sem fluxo próprio, usa-se o do canal. Sem nenhum dos dois, a fila recebe a conversa. A fila de contingência acompanha a sessão nas esperas. Uma finalização explícita mantém sua semântica normal.
5. Um fluxo configurado que perdeu publicação, ativação ou serviço válido leva diretamente à contingência. Se faltar o lote ou a própria fila for inválida, o motor tenta o serviço do canal e depois o primeiro serviço ativo da unidade por ID. Se nenhum existir, o protocolo permanece aberto sem serviço. Reative um serviço e encaminhe o protocolo manualmente.

Monitore `nexo.flow.fallback` e os eventos `campaign_missing_batch` (lote ausente), `campaign_invalid_binding`, `campaign_invalid_flow`, `campaign_start_failed` e `campaign_switch` em `flow_traces`. Este último indica troca normal de sessão. `nexo.flow.no_service` exige intervenção. Os alertas não incluem corpo da mensagem nem telefone.

### Implantação e retorno

Com backup prévio, aplique `php artisan migrate` antes de liberar a nova aplicação e reinicie os processos de fila. A migração `2026_12_24_000019_campaign_response_routes` acrescenta dois campos opcionais ao lote em `nexo_marketing_batches` e um à sessão. Não exige importação. Para desativar uma rota, restaure a herança no rascunho do disparo. Para reversão de schema, pause a entrada e os workers, exporte os vínculos e reverta o código. Use `php artisan migrate:rollback --step=1` somente se esta for a última migração aplicada. A reversão perde essas três colunas e preserva mensagens, protocolos, lotes e envios.

## Atalhos e caixas no editor

- **Redirecionar → Componente deste fluxo** salta para o ID escolhido na mesma versão e sessão. O bloco usa exatamente um destino em `config.node_id`, `flow_id` ou `variable`. O destino local não recebe aresta adicional no JSON. O validador inclui o salto na verificação de alcance e de ciclos. O motor mantém o limite de passos.
- **Destinos sem arrastar** permite ligar as saídas de um bloco pelo seletor. São conexões normais. Na vista **Organizar**, retornos e ligações longas ganham um atalho clicável para centralizar o destino. Desative a vista para editar todas as setas no desenho.
- Ao abrir um fluxo existente com vários blocos, a vista organizada sugere caixas visuais pela proximidade das colunas. Não altera posições, caminhos, rascunhos ou versões publicadas. Caixas persistentes têm precedência. Selecione os blocos com Ctrl e clique em **Criar caixa** ou pressione Ctrl+G. Para remover a caixa preservando os blocos, use **Desagrupar**.
- A tecla / abre a busca. A lista de saídas sem destino ajuda a localizar ligações pendentes. A validação completa continua no servidor antes de publicar.
- Atualize backend e workers antes de publicar um fluxo com saltos locais. Para retornar a uma versão do motor sem essa opção, republique primeiro uma definição compatível e aguarde as sessões que usam saltos locais terminarem.
