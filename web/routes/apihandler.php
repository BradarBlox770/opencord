<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\DiscordSerializer;
use opencord\response;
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

    $router->post('/error-reporting-proxy/web', static function (): void {
        response::json(["success"=>true]);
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
        $memberships = $db->table('guild_members')->where('user_id', $user->id)->get();
        $guilds = [];

        foreach ($memberships as $membership) {
            $guild = $db->table('guilds')->where('id', $membership->guild_id)->first();
            if (!$guild) {
                continue;
            }
            $guilds[] = [
                'id' => (string)$guild->id,
                'name' => (string)$guild->name,
                'icon' => $guild->icon,
                'owner' => (bool)$membership->is_owner,
                'permissions' => (string)$membership->permissions,
                'features' => [],
                'approximate_member_count' => (int)$guild->member_count,
                'approximate_presence_count' => 0
            ];
        }
        response::json($guilds);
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
        if (!$membership || !\opencord\Community::hasPermission($membership, 32)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $db->table('guilds')->where('id', $params['guild_id'])->update($updates);
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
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
            'roles' => \opencord\Community::roles((string)$guild->id),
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

    $router->post('/api/v9/guilds/{guild_id}/channels', static function (array $params): void {
        $user = authentication::requireUser();
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        $type = (int)($body['type'] ?? 0);
        if (!preg_match('/^[a-z0-9_-]{1,100}$/i', $name) || !in_array($type, [0, 2, 4, 5], true)) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->first();
        if (!$membership || !\opencord\Community::hasPermission($membership, 16)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        if (!$guild) {
            response::notFound();
        }

        $channelId = $db->table('channels')->insert([
            'guild_id' => $guild->id,
            'type' => $type,
            'position' => (int)($body['position'] ?? 0),
            'name' => $name,
            'topic' => isset($body['topic']) ? mb_substr((string)$body['topic'], 0, 1024) : null,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $channel = $channelId ? $db->table('channels')->where('id', $channelId)->first() : null;
        if (!$channel) {
            response::json(['message' => 'Channel creation failed', 'code' => 0], 500);
        }
        response::json(DiscordSerializer::channel($channel, false), 201);
    });

    $router->patch('/api/v9/channels/{channel_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        $body = response::body();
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
        if (!$updates) {
            response::json(DiscordSerializer::channel($channel, true, (string)$user->id));
        }

        global $db;
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')
                ->where('guild_id', $channel->guild_id)
                ->where('user_id', $user->id)
                ->first();
            if (!$membership || (!\opencord\Community::hasPermission($membership, 16) && !\opencord\Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        } elseif ((int)$channel->type !== 3) {
            response::json(['message' => 'Direct message channels cannot be renamed', 'code' => 50013], 403);
        }

        $db->table('channels')->where('id', $channel->id)->update($updates);
        $fresh = $db->table('channels')->where('id', $channel->id)->first();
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
            if (!$membership || (!\opencord\Community::hasPermission($membership, 16) && !\opencord\Community::hasPermission($membership, 8))) {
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
            $serialized = DiscordSerializer::message($row);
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
        if (trim($content) === '' || mb_strlen($content) > 2000) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }

        global $db;
        $messageId = $db->table('messages')->insert([
            'channel_id' => $channel->id,
            'guild_id' => $channel->guild_id,
            'author_id' => $user->id,
            'content' => $content,
            'created_at' => date('Y-m-d H:i:s')
        ]);
        $message = $messageId ? $db->table('messages')->where('id', $messageId)->first() : null;
        if (!$message) {
            response::json(['message' => 'Message creation failed', 'code' => 0], 500);
        }

        $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $message->id]);
        response::json(DiscordSerializer::message($message), 201);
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
        $db->table('messages')->where('id', $message->id)->update([
            'content' => $content,
            'edited_at' => date('Y-m-d H:i:s')
        ]);
        $fresh = $db->table('messages')->where('id', $message->id)->first();
        response::json(DiscordSerializer::message($fresh));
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
        $db->table('messages')->where('id', $message->id)->delete();
        if ((string)$channel->last_message_id === (string)$message->id) {
            $previous = $db->table('messages')->where('channel_id', $channel->id)->orderBy('id', 'desc')->first();
            $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $previous ? $previous->id : null]);
        }
        http_response_code(204);
        exit;
    });
};
