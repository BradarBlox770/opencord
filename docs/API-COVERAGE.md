# OpenCord API compatibility inventory

Generated from the current PHP route registrations. This is a route-level inventory, not a claim of complete Discord parity. A route is only considered functionally complete after request validation, authorization, persistence, response shape, and real-time side effects have been verified.

**Registered PHP routes: 172.**

## Client-contract verification

The supplied client snapshot was inspected, including the main web bundle and fast-connect bundle. Confirmed client route contracts implemented in this update include:

- `GET /api/v9/guilds/{guild_id}/messages/search` for guild-scoped message search, with visible-channel filtering and channel-grouped results
- `GET /api/v9/guilds/{guild_id}/bans/search` with `query`, `user_ids`, and `limit` filters
- `GET /api/v9/channels/{channel_id}/messages/pins`
- `PUT /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `DELETE /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `POST /api/v9/channels/{channel_id}/pins/ack`

The original client also contains attachment upload negotiation and additional Gateway opcodes. Those are tracked as gaps below, not falsely marked complete.

## Registered backend routes

### `web/routes/apihandler.php`

- `POST /api/v9/auth/login`
- `POST /error-reporting-proxy/web`
- `POST /api/v9/auth/register`
- `POST /api/v9/auth/logout`
- `GET /api/v9/users/@me`
- `GET /api/v9/users/@me/guilds`
- `GET /api/v9/guilds/{guild_id}`
- `PATCH /api/v9/guilds/{guild_id}`
- `POST /api/v9/guilds/{guild_id}/delete`
- `DELETE /api/v9/guilds/{guild_id}`
- `DELETE /api/v9/users/@me/guilds/{guild_id}`
- `POST /api/v9/guilds`
- `GET /api/v9/users/@me/dms/{recipient_id}`
- `GET /api/v9/users/@me/channels`
- `POST /api/v9/users/@me/channels`
- `POST /api/v9/users/@me/channels/bulk-leave`
- `GET /api/v9/gateway`
- `POST /api/v9/channels/{channel_id}/attachments`
- `GET /api/v9/guilds/{guild_id}/channels`
- `POST /api/v9/guilds/{guild_id}/channels`
- `PATCH /api/v9/channels/{channel_id}`
- `DELETE /api/v9/channels/{channel_id}`
- `GET /api/v9/channels/{channel_id}`
- `GET /api/v9/channels/{channel_id}/messages`
- `POST /api/v9/channels/{channel_id}/messages`
- `PATCH /api/v9/channels/{channel_id}/messages/{message_id}`
- `DELETE /api/v9/channels/{channel_id}/messages/{message_id}`

### `web/routes/accounthandler.php`

- `GET /api/v9/users/@me/settings`
- `PATCH /api/v9/users/@me/settings`
- `GET /api/v9/users/@me/relationships`
- `PUT /api/v9/users/@me/relationships/{target_id}`
- `PATCH /api/v9/users/@me/relationships/{target_id}`
- `POST /api/v9/users/@me/relationships`
- `DELETE /api/v9/users/@me/relationships`
- `DELETE /api/v9/users/@me/relationships/{target_id}`
- `PATCH /api/v9/users/@me`
- `POST /api/v9/users/@me/delete`

### `web/routes/communityhandler.php`

- `GET /api/v9/users/search`
- `GET /api/v9/users/@me/profile`
- `GET /api/v9/users/{user_id}/profile`
- `GET /api/v9/users/{user_id}`
- `PATCH /api/v9/users/@me/profile`
- `GET /api/v9/guilds/{guild_id}/preview`
- `GET /api/v9/guilds/{guild_id}/members`
- `GET /api/v9/guilds/{guild_id}/members/search`
- `GET /api/v9/guilds/{guild_id}/members/@me`
- `GET /api/v9/guilds/{guild_id}/members/{user_id}`
- `PATCH /api/v9/guilds/{guild_id}/members/@me/nick`
- `PATCH /api/v9/guilds/{guild_id}/members/{user_id}`
- `DELETE /api/v9/guilds/{guild_id}/members/{user_id}`
- `GET /api/v9/guilds/{guild_id}/roles`
- `PATCH /api/v9/guilds/{guild_id}/roles`
- `POST /api/v9/guilds/{guild_id}/roles`
- `PATCH /api/v9/guilds/{guild_id}/roles/{role_id}`
- `DELETE /api/v9/guilds/{guild_id}/roles/{role_id}`
- `PUT /api/v9/guilds/{guild_id}/members/{user_id}/roles/{role_id}`
- `DELETE /api/v9/guilds/{guild_id}/members/{user_id}/roles/{role_id}`
- `POST /api/v9/guilds/{guild_id}/invites`
- `POST /api/v9/channels/{channel_id}/invites`
- `GET /api/v9/guilds/{guild_id}/invites`
- `GET /api/v9/invites/{code}`
- `POST /api/v9/invites/{code}`
- `DELETE /api/v9/invites/{code}`
- `GET /api/v9/guilds/{guild_id}/bans`
- `GET /api/v9/guilds/{guild_id}/bans/search`
- `PUT /api/v9/guilds/{guild_id}/bans/{user_id}`
- `DELETE /api/v9/guilds/{guild_id}/bans/{user_id}`
- `PUT /api/v9/channels/{channel_id}/recipients/{user_id}`
- `DELETE /api/v9/channels/{channel_id}/recipients/{user_id}`
- `PUT /api/v9/channels/{channel_id}/permissions/{overwrite_id}`
- `DELETE /api/v9/channels/{channel_id}/permissions/{overwrite_id}`

