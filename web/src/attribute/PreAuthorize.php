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

namespace kuiper\web\attribute;

use kuiper\web\middleware\AbstractMiddlewareFactory;
use kuiper\web\middleware\PreAuthorize as PreAuthorizeMiddleware;
use kuiper\web\security\AclInterface;
use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
class PreAuthorize extends AbstractMiddlewareFactory
{
    /**
     * @param string[]|\BackedEnum[] $requiredAuthorities
     * @param string[]|\BackedEnum[] $anyAuthorities
     */
    public function __construct(
        private readonly array $requiredAuthorities,
        private readonly array $anyAuthorities = [],
    ) {
        parent::__construct();
    }

    /**
     * {@inheritdoc}
     */
    public function create(ContainerInterface $container): MiddlewareInterface
    {
        $acl = $container->get(AclInterface::class);
        // PSR-11 的 get() 返回 mixed，instanceof 是静态类型收窄（非运行时防御）
        if (!$acl instanceof AclInterface) {
            throw new \RuntimeException('AclInterface is not available');
        }

        return new PreAuthorizeMiddleware($acl, $this->requiredAuthorities, $this->anyAuthorities);
    }
}
