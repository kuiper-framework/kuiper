<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

enum StringBackedStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Pending = 'pending';
}
