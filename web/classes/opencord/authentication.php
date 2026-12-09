<?php
declare(strict_types=1);

namespace opencord;

final class authentication
{
    public static function user(): ?object
    {
        global $currentuser;
        return $currentuser ?: null;
    }

    public static function requireUser(): object
    {
        return self::user() ?? response::unauthorized();
    }

    public static function login(string $login, string $password): ?array
    {
        global $db;
        $normalized = mb_strtolower(trim($login));
        $user = $db->table('users')->where('email', $normalized)->first();
        if (!$user) {
            $user = $db->table('users')->where('username', trim($login))->first();
        }

        if (!$user || (int)$user->disabled === 1 || !password_verify($password, (string)$user->password_hash)) {
            return null;
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (string)$user->id;

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $db->table('auth_tokens')->insert([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'created_at' => date('Y-m-d H:i:s'),
            'expires_at' => date('Y-m-d H:i:s', time() + 60 * 60 * 24 * 30)
        ]);
        $_SESSION['auth_token_hash'] = $tokenHash;

        return ['user' => $user, 'token' => $token];
    }

    public static function logout(): void
    {
        global $db;
        $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        $tokenHash = null;
        if ($authorization !== '') {
            $token = preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)
                ? trim($matches[1])
                : trim($authorization);
            $tokenHash = hash('sha256', $token);
        } elseif (!empty($_SESSION['auth_token_hash'])) {
            $tokenHash = (string)$_SESSION['auth_token_hash'];
        }
        if ($tokenHash !== null) {
            $db->table('auth_tokens')->where('token_hash', $tokenHash)->delete();
        }

        // Revoke only this login token. Other devices keep their own sessions.

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function serializeUser(object $user, bool $includePrivateFields = false): array
    {
        $serialized = [
            'id' => (string)$user->id,
            'username' => (string)$user->username,
            'global_name' => $user->global_name,
            'discriminator' => '0',
            'avatar' => $user->avatar,
            'banner' => $user->banner ?? null,
            'accent_color' => isset($user->accent_color) ? (int)$user->accent_color : null,
            'bio' => $user->bio ?? null,
            'pronouns' => $user->pronouns ?? null,
            'premium_type' => \opencord\UserProfile::premiumType($user),
            'premium_since' => !empty($user->is_nitro) && !empty($user->nitro_since) ? gmdate('Y-m-d\TH:i:s.000\Z', strtotime((string)$user->nitro_since)) : null,
            'bot' => (bool)($user->bot ?? false),
            'system' => false,
            'flags' => (int)$user->flags,
            'public_flags' => (int)$user->public_flags,
            'avatar_decoration_data' => isset($user->avatar_decoration_json) && $user->avatar_decoration_json ? (json_decode((string)$user->avatar_decoration_json, true) ?: null) : null,
            'primary_guild' => isset($user->primary_guild_id) && $user->primary_guild_id ? ['identity_guild_id' => (string)$user->primary_guild_id, 'identity_enabled' => true, 'tag' => null, 'badge' => null] : null
        ];
        if ($includePrivateFields) {
            $serialized['email'] = (string)$user->email;
            $serialized['mfa_enabled'] = (bool)$user->mfa_enabled;
            $serialized['verified'] = (bool)$user->verified;
        }
        return $serialized;
    }
}
