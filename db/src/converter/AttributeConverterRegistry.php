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

namespace kuiper\db\converter;

use kuiper\db\DateTimeFactoryInterface;
use kuiper\reflection\ReflectionType;

class AttributeConverterRegistry
{
    /**
     * @var AttributeConverterInterface[]
     */
    private array $converters = [];

    public function get(string $name): ?AttributeConverterInterface
    {
        return $this->converters[$name] ?? null;
    }

    public function register(string $name, AttributeConverterInterface $converter): void
    {
        $this->converters[$name] = $converter;
    }

    /**
     * 构建默认转换器集合.
     *
     * 内置转换器同时注册「类型名」键（按属性类型查找）与「类名」键
     * （供 #[Convert(Converter::class)] 显式标注查找）；PrimitiveConverter
     * 依赖列类型，类名键实例在转换时按列类型解析，行为与类型名键一致。
     *
     * 传入 \$dateTimeFactory 时一并注册日期时间转换器，避免注册逻辑散落
     * 在 DbConfiguration 中导致独立调用 createDefault() 拿不到默认全集。
     */
    public static function createDefault(?DateTimeFactoryInterface $dateTimeFactory = null): self
    {
        $registry = new self();
        $boolConverter = new BoolConverter();
        $registry->register('bool', $boolConverter);
        $registry->register(BoolConverter::class, $boolConverter);
        foreach (['int', 'string', 'float'] as $typeName) {
            $type = ReflectionType::parse($typeName);
            $registry->register($type->getName(), new PrimitiveConverter($type));
        }
        // 类名键：按列类型解析，键空间与其余内置转换器保持一致
        $registry->register(PrimitiveConverter::class, new PrimitiveConverter());
        $registry->register(JsonConverter::class, new JsonConverter());
        $registry->register(JoinerConverter::class, new JoinerConverter());
        // enum 属性默认走 PhpEnumConverter，按类名键注册以允许使用者覆盖
        $registry->register(\UnitEnum::class, new PhpEnumConverter());
        if (null !== $dateTimeFactory) {
            $dateTimeConverter = new DateTimeConverter($dateTimeFactory);
            $registry->register(\DateTimeInterface::class, $dateTimeConverter);
            $registry->register(DateTimeConverter::class, $dateTimeConverter);
            $registry->register(DateConverter::class, new DateConverter($dateTimeFactory));
        }

        return $registry;
    }
}
