<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\Community;
use opencord\DiscordSerializer;
use opencord\response;
use opencord\S3Storage;
use opencord\router;

return static function (router $router): void {
    $router->post('/api/v9/auth/login', static function (): void {
        $body = response::body();
        $login = (string)($body['login'] ?? $body['email'] ?? '');
        $password = (string)($body['password'] ?? '');

        if (trim($login) === '' || $password === '') {
            response::json([
                'message' => 'Invalid Form Body',
                'code' => 50035,
                'errors' => [
                    'login' => ['_errors' => [[
                        'code' => 'BASE_TYPE_REQUIRED',
                        'message' => 'This field is required'
                    ]]]
                ]
            ], 400);
        }

        $result = authentication::login($login, $password);
        if (!$result) {
            response::json(['message' => 'Invalid login or password', 'code' => 50034], 400);
        }

        response::json([
            'user' => authentication::serializeUser($result['user'], true),
            'token' => $result['token']
        ]);
    });

    $router->post('/api/v9/error-reporting-proxy/web', static function (): void {
        // The web client posts diagnostics here. Do not retain telemetry or tokens.
        response::json(['success' => true]);
    });

    $router->post('/api/v9/auth/register', static function (): void {
        $body = response::body();
        $email = mb_strtolower(trim((string)($body['email'] ?? '')));
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $globalName = trim((string)($body['global_name'] ?? $username));

        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254) {
            $errors['email'] = ['_errors' => [['code' => 'EMAIL_INVALID', 'message' => 'Invalid email address']]];
        }
        if (!preg_match('/^[a-z0-9_.]{2,32}$/i', $username)) {
            $errors['username'] = ['_errors' => [['code' => 'USERNAME_INVALID', 'message' => 'Username must be 2 to 32 characters and use letters, numbers, underscores, or periods']]];
        }
        if (strlen($password) < 8 || strlen($password) > 128) {
            $errors['password'] = ['_errors' => [['code' => 'PASSWORD_INVALID', 'message' => 'Password must be between 8 and 128 bytes']]];
        }
        if ($globalName === '' || mb_strlen($globalName) > 32) {
            $errors['global_name'] = ['_errors' => [['code' => 'BASE_TYPE_MAX_LENGTH', 'message' => 'Display name must be between 1 and 32 characters']]];
        }
        if ($errors) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035, 'errors' => $errors], 400);
        }

        global $db;
        $existingEmail = $db->table('users')->where('email', $email)->first();
        $existingUsername = $db->table('users')->where('username', $username)->first();
        if ($existingEmail || $existingUsername) {
            response::json(['message' => $existingEmail ? 'Email is already registered' : 'Username is already taken', 'code' => 50035], 400);
        }

        $db->table('users')->insert([
            'username' => $username,
            'global_name' => $globalName,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $user = $db->table('users')->where('email', $email)->first();
        if (!$user) {
            response::json(['message' => 'Account creation failed', 'code' => 0], 500);
        }

        $result = authentication::login($email, $password);
        if (!$result) {
            response::json(['message' => 'Account created but login failed', 'code' => 0], 500);
        }
        response::json(['user' => authentication::serializeUser($result['user'], true), 'token' => $result['token']], 201);
    });

    $router->post('/api/v9/auth/logout', static function (): void {
        authentication::logout();
        response::json(new stdClass());
    });

    $router->get('/api/v9/users/@me', static function (): void {
        response::json(authentication::serializeUser(authentication::requireUser(), true));
    });

    $router->get('/api/v9/users/@me/guilds', static function (): void {
        $user = authentication::requireUser();
        global $db;

        // Older imports sometimes contain the guild owner but no guild_members
        // row. Discord treats the owner as a member, so repair that invariant
        // before serving either the REST guild list or the Gateway READY payload.
        $ownedGuilds = $db->table('guilds')->where('owner_id', $user->id)->get();
        foreach ($ownedGuilds as $ownedGuild) {
            $ownerMembership = $db->table('guild_members')->where('guild_id', $ownedGuild->id)->where('user_id', $user->id)->first();
            if (!$ownerMembership) {
                $db->table('guild_members')->insert([
                    'guild_id' => $ownedGuild->id,
                    'user_id' => $user->id,
                    'is_owner' => 1,
                    'permissions' => 8,
                    'joined_at' => $ownedGuild->created_at ?? date('Y-m-d H:i:s'),
                ]);
            } elseif (!(bool)$ownerMembership->is_owner) {
                $db->table('guild_members')->where('guild_id', $ownedGuild->id)->where('user_id', $user->id)->update(['is_owner' => 1, 'permissions' => 8]);
            }
        }

        $memberships = $db->table('guild_members')->where('user_id', $user->id)->get();
        $guilds = [];
        foreach ($memberships as $membership) {
            $guild = $db->table('guilds')->where('id', $membership->guild_id)->first();
            if (!$guild) continue;
            $isOwner = (bool)$membership->is_owner || (string)$guild->owner_id === (string)$user->id;
            $features = json_decode((string)($guild->features_json ?? '[]'), true);
            $guilds[] = [
                'id' => (string)$guild->id,
                'name' => (string)$guild->name,
                'icon' => $guild->icon,
                'owner' => $isOwner,
                'permissions' => (string)($isOwner ? 8 : $membership->permissions),
                'features' => is_array($features) ? array_values(array_filter($features, 'is_string')) : [],
                'approximate_member_count' => (int)$guild->member_count,
                'approximate_presence_count' => 0,
            ];
        }
        usort($guilds, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 200)));
        if (!empty($_GET['after'])) $guilds = array_values(array_filter($guilds, static fn (array $g): bool => strcmp($g['id'], (string)$_GET['after']) > 0));
        if (!empty($_GET['before'])) $guilds = array_values(array_filter($guilds, static fn (array $g): bool => strcmp($g['id'], (string)$_GET['before']) < 0));
        response::json(array_slice($guilds, 0, $limit));
    });

    $router->get('/api/v9/guilds/{guild_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$guild || !$membership) {
            response::notFound();
        }
        response::json(DiscordSerializer::guild($guild, $membership));
    });

    $router->patch('/api/v9/guilds/{guild_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $body = response::body();
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 100) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $description = $body['description'] === null ? null : trim((string)$body['description']);
            if ($description !== null && mb_strlen($description) > 120) {
                response::json(['message' => 'Guild description is too long', 'code' => 50035], 400);
            }
            $updates['description'] = $description;
        }
        foreach (['verification_level' => [0, 4], 'default_message_notifications' => [0, 1], 'explicit_content_filter' => [0, 2], 'nsfw_level' => [0, 5]] as $field => [$minimum, $maximum]) {
            if (array_key_exists($field, $body)) {
                $value = (int)$body[$field];
                if ($value < $minimum || $value > $maximum) response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
                $updates[$field] = $value;
            }
        }
        if (array_key_exists('preferred_locale', $body)) {
            $locale = trim((string)$body['preferred_locale']);
            if ($locale === '' || mb_strlen($locale) > 16) response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            $updates['preferred_locale'] = $locale;
        }
        if (array_key_exists('icon', $body)) {
            if ($body['icon'] === null || $body['icon'] === '') {
                $updates['icon'] = null;
            } else {
                try {
                    $updates['icon'] = \opencord\MediaStorage::storeDataUri((string)$body['icon'], 'icon', (string)$params['guild_id']);
                } catch (\InvalidArgumentException $exception) {
                    response::json(['message' => $exception->getMessage(), 'code' => 50035], 400);
                }
            }
        }
        if (!$updates) {
            response::json(['message' => 'No valid guild fields were supplied', 'code' => 50035], 400);
        }

        global $db;
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$membership || !Community::hasPermission($membership, 32)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $db->table('guilds')->where('id', $params['guild_id'])->update($updates);
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        $members = $db->table('guild_members')->where('guild_id', $params['guild_id'])->get();
        $guildEvent = DiscordSerializer::guild($guild, $membership);
        unset($guildEvent['owner'], $guildEvent['permissions']);
        $db->table('gateway_events')->insert([
            'recipients_json' => json_encode(array_map(static fn ($row): string => (string)$row->user_id, $members)),
            'event_name' => 'GUILD_UPDATE',
            'event_json' => json_encode($guildEvent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        response::json(DiscordSerializer::guild($guild, $membership));
    });

    // The supplied client uses POST /guilds/{id}/delete for the owner flow.
    $router->post('/api/v9/guilds/{guild_id}/delete', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$guild || !$membership || !(bool)$membership->is_owner) {
            response::notFound();
        }

        $channels = $db->table('channels')->where('guild_id', $guild->id)->get();
        foreach ($channels as $channel) {
            $db->table('messages')->where('channel_id', $channel->id)->delete();
            $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->delete();
            $db->table('channels')->where('id', $channel->id)->delete();
        }
        $db->table('guild_invites')->where('guild_id', $guild->id)->delete();
        $db->table('guild_bans')->where('guild_id', $guild->id)->delete();
        $db->table('guild_member_roles')->where('guild_id', $guild->id)->delete();
        $db->table('guild_roles')->where('guild_id', $guild->id)->delete();
        $db->table('guild_members')->where('guild_id', $guild->id)->delete();
        $db->table('guilds')->where('id', $guild->id)->delete();
        response::json(new stdClass());
    });

    $router->delete('/api/v9/guilds/{guild_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$guild || !$membership || !(bool)$membership->is_owner) {
            response::notFound();
        }

        $channels = $db->table('channels')->where('guild_id', $guild->id)->get();
        foreach ($channels as $channel) {
            $db->table('messages')->where('channel_id', $channel->id)->delete();
            $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->delete();
            $db->table('channels')->where('id', $channel->id)->delete();
        }
        $db->table('guild_invites')->where('guild_id', $guild->id)->delete();
        $db->table('guild_bans')->where('guild_id', $guild->id)->delete();
        $db->table('guild_member_roles')->where('guild_id', $guild->id)->delete();
        $db->table('guild_roles')->where('guild_id', $guild->id)->delete();
        $db->table('guild_members')->where('guild_id', $guild->id)->delete();
        $db->table('guilds')->where('id', $guild->id)->delete();
        http_response_code(204);
        exit;
    });

    $router->delete('/api/v9/users/@me/guilds/{guild_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$membership) {
            response::notFound();
        }
        if ((bool)$membership->is_owner) {
            response::json(['message' => 'The guild owner must delete the guild instead of leaving it', 'code' => 50013], 403);
        }
        $db->table('guild_member_roles')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->delete();
        $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->delete();
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        if ($guild) {
            $db->table('guilds')->where('id', $guild->id)->update(['member_count' => max(1, (int)$guild->member_count - 1)]);
        }
        http_response_code(204);
        exit;
    });

    $router->post('/api/v9/guilds', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $guildId = $db->table('guilds')->insert([
            'name' => $name,
            'owner_id' => $user->id,
            'member_count' => 1,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $guild = $guildId ? $db->table('guilds')->where('id', $guildId)->first() : null;
        if (!$guild) {
            response::json(['message' => 'Guild creation failed', 'code' => 0], 500);
        }

        $db->table('guild_members')->insert([
            'guild_id' => $guild->id,
            'user_id' => $user->id,
            'is_owner' => 1,
            'permissions' => '8'
        ]);
        $db->table('guild_roles')->insert([
            'id' => $guild->id,
            'guild_id' => $guild->id,
            'name' => '@everyone',
            'permissions' => '3072',
            'position' => 0,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $db->table('guild_member_roles')->insert([
            'guild_id' => $guild->id,
            'user_id' => $user->id,
            'role_id' => $guild->id
        ]);
        $defaultChannelId = $db->table('channels')->insert([
            'guild_id' => $guild->id,
            'type' => 0,
            'position' => 0,
            'name' => 'general',
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $defaultChannel = $defaultChannelId ? $db->table('channels')->where('id', $defaultChannelId)->first() : null;
        if ($defaultChannel) {
            $db->table('guilds')->where('id', $guild->id)->update(['system_channel_id' => $defaultChannel->id]);
            $guild = $db->table('guilds')->where('id', $guild->id)->first();
        }

        response::json([
            'id' => (string)$guild->id,
            'name' => (string)$guild->name,
            'icon' => null,
            'owner_id' => (string)$user->id,
            'owner' => true,
            'permissions' => '8',
            'features' => [],
            'afk_channel_id' => null,
            'system_channel_id' => $defaultChannel ? (string)$defaultChannel->id : null,
            'rules_channel_id' => null,
            'public_updates_channel_id' => null,
            'preferred_locale' => 'en-US',
            'verification_level' => 0,
            'default_message_notifications' => 0,
            'explicit_content_filter' => 0,
            'roles' => Community::roles((string)$guild->id),
            'channels' => $defaultChannel ? [DiscordSerializer::channel($defaultChannel)] : [],
            'emojis' => [],
            'stickers' => [],
            'mfa_level' => 0,
            'premium_tier' => 0,
            'premium_subscription_count' => 0,
            'nsfw_level' => 0,
            'member_count' => 1
        ], 201);
    });

    $router->get('/api/v9/users/@me/dms/{recipient_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $memberships = $db->table('channel_recipients')->where('user_id', $user->id)->get();
        foreach ($memberships as $membership) {
            $channel = $db->table('channels')->where('id', $membership->channel_id)->first();
            if (!$channel || $channel->guild_id !== null || (int)$channel->type !== 1) {
                continue;
            }
            $otherMember = $db->table('channel_recipients')
                ->where('channel_id', $channel->id)
                ->where('user_id', $params['recipient_id'])
                ->first();
            if (!$otherMember) {
                continue;
            }
            $db->table('channel_recipients')
                ->where('channel_id', $channel->id)
                ->where('user_id', $user->id)
                ->update(['hidden' => 0]);
            response::json(DiscordSerializer::channel($channel, true, (string)$user->id));
        }
        response::notFound();
    });

    $router->get('/api/v9/users/@me/channels', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $memberships = $db->table('channel_recipients')
            ->where('user_id', $user->id)
            ->where('hidden', 0)
            ->get();
        $channels = [];
        foreach ($memberships as $membership) {
            $channel = $db->table('channels')->where('id', $membership->channel_id)->first();
            if ($channel && $channel->guild_id === null) {
                $channels[] = DiscordSerializer::channel($channel, true, (string)$user->id);
            }
        }
        response::json($channels);
    });

    $router->post('/api/v9/users/@me/channels', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $recipientIds = $body['recipients'] ?? (isset($body['recipient_id']) ? [$body['recipient_id']] : []);
        if (!is_array($recipientIds)) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }
        $recipientIds = array_values(array_unique(array_filter(array_map('strval', $recipientIds), static fn (string $id): bool => $id !== '' && $id !== (string)$user->id)));
        if (count($recipientIds) < 1 || count($recipientIds) > 9) {
            response::json(['message' => 'A direct message needs between 1 and 9 other recipients', 'code' => 50035], 400);
        }

        global $db;
        $recipients = [];
        foreach ($recipientIds as $recipientId) {
            $recipient = $db->table('users')->where('id', $recipientId)->first();
            if (!$recipient || (int)$recipient->disabled === 1) {
                response::notFound();
            }
            $recipients[] = $recipient;
        }

        // Reuse an existing one-to-one DM instead of creating duplicates.
        if (count($recipients) === 1) {
            $existingMemberships = $db->table('channel_recipients')->where('user_id', $user->id)->get();
            foreach ($existingMemberships as $membership) {
                $candidate = $db->table('channels')->where('id', $membership->channel_id)->first();
                if (!$candidate || $candidate->guild_id !== null || (int)$candidate->type !== 1) {
                    continue;
                }
                $otherMember = $db->table('channel_recipients')
                    ->where('channel_id', $candidate->id)
                    ->where('user_id', $recipients[0]->id)
                    ->first();
                if ($otherMember) {
                    $db->table('channel_recipients')
                        ->where('channel_id', $candidate->id)
                        ->where('user_id', $user->id)
                        ->update(['hidden' => 0]);
                    response::json(DiscordSerializer::channel($candidate, true, (string)$user->id));
                }
            }
        }

        $name = count($recipients) === 1
            ? (string)($recipients[0]->global_name ?: $recipients[0]->username)
            : '';
        $channelId = $db->table('channels')->insert([
            'guild_id' => null,
            'type' => count($recipients) === 1 ? 1 : 3,
            'position' => 0,
            'name' => count($recipients) > 1 && isset($body['name']) ? mb_substr(trim((string)$body['name']), 0, 100) : $name,
            'owner_id' => $user->id,
            'icon' => null,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $channel = $channelId ? $db->table('channels')->where('id', $channelId)->first() : null;
        if (!$channel) {
            response::json(['message' => 'Direct message creation failed', 'code' => 0], 500);
        }

        $db->table('channel_recipients')->insert(['channel_id' => $channel->id, 'user_id' => $user->id]);
        foreach ($recipients as $recipient) {
            $db->table('channel_recipients')->insert(['channel_id' => $channel->id, 'user_id' => $recipient->id]);
        }
        response::json(DiscordSerializer::channel($channel, true, (string)$user->id), 201);
    });

    $router->post('/api/v9/users/@me/channels/bulk-leave', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $channelIds = $body['channel_ids'] ?? [];
        if (!is_array($channelIds) || count($channelIds) > 100) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        foreach (array_unique(array_map('strval', $channelIds)) as $channelId) {
            if ($channelId === '') {
                continue;
            }
            $channel = $db->table('channels')->where('id', $channelId)->first();
            if (!$channel || $channel->guild_id !== null) {
                continue;
            }
            $db->table('channel_recipients')
                ->where('channel_id', $channel->id)
                ->where('user_id', $user->id)
                ->update(['hidden' => 1]);
        }
        http_response_code(204);
        exit;
    });

    $router->get('/api/v9/gateway', static function (): void {
        $scheme = oc_is_https_request() ? 'wss://' : 'ws://';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        response::json(['url' => $scheme . $host . '/gateway']);
    });

    $router->get('/api/v9/guilds/{guild_id}/channels', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;

        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->first();
        if (!$membership) {
            response::notFound();
        }

        $channels = $db->table('channels')->where('guild_id', $params['guild_id'])->orderBy('position', 'asc')->get();
        $result = [];
        foreach ($channels as $channel) {
            if (DiscordSerializer::canAccessChannel($channel, $user)) {
                $result[] = DiscordSerializer::channel($channel, false);
            }
        }
        response::json($result);
    });

    $router->patch('/api/v9/guilds/{guild_id}/channels', static function (array $params): void {
        $user = authentication::requireUser();
        $body = response::body();
        $items = array_is_list($body) ? $body : ($body['channels'] ?? []);
        if (!is_array($items) || count($items) < 1 || count($items) > 100) response::json(['message' => 'channels must contain between 1 and 100 channel updates', 'code' => 50035], 400);
        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->first();
        if (!$membership || (!Community::hasPermission($membership, 16) && !Community::hasPermission($membership, 8))) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $updates = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || empty($item['id']) || !preg_match('/^[0-9]{1,20}$/', (string)$item['id']) || !isset($item['position'])) {
                response::json(['message' => 'Each channel update requires a valid id and position', 'code' => 50035], 400);
            }
            $channelId = (string)$item['id'];
            if (isset($seen[$channelId])) response::json(['message' => 'Duplicate channel id in reorder request', 'code' => 50035], 400);
            $seen[$channelId] = true;
            $channel = $db->table('channels')->where('id', $channelId)->where('guild_id', $params['guild_id'])->first();
            if (!$channel) response::notFound();
            $parentId = array_key_exists('parent_id', $item) ? ($item['parent_id'] === null ? null : (string)$item['parent_id']) : ($channel->parent_id === null ? null : (string)$channel->parent_id);
            if ($parentId !== null) {
                $parent = $db->table('channels')->where('id', $parentId)->where('guild_id', $params['guild_id'])->first();
                if (!$parent || (int)$parent->type !== 4 || (int)$channel->type === 4 || $parentId === $channelId) {
                    response::json(['message' => 'parent_id must reference a category channel in this server', 'code' => 50035], 400);
                }
            }
            $updates[] = ['id' => $channelId, 'position' => max(0, min(100000, (int)$item['position'])), 'parent_id' => $parentId];
        }
        $result = [];
        foreach ($updates as $update) {
            $db->table('channels')->where('id', $update['id'])->where('guild_id', $params['guild_id'])->update([
                'position' => $update['position'],
                'parent_id' => $update['parent_id'],
            ]);
            $fresh = $db->table('channels')->where('id', $update['id'])->first();
            $serialized = DiscordSerializer::channel($fresh, false);
            $result[] = $serialized;
            $db->table('gateway_events')->insert([
                'recipients_json' => json_encode(array_map(static fn ($row): string => (string)$row->user_id, $db->table('guild_members')->where('guild_id', $params['guild_id'])->get())),
                'event_name' => 'CHANNEL_UPDATE',
                'event_json' => json_encode($serialized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        response::json($result);
    });

    $router->post('/api/v9/guilds/{guild_id}/channels', static function (array $params): void {
        $user = authentication::requireUser();
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        $type = (int)($body['type'] ?? 0);
        if (!preg_match('/^[a-z0-9_-]{1,100}$/i', $name) || !in_array($type, [0, 2, 4, 5, 13, 15, 16], true)) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->first();
        if (!$membership || !Community::hasPermission($membership, 16)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        if (!$guild) response::notFound();

        $parentId = isset($body['parent_id']) && $body['parent_id'] !== '' ? (string)$body['parent_id'] : null;
        if ($type === 4 && $parentId !== null) response::json(['message' => 'Category channels cannot have a parent category', 'code' => 50035], 400);
        if ($parentId !== null) {
            $parent = $db->table('channels')->where('id', $parentId)->where('guild_id', $guild->id)->first();
            if (!$parent || (int)$parent->type !== 4 || $type === 4) {
                response::json(['message' => 'parent_id must reference a category in this server', 'code' => 50035], 400);
            }
        }
        $overwriteInputs = $body['permission_overwrites'] ?? [];
        if (!is_array($overwriteInputs) || count($overwriteInputs) > 100) {
            response::json(['message' => 'permission_overwrites must be an array of at most 100 items', 'code' => 50035], 400);
        }
        $overwrites = [];
        foreach ($overwriteInputs as $overwrite) {
            if (!is_array($overwrite)) response::json(['message' => 'Invalid permission overwrite', 'code' => 50035], 400);
            $targetId = (string)($overwrite['id'] ?? '');
            $targetType = (int)($overwrite['type'] ?? -1);
            $allow = (string)($overwrite['allow'] ?? '0');
            $deny = (string)($overwrite['deny'] ?? '0');
            if (!preg_match('/^[0-9]{1,20}$/', $targetId)
                || !in_array($targetType, [0, 1], true)
                || !preg_match('/^[0-9]{1,20}$/', $allow)
                || !preg_match('/^[0-9]{1,20}$/', $deny)) {
                response::json(['message' => 'Invalid permission overwrite', 'code' => 50035], 400);
            }
            $target = $targetType === 0
                ? $db->table('guild_roles')->where('guild_id', $guild->id)->where('id', $targetId)->first()
                : $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $targetId)->first();
            if (!$target) response::json(['message' => 'Permission overwrite target not found in this server', 'code' => 50035], 400);
            $key = $targetType . ':' . $targetId;
            if (isset($overwrites[$key])) response::json(['message' => 'Duplicate permission overwrite target', 'code' => 50035], 400);
            Community::requirePermissionBitfieldWithinAuthority((string)$guild->id, $membership, $allow);
            $overwrites[$key] = ['target_id' => $targetId, 'target_type' => $targetType, 'allow_permissions' => $allow, 'deny_permissions' => $deny];
        }

        $channelId = $db->table('channels')->insert([
            'guild_id' => $guild->id,
            'parent_id' => $parentId,
            'type' => $type,
            'position' => (int)($body['position'] ?? 0),
            'name' => $name,
            'topic' => isset($body['topic']) ? mb_substr((string)$body['topic'], 0, 1024) : null,
            'bitrate' => in_array($type, [2, 13], true) ? max(8000, min(384000, (int)($body['bitrate'] ?? 64000))) : null,
            'user_limit' => in_array($type, [2, 13], true) ? max(0, min(99, (int)($body['user_limit'] ?? 0))) : 0,
            'rtc_region' => in_array($type, [2, 13], true) && isset($body['rtc_region']) ? mb_substr((string)$body['rtc_region'], 0, 64) : null,
            'video_quality_mode' => in_array($type, [2, 13], true) && isset($body['video_quality_mode']) ? max(1, min(2, (int)$body['video_quality_mode'])) : null,
            'default_auto_archive_duration' => in_array($type, [15, 16], true) ? max(60, min(10080, (int)($body['default_auto_archive_duration'] ?? 1440))) : null,
            'default_forum_layout' => in_array($type, [15, 16], true) ? max(0, min(2, (int)($body['default_forum_layout'] ?? 0))) : null,
            'default_sort_order' => in_array($type, [15, 16], true) && isset($body['default_sort_order']) ? max(0, min(1, (int)$body['default_sort_order'])) : null,
            'default_tag_setting' => in_array($type, [15, 16], true) && ($body['default_tag_setting'] ?? '') === 'match_exactly' ? 'match_exactly' : 'match_some',
            'flags' => max(0, (int)($body['flags'] ?? 0)),
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $channel = $channelId ? $db->table('channels')->where('id', $channelId)->first() : null;
        if (!$channel) {
            response::json(['message' => 'Channel creation failed', 'code' => 0], 500);
        }
        foreach ($overwrites as $overwrite) {
            $db->table('channel_permission_overwrites')->insert(['channel_id' => $channel->id] + $overwrite);
        }
        $channel = $db->table('channels')->where('id', $channel->id)->first();
        $members = $db->table('guild_members')->where('guild_id', $params['guild_id'])->get();
        $db->table('gateway_events')->insert([
            'recipients_json' => json_encode(array_map(static fn ($row): string => (string)$row->user_id, $members)),
            'event_name' => 'CHANNEL_CREATE',
            'event_json' => json_encode(DiscordSerializer::channel($channel, false), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        response::json(DiscordSerializer::channel($channel, false), 201);
    });

    $router->patch('/api/v9/channels/{channel_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        $body = response::body();
        global $db;
        $updates = [];

        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            $maxLength = $channel->guild_id === null ? 100 : 100;
            if ($name === '' || mb_strlen($name) > $maxLength) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('topic', $body) && $channel->guild_id !== null) {
            $topic = trim((string)$body['topic']);
            $updates['topic'] = $topic === '' ? null : mb_substr($topic, 0, 1024);
        }
        if (array_key_exists('position', $body) && $channel->guild_id !== null) {
            $updates['position'] = max(0, (int)$body['position']);
        }
        if (array_key_exists('parent_id', $body) && $channel->guild_id !== null) {
            $parentId = $body['parent_id'] === null || $body['parent_id'] === '' ? null : (string)$body['parent_id'];
            if ($parentId !== null) {
                $parent = $db->table('channels')->where('id', $parentId)->where('guild_id', $channel->guild_id)->first();
                if (!$parent || (int)$parent->type !== 4 || (int)$channel->type === 4 || $parentId === (string)$channel->id) {
                    response::json(['message' => 'parent_id must reference a different category in this server', 'code' => 50035], 400);
                }
            }
            $updates['parent_id'] = $parentId;
        }
        $overwriteInputs = null;
        if (array_key_exists('permission_overwrites', $body)) {
            if ($channel->guild_id === null || !is_array($body['permission_overwrites']) || count($body['permission_overwrites']) > 100) {
                response::json(['message' => 'Invalid permission_overwrites', 'code' => 50035], 400);
            }
            $overwriteInputs = [];
            foreach ($body['permission_overwrites'] as $overwrite) {
                if (!is_array($overwrite)) response::json(['message' => 'Invalid permission overwrite', 'code' => 50035], 400);
                $targetId = (string)($overwrite['id'] ?? '');
                $targetType = (int)($overwrite['type'] ?? -1);
                $allow = (string)($overwrite['allow'] ?? '0');
                $deny = (string)($overwrite['deny'] ?? '0');
                if (!preg_match('/^[0-9]{1,20}$/', $targetId)
                    || !in_array($targetType, [0, 1], true)
                    || !preg_match('/^[0-9]{1,20}$/', $allow)
                    || !preg_match('/^[0-9]{1,20}$/', $deny)) {
                    response::json(['message' => 'Invalid permission overwrite', 'code' => 50035], 400);
                }
                $target = $targetType === 0
                    ? $db->table('guild_roles')->where('guild_id', $channel->guild_id)->where('id', $targetId)->first()
                    : $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $targetId)->first();
                if (!$target) response::json(['message' => 'Permission overwrite target not found in this server', 'code' => 50035], 400);
                $key = $targetType . ':' . $targetId;
                if (isset($overwriteInputs[$key])) response::json(['message' => 'Duplicate permission overwrite target', 'code' => 50035], 400);
                $overwriteInputs[$key] = ['target_id' => $targetId, 'target_type' => $targetType, 'allow_permissions' => $allow, 'deny_permissions' => $deny];
            }
        }
        if ($channel->guild_id !== null && in_array((int)$channel->type, [2, 13], true)) {
            if (array_key_exists('bitrate', $body)) {
                $bitrate = (int)$body['bitrate'];
                if ($bitrate < 8000 || $bitrate > 384000) response::json(['message' => 'Voice bitrate must be between 8000 and 384000', 'code' => 50035], 400);
                $updates['bitrate'] = $bitrate;
            }
            if (array_key_exists('user_limit', $body)) {
                $limit = (int)$body['user_limit'];
                if ($limit < 0 || $limit > 99) response::json(['message' => 'Voice user limit must be between 0 and 99', 'code' => 50035], 400);
                $updates['user_limit'] = $limit;
            }
            if (array_key_exists('rtc_region', $body)) {
                $region = $body['rtc_region'] === null || $body['rtc_region'] === '' ? null : (string)$body['rtc_region'];
                if ($region !== null && !preg_match('/^[a-z0-9-]{1,64}$/i', $region)) response::json(['message' => 'Invalid RTC region', 'code' => 50035], 400);
                $updates['rtc_region'] = $region;
            }
            if (array_key_exists('video_quality_mode', $body)) {
                $mode = (int)$body['video_quality_mode'];
                if (!in_array($mode, [1, 2], true)) response::json(['message' => 'Invalid video quality mode', 'code' => 50035], 400);
                $updates['video_quality_mode'] = $mode;
            }
        }
        if ($channel->guild_id !== null && in_array((int)$channel->type, [15, 16], true)) {
            if (array_key_exists('default_auto_archive_duration', $body)) {
                $duration = (int)$body['default_auto_archive_duration'];
                if (!in_array($duration, [60, 1440, 4320, 10080], true)) response::json(['message' => 'Invalid default auto archive duration', 'code' => 50035], 400);
                $updates['default_auto_archive_duration'] = $duration;
            }
            if (array_key_exists('default_reaction_emoji', $body)) {
                $emoji = $body['default_reaction_emoji'];
                if ($emoji !== null && (!is_array($emoji) || (empty($emoji['emoji_id']) && empty($emoji['emoji_name'])))) response::json(['message' => 'Invalid default reaction emoji', 'code' => 50035], 400);
                $updates['default_reaction_emoji_json'] = $emoji === null ? null : json_encode($emoji, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (array_key_exists('default_forum_layout', $body)) {
                $layout = (int)$body['default_forum_layout'];
                if (!in_array($layout, [0, 1, 2], true)) response::json(['message' => 'Invalid forum layout', 'code' => 50035], 400);
                $updates['default_forum_layout'] = $layout;
            }
            if (array_key_exists('default_sort_order', $body)) {
                $sortOrder = $body['default_sort_order'] === null ? null : (int)$body['default_sort_order'];
                if ($sortOrder !== null && !in_array($sortOrder, [0, 1], true)) response::json(['message' => 'Invalid forum sort order', 'code' => 50035], 400);
                $updates['default_sort_order'] = $sortOrder;
            }
            if (array_key_exists('default_tag_setting', $body)) {
                $setting = (string)$body['default_tag_setting'];
                if (!in_array($setting, ['match_some', 'match_exactly'], true)) response::json(['message' => 'Invalid default tag setting', 'code' => 50035], 400);
                $updates['default_tag_setting'] = $setting;
            }
        }
        if ($channel->parent_id !== null) {
            if (array_key_exists('archived', $body)) {
                $updates['archived'] = !empty($body['archived']) ? 1 : 0;
                $updates['archived_at'] = !empty($body['archived']) ? date('Y-m-d H:i:s') : null;
            }
            if (array_key_exists('locked', $body)) $updates['locked'] = !empty($body['locked']) ? 1 : 0;
            if (array_key_exists('invitable', $body)) $updates['invitable'] = !empty($body['invitable']) ? 1 : 0;
            if (array_key_exists('auto_archive_duration', $body)) {
                $duration = (int)$body['auto_archive_duration'];
                if (!in_array($duration, [60, 1440, 4320, 10080], true)) response::json(['message' => 'Invalid auto archive duration', 'code' => 50035], 400);
                $updates['auto_archive_duration'] = $duration;
            }
            if (array_key_exists('applied_tags', $body)) {
                if (!is_array($body['applied_tags']) || count($body['applied_tags']) > 20) response::json(['message' => 'Invalid applied tags', 'code' => 50035], 400);
                $parent = $db->table('channels')->where('id', $channel->parent_id)->first();
                if (!$parent || !in_array((int)$parent->type, [15, 16], true)) response::json(['message' => 'Applied tags are only valid in forum threads', 'code' => 50035], 400);
                $tagIds = array_values(array_unique(array_map('strval', $body['applied_tags'])));
                foreach ($tagIds as $tagId) {
                    if (!$db->table('channel_forum_tags')->where('channel_id', $parent->id)->where('id', $tagId)->first()) response::json(['message' => 'A selected tag does not belong to this forum', 'code' => 50035], 400);
                }
                $updates['applied_tags_json'] = $tagIds ? json_encode($tagIds) : null;
            }
        }
        if (array_key_exists('icon', $body) && $channel->guild_id === null && (int)$channel->type === 3) {
            if ($body['icon'] === null || $body['icon'] === '') {
                $updates['icon'] = null;
            } else {
                try {
                    $updates['icon'] = \opencord\MediaStorage::storeDataUri((string)$body['icon'], 'icon', (string)$channel->id);
                } catch (\InvalidArgumentException $exception) {
                    response::json(['message' => $exception->getMessage(), 'code' => 50035], 400);
                }
            }
        }
        if (!$updates && $overwriteInputs === null) {
            response::json(DiscordSerializer::channel($channel, true, (string)$user->id));
        }

        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')
                ->where('guild_id', $channel->guild_id)
                ->where('user_id', $user->id)
                ->first();
            $effectivePermissions = DiscordSerializer::effectiveChannelPermissions($channel, $user);
            $isThreadOwner = $channel->parent_id !== null && (string)($channel->thread_owner_id ?? '') === (string)$user->id;
            $canManage = $membership && (
                ($effectivePermissions & 16) === 16
                || ($effectivePermissions & 8) === 8
                || ($channel->parent_id !== null && ($effectivePermissions & 17179869184) === 17179869184)
                || $isThreadOwner
            );
            if (!$canManage) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            if ($overwriteInputs !== null) {
                foreach ($overwriteInputs as $overwrite) {
                    Community::requirePermissionBitfieldWithinAuthority((string)$channel->guild_id, $membership, (string)$overwrite['allow_permissions']);
                }
            }
        } elseif ((int)$channel->type !== 3) {
            response::json(['message' => 'Direct message channels cannot be renamed', 'code' => 50013], 403);
        }

        if ($updates) {
            $db->table('channels')->where('id', $channel->id)->update($updates);
        }
        if ($overwriteInputs !== null) {
            $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->delete();
            foreach ($overwriteInputs as $overwrite) {
                $db->table('channel_permission_overwrites')->insert(['channel_id' => $channel->id] + $overwrite);
            }
        }
        $fresh = $db->table('channels')->where('id', $channel->id)->first();
        if ($fresh->guild_id !== null) {
            $members = $db->table('guild_members')->where('guild_id', $fresh->guild_id)->get();
            $db->table('gateway_events')->insert([
                'recipients_json' => json_encode(array_map(static fn ($row): string => (string)$row->user_id, $members)),
                'event_name' => 'CHANNEL_UPDATE',
                'event_json' => json_encode(DiscordSerializer::channel($fresh, false), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        response::json(DiscordSerializer::channel($fresh, true, (string)$user->id));
    });

    $router->delete('/api/v9/channels/{channel_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $channel = $db->table('channels')->where('id', $params['channel_id'])->first();
        if (!$channel) {
            response::notFound();
        }

        if ($channel->guild_id === null) {
            $recipient = $db->table('channel_recipients')
                ->where('channel_id', $channel->id)
                ->where('user_id', $user->id)
                ->first();
            if (!$recipient) {
                response::notFound();
            }
            $db->table('channel_recipients')
                ->where('channel_id', $channel->id)
                ->where('user_id', $user->id)
                ->update(['hidden' => 1]);
        } else {
            $membership = $db->table('guild_members')
                ->where('guild_id', $channel->guild_id)
                ->where('user_id', $user->id)
                ->first();
            if (!$membership || (!Community::hasPermission($membership, 16) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
            $db->table('messages')->where('channel_id', $channel->id)->delete();
            $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->delete();
            $db->table('channels')->where('id', $channel->id)->delete();
        }
        http_response_code(204);
        exit;
    });

    $router->get('/api/v9/channels/{channel_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        response::json(DiscordSerializer::channel($channel, true, (string)$user->id));
    });

    $router->get('/api/v9/channels/{channel_id}/messages/{message_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $serialized = DiscordSerializer::message($message, (string)$user->id);
        if ($serialized === null) response::notFound();
        response::json($serialized);
    });

    $router->get('/api/v9/channels/{channel_id}/messages', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;

        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $query = $db->table('messages')->where('channel_id', $channel->id);
        $ascending = false;
        if (!empty($_GET['before'])) {
            $query->where('id', '<', (int)$_GET['before']);
        } elseif (!empty($_GET['after'])) {
            $query->where('id', '>', (int)$_GET['after']);
            $ascending = true;
        } elseif (!empty($_GET['around'])) {
            $around = max(1, (int)$_GET['around']);
            $half = (int)floor($limit / 2);
            $query->whereBetween('id', max(1, $around - $half), $around + $half);
        }
        $rows = $query->orderBy('id', $ascending ? 'asc' : 'desc')->limit($limit)->get();
        $messages = [];
        foreach ($rows as $row) {
            $serialized = DiscordSerializer::message($row, (string)$user->id);
            if ($serialized !== null) {
                $messages[] = $serialized;
            }
        }
        response::json($messages);
    });

    $router->post('/api/v9/channels/{channel_id}/messages', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        if (!DiscordSerializer::canSendMessage($channel, $user)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $body = response::body();
        $content = (string)($body['content'] ?? '');
        if ((trim($content) === '' && empty($body['embeds']) && empty($body['components']) && empty($body['poll']) && empty($body['attachments'])) || mb_strlen($content) > 2000) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $attachmentUploads = [];
        if (isset($body['attachments'])) {
            if (!is_array($body['attachments']) || count($body['attachments']) > 10) {
                response::json(['message' => 'Invalid attachments', 'code' => 50035], 400);
            }
            foreach ($body['attachments'] as $attachment) {
                if (!is_array($attachment) || empty($attachment['uploaded_filename'])) {
                    response::json(['message' => 'Attachment upload has not completed', 'code' => 50035], 400);
                }
                $pending = $db->table('pending_uploads')
                    ->where('object_key', (string)$attachment['uploaded_filename'])
                    ->where('user_id', $user->id)
                    ->where('channel_id', $channel->id)
                    ->where('expires_at', '>', date('Y-m-d H:i:s'))
                    ->first();
                if (!$pending || (string)$pending->client_id !== (string)($attachment['id'] ?? '')) {
                    response::json(['message' => 'Attachment upload is invalid or expired', 'code' => 50035], 400);
                }
                try {
                    if (!S3Storage::objectExists((string)$pending->object_key, (int)$pending->file_size)) {
                        response::json(['message' => 'Attachment upload is missing or has an unexpected size', 'code' => 50035], 400);
                    }
                } catch (Throwable $error) {
                    error_log('OpenCord attachment verification failed: ' . $error->getMessage());
                    response::json(['message' => 'Could not verify the uploaded attachment', 'code' => 0], 503);
                }
                $attachmentUploads[] = ['pending' => $pending, 'description' => isset($attachment['description']) ? mb_substr((string)$attachment['description'], 0, 1024) : null];
            }
        }
        $messageId = $db->table('messages')->insert([
            'channel_id' => $channel->id,
            'guild_id' => $channel->guild_id,
            'author_id' => $user->id,
            'content' => $content,
            'embeds_json' => isset($body['embeds']) && is_array($body['embeds']) ? json_encode(array_slice($body['embeds'], 0, 10), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'components_json' => isset($body['components']) && is_array($body['components']) ? json_encode(array_slice($body['components'], 0, 5), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'flags' => (int)($body['flags'] ?? 0),
            'message_type' => isset($body['message_reference']) ? 19 : 0,
            'message_reference_json' => isset($body['message_reference']) ? json_encode($body['message_reference'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'sticker_items_json' => isset($body['sticker_ids']) && is_array($body['sticker_ids']) ? json_encode(array_map(static fn ($id): array => ['id' => (string)$id, 'name' => null, 'format_type' => null], $body['sticker_ids'])) : null,
            'allowed_mentions_json' => isset($body['allowed_mentions']) && is_array($body['allowed_mentions']) ? json_encode($body['allowed_mentions']) : null,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $message = $messageId ? $db->table('messages')->where('id', $messageId)->first() : null;
        if (!$message) {
            response::json(['message' => 'Message creation failed', 'code' => 0], 500);
        }

        foreach ($attachmentUploads as $upload) {
            $pending = $upload['pending'];
            $db->table('message_attachments')->insert([
                'message_id' => $message->id,
                'filename' => (string)$pending->filename,
                'description' => $upload['description'],
                'content_type' => (string)$pending->content_type,
                'size' => (int)$pending->file_size,
                'url' => (string)$pending->public_url,
                'proxy_url' => (string)$pending->public_url,
                'object_key' => (string)$pending->object_key,
            ]);
            $db->table('pending_uploads')->where('id', $pending->id)->delete();
        }

        $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $message->id]);
        if (preg_match_all('/<@!?([0-9]{1,20})>/', $content, $mentionMatches)) {
            foreach (array_unique($mentionMatches[1]) as $mentionedId) {
                if ($db->table('users')->where('id', $mentionedId)->first()) $db->table('message_mentions')->insert(['message_id' => $message->id, 'mentioned_user_id' => $mentionedId]);
            }
        }
        if (isset($body['poll']) && is_array($body['poll'])) {
            $poll = $body['poll'];
            $question = trim((string)($poll['question']['text'] ?? ''));
            $rawAnswers = $poll['answers'] ?? [];
            if ($question === '' || mb_strlen($question) > 300 || !is_array($rawAnswers) || count($rawAnswers) < 2 || count($rawAnswers) > 10) {
                $db->table('messages')->where('id', $message->id)->delete();
                response::json(['message' => 'Invalid poll question or answers', 'code' => 50035], 400);
            }
            $answers = [];
            foreach (array_values($rawAnswers) as $index => $answer) {
                $text = trim((string)($answer['poll_media']['text'] ?? $answer['text'] ?? ''));
                if ($text === '' || mb_strlen($text) > 55) response::json(['message' => 'Poll answers must contain 1 to 55 characters', 'code' => 50035], 400);
                $answers[] = ['answer_id' => $index + 1, 'text' => $text, 'poll_media' => ['text' => $text, 'emoji' => $answer['poll_media']['emoji'] ?? null]];
            }
            $duration = max(1, min(168, (int)($poll['duration'] ?? 24)));
            $db->table('message_polls')->insert([
                'message_id' => $message->id,
                'question_text' => $question,
                'answers_json' => json_encode($answers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'duration_hours' => $duration,
                'allow_multiselect' => !empty($poll['allow_multiselect']) ? 1 : 0,
                'layout_type' => (int)($poll['layout_type'] ?? 1),
                'expires_at' => date('Y-m-d H:i:s', time() + $duration * 3600),
            ]);
        }
        $freshMessage = $db->table('messages')->where('id', $message->id)->first();
        response::json(DiscordSerializer::message($freshMessage, (string)$user->id), 201);
    });

    $router->patch('/api/v9/channels/{channel_id}/messages/{message_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        $body = response::body();
        $content = (string)($body['content'] ?? '');
        if (trim($content) === '' || mb_strlen($content) > 2000) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) {
            response::notFound();
        }
        if ((string)$message->author_id !== (string)$user->id) {
            response::json(['message' => 'You can only edit your own messages', 'code' => 50013], 403);
        }
        $updates = ['content' => $content, 'edited_at' => date('Y-m-d H:i:s')];
        if (isset($body['embeds']) && is_array($body['embeds'])) $updates['embeds_json'] = json_encode(array_slice($body['embeds'], 0, 10), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (isset($body['components']) && is_array($body['components'])) $updates['components_json'] = json_encode(array_slice($body['components'], 0, 5), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $db->table('messages')->where('id', $message->id)->update($updates);
        $db->table('message_mentions')->where('message_id', $message->id)->delete();
        if (preg_match_all('/<@!?([0-9]{1,20})>/', $content, $mentionMatches)) {
            foreach (array_unique($mentionMatches[1]) as $mentionedId) {
                if ($db->table('users')->where('id', $mentionedId)->first()) $db->table('message_mentions')->insert(['message_id' => $message->id, 'mentioned_user_id' => $mentionedId]);
            }
        }
        $fresh = $db->table('messages')->where('id', $message->id)->first();
        response::json(DiscordSerializer::message($fresh, (string)$user->id));
    });

    $router->delete('/api/v9/channels/{channel_id}/messages/{message_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) {
            response::notFound();
        }
        if ((string)$message->author_id !== (string)$user->id) {
            response::json(['message' => 'You can only delete your own messages', 'code' => 50013], 403);
        }
        $attachments = $db->table('message_attachments')->where('message_id', $message->id)->get();
        foreach ($attachments as $attachment) {
            if (!empty($attachment->object_key)) {
                try {
                    S3Storage::deleteObject((string)$attachment->object_key);
                } catch (Throwable $error) {
                    error_log('OpenCord message attachment deletion failed: ' . $error->getMessage());
                    response::json(['message' => 'Could not remove message attachment storage', 'code' => 0], 503);
                }
            }
        }
        $db->table('message_attachments')->where('message_id', $message->id)->delete();
        $db->table('message_mentions')->where('message_id', $message->id)->delete();
        $db->table('message_polls')->where('message_id', $message->id)->delete();
        $db->table('message_poll_votes')->where('message_id', $message->id)->delete();
        $db->table('messages')->where('id', $message->id)->delete();
        if ((string)$channel->last_message_id === (string)$message->id) {
            $previous = $db->table('messages')->where('channel_id', $channel->id)->orderBy('id', 'desc')->first();
            $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $previous ? $previous->id : null]);
        }
        http_response_code(204);
        exit;
    });

    // The original web client negotiates direct object-storage uploads before creating a message.
    $router->post('/api/v9/channels/{channel_id}/attachments', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        if (!DiscordSerializer::canSendMessage($channel, $user)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        if (!S3Storage::configured()) {
            response::json(['message' => 'Attachment storage is not configured', 'code' => 0], 503);
        }
        $body = response::body();
        $files = $body['files'] ?? null;
        if (!is_array($files) || count($files) < 1 || count($files) > 10) {
            response::json(['message' => 'files must contain between 1 and 10 upload descriptors', 'code' => 50035], 400);
        }
        global $db;
        $expiredUploads = $db->table('pending_uploads')->where('expires_at', '<', date('Y-m-d H:i:s'))->get();
        foreach ($expiredUploads as $expired) {
            try {
                S3Storage::deleteObject((string)$expired->object_key);
                $db->table('pending_uploads')->where('id', $expired->id)->delete();
            } catch (Throwable $error) {
                error_log('OpenCord expired upload cleanup failed: ' . $error->getMessage());
            }
        }
        $uploads = [];
        foreach (array_values($files) as $index => $file) {
            if (!is_array($file)) response::json(['message' => 'Invalid attachment descriptor', 'code' => 50035], 400);
            $clientId = (string)($file['id'] ?? $index);
            $filename = basename(str_replace('\\', '/', trim((string)($file['filename'] ?? ''))));
            $size = (int)($file['file_size'] ?? $file['size'] ?? 0);
            $contentType = trim((string)($file['content_type'] ?? 'application/octet-stream'));
            if (!preg_match('/^[0-9]{1,4}$/', $clientId) || $filename === '' || mb_strlen($filename) > 255
                || $size < 1 || $size > 25 * 1024 * 1024
                || !preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $contentType) || strlen($contentType) > 128) {
                response::json(['message' => 'Invalid attachment metadata', 'code' => 50035], 400);
            }
            $key = 'uploads/' . (string)$user->id . '/' . (string)$channel->id . '/' . bin2hex(random_bytes(20)) . '/' . $filename;
            try {
                $signed = S3Storage::presignPut($key, $contentType, 900);
            } catch (Throwable $error) {
                error_log('OpenCord attachment presign failed: ' . $error->getMessage());
                response::json(['message' => 'Could not prepare attachment upload', 'code' => 0], 503);
            }
            $db->table('pending_uploads')->insert([
                'user_id' => $user->id,
                'channel_id' => $channel->id,
                'client_id' => $clientId,
                'object_key' => $key,
                'filename' => $filename,
                'content_type' => $contentType,
                'file_size' => $size,
                'public_url' => $signed['public_url'],
                'expires_at' => date('Y-m-d H:i:s', time() + 900),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $uploads[] = ['id' => $clientId, 'upload_url' => $signed['url'], 'upload_filename' => $key];
        }
        response::json(['attachments' => $uploads]);
    });
    $router->delete('/api/v9/attachments/{attachment_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $attachment = $db->table('message_attachments')->where('id', $params['attachment_id'])->first();
        if (!$attachment) response::notFound();
        $message = $db->table('messages')->where('id', $attachment->message_id)->first();
        if (!$message) response::notFound();
        $channel = DiscordSerializer::requireChannel((string)$message->channel_id, $user);
        if ((string)$message->author_id !== (string)$user->id) {
            $permissions = DiscordSerializer::effectiveChannelPermissions($channel, $user);
            if (($permissions & 8192) !== 8192 && ($permissions & 8) !== 8) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        if (!empty($attachment->object_key)) {
            try {
                S3Storage::deleteObject((string)$attachment->object_key);
            } catch (Throwable $error) {
                error_log('OpenCord attachment deletion failed: ' . $error->getMessage());
                response::json(['message' => 'Could not remove attachment storage', 'code' => 0], 503);
            }
        }
        $db->table('message_attachments')->where('id', $attachment->id)->delete();
        http_response_code(204); exit;
    });
};
