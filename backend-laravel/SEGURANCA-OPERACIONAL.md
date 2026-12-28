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

## Item 05 — Revogação de sessões do painel

Após instalar a migração `2026_12_27_000022_session_version`, publique a mesma versão da aplicação em todas as instâncias. Os usuários que haviam entrado antes da atualização precisam se autenticar novamente. O login associa a sessão à conta, à credencial verificada e à versão de sessão da conta. Uma alteração do hash de senha invalida todas as sessões anteriores, inclusive a do dispositivo usado para a troca. Esta entrega não cria um formulário de redefinição.

Em **Equipe e serviços → Agentes**, o administrador pode usar o ícone de saída no cartão do agente ou supervisor e confirmar. A rota `POST /api/admin/agents/revoke-sessions` exige um usuário vinculado à unidade ou empresa selecionada. A revogação vale em todas as unidades da conta de login. A alteração do contador e o registro cifrado `nx_session_audit_*` são gravados juntos. O registro contém evento, autor, alvo e horário. A senha continua válida para um novo login.

A próxima requisição protegida da sessão antiga recebe HTTP 401 e o painel volta ao login. A revogação não apaga conversas, não cancela requisições em andamento e não apaga remotamente o que já foi carregado na tela. A sessão anônima do visitante do Webchat tem ciclo próprio.

### Reversão

Suspenda os acessos ao painel. Mude `SESSION_COOKIE` para um nome novo em todas as instâncias e renove o cache de configuração. Evite reutilizar nomes antigos, pois a versão anterior do código não verifica a revogação. Com a migração ainda disponível e se ela for a última aplicada, confira `php artisan migrate:status` e execute, em backend-laravel, `php artisan migrate:rollback --step=1 --path=database/migrations/2026_12_27_000022_session_version.php`. Se houver migrações posteriores, preserve a coluna até planejar a reversão na ordem correta. Restaure o código anterior, reinicie as instâncias e confira o login antes de liberar acesso. A reversão da coluna elimina os contadores e preserva contas e auditorias.

## Item 06 — Senhas de usuários do painel

O administrador define a senha inicial no cadastro do agente. Administradores, supervisores e agentes usam o ícone de chave no cabeçalho para trocar a própria senha. A rota `POST /api/auth/password` exige uma sessão válida, a senha atual, a nova senha e a confirmação. O alvo é sempre o titular autenticado. Há um limite de cinco tentativas por minuto por usuário. A atualização verifica novamente a versão da sessão dentro da transação, grava a credencial usando o hash configurado no Laravel, incrementa a versão e registra o evento cifrado. O próximo acesso exige autenticação em todos os dispositivos.

A política também vale para a senha inicial. O servidor exige pelo menos 15 caracteres sem contar espaços nas pontas e no máximo 72 bytes para evitar truncamento no bcrypt. Letras acentuadas e emojis podem ocupar mais de um byte. Prefira frases longas exclusivas ou um gerenciador de senhas. A barra do navegador é uma estimativa local. O servidor rejeita repetições, padrões comuns e valores presentes na base consultada. As senhas já cadastradas continuam válidas.

### Dependência de rede

Permita HTTPS de saída do backend para `api.pwnedpasswords.com` na porta 443. A [consulta por intervalo](https://haveibeenpwned.com/API/v3#SearchingPwnedPasswordsByRange) transmite apenas os cinco primeiros dígitos hexadecimais do resumo SHA-1 da nova senha. A comparação do restante é local. O provedor vê o IP de saída e o prefixo. Sem autenticação externa, redirecionamento ou repetição automática. Não registre a URL completa, o conteúdo da resposta nem os corpos das requisições de usuário. SHA-1 é usado exclusivamente para a consulta. O login comum não consulta esse serviço.

Se a consulta falhar ou retornar dados inválidos, a operação de criação ou troca é interrompida. Verifique DNS, certificados e acesso de saída. A homologação deve usar dados sintéticos. Os testes automatizados simulam a API, incluindo indisponibilidade. Não encaminhe credenciais reais para depuração.

### Reversão do item 06

Reverta conjuntamente a interface, a política, o controlador, a rota e o limitador de troca, preservando a revogação do item 05. Não há migração adicional. A senha mais recente continuará em vigor e as sessões revogadas não serão restauradas. Não restaure hashes anteriores.

## Item 11 — Privacidade e retenção

Em **Administração → Privacidade e retenção**, o proprietário define três prazos em dias completos para a empresa. Eles ficam nas configurações criptografadas da unidade principal. Não há prazo presumido. Antes de configurar, valide com o responsável pelos dados as obrigações de guarda e impedimentos de descarte. Salvar altera a política e sua revisão. Nenhum agendamento de limpeza é criado.

1. Escolha a unidade correta. Simule um único código de contato. A consulta não grava nem exibe o conteúdo das mensagens. As contagens indicam o histórico examinado. Os prazos são cumulativos, de anexos a mensagens e dados cadastrais, contados a partir da atividade mais recente identificada. Uma solicitação individual também respeita os prazos.
2. Revise os bloqueios. Atendimento ou fluxo aberto, fila de respostas, histórico inconsistente e processamento de mídia impedem a operação. A tabela de saída da migration 000021 é obrigatória para aplicar. Vínculos comerciais, imobiliários ou externos podem exigir revisão antes de desidentificar. Faça backup criptografado e confirme a restauração em ambiente isolado. Suspenda escritas concorrentes durante a intervenção.
3. O padrão é somente simulação. Para uma janela manual autorizada, o responsável pela implantação precisa habilitar `NEXO_PRIVACY_APPLY` e informar em `NEXO_PRIVACY_OPERATORS` os IDs internos autorizados separados por vírgula. Exige também perfil proprietário. Atualize o cache de configuração e os processos da aplicação. Repita a simulação. A autorização expira em cinco minutos e é vinculada à sessão, ao operador, à unidade e ao plano. Confirme o motivo, a revisão, o código e a senha. Mudanças nos dados examinados ou na política invalidam o plano.
4. Confira o histórico de operações da unidade. A política e a execução geram registros criptografados com ator e horário. A execução inclui código, revisão, motivo, ações e contagens. A tela mostra os 20 mais recentes. A simulação não gera registro persistente. Desabilite a flag e esvazie a lista após a janela.

**Efeito e limites.** Anexos locais são excluídos e suas referências removidas. A etapa seguinte substitui textos e notas, limpa metadados, detalhes de eventos, resultados, variáveis de sessões e dados da transferência. A última etapa substitui nome e telefone, limpa campos pessoais e remove vínculos locais sociais, de origem e de interesses imobiliários. São preservados códigos, IDs técnicos, protocolos, estados e registros de consentimento ou recusa. Trata-se de desidentificação parcial. Não garante anonimização irreversível de toda a base. Backups, exportações, auditorias, sistemas externos e outras cópias exigem revisão independente.

**Reversão.** Para impedir novas execuções, restaure `NEXO_PRIVACY_APPLY=false` e `NEXO_PRIVACY_OPERATORS=` e recarregue a configuração. Prazos anteriores podem ser salvos como nova revisão. A funcionalidade não exige migração própria. Desfazer o código não recupera conteúdo removido. Após uma aplicação confirmada, a recuperação exige backup anterior, restauração isolada e reconciliação autorizada, preservando as recusas de marketing.
