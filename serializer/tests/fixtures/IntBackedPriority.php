<?php

declare(strict_types=1);

namespace kuiper\serializer\fixtures;

enum IntBackedPriority: int
{
    case Low = 1;
    case Medium = 5;
    case High = 10;
    case Critical = 100;
}
