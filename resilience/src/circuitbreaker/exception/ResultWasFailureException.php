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

namespace kuiper\resilience\circuitbreaker\exception;

use kuiper\resilience\circuitbreaker\CircuitBreaker;
use kuiper\resilience\core\ResilienceException;

/**
 * 调用正常返回，但返回结果被配置的谓词判定为失败.
 */
class ResultWasFailureException extends \Exception implements ResilienceException
{
    /**
     * ResultWasFailureException constructor.
     *
     * @param CircuitBreaker $circuitBreaker 所属熔断器
     * @param mixed          $result         被判定为失败的返回结果
     */
    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
        private readonly mixed $result,
    ) {
        parent::__construct('result is failure');
    }

    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    public function getResult(): mixed
    {
        return $this->result;
    }
}
