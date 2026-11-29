<?php

final class PasswordHash
{
    public static function create(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verify($password, string $hash): bool
    {
        if (!is_string($password)) {
            return false;
        }

        if (preg_match('/\A[0-9a-f]{32}\z/i', $hash) === 1) {
            return hash_equals(strtolower($hash), md5($password));
        }

        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }
}
