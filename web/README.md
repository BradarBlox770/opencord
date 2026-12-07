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
3. For a database created with an earlier OpenCord version, import the migrations in order: `migrations/002_chat_features.sql`, `migrations/003_community_features.sql`, then `migrations/004_relationship_nicknames.sql`. The third migration adds profile metadata, guild metadata, roles, role assignments, invites, bans, and channel permission overwrites. The fourth adds per-relationship nicknames.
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
- Relationships: `GET /api/v9/users/@me/relationships`, `PUT`, `PATCH`, and `DELETE /api/v9/users/@me/relationships/{user_id}`, `DELETE /api/v9/users/@me/relationships` for clearing incoming requests, plus `POST /api/v9/users/@me/relationships`. Friend requests accept the original client's `username`/`discriminator` payload as well as a numeric user ID. Relationship states include friend, blocked, incoming request, and outgoing request; relationship nicknames are persisted.
- Profiles and user discovery: `GET /api/v9/users/{user_id}`, `GET /api/v9/users/{user_id}/profile`, `GET/PATCH /api/v9/users/@me/profile`, and `GET /api/v9/users/search`. Account editing supports display name, username, bio, pronouns, accent color, avatar, and banner. Image data URIs are validated and stored locally (8 MB per image).
- Guilds and communities: `GET /api/v9/users/@me/guilds`, `POST /api/v9/guilds`, `GET`/`PATCH /api/v9/guilds/{guild_id}`, `GET /api/v9/guilds/{guild_id}/preview`, both owner deletion routes, and `DELETE /api/v9/users/@me/guilds/{guild_id}`. Guild settings include name, description, icon, locale, verification level, notifications, and content filter.
- Members and moderation: `GET /api/v9/guilds/{guild_id}/members`, `GET /api/v9/guilds/{guild_id}/members/search`, member lookup/update/kick routes, plus guild ban list/add/remove routes. Member results include nicknames and role IDs.
- Roles and permissions: `GET`/`POST /api/v9/guilds/{guild_id}/roles`, `PATCH` for role-position batches and individual roles, `DELETE` for individual roles, member role assignment/removal, and channel permission-overwrite `PUT`/`DELETE` routes. The implementation covers common permission bitfields and role/member overwrites; Discord's entire permission and hierarchy model is not yet reproduced.
- Invites: `POST /api/v9/guilds/{guild_id}/invites`, `POST /api/v9/channels/{channel_id}/invites`, `GET /api/v9/guilds/{guild_id}/invites`, and `GET`/`POST`/`DELETE /api/v9/invites/{code}`. Invite expiration and usage limits are stored in MariaDB.
- Server channels: `GET`/`POST /api/v9/guilds/{guild_id}/channels`, and `GET`/`PATCH`/`DELETE /api/v9/channels/{channel_id}`. Text, voice, category, and announcement channel types can be created; channel visibility and message-send permissions are checked.
- Direct messages and groups: `GET` and `POST /api/v9/users/@me/channels`, `GET /api/v9/users/@me/dms/{recipient_id}`, `POST /api/v9/users/@me/channels/bulk-leave`, participant add/remove routes for group DMs, and `DELETE /api/v9/channels/{channel_id}` to hide a DM locally without deleting the other participant's conversation. Group DMs support up to 10 total participants and editable names/icons.
- Channels and messages: `GET`, `PATCH`, and `DELETE /api/v9/channels/{channel_id}`, `GET` and `POST /api/v9/channels/{channel_id}/messages`, `PATCH` and `DELETE /api/v9/channels/{channel_id}/messages/{message_id}`.
- Client bootstrap: `GET /api/v9/experiments` returns an empty experiment set; `POST /api/v9/science` accepts and discards telemetry.
- Gateway discovery: `GET /api/v9/gateway`.

This is not full Discord API compatibility. The routes above cover a practical subset of the client, but the implementation still needs end-to-end verification against the exact bundled client. General message attachments, full message search, reactions, threads, application commands/interactions, billing, voice/RTC, and several advanced moderation and permission flows are not implemented as complete subsystems.

## Gateway and real-time events

The client is configured to connect to the separate Node.js Gateway. Configure `GATEWAY_URL` in `.env` to the Gateway's public URL (for example `ws://127.0.0.1:3001/gateway` for local development), then run the service described in `../gateway/README.md`. The Gateway implements HELLO/IDENTIFY/READY, heartbeat, RESUME, presence propagation (including activities from Presence Update payloads), friend-presence catch-up on login, multi-device status aggregation, guild membership polling with `GUILD_CREATE`/`GUILD_DELETE`, guild member chunks, and polling-based `MESSAGE_CREATE`, `MESSAGE_UPDATE`, and `MESSAGE_DELETE` dispatches. The PHP backend and Gateway must share the same database. Voice/RTC, the local desktop RPC-over-IPC server, Activity subscription/join metadata endpoints, and many other Gateway event families are not implemented as complete subsystems.

