<?php

namespace App\Http\Middleware;

use App\Services\DonorAccessService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDonorAccess
{
    public function __construct(private DonorAccessService $donorAccessService) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $this->donorAccessService->findValidSession(
            $request->cookie(DonorAccessService::COOKIE_NAME)
        );

        if (! $session) {
            return response()->json(['message' => 'Authentification donateur requise.'], 401);
        }

        return $next($request);
    }
}
