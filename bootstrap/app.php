<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind nginx (reverse-proxy to Octane) and Cloudflare, the real
        // client IP + HTTPS scheme arrive in X-Forwarded-* / CF-Connecting-IP.
        // Without trusting the proxy, Laravel sees 127.0.0.1 + http, which
        // breaks secure-cookie emission, CSRF, redirect URLs (login redirect
        // loop) and audit-log client IPs. nginx restores the true IP via
        // set_real_ip_from (Cloudflare ranges) so trusting all forwarded
        // headers from the local proxy is safe here.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
