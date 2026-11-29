<?php

class PermissionSelection
{
    // Both permission columns use TEXT, with a maximum of 65,535 bytes.
    private const MAX_BYTES = 65535;
    private const MAX_SELECTIONS = 900;

    public static function catalog(array $functions): array
    {
        $pageRoles = [];
        foreach ($functions as $function) {
            $url = trim((string) $function->get('url'));
            if ($url !== '') {
                $pageRoles[strtolower($url)] = true;
            }
        }

        $groups = [];
        foreach ($functions as $function) {
            $level = (int) $function->get('level');
            if ($level < 0 || $level > 2) {
                continue;
            }
            $url = (string) $function->get('url');
            $parentRole = (string) $function->get('parentQuyen');
            $role = $level === 0 || ($level === 1 && $parentRole !== '') ? $parentRole : $url;
            $heading = $level === 0 || $url === '';
            if ($heading && isset($pageRoles[strtolower($role)])) {
                $role = '';
            }
            $actions = [];
            if ($level > 0) {
                $names = explode(',', (string) $function->get('tenChucNangCon'));
                $roles = explode(',', (string) $function->get('urlChucNangCon'));
                foreach ($names as $index => $name) {
                    $name = trim($name);
                    $actionRole = trim($roles[$index] ?? '');
                    if ($name !== '' && $actionRole !== '' && strcasecmp($actionRole, $role) !== 0) {
                        $actions[] = ['title' => $name, 'role' => $actionRole];
                    }
                }
            }
            $groups[] = [
                'level' => $level,
                'title' => (string) $function->get('tenChucNang'),
                'role' => $role,
                'heading' => $heading,
                'actions' => $actions
            ];
        }
        return $groups;
    }

    public static function parse(array $post, array $groups): string
    {
        $numCheck = $post['numCheck'] ?? null;
        if (!$groups || !is_string($numCheck) || $numCheck !== (string) count($groups)) {
            throw new InvalidArgumentException('Danh sách quyền không hợp lệ hoặc đã thay đổi. Vui lòng mở lại bảng phân quyền.');
        }

        $selected = [];
        $count = 0;
        $bytes = 0;
        foreach ($post as $key => $values) {
            if (!is_string($key) || !str_starts_with($key, 'checkbox')) {
                continue;
            }
            if (!preg_match('/^checkbox(0|[1-9][0-9]*)$/D', $key, $matches)
                || !isset($groups[$matches[1]]) || !is_array($values) || !array_is_list($values)) {
                throw new InvalidArgumentException('Dữ liệu quyền không hợp lệ.');
            }
            $group = $groups[$matches[1]];
            $allowed = [];
            foreach (array_merge([$group['role']], array_column($group['actions'], 'role')) as $role) {
                if ($role !== '' && !str_contains($role, ',')) {
                    $allowed[strtolower($role)] = $role;
                }
            }
            foreach ($values as $value) {
                if (++$count > self::MAX_SELECTIONS) {
                    throw new InvalidArgumentException('Số lượng quyền gửi lên vượt quá giới hạn.');
                }
                if (!is_string($value) || $value === '' || strlen($value) > self::MAX_BYTES) {
                    throw new InvalidArgumentException('Dữ liệu quyền không hợp lệ.');
                }
                $bytes += strlen($value) + 1;
                if ($bytes > self::MAX_BYTES) {
                    throw new InvalidArgumentException('Dữ liệu phân quyền vượt quá giới hạn lưu trữ.');
                }
                $normalized = strtolower($value);
                if (!isset($allowed[$normalized])) {
                    throw new InvalidArgumentException('Mã quyền không hợp lệ. Vui lòng mở lại bảng phân quyền.');
                }
                $selected[$normalized] = $allowed[$normalized];
            }
        }
        return implode(',', $selected);
    }
}
