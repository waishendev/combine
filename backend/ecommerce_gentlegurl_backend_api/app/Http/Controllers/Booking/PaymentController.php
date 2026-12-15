<?php

namespace App\Http\Controllers\Booking;

use App\Http\Controllers\Controller;
use App\Mail\BookingConfirmationMail;
use App\Mail\PaymentProofUploadedMail;
use App\Models\BillplzPaymentGatewayOption;
use App\Models\BankAccount;
use App\Models\Booking\Booking;
use App\Models\Booking\BookingLog;
use App\Models\Booking\BookingPayment;
use App\Models\Ecommerce\Order;
use App\Models\Ecommerce\OrderItem;
use App\Models\Ecommerce\PaymentGateway;
use App\Services\SettingService;
use App\Services\Payments\BillplzConfigResolver;
use App\Support\BillplzBaseUrl;
use App\Support\BookingNotes;
use App\Support\WorkspaceType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    public function __construct(
        protected BillplzConfigResolver $configResolver,
    ) {
    }

    public function pay(Request $request, int $id)
    {
        $type = WorkspaceType::fromRequest($request, WorkspaceType::BOOKING);
        $validated = $request->validate([
            'payment_method' => ['nullable', 'string', 'in:manual_transfer,billplz_fpx,billplz_card,billplz_online_banking,billplz_credit_card'],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'billplz_gateway_option_id' => ['nullable', 'integer', 'exists:billplz_payment_gateway_options,id'],
        ]);

        $booking = Booking::with('customer')->findOrFail($id);
        $this->authorizeBooking($request, $booking);

        if (! in_array($booking->status, ['HOLD', 'CONFIRMED'], true)) {
            return $this->respondError('Only HOLD/CONFIRMED booking can be paid.', 422);
        }

        $paymentMethod = $this->normalizeRequestedPaymentMethod((string) ($validated['payment_method'] ?? 'manual_transfer'));
        $gatewayKey = match ($paymentMethod) {
            'billplz_credit_card' => 'billplz_card',
            'billplz_online_banking' => 'billplz_fpx',
            default => 'manual_transfer',
        };
        $gateway = PaymentGateway::query()
            ->where('type', $type)
            ->where('key', $gatewayKey)
            ->where('is_active', true)
            ->where('allow_checkout', true)
            ->first();

        if (! $gateway) {
            return $this->respondError('Selected payment gateway is not available for checkout.', 422);
        }
        $selectedGatewayOption = $this->resolveBillplzGatewayOption($validated, $type, $paymentMethod);
        if ($paymentMethod === 'billplz_online_banking' && ! $selectedGatewayOption && $this->hasActiveBillplzOptions($type, 'online_banking')) {
            return $this->respondError('Selected online banking option is not available.', 422);
        }
        if ($paymentMethod === 'billplz_credit_card' && ! $selectedGatewayOption && $this->hasActiveBillplzOptions($type, 'credit_card')) {
            return $this->respondError('Credit card payment is not available.', 422);
        }
        if (str_starts_with($paymentMethod, 'billplz_') && ! $selectedGatewayOption) {
            Log::warning('Booking pay fallback to generic Billplz flow due to missing/invalid gateway option.', [
                'booking_id' => $booking->id,
                'payment_method' => $paymentMethod,
                'billplz_gateway_option_id' => data_get($validated, 'billplz_gateway_option_id'),
                'type' => $type,
            ]);
        }

        if ($paymentMethod === 'manual_transfer') {
            $bankAccountId = $validated['bank_account_id'] ?? null;
            if (! $bankAccountId) {
                return $this->respondError('bank_account_id is required for manual transfer.', 422);
            }

            $bankAccount = BankAccount::query()
                ->where('type', $type)
                ->where('is_active', true)
                ->find($bankAccountId);

            if (! $bankAccount) {
                return $this->respondError('Selected bank account is not available.', 422);
            }

            $payment = BookingPayment::create([
                'booking_id' => $booking->id,
                'provider' => 'MANUAL_TRANSFER',
                'amount' => $booking->deposit_amount,
                'status' => 'PENDING',
                'ref' => 'BKG-MANUAL-' . $booking->id . '-' . now()->timestamp,
                'raw_response' => [
                    'type' => $type,
                    'payment_method' => $paymentMethod,
                    'bank_account_id' => $bankAccount->id,
                    'bank_account' => $this->mapBankAccount($bankAccount),
                    'payment_status' => 'pending_manual_review',
                ],
            ]);

            return $this->respond([
                'order_id' => $booking->id,
                'order_no' => $booking->booking_code,
                'booking_id' => $booking->id,
                'payment_id' => $payment->id,
                'status' => $payment->status,
                'provider' => $payment->provider,
                'payment_method' => $paymentMethod,
                'payment_result_url' => '/payment-result?' . http_build_query([
                    'order_id' => $booking->id,
                    'order_no' => $booking->booking_code,
                    'payment_method' => $paymentMethod,
                    'provider' => 'manual',
                ]),
                'manual_bank_account' => $payment->raw_response['bank_account'] ?? null,
            ]);
        }

        $billplz = $this->createBillplzBill($booking, $type, $paymentMethod, $gateway->config ?? [], $selectedGatewayOption);

        $payment = BookingPayment::create([
            'booking_id' => $booking->id,
            'provider' => strtoupper($paymentMethod),
            'amount' => $booking->deposit_amount,
            'status' => 'PENDING',
            'ref' => (string) (data_get($billplz, 'id') ?: ('BKG-' . $booking->id . '-' . now()->timestamp)),
            'raw_response' => [
                'type' => $type,
                'payment_method' => $paymentMethod,
                'selected_gateway_code' => $selectedGatewayOption?->code,
                'selected_gateway_name' => $selectedGatewayOption?->name,
                'billplz' => $billplz,
                'payment_url' => data_get($billplz, 'url'),
            ],
        ]);

        return $this->respond([
            'order_id' => $booking->id,
            'order_no' => $booking->booking_code,
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'status' => $payment->status,
            'provider' => $payment->provider,
            'payment_method' => $paymentMethod,
            'payment_result_url' => '/payment-result?' . http_build_query([
                'order_id' => $booking->id,
                'order_no' => $booking->booking_code,
                'payment_method' => $paymentMethod,
                'provider' => 'billplz',
            ]),
            'payment_url' => $payment->raw_response['payment_url'] ?? null,
        ]);
    }

    protected function normalizeRequestedPaymentMethod(string $method): string
    {
        return match ($method) {
            'billplz_fpx' => 'billplz_online_banking',
            'billplz_card' => 'billplz_credit_card',
            default => $method,
        };
    }

    protected function resolveBillplzGatewayOption(array $validated, string $type, string $paymentMethod): ?BillplzPaymentGatewayOption
    {
        if ($paymentMethod === 'manual_transfer') {
            return null;
        }

        if ($paymentMethod === 'billplz_online_banking') {
            $optionId = (int) ($validated['billplz_gateway_option_id'] ?? 0);
            if ($optionId <= 0) {
                return null;
            }
            return BillplzPaymentGatewayOption::query()
                ->where('type', $type)
                ->where('gateway_group', 'online_banking')
                ->where('is_active', true)
                ->find($optionId);
        }

        return BillplzPaymentGatewayOption::query()
            ->where('type', $type)
            ->where('gateway_group', 'credit_card')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->first();
    }

    protected function hasActiveBillplzOptions(string $type, string $gatewayGroup): bool
    {
        return BillplzPaymentGatewayOption::query()
            ->where('type', $type)
            ->where('gateway_group', $gatewayGroup)
            ->where('is_active', true)
            ->exists();
    }

    public function publicLookup(Request $request)
    {
        $validated = $request->validate([
            'order_no' => ['nullable', 'string', 'required_without:order_id'],
            'order_id' => ['nullable', 'integer', 'required_without:order_no'],
        ]);

        $query = Booking::query()->with([
            'customer:id,name,phone,email',
            'service:id,name,cn_name',
            'staff:id,name',
            'storeLocation:id,name',
            'itemPhotos',
        ]);
        if (! empty($validated['order_no'])) {
            $query->where('booking_code', $validated['order_no']);
        }

        if (! empty($validated['order_id'])) {
            $query->where('id', (int) $validated['order_id']);
        }

        $booking = $query->first();

        if (! $booking) {
            return $this->respondError('Booking not found.', 404);
        }

        $payment = BookingPayment::query()
            ->where('booking_id', $booking->id)
            ->latest('id')
            ->first();
        $checkoutOrder = $this->resolveDepositCheckoutOrder((int) $booking->id);
        $resolved = $this->resolvePublicBookingPaymentContext($booking, $payment, $checkoutOrder);

        $contactName = trim((string) ($booking->billing_name ?: $booking->guest_name ?: $booking->customer?->name ?: ''));
        $contactPhone = trim((string) ($booking->billing_phone ?: $booking->guest_phone ?: $booking->customer?->phone ?: ''));
        $contactEmail = trim((string) ($booking->billing_email ?: $booking->guest_email ?: $booking->customer?->email ?: ''));

        return $this->respond([
            'order_id' => (int) $booking->id,
            'order_no' => (string) $booking->booking_code,
            'grand_total' => (float) $booking->deposit_amount,
            'payment_method' => $resolved['payment_method'],
            'payment_provider' => $resolved['payment_provider'],
            'payment_reference' => $resolved['payment_reference'],
            'payment_url' => $resolved['payment_url'],
            'checkout_order_id' => $resolved['checkout_order_id'],
            'checkout_order_no' => $resolved['checkout_order_no'],
            'payment_status' => strtolower((string) ($booking->payment_status ?? 'UNPAID')),
            'status' => strtolower((string) ($booking->status ?? 'HOLD')),
            'contact_name' => $contactName !== '' ? $contactName : null,
            'contact_phone' => $contactPhone !== '' ? $contactPhone : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'bookings' => [$this->mapPublicLookupBookingSummary($booking)],
            'bank_account' => $resolved['bank_account'],
            'uploads' => array_values(array_filter([
                data_get($payment?->raw_response, 'manual_slip_url') ? [
                    'id' => (int) ($payment?->id ?? 0),
                    'file_url' => (string) data_get($payment?->raw_response, 'manual_slip_url'),
                    'note' => data_get($payment?->raw_response, 'manual_slip_note'),
                    'status' => (string) data_get($payment?->raw_response, 'payment_status', 'pending_manual_review'),
                    'created_at' => optional($payment?->updated_at)->toDateTimeString(),
                ] : null,
            ])),
        ]);
    }

    public function publicUploadSlip(Request $request, int $id)
    {
        $slip = $request->file('slip');
        Log::info('booking_payment_slip.upload.attempt', [
            'booking_id' => $id,
            'order_no' => $request->input('order_no'),
            'has_file' => $request->hasFile('slip'),
            'client_mime' => $slip?->getClientMimeType(),
            'detected_mime' => $slip?->getMimeType(),
            'size' => $slip?->getSize(),
            'original_name' => $slip?->getClientOriginalName(),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
        ]);

        if (! $request->hasFile('slip')) {
            return $this->respondError('Payment slip file was missing. Please choose a file and try again.', 422);
        }

        $validated = $request->validate([
            'order_no' => ['required', 'string'],
            'slip' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:5120'],
            'note' => ['nullable', 'string'],
        ]);

        $booking = Booking::query()
            ->where('id', $id)
            ->where('booking_code', $validated['order_no'])
            ->first();

        if (! $booking) {
            return $this->respondError('Booking not found.', 404);
        }

        if (! in_array((string) $booking->status, ['HOLD', 'CONFIRMED'], true)) {
            return $this->respondError('This booking is no longer awaiting payment.', 422);
        }

        $payment = BookingPayment::query()->where('booking_id', $booking->id)->latest('id')->first();
        $checkoutOrder = $this->resolveDepositCheckoutOrder((int) $booking->id);
        $paymentMethod = $this->resolveManualUploadPaymentMethod($payment, $checkoutOrder);

        if ($paymentMethod !== null && $paymentMethod !== 'manual_transfer') {
            return $this->respondError('Manual slip upload is only available for manual bank transfer. Please continue with online payment instead.', 422);
        }

        if (! $payment || $paymentMethod !== 'manual_transfer') {
            return $this->respondError('Payment record not found for manual transfer.', 404);
        }

        $path = $validated['slip']->store('booking-payment-slips', 'public');

        $raw = $payment->raw_response ?? [];
        $isReupload = ! empty($raw['manual_slip_path']);
        $raw['manual_slip_path'] = $path;
        $raw['manual_slip_url'] = Storage::disk('public')->url($path);
        $raw['manual_slip_note'] = $validated['note'] ?? null;
        $raw['payment_status'] = 'slip_uploaded_pending_review';
        $payment->raw_response = $raw;
        $payment->save();

        $this->notifyPaymentProofUploaded($booking->fresh(['customer', 'service', 'storeLocation']), $isReupload);

        return $this->respond([
            'upload' => [
                'id' => (int) $payment->id,
                'file_url' => (string) $raw['manual_slip_url'],
                'note' => $raw['manual_slip_note'] ?? null,
                'status' => (string) $raw['payment_status'],
                'created_at' => optional($payment->updated_at)->toDateTimeString(),
            ],
        ], 'Payment slip uploaded.');
    }

    public function detail(Request $request, int $id)
    {
        $booking = Booking::findOrFail($id);
        $this->authorizeBooking($request, $booking);

        $payment = BookingPayment::query()->where('booking_id', $booking->id)->latest('id')->first();

        return $this->respond([
            'booking_id' => $booking->id,
            'booking_code' => $booking->booking_code,
            'booking_status' => $booking->status,
            'payment_status' => $booking->payment_status,
            'amount' => (float) $booking->deposit_amount,
            'billing_contact' => [
                'name' => $booking->billing_name ?: $booking->guest_name ?: $booking->customer?->name,
                'phone' => $booking->billing_phone ?: $booking->guest_phone ?: $booking->customer?->phone,
                'email' => $booking->billing_email ?: $booking->guest_email ?: $booking->customer?->email,
            ],
            'payment' => $payment ? [
                'id' => $payment->id,
                'status' => $payment->status,
                'provider' => $payment->provider,
                'ref' => $payment->ref,
                'payment_method' => data_get($payment->raw_response, 'payment_method'),
                'payment_url' => data_get($payment->raw_response, 'payment_url'),
                'manual_bank_account' => data_get($payment->raw_response, 'bank_account'),
                'slip_url' => data_get($payment->raw_response, 'manual_slip_url'),
                'manual_status' => data_get($payment->raw_response, 'payment_status'),
            ] : null,
        ]);
    }

    public function uploadSlip(Request $request, int $id)
    {
        $booking = Booking::findOrFail($id);
        $this->authorizeBooking($request, $booking);

        $validated = $request->validate([
            'slip' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);

        if (! in_array((string) $booking->status, ['HOLD', 'CONFIRMED'], true)) {
            return $this->respondError('This booking is no longer awaiting payment.', 422);
        }

        $payment = BookingPayment::query()->where('booking_id', $booking->id)->latest('id')->first();
        $checkoutOrder = $this->resolveDepositCheckoutOrder((int) $booking->id);
        $paymentMethod = $this->resolveManualUploadPaymentMethod($payment, $checkoutOrder);

        if ($paymentMethod !== null && $paymentMethod !== 'manual_transfer') {
            return $this->respondError('Manual slip upload is only available for manual bank transfer. Please continue with online payment instead.', 422);
        }

        if (! $payment || $paymentMethod !== 'manual_transfer') {
            return $this->respondError('Payment record not found for manual transfer.', 404);
        }

        $path = $validated['slip']->store('booking-payment-slips', 'public');

        $raw = $payment->raw_response ?? [];
        $isReupload = ! empty($raw['manual_slip_path']);
        $raw['manual_slip_path'] = $path;
        $raw['manual_slip_url'] = Storage::disk('public')->url($path);
        $raw['payment_status'] = 'slip_uploaded_pending_review';
        $payment->raw_response = $raw;
        $payment->save();

        $this->notifyPaymentProofUploaded($booking->fresh(['customer', 'service', 'storeLocation']), $isReupload);

        return $this->respond([
            'payment_id' => $payment->id,
            'slip_url' => $raw['manual_slip_url'],
            'manual_status' => $raw['payment_status'],
        ], 'Payment slip uploaded.');
    }

    public function callback(Request $request)
    {
        $payload = $request->all();
        $billplzPayload = $payload['billplz'] ?? $payload;

        $isBillplzCallback = isset($billplzPayload['paid']) && isset($billplzPayload['id']) && ! $request->has('status');

        if ($isBillplzCallback) {
            return $this->handleBillplzCallback($request, $billplzPayload);
        }

        $validated = $request->validate([
            'booking_id' => ['required', 'integer', 'exists:bookings,id'],
            'status' => ['required', 'in:PAID,FAILED'],
            'ref' => ['nullable', 'string'],
        ]);

        $booking = Booking::findOrFail($validated['booking_id']);
        $payment = BookingPayment::where('booking_id', $booking->id)
            ->latest('id')
            ->first();

        if (! $payment) {
            return $this->respondError('Payment record not found.', 404);
        }

        if ($validated['status'] === 'PAID') {
            $payment->update([
                'status' => 'PAID',
                'ref' => $validated['ref'] ?? $payment->ref,
                'raw_response' => array_merge($payment->raw_response ?? [], $request->all()),
            ]);

            $booking->update([
                'payment_status' => 'PAID',
                'status' => 'CONFIRMED',
                'hold_expires_at' => null,
            ]);

            BookingLog::create([
                'booking_id' => $booking->id,
                'actor_type' => 'SYSTEM',
                'actor_id' => null,
                'action' => 'PAYMENT_CONFIRMED',
                'meta' => ['payment_id' => $payment->id, 'ref' => $payment->ref],
                'created_at' => now(),
            ]);

            $this->sendBookingConfirmationEmail($booking->fresh(['service', 'staff', 'customer', 'storeLocation']));
        } else {
            $payment->update([
                'status' => 'FAILED',
                'ref' => $validated['ref'] ?? $payment->ref,
                'raw_response' => array_merge($payment->raw_response ?? [], $request->all()),
            ]);

            $booking->update(['payment_status' => 'FAILED']);
        }

        return $this->respond([
            'booking_id' => $booking->id,
            'booking_status' => $booking->fresh()->status,
            'payment_status' => $booking->fresh()->payment_status,
        ]);
    }

    private function handleBillplzCallback(Request $request, array $billplzPayload)
    {
        $bookingId = $request->query('booking_id');
        $billId = $billplzPayload['id'] ?? null;

        if (! $bookingId) {
            Log::warning('Booking Billplz callback missing booking_id', ['bill_id' => $billId, 'payload' => $billplzPayload]);
            return response('missing booking_id', 400);
        }

        $booking = Booking::find($bookingId);
        if (! $booking) {
            Log::warning('Booking Billplz callback booking not found', ['booking_id' => $bookingId, 'bill_id' => $billId]);
            return response('booking not found', 404);
        }

        $payment = BookingPayment::where('booking_id', $booking->id)->latest('id')->first();
        if (! $payment) {
            Log::warning('Booking Billplz callback payment not found', ['booking_id' => $bookingId, 'bill_id' => $billId]);
            return response('payment not found', 404);
        }

        $paid = filter_var($billplzPayload['paid'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $state = $billplzPayload['state'] ?? null;
        $transactionStatus = $billplzPayload['transaction_status'] ?? null;
        $isPaymentConfirmed = $paid || $state === 'paid' || $transactionStatus === 'completed';

        Log::info('Booking Billplz callback received', [
            'booking_id' => $booking->id,
            'bill_id' => $billId,
            'paid' => $paid,
            'state' => $state,
            'is_confirmed' => $isPaymentConfirmed,
        ]);

        if ($isPaymentConfirmed && $booking->payment_status !== 'PAID') {
            $payment->update([
                'status' => 'PAID',
                'ref' => $billId ?: $payment->ref,
                'raw_response' => array_merge($payment->raw_response ?? [], ['billplz_callback' => $billplzPayload]),
            ]);

            $booking->update([
                'payment_status' => 'PAID',
                'status' => 'CONFIRMED',
                'hold_expires_at' => null,
            ]);

            BookingLog::create([
                'booking_id' => $booking->id,
                'actor_type' => 'SYSTEM',
                'actor_id' => null,
                'action' => 'PAYMENT_CONFIRMED',
                'meta' => ['payment_id' => $payment->id, 'ref' => $billId, 'provider' => 'billplz'],
                'created_at' => now(),
            ]);

            Log::info('Booking Billplz callback confirmed payment', [
                'booking_id' => $booking->id,
                'booking_code' => $booking->booking_code,
                'bill_id' => $billId,
            ]);

            $this->sendBookingConfirmationEmail($booking->fresh(['service', 'staff', 'customer', 'storeLocation']));
        } elseif (! $isPaymentConfirmed && $state === 'due') {
            $payment->update([
                'status' => 'FAILED',
                'raw_response' => array_merge($payment->raw_response ?? [], ['billplz_callback' => $billplzPayload]),
            ]);

            $booking->update(['payment_status' => 'FAILED']);

            Log::info('Booking Billplz callback payment failed', [
                'booking_id' => $booking->id,
                'bill_id' => $billId,
                'state' => $state,
            ]);
        }

        return response('OK', 200);
    }

    protected function sendBookingConfirmationEmail(?Booking $booking): void
    {
        if (! $booking || (string) $booking->status !== 'CONFIRMED') {
            return;
        }

        $recipientEmail = $booking->billing_email
            ?: $booking->guest_email
            ?: $booking->customer?->email;

        if (! $recipientEmail || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            Log::info('Booking confirmation email skipped — no valid email.', ['booking_id' => $booking->id]);
            return;
        }

        $customerName = $booking->billing_name
            ?: $booking->guest_name
            ?: $booking->customer?->name
            ?: 'Customer';

        try {
            $widget = SettingService::get('shop_contact_widget', null, 'booking');
            $phone = data_get($widget, 'whatsapp.phone');
            $contactPhone = ($phone && is_string($phone) && trim($phone) !== '')
                ? trim($phone)
                : '010-387 0881';

            $addonItems = collect(is_array($booking->addon_items_json) ? $booking->addon_items_json : [])
                ->map(fn ($item) => is_array($item) ? [
                    'name' => (string) ($item['name'] ?? $item['label'] ?? 'Add-on'),
                    'extra_duration_min' => (int) ($item['extra_duration_min'] ?? 0),
                    'extra_price' => round((float) ($item['extra_price'] ?? 0), 2),
                ] : null)
                ->filter()
                ->values()
                ->all();

            Mail::to($recipientEmail)->queue(new BookingConfirmationMail(
                bookingCode: (string) ($booking->booking_code ?? ''),
                customerName: $customerName,
                serviceName: (string) ($booking->service?->name ?? 'Service'),
                staffName: (string) ($booking->staff?->name ?? ''),
                appointmentDate: $booking->start_at?->format('l, d M Y') ?? '—',
                appointmentStartTime: $booking->start_at?->format('h:i A') ?? '—',
                appointmentEndTime: $booking->end_at?->format('h:i A') ?? '—',
                durationMin: (int) ($booking->service?->duration_min ?? 0),
                depositAmount: (float) ($booking->deposit_amount ?? 0),
                source: (string) ($booking->source ?? 'ONLINE'),
                addonItems: $addonItems,
                contactPhone: $contactPhone,
                    venue: \App\Support\BranchEmailPresentation::from($booking->storeLocation),
            ));

            Log::info('Booking confirmation email queued.', [
                'booking_id' => $booking->id,
                'booking_code' => $booking->booking_code,
                'email' => $recipientEmail,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to queue booking confirmation email.', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function notifyPaymentProofUploaded(Booking $booking, bool $isReupload): void
    {
        if (! $booking->store_location_id) {
            Log::warning('Booking payment proof notification skipped: legacy Booking has no Branch.', ['booking_id' => $booking->id]);
            return;
        }
        $settings = \App\Models\Ecommerce\BranchNotificationSetting::query()
            ->where('store_location_id', $booking->store_location_id)->first();
        if (! $settings || ! $settings->booking_payment_proof_enabled) {
            Log::warning('Booking payment proof notification skipped: Branch settings missing or disabled.', ['booking_id' => $booking->id, 'store_location_id' => $booking->store_location_id]);
            return;
        }
        $recipients = array_values(array_filter($settings->booking_payment_proof_recipients ?? [], fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL)));
        $customerName = $booking->billing_name ?: $booking->guest_name ?: $booking->customer?->name ?: 'Customer';
        $customerEmail = $booking->billing_email ?: $booking->guest_email ?: $booking->customer?->email ?: '';
        $customerPhone = $booking->billing_phone ?: $booking->guest_phone ?: $booking->customer?->phone ?: '';
        foreach ($recipients as $adminEmail) {
            Mail::to($adminEmail)->queue(new PaymentProofUploadedMail(
                orderType: 'Booking', orderNumber: (string) ($booking->booking_code ?? ''), customerName: $customerName,
                customerEmail: $customerEmail, customerPhone: $customerPhone, amount: (float) ($booking->deposit_amount ?? 0),
                uploadedAt: now()->format('l, d M Y h:i A'), isReupload: $isReupload,
                branch: \App\Support\BranchEmailPresentation::from($booking->storeLocation),
            ));
        }
    }

    /**
     * @param array<string,mixed> $gatewayConfig
     * @return array<string,mixed>
     */
    private function createBillplzBill(Booking $booking, string $type, string $paymentMethod, array $gatewayConfig, ?BillplzPaymentGatewayOption $selectedGatewayOption = null): array
    {
        $resolvedConfig = $this->configResolver->resolve($type, $paymentMethod);
        $apiKey = data_get($gatewayConfig, 'api_key') ?: $resolvedConfig['api_key'];
        $collectionId = data_get($gatewayConfig, 'collection_id') ?: $resolvedConfig['collection_id'];
        $baseUrl = BillplzBaseUrl::normalize(
            rtrim((string) (data_get($gatewayConfig, 'base_url') ?: $resolvedConfig['base_url']), '/')
        );
        $frontendUrl = rtrim((string) (data_get($gatewayConfig, 'frontend_url') ?: $resolvedConfig['frontend_url']), '/');
        $publicUrl = rtrim((string) (data_get($gatewayConfig, 'public_url') ?: $resolvedConfig['public_url']), '/');

        $workspaceFrontend = rtrim((string) config("services.frontend_url_{$type}"), '/');
        $bookingRedirectBase = $workspaceFrontend ?: $frontendUrl;

        Log::info('Booking Billplz redirect_url resolution', [
            'workspace_type' => $type,
            'config_key' => "services.frontend_url_{$type}",
            'workspace_frontend_from_config' => $workspaceFrontend ?: '(empty)',
            'gateway_config_frontend_url' => data_get($gatewayConfig, 'frontend_url') ?: '(empty)',
            'resolver_frontend_url' => $resolvedConfig['frontend_url'] ?? '(empty)',
            'final_frontendUrl_var' => $frontendUrl,
            'final_redirect_base' => $bookingRedirectBase ?: '(empty)',
        ]);

        if (! $apiKey || ! $collectionId) {
            abort(response()->json(['success' => false, 'message' => 'Billplz is not configured for booking workspace.', 'data' => null], 422));
        }

        $redirectUrl = $bookingRedirectBase
            ? $bookingRedirectBase . '/payment-result?' . http_build_query([
                'order_id' => $booking->id,
                'order_no' => $booking->booking_code,
                'provider' => 'billplz',
                'payment_method' => $paymentMethod,
            ])
            : null;

        $callbackUrl = $publicUrl ? "{$publicUrl}/api/booking/payment/callback?booking_id={$booking->id}" : null;

        $contactName = $booking->billing_name ?: $booking->guest_name ?: $booking->customer?->name ?: 'Booking Customer';
        $contactPhone = $booking->billing_phone ?: $booking->guest_phone ?: $booking->customer?->phone;
        $contactEmail = $booking->billing_email ?: $booking->guest_email ?: $booking->customer?->email;

        if (! $contactPhone && ! $contactEmail) {
            abort(response()->json(['success' => false, 'message' => 'Please provide a contact phone or email for the payment.', 'data' => null], 422));
        }

        $isDirectChannel = in_array($paymentMethod, ['billplz_online_banking', 'billplz_credit_card'], true) && ! empty($selectedGatewayOption?->code);

        $payload = array_filter([
            'collection_id' => $collectionId,
            'email' => $contactEmail,
            'mobile' => $contactPhone,
            'name' => $contactName,
            'amount' => (int) round(((float) $booking->deposit_amount) * 100),
            'description' => 'Booking ' . ($booking->booking_code ?: $booking->id),
            'callback_url' => $callbackUrl,
            'redirect_url' => $redirectUrl,
            'reference_1_label' => $isDirectChannel ? 'Bank Code' : 'BookingCode',
            'reference_1' => $isDirectChannel ? $selectedGatewayOption?->code : ($booking->booking_code ?: (string) $booking->id),
            'reference_2_label' => $isDirectChannel ? 'BookingCode' : null,
            'reference_2' => $isDirectChannel ? ($booking->booking_code ?: (string) $booking->id) : null,
        ], fn($value) => $value !== null && $value !== '');

        $response = Http::asForm()
            ->withBasicAuth((string) $apiKey, '')
            ->acceptJson()
            ->post("{$baseUrl}/bills", $payload);

        if (! $response->successful()) {
            $errorBody = $response->json() ?? [];
            $message = data_get($errorBody, 'error.message');
            if (is_array($message)) {
                $message = implode(', ', $message);
            }
            abort(response()->json(['success' => false, 'message' => 'Failed to create Billplz bill: ' . ($message ?: $response->body()), 'data' => null], 422));
        }

        $responseData = (array) $response->json();
        $originalUrl = (string) data_get($responseData, 'url', '');
        $finalUrl = $this->resolvePaymentUrl($originalUrl, $isDirectChannel);
        if ($finalUrl !== '' && $finalUrl !== $originalUrl) {
            $responseData['url'] = $finalUrl;
        }

        Log::info('Booking Billplz bill created with routing context', [
            'booking_id' => $booking->id,
            'payment_method' => $paymentMethod,
            'billplz_gateway_option_id' => $selectedGatewayOption?->id,
            'selected_gateway_code' => $selectedGatewayOption?->code,
            'is_direct_channel' => $isDirectChannel,
            'bill_payload' => $payload,
            'billplz_response' => $responseData,
            'billplz_original_url' => $originalUrl,
            'billplz_final_url' => data_get($responseData, 'url'),
            'fallback_to_generic' => ! $isDirectChannel,
        ]);

        return $responseData;
    }

    private function resolvePaymentUrl(string $url, bool $isDirectChannel): string
    {
        if ($url === '' || ! $isDirectChannel) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query(['auto_submit' => 'true']);
    }

    private function authorizeBooking(Request $request, Booking $booking): void
    {
        $customer = $request->user('customer');
        if ($customer && (int) $booking->customer_id === (int) $customer->id) {
            return;
        }

        if ($booking->source === 'GUEST' && empty($booking->customer_id)) {
            $guestToken = (string) $request->header('X-Booking-Guest-Token', '');
            $storedToken = (string) (BookingNotes::extractGuestToken($booking->notes) ?? '');

            abort_unless($guestToken !== '' && $storedToken !== '' && hash_equals($storedToken, $guestToken), 403, 'Forbidden booking access.');
            return;
        }

        abort(403, 'Forbidden booking access.');
    }

    /**
     * @return array<string,mixed>
     */
    private function mapBankAccount(BankAccount $bankAccount): array
    {
        return [
            'id' => $bankAccount->id,
            'label' => $bankAccount->label,
            'bank_name' => $bankAccount->bank_name,
            'account_name' => $bankAccount->account_name,
            'account_number' => $bankAccount->account_number,
            'branch' => $bankAccount->branch,
            'swift_code' => $bankAccount->swift_code,
            'logo_url' => $bankAccount->logo_url,
            'qr_image_url' => $bankAccount->qr_image_url,
            'instructions' => $bankAccount->instructions,
        ];
    }

    private function resolveDepositCheckoutOrder(int $bookingId): ?Order
    {
        if ($bookingId <= 0) {
            return null;
        }

        $item = OrderItem::query()
            ->with('order')
            ->where('line_type', 'booking_deposit')
            ->where('booking_id', $bookingId)
            ->latest('id')
            ->first();

        return $item?->order;
    }

    private function resolveManualUploadPaymentMethod(?BookingPayment $payment, ?Order $checkoutOrder): ?string
    {
        $fromPayment = data_get($payment?->raw_response, 'payment_method');
        if (is_string($fromPayment) && $fromPayment !== '') {
            return $fromPayment;
        }

        if ($payment && strtoupper((string) $payment->provider) === 'MANUAL_TRANSFER') {
            return 'manual_transfer';
        }

        $fromOrder = $checkoutOrder?->payment_method;
        if (is_string($fromOrder) && $fromOrder !== '') {
            return $fromOrder;
        }

        return null;
    }

    /**
     * @return array{
     *   booking_code: string,
     *   service_name: string|null,
     *   service_cn_name: string|null,
     *   staff_name: string|null,
     *   branch_name: string|null,
     *   start_at: string|null,
     *   end_at: string|null,
     *   amount: float,
     *   add_ons: list<array{name: string, cn_name: string|null}>,
     *   customer_remarks: string|null,
     *   photos: list<array{id: int, file_url: string|null, original_name: string|null}>
     * }
     */
    private function mapPublicLookupBookingSummary(Booking $booking, ?float $amount = null): array
    {
        $serviceName = trim((string) ($booking->service?->name ?? ''));
        $serviceCnName = trim((string) ($booking->service?->cn_name ?? ''));
        $staffName = trim((string) ($booking->staff?->name ?? ''));
        $branchName = trim((string) ($booking->storeLocation?->name ?? ''));
        $remarks = BookingNotes::customerRemarksForDisplay($booking->notes);

        $addOns = collect(is_array($booking->addon_items_json) ? $booking->addon_items_json : [])
            ->map(function ($item) {
                if (! is_array($item)) {
                    return null;
                }
                $name = trim((string) ($item['name'] ?? $item['label'] ?? $item['service_name'] ?? ''));
                if ($name === '') {
                    return null;
                }
                $cnName = trim((string) ($item['cn_name'] ?? $item['cn_label'] ?? $item['linked_cn_name'] ?? ''));

                return [
                    'name' => $name,
                    'cn_name' => $cnName !== '' ? $cnName : null,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $photos = ($booking->relationLoaded('itemPhotos') ? $booking->itemPhotos : $booking->itemPhotos()->get())
            ->map(function ($photo) {
                $url = trim((string) ($photo->file_url ?? ''));

                return [
                    'id' => (int) $photo->id,
                    'file_url' => $url !== '' ? $url : null,
                    'original_name' => ($name = trim((string) ($photo->original_name ?? ''))) !== '' ? $name : null,
                ];
            })
            ->filter(fn ($photo) => ! empty($photo['file_url']))
            ->values()
            ->all();

        return [
            'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
            'service_name' => $serviceName !== '' ? $serviceName : null,
            'service_cn_name' => $serviceCnName !== '' ? $serviceCnName : null,
            'staff_name' => $staffName !== '' ? $staffName : null,
            'branch_name' => $branchName !== '' ? $branchName : null,
            'start_at' => optional($booking->start_at)?->toIso8601String(),
            'end_at' => optional($booking->end_at)?->toIso8601String(),
            'amount' => round((float) ($amount ?? $booking->deposit_amount ?? 0), 2),
            'add_ons' => $addOns,
            'customer_remarks' => $remarks,
            'photos' => $photos,
        ];
    }

    /**
     * Cart checkout stores Billplz/manual payment on the linked Order, while older
     * single-booking pay flows use booking_payments. Never invent manual_transfer.
     *
     * @return array{
     *   payment_method: string|null,
     *   payment_provider: string|null,
     *   payment_reference: string,
     *   payment_url: string|null,
     *   checkout_order_id: int|null,
     *   checkout_order_no: string|null,
     *   bank_account: mixed
     * }
     */
    private function resolvePublicBookingPaymentContext(Booking $booking, ?BookingPayment $payment, ?Order $checkoutOrder): array
    {
        $fromPaymentMethod = data_get($payment?->raw_response, 'payment_method');
        $fromOrderMethod = $checkoutOrder?->payment_method;

        $paymentMethod = null;
        if (is_string($fromPaymentMethod) && $fromPaymentMethod !== '') {
            $paymentMethod = $fromPaymentMethod;
        } elseif (is_string($fromOrderMethod) && $fromOrderMethod !== '') {
            $paymentMethod = $fromOrderMethod;
        }

        $paymentProvider = null;
        if ($payment?->provider) {
            $paymentProvider = strtolower((string) $payment->provider);
        } elseif ($checkoutOrder?->payment_provider) {
            $paymentProvider = strtolower((string) $checkoutOrder->payment_provider);
        } elseif (is_string($paymentMethod) && str_starts_with($paymentMethod, 'billplz_')) {
            $paymentProvider = 'billplz';
        } elseif ($paymentMethod === 'manual_transfer') {
            $paymentProvider = 'manual';
        }

        $paymentUrl = data_get($payment?->raw_response, 'payment_url');
        if (! is_string($paymentUrl) || $paymentUrl === '') {
            $paymentUrl = is_string($checkoutOrder?->payment_url) && $checkoutOrder->payment_url !== ''
                ? $checkoutOrder->payment_url
                : null;
        }

        $paymentReference = (string) ($payment?->ref ?? $checkoutOrder?->payment_reference ?? '');

        return [
            'payment_method' => $paymentMethod,
            'payment_provider' => $paymentProvider,
            'payment_reference' => $paymentReference,
            'payment_url' => $paymentUrl,
            'checkout_order_id' => $checkoutOrder?->id ? (int) $checkoutOrder->id : null,
            'checkout_order_no' => $checkoutOrder?->order_number ? (string) $checkoutOrder->order_number : null,
            'bank_account' => data_get($payment?->raw_response, 'bank_account'),
        ];
    }
}
