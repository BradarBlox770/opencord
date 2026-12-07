# OpenCord

OpenCord is a Discord-compatible private-host project built around the supplied Discord Web client snapshot. The web client remains the original client; OpenCord provides the PHP/MariaDB HTTP API and a separate Node.js WebSocket Gateway.

## Project layout

- `web/`: PHP 8.2 backend, original web client, API routes, migrations, and local media storage.
- `gateway/`: Node.js Gateway service for sessions, presence, guild/member bootstrap, resume, and real-time message dispatches.

## Current backend coverage

The backend includes authentication and account editing, friend requests and blocks, user profiles and image uploads, guild creation/settings, channel management, member lookup and nicknames, roles and role assignments, channel permission overwrites, invites, bans, and one-to-one/group DMs. See `web/README.md` for the route list and installation steps.

This is an expanding compatibility implementation, not a complete replacement for every Discord API. Voice/RTC, billing, application commands/interactions, threads, reactions, all upload types, and the full set of real-time guild mutation events remain outside the current supported scope.

## Setup

Follow `web/README.md` to configure PHP and MariaDB, apply migrations, and serve the site. Follow `gateway/README.md` to configure and run the WebSocket service. The PHP backend and Gateway must point to the same MariaDB database.

Do not commit `.env` files or production credentials. Start from the provided `.env.example` files.
