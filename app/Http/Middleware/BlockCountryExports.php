<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class BlockCountryExports
{
    public function handle(Request $request, Closure $next): never
    {
        // Remove this block only after the Countries export report is approved.
        abort(403);
    }
}
