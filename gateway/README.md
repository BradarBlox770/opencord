# OpenCord Gateway

Servidor Gateway WebSocket separado para o OpenCord. Ele foi escrito em Node.js, usa a biblioteca `ws` para WebSockets e conecta diretamente ao mesmo banco MariaDB/MySQL usado pelo backend PHP.

O alvo deste repositório é o cliente web incluído no snapshot local do OpenCord: Gateway API v9, rota `/gateway`, `encoding=json` e transporte contínuo `zlib-stream` usado pelo navegador.

> **Estado do projeto:** núcleo de login/chat em tempo real implementado e coberto por testes locais. Isto ainda não é uma implementação integral de todos os subsistemas do Discord. Veja [Limites conhecidos](#limites-conhecidos).

## O que está implementado

- `HELLO` (`OP 10`) com intervalo de heartbeat.
- `IDENTIFY` (`OP 2`) autenticando o token do usuário pela tabela `auth_tokens` do OpenCord. O token recebido é convertido em SHA-256 hexadecimal, igual ao backend PHP.
- `READY`, `GUILD_CREATE` e `READY_SUPPLEMENTAL`, com usuários, guilds, canais, membros, DMs, relacionamentos e configurações disponíveis no banco.
- Heartbeat normal (`OP 1`) e QOS heartbeat (`OP 40`), respondidos com `HEARTBEAT_ACK` (`OP 11`).
- `RESUME` (`OP 6`), `INVALID_SESSION` (`OP 9`), histórico limitado de dispatches e retomada dentro da janela configurada.
- `PRESENCE_UPDATE` (`OP 3`) com propagação para amigos e usuários que compartilham guilds.
- `REQUEST_GUILD_MEMBERS` (`OP 8`) e resposta `GUILD_MEMBERS_CHUNK`, com filtros por IDs, busca por prefixo de username, nonce e presenças online quando solicitadas.
- `REQUEST_SOUNDBOARD_SOUNDS` (`OP 31`) consulta sons persistidos de cada guild e responde `SOUNDBOARD_SOUNDS`.
- `REQUEST_CHANNEL_INFO` (`OP 43`) consulta os campos solicitados de canais de voz e responde `CHANNEL_INFO` com status e horário de início da sessão de voz.
- Assinaturas de guild (`OP 14` e `OP 37`) aceitas para o fluxo básico, já que os membros da guild são enviados no `GUILD_CREATE`.
- Publicação de `MESSAGE_CREATE`, `MESSAGE_UPDATE` e `MESSAGE_DELETE` observando a tabela `messages`. Isso permite que mensagens inseridas pelo backend REST PHP cheguem aos clientes conectados sem acoplar o PHP ao processo Node.
- Compressão `zlib-stream` persistente por conexão, com `Z_SYNC_FLUSH` entre pacotes, compatível com o modo escolhido pelo cliente web capturado.
- Endpoint HTTP `/health` e limites configuráveis de conexões e payloads.

## Requisitos

- Node.js 18.18 ou mais recente.
- MariaDB/MySQL com as migrações do OpenCord aplicadas.
- Acesso ao mesmo banco configurado no `.env` do OpenCord.

## Instalação no Termux

```sh
pkg update
pkg install nodejs-lts unzip
unzip opencord-gateway.zip
cd opencord-gateway
cp .env.example .env
nano .env
npm install
npm test
npm start
```

Se `nodejs-lts` não estiver disponível no repositório do Termux, instale o pacote `nodejs`.

Edite o `.env` do Gateway para usar os mesmos dados de banco que o OpenCord PHP:

```dotenv
HOST=127.0.0.1
PORT=3001
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=opencord
DB_USERNAME=SEU_USUARIO_DO_BANCO
DB_PASSWORD=SUA_SENHA_DO_BANCO
ALLOWED_ORIGINS=http://localhost:8080
```

Ajuste o `ALLOWED_ORIGINS` para a origem exata de onde o site é servido. Durante desenvolvimento local, `*` também é aceito, mas não é recomendado em uma instalação exposta à internet.

O serviço fica disponível em:

- `http://127.0.0.1:3001/health`
- `ws://127.0.0.1:3001/gateway?encoding=json&v=9&compress=zlib-stream`

O Gateway usa uma porta própria. Não tente iniciar PHP e Node na mesma porta.

## Conectar o cliente do OpenCord

O `web/app.php` já lê `GATEWAY_URL` do `.env` do PHP e injeta o endereço no cliente original. Não é necessário editar o HTML nem modificar os bundles do Discord Web.

No arquivo `web/.env`, configure a URL do Gateway:

```dotenv
GATEWAY_URL=ws://127.0.0.1:3001/gateway
```

Para um site HTTPS, use `wss://` no endereço público do Gateway. Abra novamente `/app` e confira no DevTools > Network > WS se a conexão `/gateway?encoding=json&v=9&compress=zlib-stream` recebe status `101 Switching Protocols`.

### Usar um domínio HTTPS com Nginx

Em produção, mantenha o Gateway ouvindo apenas em `127.0.0.1` e encaminhe `/gateway` pelo Nginx. Dentro do bloco `server` do site:

```nginx
location /gateway {
    proxy_pass http://127.0.0.1:3001;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "Upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
}
```

Nesse cenário, use no `.env` do OpenCord `GATEWAY_URL=wss://SEU_DOMINIO/gateway`. Configure `ALLOWED_ORIGINS` no Gateway com a origem HTTPS do site, por exemplo `https://chat.exemplo.com`.

## Configuração

| Variável | Padrão | Descrição |
|---|---:|---|
| `HOST` | `127.0.0.1` | Interface de escuta. |
| `PORT` | `3001` | Porta HTTP/WebSocket. |
| `GATEWAY_VERSION` | `9` | Versão da API Gateway. |
| `HEARTBEAT_INTERVAL` | `30000` | Intervalo do heartbeat em ms. |
| `SESSION_TTL_MS` | `60000` | Janela para retomar uma sessão desconectada. |
| `SESSION_HISTORY_LIMIT` | `2000` | Dispatches mantidos para resume. |
| `MESSAGE_POLL_INTERVAL_MS` | `1000` | Frequência da leitura de novas alterações em `messages`. |
| `MESSAGE_SNAPSHOT_LIMIT` | `1000` | Quantidade máxima de mensagens acompanhadas. |
| `MAX_CONNECTIONS` | `500` | Limite de sockets simultâneos. |
| `MAX_PAYLOAD_BYTES` | `1048576` | Tamanho máximo de cada mensagem recebida. |
| `ALLOWED_ORIGINS` | `*` | Origens permitidas, separadas por vírgula. |

## Testes

```sh
npm test
```

Os testes exercitam o protocolo com sockets simulados e usam o zlib nativo do Node. Para iniciar o servidor real, é necessário executar `npm install`, pois `ws`, `mysql2` e `dotenv` são dependências externas.

## Limites conhecidos

A compatibilidade cobre o fluxo de login, bootstrap de guilds/DMs, sessões, presença, mensagens e alguns pedidos de metadados de voz/soundboard. Ainda não estão implementados como subsistemas completos:

- Voz, RTC, chamadas e compartilhamento de tela/stream.
- Execução de interações de aplicações/bots e recursos avançados de atividades. A leitura da soundboard de guild e seus requests já existe, mas envio de áudio/RTP não é transportado pelo Gateway.
- Todos os eventos de mutação de guilds, canais, membros, cargos, convites, threads e permissões em tempo real.
- Todos os modos de carregamento lazy e paginação de membros de guilds grandes.
- Persistência completa de presença, status de dispositivo e atividades entre reinícios.
- Eventos de digitação e sincronização completa de leitura/notificações.

As alterações de mensagens são descobertas por polling do banco, com atraso típico próximo de `MESSAGE_POLL_INTERVAL_MS`. Para uma implantação de alta escala, o polling deve ser substituído por uma fila/event bus compartilhado pelo backend PHP e pelo Gateway. O servidor não retransmite mídia de voz, vídeo ou compartilhamento de tela.

## Estrutura

```text
opencord-gateway/
├── src/
│   ├── config.js
│   ├── database.js
│   ├── gateway.js
│   ├── http-server.js
│   ├── index.js
│   ├── logger.js
│   └── transport.js
├── test/
│   └── gateway.test.js
├── .env.example
├── .gitignore
├── package.json
└── README.md
```


Voice safety: voice joins require effective `VIEW_CHANNEL` and `CONNECT` permissions, including category/channel overwrites. A stale device disconnect cannot clear a newer device's voice state.
