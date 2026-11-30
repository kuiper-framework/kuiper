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

namespace kuiper\event\attribute;

use kuiper\di\attribute\Component;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class EventListener extends Component
{
    public function __construct(private ?string $eventName = null)
    {
        parent::__construct();
    }

    public function getEventName(): ?string
    {
        return $this->eventName;
    }
}
