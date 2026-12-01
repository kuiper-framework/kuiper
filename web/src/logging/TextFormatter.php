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

class TextFormatter implements LogFormatterInterface
{
    use LogFormatterTrait;

    public const MAIN = '$remote_addr - $remote_user [$time_local] "$request" $status $body_bytes_sent "$http_referer" '
        .'"$http_user_agent" "$http_x_forwarded_for" rt=$request_time';

    /**
     * @var string|callable
     */
    private $template;

    /**
     * TextFormatter constructor.
     *
     * @param string|callable               $template
     * @param string[]                      $extra       放到 extra 中变量，可选值 query, body, jwt, cookies, headers, header.{name}.
     * @param string|DateFormatterInterface $dateFormat
     * @param int                           $maxBodySize 请求体最大记录字节数，防止日志过大，默认 4KB
     */
    public function __construct(
        string|callable $template = self::MAIN,
        array $extra = ['query', 'body'],
        string|DateFormatterInterface $dateFormat = 'd/M/Y:H:i:s O',
        int $maxBodySize = 4096,
    ) {
        $this->template = $template;
        $this->setExtra($extra);
        $this->dateFormatter = self::createDateFormatter($dateFormat);
        $this->bodyMaxSize = $maxBodySize;
        $this->initializeDefaultFields();
    }

    /**
     * {@inheritDoc}
     */
    public function format(LogContextInterface $context): array
    {
        $messageContext = $this->createLogRecord($context);
        if (is_string($this->template)) {
            return [\strtr($this->template, Arrays::mapKeys($messageContext, static function ($key) {
                return '$'.$key;
            })), $messageContext['extra'] ?? []];
        }

        return (array) call_user_func($this->template, $messageContext);
    }
}
