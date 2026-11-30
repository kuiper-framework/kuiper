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
 * DateTime Converter for Valinor Mapper.
 *
 * Transforms RFC3339 strings or arrays to DateTime objects.
 */
class DateTimeConverter
{
    /**
     * @param \DateTimeInterface|\DateTime|\DateTimeImmutable|string|array $value
     * @param array<mixed>                                                 $value
     */
    public function __invoke(mixed $value, callable $next): mixed
    {
        // 如果已经是 DateTimeInterface，直接返回
        if ($value instanceof \DateTimeInterface) {
            return $value;
        }

        // 如果是字符串，尝试解析为 DateTime
        if (is_string($value)) {
            return $this->parseDateTimeString($value);
        }

        // 如果是数组，尝试解析
        if (is_array($value)) {
            return $this->parseDateTimeArray($value);
        }

        return $next($value);
    }

    private function parseDateTimeString(string $value): \DateTimeInterface
    {
        // 尝试解析为 DateTimeImmutable
        $dateTime = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $value);
        if (false !== $dateTime) {
            return $dateTime;
        }

        // 尝试使用 DateTimeImmutable 构造函数解析
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Invalid date string: '.$value);
        }
    }

    /**
     * @param array<mixed> $value
     */
    private function parseDateTimeArray(array $value): \DateTimeInterface
    {
        if (isset($value['date'], $value['timezone']) && is_string($value['timezone']) && is_string($value['date'])) {
            $dateTimeClass = \DateTimeImmutable::class;

            return new $dateTimeClass($value['date'], new \DateTimeZone($value['timezone']));
        }

        // 尝试直接解析
        $dateString = json_encode($value);
        throw new \InvalidArgumentException('Invalid date array: '.$dateString);
    }
}
