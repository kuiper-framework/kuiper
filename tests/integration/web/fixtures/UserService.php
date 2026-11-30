<?php

declare(strict_types=1);

namespace kuiper\integration\web\fixtures;

/**
 * 文档示例 UserService 类 - 用于测试控制器依赖注入
 */
class UserService
{
    private array $users = [
        1 => ['id' => 1, 'name' => 'John'],
        2 => ['id' => 2, 'name' => 'Jane'],
    ];

    public function find(int $id): array
    {
        return $this->users[$id] ?? ['id' => $id, 'name' => 'Unknown'];
    }

    public function paginate(int $page, int $limit): array
    {
        return array_slice($this->users, ($page - 1) * $limit, $limit);
    }

    public function create(array $data): array
    {
        $id = max(array_keys($this->users)) + 1;
        $user = array_merge(['id' => $id], $data);
        $this->users[$id] = $user;
        return $user;
    }

    public function update(int $id, array $data): array
    {
        if (isset($this->users[$id])) {
            $this->users[$id] = array_merge($this->users[$id], $data);
            return $this->users[$id];
        }
        return ['id' => $id, 'error' => 'Not found'];
    }

    public function delete(int $id): bool
    {
        if (isset($this->users[$id])) {
            unset($this->users[$id]);
            return true;
        }
        return false;
    }

    public function toArray(array $order): array
    {
        return $order;
    }
}
