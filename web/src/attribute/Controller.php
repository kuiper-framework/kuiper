<?php

declare(strict_types=1);

namespace kuiper\web\attribute;

use kuiper\di\attribute\Component;

#[\Attribute(\Attribute::TARGET_CLASS)]
class Controller extends Component
{
}
