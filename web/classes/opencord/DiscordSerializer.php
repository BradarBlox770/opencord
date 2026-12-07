<?php
declare(strict_types=1);

namespace opencord;

final class DiscordSerializer
{
    public static function guild(object $guild, object $membership): array
    {
        return [
            'id' => (string)$guild->id,
            'name' => (string)$guild->name,
            'icon' => $guild->icon,
            'owner_id' => (string)$guild->owner_id,
            'owner' => (bool)$membership->is_owner,
            'permissions' => (string)$membership->permissions,
            'features' => [],
            'approximate_member_count' => (int)$guild->member_count,
            'approximate_presence_count' => 0,
            'splash' => null,
            'banner' => null,
            'description' => null,
            'vanity_url_code' => null,
            'verification_level' => 0,
            'default_message_notifications' => 0,
            'explicit_content_filter' => 0,
            'roles' => [],
            'emojis' => [],
            'stickers' => [],
            'mfa_level' => 0,
            'premium_tier' => 0,
            'premium_subscription_count' => 0,
            'nsfw_level' => 0,
            'system_channel_id' => null,
            'rules_channel_id' => null,
            'public_updates_channel_id' => null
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
            'permission_overwrites' => [],
            'flags' => 0
        ];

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

    public static function message(object $message): ?array
    {
        global $db;
        $author = $db->table('users')->where('id', $message->author_id)->first();
        if (!$author) {
            return null;
        }

        return [
            'id' => (string)$message->id,
            'channel_id' => (string)$message->channel_id,
            'guild_id' => $message->guild_id === null ? null : (string)$message->guild_id,
            'author' => authentication::serializeUser($author),
            'content' => (string)$message->content,
            'timestamp' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$message->created_at)),
            'edited_timestamp' => $message->edited_at ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$message->edited_at)) : null,
            'tts' => false,
            'mention_everyone' => false,
            'mentions' => [],
            'mention_roles' => [],
            'attachments' => [],
            'embeds' => [],
            'reactions' => [],
            'pinned' => (bool)$message->pinned,
            'type' => 0,
            'flags' => 0,
            'components' => []
        ];
    }

    public static function canAccessChannel(object $channel, object $user): bool
    {
        global $db;

        if ($channel->guild_id !== null) {
            return (bool)$db->table('guild_members')
                ->where('guild_id', $channel->guild_id)
                ->where('user_id', $user->id)
                ->first();
        }

        return (bool)$db->table('channel_recipients')
            ->where('channel_id', $channel->id)
            ->where('user_id', $user->id)
            ->first();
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
