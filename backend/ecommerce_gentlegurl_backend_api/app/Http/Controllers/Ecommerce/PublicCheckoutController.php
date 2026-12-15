<?php

namespace App\Http\Controllers\Ecommerce;

use App\Http\Controllers\Concerns\ResolvesCurrentCustomer;
use App\Http\Controllers\Controller;
use App\Models\Ecommerce\Customer;
use App\Models\Ecommerce\Order;
use App\Models\Ecommerce\OrderItem;
use App\Models\Ecommerce\OrderReceiptToken;
use App\Models\Ecommerce\OrderUpload;
use App\Models\Ecommerce\OrderVoucher;
use App\Models\Ecommerce\Product;
use App\Models\Ecommerce\ProductVariant;
use App\Models\Ecommerce\Cart;
use App\Models\Ecommerce\StoreLocation;
use App\Mail\PaymentProofUploadedMail;
use App\Models\Booking\Booking;
use App\Models\Ecommerce\BranchNotificationSetting;
use App\Services\BillplzService;
use App\Services\Ecommerce\CartService;
use App\Services\Ecommerce\ShippingService;
use App\Models\BankAccount;
use App\Models\Setting;
use App\Models\BillplzBill;
use App\Models\BillplzPaymentGatewayOption;
use App\Models\Ecommerce\PaymentGateway;
use App\Services\Voucher\VoucherEligibilityService;
use App\Services\Voucher\VoucherService;
use App\Services\Ecommerce\OrderReserveService;
use App\Services\Ecommerce\CustomerWalletService;
use App\Services\Ecommerce\OrderPaymentService;
use App\Services\Ecommerce\PickupFulfillmentService;
use App\Services\Ecommerce\ShippingFulfillmentService;
use App\Services\Ecommerce\OrderBranchInventoryService;
use Carbon\Carbon;
use App\Support\BranchEmailPresentation;
use App\Support\Pricing\ProductPricing;
use App\Support\WorkspaceType;
use App\Support\BookingNotes;
use App\Support\FrontendUrlResolver;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class PublicCheckoutController extends Controller
{
    use ResolvesCurrentCustomer;

    public function __construct(
        protected VoucherEligibilityService $voucherEligibilityService,
        protected VoucherService $voucherService,
        protected BillplzService $billplzService,
        protected CartService $cartService,
        protected OrderReserveService $orderReserveService,
        protected ShippingService $shippingService,
        protected CustomerWalletService $customerWalletService,
        protected OrderPaymentService $orderPaymentService,
        protected PickupFulfillmentService $pickupFulfillmentService,
        protected ShippingFulfillmentService $shippingFulfillmentService,
        protected OrderBranchInventoryService $orderBranchInventoryService,
    )
    {
    }

    public function preview(Request $request)
    {
        $validated = $this->validateOrderRequest($request, false, false);
        $customer = $this->currentCustomer();
        $shippingMethod = $this->normalizeShippingMethod($validated['shipping_method'] ?? 'pickup');
        $itemsInput = $validated['items'] ?? [];
        $hasItemsInput = !empty($itemsInput);
        $cart = $hasItemsInput ? null : $this->resolveCart($customer, $validated['session_token'] ?? null);
        $cartHasItems = $cart && $cart->items()->count() > 0;

        if (!$cartHasItems && !$hasItemsInput) {
            return $this->respondError(__('Cart is empty.'), 422);
        }

        $calculation = $this->calculateTotals(
            $cartHasItems ? $cart : null,
            $itemsInput,
            $customer,
            $shippingMethod,
            $validated['voucher_code'] ?? null,
            $validated['customer_voucher_id'] ?? null,
            $validated['shipping_country'] ?? null,
            $validated['shipping_state'] ?? null,
            true,
        );

        if ($shippingMethod === 'pickup') {
            $this->pickupFulfillmentService->validate((int) $validated['store_location_id'], $calculation['items']);
        } else {
            $this->shippingFulfillmentService->assignBranches($calculation['items']);
        }
        $this->orderReserveService->validateStockForItems($calculation['items']);

        return $this->respond([
            'items' => $calculation['items'],
            'subtotal' => $calculation['subtotal'],
            'discount_total' => $calculation['discount_total'],
            'shipping_fee' => $calculation['shipping_fee'],
            'grand_total' => $calculation['grand_total'],
            'voucher' => $calculation['voucher'],
            'voucher_error' => $calculation['voucher_error'],
            'voucher_valid' => $calculation['voucher_valid'],
            'voucher_message' => $calculation['voucher_message'],
            'shipping' => $calculation['shipping'] ?? null,
        ]);
    }

    /**
     * Return pickup-enabled Branches with a server-side, whole-cart assessment.
     * This is advisory for the UI; createOrder revalidates under inventory locks.
     */
    public function pickupLocations(Request $request)
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.is_reward' => ['sometimes', 'boolean'],
            'items.*.reward_redemption_id' => ['nullable', 'integer', 'exists:loyalty_redemptions,id'],
            'session_token' => ['nullable', 'string', 'max:100'],
        ]);

        $customer = $this->currentCustomer();
        $itemsInput = $validated['items'] ?? [];
        $cart = $itemsInput === [] ? $this->resolveCart($customer, $validated['session_token'] ?? null) : null;
        if ((! $cart || $cart->items()->count() === 0) && $itemsInput === []) {
            return $this->respondError(__('Cart is empty.'), 422);
        }

        $calculation = $this->calculateTotals(
            $cart,
            $itemsInput,
            $customer,
            'pickup',
            null,
            null,
            null,
            null,
            true,
        );

        $locations = StoreLocation::query()
            ->where('is_active', true)
            ->where('is_pickup_available', true)
            ->orderBy('sort_order')->orderBy('name')->orderBy('id')
            ->get(['id', 'name', 'code', 'address_line1', 'address_line2', 'city', 'state', 'postcode', 'country', 'phone', 'opening_hours']);

        return $this->respond($locations->map(function (StoreLocation $location) use ($calculation) {
            $assessment = $this->pickupFulfillmentService->assess((int) $location->id, $calculation['items']);
            $codes = collect($assessment['unavailable_items'])->pluck('code');
            $reason = null;
            if (! $assessment['available']) {
                $reason = $codes->contains('product_unavailable')
                    ? __('Some items are not available at this Branch.')
                    : ($codes->contains('insufficient_branch_stock')
                        ? __('Insufficient stock at this Branch.')
                        : __('Branch unavailable for pickup.'));
            }

            return array_merge($location->toArray(), [
                'eligible' => (bool) $assessment['available'],
                'ineligibility_reason' => $reason,
            ]);
        })->values());
    }

    public function createOrder(Request $request)
    {
        // Example manual transfer payload:
        // {
        //     "items": [{"product_id": 1, "quantity": 2}],
        //     "payment_method": "manual_transfer",
        //     "bank_account_id": 3,
        //     "shipping_method": "pickup",
        //     "shipping_name": "John Doe",
        //     "shipping_phone": "0123456789",
        //     "shipping_address_line1": "123 Street",
        //     "shipping_city": "City",
        //     "shipping_state": "State",
        //     "shipping_country": "Country",
        //     "shipping_postcode": "12345"
        // }
        $validated = $this->validateOrderRequest($request, true);
        $type = WorkspaceType::fromRequest($request);

        $customer = $this->currentCustomer();

        $shippingMethod = $this->normalizeShippingMethod($validated['shipping_method']);
        $itemsInput = $validated['items'] ?? [];
        $hasItemsInput = !empty($itemsInput);
        $cart = $hasItemsInput ? null : $this->resolveCart($customer, $validated['session_token'] ?? null);
        $cartHasItems = $cart && $cart->items()->count() > 0;

        if (!$cartHasItems && !$hasItemsInput) {
            return $this->respondError(__('Cart is empty.'), 422);
        }

        $calculation = $this->calculateTotals(
            $cartHasItems ? $cart : null,
            $itemsInput,
            $customer,
            $shippingMethod,
            $validated['voucher_code'] ?? null,
            $validated['customer_voucher_id'] ?? null,
            $validated['shipping_country'] ?? null,
            $validated['shipping_state'] ?? null,
        );

        $fulfillmentBranchId = null;
        if ($shippingMethod === 'pickup') {
            $fulfillmentBranchId = (int) $validated['store_location_id'];
            $this->pickupFulfillmentService->validate((int) $validated['store_location_id'], $calculation['items']);
        } else {
            $shippingAssignments = $this->shippingFulfillmentService->assignBranches($calculation['items']);
            $branchIds = collect($shippingAssignments)->pluck('id')->map(fn ($id) => (int) $id)->unique();
            $fulfillmentBranchId = $branchIds->count() === 1 ? $branchIds->first() : null;
        }

        if ((!empty($validated['voucher_code']) || !empty($validated['customer_voucher_id'])) && (!$calculation['voucher_result'] || !$calculation['voucher_result']['is_valid'])) {
            return $this->respond(null, $calculation['voucher_error'] ?? __('Invalid voucher'), false, 422);
        }

        $bankAccount = null;
        if (($validated['payment_method'] ?? 'manual_transfer') === 'manual_transfer' && empty($validated['bank_account_id'])) {
            return $this->respondError(__('bank_account_id is required for manual transfer.'), 422);
        }

        if (!empty($validated['bank_account_id'])) {
            $bankAccount = BankAccount::where('type', $type)
                ->where('is_active', true)
                ->find($validated['bank_account_id']);

            if (!$bankAccount) {
                return $this->respondError(__('Selected bank account is not available.'), 422);
            }
        }

        if (!$customer && !empty($validated['customer'])) {
            $customer = Customer::firstOrCreate(
                ['email' => $validated['customer']['email']],
                [
                    'name' => $validated['customer']['name'],
                    'phone' => $validated['customer']['phone'] ?? null,
                    'password' => bcrypt(str()->random(10)),
                    'is_active' => true,
                ]
            );
        }

        $paymentMethod = $this->normalizeRequestedPaymentMethod((string) ($validated['payment_method'] ?? 'manual_transfer'));
        $gatewayKey = match ($paymentMethod) {
            'billplz_credit_card' => 'billplz_card',
            'billplz_online_banking' => 'billplz_fpx',
            'customer_balance' => 'customer_balance',
            default => 'manual_transfer',
        };
        $checkoutGatewayAvailable = PaymentGateway::query()
            ->where('type', $type)
            ->where('key', $gatewayKey)
            ->where('is_active', true)
            ->where('allow_checkout', true)
            ->exists();
        if (! $checkoutGatewayAvailable) {
            return $this->respondError(__('Selected payment gateway is not available for checkout.'), 422);
        }
        if ($paymentMethod === 'customer_balance' && (! $customer || ! $customer->is_active)) {
            return $this->respondError(__('Customer Balance is available to active signed-in customers only.'), 422);
        }
        $selectedGatewayOption = $this->resolveBillplzGatewayOption($validated, $type, $paymentMethod);
        if (
            $paymentMethod === 'billplz_online_banking'
            && $selectedGatewayOption
            && strtoupper((string) $selectedGatewayOption->code) !== 'MB2U0227'
        ) {
            Log::warning('Online banking direct routing hotfix currently only supports Maybank (MB2U0227); fallback to generic Billplz.', [
                'payment_method' => $paymentMethod,
                'billplz_gateway_option_id' => $selectedGatewayOption->id,
                'selected_gateway_code' => $selectedGatewayOption->code,
                'type' => $type,
            ]);
            $selectedGatewayOption = null;
        }
        if (str_starts_with($paymentMethod, 'billplz_') && ! $selectedGatewayOption) {
            Log::warning('Billplz payment option missing; falling back to generic Billplz flow.', [
                'payment_method' => $paymentMethod,
                'billplz_gateway_option_id' => data_get($validated, 'billplz_gateway_option_id'),
                'type' => $type,
            ]);
        }
        $shippingName = $validated['shipping_name'] ?? data_get($validated, 'customer.name') ?? $customer?->name;
        $shippingPhone = $validated['shipping_phone'] ?? data_get($validated, 'customer.phone') ?? $customer?->phone;
        $shippingAddressLine1 = $validated['shipping_address_line1'] ?? ($validated['shipping_address'] ?? null);
        $billingSameAsShipping = filter_var(
            $validated['billing_same_as_shipping'] ?? true,
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );
        $billingSameAsShipping = $billingSameAsShipping ?? true;

        if ($billingSameAsShipping) {
            $billingName = $shippingName;
            $billingPhone = $shippingPhone;
            $billingAddressLine1 = $shippingAddressLine1;
            $billingAddressLine2 = $validated['shipping_address_line2'] ?? null;
            $billingCity = $validated['shipping_city'] ?? null;
            $billingState = $validated['shipping_state'] ?? null;
            $billingPostcode = $validated['shipping_postcode'] ?? null;
            $billingCountry = $validated['shipping_country'] ?? 'MY';
        } else {
            $billingName = $validated['billing_name'] ?? null;
            $billingPhone = $validated['billing_phone'] ?? null;
            $billingAddressLine1 = $validated['billing_address_line1'] ?? null;
            $billingAddressLine2 = $validated['billing_address_line2'] ?? null;
            $billingCity = $validated['billing_city'] ?? null;
            $billingState = $validated['billing_state'] ?? null;
            $billingPostcode = $validated['billing_postcode'] ?? null;
            $billingCountry = $validated['billing_country'] ?? 'MY';
        }

        $paymentProvider = $paymentMethod === 'customer_balance' ? 'internal_wallet' : (str_starts_with($paymentMethod, 'billplz_') ? 'billplz' : 'manual');
        $billplzUrl = null;
        $billplzId = null;

        try {
            [$order, $billplzUrl, $billplzId] = DB::transaction(function () use ($validated, $customer, $calculation, $paymentMethod, $paymentProvider, $shippingAddressLine1, $shippingName, $shippingPhone, $bankAccount, $shippingMethod, $billingSameAsShipping, $billingName, $billingPhone, $billingAddressLine1, $billingAddressLine2, $billingCity, $billingState, $billingPostcode, $billingCountry, $type, $selectedGatewayOption, $fulfillmentBranchId) {
                if ($shippingMethod === 'pickup') {
                    // Revalidate and lock every exact Branch inventory row in the same
                    // transaction as the legacy global reservation and Order creation.
                    $this->pickupFulfillmentService->validate((int) $validated['store_location_id'], $calculation['items'], true);
                } else {
                    // Priority is re-evaluated under locks so a stale candidate is
                    // never persisted when a later configured Branch can fulfil.
                    $shippingAssignments = $this->shippingFulfillmentService->assignBranches($calculation['items'], true);
                    $branchIds = collect($shippingAssignments)->pluck('id')->map(fn ($id) => (int) $id)->unique();
                    $fulfillmentBranchId = $branchIds->count() === 1 ? $branchIds->first() : null;
                }
                $order = Order::create([
                    'order_number' => $this->generateOrderNumber(),
                    'customer_id' => $customer?->id,
                    'status' => 'pending',
                    'payment_status' => 'unpaid',
                    'payment_method' => $paymentMethod,
                    'requested_payment_method' => $paymentMethod,
                    'payment_provider' => $paymentProvider,
                    'payment_gateway_id' => null,
                    'selected_gateway_code' => $selectedGatewayOption?->code,
                    'selected_gateway_name' => $selectedGatewayOption?->name,
                    'billplz_gateway_option_id' => $selectedGatewayOption?->id,
                    'bank_account_id' => $bankAccount?->id,
                    'pickup_or_shipping' => $shippingMethod,
                    'pickup_store_id' => $shippingMethod === 'pickup' ? ($validated['store_location_id'] ?? null) : null,
                    // Pickup is customer-selected; shipping is system-selected by
                    // configured priority. Both are deterministic before reserve.
                    'store_location_id' => $fulfillmentBranchId,
                    'subtotal' => $calculation['subtotal'],
                    'discount_total' => $calculation['discount_total'],
                    'shipping_fee' => $calculation['shipping_fee'],
                    'grand_total' => $calculation['grand_total'],
                    'voucher_code_snapshot' => $calculation['voucher']['code'] ?? ($validated['voucher_code'] ?? null),
                    'placed_at' => Carbon::now(),
                    'shipping_name' => $shippingName,
                    'shipping_phone' => $shippingPhone,
                    'shipping_address_line1' => $shippingAddressLine1,
                    'shipping_address_line2' => $validated['shipping_address_line2'] ?? null,
                    'shipping_city' => $validated['shipping_city'] ?? null,
                    'shipping_state' => $validated['shipping_state'] ?? null,
                    'shipping_country' => $validated['shipping_country'] ?? null,
                    'shipping_postcode' => $validated['shipping_postcode'] ?? null,
                    'billing_same_as_shipping' => $billingSameAsShipping,
                    'billing_name' => $billingName,
                    'billing_phone' => $billingPhone,
                    'billing_address_line1' => $billingAddressLine1,
                    'billing_address_line2' => $billingAddressLine2,
                    'billing_city' => $billingCity,
                    'billing_state' => $billingState,
                    'billing_postcode' => $billingPostcode,
                    'billing_country' => $billingCountry,
                ]);

                if ($customer) {
                    $order->setRelation('customer', $customer);
                }

                foreach ($calculation['items'] as $itemIndex => $item) {
                    $resolvedUnitCost = (float) ($item['variant_cost'] ?? $item['product_cost'] ?? 0);
                    $orderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'fulfillment_store_location_id' => $shippingMethod === 'pickup' ? $fulfillmentBranchId : (int) $shippingAssignments[$itemIndex]->id,
                        'product_id' => $item['product_id'],
                        'product_variant_id' => $item['product_variant_id'] ?? null,
                        'product_name_snapshot' => $item['name'],
                        'sku_snapshot' => $item['sku'] ?? null,
                        'variant_name_snapshot' => $item['variant_name'] ?? null,
                        'variant_sku_snapshot' => $item['variant_sku'] ?? null,
                        'price_snapshot' => $item['unit_price'],
                        'variant_price_snapshot' => $item['variant_price'] ?? null,
                        'variant_cost_snapshot' => $item['variant_cost'] ?? null,
                        'cost_price_snapshot' => $resolvedUnitCost,
                        'cost_amount_snapshot' => round($resolvedUnitCost * (int) ($item['quantity'] ?? 0), 2),
                        'quantity' => $item['quantity'],
                        'line_total' => $item['line_total'],
                        'is_reward' => $item['is_reward'] ?? false,
                        'reward_redemption_id' => $item['reward_redemption_id'] ?? null,
                        'locked' => $item['locked'] ?? false,
                    ]);

                    if (!empty($item['reward_redemption_id'])) {
                        $redemption = $item['reward_redemption_id']
                            ? $customer?->loyaltyRedemptions()->where('id', $item['reward_redemption_id'])->first()
                            : null;

                        if ($redemption) {
                            $meta = $redemption->meta ?? [];
                            $meta['order_id'] = $order->id;
                            $meta['order_item_id'] = $orderItem->id;
                            $redemption->meta = $meta;
                            $redemption->status = 'completed';
                            $redemption->store_location_id = $shippingMethod === 'pickup' ? $fulfillmentBranchId : (int) $shippingAssignments[$itemIndex]->id;
                            $redemption->save();
                        }
                    }
                }

                if ($shippingMethod === 'shipping') {
                    $groups = collect($calculation['items'])->map(fn ($item, $index) => [
                        'branch_id' => (int) $shippingAssignments[$index]->id,
                        'item' => $item,
                    ])->groupBy('branch_id')->map(fn ($lines, $branchId) => [
                        'branch_id' => (int) $branchId,
                        'items' => $lines->pluck('item')->values()->all(),
                    ])->values();
                    foreach ($groups as $group) {
                        \App\Models\Ecommerce\OrderFulfillment::create([
                            'order_id' => $order->id,
                            'store_location_id' => $group['branch_id'],
                            'status' => 'pending',
                        ]);
                    }
                    $this->orderBranchInventoryService->reserveGroups($order, $groups->all(), $this->orderReserveService->getReserveMinutes());
                } elseif ($this->orderBranchInventoryService->isActive((int) $fulfillmentBranchId)) {
                    $this->orderBranchInventoryService->reserve(
                        $order,
                        $calculation['items'],
                        $this->orderReserveService->getReserveMinutes(),
                    );
                } else {
                    // Pre-cutover compatibility. Activation remains guarded until
                    // every operational writer uses the Branch boundary.
                    $this->orderReserveService->reserveStockForItems($calculation['items']);
                }

                if (!empty($calculation['voucher']) && $calculation['voucher']['discount_amount'] > 0) {
                    $voucher = $calculation['voucher'];
                    $scopeSnapshot = null;
                    if (!empty($calculation['voucher_result'])) {
                        $scopeSnapshot = [
                            'scope_type' => $calculation['voucher_result']['voucher']['scope_type'] ?? 'all',
                            'eligible_subtotal' => $calculation['voucher_result']['eligible_subtotal'] ?? 0,
                            'affected_items' => $calculation['voucher_result']['affected_items'] ?? [],
                            'display_scope_text' => $calculation['voucher_result']['display_scope_text'] ?? null,
                        ];
                    }
                    OrderVoucher::create([
                        'order_id' => $order->id,
                        'voucher_id' => $voucher['id'] ?? null,
                        'customer_voucher_id' => $voucher['customer_voucher_id'] ?? null,
                        'code_snapshot' => $voucher['code'],
                        'discount_amount' => $voucher['discount_amount'],
                        'scope_snapshot' => $scopeSnapshot,
                    ]);

                    if (!empty($voucher['id'])) {
                        $this->voucherService->recordUsage(
                            $voucher['id'],
                            $customer?->id,
                            $order->id,
                            $voucher['customer_voucher_id'] ?? null,
                            $voucher['discount_amount'] ?? null,
                        );
                    }
                }

                $this->removeOrderedCartItems($customer, $validated['session_token'] ?? null, $calculation['items']);

                if ($paymentMethod === 'customer_balance' && (float) $order->grand_total > 0) {
                    $this->customerWalletService->payForCheckout($customer, $type, $order->id, $order->order_number, (string) $order->grand_total);
                    $order->forceFill(['status' => 'processing', 'payment_status' => 'paid', 'paid_at' => now()])->save();
                    $this->orderPaymentService->handlePaid($order->fresh(['items', 'customer']));
                }

                $billplzUrl = null;
                $billplzId = null;

                if ($paymentProvider === 'billplz') {
                    $billResponse = $this->billplzService->createBill(
                        $order,
                        $type,
                        $selectedGatewayOption?->code,
                        (array) data_get($selectedGatewayOption?->meta, 'billplz_payload', []),
                    );
                    $billplzId = data_get($billResponse, 'id');
                    $billplzUrl = data_get($billResponse, 'url');

                    if (!$billplzId || !$billplzUrl) {
                        throw new RuntimeException('Invalid Billplz response.');
                    }

                    $order->payment_reference = $billplzId;
                    $order->payment_url = $billplzUrl;
                    $order->payment_meta = [
                        'provider' => 'billplz',
                        'bill_id' => $billplzId,
                        'collection_id' => data_get($billResponse, 'collection_id'),
                        'state' => data_get($billResponse, 'state'),
                        'reference_1' => data_get($billResponse, 'reference_1'),
                    ];
                    $order->save();

                    BillplzBill::updateOrCreate(
                        ['billplz_id' => $billplzId],
                        [
                            'order_id' => $order->id,
                            'collection_id' => data_get($billResponse, 'collection_id'),
                            'state' => data_get($billResponse, 'state'),
                            'paid' => false,
                            'amount' => data_get($billResponse, 'amount'),
                            'payload' => $billResponse,
                        ]
                    );
                }

                return [$order, $billplzUrl, $billplzId];
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Failed to create order', [
                'error' => $exception->getMessage(),
                'payment_method' => $paymentMethod,
            ]);

            $status = $exception instanceof RuntimeException ? 422 : 500;
            $message = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : __('Unable to create order, please try again later.');

            return $this->respondError($message, $status);
        }

        return $this->respond([
            'order_id' => $order->id,
            'order_no' => $order->order_number,
            'grand_total' => $order->grand_total,
            'payment_status' => $order->payment_status,
            'status' => $order->status,
            'payment_method' => $paymentMethod,
            'payment_provider' => $paymentProvider,
            'payment_reference' => $billplzId,
            'payment_url' => $billplzUrl,
            'payment' => [
                'provider' => $paymentProvider,
                'billplz_id' => $billplzId,
                'billplz_url' => $billplzUrl,
            ],
            'bank_account' => $bankAccount ? [
                'id' => $bankAccount->id,
                'bank_name' => $bankAccount->bank_name,
                'account_name' => $bankAccount->account_name,
                'account_number' => $bankAccount->account_number,
                'account_no' => $bankAccount->account_number,
                'branch' => $bankAccount->branch,
                'logo_url' => $bankAccount->logo_url,
                'qr_image_url' => $bankAccount->qr_image_url,
                'label' => $bankAccount->label,
                'swift_code' => $bankAccount->swift_code,
                'instructions' => $bankAccount->instructions,
            ] : null,
            'voucher' => $calculation['voucher_result'] && $calculation['voucher_result']['is_valid'] ? [
                'code' => $calculation['voucher']['code'] ?? null,
                'discount_amount' => $calculation['voucher']['discount_amount'] ?? 0,
            ] : null,
        ]);
    }

    public function lookup(Request $request)
    {
        $validated = $request->validate([
            'order_no' => ['nullable', 'string', 'required_without:order_id'],
            'order_id' => ['nullable', 'integer', 'required_without:order_no'],
        ]);

        $orderQuery = Order::with([
            'bankAccount',
            'uploads',
            'pickupStore',
            'customer',
            'items.product.coverImage',
            'serviceItems',
        ])
            ->when(! empty($validated['order_no']), fn($query) => $query->where('order_number', $validated['order_no']));

        if (!empty($validated['order_id'])) {
            $orderQuery->where('id', $validated['order_id']);
        }

        $order = $orderQuery->first();

        if (!$order) {
            return $this->respondError(__('Order not found.'), 404);
        }

        $contactName = trim((string) ($order->shipping_name ?: $order->billing_name ?: $order->customer?->name ?: ''));
        $contactPhone = trim((string) ($order->shipping_phone ?: $order->billing_phone ?: $order->customer?->phone ?: ''));
        $contactEmail = trim((string) ($order->customer?->email ?: ''));

        // Booking cart checkout links via order_items.booking_id (not order_service_items).
        $bookingIds = collect()
            ->merge($order->items->pluck('booking_id'))
            ->merge($order->serviceItems->pluck('booking_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $linkedBookings = $bookingIds->isEmpty()
            ? collect()
            : Booking::query()
                ->with([
                    'customer:id,name,phone,email',
                    'service:id,name,cn_name',
                    'staff:id,name',
                    'storeLocation:id,name',
                    'itemPhotos',
                ])
                ->whereIn('id', $bookingIds->all())
                ->orderBy('start_at')
                ->get();

        // Booking checkout stores guest email on the booking row, not the order.
        if (($contactEmail === '' || $contactName === '' || $contactPhone === '') && $linkedBookings->isNotEmpty()) {
            $booking = $linkedBookings->first();
            if ($contactName === '') {
                $contactName = trim((string) ($booking->billing_name ?: $booking->guest_name ?: $booking->customer?->name ?: ''));
            }
            if ($contactPhone === '') {
                $contactPhone = trim((string) ($booking->billing_phone ?: $booking->guest_phone ?: $booking->customer?->phone ?: ''));
            }
            if ($contactEmail === '') {
                $contactEmail = trim((string) ($booking->billing_email ?: $booking->guest_email ?: $booking->customer?->email ?: ''));
            }
        }

        $amountByBookingId = $order->items
            ->filter(function ($item) {
                $lineType = strtolower((string) ($item->line_type ?? ''));

                return in_array($lineType, ['booking_deposit', 'booking_addon'], true)
                    && (int) ($item->booking_id ?? 0) > 0;
            })
            ->groupBy(fn ($item) => (int) $item->booking_id)
            ->map(function ($rows) {
                return round((float) $rows->sum(fn ($row) => (float) ($row->effective_line_total ?? $row->line_total_snapshot ?? $row->line_total ?? 0)), 2);
            });

        $bookingSummaries = $linkedBookings->map(function (Booking $booking) use ($amountByBookingId) {
            $serviceName = trim((string) ($booking->service?->name ?? ''));
            $serviceCnName = trim((string) ($booking->service?->cn_name ?? ''));
            $staffName = trim((string) ($booking->staff?->name ?? ''));
            $branchName = trim((string) ($booking->storeLocation?->name ?? ''));
            $amount = $amountByBookingId->get((int) $booking->id);
            if ($amount === null) {
                $amount = round((float) ($booking->deposit_amount ?? 0), 2);
            }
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

            $photos = $booking->itemPhotos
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
                'amount' => $amount,
                'add_ons' => $addOns,
                'customer_remarks' => $remarks,
                'photos' => $photos,
            ];
        })->values()->all();

        $itemSummaries = $order->items
            ->filter(function ($item) {
                $lineType = strtolower((string) ($item->line_type ?? ''));
                // Hide internal booking deposit/addon rows from ecommerce-style item confirmation.
                return ! in_array($lineType, ['booking_deposit', 'booking_addon'], true);
            })
            ->map(function ($item) {
                $name = trim((string) ($item->display_name_snapshot ?: $item->product_name_snapshot ?: ''));
                $variant = trim((string) ($item->variant_name_snapshot ?? ''));
                $qty = max(1, (int) ($item->quantity ?? 0));
                $lineTotal = round((float) ($item->effective_line_total ?? $item->line_total_snapshot ?? $item->line_total ?? 0), 2);
                $unitPrice = round((float) ($item->effective_unit_price ?? $item->unit_price_snapshot ?? $item->price_snapshot ?? ($qty > 0 ? $lineTotal / $qty : 0)), 2);
                $imageUrl = $item->product?->cover_image_url ?: null;

                return [
                    'name' => $name !== '' ? $name : 'Item',
                    'variant_name' => $variant !== '' ? $variant : null,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'image_url' => is_string($imageUrl) && $imageUrl !== '' ? $imageUrl : null,
                ];
            })
            ->values()
            ->all();

        $bankAccount = $order->bankAccount ? [
            'id' => $order->bankAccount->id,
            'bank_name' => $order->bankAccount->bank_name,
            'account_name' => $order->bankAccount->account_name,
            'account_number' => $order->bankAccount->account_number,
            'account_no' => $order->bankAccount->account_number,
            'branch' => $order->bankAccount->branch,
            'logo_url' => $order->bankAccount->logo_url,
            'qr_image_url' => $order->bankAccount->qr_image_url,
            'label' => $order->bankAccount->label,
            'swift_code' => $order->bankAccount->swift_code,
            'instructions' => $order->bankAccount->instructions,
        ] : null;

        $uploads = $order->uploads
            ->where('type', 'payment_slip')
            ->values()
            ->map(fn($upload) => [
                'id' => $upload->id,
                'file_url' => $upload->file_url,
                'note' => $upload->note,
                'status' => $upload->status,
                'created_at' => $upload->created_at?->toDateTimeString(),
            ]);

        return $this->respond([
            'order_id' => $order->id,
            'order_no' => $order->order_number,
            'grand_total' => $order->grand_total,
            'payment_method' => $order->payment_method,
            'payment_provider' => $order->payment_provider,
            'payment_reference' => $order->payment_reference,
            'payment_url' => $order->payment_url,
            'payment_status' => $order->payment_status,
            'status' => $order->status,
            'contact_name' => $contactName !== '' ? $contactName : null,
            'contact_phone' => $contactPhone !== '' ? $contactPhone : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'bookings' => $bookingSummaries,
            'items' => $itemSummaries,
            'receipt_public_url' => $this->resolveReceiptUrl($order),
            'bank_account' => $bankAccount,
            'pickup_store' => $order->pickupStore ? [
                'id' => $order->pickupStore->id,
                'name' => $order->pickupStore->name,
                'address_line1' => $order->pickupStore->address_line1,
                'address_line2' => $order->pickupStore->address_line2,
                'city' => $order->pickupStore->city,
                'state' => $order->pickupStore->state,
                'postcode' => $order->pickupStore->postcode,
                'country' => $order->pickupStore->country,
                'phone' => $order->pickupStore->phone,
            ] : null,
            'uploads' => $uploads,
        ]);
    }

    protected function resolveReceiptUrl(Order $order): ?string
    {
        $token = OrderReceiptToken::query()
            ->where('order_id', $order->id)
            ->latest('id')
            ->first();

        if (! $token) {
            $token = OrderReceiptToken::create([
                'order_id' => $order->id,
                'token' => Str::random(40),
                'expires_at' => now()->addDays(30),
            ]);
        }

        return FrontendUrlResolver::resolveBaseUrl() . '/api/proxy/public/receipt/' . $token->token;
    }

    public function uploadSlip(Request $request, Order $order)
    {
        if ($order->payment_method !== 'manual_transfer') {
            return $this->respondError(__('Order does not support manual transfer uploads.'), 422);
        }

        if ($order->payment_status === 'paid' || in_array($order->status, ['cancelled', 'completed'], true)) {
            return $this->respondError(__('Payment slip upload is no longer allowed.'), 422);
        }

        if (! in_array($order->status, ['pending', 'processing', 'reject_payment_proof'], true)) {
            return $this->respondError(__('Order is not eligible for slip upload.'), 422);
        }

        $slip = $request->file('slip');
        Log::info('payment_slip.upload.attempt', [
            'order_id' => $order->id,
            'order_no' => $order->order_number,
            'has_file' => $request->hasFile('slip'),
            'client_mime' => $slip?->getClientMimeType(),
            'detected_mime' => $slip?->getMimeType(),
            'size' => $slip?->getSize(),
            'original_name' => $slip?->getClientOriginalName(),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
        ]);

        if (! $request->hasFile('slip')) {
            return $this->respondError(__('Payment slip file was missing. Please choose a file and try again.'), 422);
        }

        $validated = $request->validate([
            'slip' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'note' => ['nullable', 'string'],
        ]);

        $filePath = $request->file('slip')->store('order-slips', 'public');

        $result = DB::transaction(function () use ($order, $filePath, $validated) {
            $existingSlips = $order->uploads()
                ->where('type', 'payment_slip')
                ->lockForUpdate()
                ->get();
            $pathsToDelete = [];

            $primarySlip = $existingSlips->first();
            $isReupload = (bool) $primarySlip;
            if ($primarySlip) {
                if ($primarySlip->file_path) {
                    $pathsToDelete[] = $primarySlip->file_path;
                }

                $primarySlip->fill([
                    'file_path' => $filePath,
                    'note' => $validated['note'] ?? null,
                    'status' => 'pending',
                    'reviewed_by' => null,
                    'reviewed_at' => null,
                ]);
                $primarySlip->save();
            } else {
                $primarySlip = OrderUpload::create([
                    'order_id' => $order->id,
                    'type' => 'payment_slip',
                    'file_path' => $filePath,
                    'note' => $validated['note'] ?? null,
                    'status' => 'pending',
                ]);
            }

            $existingSlips->skip(1)->each(function (OrderUpload $slip) use (&$pathsToDelete) {
                if ($slip->file_path) {
                    $pathsToDelete[] = $slip->file_path;
                }
                $slip->delete();
            });

            if (in_array($order->status, ['pending', 'reject_payment_proof'], true)) {
                $order->status = 'processing';
                $order->save();
            }

            return [
                'upload' => $primarySlip->fresh(),
                'paths' => $pathsToDelete,
                'status' => $order->status,
                'is_reupload' => $isReupload,
            ];
        });

        foreach (array_unique($result['paths']) as $path) {
            Storage::disk('public')->delete($path);
        }

        $this->notifyOrderPaymentProofUploaded(
            $order->fresh(['customer', 'storeLocation', 'items', 'serviceItems']),
            (bool) $result['is_reupload'],
        );

        $upload = $result['upload'];

        return $this->respond([
            'upload' => [
                'id' => $upload->id,
                'file_url' => $upload->file_url,
                'note' => $upload->note,
                'status' => $upload->status,
                'created_at' => $upload->created_at,
            ],
            'latest_slip_url' => $upload->file_url,
            'status' => $result['status'] === 'processing' ? 'processing' : 'pending verification',
        ], __('Payment slip uploaded.'));
    }

    protected function validateOrderRequest(Request $request, bool $requirePaymentMethod = false, bool $requireBillingFields = true): array
    {
        return $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.product_id' => ['required_with:items', 'integer', 'exists:products,id'],
            'items.*.product_variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1'],
            'items.*.is_reward' => ['sometimes', 'boolean'],
            'items.*.reward_redemption_id' => ['nullable', 'integer', 'exists:loyalty_redemptions,id'],
            'voucher_code' => ['nullable', 'string'],
            'customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id'],
            'shipping_method' => ['required', 'in:pickup,shipping,self_pickup'],
            'store_location_id' => ['required_unless:shipping_method,shipping', 'integer'],
            'shipping_postcode' => ['nullable', 'string'],
            'customer' => ['nullable', 'array'],
            'customer.name' => ['required_with:customer', 'string'],
            'customer.email' => ['required_with:customer', 'email'],
            'customer.phone' => ['nullable', 'string'],
            'billing_address' => ['nullable', 'string'],
            'shipping_address' => ['nullable', 'string'],
            'shipping_name' => [
                'nullable',
                'string',
                Rule::requiredIf(fn() => ($request->input('shipping_method') === 'self_pickup') || str_starts_with((string) $request->input('payment_method'), 'billplz_')),
            ],
            'shipping_phone' => [
                'nullable',
                'string',
                Rule::requiredIf(fn() => ($request->input('shipping_method') === 'self_pickup') || str_starts_with((string) $request->input('payment_method'), 'billplz_')),
            ],
            'shipping_address_line1' => ['nullable', 'string'],
            'shipping_address_line2' => ['nullable', 'string'],
            'shipping_city' => ['nullable', 'string'],
            'shipping_state' => ['nullable', 'string'],
            'shipping_country' => ['nullable', 'string'],
            'billing_same_as_shipping' => ['nullable', 'boolean'],
            'billing_name' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_phone' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_address_line1' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_address_line2' => ['nullable', 'string'],
            'billing_city' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_state' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_postcode' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'billing_country' => [
                Rule::requiredIf(fn() => $requireBillingFields && $request->boolean('billing_same_as_shipping') === false),
                'nullable',
                'string',
            ],
            'session_token' => ['nullable', 'string', 'max:100'],
            'payment_method' => [$requirePaymentMethod ? 'required' : 'nullable', 'string', 'in:manual_transfer,billplz_fpx,billplz_card,billplz_online_banking,billplz_credit_card,customer_balance'],
            'bank_account_id' => [
                $requirePaymentMethod ? 'required_if:payment_method,manual_transfer' : 'nullable',
                'nullable',
                'integer',
                'exists:bank_accounts,id',
            ],
            'billplz_gateway_option_id' => ['nullable', 'integer', 'exists:billplz_payment_gateway_options,id'],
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
            $hasActiveOnlineOptions = BillplzPaymentGatewayOption::query()
                ->where('type', $type)
                ->where('gateway_group', 'online_banking')
                ->where('is_active', true)
                ->exists();
            if (! $optionId) {
                if (! $hasActiveOnlineOptions) {
                    return null;
                }
                throw ValidationException::withMessages([
                    'billplz_gateway_option_id' => __('Please select an online banking option.'),
                ])->status(422);
            }

            $option = BillplzPaymentGatewayOption::query()
                ->where('type', $type)
                ->where('gateway_group', 'online_banking')
                ->where('is_active', true)
                ->find($optionId);

            if (! $option) {
                if (! $hasActiveOnlineOptions) {
                    return null;
                }
                throw ValidationException::withMessages([
                    'billplz_gateway_option_id' => __('Selected online banking option is not available.'),
                ])->status(422);
            }

            return $option;
        }

        $cardOption = BillplzPaymentGatewayOption::query()
            ->where('type', $type)
            ->where('gateway_group', 'credit_card')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('sort_order')
            ->first();

        return $cardOption;
    }

    protected function normalizeShippingMethod(string $shippingMethod): string
    {
        return $shippingMethod === 'self_pickup' ? 'pickup' : $shippingMethod;
    }

    protected function resolveCart(?Customer $customer, ?string $sessionToken): ?Cart
    {
        if ($customer?->id) {
            return Cart::where('customer_id', $customer->id)
                ->where('status', 'open')
                ->first();
        }

        if ($sessionToken) {
            return Cart::where('session_token', $sessionToken)
                ->whereNull('customer_id')
                ->where('status', 'open')
                ->first();
        }

        return null;
    }

    protected function calculateTotals(
        ?Cart $cart,
        array $itemsInput,
        ?Customer $customer,
        string $shippingMethod,
        ?string $voucherCode,
        ?int $customerVoucherId,
        ?string $shippingCountry,
        ?string $shippingState,
        bool $allowMissingShippingAddress = false,
    ): array
    {
        $items = [];
        $subtotal = 0;

        if ($cart && $cart->items()->count() > 0) {
            $cart->loadMissing(['items.product', 'items.productVariant']);

            foreach ($cart->items as $cartItem) {
                $product = $cartItem->product;

                if (!$product || (!$cartItem->is_reward && !$product->is_active)) {
                    throw ValidationException::withMessages([
                        'items' => __('An item in your cart is no longer available.'),
                    ])->status(422);
                }

                if ($cartItem->is_reward) {
                    if (!$customer) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward item is invalid or not owned by customer.'),
                        ])->status(422);
                    }

                    $redemption = $cartItem->reward_redemption_id
                        ? $customer->loyaltyRedemptions()
                            ->where('id', $cartItem->reward_redemption_id)
                            ->whereIn('status', ['pending', 'active'])
                            ->with('reward')
                            ->first()
                        : null;

                    if (!$redemption || !$redemption->reward) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward item is invalid or not owned by customer.'),
                        ])->status(422);
                    }

                    if ($redemption->reward->type !== 'product') {
                        throw ValidationException::withMessages([
                            'items' => __('Invalid reward type.'),
                        ])->status(422);
                    }

                    if ((int) $redemption->reward->product_id !== (int) $product->id) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward product mismatch.'),
                        ])->status(422);
                    }

                    if (data_get($redemption->meta, 'order_item_id')) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward already used.'),
                        ])->status(422);
                    }

                    $items[] = [
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'quantity' => 1,
                        'unit_price' => 0.0,
                        'line_total' => 0.0,
                        'is_reward' => true,
                        'reward_redemption_id' => $cartItem->reward_redemption_id,
                        'locked' => true,
                    ];

                    continue;
                }

                if ($product->is_reward_only) {
                    throw ValidationException::withMessages([
                        'items' => __('Reward-only products cannot be purchased.'),
                    ])->status(422);
                }

                $variant = $this->resolveVariantForCheckout($product, $cartItem->product_variant_id);
                $pricing = ProductPricing::build($product, $variant);
                $unitPrice = (float) $pricing['effective_price'];
                $lineTotal = $unitPrice * (int) $cartItem->quantity;
                $priceChangeReason = ProductPricing::resolvePriceChangeReason(
                    (float) $cartItem->unit_price_snapshot,
                    $pricing,
                );
                $items[] = [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'variant_name' => $variant?->title,
                    'variant_sku' => $variant?->sku,
                    'variant_price' => $variant?->price,
                    'variant_cost' => $variant?->is_bundle ? $variant?->derivedCostPrice() : $variant?->cost_price,
                    'product_cost' => $product->cost_price,
                    'quantity' => (int) $cartItem->quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'original_price' => $pricing['original_price'],
                    'sale_price' => $pricing['sale_price'],
                    'sale_price_start_at' => $pricing['sale_price_start_at'],
                    'sale_price_end_at' => $pricing['sale_price_end_at'],
                    'is_on_sale' => $pricing['is_on_sale'],
                    'effective_price' => $pricing['effective_price'],
                    'discount_percent' => $pricing['discount_percent'],
                    'price_changed' => $priceChangeReason !== null,
                    'price_change_reason' => $priceChangeReason,
                    'is_reward' => false,
                    'reward_redemption_id' => null,
                    'locked' => false,
                ];
                $subtotal += $lineTotal;
            }
        } else {
            if (empty($itemsInput)) {
                throw ValidationException::withMessages([
                    'items' => __('Cart is empty.'),
                ])->status(422);
            }

            foreach ($itemsInput as $input) {
                $isReward = (bool) ($input['is_reward'] ?? false);
                $redemptionId = $input['reward_redemption_id'] ?? null;
                $product = Product::find($input['product_id'] ?? null);

                if (!$product || (!$isReward && !$product->is_active)) {
                    throw ValidationException::withMessages([
                        'items' => __('An item in your cart is no longer available.'),
                    ])->status(422);
                }

                if ($isReward) {
                    if (!$customer) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward item is invalid or not owned by customer.'),
                        ])->status(422);
                    }

                    $redemption = $redemptionId
                        ? $customer->loyaltyRedemptions()
                            ->where('id', $redemptionId)
                            ->whereIn('status', ['pending', 'active'])
                            ->with('reward')
                            ->first()
                        : null;

                    if (!$redemption || !$redemption->reward) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward item is invalid or not owned by customer.'),
                        ])->status(422);
                    }

                    if ($redemption->reward->type !== 'product') {
                        throw ValidationException::withMessages([
                            'items' => __('Invalid reward type.'),
                        ])->status(422);
                    }

                    if ((int) $redemption->reward->product_id !== (int) $product->id) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward product mismatch.'),
                        ])->status(422);
                    }

                    if (data_get($redemption->meta, 'order_item_id')) {
                        throw ValidationException::withMessages([
                            'items' => __('Reward already used.'),
                        ])->status(422);
                    }

                    $items[] = [
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'quantity' => 1,
                        'unit_price' => 0.0,
                        'line_total' => 0.0,
                        'is_reward' => true,
                        'reward_redemption_id' => $redemptionId,
                        'locked' => true,
                    ];

                    continue;
                }

                if ($product->is_reward_only) {
                    throw ValidationException::withMessages([
                        'items' => __('Reward-only products cannot be purchased.'),
                    ])->status(422);
                }

                $variantId = $input['product_variant_id'] ?? null;
                $variant = $this->resolveVariantForCheckout($product, $variantId);
                $pricing = ProductPricing::build($product, $variant);
                $unitPrice = (float) $pricing['effective_price'];
                $lineTotal = $unitPrice * (int) ($input['quantity'] ?? 1);
                $items[] = [
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'variant_name' => $variant?->title,
                    'variant_sku' => $variant?->sku,
                    'variant_price' => $variant?->price,
                    'variant_cost' => $variant?->is_bundle ? $variant?->derivedCostPrice() : $variant?->cost_price,
                    'product_cost' => $product->cost_price,
                    'quantity' => (int) ($input['quantity'] ?? 1),
                    'unit_price' => $unitPrice,
                    'line_total' => $lineTotal,
                    'original_price' => $pricing['original_price'],
                    'sale_price' => $pricing['sale_price'],
                    'sale_price_start_at' => $pricing['sale_price_start_at'],
                    'sale_price_end_at' => $pricing['sale_price_end_at'],
                    'is_on_sale' => $pricing['is_on_sale'],
                    'effective_price' => $pricing['effective_price'],
                    'discount_percent' => $pricing['discount_percent'],
                    'price_changed' => false,
                    'price_change_reason' => null,
                    'is_reward' => false,
                    'reward_redemption_id' => null,
                    'locked' => false,
                ];
                $subtotal += $lineTotal;
            }
        }

        $shippingFee = 0;
        $shippingInfo = null;
        if ($shippingMethod === 'shipping') {
            if ($allowMissingShippingAddress && (empty($shippingCountry) || empty($shippingState))) {
                $shippingFee = 0;
                $shippingInfo = null;
            } else {
                $shippingSetting = Setting::where('type', 'ecommerce')->where('key', 'shipping')->first();
                $shippingConfig = (array) data_get($shippingSetting?->value, []);
                $shippingResult = $this->shippingService->calculateShippingFee(
                    $subtotal,
                    $shippingCountry,
                    $shippingState,
                    $shippingConfig,
                );

                $shippingFee = (float) $shippingResult['fee'];
                $shippingInfo = [
                    'zone' => $shippingResult['zone'],
                    'label' => $shippingResult['label'],
                    'fee' => $shippingFee,
                    'is_free' => $shippingResult['is_free'],
                    'free_shipping_min_order_amount' => $shippingResult['free_threshold'],
                ];
            }
        }
        $discountTotal = 0;
        $voucherData = null;
        $voucherError = null;
        $voucherResult = null;
        $voucherMessage = null;

        $customerVoucher = null;
        if ($customerVoucherId) {
            $customerVoucher = $customer ? $customer->customerVouchers()->where('id', $customerVoucherId)->with('voucher')->first() : null;
            if (!$customerVoucher) {
                return [
                    'items' => $items,
                    'subtotal' => $subtotal,
                    'discount_total' => 0,
                    'shipping_fee' => $shippingFee,
                    'grand_total' => $subtotal + $shippingFee,
                    'shipping' => $shippingInfo,
                    'voucher' => null,
                    'voucher_error' => __('Voucher not found.'),
                    'voucher_result' => null,
                    'voucher_valid' => false,
                ];
            }

            $voucherCode = $customerVoucher->voucher?->code ?? $voucherCode;
        }

        if ($voucherCode || $customerVoucher) {
            $voucherResult = $this->voucherEligibilityService->validateVoucherForCart(
                $voucherCode ?? '',
                $customer,
                $items,
                $subtotal,
                $customerVoucher,
            );

            if ($voucherResult['is_valid']) {
                $discountTotal = $voucherResult['discount_amount'] ?? 0;
                $voucherData = [
                    'id' => $voucherResult['voucher']['id'] ?? null,
                    'code' => $voucherResult['voucher']['code'] ?? $voucherCode,
                    'discount_amount' => $discountTotal,
                    'eligible_subtotal' => $voucherResult['eligible_subtotal'] ?? $subtotal,
                    'type' => $voucherResult['voucher']['type'] ?? null,
                    'value' => $voucherResult['voucher']['value'] ?? null,
                    'customer_voucher_id' => $voucherResult['customer_voucher_id'] ?? null,
                    'applied' => true,
                    'display_scope_text' => $voucherResult['display_scope_text'] ?? null,
                    'message' => null,
                ];
            } else {
                $voucherError = $voucherResult['message'] ?? __('Invalid voucher');
                $voucherMessage = $voucherError;
                $voucherData = $voucherResult['voucher'] ? [
                    'id' => $voucherResult['voucher']['id'] ?? null,
                    'code' => $voucherResult['voucher']['code'] ?? $voucherCode,
                    'discount_amount' => 0,
                    'eligible_subtotal' => $voucherResult['eligible_subtotal'] ?? 0,
                    'type' => $voucherResult['voucher']['type'] ?? null,
                    'value' => $voucherResult['voucher']['value'] ?? null,
                    'customer_voucher_id' => $voucherResult['customer_voucher_id'] ?? null,
                    'applied' => false,
                    'display_scope_text' => $voucherResult['display_scope_text'] ?? null,
                    'message' => $voucherError,
                ] : null;
            }
        }

        $grandTotal = $subtotal - $discountTotal + $shippingFee;

        return [
            'items' => $items,
            'subtotal' => $subtotal,
            'discount_total' => $discountTotal,
            'shipping_fee' => $shippingFee,
            'grand_total' => $grandTotal,
            'shipping' => $shippingInfo,
            'voucher' => $voucherData,
            'voucher_error' => $voucherError,
            'voucher_result' => $voucherResult,
            'voucher_valid' => $voucherResult['is_valid'] ?? false,
            'voucher_message' => $voucherMessage,
        ];
    }

    protected function removeOrderedCartItems(?Customer $customer, ?string $sessionToken, array $items): void
    {
        $itemsCollection = collect($items);
        $rewardRedemptionIds = $itemsCollection
            ->pluck('reward_redemption_id')
            ->filter()
            ->unique()
            ->values();

        $normalItems = $itemsCollection
            ->filter(fn($item) => empty($item['reward_redemption_id']))
            ->values();

        if ($normalItems->isEmpty() && $rewardRedemptionIds->isEmpty()) {
            return;
        }

        $cart = null;

        if ($sessionToken) {
            $cart = Cart::where('session_token', $sessionToken)
                ->where('status', 'open')
                ->first();
        }

        if (!$cart && $customer?->id) {
            $cart = Cart::where('customer_id', $customer->id)
                ->where('status', 'open')
                ->first();
        }

        if (!$cart) {
            return;
        }

        foreach ($normalItems as $item) {
            $cart->items()
                ->whereNull('reward_redemption_id')
                ->where('product_id', $item['product_id'])
                ->when(
                    !empty($item['product_variant_id']),
                    fn($query) => $query->where('product_variant_id', $item['product_variant_id']),
                    fn($query) => $query->whereNull('product_variant_id')
                )
                ->delete();
        }

        if ($rewardRedemptionIds->isNotEmpty()) {
            $cart->items()
                ->whereIn('reward_redemption_id', $rewardRedemptionIds)
                ->delete();
        }

        $cart->customer_id = $cart->customer_id ?: $customer?->id;

        if ($cart->items()->count() === 0) {
            $cart->status = 'converted';
        }

        $cart->save();
    }

    protected function generateOrderNumber(): string
    {
        return 'ORD' . Carbon::now()->format('YmdHis') . rand(100, 999);
    }

    protected function resolveVariantForCheckout(Product $product, ?int $variantId): ?ProductVariant
    {
        if ($product->type !== 'variant') {
            return null;
        }

        if (! $variantId) {
            throw ValidationException::withMessages([
                'items' => [
                    [
                        'product_id' => $product->id,
                        'message' => __('Variant is required for this product.'),
                    ],
                ],
            ])->status(422);
        }

        $variant = ProductVariant::where('id', $variantId)
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->first();

        if (! $variant) {
            throw ValidationException::withMessages([
                'items' => [
                    [
                        'product_id' => $product->id,
                        'message' => __('Selected variant is not available.'),
                    ],
                ],
            ])->status(422);
        }

        return $variant;
    }

    protected function resolveVariantPrice(Product $product, ?ProductVariant $variant): float
    {
        $pricing = ProductPricing::build($product, $variant);

        return (float) $pricing['effective_price'];
    }

    /**
     * Booking cart checkout creates an Order (`is_booking_checkout=true`) and uploads slips via
     * `/public/shop/orders/{order}/upload-slip`. That is still a Booking payment proof operationally,
     * so it must use Branch `booking_payment_proof_*` settings — not the global Ecommerce inbox.
     * Pure Ecommerce shop orders keep the global Ecommerce payment-proof setting.
     */
    protected function notifyOrderPaymentProofUploaded(Order $order, bool $isReupload): void
    {
        if ((bool) ($order->is_booking_checkout ?? false)) {
            $this->notifyBookingCheckoutPaymentProofUploaded($order, $isReupload);

            return;
        }

        $this->notifyEcommercePaymentProofUploaded($order, $isReupload);
    }

    protected function notifyBookingCheckoutPaymentProofUploaded(Order $order, bool $isReupload): void
    {
        $bookingIds = collect()
            ->merge($order->items->pluck('booking_id') ?? [])
            ->merge($order->serviceItems->pluck('booking_id') ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        $bookings = $bookingIds->isEmpty()
            ? collect()
            : Booking::query()->with(['customer', 'storeLocation'])->whereIn('id', $bookingIds->all())->get();

        $bookingBranchIds = $bookings
            ->pluck('store_location_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        // Prefer a single linked Booking Branch; otherwise the Order's persisted Branch.
        // Never invent Branch from Header/Staff/first StoreLocation.
        $branchId = $bookingBranchIds->count() === 1
            ? (int) $bookingBranchIds->first()
            : ($order->store_location_id ? (int) $order->store_location_id : null);

        if (! $branchId) {
            Log::warning('Booking checkout payment proof notification skipped: no persisted Branch.', [
                'order_id' => $order->id,
                'booking_ids' => $bookingIds->all(),
            ]);

            return;
        }

        $settings = BranchNotificationSetting::query()
            ->where('store_location_id', $branchId)
            ->first();
        if (! $settings || ! $settings->booking_payment_proof_enabled) {
            Log::warning('Booking checkout payment proof notification skipped: Branch settings missing or disabled.', [
                'order_id' => $order->id,
                'store_location_id' => $branchId,
            ]);

            return;
        }

        $recipients = array_values(array_filter(
            $settings->booking_payment_proof_recipients ?? [],
            fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL),
        ));
        if ($recipients === []) {
            Log::warning('Booking checkout payment proof notification skipped: no valid Branch recipients.', [
                'order_id' => $order->id,
                'store_location_id' => $branchId,
            ]);

            return;
        }

        $primaryBooking = $bookings->firstWhere('store_location_id', $branchId) ?? $bookings->first();
        $customerName = $primaryBooking?->billing_name
            ?: $primaryBooking?->guest_name
            ?: $primaryBooking?->customer?->name
            ?: $order->shipping_name
            ?: $order->customer?->name
            ?: 'Customer';
        $customerEmail = $primaryBooking?->billing_email
            ?: $primaryBooking?->guest_email
            ?: $primaryBooking?->customer?->email
            ?: $order->customer?->email
            ?: '';
        $customerPhone = $primaryBooking?->billing_phone
            ?: $primaryBooking?->guest_phone
            ?: $primaryBooking?->customer?->phone
            ?: $order->shipping_phone
            ?: $order->customer?->phone
            ?: '';
        $orderNumber = $bookings->count() === 1 && filled($primaryBooking?->booking_code)
            ? (string) $primaryBooking->booking_code
            : (string) ($order->order_number ?? '');
        $amount = $bookings->count() === 1
            ? (float) ($primaryBooking?->deposit_amount ?? $order->grand_total ?? 0)
            : (float) ($order->grand_total ?? 0);
        $branch = $primaryBooking?->storeLocation
            ?? $order->storeLocation
            ?? StoreLocation::query()->find($branchId);

        foreach ($recipients as $adminEmail) {
            try {
                Mail::to($adminEmail)->queue(new PaymentProofUploadedMail(
                    orderType: 'Booking',
                    orderNumber: $orderNumber,
                    customerName: $customerName,
                    customerEmail: $customerEmail,
                    customerPhone: $customerPhone,
                    amount: $amount,
                    uploadedAt: now()->format('l, d M Y h:i A'),
                    isReupload: $isReupload,
                    branch: BranchEmailPresentation::from($branch),
                ));

                Log::info('Payment proof notification email queued (booking checkout).', [
                    'order_id' => $order->id,
                    'store_location_id' => $branchId,
                    'admin_email' => $adminEmail,
                    'is_reupload' => $isReupload,
                ]);
            } catch (\Throwable $e) {
                Log::error('Failed to queue payment proof notification email (booking checkout).', [
                    'order_id' => $order->id,
                    'store_location_id' => $branchId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    protected function notifyEcommercePaymentProofUploaded(Order $order, bool $isReupload): void
    {
        $setting = SettingService::get('ecommerce_payment_proof_notification', ['enabled' => true, 'email' => ''], 'ecommerce');

        if (! ($setting['enabled'] ?? true)) {
            return;
        }

        $adminEmail = $setting['email'] ?? '';
        if (! $adminEmail || ! filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            Log::warning('Ecommerce payment proof notification skipped: global recipient missing or invalid.', [
                'order_id' => $order->id,
            ]);

            return;
        }

        $customerName = $order->shipping_name
            ?: $order->customer?->name
            ?: 'Customer';
        $customerEmail = $order->customer?->email ?? '';
        $customerPhone = $order->shipping_phone
            ?: $order->customer?->phone
            ?: '';

        try {
            Mail::to($adminEmail)->queue(new PaymentProofUploadedMail(
                orderType: 'Ecommerce',
                orderNumber: (string) ($order->order_number ?? ''),
                customerName: $customerName,
                customerEmail: $customerEmail,
                customerPhone: $customerPhone,
                amount: (float) ($order->grand_total ?? 0),
                uploadedAt: now()->format('l, d M Y h:i A'),
                isReupload: $isReupload,
            ));

            Log::info('Payment proof notification email queued (ecommerce).', [
                'order_id' => $order->id,
                'admin_email' => $adminEmail,
                'is_reupload' => $isReupload,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to queue payment proof notification email (ecommerce).', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