### `web/routes/corehandler.php`

- `POST /api/v9/channels/{channel_id}/messages/{message_id}/crosspost`
- `GET /api/v9/channels/{channel_id}/pins`
- `PUT /api/v9/channels/{channel_id}/pins/{message_id}`
- `DELETE /api/v9/channels/{channel_id}/pins/{message_id}`
- `POST /api/v9/channels/{channel_id}/typing`
- `PUT /api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}/@me`
- `DELETE /api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}/@me`
- `DELETE /api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}`
- `DELETE /api/v9/channels/{channel_id}/messages/{message_id}/reactions`
- `GET /api/v9/guilds/{guild_id}/threads/active`
- `GET /api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}`
- `GET /api/v9/channels/{channel_id}/messages/pins`
- `PUT /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `DELETE /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `POST /api/v9/channels/{channel_id}/pins/ack`
- `GET /api/v9/guilds/{guild_id}/messages/search`

### `web/routes/extendedhandler.php`

- `GET /api/v9/users/@me/notes`
- `GET /api/v9/users/@me/notes/{target_id}`
- `PUT /api/v9/users/@me/notes/{target_id}`
- `DELETE /api/v9/users/@me/notes/{target_id}`
- `GET /api/v9/users/@me/notification-settings`
- `PATCH /api/v9/users/@me/notification-settings`
- `GET /api/v9/users/@me/notification-settings/declarative`
- `GET /api/v9/guilds/{guild_id}/notification-settings`
- `PATCH /api/v9/guilds/{guild_id}/notification-settings`
- `GET /api/v9/users/@me/read-states`
- `POST /api/v9/channels/{channel_id}/messages/ack`
- `POST /api/v9/channels/{channel_id}/messages/{message_id}/ack`
- `GET /api/v9/users/@me/mentions`
- `DELETE /api/v9/users/@me/mentions/{message_id}`
- `GET /api/v9/channels/{channel_id}/messages/search`
- `GET /api/v9/channels/{channel_id}/threads`
- `POST /api/v9/channels/{channel_id}/threads`
- `POST /api/v9/channels/{channel_id}/messages/{message_id}/threads`
- `GET /api/v9/channels/{channel_id}/threads/archived/public`
- `GET /api/v9/channels/{channel_id}/threads/archived/private`
- `GET /api/v9/channels/{channel_id}/users/@me/threads/archived/private`
- `GET /api/v9/channels/{channel_id}/thread-members/{user_id}`
- `GET /api/v9/channels/{channel_id}/thread-members`
- `PUT /api/v9/channels/{channel_id}/thread-members/@me`
- `DELETE /api/v9/channels/{channel_id}/thread-members/@me`
- `PATCH /api/v9/channels/{channel_id}/thread`
- `GET /api/v9/guilds/{guild_id}/scheduled-events`
- `POST /api/v9/guilds/{guild_id}/scheduled-events`
- `GET /api/v9/guilds/{guild_id}/scheduled-events/{event_id}`
- `PATCH /api/v9/guilds/{guild_id}/scheduled-events/{event_id}`
- `DELETE /api/v9/guilds/{guild_id}/scheduled-events/{event_id}`
- `GET /api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/counts`
- `GET /api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users`
- `PUT /api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/@me`
- `DELETE /api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/@me`
- `GET /api/v9/guilds/{guild_id}/emojis`
- `POST /api/v9/guilds/{guild_id}/emojis`
- `PATCH /api/v9/guilds/{guild_id}/emojis/{emoji_id}`
- `DELETE /api/v9/guilds/{guild_id}/emojis/{emoji_id}`
- `GET /api/v9/guilds/{guild_id}/stickers`
- `POST /api/v9/guilds/{guild_id}/stickers`
- `PATCH /api/v9/guilds/{guild_id}/stickers/{sticker_id}`
- `DELETE /api/v9/guilds/{guild_id}/stickers/{sticker_id}`
- `POST /api/v9/channels/{channel_id}/send-soundboard-sound`
- `POST /api/v9/channels/{channel_id}/send-soundboard-echo`
- `GET /api/v9/users/@me/saved-messages`
- `GET /api/v9/users/@me/saved-messages/bookmarks`
- `PUT /api/v9/users/@me/saved-messages/{channel_id}/{message_id}`
- `DELETE /api/v9/users/@me/saved-messages/{channel_id}/{message_id}`
- `GET /api/v9/users/@me/scheduled-messages`
- `POST /api/v9/users/@me/scheduled-messages`
- `PATCH /api/v9/users/@me/scheduled-messages/{scheduled_message_id}`
- `POST /api/v9/users/@me/scheduled-messages/{scheduled_message_id}/send`
- `DELETE /api/v9/users/@me/scheduled-messages/{scheduled_message_id}`
- `GET /api/v9/channels/{channel_id}/polls/{message_id}/answers/{answer_id}`
- `PUT /api/v9/channels/{channel_id}/polls/{message_id}/answers/{answer_id}`
- `DELETE /api/v9/channels/{channel_id}/polls/{message_id}/answers/@me`
- `POST /api/v9/channels/{channel_id}/polls/{message_id}/expire`
- `GET /api/v9/guilds/{guild_id}/audit-logs`
- `GET /api/v9/guilds/{guild_id}/auto-moderation/rules`
- `POST /api/v9/guilds/{guild_id}/auto-moderation/rules`
- `PATCH /api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}`
- `DELETE /api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}`
- `GET /api/v9/guilds/{guild_id}/soundboard-sounds`
- `POST /api/v9/guilds/{guild_id}/soundboard-sounds`
- `DELETE /api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}`
- `POST /api/v9/stage-instances`
- `GET /api/v9/stage-instances/{channel_id}`
- `PATCH /api/v9/stage-instances/{channel_id}`
- `DELETE /api/v9/stage-instances/{channel_id}`
- `GET /api/v9/stickers/{sticker_id}`
- `GET /api/v9/soundboard-sounds/{sound_id}`
- `GET /api/v9/soundboard-sounds/{sound_id}/guild/{guild_id}`
- `GET /api/v9/guilds/{guild_id}/webhooks`
- `POST /api/v9/channels/{channel_id}/webhooks`
- `GET /api/v9/webhooks/{webhook_id}`
- `PATCH /api/v9/webhooks/{webhook_id}`
- `DELETE /api/v9/webhooks/{webhook_id}`
- `POST /api/v9/webhooks/{webhook_id}/{webhook_token}`
- `GET /api/v9/guilds/{guild_id}/onboarding`
- `PUT /api/v9/guilds/{guild_id}/onboarding`
- `GET /api/v9/guilds/{guild_id}/application-command-index`
- `GET /api/v9/guilds/{guild_id}/application-commands/{command_id}`
- `POST /api/v9/applications/{application_id}/guilds/{guild_id}/commands`
- `DELETE /api/v9/applications/{application_id}/guilds/{guild_id}/commands/{command_id}`

