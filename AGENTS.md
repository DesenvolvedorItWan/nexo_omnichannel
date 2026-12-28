# NEXO Omnichannel — preservação da interface ITWAN

Estas instruções valem para todo o repositório e para qualquer tarefa de desenvolvimento.

## Regra principal

Preserve o layout e o design atuais do NEXO. Só faça uma alteração visual quando o usuário a solicitar explicitamente. Nesse caso, limite a mudança às telas, aos componentes e aos aspectos que ele especificou.

## Como aplicar a regra

- Em correções, refatorações, integrações, atualizações de dependências e melhorias de segurança ou desempenho, mantenha a aparência e a navegação existentes.
- Preserve a posição, a ordem e as dimensões dos elementos, os espaçamentos, a tipografia, as cores, os ícones, as marcas, as animações e os estados de interação. Mantenha os menus, as abas e o comportamento responsivo.
- Ao adicionar uma funcionalidade que exija controles novos, reutilize os componentes e estilos da ITWAN já presentes na tela. Não reorganize os elementos existentes por iniciativa própria.
- Se a tarefa exigir uma mudança visual que o usuário não pediu, explique o impacto e peça autorização antes de fazê-la. Continue as partes independentes da tarefa.
- Não faça ajustes estéticos incidentais nem reverta alterações locais do usuário.

## Verificação antes da entrega

Revise o diff em busca de mudanças visuais involuntárias, inclusive em estilos globais e componentes compartilhados. Quando a tarefa puder afetar a interface, compare as telas antes e depois nas mesmas dimensões e execute os testes visuais pertinentes. Corrija regressões antes de entregar e informe o que não foi possível verificar.
