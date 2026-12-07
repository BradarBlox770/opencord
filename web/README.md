# OpenCord

OpenCord is a local-first PHP/MariaDB private-host backend foundation paired with the supplied Discord Web client snapshot. It serves the included client and implements a growing subset of the `/api/v9` HTTP API.

## Included client

- `app/index.html` is the supplied Web client HTML.
- `assets/` contains the downloaded JavaScript and CSS bundles (713 files in this snapshot).
- `app.php` adapts the client host, application title, API protocol, and Gateway URL to the current request.
- The client shell and static assets are served independently of the database. A missing database therefore no longer prevents `/app` from returning its HTML.
- External media and third-party services remain external; they are not mirrored by this project.

## Requirements

- PHP 8.2+
- MariaDB 10.5+
- Composer
- PHP extensions: PDO MySQL (`pdo_mysql`), OpenSSL, JSON, and mbstring

## Setup

1. Create a MariaDB database and user.
2. For a new database, import `migrations/schema.sql`.
3. For a database created with an earlier OpenCord version, also import `migrations/002_chat_features.sql` to add DM membership, account settings, and relationship tables.
4. Run `composer install` if dependencies are not already present.
5. Copy `.env.example` to `.env`.
6. Set `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and a long random `APP_KEY`.
7. When using local HTTP, set `APP_URL=http://127.0.0.1:8080` and `SESSION_SECURE=false`. Set `SESSION_SECURE=true` when serving over HTTPS. Behind a reverse proxy, set `TRUST_PROXY=true` only when the proxy is trusted and sets `X-Forwarded-Proto` correctly.
8. Point the production web server document root to `public/`. The included `public/.htaccess` supports Apache with `mod_rewrite`.

For PHP's local development server, run this from the project root:

```sh
php -S 0.0.0.0:8080 -t ./public ./router.php
```

Then open `http://127.0.0.1:8080/app`. The browser client automatically uses `http://` and `ws://` on an HTTP origin, and `https://` and `wss://` on an HTTPS origin.

The hashed client bundles live in the project-level `assets/` directory. `public/index.php` serves only files resolved inside that directory, so the rest of the project root is not exposed as the document root.

## Implemented HTTP API

The current implementation covers the following core routes:

- Authentication: `POST /api/v9/auth/login`, `POST /api/v9/auth/register`, `POST /api/v9/auth/logout`.
- Account: `GET /api/v9/users/@me`, `PATCH /api/v9/users/@me`, `POST /api/v9/users/@me/delete`.
- Account settings: `GET` and `PATCH /api/v9/users/@me/settings`.
- Relationships: `GET /api/v9/users/@me/relationships`, `PUT` and `DELETE /api/v9/users/@me/relationships/{user_id}`.
- Guilds: `GET /api/v9/users/@me/guilds`, `POST /api/v9/guilds`, `GET` and `PATCH /api/v9/guilds/{guild_id}`, `POST /api/v9/guilds/{guild_id}/delete` (client owner flow) and `DELETE /api/v9/guilds/{guild_id}`, `DELETE /api/v9/users/@me/guilds/{guild_id}`, and `GET`/`POST /api/v9/guilds/{guild_id}/channels`.
- Direct messages: `GET` and `POST /api/v9/users/@me/channels`, `GET /api/v9/users/@me/dms/{recipient_id}`, `POST /api/v9/users/@me/channels/bulk-leave`, and `DELETE /api/v9/channels/{channel_id}` to hide a DM locally without deleting the other participant's conversation.
- Channels and messages: `GET`, `PATCH`, and `DELETE /api/v9/channels/{channel_id}`, `GET` and `POST /api/v9/channels/{channel_id}/messages`, `PATCH` and `DELETE /api/v9/channels/{channel_id}/messages/{message_id}`.
- Client bootstrap: `GET /api/v9/experiments` returns an empty experiment set; `POST /api/v9/science` accepts and discards telemetry.
- Gateway discovery: `GET /api/v9/gateway`.

This is not full Discord API compatibility. The client snapshot references many additional systems, including roles, permissions, uploads, search, moderation, billing, application commands, and voice. They still need to be implemented and tested against the client before those areas can be considered functional.

## Gateway and real-time events

The client is configured to connect to `/gateway`. This project currently provides Gateway discovery but **does not yet run a persistent WebSocket Gateway**. REST message writes persist in MariaDB, but real-time message delivery, presence, typing, heartbeats, reconnect/resume, and dispatch events are not available yet. Voice is also not implemented.

## Storage and cryptographic keys

S3 environment variables are provided for a future object-storage integration. No bucket client is wired yet. The uploaded archive did not include `PrivateNut.pem` or `public_key.pem`; project-owned keys must be generated if a future feature requires them. Do not invent or reuse third-party private keys.

## Route organization

HTTP endpoint handlers are in `routes/`. Reusable services and infrastructure are in `classes/opencord/`. Database setup is in `migrations/`.
