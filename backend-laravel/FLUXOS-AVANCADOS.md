# Fluxos avançados

## Consulta oficial da Meta em 21/12/2026 (UTC)

- [Share Products With Customers](https://developers.facebook.com/docs/whatsapp/guides/commerce-guides/share-products-with-customers/) descreve catalog_message para catálogo com estoque vinculado à WABA. Corpo obrigatório até 1024 caracteres e rodapé opcional até 60. O cabeçalho é definido pelo provedor com miniatura por SKU opcional. A mensagem não recebe um ID arbitrário de catálogo para substituir a associação da conta.
- [Sending Interactive Messages](https://developers.facebook.com/docs/whatsapp/guides/interactive-messages) confirma até três opções no formato de botões de resposta. O NEXO usa esse formato para escolhas compatíveis. Não foram confirmados os limites de um carrossel livre para esta integração da Cloud API. Carrossel nativo fica indisponível. Não extrapolamos os limites de modelos ou do Messenger.
- A paginação e os limites de edição abaixo são decisões do NEXO. Validar estoque, associação e entrega com a conta de teste antes de habilitar.

## Contrato operacional do Passo 14

O registro de Graph e Advanced é o contrato do editor e da publicação. A execução usa Runner e AdvancedSteps, com a versão fixada na sessão. Não há migração adicional. Configurações privadas usam o armazenamento criptografado da unidade. Os nomes de nós e a interpretação das opções são do NEXO. Não há importação de código ou execução de scripts.

| Componente | Comportamento e limites locais |
| --- | --- |
| Solicitar dados | `collect` espera de 1 a 604800 segundos. Uma variável de segundos tem precedência. Valida CPF e CNPJ numéricos com dígitos verificadores, e-mail, telefone de 10 a 15 dígitos, data ou padrão restrito como `[0-9]{4}`. Grupos, lookarounds e referências de regex não são aceitos. Entrada inválida segue erro. Speech usa texto, sem reconhecimento ou síntese. |
| URA dinâmica | `dynamic` usa lista, variável ou fonte da API. Cada linha contém valor, etiqueta e descrição separados por barra vertical. Inclui extras até 30 entradas únicas. A escolha usa o número a partir de 1 e conserva os valores vistos ao abrir. Hipótese local para `{#CONT}` é o índice atual e N+1 no valor padrão. Resposta desconhecida vai para padrão quando definido ou erro. |
| Decisão avançada | `advanced` testa até 20 regras de cima para baixo. A primeira verdadeira vence. Exemplo `{#total} >= 10 && ({#canal} == "webchat" || {#nome} contains "Ana")`. Aceita também !=, <, >, <= e negação. Parênteses agrupam, negação precede conjunção e conjunção precede disjunção. Limite de 100 tokens por expressão. |
| Categorização | `categorize` atualiza a categoria em painel_estado e as tags do protocolo em flow_tags_. A remoção prevalece sobre a inclusão. O evento registra nó, contagens e hash da categoria. |
| Arquivo | `file` aceita um ativo da unidade ou variável com referência de mídia do mesmo contato, vínculo de canal e protocolo. PDF em Instagram segue a saída sem suporte. Origem segura é necessária para links do Instagram. Falha ao resolver o arquivo segue erro. A saída de sucesso indica enfileiramento, sem comprovante de entrega. |
| Rich Cards | `cards` usa de 1 a 12 páginas locais, texto, rodapé, imagem opcional, links HTTPS e até três ações por página. Envie mais, voltar, fim ou o número da resposta. O WhatsApp recebe botões de resposta quando compatíveis. Links e demais canais usam texto. A imagem é mensagem separada. |
| Catálogo | `catalog` usa o catálogo verificado da linha WhatsApp. Bloqueado por padrão. Quando a confirmação expira, o fluxo publicado segue indisponível e o adaptador também barra o envio que ainda estiver na fila. |
| Função e retorno | `internal` calcula dias com sinal, consulta tags e serviço da sessão, converte caixa ou número e valida e-mail em minúsculas. Não envia e-mails. `return` grava valor de texto, número ou booleano em representação textual e continua. Dados incompatíveis seguem erro. Não há pilha de chamadas. |
| Grupo e fim de processo | `group` marca uma passagem visual e continua. Não invoca subgrafo. `processEnd` grava o resultado na variável indicada e encerra a sessão, com envio à fila ou fechamento do protocolo. |

Coleta, URA dinâmica e cartões têm saída de tempo esgotado. Configure o scheduler para retomadas. Os outros nós são imediatos e não aguardam resposta. Operações de dados independem de canal. O simulador não baixa mídia de clientes nem transmite mensagens. Use apenas dados fictícios.

## Proteção e retenção

Durante coleta o histórico recebe uma indicação de resposta protegida. A variável de texto recebe somente máscara, opcionalmente com os dois últimos caracteres. Uma resposta válida vai para o registro criptografado `flow_private_AAAAMMDD_hash` de protocolo e campo ou variável. Campos permitidos são email, phone, birthdate e document. O telefone de roteamento e o cadastro mestre ficam intactos. A última coleta no mesmo dia e campo substitui a anterior. O comando `php artisan nexo:flow-purge` às 00h05 UTC mantém hoje e os 29 dias anteriores. Monitorar o scheduler e aplicar a política também aos backups. Não incluir PII em textos de configuração, tags, URLs ou nomes de arquivo.

Para upload no chat, a variável recebe o identificador da mídia vinculada. O primeiro anexo disponível é usado. Se a mídia estiver em processamento, a consulta é repetida em até 30 segundos até vencer a espera. O arquivo segue a retenção própria do histórico de mídia, separada do registro de coleta. Webchat aceita as imagens suportadas pelo widget. Os ativos administrativos ficam criptografados no disco privado por unidade para preservar versões. A entrega reutiliza Media e as rotas temporárias assinadas. Limites locais de upload administrativo de 6 MiB, imagens até 5 MiB e 24 megapixels. MIME permitido inclui JPEG, PNG, PDF, MPEG de áudio, OGG de áudio e MP4 de vídeo. A validação de tipo não substitui antivírus.

## Fontes e catálogo

Sincronize com autenticação administrativa via `PUT /api/admin/flows/source`. Exemplo de corpo:

~~~json
{"name":"setores","options":[{"value":"cx","label":"Experiência","description":"Atendimento CX"}]}
~~~

Selecione API sincronizada e informe setores. A cópia criptografada é isolada por unidade e só muda quando atualizada pela integração. Não há requisição para URL livre durante a conversa.

Após verificar manualmente no Commerce Manager a associação WABA, estoque e SKU, registre a confirmação com `php artisan nexo:flow-catalog UNIDADE WABA CATALOGO --inventory-confirmed`. A confirmação local expira após 24 horas e exige uma linha ativa da unidade. Não consulta o estoque automaticamente. A seleção depende também de `NEXO_FLOW_CATALOG_ENABLED=true` na configuração carregada pelo servidor e pelos workers. Mantenha false até a homologação. Desative a flag para bloquear novamente. Isso não modifica as chaves gerais de envio.
