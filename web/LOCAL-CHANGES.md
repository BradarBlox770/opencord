# OpenCord: alterações locais

Esta cópia foi ajustada diretamente a partir do ZIP enviado. Nenhum repositório remoto foi clonado ou alterado.

## Corrigido

- `/app` e as rotas internas do cliente são servidos antes de carregar Composer ou conectar ao MariaDB. A interface consegue entregar o HTML mesmo quando o banco ainda não está pronto.
- `API_PROTOCOL` e `GATEWAY_ENDPOINT` acompanham o protocolo da requisição: HTTP usa `http://` e `ws://`; HTTPS usa `https://` e `wss://`.
- O script de desafio do Cloudflare que veio no HTML capturado foi removido sem apagar os scripts legítimos do cliente.
- O servidor de desenvolvimento registra somente método e caminho, sem query strings ou corpos que possam conter senhas e tokens.
- O logout revoga apenas o token da sessão atual, sem derrubar as outras sessões da conta.
- `X-Forwarded-Proto` só é confiável quando `TRUST_PROXY=true`.

## Backend ampliado

- Registro, login, logout e leitura/atualização básica da conta.
- Leitura e gravação de configurações de usuário.
- Pedidos de amizade com estados enviado/recebido, aceitação, remoção e bloqueio.
- Edição de perfil com nome, username, bio, pronomes, cor de destaque, avatar e banner. Uploads de imagem validados e guardados localmente.
- Busca de usuários e leitura de perfis públicos, incluindo servidores em comum.
- Criação, configuração, preview, exclusão e saída de servidores.
- Membros: listagem, busca, consulta, apelido, expulsão e contagem de participantes.
- Cargos: criação, edição, reordenação, exclusão, atribuição e remoção, com verificações de hierarquia e limites de permissões.
- Convites com validade/limite de usos, banimentos e sobrescritas de permissões por cargo/membro em canais.
- Criação, renomeação e exclusão de canais com verificações de permissão.
- DMs individuais e em grupo com participantes persistidos, nome/ícone de grupo e gerenciamento de participantes.
- Fechamento de DM por usuário, sem apagar o histórico do outro participante; reabertura de DM individual existente.
- Paginação de mensagens com `before`, `after` e `around`, além de envio, edição e exclusão das próprias mensagens.
- Verificação de acesso a canais privados e associação a servidores.
- Retorno vazio para `/api/v9/experiments` e descarte de telemetria em `/api/v9/science`, sem dependência do banco.

## Banco de dados

O `migrations/schema.sql` atualizado já inclui as novas tabelas e o indicador de DM oculto por usuário. Para uma instalação antiga, aplicar as migrações em ordem:

```sh
mariadb -u SEU_USUARIO -p opencord < migrations/002_chat_features.sql
mariadb -u SEU_USUARIO -p opencord < migrations/003_community_features.sql
```

## Testes realizados neste ambiente

- Sintaxe PHP: todos os arquivos PHP passaram em `php -l`.
- Gateway: `node --check` e `npm test` passaram (4 testes).
- Bundle principal do cliente: passou em `node --check`.
- `/`, `/app`, `/login`, `/channels/@me` e `/settings`: respostas HTTP esperadas verificadas.
- `/api/v9/experiments`: HTTP 200 com estrutura vazia compatível com o bootstrap do cliente.
- `/api/v9/science`: HTTP 204 para descarte de telemetria.
- HTML de `/app`: 713 referências únicas a assets verificadas, nenhuma ausente; placeholders de host e script do Cloudflare não permanecem.
- A configuração gerada localmente contém `API_PROTOCOL=http:` e `GATEWAY_ENDPOINT=ws://...`.

A integração com MariaDB não pôde ser executada neste ambiente de teste porque ele não tem `pdo_mysql` nem servidor MariaDB. Portanto, as operações de banco precisam ser testadas no ambiente onde o MariaDB e as extensões PHP estiverem instalados.

## Limites conhecidos

O Gateway WebSocket já existe e cobre sessão, heartbeat, resume, presença em memória, chunks de membros e eventos de mensagens por polling. Ainda faltam voz/RTC, typing, sincronização completa de leitura/notificações e eventos em tempo real para todas as mutações de guilds, canais, membros, cargos e convites. Também faltam uploads gerais de anexos, reações, threads, comandos/interações, billing e outras APIs modernas do cliente. A compatibilidade integral com todos os fluxos do Discord não foi validada.