## Storage and cryptographic keys

S3 environment variables are provided for a future object-storage integration. No bucket client is wired yet; profile and guild images currently use local `web/storage/media/` storage and are served through the PHP host. The uploaded archive did not include `PrivateNut.pem` or `public_key.pem`; project-owned keys must be generated if a future feature requires them. Do not invent or reuse third-party private keys.

## Route organization

HTTP endpoint handlers are in `routes/`. Reusable services and infrastructure are in `classes/opencord/`. Database setup is in `migrations/`.


## API diagnostics

OpenCord includes an early-loading client-side API tracer for diagnosing missing or incomplete endpoints in the original web client.

- It instruments `fetch` and `XMLHttpRequest` requests under `/api/`.
- It records method, path, query parameters, JSON/form parameters, HTTP status, duration, and a short response/error summary.
- HTTP 404 responses are marked `API_NOT_FOUND`; other 4xx/5xx responses are marked `API_ERROR`.
- Empty response bodies and empty friends/server collections are highlighted as warnings.
- A floating **OpenCord API Trace** panel appears in the lower-right corner. Logs are retained in browser local storage (up to 120 entries) and can be copied or cleared.
- Sensitive fields such as authorization, tokens, passwords, email, cookies, sessions, secrets, and MFA codes are redacted before logging.
- Unknown API routes are also written to the PHP error log with method, path, and sanitized query parameters.

Set `API_DEBUG=false` in `.env` to disable the tracer. The tracer only observes requests; it does not change the original Discord client payloads or silently implement missing APIs.


### API compatibility additions

Run `migrations/005_reactions_gateway_events.sql` after migrations 003 and 004 on existing installations. Fresh installations using `migrations/schema.sql` already include these tables. The additions cover the documented channel typing, message pin, and message reaction routes, and use a small database outbox so the Gateway can deliver the corresponding documented dispatch events. `/api/status` is a public health endpoint; set `MAINTENANCE_MODE=true` and optionally `MAINTENANCE_MESSAGE` in `.env` to report maintenance mode.


## Extended Discord client resources

After migrations `003`, `004`, and `005`, apply `migrations/006_client_api_features.sql`.
This migration adds persistent notes, read states, mentions, message attachments/embeds,
threads, polls, scheduled messages/events, emojis, stickers, webhooks, audit logs,
auto-moderation rules, onboarding, stage instances, soundboard entries, and guild
application-command records. These are real persisted resources, not placeholder
responses. Unsupported Discord infrastructure such as external voice RTC relays and
third-party OAuth providers is not emulated by these endpoints.

Nitro is deliberately operator-managed and has no checkout, payment, billing, Orb,
mission, or Orb-store implementation. Grant it directly in MariaDB:

```sql
UPDATE users SET is_nitro = 1, nitro = 'Basic', nitro_since = NOW() WHERE id = 123;
UPDATE users SET is_nitro = 1, nitro = 'Classic', nitro_since = NOW() WHERE id = 123;
UPDATE users SET is_nitro = 1, nitro = 'Full', nitro_since = NOW() WHERE id = 123;
UPDATE users SET is_nitro = 0, nitro = NULL, nitro_since = NULL WHERE id = 123;
```

The user payload exposes Discord's `premium_type` and `premium_since` fields. `Basic`,
`Classic`, and `Full` map to premium types `3`, `1`, and `2` respectively.


### Advanced profiles and operator-managed Nitro

Run `migrations/007_advanced_user_profiles.sql` after migration 006. Profile edits support avatar/banner uploads, global name, username, bio, pronouns, accent color, two-color profile themes, profile effect/frame metadata, avatar decoration metadata, display-name styles, primary server identity, and custom status. Profile cosmetic metadata is stored as JSON and is not connected to a store or purchase flow.

Nitro is assigned directly in `users`; no billing, checkout, payment, Orbs, quest, or Orbs-store APIs are provided:

```sql
UPDATE users SET is_nitro = 1, nitro = 'Basic', nitro_since = NOW() WHERE id = 123;
```

Accepted `nitro` values are `Basic`, `Classic`, and `Full`. Set `is_nitro = 0` to remove Nitro.
