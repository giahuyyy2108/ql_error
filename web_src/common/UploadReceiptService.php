<?php

/** Kết quả riêng cho từng lượt upload, lưu cùng vùng lưu trữ riêng của worker. */
class UploadReceiptService
{
    private $directory;

    public function __construct($inbox)
    {
        $this->directory = rtrim($inbox, '\\/') . DIRECTORY_SEPARATOR . '.upload-results';
    }

    private function pointer($name)
    {
        return $this->directory . DIRECTORY_SEPARATOR . 'name-' . hash('sha256', strtolower($name)) . '.json';
    }

    private function path($id)
    {
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)) {
            throw new RuntimeException('Mã theo dõi file không hợp lệ.');
        }
        return $this->directory . DIRECTORY_SEPARATOR . $id . '.json';
    }

    private function read($path)
    {
        clearstatcache(true, $path);
        if (!is_file($path)) return null;
        $data = json_decode(file_get_contents($path), true);
        if (!is_array($data)) throw new RuntimeException('Không thể đọc kết quả xử lý file.');
        return $data;
    }

    private function write($path, array $data)
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Không thể tạo nơi lưu tiến độ xử lý file.');
        }
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $temporary = tempnam($this->directory, 'result-');
        if ($temporary === false) throw new RuntimeException('Không thể lưu tiến độ xử lý file.');
        try {
            if ($json === false || file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)
                || !@rename($temporary, $path)) {
                throw new RuntimeException('Không thể lưu tiến độ xử lý file.');
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
    }

    // Người gọi giữ khóa upload theo tên file trong cả bước đăng ký và công bố XML.
    public function begin($name, $khoa, $username)
    {
        $id = bin2hex(random_bytes(16));
        $this->write($this->path($id), array('id' => $id, 'name' => $name, 'khoa' => $khoa,
            'username' => $username, 'status' => 'queued', 'message' => 'Đang chờ worker xử lý.'));
        $this->write($this->pointer($name), array('id' => $id));
        return $id;
    }

    public function clearName($name)
    {
        $path = $this->pointer($name);
        if (is_file($path) && !@unlink($path)) throw new RuntimeException('Không thể đặt lại mã theo dõi file.');
    }

    public function current($name)
    {
        $pointer = $this->read($this->pointer($name));
        if (!$pointer) return null;
        $receipt = $this->read($this->path($pointer['id']));
        if (!$receipt || in_array($receipt['status'], array('passed', 'error', 'failed'), true)) return null;
        return $receipt['id'];
    }

    public function update($id, $status, $message)
    {
        if ($id === null) return;
        $path = $this->path($id);
        $receipt = $this->read($path);
        if (!$receipt) throw new RuntimeException('Không tìm thấy mã theo dõi file.');
        $receipt['status'] = $status;
        $receipt['message'] = $message;
        $this->write($path, $receipt);
    }

    public function forUser($id, $username, $khoa)
    {
        $receipt = $this->read($this->path($id));
        if (!$receipt || $receipt['username'] !== $username
            || ($khoa !== null && strcasecmp((string) $receipt['khoa'], (string) $khoa) !== 0)) {
            throw new RuntimeException('Không tìm thấy kết quả file trong phạm vi được phép.');
        }
        return array('id' => $id, 'status' => $receipt['status'], 'message' => $receipt['message']);
    }
}
