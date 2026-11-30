<?php

declare(strict_types=1);

namespace kuiper\integration\reflection\fixtures;

/**
 * 示例服务类 - 用于测试复杂参数类型
 */
class ExampleService
{
    /**
     * 处理用户数据
     *
     * @param array<string, mixed> $data 数据数组
     * @param array<int, User> $users 用户列表
     * @param array{name: string, age: int, active: bool} $profile 用户配置
     * @return array<int, array{name: string, age: int}>
     */
    public function process(array $data, array $users, array $profile): array
    {
        return [];
    }
}
