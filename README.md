# OpenCord

OpenCord is a Discord-compatible private-host project built around the supplied Discord Web client snapshot. The original web client is retained; OpenCord provides the PHP/MariaDB HTTP API and a separate Node.js WebSocket Gateway.

## Why I made this
literally vibecoded cuz I work on KORVEX duh
some code is vibecoded while some i made myself

I wanted to make Discord run locally on my phone, so yeah

this is not anywhere near finished. dont think about when its going to be finished.
I will fix STUFF like SQL injection and xss and other vulns Codex forgot to patch.

this was more of an experience. if you want to use it, Find out How to use it.
im too lazy to make a guide.

## Project layout

- `web/`: PHP 8.2 backend, original web client, API routes, database migrations, and media storage.
- `gateway/`: Node.js Gateway service for sessions, presence, guild/member bootstrap, resume, activity propagation, friend-presence catch-up, multi-device presence, guild membership synchronization, soundboard requests, voice channel metadata requests, and real-time message dispatches.
- `docs/API-COVERAGE.md`: route inventory, client-bundle observations, implemented compatibility contracts, and known gaps.

## Backend coverage

The backend currently registers 211 PHP API routes across authentication, account/profile management, relationships, guilds, channels, members, roles, permissions, invites, bans, DMs, messages, reactions, pins, threads, polls, scheduled messages, webhooks, moderation, and application-command management.

Route registration is not the same as complete API parity. The compatibility inventory distinguishes implemented behavior from partial contracts and unimplemented client features. The original client bundles were inspected to verify important route shapes, including guild-scoped message search, ban search, message pins, and attachment upload negotiation.

## Gateway coverage

The Gateway implements JSON and zlib-stream transports, identify/resume, heartbeat handling, READY/GUILD_CREATE bootstrap, relationship bootstrap, presence and activity updates, voice-state updates, member requests, message dispatches, and synchronization of guild membership changes. It does not yet implement every opcode or every event used by the original client. Voice metadata is not a substitute for an RTC media relay. See the compatibility inventory for the outstanding opcode and event families.

## Explicit scope exclusions

Billing, subscriptions, payment sources, checkout, Nitro purchases, Orbs, quests, and related purchase/reward systems are intentionally excluded. Nitro is operator-managed in the `users` table using `is_nitro`, `nitro`, and `nitro_since`; the backend does not implement payment or subscription flows.

## Setup and verification

Follow `web/README.md` to configure PHP and MariaDB, apply migrations, and serve the site. Follow `gateway/README.md` to configure and run the WebSocket service. The PHP backend and Gateway must use the same MariaDB database.

GitHub Actions runs PHP syntax checks and the Gateway test suite on pushes to `main`. The workflow does not provision a production MariaDB instance, so SQL behavior and migrations still need integration testing against the target MariaDB version.

Do not commit `.env` files or production credentials. Start from the provided `.env.example` files.
