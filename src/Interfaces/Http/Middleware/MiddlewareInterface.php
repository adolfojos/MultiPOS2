<?php

declare(strict_types=1);

namespace MultiPOS\Interfaces\Http\Middleware;

use MultiPOS\Interfaces\Http\Request;
use MultiPOS\Interfaces\Http\Response;

interface MiddlewareInterface
{
    /**
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response;
}
