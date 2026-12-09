<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\StripeWebhookEvent;
use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Webhook;

class WebhookController extends Controller
{
    public function handleStripe(Request $request)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $endpointSecret = config('services.stripe.webhook_secret');

        if (empty($endpointSecret)) {
            Log::error('Stripe webhook secret is not configured.');

            return response()->json(['error' => 'Stripe webhook secret is not configured'], 500);
        }

        if (empty($sigHeader)) {
            return response()->json(['error' => 'Missing Stripe-Signature header'], 400);
        }

        try {
            $event = Webhook::constructEvent($payload, $sigHeader, $endpointSecret);
        } catch (\UnexpectedValueException $e) {
            return response()->json(['error' => 'Invalid payload'], 400);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            return response()->json(['error' => 'Invalid signature'], 400);
        }

        $eventId = (string) ($event->id ?? '');
        $eventType = (string) ($event->type ?? '');

        if ($eventId === '') {
            return response()->json(['error' => 'Missing Stripe event ID'], 400);
        }

        Log::info("Stripe Webhook Event Received: {$eventType} ({$eventId})");

        $invoiceId = null;
        $amountPaidCents = 0;
        $currency = '';
        $paymentIntentId = null;
        $transactionRef = '';

        if ($eventType === 'checkout.session.completed') {
            $session = $event->data->object;
            if (($session->payment_status ?? null) !== 'paid') {
                return response()->json(['success' => true, 'ignored' => 'session_not_paid']);
            }

            $invoiceId = $session->metadata->invoice_id ?? null;
            $amountPaidCents = (int) ($session->amount_total ?? 0);
            $currency = strtolower((string) ($session->currency ?? ''));
            $paymentIntentId = is_string($session->payment_intent ?? null) && $session->payment_intent !== ''
                ? $session->payment_intent
                : null;
            $transactionRef = $paymentIntentId ?: (string) ($session->id ?? '');
        } elseif ($eventType === 'payment_intent.succeeded') {
            $paymentIntent = $event->data->object;
            $invoiceId = $paymentIntent->metadata->invoice_id ?? null;
            $amountPaidCents = (int) ($paymentIntent->amount_received ?? $paymentIntent->amount ?? 0);
            $currency = strtolower((string) ($paymentIntent->currency ?? ''));
            $paymentIntentId = is_string($paymentIntent->id ?? null) && $paymentIntent->id !== ''
                ? $paymentIntent->id
                : null;
            $transactionRef = (string) ($paymentIntentId ?? '');
        } else {
            return response()->json(['success' => true, 'ignored' => 'unhandled_event_type']);
        }

        $expectedCurrency = strtolower((string) config('services.stripe.currency', 'usd'));

        if (
            !is_numeric($invoiceId) ||
            (int) $invoiceId <= 0 ||
            $amountPaidCents <= 0 ||
            $currency !== $expectedCurrency ||
            $transactionRef === ''
        ) {
            Log::warning('Rejected malformed or invalid Stripe payment payload.', [
                'event_id' => $eventId,
                'event_type' => $eventType,
                'invoice_id' => $invoiceId,
                'amount_cents' => $amountPaidCents,
                'currency' => $currency,
            ]);

            return response()->json(['error' => 'Invalid payment event attributes'], 400);
        }

        $result = $this->processPaidInvoice(
            $eventId,
            $eventType,
            (int) $invoiceId,
            $amountPaidCents,
            $paymentIntentId,
            $transactionRef
        );

        if ($result === 'duplicate') {
            return response()->json(['success' => true, 'duplicate' => true]);
        }

        if ($result === 'amount_mismatch') {
            return response()->json(['error' => 'Payment amount discrepancy detected'], 422);
        }

