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

namespace kuiper\web\session;

interface FlashInterface
{
    /**
     * Checks whether there are messages.
     */
    public function has(?string $type = null): bool;

    /**
     * Shows a HTML error message.
     */
    public function error(string $message): void;

    /**
     * Shows a HTML notice/information message.
     */
    public function notice(string $message): void;

    /**
     * Shows a HTML success message.
     */
    public function success(string $message): void;

    /**
     * Shows a HTML warning message.
     */
    public function warning(string $message): void;

    /**
     * Outputs a message.
     */
    public function message(string $type, string $message): void;

    /**
     * Clears all messages.
     */
    public function clearAll(): void;

    /**
     * Gets all messages.
     *
     * @return array<mixed>
     */
    public function getMessages(): array;
}
