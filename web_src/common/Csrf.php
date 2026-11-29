<?php

final class Csrf
{
    public const SESSION_KEY = 'app_csrf_token';

    public static function token(): string
    {
        if (empty($_SESSION['sUserLogin'])) {
            return '';
        }
        if (empty($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }
        return $_SESSION[self::SESSION_KEY];
    }

    public static function isValid(): bool
    {
        $expected = $_SESSION[self::SESSION_KEY] ?? null;
        $received = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        return !empty($_SESSION['sUserLogin'])
            && is_string($expected) && $expected !== ''
            && is_string($received) && hash_equals($expected, $received);
    }

    public static function reject($request, bool $plainMessage = false)
    {
        http_response_code(403);
        $message = 'Phiên xác nhận không hợp lệ. Vui lòng tải lại trang và thử lại.';
        return $request->json_response(json_encode([
            'success' => false,
            'code' => 'INVALID_CSRF_TOKEN',
            'message' => $plainMessage ? $message : ['flag' => false, 'errorMessage' => $message]
        ], JSON_UNESCAPED_UNICODE));
    }
}
