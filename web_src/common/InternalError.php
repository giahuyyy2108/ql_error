<?php

final class InternalError
{
    public static function log(Throwable $error, string $context): void
    {
        // Do not log exception arguments or messages that may contain credentials or patient data.
        error_log(sprintf('%s: %s (%s) at %s:%d', $context, get_class($error),
            $error->getCode(), $error->getFile(), $error->getLine()));
    }

    public static function respond(Throwable $error): void
    {
        self::log($error, 'Request failed');
        while (ob_get_level() > 0 && ob_end_clean()) {
        }
        http_response_code(500);
        header_remove('Location');
        header('Cache-Control: no-store');
        $message = 'Hệ thống đang gặp lỗi. Vui lòng thử lại sau.';
        if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => ['flag' => false, 'errorMessage' => $message]], JSON_UNESCAPED_UNICODE);
            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
}
