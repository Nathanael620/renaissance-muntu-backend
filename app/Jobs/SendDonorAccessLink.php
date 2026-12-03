<?php

namespace App\Jobs;

use App\Mail\DonorAccessMail;
use App\Models\Donation;
use App\Services\DonorAccessService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendDonorAccessLink implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public int $donationId) {}

    public function handle(DonorAccessService $donorAccessService): void
    {
        $donation = Donation::query()->find($this->donationId);

        if (! $donation || $donation->status !== 'completed' || $donation->completed_at === null) {
            return;
        }

        $donorAccessService->assertMailTransportDoesNotLog();
        $link = $donorAccessService->issueLink($donation);
        Mail::to($donation->donor_email)->send(new DonorAccessMail($link['url']));
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('L’envoi du lien d’accès donateur a échoué.', [
            'donation_id' => $this->donationId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
