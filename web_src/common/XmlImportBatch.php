<?php

require_once __DIR__ . '/../bean/HeThongPeer.php';

class XmlImportBatch
{
    public static function begin($scope, $count, $limit)
    {
        $count = is_string($count) || is_int($count)
            ? filter_var($count, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))) : false;
        if ($count === false) {
            return array('success' => false, 'limit' => $limit, 'message' => 'Số file import không hợp lệ.');
        }
        if ($limit !== null && $count > $limit) {
            return array('success' => false, 'limit' => $limit,
                'message' => 'Chỉ được tải tối đa ' . $limit . ' file trong mỗi lượt.');
        }
        $token = bin2hex(random_bytes(32));
        foreach ($_SESSION['xml_import_batch'][$scope] ?? array() as $id => $batch) {
            if ($batch['expires'] < time()) unset($_SESSION['xml_import_batch'][$scope][$id]);
        }
        $_SESSION['xml_import_batch'][$scope][$token] = array(
            'remaining' => $count,
            'username' => (string) ($_SESSION['sUserName'] ?? ''),
            'expires' => time() + 3600
        );
        return array('success' => true, 'limit' => $limit, 'batch_token' => $token);
    }

    public static function consume($scope, $token)
    {
        $batch = is_string($token) ? ($_SESSION['xml_import_batch'][$scope][$token] ?? null) : null;
        if (!$batch
            || $batch['username'] !== (string) ($_SESSION['sUserName'] ?? '')
            || $batch['expires'] < time() || $batch['remaining'] <= 0) {
            throw new RuntimeException('Lượt import không hợp lệ hoặc đã hết số file cho phép.');
        }
        if ($batch['remaining'] === 1) {
            unset($_SESSION['xml_import_batch'][$scope][$token]);
        } else {
            $_SESSION['xml_import_batch'][$scope][$token]['remaining']--;
            $_SESSION['xml_import_batch'][$scope][$token]['expires'] = time() + 3600;
        }
    }
}
