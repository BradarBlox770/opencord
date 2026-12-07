<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\Community;
use opencord\DiscordSerializer;
use opencord\response;
use opencord\router;

return static function (router $router): void {
    $queueEvent = static function (array $recipients, string $event, array $data): void {
        global $db;
        $recipients = array_values(array_unique(array_filter(array_map('strval', $recipients))));
        if (!$recipients) return;
        $db->table('gateway_events')->insert([
            'recipients_json' => json_encode($recipients, JSON_UNESCAPED_SLASHES),
            'event_name' => $event,
            'event_json' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    };

    $channelAudience = static function (object $channel): array {
        global $db;
        if ($channel->guild_id !== null) {
            return array_map(static fn ($row): string => (string)$row->user_id,
                $db->table('guild_members')->where('guild_id', $channel->guild_id)->get());
        }
        return array_map(static fn ($row): string => (string)$row->user_id,
            $db->table('channel_recipients')->where('channel_id', $channel->id)->where('hidden', 0)->get());
    };

    $router->post('/api/v9/channels/{channel_id}/messages/{message_id}/crosspost', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        if ((int)$channel->type !== 5) response::json(['message' => 'Crossposting is only available in announcement channels', 'code' => 50024], 400);
        if (!DiscordSerializer::canSendMessage($channel, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        global $db; $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first(); if (!$message) response::notFound();
        $flags = (int)($message->flags ?? 0) | 1;
        $db->table('messages')->where('id', $message->id)->update(['flags' => $flags]);
        $fresh = $db->table('messages')->where('id', $message->id)->first(); $serialized = DiscordSerializer::message($fresh, (string)$user->id);
        $queueEvent($channelAudience($channel), 'MESSAGE_UPDATE', $serialized);
        response::json($serialized);
    });

    $router->get('/api/v9/channels/{channel_id}/pins', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $rows = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->orderBy('pinned_at', 'desc')->limit(250)->get();
        $messages = [];
        foreach ($rows as $row) {
            $message = DiscordSerializer::message($row, (string)$user->id);
            if ($message !== null) $messages[] = $message;
        }
        response::json($messages);
    });

    $router->put('/api/v9/channels/{channel_id}/pins/{message_id}', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        if (!(bool)$message->pinned) {
            $existingPins = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->get();
            if (count($existingPins) >= 250) {
                response::json(['message' => 'Maximum number of pinned messages reached', 'code' => 30003], 400);
            }
            $db->table('messages')->where('id', $message->id)->update(['pinned' => 1, 'pinned_at' => gmdate('Y-m-d H:i:s')]);
            $queueEvent($channelAudience($channel), 'CHANNEL_PINS_UPDATE', [
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'channel_id' => (string)$channel->id,
                'last_pin_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
            ]);
        }
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/pins/{message_id}', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        if ((bool)$message->pinned) {
            $db->table('messages')->where('id', $message->id)->update(['pinned' => 0, 'pinned_at' => null]);
            $latestPin = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->orderBy('pinned_at', 'desc')->first();
            $lastPinTimestamp = $latestPin && $latestPin->pinned_at ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$latestPin->pinned_at . ' UTC')) : null;
            $queueEvent($channelAudience($channel), 'CHANNEL_PINS_UPDATE', [
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'channel_id' => (string)$channel->id,
                'last_pin_timestamp' => $lastPinTimestamp,
            ]);
        }
        http_response_code(204); exit;
    });

    $router->post('/api/v9/channels/{channel_id}/typing', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        if (!DiscordSerializer::canSendMessage($channel, $user)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $queueEvent($channelAudience($channel), 'TYPING_START', [
            'channel_id' => (string)$channel->id,
            'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
            'user_id' => (string)$user->id,
            'timestamp' => time(),
        ]);
        http_response_code(204); exit;
    });

    $router->put('/api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}/@me', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        $emojiKey = (string)$params['emoji'];
        if ($emojiKey === '' || mb_strlen($emojiKey) > 128) response::json(['message' => 'Invalid emoji', 'code' => 50035], 400);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $existingEmoji = $db->table('message_reactions')->where('message_id', $message->id)->where('emoji_key', $emojiKey)->first();
            $permissions = DiscordSerializer::effectiveChannelPermissions($channel, $user);
            if (($permissions & 8) !== 8 && ($permissions & 64) !== 64 && !$existingEmoji) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        $existing = $db->table('message_reactions')->where('message_id', $message->id)->where('user_id', $user->id)->where('emoji_key', $emojiKey)->first();
        if (!$existing) {
            $db->table('message_reactions')->insert([
                'message_id' => $message->id,
                'channel_id' => $channel->id,
                'guild_id' => $channel->guild_id,
                'user_id' => $user->id,
                'emoji_key' => $emojiKey,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $emojiParts = explode(':', $emojiKey, 2);
            $emoji = count($emojiParts) === 2 ? ['id' => $emojiParts[1], 'name' => $emojiParts[0]] : ['id' => null, 'name' => $emojiKey];
            $queueEvent($channelAudience($channel), 'MESSAGE_REACTION_ADD', [
                'user_id' => (string)$user->id,
                'channel_id' => (string)$channel->id,
                'message_id' => (string)$message->id,
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'member' => null,
                'emoji' => $emoji,
                'burst' => false,
                'type' => 0,
            ]);
        }
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}/@me', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $emojiKey = (string)$params['emoji'];
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $deleted = $db->table('message_reactions')->where('message_id', $message->id)->where('user_id', $user->id)->where('emoji_key', $emojiKey)->delete();
        if ($deleted) {
            $parts = explode(':', $emojiKey, 2);
            $queueEvent($channelAudience($channel), 'MESSAGE_REACTION_REMOVE', [
                'user_id' => (string)$user->id, 'channel_id' => (string)$channel->id,
                'message_id' => (string)$message->id,
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'emoji' => count($parts) === 2 ? ['id' => $parts[1], 'name' => $parts[0]] : ['id' => null, 'name' => $emojiKey],
                'burst' => false, 'type' => 0,
            ]);
        }
        http_response_code(204); exit;
    });


    $router->delete('/api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        $emojiKey = (string)$params['emoji'];
        $db->table('message_reactions')->where('message_id', $message->id)->where('emoji_key', $emojiKey)->delete();
        $parts = explode(':', $emojiKey, 2);
        $queueEvent($channelAudience($channel), 'MESSAGE_REACTION_REMOVE_EMOJI', [
            'channel_id' => (string)$channel->id,
            'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
            'message_id' => (string)$message->id,
            'emoji' => count($parts) === 2 ? ['id' => $parts[1], 'name' => $parts[0]] : ['id' => null, 'name' => $emojiKey],
            'burst' => false,
            'type' => 0,
        ]);
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/messages/{message_id}/reactions', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        $db->table('message_reactions')->where('message_id', $message->id)->delete();
        $queueEvent($channelAudience($channel), 'MESSAGE_REACTION_REMOVE_ALL', [
            'channel_id' => (string)$channel->id,
            'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
            'message_id' => (string)$message->id,
        ]);
        http_response_code(204); exit;
    });

    $router->get('/api/v9/guilds/{guild_id}/threads/active', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $user->id)->first();
        if (!$membership) response::notFound();
        $rows = $db->table('channels')->where('guild_id', $params['guild_id'])->whereNotNull('parent_id')->where('archived', 0)->orderBy('id', 'desc')->get();
        $threads = []; $members = [];
        foreach ($rows as $thread) {
            $threads[] = DiscordSerializer::channel($thread);
            $threadMembers = $db->table('thread_members')->where('channel_id', $thread->id)->get();
            foreach ($threadMembers as $threadMember) $members[] = [
                'id' => (string)$thread->id,
                'user_id' => (string)$threadMember->user_id,
                'join_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$threadMember->joined_at)),
                'flags' => (int)$threadMember->flags,
            ];
        }
        response::json(['threads' => $threads, 'members' => $members]);
    });

    $router->get('/api/v9/channels/{channel_id}/messages/{message_id}/reactions/{emoji}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $emojiKey = (string)$params['emoji'];
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $query = $db->table('message_reactions')->where('message_id', $message->id)->where('emoji_key', $emojiKey);
        if (!empty($_GET['after'])) $query->where('user_id', '>', (string)$_GET['after']);
        $rows = $query->orderBy('user_id', 'asc')->limit($limit)->get();
        $users = [];
        foreach ($rows as $row) {
            $target = $db->table('users')->where('id', $row->user_id)->first();
            if ($target) $users[] = authentication::serializeUser($target);
        }
        response::json($users);
    });

    // Exact route aliases used by the supplied Web client. The older /pins
    // routes remain available for clients built against the earlier API shape.
    $router->get('/api/v9/channels/{channel_id}/messages/pins', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $rows = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->orderBy('pinned_at', 'desc')->limit(250)->get();
        $messages = [];
        foreach ($rows as $row) {
            $message = DiscordSerializer::message($row, (string)$user->id);
            if ($message !== null) $messages[] = $message;
        }
        response::json($messages);
    });

    $router->put('/api/v9/channels/{channel_id}/messages/pins/{message_id}', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        if (!(bool)$message->pinned) {
            $existingPins = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->get();
            if (count($existingPins) >= 250) response::json(['message' => 'Maximum number of pinned messages reached', 'code' => 30003], 400);
            $db->table('messages')->where('id', $message->id)->update(['pinned' => 1, 'pinned_at' => gmdate('Y-m-d H:i:s')]);
            $queueEvent($channelAudience($channel), 'CHANNEL_PINS_UPDATE', [
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'channel_id' => (string)$channel->id,
                'last_pin_timestamp' => gmdate('Y-m-d\\TH:i:s.000\\Z'),
            ]);
        }
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/messages/pins/{message_id}', static function (array $params) use ($channelAudience, $queueEvent): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $params['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
            if (!$membership || (!Community::hasPermission($membership, 8192) && !Community::hasPermission($membership, 8))) {
                response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
            }
        }
        if ((bool)$message->pinned) {
            $db->table('messages')->where('id', $message->id)->update(['pinned' => 0, 'pinned_at' => null]);
            $latestPin = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->orderBy('pinned_at', 'desc')->first();
            $lastPinTimestamp = $latestPin && $latestPin->pinned_at ? gmdate('Y-m-d\\TH:i:s.000\\Z', strtotime((string)$latestPin->pinned_at . ' UTC')) : null;
            $queueEvent($channelAudience($channel), 'CHANNEL_PINS_UPDATE', [
                'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
                'channel_id' => (string)$channel->id,
                'last_pin_timestamp' => $lastPinTimestamp,
            ]);
        }
        http_response_code(204); exit;
    });

    $router->post('/api/v9/channels/{channel_id}/pins/ack', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $latestPin = $db->table('messages')
            ->where('channel_id', $channel->id)
            ->where('pinned', 1)
            ->orderBy('pinned_at', 'desc')
            ->first();
        $lastPinTimestamp = $latestPin && $latestPin->pinned_at
            ? gmdate('Y-m-d H:i:s', strtotime((string)$latestPin->pinned_at . ' UTC'))
            : null;
        $readState = $db->table('channel_read_states')
            ->where('user_id', $user->id)
            ->where('channel_id', $channel->id)
            ->first();
        if ($readState) {
            $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update(['last_pin_timestamp' => $lastPinTimestamp]);
        } else {
            $db->table('channel_read_states')->insert([
                'user_id' => $user->id,
                'channel_id' => $channel->id,
                'last_message_id' => null,
                'last_pin_timestamp' => $lastPinTimestamp,
            ]);
        }
        http_response_code(204); exit;
    });

    $router->put('/api/v9/channels/{channel_id}/pins/ack', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $latestPin = $db->table('messages')->where('channel_id', $channel->id)->where('pinned', 1)->orderBy('pinned_at', 'desc')->first();
        $timestamp = $latestPin && $latestPin->pinned_at
            ? gmdate('Y-m-d H:i:s', strtotime((string)$latestPin->pinned_at . ' UTC')) : null;
        $existing = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
        if ($existing) $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update(['last_pin_timestamp' => $timestamp]);
        else $db->table('channel_read_states')->insert(['user_id' => $user->id, 'channel_id' => $channel->id, 'last_message_id' => null, 'last_pin_timestamp' => $timestamp]);
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/pins/ack', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($params['channel_id'], $user);
        global $db;
        $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update(['last_pin_timestamp' => null]);
        http_response_code(204); exit;
    });

    // The original client searches at guild scope, not only channel scope.
    // Group results by channel as expected by the Discord search response.
    $router->get('/api/v9/guilds/{guild_id}/messages/search', static function (array $params): void {
        $user = authentication::requireUser();
        [$guild] = Community::requireMembership((string)$params['guild_id'], $user);
        $queryText = trim((string)($_GET['content'] ?? $_GET['q'] ?? ''));
        $authorId = isset($_GET['author_id']) ? (string)$_GET['author_id'] : '';
        $mentionId = isset($_GET['mentions']) ? (string)$_GET['mentions'] : '';
        $has = $_GET['has'] ?? [];
        if (is_string($has)) $has = preg_split('/[,;]/', $has, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!is_array($has)) $has = [];
        $has = array_values(array_unique(array_map('strtolower', array_map('strval', $has))));
        $allowedHas = ['link', 'embed', 'file', 'image', 'video', 'audio', 'sticker', 'poll'];
        foreach ($has as $flag) if (!in_array($flag, $allowedHas, true)) response::json(['message' => 'Unsupported search filter', 'code' => 50035], 400);
        if ($queryText === '' && $authorId === '' && $mentionId === '' && !$has && empty($_GET['pinned'])) {
            response::json(['message' => 'At least one search filter is required', 'code' => 50035], 400);
        }
        if (mb_strlen($queryText) > 200) response::json(['message' => 'A valid search query is required', 'code' => 50035], 400);
        if ($authorId !== '' && !preg_match('/^[0-9]{1,20}$/', $authorId)) response::json(['message' => 'Invalid author id', 'code' => 50035], 400);
        if ($mentionId !== '' && !preg_match('/^[0-9]{1,20}$/', $mentionId)) response::json(['message' => 'Invalid mention id', 'code' => 50035], 400);

        global $db;
        $visibleChannelIds = [];
        foreach ($db->table('channels')->where('guild_id', $guild->id)->get() as $channel) {
            if (DiscordSerializer::canAccessChannel($channel, $user)) $visibleChannelIds[] = (string)$channel->id;
        }
        if (!$visibleChannelIds) response::json(['messages' => [], 'total_results' => 0, 'analytics_id' => null, 'has_more' => false]);
        if (!empty($_GET['channel_id'])) {
            $requestedChannel = (string)$_GET['channel_id'];
            if (!in_array($requestedChannel, $visibleChannelIds, true)) response::json(['messages' => [], 'total_results' => 0, 'analytics_id' => null, 'has_more' => false]);
            $visibleChannelIds = [$requestedChannel];
        }

        $query = $db->table('messages')->where('guild_id', $guild->id)->whereIn('channel_id', $visibleChannelIds);
        if ($queryText !== '') $query->where('content', 'LIKE', '%' . addcslashes($queryText, '%_\\') . '%');
        if ($authorId !== '') $query->where('author_id', $authorId);
        if (!empty($_GET['pinned'])) $query->where('pinned', 1);
        if (!empty($_GET['before']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['before'])) $query->where('id', '<', (string)$_GET['before']);
        if (!empty($_GET['after']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['after'])) $query->where('id', '>', (string)$_GET['after']);
        if ($mentionId !== '') {
            $mentionedRows = $db->table('message_mentions')->where('mentioned_user_id', $mentionId)->get();
            $mentionedIds = array_values(array_unique(array_map(static fn ($row): string => (string)$row->message_id, $mentionedRows)));
            if (!$mentionedIds) response::json(['messages' => [], 'total_results' => 0, 'analytics_id' => null, 'has_more' => false]);
            $query->whereIn('id', $mentionedIds);
        }
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $order = strtolower((string)($_GET['sort_order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $fetchLimit = $has ? min(500, $limit * 5 + 1) : $limit + 1;
        $rows = $query->orderBy('id', $order)->limit($fetchLimit)->get();
        $candidatesMore = count($rows) > $fetchLimit - 1;
        $matchesHas = static function (object $row) use ($has, $db): bool {
            foreach ($has as $flag) {
                if ($flag === 'link' && !preg_match('#https?://\\S+#i', (string)$row->content)) return false;
                if ($flag === 'embed' && (!$row->embeds_json || !json_decode((string)$row->embeds_json, true))) return false;
                if ($flag === 'sticker' && (!$row->sticker_items_json || !json_decode((string)$row->sticker_items_json, true))) return false;
                if ($flag === 'poll' && !$db->table('message_polls')->where('message_id', $row->id)->first()) return false;
                if (in_array($flag, ['file', 'image', 'video', 'audio'], true)) {
                    $attachments = $db->table('message_attachments')->where('message_id', $row->id)->get();
                    $found = false;
                    foreach ($attachments as $attachment) {
                        $type = strtolower((string)($attachment->content_type ?? ''));
                        if ($flag === 'file' || str_starts_with($type, $flag . '/')) { $found = true; break; }
                    }
                    if (!$found) return false;
                }
            }
            return true;
        };
        $filtered = [];
        foreach ($rows as $row) if ($matchesHas($row)) $filtered[] = $row;
        $hasMore = count($filtered) > $limit || ($has && $candidatesMore);
        if (count($filtered) > $limit) $filtered = array_slice($filtered, 0, $limit);
        $groups = [];
        foreach ($filtered as $row) {
            $serialized = DiscordSerializer::message($row, (string)$user->id);
            if ($serialized !== null) $groups[(string)$row->channel_id][] = $serialized;
        }
        response::json([
            'messages' => array_values($groups),
            'total_results' => count($filtered),
            'analytics_id' => null,
            'has_more' => $hasMore,
        ]);
    });;
};
