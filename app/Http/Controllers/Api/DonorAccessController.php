<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendDonorAccessLink;
use App\Models\Donation;
use App\Services\DonorAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Cookie;
use Throwable;

class DonorAccessController extends Controller
{
    private const GENERIC_REQUEST_MESSAGE = 'Si cette adresse correspond à un don éligible, un lien d’accès sera envoyé.';

    public function requestLink(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'email' => ['required', 'email', 'max:255'],
        ])->validate();

        $donation = Donation::query()
            ->whereRaw('LOWER(donor_email) = ?', [mb_strtolower(trim($validated['email']))])
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->first();

        if ($donation) {
            try {
                SendDonorAccessLink::dispatch($donation->id)->afterCommit();
            } catch (Throwable $exception) {
                Log::error('La demande de lien d’accès donateur n’a pas pu être mise en file.', [
                    'donation_id' => $donation->id,
                    'exception' => $exception::class,
                ]);
            }
        }

        return response()->json(['message' => self::GENERIC_REQUEST_MESSAGE], 202);
    }

    public function consume(Request $request, DonorAccessService $donorAccessService): JsonResponse
    {
        $token = $request->input('token');

        if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return response()->json(['message' => 'Ce lien d’accès est invalide ou expiré.'], 401);
        }

        $result = $donorAccessService->consumeLink($token);

        if ($result === null) {
            return response()->json(['message' => 'Ce lien d’accès est invalide ou expiré.'], 401);
        }

        return response()->json([
            'authenticated' => true,
            'expires_at' => $result['session']->expires_at->toIso8601String(),
        ])->withCookie($this->donorCookie($result['token'], self::cookieLifetimeMinutes()));
    }

    public function status(Request $request, DonorAccessService $donorAccessService): JsonResponse
    {
        $session = $donorAccessService->findValidSession(
            $request->cookie(DonorAccessService::COOKIE_NAME)
        );

        if (! $session) {
            return response()->json(['authenticated' => false], 401);
        }

        return response()->json([
            'authenticated' => true,
            'expires_at' => $session->expires_at->toIso8601String(),
        ]);
    }

    public function logout(Request $request, DonorAccessService $donorAccessService): JsonResponse
    {
        $donorAccessService->revokeSession(
            $request->cookie(DonorAccessService::COOKIE_NAME)
        );

        return response()->json([], 204)->withCookie($this->donorCookie('', -1));
    }

    private function donorCookie(string $value, int $minutes): Cookie
    {
        $secure = $this->secureCookie();

        return cookie(
            DonorAccessService::COOKIE_NAME,
            $value,
            $minutes,
            '/api',
            null,
            $secure,
            true,
            false,
            $secure ? 'none' : 'lax',
        );
    }

    private function secureCookie(): bool
    {
        return app()->isProduction() || (bool) config('session.secure', false);
    }

    private static function cookieLifetimeMinutes(): int
    {
        return DonorAccessService::SESSION_LIFETIME_DAYS * 24 * 60;
    }
}
