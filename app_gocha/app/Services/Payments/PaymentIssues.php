<?php

namespace App\Services\Payments;

use App\Models\PaymentReconciliationIssue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Things the payment code could not square with Stripe, kept for a person
 * (3-14, design section 10). One row per problem however often it is seen.
 * The log line carries ids and codes only.
 */
class PaymentIssues
{
    /**
     * @param  string  $subject  what makes this problem unique (ids), hashed with the type
     * @param  array{order_id?: int|null, stripe_account_id?: string|null, stripe_object_id?: string|null}  $ids
     * @param  array<string, int|string|bool|null>  $details  ids, codes and amounts only
     */
    public function record(string $type, string $subject, array $ids = [], array $details = []): PaymentReconciliationIssue
    {
        $fingerprint = hash('sha256', $type.'|'.$subject);

        $issue = PaymentReconciliationIssue::query()->where('fingerprint', $fingerprint)->first();
        $new = false;
        if (! $issue) {
            try {
                $issue = PaymentReconciliationIssue::query()->create([
                    'type' => $type,
                    'fingerprint' => $fingerprint,
                    'order_id' => $ids['order_id'] ?? null,
                    'stripe_account_id' => $ids['stripe_account_id'] ?? null,
                    'stripe_object_id' => $ids['stripe_object_id'] ?? null,
                    'details' => $details ?: null,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);
                $new = true;
            } catch (UniqueConstraintViolationException) {
                $issue = PaymentReconciliationIssue::query()->where('fingerprint', $fingerprint)->firstOrFail();
            }
        }
        if (! $new) {
            $issue->forceFill(['last_seen_at' => now()])->save();
        }

        Log::warning('gocha.payments.issue', [
            'issue_id' => $issue->id,
            'type' => $type,
            'new' => $new,
            'order_id' => $issue->order_id,
            'stripe_account_id' => $issue->stripe_account_id,
            'stripe_object_id' => $issue->stripe_object_id,
        ]);

        return $issue;
    }
}
