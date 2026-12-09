<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Fee;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentParent;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class FinanceController extends Controller
{
    /**
     * Ensure the authenticated user is authorized to access or pay the given invoice.
     */
    protected function authorizeInvoiceAccess(Invoice $invoice): void
    {
        $user = auth()->user();

        if (!$user) {
            abort(401);
        }

        if ($user->role === 'admin') {
            return;
        }

        if ($user->role === 'student') {
            $invoice->loadMissing('student');
            if ($invoice->student && (int) $invoice->student->user_id === (int) $user->id) {
                return;
            }
        }

        if ($user->role === 'parent') {
            $isLinkedChild = StudentParent::where('user_id', $user->id)
                ->where('student_id', $invoice->student_id)
                ->exists();

            if ($isLinkedChild) {
                return;
            }
        }

        abort(403, 'Forbidden: You are not authorized to access this financial record.');
    }

    /**
     * Compute authoritative remaining balance for an invoice from server-side fee/invoice records.
     */
    protected function calculateServerRemainingBalance(Invoice $invoice): array
    {
        $invoice->loadMissing('fee');
        $baseAmount = $invoice->fee ? (float) $invoice->fee->amount : (float) $invoice->amount;
        $netAmount = max(0, round($baseAmount - (float) $invoice->discount, 2));
        $alreadyPaid = (float) $invoice->payments()->sum('amount_paid');
        $remaining = max(0, round($netAmount - $alreadyPaid, 2));

        return [
            'net' => $netAmount,
            'already_paid' => $alreadyPaid,
            'remaining' => $remaining,
        ];
    }

    /**
     * Generate next unique sequential Student ID (STU-YYYY-XXXX).
     */
    protected function generateNextStudentId(): string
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

    /**
     * Get financial status statistics and invoices scoped to the caller's role.
     */
    public function getFinancialDashboard()
    {
        $user = auth()->user();

        if ($user->role === 'admin') {
            $invoices = Invoice::with(['student.user', 'fee', 'payments'])->get();

            $totalBilled = (float) Invoice::sum('amount');
            $totalDiscounts = (float) Invoice::sum('discount');
            $netBilled = $totalBilled - $totalDiscounts;

            $totalPaid = (float) Payment::sum('amount_paid');
            $outstanding = $netBilled - $totalPaid;

            $revenueTrend = Payment::select(
                DB::raw('DATE(payment_date) as date'),
                DB::raw('SUM(amount_paid) as revenue')
            )
                ->groupBy('date')
                ->orderBy('date', 'asc')
                ->get();

            $fees = Fee::all();

            return response()->json([
                'metrics' => [
                    'total_billed' => round($netBilled, 2),
                    'total_paid' => round($totalPaid, 2),
                    'outstanding' => round(max(0, $outstanding), 2),
                ],
                'invoices' => $invoices,
                'revenue_trend' => $revenueTrend,
                'fees' => $fees,
            ]);
        }

        if ($user->role === 'student') {
            $studentId = Student::where('user_id', $user->id)->value('id');
            $studentIds = $studentId ? [$studentId] : [];
        } elseif ($user->role === 'parent') {
            $studentIds = StudentParent::where('user_id', $user->id)->pluck('student_id')->all();
        } else {
            abort(403, 'Forbidden: Insufficient permissions.');
        }

        $invoices = empty($studentIds)
            ? collect()
            : Invoice::with(['student.user', 'fee', 'payments'])->whereIn('student_id', $studentIds)->get();

        $netBilled = $invoices->sum(fn ($inv) => max(0, (float) $inv->amount - (float) $inv->discount));
        $totalPaid = $invoices->sum(fn ($inv) => (float) $inv->payments->sum('amount_paid'));
        $outstanding = max(0, $netBilled - $totalPaid);

        return response()->json([
            'metrics' => [
                'total_billed' => round($netBilled, 2),
                'total_paid' => round($totalPaid, 2),
                'outstanding' => round($outstanding, 2),
            ],
            'invoices' => $invoices,
            'revenue_trend' => [],
            'fees' => [],
        ]);
    }

    /**
     * Process Sandbox card payment (available only in local/testing or when explicitly enabled).
     */
    public function processSandboxPayment(Request $request)
    {
        if (!app()->environment(['local', 'testing']) && !config('services.stripe.allow_sandbox_payments')) {
            return response()->json([
                'error' => true,
                'message' => 'Sandbox payments are disabled in this environment.',
            ], 403);
        }

        $request->validate([
            'invoice_id' => 'required|integer|exists:invoices,id',
            'amount_paid' => 'nullable|numeric|min:0.01',
            'payment_method' => 'required|string|max:64',
            'card_number' => 'nullable|string|min:16|max:19',
        ]);

        return DB::transaction(function () use ($request) {
            $invoice = Invoice::with(['student.user', 'fee'])
                ->where('id', $request->invoice_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->authorizeInvoiceAccess($invoice);

            $balances = $this->calculateServerRemainingBalance($invoice);
            $netInvoiceAmount = $balances['net'];
            $alreadyPaid = $balances['already_paid'];
            $remaining = $balances['remaining'];

            if ($invoice->status === 'paid' || $remaining <= 0) {
                return response()->json([
                    'error' => true,
                    'message' => 'Invoice is already paid.',
                ], 422);
            }

            if ($request->filled('amount_paid') && abs((float) $request->amount_paid - $remaining) > 0.01) {
                return response()->json([
                    'error' => true,
                    'message' => 'Payment amount must match the server-calculated remaining balance of $' . number_class_format($remaining) . '.',
                ], 422);
            }

            $amountToPay = $remaining;

            $ref = 'TXN-SANDBOX-' . strtoupper(bin2hex(random_bytes(4)));
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'amount_paid' => $amountToPay,
                'payment_method' => $request->payment_method,
                'transaction_reference' => $ref,
                'payment_date' => Carbon::now(),
            ]);

            try {
                AuditLog::create([
                    'user_id' => auth()->id(),
                    'action' => 'processed_payment',
                    'auditable_type' => Payment::class,
                    'auditable_id' => $payment->id,
                    'old_values' => null,
                    'new_values' => $payment->toArray(),
                    'ip_address' => $request->ip(),
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to log payment audit log: ' . $e->getMessage());
            }

            $newPaidTotal = round($alreadyPaid + $amountToPay, 2);
            if ($newPaidTotal >= $netInvoiceAmount - 0.005) {
                $invoice->update(['status' => 'paid']);
            } else {
                $invoice->update(['status' => 'partially_paid']);
            }

            $workflowTriggered = false;
            $generatedId = null;
            $student = Student::with('user')->where('id', $invoice->student_id)->lockForUpdate()->first();

            if ($student && $invoice->status === 'paid' && in_array($student->status, ['applicant', 'inquiry'], true)) {
                $generatedId = $this->generateNextStudentId();

                $student->update([
                    'status' => 'enrolled',
                    'student_id' => $generatedId,
                ]);

                $workflowTriggered = true;
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment processed successfully in Sandbox.',
                'payment' => $payment,
                'invoice_status' => $invoice->status,
                'workflow' => [
                    'triggered' => $workflowTriggered,
                    'status' => $student?->status,
                    'student_id' => $generatedId,
                    'student_name' => $student?->user?->name,
                ],
            ]);
        });
    }

    /**
     * Create custom fee category bill for all students of a course batch.
     */
    public function generateBatchBilling(Request $request)
    {
        $request->validate([
            'fee_id' => 'required|exists:fees,id',
            'student_ids' => 'required|array',
            'student_ids.*' => 'required|exists:students,id',
        ]);

        \App\Jobs\GenerateStudentBilling::dispatch(
            intval($request->fee_id),
            $request->student_ids
        );

        return response()->json([
            'success' => true,
            'message' => 'Batch invoice generation has been queued in the background.',
        ]);
    }

    /**
     * Generate and download a PDF invoice.
     */
    public function downloadInvoicePdf(Request $request, $id)
    {
        $invoice = Invoice::with(['student.user', 'fee'])->findOrFail($id);
        $this->authorizeInvoiceAccess($invoice);

        try {
            AuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'downloaded_invoice',
                'auditable_type' => Invoice::class,
                'auditable_id' => $invoice->id,
                'old_values' => null,
                'new_values' => [
                    'student_name' => $invoice->student->user->name,
                    'fee_category' => $invoice->fee->name,
                    'net_amount' => $invoice->amount - $invoice->discount,
                    'status' => $invoice->status,
                ],
                'ip_address' => $request->ip(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log invoice download audit: ' . $e->getMessage());
        }

        $data = [
            'invoice' => $invoice,
            'netCost' => $invoice->amount - $invoice->discount,
            'dateOfIssue' => Carbon::now()->format('F d, Y'),
        ];

        $pdf = Pdf::loadView('pdf.invoice', $data);

        return $pdf->stream("Invoice_{$invoice->id}.pdf");
    }

    /**
     * Generate and download a PDF payment receipt.
     */
    public function downloadReceiptPdf(Request $request, $id)
    {
        $payment = Payment::with(['invoice.student.user', 'invoice.fee'])->findOrFail($id);
        $this->authorizeInvoiceAccess($payment->invoice);

        try {
            AuditLog::create([
                'user_id' => auth()->id(),
                'action' => 'downloaded_receipt',
                'auditable_type' => Payment::class,
                'auditable_id' => $payment->id,
                'old_values' => null,
                'new_values' => [
                    'student_name' => $payment->invoice->student->user->name,
                    'fee_category' => $payment->invoice->fee->name,
                    'amount_paid' => $payment->amount_paid,
                    'transaction_reference' => $payment->transaction_reference,
                ],
                'ip_address' => $request->ip(),
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to log receipt download audit: ' . $e->getMessage());
        }

        $data = [
            'payment' => $payment,
            'dateOfIssue' => Carbon::parse($payment->payment_date)->format('F d, Y'),
        ];

        $pdf = Pdf::loadView('pdf.receipt', $data);

        return $pdf->stream("Receipt_{$payment->transaction_reference}.pdf");
    }

    /**
     * Generate Stripe Checkout Session using server-side calculated fee balance.
     */
    public function createStripeSession(Request $request)
    {
        $request->validate([
            'invoice_id' => 'required|integer|exists:invoices,id',
        ]);

        $invoice = Invoice::with(['student.user', 'fee', 'payments'])->findOrFail($request->invoice_id);
        $this->authorizeInvoiceAccess($invoice);

        $balances = $this->calculateServerRemainingBalance($invoice);
        $remaining = $balances['remaining'];

        if ($invoice->status === 'paid' || $remaining <= 0) {
            return response()->json(['error' => 'Invoice has no outstanding balance'], 400);
        }

        $stripeSecret = config('services.stripe.secret');
        if (empty($stripeSecret)) {
            return response()->json(['error' => 'Stripe payment gateway is not configured.'], 503);
        }

        $currency = strtolower((string) config('services.stripe.currency', 'usd'));
        \Stripe\Stripe::setApiKey($stripeSecret);

        try {
            $session = \Stripe\Checkout\Session::create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => $currency,
                        'product_data' => [
                            'name' => "IMS Tuition Fee: {$invoice->fee->name}",
                            'description' => "Invoice #{$invoice->id} for {$invoice->student->user->name}",
                        ],
                        'unit_amount' => (int) round($remaining * 100),
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'success_url' => url('/dashboard?payment=success&invoice=' . $invoice->id),
                'cancel_url' => url('/dashboard?payment=cancelled'),
                'metadata' => [
                    'invoice_id' => (string) $invoice->id,
                ],
                'payment_intent_data' => [
                    'metadata' => [
                        'invoice_id' => (string) $invoice->id,
                    ],
                ],
            ]);

            return response()->json([
                'success' => true,
                'checkout_url' => $session->url,
            ]);
        } catch (\Exception $e) {
            Log::error('Stripe Session generation failed: ' . $e->getMessage());

            return response()->json(['error' => 'Unable to initialize Stripe checkout session.'], 500);
        }
    }

    /**
     * Upload Bank deposit receipt slip to private storage.
     */
    public function uploadSlip(Request $request, $id)
    {
        $request->validate([
            'slip' => 'required|file|mimes:jpeg,png,jpg,pdf|max:4096',
        ]);

        $invoice = Invoice::with('student')->findOrFail($id);
        $this->authorizeInvoiceAccess($invoice);

        if ($invoice->status === 'paid') {
            return response()->json(['error' => 'Invoice is already paid'], 400);
        }

        if ($request->hasFile('slip')) {
            $path = $request->file('slip')->store('slips', 'local');

            $invoice->update([
                'slip_path' => $path,
                'status' => 'pending_verification',
            ]);

            try {
                AuditLog::create([
                    'user_id' => auth()->id(),
                    'action' => 'uploaded_bank_slip',
                    'auditable_type' => Invoice::class,
                    'auditable_id' => $invoice->id,
                    'old_values' => null,
                    'new_values' => ['slip_path' => $invoice->slip_path],
                    'ip_address' => $request->ip(),
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to log bank slip upload audit: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Bank deposit slip uploaded successfully. Pending administrator verification.',
                'invoice' => $invoice,
            ]);
        }

        return response()->json(['error' => 'No file uploaded'], 400);
    }

    /**
     * Serve an uploaded bank deposit slip securely after authorization check.
     */
    public function downloadSlip(Request $request, $id)
    {
        $invoice = Invoice::with('student')->findOrFail($id);
        $this->authorizeInvoiceAccess($invoice);

        if (empty($invoice->slip_path)) {
            abort(404, 'No deposit slip found.');
        }

        $normalized = ltrim(str_replace('\\', '/', $invoice->slip_path), '/');
        if (str_starts_with($normalized, 'storage/')) {
            $normalized = substr($normalized, strlen('storage/'));
        }

        if (str_contains($normalized, '..')) {
            abort(403, 'Invalid file path.');
        }

        if (Storage::disk('local')->exists($normalized)) {
            return Storage::disk('local')->response($normalized, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        if (Storage::disk('public')->exists($normalized)) {
            return Storage::disk('public')->response($normalized, null, [
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort(404, 'Deposit slip file not found.');
    }

    /**
     * Approve or reject a pending bank deposit slip (Admin only).
     */
    public function verifySlip(Request $request, $id)
    {
        if (auth()->user()?->role !== 'admin') {
            abort(403, 'Forbidden: Only administrators can verify bank slips.');
        }

        $request->validate([
            'status' => 'required|in:approve,reject',
            'remarks' => 'nullable|string|max:255',
        ]);

        return DB::transaction(function () use ($request, $id) {
            $invoice = Invoice::with(['student.user', 'fee'])
                ->where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($invoice->status !== 'pending_verification') {
                return response()->json(['error' => 'Invoice has no pending verification slip'], 400);
            }

            $action = $request->status;

            if ($action === 'approve') {
                $balances = $this->calculateServerRemainingBalance($invoice);
                $remaining = $balances['remaining'];

                $payment = null;
                if ($remaining > 0) {
                    $ref = 'TXN-BANK-' . strtoupper(bin2hex(random_bytes(4)));
                    $payment = Payment::create([
                        'invoice_id' => $invoice->id,
                        'amount_paid' => $remaining,
                        'payment_method' => 'Bank Transfer',
                        'transaction_reference' => $ref,
                        'payment_date' => Carbon::now(),
                    ]);
                }

                $invoice->update([
                    'status' => 'paid',
                ]);

                $student = Student::with('user')->where('id', $invoice->student_id)->lockForUpdate()->first();
                $workflowTriggered = false;
                $generatedId = null;

                if ($student && in_array($student->status, ['applicant', 'inquiry'], true)) {
                    $generatedId = $this->generateNextStudentId();

                    $student->update([
                        'status' => 'enrolled',
                        'student_id' => $generatedId,
                    ]);

                    $workflowTriggered = true;
                }

                try {
                    AuditLog::create([
                        'user_id' => auth()->id(),
                        'action' => 'approved_bank_slip',
                        'auditable_type' => Invoice::class,
                        'auditable_id' => $invoice->id,
                        'old_values' => ['status' => 'pending_verification'],
                        'new_values' => ['status' => 'paid', 'payment_id' => $payment?->id],
                        'ip_address' => $request->ip(),
                    ]);
                } catch (\Exception $e) {
                    Log::error('Failed to log bank slip approval audit: ' . $e->getMessage());
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Bank slip approved successfully. Invoice marked as paid.',
                    'invoice' => $invoice,
                    'workflow' => [
                        'triggered' => $workflowTriggered,
                        'status' => $student?->status,
                        'student_id' => $generatedId,
                        'student_name' => $student?->user?->name,
                    ],
                ]);
            }

            $oldSlip = $invoice->slip_path;
            $invoice->update([
                'status' => 'unpaid',
                'slip_path' => null,
            ]);

            try {
                AuditLog::create([
                    'user_id' => auth()->id(),
                    'action' => 'rejected_bank_slip',
                    'auditable_type' => Invoice::class,
                    'auditable_id' => $invoice->id,
                    'old_values' => ['status' => 'pending_verification', 'slip_path' => $oldSlip],
                    'new_values' => ['status' => 'unpaid', 'remarks' => $request->remarks],
                    'ip_address' => $request->ip(),
                ]);
            } catch (\Exception $e) {
                Log::error('Failed to log bank slip rejection audit: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'message' => 'Bank slip rejected. Invoice status returned to unpaid.',
                'invoice' => $invoice,
            ]);
        });
    }
}

if (!function_exists('number_class_format')) {
    function number_class_format($num)
    {
        return number_format($num, 2);
    }
}
