<?php
declare(strict_types=1);

namespace opencord;

final class DiscordSerializer
{
    public static function guild(object $guild, object $membership): array
    {
        $features = Community::guildFeatures($guild);
        // The web client hydrates newly-created guilds from this nested object.
        // Keep it in sync with the Gateway serializer so REST and GUILD_CREATE
        // never disagree about the guild's core properties.
        $properties = [
            'id' => (string)$guild->id,
            'name' => (string)$guild->name,
            'description' => $guild->description ?? null,
            'icon' => $guild->icon ?? null,
            'splash' => $guild->splash ?? null,
            'banner' => $guild->banner ?? null,
            'features' => $features,
            'preferred_locale' => $guild->preferred_locale ?? 'en-US',
            'owner_id' => (string)$guild->owner_id,
            'application_id' => isset($guild->application_id) ? (string)$guild->application_id : null,
            'afk_channel_id' => isset($guild->afk_channel_id) ? (string)$guild->afk_channel_id : null,
            'afk_timeout' => (int)($guild->afk_timeout ?? 300),
            'system_channel_id' => isset($guild->system_channel_id) ? (string)$guild->system_channel_id : null,
            'verification_level' => (int)($guild->verification_level ?? 0),
            'explicit_content_filter' => (int)($guild->explicit_content_filter ?? 0),
            'default_message_notifications' => (int)($guild->default_message_notifications ?? 0),
            'mfa_level' => (int)($guild->mfa_level ?? 0),
            'vanity_url_code' => $guild->vanity_url_code ?? null,
            'premium_tier' => (int)($guild->premium_tier ?? 0),
            'premium_progress_bar_enabled' => (bool)($guild->premium_progress_bar_enabled ?? false),
            'system_channel_flags' => (int)($guild->system_channel_flags ?? 0),
            'discovery_splash' => $guild->discovery_splash ?? null,
            'rules_channel_id' => isset($guild->rules_channel_id) ? (string)$guild->rules_channel_id : null,
            'safety_alerts_channel_id' => isset($guild->safety_alerts_channel_id) ? (string)$guild->safety_alerts_channel_id : null,
            'public_updates_channel_id' => isset($guild->public_updates_channel_id) ? (string)$guild->public_updates_channel_id : null,
            'nsfw_level' => (int)($guild->nsfw_level ?? 0),
        ];
        return [
            'id' => (string)$guild->id,
            'properties' => $properties,
            'data_mode' => 'full',
            'name' => (string)$guild->name,
            'icon' => $guild->icon,
            'owner_id' => (string)$guild->owner_id,
            'owner' => (bool)$membership->is_owner,
            'permissions' => (string)$membership->permissions,
            'features' => $features,
            'approximate_member_count' => (int)$guild->member_count,
            'approximate_presence_count' => 0,
            'splash' => $guild->splash ?? null,
            'banner' => $guild->banner ?? null,
            'description' => $guild->description ?? null,
            'vanity_url_code' => null,
            'verification_level' => (int)($guild->verification_level ?? 0),
            'default_message_notifications' => (int)($guild->default_message_notifications ?? 0),
            'explicit_content_filter' => (int)($guild->explicit_content_filter ?? 0),
            'roles' => Community::roles((string)$guild->id),
            'emojis' => self::guildEmojis((string)$guild->id),
            'stickers' => self::guildStickers((string)$guild->id),
            'guild_scheduled_events' => self::guildScheduledEvents((string)$guild->id),
            'stage_instances' => self::guildStageInstances((string)$guild->id),
            'mfa_level' => 0,
            'premium_tier' => 0,
            'premium_subscription_count' => 0,
            'nsfw_level' => (int)($guild->nsfw_level ?? 0),
            'system_channel_id' => $guild->system_channel_id ? (string)$guild->system_channel_id : null,
            'rules_channel_id' => $guild->rules_channel_id ? (string)$guild->rules_channel_id : null,
            'public_updates_channel_id' => $guild->public_updates_channel_id ? (string)$guild->public_updates_channel_id : null,
        ];
    }

