<?php
declare(strict_types=1);

namespace opencord;

final class Community
{
    public static function requireMembership(string $guildId, object $user): array
    {
        global $db;
        $guild = $db->table('guilds')->where('id', $guildId)->first();
        $membership = $db->table('guild_members')
            ->where('guild_id', $guildId)
            ->where('user_id', $user->id)
            ->first();
        if (!$guild || !$membership) {
            response::notFound();
        }
        return [$guild, $membership];
    }

    public static function hasPermission(object $membership, int $permission): bool
    {
        if ((bool)$membership->is_owner) {
            return true;
        }
        $guildId = isset($membership->guild_id) ? (string)$membership->guild_id : '';
        $permissions = $guildId !== '' ? self::memberPermissions($guildId, $membership) : (int)$membership->permissions;
        return ($permissions & $permission) === $permission || ($permissions & 8) === 8;
    }

    public static function memberPermissions(string $guildId, object $membership): int
    {
        global $db;
        $permissions = (int)$membership->permissions;
        $rows = $db->table('guild_member_roles')
            ->where('guild_id', $guildId)
            ->where('user_id', $membership->user_id)
            ->get();
        $roleIds = [(string)$guildId];
        foreach ($rows as $row) {
            $roleIds[] = (string)$row->role_id;
        }
        foreach (array_unique($roleIds) as $roleId) {
            $role = $db->table('guild_roles')->where('guild_id', $guildId)->where('id', $roleId)->first();
            if ($role) {
                $permissions |= (int)$role->permissions;
            }
        }
        return $permissions;
    }

    public static function requirePermission(object $membership, int $permission): void
    {
        if (!self::hasPermission($membership, $permission)) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
    }

    public static function highestRolePosition(string $guildId, object $membership): int
    {
        if ((bool)$membership->is_owner || self::hasPermission($membership, 8)) {
            return PHP_INT_MAX;
        }

        global $db;
        $rows = $db->table('guild_member_roles')
            ->where('guild_id', $guildId)
            ->where('user_id', $membership->user_id)
            ->get();
        $roleIds = [(string)$guildId];
        foreach ($rows as $row) {
            $roleIds[] = (string)$row->role_id;
        }

        $highest = 0;
        foreach (array_unique($roleIds) as $roleId) {
            $role = $db->table('guild_roles')
                ->where('guild_id', $guildId)
                ->where('id', $roleId)
                ->first();
            if ($role) $highest = max($highest, (int)$role->position);
        }
        return $highest;
    }

    public static function requireCanManageRole(string $guildId, object $membership, object $role): void
    {
        if ((bool)$membership->is_owner || self::hasPermission($membership, 8)) return;
        if ((string)$role->id === $guildId || (int)$role->position >= self::highestRolePosition($guildId, $membership)) {
            response::json(['message' => 'You cannot manage a role at or above your highest role', 'code' => 50013], 403);
        }
    }

    public static function requirePermissionBitfieldWithinAuthority(string $guildId, object $membership, string $permissions): void
    {
        if ((bool)$membership->is_owner || self::hasPermission($membership, 8)) return;
        $requested = (int)$permissions;
        $allowed = self::memberPermissions($guildId, $membership);
        if (($requested & ~$allowed) !== 0) {
            response::json(['message' => 'You cannot grant permissions you do not have', 'code' => 50013], 403);
        }
    }

    public static function requireCanManageMember(string $guildId, object $actor, object $target): void
    {
        if ((bool)$actor->is_owner || self::hasPermission($actor, 8)) return;
        if ((bool)$target->is_owner || (string)$actor->user_id === (string)$target->user_id) {
            response::json(['message' => 'You cannot moderate this member', 'code' => 50013], 403);
        }

        global $db;
        $targetPosition = self::highestRolePosition($guildId, $target);
        if ($targetPosition >= self::highestRolePosition($guildId, $actor)) {
            response::json(['message' => 'This member has an equal or higher role', 'code' => 50013], 403);
        }
    }

    public static function role(object $role): array
    {
        return [
            'id' => (string)$role->id,
            'name' => (string)$role->name,
            'color' => (int)$role->color,
            'hoist' => (bool)$role->hoist,
            'icon' => null,
            'unicode_emoji' => null,
            'position' => (int)$role->position,
            'permissions' => (string)$role->permissions,
            'managed' => (bool)$role->managed,
            'mentionable' => (bool)$role->mentionable,
            'flags' => 0,
            'tags' => null,
        ];
    }

