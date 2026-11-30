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

namespace kuiper\serializer\adapter\valinor;

/**
 * Enum Transformer for Valinor Normalizer.
 *
 * Transforms UnitEnum objects to their name (string).
 */
class EnumTransformer
{
    public function __invoke(object $object, callable $next): mixed
    {
        if ($object instanceof \UnitEnum) {
            return $object->name;
        }

        return $next();
    }
}
