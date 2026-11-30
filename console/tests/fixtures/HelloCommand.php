<?php

/*
 * This file is part of the Kuiper package.
 *
 * (c) Ye Wenbin <wenbinye@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace kuiper\console\fixtures;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * 用 #[AsCommand] 声明命令名的命令.
 *
 * 只实现 __invoke()：Symfony 的 Command 构造器发现"没重写 execute()"时会
 * 自动把 __invoke 包装成 InvokableCommand.
 */
#[AsCommand(name: 'app:hello', description: '输出 hello')]
class HelloCommand extends Command
{
    public function __invoke(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('hello');

        return self::SUCCESS;
    }
}
