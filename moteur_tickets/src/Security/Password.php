<?php
namespace Pos\Security;
class Password
{
    public static function hash($password)
    {
        $password = (string)$password;
        if (strlen($password) > 72) {
            throw new \RuntimeException('Le code d’accès dépasse la longueur maximale sécurisée.');
        }
        if (function_exists('password_hash')) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($hash === false) {
                throw new \RuntimeException('Impossible de protéger le code d’accès.');
            }
            return $hash;
        }
        $strong = false;
        $random = openssl_random_pseudo_bytes(16, $strong);
        if ($random === false || !$strong) {
            throw new \RuntimeException('Impossible de générer un sel cryptographique sûr.');
        }
        $salt = substr(strtr(base64_encode($random), '+', '.'), 0, 22);
        $hash = crypt($password, '$2y$10$' . $salt);
        if (strlen($hash) !== 60 || substr($hash, 0, 7) !== '$2y$10$') {
            throw new \RuntimeException('Le hachage bcrypt n’est pas disponible sur ce système.');
        }
        return $hash;
    }
    public static function verify($password, $hash)
    {
        $password = (string)$password;
        $hash = (string)$hash;
        if ($hash === '' || strlen($password) > 72) {
            return false;
        }
        if (function_exists('password_verify')) {
            return password_verify($password, $hash);
        }
        return self::secureEquals(crypt($password, $hash), $hash);
    }
    public static function secureEquals($known, $given)
    {
        $known = (string)$known;
        $given = (string)$given;
        if (function_exists('hash_equals')) {
            return hash_equals($known, $given);
        }
        if (strlen($known) !== strlen($given)) {
            return false;
        }
        $difference = 0;
        for ($i = 0, $length = strlen($known); $i < $length; $i++) {
            $difference |= ord($known[$i]) ^ ord($given[$i]);
        }
        return $difference === 0;
    }
}