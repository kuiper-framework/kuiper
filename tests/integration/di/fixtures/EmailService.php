<?php

declare(strict_types=1);

namespace kuiper\integration\di\fixtures;

use kuiper\di\attribute\Component;

/**
 * 文档示例 EmailService 类 - 演示普通组件.
 */
#[Component]
class EmailService
{
    private array $sentEmails = [];

    public function send(string $to, string $subject): void
    {
        $this->sentEmails[] = ['to' => $to, 'subject' => $subject];
    }

    public function getSentEmails(): array
    {
        return $this->sentEmails;
    }
}
