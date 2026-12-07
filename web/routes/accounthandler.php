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

    $applyRelationship = static function (object $user, string $targetId, int $requestedType): array {
        global $db;
        if (!ctype_digit($targetId) || (string)$user->id === $targetId) {
            response::json(['message' => 'Invalid relationship target', 'code' => 50035], 400);
        }
        $target = $db->table('users')->where('id', $targetId)->first();
        if (!$target || (int)$target->disabled === 1) {
            response::notFound();
        }

        $current = $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->first();
        $reverse = $db->table('relationships')->where('user_id', $targetId)->where('target_id', $user->id)->first();

        if ($requestedType === 2) {
            $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->delete();
            $db->table('relationships')->where('user_id', $targetId)->where('target_id', $user->id)->delete();
            $db->table('relationships')->insert([
                'user_id' => $user->id,
                'target_id' => $targetId,
                'type' => 2,
                'created_at' => date('Y-m-d H:i:s')
            ]);
            $type = 2;
        } elseif ($requestedType === 1) {
            if ($current && (int)$current->type === 1) {
                $type = 1;
            } elseif ($current && (int)$current->type === 3) {
                $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->update(['type' => 1]);
                if ($reverse && (int)$reverse->type !== 2) {
                    $db->table('relationships')->where('user_id', $targetId)->where('target_id', $user->id)->update(['type' => 1]);
                } elseif (!$reverse) {
                    $db->table('relationships')->insert([
                        'user_id' => $targetId,
                        'target_id' => $user->id,
                        'type' => 1,
                        'created_at' => date('Y-m-d H:i:s')
                    ]);
                }
                $type = 1;
            } else {
                if ($reverse && (int)$reverse->type === 2) {
                    response::json(['message' => 'This user is not accepting friend requests from you', 'code' => 50007], 403);
                }
                if ($current && (int)$current->type === 2) {
                    $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->delete();
                    $current = null;
                }
                if ($current && (int)$current->type !== 4) {
                    $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->update(['type' => 4]);
                } elseif (!$current) {
                    $db->table('relationships')->insert([
                        'user_id' => $user->id,
                        'target_id' => $targetId,
                        'type' => 4,
                        'created_at' => date('Y-m-d H:i:s')
                    ]);
                }
                if ($reverse && (int)$reverse->type !== 2) {
                    $db->table('relationships')->where('user_id', $targetId)->where('target_id', $user->id)->update(['type' => 3]);
                } elseif (!$reverse) {
                    $db->table('relationships')->insert([
                        'user_id' => $targetId,
                        'target_id' => $user->id,
                        'type' => 3,
                        'created_at' => date('Y-m-d H:i:s')
                    ]);
                }
                $type = 4;
            }
        } else {
            response::json(['message' => 'Unsupported relationship type', 'code' => 50035], 400);
        }

        return [
            'id' => (string)$target->id,
            'type' => $type,
            'nickname' => null,
            'user' => authentication::serializeUser($target)
        ];
    };

    $router->get('/api/v9/users/@me/relationships', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $relationships = $db->table('relationships')->where('user_id', $user->id)->get();
        $result = [];
        foreach ($relationships as $relationship) {
            $target = $db->table('users')->where('id', $relationship->target_id)->first();
            if (!$target || (int)$target->disabled === 1) {
                continue;
            }
            $result[] = [
                'id' => (string)$target->id,
                'type' => (int)$relationship->type,
                'nickname' => $relationship->nickname ?? null,
                'user' => authentication::serializeUser($target)
            ];
        }
        response::json($result);
    });

    $router->put('/api/v9/users/@me/relationships/{target_id}', static function (array $params) use ($applyRelationship): void {
        $user = authentication::requireUser();
        $body = response::body();
        $type = (int)($body['type'] ?? 1);
        response::json($applyRelationship($user, (string)$params['target_id'], $type));
    });

    $router->patch('/api/v9/users/@me/relationships/{target_id}', static function (array $params): void {
        $user = authentication::requireUser();
        $body = response::body();
        if (!array_key_exists('nickname', $body)) {
            response::json(['message' => 'No valid relationship fields were supplied', 'code' => 50035], 400);
        }
        $nickname = $body['nickname'] === null ? null : trim((string)$body['nickname']);
        if ($nickname !== null && mb_strlen($nickname) > 32) {
            response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
        }
        global $db;
        $relationship = $db->table('relationships')
            ->where('user_id', $user->id)
            ->where('target_id', $params['target_id'])
            ->first();
        if (!$relationship) {
            response::notFound();
        }
        $db->table('relationships')
            ->where('user_id', $user->id)
            ->where('target_id', $params['target_id'])
            ->update(['nickname' => $nickname === '' ? null : $nickname]);
        $target = $db->table('users')->where('id', $params['target_id'])->first();
        if (!$target || (int)$target->disabled === 1) {
            response::notFound();
        }
        response::json([
            'id' => (string)$target->id,
            'type' => (int)$relationship->type,
            'nickname' => $nickname === '' ? null : $nickname,
            'user' => authentication::serializeUser($target)
        ]);
    });

    $router->post('/api/v9/users/@me/relationships', static function () use ($applyRelationship): void {
        $user = authentication::requireUser();
        $body = response::body();
        $targetId = (string)($body['user_id'] ?? $body['id'] ?? '');

        // The supplied Discord Web client sends friend requests by username
        // and discriminator, not by numeric user_id.
        if ($targetId === '' && isset($body['username'])) {
            $username = trim((string)$body['username']);
            $discriminator = (string)($body['discriminator'] ?? '0');
            if ($username === '' || $discriminator !== '0') {
                response::json(['message' => 'Unknown User', 'code' => 10013], 404);
            }
            global $db;
            $target = $db->table('users')->where('username', $username)->first();
            if (!$target || (int)$target->disabled === 1) {
                response::json(['message' => 'Unknown User', 'code' => 10013], 404);
            }
            $targetId = (string)$target->id;
        }

        response::json($applyRelationship($user, $targetId, (int)($body['type'] ?? 1)), 201);
    });

    // The Web client uses DELETE on the collection to clear incoming requests.
    $router->delete('/api/v9/users/@me/relationships', static function (): void {
        $user = authentication::requireUser();
        global $db;
        $relationshipType = isset($_GET['relationship_type']) ? (int)$_GET['relationship_type'] : 3;
        if ($relationshipType === 3) {
            $db->table('relationships')->where('user_id', $user->id)->where('type', 3)->delete();
        }
        response::json(new stdClass());
    });

    $router->delete('/api/v9/users/@me/relationships/{target_id}', static function (array $params): void {
        $user = authentication::requireUser();
        global $db;
        $targetId = (string)$params['target_id'];
        $current = $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->first();
        if ($current) {
            $currentType = (int)$current->type;
            $db->table('relationships')->where('user_id', $user->id)->where('target_id', $targetId)->delete();
            if (in_array($currentType, [1, 3, 4], true)) {
                $db->table('relationships')
                    ->where('user_id', $targetId)
                    ->where('target_id', $user->id)
                    ->whereIn('type', [1, 3, 4])
                    ->delete();
            }
        }
        http_response_code(204);
        exit;
    });

    $router->patch('/api/v9/users/@me', static function (): void {
        $user = authentication::requireUser();
        $body = response::body();
        $updates = [];
        global $db;

        if (array_key_exists('global_name', $body)) {
            $name = $body['global_name'] === null ? null : trim((string)$body['global_name']);
            if ($name !== null && ($name === '' || mb_strlen($name) > 32)) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $updates['global_name'] = $name;
        }

        if (array_key_exists('username', $body)) {
            $username = trim((string)$body['username']);
            if (!preg_match('/^[a-z0-9_.]{2,32}$/i', $username)) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $exists = $db->table('users')->where('username', $username)->where('id', '<>', $user->id)->first();
            if ($exists) {
                response::json(['message' => 'Username is already taken', 'code' => 50035], 400);
            }
            $updates['username'] = $username;
        }

        foreach (['bio' => 190, 'pronouns' => 40] as $field => $maximum) {
            if (array_key_exists($field, $body)) {
                $value = $body[$field] === null ? null : trim((string)$body[$field]);
                if ($value !== null && mb_strlen($value) > $maximum) {
                    response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
                }
                $updates[$field] = ($value === '') ? null : $value;
            }
        }

        if (array_key_exists('accent_color', $body)) {
            $color = $body['accent_color'];
            if ($color !== null && (!is_numeric($color) || (int)$color < 0 || (int)$color > 16777215)) {
                response::json(['message' => 'Invalid Form Body', 'code' => 50035], 400);
            }
            $updates['accent_color'] = $color === null ? null : (int)$color;
        }

        foreach (['avatar' => 'avatar', 'banner' => 'banner'] as $field => $kind) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            if ($body[$field] === null || $body[$field] === '') {
                $updates[$field] = null;
                continue;
            }
            try {
                $updates[$field] = \opencord\MediaStorage::storeDataUri((string)$body[$field], $kind, (string)$user->id);
            } catch (\InvalidArgumentException $exception) {
                response::json(['message' => $exception->getMessage(), 'code' => 50035], 400);
            }
        }

        if (!$updates) {
            response::json(authentication::serializeUser($user, true));
        }

        $db->table('users')->where('id', $user->id)->update($updates);
        $fresh = $db->table('users')->where('id', $user->id)->first();
        response::json(authentication::serializeUser($fresh, true));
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
