<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Donation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialTransparencyController extends Controller
{
    public function summary(): JsonResponse
    {
        $donations = Donation::query()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->get(['amount', 'currency', 'completed_at']);

        $revenuesByCurrency = $donations
            ->groupBy(fn (Donation $donation): string => mb_strtolower($donation->currency))
            ->map(fn ($currencyDonations): float => round(
                (float) $currencyDonations->sum(fn (Donation $donation): float => (float) $donation->amount),
                2
            ))
            ->sortKeys()
            ->all();

        $isSingleCurrency = count($revenuesByCurrency) <= 1;
        $totalRevenues = $isSingleCurrency
            ? (float) array_sum($revenuesByCurrency)
            : 0.0;

        $chartData = $donations
            ->groupBy(fn (Donation $donation): string => $donation->completed_at->format('Y-m'))
            ->sortKeys()
            ->map(function ($periodDonations, string $period) use ($isSingleCurrency): array {
                $periodRevenueByCurrency = $periodDonations
                    ->groupBy(fn (Donation $donation): string => mb_strtolower($donation->currency))
                    ->map(fn ($currencyDonations): float => round(
                        (float) $currencyDonations->sum(fn (Donation $donation): float => (float) $donation->amount),
                        2
                    ))
                    ->sortKeys()
                    ->all();

                $revenues = count($periodRevenueByCurrency) <= 1
                    ? (float) array_sum($periodRevenueByCurrency)
                    : 0.0;

                return [
                    'period' => $period,
                    'revenues' => $revenues,
                    'expenses' => 0.0,
                    'balance' => $isSingleCurrency ? $revenues : 0.0,
                    'revenues_by_currency' => $periodRevenueByCurrency,
                ];
            })
            ->values()
            ->all();

        $lastDonation = Donation::query()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->latest('completed_at')
            ->first(['completed_at']);

        return response()->json([
            'total_revenues' => $totalRevenues,
            'total_expenses' => 0.0,
            'balance' => $totalRevenues,
            'transaction_count' => $donations->count(),
            'last_updated' => $lastDonation?->completed_at?->toIso8601String(),
            'chart_data' => $chartData,
            'currencies' => array_keys($revenuesByCurrency),
            'total_revenues_by_currency' => $revenuesByCurrency,
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $filter = $request->string('filter')->toString();
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);

        $donations = Donation::query()
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->select([
                'id',
                'donor_name',
                'amount',
                'currency',
                'completed_at',
            ])
            ->when($filter === 'income', fn ($query) => $query)
            ->when($filter === 'expense', fn ($query) => $query->whereRaw('1 = 0'))
            ->when(! in_array($filter, ['all', 'income', 'expense', ''], true), fn ($query) => $query)
            ->latest('completed_at')
            ->paginate($perPage);

        $donations->through(fn (Donation $donation): array => [
            'id' => $donation->id,
            'type' => 'income',
            'description' => 'Don',
            'amount' => (float) $donation->amount,
            'currency' => mb_strtolower($donation->currency),
            'date' => $donation->completed_at->toIso8601String(),
        ]);

        return response()->json($donations);
    }
}
