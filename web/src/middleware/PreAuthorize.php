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

namespace kuiper\web\middleware;

use kuiper\web\security\AclInterface;
use kuiper\web\security\PermissionEvaluator;
use kuiper\web\security\SecurityContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpUnauthorizedException;

class PreAuthorize implements MiddlewareInterface
{
    private readonly PermissionEvaluator $permissionEvaluator;

    /**
     * @var array<mixed>
     */
    private readonly array $requiredAuthorities;

    /**
     * @var array<mixed>
     */
    private readonly array $anyAuthorities;

    /**
     * @param array<mixed> $anyAuthorities
     * @param array<mixed> $requiredAuthorities
     */
    public function __construct(
        AclInterface $acl,
        array $requiredAuthorities,
        array $anyAuthorities,
    ) {
        $this->permissionEvaluator = new PermissionEvaluator($acl);
        $this->requiredAuthorities = self::fixAuthorities($requiredAuthorities);
        $this->anyAuthorities = self::fixAuthorities($anyAuthorities);
    }

    /**
     * 规范化权限数组.
     *
     * @param array<mixed> $authorities 权限数组
     *
     * @return array<int, string> 规范化后的权限字符串数组
     *
     * @throws \InvalidArgumentException 如果权限值类型无效
     */
    private static function fixAuthorities(array $authorities): array
    {
        if (empty($authorities)) {
            return [];
        }

        return array_map(static function ($authority): string {
            if ($authority instanceof \BackedEnum) {
                return (string) $authority->value;
            }

            if (is_scalar($authority)) {
                return (string) $authority;
            }

            throw new \InvalidArgumentException(sprintf('Authority must be string or BackedEnum, %s given', get_debug_type($authority)));
        }, array_filter($authorities, fn ($authority) => null !== $authority));
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = SecurityContext::getIdentity($request);

        if (null === $user) {
            throw new HttpUnauthorizedException($request);
        }
        if (!empty($this->requiredAuthorities)
            && !$this->permissionEvaluator->hasPermission($user, $this->requiredAuthorities)) {
            throw new HttpForbiddenException($request);
        }
        if (!empty($this->anyAuthorities)
            && !$this->permissionEvaluator->hasAnyPermission($user, $this->anyAuthorities)) {
            throw new HttpForbiddenException($request);
        }

        return $handler->handle($request);
    }
}
