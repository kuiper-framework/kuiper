<?php

declare(strict_types=1);

namespace kuiper\di\attribute;

/**
 * 命令行命令（v0.8 风格）。
 *
 * v0.8 的命令类用这个 attribute 声明命令名，由 kuiper\swoole\Application 扫描注册；
 * v0.9 改用 Symfony Console 的 {@see \Symfony\Component\Console\Attribute\AsCommand}。
 * 保留本 attribute 是为了让 v0.8 的命令类升级后无需改写：
 *
 *     #[Command('query')]       // v0.8
 *     class QueryIpCommand extends Command { protected function configure(): void {...} }
 *
 * v0.9 的 {@see \kuiper\console\ConsoleApplicationConfiguration} 同时扫描两种 attribute。
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Command extends Component
{
    public function __construct(private readonly string $name = '')
    {
        // 组件 ID 用类名（父类的 $value 留空），命令名由 getName() 提供
        parent::__construct();
    }

    /**
     * 命令名（php console list 里显示的名字）.
     */
    public function getName(): string
    {
        return $this->name;
    }
}
