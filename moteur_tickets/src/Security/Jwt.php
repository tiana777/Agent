<?php
/**
 * POS - Jetons JWT (HS256) pour l'authentification.
 * Signature HMAC-SHA256 (hash_hmac / hash_equals).
 * Le secret vient de POS_JWT_SECRET ou de auth.jwtSecret dans config.json (32 caractères minimum).
 */
namespace Pos\Security;

use Pos\Core\Config;

class Jwt
{
    const ALG = 'HS256';
    const MIN_SECRET_LENGTH = 32;

    public static function secret()
    {
        $secret = Config::getInstance()->getJwtSecret();
        if (!is_string($secret) || strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new \RuntimeException('Secret JWT absent ou trop court (auth.jwtSecret ou POS_JWT_SECRET, 32 caractères minimum).');
        }
        return $secret;
    }

    /**
     * Crée un jeton signé. $claims ne doit pas contenir de mot de passe ni de donnée sensible.
     */
    public static function encode(array $claims, $ttlSeconds)
    {
        $now = time();
        $claims['iat'] = $now;
        $claims['exp'] = $now + (int)$ttlSeconds;

        $header = self::b64urlEncode(json_encode(['alg' => self::ALG, 'typ' => 'JWT']));
        $payload = self::b64urlEncode(json_encode($claims));
        $signature = self::b64urlEncode(hash_hmac('sha256', $header . '.' . $payload, self::secret(), true));

        return $header . '.' . $payload . '.' . $signature;
    }

    /**
     * Vérifie la signature, l'algorithme et l'expiration. Retourne les claims ou null.
     */
    public static function decode($token)
    {
        if (!is_string($token) || substr_count($token, '.') !== 2) {
            return null;
        }
        list($header, $payload, $signature) = explode('.', $token);

        $headerData = self::b64urlDecode($header);
        $headerArr = $headerData === false ? null : json_decode($headerData, true);
        if (!is_array($headerArr) || !isset($headerArr['alg']) || $headerArr['alg'] !== self::ALG) {
            return null;
        }

        $expected = self::b64urlEncode(hash_hmac('sha256', $header . '.' . $payload, self::secret(), true));
        if (!Password::secureEquals($expected, $signature)) {
            return null;
        }

        $payloadData = self::b64urlDecode($payload);
        $claims = $payloadData === false ? null : json_decode($payloadData, true);
        if (!is_array($claims) || !isset($claims['exp']) || (int)$claims['exp'] < time()) {
            return null;
        }
        return $claims;
    }

    private static function b64urlEncode($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64urlDecode($data)
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
