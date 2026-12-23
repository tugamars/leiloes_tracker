<?php

namespace App\Read;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = config('leiloes.api_key');

        abort_unless(is_string($key) && $key !== '' && hash_equals($key, $request->header('X-API-Key', '')), 401);

        return $next($request);
    }
}