    public static function roles(string $guildId): array
    {
        global $db;
        $rows = $db->table('guild_roles')->where('guild_id', $guildId)->orderBy('position', 'desc')->get();
        $roles = [];
        foreach ($rows as $role) {
            $roles[] = self::role($role);
        }
        if (!$roles) {
            $guild = $db->table('guilds')->where('id', $guildId)->first();
            if ($guild) {
                $roles[] = [
                    'id' => (string)$guildId,
                    'name' => '@everyone',
                    'color' => 0,
                    'hoist' => false,
                    'icon' => null,
                    'unicode_emoji' => null,
                    'position' => 0,
                    'permissions' => '3072',
                    'managed' => false,
                    'mentionable' => false,
                    'flags' => 0,
                    'tags' => null,
                ];
            }
        }
        return $roles;
    }

    public static function member(object $membership, string $guildId): array
    {
        global $db;
        $user = $db->table('users')->where('id', $membership->user_id)->first();
        if (!$user) {
            return [];
        }
        $rows = $db->table('guild_member_roles')
            ->where('guild_id', $guildId)
            ->where('user_id', $membership->user_id)
            ->get();
        $roles = [(string)$guildId];
        foreach ($rows as $row) {
            $roleId = (string)$row->role_id;
            if (!in_array($roleId, $roles, true)) {
                $roles[] = $roleId;
            }
        }

        return [
            'user' => authentication::serializeUser($user),
            'nick' => $membership->nick ?? null,
            'roles' => $roles,
            'joined_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$membership->joined_at)),
            'deaf' => false,
            'mute' => false,
            'pending' => false,
            'flags' => 0,
            'communication_disabled_until' => !empty($membership->communication_disabled_until) ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$membership->communication_disabled_until)) : null,
        ];
    }

    public static function invite(object $invite, bool $includeGuild = true): array
    {
        global $db;
        $channel = $db->table('channels')->where('id', $invite->channel_id)->first();
        $guild = $db->table('guilds')->where('id', $invite->guild_id)->first();
        $inviter = $db->table('users')->where('id', $invite->inviter_id)->first();
        $result = [
            'type' => 0,
            'code' => (string)$invite->code,
            'inviter' => $inviter ? authentication::serializeUser($inviter) : null,
            'channel' => $channel ? [
                'id' => (string)$channel->id,
                'name' => (string)$channel->name,
                'type' => (int)$channel->type,
            ] : null,
            'max_uses' => (int)$invite->max_uses,
            'uses' => (int)$invite->uses,
            'max_age' => (int)$invite->max_age,
            'temporary' => (bool)$invite->temporary,
            'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$invite->created_at)),
            'expires_at' => $invite->expires_at ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$invite->expires_at)) : null,
            'approximate_member_count' => $guild ? (int)$guild->member_count : 0,
            'approximate_presence_count' => 0,
        ];
        if ($includeGuild && $guild) {
            $result['guild'] = [
                'id' => (string)$guild->id,
                'name' => (string)$guild->name,
                'icon' => $guild->icon,
                'description' => $guild->description ?? null,
                'features' => self::guildFeatures($guild),
                'verification_level' => (int)($guild->verification_level ?? 0),
            ];
        }
        return $result;
    }

    public static function guildFeatures(object $guild): array
    {
        $features = json_decode((string)($guild->features_json ?? '[]'), true);
        return is_array($features) ? array_values(array_filter($features, 'is_string')) : [];
    }

    public static function createInvite(object $channel, object $user, array $body): object
    {
        global $db;
        $maxAge = max(0, min(604800, (int)($body['max_age'] ?? 86400)));
        $maxUses = max(0, min(100, (int)($body['max_uses'] ?? 0)));
        $expiresAt = $maxAge > 0 ? date('Y-m-d H:i:s', time() + $maxAge) : null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = substr(strtolower(bin2hex(random_bytes(6))), 0, 10);
            if ($db->table('guild_invites')->where('code', $code)->first()) {
                continue;
            }
            $db->table('guild_invites')->insert([
                'code' => $code,
                'guild_id' => $channel->guild_id,
                'channel_id' => $channel->id,
                'inviter_id' => $user->id,
                'max_age' => $maxAge,
                'max_uses' => $maxUses,
                'uses' => 0,
                'temporary' => !empty($body['temporary']) ? 1 : 0,
                'created_at' => date('Y-m-d H:i:s'),
                'expires_at' => $expiresAt,
            ]);
            $invite = $db->table('guild_invites')->where('code', $code)->first();
            if ($invite) {
                return $invite;
            }
        }
        response::json(['message' => 'Could not generate an invite code', 'code' => 0], 500);
    }
}
