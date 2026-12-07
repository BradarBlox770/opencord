<?php
declare(strict_types=1);

use opencord\authentication;
use opencord\response;
use opencord\router;

return static function (router $router): void {
    $router->get('/api/v9/users/@me/settings', static function (): void {
        $user = authentication::requireUser();
        global $db;

        $defaults = [
            'locale' => 'en-US',
            'theme' => 'dark',
            'status' => 'online',
            'show_current_game' => true,
            'default_guilds_restricted' => false,
            'restricted_guilds' => [],
            'guild_positions' => [],
            'inline_attachment_media' => true,
            'inline_embed_media' => true,
            'gif_auto_play' => true,
            'render_embeds' => true,
            'render_reactions' => true,
            'animate_emoji' => true,
            'convert_emoticons' => false,
            'enable_tts_command' => true,
            'message_display_compact' => false,
            'explicit_content_filter' => 0,
            'disable_games_tab' => false,
            'developer_mode' => false,
            'detect_platform_accounts' => true,
            'afk_timeout' => 600
        ];

        $stored = $db->table('user_settings')->where('user_id', $user->id)->first();
        $settings = $stored ? json_decode((string)$stored->settings_json, true) : [];
        if (!is_array($settings)) {
            $settings = [];
        }
        response::json(array_replace($defaults, $settings));
    });

    $router->patch('/api/v9/users/@me/settings', static function (): void {
        $user = authentication::requireUser();
        $updates = response::body();
        if (!$updates || count($updates) > 100) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }
        foreach ($updates as $key => $value) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/i', $key)) {
                response::json(['message' => 'Invalid settings key', 'code' => 50035], 400);
            }
            if (is_string($value) && mb_strlen($value) > 4096) {
                response::json(['message' => 'Setting value is too long', 'code' => 50035], 400);
            }
        }

        global $db;
        $stored = $db->table('user_settings')->where('user_id', $user->id)->first();
        $settings = $stored ? json_decode((string)$stored->settings_json, true) : [];
        if (!is_array($settings)) {
            $settings = [];
        }
        $settings = array_replace($settings, $updates);
        $encoded = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false || strlen($encoded) > 65536) {
            response::json(['message' => 'Settings payload is too large', 'code' => 50035], 400);
        }

        if ($stored) {
            $db->table('user_settings')->where('user_id', $user->id)->update(['settings_json' => $encoded]);
        } else {
            $db->table('user_settings')->insert(['user_id' => $user->id, 'settings_json' => $encoded]);
        }
        response::json($settings);
    });

    $router->get('/api/v9/users/@me/relationships', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $relationships = $db->table('relationships')->where('user_id', $user->id)->get();
        $result = [];
        foreach ($relationships as $relationship) {
            $target = $db->table('users')->where('id', $relationship->target_id)->first();
            if (!$target) {
                continue;
            }
            $result[] = [
                'id' => (string)$target->id,
                'type' => (int)$relationship->type,
                'nickname' => null,
                'user' => authentication::serializeUser($target)
            ];
        }
        response::json($result);
    });

    $router->put('/api/v9/users/@me/relationships/{target_id}', static function (array $params): void {
        $user = authentication::requireUser();
        if ((string)$user->id === (string)$params['target_id']) {
            response::json(['message' => 'You cannot create a relationship with yourself', 'code' => 50035], 400);
        }

        global $db;
        $target = $db->table('users')->where('id', $params['target_id'])->first();
        if (!$target || (int)$target->disabled === 1) {
            response::notFound();
        }

        $existing = $db->table('relationships')->where('user_id', $user->id)->where('target_id', $target->id)->first();
        if ($existing) {
            $db->table('relationships')->where('user_id', $user->id)->where('target_id', $target->id)->update(['type' => 1]);
        } else {
            $db->table('relationships')->insert([
                'user_id' => $user->id,
                'target_id' => $target->id,
                'type' => 1,
                'created_at' => date('Y-m-d H:i:s')
            ]);
        }

        response::json([
            'id' => (string)$target->id,
            'type' => 1,
            'nickname' => null,
            'user' => authentication::serializeUser($target)
        ]);
    });

    $router->delete('/api/v9/users/@me/relationships/{target_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $db->table('relationships')->where('user_id', $user->id)->where('target_id', $params['target_id'])->delete();
        http_response_code(204);
        exit;
    });

    $router->patch('/api/v9/users/@me', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $updates = [];

        if (array_key_exists('global_name', $body)) {
            $name = trim((string)$body['global_name']);
            if ($name === '' || mb_strlen($name) > 32) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $updates['global_name'] = $name;
        }

        if (array_key_exists('username', $body)) {
            $username = trim((string)$body['username']);
            if (!preg_match('/^[a-z0-9_.]{2,32}$/i', $username)) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            global $db;
            $exists = $db->table('users')->where('username', $username)->where('id', '<>', $user->id)->first();
            if ($exists) {
                response::json(['message' => 'Username is already taken', 'code' => 50035], 400);
            }
            $updates['username'] = $username;
        }

        if (!$updates) {
            response::json(authentication::serializeUser($user));
        }

        global $db;
        $db->table('users')->where('id', $user->id)->update($updates);
        $fresh = $db->table('users')->where('id', $user->id)->first();
        response::json(authentication::serializeUser($fresh));
    });

    $router->post('/api/v9/users/@me/delete', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        if (!password_verify((string)($body['password'] ?? ''), (string)$user->password_hash)) {
            response::json(['message' => 'Invalid password', 'code' => 50034], 400);
        }

        global $db;
        $db->table('users')->where('id', $user->id)->update(['disabled' => 1]);
        authentication::logout();
        response::json(new stdClass());
    });
};
