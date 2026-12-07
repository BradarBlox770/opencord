<?php
declare(strict_types=1);

use opencord\Community;
use opencord\DiscordSerializer;
use opencord\MediaStorage;
use opencord\UserProfile;
use opencord\authentication;
use opencord\response;
use opencord\router;

return static function (router $router): void {
    $queueGuildEvent = static function (string $guildId, string $eventName, array $data): void {
        global $db;
        $rows = $db->table('guild_members')->where('guild_id', $guildId)->get();
        $recipients = array_values(array_unique(array_map(static fn ($row): string => (string)$row->user_id, $rows)));
        if (!$recipients) return;
        $db->table('gateway_events')->insert([
            'recipients_json' => json_encode($recipients), 'event_name' => $eventName,
            'event_json' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    };
    $router->get('/api/v9/users/search', static function (): void {
        $user = authentication::requireUser();
        $queryText = trim((string)($_GET['query'] ?? $_GET['q'] ?? ''));
        if ($queryText === '' || mb_strlen($queryText) > 64) {
            response::json([]);
        }

        global $db;
        $needle = addcslashes($queryText, '%_\\');
        $rows = $db->table('users')
            ->where('id', '<>', $user->id)
            ->where('disabled', 0)
            ->where('username', 'LIKE', '%' . $needle . '%')
            ->orderBy('username', 'asc')
            ->limit(25)
            ->get();
        $globalNameRows = $db->table('users')
            ->where('id', '<>', $user->id)
            ->where('disabled', 0)
            ->where('global_name', 'LIKE', '%' . $needle . '%')
            ->orderBy('username', 'asc')
            ->limit(25)
            ->get();
        $uniqueRows = [];
        foreach (array_merge($rows, $globalNameRows) as $row) {
            $uniqueRows[(string)$row->id] = $row;
        }
        $rows = array_slice(array_values($uniqueRows), 0, 25);
        $results = [];
        foreach ($rows as $target) {
            $results[] = [
                'user' => authentication::serializeUser($target),
                'mutual_guilds' => [],
                'mutual_friends' => [],
            ];
        }
        response::json($results);
    });

    $router->get('/api/v9/users/@me/profile', static function (): void {
        $user = authentication::requireUser();
        response::json([
            'user' => authentication::serializeUser($user),
            'user_profile' => UserProfile::payload($user),
            'connected_accounts' => [],
            'mutual_guilds' => [],
            'mutual_friends' => [],
        ]);
    });

    $router->get('/api/v9/users/{user_id}/profile', static function (array $params): void {
        $viewer = authentication::requireUser();
        global $db;
        $target = $db->table('users')->where('id', $params['user_id'])->where('disabled', 0)->first();
        if (!$target) {
            response::notFound();
        }

        $viewerGuildRows = $db->table('guild_members')->where('user_id', $viewer->id)->get();
        $mutualGuilds = [];
        foreach ($viewerGuildRows as $viewerGuild) {
            $shared = $db->table('guild_members')
                ->where('guild_id', $viewerGuild->guild_id)
                ->where('user_id', $target->id)
                ->first();
            if ($shared) {
                $mutualGuilds[] = ['id' => (string)$viewerGuild->guild_id, 'nick' => $shared->nick ?? null];
            }
        }

        response::json([
            'user' => authentication::serializeUser($target),
            'user_profile' => UserProfile::payload($target),
            'connected_accounts' => [],
            'mutual_guilds' => $mutualGuilds,
            'mutual_friends' => [],
        ]);
    });

    $router->get('/api/v9/users/{user_id}', static function (array $params): void {
        authentication::requireUser();
        global $db;
        $target = $db->table('users')->where('id', $params['user_id'])->where('disabled', 0)->first();
        if (!$target) {
            response::notFound();
        }
        response::json(authentication::serializeUser($target));
    });

    $router->patch('/api/v9/users/@me/profile', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        global $db;
        try {
            $updates = UserProfile::apply($user, $body);
        } catch (\InvalidArgumentException $exception) {
            response::json(['message' => $exception->getMessage(), 'code' => 50035], 400);
        }
        if ($updates) {
            $db->table('users')->where('id', $user->id)->update($updates);
        }
        $fresh = $db->table('users')->where('id', $user->id)->first();
        if ($updates) {
            $db->table('gateway_events')->insert([
                'recipients_json' => json_encode([(string)$user->id]),
                'event_name' => 'USER_UPDATE',
                'event_json' => json_encode(authentication::serializeUser($fresh), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            if (array_key_exists('status_text', $updates) || array_key_exists('status_emoji', $updates)) {
                $db->table('gateway_events')->insert([
                    'recipients_json' => json_encode([(string)$user->id]),
                    'event_name' => 'CUSTOM_STATUS_UPDATE',
                    'event_json' => json_encode(['user_id' => (string)$user->id], JSON_UNESCAPED_SLASHES),
                    'created_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }
        response::json([
            'user' => authentication::serializeUser($fresh),
            'user_profile' => UserProfile::payload($fresh),
            'connected_accounts' => [],
            'mutual_guilds' => [],
            'mutual_friends' => [],
        ]);
    });

    $router->get('/api/v9/guilds/{guild_id}/preview', static function (array $params): void {
        authentication::requireUser();
        global $db;
        $guild = $db->table('guilds')->where('id', $params['guild_id'])->first();
        if (!$guild) {
            response::notFound();
        }
        response::json([
            'id' => (string)$guild->id,
            'name' => (string)$guild->name,
            'icon' => $guild->icon,
            'splash' => $guild->splash ?? null,
            'discovery_splash' => null,
            'emojis' => [],
            'stickers' => [],
            'features' => Community::guildFeatures($guild),
            'description' => $guild->description ?? null,
            'approximate_member_count' => (int)$guild->member_count,
            'approximate_presence_count' => 0,
        ]);
    });

    $router->get('/api/v9/guilds/{guild_id}/members', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $limit = max(1, min(1000, (int)($_GET['limit'] ?? 100)));
        $query = $db->table('guild_members')->where('guild_id', $params['guild_id']);
        if (!empty($_GET['after']) && ctype_digit((string)$_GET['after'])) {
            $query->where('user_id', '>', (string)$_GET['after']);
        } elseif (!empty($_GET['before']) && ctype_digit((string)$_GET['before'])) {
            $query->where('user_id', '<', (string)$_GET['before']);
        }
        $memberships = $query->orderBy('user_id', 'asc')->limit($limit)->get();
        $result = [];
        foreach ($memberships as $membership) {
            $member = Community::member($membership, (string)$params['guild_id']);
            if ($member) {
                $result[] = $member;
            }
        }
        response::json($result);
    });

    $router->get('/api/v9/guilds/{guild_id}/members/search', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $queryText = trim((string)($_GET['query'] ?? $_GET['q'] ?? ''));
        if ($queryText === '') {
            response::json([]);
        }
        $needle = addcslashes($queryText, '%_\\');
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
        $matchingUsers = $db->table('users')
            ->where('disabled', 0)
            ->where('username', 'LIKE', '%' . $needle . '%')
            ->limit($limit)
            ->get();
        $matchingGlobalNames = $db->table('users')
            ->where('disabled', 0)
            ->where('global_name', 'LIKE', '%' . $needle . '%')
            ->limit($limit)
            ->get();
        $matchingNicks = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('nick', 'LIKE', '%' . $needle . '%')
            ->limit($limit)
            ->get();
        $userIds = [];
        foreach (array_merge($matchingUsers, $matchingGlobalNames) as $candidate) {
            $userIds[(string)$candidate->id] = true;
        }
        foreach ($matchingNicks as $candidate) {
            $userIds[(string)$candidate->user_id] = true;
        }
        $result = [];
        foreach (array_keys($userIds) as $userId) {
            $membership = $db->table('guild_members')
                ->where('guild_id', $params['guild_id'])
                ->where('user_id', $userId)
                ->first();
            if ($membership) {
                $member = Community::member($membership, (string)$params['guild_id']);
                if ($member) $result[] = $member;
            }
            if (count($result) >= $limit) break;
        }
        response::json($result);
    });

    $router->post('/api/v9/guilds/{guild_id}/members-search', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        $body = response::body();
        $queryText = trim((string)($body['query'] ?? $body['q'] ?? ''));
        $limit = max(1, min(100, (int)($body['limit'] ?? 25)));
        $requestedIds = $body['user_ids'] ?? [];
        if (!is_array($requestedIds)) response::json(['message' => 'user_ids must be an array', 'code' => 50035], 400);
        global $db;
        $userIds = [];
        foreach (array_slice(array_values(array_unique(array_map('strval', $requestedIds))), 0, 100) as $id) {
            if (!preg_match('/^[0-9]{1,20}$/', $id)) response::json(['message' => 'Invalid member id filter', 'code' => 50035], 400);
            $userIds[] = $id;
        }
        $members = [];
        if ($userIds) {
            $rows = $db->table('guild_members')->where('guild_id', $params['guild_id'])->whereIn('user_id', $userIds)->get();
            foreach ($rows as $row) {
                $member = Community::member($row, (string)$params['guild_id']);
                if ($member) $members[] = $member;
            }
        } elseif ($queryText !== '') {
            if (mb_strlen($queryText) > 100) response::json(['message' => 'Search query is too long', 'code' => 50035], 400);
            $needle = '%' . addcslashes($queryText, '%_\\') . '%';
            $users = $db->table('users')->where('disabled', 0)->where('username', 'LIKE', $needle)->limit($limit)->get();
            $globalNames = $db->table('users')->where('disabled', 0)->where('global_name', 'LIKE', $needle)->limit($limit)->get();
            $nicks = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('nick', 'LIKE', $needle)->limit($limit)->get();
            $ids = [];
            foreach (array_merge($users, $globalNames) as $candidate) $ids[(string)$candidate->id] = true;
            foreach ($nicks as $candidate) $ids[(string)$candidate->user_id] = true;
            foreach (array_keys($ids) as $id) {
                $row = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $id)->first();
                if ($row) {
                    $member = Community::member($row, (string)$params['guild_id']);
                    if ($member) $members[] = $member;
                }
                if (count($members) >= $limit) break;
            }
        }
        response::json(array_slice($members, 0, $limit));
    });

    $router->get('/api/v9/guilds/{guild_id}/members/@me', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        response::json(Community::member($membership, (string)$params['guild_id']));
    });

    $router->get('/api/v9/guilds/{guild_id}/members/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $membership = $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $params['user_id'])
            ->first();
        if (!$membership) {
            response::notFound();
        }
        response::json(Community::member($membership, (string)$params['guild_id']));
    });

    $router->patch('/api/v9/guilds/{guild_id}/members/@me', static function (array $params) use ($queueGuildEvent): void {
        $user = authentication::requireUser();
        [$guild, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        $body = response::body();
        if (!array_key_exists('nick', $body)) response::json(['message' => 'No supported member fields were supplied', 'code' => 50035], 400);
        $nick = $body['nick'] === null ? null : trim((string)$body['nick']);
        if ($nick !== null && mb_strlen($nick) > 32) response::json(['message' => 'Nickname is too long', 'code' => 50035], 400);
        global $db;
        $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $user->id)
            ->update(['nick' => $nick === '' ? null : $nick]);
        $fresh = $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $user->id)->first();
        $memberPayload = Community::member($fresh, (string)$guild->id);
        $queueGuildEvent((string)$guild->id, 'GUILD_MEMBER_UPDATE', $memberPayload + ['guild_id' => (string)$guild->id]);
        response::json($memberPayload);
    });

    $router->patch('/api/v9/guilds/{guild_id}/members/@me/nick', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 67108864);
        $body = response::body();
        $nick = array_key_exists('nick', $body) && $body['nick'] !== null ? trim((string)$body['nick']) : null;
        if ($nick !== null && mb_strlen($nick) > 32) {
            response::json(['message' => 'Nickname is too long', 'code' => 50035], 400);
        }
        global $db;
        $db->table('guild_members')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $user->id)
            ->update(['nick' => $nick === '' ? null : $nick]);
        response::json(['nick' => $nick === '' ? null : $nick]);
    });

    $router->patch('/api/v9/guilds/{guild_id}/members/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [$guild, $actorMembership] = Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $body = response::body();
        $targetMembership = $db->table('guild_members')
            ->where('guild_id', $guild->id)
            ->where('user_id', $params['user_id'])
            ->first();
        if (!$targetMembership) {
            response::notFound();
        }
        if (array_key_exists('nick', $body)) {
            Community::requirePermission($actorMembership, 134217728);
            $nick = $body['nick'] === null ? null : trim((string)$body['nick']);
            if ($nick !== null && mb_strlen($nick) > 32) {
                response::json(['message' => 'Nickname is too long', 'code' => 50035], 400);
            }
            $db->table('guild_members')
                ->where('guild_id', $guild->id)
                ->where('user_id', $params['user_id'])
                ->update(['nick' => $nick === '' ? null : $nick]);
        }
        if (array_key_exists('communication_disabled_until', $body)) {
            Community::requirePermission($actorMembership, 1099511627776);
            $until = $body['communication_disabled_until'] === null ? null : strtotime((string)$body['communication_disabled_until']);
            if ($until !== null && ($until === false || $until > time() + 2419200 || $until < time())) {
                response::json(['message' => 'Timeout must be a future time within 28 days', 'code' => 50035], 400);
            }
            $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $params['user_id'])
                ->update(['communication_disabled_until' => $until === null ? null : date('Y-m-d H:i:s', $until)]);
        }
        $fresh = $db->table('guild_members')
            ->where('guild_id', $guild->id)
            ->where('user_id', $params['user_id'])
            ->first();
        $memberPayload = Community::member($fresh, (string)$guild->id);
        $queueGuildEvent((string)$guild->id, 'GUILD_MEMBER_UPDATE', $memberPayload + ['guild_id' => (string)$guild->id]);
        response::json($memberPayload);
    });

    $router->delete('/api/v9/guilds/{guild_id}/members/@me', static function (array $params) use ($queueGuildEvent): void {
        $user = authentication::requireUser();
        [$guild, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        if ((bool)$membership->is_owner || (string)$guild->owner_id === (string)$user->id) {
            response::json(['message' => 'The guild owner cannot leave without transferring ownership', 'code' => 50013], 403);
        }
        global $db;
        $db->table('guild_member_roles')->where('guild_id', $guild->id)->where('user_id', $user->id)->delete();
        $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $user->id)->delete();
        $db->table('guilds')->where('id', $guild->id)->update(['member_count' => max(1, (int)$guild->member_count - 1)]);
        $queueGuildEvent((string)$guild->id, 'GUILD_MEMBER_REMOVE', [
            'guild_id' => (string)$guild->id,
            'user' => authentication::serializeUser($user),
        ]);
        http_response_code(204); exit;
    });

    $router->delete('/api/v9/guilds/{guild_id}/members/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [$guild, $actorMembership] = Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $targetMembership = $db->table('guild_members')
            ->where('guild_id', $guild->id)
            ->where('user_id', $params['user_id'])
            ->first();
        if (!$targetMembership) {
            response::notFound();
        }
        $selfLeave = (string)$params['user_id'] === (string)$user->id;
        if ((bool)$targetMembership->is_owner) {
            response::json(['message' => 'The guild owner cannot be removed from the server', 'code' => 50013], 403);
        }
        if (!$selfLeave) {
            Community::requirePermission($actorMembership, 2);
            Community::requireCanManageMember((string)$guild->id, $actorMembership, $targetMembership);
        }
        $removedUser = $db->table('users')->where('id', $params['user_id'])->first();
        $db->table('guild_member_roles')->where('guild_id', $guild->id)->where('user_id', $params['user_id'])->delete();
        $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $params['user_id'])->delete();
        if ($removedUser) $queueGuildEvent((string)$guild->id, 'GUILD_MEMBER_REMOVE', ['guild_id' => (string)$guild->id, 'user' => authentication::serializeUser($removedUser)]);
        $db->table('guilds')->where('id', $guild->id)->update(['member_count' => max(1, (int)$guild->member_count - 1)]);
        http_response_code(204);
        exit;
    });

    $router->get('/api/v9/guilds/{guild_id}/roles', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        response::json(Community::roles((string)$params['guild_id']));
    });

    $router->get('/api/v9/guilds/{guild_id}/roles/{role_id}/member-ids', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $role = $db->table('guild_roles')->where('guild_id', $params['guild_id'])->where('id', $params['role_id'])->first();
        if (!$role && (string)$params['role_id'] !== (string)$params['guild_id']) response::notFound();
        $limit = max(1, min(100, (int)($_GET['limit'] ?? 100)));
        $query = (string)$params['role_id'] === (string)$params['guild_id']
            ? $db->table('guild_members')->where('guild_id', $params['guild_id'])
            : $db->table('guild_member_roles')->where('guild_id', $params['guild_id'])->where('role_id', $params['role_id']);
        if (!empty($_GET['after']) && preg_match('/^[0-9]{1,20}$/', (string)$_GET['after'])) $query->where('user_id', '>', (string)$_GET['after']);
        $rows = $query->orderBy('user_id', 'asc')->limit($limit + 1)->get();
        $hasMore = count($rows) > $limit;
        if ($hasMore) $rows = array_slice($rows, 0, $limit);
        response::json([
            'member_ids' => array_map(static fn ($row): string => (string)$row->user_id, $rows),
            'has_more' => $hasMore,
        ]);
    });

    $router->patch('/api/v9/guilds/{guild_id}/roles', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 268435456);
        $body = response::body();
        if (!array_is_list($body)) {
            response::json(['message' => 'Expected a list of role positions', 'code' => 50035], 400);
        }
        global $db;
        $topPosition = Community::highestRolePosition((string)$params['guild_id'], $membership);
        foreach ($body as $item) {
            if (!is_array($item) || !isset($item['id']) || !isset($item['position']) || !is_numeric($item['position'])) {
                response::json(['message' => 'Invalid role position entry', 'code' => 50035], 400);
            }
            $role = $db->table('guild_roles')
                ->where('guild_id', $params['guild_id'])
                ->where('id', (string)$item['id'])
                ->first();
            if (!$role) response::notFound();
            if ((string)$role->id === (string)$params['guild_id']) continue;
            Community::requireCanManageRole((string)$params['guild_id'], $membership, $role);
            $position = max(1, (int)$item['position']);
            if ($topPosition !== PHP_INT_MAX) {
                $position = min($position, max(1, $topPosition - 1));
            }
            $db->table('guild_roles')->where('id', $role->id)->update(['position' => $position]);
        }
        $roles = Community::roles((string)$params['guild_id']);
        foreach ($roles as $roleData) $queueGuildEvent((string)$params['guild_id'], 'GUILD_ROLE_UPDATE', ['guild_id' => (string)$params['guild_id'], 'role' => $roleData]);
        response::json($roles);
    });

    $router->post('/api/v9/guilds/{guild_id}/roles', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 268435456);
        $body = response::body();
        $name = trim((string)($body['name'] ?? 'new role'));
        if ($name === '' || mb_strlen($name) > 100) {
            response::json(['message' => 'Invalid role name', 'code' => 50035], 400);
        }
        $permissions = (string)($body['permissions'] ?? '0');
        if (!preg_match('/^[0-9]{1,20}$/', $permissions)) {
            response::json(['message' => 'Invalid role permissions', 'code' => 50035], 400);
        }
        Community::requirePermissionBitfieldWithinAuthority((string)$params['guild_id'], $membership, $permissions);
        $topPosition = Community::highestRolePosition((string)$params['guild_id'], $membership);
        if ($topPosition <= 1 && $topPosition !== PHP_INT_MAX) {
            response::json(['message' => 'Your highest role is too low to create another role', 'code' => 50013], 403);
        }
        $requestedPosition = max(1, (int)($body['position'] ?? 1));
        $rolePosition = $topPosition === PHP_INT_MAX ? $requestedPosition : min($requestedPosition, $topPosition - 1);
        global $db;
        $roleId = (string)random_int(100000000000000000, 899999999999999999);
        $db->table('guild_roles')->insert([
            'id' => $roleId,
            'guild_id' => $params['guild_id'],
            'name' => $name,
            'permissions' => $permissions,
            'color' => max(0, min(16777215, (int)($body['color'] ?? 0))),
            'hoist' => !empty($body['hoist']) ? 1 : 0,
            'position' => $rolePosition,
            'managed' => 0,
            'mentionable' => !empty($body['mentionable']) ? 1 : 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $role = $roleId ? $db->table('guild_roles')->where('id', $roleId)->first() : null;
        if (!$role) {
            response::json(['message' => 'Role creation failed', 'code' => 0], 500);
        }
        $roleData = Community::role($role);
        $queueGuildEvent((string)$params['guild_id'], 'GUILD_ROLE_CREATE', ['guild_id' => (string)$params['guild_id'], 'role' => $roleData]);
        response::json($roleData, 201);
    });

    $router->get('/api/v9/guilds/{guild_id}/roles/{role_id}', static function (array $params): void {
        $user = authentication::requireUser();
        Community::requireMembership((string)$params['guild_id'], $user);
        global $db;
        $role = $db->table('guild_roles')->where('guild_id', $params['guild_id'])->where('id', $params['role_id'])->first();
        if (!$role) response::notFound();
        response::json(Community::role($role));
    });

    $router->patch('/api/v9/guilds/{guild_id}/roles/{role_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 268435456);
        global $db;
        $role = $db->table('guild_roles')->where('id', $params['role_id'])->where('guild_id', $params['guild_id'])->first();
        if (!$role || (string)$role->id === (string)$params['guild_id']) {
            response::notFound();
        }
        Community::requireCanManageRole((string)$params['guild_id'], $membership, $role);
        $body = response::body();
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 100) {
                response::json(['message' => 'Invalid role name', 'code' => 50035], 400);
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('permissions', $body)) {
            $permissions = (string)$body['permissions'];
            if (!preg_match('/^[0-9]{1,20}$/', $permissions)) {
                response::json(['message' => 'Invalid role permissions', 'code' => 50035], 400);
            }
            Community::requirePermissionBitfieldWithinAuthority((string)$params['guild_id'], $membership, $permissions);
            $updates['permissions'] = $permissions;
        }
        if (array_key_exists('color', $body)) $updates['color'] = max(0, min(16777215, (int)$body['color']));
        if (array_key_exists('hoist', $body)) $updates['hoist'] = !empty($body['hoist']) ? 1 : 0;
        if (array_key_exists('mentionable', $body)) $updates['mentionable'] = !empty($body['mentionable']) ? 1 : 0;
        if (array_key_exists('position', $body)) {
            $requestedPosition = max(1, (int)$body['position']);
            $topPosition = Community::highestRolePosition((string)$params['guild_id'], $membership);
            $updates['position'] = $topPosition === PHP_INT_MAX ? $requestedPosition : min($requestedPosition, max(1, $topPosition - 1));
        }
        if ($updates) {
            $db->table('guild_roles')->where('id', $role->id)->update($updates);
        }
        $fresh = $db->table('guild_roles')->where('id', $role->id)->first();
        $roleData = Community::role($fresh);
        $queueGuildEvent((string)$params['guild_id'], 'GUILD_ROLE_UPDATE', ['guild_id' => (string)$params['guild_id'], 'role' => $roleData]);
        response::json($roleData);
    });

    $router->delete('/api/v9/guilds/{guild_id}/roles/{role_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 268435456);
        global $db;
        $role = $db->table('guild_roles')->where('id', $params['role_id'])->where('guild_id', $params['guild_id'])->first();
        if (!$role || (string)$role->id === (string)$params['guild_id']) {
            response::notFound();
        }
        Community::requireCanManageRole((string)$params['guild_id'], $membership, $role);
        $db->table('guild_member_roles')->where('guild_id', $params['guild_id'])->where('role_id', $role->id)->delete();
        $db->table('channel_permission_overwrites')->where('target_type', 0)->where('target_id', $role->id)->delete();
        $db->table('guild_roles')->where('id', $role->id)->delete();
        $queueGuildEvent((string)$params['guild_id'], 'GUILD_ROLE_DELETE', ['guild_id' => (string)$params['guild_id'], 'role_id' => (string)$role->id]);
        http_response_code(204);
        exit;
    });

    $router->put('/api/v9/guilds/{guild_id}/members/{user_id}/roles/{role_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $actorMembership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($actorMembership, 268435456);
        global $db;
        $target = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->first();
        $role = $db->table('guild_roles')->where('guild_id', $params['guild_id'])->where('id', $params['role_id'])->first();
        if (!$target || !$role || (string)$role->id === (string)$params['guild_id']) {
            response::notFound();
        }
        Community::requireCanManageRole((string)$params['guild_id'], $actorMembership, $role);
        Community::requireCanManageMember((string)$params['guild_id'], $actorMembership, $target);
        $existing = $db->table('guild_member_roles')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $params['user_id'])
            ->where('role_id', $params['role_id'])
            ->first();
        if (!$existing) {
            $db->table('guild_member_roles')->insert([
                'guild_id' => $params['guild_id'],
                'user_id' => $params['user_id'],
                'role_id' => $params['role_id'],
            ]);
        }
        $freshMember = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->first();
        $queueGuildEvent((string)$params['guild_id'], 'GUILD_MEMBER_UPDATE', Community::member($freshMember, (string)$params['guild_id']) + ['guild_id' => (string)$params['guild_id']]);
        http_response_code(204);
        exit;
    });

    $router->delete('/api/v9/guilds/{guild_id}/members/{user_id}/roles/{role_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $actorMembership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($actorMembership, 268435456);
        if ((string)$params['role_id'] === (string)$params['guild_id']) {
            response::json(['message' => 'The everyone role cannot be removed', 'code' => 50013], 403);
        }
        global $db;
        $target = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->first();
        $role = $db->table('guild_roles')->where('guild_id', $params['guild_id'])->where('id', $params['role_id'])->first();
        if (!$target || !$role) response::notFound();
        Community::requireCanManageRole((string)$params['guild_id'], $actorMembership, $role);
        Community::requireCanManageMember((string)$params['guild_id'], $actorMembership, $target);
        $db->table('guild_member_roles')
            ->where('guild_id', $params['guild_id'])
            ->where('user_id', $params['user_id'])
            ->where('role_id', $params['role_id'])
            ->delete();
        $freshMember = $db->table('guild_members')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->first();
        $queueGuildEvent((string)$params['guild_id'], 'GUILD_MEMBER_UPDATE', Community::member($freshMember, (string)$params['guild_id']) + ['guild_id' => (string)$params['guild_id']]);
        http_response_code(204);
        exit;
    });

    $router->post('/api/v9/guilds/{guild_id}/invites', static function (array $params): void {
        $user = authentication::requireUser();
        [$guild, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 1);
        $body = response::body();
        global $db;
        $channelId = (string)($body['channel_id'] ?? '');
        $channel = $channelId !== ''
            ? $db->table('channels')->where('id', $channelId)->where('guild_id', $guild->id)->first()
            : $db->table('channels')->where('guild_id', $guild->id)->orderBy('position', 'asc')->first();
        if (!$channel) {
            response::json(['message' => 'Invite channel was not found', 'code' => 50035], 400);
        }
        $invite = Community::createInvite($channel, $user, $body);
        response::json(Community::invite($invite), 201);
    });

    $router->post('/api/v9/channels/{channel_id}/invites', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel((string)$params['channel_id'], $user);
        if ($channel->guild_id === null) {
            response::json(['message' => 'Invites are only supported for server channels', 'code' => 50035], 400);
        }
        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
        if (!$membership) response::notFound();
        Community::requirePermission($membership, 1);
        $invite = Community::createInvite($channel, $user, response::body());
        response::json(Community::invite($invite), 201);
    });

    $router->get('/api/v9/guilds/{guild_id}/invites', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 32);
        global $db;
        $rows = $db->table('guild_invites')->where('guild_id', $params['guild_id'])->orderBy('created_at', 'desc')->get();
        $result = [];
        foreach ($rows as $invite) {
            if ($invite->expires_at && strtotime((string)$invite->expires_at) <= time()) continue;
            if ((int)$invite->max_uses > 0 && (int)$invite->uses >= (int)$invite->max_uses) continue;
            $result[] = Community::invite($invite);
        }
        response::json($result);
    });

    $router->get('/api/v9/invites/{code}', static function (array $params): void {
        global $db;
        $invite = $db->table('guild_invites')->where('code', $params['code'])->first();
        if (!$invite || ($invite->expires_at && strtotime((string)$invite->expires_at) <= time()) || ((int)$invite->max_uses > 0 && (int)$invite->uses >= (int)$invite->max_uses)) {
            response::notFound();
        }
        response::json(Community::invite($invite));
    });

    $router->post('/api/v9/invites/{code}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $invite = $db->table('guild_invites')->where('code', $params['code'])->first();
        if (!$invite || ($invite->expires_at && strtotime((string)$invite->expires_at) <= time()) || ((int)$invite->max_uses > 0 && (int)$invite->uses >= (int)$invite->max_uses)) {
            response::notFound();
        }
        $guild = $db->table('guilds')->where('id', $invite->guild_id)->first();
        if (!$guild) response::notFound();
        $alreadyMember = $db->table('guild_members')->where('guild_id', $invite->guild_id)->where('user_id', $user->id)->first();
        if (!$alreadyMember) {
            $ban = $db->table('guild_bans')->where('guild_id', $invite->guild_id)->where('user_id', $user->id)->first();
            if ($ban) {
                response::json(['message' => 'You are banned from this server', 'code' => 50013], 403);
            }
            $db->table('guild_members')->insert([
                'guild_id' => $invite->guild_id,
                'user_id' => $user->id,
                'is_owner' => 0,
                'permissions' => '0',
                'joined_at' => date('Y-m-d H:i:s'),
            ]);
            $db->table('guild_member_roles')->insert([
                'guild_id' => $invite->guild_id,
                'user_id' => $user->id,
                'role_id' => $invite->guild_id,
            ]);
            $db->table('guilds')->where('id', $invite->guild_id)->update(['member_count' => (int)$guild->member_count + 1]);
            $db->table('guild_invites')->where('code', $invite->code)->update(['uses' => (int)$invite->uses + 1]);
        }
        $guild = $db->table('guilds')->where('id', $invite->guild_id)->first();
        $member = $db->table('guild_members')->where('guild_id', $invite->guild_id)->where('user_id', $user->id)->first();
        response::json([
            'code' => (string)$invite->code,
            'guild' => $guild ? DiscordSerializer::guild($guild, $member) : null,
            'new_member' => !$alreadyMember,
        ]);
    });

    $router->delete('/api/v9/invites/{code}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $invite = $db->table('guild_invites')->where('code', $params['code'])->first();
        if (!$invite) response::notFound();
        $membership = $db->table('guild_members')->where('guild_id', $invite->guild_id)->where('user_id', $user->id)->first();
        if ((string)$invite->inviter_id !== (string)$user->id && (!$membership || !Community::hasPermission($membership, 32))) {
            response::json(['message' => 'Missing Permissions', 'code' => 50013], 403);
        }
        $db->table('guild_invites')->where('code', $params['code'])->delete();
        http_response_code(204);
        exit;
    });

    $router->get('/api/v9/guilds/{guild_id}/bans', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 4);
        global $db;
        $rows = $db->table('guild_bans')->where('guild_id', $params['guild_id'])->get();
        $result = [];
        foreach ($rows as $row) {
            $target = $db->table('users')->where('id', $row->user_id)->first();
            if ($target) $result[] = ['reason' => $row->reason, 'user' => authentication::serializeUser($target)];
        }
        response::json($result);
    });

    $router->get('/api/v9/guilds/{guild_id}/bans/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 4);
        global $db;
        $ban = $db->table('guild_bans')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->first();
        if (!$ban) response::notFound();
        $target = $db->table('users')->where('id', $params['user_id'])->first();
        if (!$target) response::notFound();
        response::json(['reason' => $ban->reason, 'user' => authentication::serializeUser($target)]);
    });

    // The original client uses this search route for the ban management view.
    $router->get('/api/v9/guilds/{guild_id}/bans/search', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 4);
        global $db;

        $limit = max(1, min(100, (int)($_GET['limit'] ?? 10)));
        $userIds = $_GET['user_ids'] ?? [];
        if (is_string($userIds)) {
            $userIds = preg_split('/[;,]/', $userIds, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($userIds)) $userIds = [];
        $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds), static fn (string $id): bool => ctype_digit($id))));

        $queryText = trim((string)($_GET['query'] ?? ''));
        if (!$userIds && $queryText !== '') {
            if (mb_strlen($queryText) > 64) response::json(['message' => 'Search query is too long', 'code' => 50035], 400);
            $needle = '%' . addcslashes($queryText, '%_\\\\') . '%';
            $matchedUsers = $db->table('users')
                ->where('username', 'LIKE', $needle)
                ->get();
            $matchedGlobalNames = $db->table('users')
                ->where('global_name', 'LIKE', $needle)
                ->get();
            foreach (array_merge($matchedUsers, $matchedGlobalNames) as $matched) {
                $userIds[] = (string)$matched->id;
            }
            $userIds = array_values(array_unique($userIds));
        }

        $bansQuery = $db->table('guild_bans')->where('guild_id', $params['guild_id']);
        if ($userIds) $bansQuery->whereIn('user_id', $userIds);
        $rows = $bansQuery->orderBy('created_at', 'desc')->limit($limit)->get();
        $result = [];
        foreach ($rows as $row) {
            $target = $db->table('users')->where('id', $row->user_id)->where('disabled', 0)->first();
            if ($target) $result[] = ['reason' => $row->reason, 'user' => authentication::serializeUser($target)];
        }
        response::json($result);
    });

    $router->put('/api/v9/guilds/{guild_id}/bans/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [$guild, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 4);
        global $db;
        $target = $db->table('users')->where('id', $params['user_id'])->first();
        if (!$target || (string)$target->id === (string)$guild->owner_id) response::notFound();
        $body = response::body();
        $reasonText = isset($body['reason']) ? mb_substr((string)$body['reason'], 0, 512) : null;
        $wasMember = $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $target->id)->first();
        if ($wasMember) Community::requireCanManageMember((string)$guild->id, $membership, $wasMember);
        $existing = $db->table('guild_bans')->where('guild_id', $guild->id)->where('user_id', $target->id)->first();
        if ($existing) {
            $db->table('guild_bans')->where('guild_id', $guild->id)->where('user_id', $target->id)->update(['reason' => $reasonText]);
        } else {
            $db->table('guild_bans')->insert(['guild_id' => $guild->id, 'user_id' => $target->id, 'reason' => $reasonText]);
        }
        $db->table('guild_member_roles')->where('guild_id', $guild->id)->where('user_id', $target->id)->delete();
        $db->table('guild_members')->where('guild_id', $guild->id)->where('user_id', $target->id)->delete();
        if ($wasMember) {
            $db->table('guilds')->where('id', $guild->id)->update(['member_count' => max(1, (int)$guild->member_count - 1)]);
        }
        $queueGuildEvent((string)$guild->id, 'GUILD_BAN_ADD', [
            'guild_id' => (string)$guild->id,
            'user' => authentication::serializeUser($target),
        ]);
        http_response_code(204);
        exit;
    });

    $router->delete('/api/v9/guilds/{guild_id}/bans/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        [, $membership] = Community::requireMembership((string)$params['guild_id'], $user);
        Community::requirePermission($membership, 4);
        global $db;
        $db->table('guild_bans')->where('guild_id', $params['guild_id'])->where('user_id', $params['user_id'])->delete();
        $unbannedUser = $db->table('users')->where('id', $params['user_id'])->first();
        if ($unbannedUser) $queueGuildEvent((string)$params['guild_id'], 'GUILD_BAN_REMOVE', ['guild_id' => (string)$params['guild_id'], 'user' => authentication::serializeUser($unbannedUser)]);
        http_response_code(204);
        exit;
    });

    $router->put('/api/v9/channels/{channel_id}/recipients/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $channel = $db->table('channels')->where('id', $params['channel_id'])->whereNull('guild_id')->first();
        if (!$channel || (int)$channel->type !== 3) response::notFound();
        $self = $db->table('channel_recipients')->where('channel_id', $channel->id)->where('user_id', $user->id)->first();
        if (!$self) response::notFound();
        $target = $db->table('users')->where('id', $params['user_id'])->where('disabled', 0)->first();
        if (!$target || (string)$target->id === (string)$user->id) response::notFound();
        $current = $db->table('channel_recipients')->where('channel_id', $channel->id)->where('user_id', $target->id)->first();
        if (!$current) {
            $countRows = $db->table('channel_recipients')->where('channel_id', $channel->id)->get();
            if (count($countRows) >= 10) response::json(['message' => 'Group DMs are limited to 10 participants', 'code' => 50035], 400);
            $db->table('channel_recipients')->insert(['channel_id' => $channel->id, 'user_id' => $target->id, 'hidden' => 0]);
        } else {
            $db->table('channel_recipients')->where('channel_id', $channel->id)->where('user_id', $target->id)->update(['hidden' => 0]);
        }
        $fresh = $db->table('channels')->where('id', $channel->id)->first();
        response::json(DiscordSerializer::channel($fresh, true, (string)$user->id));
    });

    $router->delete('/api/v9/channels/{channel_id}/recipients/{user_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $channel = $db->table('channels')->where('id', $params['channel_id'])->whereNull('guild_id')->first();
        if (!$channel || (int)$channel->type !== 3) response::notFound();
        $self = $db->table('channel_recipients')->where('channel_id', $channel->id)->where('user_id', $user->id)->first();
        if (!$self) response::notFound();
        if ((string)$params['user_id'] !== (string)$user->id && (string)($channel->owner_id ?? '') !== (string)$user->id) {
            response::json(['message' => 'Only the group owner can remove another participant', 'code' => 50013], 403);
        }
        $db->table('channel_recipients')->where('channel_id', $channel->id)->where('user_id', $params['user_id'])->delete();
        http_response_code(204);
        exit;
    });

    $router->put('/api/v9/channels/{channel_id}/permissions/{overwrite_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel((string)$params['channel_id'], $user);
        if ($channel->guild_id === null) response::notFound();
        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
        if (!$membership) response::notFound();
        Community::requirePermission($membership, 16);
        $body = response::body();
        $type = (int)($body['type'] ?? 0);
        if (!in_array($type, [0, 1], true) || !preg_match('/^[0-9]{1,20}$/', (string)$params['overwrite_id'])) {
            response::json(['message' => 'Invalid permission overwrite', 'code' => 50035], 400);
        }
        $targetId = (string)$params['overwrite_id'];
        if ($type === 0) {
            $target = $db->table('guild_roles')->where('guild_id', $channel->guild_id)->where('id', $targetId)->first();
        } else {
            $target = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $targetId)->first();
        }
        if (!$target) response::notFound();
        $allow = (string)($body['allow'] ?? '0');
        $deny = (string)($body['deny'] ?? '0');
        \opencord\Community::requirePermissionBitfieldWithinAuthority((string)$channel->guild_id, $membership, $allow);
        if (!preg_match('/^[0-9]{1,20}$/', $allow) || !preg_match('/^[0-9]{1,20}$/', $deny)) {
            response::json(['message' => 'Invalid permission bitfield', 'code' => 50035], 400);
        }
        $existing = $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->where('target_id', $targetId)->where('target_type', $type)->first();
        $values = ['allow_permissions' => $allow, 'deny_permissions' => $deny];
        if ($existing) {
            $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->where('target_id', $targetId)->where('target_type', $type)->update($values);
        } else {
            $db->table('channel_permission_overwrites')->insert(['channel_id' => $channel->id, 'target_id' => $targetId, 'target_type' => $type, ...$values]);
        }
        http_response_code(204);
        exit;
    });

    $router->delete('/api/v9/channels/{channel_id}/permissions/{overwrite_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $channel = DiscordSerializer::requireChannel((string)$params['channel_id'], $user);
        if ($channel->guild_id === null) response::notFound();
        global $db;
        $membership = $db->table('guild_members')->where('guild_id', $channel->guild_id)->where('user_id', $user->id)->first();
        if (!$membership) response::notFound();
        Community::requirePermission($membership, 16);
        $db->table('channel_permission_overwrites')->where('channel_id', $channel->id)->where('target_id', $params['overwrite_id'])->delete();
        http_response_code(204);
        exit;
    });
};
