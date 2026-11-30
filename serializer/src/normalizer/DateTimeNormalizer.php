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

namespace kuiper\serializer\normalizer;

use kuiper\helper\Text;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\NormalizerInterface;

class DateTimeNormalizer implements NormalizerInterface
{
    /**
     * {@inheritdoc}
     */
    public function normalize(mixed $object): mixed
    {
        if ($object instanceof \DateTimeInterface) {
            return $object->format(\DateTimeInterface::RFC3339);
        }

        throw new \InvalidArgumentException('Expected DateTime object, got '.gettype($object));
    }

    /**
     * {@inheritdoc}
     */
    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        $classNameText = is_string($className) ? $className : '';
        $dateTimeClass = Text::isNotEmpty($classNameText)
            && (\DateTimeInterface::class === $classNameText || is_a($classNameText, \DateTimeImmutable::class, true))
            ? \DateTimeImmutable::class
            : \DateTime::class;
        if (is_string($data)) {
            return new $dateTimeClass($data);
        }

        if (is_array($data) && isset($data['date'], $data['timezone']) && is_string($data['date']) && is_string($data['timezone'])) {
            // \DateTime array
            return new $dateTimeClass($data['date'], new \DateTimeZone($data['timezone']));
        }
        throw new \InvalidArgumentException('not valid date');
    }
}
