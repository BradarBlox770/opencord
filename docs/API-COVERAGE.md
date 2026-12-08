# OpenCord API compatibility inventory

Generated from the current PHP route registrations. This is a route-level inventory, not a claim of complete Discord parity. A route is only considered functionally complete after request validation, authorization, persistence, response shape, and real-time side effects have been verified.

**Registered PHP routes: 211.**

## Client-contract verification

The supplied client snapshot was inspected, including the main web bundle and fast-connect bundle. Confirmed client route contracts implemented in this update include:

- `GET /api/v9/guilds/{guild_id}/messages/search` for guild-scoped message search, with visible-channel filtering and channel-grouped results
- `GET /api/v9/guilds/{guild_id}/bans/search` with `query`, `user_ids`, and `limit` filters
- `GET /api/v9/guilds/{guild_id}/bans/{user_id}` and `GET /api/v9/guilds/{guild_id}/roles/{role_id}`
- `GET /api/v9/channels/{channel_id}/messages/pins`
- `PUT /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `DELETE /api/v9/channels/{channel_id}/messages/pins/{message_id}`
- `POST /api/v9/channels/{channel_id}/pins/ack`
- `GET /api/v9/channels/{channel_id}/messages/{message_id}`
- `PATCH /api/v9/guilds/{guild_id}/channels` for batch channel/category ordering
- `GET /api/v9/channels/{channel_id}/threads/search` and `POST /api/v9/channels/{channel_id}/post-data`
- Forum tag operations under `/api/v9/channels/{channel_id}/tags`
- `GET /api/v9/guilds/{guild_id}/basic` and `GET /api/v9/guilds/{guild_id}/emojis/{emoji_id}`
- `GET /api/v9/channels/{channel_id}/polls/{message_id}/answers/@me`
- `GET`, `PATCH`, and `DELETE /api/v9/channels/{channel_id}/messages/ack`
- `PUT` and `DELETE /api/v9/channels/{channel_id}/pins/ack`
- `GET /api/v9/channels/{channel_id}/application-commands/search`
- `PUT /api/v9/channels/{channel_id}/voice-status`
- `POST /api/v9/guilds/{guild_id}/members-search`
- `GET /api/v9/guilds/{guild_id}/roles/{role_id}/member-ids`
- `POST /api/v9/read-states/ack-bulk`
- `DELETE /api/v9/guilds/{guild_id}/members/@me`
- `GET /api/v9/users/@me/scheduled-events`
- `GET /api/v9/guilds/{guild_id}/voice-states/{user_id}`
- `GET /api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}`
- `GET /api/v9/guilds/{guild_id}/stickers/{sticker_id}`
- `PATCH /api/v9/guilds/{guild_id}/members/@me` for the current user's guild nickname
- `PATCH /api/v9/guilds/{guild_id}/channels` for bulk reordering

The original client also contains attachment upload negotiation and additional Gateway opcodes. Those are tracked as gaps below, not falsely marked complete.

## Registered backend routes

### `web/routes/apihandler.php`

- `POST /api/v9/auth/login`
- `POST /api/v9/error-reporting-proxy/web`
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
- `DELETE /api/v9/attachments/{attachment_id}`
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
- `PUT /api/v9/channels/{channel_id}/pins/ack`
- `DELETE /api/v9/channels/{channel_id}/pins/ack`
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
- `GET /api/v9/channels/{channel_id}/threads/search`
- `POST /api/v9/channels/{channel_id}/post-data`
- `GET /api/v9/channels/{channel_id}/tags`
- `POST /api/v9/channels/{channel_id}/tags`
- `PUT /api/v9/channels/{channel_id}/tags/{tag_id}`
- `DELETE /api/v9/channels/{channel_id}/tags/{tag_id}`
- `PUT /api/v9/channels/{channel_id}/tags/{tag_id}/position`
- `PATCH /api/v9/channels/{channel_id}/thread-members/@me/settings`
- `POST /api/v9/channels/{channel_id}/thread-members/{user_id}`
- `GET /api/v9/channels/{channel_id}/application-commands/search`
- `PUT /api/v9/channels/{channel_id}/voice-status`
- `GET /api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}`
- `PATCH /api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}`
- `GET /api/v9/soundboard-default-sounds`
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

## Additional client bootstrap compatibility

The static front controller accepts `POST /error-reporting-proxy/web` and `POST /api/v9/metrics/v2` without storing telemetry. It also returns empty supported states for `GET /api/v9/users/@me/survey`, `GET /api/v9/users/@me/affinities/guilds`, and `GET /api/v9/users/@me/referrals/eligibility`. These optional Discord-only features are deliberately disabled on OpenCord.

## Known compatibility gaps

- Scheduled object-store orphan cleanup is not yet included. Attachment negotiation, HEAD verification of completed uploads, message association, and explicit deletion are implemented for configured S3-compatible storage; expired pending uploads are cleaned when another upload negotiation occurs. Configure bucket CORS to allow PUT from the web-client origin and set `S3_PUBLIC_URL` to a readable media base URL.
- Search-tab persistence and exact global `total_results` semantics remain incomplete. Guild and channel message search now support content, author, mention, pinned, content-type filters, before/after cursors, sorting, and channel visibility filtering, but has-filters use a bounded candidate window.
- Full Gateway opcode coverage, including lazy guild/member subscriptions, channel resync, recent-message requests, and forum unread requests. Soundboard request opcode 31 and channel-info request opcode 43 are implemented against the local database.
- Advanced forum post workflows (for example, all forum-specific filtering, auto-archive behavior and every client pagination edge case) still need live-client verification. Basic forum starter messages, persisted tags/applied tags, post-data, thread search, and before/after archived-thread cursors are implemented.
- Full bot application command discovery and interaction execution. OpenCord now exposes its locally stored guild-command search index, but does not implement bot-token/application registration, command callbacks, or the `/interactions` execution pipeline.
- Voice/RTC media transport, calls, screen sharing, and stream transport. Voice channel status and voice-start metadata are persisted and exposed through REST/Gateway metadata, but that is not an audio relay.
- Complete advanced permission, moderation, audit-log, and onboarding parity.
- Voice state updates are restricted to members with effective `VIEW_CHANNEL` and `CONNECT` permissions, including category/channel overwrites. Stale device disconnects are ignored so an older session cannot clear a newer session's voice state.

## Explicit exclusions

Billing, subscriptions, payment sources, checkout, Nitro purchases, Orbs, quests, and related purchase/reward systems are intentionally excluded. Nitro status is operator-managed in the `users` table using `is_nitro`, `nitro`, and `nitro_since`.

## Verification status

- GitHub Actions runs PHP syntax checks for backend PHP files (including the cURL extension used by S3 verification/deletion).
- GitHub Actions runs Gateway unit tests with `npm test`.
- Database regression tests cover owner-only guild discovery, friend/incoming relationship bootstrap, presence audience filtering, soundboard serialization, channel-info field filtering, and voice start-time persistence.
- Gateway tests cover soundboard and channel-info opcodes plus message metadata updates.
- The workflow does not provision MariaDB, so SQL behavior and migrations still require integration testing against the target MariaDB version.
