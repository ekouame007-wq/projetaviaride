<?php
declare(strict_types=1);

namespace AvivaRide\Core;

use AvivaRide\Config\Env;

final class Jwt
{
    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string
    {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) {
            throw new AppException('INVALID_TOKEN', 'Jeton d\'authentification malformé.', 401);
        }
        return $decoded;
    }

    private static function getSecret(): string
    {
        $secret = Env::get('JWT_SECRET', '');
        if ($secret === null || strlen($secret) < 16) {
            throw new AppException('SERVER_CONFIG_ERROR', 'Clé JWT non configurée.', 500);
        }
        return $secret;
    }

    public static function encode(array $claims, ?int $ttlSeconds = null): string
    {
        $now = time();
        $ttl = $ttlSeconds ?? Env::getInt('JWT_TTL_SECONDS', 28800);

        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $payload = array_merge($claims, [
            'iat' => $now,
            'exp' => $now + $ttl,
        ]);

        $segments = [
            self::base64UrlEncode((string)json_encode($header, JSON_UNESCAPED_UNICODE)),
            self::base64UrlEncode((string)json_encode($payload, JSON_UNESCAPED_UNICODE)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, self::getSecret(), true);
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    public static function decode(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new AppException('INVALID_TOKEN', 'Jeton d\'authentification invalide.', 401);
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode(self::base64UrlDecode($headerB64), true);
        $payload = json_decode(self::base64UrlDecode($payloadB64), true);

        if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'HS256') {
            throw new AppException('INVALID_TOKEN', 'En-tête JWT invalide.', 401);
        }

        $expectedSig = self::base64UrlEncode(
            hash_hmac('sha256', $headerB64 . '.' . $payloadB64, self::getSecret(), true)
        );
        if (!hash_equals($expectedSig, $sigB64)) {
            throw new AppException('INVALID_TOKEN', 'Signature du jeton invalide.', 401);
        }

        $exp = $payload['exp'] ?? 0;
        if (!is_int($exp) && !is_numeric($exp)) {
            throw new AppException('INVALID_TOKEN', 'Expiration du jeton manquante.', 401);
        }
        if ((int)$exp < time()) {
            throw new AppException('TOKEN_EXPIRED', 'Session expirée. Veuillez vous reconnecter.', 401);
        }

        return $payload;
    }
}
