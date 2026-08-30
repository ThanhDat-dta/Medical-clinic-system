<?php
declare(strict_types=1);

namespace App\Service\Auth;

use Cake\Core\Configure;
use Cake\I18n\FrozenTime;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * JwtService - phát hành và xác thực JWT cho REST API.
 * Secret lấy từ Configure (env JWT_SECRET), KHÔNG hard-code.
 */
class JwtService
{
    public function issue(int $userId, string $role, array $extra = []): string
    {
        $secret = Configure::read("Jwt.secret");
        $ttl = Configure::read("Jwt.ttlMinutes", 120);
        $now = FrozenTime::now();

        $payload = array_merge([
            "sub" => $userId,
            "role" => $role,
            "iat" => $now->toUnixString(),
            "exp" => $now->addMinutes($ttl)->toUnixString(),
        ], $extra);

        return JWT::encode($payload, $secret, Configure::read("Jwt.algo", "HS256"));
    }

    public function decode(string $token): ?array
    {
        try {
            $secret = Configure::read("Jwt.secret");
            $algo = Configure::read("Jwt.algo", "HS256");
            $decoded = JWT::decode($token, new Key($secret, $algo));
            return (array)$decoded;
        } catch (Throwable $e) {
            return null;
        }
    }
}
