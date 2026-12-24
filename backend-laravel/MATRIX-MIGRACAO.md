# Passo 25 — Ensaio de migração Matrix → NEXO

**23/12/2026 · Homologação integrada BLOQUEADA.** O comando trabalha com um pacote intermediário de dados sintéticos. Não existe contrato de exportação Matrix validado nesta rodada. O fornecedor e a equipe de dados devem conferir campos, chaves, timezone e totais antes de construir o conversor da exportação. Não aponte o comando para produção.

## Contrato e limites

Use [a fixture completa](tests/Fixtures/matrix-demo.json) como especificação de entrada JSON UTF-8. Todas as listas são obrigatórias, inclusive as vazias. Uma unidade por pacote, formato matrix-nexo-1, identificadores de origem como strings estáveis, datas UTC com segundos e Z. Ordene contatos e protocolos por data e ID na preparação. Mantenha a mesma ordem em reexecuções. IDs internos são derivados por SHA-256 de unidade, entidade e ID de origem. BusinessCode atribui os códigos numéricos. O pacote inteiro é validado em memória, com teto de 16 MiB incluindo base64. Não dividir uma unidade em várias cargas incrementais. Volumes maiores exigem outra etapa de preparação e teste.

| Entrada | Destino real | Regra |
|---|---|---|
| hours | nexo_settings, itwan_work_hours | ServiceClock valida slots e exceções. Grupos inativos. Validar fuso da unidade separadamente. |
| services | nexo_wa_setores e nx_service_<id> em nexo_settings | Ordem do pacote, grupo existente, distribuição e serviço desligados. Sem posição de fila viva. |
| permissions | nexo_rede_acessos.cargo_id e nexo_auth_users.ativo | Referência ao cargo já provisionado na unidade. Não cria cargo, senha, permissão ou sessão. Revisar permissões efetivas com Segurança. |
| agents | nexo_wa_setor_membros e itwan_agent_<user> em nexo_settings | Uma conta inativa por agente com vínculo direto autorizado e um serviço. Sem usar a tabela de bots. |
| integrations | itwan_connectors em nexo_settings | CV CRM e Sienge inativos. Segredos, endpoints, Dialogflow e canais dependem de configuração separada. |
| contacts | nexo_contacts | Nome, telefone internacional validado e único, criação, serviço e origem. Sem consentimento presumido. Não habilitar campanhas até conferir supressões. |
| protocols | nexo_atendimento_protocolos | Apenas encerrados, com resultado, período, contato e tipo de canal. Sem inventar linha, canal ativo ou vínculo de envio. |
| messages | nexo_messages | Histórico, texto, autor client/human/bot e instante dentro do protocolo. Sem evento de entrega inventado. |
| media | nexo_media e parts em meta_json | PDF, JPG e PNG com SHA-256 do binário, nome simples, MIME, assinatura, tamanho e scanner. Payload criptografado. Outros formatos bloqueiam o pacote. |
| campaigns | nexo_nx_campaigns | Cadastro e descrição. Sem lotes, envios ou jobs. |
| hsm | nexo_itwan_meta_drafts | Texto pt_BR sem cabeçalho, exemplos e categoria validados, sempre DRAFT. Sincronização e aprovação separadas. |

Valores de settings são criptografados. Campos desconhecidos no registro, vínculo inexistente, duplicidade de ID, hash inválido e divergência de unidade interrompem o ensaio. Nenhuma carga de conversas abertas, arquivos de áudio/vídeo, histórico de disparos, listas de opt-out ou direitos efetivos está certificada. Registrar esses conjuntos no inventário de exclusões e bloquear o corte enquanto faltarem.

## Execução isolada sem banco

Na pasta backend-laravel, use PHP 8.4, Composer com dependências do lock e fileinfo.

```powershell
php vendor/bin/phpunit tests/Feature/MatrixImportTest.php --colors=never
php vendor/bin/pint --test
```

O teste substitui o destino por memória, remove as conexões de banco da configuração de teste, impede HTTP e usa chave efêmera. Verifica colunas contra o JSON e as migrações, lote de dois para três contatos, repetição, mídia criptografada, três divergências, recusa de escrita em ambiente incorreto, rollback do ensaio e falha simulada após lotes. Não comprova DDL, locks, TLS, restore, ClamAV ou execução no SQL Server.

## Preparação da homologação

