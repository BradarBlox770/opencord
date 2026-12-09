<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\Community;
use opencord\DiscordSerializer;
use opencord\MediaStorage;
use opencord\S3Storage;
use opencord\response;
use opencord\router;

return static function (router $router): void {
    $json = static function (?string $value, array $fallback = []): array {
        $decoded = $value ? json_decode($value, true) : $fallback;
        return is_array($decoded) ? $decoded : $fallback;
    };
    $queue = static function (array $recipients, string $event, array $data): void {
        global $db;
        $recipients = array_values(array_unique(array_map('strval', $recipients)));
        if (!$recipients) return;
        $db->table('gateway_events')->insert([
            'recipients_json' => json_encode($recipients),
            'event_name' => $event,
            'event_json' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    };
    $audit = static function (string $guildId, ?string $actorId, ?string $targetId, int $action, ?string $reason = null, array $changes = []): void {
        global $db;
        $db->table('guild_audit_logs')->insert([
            'guild_id' => $guildId, 'user_id' => $actorId, 'target_id' => $targetId,
            'action_type' => $action, 'reason' => $reason,
            'changes_json' => $changes ? json_encode($changes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    };
    $members = static function (string $guildId): array {
        global $db;
        return array_map(static fn ($r): string => (string)$r->user_id,
            $db->table('guild_members')->where('guild_id', $guildId)->get());
    };
    $membership = static function (string $guildId, object $user): object {
        [, $member] = Community::requireMembership($guildId, $user);
        return $member;
    };
    $requireGuildPermission = static function (string $guildId, object $user, int $permission) use ($membership): object {
        $member = $membership($guildId, $user);
        Community::requirePermission($member, $permission);
        return $member;
    };
    $event = static function (object $row, int $userCount = 0): array {
        return [
            'id' => (string)$row->id, 'guild_id' => (string)$row->guild_id,
            'channel_id' => $row->channel_id === null ? null : (string)$row->channel_id,
            'creator_id' => (string)$row->creator_id, 'name' => (string)$row->name,
            'description' => $row->description, 'image' => $row->image,
            'scheduled_start_time' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->scheduled_start_time)),
            'scheduled_end_time' => $row->scheduled_end_time ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->scheduled_end_time)) : null,
            'privacy_level' => (int)$row->privacy_level, 'status' => (int)$row->status,
            'entity_type' => (int)$row->entity_type,
            'entity_id' => $row->entity_id === null ? null : (string)$row->entity_id,
            'entity_metadata' => $row->entity_metadata_json ? (json_decode((string)$row->entity_metadata_json, true) ?: null) : null,
            'user_count' => $userCount,
        ];
    };
    $requireEvent = static function (string $id): object {
        global $db;
        $row = $db->table('scheduled_events')->where('id', $id)->first();
        if (!$row) response::notFound();
        return $row;
    };
    $requireChannel = static function (string $id, object $user): object {
        return DiscordSerializer::requireChannel($id, $user);
    };

    // Nitro is operator-managed in the users table; this API never exposes purchase or checkout flows.

    $router->get('/api/v9/users/@me/notes', static function (): void {
        $user = authentication::requireUser(); global $db; $rows = $db->table('user_notes')->where('user_id', $user->id)->get(); $notes = [];
        foreach ($rows as $r) $notes[(string)$r->target_id] = (string)$r->note;
        response::json($notes);
    });
    $router->get('/api/v9/users/@me/notes/{target_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db;
        $row = $db->table('user_notes')->where('user_id', $user->id)->where('target_id', $p['target_id'])->first();
        response::json(['note' => $row ? (string)$row->note : '']);
    });
    $router->put('/api/v9/users/@me/notes/{target_id}', static function (array $p): void {
        $user = authentication::requireUser(); $body = response::body();
        $note = (string)($body['note'] ?? '');
        if (mb_strlen($note) > 256) response::json(['message' => 'Note must be 256 characters or fewer', 'code' => 50035], 400);
        global $db;
        $target = $db->table('users')->where('id', $p['target_id'])->first();
        if (!$target) response::notFound();
        $existing = $db->table('user_notes')->where('user_id', $user->id)->where('target_id', $p['target_id'])->first();
        if ($existing) $db->table('user_notes')->where('user_id', $user->id)->where('target_id', $p['target_id'])->update(['note' => $note]);
        else $db->table('user_notes')->insert(['user_id' => $user->id, 'target_id' => $p['target_id'], 'note' => $note]);
        response::json(['note' => $note]);
    });
    $router->delete('/api/v9/users/@me/notes/{target_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db;
        $db->table('user_notes')->where('user_id', $user->id)->where('target_id', $p['target_id'])->delete();
        http_response_code(204); exit;
    });

    $router->get('/api/v9/users/@me/notification-settings', static function (): void {
        $user = authentication::requireUser(); global $db; $stored = $db->table('user_settings')->where('user_id', $user->id)->first(); $settings = $stored ? (json_decode((string)$stored->settings_json, true) ?: []) : []; response::json($settings['notification_settings'] ?? ['flags' => 0, 'muted_games' => [], 'version' => 0]);
    });
    $router->patch('/api/v9/users/@me/notification-settings', static function (): void {
        $user = authentication::requireUser(); $body = response::body(); global $db; $stored = $db->table('user_settings')->where('user_id', $user->id)->first(); $settings = $stored ? (json_decode((string)$stored->settings_json, true) ?: []) : []; $current = $settings['notification_settings'] ?? ['flags' => 0, 'muted_games' => [], 'version' => 0]; if (!is_array($current)) $current = []; $current = array_replace($current, $body); $settings['notification_settings'] = $current; $encoded = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); if ($stored) $db->table('user_settings')->where('user_id', $user->id)->update(['settings_json' => $encoded]); else $db->table('user_settings')->insert(['user_id' => $user->id, 'settings_json' => $encoded]); response::json($current);
    });
    $router->get('/api/v9/users/@me/notification-settings/declarative', static function (): void {
        $user = authentication::requireUser(); global $db; $stored = $db->table('user_settings')->where('user_id', $user->id)->first(); $settings = $stored ? (json_decode((string)$stored->settings_json, true) ?: []) : []; response::json($settings['declarative_notification_settings'] ?? ['version' => 0, 'guilds' => []]);
    });
    $router->get('/api/v9/guilds/{guild_id}/notification-settings', static function (array $p) use ($membership): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $stored = $db->table('user_guild_settings')->where('user_id', $user->id)->where('guild_id', $p['guild_id'])->first(); $settings = $stored ? (json_decode((string)$stored->settings_json, true) ?: []) : []; response::json(array_replace(['guild_id' => (string)$p['guild_id'], 'flags' => 0, 'muted' => false, 'mute_config' => null, 'message_notifications' => 0, 'suppress_everyone' => false, 'suppress_roles' => false, 'notify_highlights' => 1, 'version' => 0], $settings));
    });
    $router->patch('/api/v9/guilds/{guild_id}/notification-settings', static function (array $p) use ($membership): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $body = response::body(); global $db; $stored = $db->table('user_guild_settings')->where('user_id', $user->id)->where('guild_id', $p['guild_id'])->first(); $defaults = ['guild_id' => (string)$p['guild_id'], 'flags' => 0, 'muted' => false, 'mute_config' => null, 'message_notifications' => 0, 'suppress_everyone' => false, 'suppress_roles' => false, 'notify_highlights' => 1, 'version' => 0]; $settings = $stored ? (json_decode((string)$stored->settings_json, true) ?: []) : []; $settings = array_replace($defaults, $settings, $body); $encoded = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); if ($stored) $db->table('user_guild_settings')->where('user_id', $user->id)->where('guild_id', $p['guild_id'])->update(['settings_json' => $encoded]); else $db->table('user_guild_settings')->insert(['user_id' => $user->id, 'guild_id' => $p['guild_id'], 'settings_json' => $encoded]); response::json($settings);
    });

    // Read state and acknowledgement endpoints used by unread badges and mention counts.
    $router->get('/api/v9/users/@me/read-states', static function () use ($json): void {
        $user = authentication::requireUser(); global $db;
        $rows = $db->table('channel_read_states')->where('user_id', $user->id)->get();
        $result = [];
        foreach ($rows as $row) $result[] = [
            'channel_id' => (string)$row->channel_id,
            'last_message_id' => $row->last_message_id === null ? null : (string)$row->last_message_id,
            'mention_count' => (int)$row->mention_count,
            'last_pin_timestamp' => $row->last_pin_timestamp ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->last_pin_timestamp)) : null,
        ];
        response::json($result);
    });
    $router->post('/api/v9/read-states/ack-bulk', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $entries = $body['read_states'] ?? $body['entries'] ?? [];
        if (!is_array($entries) || count($entries) > 100) response::json(['message' => 'read_states must contain at most 100 entries', 'code' => 50035], 400);
        global $db;
        $updated = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || empty($entry['channel_id']) || !preg_match('/^[0-9]{1,20}$/', (string)$entry['channel_id'])) {
                response::json(['message' => 'Invalid read state entry', 'code' => 50035], 400);
            }
            $channel = DiscordSerializer::requireChannel((string)$entry['channel_id'], $user);
            $messageId = isset($entry['message_id']) ? (string)$entry['message_id'] : (isset($entry['last_message_id']) ? (string)$entry['last_message_id'] : null);
            if ($messageId !== null && !preg_match('/^[0-9]{1,20}$/', $messageId)) response::json(['message' => 'Invalid read-state message id', 'code' => 50035], 400);
            if ($messageId !== null && !$db->table('messages')->where('id', $messageId)->where('channel_id', $channel->id)->first()) response::notFound();
            $existing = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
            $values = ['last_message_id' => $messageId, 'mention_count' => 0];
            if ($existing) $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update($values);
            else $db->table('channel_read_states')->insert(['user_id' => $user->id, 'channel_id' => $channel->id] + $values);
            $updated[] = ['channel_id' => (string)$channel->id, 'last_message_id' => $messageId];
        }
        response::json(['read_states' => $updated]);
    });

    $router->post('/api/v9/channels/{channel_id}/messages/ack', static function (array $p): void {
        $user = authentication::requireUser(); global $db;
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); $body = response::body();
        $messageId = isset($body['message_id']) ? (string)$body['message_id'] : null;
        if ($messageId !== null && !$db->table('messages')->where('id', $messageId)->where('channel_id', $channel->id)->first()) response::notFound();
        $existing = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
        $data = ['last_message_id' => $messageId, 'mention_count' => 0];
        if ($existing) $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update($data);
        else $db->table('channel_read_states')->insert(['user_id' => $user->id, 'channel_id' => $channel->id] + $data);
        response::json(['token' => $messageId, 'last_message_id' => $messageId]);
    });
    $router->get('/api/v9/channels/{channel_id}/messages/ack', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $state = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
        response::json($state ? [
            'channel_id' => (string)$channel->id,
            'last_message_id' => $state->last_message_id === null ? null : (string)$state->last_message_id,
            'mention_count' => (int)$state->mention_count,
            'last_pin_timestamp' => $state->last_pin_timestamp ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$state->last_pin_timestamp)) : null,
        ] : ['channel_id' => (string)$channel->id, 'last_message_id' => null, 'mention_count' => 0, 'last_pin_timestamp' => null]);
    });
    $router->patch('/api/v9/channels/{channel_id}/messages/ack', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        $body = response::body();
        $messageId = isset($body['message_id']) ? (string)$body['message_id'] : null;
        global $db;
        if ($messageId !== null && !$db->table('messages')->where('id', $messageId)->where('channel_id', $channel->id)->first()) response::notFound();
        $existing = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
        $data = ['last_message_id' => $messageId, 'mention_count' => 0];
        if ($existing) $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update($data);
        else $db->table('channel_read_states')->insert(['user_id' => $user->id, 'channel_id' => $channel->id] + $data);
        response::json(['token' => $messageId, 'last_message_id' => $messageId]);
    });
    $router->delete('/api/v9/channels/{channel_id}/messages/ack', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->delete();
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/users/@me/mentions', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $rows = $db->table('message_mentions')->where('mentioned_user_id', $user->id)->get();
        foreach ($rows as $row) {
            if (!$db->table('user_mention_dismissals')->where('user_id', $user->id)->where('message_id', $row->message_id)->first()) {
                $db->table('user_mention_dismissals')->insert(['user_id' => $user->id, 'message_id' => $row->message_id]);
            }
        }
        http_response_code(204); exit;
    });

    $router->post('/api/v9/channels/{channel_id}/messages/{message_id}/ack', static function (array $p): void {
        $user = authentication::requireUser(); global $db;
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if (!$db->table('messages')->where('id', $p['message_id'])->where('channel_id', $channel->id)->first()) response::notFound();
        $existing = $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->first();
        $data = ['last_message_id' => $p['message_id'], 'mention_count' => 0];
        if ($existing) $db->table('channel_read_states')->where('user_id', $user->id)->where('channel_id', $channel->id)->update($data);
        else $db->table('channel_read_states')->insert(['user_id' => $user->id, 'channel_id' => $channel->id] + $data);
        response::json(['token' => $p['message_id']]);
    });

    $router->get('/api/v9/users/@me/mentions', static function (): void {
        $user = authentication::requireUser(); global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $query = $db->table('message_mentions')->where('mentioned_user_id', $user->id);
        if (!empty($_GET['before'])) $query->where('message_id', '<', (string)$_GET['before']);
        $mentionRows = $query->orderBy('message_id', 'desc')->limit($limit)->get();
        $messages = [];
        foreach ($mentionRows as $mention) {
            if ($db->table('user_mention_dismissals')->where('user_id', $user->id)->where('message_id', $mention->message_id)->first()) continue;
            $message = $db->table('messages')->where('id', $mention->message_id)->first(); if (!$message) continue;
            $channel = $db->table('channels')->where('id', $message->channel_id)->first(); if (!$channel || !DiscordSerializer::canAccessChannel($channel, $user)) continue;
            $serialized = DiscordSerializer::message($message, (string)$user->id); if ($serialized) $messages[] = $serialized;
        }
        response::json($messages);
    });
    $router->delete('/api/v9/users/@me/mentions/{message_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db;
        $exists = $db->table('message_mentions')->where('message_id', $p['message_id'])->where('mentioned_user_id', $user->id)->first();
        if (!$exists) response::notFound();
        if (!$db->table('user_mention_dismissals')->where('user_id', $user->id)->where('message_id', $p['message_id'])->first()) $db->table('user_mention_dismissals')->insert(['user_id' => $user->id, 'message_id' => $p['message_id']]);
        http_response_code(204); exit;
    });

    // Message search is scoped to channels the current user can actually read.
    $router->get('/api/v9/channels/{channel_id}/messages/search', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        $queryText = trim((string)($_GET['content'] ?? $_GET['q'] ?? ''));
        $authorId = isset($_GET['author_id']) ? (string)$_GET['author_id'] : '';
        $has = $_GET['has'] ?? [];
        if (is_string($has)) $has = preg_split('/[,;]/', $has, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!is_array($has)) $has = [];
        $has = array_values(array_unique(array_map('strtolower', array_map('strval', $has))));
        $allowedHas = ['link', 'embed', 'file', 'image', 'video', 'audio', 'sticker', 'poll'];
        foreach ($has as $flag) if (!in_array($flag, $allowedHas, true)) response::json(['message' => 'Unsupported search filter', 'code' => 50035], 400);
        if ($queryText === '' && $authorId === '' && !$has && empty($_GET['pinned'])) response::json(['message' => 'At least one search filter is required', 'code' => 50035], 400);
        if (mb_strlen($queryText) > 200 || ($authorId !== '' && !preg_match('/^[0-9]{1,20}$/', $authorId))) response::json(['message' => 'Invalid search filter', 'code' => 50035], 400);
        global $db;
        $query = $db->table('messages')->where('channel_id', $channel->id);
        if ($queryText !== '') $query->where('content', 'LIKE', '%' . addcslashes($queryText, '%_\\') . '%');
        if ($authorId !== '') $query->where('author_id', $authorId);
        if (!empty($_GET['pinned'])) $query->where('pinned', 1);
        if (!empty($_GET['before']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['before'])) $query->where('id', '<', (string)$_GET['before']);
        if (!empty($_GET['after']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['after'])) $query->where('id', '>', (string)$_GET['after']);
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
        $messages = [];
        foreach ($filtered as $row) {
            $serialized = DiscordSerializer::message($row, (string)$user->id);
            if ($serialized) $messages[] = $serialized;
        }
        response::json(['messages' => $messages, 'total_results' => count($messages), 'analytics_id' => null, 'has_more' => $hasMore]);
    });;

    // Thread and forum API contracts. All lookups are scoped to a readable parent channel.
    $serializeThreadMember = static function (object $row, string $threadId): array {
        return [
            'id' => $threadId,
            'user_id' => (string)$row->user_id,
            'join_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->joined_at)),
            'flags' => (int)($row->flags ?? 0),
        ];
    };
    $serializeThreadMembers = static function (array $threadIds) use ($serializeThreadMember): array {
        global $db;
        if (!$threadIds) return [];
        $rows = $db->table('thread_members')->whereIn('channel_id', $threadIds)->orderBy('joined_at', 'asc')->get();
        $members = [];
        foreach ($rows as $row) $members[] = $serializeThreadMember($row, (string)$row->channel_id);
        return $members;
    };
    $canManageThread = static function (object $thread, object $user): bool {
        if ((string)($thread->thread_owner_id ?? '') === (string)$user->id) return true;
        if ($thread->guild_id === null || $thread->parent_id === null) return false;
        global $db;
        $parent = $db->table('channels')->where('id', $thread->parent_id)->where('guild_id', $thread->guild_id)->first();
        if (!$parent) return false;
        $permissions = DiscordSerializer::effectiveChannelPermissions($parent, $user);
        return ($permissions & 17179869184) === 17179869184 || ($permissions & 8) === 8;
    };
    $archiveCursor = static function (object $query, string $direction, string $cursor): void {
        $cursor = trim($cursor);
        if ($cursor === '') return;
        $timestamp = strtotime($cursor);
        if ($timestamp !== false && preg_match('/[T:\-]/', $cursor)) {
            $query->where('archived_at', $direction === 'before' ? '<' : '>', date('Y-m-d H:i:s', $timestamp));
        } elseif (preg_match('/^[0-9]{1,20}$/', $cursor)) {
            $query->where('id', $direction === 'before' ? '<' : '>', $cursor);
        }
    };

    $router->get('/api/v9/channels/{channel_id}/threads', static function (array $p) use ($requireChannel, $serializeThreadMembers): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 100)));
        $query = $db->table('channels')->where('parent_id', $parent->id)->where('archived', 0);
        if (!empty($_GET['before'])) $query->where('id', '<', (string)$_GET['before']);
        if (!empty($_GET['after'])) $query->where('id', '>', (string)$_GET['after']);
        $rows = $query->orderBy('id', 'desc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $threads = [];
        $ids = [];
        foreach ($rows as $row) {
            if ((int)$row->type === 12 && !$db->table('thread_members')->where('channel_id', $row->id)->where('user_id', $user->id)->first()) {
                $parentPermissions = DiscordSerializer::effectiveChannelPermissions($parent, $user);
                if (($parentPermissions & 17179869184) !== 17179869184 && ($parentPermissions & 8) !== 8) continue;
            }
            $threads[] = DiscordSerializer::channel($row);
            $ids[] = (string)$row->id;
        }
        response::json(['threads' => $threads, 'members' => $serializeThreadMembers($ids), 'has_more' => $hasMore]);
    });

    $router->post('/api/v9/channels/{channel_id}/threads', static function (array $p) use ($requireChannel, $queue): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        $body = response::body();
        global $db;
        if ($parent->guild_id === null || !in_array((int)$parent->type, [0, 5, 15, 16], true)) {
            response::json(['message' => 'Threads require a guild text, announcement, forum, or media channel', 'code' => 50083], 400);
        }
        $member = Community::requireMembership((string)$parent->guild_id, $user)[1];
        if (!DiscordSerializer::canSendMessage($parent, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) response::json(['message' => 'Invalid thread name', 'code' => 50035], 400);
        $isForum = in_array((int)$parent->type, [15, 16], true);
        $type = $isForum ? 11 : (int)($body['type'] ?? 11);
        if (!in_array($type, [10, 11, 12], true)) response::json(['message' => 'Invalid thread type', 'code' => 50035], 400);
        $requiredPermission = $type === 12 ? 68719476736 : 34359738368;
        $parentPermissions = DiscordSerializer::effectiveChannelPermissions($parent, $user);
        if (($parentPermissions & $requiredPermission) !== $requiredPermission && ($parentPermissions & 8) !== 8) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $duration = (int)($body['auto_archive_duration'] ?? ($parent->default_auto_archive_duration ?? 1440));
        if (!in_array($duration, [60, 1440, 4320, 10080], true)) response::json(['message' => 'Invalid auto archive duration', 'code' => 50035], 400);
        $appliedTags = $body['applied_tags'] ?? [];
        if (!is_array($appliedTags) || count($appliedTags) > 20) response::json(['message' => 'Invalid applied tags', 'code' => 50035], 400);
        $appliedTags = array_values(array_unique(array_map('strval', $appliedTags)));
        if ($appliedTags && !$isForum) response::json(['message' => 'Applied tags are only valid in forum channels', 'code' => 50035], 400);
        foreach ($appliedTags as $tagId) {
            if (!$db->table('channel_forum_tags')->where('channel_id', $parent->id)->where('id', $tagId)->first()) {
                response::json(['message' => 'A selected forum tag does not belong to this channel', 'code' => 50035], 400);
            }
        }
        $starter = isset($body['message']) && is_array($body['message']) ? $body['message'] : [];
        if ($isForum && !$starter) response::json(['message' => 'Forum posts require a starter message', 'code' => 50035], 400);
        $content = (string)($starter['content'] ?? '');
        $embeds = isset($starter['embeds']) && is_array($starter['embeds']) ? array_slice($starter['embeds'], 0, 10) : [];
        $components = isset($starter['components']) && is_array($starter['components']) ? array_slice($starter['components'], 0, 5) : [];
        if ($starter && trim($content) === '' && !$embeds && !$components && empty($starter['attachments']) && empty($starter['poll']) && empty($starter['sticker_ids'])) {
            response::json(['message' => 'A starter message must contain content, embeds, components, attachments, stickers, or a poll', 'code' => 50035], 400);
        }
        if (mb_strlen($content) > 2000) response::json(['message' => 'Starter message content is too long', 'code' => 50035], 400);
        $starterUploads = [];
        if (isset($starter['attachments'])) {
            if (!is_array($starter['attachments']) || count($starter['attachments']) > 10) response::json(['message' => 'Invalid starter attachments', 'code' => 50035], 400);
            foreach ($starter['attachments'] as $attachment) {
                if (!is_array($attachment) || empty($attachment['uploaded_filename'])) response::json(['message' => 'Starter attachment upload has not completed', 'code' => 50035], 400);
                $pending = $db->table('pending_uploads')
                    ->where('object_key', (string)$attachment['uploaded_filename'])
                    ->where('user_id', $user->id)
                    ->where('channel_id', $parent->id)
                    ->where('expires_at', '>', date('Y-m-d H:i:s'))
                    ->first();
                if (!$pending || (string)$pending->client_id !== (string)($attachment['id'] ?? '')) response::json(['message' => 'Starter attachment upload is invalid or expired', 'code' => 50035], 400);
                try {
                    if (!S3Storage::objectExists((string)$pending->object_key, (int)$pending->file_size)) response::json(['message' => 'Starter attachment is missing or has an unexpected size', 'code' => 50035], 400);
                } catch (Throwable $error) {
                    error_log('OpenCord forum attachment verification failed: ' . $error->getMessage());
                    response::json(['message' => 'Could not verify the starter attachment', 'code' => 0], 503);
                }
                $starterUploads[] = ['pending' => $pending, 'description' => isset($attachment['description']) ? mb_substr((string)$attachment['description'], 0, 1024) : null];
            }
        }
        $starterPoll = null;
        if (isset($starter['poll'])) {
            $poll = $starter['poll'];
            if (!is_array($poll)) response::json(['message' => 'Invalid starter poll', 'code' => 50035], 400);
            $question = trim((string)($poll['question']['text'] ?? ''));
            $answersInput = $poll['answers'] ?? [];
            if ($question === '' || mb_strlen($question) > 300 || !is_array($answersInput) || count($answersInput) < 2 || count($answersInput) > 10) response::json(['message' => 'Invalid poll question or answers', 'code' => 50035], 400);
            $answers = [];
            foreach (array_values($answersInput) as $index => $answer) {
                $answerText = trim((string)($answer['poll_media']['text'] ?? $answer['text'] ?? ''));
                if ($answerText === '' || mb_strlen($answerText) > 55) response::json(['message' => 'Poll answers must contain 1 to 55 characters', 'code' => 50035], 400);
                $answers[] = ['answer_id' => $index + 1, 'text' => $answerText, 'poll_media' => ['text' => $answerText, 'emoji' => $answer['poll_media']['emoji'] ?? null]];
            }
            $starterPoll = [
                'question_text' => $question,
                'answers_json' => json_encode($answers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'duration_hours' => max(1, min(168, (int)($poll['duration'] ?? 24))),
                'allow_multiselect' => !empty($poll['allow_multiselect']) ? 1 : 0,
                'layout_type' => (int)($poll['layout_type'] ?? 1),
            ];
        }

        $threadId = $db->table('channels')->insert([
            'guild_id' => $parent->guild_id,
            'parent_id' => $parent->id,
            'thread_owner_id' => $user->id,
            'type' => $type,
            'name' => $name,
            'topic' => null,
            'position' => 0,
            'nsfw' => (int)$parent->nsfw,
            'auto_archive_duration' => $duration,
            'archived' => 0,
            'locked' => 0,
            'invitable' => array_key_exists('invitable', $body) ? (!empty($body['invitable']) ? 1 : 0) : 1,
            'applied_tags_json' => $appliedTags ? json_encode($appliedTags) : null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $thread = $threadId ? $db->table('channels')->where('id', $threadId)->first() : null;
        if (!$thread) response::json(['message' => 'Thread creation failed', 'code' => 0], 500);
        $db->table('thread_members')->insert(['channel_id' => $thread->id, 'user_id' => $user->id]);
        $messageData = null;
        if ($starter) {
            $messageId = $db->table('messages')->insert([
                'channel_id' => $thread->id,
                'guild_id' => $parent->guild_id,
                'author_id' => $user->id,
                'content' => $content,
                'embeds_json' => $embeds ? json_encode($embeds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'components_json' => $components ? json_encode($components, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'flags' => (int)($starter['flags'] ?? 0),
                'message_reference_json' => !empty($starter['message_reference']) ? json_encode($starter['message_reference']) : null,
                'sticker_items_json' => isset($starter['sticker_ids']) && is_array($starter['sticker_ids']) ? json_encode(array_map(static fn ($id): array => ['id' => (string)$id, 'name' => null, 'format_type' => null], $starter['sticker_ids'])) : null,
                'allowed_mentions_json' => !empty($starter['allowed_mentions']) && is_array($starter['allowed_mentions']) ? json_encode($starter['allowed_mentions']) : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if (!$messageId) response::json(['message' => 'Thread starter message creation failed', 'code' => 0], 500);
            foreach ($starterUploads as $upload) {
                $pending = $upload['pending'];
                $db->table('message_attachments')->insert([
                    'message_id' => $messageId,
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
            if ($starterPoll !== null) {
                $db->table('message_polls')->insert(['message_id' => $messageId, 'expires_at' => date('Y-m-d H:i:s', time() + $starterPoll['duration_hours'] * 3600)] + $starterPoll);
            }
            $db->table('channels')->where('id', $thread->id)->update(['last_message_id' => $messageId]);
            if (preg_match_all('/<@!?([0-9]{1,20})>/', $content, $mentionMatches)) {
                foreach (array_unique($mentionMatches[1]) as $mentionedId) {
                    if ($db->table('users')->where('id', $mentionedId)->first()) $db->table('message_mentions')->insert(['message_id' => $messageId, 'mentioned_user_id' => $mentionedId]);
                }
            }
            $message = $db->table('messages')->where('id', $messageId)->first();
            $messageData = DiscordSerializer::message($message, (string)$user->id);
        }
        $thread = $db->table('channels')->where('id', $thread->id)->first();
        $serialized = DiscordSerializer::channel($thread);
        $serialized['thread_metadata']['create_timestamp'] = gmdate('Y-m-d\TH:i:s.000\Z');
        if ($messageData !== null) $serialized['message'] = $messageData;
        $audience = array_map(static fn ($m): string => (string)$m->user_id, $db->table('guild_members')->where('guild_id', $parent->guild_id)->get());
        $queue($audience, 'THREAD_CREATE', $serialized);
        response::json($serialized, 201);
    });

    $router->post('/api/v9/channels/{channel_id}/messages/{message_id}/threads', static function (array $p) use ($requireChannel, $queue): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $starter = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $parent->id)->first();
        if (!$starter || $parent->guild_id === null) response::notFound();
        Community::requireMembership((string)$parent->guild_id, $user);
        $parentPermissions = DiscordSerializer::effectiveChannelPermissions($parent, $user);
        if (($parentPermissions & 34359738368) !== 34359738368 && ($parentPermissions & 8) !== 8) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) response::json(['message' => 'Invalid thread name', 'code' => 50035], 400);
        $duration = (int)($body['auto_archive_duration'] ?? 1440);
        if (!in_array($duration, [60, 1440, 4320, 10080], true)) response::json(['message' => 'Invalid auto archive duration', 'code' => 50035], 400);
        $threadId = $db->table('channels')->insert([
            'guild_id' => $parent->guild_id, 'parent_id' => $parent->id, 'thread_owner_id' => $user->id,
            'type' => 11, 'name' => $name, 'position' => 0, 'nsfw' => (int)$parent->nsfw,
            'auto_archive_duration' => $duration, 'archived' => 0, 'locked' => 0, 'invitable' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $thread = $threadId ? $db->table('channels')->where('id', $threadId)->first() : null;
        if (!$thread) response::json(['message' => 'Thread creation failed', 'code' => 0], 500);
        $db->table('thread_members')->insert(['channel_id' => $thread->id, 'user_id' => $user->id]);
        $data = DiscordSerializer::channel($thread);
        $data['thread_metadata']['create_timestamp'] = gmdate('Y-m-d\TH:i:s.000\Z');
        $data['message'] = DiscordSerializer::message($starter, (string)$user->id);
        $audience = array_map(static fn ($m): string => (string)$m->user_id, $db->table('guild_members')->where('guild_id', $parent->guild_id)->get());
        $queue($audience, 'THREAD_CREATE', $data);
        response::json($data, 201);
    });

    $router->get('/api/v9/channels/{channel_id}/threads/archived/public', static function (array $p) use ($requireChannel, $archiveCursor, $serializeThreadMembers): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $query = $db->table('channels')->where('parent_id', $parent->id)->where('archived', 1)->where('type', '<>', 12);
        if (!empty($_GET['before'])) $archiveCursor($query, 'before', (string)$_GET['before']);
        elseif (!empty($_GET['after'])) $archiveCursor($query, 'after', (string)$_GET['after']);
        $rows = $query->orderBy('archived_at', 'desc')->orderBy('id', 'desc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $threads = array_map(static fn ($row): array => DiscordSerializer::channel($row), $rows);
        $ids = array_map(static fn ($row): string => (string)$row->id, $rows);
        response::json(['threads' => $threads, 'members' => $serializeThreadMembers($ids), 'has_more' => $hasMore]);
    });

    $router->get('/api/v9/channels/{channel_id}/threads/archived/private', static function (array $p) use ($requireChannel, $archiveCursor, $serializeThreadMembers): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $memberships = $db->table('thread_members')->where('user_id', $user->id)->get();
        $ids = array_values(array_unique(array_map(static fn ($row): string => (string)$row->channel_id, $memberships)));
        if (!$ids) response::json(['threads' => [], 'members' => [], 'has_more' => false]);
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $query = $db->table('channels')->where('parent_id', $parent->id)->where('archived', 1)->where('type', 12)->whereIn('id', $ids);
        if (!empty($_GET['before'])) $archiveCursor($query, 'before', (string)$_GET['before']);
        elseif (!empty($_GET['after'])) $archiveCursor($query, 'after', (string)$_GET['after']);
        $rows = $query->orderBy('archived_at', 'desc')->orderBy('id', 'desc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $threads = array_map(static fn ($row): array => DiscordSerializer::channel($row), $rows);
        $threadIds = array_map(static fn ($row): string => (string)$row->id, $rows);
        response::json(['threads' => $threads, 'members' => $serializeThreadMembers($threadIds), 'has_more' => $hasMore]);
    });

    $router->get('/api/v9/channels/{channel_id}/users/@me/threads/archived/private', static function (array $p) use ($requireChannel, $archiveCursor, $serializeThreadMembers): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $memberships = $db->table('thread_members')->where('user_id', $user->id)->get();
        $ids = array_values(array_unique(array_map(static fn ($row): string => (string)$row->channel_id, $memberships)));
        if (!$ids) response::json(['threads' => [], 'members' => [], 'has_more' => false]);
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50)));
        $query = $db->table('channels')->where('parent_id', $parent->id)->where('archived', 1)->where('type', 12)->whereIn('id', $ids);
        if (!empty($_GET['before'])) $archiveCursor($query, 'before', (string)$_GET['before']);
        elseif (!empty($_GET['after'])) $archiveCursor($query, 'after', (string)$_GET['after']);
        $rows = $query->orderBy('archived_at', 'desc')->orderBy('id', 'desc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $threads = array_map(static fn ($row): array => DiscordSerializer::channel($row), $rows);
        $threadIds = array_map(static fn ($row): string => (string)$row->id, $rows);
        response::json(['threads' => $threads, 'members' => $serializeThreadMembers($threadIds), 'has_more' => $hasMore]);
    });

    $router->get('/api/v9/channels/{channel_id}/thread-members/{user_id}', static function (array $p) use ($requireChannel): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $member = $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $p['user_id'])->first();
        if (!$member) response::notFound();
        response::json(['id' => (string)$thread->id, 'user_id' => (string)$member->user_id, 'join_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$member->joined_at)), 'flags' => (int)$member->flags]);
    });

    $router->get('/api/v9/channels/{channel_id}/thread-members', static function (array $p) use ($requireChannel, $serializeThreadMember): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 100)));
        $query = $db->table('thread_members')->where('channel_id', $thread->id);
        if (!empty($_GET['after'])) $query->where('user_id', '>', (string)$_GET['after']);
        $rows = $query->orderBy('user_id', 'asc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $items = array_map(static fn ($row): array => $serializeThreadMember($row, (string)$thread->id), $rows);
        response::json(['items' => $items, 'has_more' => $hasMore]);
    });

    $router->put('/api/v9/channels/{channel_id}/thread-members/@me', static function (array $p) use ($requireChannel, $queue): void {
        $user = authentication::requireUser();
        global $db;
        $thread = $db->table('channels')->where('id', $p['channel_id'])->first();
        if (!$thread || $thread->parent_id === null || $thread->guild_id === null) response::notFound();
        $parent = $requireChannel((string)$thread->parent_id, $user);
        $member = Community::requireMembership((string)$thread->guild_id, $user)[1];
        $permissions = DiscordSerializer::effectiveChannelPermissions($parent, $user);
        $canManage = ($permissions & 17179869184) === 17179869184 || ($permissions & 8) === 8
            || (string)($thread->thread_owner_id ?? '') === (string)$user->id;
        $existing = $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $user->id)->first();
        if (!$existing && (int)$thread->type === 12 && !(bool)$thread->invitable && !$canManage) {
            response::json(['message' => 'This private thread is not accepting members', 'code' => 50013], 403);
        }
        if (!$existing) $db->table('thread_members')->insert(['channel_id' => $thread->id, 'user_id' => $user->id]);
        $queue([(string)$user->id], 'THREAD_MEMBERS_UPDATE', ['id' => (string)$thread->id, 'guild_id' => (string)$thread->guild_id, 'member_count' => (int)$db->table('thread_members')->where('channel_id', $thread->id)->count(), 'added_members' => [['user_id' => (string)$user->id]]]);
        http_response_code(204); exit;
    });

    $router->patch('/api/v9/channels/{channel_id}/thread-members/@me/settings', static function (array $p) use ($requireChannel): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $membership = $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $user->id)->first();
        if (!$membership) response::notFound();
        $body = response::body();
        if (!array_key_exists('flags', $body) || !preg_match('/^[0-9]{1,10}$/', (string)$body['flags'])) response::json(['message' => 'A valid thread member flags value is required', 'code' => 50035], 400);
        $flags = (int)$body['flags'];
        $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $user->id)->update(['flags' => $flags]);
        response::json(['id' => (string)$thread->id, 'user_id' => (string)$user->id, 'join_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$membership->joined_at)), 'flags' => $flags]);
    });

    $router->delete('/api/v9/channels/{channel_id}/thread-members/@me', static function (array $p) use ($requireChannel, $queue): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $user->id)->delete();
        $queue([(string)$user->id], 'THREAD_MEMBERS_UPDATE', ['id' => (string)$thread->id, 'guild_id' => (string)$thread->guild_id, 'member_count' => (int)$db->table('thread_members')->where('channel_id', $thread->id)->count(), 'removed_member_ids' => [(string)$user->id]]);
        http_response_code(204); exit;
    });

    $router->put('/api/v9/channels/{channel_id}/thread-members/{user_id}', static function (array $p) use ($requireChannel, $canManageThread, $queue): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $target = $db->table('users')->where('id', $p['user_id'])->first();
        if (!$target) response::notFound();
        $isAlreadyMember = (bool)$db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $target->id)->first();
        if ((int)$thread->type === 12 && !$isAlreadyMember && !(bool)$thread->invitable && !$canManageThread($thread, $user)) {
            response::json(['message' => 'This private thread is not accepting invitations', 'code' => 50013], 403);
        }
        if (!$isAlreadyMember) $db->table('thread_members')->insert(['channel_id' => $thread->id, 'user_id' => $target->id]);
        $queue([(string)$target->id], 'THREAD_MEMBERS_UPDATE', ['id' => (string)$thread->id, 'guild_id' => (string)$thread->guild_id, 'member_count' => (int)$db->table('thread_members')->where('channel_id', $thread->id)->count(), 'added_members' => [['user_id' => (string)$target->id]]]);
        http_response_code(204); exit;
    });

    $router->post('/api/v9/channels/{channel_id}/thread-members/{user_id}', static function (array $p) use ($requireChannel, $canManageThread, $queue): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        global $db;
        $target = $db->table('users')->where('id', $p['user_id'])->first();
        if (!$target) response::notFound();
        $existing = (bool)$db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $target->id)->first();
        if ((int)$thread->type === 12 && !$existing && !(bool)$thread->invitable && !$canManageThread($thread, $user)) {
            response::json(['message' => 'This private thread is not accepting invitations', 'code' => 50013], 403);
        }
        if (!$existing) $db->table('thread_members')->insert(['channel_id' => $thread->id, 'user_id' => $target->id]);
        $queue([(string)$target->id], 'THREAD_MEMBERS_UPDATE', [
            'id' => (string)$thread->id, 'guild_id' => (string)$thread->guild_id,
            'member_count' => (int)$db->table('thread_members')->where('channel_id', $thread->id)->count(),
            'added_members' => [['user_id' => (string)$target->id]],
        ]);
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/thread-members/{user_id}', static function (array $p) use ($requireChannel, $canManageThread, $queue): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        if ($thread->parent_id === null) response::notFound();
        $targetId = (string)$p['user_id'];
        if ($targetId !== (string)$user->id && !$canManageThread($thread, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        global $db;
        $deleted = $db->table('thread_members')->where('channel_id', $thread->id)->where('user_id', $targetId)->delete();
        if (!$deleted) response::notFound();
        $queue([$targetId], 'THREAD_MEMBERS_UPDATE', ['id' => (string)$thread->id, 'guild_id' => (string)$thread->guild_id, 'member_count' => (int)$db->table('thread_members')->where('channel_id', $thread->id)->count(), 'removed_member_ids' => [$targetId]]);
        http_response_code(204); exit;
    });

    $router->patch('/api/v9/channels/{channel_id}/thread', static function (array $p) use ($requireChannel, $queue, $canManageThread): void {
        $user = authentication::requireUser();
        $thread = $requireChannel($p['channel_id'], $user);
        $body = response::body();
        global $db;
        if ($thread->parent_id === null) response::notFound();
        if (!$canManageThread($thread, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 100) response::json(['message' => 'Invalid thread name', 'code' => 50035], 400);
            $updates['name'] = $name;
        }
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
            $tags = array_values(array_unique(array_map('strval', $body['applied_tags'])));
            $parent = $db->table('channels')->where('id', $thread->parent_id)->first();
            if (!$parent || !in_array((int)$parent->type, [15, 16], true)) response::json(['message' => 'Applied tags are only valid in forum threads', 'code' => 50035], 400);
            foreach ($tags as $tagId) {
                if (!$db->table('channel_forum_tags')->where('channel_id', $parent->id)->where('id', $tagId)->first()) response::json(['message' => 'A selected tag does not belong to this forum', 'code' => 50035], 400);
            }
            $updates['applied_tags_json'] = $tags ? json_encode($tags) : null;
        }
        if (!$updates) response::json(['message' => 'No valid thread fields', 'code' => 50035], 400);
        $db->table('channels')->where('id', $thread->id)->update($updates);
        $fresh = $db->table('channels')->where('id', $thread->id)->first();
        $serialized = DiscordSerializer::channel($fresh);
        $queue(array_map(static fn ($m): string => (string)$m->user_id, $db->table('guild_members')->where('guild_id', $fresh->guild_id)->get()), 'THREAD_UPDATE', $serialized);
        response::json($serialized);
    });

    $router->get('/api/v9/channels/{channel_id}/threads/search', static function (array $p) use ($requireChannel, $serializeThreadMembers): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $query = $db->table('channels')->where('parent_id', $parent->id);
        if (isset($_GET['archived'])) $query->where('archived', filter_var($_GET['archived'], FILTER_VALIDATE_BOOL) ? 1 : 0);
        if (!empty($_GET['name'])) $query->where('name', 'LIKE', '%' . addcslashes(mb_substr((string)$_GET['name'], 0, 100), '%_') . '%');
        if (!empty($_GET['before'])) $query->where('id', '<', (string)$_GET['before']);
        if (!empty($_GET['after'])) $query->where('id', '>', (string)$_GET['after']);
        if (!empty($_GET['tag'])) {
            $tagId = (string)$_GET['tag'];
            $query->where('applied_tags_json', 'LIKE', '%"' . addcslashes($tagId, '%_') . '"%');
        }
        $sort = (string)($_GET['sort_by'] ?? 'creation_timestamp');
        $order = strtolower((string)($_GET['sort_order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        if ($sort === 'name') $query->orderBy('name', $order);
        else $query->orderBy('id', $order);
        $rows = $query->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        $visible = [];
        $ids = [];
        foreach ($rows as $row) {
            if ((int)$row->type === 12 && !$db->table('thread_members')->where('channel_id', $row->id)->where('user_id', $user->id)->first()) continue;
            $visible[] = DiscordSerializer::channel($row);
            $ids[] = (string)$row->id;
        }
        response::json(['threads' => $visible, 'members' => $serializeThreadMembers($ids), 'has_more' => $hasMore, 'total_results' => count($visible)]);
    });

    $router->post('/api/v9/channels/{channel_id}/post-data', static function (array $p) use ($requireChannel): void {
        $user = authentication::requireUser();
        $parent = $requireChannel($p['channel_id'], $user);
        $body = response::body();
        $threadIds = $body['thread_ids'] ?? [];
        if (!is_array($threadIds) || count($threadIds) > 100) response::json(['message' => 'thread_ids must contain at most 100 ids', 'code' => 50035], 400);
        $threadIds = array_values(array_unique(array_map('strval', $threadIds)));
        global $db;
        if (!$threadIds) response::json(['threads' => [], 'messages' => [], 'members' => []]);
        $rows = $db->table('channels')->where('parent_id', $parent->id)->whereIn('id', $threadIds)->get();
        $threads = [];
        $messageIds = [];
        foreach ($rows as $row) {
            if ((int)$row->type === 12 && !$db->table('thread_members')->where('channel_id', $row->id)->where('user_id', $user->id)->first()) continue;
            $threads[] = DiscordSerializer::channel($row);
            if ($row->last_message_id !== null) $messageIds[] = (string)$row->last_message_id;
        }
        $messages = [];
        foreach ($messageIds as $messageId) {
            $message = $db->table('messages')->where('id', $messageId)->first();
            $serialized = $message ? DiscordSerializer::message($message, (string)$user->id) : null;
            if ($serialized) $messages[] = $serialized;
        }
        $threadIds = array_map(static fn ($thread): string => (string)$thread['id'], $threads);
        $members = [];
        if ($threadIds) {
            $memberRows = $db->table('thread_members')->whereIn('channel_id', $threadIds)->get();
            foreach ($memberRows as $member) $members[] = ['id' => (string)$member->channel_id, 'user_id' => (string)$member->user_id, 'join_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$member->joined_at)), 'flags' => (int)$member->flags];
        }
        response::json(['threads' => $threads, 'messages' => $messages, 'members' => $members]);
    });

    $router->post('/api/v9/channels/{channel_id}/tags', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if (!in_array((int)$channel->type, [15, 16], true) || $channel->guild_id === null) response::notFound();
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1];
        Community::requirePermission($member, 16);
        global $db;
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 20) response::json(['message' => 'Forum tag names must contain 1 to 20 characters', 'code' => 50035], 400);
        if ((int)$db->table('channel_forum_tags')->where('channel_id', $channel->id)->count() >= 20) response::json(['message' => 'A forum channel can have at most 20 tags', 'code' => 30034], 400);
        $id = $db->table('channel_forum_tags')->insert([
            'channel_id' => $channel->id, 'name' => $name, 'moderated' => !empty($body['moderated']) ? 1 : 0,
            'emoji_id' => isset($body['emoji_id']) ? (string)$body['emoji_id'] : null,
            'emoji_name' => isset($body['emoji_name']) ? mb_substr((string)$body['emoji_name'], 0, 64) : null,
        ]);
        $tag = $id ? $db->table('channel_forum_tags')->where('id', $id)->first() : null;
        if (!$tag) response::json(['message' => 'Could not create forum tag', 'code' => 0], 500);
        response::json(['id' => (string)$tag->id, 'name' => (string)$tag->name, 'moderated' => (bool)$tag->moderated, 'emoji_id' => $tag->emoji_id === null ? null : (string)$tag->emoji_id, 'emoji_name' => $tag->emoji_name], 201);
    });

    $router->put('/api/v9/channels/{channel_id}/tags/{tag_id}', static function (array $p) use ($requireChannel): void {
        $user = authentication::requireUser();
        $channel = $requireChannel($p['channel_id'], $user);
        if (!in_array((int)$channel->type, [15, 16], true) || $channel->guild_id === null) response::notFound();
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1];
        Community::requirePermission($member, 16);
        $body = response::body();
        global $db;
        $tag = $db->table('channel_forum_tags')->where('id', $p['tag_id'])->where('channel_id', $channel->id)->first();
        if (!$tag) response::notFound();
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 20) response::json(['message' => 'Invalid forum tag name', 'code' => 50035], 400);
            $updates['name'] = $name;
        }
        if (array_key_exists('moderated', $body)) $updates['moderated'] = !empty($body['moderated']) ? 1 : 0;
        if (array_key_exists('emoji_id', $body)) $updates['emoji_id'] = $body['emoji_id'] === null ? null : (string)$body['emoji_id'];
        if (array_key_exists('emoji_name', $body)) $updates['emoji_name'] = $body['emoji_name'] === null ? null : mb_substr((string)$body['emoji_name'], 0, 64);
        if (!$updates) response::json(['id' => (string)$tag->id, 'name' => (string)$tag->name, 'moderated' => (bool)$tag->moderated, 'emoji_id' => $tag->emoji_id === null ? null : (string)$tag->emoji_id, 'emoji_name' => $tag->emoji_name]);
        $db->table('channel_forum_tags')->where('id', $tag->id)->update($updates);
        $fresh = $db->table('channel_forum_tags')->where('id', $tag->id)->first();
        response::json(['id' => (string)$fresh->id, 'name' => (string)$fresh->name, 'moderated' => (bool)$fresh->moderated, 'emoji_id' => $fresh->emoji_id === null ? null : (string)$fresh->emoji_id, 'emoji_name' => $fresh->emoji_name]);
    });

    $router->delete('/api/v9/channels/{channel_id}/tags/{tag_id}', static function (array $p) use ($requireChannel): void {
        $user = authentication::requireUser();
        $channel = $requireChannel($p['channel_id'], $user);
        if (!in_array((int)$channel->type, [15, 16], true) || $channel->guild_id === null) response::notFound();
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1];
        Community::requirePermission($member, 16);
        global $db;
        $tag = $db->table('channel_forum_tags')->where('id', $p['tag_id'])->where('channel_id', $channel->id)->first();
        if (!$tag) response::notFound();
        $db->table('channel_forum_tags')->where('id', $tag->id)->delete();
        $threads = $db->table('channels')->where('parent_id', $channel->id)->whereNotNull('applied_tags_json')->get();
        foreach ($threads as $thread) {
            $tags = json_decode((string)$thread->applied_tags_json, true);
            if (!is_array($tags)) continue;
            $tags = array_values(array_filter($tags, static fn ($id): bool => (string)$id !== (string)$tag->id));
            $db->table('channels')->where('id', $thread->id)->update(['applied_tags_json' => $tags ? json_encode($tags) : null]);
        }
        http_response_code(204); exit;
    });

    $router->put('/api/v9/channels/{channel_id}/tags/{tag_id}/position', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if (!in_array((int)$channel->type, [15, 16], true) || $channel->guild_id === null) response::notFound();
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1];
        Community::requirePermission($member, 16);
        global $db;
        $body = response::body();
        if (!isset($body['position']) || (int)$body['position'] < 0 || (int)$body['position'] > 19) response::json(['message' => 'Invalid tag position', 'code' => 50035], 400);
        $tag = $db->table('channel_forum_tags')->where('id', $p['tag_id'])->where('channel_id', $channel->id)->first();
        if (!$tag) response::notFound();
        $db->table('channel_forum_tags')->where('id', $tag->id)->update(['position' => (int)$body['position']]);
        response::json(['id' => (string)$tag->id, 'position' => (int)$body['position']]);
    });

    $router->get('/api/v9/channels/{channel_id}/tags', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if (!in_array((int)$channel->type, [15, 16], true)) response::notFound();
        global $db;
        $rows = $db->table('channel_forum_tags')->where('channel_id', $channel->id)->orderBy('position', 'asc')->orderBy('id', 'asc')->get();
        $tags = [];
        foreach ($rows as $row) $tags[] = ['id' => (string)$row->id, 'name' => (string)$row->name, 'moderated' => (bool)$row->moderated, 'emoji_id' => $row->emoji_id === null ? null : (string)$row->emoji_id, 'emoji_name' => $row->emoji_name];
        response::json($tags);
    });
    // Scheduled events and RSVP state.
    // Scheduled events and RSVP state.
    $router->get('/api/v9/guilds/{guild_id}/scheduled-events', static function (array $p) use ($membership, $event): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db;
        $rows = $db->table('scheduled_events')->where('guild_id', $p['guild_id'])->orderBy('scheduled_start_time', 'asc')->get();
        $result = []; foreach ($rows as $row) { $count = $db->table('scheduled_event_users')->where('event_id', $row->id)->count(); $result[] = $event($row, (int)$count); }
        response::json($result);
    });
    $router->post('/api/v9/guilds/{guild_id}/scheduled-events', static function (array $p) use ($requireGuildPermission, $event, $queue, $members, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $body = response::body(); global $db;
        $name = trim((string)($body['name'] ?? '')); $start = (string)($body['scheduled_start_time'] ?? '');
        $startTime = strtotime($start); if ($name === '' || mb_strlen($name) > 100 || !$startTime) response::json(['message' => 'Invalid scheduled event', 'code' => 50035], 400);
        $channelId = isset($body['channel_id']) ? (string)$body['channel_id'] : null;
        if ($channelId !== null) { $channel = $db->table('channels')->where('id', $channelId)->where('guild_id', $p['guild_id'])->first(); if (!$channel) response::notFound(); }
        $end = isset($body['scheduled_end_time']) ? strtotime((string)$body['scheduled_end_time']) : false;
        $db->table('scheduled_events')->insert([
            'guild_id' => $p['guild_id'], 'channel_id' => $channelId, 'creator_id' => $user->id,
            'name' => $name, 'description' => isset($body['description']) ? mb_substr((string)$body['description'], 0, 1000) : null,
            'scheduled_start_time' => date('Y-m-d H:i:s', $startTime), 'scheduled_end_time' => $end ? date('Y-m-d H:i:s', $end) : null,
            'privacy_level' => 2, 'status' => 1, 'entity_type' => (int)($body['entity_type'] ?? ($channelId ? 2 : 3)),
            'entity_metadata_json' => isset($body['entity_metadata']) ? json_encode($body['entity_metadata']) : null,
        ]);
        $row = $db->table('scheduled_events')->where('guild_id', $p['guild_id'])->where('creator_id', $user->id)->orderBy('id', 'desc')->first();
        $data = $event($row); $audit($p['guild_id'], (string)$user->id, (string)$row->id, 100, null, ['name' => $name]);
        $queue($members($p['guild_id']), 'GUILD_SCHEDULED_EVENT_CREATE', $data); response::json($data, 201);
    });
    $router->get('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}', static function (array $p) use ($membership, $requireEvent, $event): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $row = $requireEvent($p['event_id']);
        if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound();
        global $db; response::json($event($row, (int)$db->table('scheduled_event_users')->where('event_id', $row->id)->count()));
    });
    $router->patch('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}', static function (array $p) use ($requireGuildPermission, $requireEvent, $event, $queue, $members, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound();
        $body = response::body(); $updates = [];
        foreach (['name' => 100, 'description' => 1000] as $field => $max) if (array_key_exists($field, $body)) { $value = trim((string)$body[$field]); if ($field === 'name' && $value === '') response::json(['message' => 'Invalid event name', 'code' => 50035], 400); $updates[$field] = mb_substr($value, 0, $max); }
        foreach (['scheduled_start_time', 'scheduled_end_time'] as $field) if (array_key_exists($field, $body)) { $time = $body[$field] === null ? false : strtotime((string)$body[$field]); $updates[$field] = $time ? date('Y-m-d H:i:s', $time) : null; }
        if (isset($body['status'])) $updates['status'] = max(1, min(4, (int)$body['status']));
        if (!$updates) response::json(['message' => 'No valid event fields', 'code' => 50035], 400);
        global $db; $db->table('scheduled_events')->where('id', $row->id)->update($updates); $fresh = $requireEvent($p['event_id']); $data = $event($fresh);
        $audit($p['guild_id'], (string)$user->id, (string)$row->id, 101, null, $updates); $queue($members($p['guild_id']), 'GUILD_SCHEDULED_EVENT_UPDATE', $data); response::json($data);
    });
    $router->delete('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}', static function (array $p) use ($requireGuildPermission, $requireEvent, $queue, $members, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound(); global $db;
        $db->table('scheduled_event_users')->where('event_id', $row->id)->delete(); $db->table('scheduled_events')->where('id', $row->id)->delete();
        $audit($p['guild_id'], (string)$user->id, (string)$row->id, 102); $queue($members($p['guild_id']), 'GUILD_SCHEDULED_EVENT_DELETE', ['id' => (string)$row->id, 'guild_id' => (string)$p['guild_id']]); http_response_code(204); exit;
    });
    $router->get('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/counts', static function (array $p) use ($membership, $requireEvent): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound(); global $db; response::json(['guild_scheduled_event_id' => (string)$row->id, 'user_count' => (int)$db->table('scheduled_event_users')->where('event_id', $row->id)->count()]);
    });
    $router->get('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users', static function (array $p) use ($membership, $requireEvent): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound(); global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25))); $rows = $db->table('scheduled_event_users')->where('event_id', $row->id)->orderBy('user_id', 'asc')->limit($limit)->get(); $out = [];
        foreach ($rows as $r) { $u = $db->table('users')->where('id', $r->user_id)->first(); if ($u) $out[] = ['guild_scheduled_event_id' => (string)$row->id, 'user' => authentication::serializeUser($u), 'user_id' => (string)$u->id, 'member' => null]; }
        response::json($out);
    });
    $router->put('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/@me', static function (array $p) use ($membership, $requireEvent, $event, $queue, $members): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound(); global $db;
        if (!$db->table('scheduled_event_users')->where('event_id', $row->id)->where('user_id', $user->id)->first()) $db->table('scheduled_event_users')->insert(['event_id' => $row->id, 'user_id' => $user->id]);
        $count = (int)$db->table('scheduled_event_users')->where('event_id', $row->id)->count(); $queue($members($p['guild_id']), 'GUILD_SCHEDULED_EVENT_USER_ADD', ['guild_scheduled_event_id' => (string)$row->id, 'user_id' => (string)$user->id]); response::json(['guild_scheduled_event_id' => (string)$row->id, 'user_count' => $count]);
    });
    $router->delete('/api/v9/guilds/{guild_id}/scheduled-events/{event_id}/users/@me', static function (array $p) use ($membership, $requireEvent, $queue, $members): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); $row = $requireEvent($p['event_id']); if ((string)$row->guild_id !== (string)$p['guild_id']) response::notFound(); global $db;
        $db->table('scheduled_event_users')->where('event_id', $row->id)->where('user_id', $user->id)->delete(); $queue($members($p['guild_id']), 'GUILD_SCHEDULED_EVENT_USER_REMOVE', ['guild_scheduled_event_id' => (string)$row->id, 'user_id' => (string)$user->id]); http_response_code(204); exit;
    });

    $router->get('/api/v9/guilds/{guild_id}/voice-states/{user_id}', static function (array $p): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$p['guild_id'], $user);
        global $db;
        $state = $db->table('gateway_voice_states')->where('guild_id', $p['guild_id'])->where('user_id', $p['user_id'])->first();
        if (!$state) response::notFound();
        $targetMembership = $db->table('guild_members')->where('guild_id', $p['guild_id'])->where('user_id', $p['user_id'])->first();
        $targetMember = $targetMembership ? Community::member($targetMembership, (string)$p['guild_id']) : null;
        response::json([
            'guild_id' => (string)$state->guild_id,
            'channel_id' => (string)$state->channel_id,
            'user_id' => (string)$state->user_id,
            'session_id' => (string)$state->session_id,
            'deaf' => false,
            'mute' => false,
            'self_deaf' => (bool)$state->self_deaf,
            'self_mute' => (bool)$state->self_mute,
            'self_video' => (bool)$state->self_video,
            'self_stream' => (bool)$state->self_stream,
            'suppress' => false,
            'request_to_speak_timestamp' => null,
            'member' => $targetMember,
        ]);
    });

    // Emoji and sticker resources are guild-owned and permission-checked.
    $router->get('/api/v9/guilds/{guild_id}/emojis', static function (array $p) use ($membership): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $rows = $db->table('guild_emojis')->where('guild_id', $p['guild_id'])->get(); $out = [];
        foreach ($rows as $r) $out[] = ['id' => (string)$r->id, 'name' => (string)$r->name, 'roles' => [], 'user' => null, 'require_colons' => true, 'managed' => false, 'animated' => (bool)$r->animated, 'available' => true]; response::json($out);
    });
    $router->get('/api/v9/guilds/{guild_id}/emojis/{emoji_id}', static function (array $p) use ($membership): void {
        $user = authentication::requireUser();
        $membership($p['guild_id'], $user);
        global $db;
        $emoji = $db->table('guild_emojis')->where('guild_id', $p['guild_id'])->where('id', $p['emoji_id'])->first();
        if (!$emoji) response::notFound();
        $creator = $db->table('users')->where('id', $emoji->creator_id)->first();
        response::json([
            'id' => (string)$emoji->id,
            'name' => (string)$emoji->name,
            'roles' => [],
            'user' => $creator ? authentication::serializeUser($creator) : null,
            'require_colons' => true,
            'managed' => false,
            'animated' => (bool)$emoji->animated,
            'available' => true,
        ]);
    });

    $router->post('/api/v9/guilds/{guild_id}/emojis', static function (array $p) use ($requireGuildPermission, $queue, $members, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8); $body = response::body(); global $db; $name = trim((string)($body['name'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_]{2,32}$/', $name) || empty($body['image'])) response::json(['message' => 'Invalid emoji payload', 'code' => 50035], 400);
        try { $hash = MediaStorage::storeDataUri((string)$body['image'], 'icon', $p['guild_id']); } catch (Throwable $e) { response::json(['message' => $e->getMessage(), 'code' => 50035], 400); }
        $db->table('guild_emojis')->insert(['guild_id' => $p['guild_id'], 'name' => $name, 'image_hash' => $hash, 'animated' => 0, 'creator_id' => $user->id]); $r = $db->table('guild_emojis')->where('guild_id', $p['guild_id'])->where('name', $name)->orderBy('id', 'desc')->first();
        $data = ['id' => (string)$r->id, 'name' => $name, 'roles' => [], 'user' => authentication::serializeUser($user), 'require_colons' => true, 'managed' => false, 'animated' => false, 'available' => true]; $audit($p['guild_id'], (string)$user->id, (string)$r->id, 60); $queue($members($p['guild_id']), 'GUILD_EMOJIS_UPDATE', ['guild_id' => (string)$p['guild_id'], 'emojis' => [$data]]); response::json($data, 201);
    });
    $router->patch('/api/v9/guilds/{guild_id}/emojis/{emoji_id}', static function (array $p) use ($requireGuildPermission, $queue, $members): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8); $body = response::body(); global $db; $r = $db->table('guild_emojis')->where('id', $p['emoji_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound();
        $name = trim((string)($body['name'] ?? $r->name)); if (!preg_match('/^[a-zA-Z0-9_]{2,32}$/', $name)) response::json(['message' => 'Invalid emoji name', 'code' => 50035], 400); $db->table('guild_emojis')->where('id', $r->id)->update(['name' => $name]); $data = ['id' => (string)$r->id, 'name' => $name, 'roles' => [], 'require_colons' => true, 'managed' => false, 'animated' => (bool)$r->animated, 'available' => true]; $queue($members($p['guild_id']), 'GUILD_EMOJIS_UPDATE', ['guild_id' => (string)$p['guild_id'], 'emojis' => [$data]]); response::json($data);
    });
    $router->delete('/api/v9/guilds/{guild_id}/emojis/{emoji_id}', static function (array $p) use ($requireGuildPermission, $queue, $members): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8); global $db; $r = $db->table('guild_emojis')->where('id', $p['emoji_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $db->table('guild_emojis')->where('id', $r->id)->delete(); $queue($members($p['guild_id']), 'GUILD_EMOJIS_UPDATE', ['guild_id' => (string)$p['guild_id'], 'emojis' => []]); http_response_code(204); exit;
    });
    $router->get('/api/v9/guilds/{guild_id}/stickers', static function (array $p) use ($membership): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $rows = $db->table('guild_stickers')->where('guild_id', $p['guild_id'])->get(); $out = []; foreach ($rows as $r) $out[] = ['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'name' => (string)$r->name, 'description' => $r->description, 'tags' => (string)$r->tags, 'type' => 2, 'format_type' => (int)$r->format_type, 'asset' => $r->asset_hash, 'available' => true, 'user' => null]; response::json($out);
    });
    $router->post('/api/v9/guilds/{guild_id}/stickers', static function (array $p) use ($requireGuildPermission, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8);
        $name = trim((string)($_POST['name'] ?? '')); $tags = trim((string)($_POST['tags'] ?? '')); $description = trim((string)($_POST['description'] ?? ''));
        if ($name === '' || mb_strlen($name) > 30 || $tags === '' || mb_strlen($tags) > 200) response::json(['message' => 'Invalid sticker fields', 'code' => 50035], 400);
        try { $asset = MediaStorage::storeStickerUpload($_FILES['file'] ?? [], $p['guild_id']); } catch (Throwable $e) { response::json(['message' => $e->getMessage(), 'code' => 50035], 400); }
        global $db; $db->table('guild_stickers')->insert(['guild_id' => $p['guild_id'], 'name' => $name, 'description' => $description === '' ? null : mb_substr($description, 0, 100), 'tags' => $tags, 'asset_hash' => $asset['hash'], 'asset_ext' => $asset['extension'], 'format_type' => $asset['format_type'], 'creator_id' => $user->id]);
        $r = $db->table('guild_stickers')->where('guild_id', $p['guild_id'])->where('name', $name)->orderBy('id', 'desc')->first(); $audit($p['guild_id'], (string)$user->id, (string)$r->id, 61);
        response::json(['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'name' => $name, 'description' => $r->description, 'tags' => $tags, 'type' => 2, 'format_type' => (int)$r->format_type, 'asset' => (string)$r->asset_hash, 'available' => true, 'user' => authentication::serializeUser($user)], 201);
    });
    $router->get('/api/v9/guilds/{guild_id}/stickers/{sticker_id}', static function (array $p) use ($membership): void {
        $user = authentication::requireUser();
        $membership($p['guild_id'], $user);
        global $db;
        $row = $db->table('guild_stickers')->where('guild_id', $p['guild_id'])->where('id', $p['sticker_id'])->first();
        if (!$row) response::notFound();
        $creator = $db->table('users')->where('id', $row->creator_id)->first();
        response::json([
            'id' => (string)$row->id,
            'guild_id' => (string)$row->guild_id,
            'name' => (string)$row->name,
            'description' => $row->description,
            'tags' => (string)$row->tags,
            'type' => 2,
            'format_type' => (int)$row->format_type,
            'asset' => (string)$row->asset_hash,
            'available' => true,
            'user' => $creator ? authentication::serializeUser($creator) : null,
        ]);
    });

    $router->patch('/api/v9/guilds/{guild_id}/stickers/{sticker_id}', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8); $body = response::body(); global $db; $r = $db->table('guild_stickers')->where('id', $p['sticker_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $updates = [];
        if (isset($body['name'])) { $name = trim((string)$body['name']); if ($name === '' || mb_strlen($name) > 30) response::json(['message' => 'Invalid sticker name', 'code' => 50035], 400); $updates['name'] = $name; }
        if (array_key_exists('description', $body)) $updates['description'] = $body['description'] === null ? null : mb_substr((string)$body['description'], 0, 100);
        if (isset($body['tags'])) { $tags = trim((string)$body['tags']); if ($tags === '' || mb_strlen($tags) > 200) response::json(['message' => 'Invalid sticker tags', 'code' => 50035], 400); $updates['tags'] = $tags; }
        if ($updates) $db->table('guild_stickers')->where('id', $r->id)->update($updates); $fresh = $db->table('guild_stickers')->where('id', $r->id)->first(); response::json(['id' => (string)$fresh->id, 'guild_id' => (string)$fresh->guild_id, 'name' => (string)$fresh->name, 'description' => $fresh->description, 'tags' => (string)$fresh->tags, 'type' => 2, 'format_type' => (int)$fresh->format_type, 'asset' => (string)$fresh->asset_hash, 'available' => true]);
    });
    $router->delete('/api/v9/guilds/{guild_id}/stickers/{sticker_id}', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 8); global $db; $r = $db->table('guild_stickers')->where('id', $p['sticker_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $db->table('guild_stickers')->where('id', $r->id)->delete(); if (!empty($r->asset_hash) && !empty($r->asset_ext)) @unlink(OPENCORD_ROOT . '/storage/media/stickers/' . $r->guild_id . '_' . $r->asset_hash . '.' . $r->asset_ext); http_response_code(204); exit;
    });

    $router->post('/api/v9/channels/{channel_id}/send-soundboard-sound', static function (array $p): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); if ($channel->guild_id === null || !in_array((int)$channel->type, [2, 13], true)) response::notFound(); $body = response::body(); global $db;
        $sound = $db->table('guild_soundboard_sounds')->where('id', (string)($body['sound_id'] ?? ''))->first(); if (!$sound) response::notFound();
        $voiceState = $db->table('gateway_voice_states')->where('guild_id', $channel->guild_id)->where('channel_id', $channel->id)->where('user_id', $user->id)->first(); if (!$voiceState) response::json(['message' => 'You must be connected to this voice channel', 'code' => 40032], 400);
        if ((string)$sound->guild_id !== (string)$channel->guild_id) response::json(['message' => 'Sound is not available in this server', 'code' => 50035], 400);
        $audienceRows = $db->table('gateway_voice_states')->where('guild_id', $channel->guild_id)->where('channel_id', $channel->id)->get(); $recipients = array_map(static fn ($r): string => (string)$r->user_id, $audienceRows);
        $event = ['channel_id' => (string)$channel->id, 'guild_id' => (string)$channel->guild_id, 'user_id' => (string)$user->id, 'sound_id' => (string)$sound->id, 'source_guild_id' => (string)$sound->guild_id, 'volume' => max(0, min(1, (float)($body['volume'] ?? $sound->volume)))];
        if ($recipients) $db->table('gateway_events')->insert(['recipients_json' => json_encode($recipients), 'event_name' => 'VOICE_CHANNEL_EFFECT_SEND', 'event_json' => json_encode($event), 'created_at' => date('Y-m-d H:i:s')]);
        http_response_code(204); exit;
    });
    $router->post('/api/v9/channels/{channel_id}/send-soundboard-echo', static function (array $p): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); if ($channel->guild_id === null || !in_array((int)$channel->type, [2, 13], true)) response::notFound(); $body = response::body(); global $db;
        $voiceState = $db->table('gateway_voice_states')->where('guild_id', $channel->guild_id)->where('channel_id', $channel->id)->where('user_id', $user->id)->first(); if (!$voiceState) response::json(['message' => 'You must be connected to this voice channel', 'code' => 40032], 400);
        $event = ['channel_id' => (string)$channel->id, 'guild_id' => (string)$channel->guild_id, 'user_id' => (string)$user->id, 'emoji_id' => isset($body['emoji_id']) ? (string)$body['emoji_id'] : null, 'emoji_name' => isset($body['emoji_name']) ? (string)$body['emoji_name'] : null, 'animation_type' => (int)($body['animation_type'] ?? 0), 'animation_id' => (int)($body['animation_id'] ?? 0)];
        $audienceRows = $db->table('gateway_voice_states')->where('guild_id', $channel->guild_id)->where('channel_id', $channel->id)->get(); $recipients = array_map(static fn ($r): string => (string)$r->user_id, $audienceRows);
        if ($recipients) $db->table('gateway_events')->insert(['recipients_json' => json_encode($recipients), 'event_name' => 'VOICE_CHANNEL_EFFECT_SEND', 'event_json' => json_encode($event), 'created_at' => date('Y-m-d H:i:s')]);
        http_response_code(204); exit;
    });

    // Scheduled messages and saved-message bookmarks are private to each account.
    $router->get('/api/v9/users/@me/saved-messages', static function () use ($requireChannel): void {
        $user = authentication::requireUser(); global $db; $rows = $db->table('user_saved_messages')->where('user_id', $user->id)->orderBy('created_at', 'desc')->get(); $out = [];
        foreach ($rows as $r) { $m = $db->table('messages')->where('id', $r->message_id)->first(); if ($m) { $channel = $db->table('channels')->where('id', $m->channel_id)->first(); if ($channel && DiscordSerializer::canAccessChannel($channel, $user)) { $out[] = ['message' => DiscordSerializer::message($m, (string)$user->id), 'channel_id' => (string)$m->channel_id, 'saved_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->created_at))]; } } }
        response::json($out);
    });
    $router->get('/api/v9/users/@me/saved-messages/bookmarks', static function (): void {
        $user = authentication::requireUser(); global $db; $rows = $db->table('user_saved_messages')->where('user_id', $user->id)->orderBy('created_at', 'desc')->get(); $out = [];
        foreach ($rows as $r) { $m = $db->table('messages')->where('id', $r->message_id)->first(); if (!$m) continue; $c = $db->table('channels')->where('id', $m->channel_id)->first(); if (!$c || !DiscordSerializer::canAccessChannel($c, $user)) continue; $out[] = ['message_id' => (string)$m->id, 'channel_id' => (string)$m->channel_id, 'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->created_at))]; }
        response::json($out);
    });
    $router->put('/api/v9/users/@me/saved-messages/{channel_id}/{message_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $m = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $p['channel_id'])->first(); if (!$m) response::notFound(); $c = $db->table('channels')->where('id', $m->channel_id)->first(); if (!$c || !DiscordSerializer::canAccessChannel($c, $user)) response::notFound(); if (!$db->table('user_saved_messages')->where('user_id', $user->id)->where('message_id', $m->id)->first()) $db->table('user_saved_messages')->insert(['user_id' => $user->id, 'message_id' => $m->id]); http_response_code(204); exit;
    });
    $router->delete('/api/v9/users/@me/saved-messages/{channel_id}/{message_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $m = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $p['channel_id'])->first(); if (!$m) response::notFound(); $db->table('user_saved_messages')->where('user_id', $user->id)->where('message_id', $m->id)->delete(); http_response_code(204); exit;
    });
    $router->get('/api/v9/users/@me/scheduled-events', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $rows = $db->table('scheduled_event_users')->where('user_id', $user->id)->orderBy('created_at', 'desc')->get();
        $events = [];
        foreach ($rows as $entry) {
            $event = $db->table('scheduled_events')->where('id', $entry->event_id)->first();
            if (!$event) continue;
            $guild = $db->table('guilds')->where('id', $event->guild_id)->first();
            $events[] = [
                'guild_scheduled_event_id' => (string)$event->id,
                'guild_id' => (string)$event->guild_id,
                'guild_name' => $guild ? (string)$guild->name : null,
                'name' => (string)$event->name,
                'description' => $event->description,
                'scheduled_start_time' => gmdate('Y-m-d\\TH:i:s.000\\Z', strtotime((string)$event->scheduled_start_time)),
                'scheduled_end_time' => $event->scheduled_end_time ? gmdate('Y-m-d\\TH:i:s.000\\Z', strtotime((string)$event->scheduled_end_time)) : null,
                'status' => (int)$event->status,
                'entity_type' => (int)$event->entity_type,
                'entity_id' => $event->entity_id === null ? null : (string)$event->entity_id,
            ];
        }
        response::json($events);
    });

    $router->get('/api/v9/users/@me/scheduled-messages', static function (): void {
        $user = authentication::requireUser(); global $db; $rows = $db->table('user_scheduled_messages')->where('user_id', $user->id)->orderBy('scheduled_at', 'asc')->get(); $out = [];
        foreach ($rows as $r) {
            $args = $r->create_args_json ? (json_decode((string)$r->create_args_json, true) ?: []) : [];
            $preview = ['id' => (string)$r->id, 'channel_id' => (string)$r->channel_id, 'author' => authentication::serializeUser($user), 'content' => (string)$r->content, 'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->scheduled_at)), 'edited_timestamp' => null, 'attachments' => [], 'embeds' => [], 'reactions' => [], 'pinned' => false, 'type' => 0, 'flags' => (int)($args['flags'] ?? 0), 'components' => []];
            $out[] = ['user_id' => (string)$user->id, 'scheduled_message_id' => (string)$r->id, 'send_at_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->scheduled_at)), 'create_args' => ['channel_id' => (string)$r->channel_id, 'content' => (string)$r->content, 'type' => (int)($args['type'] ?? 0), 'flags' => (int)($args['flags'] ?? 0), 'message_reference' => $args['message_reference'] ?? null], 'state' => (int)$r->status, 'attachment_uploads' => $args['attachments'] ?? [], 'message_preview' => $preview];
        }
        response::json($out);
    });
    $router->post('/api/v9/users/@me/scheduled-messages', static function (): void {
        $user = authentication::requireUser(); $body = response::body(); $channel = DiscordSerializer::requireChannel((string)($body['channel_id'] ?? ''), $user);
        $content = (string)($body['content'] ?? ''); $time = strtotime((string)($body['scheduled_timestamp'] ?? $body['scheduled_at'] ?? ''));
        if ((trim($content) === '' && empty($body['embeds']) && empty($body['poll'])) || mb_strlen($content) > 2000 || !$time || $time < time() + 30 || $time > time() + 31536000) response::json(['message' => 'Invalid scheduled message', 'code' => 50035], 400);
        if (!DiscordSerializer::canSendMessage($channel, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        global $db; $db->table('user_scheduled_messages')->insert(['user_id' => $user->id, 'channel_id' => $channel->id, 'content' => $content, 'scheduled_at' => date('Y-m-d H:i:s', $time), 'create_args_json' => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
        $r = $db->table('user_scheduled_messages')->where('user_id', $user->id)->orderBy('id', 'desc')->first();
        $preview = ['id' => (string)$r->id, 'channel_id' => (string)$r->channel_id, 'author' => authentication::serializeUser($user), 'content' => $content, 'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->scheduled_at)), 'edited_timestamp' => null, 'attachments' => [], 'embeds' => $body['embeds'] ?? [], 'reactions' => [], 'pinned' => false, 'type' => 0, 'flags' => (int)($body['flags'] ?? 0), 'components' => []];
        response::json(['user_id' => (string)$user->id, 'scheduled_message_id' => (string)$r->id, 'send_at_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->scheduled_at)), 'create_args' => ['channel_id' => (string)$r->channel_id, 'content' => $content, 'type' => (int)($body['type'] ?? 0), 'flags' => (int)($body['flags'] ?? 0), 'message_reference' => $body['message_reference'] ?? null], 'state' => 0, 'attachment_uploads' => $body['attachments'] ?? [], 'message_preview' => $preview], 201);
    });
    $router->patch('/api/v9/users/@me/scheduled-messages/{scheduled_message_id}', static function (array $p): void {
        $user = authentication::requireUser(); $b = response::body(); global $db; $r = $db->table('user_scheduled_messages')->where('id', $p['scheduled_message_id'])->where('user_id', $user->id)->where('status', 0)->first(); if (!$r) response::notFound(); $updates = [];
        if (isset($b['content'])) { $content = trim((string)$b['content']); if ($content === '' || mb_strlen($content) > 2000) response::json(['message' => 'Invalid scheduled message content', 'code' => 50035], 400); $updates['content'] = $content; }
        if (isset($b['scheduled_timestamp']) || isset($b['scheduled_at'])) { $time = strtotime((string)($b['scheduled_timestamp'] ?? $b['scheduled_at'])); if (!$time || $time < time() + 30) response::json(['message' => 'Scheduled time must be in the future', 'code' => 50035], 400); $updates['scheduled_at'] = date('Y-m-d H:i:s', $time); }
        if (!$updates) response::json(['message' => 'No valid scheduled message fields', 'code' => 50035], 400); $db->table('user_scheduled_messages')->where('id', $r->id)->update($updates); $fresh = $db->table('user_scheduled_messages')->where('id', $r->id)->first(); $args = $fresh->create_args_json ? (json_decode((string)$fresh->create_args_json, true) ?: []) : []; $args['content'] = (string)$fresh->content; response::json(['user_id' => (string)$user->id, 'scheduled_message_id' => (string)$fresh->id, 'send_at_timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$fresh->scheduled_at)), 'create_args' => ['channel_id' => (string)$fresh->channel_id, 'content' => (string)$fresh->content, 'type' => (int)($args['type'] ?? 0), 'flags' => (int)($args['flags'] ?? 0), 'message_reference' => $args['message_reference'] ?? null], 'state' => (int)$fresh->status, 'attachment_uploads' => $args['attachments'] ?? [], 'message_preview' => ['id' => (string)$fresh->id, 'channel_id' => (string)$fresh->channel_id, 'author' => authentication::serializeUser($user), 'content' => (string)$fresh->content, 'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$fresh->scheduled_at)), 'attachments' => [], 'embeds' => $args['embeds'] ?? [], 'reactions' => [], 'pinned' => false, 'type' => 0, 'flags' => (int)($args['flags'] ?? 0), 'components' => []]]);
    });
    $router->post('/api/v9/users/@me/scheduled-messages/{scheduled_message_id}/send', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $r = $db->table('user_scheduled_messages')->where('id', $p['scheduled_message_id'])->where('user_id', $user->id)->where('status', 0)->first(); if (!$r) response::notFound(); $channel = DiscordSerializer::requireChannel((string)$r->channel_id, $user); if (!DiscordSerializer::canSendMessage($channel, $user)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        $args = $r->create_args_json ? (json_decode((string)$r->create_args_json, true) ?: []) : []; $messageId = $db->table('messages')->insert(['channel_id' => $channel->id, 'guild_id' => $channel->guild_id, 'author_id' => $user->id, 'content' => (string)$r->content, 'embeds_json' => isset($args['embeds']) ? json_encode($args['embeds']) : null, 'components_json' => isset($args['components']) ? json_encode($args['components']) : null, 'flags' => (int)($args['flags'] ?? 0), 'created_at' => date('Y-m-d H:i:s')]); $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $messageId]); $db->table('user_scheduled_messages')->where('id', $r->id)->update(['status' => 1]); http_response_code(204); exit;
    });
    $router->delete('/api/v9/users/@me/scheduled-messages/{scheduled_message_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $db->table('user_scheduled_messages')->where('id', $p['scheduled_message_id'])->where('user_id', $user->id)->delete(); http_response_code(204); exit;
    });

    // Poll voting endpoints use message-poll records and enforce per-poll selection rules.
    $router->get('/api/v9/channels/{channel_id}/polls/{message_id}/answers/@me', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $poll = $db->table('message_polls')->where('message_id', $message->id)->first();
        if (!$poll) response::notFound();
        $answers = json_decode((string)$poll->answers_json, true) ?: [];
        $validIds = array_map(static fn ($answer): int => (int)($answer['answer_id'] ?? 0), $answers);
        $votes = $db->table('message_poll_votes')->where('message_id', $message->id)->where('user_id', $user->id)->get();
        $answerIds = [];
        foreach ($votes as $vote) {
            $answerId = (int)$vote->answer_id;
            if (in_array($answerId, $validIds, true)) $answerIds[] = $answerId;
        }
        response::json(['answer_ids' => array_values(array_unique($answerIds))]);
    });
    $router->get('/api/v9/channels/{channel_id}/polls/{message_id}/answers/{answer_id}', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $poll = $db->table('message_polls')->where('message_id', $message->id)->first();
        if (!$poll) response::notFound();
        $answers = json_decode((string)$poll->answers_json, true) ?: []; $valid = false; foreach ($answers as $a) if ((int)($a['answer_id'] ?? -1) === (int)$p['answer_id']) $valid = true; if (!$valid) response::notFound();
        $rows = $db->table('message_poll_votes')->where('message_id', $p['message_id'])->where('answer_id', $p['answer_id'])->orderBy('created_at', 'asc')->limit(max(1, min(100, (int)($_GET['limit'] ?? 25))))->get(); $out = [];
        foreach ($rows as $r) { $u = $db->table('users')->where('id', $r->user_id)->first(); if ($u) $out[] = authentication::serializeUser($u); }
        response::json(['users' => $out, 'answer_id' => (int)$p['answer_id'], 'count' => (int)$db->table('message_poll_votes')->where('message_id', $p['message_id'])->where('answer_id', $p['answer_id'])->count()]);
    });
    $router->put('/api/v9/channels/{channel_id}/polls/{message_id}/answers/{answer_id}', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $poll = $db->table('message_polls')->where('message_id', $message->id)->first();
        if (!$poll || ($poll->expires_at !== null && strtotime((string)$poll->expires_at) < time())) response::notFound();
        $answers = json_decode((string)$poll->answers_json, true) ?: [];
        $valid = false;
        foreach ($answers as $answer) if ((int)($answer['answer_id'] ?? -1) === (int)$p['answer_id']) $valid = true;
        if (!$valid) response::notFound();
        $existing = $db->table('message_poll_votes')->where('message_id', $message->id)->where('answer_id', $p['answer_id'])->where('user_id', $user->id)->first();
        if (!$existing) {
            if (!(bool)$poll->allow_multiselect) {
                $db->table('message_poll_votes')->where('message_id', $message->id)->where('user_id', $user->id)->delete();
            }
            $db->table('message_poll_votes')->insert(['message_id' => $message->id, 'answer_id' => $p['answer_id'], 'user_id' => $user->id]);
        }
        response::json([
            'answer_id' => (int)$p['answer_id'],
            'count' => (int)$db->table('message_poll_votes')->where('message_id', $message->id)->where('answer_id', $p['answer_id'])->count(),
            'me_voted' => true,
        ]);
    });
    $router->delete('/api/v9/channels/{channel_id}/polls/{message_id}/answers/@me', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $message = $db->table('messages')->where('id', $p['message_id'])->where('channel_id', $channel->id)->first();
        if (!$message) response::notFound();
        $db->table('message_poll_votes')->where('message_id', $message->id)->where('user_id', $user->id)->delete();
        http_response_code(204); exit;
    });
    $router->post('/api/v9/channels/{channel_id}/polls/{message_id}/expire', static function (array $p): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); if ($channel->guild_id !== null) { $m = Community::requireMembership((string)$channel->guild_id, $user)[1]; Community::requirePermission($m, 32); } global $db; $poll = $db->table('message_polls')->where('message_id', $p['message_id'])->first(); if (!$poll) response::notFound(); $db->table('message_polls')->where('message_id', $p['message_id'])->update(['expires_at' => date('Y-m-d H:i:s')]); response::json(['message_id' => (string)$p['message_id']]);
    });

    // Audit log and auto-moderation management.
    $router->get('/api/v9/guilds/{guild_id}/audit-logs', static function (array $p): void {
        $user = authentication::requireUser(); [, $member] = Community::requireMembership($p['guild_id'], $user); Community::requirePermission($member, 128); global $db;
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 50))); $query = $db->table('guild_audit_logs')->where('guild_id', $p['guild_id']); if (!empty($_GET['user_id'])) $query->where('user_id', (string)$_GET['user_id']); if (!empty($_GET['action_type'])) $query->where('action_type', (int)$_GET['action_type']); if (!empty($_GET['before'])) $query->where('id', '<', (string)$_GET['before']);
        $rows = $query->orderBy('id', 'desc')->limit($limit)->get(); $entries = [];
        foreach ($rows as $r) $entries[] = ['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'user_id' => $r->user_id === null ? null : (string)$r->user_id, 'target_id' => $r->target_id === null ? null : (string)$r->target_id, 'action_type' => (int)$r->action_type, 'reason' => $r->reason, 'changes' => $r->changes_json ? (json_decode((string)$r->changes_json, true) ?: []) : [], 'options' => ['delete_member_days' => '0', 'members_removed' => '0'], 'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$r->created_at))];
        response::json(['audit_log_entries' => $entries, 'users' => [], 'webhooks' => []]);
    });
    $router->get('/api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}', static function (array $p) use ($membership, $json): void {
        $user = authentication::requireUser();
        $membership($p['guild_id'], $user);
        global $db;
        $row = $db->table('guild_auto_moderation_rules')->where('guild_id', $p['guild_id'])->where('id', $p['rule_id'])->first();
        if (!$row) response::notFound();
        response::json([
            'id' => (string)$row->id,
            'guild_id' => (string)$row->guild_id,
            'creator_id' => (string)$row->creator_id,
            'name' => (string)$row->name,
            'event_type' => (int)$row->event_type,
            'trigger_type' => (int)$row->trigger_type,
            'trigger_metadata' => $json($row->trigger_metadata_json),
            'actions' => $json($row->actions_json),
            'enabled' => (bool)$row->enabled,
            'exempt_roles' => $json($row->exempt_roles_json),
            'exempt_channels' => $json($row->exempt_channels_json),
        ]);
    });

    $router->get('/api/v9/guilds/{guild_id}/auto-moderation/rules', static function (array $p) use ($membership, $json): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $rows = $db->table('guild_auto_moderation_rules')->where('guild_id', $p['guild_id'])->get(); $out = [];
        foreach ($rows as $r) $out[] = ['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'creator_id' => (string)$r->creator_id, 'name' => (string)$r->name, 'event_type' => (int)$r->event_type, 'trigger_type' => (int)$r->trigger_type, 'trigger_metadata' => $json($r->trigger_metadata_json), 'actions' => $json($r->actions_json), 'enabled' => (bool)$r->enabled, 'exempt_roles' => $json($r->exempt_roles_json), 'exempt_channels' => $json($r->exempt_channels_json)]; response::json($out);
    });
    $router->post('/api/v9/guilds/{guild_id}/auto-moderation/rules', static function (array $p) use ($requireGuildPermission, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $b = response::body(); $name = trim((string)($b['name'] ?? '')); $trigger = (int)($b['trigger_type'] ?? 1); $actions = $b['actions'] ?? []; if ($name === '' || mb_strlen($name) > 100 || !is_array($actions) || !$actions || !in_array($trigger, [1, 2, 3, 4, 5, 6], true)) response::json(['message' => 'Invalid auto moderation rule', 'code' => 50035], 400); global $db;
        $db->table('guild_auto_moderation_rules')->insert(['guild_id' => $p['guild_id'], 'creator_id' => $user->id, 'name' => $name, 'event_type' => (int)($b['event_type'] ?? 1), 'trigger_type' => $trigger, 'trigger_metadata_json' => json_encode($b['trigger_metadata'] ?? []), 'actions_json' => json_encode($actions), 'enabled' => !empty($b['enabled']) ? 1 : 0, 'exempt_roles_json' => json_encode($b['exempt_roles'] ?? []), 'exempt_channels_json' => json_encode($b['exempt_channels'] ?? [])]); $r = $db->table('guild_auto_moderation_rules')->where('guild_id', $p['guild_id'])->where('creator_id', $user->id)->orderBy('id', 'desc')->first(); $audit($p['guild_id'], (string)$user->id, (string)$r->id, 140); response::json(['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'creator_id' => (string)$r->creator_id, 'name' => $name, 'event_type' => (int)$r->event_type, 'trigger_type' => $trigger, 'trigger_metadata' => $b['trigger_metadata'] ?? [], 'actions' => $actions, 'enabled' => (bool)$r->enabled, 'exempt_roles' => $b['exempt_roles'] ?? [], 'exempt_channels' => $b['exempt_channels'] ?? []], 201);
    });
    $router->patch('/api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}', static function (array $p) use ($requireGuildPermission, $json): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $b = response::body(); global $db; $r = $db->table('guild_auto_moderation_rules')->where('id', $p['rule_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $u = [];
        if (isset($b['name'])) $u['name'] = mb_substr(trim((string)$b['name']), 0, 100); if (isset($b['enabled'])) $u['enabled'] = $b['enabled'] ? 1 : 0; foreach (['trigger_metadata' => 'trigger_metadata_json', 'actions' => 'actions_json', 'exempt_roles' => 'exempt_roles_json', 'exempt_channels' => 'exempt_channels_json'] as $k => $col) if (isset($b[$k]) && is_array($b[$k])) $u[$col] = json_encode($b[$k]); if (!$u) response::json(['message' => 'No valid rule fields', 'code' => 50035], 400); $db->table('guild_auto_moderation_rules')->where('id', $r->id)->update($u); $fresh = $db->table('guild_auto_moderation_rules')->where('id', $r->id)->first(); response::json(['id' => (string)$fresh->id, 'guild_id' => (string)$fresh->guild_id, 'creator_id' => (string)$fresh->creator_id, 'name' => (string)$fresh->name, 'event_type' => (int)$fresh->event_type, 'trigger_type' => (int)$fresh->trigger_type, 'trigger_metadata' => $json($fresh->trigger_metadata_json), 'actions' => $json($fresh->actions_json), 'enabled' => (bool)$fresh->enabled, 'exempt_roles' => $json($fresh->exempt_roles_json), 'exempt_channels' => $json($fresh->exempt_channels_json)]);
    });
    $router->delete('/api/v9/guilds/{guild_id}/auto-moderation/rules/{rule_id}', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); global $db; $r = $db->table('guild_auto_moderation_rules')->where('id', $p['rule_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $db->table('guild_auto_moderation_rules')->where('id', $r->id)->delete(); http_response_code(204); exit;
    });

    // Soundboard library and stage instances.
    $router->get('/api/v9/guilds/{guild_id}/soundboard-sounds', static function (array $p) use ($membership): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $rows = $db->table('guild_soundboard_sounds')->where('guild_id', $p['guild_id'])->get(); $out = []; foreach ($rows as $r) $out[] = ['sound_id' => (string)$r->id, 'name' => (string)$r->name, 'volume' => (float)$r->volume, 'emoji_id' => $r->emoji_id === null ? null : (string)$r->emoji_id, 'emoji_name' => $r->emoji_name, 'guild_id' => (string)$r->guild_id, 'available' => true]; response::json($out);
    });
    $router->post('/api/v9/guilds/{guild_id}/soundboard-sounds', static function (array $p) use ($requireGuildPermission, $audit): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $b = response::body(); $name = trim((string)($b['name'] ?? '')); $soundData = (string)($b['sound'] ?? '');
        if ($name === '' || mb_strlen($name) > 32 || $soundData === '') response::json(['message' => 'Invalid soundboard payload', 'code' => 50035], 400);
        try { $asset = MediaStorage::storeSoundDataUri($soundData, $p['guild_id']); } catch (Throwable $e) { response::json(['message' => $e->getMessage(), 'code' => 50035], 400); }
        global $db; $db->table('guild_soundboard_sounds')->insert(['guild_id' => $p['guild_id'], 'name' => $name, 'sound_url' => '', 'sound_hash' => $asset['hash'], 'sound_ext' => $asset['extension'], 'volume' => max(0, min(1, (float)($b['volume'] ?? 1))), 'emoji_id' => $b['emoji_id'] ?? null, 'emoji_name' => $b['emoji_name'] ?? null, 'creator_id' => $user->id]);
        $r = $db->table('guild_soundboard_sounds')->where('guild_id', $p['guild_id'])->where('creator_id', $user->id)->orderBy('id', 'desc')->first(); $soundUrl = '/soundboard-sounds/' . $r->id; $db->table('guild_soundboard_sounds')->where('id', $r->id)->update(['sound_url' => $soundUrl]); $audit($p['guild_id'], (string)$user->id, (string)$r->id, 190);
        response::json(['sound_id' => (string)$r->id, 'name' => $name, 'volume' => (float)$r->volume, 'emoji_id' => $r->emoji_id === null ? null : (string)$r->emoji_id, 'emoji_name' => $r->emoji_name, 'guild_id' => (string)$p['guild_id'], 'available' => true, 'user' => authentication::serializeUser($user)], 201);
    });
    $router->get('/api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}', static function (array $p) use ($membership): void {
        $user = authentication::requireUser();
        $membership($p['guild_id'], $user);
        global $db;
        $row = $db->table('guild_soundboard_sounds')->where('id', $p['sound_id'])->where('guild_id', $p['guild_id'])->first();
        if (!$row) response::notFound();
        response::json([
            'sound_id' => (string)$row->id,
            'name' => (string)$row->name,
            'volume' => (float)$row->volume,
            'emoji_id' => $row->emoji_id === null ? null : (string)$row->emoji_id,
            'emoji_name' => $row->emoji_name,
            'guild_id' => (string)$row->guild_id,
            'available' => true,
            'user' => $db->table('users')->where('id', $row->creator_id)->first()
                ? authentication::serializeUser($db->table('users')->where('id', $row->creator_id)->first()) : null,
        ]);
    });
    $router->patch('/api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}', static function (array $p) use ($requireGuildPermission, $audit): void {
        $user = authentication::requireUser();
        $requireGuildPermission($p['guild_id'], $user, 32);
        $body = response::body();
        global $db;
        $row = $db->table('guild_soundboard_sounds')->where('id', $p['sound_id'])->where('guild_id', $p['guild_id'])->first();
        if (!$row) response::notFound();
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 32) response::json(['message' => 'Sound name must contain 1 to 32 characters', 'code' => 50035], 400);
            $updates['name'] = $name;
        }
        if (array_key_exists('volume', $body)) {
            $volume = (float)$body['volume'];
            if (!is_finite($volume) || $volume < 0 || $volume > 1) response::json(['message' => 'Sound volume must be between 0 and 1', 'code' => 50035], 400);
            $updates['volume'] = $volume;
        }
        if (array_key_exists('emoji_id', $body)) $updates['emoji_id'] = $body['emoji_id'] === null ? null : (string)$body['emoji_id'];
        if (array_key_exists('emoji_name', $body)) {
            $emojiName = $body['emoji_name'] === null ? null : trim((string)$body['emoji_name']);
            if ($emojiName !== null && mb_strlen($emojiName) > 32) response::json(['message' => 'Emoji name is too long', 'code' => 50035], 400);
            $updates['emoji_name'] = $emojiName;
        }
        if ($updates) {
            $db->table('guild_soundboard_sounds')->where('id', $row->id)->update($updates);
            $audit($p['guild_id'], (string)$user->id, (string)$row->id, 191, null, $updates);
            $row = $db->table('guild_soundboard_sounds')->where('id', $row->id)->first();
        }
        response::json([
            'sound_id' => (string)$row->id,
            'name' => (string)$row->name,
            'volume' => (float)$row->volume,
            'emoji_id' => $row->emoji_id === null ? null : (string)$row->emoji_id,
            'emoji_name' => $row->emoji_name,
            'guild_id' => (string)$row->guild_id,
            'available' => true,
        ]);
    });
    $router->delete('/api/v9/guilds/{guild_id}/soundboard-sounds/{sound_id}', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); global $db; $r = $db->table('guild_soundboard_sounds')->where('id', $p['sound_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $db->table('guild_soundboard_sounds')->where('id', $r->id)->delete(); if (!empty($r->sound_hash) && !empty($r->sound_ext)) @unlink(OPENCORD_ROOT . '/storage/media/sounds/' . $r->guild_id . '_' . $r->sound_hash . '.' . $r->sound_ext); http_response_code(204); exit;
    });

    $router->get('/api/v9/soundboard-default-sounds', static function (): void {
        // OpenCord currently has no bundled global sound catalog. Guild sounds
        // are returned by the guild-scoped endpoint and are never fabricated.
        response::json([]);
    });
    $router->put('/api/v9/channels/{channel_id}/voice-status', static function (array $p) use ($queue, $members): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if ($channel->guild_id === null || !in_array((int)$channel->type, [2, 13], true)) response::notFound();
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1];
        Community::requirePermission($member, 16);
        $body = response::body();
        $status = isset($body['status']) ? trim((string)$body['status']) : null;
        if ($status !== null && mb_strlen($status) > 500) response::json(['message' => 'Voice channel status must be 500 characters or fewer', 'code' => 50035], 400);
        global $db;
        $db->table('channels')->where('id', $channel->id)->update(['voice_status' => ($status === '' ? null : $status)]);
        $data = [
            'guild_id' => (string)$channel->guild_id,
            'channel_id' => (string)$channel->id,
            'status' => $status === '' ? null : $status,
        ];
        $queue($members((string)$channel->guild_id), 'VOICE_CHANNEL_STATUS_UPDATE', $data);
        http_response_code(204); exit;
    });
    $router->post('/api/v9/stage-instances', static function () use ($queue, $members): void {
        $user = authentication::requireUser(); $b = response::body(); $channelId = (string)($b['channel_id'] ?? ''); $channel = DiscordSerializer::requireChannel($channelId, $user); if ($channel->guild_id === null) response::notFound(); $m = Community::requireMembership((string)$channel->guild_id, $user)[1]; Community::requirePermission($m, 32); global $db; $topic = trim((string)($b['topic'] ?? '')); if ($topic === '' || mb_strlen($topic) > 120) response::json(['message' => 'Invalid stage topic', 'code' => 50035], 400); $db->table('stage_instances')->insert(['channel_id' => $channelId, 'guild_id' => $channel->guild_id, 'topic' => $topic, 'privacy_level' => (int)($b['privacy_level'] ?? 2), 'discoverable_disabled' => 1, 'created_at' => date('Y-m-d H:i:s')]); $r = $db->table('stage_instances')->where('channel_id', $channelId)->first(); $data = ['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'channel_id' => (string)$r->channel_id, 'topic' => (string)$r->topic, 'privacy_level' => (int)$r->privacy_level, 'discoverable_disabled' => true]; $queue($members((string)$channel->guild_id), 'STAGE_INSTANCE_CREATE', $data); response::json($data, 201);
    });
    $router->get('/api/v9/stage-instances/{channel_id}', static function (array $p): void {
        $user = authentication::requireUser(); DiscordSerializer::requireChannel($p['channel_id'], $user); global $db; $r = $db->table('stage_instances')->where('channel_id', $p['channel_id'])->first(); if (!$r) response::notFound(); response::json(['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'channel_id' => (string)$r->channel_id, 'topic' => (string)$r->topic, 'privacy_level' => (int)$r->privacy_level, 'discoverable_disabled' => true]);
    });
    $router->patch('/api/v9/stage-instances/{channel_id}', static function (array $p) use ($queue, $members): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); if ($channel->guild_id === null) response::notFound(); $m = Community::requireMembership((string)$channel->guild_id, $user)[1]; Community::requirePermission($m, 32); $b = response::body(); global $db; $r = $db->table('stage_instances')->where('channel_id', $p['channel_id'])->first(); if (!$r) response::notFound(); $topic = isset($b['topic']) ? trim((string)$b['topic']) : (string)$r->topic; if ($topic === '' || mb_strlen($topic) > 120) response::json(['message' => 'Invalid stage topic', 'code' => 50035], 400); $db->table('stage_instances')->where('id', $r->id)->update(['topic' => $topic]); $data = ['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'channel_id' => (string)$r->channel_id, 'topic' => $topic, 'privacy_level' => (int)$r->privacy_level, 'discoverable_disabled' => true]; $queue($members((string)$channel->guild_id), 'STAGE_INSTANCE_UPDATE', $data); response::json($data);
    });
    $router->delete('/api/v9/stage-instances/{channel_id}', static function (array $p) use ($queue, $members): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user); if ($channel->guild_id === null) response::notFound(); $m = Community::requireMembership((string)$channel->guild_id, $user)[1]; Community::requirePermission($m, 32); global $db; $r = $db->table('stage_instances')->where('channel_id', $p['channel_id'])->first(); if (!$r) response::notFound(); $db->table('stage_instances')->where('id', $r->id)->delete(); $queue($members((string)$channel->guild_id), 'STAGE_INSTANCE_DELETE', ['id' => (string)$r->id, 'guild_id' => (string)$channel->guild_id, 'channel_id' => (string)$p['channel_id']]); http_response_code(204); exit;
    });

    $router->get('/api/v9/stickers/{sticker_id}', static function (array $p): void {
        global $db; $r = $db->table('guild_stickers')->where('id', $p['sticker_id'])->first(); if (!$r) response::notFound();
        $user = $db->table('users')->where('id', $r->creator_id)->first(); response::json(['id' => (string)$r->id, 'guild_id' => (string)$r->guild_id, 'name' => (string)$r->name, 'description' => $r->description, 'tags' => (string)$r->tags, 'type' => 2, 'format_type' => (int)$r->format_type, 'asset' => $r->asset_hash, 'available' => true, 'user' => $user ? authentication::serializeUser($user) : null]);
    });
    $router->get('/api/v9/soundboard-sounds/{sound_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $r = $db->table('guild_soundboard_sounds')->where('id', $p['sound_id'])->first(); if (!$r) response::notFound(); $member = $db->table('guild_members')->where('guild_id', $r->guild_id)->where('user_id', $user->id)->first(); if (!$member) response::notFound();
        response::json(['sound_id' => (string)$r->id, 'name' => (string)$r->name, 'volume' => (float)$r->volume, 'emoji_id' => $r->emoji_id === null ? null : (string)$r->emoji_id, 'emoji_name' => $r->emoji_name, 'guild_id' => (string)$r->guild_id, 'available' => true, 'sound' => $r->sound_url]);
    });
    $router->get('/api/v9/soundboard-sounds/{sound_id}/guild/{guild_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $r = $db->table('guild_soundboard_sounds')->where('id', $p['sound_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound(); $member = $db->table('guild_members')->where('guild_id', $r->guild_id)->where('user_id', $user->id)->first(); if (!$member) response::notFound();
        response::json(['sound_id' => (string)$r->id, 'name' => (string)$r->name, 'volume' => (float)$r->volume, 'emoji_id' => $r->emoji_id === null ? null : (string)$r->emoji_id, 'emoji_name' => $r->emoji_name, 'guild_id' => (string)$r->guild_id, 'available' => true, 'sound' => $r->sound_url]);
    });

    // Webhooks are authenticated by their high-entropy token; the token is never stored in plaintext.
    $serializeWebhook = static function (object $row, ?string $token = null): array {
        $data = ['id' => (string)$row->id, 'type' => 1, 'guild_id' => $row->guild_id === null ? null : (string)$row->guild_id,
            'channel_id' => (string)$row->channel_id, 'name' => (string)$row->name, 'avatar' => $row->avatar,
            'user' => null, 'application_id' => null, 'source_guild' => null, 'source_channel' => null];
        if ($token !== null) { $data['token'] = $token; $data['url'] = rtrim((string)oc_env('APP_URL', ''), '/') . '/api/v9/webhooks/' . $row->id . '/' . $token; }
        return $data;
    };
    $router->get('/api/v9/guilds/{guild_id}/webhooks', static function (array $p) use ($requireGuildPermission, $serializeWebhook): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); global $db;
        $rows = $db->table('guild_webhooks')->where('guild_id', $p['guild_id'])->get(); $out = [];
        foreach ($rows as $row) $out[] = $serializeWebhook($row); response::json($out);
    });
    $router->post('/api/v9/channels/{channel_id}/webhooks', static function (array $p) use ($serializeWebhook): void {
        $user = authentication::requireUser(); $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        if ($channel->guild_id === null) response::json(['message' => 'Webhooks require a guild channel', 'code' => 50035], 400);
        $member = Community::requireMembership((string)$channel->guild_id, $user)[1]; Community::requirePermission($member, 32);
        $body = response::body(); $name = trim((string)($body['name'] ?? '')); if ($name === '' || mb_strlen($name) > 80) response::json(['message' => 'Webhook name must contain 1 to 80 characters', 'code' => 50035], 400);
        $token = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '='); global $db;
        $db->table('guild_webhooks')->insert(['guild_id' => $channel->guild_id, 'channel_id' => $channel->id, 'creator_id' => $user->id, 'name' => $name, 'token_hash' => hash('sha256', $token), 'created_at' => date('Y-m-d H:i:s')]);
        $row = $db->table('guild_webhooks')->where('channel_id', $channel->id)->where('creator_id', $user->id)->orderBy('id', 'desc')->first(); response::json($serializeWebhook($row, $token), 201);
    });
    $router->get('/api/v9/webhooks/{webhook_id}', static function (array $p) use ($serializeWebhook): void {
        $user = authentication::requireUser(); global $db; $row = $db->table('guild_webhooks')->where('id', $p['webhook_id'])->first(); if (!$row) response::notFound();
        if ($row->guild_id !== null) { $m = $db->table('guild_members')->where('guild_id', $row->guild_id)->where('user_id', $user->id)->first(); if (!$m || (!Community::hasPermission($m, 32) && (string)$row->creator_id !== (string)$user->id)) response::notFound(); }
        response::json($serializeWebhook($row));
    });
    $router->patch('/api/v9/webhooks/{webhook_id}', static function (array $p) use ($serializeWebhook): void {
        $user = authentication::requireUser(); $body = response::body(); global $db; $row = $db->table('guild_webhooks')->where('id', $p['webhook_id'])->first(); if (!$row) response::notFound();
        $member = $db->table('guild_members')->where('guild_id', $row->guild_id)->where('user_id', $user->id)->first(); if (!$member || (!Community::hasPermission($member, 32) && (string)$row->creator_id !== (string)$user->id)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        $updates = []; if (isset($body['name'])) { $name = trim((string)$body['name']); if ($name === '' || mb_strlen($name) > 80) response::json(['message' => 'Invalid webhook name', 'code' => 50035], 400); $updates['name'] = $name; }
        if (array_key_exists('channel_id', $body)) { $channel = $db->table('channels')->where('id', (string)$body['channel_id'])->where('guild_id', $row->guild_id)->first(); if (!$channel) response::notFound(); $updates['channel_id'] = $channel->id; }
        if (!$updates) response::json($serializeWebhook($row)); $db->table('guild_webhooks')->where('id', $row->id)->update($updates); $fresh = $db->table('guild_webhooks')->where('id', $row->id)->first(); response::json($serializeWebhook($fresh));
    });
    $router->delete('/api/v9/webhooks/{webhook_id}', static function (array $p): void {
        $user = authentication::requireUser(); global $db; $row = $db->table('guild_webhooks')->where('id', $p['webhook_id'])->first(); if (!$row) response::notFound(); $member = $db->table('guild_members')->where('guild_id', $row->guild_id)->where('user_id', $user->id)->first(); if (!$member || (!Community::hasPermission($member, 32) && (string)$row->creator_id !== (string)$user->id)) response::json(['message' => 'Missing Permissions', 'code' => 50013], 403); $db->table('guild_webhooks')->where('id', $row->id)->delete(); http_response_code(204); exit;
    });
    $router->post('/api/v9/webhooks/{webhook_id}/{webhook_token}', static function (array $p): void {
        global $db; $row = $db->table('guild_webhooks')->where('id', $p['webhook_id'])->where('token_hash', hash('sha256', (string)$p['webhook_token']))->first(); if (!$row) response::notFound();
        $body = response::body(); $content = (string)($body['content'] ?? ''); if (mb_strlen($content) > 2000) response::json(['message' => 'Message content is too long', 'code' => 50035], 400);
        $channel = $db->table('channels')->where('id', $row->channel_id)->first(); if (!$channel) response::notFound();
        $authorName = trim((string)($body['username'] ?? $row->name)); if ($authorName === '') $authorName = (string)$row->name;
        $avatarUrl = isset($body['avatar_url']) ? trim((string)$body['avatar_url']) : null;
        if ($avatarUrl !== null && $avatarUrl !== '' && (!filter_var($avatarUrl, FILTER_VALIDATE_URL) || !str_starts_with($avatarUrl, 'https://'))) response::json(['message' => 'avatar_url must be an HTTPS URL', 'code' => 50035], 400);
        if ($content === '' && empty($body['embeds']) && empty($body['components'])) response::json(['message' => 'Webhook message must contain content, embeds, or components', 'code' => 50035], 400);
        $messageId = $db->table('messages')->insert(['channel_id' => $channel->id, 'guild_id' => $channel->guild_id, 'author_id' => $row->creator_id, 'webhook_id' => $row->id, 'webhook_username' => mb_substr($authorName, 0, 80), 'webhook_avatar' => $avatarUrl, 'content' => $content, 'embeds_json' => isset($body['embeds']) && is_array($body['embeds']) ? json_encode(array_slice($body['embeds'], 0, 10), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null, 'components_json' => isset($body['components']) && is_array($body['components']) ? json_encode(array_slice($body['components'], 0, 5), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null, 'created_at' => date('Y-m-d H:i:s')]);
        $db->table('channels')->where('id', $channel->id)->update(['last_message_id' => $messageId]);
        if (isset($_GET['wait']) && $_GET['wait'] === 'true') { $message = $db->table('messages')->where('id', $messageId)->first(); response::json(DiscordSerializer::message($message)); }
        http_response_code(204); exit;
    });

    $router->get('/api/v9/guilds/{guild_id}/basic', static function (array $p): void {
        $user = authentication::requireUser();
        [$guild, $membership] = Community::requireMembership($p['guild_id'], $user);
        response::json(DiscordSerializer::guild($guild, $membership));
    });

    // Guild onboarding configuration is persisted and returned as the client's documented shape.
    $router->get('/api/v9/guilds/{guild_id}/onboarding', static function (array $p) use ($membership, $json): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db; $r = $db->table('guild_onboarding')->where('guild_id', $p['guild_id'])->first(); response::json(['guild_id' => (string)$p['guild_id'], 'enabled' => $r ? (bool)$r->enabled : false, 'mode' => $r ? (int)$r->mode : 0, 'default_channel_ids' => $r ? $json($r->default_channel_ids_json) : [], 'prompts' => $r ? $json($r->prompts_json) : [], 'rules_channel_id' => null, 'welcome_channels' => []]);
    });
    $router->put('/api/v9/guilds/{guild_id}/onboarding', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); $b = response::body(); $defaults = $b['default_channel_ids'] ?? []; $prompts = $b['prompts'] ?? []; if (!is_array($defaults) || !is_array($prompts) || count($prompts) > 20) response::json(['message' => 'Invalid onboarding configuration', 'code' => 50035], 400); global $db;
        foreach ($defaults as $channelId) if (!$db->table('channels')->where('id', (string)$channelId)->where('guild_id', $p['guild_id'])->first()) response::json(['message' => 'Default channel does not belong to this server', 'code' => 50035], 400);
        $payload = ['enabled' => !empty($b['enabled']) ? 1 : 0, 'mode' => (int)($b['mode'] ?? 0), 'default_channel_ids_json' => json_encode(array_values($defaults)), 'prompts_json' => json_encode(array_values($prompts))]; $existing = $db->table('guild_onboarding')->where('guild_id', $p['guild_id'])->first(); if ($existing) $db->table('guild_onboarding')->where('guild_id', $p['guild_id'])->update($payload); else $db->table('guild_onboarding')->insert(['guild_id' => $p['guild_id']] + $payload); response::json(['guild_id' => (string)$p['guild_id'], 'enabled' => (bool)$payload['enabled'], 'mode' => $payload['mode'], 'default_channel_ids' => $defaults, 'prompts' => $prompts, 'rules_channel_id' => null, 'welcome_channels' => []]);
    });

    // The client requests this guild index; command writes use Discord's application-scoped route.
    $router->get('/api/v9/guilds/{guild_id}/application-command-index', static function (array $p) use ($membership, $json): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db;
        $rows = $db->table('guild_application_commands')->where('guild_id', $p['guild_id'])->get();
        $commands = [];
        foreach ($rows as $r) $commands[] = ['id' => (string)$r->id, 'application_id' => (string)$r->application_id, 'guild_id' => (string)$r->guild_id, 'name' => (string)$r->name, 'description' => (string)$r->description, 'options' => $json($r->options_json), 'type' => (int)$r->type, 'default_member_permissions' => $r->default_member_permissions, 'dm_permission' => (bool)$r->dm_permission, 'nsfw' => (bool)$r->nsfw, 'version' => (string)$r->version];
        response::json(['application_commands' => $commands, 'guild_id' => (string)$p['guild_id']]);
    });
    $router->get('/api/v9/guilds/{guild_id}/application-commands/{command_id}', static function (array $p) use ($membership, $json): void {
        $user = authentication::requireUser(); $membership($p['guild_id'], $user); global $db;
        $r = $db->table('guild_application_commands')->where('id', $p['command_id'])->where('guild_id', $p['guild_id'])->first(); if (!$r) response::notFound();
        response::json(['id' => (string)$r->id, 'application_id' => (string)$r->application_id, 'guild_id' => (string)$r->guild_id, 'name' => (string)$r->name, 'description' => (string)$r->description, 'options' => $json($r->options_json), 'type' => (int)$r->type, 'default_member_permissions' => $r->default_member_permissions, 'dm_permission' => (bool)$r->dm_permission, 'nsfw' => (bool)$r->nsfw, 'version' => (string)$r->version]);
    });
    $router->post('/api/v9/applications/{application_id}/guilds/{guild_id}/commands', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); global $db; $application = $db->table('applications')->where('id', $p['application_id'])->where('owner_id', $user->id)->first(); if (!$application) response::notFound(); $b = response::body(); $name = (string)($b['name'] ?? ''); $desc = (string)($b['description'] ?? '');
        if (!preg_match('/^[\w-]{1,32}$/u', $name) || mb_strlen($desc) > 100) response::json(['message' => 'Invalid command', 'code' => 50035], 400);
        global $db; $existing = $db->table('guild_application_commands')->where('guild_id', $p['guild_id'])->where('application_id', $p['application_id'])->where('name', $name)->first();
        $values = ['description' => $desc, 'type' => (int)($b['type'] ?? 1), 'options_json' => json_encode($b['options'] ?? []), 'default_member_permissions' => $b['default_member_permissions'] ?? null, 'dm_permission' => !empty($b['dm_permission']) ? 1 : 0, 'nsfw' => !empty($b['nsfw']) ? 1 : 0, 'version' => (string)time()];
        if ($existing) $db->table('guild_application_commands')->where('id', $existing->id)->update($values);
        else { $db->table('guild_application_commands')->insert(['guild_id' => $p['guild_id'], 'application_id' => $p['application_id'], 'name' => $name] + $values); $existing = $db->table('guild_application_commands')->where('guild_id', $p['guild_id'])->where('application_id', $p['application_id'])->where('name', $name)->first(); }
        response::json(['id' => (string)$existing->id, 'application_id' => (string)$p['application_id'], 'guild_id' => (string)$p['guild_id'], 'name' => $name, 'description' => $desc, 'options' => $b['options'] ?? [], 'type' => (int)($b['type'] ?? 1), 'default_member_permissions' => $values['default_member_permissions'], 'dm_permission' => (bool)$values['dm_permission'], 'nsfw' => (bool)$values['nsfw'], 'version' => $values['version']], $existing ? 200 : 201);
    });
    $router->get('/api/v9/channels/{channel_id}/application-commands/search', static function (array $p): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel($p['channel_id'], $user);
        global $db;
        $commands = [];
        if ($channel->guild_id !== null) {
            Community::requireMembership((string)$channel->guild_id, $user);
            $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
            $query = $db->table('guild_application_commands')->where('guild_id', $channel->guild_id);
            $search = trim((string)($_GET['query'] ?? $_GET['name'] ?? ''));
            if ($search !== '') {
                if (mb_strlen($search) > 100) response::json(['message' => 'Command search query is too long', 'code' => 50035], 400);
                $needle = '%' . addcslashes($search, '%_\\') . '%';
                $query->where('name', 'LIKE', $needle);
            }
            if (!empty($_GET['application_id']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['application_id'])) {
                $query->where('application_id', (string)$_GET['application_id']);
            }
            foreach ($query->orderBy('name', 'asc')->limit($limit)->get() as $row) {
                $commands[] = [
                    'id' => (string)$row->id,
                    'application_id' => (string)$row->application_id,
                    'guild_id' => (string)$row->guild_id,
                    'name' => (string)$row->name,
                    'description' => (string)$row->description,
                    'options' => $json($row->options_json),
                    'type' => (int)$row->type,
                    'default_member_permissions' => $row->default_member_permissions,
                    'dm_permission' => (bool)$row->dm_permission,
                    'nsfw' => (bool)$row->nsfw,
                    'version' => (string)$row->version,
                ];
            }
        }
        response::json([
            'application_commands' => $commands,
            'applications' => [],
            'users' => [],
            'integrations' => [],
            'guild_id' => $channel->guild_id === null ? null : (string)$channel->guild_id,
        ]);
    });

    $router->delete('/api/v9/applications/{application_id}/guilds/{guild_id}/commands/{command_id}', static function (array $p) use ($requireGuildPermission): void {
        $user = authentication::requireUser(); $requireGuildPermission($p['guild_id'], $user, 32); global $db; $application = $db->table('applications')->where('id', $p['application_id'])->where('owner_id', $user->id)->first(); if (!$application) response::notFound();
        $db->table('guild_application_commands')->where('id', $p['command_id'])->where('application_id', $p['application_id'])->where('guild_id', $p['guild_id'])->delete(); http_response_code(204); exit;
    });
};
