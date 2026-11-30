<?php

declare(strict_types=1);

namespace kuiper\logger\processor;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class JsonUnescapeUnicode implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        $result = preg_replace_callback('/\\\\u[0-9a-f]{4}/i', static function (array $matches): string {
            $str = '"'.$matches[0].'"';
            try {
                $decoded = json_decode($str, false, 512, JSON_THROW_ON_ERROR);

                return is_string($decoded) ? $decoded : $matches[0];
            } catch (\JsonException $e) {
                return $matches[0];
            }
        }, $record->message);

        return $record->with(message: $result);
    }
}
