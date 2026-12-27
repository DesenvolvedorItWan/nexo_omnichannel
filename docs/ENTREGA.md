# NEXO · entrega técnica

**Destino recomendado: homologação isolada.** A empresa ainda precisa aprovar os critérios de produção. Os envios reais permanecem desligados. Não reutilize credenciais ou contatos dos testes.

## Onde revisar

| Área | Entrada da revisão | Verificação |
| --- | --- | --- |
| Mesa e permissões | DeskController, DeskPages, MessageScope | Abrir conversas da própria equipe e tentar acesso cruzado com dados sintéticos |
| Marketing | CampaignRouting, CampaignDispatch, Delivery | Dois lotes da mesma campanha com rotas distintas e recuperação sem reenvio |
| Atendimento | Inbox, Engine, ReplyOutbox | Verificar o protocolo existente, a fila de contingência e a recuperação do recibo |
| Autenticação | NexoAuth e migration 000020 | Confirmar login local e acesso administrativo antes de migrar |
| Interface | src/Workspace.tsx e src/components | Validar os perfis de agente, supervisor e administrador |
| Infraestrutura | Dockerfile, compose.yaml e scripts/preflight.py | Verificar imagens, volumes, TLS, WSS, filas e assinaturas do scanner |

## Hospedagem Linux

É necessário um host com suporte a contêineres persistentes, Docker Compose com start_interval e env_file.required, Python 3 para a verificação inicial, SQL Server externo e proxy TLS. Hospedagem limitada a arquivos estáticos ou PHP sem processos persistentes não atende à arquitetura.

1. Identifique o commit aprovado, o responsável pela janela e a versão para retorno. Separe banco, volumes, redes e segredos por ambiente. Preserve o nome do projeto Compose em atualizações para evitar volumes vazios.
2. Na raiz de uma cópia nova, crie o arquivo privado com `install -m 600 backend-laravel/.env.production.example backend-laravel/.env.production` **somente se o destino ainda não existir**. Em instalações existentes, preserve APP_KEY e as chaves necessárias à leitura do histórico. O modelo contém valores vazios e endereços de exemplo.
3. Configure o domínio HTTPS, WSS no mesmo host, proxy confiável, origem do Reverb, segredos aleatórios e SQL com certificado válido. Bloqueie o acesso direto às portas internas. Na primeira implantação mantenha as integrações e os disparos desativados.
4. Execute `python3 scripts/preflight.py` na raiz. Ele lê a configuração efetiva do Compose sem iniciar serviços ou imprimir os segredos. Não testa senha no banco, DNS ou validade do certificado. Evite publicar a saída de docker compose config sem --quiet.
5. Congele escritas e pare os produtores antigos antes de uma atualização. Preserve o SQL Server, Redis e arquivos privados no mesmo ponto de recuperação. Verifique migrations já registradas e o esquema. A 000019 adiciona a rota ao lote, a 000020 interrompe se houver vínculos de identidade externa e a 000021 cria a caixa de saída de respostas. Não remova vínculos ou reaplique migrations para contornar falhas.
6. Siga a [sequência de implantação](../backend-laravel/MIGRACAO.md). Antes de liberar o proxy, verifique o estado dos serviços com `docker compose --env-file backend-laravel/.env.production ps`. Confirme banco, login, scanner, permissões e canais com uma unidade sintética. Prepare a mesa com `docker compose --env-file backend-laravel/.env.production exec web php artisan nexo:desk-warm UNIDADE`, substituindo UNIDADE pelo identificador autorizado.
7. Registre o resultado de [homologação](../HOMOLOGACAO.md). Verifique a primeira abertura sem cache, a recuperação de filas e a detecção de indisponibilidade. Não liberar produção automaticamente após o CI.

## Retorno e evidências

Se houver perda de mensagens, vazamento entre contas ou duplicação, feche a entrada e suspenda produtores e workers. Preserve evidências, reconcilie resultados incertos pelo provedor e restaure a imagem anterior com esquema, volumes e chaves compatíveis. Nunca restaure uma fila antiga com o envio habilitado. Não use down -v na atualização. Valide a recuperação antes de reabrir o tráfego.

Consulte [resultados Linux](P0-LINUX.md), [segurança operacional](../backend-laravel/SEGURANCA-OPERACIONAL.md) e [pendências de produção](../backend-laravel/PRONTIDAO.md). O workflow manual de estabilização usa massa sintética. Os resultados locais se referem às revisões registradas em cada ensaio.
