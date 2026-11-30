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

namespace kuiper\web\logging;

use kuiper\helper\Arrays;

class JsonFormatter implements LogFormatterInterface
{
    use LogFormatterTrait;
    public const MAIN = ['remote_addr', 'remote_user', 'time_local', 'request', 'status', 'body_bytes_sent', 'http_referer',
        'http_user_agent', 'http_x_forwarded_for', 'request_time', 'extra', ];

    /**
     * @param array<string> $fieldNames
     * @param array<mixed>  $extra
     */
    public function __construct(
        /** @var array<string> */
        private readonly array $fieldNames = self::MAIN,
        array $extra = ['query', 'body', 'pid'],
        string|DateFormatterInterface $dateFormat = 'Y-m-d\TH:i:s.v',
    ) {
        $this->setExtra($extra);
        $this->dateFormatter = self::createDateFormatter($dateFormat);
        $this->initializeDefaultFields($this->fieldNames);
    }

    /**
     * @return array<mixed>
     */
    public function getFields(): array
    {
        return $this->fieldNames;
    }

    /**
     * {@inheritDoc}
     */
    public function format(LogContextInterface $context): array
    {
        $messageContext = $this->createLogRecord($context);

        return [self::jsonEncode(Arrays::select($messageContext, $this->fieldNames))];
    }

    /**
     * @param array<mixed> $fields
     */
    public static function jsonEncode(array $fields): string
    {
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (false === $json) {
            unset($fields['extra']);
            $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (false === $json) {
                $json = '';
            }
        }

        return $json;
    }
}
