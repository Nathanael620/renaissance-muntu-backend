<?php

namespace App\Services;

use App\Models\Donation;
use App\Models\DonorAccessLink;
use App\Models\DonorAccessSession;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DonorAccessService
{
    public const COOKIE_NAME = 'donor_access_session';

    public const LINK_LIFETIME_HOURS = 24;

    public const SESSION_LIFETIME_DAYS = 7;

    /**
     * @return array{token: string, url: string}
     */
    public function issueLink(Donation $donation): array
    {
        return DB::transaction(function () use ($donation): array {
            $lockedDonation = Donation::query()
                ->lockForUpdate()
                ->find($donation->id);

            if (! $lockedDonation || ! $this->isCompleted($lockedDonation)) {
                throw new RuntimeException('An access link requires a completed donation.');
            }

            $now = now();
            DonorAccessLink::query()
                ->where('donation_id', $lockedDonation->id)
                ->whereNull('consumed_at')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', $now)
                ->update([
                    'revoked_at' => $now,
                    'updated_at' => $now,
                ]);

            $token = bin2hex(random_bytes(32));
            DonorAccessLink::query()->create([
                'donation_id' => $lockedDonation->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $now->copy()->addHours(self::LINK_LIFETIME_HOURS),
            ]);

            return [
                'token' => $token,
                'url' => $this->accessUrl($token),
            ];
        });
    }

    /**
     * @return array{session: DonorAccessSession, token: string}|null
     */
    public function consumeLink(string $token): ?array
    {
        return DB::transaction(function () use ($token): ?array {
            $link = DonorAccessLink::query()
                ->where('token_hash', hash('sha256', $token))
                ->lockForUpdate()
                ->first();

            if (! $link
                || $link->consumed_at !== null
                || $link->revoked_at !== null
                || $link->expires_at->isPast()) {
                return null;
            }

            $donation = Donation::query()
                ->lockForUpdate()
                ->find($link->donation_id);

            if (! $donation || ! $this->isCompleted($donation)) {
                return null;
            }

            $now = now();
            $sessionToken = bin2hex(random_bytes(32));
            $link->update(['consumed_at' => $now]);
            $session = DonorAccessSession::query()->create([
                'donation_id' => $donation->id,
                'token_hash' => hash('sha256', $sessionToken),
                'expires_at' => $now->copy()->addDays(self::SESSION_LIFETIME_DAYS),
            ]);

            return [
                'session' => $session,
                'token' => $sessionToken,
            ];
        });
    }

    public function findValidSession(?string $token): ?DonorAccessSession
    {
        if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }

        $session = DonorAccessSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $session || ! $this->hasCurrentEligibility($session->donation_id)) {
            return null;
        }

        $session->update(['last_used_at' => now()]);

        return $session;
    }

    public function revokeSession(?string $token): void
    {
        if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return;
        }

        DonorAccessSession::query()
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function hasCompletedDonationForEmail(string $email): bool
    {
        return Donation::query()
            ->whereRaw('LOWER(donor_email) = ?', [mb_strtolower(trim($email))])
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->exists();
    }

    public function assertMailTransportDoesNotLog(): void
    {
        $mailer = (string) config('mail.default');

        if ($this->usesLogTransport($mailer)) {
            throw new RuntimeException('Donor access links cannot be sent through a log mail transport.');
        }
    }

    private function hasCurrentEligibility(int $donationId): bool
    {
        $email = Donation::query()->whereKey($donationId)->value('donor_email');

        return is_string($email)
            && $email !== ''
            && $this->hasCompletedDonationForEmail($email);
    }

    private function isCompleted(Donation $donation): bool
    {
        return $donation->status === 'completed' && $donation->completed_at !== null;
    }

    private function accessUrl(string $token): string
    {
        $frontendUrl = rtrim((string) config('donation.donor_access_frontend_url'), '/');
        $parsedUrl = parse_url($frontendUrl);

        if (! is_array($parsedUrl)
            || ! in_array($parsedUrl['scheme'] ?? null, ['http', 'https'], true)
            || blank($parsedUrl['host'] ?? null)
            || str_contains($frontendUrl, ',')
            || isset($parsedUrl['user'])
            || isset($parsedUrl['pass'])
            || isset($parsedUrl['query'])
            || isset($parsedUrl['fragment'])) {
            throw new RuntimeException('A single donor access frontend URL must be configured.');
        }

        return $frontendUrl.'/notre-equipe#donor-access-token='.rawurlencode($token);
    }

    /**
     * @param  array<int, string>  $visited
     */
    private function usesLogTransport(string $mailer, array $visited = []): bool
    {
        if (in_array($mailer, $visited, true)) {
            return false;
        }

        $visited[] = $mailer;
        $configuration = config('mail.mailers.'.$mailer, []);

        if (($configuration['transport'] ?? null) === 'log') {
            return true;
        }

        foreach ($configuration['mailers'] ?? [] as $nestedMailer) {
            if (is_string($nestedMailer) && $this->usesLogTransport($nestedMailer, $visited)) {
                return true;
            }
        }

        return false;
    }
}
