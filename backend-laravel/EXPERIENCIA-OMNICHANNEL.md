# Mesa, histórico e Webchat do NEXO

## Uso no navegador

A mesa foi desenhada para desktop. Selecione o canal na barra superior da lista. Combine serviço e situação com o período de abertura, a campanha e, na supervisão, o agente em **Filtros**. **Salvar filtros** grava uma visualização pessoal na unidade atual. Os contadores de canal consideram a busca e os demais filtros. As datas incluem os dois extremos no horário de Belém. O histórico administrativo também inclui protocolos fechados.

Na conversa, a coluna esquerda alterna entre contatos. A direita mostra protocolo, serviço, dados de campanha e ações permitidas. A mesa guarda o rascunho em memória por contexto do atendimento e separa notas internas de respostas. **Ctrl + Enter** envia o conteúdo do editor. Acessos de agente e supervisor continuam sujeitos à distribuição, ao serviço e à conta. As consultas de histórico operacional só incluem protocolos anteriores encerrados com o mesmo vínculo de origem e resultado em serviço permitido. O arquivo administrativo mantém a separação por protocolo e unidade.

| Canal | O que o operador vê |
| --- | --- |
| WhatsApp | Linha de origem, anexos, estado da mensagem e campanha, lote e modelo quando registrados. A interface consome a atribuição existente em [Atribuição HSM](ATRIBUICAO-HSM.md). |
| Instagram | Conta, anexos, nome e usuário quando disponíveis. A leitura depende de evento com ID de mensagem, remetente e destinatário correspondentes. |
| Webchat | Site, texto e anexos. A publicação local não confirma leitura pelo cliente. |

O worker da fila `media` consulta o perfil do Instagram após a entrada assinada, quando há token, canal utilizável e `NEXO_ALLOW_DISPATCH` habilitado. O cache usa o vínculo de origem por até 24 h, com espera de 15 min em caso de indisponibilidade. O nome retornado só substitui o nome genérico na apresentação. O atendimento continua mesmo sem permissões de perfil.

### Respostas rápidas

Em **Respostas rápidas**, escreva uma resposta por linha. Use o nome do serviço cadastrado. A comparação ignora maiúsculas e minúsculas. Uma resposta sem prefixo vale para todos. O asterisco libera o serviço ou o canal correspondente. O servidor leva em conta os serviços permitidos. O editor filtra o canal e insere a resposta para revisão.

~~~text
Olá, {nome}! Como posso ajudar?
[Comercial|WhatsApp] Qual o melhor dia para visitar o decorado?
[CX|*] Você pode confirmar o nome do empreendimento?
[*|Instagram] Vou enviar as imagens por aqui.
~~~

## Publicação do Webchat

Copie o trecho do painel de canais para a página do site autorizado. Use o domínio público HTTPS do NEXO, o ID do conector e a unidade da conta. O endereço autorizado no canal deve coincidir com a origem do site, incluindo a porta quando existir.

~~~html
<script src="https://nexo.exemplo.com/nexo/chat.js"
        data-unit="UNIDADE" data-channel="CONECTOR"
        data-title="Leal Moreira" data-welcome="Olá! Como podemos ajudar?"
        data-color="#00694e" data-position="right" data-session="tab"></script>
~~~

- A cor aceita seis dígitos hexadecimais. A posição aceita `left` ou `right`.
- A sessão padrão depende da aba. `data-session="local"` permite retomar a conversa no mesmo navegador, inclusive após fechar a aba. Reserve esta opção a dispositivos privados. O navegador mantém um identificador e o prazo de 24 horas. A opção de esquecer remove o identificador local e preserva os registros na empresa. O prazo é local, sem revogação do identificador no servidor.
- Configure `NEXO_REALTIME=true`, `NEXO_WS_URL=wss://...` e `REVERB_ALLOWED_ORIGINS` com os hosts explícitos do NEXO e dos sites autorizados. Configure a aplicação Reverb e o proxy WebSocket. O site deve permitir o script, as conexões HTTPS e WSS e a mídia do NEXO na sua política de conteúdo.
- O Reverb transmite apenas um aviso de atualização em tópico privado por origem e sessão. A API valida o canal e a origem a cada consulta e autorização. O widget recupera páginas de 20 mensagens com cursor e última mensagem conhecida. Se a ordem mudar, recarrega o histórico. Links de mídia usam o domínio do NEXO.
- Sem conexão em tempo real, a consulta ocorre a cada 5 s enquanto o painel está visível. Com Reverb, o widget também confere o histórico a cada 45 s. A reconexão usa esperas crescentes de até 30 s. Em caso de falha de envio, repetir a mesma mensagem conserva o ID do evento enquanto a página permanecer aberta.

## Verificação local

Use a configuração isolada de testes SQL Server do projeto. Rode PHPUnit e Pint no backend e os scripts de tipagem e build na raiz. Os testes visuais precisam do Chrome e de `playwright-core` disponível ao Node de desenvolvimento. Execute a partir de `backend-laravel` com o NEXO local aberto na porta 8184 ou defina `NEXO_UI_URL`.

~~~powershell
node tests/ui/desk.cjs
node tests/ui/widget.cjs
$env:NEXO_REVERB_TEST = '1'
node tests/ui/widget.cjs
~~~

O teste opcional precisa de Reverb local ativo, PHP 8.4 no PATH ou em `PHP_BINARY` e configuração local correspondente. O PHP de teste autoriza um vínculo aleatório e emite um aviso real. O Chrome usa mensagens fictícias. `NEXO_CAPTURE=1` grava capturas na pasta de execução. A suíte de API simula a Meta. A validação no domínio de produção e com as contas reais depende da instalação e das permissões externas.
