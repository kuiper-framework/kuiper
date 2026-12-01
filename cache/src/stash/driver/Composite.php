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

namespace kuiper\cache\stash\driver;

use kuiper\cache\stash\DriverInterface;
use kuiper\cache\stash\InvalidArgumentException;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;

class Composite extends AbstractDriver implements LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * @var DriverInterface[]
     */
    private array $drivers;

    /**
     * @param array<mixed> $options
     */
    protected function setOptions(array $options = []): void
    {
        if (!isset($options['drivers'])) {
            throw new InvalidArgumentException('One or more secondary drivers are required.');
        }

        if (!is_array($options['drivers'])) {
            throw new InvalidArgumentException('Drivers option requires an array.');
        }

        if (count($options['drivers']) < 1) {
            throw new InvalidArgumentException('One or more secondary drivers are required.');
        }

        $this->drivers = [];
        foreach ($options['drivers'] as $driver) {
            if (!$driver instanceof DriverInterface) {
                continue;
            }
            $this->drivers[] = $driver;
        }

        if (count($this->drivers) < 1) {
            throw new InvalidArgumentException('None of the secondary drivers can be enabled.');
        }
    }

    public function getData(string $key): array
    {
        $failedDrivers = [];
        foreach ($this->drivers as $driver) {
            $data = $driver->getData($key);
            if (!empty($data)) {
                // 同步到失败的驱动
                foreach (array_reverse($failedDrivers) as $failedDriver) {
                    $expiration = $data['expiration'] ?? null;
                    if (!is_numeric($expiration)) {
                        // 无法确定源条目的过期时间：不同步，
                        // 避免写回一个立即过期（time()）的条目
                        continue;
                    }
                    try {
                        $failedDriver->storeData($key, $data['data'], (int) $expiration);
                    } catch (\Throwable $e) {
                        // 记录日志但不中断，允许部分同步失败
                        if ($this->logger) {
                            $this->logger->warning('Failed to sync cache item to secondary driver', [
                                'key' => $key,
                                'driver' => $failedDriver::class,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }

                return $data;
            }
            $failedDrivers[] = $driver;
        }

        return [];
    }

    public function storeData(string $key, mixed $data, int $expiration): bool
    {
        return $this->actOnAll('storeData', [$key, $data, $expiration]);
    }

    public function delete(string $key): bool
    {
        $return = true;
        foreach (array_reverse($this->drivers) as $driver) {
            $return = $driver->delete($key) && $return;
        }

        return $return;
    }

    public function clear(?string $key = null): bool
    {
        return $this->actOnAll('clear', [$key]);
    }

    public function purge(): bool
    {
        return $this->actOnAll('purge');
    }

    /**
     * This function runs the suggested action on all drivers in the reverse order, passing arguments when called for.
     *
     * @param string       $action purge|clear|storeData
     * @param array<mixed> $args
     *
     * @return bool
     */
    protected function actOnAll(string $action, array $args = [])
    {
        $drivers = array_reverse($this->drivers);
        /* @var DriverInterface[] $drivers */

        $return = true;
        $results = false;
        foreach ($drivers as $driver) {
            switch ($action) {
                case 'purge':
                    $results = $driver->purge();
                    break;
                case 'clear':
                    $clearKey = $args[0] ?? null;
                    $results = $driver->clear(is_string($clearKey) || null === $clearKey ? $clearKey : null);
                    break;
                case 'storeData':
                    $storeKey = $args[0] ?? null;
                    $expiration = $args[2] ?? null;
                    $results = is_string($storeKey)
                        && $driver->storeData($storeKey, $args[1] ?? null, is_numeric($expiration) ? (int) $expiration : time());
                    break;
            }
            $return = $return && $results;
        }

        return $return;
    }
}
