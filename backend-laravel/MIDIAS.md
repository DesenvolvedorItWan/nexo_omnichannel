# Mídia de atendimento

## Implantação e compatibilidade

1. Faça backup do SQL Server e preserve APP_KEY. Aplique as migrations até 2026_12_19_000008_media_binding. A tabela nexo_media recebe colunas opcionais de mensagem, vínculo de origem, tamanho e origem. Arquivos legados continuam legíveis com a assinatura e a conferência de unidade, contato e protocolo.
2. Atualize o front e reinicie o Horizon para consumir a fila media. Sem Horizon, use php artisan queue:work --queue=media --tries=1 --timeout=45 com a mesma conexão do servidor. Monitore a fila. Um worker parado mantém anexos pendentes e pode perder URLs temporárias.
3. Para cada unidade, execute php artisan nexo:media-webchat UNIDADE para contar possíveis imagens antigas. Acrescente --apply para converter cada registro validado em uma transação. O comando é idempotente, ignora origens ambíguas e substitui o data URI por referência após criptografar. A leitura retroativa aceita apenas imagens raster válidas. URLs antigas da Meta não são reconstruídas.
4. Para voltar, interrompa os workers e restaure código e backup compatíveis. O down remove somente colunas novas, não recria data URIs. Um front antigo pode não entender anexos múltiplos. Não descarte a chave de criptografia.

## Comportamento

- WhatsApp busca a referência pelo ID de mídia e pelo número de origem. Reconsulta uma vez após falha HTTP na URL de download. Confere hash quando disponível.
- Instagram usa a URL temporária recebida, sem token no CDN. Processa até dez anexos por evento. O envio usa URL assinada em origem HTTPS pública e aceita imagem, áudio e vídeo. PDF recebido é aceito quando fornecido como arquivo. Compartilhamentos e tipos sem suporte ficam bloqueados.
- Webchat aceita até 3 MiB por envio do visitante. O compositor do agente limita a 5 MiB. O servidor limita imagens a 5 MiB e 24 megapixels e demais mídias a 6 MiB. Formatos aceitos pelo armazenamento incluem JPEG, PNG, WebP, PDF, MP3, OGG, M4A e MP4. A reprodução depende do codec do navegador e o envio depende das regras do provedor.
- A mensagem guarda metadados e referências, sem URL de provedor nos anexos. Cada parte tem estado pending, ready, blocked ou unavailable. A entrega da mensagem é independente do resultado do arquivo. O histórico respeita o acesso atual do operador.

## Segurança e limites

O job é criptografado e passa a consultar credenciais somente no worker. Valida origem antes e depois do download, restringe HTTPS aos hosts permitidos, recusa redirecionamentos e limita a leitura em blocos. O log de falha da aplicação contém identificador interno, posição e estado. Configure também proxy, APM e servidor para omitir query strings, corpos e cabeçalhos sensíveis.

A fronteira UploadScanner exige varredura de novos arquivos em produção e rejeita o upload quando a verificação está indisponível. Veja a [política operacional](SEGURANCA-OPERACIONAL.md). A integração por comando ainda exige homologação com ClamAV instalado. Aplicamos lista de tipos por conteúdo, conferência do MIME declarado, nomes gerados, armazenamento criptografado fora da raiz pública, PDF somente como download, nosniff e CSP sandbox. HTML e SVG não são formatos aceitos. Essas medidas não detectam todo malware em PDFs ou contêineres válidos. Mantenha proteção de endpoint e valide as assinaturas do scanner antes da liberação.

A rota assinada é uma autorização temporária de posse, válida por 15 minutos. Não compartilhe links. A unidade e o arquivo integram a assinatura. O backend confere o vínculo com a mensagem ao gerar e servir arquivos novos. Não há revogação individual do link antes do vencimento por simples logout.
