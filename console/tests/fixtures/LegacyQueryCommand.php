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

use kuiper\di\attribute\Command as LegacyCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * v0.8 风格的命令：用 kuiper\di\attribute\Command 声明命令名.
 *
 * 类自身没有 #[AsCommand]，命令名由 attribute 提供.
 */
#[LegacyCommand('query')]
class LegacyQueryCommand extends Command
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('query');

        return self::SUCCESS;
    }
}
