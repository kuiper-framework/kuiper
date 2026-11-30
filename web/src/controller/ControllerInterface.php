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

namespace kuiper\web\controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

interface ControllerInterface
{
    /**
     * Initialize controller.
     * if return ResponseInterface, stop execute action and return the response.
     *
     * @return ResponseInterface|void|null
     */
    public function initialize();

    /**
     * Sets request.
     *
     * @param ServerRequestInterface $request
     *
     * @return static
     */
    public function withRequest(ServerRequestInterface $request): static;

    /**
     * Sets response.
     *
     * @param ResponseInterface $response
     *
     * @return static
     */
    public function withResponse(ResponseInterface $response): static;

    /**
     * Gets the response.
     */
    public function getResponse(): ResponseInterface;
}
