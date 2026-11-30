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

namespace kuiper\serializer\adapter;

use CuyZ\Valinor\Mapper\MappingError;
use CuyZ\Valinor\Mapper\TreeMapper;
use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\Normalizer\Format;
use CuyZ\Valinor\Normalizer\Normalizer;
use CuyZ\Valinor\NormalizerBuilder;
use kuiper\reflection\ReflectionType;
use kuiper\reflection\ReflectionTypeInterface;
use kuiper\reflection\type\ArrayType;
use kuiper\reflection\type\CompositeType;
use kuiper\serializer\exception\SerializeException;
use kuiper\serializer\SerializerInterface;

/**
 * Valinor 序列化器适配器.
 *
 * 将 Valinor 库适配到 Kuiper 序列化器接口
 *
 * 使用 Valinor 的:
 * - Converter: 处理 DateTimeInterface, Exception, UnitEnum 的反序列化
 * - Transformer: 处理 DateTimeInterface, Exception, UnitEnum 的序列化
 * - NormalizerBuilder + Format::array() / Format::json() 实现通用 normalize
 * - MapperBuilder 创建 TreeMapper 实现通用 denormalize
 */
class ValinorSerializerAdapter implements SerializerInterface
{
    private readonly TreeMapper $mapper;

    /**
     * @var Normalizer<mixed>
     */
    private readonly Normalizer $arrayNormalizer;

    /**
     * @var Normalizer<mixed>
     */
    private readonly Normalizer $jsonNormalizer;

    public function __construct(
        private readonly MapperBuilder $mapperBuilder,
        private readonly NormalizerBuilder $normalizerBuilder,
    ) {
        $this->mapper = $this->mapperBuilder->mapper();
        $this->arrayNormalizer = $this->normalizerBuilder->normalizer(Format::array());
        $this->jsonNormalizer = $this->normalizerBuilder->normalizer(Format::json());
    }

    public function toJson(mixed $data, int $options = 0): string
    {
        try {
            if (is_object($data) || is_array($data)) {
                // 使用 JSON Normalizer 直接输出 JSON 字符串
                $jsonString = $this->jsonNormalizer->normalize($data);

                // 如果有 JSON 选项，先解码再重新编码
                if (0 !== $options) {
                    $decoded = json_decode($jsonString, true, 512, JSON_THROW_ON_ERROR);

                    return json_encode($decoded, $options | JSON_THROW_ON_ERROR);
                }

                return $jsonString;
            }

            return json_encode($data, $options | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new SerializeException('Failed to encode JSON', 0, $e);
        }
    }

    public function fromJson(string $jsonString, string|object $type): mixed
    {
        try {
            $data = json_decode($jsonString, true, 512, JSON_THROW_ON_ERROR);

            if ($type instanceof ReflectionTypeInterface || is_string($type)) {
                return $this->denormalize($data, $type);
            }

            return $this->denormalize($data, ReflectionType::parse(get_class($type)));
        } catch (\JsonException $e) {
            throw new SerializeException('Failed to decode JSON', 0, $e);
        }
    }

    public function normalize(mixed $object): mixed
    {
        if (is_array($object)) {
            return array_map(fn ($item) => $this->normalize($item), $object);
        }

        if (is_object($object)) {
            // Exception 需要手动处理（Valinor Transformer 无法覆盖内置处理）
            if ($object instanceof \Exception) {
                $data = [
                    'class' => get_class($object),
                    'message' => $object->getMessage(),
                    'code' => $object->getCode(),
                ];

                $json = json_encode($data);

                return base64_encode(false === $json ? '' : $json);
            }

            // DateTimeInterface 和 UnitEnum 使用 Valinor 内置处理
            // 使用 Array Normalizer 将对象规范化为数组
            return $this->arrayNormalizer->normalize($object);
        }

        return $object;
    }

    public function denormalize(mixed $data, string|ReflectionTypeInterface $dataType): mixed
    {
        $signature = $dataType instanceof ReflectionTypeInterface
            ? $this->typeToSignature($dataType)
            : $dataType;

        try {
            return $this->mapper->map($signature, $data);
        } catch (\Throwable $e) {
            if ($e instanceof MappingError) {
                $errorMessage = $this->getMappingErrorMessage($e);
            } else {
                $errorMessage = $e->getMessage();
            }
            throw new SerializeException('Failed to map to '.$signature.': '.$errorMessage, 0, $e);
        }
    }

    /**
     * 从 MappingError 中获取错误消息.
     */
    private function getMappingErrorMessage(MappingError $e): string
    {
        return (string) $e;
    }

    private function typeToSignature(ReflectionTypeInterface $type): string
    {
        if ($type->isArray()) {
            /**
             * @var ArrayType $type
             */
            $elementType = $type->getValueType();

            return $elementType
                ? 'list<'.$this->typeToSignature($elementType).'>'
                : 'array';
        }

        if ($type->isComposite()) {
            /**
             * @var CompositeType $type
             */
            return implode('|', array_map(
                fn ($t) => $this->typeToSignature($t),
                $type->getTypes()
            ));
        }

        return $type->getName();
    }
}
