# Homologação do NEXO

## Verificação de uma cópia limpa

1. Execute a instalação e os testes do [README](README.md) com SQL Server exclusivo de desenvolvimento. Confira os códigos de saída de npm, Composer, Pint e PHPUnit.
2. Confira se `git status --short` continua vazio após gerar os arquivos locais. Não inclua bancos, tokens, chaves ou arquivos de clientes.
3. Execute na raiz os comandos abaixo em um host Docker com Bash. O teste de inicialização usa uma chave descartável e não exige acesso a canais externos.

```sh
docker build -t nexo-local .
docker run -d --name nexo-check -p 127.0.0.1:8184:80 \
  -e APP_KEY="base64:$(openssl rand -base64 32)" \
  -e SESSION_DRIVER=array -e CACHE_STORE=array -e QUEUE_CONNECTION=sync nexo-local
curl --retry 15 --retry-connrefused --retry-delay 2 -fsS http://127.0.0.1:8184/up
curl -fsS http://127.0.0.1:8184/
docker logs nexo-check
docker rm -f nexo-check
```

## Antes da liberação

- Valide em Linux a persistência do Redis, a execução das filas no Horizon e o recebimento de eventos pelo Reverb.
- Confira o acesso de administrador, supervisor e agente em duas empresas e serviços distintos.
- Use apenas contas de homologação para Entra ID, WhatsApp, Instagram, Webchat, CV CRM, Sienge e Dialogflow. Mantenha disparos e campanhas desativados até autorização específica.
- Registre a revisão do Git, o ambiente, o resultado e as falhas sem dados pessoais ou segredos. Não confunda o teste de inicialização da imagem com a homologação dos canais.