## Known compatibility gaps

- Attachment deletion, object-existence verification after direct S3 upload, and orphaned-object cleanup. Upload negotiation and message attachment association now use S3-compatible presigned PUT URLs; configure bucket CORS to allow PUT from the web-client origin and set `S3_PUBLIC_URL` to a readable media base URL.
- Full guild message search filters, pagination cursors, and search-tab endpoints. The current guild search supports a bounded content query and visible-channel filtering.
- Full Gateway opcode coverage, including lazy guild/member subscriptions, channel resync, recent-message requests, forum unread requests, and command/soundboard metadata requests.
- Complete forum post data, thread search, forum tags, and every archived-thread pagination mode.
- Full application command discovery and interaction execution. Guild command storage and management routes do not constitute complete interactions support.
- Voice/RTC, calls, screen sharing, and stream transport.
- Complete advanced permission, moderation, audit-log, and onboarding parity.

## Explicit exclusions

Billing, subscriptions, payment sources, checkout, Nitro purchases, Orbs, quests, and related purchase/reward systems are intentionally excluded. Nitro status is operator-managed in the `users` table using `is_nitro`, `nitro`, and `nitro_since`.

## Verification status

- GitHub Actions runs PHP syntax checks for backend PHP files.
- GitHub Actions runs Gateway unit tests with `npm test`.
- Database regression tests cover owner-only guild discovery, friend/incoming relationship bootstrap, and presence audience filtering.
- The workflow does not provision MariaDB, so SQL behavior and migrations still require integration testing against the target MariaDB version.
