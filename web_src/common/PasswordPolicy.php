<?php

final class PasswordPolicy
{
    public static function isValid($password)
    {
        return is_string($password)
            && preg_match('/\A.{8,}\z/us', $password) === 1
            && preg_match('/\p{Lu}/u', $password) === 1
            && preg_match('/\p{Ll}/u', $password) === 1
            && preg_match('/\p{Nd}/u', $password) === 1
            && preg_match('/[\p{P}\p{S}]/u', $password) === 1;
    }
}
