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
use kuiper\serializer\ClassMetadataFactory;
use kuiper\serializer\Field;
use kuiper\serializer\NormalizerInterface;

class ObjectNormalizer implements NormalizerInterface
{
    /**
     * ObjectNormalizer constructor.
     */
    public function __construct(
        private readonly ClassMetadataFactory $classMetadataFactory,
        private readonly NormalizerInterface $serializer,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    /**
     * 反序列化字段值；字段类型未知时原样返回.
     */
    private function denormalizeField(mixed $value, ?ReflectionTypeInterface $type): mixed
    {
        if (null === $type) {
            return $value;
        }

        return $this->serializer->denormalize($value, $type);
    }

    public function normalize(mixed $object): mixed
    {
        if (!is_object($object)) {
            return $object;
        }
        $metadata = $this->classMetadataFactory->create(get_class($object));
        $data = [];
        foreach ($metadata->getGetters() as $getter) {
            $value = $getter->getValue($object);
            $data[$getter->getSerializeName()] = $this->serializer->normalize($value);
        }

        return $data;
    }

    /**
     * {@inheritdoc}
     */
    public function denormalize(mixed $data, string|ReflectionTypeInterface $className): mixed
    {
        if (!is_array($data)) {
            throw new \InvalidArgumentException('Expected array, got '.gettype($data));
        }
        if (!is_string($className)) {
            throw new \InvalidArgumentException('Expected class name, got '.gettype($className));
        }
        $metadata = $this->classMetadataFactory->create($className);
        /** @var class-string $className */
        $class = $this->classMetadataFactory->getReflectionClass($className);
        if ($metadata->hasConstructor()) {
            $args = [];
            foreach ($metadata->getConstructorArgs() as $field) {
                $args[$field->getName()] = $field->getDefaultValue();
                $key = $this->resolveInputKey($data, $field);
                if (null !== $key) {
                    $args[$field->getName()] = $this->denormalizeField($data[$key], $field->getType());
                }
            }
            $object = $class->newInstanceArgs($args);
        } else {
            $object = $class->newInstanceWithoutConstructor();
        }
        foreach ($metadata->getSetters() as $setter) {
            $key = $this->resolveInputKey($data, $setter);
            if (null !== $key) {
                $setter->setValue($object, $this->denormalizeField($data[$key], $setter->getType()));
            }
        }

        return $object;
    }

    /**
     * 按 serializeName / snake_case / kebab-case 顺序探测输入数据的键.
     *
     * @param array<mixed> $data
     */
    private function resolveInputKey(array $data, Field $field): ?string
    {
        foreach ([$field->getSerializeName(),
            Text::snakeCase($field->getSerializeName()),
            Text::snakeCase($field->getSerializeName(), '-'), ] as $key) {
            if (isset($data[$key])) {
                return $key;
            }
        }

        return null;
    }
}
