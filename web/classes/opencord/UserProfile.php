<?php
declare(strict_types=1);

namespace opencord;

use InvalidArgumentException;

final class UserProfile
{
    private const JSON_COLUMNS = [
        'theme_colors' => 'theme_colors_json',
        'profile_effect' => 'profile_effect_json',
        'profile_frame' => 'profile_frame_json',
        'avatar_decoration_data' => 'avatar_decoration_json',
        'display_name_styles' => 'display_name_styles_json',
        'custom_typing_indicator_style' => 'custom_typing_indicator_style_json',
    ];

    private static function decoded(object $user, string $column): ?array
    {
        $raw = $user->{$column} ?? null;
        if (!is_string($raw) || $raw === '') return null;
        $value = json_decode($raw, true);
        return is_array($value) ? $value : null;
    }

    public static function premiumType(object $user): int
    {
        if (empty($user->is_nitro)) return 0;
        return match ((string)($user->nitro ?? 'Basic')) {
            'Classic' => 1,
            'Full' => 2,
            'Basic' => 3,
            default => 3,
        };
    }

    public static function payload(object $user): array
    {
        global $db;
        $primaryGuild = null;
        if (!empty($user->primary_guild_id)) {
            $guild = $db->table('guilds')->where('id', $user->primary_guild_id)->first();
            if ($guild) {
                $primaryGuild = [
                    'identity_guild_id' => (string)$guild->id,
                    'identity_enabled' => true,
                    'tag' => null,
                    'badge' => null,
                ];
            }
        }
        $result = [
            'bio' => $user->bio ?? null,
            'pronouns' => $user->pronouns ?? null,
            'accent_color' => isset($user->accent_color) ? (int)$user->accent_color : null,
            'banner' => $user->banner ?? null,
            'premium_type' => self::premiumType($user),
            'flags' => 0,
            'theme_colors' => self::decoded($user, 'theme_colors_json'),
            'profile_effect' => self::decoded($user, 'profile_effect_json'),
            'profile_frame' => self::decoded($user, 'profile_frame_json'),
            'avatar_decoration_data' => self::decoded($user, 'avatar_decoration_json'),
            'display_name_styles' => self::decoded($user, 'display_name_styles_json'),
            'custom_typing_indicator_style' => self::decoded($user, 'custom_typing_indicator_style_json'),
            'primary_guild' => $primaryGuild,
        ];
        return $result;
    }

    public static function apply(object $user, array $body): array
    {
        global $db;
        $updates = [];
        foreach (['bio' => 190, 'pronouns' => 40] as $field => $limit) {
            if (!array_key_exists($field, $body)) continue;
            $value = $body[$field] === null ? null : trim((string)$body[$field]);
            if ($value !== null && mb_strlen($value) > $limit) throw new InvalidArgumentException("{$field} is too long.");
            $updates[$field] = $value === '' ? null : $value;
        }
        if (array_key_exists('accent_color', $body) || array_key_exists('accentColor', $body)) {
            $color = $body['accent_color'] ?? $body['accentColor'];
            if ($color !== null && (!is_numeric($color) || (int)$color < 0 || (int)$color > 16777215)) throw new InvalidArgumentException('accent_color must be a 24-bit color.');
            $updates['accent_color'] = $color === null ? null : (int)$color;
        }
        foreach (['avatar' => 'avatar', 'banner' => 'banner'] as $field => $kind) {
            if (!array_key_exists($field, $body)) continue;
            $value = $body[$field];
            if (is_array($value)) $value = $value['imageUri'] ?? $value['image_uri'] ?? null;
            if ($value === null || $value === '') { $updates[$field] = null; continue; }
            $value = (string)$value;
            if (!str_starts_with($value, 'data:image/')) {
                // Existing hashes may be sent back unchanged by the client.
                if (preg_match('/^[a-f0-9]{32}$/i', $value) && $value === (string)($user->{$field} ?? '')) continue;
                throw new InvalidArgumentException("{$field} must be an image data URI.");
            }
            $updates[$field] = MediaStorage::storeDataUri($value, $kind, (string)$user->id);
        }
        $aliases = [
            'theme_colors' => ['theme_colors', 'themeColors'],
            'profile_effect' => ['profile_effect', 'profileEffect'],
            'profile_frame' => ['profile_frame', 'profileFrame'],
            'avatar_decoration_data' => ['avatar_decoration_data', 'avatarDecoration', 'avatar_decoration'],
            'display_name_styles' => ['display_name_styles', 'displayNameStyles'],
            'custom_typing_indicator_style' => ['custom_typing_indicator_style', 'customTypingIndicatorStyle'],
        ];
        foreach ($aliases as $field => $keys) {
            $found = false; $value = null;
            foreach ($keys as $key) if (array_key_exists($key, $body)) { $found = true; $value = $body[$key]; break; }
            if (!$found) continue;
            if ($value !== null && !is_array($value)) throw new InvalidArgumentException("{$field} must be an object, array, or null.");
            if ($value !== null && strlen((string)json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > 16384) throw new InvalidArgumentException("{$field} is too large.");
            if ($field === 'theme_colors' && $value !== null) {
                if (array_is_list($value)) {
                    if (count($value) > 2) throw new InvalidArgumentException('theme_colors accepts at most two colors.');
                    foreach ($value as $color) if (!is_int($color) || $color < 0 || $color > 16777215) throw new InvalidArgumentException('Invalid theme color.');
                } else throw new InvalidArgumentException('theme_colors must be a two-color array.');
            }
            $updates[self::JSON_COLUMNS[$field]] = $value === null ? null : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('primary_guild_id', $body) || array_key_exists('primaryGuildId', $body)) {
            $guildId = $body['primary_guild_id'] ?? $body['primaryGuildId'];
            if ($guildId !== null && $guildId !== '') {
                if (!ctype_digit((string)$guildId) || !$db->table('guild_members')->where('guild_id', (string)$guildId)->where('user_id', $user->id)->first()) throw new InvalidArgumentException('primary_guild_id must be a server you belong to.');
                $updates['primary_guild_id'] = (string)$guildId;
            } else $updates['primary_guild_id'] = null;
        }
        if (array_key_exists('status_text', $body) || array_key_exists('status_emoji', $body)) {
            if (array_key_exists('status_text', $body)) {
                $text = $body['status_text'] === null ? null : trim((string)$body['status_text']);
                if ($text !== null && mb_strlen($text) > 128) throw new InvalidArgumentException('Custom status text is too long.');
                $updates['status_text'] = $text === '' ? null : $text;
            }
            if (array_key_exists('status_emoji', $body)) {
                $emoji = $body['status_emoji'] === null ? null : trim((string)$body['status_emoji']);
                if ($emoji !== null && mb_strlen($emoji) > 64) throw new InvalidArgumentException('Custom status emoji is too long.');
                $updates['status_emoji'] = $emoji === '' ? null : $emoji;
            }
        }
        return $updates;
    }
}