    public static function channel(object $channel, bool $withRecipients = true, ?string $excludeUserId = null): array
    {
        global $db;

        $isDm = $channel->guild_id === null;
        $result = [
            'id' => (string)$channel->id,
            'type' => (int)$channel->type,
            'guild_id' => $isDm ? null : (string)$channel->guild_id,
            'position' => (int)$channel->position,
            'name' => $isDm
                ? (trim((string)$channel->name) === '' ? null : (string)$channel->name)
                : (string)$channel->name,
            'topic' => $channel->topic,
            'nsfw' => (bool)$channel->nsfw,
            'last_message_id' => $channel->last_message_id ? (string)$channel->last_message_id : null,
            'rate_limit_per_user' => (int)$channel->rate_limit_per_user,
            'icon' => $channel->icon ?? null,
            'owner_id' => $channel->owner_id === null ? null : (string)$channel->owner_id,
            'parent_id' => isset($channel->parent_id) && $channel->parent_id !== null ? (string)$channel->parent_id : null,
            'permission_overwrites' => self::channelOverwrites((string)$channel->id),
            'flags' => (int)($channel->flags ?? 0)
        ];

        if (in_array((int)$channel->type, [15, 16], true)) {
            $tags = $db->table('channel_forum_tags')->where('channel_id', $channel->id)->orderBy('position', 'asc')->orderBy('id', 'asc')->get();
            $result['available_tags'] = [];
            foreach ($tags as $tag) $result['available_tags'][] = [
                'id' => (string)$tag->id,
                'name' => (string)$tag->name,
                'moderated' => (bool)$tag->moderated,
                'emoji_id' => $tag->emoji_id === null ? null : (string)$tag->emoji_id,
                'emoji_name' => $tag->emoji_name,
            ];
            $result['default_auto_archive_duration'] = isset($channel->default_auto_archive_duration) && $channel->default_auto_archive_duration !== null
                ? (int)$channel->default_auto_archive_duration : 1440;
            $result['default_reaction_emoji'] = $channel->default_reaction_emoji_json
                ? (json_decode((string)$channel->default_reaction_emoji_json, true) ?: null) : null;
            $result['default_forum_layout'] = isset($channel->default_forum_layout) ? (int)$channel->default_forum_layout : 0;
            $result['default_sort_order'] = isset($channel->default_sort_order) && $channel->default_sort_order !== null
                ? (int)$channel->default_sort_order : null;
            $result['default_tag_setting'] = (string)($channel->default_tag_setting ?? 'match_some');
        }

        if (in_array((int)$channel->type, [2, 13], true)) {
            $result['bitrate'] = $channel->bitrate === null ? null : (int)$channel->bitrate;
            $result['user_limit'] = (int)($channel->user_limit ?? 0);
            $result['rtc_region'] = $channel->rtc_region ?? null;
            $result['video_quality_mode'] = $channel->video_quality_mode === null ? null : (int)$channel->video_quality_mode;
            $result['status'] = $channel->voice_status ?? null;
        }

        if (isset($channel->parent_id) && $channel->parent_id !== null) {
            $result['thread_metadata'] = [
                'archived' => (bool)($channel->archived ?? false),
                'auto_archive_duration' => (int)($channel->auto_archive_duration ?? 1440),
                'archive_timestamp' => !empty($channel->archived_at) ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$channel->archived_at)) : null,
                'locked' => (bool)($channel->locked ?? false),
                'invitable' => (bool)($channel->invitable ?? true),
            ];
            $result['member'] = null;
            $result['applied_tags'] = $channel->applied_tags_json
                ? (json_decode((string)$channel->applied_tags_json, true) ?: []) : [];
        }

        if ($isDm && $withRecipients) {
            $memberships = $db->table('channel_recipients')->where('channel_id', $channel->id)->get();
            $recipients = [];
            foreach ($memberships as $membership) {
                if ($excludeUserId !== null && (string)$membership->user_id === $excludeUserId) {
                    continue;
                }
                $recipient = $db->table('users')->where('id', $membership->user_id)->first();
                if ($recipient) {
                    $recipients[] = authentication::serializeUser($recipient);
                }
            }
            $result['recipients'] = $recipients;
        }

        return $result;
    }

    private static function channelOverwrites(string $channelId): array
    {
        global $db;
        $rows = $db->table('channel_permission_overwrites')->where('channel_id', $channelId)->get();
        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'id' => (string)$row->target_id,
                'type' => (int)$row->target_type,
                'allow' => (string)$row->allow_permissions,
                'deny' => (string)$row->deny_permissions,
            ];
        }
        return $result;
    }

    public static function message(object $message, ?string $currentUserId = null): ?array
    {
        global $db;
        $author = $db->table('users')->where('id', $message->author_id)->first();
        $webhook = !empty($message->webhook_id) ? $db->table('guild_webhooks')->where('id', $message->webhook_id)->first() : null;
        if (!$author && !$webhook) {
            return null;
        }

        $reactionRows = $db->table('message_reactions')->where('message_id', $message->id)->get();
        $reactionGroups = [];
        foreach ($reactionRows as $reactionRow) {
            $key = (string)$reactionRow->emoji_key;
            if (!isset($reactionGroups[$key])) {
                $parts = explode(':', $key, 2);
                $reactionGroups[$key] = [
                    'count' => 0,
                    'me' => false,
                    'emoji' => count($parts) === 2
                        ? ['id' => $parts[1], 'name' => $parts[0]]
                        : ['id' => null, 'name' => $key],
                ];
            }
            $reactionGroups[$key]['count']++;
            if ($currentUserId !== null && (string)$reactionRow->user_id === $currentUserId) {
                $reactionGroups[$key]['me'] = true;
            }
        }

        $attachments = [];
        $attachmentRows = $db->table('message_attachments')->where('message_id', $message->id)->get();
        foreach ($attachmentRows as $attachment) {
            $attachments[] = [
                'id' => (string)$attachment->id,
                'filename' => (string)$attachment->filename,
                'description' => $attachment->description,
                'content_type' => $attachment->content_type,
                'size' => (int)$attachment->size,
                'url' => (string)$attachment->url,
                'proxy_url' => (string)$attachment->proxy_url,
                'width' => $attachment->width === null ? null : (int)$attachment->width,
                'height' => $attachment->height === null ? null : (int)$attachment->height,
            ];
        }
        $mentions = [];
        $mentionRows = $db->table('message_mentions')->where('message_id', $message->id)->get();
        foreach ($mentionRows as $mentionRow) {
            $mentionedUser = $db->table('users')->where('id', $mentionRow->mentioned_user_id)->first();
            if ($mentionedUser) $mentions[] = authentication::serializeUser($mentionedUser);
        }
        $mentionRoles = [];
        if ($message->guild_id !== null && preg_match_all('/<@&([0-9]{1,20})>/', (string)$message->content, $roleMatches)) {
            $mentionRoles = array_values(array_unique($roleMatches[1]));
        }
        $mentionEveryone = preg_match('/@(everyone|here)\b/i', (string)$message->content) === 1;

        $pollData = null;
        $pollRow = $db->table('message_polls')->where('message_id', $message->id)->first();
        if ($pollRow) {
            $answers = json_decode((string)$pollRow->answers_json, true) ?: [];
            foreach ($answers as &$answer) {
                $answerId = (int)($answer['answer_id'] ?? 0);
                $answer['poll_media'] = $answer['poll_media'] ?? ['text' => (string)($answer['text'] ?? ''), 'emoji' => null];
                $answer['answer_id'] = $answerId;
                $answer['count'] = (int)$db->table('message_poll_votes')->where('message_id', $message->id)->where('answer_id', $answerId)->count();
                $answer['me_voted'] = $currentUserId !== null && (bool)$db->table('message_poll_votes')->where('message_id', $message->id)->where('answer_id', $answerId)->where('user_id', $currentUserId)->first();
            }
            unset($answer);
            $pollData = ['question' => ['text' => (string)$pollRow->question_text, 'emoji' => null], 'answers' => $answers, 'expiry' => $pollRow->expires_at ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$pollRow->expires_at)) : null, 'allow_multiselect' => (bool)$pollRow->allow_multiselect, 'layout_type' => (int)$pollRow->layout_type];
        }

        return [
            'id' => (string)$message->id,
            'channel_id' => (string)$message->channel_id,
            'guild_id' => $message->guild_id === null ? null : (string)$message->guild_id,
            'author' => $webhook ? ['id' => (string)$webhook->id, 'username' => (string)($message->webhook_username ?? $webhook->name), 'global_name' => null, 'discriminator' => '0000', 'avatar' => $message->webhook_avatar ?? $webhook->avatar, 'bot' => true, 'system' => false, 'flags' => 0, 'public_flags' => 0] : authentication::serializeUser($author),
            'content' => (string)$message->content,
            'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$message->created_at)),
            'edited_timestamp' => $message->edited_at ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$message->edited_at)) : null,
            'tts' => false,
            'mention_everyone' => $mentionEveryone,
            'mentions' => $mentions,
            'mention_roles' => $mentionRoles,
            'attachments' => $attachments,
            'embeds' => $message->embeds_json ? (json_decode((string)$message->embeds_json, true) ?: []) : [],
            'reactions' => array_values($reactionGroups),
            'pinned' => (bool)$message->pinned,
            'type' => (int)($message->message_type ?? 0),
            'message_reference' => $message->message_reference_json ? (json_decode((string)$message->message_reference_json, true) ?: null) : null,
            'sticker_items' => $message->sticker_items_json ? (json_decode((string)$message->sticker_items_json, true) ?: []) : [],
            'allowed_mentions' => $message->allowed_mentions_json ? (json_decode((string)$message->allowed_mentions_json, true) ?: null) : null,
            'webhook_id' => $webhook ? (string)$webhook->id : null,
            'flags' => (int)($message->flags ?? 0),
            'components' => $message->components_json ? (json_decode((string)$message->components_json, true) ?: []) : [],
            'poll' => $pollData
        ];
    }

    private static function guildEmojis(string $guildId): array
    {
        global $db;
        $rows = $db->table('guild_emojis')->where('guild_id', $guildId)->get();
        $result = [];
        foreach ($rows as $row) $result[] = [
            'id' => (string)$row->id, 'name' => (string)$row->name, 'roles' => [], 'user' => null,
            'require_colons' => true, 'managed' => false, 'animated' => (bool)$row->animated, 'available' => true,
        ];
        return $result;
    }

    private static function guildScheduledEvents(string $guildId): array
    {
        global $db;
        $rows = $db->table('scheduled_events')->where('guild_id', $guildId)->orderBy('scheduled_start_time', 'asc')->get();
        $result = [];
        foreach ($rows as $row) $result[] = [
            'id' => (string)$row->id, 'guild_id' => $guildId,
            'channel_id' => $row->channel_id === null ? null : (string)$row->channel_id,
            'creator_id' => (string)$row->creator_id, 'name' => (string)$row->name,
            'description' => $row->description,
            'scheduled_start_time' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->scheduled_start_time)),
            'scheduled_end_time' => $row->scheduled_end_time ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$row->scheduled_end_time)) : null,
            'privacy_level' => (int)$row->privacy_level, 'status' => (int)$row->status,
            'entity_type' => (int)$row->entity_type,
            'entity_id' => $row->entity_id === null ? null : (string)$row->entity_id,
            'entity_metadata' => $row->entity_metadata_json ? (json_decode((string)$row->entity_metadata_json, true) ?: null) : null,
        ];
        return $result;
    }

    private static function guildStageInstances(string $guildId): array
    {
        global $db;
        $rows = $db->table('stage_instances')->where('guild_id', $guildId)->get();
        $result = [];
        foreach ($rows as $row) $result[] = [
            'id' => (string)$row->id, 'guild_id' => $guildId,
            'channel_id' => (string)$row->channel_id, 'topic' => (string)$row->topic,
            'privacy_level' => (int)$row->privacy_level, 'discoverable_disabled' => true,
        ];
        return $result;
    }

    private static function guildStickers(string $guildId): array
    {
        global $db;
        $rows = $db->table('guild_stickers')->where('guild_id', $guildId)->get();
        $result = [];
        foreach ($rows as $row) $result[] = [
            'id' => (string)$row->id, 'guild_id' => $guildId, 'name' => (string)$row->name,
            'description' => $row->description, 'tags' => (string)$row->tags, 'type' => 2, 'asset' => $row->asset_hash,
            'format_type' => (int)$row->format_type, 'available' => true, 'user' => null,
        ];
        return $result;
    }

    public static function effectiveChannelPermissions(object $channel, object $user): int
    {
        global $db;
        if ($channel->guild_id === null) return 0;
        $membership = $db->table('guild_members')
            ->where('guild_id', $channel->guild_id)
            ->where('user_id', $user->id)
            ->first();
        if (!$membership) return 0;
        $permissions = Community::memberPermissions((string)$channel->guild_id, $membership);
        if (Community::hasPermission($membership, 8) || ($permissions & 8) === 8) return $permissions;

        $roleRows = $db->table('guild_member_roles')
            ->where('guild_id', $channel->guild_id)
            ->where('user_id', $user->id)
            ->get();
        $roleIds = [(string)$channel->guild_id];
        foreach ($roleRows as $roleRow) $roleIds[] = (string)$roleRow->role_id;
        $roleIds = array_values(array_unique($roleIds));

        $permissionChannels = [];
        if (!empty($channel->parent_id) && in_array((int)$channel->type, [10, 11, 12], true)) {
            // Threads inherit the permissions of their parent text/forum channel.
            $parent = $db->table('channels')->where('id', $channel->parent_id)->where('guild_id', $channel->guild_id)->first();
            if ($parent) $permissionChannels[] = $parent;
        } elseif (!empty($channel->parent_id)) {
            // A text/voice child of a category inherits category overwrites first,
            // then applies its own channel overwrites on top.
            $parent = $db->table('channels')->where('id', $channel->parent_id)->where('guild_id', $channel->guild_id)->first();
            if ($parent && (int)$parent->type === 4) $permissionChannels[] = $parent;
            $permissionChannels[] = $channel;
        } else {
            $permissionChannels[] = $channel;
        }

        foreach ($permissionChannels as $permissionChannel) {
            $everyoneOverwrite = $db->table('channel_permission_overwrites')
                ->where('channel_id', $permissionChannel->id)
                ->where('target_id', (string)$channel->guild_id)
                ->where('target_type', 0)
                ->first();
            if ($everyoneOverwrite) {
                $permissions = ($permissions | (int)$everyoneOverwrite->allow_permissions)
                    & ~(int)$everyoneOverwrite->deny_permissions;
            }

            $roleAllow = 0;
            $roleDeny = 0;
            foreach ($roleIds as $roleId) {
                if ($roleId === (string)$channel->guild_id) continue;
                $overwrite = $db->table('channel_permission_overwrites')
                    ->where('channel_id', $permissionChannel->id)
                    ->where('target_id', $roleId)
                    ->where('target_type', 0)
                    ->first();
                if ($overwrite) {
                    $roleAllow |= (int)$overwrite->allow_permissions;
                    $roleDeny |= (int)$overwrite->deny_permissions;
                }
            }
            $permissions = ($permissions | $roleAllow) & ~$roleDeny;

            $memberOverwrite = $db->table('channel_permission_overwrites')
                ->where('channel_id', $permissionChannel->id)
                ->where('target_id', (string)$user->id)
                ->where('target_type', 1)
                ->first();
            if ($memberOverwrite) {
                $permissions = ($permissions | (int)$memberOverwrite->allow_permissions)
                    & ~(int)$memberOverwrite->deny_permissions;
            }
        }

        return $permissions;
    }

    public static function canAccessChannel(object $channel, object $user): bool
    {
        global $db;
        if ($channel->guild_id !== null) {
            $membership = $db->table('guild_members')
                ->where('guild_id', $channel->guild_id)
                ->where('user_id', $user->id)
                ->first();
            if (!$membership) return false;
            $permissions = self::effectiveChannelPermissions($channel, $user);
            if (!empty($channel->parent_id) && (int)$channel->type === 12) {
                $threadMember = $db->table('thread_members')
                    ->where('channel_id', $channel->id)
                    ->where('user_id', $user->id)
                    ->first();
                $canManageThreads = ($permissions & 17179869184) === 17179869184 || ($permissions & 8) === 8;
                if (!$threadMember && !$canManageThreads) return false;
            }
            return ($permissions & 1024) === 1024 || ($permissions & 8) === 8;
        }

        return (bool)$db->table('channel_recipients')
            ->where('channel_id', $channel->id)
            ->where('user_id', $user->id)
            ->first();
    }

    public static function canSendMessage(object $channel, object $user): bool
    {
        if ($channel->guild_id === null) return self::canAccessChannel($channel, $user);
        if (!self::canAccessChannel($channel, $user)) return false;
        $permissions = self::effectiveChannelPermissions($channel, $user);
        $required = !empty($channel->parent_id) ? 274877906944 : 2048;
        return ($permissions & $required) === $required || ($permissions & 8) === 8;
    }

    public static function requireChannel(string $channelId, object $user): object
    {
        global $db;
        $channel = $db->table('channels')->where('id', $channelId)->first();
        if (!$channel || !self::canAccessChannel($channel, $user)) {
            response::notFound();
        }
        return $channel;
    }
}
