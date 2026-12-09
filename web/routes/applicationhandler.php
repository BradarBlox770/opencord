<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\Community;
use opencord\response;
use opencord\router;

return static function (router $router): void {
    $ownerApplication = static function (string $id, object $user): object {
        global $db;
        $app = $db->table('applications')->where('id', $id)->where('owner_id', $user->id)->first();
        if (!$app) response::notFound();
        return $app;
    };
    $serialize = static function (object $app): array {
        return [
            'id' => (string)$app->id,
            'name' => (string)$app->name,
            'description' => (string)$app->description,
            'icon' => $app->icon,
            'owner' => ['id' => (string)$app->owner_id],
            'bot' => $app->bot_user_id === null ? null : ['id' => (string)$app->bot_user_id],
            'flags' => (int)$app->flags,
            'created_at' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$app->created_at)),
        ];
    };

    $router->get('/api/v9/applications', static function () use ($serialize): void {
        $user = authentication::requireUser();
        global $db;
        $rows = $db->table('applications')->where('owner_id', $user->id)->orderBy('id', 'desc')->get();
        response::json(array_map($serialize, $rows));
    });

    $router->post('/api/v9/applications', static function () use ($serialize): void {
        $user = authentication::requireUser();
        $body = response::body();
        $name = trim((string)($body['name'] ?? ''));
        $description = trim((string)($body['description'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100 || mb_strlen($description) > 400) {
            response::json(['message' => 'Application name must be 1-100 characters and description at most 400 characters.', 'code' => 50035], 400);
        }
        global $db;
        $id = $db->table('applications')->insert([
            'owner_id' => $user->id,
            'name' => $name,
            'description' => $description,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $app = $db->table('applications')->where('id', $id)->first();
        response::json($serialize($app), 201);
    });

    $router->get('/api/v9/applications/{application_id}', static function (array $p) use ($ownerApplication, $serialize): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        response::json($serialize($app));
    });

    $router->patch('/api/v9/applications/{application_id}', static function (array $p) use ($ownerApplication, $serialize): void {
        $user = authentication::requireUser();
        $app = $ownerApplication($p['application_id'], $user);
        $body = response::body();
        $updates = [];
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '' || mb_strlen($name) > 100) response::json(['message' => 'Invalid application name.', 'code' => 50035], 400);
            $updates['name'] = $name;
        }
        if (array_key_exists('description', $body)) {
            $description = trim((string)$body['description']);
            if (mb_strlen($description) > 400) response::json(['message' => 'Application description is too long.', 'code' => 50035], 400);
            $updates['description'] = $description;
        }
        if (array_key_exists('icon', $body)) {
            $icon = $body['icon'] === null ? null : trim((string)$body['icon']);
            if ($icon !== null && ($icon === '' || mb_strlen($icon) > 128)) response::json(['message' => 'Invalid application icon hash.', 'code' => 50035], 400);
            $updates['icon'] = $icon;
        }
        if ($updates) {
            $updates['updated_at'] = date('Y-m-d H:i:s');
            global $db;
            $db->table('applications')->where('id', $app->id)->update($updates);
        }
        global $db;
        response::json($serialize($db->table('applications')->where('id', $app->id)->first()));
    });

    $router->delete('/api/v9/applications/{application_id}', static function (array $p) use ($ownerApplication): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        global $db;
        if ($app->bot_user_id !== null) {
            $db->table('auth_tokens')->where('user_id', $app->bot_user_id)->delete();
            $db->table('users')->where('id', $app->bot_user_id)->update(['disabled' => 1]);
        }
        $db->table('guild_application_commands')->where('application_id', $app->id)->delete();
        $db->table('applications')->where('id', $app->id)->delete();
        http_response_code(204);
        exit;
    });

    $router->post('/api/v9/applications/{application_id}/bot', static function (array $p) use ($ownerApplication): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        if ($app->bot_user_id !== null) response::json(['message' => 'This application already has a bot user.', 'code' => 50035], 409);
        global $db;
        $base = preg_replace('/[^a-zA-Z0-9_]/', '', str_replace(' ', '_', (string)$app->name));
        $base = substr($base ?: 'OpenCordBot', 0, 24);
        $suffix = bin2hex(random_bytes(3));
        $username = $base . '_' . $suffix;
        $email = 'bot-' . bin2hex(random_bytes(16)) . '@bots.opencord.invalid';
        $db->table('users')->insert([
            'username' => $username,
            'global_name' => mb_substr((string)$app->name, 0, 32),
            'email' => $email,
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'verified' => 1,
            'bot' => 1,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $bot = $db->table('users')->where('email', $email)->first();
        $db->table('applications')->where('id', $app->id)->update(['bot_user_id' => $bot->id, 'updated_at' => date('Y-m-d H:i:s')]);
        $token = 'ocb_' . rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $db->table('auth_tokens')->insert([
            'user_id' => $bot->id,
            'token_hash' => hash('sha256', $token),
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => null,
        ]);
        response::json([
            'id' => (string)$bot->id,
            'username' => (string)$bot->username,
            'bot' => true,
            'token' => $token,
            'application_id' => (string)$app->id,
        ], 201);
    });

    $router->get('/api/v9/applications/{application_id}/bot', static function (array $p) use ($ownerApplication): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        if ($app->bot_user_id === null) response::notFound();
        global $db;
        $bot = $db->table('users')->where('id', $app->bot_user_id)->where('bot', 1)->first();
        if (!$bot) response::notFound();
        response::json(['id' => (string)$bot->id, 'username' => (string)$bot->username, 'bot' => true, 'application_id' => (string)$app->id]);
    });

    $router->post('/api/v9/applications/{application_id}/bot/token', static function (array $p) use ($ownerApplication): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        if ($app->bot_user_id === null) response::notFound();
        global $db;
        $bot = $db->table('users')->where('id', $app->bot_user_id)->where('bot', 1)->first();
        if (!$bot) response::notFound();
        $token = 'ocb_' . rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $db->table('auth_tokens')->where('user_id', $bot->id)->delete();
        $db->table('auth_tokens')->insert([
            'user_id' => $bot->id,
            'token_hash' => hash('sha256', $token),
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => null,
        ]);
        response::json(['token' => $token, 'id' => (string)$bot->id]);
    });

    $router->delete('/api/v9/applications/{application_id}/bot', static function (array $p) use ($ownerApplication): void {
        $app = $ownerApplication($p['application_id'], authentication::requireUser());
        if ($app->bot_user_id === null) response::notFound();
        global $db;
        $db->table('auth_tokens')->where('user_id', $app->bot_user_id)->delete();
        $db->table('guild_members')->where('user_id', $app->bot_user_id)->delete();
        $db->table('users')->where('id', $app->bot_user_id)->update(['disabled' => 1]);
        $db->table('applications')->where('id', $app->id)->update(['bot_user_id' => null, 'updated_at' => date('Y-m-d H:i:s')]);
        http_response_code(204);
        exit;
    });

    // Install/remove an application's bot from a guild. The invoking account
    // must manage that guild and own the application.
    $router->post('/api/v9/applications/{application_id}/guilds/{guild_id}/install', static function (array $p) use ($ownerApplication): void {
        $user = authentication::requireUser();
        $app = $ownerApplication($p['application_id'], $user);
        if ($app->bot_user_id === null) response::json(['message' => 'Create a bot user before installing it.', 'code' => 50035], 400);
        global $db;
        $bot = $db->table('users')->where('id', $app->bot_user_id)->where('bot', 1)->where('disabled', 0)->first();
        if (!$bot) response::notFound();
        [, $membership] = Community::requireMembership($p['guild_id'], $user);
        Community::requirePermission($membership, 32);
        $body = response::body();
        $grantedPermissions = filter_var($body['permissions'] ?? '3072', FILTER_VALIDATE_INT);
        if ($grantedPermissions === false || $grantedPermissions < 0) response::json(['message' => 'Invalid bot permissions.', 'code' => 50035], 400);
        $availablePermissions = (int)($membership->permissions ?? 0);
        if (empty($membership->is_owner) && (($grantedPermissions & ~$availablePermissions) !== 0)) {
            response::json(['message' => 'You cannot grant permissions your account does not have.', 'code' => 50013], 403);
        }
        $existing = $db->table('guild_members')->where('guild_id', $p['guild_id'])->where('user_id', $bot->id)->first();
        if (!$existing) {
            $db->table('guild_members')->insert([
                'guild_id' => $p['guild_id'],
                'user_id' => $bot->id,
                'is_owner' => 0,
                'permissions' => (string)$grantedPermissions,
                'joined_at' => date('Y-m-d H:i:s'),
            ]);
            $guild = $db->table('guilds')->where('id', $p['guild_id'])->first(); if ($guild) $db->table('guilds')->where('id', $p['guild_id'])->update(['member_count' => (int)$guild->member_count + 1]);
        }
        response::json(['application_id' => (string)$app->id, 'bot' => ['id' => (string)$bot->id, 'username' => (string)$bot->username], 'guild_id' => (string)$p['guild_id'], 'installed' => true, 'permissions' => (string)$grantedPermissions], $existing ? 200 : 201);
    });

    $router->delete('/api/v9/applications/{application_id}/guilds/{guild_id}/install', static function (array $p) use ($ownerApplication): void {
        $user = authentication::requireUser();
        $app = $ownerApplication($p['application_id'], $user);
        if ($app->bot_user_id === null) response::notFound();
        [, $membership] = Community::requireMembership($p['guild_id'], $user);
        Community::requirePermission($membership, 32);
        global $db;
        $removed = $db->table('guild_members')->where('guild_id', $p['guild_id'])->where('user_id', $app->bot_user_id)->delete();
        if ($removed) { $guild = $db->table('guilds')->where('id', $p['guild_id'])->first(); if ($guild && (int)$guild->member_count > 1) $db->table('guilds')->where('id', $p['guild_id'])->update(['member_count' => (int)$guild->member_count - 1]); }
        http_response_code(204);
        exit;
    });
};