        return response()->json(['success' => true]);
    }

    protected function processPaidInvoice(
        string $eventId,
        string $eventType,
        int $invoiceId,
        int $amountPaidCents,
        ?string $paymentIntentId,
        string $transactionRef
    ): string {
        return DB::transaction(function () use (
            $eventId,
            $eventType,
            $invoiceId,
            $amountPaidCents,
            $paymentIntentId,
            $transactionRef
        ) {
            if ($this->isDuplicateWebhook($eventId, $paymentIntentId, $transactionRef)) {
                Log::info("Duplicate Stripe webhook ignored: {$eventId}");

                return 'duplicate';
            }

            $invoice = Invoice::with('fee')->where('id', $invoiceId)->lockForUpdate()->firstOrFail();

            try {
                StripeWebhookEvent::create([
                    'event_id' => $eventId,
                    'payment_intent_id' => $paymentIntentId,
                    'event_type' => $eventType,
                    'invoice_id' => $invoice->id,
                    'processed_at' => Carbon::now(),
                ]);
            } catch (QueryException $e) {
                Log::info("Concurrent duplicate Stripe webhook ignored: {$eventId}");

                return 'duplicate';
            }

            $baseAmount = $invoice->fee ? (float) $invoice->fee->amount : (float) $invoice->amount;
            $netInvoiceAmount = max(0, round($baseAmount - (float) $invoice->discount, 2));
            $alreadyPaid = (float) $invoice->payments()->sum('amount_paid');
            $remaining = max(0, round($netInvoiceAmount - $alreadyPaid, 2));

            if ($invoice->status === 'paid' || $remaining <= 0) {
                Log::warning("Stripe webhook received for already-settled Invoice ID {$invoice->id}; skipping credit.");

                return 'duplicate';
            }

            $amountPaid = round($amountPaidCents / 100, 2);

            if ($amountPaid > $remaining + 0.01) {
                Log::error('Stripe webhook amount exceeds server-calculated remaining balance.', [
                    'event_id' => $eventId,
                    'invoice_id' => $invoice->id,
                    'stripe_amount' => $amountPaid,
                    'remaining_balance' => $remaining,
                ]);

                return 'amount_mismatch';
            }

            $creditedAmount = min($amountPaid, $remaining);

            Payment::create([
                'invoice_id' => $invoice->id,
                'amount_paid' => $creditedAmount,
                'payment_method' => 'Stripe Checkout',
                'transaction_reference' => $transactionRef,
                'payment_date' => Carbon::now(),
            ]);

            Log::info("Payment of \${$creditedAmount} recorded for Invoice ID: {$invoice->id} via Stripe webhook.");

            $newPaidTotal = round($alreadyPaid + $creditedAmount, 2);

            if ($newPaidTotal >= $netInvoiceAmount - 0.005) {
                $invoice->update(['status' => 'paid']);
            } else {
                $invoice->update(['status' => 'partially_paid']);
            }

            $student = Student::with('user')->where('id', $invoice->student_id)->lockForUpdate()->first();
            if ($student && $invoice->status === 'paid' && in_array($student->status, ['applicant', 'inquiry'], true)) {
                $generatedId = $this->generateNextStudentId();

                $student->update([
                    'status' => 'enrolled',
                    'student_id' => $generatedId,
                ]);

                $studentName = $student->user ? $student->user->name : "Student #{$student->id}";
                Log::info("Workflow Automation triggered: Onboarded student {$studentName} with Assigned ID: {$generatedId}");
            }

            return 'processed';
        });
    }

    private function isDuplicateWebhook(string $eventId, ?string $paymentIntentId, string $transactionRef): bool
    {
        if (StripeWebhookEvent::where('event_id', $eventId)->exists()) {
            return true;
        }

        if ($paymentIntentId !== null && StripeWebhookEvent::where('payment_intent_id', $paymentIntentId)->exists()) {
            return true;
        }

        return Payment::where('transaction_reference', $transactionRef)->exists();
    }

    private function generateNextStudentId(): string
    {
        $year = date('Y');
        $prefix = "STU-{$year}-";

        $latest = Student::where('student_id', 'like', $prefix . '%')
            ->orderByDesc('student_id')
            ->value('student_id');

        $nextSeq = 1;
        if ($latest && preg_match('/^STU-\d{4}-(\d+)$/', $latest, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
