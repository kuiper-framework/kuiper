<?php

declare(strict_types=1);

namespace kuiper\serializer\normalizer;

use kuiper\reflection\ReflectionTypeInterface;
use kuiper\serializer\BinaryString;
use kuiper\serializer\NormalizerInterface;

class BinaryStringNormalizer implements NormalizerInterface
{
    public function normalize(mixed $object): mixed
    {
        if ($object instanceof BinaryString) {
            return base64_encode((string) $object);
        }

        throw new \InvalidArgumentException('Expected BinaryString object, got '.gettype($object));
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $dataType): mixed
    {
        if (!is_string($data)) {
            throw new \InvalidArgumentException('Expected base64 string, got '.gettype($data));
        }

        $className = $dataType instanceof ReflectionTypeInterface ? $dataType->getName() : $dataType;
        if (!is_a($className, BinaryString::class, true)) {
            $className = BinaryString::class;
        }

        $decoded = base64_decode($data, true);
        if (false === $decoded) {
            throw new \InvalidArgumentException('Invalid base64 data');
        }

        return new $className($decoded);
    }
}
