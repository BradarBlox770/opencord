# OpenCord

OpenCord is a Discord-compatible private-host project built around the supplied Discord Web client snapshot. The web client remains the original client; OpenCord provides the PHP/MariaDB HTTP API and a separate Node.js WebSocket Gateway.

## Project layout

- `web/`: PHP 8.2 backend, original web client, API routes, migrations, and local media storage.
- `gateway/`: Node.js Gateway service for sessions, presence, guild/member bootstrap, resume, presence/activity propagation, friend-presence catch-up, multi-device presence, guild membership synchronization, and real-time message dispatches.

## Current backend coverage

The backend includes authentication and account editing, friend requests and blocks (including username/discriminator requests), user profiles and image uploads, guild creation/settings, channel management, member lookup and nicknames, roles and role assignments, channel permission overwrites, invites, bans, and one-to-one/group DMs. See `web/README.md` for the route list and installation steps.

This is an expanding compatibility implementation, not a complete replacement for every Discord API. The public Discord Gateway and RPC documentation do not describe all private Web-client routes. OpenCord implements documented and bundle-verifiable behavior where the request/response contract is known; private endpoints with unknown semantics are intentionally not guessed. Voice/RTC, the local RPC-over-IPC server, Activity subscription/join metadata endpoints, billing, application commands/interactions, threads, reactions, all upload types, and several real-time event families remain outside the current supported scope.

## Setup

Follow `web/README.md` to configure PHP and MariaDB, apply migrations, and serve the site. Follow `gateway/README.md` to configure and run the WebSocket service. The PHP backend and Gateway must point to the same MariaDB database.

Do not commit `.env` files or production credentials. Start from the provided `.env.example` files.