1. Infra provisiona instância isolada SQL Server com certificado válido, extensão sqlsrv/PDO, porta padrão, schema atualizado e unidade dedicada ativa em empresa ativa. As nove tabelas de destino do plano precisam estar vazias nessa unidade, inclusive settings. Não usar unidade operacional. Segurança provisiona previamente as contas desativadas e vínculos diretos com cargo de teste. Para a fixture, usar hml_demo, hml_agent e hml_role. Verificar ClamAV conforme [política de anexos](SEGURANCA-OPERACIONAL.md).
2. Injetar no processo via cofre APP_ENV=homologacao, APP_KEY exclusiva do ambiente, APP_DEBUG=false, NEXO_ALLOW_DISPATCH=false, NEXO_ALLOW_CAMPAIGNS=false, NEXO_CLAMSCAN, MATRIX_HML_ONLY=1, MATRIX_HML_HOST, MATRIX_HML_USERNAME, MATRIX_HML_PASSWORD, MATRIX_HML_DATABASE com prefixo nexo_hml_ e MATRIX_HML_UNIT com prefixo hml_. Usar sufixos minúsculos alfanuméricos ou sublinhado. Não usar cache de configuração de outro ambiente. Isolar tráfego, Redis e credenciais. O comando monta uma conexão SQL Server própria e verifica DB_NAME(). Proibir acesso do usuário a quaisquer outras bases. Conceder leitura para diagnóstico, escrita apenas nos destinos e contadores durante o ensaio.
3. Dados registra hash do pacote, contagens por entidade na origem, versão do conversor, exclusões e tamanho. Não arquivar anexos ou PII junto aos logs. A soma de registros físicos difere da origem porque configurações são agregadas e alguns cadastros geram múltiplas linhas.
4. Janela proposta de 90 minutos em homologação, sujeita a medição. T−30 verificar acessos, bloqueios, espaço de log e plano de restauração. T0 congelar gravações na origem sintética, bloquear ingressos e UI no proxy, suspender agendador, drenar e parar workers, impedir outras conexões de escrita e confirmar fila estável. Não descartar eventos. Confirmar snapshot final após congelamento.
5. DBA gera backup FULL COPY_ONLY com CHECKSUM em destino protegido, confere RESTORE VERIFYONLY com CHECKSUM e executa restore de prova em outra base isolada. Guardar referência, horários, LSN, versão de schema e acesso ao material criptográfico da mesma janela no cofre. Não iniciar se o restore ou o congelamento não estiver confirmado. Os parâmetros paused e backup são declarações operacionais. O comando não suspende serviços nem executa backup.

## Comandos de homologação — não executados nesta rodada

Em backend-laravel, executar um comando por vez e parar em código de saída diferente de zero. MATRIX_HML_BACKUP_REF é a referência sanitizada da evidência do DBA.

```powershell
$pacote = 'tests/Fixtures/matrix-demo.json'
Get-FileHash -Algorithm SHA256 $pacote
php artisan nexo:matrix $pacote --mode=dry-run --batch=100
php artisan nexo:matrix $pacote --mode=rehearse --batch=100 --paused --backup="$env:MATRIX_HML_BACKUP_REF"
php artisan nexo:matrix $pacote --mode=apply --batch=100 --paused --backup="$env:MATRIX_HML_BACKUP_REF"
php artisan nexo:matrix $pacote --mode=reconcile
php artisan nexo:matrix $pacote --mode=apply --batch=100 --paused --backup="$env:MATRIX_HML_BACKUP_REF"
```

- Dry-run é o padrão. Lê o destino e valida o pacote sem DML. Em base vazia missing corresponde ao que seria inserido. Reconcile considera ausências como erro inclusive em base vazia.
- A escrita trava a unidade e usa uma transação para todos os lotes de 1 a 500 registros. Há subdivisão para respeitar limites SQL e numeração individual dos protocolos. Não há commits intermediários. Rehearse desfaz a transação e mostra after_rollback. Apply confirma apenas após conferir os campos mapeados. Uma unidade parcialmente carregada ou alterada requer investigação.
- Resultado JSON contém source e por tabela planned, destination, missing, changed, extra, ignored e inserted. A comparação usa SHA-256 por campo mapeado após descriptografia. Ignored conta correspondências existentes. Erro estrutural interrompe no primeiro registro e informa etapa, índice e classe sem o conteúdo. Não compara campos gerados pelo banco nem a completude da exportação original.

## Aceite, retorno e evidência

Até T+45, Dados deve conciliar totais Matrix com source e justificar exclusões. QA exige errors, missing, changed e extra iguais a zero após apply, repetição com inserted zero, conferência de protocolo, cronologia, mídia e serviço em amostra de cada canal, e prova de ausência de envio e acesso indevido. Ausência de amostra por canal impede assinar paridade. Registrar data UTC, versão Git, hash, tempos, relatórios, referência de backup, testes de leitura e parecer de Operações e Segurança.

Se falhar ou consumir a reserva de 45 minutos, manter bloqueios. Em erro antes do commit ocorre rollback transacional. Em perda de conexão com resultado incerto, executar reconcile antes de qualquer nova escrita. Após commit, DBA restaura o backup em base paralela, confere chave, contagens e acesso, redireciona apenas o ambiente isolado para a cópia verificada e preserva a base divergente restrita para análise. Não apagar registros por prefixo. Descartar ou isolar filas do ensaio sem reproduzir envios. Reabrir somente após aceite humano, com flags desligadas. Registrar RPO/RTO observados, sem presumir valores. [Matriz de paridade](PARIDADE-MATRIX.md).
