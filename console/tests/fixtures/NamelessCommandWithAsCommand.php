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
 * v0.8 风格的 attribute 不带名字，但类上有 #[AsCommand] 的命令.
 *
 * 命令名以 #[AsCommand] 为准.
 */
#[AsCommand(name: 'app:nameless', description: '没有 LegacyCommand 名字的命令')]
class NamelessCommandWithAsCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('nameless');

        return self::SUCCESS;
    }
}
