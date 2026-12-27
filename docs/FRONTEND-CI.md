# Frontend, campanhas e verificação Linux

## Carga inicial do login

Medição local em 23/12/2026 com npm run build na mesma árvore de trabalho antes e depois. Bytes minificados sem compressão. Inicial inclui JS e CSS referenciados pelo index.html do Vite. Total soma todos os arquivos de cada tipo, inclusive os que um perfil nunca abre. Não inclui fontes ou chamadas de API.

| Tipo | Inicial antes | Inicial depois | Total antes | Total depois |
|---|---:|---:|---:|---:|
| JS | 866179 | 244883 | 866179 | 873418 |
| CSS | 840382 | 7959 | 840382 | 840393 |

A entrada passa a carregar a área de trabalho após autenticar. Fluxos (cerca de 333 kB de JS), campanhas, insights e configurações secundárias são carregados ao abrir. A redução inicial é de 71,7% no JS e 99,1% no CSS. O custo total aumentou 7239 bytes de JS e 11 de CSS. A primeira navegação para cada área exige baixar seus arquivos. Não é medição de tempo de renderização ou de memória. O CSS global da área autenticada ainda é grande. Publicar o build completo e manter os assets anteriores enquanto sessões antigas estiverem abertas.

Para repetir, rodar npm ci, npm run typecheck, npm run build e node scripts/bundle-report.mjs na raiz. O script informa também gzip por arquivo e falha se faltar JS ou CSS de entrada. Instalar Chromium com npx playwright install --with-deps chromium --only-shell no Linux e rodar npm run smoke.

## Campanhas e mídia

O editor de disparos exige modelo MARKETING pt_BR aprovado, sincronizado na linha e compatível. Não oferece texto livre. Um template em edição no cadastro de HSM não é um disparo. A API de campanhas preserva o salvamento de rascunhos legados com texto sem modelo. Nesse caso a revisão permanece bloqueada até editar e escolher o HSM. A aprovação exige perfil autorizado, confirmação, flags, serviço ativo, campanha existente, data futura, destinatários elegíveis e mídia compatível quando exigida. O servidor revalida na aprovação e o job verifica novamente o template. O teste test_legacy_draft_without_hsm_cannot_schedule confirma HTTP 422, conservação do rascunho e zero envios.

O preview administrativo de imagens solicita PNG ou JPEG binários na mesma rota POST autenticada. O React mantém uma URL blob temporária por amostra e cancela requisições e revoga a URL ao trocar ou desmontar. A unidade faz parte da seleção da prévia. Vídeo e documento usam metadados. JSON com base64 é preservado para clientes antigos. O contrato test_preview_decrypts_only_images_in_current_unit_without_dispatch cobre as duas representações e isolamento. Outros usos de FileReader em envio de anexo continuam como transporte.

## CI

.github/workflows/ci.yml usa Ubuntu 24.04 em push, pull request e execução manual. O frontend exige npm ci, npm audit, typecheck, build, relatório no resumo do GitHub e smoke Playwright. O job Laravel consome a interface construída, roda composer validate --strict, instalação, composer audit, Pint e PHPUnit com --fail-on-skipped. SQL Server Developer e Redis são contêineres separados no runner. PHPUnit usa tempdb com prefixos e rollback. O smoke de Horizon usa Redis com disparos bloqueados e não certifica entrega. Reverb tem verificação local própria.

O Playwright simula a rede para cenários determinísticos. Os contratos PHPUnit exercitam rotas reais, sessão, middleware, controladores e SQL no kernel Laravel local. Apenas os provedores externos são simulados nesses contratos. Não há navegador ligado a um servidor Laravel externo nesta rodada. A carga pesada de PDF permanece no ensaio separado tests/ops/LargePdfTest.php.

## Evidência local

Em 23/12/2026 passaram npm ci (diretório temporário com os dois manifests), npm audit, typecheck, build, smoke 10/10, PHPUnit 131 testes e 1.692 asserções sem skips, Pint, composer validate --strict, composer audit --no-cache e git diff --check. API testada com PHP 8.4.28 e SQL Server local. A primeira auditoria Composer teve timeout e foi repetida sem cache com IPv4 e a cadeia de confiança local. Os totais deste parágrafo pertencem à execução local.

<a id="correcoes-ci"></a>

## Correções e evidências do CI Linux — 23/12/2026

A partir de `2f67e29`, a branch `fix/gates-pint-phpunit` recebeu as correções abaixo. O GitHub aprovou os seis jobs de [`99f2f69`](https://github.com/DesenvolvedorItWan/nexo_omnichannel/commit/99f2f69) no push e no [PR #1](https://github.com/DesenvolvedorItWan/nexo_omnichannel/pull/1).

| Falha observada | Correção | Como verificar |
|---|---|---|
| Pint apontou espaçamento em `tests/ops/p25-horizon.php` | `ecbe6bb` corrigiu a formatação | `./vendor/bin/pint --test` no backend |
| A listagem de rotas da imagem tentava abrir o SQL Server sem banco disponível | `ecbe6bb` passou a aplicar `SET DATEFORMAT ymd` ao abrir cada conexão PDO no conector SQL Server | `php artisan route:list --path=api` listou 93 rotas localmente com o banco indisponível. O teste da imagem passou no Linux. |
| Playwright encontrava dois textos de rejeição ao atualizar o catálogo HSM | `9820591` e `e176697` identificam o alerta pela função acessível e pela orientação específica de edição ou revisão | `npm run smoke` verifica a rejeição e o bloqueio do agendamento |
| A espera pelo SQL Server terminava antes do PHPUnit sem revelar a causa | `99f2f69` garante o driver Microsoft ODBC 18 no Ubuntu e registra o último erro de conexão com senha mascarada | O PHPUnit executou com SQL Server isolado e `--fail-on-skipped`. O log anterior não permite confirmar a causa exata. |

| Verificação | Push | PR |
|---|---|---|
| Frontend e Laravel | [Aprovados](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421440673) | [Aprovados](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421458886) |
| Imagem Docker | [Aprovada](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421440756) | [Aprovada](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421458695) |

No push, o [frontend](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421440673/job/158890801418) registrou 10 testes Playwright aprovados. O [backend](https://github.com/DesenvolvedorItWan/nexo_omnichannel/actions/runs/51421440673/job/158891970499) registrou 131 testes, 1.692 asserções e nenhum skip.

Os disparos estavam bloqueados. O CI não comprova entrega a clientes, homologação de provedores externos ou prontidão para produção.
