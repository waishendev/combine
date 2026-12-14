<?php

namespace App\Http\Controllers\Ecommerce;

use App\Services\Ecommerce\StaffSplitNormalizer;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Admin\Booking\CancellationRequestController;
use App\Mail\BookingConfirmationMail;
use App\Mail\BookingRescheduledMail;
use App\Mail\BookingSettlementReceiptMail;
use App\Mail\PosOrderReceiptMail;
use App\Models\Ecommerce\Customer;
use App\Models\Ecommerce\Order;
use App\Models\Ecommerce\OrderItem;
use App\Models\Ecommerce\OrderItemStaffSplit;
use App\Models\Ecommerce\OrderReceiptToken;
use App\Models\Ecommerce\OrderUpload;
use App\Models\Ecommerce\PosCart;
use App\Models\Ecommerce\PosCashShift;
use App\Models\Ecommerce\StoreLocation;
use App\Models\Ecommerce\PosCartAppointmentSettlementItem;
use App\Models\Ecommerce\PosCartItem;
use App\Models\Ecommerce\Product;
use App\Models\Ecommerce\ProductStockMovement;
use App\Models\Ecommerce\ProductVariant;
use App\Models\Ecommerce\StoreLocationProductInventory;
use App\Models\Booking\Booking;
use App\Models\Booking\CustomerServicePackage;
use App\Models\Booking\CustomerServicePackageBalance;
use App\Models\Booking\BookingCancellationRequest;
use App\Models\Booking\BookingLog;
use App\Models\Booking\BookingRefund;
use App\Models\Booking\BookingRefundReceiptToken;
use App\Models\Booking\BookingPayment;
use App\Models\Booking\BookingService;
use App\Models\Booking\BookingProduct;
use App\Models\Booking\BookingServiceQuestion;
use App\Models\Booking\BookingServiceQuestionOption;
use App\Models\Booking\BookingSetting;
use App\Models\Booking\CustomerServicePackageUsage;
use App\Models\Booking\ServicePackage;
use App\Models\Ecommerce\OrderServiceItem;
use App\Models\Ecommerce\PosCartPackageItem;
use App\Models\Ecommerce\PosCartServiceItem;
use App\Models\Ecommerce\ServicePackageStaffSplit;
use App\Models\Staff;
use App\Services\Booking\BookingAddonQuantityService;
use App\Services\Booking\BookingAvailabilityService;
use App\Services\Booking\BookingCancellationService;
use App\Services\Booking\BookingOrderConfirmationService;
use App\Services\Booking\CustomerServicePackageService;
use App\Services\Booking\StaffCommissionService;
use App\Services\SettingService;
use App\Services\AppointmentActivityLogService;
use App\Services\StoreLocationAccessService;
use App\Models\Promotion;
use App\Models\Ecommerce\OrderVoucher;
use App\Models\Ecommerce\CustomerVoucher;
use App\Models\Ecommerce\PointsEarnBatch;
use App\Services\Ecommerce\InvoiceService;
use App\Services\Ecommerce\OfflineOrderManagementService;
use App\Services\Ecommerce\OrderPaymentService;
use App\Services\Ecommerce\CustomerWalletService;
use App\Services\Ecommerce\VoidRefundService;
use App\Services\Voucher\VoucherEligibilityService;
use App\Services\Voucher\VoucherService;
use App\Support\BookingNotes;
use App\Support\OrderReceiptEmailLabels;
use App\Support\PosAppointmentStartAtFilter;
use App\Support\PosSettlementCustomerIdentity;
use App\Support\Pricing\ProductPricing;
use App\Support\RequestCenterPendingTasksQuery;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Pagination\LengthAwarePaginator;

class PosController extends Controller
{
    /**
     * Request-local memo for appointmentSearch only (P1-A).
     * Cleared in begin/end; never static, Redis, or cross-request.
     */
    private bool $appointmentSearchMemoEnabled = false;

    /** @var array<string, mixed> */
    private array $appointmentSearchMemo = [];

    /**
     * P1-B: active order_items for candidate bookings, keyed by booking_id.
     * Null outside appointmentSearch preload window.
     *
     * @var \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, \App\Models\Ecommerce\OrderItem>>|null
     */
    private $appointmentSearchActiveOrderItemsByBookingId = null;

    /**
     * @var \Illuminate\Support\Collection<int, \App\Models\Booking\BookingService>|null
     */
    private $appointmentSearchBookingServicesById = null;

    /**
     * @var \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, \App\Models\Booking\BookingRefund>>|null
     */
    private $appointmentSearchRefundsByBookingId = null;

    /**
     * Available package qty keyed by "{customerId}:{bookingServiceId}".
     *
     * @var array<string, int>|null
     */
    private ?array $appointmentSearchPackageBalanceByCustomerService = null;

    /**
     * When true (history list preload window), skip package-eligibility counts in financial summary.
     * History responses do not expose can_apply_package / eligible_package_count.
     */
    private bool $appointmentFinancialSummarySkipEligibility = false;

    private const APPOINTMENT_SEARCH_ACTIVE_ORDER_LINE_TYPES = [
        'booking_addon',
        'booking_deposit',
        'booking_settlement',
    ];

    private const APPOINTMENT_SEARCH_INACTIVE_ORDER_STATUSES = [
        'voided',
        'cancelled',
        'draft',
    ];

    public function __construct(
        protected VoucherEligibilityService $voucherEligibilityService,
        protected VoucherService $voucherService,
        protected InvoiceService $invoiceService,
        protected CustomerServicePackageService $customerServicePackageService,
        protected BookingAvailabilityService $availabilityService,
        protected StaffCommissionService $staffCommissionService,
        protected OrderPaymentService $orderPaymentService,
        protected BookingCancellationService $bookingCancellationService,
        protected BookingOrderConfirmationService $bookingOrderConfirmationService,
        protected BookingAddonQuantityService $addonQuantityService,
        protected AppointmentActivityLogService $appointmentActivityLogService,
    ) {}

    private function beginAppointmentSearchMemo(): void
    {
        $this->appointmentSearchMemoEnabled = true;
        $this->appointmentSearchMemo = [];
    }

    private function endAppointmentSearchMemo(): void
    {
        $this->appointmentSearchMemoEnabled = false;
        $this->appointmentSearchMemo = [];
        $this->appointmentSearchActiveOrderItemsByBookingId = null;
        $this->appointmentSearchBookingServicesById = null;
        $this->appointmentSearchRefundsByBookingId = null;
        $this->appointmentSearchPackageBalanceByCustomerService = null;
        $this->appointmentFinancialSummarySkipEligibility = false;
    }

    /**
     * Request-local financial preload window (same helpers as appointmentSearch).
     * Used by admin appointment-history list mapping so mapHistoryBooking shares one PosController instance.
     *
     * @param  \Illuminate\Support\Collection<int, Booking>|iterable<int, Booking>  $bookings
     * @param  callable(): mixed  $callback
     * @return mixed
     */
    public function withAppointmentFinancialPreload($bookings, callable $callback): mixed
    {
        $bookings = collect($bookings)
            ->filter(fn ($booking) => $booking instanceof Booking)
            ->values();
        $bookingIds = $bookings
            ->map(fn (Booking $booking) => (int) $booking->id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $this->beginAppointmentSearchMemo();
        $this->appointmentFinancialSummarySkipEligibility = true;
        try {
            if ($bookingIds !== []) {
                $this->preloadAppointmentSearchActiveOrderItems($bookingIds);
                $this->preloadAppointmentSearchBookingServices($bookings);
                $this->preloadAppointmentSearchRefunds($bookingIds);
                // History list does not surface eligibility counts; skip balance preload.
                $this->appointmentSearchPackageBalanceByCustomerService = [];
                $this->preloadAppointmentSearchStaffSplits($bookings);
                $this->preloadAppointmentSearchPosCartIds($bookingIds);
                $this->preloadAppointmentSearchPackageUsages($bookings);
                $this->preloadAppointmentSearchVisitFinalized($bookingIds);
            }

            return $callback();
        } finally {
            $this->endAppointmentSearchMemo();
        }
    }

    /**
     * @template T
     * @param  callable(): T  $resolver
     * @return T
     */
    private function rememberAppointmentSearch(string $key, callable $resolver): mixed
    {
        if (! $this->appointmentSearchMemoEnabled) {
            return $resolver();
        }

        if (array_key_exists($key, $this->appointmentSearchMemo)) {
            return $this->appointmentSearchMemo[$key];
        }

        return $this->appointmentSearchMemo[$key] = $resolver();
    }

    /**
     * Memoized wrapper around CustomerServicePackageService::resolvePosCartServiceItemIdsForBooking.
     *
     * @return list<int>
     */
    protected function resolvePosCartServiceItemIdsForBookingCached(int $bookingId): array
    {
        $bookingId = (int) $bookingId;
        if ($bookingId <= 0) {
            return [];
        }

        /** @var list<int> $ids */
        $ids = $this->rememberAppointmentSearch("pos_cart_ids:{$bookingId}", function () use ($bookingId) {
            return $this->customerServicePackageService->resolvePosCartServiceItemIdsForBooking($bookingId);
        });

        return $ids;
    }

    /**
     * Staff fallback used when booking_service_staff_splits has no rows.
     *
     * @return array{staff_id: int, staff_name: string, share_percent: int, service_commission_rate_snapshot: float}|null
     */
    protected function resolveStaffSplitFallbackStaff(int $staffId): ?array
    {
        $staffId = (int) $staffId;
        if ($staffId <= 0) {
            return null;
        }

        /** @var array{staff_id: int, staff_name: string, share_percent: int, service_commission_rate_snapshot: float}|null $row */
        $row = $this->rememberAppointmentSearch("staff_fallback:{$staffId}", function () use ($staffId) {
            $fallbackStaff = Staff::query()->find($staffId, ['id', 'name', 'service_commission_rate']);
            if (! $fallbackStaff) {
                return null;
            }

            return [
                'staff_id' => (int) $fallbackStaff->id,
                'staff_name' => (string) ($fallbackStaff->name ?? '-'),
                'share_percent' => 100,
                'service_commission_rate_snapshot' => (float) ($fallbackStaff->service_commission_rate ?? 0),
            ];
        });

        return $row;
    }

    public function memberSearch(Request $request)
    {
        $query = trim((string) $request->query('q', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(20, (int) $request->query('per_page', 10)));

        if (mb_strlen($query) < 3) {
            return $this->respond([
                'data' => [],
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
            ]);
        }

        $builder = Customer::query();

        $builder->where(function ($queryBuilder) use ($query) {
            // Postgres LIKE is case-sensitive; ILIKE matches "nicole hai" ↔ "Nicole Hai".
            $queryBuilder->where('name', 'ilike', "%{$query}%")
                ->orWhere('phone', 'ilike', "%{$query}%");
        });

        $paginator = $builder
            ->orderBy('id', 'desc')
            ->paginate($perPage, ['id', 'name', 'phone'], 'page', $page);

        return $this->respond([
            'data' => collect($paginator->items())->map(fn (Customer $member) => [
                'id' => $member->id,
                'name' => $member->name,
                'phone_masked' => $this->maskPhone($member->phone),
                'member_code' => (string) $member->id,
            ])->values(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ]);
    }

    public function memberDetail(Request $request, int $memberId)
    {
        $now = now();
        $page = max(1, (int) $request->query('recent_orders_page', 1));
        $perPage = max(1, min(10, (int) $request->query('recent_orders_per_page', 5)));
        $appointmentsPage = max(1, (int) $request->query('appointments_page', 1));
        $appointmentsPerPage = max(1, min(5, (int) $request->query('appointments_per_page', 2)));

        $member = Customer::query()
            ->with(['customerType:id,name'])
            ->findOrFail($memberId);

        $ordersQuery = Order::query()->where('customer_id', $member->id);
        $totalOrders = (int) (clone $ordersQuery)->count();
        $totalSpent = (float) (clone $ordersQuery)->sum('grand_total');
        $lastOrderAt = (clone $ordersQuery)->max('created_at');

        $recentOrdersPaginator = (clone $ordersQuery)
            ->orderByDesc('created_at')
            ->paginate($perPage, ['id', 'order_number', 'created_at', 'status', 'grand_total', 'pickup_or_shipping'], 'recent_orders_page', $page);

        $recentOrders = collect($recentOrdersPaginator->items())
            ->map(fn (Order $order) => [
                'id' => (int) $order->id,
                'order_number' => $order->order_number,
                'order_date' => optional($order->created_at)->toDateTimeString(),
                'status' => $order->status,
                'total_amount' => (float) $order->grand_total,
                'channel' => $order->pickup_or_shipping,
            ])
            ->values();

        $activePackagesQuery = CustomerServicePackage::query()
            ->with(['servicePackage:id,name'])
            ->where('customer_id', $member->id)
            ->where('status', 'active')
            ->where(function ($query) use ($now) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>=', $now);
            });

        $activePackagesTotal = (clone $activePackagesQuery)->count();
        $activePackagesItems = (clone $activePackagesQuery)
            ->orderByDesc('id')
            ->limit(3)
            ->get(['id', 'service_package_id', 'expires_at'])
            ->map(fn (CustomerServicePackage $package) => [
                'id' => (int) $package->id,
                'package_name' => $package->servicePackage?->name ?? 'Package',
                'expires_at' => optional($package->expires_at)->toDateTimeString(),
            ])
            ->values();

        $upcomingAppointmentsPaginator = Booking::query()
            ->with(['service:id,name,cn_name', 'staff:id,name'])
            ->where('customer_id', $member->id)
            ->whereNotIn('status', ['CANCELLED'])
            ->where('start_at', '>=', $now)
            ->orderBy('start_at')
            ->paginate($appointmentsPerPage, ['id', 'booking_code', 'status', 'start_at', 'end_at', 'service_id', 'staff_id'], 'appointments_page', $appointmentsPage);

        $upcomingAppointments = collect($upcomingAppointmentsPaginator->items())
            ->map(fn (Booking $appointment) => [
                'id' => (int) $appointment->id,
                'booking_code' => $appointment->booking_code,
                'status' => $appointment->status,
                'start_at' => optional($appointment->start_at)->toDateTimeString(),
                'end_at' => optional($appointment->end_at)->toDateTimeString(),
                'service_name' => $appointment->service?->name,
                'service_cn_name' => $appointment->service?->cn_name,
                'staff_name' => $appointment->staff?->name,
            ])
            ->values();

        $memberPointsBalance = (int) PointsEarnBatch::query()
            ->where('customer_id', $member->id)
            ->where('status', 'active')
            ->where('points_remaining', '>', 0)
            ->where(function ($query) use ($now) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->sum('points_remaining');

        return $this->respond([
            'member' => [
                'id' => (int) $member->id,
                'name' => $member->name,
                'phone' => $member->phone,
                'email' => $member->email,
                'member_code' => (string) $member->id,
                'join_date' => optional($member->created_at)->toDateTimeString(),
                'date_of_birth' => optional($member->date_of_birth)?->toDateString(),
                'customer_type' => $member->customerType?->name,
                'total_orders' => $totalOrders,
                'total_spent' => $totalSpent,
                'last_order_date' => $lastOrderAt ? Carbon::parse($lastOrderAt)->toDateTimeString() : null,
                'points_balance' => $memberPointsBalance,
                'wallet_balance' => (float) ($member->wallet_balance ?? 0),
            ],
            'active_packages' => [
                'total_active' => (int) $activePackagesTotal,
                'items' => $activePackagesItems,
                'has_more' => $activePackagesTotal > $activePackagesItems->count(),
            ],
            'upcoming_appointments' => $upcomingAppointments,
            'upcoming_appointments_meta' => [
                'current_page' => $upcomingAppointmentsPaginator->currentPage(),
                'last_page' => $upcomingAppointmentsPaginator->lastPage(),
                'per_page' => $upcomingAppointmentsPaginator->perPage(),
                'total' => $upcomingAppointmentsPaginator->total(),
            ],
            'recent_orders' => $recentOrders,
            'recent_orders_meta' => [
                'current_page' => $recentOrdersPaginator->currentPage(),
                'last_page' => $recentOrdersPaginator->lastPage(),
                'per_page' => $recentOrdersPaginator->perPage(),
                'total' => $recentOrdersPaginator->total(),
            ],
        ]);
    }

    private function maskPhone(?string $phone): ?string
    {
        $phone = trim((string) $phone);
        if ($phone === '') {
            return null;
        }

        $suffix = mb_substr($phone, -4);

        return '***' . $suffix;
    }


    public function serviceSearch(Request $request)
    {
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), $request->integer('store_location_id'), false
        );
        $query = trim((string) $request->query('q', ''));

        $builder = BookingService::query()->where('is_active', true)
            ->whereHas('storeLocations', fn ($locations) => $locations->whereKey($branch->id))
            ->orderBy('name');

        if ($query !== '') {
            $builder->where(function ($q) use ($query) {
                $q->where('name', 'like', "%{$query}%")
                    ->orWhere('cn_name', 'like', "%{$query}%")
                    ->orWhere('service_type', 'like', "%{$query}%");
            });
        }

        return $this->respond([
            'data' => $builder->with(['allowedStaffs:id,name', 'categories:id,name,cn_name'])->get(['id', 'name', 'cn_name', 'service_type', 'service_price', 'price', 'price_mode', 'price_range_min', 'price_range_max', 'duration_min', 'buffer_min'])->map(function (BookingService $service) {
                return [
                    'id' => (int) $service->id,
                    'name' => $service->name,
                    'cn_name' => $service->cn_name,
                    'service_type' => $service->service_type,
                    'service_price' => (float) $service->service_price,
                    'price' => (float) ($service->price ?? $service->service_price),
                    'price_mode' => $service->price_mode,
                    'price_range_min' => $service->price_range_min,
                    'price_range_max' => $service->price_range_max,
                    'duration_min' => (int) $service->duration_min,
                    'buffer_min' => (int) $service->buffer_min,
                    'allowed_staffs' => $service->allowedStaffs->map(fn (Staff $staff) => [
                        'id' => (int) $staff->id,
                        'name' => $staff->name,
                    ])->values()->all(),
                    'category_ids' => $service->categories->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                    'categories' => $service->categories->map(fn ($category) => [
                        'id' => (int) $category->id,
                        'name' => $category->name,
                        'cn_name' => $category->cn_name,
                    ])->values()->all(),
                ];
            })->values(),
        ]);
    }

    public function packageSearch(Request $request)
    {
        $query = trim((string) $request->query('q', ''));

        $builder = ServicePackage::query()->where('is_active', true)->orderBy('name');

        if ($query !== '') {
            $builder->where('name', 'like', "%{$query}%");
        }

        return $this->respond([
            'data' => $builder->get(['id', 'name', 'description', 'selling_price', 'valid_days']),
        ]);
    }

    public function bookingProductSearch(Request $request)
    {
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), $request->integer('store_location_id'), false
        );
        $perPage = max(1, min(200, $request->integer('per_page', 200)));
        $builder = BookingProduct::query()
            ->with(['categories', 'questions.options'])
            ->posEligibleAtBranch((int) $branch->id)
            ->when($request->integer('category_id') > 0, fn ($query) => $query->whereHas(
                'categories', fn ($categories) => $categories->whereKey($request->integer('category_id'))
            ))
            ->orderBy('name')->orderBy('id');

        return $this->respond($builder->paginate($perPage));
    }

    public function appointmentSearch(Request $request)
    {
        $this->beginAppointmentSearchMemo();

        try {
            return $this->runAppointmentSearch($request);
        } finally {
            $this->endAppointmentSearchMemo();
        }
    }

    /**
     * Lightweight Request Center badge counts (no list hydration).
     */
    public function posRequestsSummary(Request $request)
    {
        return $this->respond(RequestCenterPendingTasksQuery::summaryCounts($request));
    }

    /**
     * Lightweight schedule feed. The calendar genuinely needs every row in its
     * visible month, but it does not need the heavyweight settlement DTO used by
     * appointmentDetail. Keep filtering/counting in SQL and enrich only with the
     * small package-status map needed for the calendar's paid/unpaid tone.
     */
    public function appointmentCalendar(Request $request)
    {
        $profile = (bool) config('app.debug') && $request->boolean('profile');
        $connection = DB::connection();
        if ($profile) {
            $connection->flushQueryLog();
            $connection->enableQueryLog();
        }
        $startedAt = hrtime(true);

        try {
            $query = trim((string) $request->query('q', ''));
            $page = max(1, (int) $request->query('page', 1));
            $perPage = max(1, min(500, (int) $request->query('per_page', 100)));
            $hasRange = $request->filled('from_date') && $request->filled('to_date');
            $includeTerminalStatuses = $request->boolean('include_terminal_statuses');
            $activeStatuses = ['HOLD', 'CONFIRMED', 'PENDING'];
            $terminalStatuses = ['CANCELLED', 'NOTIFIED_CANCELLATION', 'LATE_CANCELLATION', 'NO_SHOW', 'EXPIRED', 'VOIDED'];

            $builder = Booking::query()
                ->select([
                    'id', 'store_location_id', 'booking_code', 'customer_id', 'guest_name', 'guest_phone',
                    'guest_email', 'staff_id', 'service_id', 'start_at', 'end_at', 'status', 'payment_status',
                    'settled_service_amount',
                ])
                ->with([
                    'customer:id,name,phone,email',
                    'service:id,name,cn_name,price_mode,price_range_min,price_range_max',
                    'staff:id,name',
                    'storeLocation:id,name,code,display_code',
                ]);
            $this->applyPosAppointmentBranchScope($builder, $request);

            if ($query !== '') {
                $builder->where(function ($search) use ($query) {
                    $search->where('booking_code', 'like', "%{$query}%")
                        ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', "%{$query}%"))
                        ->orWhereHas('service', fn ($service) => $service
                            ->where('name', 'like', "%{$query}%")
                            ->orWhere('cn_name', 'like', "%{$query}%"))
                        ->orWhere('guest_name', 'like', "%{$query}%")
                        ->orWhere('guest_phone', 'like', "%{$query}%")
                        ->orWhere('guest_email', 'like', "%{$query}%");
                });
            }

            if ($hasRange) {
                PosAppointmentStartAtFilter::apply(
                    $builder,
                    (string) $request->string('from_date'),
                    (string) $request->string('to_date'),
                );
            } elseif ($request->filled('date')) {
                PosAppointmentStartAtFilter::apply($builder, null, null, (string) $request->string('date'));
            }
            if ($request->filled('customer_id')) {
                $builder->where('customer_id', (int) $request->query('customer_id'));
            }
            if ($request->filled('staff_id')) {
                $builder->where('staff_id', (int) $request->query('staff_id'));
            }

            if ($request->filled('status')) {
                $builder->where('status', strtoupper(trim((string) $request->query('status'))));
            } elseif ($includeTerminalStatuses) {
                $builder->whereIn('status', array_merge($activeStatuses, ['COMPLETED'], $terminalStatuses));
            } else {
                // Completed+PAID is normally closed. A reserved package or unfinished
                // range price still needs to remain on the operational schedule.
                $builder->where(function ($status) use ($activeStatuses) {
                    $status->whereIn('status', $activeStatuses)
                        ->orWhere(function ($completed) {
                            $completed->where('status', 'COMPLETED')
                                ->where(function ($open) {
                                    $open->where('payment_status', '!=', 'PAID')
                                        ->orWhereNull('payment_status')
                                        ->orWhere(function ($rangePrice) {
                                            $rangePrice->whereNull('settled_service_amount')
                                                ->whereHas('service', fn ($service) => $service->where('price_mode', 'range'));
                                        })
                                        ->orWhereExists(function ($usage) {
                                            $usage->selectRaw('1')
                                                ->from('customer_service_package_usages')
                                                ->whereColumn('customer_service_package_usages.booking_id', 'bookings.id')
                                                ->where('customer_service_package_usages.status', 'reserved');
                                        });
                                });
                        });
                });
            }

            $paginator = $builder->orderBy('start_at')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);
            $bookings = collect($paginator->items());
            $bookingIds = $bookings->pluck('id')->map(fn ($id) => (int) $id)->all();
            $packageUsages = $bookingIds === [] ? collect() : CustomerServicePackageUsage::query()
                ->whereIn('booking_id', $bookingIds)
                ->whereIn('status', ['reserved', 'consumed'])
                ->orderByDesc('id')
                ->get(['id', 'booking_id', 'status', 'used_qty'])
                ->unique(fn (CustomerServicePackageUsage $usage) => (int) $usage->booking_id)
                ->keyBy(fn (CustomerServicePackageUsage $usage) => (int) $usage->booking_id);

            $rows = $bookings->map(function (Booking $booking) use ($packageUsages) {
                $usage = $packageUsages->get((int) $booking->id);
                $tone = $this->appointmentCalendarFinancialTone(
                    (string) $booking->payment_status,
                    $usage?->status,
                );
                $guestName = trim((string) ($booking->guest_name ?? ''));

                return [
                    'id' => (int) $booking->id,
                    'store_location_id' => $booking->store_location_id ? (int) $booking->store_location_id : null,
                    'store_location' => $booking->storeLocation?->toBranchRef(),
                    'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
                    'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                    'customer_name' => str_starts_with(strtoupper($guestName), 'UNKNOWN') ? 'Walk-in / Unknown' : (string) (($booking->customer?->name ?? '') ?: ($guestName !== '' ? $guestName . ' (GUEST)' : '-')),
                    'customer_phone' => $booking->customer?->phone,
                    'customer_email' => $booking->customer?->email,
                    'guest_name' => $guestName !== '' ? $guestName : null,
                    'guest_phone' => $booking->guest_phone,
                    'guest_email' => $booking->guest_email,
                    'service_names' => [(string) ($booking->service?->name ?? '-')],
                    'service_cn_names' => array_values(array_filter([(string) ($booking->service?->cn_name ?? '')])),
                    'appointment_start_at' => optional($booking->start_at)?->toIso8601String(),
                    'appointment_end_at' => optional($booking->end_at)?->toIso8601String(),
                    'staff_id' => $booking->staff_id ? (int) $booking->staff_id : null,
                    'staff_name' => (string) ($booking->staff?->name ?? '-'),
                    'status' => (string) $booking->status,
                    'payment_status' => $tone['payment_status'],
                    'deposit_paid' => 0.0,
                    'balance_due' => $tone['balance_due'],
                    'amount_due_now' => $tone['amount_due_now'],
                    'settlement_paid' => $tone['settlement_paid'],
                    'package_status' => $usage ? ['status' => (string) $usage->status, 'used_qty' => (int) $usage->used_qty] : null,
                ];
            })->values();

            $payload = [
                'data' => $rows,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'pending_cancellation_requests_count' => BookingCancellationRequest::query()
                    ->whereHas('booking', function ($scope) use ($request) {
                        $this->applyPosAppointmentBranchScope($scope, $request);
                    })->where('status', 'pending')->count(),
            ];

            if ($profile) {
                $queries = collect($connection->getQueryLog());
                $payload['profile'] = [
                    'duration_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
                    'query_count' => $queries->count(),
                    'sql_time_ms' => round((float) $queries->sum('time'), 2),
                    'slowest_sql_ms' => round((float) $queries->max('time'), 2),
                    'duplicate_sql_count' => $queries->groupBy('query')->sum(fn ($duplicates) => max(0, $duplicates->count() - 1)),
                    'rows_hydrated' => $bookings->count(),
                    'rows_returned' => $rows->count(),
                    'package_rows_loaded' => $packageUsages->count(),
                    'financial_calculations' => 0,
                    'visit_calculations' => 0,
                ];
            }

            return $this->respond($payload);
        } finally {
            if ($profile) {
                $connection->disableQueryLog();
            }
        }
    }

    /** @return array{payment_status:string,balance_due:float,amount_due_now:float,settlement_paid:float} */
    protected function appointmentCalendarFinancialTone(string $paymentStatus, ?string $packageStatus): array
    {
        $paid = strtoupper($paymentStatus) === 'PAID' && strtolower((string) $packageStatus) !== 'reserved';

        return [
            'payment_status' => $paid ? 'PAID' : ($paymentStatus !== '' ? $paymentStatus : 'UNPAID'),
            // Exact money remains detail-only. Persisted payment_status supplies
            // the calendar classification without inventing monetary values.
            'balance_due' => 0.0,
            'amount_due_now' => 0.0,
            'settlement_paid' => $paid ? 1.0 : 0.0,
        ];
    }

    protected function runAppointmentSearch(Request $request)
    {
        $query = trim((string) $request->query('q', ''));
        $page = max(1, (int) $request->query('page', 1));
        $unpaidOnly = (bool) $request->boolean('unpaid_only', false);
        $hasRange = $request->filled('from_date') && $request->filled('to_date');
        $perPageCap = $hasRange ? 500 : 100;
        $perPage = max(1, min($perPageCap, (int) $request->query('per_page', 20)));

        $builder = Booking::query()->with(['customer:id,name,phone,email', 'service:id,name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type,deposit_amount,duration_min', 'staff:id,name', 'storeLocation:id,name,code,display_code']);
        $this->applyPosAppointmentBranchScope($builder, $request);

        if ($query !== '') {
            $builder->where(function ($q) use ($query) {
                $q->where('booking_code', 'like', "%{$query}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$query}%"))
                    ->orWhereHas('service', fn ($sq) => $sq->where('name', 'like', "%{$query}%")->orWhere('cn_name', 'like', "%{$query}%"))
                    ->orWhere('guest_name', 'like', "%{$query}%")
                    ->orWhere('guest_phone', 'like', "%{$query}%")
                    ->orWhere('guest_email', 'like', "%{$query}%");
            });
        }

        // Sargable timestamp range (same calendar-day semantics as whereDate under app timezone).
        // Inclusive start-of-day .. exclusive next-day-start so DATE(start_at) bounds stay identical.
        // Bind wall-clock strings so timestamp-without-time-zone columns match prior whereDate results.
        if ($hasRange) {
            PosAppointmentStartAtFilter::apply(
                $builder,
                (string) $request->string('from_date'),
                (string) $request->string('to_date'),
            );
        } elseif ($request->filled('date')) {
            PosAppointmentStartAtFilter::apply(
                $builder,
                null,
                null,
                (string) $request->string('date'),
            );
        }
        if ($request->filled('customer_id')) {
            $builder->where('customer_id', (int) $request->query('customer_id'));
        }
        if ($request->filled('staff_id')) {
            $builder->where('staff_id', (int) $request->query('staff_id'));
        }
        $activeScheduleStatuses = ['HOLD', 'CONFIRMED', 'PENDING', 'COMPLETED'];
        $holdLikeStatuses = ['HOLD', 'PENDING', 'PENDING_CONFIRMATION'];
        $terminalScheduleStatuses = ['CANCELLED', 'NOTIFIED_CANCELLATION', 'LATE_CANCELLATION', 'NO_SHOW', 'EXPIRED', 'VOIDED'];
        $allScheduleStatuses = array_merge($activeScheduleStatuses, $terminalScheduleStatuses);
        $explicitStatusStatuses = array_values(array_unique(array_merge($allScheduleStatuses, $holdLikeStatuses)));
        $includeTerminalStatuses = $request->boolean('include_terminal_statuses');
        // unpaid_only still needs financial hydration before filtering. Every other
        // schedule status filter already matches appointmentRowBlocksActiveSchedule
        // for rows returned by the SQL whereIn/where, so paginate in SQL first.
        $hydrateBeforeFilter = $unpaidOnly;
        $requestedHoldLiteStatuses = [];
        if ($unpaidOnly) {
            $builder->where('status', 'COMPLETED');
        } elseif ($request->filled('statuses')) {
            $statuses = collect(explode(',', (string) $request->query('statuses', '')))
                ->map(fn ($status) => strtoupper(trim((string) $status)))
                ->filter(fn ($status) => $status !== '' && in_array($status, $explicitStatusStatuses, true))
                ->unique()
                ->values()
                ->all();
            if ($statuses !== []) {
                $builder->whereIn('status', $statuses);
                $requestedHoldLiteStatuses = $statuses;
            } else {
                $builder->whereIn('status', $includeTerminalStatuses ? $allScheduleStatuses : $activeScheduleStatuses);
            }
        } elseif ($request->filled('status')) {
            $status = strtoupper(trim((string) $request->query('status')));
            if (in_array($status, $explicitStatusStatuses, true)) {
                $builder->where('status', $status);
                $requestedHoldLiteStatuses = [$status];
            } else {
                $builder->whereIn('status', $includeTerminalStatuses ? $allScheduleStatuses : $activeScheduleStatuses);
            }
        } else {
            // Active POS schedule keeps terminal statuses hidden; All view opts into the full history set.
            $builder->whereIn('status', $includeTerminalStatuses ? $allScheduleStatuses : $activeScheduleStatuses);
        }

        // Request Center only needs identity + hold_deposit_order / linked bookings.
        // Skip full financial + visit hydration when explicitly asked (lite=1) and the
        // status set is hold-like only — response keys stay present with safe zeros.
        $holdLite = $request->boolean('lite')
            && $requestedHoldLiteStatuses !== []
            && collect($requestedHoldLiteStatuses)->every(fn (string $status) => in_array($status, $holdLikeStatuses, true));

        $builder->orderBy('start_at')->orderBy('id');

        if ($hydrateBeforeFilter) {
            $pageBookings = $builder->get();
            $totalRows = $pageBookings->count();
        } else {
            $totalRows = (clone $builder)->toBase()->getCountForPagination();
            $pageBookings = $builder
                ->forPage($page, $perPage)
                ->get();
        }

        $pageBookingIds = $pageBookings->pluck('id')->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all();
        if (! $holdLite) {
            $this->preloadAppointmentSearchActiveOrderItems($pageBookingIds);
            $this->preloadAppointmentSearchBookingServices($pageBookings);
            $this->preloadAppointmentSearchRefunds($pageBookingIds);
            $this->preloadAppointmentSearchPackageBalances($pageBookings);
            $this->preloadAppointmentSearchStaffSplits($pageBookings);
            $this->preloadAppointmentSearchPosCartIds($pageBookingIds);
            // After pos_cart_ids memo is seeded — claims OR branches depend on it.
            $this->preloadAppointmentSearchPackageUsages($pageBookings);
            $this->preloadAppointmentSearchVisitFinalized($pageBookingIds);
        }
        $holdMetaByBookingId = $this->preloadHoldDepositOrderMetaForBookings(
            $pageBookings
                ->filter(fn (Booking $booking) => in_array((string) $booking->status, $holdLikeStatuses, true))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );

        $settlementCartMemberIds = [];
        if ($unpaidOnly) {
            $settlementCart = $this->resolveCart((int) $request->user()->id)->load([
                'serviceItems:id,pos_cart_id,customer_id',
                'appointmentSettlementItems.booking:id,customer_id',
            ]);
            $settlementCartMemberIds = PosSettlementCustomerIdentity::distinctMemberIds(
                $settlementCart->serviceItems->pluck('customer_id')
                    ->concat($settlementCart->appointmentSettlementItems->pluck('booking.customer_id')),
            );
        }

        $mappedRows = $pageBookings->map(function (Booking $booking) use ($holdLite, $holdMetaByBookingId, $settlementCartMemberIds, $unpaidOnly) {
            $guestName = trim((string) ($booking->guest_name ?? ''));
            $guestPhone = trim((string) ($booking->guest_phone ?? ''));
            $guestEmail = trim((string) ($booking->guest_email ?? ''));
            $holdDepositMeta = $holdMetaByBookingId[(int) $booking->id] ?? [
                'order' => null,
                'linked_bookings' => [],
            ];

            $identity = [
                'id' => (int) $booking->id,
                'store_location_id' => $booking->store_location_id ? (int) $booking->store_location_id : null,
                'store_location' => $booking->storeLocation?->toBranchRef(),
                'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
                'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                'customer_name' => (string) (str_starts_with(strtoupper($guestName), 'UNKNOWN')
                ? 'Walk-in / Unknown'
                : (($booking->customer?->name ?? '') !== '' ? $booking->customer?->name : ($guestName !== '' ? $guestName . ' (GUEST)' : '-'))),
                'guest_name' => $guestName !== '' ? $guestName : null,
                'guest_phone' => $guestPhone !== '' ? $guestPhone : null,
                'guest_email' => $guestEmail !== '' ? $guestEmail : null,
                'customer_phone' => $booking->customer?->phone,
                'customer_email' => $booking->customer?->email,
                'service_names' => [(string) ($booking->service?->name ?? '-')],
                'service_cn_names' => array_values(array_filter([(string) ($booking->service?->cn_name ?? '')])),
                'appointment_start_at' => optional($booking->start_at)?->toIso8601String(),
                'appointment_end_at' => optional($booking->end_at)?->toIso8601String(),
                'staff_id' => $booking->staff_id ? (int) $booking->staff_id : null,
                'staff_name' => (string) ($booking->staff?->name ?? '-'),
                'status' => (string) $booking->status,
                'hold_deposit_order' => $holdDepositMeta['order'] ?? null,
                'hold_linked_bookings' => $holdDepositMeta['linked_bookings'] ?? [],
            ];

            if ($unpaidOnly) {
                $hasSettlementMemberConflict = PosSettlementCustomerIdentity::hasConflict([
                    ...$settlementCartMemberIds,
                    $booking->customer_id,
                ]);
                $identity['can_add_to_settlement_cart'] = ! $hasSettlementMemberConflict;
                $identity['settlement_disabled_reason'] = $hasSettlementMemberConflict
                    ? __(PosSettlementCustomerIdentity::CONFLICT_MESSAGE)
                    : null;
            }

            if ($holdLite) {
                return [
                    ...$identity,
                    'payment_status' => (string) ($booking->payment_status ?: 'UNPAID'),
                    'deposit_contribution' => 0.0,
                    'deposit_paid' => 0.0,
                    'linked_booking_deposit' => 0.0,
                    'linked_booking_deposit_total' => 0.0,
                    'deposit_previously_collected' => false,
                    'deposit_previously_collected_amount' => 0.0,
                    'package_offset' => 0.0,
                    'total_covered' => 0.0,
                    'overpaid_amount' => 0.0,
                    'refund_needed' => 0.0,
                    'refund_handled_amount' => 0.0,
                    'refund_pending_amount' => 0.0,
                    'refund_handled' => false,
                    'refund_pending' => false,
                    'balance_due' => 0.0,
                    'amount_due_now' => 0.0,
                    'settlement_paid' => 0.0,
                    'service_total' => 0.0,
                    'settled_service_amount' => $booking->settled_service_amount !== null ? (float) $booking->settled_service_amount : null,
                    'is_range_priced' => false,
                    'requires_settled_amount' => false,
                    'has_unfinalized_range_pricing' => false,
                    'service_price_mode' => (string) ($booking->service?->price_mode ?? 'fixed'),
                    'service_price_range_min' => $booking->service?->price_range_min !== null ? (float) $booking->service->price_range_min : null,
                    'service_price_range_max' => $booking->service?->price_range_max !== null ? (float) $booking->service->price_range_max : null,
                    'addon_total_price' => 0.0,
                    'add_ons' => [],
                    'package_status' => null,
                    'can_apply_package' => false,
                    'package_disabled_reason' => null,
                    'eligible_package_count' => 0,
                    'visit_register_order_id' => null,
                    'visit_checkout_finalized' => false,
                ];
            }

            $summary = $this->resolveAppointmentFinancialSummary($booking);

            return [
                ...$identity,
                'payment_status' => $this->calculateAppointmentPaymentStatus($summary),
                'deposit_contribution' => (float) $summary['deposit_contribution'],
                'deposit_paid' => (float) $summary['deposit_contribution'],
                'linked_booking_deposit' => (float) $summary['linked_booking_deposit'],
                'linked_booking_deposit_total' => (float) $summary['linked_booking_deposit'],
                'deposit_previously_collected' => (bool) $summary['deposit_previously_collected'],
                'deposit_previously_collected_amount' => (float) $summary['deposit_previously_collected_amount'],
                'package_offset' => (float) $summary['package_offset'],
                'total_covered' => (float) ($summary['total_covered'] ?? 0),
                'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
                'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
                'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
                'refund_pending_amount' => (float) ($summary['refund_pending_amount'] ?? 0),
                'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
                'refund_pending' => (bool) ($summary['refund_pending'] ?? false),
                'balance_due' => (float) $summary['balance_due'],
                'amount_due_now' => (float) $summary['amount_due_now'],
                'settlement_paid' => (float) ($summary['settlement_paid'] ?? 0),
                'service_total' => (float) $summary['service_total'],
                'settled_service_amount' => $summary['settled_service_amount'] ?? null,
                'is_range_priced' => (bool) ($summary['is_range_priced'] ?? false),
                'requires_settled_amount' => (bool) ($summary['requires_settled_amount'] ?? false),
                'has_unfinalized_range_pricing' => $this->appointmentSummaryHasUnfinalizedRangePricing($summary),
                'service_price_mode' => (string) ($booking->service?->price_mode ?? 'fixed'),
                'service_price_range_min' => $booking->service?->price_range_min !== null ? (float) $booking->service->price_range_min : null,
                'service_price_range_max' => $booking->service?->price_range_max !== null ? (float) $booking->service->price_range_max : null,
                'addon_total_price' => (float) ($summary['addon_total_price'] ?? 0),
                'add_ons' => $summary['add_ons'] ?? [],
                'package_status' => $summary['package_status'],
                'can_apply_package' => (bool) ($summary['can_apply_package'] ?? false),
                'package_disabled_reason' => $summary['package_disabled_reason'] ?? null,
                'eligible_package_count' => (int) ($summary['eligible_package_count'] ?? 0),
                ...$this->resolveAppointmentVisitCheckoutMeta((int) $booking->id),
            ];
        })->values();

        if ($hydrateBeforeFilter) {
            $mappedRows = $mappedRows
                ->filter(fn (array $row) => $this->appointmentRowBlocksActiveSchedule($row, $unpaidOnly))
                ->values();
            $totalRows = $mappedRows->count();
            $rows = $mappedRows->forPage($page, $perPage)->values();
        } else {
            $rows = $mappedRows;
        }
        $lastPage = max(1, (int) ceil($totalRows / $perPage));

        $pendingCancellationRequestsCount = BookingCancellationRequest::query()
            ->whereHas('booking', function ($query) use ($request) {
                $this->applyPosAppointmentBranchScope($query, $request);
            })
            ->where('status', 'pending')
            ->count();

        return $this->respond([
            'data' => $rows,
            'current_page' => $page,
            'last_page' => $lastPage,
            'per_page' => $perPage,
            'total' => $totalRows,
            'pending_cancellation_requests_count' => $pendingCancellationRequestsCount,
        ]);
    }

    /**
     * POS: review cancellation requests (same rules as admin; requires auth + pos.checkout on route).
     */
    public function posCancellationRequestsIndex(Request $request)
    {
        $request->merge([
            'status' => $request->query('status', 'pending'),
            'per_page' => min(100, max(1, (int) $request->query('per_page', 50))),
        ]);

        return app(CancellationRequestController::class)->index($request);
    }

    public function posCancellationRequestApprove(Request $request, int $id)
    {
        return app(CancellationRequestController::class)->approve($request, $id);
    }

    public function posCancellationRequestReject(Request $request, int $id)
    {
        return app(CancellationRequestController::class)->reject($request, $id);
    }

    public function appointmentDetail(int $id)
    {
        $booking = Booking::query()
            ->with([
                'customer:id,name,phone,email',
                'service:id,name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type,duration_min',
                'staff:id,name',
                'storeLocation:id,name,code,display_code',
                'itemPhotos:id,booking_id,file_path,created_at',
                'servicePhotos:id,booking_id,image_path,caption,sort_order,created_at',
                'payments',
                'orderItems.order.uploads',
            ])
            ->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, request());

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $packageClaims = $this->resolvePerLinePackageClaims($booking, $summary);
        $history = $this->resolveAppointmentPaymentHistory((int) $booking->id);
        $staffSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0));
        $holdDepositMeta = $this->resolveHoldDepositOrderMeta($booking);

        $guestName = trim((string) ($booking->guest_name ?? ''));
        $guestPhone = trim((string) ($booking->guest_phone ?? ''));
        $guestEmail = trim((string) ($booking->guest_email ?? ''));

        return $this->respond([
            'id' => (int) $booking->id,
            'store_location_id' => $booking->store_location_id ? (int) $booking->store_location_id : null,
            'store_location' => $booking->storeLocation?->toBranchRef(),
            'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
            'status' => (string) $booking->status,
            'payment_status' => $this->calculateAppointmentPaymentStatus($summary),
            'hold_expires_at' => optional($booking->hold_expires_at)?->toIso8601String(),
            'hold_deposit_order' => $holdDepositMeta['order'] ?? null,
            'hold_linked_bookings' => $holdDepositMeta['linked_bookings'] ?? [],
            'payment_proofs' => $this->mapAppointmentPaymentProofs($booking),
            'appointment_start_at' => optional($booking->start_at)?->toIso8601String(),
            'appointment_end_at' => optional($booking->end_at)?->toIso8601String(),
            'schedule_override' => $this->serializeScheduleOverride($booking),
            'customer' => $booking->customer_id
                ? [
                    'id' => (int) $booking->customer_id,
                    'name' => (string) ($booking->customer?->name ?? ''),
                    'phone' => $booking->customer?->phone,
                    'email' => $booking->customer?->email,
                ]
                : null,
            'guest_name' => $guestName !== '' ? $guestName : null,
            'guest_phone' => $guestPhone !== '' ? $guestPhone : null,
            'guest_email' => $guestEmail !== '' ? $guestEmail : null,
            'notes' => ($bookingNotes = BookingNotes::customerRemarksForDisplay($booking->notes)) !== null && $bookingNotes !== '' ? $bookingNotes : null,
            'void_remarks' => ($voidRemarks = BookingNotes::voidRemarksForDisplay($booking->notes)) !== null && $voidRemarks !== '' ? $voidRemarks : null,
            'settlement_notes' => ($settlementNotes = trim((string) ($booking->settlement_notes ?? ''))) !== '' ? $settlementNotes : null,
            'reschedule_reason' => ($rescheduleReason = trim((string) ($booking->reschedule_reason ?? ''))) !== '' ? $rescheduleReason : null,
            'rescheduled_at' => optional($booking->rescheduled_at)?->toIso8601String(),
            'reschedule_count' => max(0, (int) ($booking->reschedule_count ?? 0)),
            'service' => [
                'id' => (int) ($booking->service?->id ?? 0),
                'name' => (string) ($booking->service?->name ?? '-'),
                'cn_name' => $booking->service?->cn_name,
                'service_type' => (string) ($booking->service?->service_type ?? ''),
                'duration_min' => max(0, (int) ($booking->service?->duration_min ?? 0)),
                'price_mode' => (string) ($booking->service?->price_mode ?? 'fixed'),
                'price_range_min' => $booking->service?->price_range_min !== null ? (float) $booking->service->price_range_min : null,
                'price_range_max' => $booking->service?->price_range_max !== null ? (float) $booking->service->price_range_max : null,
            ],
            'staff' => [
                'id' => (int) ($booking->staff?->id ?? 0),
                'name' => (string) ($booking->staff?->name ?? '-'),
            ],
            'staff_splits' => $staffSplits->values()->all(),
            'service_total' => (float) $summary['service_total'],
            'main_services' => $summary['main_services'] ?? [],
            'main_service_settlement_items' => $summary['main_service_settlement_items'] ?? [],
            'settled_service_amount' => $summary['settled_service_amount'],
            'is_range_priced' => (bool) $summary['is_range_priced'],
            'requires_settled_amount' => (bool) $summary['requires_settled_amount'],
            'deposit_contribution' => (float) $summary['deposit_contribution'],
            'deposit_paid' => (float) $summary['deposit_contribution'],
            'linked_booking_deposit' => (float) $summary['linked_booking_deposit'],
            'linked_booking_deposit_total' => (float) $summary['linked_booking_deposit'],
            'deposit_previously_collected' => (bool) $summary['deposit_previously_collected'],
            'deposit_previously_collected_amount' => (float) $summary['deposit_previously_collected_amount'],
            'package_offset' => (float) $summary['package_offset'],
            'total_covered' => (float) ($summary['total_covered'] ?? 0),
            'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
            'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
            'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
            'refund_pending_amount' => (float) ($summary['refund_pending_amount'] ?? 0),
            'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
            'refund_pending' => (bool) ($summary['refund_pending'] ?? false),
            'settlement_paid' => (float) $summary['settlement_paid'],
            'service_balance_due' => (float) ($summary['service_balance_due'] ?? 0),
            'balance_due' => (float) $summary['balance_due'],
            'amount_due_now' => (float) $summary['amount_due_now'],
            'add_ons' => $summary['add_ons'],
            // Same settlement rows collect-payment discounts against (includes line_key + balance_due).
            'addon_settlement_items' => $summary['addon_settlement_items'] ?? [],
            'addon_total_duration_min' => (int) $summary['addon_total_duration_min'],
            'estimated_duration_min' => (int) ($summary['estimated_duration_min'] ?? $this->recalculateAppointmentDurationMin($booking)),
            'addon_total_price' => (float) $summary['addon_total_price'],
            'settlement_discount_total' => (float) ($summary['settlement_discount_total'] ?? 0),
            'addon_paid_online' => (float) $summary['addon_paid_online'],
            'addon_paid_settlement' => (float) $summary['addon_paid_settlement'],
            'addon_balance_due' => (float) $summary['addon_balance_due'],
            'package_status' => $summary['package_status'],
            'can_apply_package' => (bool) ($summary['can_apply_package'] ?? false),
            'package_disabled_reason' => $summary['package_disabled_reason'] ?? null,
            'eligible_package_count' => (int) ($summary['eligible_package_count'] ?? 0),
            'package_claims' => $packageClaims,
            'payment_history' => $history,
            'receipts' => $history,
                'deposit_transactions' => $this->resolveAppointmentDepositTransactions($booking),
                'refund_transactions' => $this->resolveAppointmentRefundTransactions($booking),
            ...$this->resolveAppointmentVisitCheckoutMeta((int) $booking->id),
            'uploaded_item_photos' => $booking->itemPhotos->map(fn ($photo) => [
                'id' => (int) $photo->id,
                'image_path' => (string) ($photo->file_path ?? ''),
                'image_url' => $photo->file_url,
                'created_at' => optional($photo->created_at)?->toIso8601String(),
            ])->values()->all(),
            'service_photos' => $booking->servicePhotos->map(fn ($photo) => [
                'id' => (int) $photo->id,
                'booking_id' => (int) $photo->booking_id,
                'image_path' => (string) ($photo->image_path ?? ''),
                'image_url' => $photo->image_url,
                'caption' => $photo->caption,
                'created_at' => optional($photo->created_at)?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    public function sendBookingConfirmationEmail(Request $request, int $id)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $booking = Booking::query()
            ->with(['service', 'staff', 'customer', 'storeLocation'])
            ->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);

        if ((string) $booking->status !== 'CONFIRMED') {
            return $this->respondError(__('Only CONFIRMED bookings can receive a confirmation email.'), 422);
        }

        $addonItems = collect(is_array($booking->addon_items_json) ? $booking->addon_items_json : [])
            ->map(fn ($item) => is_array($item) ? [
                'name' => (string) ($item['name'] ?? $item['label'] ?? 'Add-on'),
                'extra_duration_min' => (int) ($item['extra_duration_min'] ?? 0),
                'extra_price' => round((float) ($item['extra_price'] ?? 0), 2),
            ] : null)
            ->filter()
            ->values()
            ->all();

        $customerName = $booking->billing_name
            ?: $booking->guest_name
            ?: $booking->customer?->name
            ?: 'Customer';

        $contactPhone = $this->resolveContactPhoneForEmail();

        Mail::to($validated['email'])->queue(new BookingConfirmationMail(
            bookingCode: (string) ($booking->booking_code ?? ''),
            customerName: $customerName,
            serviceName: (string) ($booking->service?->name ?? 'Service'),
            staffName: (string) ($booking->staff?->name ?? ''),
            appointmentDate: $booking->start_at?->format('l, d M Y') ?? '—',
            appointmentStartTime: $booking->start_at?->format('h:i A') ?? '—',
            appointmentEndTime: $booking->end_at?->format('h:i A') ?? '—',
            durationMin: (int) ($booking->service?->duration_min ?? 0),
            depositAmount: (float) ($booking->deposit_amount ?? 0),
            source: (string) ($booking->source ?? 'STAFF'),
            addonItems: $addonItems,
            contactPhone: $contactPhone,
                    venue: \App\Support\BranchEmailPresentation::from($booking->storeLocation),
        ));

        $this->appointmentActivityLogService->log($booking, 'appointment.email_queued', $request->user(), [
            'recipient_email' => $validated['email'],
        ]);

        return $this->respond(['ok' => true]);
    }

    public function applyPackageToAppointment(Request $request, int $id)
    {
        $booking = Booking::query()->with('service')->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        $this->requireAppointmentBranchCashShift($booking);
        if (! $booking->customer_id || ! $booking->service_id) {
            return $this->respondError(__('Appointment must have customer and service to apply package.'), 422);
        }

        try {
            $this->customerServicePackageService->reserve(
                (int) $booking->customer_id,
                (int) $booking->service_id,
                'POS',
                (int) $booking->id,
                1,
                'Applied from POS appointment settlement',
            );
        } catch (\Throwable $e) {
            return $this->respondError($e->getMessage() ?: __('Unable to apply package to this appointment.'), 422);
        }

        $freshBooking = $booking->fresh(['customer', 'service', 'staff']);
        $this->appointmentActivityLogService->log($freshBooking, 'appointment.package_applied', $request->user());

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($freshBooking),
        ], __('Package reserved successfully for appointment.'));
    }

    public function releasePackageForAppointment(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service', 'customer', 'staff'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if (! $booking->customer_id || ! $booking->service_id) {
            return $this->respondError(__('Appointment must have customer and service to release package.'), 422);
        }

        // Release reserved claims only (consumed cannot be released).
        $this->customerServicePackageService->releaseReservedClaimsForBooking((int) $booking->id);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Package claim released for appointment.'));
    }

    public function eligiblePackagesForAppointment(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);

        if (! $booking->customer_id) {
            return $this->respond(['packages' => [], 'current_claims' => [], 'appointment_lines' => []]);
        }

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $allLines = $this->resolveAppointmentPackageLinesForBooking($booking, $summary);
        $currentClaims = $this->resolveAppointmentPackageClaimsCollection($booking);

        return $this->respond($this->buildEligiblePackagesPayload((int) $booking->customer_id, $allLines, $currentClaims));
    }

    public function eligiblePackagesForServiceCartItem(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->with(['bookingService', 'customer'])->findOrFail($itemId);

        if (! $item->customer_id) {
            return $this->respond(['packages' => [], 'current_claims' => [], 'appointment_lines' => []]);
        }

        $allLines = $this->resolveServiceCartItemPackageLines($item);
        $currentClaims = CustomerServicePackageUsage::query()
            ->where('used_from', 'POS')
            ->where('used_ref_id', (int) $item->id)
            ->whereIn('status', ['reserved', 'consumed'])
            ->get();

        return $this->respond($this->buildEligiblePackagesPayload((int) $item->customer_id, $allLines, $currentClaims));
    }

    public function batchApplyPackagesToServiceCartItem(Request $request, int $itemId)
    {
        $this->mergeJsonPayload($request);
        $validated = $request->validate([
            'applications' => ['required', 'array', 'min:1'],
            'applications.*.customer_service_package_id' => ['required', 'integer'],
            'applications.*.booking_service_id' => ['required', 'integer'],
            'applications.*.line_type' => ['required', 'string', 'in:main_service,addon'],
            'applications.*.line_index' => ['required', 'integer', 'min:0'],
            'applications.*.used_qty' => ['nullable', 'integer', 'min:1'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->with(['bookingService', 'customer'])->findOrFail($itemId);

        if (! $item->customer_id) {
            return $this->respondError(__('Package can only be applied for members.'), 422);
        }

        $customerId = (int) $item->customer_id;
        $applications = collect($validated['applications']);

        try {
            DB::transaction(function () use ($applications, $customerId, $item) {
                foreach ($applications as $application) {
                    $packageId = (int) $application['customer_service_package_id'];
                    $bookingServiceId = (int) $application['booking_service_id'];
                    $usedQty = (int) ($application['used_qty'] ?? 1);

                    CustomerServicePackage::query()
                        ->where('id', $packageId)
                        ->where('customer_id', $customerId)
                        ->where('status', 'active')
                        ->where(function ($q) {
                            $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                        })
                        ->firstOrFail();

                    $this->customerServicePackageService->reserveFromSpecificPackage(
                        $customerId,
                        $bookingServiceId,
                        $packageId,
                        'POS',
                        (int) $item->id,
                        $usedQty,
                        'Applied from POS service cart item (batch)',
                    );
                }
            });
        } catch (\Throwable $e) {
            return $this->respondError($e->getMessage() ?: __('Unable to apply packages.'), 422);
        }

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.service',
                'appointmentSettlementItems.booking.customer',
                'appointmentSettlementItems.booking.staff',
            ])),
        ], __('Packages applied successfully.'));
    }

    public function batchReleasePackagesForServiceCartItem(Request $request, int $itemId)
    {
        $this->mergeJsonPayload($request);
        $validated = $request->validate([
            'releases' => ['required', 'array', 'min:1'],
            'releases.*.usage_id' => ['required', 'integer'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->findOrFail($itemId);
        $usageIds = collect($validated['releases'])->pluck('usage_id')->map(fn ($v) => (int) $v)->all();

        $released = CustomerServicePackageUsage::query()
            ->whereIn('id', $usageIds)
            ->where('used_from', 'POS')
            ->where('used_ref_id', (int) $item->id)
            ->where('status', 'reserved')
            ->update([
                'status' => 'released',
                'released_at' => now(),
                'updated_at' => now(),
            ]);

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.service',
                'appointmentSettlementItems.booking.customer',
                'appointmentSettlementItems.booking.staff',
            ])),
            'released_count' => (int) $released,
        ], __('Package claims released.'));
    }

    protected function resolveServiceCartItemPackageLines(PosCartServiceItem $item): array
    {
        $lines = [];
        $rawItems = collect((array) ($item->addon_items_json ?? []));
        $mainBlocks = $rawItems
            ->filter(fn ($row) => strtolower((string) ($row['item_kind'] ?? '')) === 'main_service')
            ->values();

        if ($mainBlocks->isNotEmpty()) {
            foreach ($mainBlocks as $idx => $service) {
                $serviceId = (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0);
                if ($serviceId <= 0) {
                    continue;
                }

                $lines[] = [
                    'line_type' => 'main_service',
                    'line_index' => $idx,
                    'booking_service_id' => $serviceId,
                    'service_name' => (string) ($service['name'] ?? $service['label'] ?? $item->service_name_snapshot ?? 'Service'),
                    'cn_name' => $service['cn_name'] ?? $service['cn_label'] ?? $service['linked_cn_name'] ?? null,
                ];

                foreach (collect((array) ($service['addon_items'] ?? []))->values() as $addonIdx => $addon) {
                    $addonServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
                    if ($addonServiceId <= 0) {
                        continue;
                    }
                    $lines[] = [
                        'line_type' => 'addon',
                        'line_index' => $addonIdx,
                        'booking_service_id' => $addonServiceId,
                        'service_name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                        'cn_name' => $addon['cn_name'] ?? $addon['cn_label'] ?? $addon['linked_cn_name'] ?? null,
                        'parent_service_index' => $idx,
                    ];
                }
            }

            return $lines;
        }

        $serviceId = (int) $item->booking_service_id;
        if ($serviceId > 0) {
            $lines[] = [
                'line_type' => 'main_service',
                'line_index' => 0,
                'booking_service_id' => $serviceId,
                'service_name' => (string) ($item->service_name_snapshot ?? $item->bookingService?->name ?? 'Service'),
                'cn_name' => $item->bookingService?->cn_name,
            ];
        }

        foreach ($rawItems
            ->filter(fn ($row) => strtolower((string) ($row['item_kind'] ?? '')) !== 'main_service')
            ->filter(fn ($row) => (int) ($row['id'] ?? 0) > 0)
            ->values() as $addonIdx => $addon) {
            $addonServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
            if ($addonServiceId <= 0) {
                continue;
            }
            $lines[] = [
                'line_type' => 'addon',
                'line_index' => $addonIdx,
                'booking_service_id' => $addonServiceId,
                'service_name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                'cn_name' => $addon['cn_name'] ?? $addon['cn_label'] ?? $addon['linked_cn_name'] ?? null,
                'parent_service_index' => 0,
            ];
        }

        return $lines;
    }

    protected function resolveAppointmentPackageClaimsCollection(Booking $booking): \Illuminate\Support\Collection
    {
        $posCartItemIds = $this->resolvePosCartServiceItemIdsForBookingCached((int) $booking->id);

        return CustomerServicePackageUsage::query()
            ->where(function ($q) use ($booking, $posCartItemIds) {
                $q->where('booking_id', (int) $booking->id)
                    ->orWhere(function ($q2) use ($booking) {
                        $q2->where('used_from', 'POS')
                            ->where('used_ref_id', (int) $booking->id)
                            ->whereNull('booking_id');
                    });

                if ($posCartItemIds !== []) {
                    $q->orWhere(function ($q3) use ($posCartItemIds) {
                        $q3->where('used_from', 'POS')
                            ->whereIn('used_ref_id', $posCartItemIds);
                    })->orWhereIn('booking_id', $posCartItemIds);
                }
            })
            ->whereIn('status', ['reserved', 'consumed'])
            ->get();
    }

    protected function resolveAddonPackageLineBookingServiceId(array $addon, \Illuminate\Support\Collection $optionsById): int
    {
        $linkedId = (int) ($addon['linked_booking_service_id'] ?? 0);
        if ($linkedId > 0) {
            return $linkedId;
        }

        $optionId = (int) ($addon['id'] ?? 0);
        if ($optionId <= 0) {
            return 0;
        }

        $option = $optionsById->get($optionId);

        return $option ? (int) ($option->linked_booking_service_id ?? 0) : 0;
    }

    /**
     * @return array<int, array{line_type: string, line_index: int, booking_service_id: int, service_name: string, cn_name?: string|null, parent_service_index?: int}>
     */
    protected function resolveAppointmentPackageLinesForBooking(Booking $booking, ?array $summary = null): array
    {
        $summary = $summary ?? $this->resolveAppointmentFinancialSummary($booking);
        $mainServices = collect($summary['main_services'] ?? []);
        $addonCandidates = collect($summary['addon_settlement_items'] ?? [])
            ->concat($summary['add_ons'] ?? [])
            ->concat($mainServices->flatMap(fn (array $service) => $service['add_ons'] ?? []))
            ->filter(fn ($addon) => is_array($addon))
            ->values();

        $optionIds = $addonCandidates
            ->filter(fn (array $addon) => (int) ($addon['linked_booking_service_id'] ?? 0) <= 0)
            ->map(fn (array $addon) => (int) ($addon['id'] ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        $optionsById = $optionIds->isNotEmpty()
            ? BookingServiceQuestionOption::query()
                ->whereIn('id', $optionIds->all())
                ->get(['id', 'linked_booking_service_id', 'label', 'cn_label'])
                ->keyBy('id')
            : collect();

        $allLines = [];
        $seenKeys = [];

        $appendLine = function (array $line) use (&$allLines, &$seenKeys): void {
            $serviceId = (int) ($line['booking_service_id'] ?? 0);
            if ($serviceId <= 0) {
                return;
            }

            $key = (string) ($line['line_type'] ?? 'main_service')
                . ':'
                . (int) ($line['line_index'] ?? 0)
                . ':'
                . $serviceId;
            if (isset($seenKeys[$key])) {
                return;
            }

            $seenKeys[$key] = true;
            $allLines[] = $line;
        };

        foreach ($mainServices as $idx => $service) {
            $serviceId = (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0);
            if ($serviceId > 0) {
                $appendLine([
                    'line_type' => 'main_service',
                    'line_index' => $idx,
                    'booking_service_id' => $serviceId,
                    'service_name' => (string) ($service['name'] ?? 'Service'),
                    'cn_name' => $service['cn_name'] ?? null,
                ]);
            }

            foreach (($service['add_ons'] ?? []) as $addonIdx => $addon) {
                if (! is_array($addon)) {
                    continue;
                }
                $addonServiceId = $this->resolveAddonPackageLineBookingServiceId($addon, $optionsById);
                if ($addonServiceId <= 0) {
                    continue;
                }
                $appendLine([
                    'line_type' => 'addon',
                    'line_index' => $addonIdx,
                    'booking_service_id' => $addonServiceId,
                    'service_name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                    'cn_name' => $addon['cn_name'] ?? $addon['cn_label'] ?? null,
                    'parent_service_index' => $idx,
                ]);
            }
        }

        foreach ((array) ($summary['addon_settlement_items'] ?? []) as $addonIdx => $addon) {
            if (! is_array($addon)) {
                continue;
            }
            $addonServiceId = $this->resolveAddonPackageLineBookingServiceId($addon, $optionsById);
            if ($addonServiceId <= 0) {
                continue;
            }
            $appendLine([
                'line_type' => 'addon',
                'line_index' => $addonIdx,
                'booking_service_id' => $addonServiceId,
                'service_name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                'cn_name' => $addon['cn_name'] ?? $addon['cn_label'] ?? null,
            ]);
        }

        $listedAddonServiceIds = collect($allLines)
            ->filter(fn (array $line) => ($line['line_type'] ?? '') === 'addon')
            ->pluck('booking_service_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique();

        foreach ((array) ($summary['add_ons'] ?? []) as $addonIdx => $addon) {
            if (! is_array($addon)) {
                continue;
            }
            $addonServiceId = $this->resolveAddonPackageLineBookingServiceId($addon, $optionsById);
            if ($addonServiceId <= 0 || $listedAddonServiceIds->contains($addonServiceId)) {
                continue;
            }
            $appendLine([
                'line_type' => 'addon',
                'line_index' => 1000 + $addonIdx,
                'booking_service_id' => $addonServiceId,
                'service_name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                'cn_name' => $addon['cn_name'] ?? $addon['cn_label'] ?? null,
            ]);
        }

        return $allLines;
    }

    protected function buildEligiblePackagesPayload(int $customerId, array $allLines, $currentClaims): array
    {
        $customerPackages = CustomerServicePackage::query()
            ->with(['servicePackage', 'balances.bookingService'])
            ->where('customer_id', $customerId)
            ->where('status', 'active')
            ->where(function ($query) {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>=', now());
            })
            ->orderBy('created_at')
            ->get();

        $packages = $customerPackages->map(function (CustomerServicePackage $pkg) use ($allLines, $currentClaims) {
            $items = $pkg->balances->map(function (CustomerServicePackageBalance $balance) use ($pkg) {
                $reservedQty = (int) CustomerServicePackageUsage::query()
                    ->where('customer_service_package_id', $pkg->id)
                    ->where('booking_service_id', $balance->booking_service_id)
                    ->where('status', 'reserved')
                    ->sum('used_qty');

                return [
                    'booking_service_id' => (int) $balance->booking_service_id,
                    'service_name' => (string) ($balance->bookingService?->name ?? 'Service'),
                    'total_qty' => (int) $balance->total_qty,
                    'used_qty' => (int) $balance->used_qty,
                    'remaining_qty' => (int) $balance->remaining_qty,
                    'reserved_qty' => $reservedQty,
                    'available_qty' => max(0, (int) $balance->remaining_qty - $reservedQty),
                ];
            });

            $eligibleLines = collect($allLines)->map(function (array $line) use ($items, $currentClaims, $pkg) {
                $matchingItem = $items->first(fn ($item) => $item['booking_service_id'] === $line['booking_service_id']);
                $alreadyAppliedThisPackage = $currentClaims
                    ->where('customer_service_package_id', $pkg->id)
                    ->where('booking_service_id', $line['booking_service_id'])
                    ->isNotEmpty();
                $claimedOnBooking = $currentClaims
                    ->where('booking_service_id', $line['booking_service_id'])
                    ->isNotEmpty();

                if (! $matchingItem) {
                    return [
                        ...$line,
                        'can_apply' => false,
                        'already_applied' => $alreadyAppliedThisPackage,
                        'reason' => 'Package does not include this service',
                        'available_qty' => 0,
                    ];
                }

                if ($claimedOnBooking && ! $alreadyAppliedThisPackage) {
                    return [
                        ...$line,
                        'can_apply' => false,
                        'already_applied' => false,
                        'reason' => 'Already covered by another package',
                        'available_qty' => $matchingItem['available_qty'],
                    ];
                }

                $canApply = ! $alreadyAppliedThisPackage && $matchingItem['available_qty'] > 0;
                $reason = null;
                if ($alreadyAppliedThisPackage) {
                    $reason = null;
                } elseif ($matchingItem['available_qty'] <= 0) {
                    $reason = 'No balance remaining';
                }

                return [
                    ...$line,
                    'can_apply' => $canApply,
                    'already_applied' => $alreadyAppliedThisPackage,
                    'reason' => $reason,
                    'available_qty' => $matchingItem['available_qty'],
                ];
            })->values()->all();

            $hasAnyRelevantLine = collect($eligibleLines)->contains(fn ($line) =>
                $line['can_apply'] || $line['already_applied'] || $line['available_qty'] > 0
            );

            return [
                'customer_service_package_id' => (int) $pkg->id,
                'package_name' => (string) ($pkg->servicePackage?->name ?? 'Package'),
                'status' => (string) $pkg->status,
                'started_at' => optional($pkg->started_at)?->toIso8601String(),
                'expires_at' => optional($pkg->expires_at)?->toIso8601String(),
                'items' => $items->values()->all(),
                'eligible_lines' => $eligibleLines,
                'has_relevant_lines' => $hasAnyRelevantLine,
            ];
        })->values()->all();

        $currentClaimsMapped = $currentClaims->map(fn (CustomerServicePackageUsage $usage) => $this->mapPackageUsageClaimRow($usage))->values()->all();

        return [
            'packages' => $packages,
            'current_claims' => $currentClaimsMapped,
            'appointment_lines' => $allLines,
        ];
    }
    public function batchApplyPackagesToAppointment(Request $request, int $id)
    {
        $this->mergeJsonPayload($request);
        $validated = $request->validate([
            'applications' => ['required', 'array', 'min:1'],
            'applications.*.customer_service_package_id' => ['required', 'integer'],
            'applications.*.booking_service_id' => ['required', 'integer'],
            'applications.*.line_type' => ['required', 'string', 'in:main_service,addon'],
            'applications.*.line_index' => ['required', 'integer', 'min:0'],
            'applications.*.used_qty' => ['nullable', 'integer', 'min:1'],
        ]);

        $booking = Booking::query()->with(['service', 'customer', 'staff'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);

        if (! $booking->customer_id) {
            return $this->respondError(__('Package can only be applied for members.'), 422);
        }

        $customerId = (int) $booking->customer_id;
        $applications = collect($validated['applications']);

        try {
            DB::transaction(function () use ($applications, $customerId, $booking) {
                foreach ($applications as $application) {
                    $packageId = (int) $application['customer_service_package_id'];
                    $bookingServiceId = (int) $application['booking_service_id'];
                    $usedQty = (int) ($application['used_qty'] ?? 1);

                    $pkg = CustomerServicePackage::query()
                        ->where('id', $packageId)
                        ->where('customer_id', $customerId)
                        ->where('status', 'active')
                        ->where(function ($q) {
                            $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
                        })
                        ->firstOrFail();

                    $usage = $this->customerServicePackageService->reserveFromSpecificPackage(
                        $customerId,
                        $bookingServiceId,
                        $packageId,
                        'POS',
                        (int) $booking->id,
                        $usedQty,
                        'Applied from POS appointment (batch)',
                    );
                }
            });
        } catch (\Throwable $e) {
            return $this->respondError($e->getMessage() ?: __('Unable to apply packages.'), 422);
        }

        $freshBooking = $booking->fresh(['customer', 'service', 'staff']);
        $this->appointmentActivityLogService->log($freshBooking, 'appointment.package_applied', $request->user(), [
            'applied_count' => $applications->count(),
        ]);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($freshBooking),
        ], __('Packages applied successfully.'));
    }

    public function batchReleasePackagesForAppointment(Request $request, int $id)
    {
        $this->mergeJsonPayload($request);
        $validated = $request->validate([
            'releases' => ['required', 'array', 'min:1'],
            'releases.*.usage_id' => ['required', 'integer'],
        ]);

        $booking = Booking::query()->with(['service', 'customer', 'staff'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        $usageIds = collect($validated['releases'])->pluck('usage_id')->map(fn ($v) => (int) $v)->all();

        $released = $this->customerServicePackageService->releaseClaimsForBookingByUsageIds(
            (int) $booking->id,
            $usageIds,
        );

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
            'released_count' => (int) $released,
        ], __('Package claims released.'));
    }

    public function collectAppointmentPayment(Request $request, int $id)
    {
        $this->mergeJsonPayload($request);
        $hasPaymentsPayload = is_array($request->input('payments')) && count((array) $request->input('payments')) > 0;

        $validated = $request->validate(array_merge([
            'payment_method' => $hasPaymentsPayload
                ? ['nullable', 'string', 'max:50']
                : ['required', 'in:cash,qrpay,billplz_credit_card,credit_card,customer_balance'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'gt:0'],
            'qr_payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_remark' => ['nullable', 'string', 'max:255'],
            // Per-service / per-addon discounts (POS appointments checkout). When present, whole-settlement discount is ignored.
            'discount_lines' => ['nullable', 'array'],
            'discount_lines.*.line_key' => ['required', 'string', 'max:180'],
            'discount_lines.*.discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_lines.*.discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_lines.*.discount_remark' => ['nullable', 'string', 'max:255'],
            'settlement_line_staff_splits' => ['nullable', 'array'],
            'settlement_line_staff_splits.*.line_key' => ['nullable', 'string', 'max:255'],
            'settlement_line_staff_splits.*.line_type' => ['required_with:settlement_line_staff_splits', 'string', 'max:80'],
            'settlement_line_staff_splits.*.line_ref_id' => ['nullable'],
            'settlement_line_staff_splits.*.staff_splits' => ['nullable', 'array'],
            'settlement_line_staff_splits.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'settlement_line_staff_splits.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:0', 'max:100'],
        ], $this->posStaffSplitAmountValidationRules()));

        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        $this->requireAppointmentBranchCashShift($booking);
        if (! $this->bookingEligibleForPosSettlement($booking)) {
            return $this->respondError(__('This appointment needs a linked member or guest, and a service, before settlement.'), 422);
        }

        if (str_starts_with(strtoupper(trim((string) ($booking->guest_name ?? ''))), 'UNKNOWN')) {
            $booking->customer_id = null;
            $booking->guest_name = 'UNKNOWN';
            $booking->guest_phone = null;
            $booking->guest_email = null;
            $booking->save();
            $booking->refresh();
        }

        if (($booking->service?->price_mode ?? 'fixed') === 'range' && $booking->settled_service_amount === null) {
            return $this->respondError(__('Please set the service amount before collecting payment. This service uses range pricing.'), 422);
        }

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $hasUnfinalizedRangePrice = collect($summary['main_services'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false))
            || collect($summary['add_ons'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false));
        if ($hasUnfinalizedRangePrice) {
            return $this->respondError(__('Range pricing — please set final price before checkout.'), 422);
        }

        $balanceDue = (float) $summary['balance_due'];
        if ($balanceDue <= 0) {
            return $this->respondError(__('No balance due for this appointment.'), 422);
        }

        $requestedDiscountLines = collect($validated['discount_lines'] ?? [])
            ->filter(fn ($row) => is_array($row) && trim((string) ($row['line_key'] ?? '')) !== '')
            ->mapWithKeys(function (array $row) {
                $lineKey = trim((string) $row['line_key']);

                return [$lineKey => [
                    'discount_type' => $row['discount_type'] ?? null,
                    'discount_value' => (float) ($row['discount_value'] ?? 0),
                    'discount_remark' => isset($row['discount_remark']) ? trim((string) $row['discount_remark']) : null,
                ]];
            });
        $usePerLineDiscounts = $requestedDiscountLines->isNotEmpty();

        $discountType = $validated['discount_type'] ?? null;
        $discountValue = (float) ($validated['discount_value'] ?? 0);
        if ($usePerLineDiscounts || ! $discountType || $discountValue <= 0) {
            $discountType = null;
            $discountValue = 0.0;
        }

        if ($discountType === 'percentage' && $discountValue > 100) {
            return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
        }

        if ($discountType === 'fixed' && $discountValue > $balanceDue + 0.0001) {
            return $this->respondError(__('Fixed discount must not exceed settlement amount due.'), 422);
        }

        $discountRemark = isset($validated['discount_remark']) ? trim((string) $validated['discount_remark']) : null;

        $mainSettlementItemsForDiscount = collect((array) ($summary['main_service_settlement_items'] ?? []));
        $addonSettlementItemsForDiscount = collect((array) ($summary['addon_settlement_items'] ?? []));
        $payableLineGrossRows = collect();
        foreach ($mainSettlementItemsForDiscount as $mainIdx => $mainLine) {
            $lineGross = max(0, (float) ($mainLine['balance_due'] ?? 0));
            if ($lineGross <= 0.0001) {
                continue;
            }
            $payableLineGrossRows->push([
                'type' => 'service',
                'line' => $mainLine,
                'gross' => $lineGross,
                'line_key' => (string) ($mainLine['line_key'] ?? $this->appointmentSettlementLineKey('service', (array) $mainLine, (int) $mainIdx)),
            ]);
        }
        foreach ($addonSettlementItemsForDiscount as $addonIdx => $addon) {
            $lineGross = max(0, (float) ($addon['balance_due'] ?? 0));
            if ($lineGross <= 0.0001) {
                continue;
            }
            $payableLineGrossRows->push([
                'type' => 'addon',
                'line' => $addon,
                'gross' => $lineGross,
                'line_key' => (string) ($addon['line_key'] ?? $this->appointmentSettlementLineKey('addon', (array) $addon, (int) $addonIdx)),
            ]);
        }

        $lineDiscountsByIndex = [];
        $lineDiscountMetaByIndex = [];
        $totalDiscount = 0.0;

        if ($usePerLineDiscounts) {
            foreach ($payableLineGrossRows as $index => $lineGrossRow) {
                $lineGross = max(0, round((float) ($lineGrossRow['gross'] ?? 0), 2));
                $lineKey = (string) ($lineGrossRow['line_key'] ?? '');
                $draft = $requestedDiscountLines->get($lineKey);
                $lineType = $draft['discount_type'] ?? null;
                $lineValue = (float) ($draft['discount_value'] ?? 0);
                if (! $lineType || $lineValue <= 0) {
                    $lineDiscountsByIndex[$index] = 0.0;
                    $lineDiscountMetaByIndex[$index] = [
                        'discount_type' => null,
                        'discount_value' => 0.0,
                        'discount_remark' => null,
                    ];
                    continue;
                }
                if ($lineType === 'percentage' && $lineValue > 100) {
                    return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
                }
                if ($lineType === 'fixed' && $lineValue > $lineGross + 0.0001) {
                    return $this->respondError(__('Fixed discount must not exceed line total.'), 422);
                }
                $lineDiscount = min($lineGross, $this->resolveManualDiscountAmount((string) $lineType, $lineValue, $lineGross));
                $lineDiscountsByIndex[$index] = $lineDiscount;
                $lineDiscountMetaByIndex[$index] = [
                    'discount_type' => $lineType,
                    'discount_value' => $lineValue,
                    'discount_remark' => $draft['discount_remark'] ?? null,
                ];
                $totalDiscount = round($totalDiscount + $lineDiscount, 2);
            }
            if ($totalDiscount > $balanceDue + 0.0001) {
                return $this->respondError(__('Fixed discount must not exceed settlement amount due.'), 422);
            }
        } else {
            $totalDiscount = $this->resolveManualDiscountAmount((string) $discountType, $discountValue, $balanceDue);
            $remaining = $totalDiscount;
            $lineCount = $payableLineGrossRows->count();
            foreach ($payableLineGrossRows as $index => $lineGrossRow) {
                $lineGross = max(0, round((float) ($lineGrossRow['gross'] ?? 0), 2));
                if ($lineCount <= 1 || $index === $lineCount - 1) {
                    $lineDiscount = min($lineGross, max(0, round($remaining, 2)));
                } else {
                    $lineDiscount = min($lineGross, round($totalDiscount * ($lineGross / max($balanceDue, 0.0001)), 2));
                }
                $lineDiscountsByIndex[$index] = $lineDiscount;
                $lineDiscountMetaByIndex[$index] = [
                    'discount_type' => $lineDiscount > 0 ? $discountType : null,
                    'discount_value' => $lineDiscount > 0 ? $discountValue : 0.0,
                    'discount_remark' => $lineDiscount > 0 ? $discountRemark : null,
                ];
                $remaining = max(0, round($remaining - $lineDiscount, 2));
            }
            if ($remaining > 0.0001 && $lineCount > 0) {
                $lastIndex = $lineCount - 1;
                $lineDiscountsByIndex[$lastIndex] = min(
                    (float) ($payableLineGrossRows[$lastIndex]['gross'] ?? 0),
                    round(($lineDiscountsByIndex[$lastIndex] ?? 0) + $remaining, 2)
                );
            }
        }

        $amount = max(0, round($balanceDue - $totalDiscount, 2));
        if ($amount <= 0) {
            return $this->respondError(__('Payment amount must be greater than 0.'), 422);
        }
        $paymentRows = $this->resolveOrderPaymentRows($validated, $amount);
        app(\App\Services\PosPaymentMethodService::class)->assertAllowed((int) $booking->store_location_id, $paymentRows);
        $lineSplitPayloads = collect($validated['settlement_line_staff_splits'] ?? []);
        $payloadStaffIds = $lineSplitPayloads
            ->flatMap(fn (array $line) => collect($line['staff_splits'] ?? [])->pluck('staff_id'))
            ->map(fn ($staffId) => (int) $staffId)
            ->filter(fn (int $staffId) => $staffId > 0)
            ->unique()
            ->values();
        $summaryStaffIds = collect((array) ($summary['main_service_settlement_items'] ?? []))
            ->concat((array) ($summary['addon_settlement_items'] ?? []))
            ->flatMap(fn ($line) => collect($line['staff_splits'] ?? [])->pluck('staff_id'))
            ->concat($this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->pluck('staff_id'))
            ->map(fn ($staffId) => (int) $staffId)
            ->filter(fn (int $staffId) => $staffId > 0);
        $staffCommissionRates = DB::table('staffs')
            ->whereIn('id', $payloadStaffIds->concat($summaryStaffIds)->unique()->values()->all())
            ->pluck('service_commission_rate', 'id')
            ->map(fn ($rate) => (float) $rate)
            ->all();

        [$order, $receiptUrl] = DB::transaction(function () use ($request, $booking, $amount, $validated, $summary, $totalDiscount, $balanceDue, $paymentRows, $lineSplitPayloads, $staffCommissionRates, $lineDiscountsByIndex, $lineDiscountMetaByIndex) {
            $mainSettlementItems = collect((array) ($summary['main_service_settlement_items'] ?? []));
            $addonSettlementItems = collect((array) ($summary['addon_settlement_items'] ?? []));

            $normalizeSplits = function ($splits) {
                return collect($splits ?? [])
                    ->map(fn ($split) => StaffSplitNormalizer::mapIncomingRow(is_array($split) ? $split : []))
                    ->filter(fn (array $split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))
                    ->values();
            };
            $findLineSplitPayload = function (string $lineKey) use ($lineSplitPayloads) {
                return StaffSplitNormalizer::findLineStaffSplitPayload($lineSplitPayloads, $lineKey);
            };
            $bookingSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->values()->all();
            $packageRedemptionUnitsByService = $this->resolvePackageRedemptionUnitsForBooking((int) $booking->id);
            $takePackageRedemptionValue = function (int $bookingServiceId, int $quantity = 1) use (&$packageRedemptionUnitsByService): float {
                $quantity = max(1, $quantity);
                if ($bookingServiceId <= 0 || empty($packageRedemptionUnitsByService[$bookingServiceId])) {
                    return 0.0;
                }

                $amount = 0.0;
                for ($i = 0; $i < $quantity && ! empty($packageRedemptionUnitsByService[$bookingServiceId]); $i++) {
                    $amount += (float) array_shift($packageRedemptionUnitsByService[$bookingServiceId]);
                }

                return round($amount, 2);
            };
            $resolveLineSplits = function (string $lineKey, $lineSplits = [], $fallbackSplits = []) use ($findLineSplitPayload, $normalizeSplits, $booking) {
                $payload = $findLineSplitPayload($lineKey);
                $splits = $payload ? ($payload['staff_splits'] ?? []) : (! empty($lineSplits) ? $lineSplits : $fallbackSplits);

                $normalized = $normalizeSplits($splits);
                if ($normalized->isEmpty() && (int) ($booking->staff_id ?? 0) > 0) {
                    $normalized = $normalizeSplits([[
                        'staff_id' => (int) $booking->staff_id,
                        'share_percent' => 100,
                    ]]);
                }

                return $normalized;
            };
            $persistLineSplits = function (OrderItem $orderItem, $splits, string $lineType, string $lineKey, float $amountBasis, array $snapshot = []) use ($staffCommissionRates): void {
                $splitInput = is_array($splits) ? $splits : collect($splits)->values()->all();
                if ($splitInput === []) {
                    return;
                }

                $normalized = app(StaffSplitNormalizer::class)->normalizeIncoming($splitInput, $amountBasis);
                if ($normalized['error']) {
                    abort(422, $normalized['error']);
                }
                $splitRows = collect($normalized['splits'] ?? [])->values();
                if ($splitRows->isEmpty()) {
                    return;
                }
                foreach ($splitRows as $split) {
                    OrderItemStaffSplit::query()->create([
                        'order_item_id' => (int) $orderItem->id,
                        'line_type' => $lineType,
                        'line_ref_id' => $lineKey,
                        'staff_id' => (int) $split['staff_id'],
                        'share_percent' => (int) $split['share_percent'],
                        'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                        'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                        'amount_basis' => round(max(0, $amountBasis), 2),
                        'commission_rate_snapshot' => (float) ($staffCommissionRates[(int) $split['staff_id']] ?? 0),
                        'snapshot' => $snapshot,
                    ]);
                }
            };

            $lineDiscounts = $lineDiscountsByIndex;
            $lineDiscountMeta = $lineDiscountMetaByIndex;

            $order = Order::query()->create([
                'order_number' => 'POS-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                'store_location_id' => (int) $booking->store_location_id,
                'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                'created_by_user_id' => $request->user()->id,
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_method' => $this->orderPaymentMethodForRows($paymentRows),
                'payment_provider' => 'manual',
                'subtotal' => $balanceDue,
                'discount_total' => $totalDiscount,
                'shipping_fee' => 0,
                'grand_total' => $amount,
                'pickup_or_shipping' => 'in_store',
                'pickup_store_id' => null,
                'placed_at' => now(),
                'paid_at' => now(),
                'completed_at' => now(),
                'notes' => 'POS appointment settlement by staff #' . $request->user()->id . ' | booking_id=' . $booking->id,
            ]);

            $discountCursor = 0;
            foreach ($mainSettlementItems as $mainIdx => $mainLine) {
                $serviceBalanceDue = max(0, (float) ($mainLine['balance_due'] ?? 0));
                $serviceGross = max(0, (float) ($mainLine['extra_price'] ?? $mainLine['gross_amount'] ?? 0));
                $isPackageCoveredLine = $serviceBalanceDue <= 0.0001 && $serviceGross > 0.0001;
                if ($serviceBalanceDue <= 0.0001 && ! $isPackageCoveredLine) {
                    continue;
                }
                $serviceDiscountMeta = $isPackageCoveredLine
                    ? ['discount_type' => null, 'discount_value' => 0.0, 'discount_remark' => null]
                    : ($lineDiscountMeta[$discountCursor] ?? ['discount_type' => null, 'discount_value' => 0.0, 'discount_remark' => null]);
                $serviceDiscount = $isPackageCoveredLine ? 0.0 : (float) ($lineDiscounts[$discountCursor++] ?? 0);
                $serviceLineNet = $isPackageCoveredLine ? 0.0 : max(0, round($serviceBalanceDue - $serviceDiscount, 2));
                $serviceName = (string) ($mainLine['name'] ?? ($booking->service?->name ?: 'Service'));
                $serviceLabel = 'Final Settlement - ' . $serviceName;
                $serviceOrderItem = OrderItem::query()->create([
                    'order_id' => (int) $order->id,
                    'line_type' => 'booking_settlement',
                    'product_name_snapshot' => $serviceLabel,
                    'display_name_snapshot' => $serviceLabel,
                    'quantity' => 1,
                    'price_snapshot' => $isPackageCoveredLine ? $serviceGross : $serviceBalanceDue,
                    'unit_price_snapshot' => $isPackageCoveredLine ? $serviceGross : $serviceBalanceDue,
                    'line_total' => $isPackageCoveredLine ? $serviceGross : $serviceBalanceDue,
                    'line_total_snapshot' => $serviceGross,
                    'effective_unit_price' => $serviceLineNet,
                    'effective_line_total' => $serviceLineNet,
                    'discount_type' => $serviceDiscount > 0 ? ($serviceDiscountMeta['discount_type'] ?? null) : null,
                    'discount_value' => $serviceDiscount > 0 ? (float) ($serviceDiscountMeta['discount_value'] ?? 0) : 0,
                    'discount_amount' => $serviceDiscount,
                    'line_total_after_discount' => $serviceLineNet,
                    'discount_remark' => $serviceDiscount > 0 ? ($serviceDiscountMeta['discount_remark'] ?? null) : null,
                    'locked' => true,
                    'booking_id' => (int) $booking->id,
                    'booking_service_id' => (int) ($mainLine['linked_booking_service_id'] ?? $booking->service_id),
                ]);

                $serviceLineKey = (string) ($mainLine['line_key'] ?? $this->appointmentSettlementLineKey('service', (array) $mainLine, (int) $mainIdx));
                $serviceSplits = $resolveLineSplits($serviceLineKey, $mainLine['staff_splits'] ?? [], $bookingSplits);

                if ($isPackageCoveredLine) {
                    $redemptionValue = $takePackageRedemptionValue((int) ($mainLine['linked_booking_service_id'] ?? $booking->service_id), 1);
                    if ($redemptionValue > 0.0001) {
                        $persistLineSplits($serviceOrderItem, $serviceSplits, 'settlement_package_redemption', $serviceLineKey, $redemptionValue, [
                            'booking_id' => (int) $booking->id,
                            'line_key' => $serviceLineKey,
                            'line_type' => 'settlement_package_redemption',
                            'service_id' => (int) ($mainLine['linked_booking_service_id'] ?? $booking->service_id),
                            'redemption_value' => round($redemptionValue, 2),
                            'service' => $mainLine,
                            'staff_split_source' => $findLineSplitPayload($serviceLineKey) ? 'explicit' : (! empty($mainLine['staff_splits'] ?? []) ? 'line' : 'inherited'),
                        ]);
                    }
                    continue;
                }

                $serviceLineKey = (string) ($mainLine['line_key'] ?? $this->appointmentSettlementLineKey('service', (array) $mainLine, (int) $mainIdx));
                $serviceSplits = $resolveLineSplits($serviceLineKey, $mainLine['staff_splits'] ?? [], $bookingSplits);
                $persistLineSplits($serviceOrderItem, $serviceSplits, 'settlement_service', $serviceLineKey, $serviceLineNet, [
                    'booking_id' => (int) $booking->id,
                    'line_key' => $serviceLineKey,
                    'line_type' => 'settlement_service',
                    'service_id' => (int) ($mainLine['linked_booking_service_id'] ?? $booking->service_id),
                    'service_ref' => ($mainLine['is_original'] ?? false) ? 'original' : (string) ($mainLine['name'] ?? $serviceLineKey),
                    'service' => $mainLine,
                    'staff_split_source' => $findLineSplitPayload($serviceLineKey) ? 'explicit' : (! empty($mainLine['staff_splits'] ?? []) ? 'line' : 'inherited'),
                ]);
            }

            foreach ($addonSettlementItems as $addonIdx => $addon) {
                $addonAmount = max(0, (float) ($addon['balance_due'] ?? 0));
                $addonGross = max(0, (float) ($addon['gross_amount'] ?? $addon['line_gross_amount'] ?? $addon['extra_price'] ?? 0));
                $isPackageCoveredLine = $addonAmount <= 0.0001 && $addonGross > 0.0001;
                if ($addonAmount <= 0.0001 && ! $isPackageCoveredLine) {
                    continue;
                }
                $addonDiscountMeta = $isPackageCoveredLine
                    ? ['discount_type' => null, 'discount_value' => 0.0, 'discount_remark' => null]
                    : ($lineDiscountMeta[$discountCursor] ?? ['discount_type' => null, 'discount_value' => 0.0, 'discount_remark' => null]);
                $addonDiscount = $isPackageCoveredLine ? 0.0 : (float) ($lineDiscounts[$discountCursor++] ?? 0);
                $addonLineNet = $isPackageCoveredLine ? 0.0 : max(0, round($addonAmount - $addonDiscount, 2));
                $addonQty = max(1, (int) ($addon['quantity'] ?? 1));
                $addonUnitGross = $addonQty > 0 ? round(($isPackageCoveredLine ? $addonGross : $addonAmount) / $addonQty, 2) : ($isPackageCoveredLine ? $addonGross : $addonAmount);
                $addonUnitNet = $addonQty > 0 ? round($addonLineNet / $addonQty, 2) : $addonLineNet;
                $addonOrderItem = OrderItem::query()->create([
                    'order_id' => (int) $order->id,
                    'line_type' => 'booking_addon',
                    'product_name_snapshot' => (string) ($addon['name'] ?? 'Add-on'),
                    'display_name_snapshot' => (string) ($addon['name'] ?? 'Add-on'),
                    'variant_name_snapshot' => 'Booking Add-on Settlement',
                    'quantity' => $addonQty,
                    'price_snapshot' => $isPackageCoveredLine ? $addonGross : $addonAmount,
                    'unit_price_snapshot' => $addonUnitGross,
                    'line_total' => $isPackageCoveredLine ? $addonGross : $addonAmount,
                    'line_total_snapshot' => $addonGross,
                    'effective_unit_price' => $addonUnitNet,
                    'effective_line_total' => $addonLineNet,
                    'discount_type' => $addonDiscount > 0 ? ($addonDiscountMeta['discount_type'] ?? null) : null,
                    'discount_value' => $addonDiscount > 0 ? (float) ($addonDiscountMeta['discount_value'] ?? 0) : 0,
                    'discount_amount' => $addonDiscount,
                    'line_total_after_discount' => $addonLineNet,
                    'discount_remark' => $addonDiscount > 0 ? ($addonDiscountMeta['discount_remark'] ?? null) : null,
                    'locked' => true,
                    'booking_id' => (int) $booking->id,
                    'booking_service_id' => (int) ($addon['linked_booking_service_id'] ?? 0) ?: null,
                ]);

                $addonLineKey = (string) ($addon['line_key'] ?? $this->appointmentSettlementLineKey('addon', (array) $addon, (int) $addonIdx));
                $addonSplits = $resolveLineSplits($addonLineKey, $addon['staff_splits'] ?? [], $bookingSplits);

                if ($isPackageCoveredLine) {
                    $redemptionValue = $takePackageRedemptionValue((int) ($addon['linked_booking_service_id'] ?? 0), $addonQty);
                    if ($redemptionValue > 0.0001) {
                        $persistLineSplits($addonOrderItem, $addonSplits, 'settlement_package_redemption', $addonLineKey, $redemptionValue, [
                            'booking_id' => (int) $booking->id,
                            'line_key' => $addonLineKey,
                            'line_type' => 'settlement_package_redemption',
                            'service_id' => (int) ($addon['linked_booking_service_id'] ?? 0),
                            'redemption_value' => round($redemptionValue, 2),
                            'addon' => $addon,
                            'staff_split_source' => $findLineSplitPayload($addonLineKey) ? 'explicit' : (! empty($addon['staff_splits'] ?? []) ? 'line' : 'inherited'),
                        ]);
                    }
                    continue;
                }

                $persistLineSplits($addonOrderItem, $addonSplits, 'settlement_addon', $addonLineKey, $addonLineNet, [
                    'booking_id' => (int) $booking->id,
                    'line_key' => $addonLineKey,
                    'line_type' => 'settlement_addon',
                    'staff_split_source' => $findLineSplitPayload($addonLineKey) ? 'explicit' : (! empty($addon['staff_splits'] ?? []) ? 'line' : 'inherited'),
                    'addon' => $addon,
                ]);
            }

            $this->replaceOrderPayments($order, $paymentRows, 'pos_appointment_settlement');
            $this->settleCustomerBalancePayment($order, $booking->customer_id ? (int) $booking->customer_id : null, $paymentRows, (int) $request->user()->id);
            if ($request->hasFile('qr_payment_proof')) {
                OrderUpload::query()->create([
                    'order_id' => (int) $order->id,
                    'type' => 'payment_slip',
                    'file_path' => $request->file('qr_payment_proof')->store('payment-slips', 'public'),
                    'note' => 'POS appointment QRPay proof',
                    'status' => 'approved',
                ]);
            }

            $receipt = $this->buildReceiptUrl($order, $request);
            return [$order, $receipt];
        });

        // Match POS cart settlement checkout: keep booking payment_status aligned with resolved balances.
        $booking = $booking->fresh(['service', 'customer']);
        $freshSummary = $this->resolveAppointmentFinancialSummary($booking);

        $booking->payment_status = $this->calculateAppointmentPaymentStatus($freshSummary);
        $booking->save();

        $this->staffCommissionService->syncBookingCommissionState($booking->fresh(['service']));

        $this->appointmentActivityLogService->log($booking, 'appointment.checked_out', $request->user(), [
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
        ]);

        return $this->respond([
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'receipt_public_url' => $receiptUrl,
            'paid_amount' => (float) $amount,
            'balance_due' => (float) $freshSummary['balance_due'],
            'amount_due_now' => (float) $freshSummary['amount_due_now'],
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Appointment payment collected.'));
    }

    public function finalizeAppointmentZeroSettlement(Request $request, int $id, OrderPaymentService $orderPaymentService)
    {
        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,qrpay,billplz_credit_card,store_credit,manual_transfer'],
            'refund' => ['nullable', 'array'],
            'refund.amount' => ['required_with:refund', 'numeric', 'gt:0'],
            'refund.method' => ['required_with:refund', 'string', 'in:cash,qrpay,manual_transfer,credit_card,customer_credit,store_credit'],
            'refund.channel' => ['nullable', 'string', 'in:online,offline'],
            'refund.reason' => ['nullable', 'string', 'max:255'],
            'refund.remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        $this->requireAppointmentBranchCashShift($booking);
        if (! $this->bookingEligibleForPosSettlement($booking)) {
            return $this->respondError(__('This appointment needs a linked member or guest, and a service, before settlement.'), 422);
        }

        if (str_starts_with(strtoupper(trim((string) ($booking->guest_name ?? ''))), 'UNKNOWN')) {
            $booking->customer_id = null;
            $booking->guest_name = 'UNKNOWN';
            $booking->guest_phone = null;
            $booking->guest_email = null;
            $booking->save();
            $booking->refresh();
        }

        if ((string) $booking->status !== 'COMPLETED') {
            return $this->respondError(__('Only completed appointments can be finalised this way.'), 422);
        }

        if (($booking->service?->price_mode ?? 'fixed') === 'range' && $booking->settled_service_amount === null) {
            return $this->respondError(__('Please set the service amount before finalising. This service uses range pricing.'), 422);
        }

        if ($this->appointmentVisitCheckoutFinalized((int) $booking->id)) {
            return $this->respondError(__('This appointment is already finalised.'), 422);
        }

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $hasUnfinalizedRangePrice = collect($summary['main_services'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false))
            || collect($summary['add_ons'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false));
        if ($hasUnfinalizedRangePrice) {
            return $this->respondError(__('Range pricing — please set final price before checkout.'), 422);
        }

        if (max(0.0, (float) ($summary['balance_due'] ?? 0)) > 0.0001) {
            return $this->respondError(__('A balance is still due; use standard collection.'), 422);
        }

        $overpaidAmount = round((float) ($summary['overpaid_amount'] ?? 0), 2);
        if ($overpaidAmount > 0.0001 && ! (bool) ($summary['refund_handled'] ?? false)) {
            return $this->respondError(__('This booking has overpaid deposit. Please handle refund/credit in Edit Settlement before checkout.'), 422);
        }

        try {
            [$order, $receiptUrl] = DB::transaction(function () use ($request, $booking, $validated, $orderPaymentService) {
                $order = Order::query()->create([
                    'order_number' => 'POS-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                    'store_location_id' => (int) $booking->store_location_id,
                    'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                    'created_by_user_id' => $request->user()->id,
                    'status' => 'completed',
                    'payment_status' => 'paid',
                    'payment_method' => $validated['payment_method'],
                    'payment_provider' => 'manual',
                    'subtotal' => 0,
                    'discount_total' => 0,
                    'shipping_fee' => 0,
                    'grand_total' => 0,
                    'pickup_or_shipping' => 'in_store',
                    'pickup_store_id' => null,
                    'placed_at' => now(),
                    'paid_at' => now(),
                    'completed_at' => now(),
                    'notes' => 'POS appointment zero settlement by staff #' . $request->user()->id . ' | booking_id=' . $booking->id,
                ]);

                $this->recordPackageCoveredAppointmentOnOrder($order, $booking);

                $orderPaymentService->handlePaid($order->fresh(['items']));

                return [$order, $this->buildReceiptUrl($order->fresh(['items']), $request)];
            });
        } catch (\Throwable $e) {
            return $this->respondError($e->getMessage() ?: __('Unable to finalise appointment.'), 422);
        }

        $booking = $booking->fresh(['service', 'customer']);
        $freshSummary = $this->resolveAppointmentFinancialSummary($booking);
        $this->appointmentActivityLogService->log($booking, 'appointment.checked_out', $request->user(), [
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
        ]);

        return $this->respond([
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'receipt_public_url' => $receiptUrl,
            'paid_amount' => 0.0,
            'balance_due' => (float) ($freshSummary['balance_due'] ?? 0),
            'amount_due_now' => (float) ($freshSummary['amount_due_now'] ?? 0),
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Appointment finalised.'));
    }

    public function editAppointmentSettlement(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service.questions.options.linkedBookingService', 'customer', 'staff'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if (! $booking->service_id) {
            return $this->respondError(__('Appointment must have a service.'), 422);
        }

        $requestedServiceId = $request->filled('booking_service_id')
            ? (int) $request->input('booking_service_id')
            : (int) ($booking->service_id ?? 0);
        $effectiveService = $booking->service;
        if ($requestedServiceId > 0 && $requestedServiceId !== (int) ($booking->service_id ?? 0)) {
            $effectiveService = BookingService::query()
                ->with(['questions.options.linkedBookingService'])
                ->where('is_active', true)
                ->find($requestedServiceId);
            if (! $effectiveService) {
                return $this->respondError(__('Selected service is not active.'), 422);
            }
        }

        $isRangePriced = ($effectiveService?->price_mode ?? 'fixed') === 'range';
        $isEditingSettlement = $request->hasAny([
            'addon_option_ids',
            'addon_quantities',
            'main_service_ids',
            'main_service_items',
            'staff_splits',
            'original_service_price',
            'booking_service_id',
        ]);
        $validated = $request->validate(array_merge([
            'booking_service_id' => ['nullable', 'integer', 'exists:booking_services,id'],
            'settled_service_amount' => ['nullable', 'numeric', 'min:0'],
            'main_service_ids' => ['nullable', 'array'],
            'main_service_ids.*' => ['integer'],
            'main_service_items' => ['nullable', 'array'],
            'main_service_items.*.booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'main_service_items.*.addon_option_ids' => ['nullable', 'array'],
            'main_service_items.*.addon_option_ids.*' => ['integer'],
            'main_service_items.*.addon_quantities' => ['nullable', 'array'],
            'main_service_items.*.addon_quantities.*' => ['integer', 'min:1', 'max:99'],
            'main_service_items.*.addon_staff_splits' => ['nullable', 'array'],
            'main_service_items.*.addon_staff_splits.*' => ['array'],
            'main_service_items.*.addon_staff_splits.*.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.addon_staff_splits.*.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'main_service_items.*.price' => ['nullable', 'numeric', 'min:0'],
            'main_service_items.*.price_finalized' => ['nullable', 'boolean'],
            'main_service_items.*.addon_price_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_price_overrides.*' => ['numeric', 'min:0'],
            'main_service_items.*.addon_line_total_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_line_total_overrides.*' => ['numeric', 'min:0'],
            'main_service_items.*.staff_splits' => ['nullable', 'array', 'min:1'],
            'main_service_items.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'addon_option_ids' => ['nullable', 'array'],
            'addon_option_ids.*' => ['integer'],
            'addon_quantities' => ['nullable', 'array'],
            'addon_quantities.*' => ['integer', 'min:1', 'max:99'],
            'addon_staff_splits' => ['nullable', 'array'],
            'addon_staff_splits.*' => ['array'],
            'addon_staff_splits.*.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'addon_staff_splits.*.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'original_service_price' => ['nullable', 'numeric', 'min:0'],
            'addon_price_overrides' => ['nullable', 'array'],
            'addon_price_overrides.*' => ['numeric', 'min:0'],
            'addon_line_total_overrides' => ['nullable', 'array'],
            'addon_line_total_overrides.*' => ['numeric', 'min:0'],
            'staff_splits' => ['nullable', 'array', 'min:1'],
            'staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'adjusted_deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'deposit_adjustment_remark' => ['nullable', 'string', 'max:255'],
            'availability_override' => ['nullable', 'boolean'],
            'availability_override_type' => ['nullable', 'string', 'in:outside_staff_schedule'],
            'availability_override_reason' => ['nullable', 'string', 'max:500'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'guest_phone' => ['nullable', 'string', 'max:32'],
            'guest_email' => ['nullable', 'string', 'email', 'max:255'],
            'refund_action' => ['nullable', 'string', 'in:refund_now,customer_credit,handled_later'],
            'refund_amount' => ['nullable', 'numeric', 'min:0'],
            'refund_method' => ['nullable', 'string', 'in:cash,qrpay,manual_transfer,credit_card'],
            'refund_remark' => ['nullable', 'string', 'max:1000'],
            'settlement_note' => ['nullable', 'string', 'max:2000'],
        ], $this->posStaffSplitAmountValidationRules()));

        $isDepositOnlyAdjustment = $request->has('adjusted_deposit_amount')
            && ! $isEditingSettlement
            && ! $request->hasAny(['customer_id', 'guest_name', 'guest_phone', 'guest_email', 'settlement_note']);

        if ($isDepositOnlyAdjustment) {
            try {
                $this->adjustAppointmentDepositContribution(
                    $booking->fresh(['service', 'customer']),
                    round(max(0, (float) $validated['adjusted_deposit_amount']), 2),
                    isset($validated['deposit_adjustment_remark']) ? trim((string) $validated['deposit_adjustment_remark']) : null,
                    (int) $request->user()->id,
                );
            } catch (ValidationException $e) {
                return $this->respondError((string) (collect($e->errors())->flatten()->first() ?: __('Invalid deposit adjustment.')), 422);
            }

            $booking = Booking::query()
                ->with(['service:id,name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type,duration_min', 'customer:id,name,phone,email', 'staff:id,name'])
                ->findOrFail((int) $booking->id);
            $this->staffCommissionService->resyncBookingCommission($booking);
            $summary = $this->resolveAppointmentFinancialSummary($booking);

            return $this->respond([
                'appointment' => $this->resolveAppointmentSnapshot($booking),
                'service_total' => (float) $summary['service_total'],
                'settled_service_amount' => $summary['settled_service_amount'],
                'requires_settled_amount' => (bool) $summary['requires_settled_amount'],
                'main_services' => $summary['main_services'] ?? [],
                'balance_due' => (float) $summary['balance_due'],
                'amount_due_now' => (float) $summary['amount_due_now'],
                'add_ons' => $summary['add_ons'],
                'policy_warnings' => [],
            ], __('Deposit updated.'));
        }

        if ($request->hasAny(['customer_id', 'guest_name', 'guest_phone', 'guest_email'])) {
            $hasPackageUsage = CustomerServicePackageUsage::query()
                ->where('booking_id', (int) $booking->id)
                ->whereIn('status', ['reserved', 'consumed'])
                ->exists();

            if (! empty($validated['customer_id'])) {
                $nextCustomerId = (int) $validated['customer_id'];
                Customer::query()->findOrFail($nextCustomerId);
                if ($hasPackageUsage && $nextCustomerId !== (int) ($booking->customer_id ?? 0)) {
                    return $this->respondError(__('Cannot change member while a package is reserved or consumed on this appointment.'), 422);
                }
                $booking->customer_id = $nextCustomerId;
                $booking->guest_name = null;
                $booking->guest_phone = null;
                $booking->guest_email = null;
            } else {
                if ($hasPackageUsage) {
                    return $this->respondError(__('Cannot switch to guest while a package is reserved or consumed on this appointment.'), 422);
                }

                $guestName = trim((string) ($validated['guest_name'] ?? ''));
                $guestPhone = trim((string) ($validated['guest_phone'] ?? ''));
                $guestEmail = trim((string) ($validated['guest_email'] ?? ''));

                if ($guestName === '' && $guestPhone === '' && $guestEmail === '') {
                    $guestName = 'UNKNOWN';
                }

                if ($guestPhone !== '' && ! preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                    return $this->respondError(__('Please enter a valid guest phone number (8-15 digits, optional + prefix).'), 422);
                }

                $booking->customer_id = null;
                $booking->guest_name = $guestName !== '' ? $guestName : 'UNKNOWN';
                $booking->guest_phone = $guestPhone !== '' ? $guestPhone : null;
                $booking->guest_email = $guestEmail !== '' ? Str::lower($guestEmail) : null;
            }
        }

        if ($request->has('settlement_note')) {
            $note = trim((string) ($validated['settlement_note'] ?? ''));
            $booking->settlement_notes = $note !== '' ? $note : null;
        }

        if ($effectiveService && (int) ($booking->service_id ?? 0) !== (int) $effectiveService->id) {
            $this->customerServicePackageService->releaseActiveClaimsForBookingService(
                (int) $booking->id,
                (int) ($booking->service_id ?? 0),
            );
            $booking->service_id = (int) $effectiveService->id;
            $booking->setRelation('service', $effectiveService);
        }

        if ($isRangePriced && isset($validated['settled_service_amount'])) {
            $booking->settled_service_amount = round((float) $validated['settled_service_amount'], 2);
        } elseif (! $isRangePriced) {
            $booking->settled_service_amount = null;
        }

        $existingSettlementItems = collect($booking->addon_items_json ?? []);

        if ($request->has('main_service_ids') || $request->has('main_service_items')) {
            $itemsPayload = collect($validated['main_service_items'] ?? [])
                ->map(function (array $item): array {
                    return [
                        'booking_service_id' => (int) ($item['booking_service_id'] ?? 0),
                        'addon_option_ids' => collect($item['addon_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->values()->all(),
                        'price' => array_key_exists('price', $item) ? round(max(0, (float) $item['price']), 2) : null,
                        'price_finalized' => (bool) ($item['price_finalized'] ?? false),
                        'addon_price_overrides' => collect($item['addon_price_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
                        'addon_line_total_overrides' => collect($item['addon_line_total_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
                        'addon_staff_splits' => collect($item['addon_staff_splits'] ?? [])->mapWithKeys(fn ($splits, $id) => [(int) $id => collect($splits)->values()->all()])->all(),
                        'staff_splits' => collect($item['staff_splits'] ?? [])->map(fn ($split) => [
                            'staff_id' => (int) ($split['staff_id'] ?? 0),
                            'share_percent' => (int) ($split['share_percent'] ?? 0),
                            'share_amount' => array_key_exists('share_amount', $split) && $split['share_amount'] !== null
                                ? round((float) $split['share_amount'], 2)
                                : null,
                            'split_mode' => isset($split['split_mode']) ? (string) $split['split_mode'] : null,
                        ])->values()->all(),
                    ];
                })
                ->filter(fn (array $item) => (int) ($item['booking_service_id'] ?? 0) > 0)
                ->values();

            $serviceIds = ($itemsPayload->isNotEmpty()
                ? $itemsPayload->pluck('booking_service_id')
                : collect($validated['main_service_ids'] ?? []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->reject(fn (int $id) => $id === (int) ($booking->service_id ?? 0))
                ->unique()
                ->values();

            $servicesById = $serviceIds->isEmpty()
                ? collect()
                : BookingService::query()
                    ->whereIn('id', $serviceIds->all())
                    ->where('is_active', true)
                    ->get(['id', 'name', 'service_price', 'price', 'price_mode', 'price_range_min', 'price_range_max', 'duration_min'])
                    ->keyBy('id');

            $existingMainByServiceId = $existingSettlementItems
                ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
                ->filter(fn ($item) => ! (bool) ($item['is_original'] ?? false))
                ->filter(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0) !== (int) ($booking->service_id ?? 0))
                ->keyBy(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0));

            $mainServiceRows = $serviceIds
                ->map(function (int $serviceId) use ($servicesById, $existingMainByServiceId, $itemsPayload) {
                    $service = $servicesById->get($serviceId);
                    if (! $service) {
                        return null;
                    }
                    $existing = (array) ($existingMainByServiceId->get($serviceId) ?? []);
                    $itemPayload = (array) ($itemsPayload->first(fn (array $item) => (int) ($item['booking_service_id'] ?? 0) === $serviceId) ?? []);
                    $priceFinalized = (bool) ($itemPayload['price_finalized'] ?? false);
                    $serviceIsRangePriced = (string) ($service->price_mode ?? 'fixed') === 'range';
                    $price = $priceFinalized || ! $serviceIsRangePriced
                        ? (array_key_exists('price', $itemPayload) && $itemPayload['price'] !== null
                            ? round(max(0, (float) $itemPayload['price']), 2)
                            : round(max(0, (float) ($service->service_price ?? $service->price ?? 0)), 2))
                        : 0.0;
                    $addonPriceOverrides = (array) ($itemPayload['addon_price_overrides'] ?? []);
                    $addonLineTotalOverrides = (array) ($itemPayload['addon_line_total_overrides'] ?? []);
                    $addonStaffSplits = (array) ($itemPayload['addon_staff_splits'] ?? []);
                    $availableOptions = BookingService::query()
                        ->with(['questions.options.linkedBookingService'])
                        ->find($serviceId)?->questions
                        ?->flatMap(fn ($q) => $q->options)
                        ?->filter(fn ($opt) => $opt->is_active)
                        ?->keyBy('id') ?? collect();
                    $addonItems = $this->addonQuantityService->buildSnapshotRowsFromSelection(
                        collect($itemPayload['addon_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->values()->all(),
                        (array) ($itemPayload['addon_quantities'] ?? []),
                        $availableOptions,
                        $addonStaffSplits,
                        $addonPriceOverrides,
                        $addonLineTotalOverrides,
                    );
                    $itemSplits = collect($itemPayload['staff_splits'] ?? [])->values();
                    $bookingProductOptionSnapshots = collect($item->selected_booking_product_options ?? [])
                        ->flatMap(fn ($question) => collect($question['options'] ?? []))
                        ->filter(fn ($option) => is_array($option))
                        ->values();

                    if ($itemSplits->isNotEmpty()) {
                        $splitSum = (int) $itemSplits->sum(fn (array $split) => (int) ($split['share_percent'] ?? 0));
                        $uniqueCount = $itemSplits->pluck('staff_id')->filter()->unique()->count();
                        if ($splitSum !== 100 || $uniqueCount !== $itemSplits->count()) {
                            throw ValidationException::withMessages([
                                'main_service_items' => __('Invalid staff split for added main service.'),
                            ]);
                        }
                    }

                    return [
                        'item_kind' => 'main_service',
                        'id' => isset($existing['id']) ? (int) $existing['id'] : null,
                        'name' => (string) ($service->name ?? $existing['name'] ?? 'Service'),
                        'extra_duration_min' => max(0, (int) ($service->duration_min ?? ($existing['extra_duration_min'] ?? 0))),
                        'extra_price' => $price,
                        'linked_booking_service_id' => (int) $serviceId,
                        'is_original' => false,
                        'price_finalized' => $priceFinalized || ! $serviceIsRangePriced,
                        'addon_items' => $addonItems,
                        'addon_total_price' => $this->addonQuantityService->sumSnapshotPrice($addonItems),
                        'addon_total_duration_min' => $this->addonQuantityService->sumSnapshotDuration($addonItems),
                        'staff_splits' => $itemSplits->map(fn ($split) => [
                            'staff_id' => (int) ($split['staff_id'] ?? 0),
                            'share_percent' => (int) ($split['share_percent'] ?? 0),
                            'share_amount' => array_key_exists('share_amount', $split) && $split['share_amount'] !== null
                                ? round((float) $split['share_amount'], 2)
                                : null,
                            'split_mode' => isset($split['split_mode']) ? (string) $split['split_mode'] : null,
                        ])->values()->all(),
                    ];
                })
                ->filter()
                ->values();

            $existingSettlementItems = $existingSettlementItems
                ->reject(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
                ->values()
                ->concat($mainServiceRows)
                ->values();
        }

        if ($request->has('addon_option_ids') || $request->has('addon_quantities')) {
            $optionIds = collect($validated['addon_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->values()->all();
            $availableOptions = $booking->service->questions
                ->flatMap(fn ($q) => $q->options)
                ->filter(fn ($opt) => $opt->is_active)
                ->keyBy('id');

            $addonPriceOverrides = collect($validated['addon_price_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all();
            $addonLineTotalOverrides = collect($validated['addon_line_total_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all();

            $newAddonItems = $this->addonQuantityService->buildSnapshotRowsFromSelection(
                $optionIds,
                (array) ($validated['addon_quantities'] ?? []),
                $availableOptions,
                (array) ($validated['addon_staff_splits'] ?? []),
                $addonPriceOverrides,
                $addonLineTotalOverrides,
            );

            $existingMainRows = $existingSettlementItems
                ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
                ->filter(fn ($item) => ! (bool) ($item['is_original'] ?? false))
                ->filter(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0) !== (int) ($booking->service_id ?? 0))
                ->values()
                ->all();
            $booking->addon_items_json = array_values([...$existingMainRows, ...$newAddonItems]);
        } else {
            $booking->addon_items_json = $existingSettlementItems->values()->all();
        }

        if (array_key_exists('original_service_price', $validated) && $validated['original_service_price'] !== null) {
            $originalServicePrice = round(max(0, (float) $validated['original_service_price']), 2);
            $existingOriginalRow = collect($booking->addon_items_json ?? [])
                ->first(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service' && (bool) ($item['is_original'] ?? false));
            $booking->addon_items_json = collect($booking->addon_items_json ?? [])
                ->reject(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service' && (bool) ($item['is_original'] ?? false))
                ->prepend([
                    'item_kind' => 'main_service',
                    'id' => is_array($existingOriginalRow) && isset($existingOriginalRow['id']) ? (int) $existingOriginalRow['id'] : null,
                    'name' => (string) ($effectiveService?->name ?? $booking->service?->name ?? 'Service'),
                    'cn_name' => $effectiveService?->cn_name ?? $booking->service?->cn_name,
                    'extra_duration_min' => max(0, (int) ($effectiveService?->duration_min ?? $booking->service?->duration_min ?? 0)),
                    'extra_price' => $originalServicePrice,
                    'linked_booking_service_id' => (int) ($booking->service_id ?? 0),
                    'price_finalized' => true,
                    'is_original' => true,
                    'addon_items' => [],
                ])
                ->values()
                ->all();
        }

        $addonRowsForBooking = collect($booking->addon_items_json ?? [])
            ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? 'addon')) !== 'main_service')
            ->values();
        $booking->addon_price = round((float) $addonRowsForBooking->sum(fn ($item) => $this->addonQuantityService->lineGrossAmount((array) $item)), 2);
        $booking->addon_duration_min = (int) $addonRowsForBooking->sum(fn ($item) => $this->addonQuantityService->lineDurationMinutes((array) $item));

        $recalculatedDurationMin = $this->recalculateAppointmentDurationMin($booking);
        if ($recalculatedDurationMin <= 0) {
            return $this->respondError(__('Appointment duration is invalid.'), 422);
        }

        $newEndAt = $booking->start_at
            ? Carbon::parse($booking->start_at)->addMinutes($recalculatedDurationMin)
            : null;
        if (! $newEndAt) {
            return $this->respondError(__('Appointment start time is required.'), 422);
        }

        $booking->end_at = $newEndAt;

        $this->customerServicePackageService->releaseOrphanedPackageClaimsForBooking(
            (int) $booking->id,
            $this->resolveAppointmentPackageServiceIds($booking)->all(),
        );

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $originalMainService = collect($summary['main_services'] ?? [])
            ->first(fn (array $service, int $idx) => ($service['is_original'] ?? false) || $idx === 0);
        $bookingLineTotal = round(max(0, (float) ($originalMainService['extra_price'] ?? 0)), 2);
        if ($bookingLineTotal <= 0) {
            $bookingLineTotal = round(max(0, (float) ($summary['service_total'] ?? 0)), 2);
        }
        if ($bookingLineTotal <= 0 && $booking->service) {
            $bookingLineTotal = round(max(0, (float) ($booking->service->service_price ?? $booking->service->price ?? 0)), 2);
        }

        $normalizedSplits = $this->normalizeBookingStaffSplits(
            collect($validated['staff_splits'] ?? []),
            (int) ($booking->staff_id ?? 0),
            $bookingLineTotal,
        );
        if ($normalizedSplits['error']) {
            return $this->respondError((string) $normalizedSplits['error'], 422);
        }

        $settlementConflictDiagnostics = null;
        $settlementPolicyWarnings = [];
        try {
            DB::transaction(function () use ($booking, $normalizedSplits, $recalculatedDurationMin, $request, &$settlementConflictDiagnostics, &$settlementPolicyWarnings) {
                $lockedBooking = Booking::query()
                    ->whereKey((int) $booking->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $startAt = Carbon::parse($lockedBooking->start_at ?? $booking->start_at);
                $transactionNewEndAt = $startAt->copy()->addMinutes($recalculatedDurationMin);
                $primaryStaffIdFromSplits = (int) data_get($normalizedSplits, 'splits.0.staff_id', 0);
                $staffId = $primaryStaffIdFromSplits > 0
                    ? $primaryStaffIdFromSplits
                    : (int) ($lockedBooking->staff_id ?? $booking->staff_id ?? 0);
                if ($staffId <= 0) {
                    throw ValidationException::withMessages([
                        'assigned_staff_id' => __('Assigned staff is required.'),
                    ]);
                }
                $lockedStaff = Staff::query()->find($staffId);
                if (! $lockedStaff || ! (bool) ($lockedStaff->is_active ?? true)) {
                    throw ValidationException::withMessages([
                        'assigned_staff_id' => __('Selected staff is inactive.'),
                    ]);
                }

                $bufferMin = (int) ($lockedBooking->buffer_min ?? $booking->buffer_min ?? 0);
                $isCompletedBooking = strtoupper((string) ($lockedBooking->status ?? '')) === 'COMPLETED';

                if (! $isCompletedBooking) {
                    if ($this->posAvailabilityVerifyHolidayOnly()) {
                        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                            $staffId,
                            $startAt,
                            $transactionNewEndAt,
                            $bufferMin,
                            (int) $lockedBooking->id,
                            $lockedBooking,
                            BookingAvailabilityService::SCOPE_CRM,
                            [],
                            [],
                            $lockedBooking->store_location_id ? (int) $lockedBooking->store_location_id : null,
                        );

                        if ($this->posAvailabilityConflictIsLeaveOnly($conflictDiagnostics)) {
                            $settlementReasonCode = $this->posAvailabilityReasonCode($conflictDiagnostics);
                            $settlementConflictDiagnostics = [
                                ...$conflictDiagnostics,
                                'reason_code' => $settlementReasonCode,
                                'staff_schedule' => ['is_available' => true, 'failure_reason' => null],
                                'current_booking_id' => (int) $lockedBooking->id,
                                'current_appointment_id' => (int) $lockedBooking->id,
                            ];
                            Log::warning('POS edit settlement appointment leave conflict', $settlementConflictDiagnostics);

                            throw ValidationException::withMessages([
                                'appointment_end_at' => $this->formatSettlementConflictMessage($settlementConflictDiagnostics),
                            ]);
                        }

                        $scheduleOverride = $this->resolvePosScheduleOverride($staffId, $startAt, $transactionNewEndAt, ['failure_reason' => null], $request->user()?->id);
                    } else {
                        $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics(
                            $staffId,
                            $startAt,
                            $transactionNewEndAt,
                            $lockedBooking->store_location_id ? (int) $lockedBooking->store_location_id : null,
                        );
                        $scheduleFailureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
                        $outsideScheduleOverrideRequested = (bool) $request->boolean('availability_override')
                            && (string) $request->input('availability_override_type') === 'outside_staff_schedule'
                            && $scheduleFailureReason === 'outside_staff_schedule';
                        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                            $staffId,
                            $startAt,
                            $transactionNewEndAt,
                            $bufferMin,
                            (int) $lockedBooking->id,
                            $lockedBooking,
                            BookingAvailabilityService::SCOPE_CRM,
                            [],
                            [],
                            $lockedBooking->store_location_id ? (int) $lockedBooking->store_location_id : null,
                        );

                        if (((! (bool) ($scheduleDiagnostics['is_available'] ?? false)) && ! $outsideScheduleOverrideRequested) || (bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                            $settlementReasonCode = (bool) ($conflictDiagnostics['has_conflict'] ?? false)
                                ? $this->posAvailabilityReasonCode($conflictDiagnostics)
                                : ($scheduleFailureReason ?: 'staff_unavailable');
                            $settlementConflictDiagnostics = [
                                ...$conflictDiagnostics,
                                'reason_code' => $settlementReasonCode,
                                'staff_schedule' => $scheduleDiagnostics,
                                'current_booking_id' => (int) $lockedBooking->id,
                                'current_appointment_id' => (int) $lockedBooking->id,
                            ];
                            Log::warning('POS edit settlement appointment duration conflict', $settlementConflictDiagnostics);

                            throw ValidationException::withMessages([
                                'appointment_end_at' => $this->formatSettlementConflictMessage($settlementConflictDiagnostics),
                            ]);
                        }

                        $scheduleOverride = $outsideScheduleOverrideRequested
                            ? $this->resolvePosScheduleOverride($staffId, $startAt, $transactionNewEndAt, $scheduleDiagnostics, $request->user()?->id)
                            : $this->resolvePosScheduleOverride($staffId, $startAt, $transactionNewEndAt, ['failure_reason' => null], $request->user()?->id);

                        if ((bool) ($scheduleOverride['schedule_override_used'] ?? false)) {
                            $settlementPolicyWarnings[] = 'Updated appointment time is outside staff schedule. POS can continue if this is a walk-in / overtime appointment.';
                        }
                    }
                } else {
                    $scheduleOverride = $this->resolvePosScheduleOverride($staffId, $startAt, $transactionNewEndAt, ['failure_reason' => null], $request->user()?->id);
                }

                $booking->start_at = $lockedBooking->start_at;
                $booking->end_at = $transactionNewEndAt;
                $booking->fill($scheduleOverride);
                $booking->save();
                if (! $isCompletedBooking) {
                    $this->recordScheduleOverrideAudit($booking->fresh(), $scheduleOverride, $request);
                }
                $this->persistBookingStaffSplits($booking, collect($normalizedSplits['splits'] ?? []));
            });
        } catch (ValidationException $e) {
            return $this->respondError(
                (string) (collect($e->errors())->flatten()->first() ?: __('This update extends the appointment time and conflicts with another booking or staff availability.')),
                409,
                [
                    'reason_code' => $settlementConflictDiagnostics['reason_code'] ?? null,
                    'validation_reason' => $settlementConflictDiagnostics['reason_code'] ?? null,
                    'conflict_debug' => $settlementConflictDiagnostics,
                ]
            );
        }

        if ($request->has('adjusted_deposit_amount')) {
            try {
                $this->adjustAppointmentDepositContribution(
                    $booking->fresh(['service', 'customer']),
                    round(max(0, (float) $validated['adjusted_deposit_amount']), 2),
                    isset($validated['deposit_adjustment_remark']) ? trim((string) $validated['deposit_adjustment_remark']) : null,
                    (int) $request->user()->id,
                );
            } catch (ValidationException $e) {
                return $this->respondError((string) (collect($e->errors())->flatten()->first() ?: __('Invalid deposit adjustment.')), 422);
            }
        }

        $this->staffCommissionService->resyncBookingCommission($booking->fresh(['service']));
        $this->clearCartSettlementAddonPriceOverridesForBooking((int) $booking->id);
        $booking = Booking::query()
            ->with(['service:id,name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type,duration_min', 'customer:id,name,phone,email', 'staff:id,name'])
            ->findOrFail((int) $booking->id);
        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $overpaidAmount = round(max(0.0, (float) ($summary['overpaid_amount'] ?? 0)), 2);
        $refundAction = (string) ($validated['refund_action'] ?? '');
        if ($overpaidAmount > 0.0001 && $refundAction !== '') {
            $refundAmount = $refundAction === 'handled_later'
                ? $overpaidAmount
                : round((float) ($validated['refund_amount'] ?? $overpaidAmount), 2);
            if ($refundAction !== 'handled_later' && ($refundAmount <= 0.0001 || $refundAmount > $overpaidAmount + 0.0001)) {
                return $this->respondError(__('Refund amount must be greater than 0 and cannot exceed the overpaid amount.'), 422);
            }
            if ($refundAction === 'refund_now' && empty($validated['refund_method'])) {
                return $this->respondError(__('Refund method is required.'), 422);
            }
            $remark = trim((string) ($validated['refund_remark'] ?? ''));
            if ($refundAction === 'handled_later' && $remark === '') {
                return $this->respondError(__('Remark is required when marking refund handled later.'), 422);
            }

            $method = match ($refundAction) {
                'customer_credit' => 'customer_credit',
                'handled_later' => 'handled_later',
                default => (string) $validated['refund_method'],
            };
            BookingRefund::query()->create([
                'booking_id' => (int) $booking->id,
                'order_id' => null,
                'refund_no' => 'REF-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                'amount' => $refundAmount,
                'method' => $method,
                'channel' => $method === 'customer_credit' ? 'online' : 'offline',
                'reason' => $refundAction === 'handled_later' ? 'Overpaid deposit marked handled later' : 'Package claim overpayment',
                'status' => $refundAction === 'handled_later' ? 'pending' : 'completed',
                'processed_by' => (int) $request->user()->id,
                'processed_at' => now(),
                'remark' => $remark !== '' ? $remark : null,
            ]);
            $summary = $this->resolveAppointmentFinancialSummary($booking->fresh(['service', 'customer']));
        }

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking),
            'service_total' => (float) $summary['service_total'],
            'settled_service_amount' => $summary['settled_service_amount'],
            'requires_settled_amount' => (bool) $summary['requires_settled_amount'],
            'main_services' => $summary['main_services'] ?? [],
            'balance_due' => (float) $summary['balance_due'],
            'amount_due_now' => (float) $summary['amount_due_now'],
            'add_ons' => $summary['add_ons'],
            'policy_warnings' => $settlementPolicyWarnings,
        ], __('Appointment settlement updated.'));
    }

    public function addAppointmentDeposit(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if (in_array(strtoupper((string) $booking->status), ['CANCELLED', 'VOID', 'VOIDED'], true)) {
            return $this->respondError(__('Cannot add deposit to a cancelled appointment.'), 422);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method' => ['nullable', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'gt:0'],
            'remark' => ['nullable', 'string', 'max:255'],
        ]);

        $amount = round((float) $validated['amount'], 2);
        $paymentRows = $this->resolveOrderPaymentRows($validated, $amount);
        $remark = isset($validated['remark']) ? trim((string) $validated['remark']) : null;
        $remark = $remark !== '' ? $remark : null;
        $userId = (int) $request->user()->id;
        $serviceName = (string) ($booking->service?->name ?? 'Service');

        DB::transaction(function () use ($booking, $amount, $paymentRows, $remark, $userId, $serviceName) {
            $order = Order::query()->create([
                'order_number' => $this->generateOrderNumber(),
                'store_location_id' => (int) $booking->store_location_id,
                'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                'created_by_user_id' => $userId,
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_method' => $this->orderPaymentMethodForRows($paymentRows),
                'payment_provider' => 'manual',
                'subtotal' => $amount,
                'discount_total' => 0,
                'shipping_fee' => 0,
                'grand_total' => $amount,
                'pickup_or_shipping' => 'in_store',
                'billing_name' => $booking->customer?->name ?? ($booking->guest_name ?: null),
                'placed_at' => now(),
                'paid_at' => now(),
                'completed_at' => now(),
                'notes' => 'POS add appointment deposit by user #' . $userId . ' | booking_id=' . $booking->id . ' | booking_deposit=' . number_format($amount, 2, '.', ''),
            ]);

            $depositOrderItem = OrderItem::query()->create([
                'order_id' => (int) $order->id,
                'line_type' => 'booking_deposit',
                'product_name_snapshot' => 'Booking Deposit - ' . $serviceName,
                'display_name_snapshot' => 'Booking Deposit - ' . $serviceName,
                'quantity' => 1,
                'price_snapshot' => $amount,
                'unit_price_snapshot' => $amount,
                'line_total' => $amount,
                'line_total_snapshot' => $amount,
                'effective_unit_price' => $amount,
                'effective_line_total' => $amount,
                'line_total_after_discount' => $amount,
                'locked' => true,
                'booking_id' => (int) $booking->id,
                'booking_service_id' => (int) ($booking->service_id ?? 0),
                'discount_remark' => $remark,
            ]);

            foreach ($paymentRows as $paymentRow) {
                BookingPayment::query()->create([
                    'booking_id' => (int) $booking->id,
                    'provider' => (string) $paymentRow['method'],
                    'ref' => (string) $order->order_number,
                    'amount' => round((float) $paymentRow['amount'], 2),
                    'status' => 'PAID',
                    'raw_response' => [
                        'source' => 'pos_add_appointment_deposit',
                        'order_id' => (int) $order->id,
                        'order_item_id' => (int) $depositOrderItem->id,
                        'payment_method' => (string) $paymentRow['method'],
                    ],
                ]);
            }

            $this->replaceOrderPayments($order, $paymentRows, 'pos_add_appointment_deposit');
            $this->settleCustomerBalancePayment($order, $booking->customer_id ? (int) $booking->customer_id : null, $paymentRows, $userId);
            $this->orderPaymentService->handlePaid($order->fresh(['items']));
            $this->syncBookingDepositAmountFromOrderItems($booking->fresh(['service']));
            $this->staffCommissionService->resyncBookingCommission($booking->fresh(['service']));
        });

        return $this->respondAppointmentDepositMutation(
            $booking->fresh(['customer', 'service', 'staff']),
            __('Deposit added.'),
        );
    }

    public function editAppointmentDepositTransaction(Request $request, int $id, int $orderItemId)
    {
        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        $depositItem = OrderItem::query()
            ->with(['order.payments'])
            ->where('id', $orderItemId)
            ->where('booking_id', (int) $booking->id)
            ->where(function ($query) {
                $query->where('line_type', 'booking_deposit')
                    ->orWhere(function ($addonQuery) {
                        $addonQuery->where('line_type', 'booking_addon')
                            ->where('variant_name_snapshot', 'Booking Add-on Deposit');
                    });
            })
            ->firstOrFail();

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'remark' => ['nullable', 'string', 'max:255'],
        ]);

        $newAmount = round(max(0, (float) $validated['amount']), 2);
        $remark = isset($validated['remark']) ? trim((string) $validated['remark']) : null;
        $remark = $remark !== '' ? $remark : null;
        $userId = (int) $request->user()->id;
        $siblingDepositItems = $this->siblingDepositOrderItemsForItem($depositItem);
        $activeSiblingItems = $siblingDepositItems->filter(fn (OrderItem $item) => (float) ($item->line_total ?? 0) > 0.0001)->values();
        $isGroupedOrderDeposit = $activeSiblingItems->count() > 1;
        $targetDepositItem = $isGroupedOrderDeposit
            ? $this->primaryDepositOrderItemInGroup($siblingDepositItems)
            : $depositItem;
        $previousAmount = $isGroupedOrderDeposit
            ? round((float) $activeSiblingItems->sum(fn (OrderItem $item) => (float) ($item->line_total ?? 0)), 2)
            : round((float) ($depositItem->line_total ?? 0), 2);
        $hasPaymentUpdate = $request->hasAny(['payment_method', 'payments']);
        $paymentRows = $newAmount > 0.0001
            ? ($hasPaymentUpdate
                ? $this->resolveOrderPaymentRows($validated, $newAmount)
                : collect($depositItem->order?->payments ?? [])
                    ->map(fn ($payment) => [
                        'method' => $this->normalizePosPaymentMethod((string) ($payment->payment_method ?? '')),
                        'amount' => round((float) ($payment->amount ?? 0), 2),
                    ])
                    ->filter(fn (array $row) => $row['method'] !== '' && $row['amount'] > 0)
                    ->values()
                    ->all())
            : [];

        if ($newAmount > 0.0001 && empty($paymentRows)) {
            $paymentRows = $this->resolveOrderPaymentRows([
                'payment_method' => (string) ($depositItem->order?->payment_method ?? 'qrpay'),
            ], $newAmount);
        }

        DB::transaction(function () use ($depositItem, $targetDepositItem, $siblingDepositItems, $isGroupedOrderDeposit, $booking, $newAmount, $previousAmount, $remark, $userId, $paymentRows, $hasPaymentUpdate) {
            $originalAmount = round((float) ($targetDepositItem->line_total_snapshot ?? $targetDepositItem->price_snapshot ?? $previousAmount), 2);
            if ($originalAmount <= 0.0001) {
                $originalAmount = $previousAmount > 0.0001 ? $previousAmount : $newAmount;
            }
            if ($isGroupedOrderDeposit) {
                $originalAmount = max($originalAmount, $previousAmount);
            }

            $overrideSnapshot = (abs($newAmount - $previousAmount) > 0.0001 || $remark !== null)
                ? $this->buildOrderPriceOverrideSnapshot($originalAmount, $newAmount, 1, $remark, $userId)
                : $targetDepositItem->price_override_snapshot;

            $shouldConsolidateGroupedLines = $isGroupedOrderDeposit;

            $targetDepositItem->update([
                'price_snapshot' => $newAmount > 0.0001 ? $newAmount : $originalAmount,
                'unit_price_snapshot' => $newAmount,
                'line_total' => $newAmount,
                'line_total_snapshot' => max((float) ($targetDepositItem->line_total_snapshot ?? $originalAmount), $originalAmount),
                'effective_unit_price' => $newAmount,
                'effective_line_total' => $newAmount,
                'line_total_after_discount' => $newAmount,
                'price_override_snapshot' => $overrideSnapshot,
                'discount_remark' => $remark,
            ]);

            if ($shouldConsolidateGroupedLines) {
                foreach ($siblingDepositItems as $sibling) {
                    if ((int) $sibling->id === (int) $targetDepositItem->id) {
                        continue;
                    }

                    $sibling->update([
                        'line_total' => 0,
                        'line_total_after_discount' => 0,
                        'effective_line_total' => 0,
                        'effective_unit_price' => 0,
                    ]);
                }
            }

            $order = Order::query()->lockForUpdate()->find((int) $depositItem->order_id);
            if ($order) {
                $order->loadMissing('payments');
                $this->refreshOrderTotalsFromItems($order);
                $previousWalletAmount = round((float) collect($order->payments ?? [])
                    ->filter(fn ($payment) => $this->normalizePosPaymentMethod((string) ($payment->payment_method ?? '')) === 'customer_balance')
                    ->sum(fn ($payment) => (float) ($payment->amount ?? 0)), 2);
                $newWalletAmount = round((float) collect($paymentRows)
                    ->where('method', 'customer_balance')
                    ->sum('amount'), 2);

                if ($newAmount > 0.0001 && ($hasPaymentUpdate || abs($newAmount - $previousAmount) > 0.0001)) {
                    $order->update([
                        'payment_method' => $this->orderPaymentMethodForRows($paymentRows),
                    ]);
                    $this->replaceOrderPayments($order, $paymentRows, 'pos_edit_appointment_deposit');
                    $this->syncCustomerBalancePaymentDelta(
                        $order,
                        $booking->customer_id ? (int) $booking->customer_id : null,
                        $previousWalletAmount,
                        $newWalletAmount,
                        $userId,
                    );
                }
            }

            $this->syncBookingDepositAmountFromOrderItems($booking->fresh(['service']));
            $this->staffCommissionService->resyncBookingCommission($booking->fresh(['service']));
        });

        return $this->respondAppointmentDepositMutation(
            $booking->fresh(['customer', 'service', 'staff']),
            __('Deposit updated.'),
        );
    }

    public function addAppointmentRefund(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if (in_array(strtoupper((string) $booking->status), ['CANCELLED', 'VOID', 'VOIDED'], true)) {
            return $this->respondError(__('Cannot add refund to a cancelled appointment.'), 422);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'string', 'in:cash,customer_credit'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $refundNeeded = round(max(0.0, (float) ($summary['refund_needed'] ?? 0)), 2);
        $amount = round((float) $validated['amount'], 2);

        if ($refundNeeded <= 0.0001) {
            return $this->respondError(__('No overpaid amount requires refund or customer credit.'), 422);
        }
        if ($amount > $refundNeeded + 0.0001) {
            return $this->respondError(__('Refund amount cannot exceed the overpaid amount.'), 422);
        }

        $method = (string) $validated['method'];
        $remark = isset($validated['remark']) ? trim((string) $validated['remark']) : null;
        $remark = $remark !== '' ? $remark : null;
        $userId = (int) $request->user()->id;

        if ($method === 'customer_credit' && ! $booking->customer_id) {
            return $this->respondError(__('Customer Credit requires a selected member.'), 422);
        }

        DB::transaction(function () use ($booking, $amount, $method, $remark, $userId) {
            $refund = BookingRefund::query()->create([
                'booking_id' => (int) $booking->id,
                'order_id' => null,
                'refund_no' => 'REF-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                'amount' => $amount,
                'method' => $method,
                'channel' => $method === 'customer_credit' ? 'online' : 'offline',
                'reason' => 'Overpaid deposit refund',
                'status' => 'completed',
                'processed_by' => $userId,
                'processed_at' => now(),
                'remark' => $remark,
            ]);

            $this->syncRefundCustomerCredit(
                $booking,
                $refund,
                'cash',
                0.0,
                $method,
                $amount,
                $userId,
            );
        });

        return $this->respondAppointmentRefundMutation(
            $booking->fresh(['customer', 'service', 'staff']),
            __('Refund recorded.'),
        );
    }

    public function editAppointmentRefundTransaction(Request $request, int $id, int $refundId)
    {
        $booking = Booking::query()->with(['service', 'customer'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if (in_array(strtoupper((string) $booking->status), ['CANCELLED', 'VOID', 'VOIDED'], true)) {
            return $this->respondError(__('Cannot edit refund on a cancelled appointment.'), 422);
        }

        $refund = BookingRefund::query()
            ->where('id', $refundId)
            ->where('booking_id', (int) $booking->id)
            ->where('status', 'completed')
            ->firstOrFail();

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', 'string', 'in:cash,customer_credit'],
            'remark' => ['nullable', 'string', 'max:1000'],
        ]);

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $overpaidAmount = round(max(0.0, (float) ($summary['overpaid_amount'] ?? 0)), 2);
        $otherRefunded = round((float) BookingRefund::query()
            ->where('booking_id', (int) $booking->id)
            ->where('status', 'completed')
            ->where('id', '!=', (int) $refund->id)
            ->sum('amount'), 2);
        $maxAmount = round(max(0.0, $overpaidAmount - $otherRefunded), 2);
        $amount = round((float) $validated['amount'], 2);

        if ($maxAmount <= 0.0001) {
            return $this->respondError(__('No overpaid amount requires refund or customer credit.'), 422);
        }
        if ($amount > $maxAmount + 0.0001) {
            return $this->respondError(__('Refund amount cannot exceed the overpaid amount.'), 422);
        }

        $method = (string) $validated['method'];
        $remark = isset($validated['remark']) ? trim((string) $validated['remark']) : null;
        $remark = $remark !== '' ? $remark : null;
        $userId = (int) $request->user()->id;

        if ($method === 'customer_credit' && ! $booking->customer_id) {
            return $this->respondError(__('Customer Credit requires a selected member.'), 422);
        }

        DB::transaction(function () use ($booking, $refund, $amount, $method, $remark, $userId) {
            $lockedRefund = BookingRefund::query()->lockForUpdate()->findOrFail($refund->id);
            $previousMethod = (string) $lockedRefund->method;
            $previousAmount = round((float) $lockedRefund->amount, 2);

            $lockedRefund->update([
                'amount' => $amount,
                'method' => $method,
                'channel' => $method === 'customer_credit' ? 'online' : 'offline',
                'remark' => $remark,
                'processed_by' => $userId,
                'processed_at' => now(),
            ]);

            $this->syncRefundCustomerCredit(
                $booking,
                $lockedRefund->fresh(),
                $previousMethod,
                $previousAmount,
                $method,
                $amount,
                $userId,
            );
        });

        return $this->respondAppointmentRefundMutation(
            $booking->fresh(['customer', 'service', 'staff']),
            __('Refund updated.'),
        );
    }

    public function voidAppointmentRefund(Request $request, int $id)
    {
        $validated = $request->validate([
            'remark' => ['required', 'string', 'max:1000'],
        ]);

        $refund = BookingRefund::query()
            ->with('booking.customer')
            ->where('id', $id)
            ->where('status', 'completed')
            ->firstOrFail();
        if ($refund->booking) {
            $this->authorizePosAppointmentBranch($refund->booking, $request);
        }

        $remark = trim((string) $validated['remark']);
        $voidNote = '[VOIDED ' . now()->format('Y-m-d H:i') . '] ' . $remark;
        $existingRemark = trim((string) ($refund->remark ?? ''));
        $combinedRemark = $existingRemark !== ''
            ? $existingRemark . "\n" . $voidNote
            : $voidNote;
        $userId = (int) $request->user()->id;

        DB::transaction(function () use ($refund, $combinedRemark, $userId) {
            $lockedRefund = BookingRefund::query()->lockForUpdate()->findOrFail($refund->id);
            $previousMethod = (string) $lockedRefund->method;
            $previousAmount = round((float) $lockedRefund->amount, 2);
            $booking = $lockedRefund->booking ?? $refund->booking;

            $lockedRefund->update([
                'status' => 'voided',
                'remark' => $combinedRemark,
                'processed_by' => $userId,
                'processed_at' => now(),
            ]);

            if ($booking) {
                $this->syncRefundCustomerCredit(
                    $booking,
                    $lockedRefund,
                    $previousMethod,
                    $previousAmount,
                    'cash',
                    0.0,
                    $userId,
                );
            }
        });

        $booking = $refund->booking;
        if (! $booking) {
            return $this->respond(['refund_id' => (int) $refund->id], __('Refund voided.'));
        }

        return $this->respondAppointmentRefundMutation(
            $booking->fresh(['customer', 'service', 'staff']),
            __('Refund voided.'),
        );
    }

    public function refundReceipt(int $id)
    {
        $refund = BookingRefund::query()->with('booking')->findOrFail($id);
        if ($refund->booking) {
            $this->authorizePosAppointmentBranch($refund->booking, request());
        }

        return $this->respond([
            'refund' => [
                'id' => (int) $refund->id,
                'refund_no' => (string) $refund->refund_no,
                'receipt_public_url' => $this->buildReceiptUrlForRefund((int) $refund->id),
            ],
        ]);
    }

    public function getServiceAddonOptions(int $serviceId)
    {
        $service = BookingService::query()->with(['questions.options.linkedBookingService'])->findOrFail($serviceId);

        $questions = $service->questions->map(fn (BookingServiceQuestion $question) => [
            'id' => (int) $question->id,
            'title' => (string) $question->title,
            'cn_title' => $question->cn_title,
            'description' => $question->description,
            'cn_description' => $question->cn_description,
            'question_type' => (string) $question->question_type,
            'is_required' => (bool) $question->is_required,
            'options' => $question->options->filter(fn ($opt) => $opt->is_active)->map(
                fn (BookingServiceQuestionOption $option) => $this->addonQuantityService->formatOptionPayload($option)
            )->values(),
        ]);

        return $this->respond(['questions' => $questions]);
    }

    public function markAppointmentCompleted(Request $request, int $id)
    {
        $booking = Booking::query()->with(['service', 'customer', 'staff'])->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        $this->requireAppointmentBranchCashShift($booking);
        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $balanceDue = (float) ($summary['balance_due'] ?? 0);
        $hasOutstandingBalance = $balanceDue > 0.0001;

        $hasPackageUsage = CustomerServicePackageUsage::query()
            ->where('booking_id', (int) $booking->id)
            ->whereIn('status', ['reserved', 'consumed'])
            ->exists();

        DB::transaction(function () use ($booking, $hasOutstandingBalance, $hasPackageUsage) {
            $booking->status = 'COMPLETED';
            $booking->completed_at = now();
            // Completed visit may still need POS checkout/receipt even when deposit covers the balance.
            if ($hasOutstandingBalance) {
                $booking->payment_status = 'UNPAID';
            } elseif ($this->appointmentVisitCheckoutFinalized((int) $booking->id)) {
                $booking->payment_status = 'PAID';
            } else {
                $booking->payment_status = 'PARTIAL';
            }
            $booking->save();

            // Only consume existing reserved claims. Do NOT auto-attach claims here;
            // otherwise, a normal unpaid completion could incorrectly offset the service with a package.
            if ($hasPackageUsage) {
                $this->customerServicePackageService->consumeReservedClaimsForBooking((int) $booking->id);
            }
        });

        $this->staffCommissionService->syncBookingCommissionState($booking->fresh(['service']));
        $freshBooking = $booking->fresh(['customer', 'service', 'staff']);
        $this->appointmentActivityLogService->log($freshBooking, 'appointment.completed', $request->user());

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($freshBooking),
        ], __('Appointment marked as completed.'));
    }

    public function updateAppointmentStatus(Request $request, int $id)
    {
        $validated = $request->validate([
            'status' => ['required', 'in:COMPLETED,CANCELLED,LATE_CANCELLATION,NO_SHOW,NOTIFIED_CANCELLATION'],
            'void_deposit' => ['sometimes', 'boolean'],
            'void_refund_to_balance' => ['sometimes', 'boolean'],
            'void_refund_amount' => ['nullable', 'numeric', 'gt:0'],
        ]);

        $booking = Booking::query()->with(['customer', 'service', 'staff'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        $targetStatus = (string) $validated['status'];
        $voidDeposit = (bool) ($validated['void_deposit'] ?? false);
        $voidRefundToBalance = (bool) ($validated['void_refund_to_balance'] ?? false);
        $voidRefundAmount = round((float) ($validated['void_refund_amount'] ?? 0), 2);

        if ((string) $booking->status !== 'CONFIRMED') {
            return $this->respondError(__('Only CONFIRMED appointment can be updated from POS settlement.'), 422);
        }

        if ($targetStatus === 'COMPLETED') {
            return $this->markAppointmentCompleted($request, $id);
        }

        if ($voidRefundToBalance && ! $voidDeposit) {
            return $this->respondError(__('VOID REFUND to Customer Balance is only available when voiding deposit receipt(s).'), 422);
        }
        if ($voidRefundToBalance && $voidRefundAmount <= 0.0001) {
            return $this->respondError(__('VOID REFUND amount is required when refunding to Customer Balance.'), 422);
        }
        if ($voidRefundToBalance && ! $booking->customer_id) {
            return $this->respondError(__('Customer Balance VOID REFUND requires a linked member.'), 422);
        }

        $depositCollectedBeforeVoid = 0.0;
        if ($voidDeposit && $voidRefundToBalance) {
            $depositCollectedBeforeVoid = round((float) ($this->resolveAppointmentFinancialSummary($booking)['deposit_previously_collected_amount'] ?? 0), 2);
            if ($depositCollectedBeforeVoid <= 0.0001) {
                return $this->respondError(__('No deposit amount available for VOID REFUND.'), 422);
            }
            if ($voidRefundAmount > $depositCollectedBeforeVoid + 0.0001) {
                return $this->respondError(__('VOID REFUND amount cannot exceed the deposit collected (RM :amount).', [
                    'amount' => number_format($depositCollectedBeforeVoid, 2),
                ]), 422);
            }
        }

        DB::transaction(function () use ($booking, $targetStatus, $voidDeposit, $voidRefundToBalance, $voidRefundAmount, $request) {
            $booking->status = $targetStatus;
            if (in_array($targetStatus, ['CANCELLED', 'LATE_CANCELLATION', 'NOTIFIED_CANCELLATION'], true)) {
                $booking->cancelled_at = now();
                $booking->cancellation_type = in_array($targetStatus, ['CANCELLED', 'LATE_CANCELLATION'], true) ? $targetStatus : 'CANCELLED';
            }
            $booking->save();

            if (in_array($targetStatus, ['CANCELLED', 'LATE_CANCELLATION', 'NO_SHOW', 'NOTIFIED_CANCELLATION'], true)) {
                $this->customerServicePackageService->releaseReservedClaimsForBooking((int) $booking->id);
            }

            if ($voidDeposit && in_array($targetStatus, ['CANCELLED', 'LATE_CANCELLATION', 'NO_SHOW'], true)) {
                app(OfflineOrderManagementService::class)->voidBookingDepositOrders(
                    $booking,
                    "Deposit voided — appointment marked {$targetStatus} from POS",
                    optional($request->user())->id,
                );

                if ($voidRefundToBalance) {
                    app(VoidRefundService::class)->createCustomerBalanceRefund(
                        $voidRefundAmount,
                        optional($request->user())->id,
                        "VOID REFUND — appointment {$targetStatus}",
                        null,
                        $booking->fresh(['customer']),
                    );
                }
            }
        });

        $message = __('Appointment status updated.');
        if ($voidDeposit && in_array($targetStatus, ['CANCELLED', 'LATE_CANCELLATION', 'NO_SHOW'], true)) {
            $message = $voidRefundToBalance
                ? __('Appointment status updated, deposit receipt(s) voided, and VOID REFUND credited to Customer Balance.')
                : __('Appointment status updated and deposit receipt(s) voided.');
        }

        $freshBooking = $booking->fresh(['customer', 'service', 'staff']);
        $activityAction = $this->appointmentActivityActionForStatus($targetStatus);
        if ($activityAction) {
            $this->appointmentActivityLogService->log($freshBooking, $activityAction, $request->user(), [
                'previous_status' => 'CONFIRMED',
                'new_status' => $targetStatus,
            ]);
        }

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($freshBooking),
        ], $message);
    }

    private function appointmentActivityActionForStatus(string $status): ?string
    {
        return match ($status) {
            'COMPLETED' => 'appointment.completed',
            'CANCELLED' => 'appointment.cancelled',
            'LATE_CANCELLATION' => 'appointment.late_cancelled',
            'NO_SHOW' => 'appointment.no_show',
            default => null,
        };
    }

    public function approveHoldAppointment(Request $request, int $id)
    {
        $validated = $request->validate([
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $booking = Booking::query()->with(['customer', 'service', 'staff'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        if ((string) $booking->status !== 'HOLD') {
            return $this->respondError(__('Only HOLD appointments can be approved here.'), 422);
        }

        $confirmedBookingIds = [];

        $canForceConfirmHold = ($request->user()?->getAllPermissions() ?? collect())
            ->contains('pos.appointments.force_confirm_hold');

        try {
            DB::transaction(function () use ($booking, $validated, $request, &$confirmedBookingIds, $canForceConfirmHold) {
                // Include reject_payment_proof so staff can still confirm after reviewing a slip.
                $holdOrder = $this->resolveHoldDepositOrderForReview($booking);

                if ($holdOrder) {
                    $lockedOrder = Order::query()->lockForUpdate()->findOrFail($holdOrder->id);
                    if ((string) $lockedOrder->payment_status !== 'paid') {
                        $lockedOrder->payment_status = 'paid';
                        $lockedOrder->status = 'completed';
                        $lockedOrder->paid_at = Carbon::now();
                        if (! empty($validated['admin_note'])) {
                            $lockedOrder->admin_note = trim(($lockedOrder->admin_note ?? '') . "\n" . $validated['admin_note']);
                        }
                        $lockedOrder->save();
                        $this->orderPaymentService->handlePaid($lockedOrder);
                    }

                    $confirmedBookingIds = $this->confirmHoldOrderBookings($lockedOrder);
                } elseif ((float) ($booking->deposit_amount ?? 0) <= 0.0001 || $canForceConfirmHold) {
                    $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
                    $lockedBooking->status = 'CONFIRMED';
                    $lockedBooking->hold_expires_at = null;
                    if ($canForceConfirmHold && (float) ($booking->deposit_amount ?? 0) > 0.0001) {
                        // Force-confirm without a pending deposit order (Admin / SuperAdmin permission).
                        $lockedBooking->payment_status = 'PAID';
                    }
                    $lockedBooking->save();
                    $confirmedBookingIds = [(int) $lockedBooking->id];

                    BookingLog::create([
                        'booking_id' => (int) $lockedBooking->id,
                        'actor_type' => 'STAFF',
                        'actor_id' => optional($request->user())->id,
                        'action' => 'HOLD_APPROVED',
                        'meta' => [
                            'source' => $canForceConfirmHold && (float) ($booking->deposit_amount ?? 0) > 0.0001
                                ? 'pos_hold_force_confirm'
                                : 'pos_hold_approve',
                            'admin_note' => $validated['admin_note'] ?? null,
                            'force_confirm_hold' => $canForceConfirmHold && (float) ($booking->deposit_amount ?? 0) > 0.0001,
                        ],
                        'created_at' => now(),
                    ]);
                } else {
                    throw new \RuntimeException(__('No pending deposit order found. Customer may still need to pay or upload payment proof.'));
                }
            });
        } catch (\RuntimeException $exception) {
            return $this->respondError(__($exception->getMessage()), 422);
        }
        $this->dispatchBookingConfirmationEmails($confirmedBookingIds);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Booking approved and confirmed.'));
    }

    public function cancelHoldAppointment(Request $request, int $id)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'Cancelled from POS';

        $booking = Booking::query()->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if ((string) $booking->status !== 'HOLD') {
            return $this->respondError(__('Only HOLD appointments can be cancelled here.'), 422);
        }

        try {
            DB::transaction(function () use ($booking, $request, $reason) {
                $holdOrder = $this->resolveHoldDepositOrder($booking);

                if ($holdOrder) {
                    $lockedOrder = Order::query()->lockForUpdate()->findOrFail($holdOrder->id);
                    if ((string) $lockedOrder->payment_status === 'paid') {
                        throw new \RuntimeException(__('Deposit order is already paid.'));
                    }
                    if (! in_array((string) $lockedOrder->status, ['pending', 'processing'], true)) {
                        throw new \RuntimeException(__('Deposit order cannot be cancelled in current status.'));
                    }

                    $lockedOrder->status = 'cancelled';
                    $lockedOrder->admin_note = trim(($lockedOrder->admin_note ?? '') . "\n" . $reason);
                    $lockedOrder->save();

                    $this->cancelHoldLinkedBookings($lockedOrder, $request, $reason);
                } else {
                    $lockedBooking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
                    $this->bookingCancellationService->cancel(
                        $lockedBooking,
                        optional($request->user())->id,
                        $reason,
                        'ADMIN',
                        ['HOLD'],
                        ['source' => 'pos_hold_cancel'],
                    );
                }
            });
        } catch (\RuntimeException $exception) {
            return $this->respondError(__($exception->getMessage()), 422);
        }

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Hold booking cancelled.'));
    }

    public function rejectHoldPaymentProof(Request $request, int $id)
    {
        $validated = $request->validate([
            'admin_note' => ['required', 'string', 'max:2000'],
        ]);

        $booking = Booking::query()->findOrFail($id);
        $this->authorizePosAppointmentBranch($booking, $request);
        if ((string) $booking->status !== 'HOLD') {
            return $this->respondError(__('Only HOLD appointments can reject payment proof here.'), 422);
        }

        try {
            DB::transaction(function () use ($booking, $validated, $request) {
                $holdOrder = $this->resolveHoldDepositOrderForReview($booking);

                if ($holdOrder) {
                    $lockedOrder = Order::query()->lockForUpdate()->findOrFail($holdOrder->id);
                    if ((string) $lockedOrder->payment_status === 'paid') {
                        throw new \RuntimeException(__('Order already paid.'));
                    }
                    if ((string) $lockedOrder->status !== 'processing') {
                        throw new \RuntimeException(__('Payment proof can only be rejected while waiting for verification.'));
                    }

                    $lockedOrder->status = 'reject_payment_proof';
                    $lockedOrder->payment_proof_rejected_at = now();
                    $lockedOrder->admin_note = trim(($lockedOrder->admin_note ?? '') . "\n" . $validated['admin_note']);
                    $lockedOrder->save();

                    BookingLog::create([
                        'booking_id' => (int) $booking->id,
                        'actor_type' => 'STAFF',
                        'actor_id' => optional($request->user())->id,
                        'action' => 'PAYMENT_PROOF_REJECTED',
                        'meta' => [
                            'source' => 'pos_hold_reject_proof',
                            'order_id' => (int) $lockedOrder->id,
                            'order_no' => (string) $lockedOrder->order_number,
                            'admin_note' => $validated['admin_note'],
                        ],
                        'created_at' => now(),
                    ]);

                    return;
                }

                $payment = BookingPayment::query()
                    ->where('booking_id', (int) $booking->id)
                    ->latest('id')
                    ->first();

                $raw = $payment?->raw_response ?? [];
                if (! $payment || empty(data_get($raw, 'manual_slip_url'))) {
                    throw new \RuntimeException(__('No payment proof to reject.'));
                }

                $raw['manual_slip_path'] = null;
                $raw['manual_slip_url'] = null;
                $raw['payment_status'] = 'slip_rejected';
                $raw['slip_rejected_at'] = now()->toIso8601String();
                $raw['slip_reject_note'] = $validated['admin_note'];
                $payment->raw_response = $raw;
                $payment->save();

                BookingLog::create([
                    'booking_id' => (int) $booking->id,
                    'actor_type' => 'STAFF',
                    'actor_id' => optional($request->user())->id,
                    'action' => 'PAYMENT_PROOF_REJECTED',
                    'meta' => [
                        'source' => 'pos_hold_reject_proof',
                        'payment_id' => (int) $payment->id,
                        'admin_note' => $validated['admin_note'],
                    ],
                    'created_at' => now(),
                ]);
            });
        } catch (\RuntimeException $exception) {
            return $this->respondError(__($exception->getMessage()), 422);
        }

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
        ], __('Payment proof rejected.'));
    }

    public function rescheduleAppointment(Request $request, int $id)
    {
        $validated = $request->validate([
            'start_at' => ['required', 'date'],
            'staff_id' => ['nullable', 'integer', 'exists:staffs,id'],
            'reason' => ['nullable', 'string'],
            'availability_override' => ['nullable', 'boolean'],
            'availability_override_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $booking = Booking::query()->with(['service', 'customer', 'staff'])->findOrFail($id);

        $this->authorizePosAppointmentBranch($booking, $request);
        if ((string) $booking->status !== 'CONFIRMED') {
            return $this->respondError(__('Only CONFIRMED appointment can be rescheduled from POS.'), 422);
        }

        // Past start time is allowed from POS while still CONFIRMED (not yet Mark as Completed).

        $targetStaffId = isset($validated['staff_id']) && $validated['staff_id']
            ? (int) $validated['staff_id']
            : (int) ($booking->staff_id ?? 0);
        if ($targetStaffId <= 0) {
            return $this->respondError(__('Assigned staff is required.'), 422);
        }
        $targetStaff = Staff::query()->findOrFail($targetStaffId);
        if (! (bool) ($targetStaff->is_active ?? true)) {
            return $this->respondError(__('Selected staff is inactive.'), 422, ['reason_code' => 'staff_inactive']);
        }
        $bookingBranchId = $booking->store_location_id ? (int) $booking->store_location_id : null;
        if ($bookingBranchId && ! $targetStaff->worksAt($bookingBranchId)) {
            return $this->respondError(__('Selected staff does not work at this Branch.'), 422);
        }

        $policy = SettingService::get('booking_policy', [
            'reschedule' => [
                'enabled' => true,
                'max_changes' => 1,
                'cutoff_hours' => 72,
            ],
        ], 'booking');
        $rescheduleEnabled = (bool) data_get($policy, 'reschedule.enabled', true);
        $maxChanges = (int) data_get($policy, 'reschedule.max_changes', 1);
        $cutoffHours = (int) data_get($policy, 'reschedule.cutoff_hours', 72);

        $policyWarnings = [];
        if (! $rescheduleEnabled) {
            $policyWarnings[] = 'Booking reschedule is disabled in normal customer policy. Admin/staff override is being used.';
        }
        if ($maxChanges >= 0 && (int) ($booking->reschedule_count ?? 0) >= $maxChanges) {
            $policyWarnings[] = "This booking already reached {$maxChanges} normal reschedule change(s). Admin/staff override is being used.";
        }
        if ($cutoffHours > 0 && $booking->start_at && now()->gt($booking->start_at->copy()->subHours($cutoffHours))) {
            $policyWarnings[] = 'This booking is within the normal reschedule cutoff window. Admin/staff override is being used.';
        }

        $newStart = Carbon::parse($validated['start_at']);
        $newEnd = $newStart->copy()->addMinutes($this->recalculateAppointmentDurationMin($booking));

        if ($this->posAvailabilityVerifyHolidayOnly()) {
            $leaveBlock = $this->assertPosWriteLeaveOnlyAllowed(
                $targetStaff,
                $newStart,
                $newEnd,
                (int) $booking->buffer_min,
                (int) $booking->id,
                $booking,
                $bookingBranchId,
            );
            if ($leaveBlock) {
                return $leaveBlock;
            }
            $scheduleOverride = $this->resolvePosScheduleOverride($targetStaffId, $newStart, $newEnd, ['failure_reason' => null], $request->user()?->id);
        } else {
            $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics(
                $targetStaffId,
                $newStart,
                $newEnd,
                $bookingBranchId,
            );
            $scheduleFailureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
            if (! (bool) ($scheduleDiagnostics['is_available'] ?? false)
                && ! in_array($scheduleFailureReason, $this->posScheduleSoftFailureReasons(), true)) {
                return $this->respondPosScheduleFailure($scheduleFailureReason ?: 'staff_unavailable', Staff::query()->findOrFail($targetStaffId), $newStart, $newEnd, $scheduleDiagnostics);
            }

            $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                $targetStaffId,
                $newStart,
                $newEnd,
                (int) $booking->buffer_min,
                (int) $booking->id,
                $booking,
                BookingAvailabilityService::SCOPE_CRM,
                [],
                [],
                $bookingBranchId,
            );
            if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                return $this->respondPosAvailabilityError($conflictDiagnostics);
            }

            $scheduleOverride = $this->resolvePosScheduleOverride($targetStaffId, $newStart, $newEnd, $scheduleDiagnostics, $request->user()?->id);
        }

        $oldStart = $booking->start_at;
        $oldEnd = $booking->end_at;
        $oldStaffId = $booking->staff_id ? (int) $booking->staff_id : null;

        $booking->update([
            'staff_id' => $targetStaffId,
            'start_at' => $newStart,
            'end_at' => $newEnd,
            'reschedule_count' => (int) ($booking->reschedule_count ?? 0) + 1,
            'rescheduled_at' => now(),
            'rescheduled_from_booking_id' => $booking->rescheduled_from_booking_id ?: $booking->id,
            'reschedule_reason' => $validated['reason'] ?? null,
            ...$scheduleOverride,
        ]);
        $this->recordScheduleOverrideAudit($booking->fresh(), $scheduleOverride, $request);

        // Keep deposit / booking staff attribution aligned with the reschedule Assigned Staff.
        $this->syncRescheduleDepositStaffAttribution($booking->fresh(['service']), $targetStaffId);

        BookingLog::create([
            'booking_id' => $booking->id,
            'actor_type' => 'ADMIN',
            'actor_id' => optional($request->user())->id,
            'action' => 'RESCHEDULE_BOOKING',
            'meta' => [
                'source' => 'POS',
                'old_start_at' => $oldStart?->toDateTimeString(),
                'old_end_at' => $oldEnd?->toDateTimeString(),
                'new_start_at' => $newStart->toDateTimeString(),
                'new_end_at' => $newEnd->toDateTimeString(),
                'old_staff_id' => $oldStaffId,
                'new_staff_id' => $targetStaffId,
                'reason' => $validated['reason'] ?? null,
                'admin_override' => true,
                'actor_admin_id' => optional($request->user())->id,
                'actor_staff_id' => optional($request->user())->staff_id,
            ],
            'created_at' => now(),
        ]);

        $freshBooking = $booking->fresh(['service', 'staff', 'customer', 'storeLocation']);
        $this->appointmentActivityLogService->log($freshBooking, 'appointment.rescheduled', $request->user(), [
            'old_start_at' => $oldStart?->toDateTimeString(),
            'new_start_at' => $newStart->toDateTimeString(),
        ]);

        $this->sendBookingRescheduledEmail($freshBooking, $oldStart, $oldEnd);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking->fresh(['customer', 'service', 'staff'])),
            'override_applied' => ! empty($policyWarnings),
            'policy_warnings' => $policyWarnings,
        ], __('Appointment rescheduled.'));
    }

    public function addByBarcode(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'barcode' => ['nullable', 'string'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer'],
        ]);

        if ($validator->fails()) {
            return $this->respondError($validator->errors()->first() ?: __('Invalid barcode request.'), 422);
        }

        $validated = $validator->validated();
        $barcode = trim((string) ($validated['barcode'] ?? ''));

        if ($barcode === '') {
            return $this->respondError(__('Barcode is required.'), 422);
        }

        $variant = $this->findSellableVariantByBarcode($barcode);

        $product = null;
        if (! $variant) {
            $product = $this->findSellableProductByBarcode($barcode);
        }

        Log::debug('POS addByBarcode resolve', [
            'barcode' => $barcode,
            'matched_type' => $variant ? 'variant' : ($product ? 'product' : 'none'),
            'matched_variant_id' => $variant?->id,
            'matched_product_id' => $product?->id,
        ]);

        if (! $variant && ! $product) {
            return $this->respondError(__('Barcode not found or not sellable.'), 404);
        }

        $qty = (int) ($validated['qty'] ?? 1);

        return $this->addResolvedToCart($request, $variant, $product, $qty, 'barcode');
    }

    protected function findSellableVariantByBarcode(string $barcode): ?ProductVariant
    {
        $normalized = mb_strtolower($barcode);

        return ProductVariant::query()
            ->with(['product', 'bundleItems.componentVariant'])
            ->where('is_active', true)
            ->whereHas('product', fn ($builder) => $builder->where('is_active', true)->where('is_reward_only', false))
            ->where(function ($query) use ($barcode, $normalized) {
                $query
                    ->where('barcode', $barcode)
                    ->orWhereRaw('LOWER(product_variants.barcode) = ?', [$normalized])
                    ->orWhere('sku', $barcode)
                    ->orWhereRaw('LOWER(product_variants.sku) = ?', [$normalized]);
            })
            ->orderByRaw('CASE WHEN product_variants.barcode = ? THEN 0 ELSE 1 END', [$barcode])
            ->orderByRaw('CASE WHEN LOWER(product_variants.barcode) = ? THEN 0 ELSE 1 END', [$normalized])
            ->orderByRaw('CASE WHEN product_variants.sku = ? THEN 0 ELSE 1 END', [$barcode])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();
    }

    protected function findSellableProductByBarcode(string $barcode): ?Product
    {
        $normalized = mb_strtolower($barcode);

        return Product::query()
            ->where('is_active', true)
            ->where('is_reward_only', false)
            ->where(function ($query) use ($barcode, $normalized) {
                $query
                    ->where('barcode', $barcode)
                    ->orWhereRaw('LOWER(products.barcode) = ?', [$normalized])
                    ->orWhere('sku', $barcode)
                    ->orWhereRaw('LOWER(products.sku) = ?', [$normalized]);
            })
            ->orderByRaw('CASE WHEN products.barcode = ? THEN 0 ELSE 1 END', [$barcode])
            ->orderByRaw('CASE WHEN LOWER(products.barcode) = ? THEN 0 ELSE 1 END', [$normalized])
            ->orderByRaw('CASE WHEN products.sku = ? THEN 0 ELSE 1 END', [$barcode])
            ->orderBy('id')
            ->first();
    }

    public function addByVariant(Request $request)
    {
        $validated = $request->validate([
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id', 'required_without:product_id'],
            'product_id' => ['nullable', 'integer', 'exists:products,id', 'required_without:variant_id'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer'],
        ]);

        $qty = (int) ($validated['qty'] ?? 1);

        $variant = null;
        $product = null;

        if (! empty($validated['variant_id'])) {
            $variant = ProductVariant::query()
                ->with(['product', 'bundleItems.componentVariant'])
                ->where('id', (int) $validated['variant_id'])
                ->where('is_active', true)
                ->first();

            if (! $variant) {
                return $this->respondError(__('Product is not sellable.'), 404);
            }
        } elseif (! empty($validated['product_id'])) {
            $product = Product::query()
                ->where('id', (int) $validated['product_id'])
                ->where('is_active', true)
                ->where('is_reward_only', false)
                ->first();

            if (! $product) {
                return $this->respondError(__('Product is not sellable.'), 404);
            }
        }

        Log::debug('POS addByVariant resolve', [
            'input_variant_id' => $validated['variant_id'] ?? null,
            'input_product_id' => $validated['product_id'] ?? null,
            'matched_type' => $variant ? 'variant' : ($product ? 'product' : 'none'),
            'matched_variant_id' => $variant?->id,
            'matched_product_id' => $product?->id,
        ]);

        return $this->addResolvedToCart($request, $variant, $product, $qty, 'manual');
    }

    public function addBookingProduct(Request $request)
    {
        $validated = $request->validate([
            'booking_product_id' => ['required', 'integer', 'exists:booking_products,id'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer'],
            'actual_selling_price' => ['nullable', 'numeric', 'min:0'],
        ]);
        $qty = (int) ($validated['qty'] ?? 1);
        $hasItemType = Schema::hasColumn('pos_cart_items', 'item_type');
        $hasBookingProductId = Schema::hasColumn('pos_cart_items', 'booking_product_id');
        if (! $hasItemType || ! $hasBookingProductId) {
            return $this->respondError(__('POS booking product fields are not ready. Please run latest migrations.'), 422);
        }
        $cart = $this->resolveCart((int) $request->user()->id);
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), (int) $cart->store_location_id, false
        );
        $bookingProduct = BookingProduct::query()->where('is_active', true)
            ->where(function ($availability) use ($branch) {
                $availability->where(fn ($standalone) => $standalone->whereDoesntHave('linkedBookingService')
                    ->whereHas('storeLocations', fn ($locations) => $locations->whereKey($branch->id)))
                    ->orWhereHas('linkedBookingService.storeLocations', fn ($locations) => $locations->whereKey($branch->id));
            })
            ->with(['activeQuestions.options' => fn ($q) => $q->where('is_active', true)])
            ->findOrFail((int) $validated['booking_product_id']);
        $selectedOptionIds = collect($validated['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        $activeQuestions = $bookingProduct->activeQuestions;
        $optionsById = $activeQuestions->flatMap(fn ($question) => $question->options)->keyBy('id');
        $invalidIds = $selectedOptionIds->filter(fn ($id) => ! $optionsById->has($id))->values();
        if ($invalidIds->isNotEmpty()) {
            return $this->respondError(__('Invalid booking product options selected.'), 422);
        }
        foreach ($activeQuestions as $question) {
            if (! $question->is_required) {
                continue;
            }
            $hasAnswer = $question->options->contains(fn ($option) => $selectedOptionIds->contains((int) $option->id));
            if (! $hasAnswer) {
                return $this->respondError(__('Required booking product options were not selected.'), 422);
            }
        }
        $selectedSnapshots = $activeQuestions->map(function ($question) use ($selectedOptionIds) {
            $selectedOptions = $question->options->filter(fn ($option) => $selectedOptionIds->contains((int) $option->id))->values();
            if ($selectedOptions->isEmpty()) {
                return null;
            }
            return [
                'question_id' => (int) $question->id,
                'title' => $question->title,
                'cn_title' => $question->cn_title,
                'question_type' => $question->question_type,
                'options' => $selectedOptions->map(fn ($option) => [
                    'id' => (int) $option->id,
                    'label' => $option->label,
                    'cn_label' => $option->cn_label,
                    'extra_price' => (float) $option->extra_price,
                ])->values()->all(),
            ];
        })->filter()->values();
        $selectedSnapshotRows = $selectedSnapshots->all();
        $extraPrice = (float) $selectedSnapshots->flatMap(fn ($q) => $q['options'])->sum('extra_price');
        $basePrice = (float) $bookingProduct->price;
        // Range validation applies only to the booking product base price.
        // Selected option extra prices are added after this check and may make the final unit price exceed the range maximum.
        if (($bookingProduct->price_mode ?? 'fixed') === 'range') {
            if (! array_key_exists('actual_selling_price', $validated) || $validated['actual_selling_price'] === null || $validated['actual_selling_price'] === '') {
                return $this->respondError(__('Product base price is required for range booking products.'), 422);
            }
            $basePrice = round((float) $validated['actual_selling_price'], 2);
            if ($basePrice < 0) {
                return $this->respondError(__('Product base price must be zero or greater.'), 422);
            }
        }
        $unitPriceSnapshot = round($basePrice + $extraPrice, 2);
        $targetSignature = $this->bookingProductOptionConfigurationSignature($selectedSnapshotRows);
        $item = PosCartItem::query()
            ->where('pos_cart_id', $cart->id)
            ->where('item_type', 'booking_product')
            ->where('booking_product_id', (int) $bookingProduct->id)
            ->whereNull('variant_id')
            ->whereNull('product_id')
            ->where('price_snapshot', $unitPriceSnapshot)
            ->get()
            ->first(function (PosCartItem $candidate) use ($targetSignature) {
                return ! $this->bookingProductCartItemHasDiscountState($candidate)
                    && $this->bookingProductOptionConfigurationSignature($candidate->selected_booking_product_options ?? []) === $targetSignature;
            });

        if (! $item) {
            $item = new PosCartItem([
                'pos_cart_id' => $cart->id,
                'item_type' => 'booking_product',
                'booking_product_id' => (int) $bookingProduct->id,
                'variant_id' => null,
                'product_id' => null,
            ]);
        }

        $item->qty = (int) ($item->exists ? $item->qty : 0) + $qty;
        $item->price_snapshot = $unitPriceSnapshot;
        $item->selected_booking_product_options = $selectedSnapshotRows;
        $item->item_type = 'booking_product';
        $item->booking_product_id = (int) $bookingProduct->id;
        $item->variant_id = null;
        $item->product_id = null;
        $item->save();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    protected function bookingProductOptionConfigurationSignature(array $selectedOptionsSnapshot): string
    {
        $rows = collect($selectedOptionsSnapshot)
            ->map(function ($question) {
                if (! is_array($question)) {
                    return null;
                }

                $questionId = (int) ($question['question_id'] ?? 0);

                $options = collect($question['options'] ?? [])
                    ->filter(fn ($option) => is_array($option) && (int) ($option['id'] ?? 0) > 0)
                    ->map(fn ($option) => [
                        'id' => (int) ($option['id'] ?? 0),
                        'extra_price' => round((float) ($option['extra_price'] ?? 0), 2),
                    ])
                    ->sortBy(fn (array $option) => sprintf('%010d:%012.2f', $option['id'], $option['extra_price']))
                    ->values()
                    ->all();

                if (empty($options)) {
                    return null;
                }

                return [
                    'question_id' => $questionId,
                    'options' => $options,
                ];
            })
            ->filter()
            ->sortBy('question_id')
            ->values()
            ->all();

        return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) ?: '[]';
    }

    protected function bookingProductCartItemHasDiscountState(PosCartItem $item): bool
    {
        if (! empty($item->discount_type) || (float) ($item->discount_value ?? 0) > 0 || (float) ($item->discount_amount ?? 0) > 0) {
            return true;
        }

        foreach (($item->selected_booking_product_options ?? []) as $question) {
            foreach ((array) ($question['options'] ?? []) as $option) {
                if (! is_array($option)) {
                    continue;
                }

                if (
                    ! empty($option['discount_type'])
                    || (float) ($option['discount_value'] ?? 0) > 0
                    || (float) ($option['discount_amount'] ?? 0) > 0
                ) {
                    return true;
                }
            }
        }

        return false;
    }


    protected function appointmentRowBlocksActiveSchedule(array $row, bool $unpaidOnly = false): bool
    {
        $status = strtoupper((string) ($row['status'] ?? ''));
        if (in_array($status, ['CANCELLED', 'NO_SHOW', 'LATE_CANCELLATION', 'NOTIFIED_CANCELLATION', 'EXPIRED', 'VOIDED'], true)) {
            return false;
        }

        if ($status !== 'COMPLETED') {
            return in_array($status, ['HOLD', 'CONFIRMED', 'PENDING', 'PENDING_CONFIRMATION'], true);
        }

        if ($unpaidOnly) {
            return $this->appointmentCompletedRowNeedsSettlement($row);
        }

        return true;
    }

    protected function appointmentSummaryHasUnfinalizedRangePricing(array $summary): bool
    {
        if ((bool) ($summary['requires_settled_amount'] ?? false)) {
            return true;
        }

        return collect($summary['main_services'] ?? [])->contains(
            fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false)
        ) || collect($summary['add_ons'] ?? [])->contains(
            fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false)
        ) || collect($summary['main_service_settlement_items'] ?? [])->contains(
            fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false)
        ) || collect($summary['addon_settlement_items'] ?? [])->contains(
            fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false)
        );
    }

    protected function appointmentRowHasUnfinalizedRangePricing(array $row): bool
    {
        if ((bool) ($row['has_unfinalized_range_pricing'] ?? false)) {
            return true;
        }

        if ((bool) ($row['requires_settled_amount'] ?? false)) {
            return true;
        }

        if (($row['is_range_priced'] ?? false) && (float) ($row['service_total'] ?? 0) <= 0.0001) {
            return true;
        }

        return collect($row['add_ons'] ?? [])->contains(
            fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false)
        );
    }

    protected function appointmentCompletedRowNeedsSettlement(array $row): bool
    {
        $amountDueNow = (float) ($row['amount_due_now'] ?? 0);
        $balanceDue = (float) ($row['balance_due'] ?? 0);
        $settlementPaid = (float) ($row['settlement_paid'] ?? 0);
        $paymentStatus = strtoupper((string) ($row['payment_status'] ?? ''));
        $packageStatus = strtolower((string) data_get($row, 'package_status.status', ''));

        if ($this->appointmentRowHasUnfinalizedRangePricing($row)) {
            return true;
        }

        if ($amountDueNow > 0.0001 || $balanceDue > 0.0001) {
            return true;
        }

        if ($packageStatus === 'reserved' && $settlementPaid <= 0.0001) {
            return true;
        }

        $bookingId = (int) ($row['id'] ?? 0);
        if ($bookingId > 0 && $amountDueNow <= 0.0001 && $balanceDue <= 0.0001 && ! $this->appointmentVisitCheckoutFinalized($bookingId)) {
            $payableTotal = round(
                max(0.0, (float) ($row['service_total'] ?? 0))
                + max(0.0, (float) ($row['addon_total_price'] ?? 0)),
                2
            );
            if ($payableTotal > 0.0001) {
                return true;
            }
        }

        return $paymentStatus !== 'PAID';
    }

    protected function appointmentVisitCheckoutFinalized(int $bookingId): bool
    {
        $bookingId = (int) $bookingId;
        if ($bookingId <= 0) {
            return false;
        }

        return (bool) $this->rememberAppointmentSearch("visit_finalized:{$bookingId}", function () use ($bookingId) {
            if ($this->appointmentSearchActiveOrderItemsByBookingId !== null) {
                $preloaded = $this->appointmentSearchActiveOrderItemsByBookingId->get($bookingId, collect());
                if ($preloaded->contains(fn (OrderItem $item) => (string) $item->line_type === 'booking_settlement')) {
                    return true;
                }
            } elseif (OrderItem::query()
                ->where('booking_id', $bookingId)
                ->where('line_type', 'booking_settlement')
                ->exists()) {
                return true;
            }

            // Deposit orders also attach an OrderServiceItem for commission/receipt context — that is not visit checkout.
            return OrderServiceItem::query()
                ->where('booking_id', $bookingId)
                ->whereHas('order', function ($orderQuery) use ($bookingId) {
                    $orderQuery->whereDoesntHave('items', function ($itemQuery) use ($bookingId) {
                        $itemQuery->where('booking_id', $bookingId)
                            ->where('line_type', 'booking_deposit');
                    });
                })
                ->exists();
        });
    }

    /**
     * @return array{visit_register_order_id: int|null, visit_checkout_finalized: bool}
     */
    protected function resolveAppointmentVisitCheckoutMeta(int $bookingId): array
    {
        $visitRegisterOrderId = null;
        if ($this->appointmentSearchActiveOrderItemsByBookingId !== null) {
            $settlement = $this->appointmentSearchActiveOrderItemsByBookingId
                ->get($bookingId, collect())
                ->filter(fn (OrderItem $item) => (string) $item->line_type === 'booking_settlement')
                ->sortByDesc(fn (OrderItem $item) => (int) $item->id)
                ->first();
            if ($settlement) {
                $visitRegisterOrderId = (int) $settlement->order_id;
            }
        }

        if ($visitRegisterOrderId === null) {
            $visitRegisterOrderId = OrderServiceItem::query()
                ->where('booking_id', $bookingId)
                ->whereHas('order', function ($orderQuery) use ($bookingId) {
                    $orderQuery->whereDoesntHave('items', function ($itemQuery) use ($bookingId) {
                        $itemQuery->where('booking_id', $bookingId)
                            ->where('line_type', 'booking_deposit');
                    });
                })
                ->orderByDesc('id')
                ->value('order_id');
        }

        if ($visitRegisterOrderId === null && $this->appointmentSearchActiveOrderItemsByBookingId === null) {
            $visitRegisterOrderId = OrderItem::query()
                ->where('booking_id', $bookingId)
                ->where('line_type', 'booking_settlement')
                ->orderByDesc('id')
                ->value('order_id');
        }

        return [
            'visit_register_order_id' => $visitRegisterOrderId !== null ? (int) $visitRegisterOrderId : null,
            'visit_checkout_finalized' => $this->appointmentVisitCheckoutFinalized($bookingId),
        ];
    }

    public function availabilityCheck(Request $request)
    {
        $validated = $request->validate([
            'staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'start_at' => ['required', 'date'],
            'end_at' => ['required', 'date'],
            'buffer_min' => ['nullable', 'integer', 'min:0'],
            'ignore_booking_id' => ['nullable', 'integer', 'exists:bookings,id'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
        ]);

        $staff = Staff::query()->findOrFail((int) $validated['staff_id']);
        if (! (bool) ($staff->is_active ?? true)) {
            return $this->respond([
                'is_available' => false,
                'is_hard_block' => true,
                'is_outside_staff_schedule' => false,
                'reason_code' => 'staff_inactive',
            ]);
        }

        $startAt = Carbon::parse((string) $validated['start_at']);
        $endAt = Carbon::parse((string) $validated['end_at']);
        $bufferMin = (int) ($validated['buffer_min'] ?? 0);
        $ignoreBooking = null;
        if (! empty($validated['ignore_booking_id'])) {
            $ignoreBooking = Booking::query()->find((int) $validated['ignore_booking_id']);
        }

        $branchId = (int) ($validated['store_location_id'] ?? 0);
        if ($branchId <= 0 && $ignoreBooking?->store_location_id) {
            $branchId = (int) $ignoreBooking->store_location_id;
        }
        if ($branchId <= 0) {
            return $this->respond([
                'is_available' => false,
                'is_hard_block' => true,
                'is_outside_staff_schedule' => false,
                'reason_code' => 'branch_required',
                'message' => __('Select a Branch before checking availability.'),
            ]);
        }
        app(StoreLocationAccessService::class)->authorizeStoreLocation($request->user(), $branchId, false);
        $storeLocationId = $branchId;

        $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics((int) $staff->id, $startAt, $endAt, $storeLocationId);
        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
            (int) $staff->id,
            $startAt,
            $endAt,
            $bufferMin,
            $ignoreBooking?->id,
            $ignoreBooking,
            BookingAvailabilityService::SCOPE_CRM,
            [],
            [],
            $storeLocationId,
        );
        $conflictPayload = array_merge($conflictDiagnostics, [
            'staff_id' => (int) $staff->id,
            'staff_schedule' => $scheduleDiagnostics,
        ]);
        $verifyMode = $this->posAvailabilityVerifyMode();

        if ($this->posAvailabilityVerifyHolidayOnly()) {
            $reasonCode = null;
            if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                $leaveReason = $this->posAvailabilityReasonCode($conflictPayload);
                if ($this->isPosLeaveHardReason($leaveReason)) {
                    $reasonCode = $leaveReason;
                }
            }
            $isHardBlock = $reasonCode !== null;
            $userMessage = $isHardBlock
                ? $this->formatPosUserFacingAvailabilityMessage($conflictPayload, $staff, $reasonCode)
                : null;

            return $this->respond([
                'is_available' => ! $isHardBlock,
                'is_hard_block' => $isHardBlock,
                'is_outside_staff_schedule' => false,
                'reason_code' => $reasonCode,
                'message' => $userMessage,
                'verify_mode' => $verifyMode,
                'staff_schedule' => $scheduleDiagnostics,
                'conflict_debug' => $conflictDiagnostics,
            ]);
        }

        $reasonCode = null;
        if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
            $reasonCode = $this->posAvailabilityReasonCode($conflictPayload);
        } elseif (! (bool) ($scheduleDiagnostics['is_available'] ?? false)) {
            $reasonCode = (string) ($scheduleDiagnostics['failure_reason'] ?? 'staff_unavailable');
        }

        $isScheduleOverrideAllowed = $this->isPosScheduleOverrideReason($reasonCode);
        $isHardBlock = $reasonCode !== null && ! $isScheduleOverrideAllowed;
        $userMessage = $reasonCode !== null && $isHardBlock
            ? $this->formatPosUserFacingAvailabilityMessage($conflictPayload, $staff, $reasonCode)
            : null;

        return $this->respond([
            'is_available' => $reasonCode === null || $isScheduleOverrideAllowed,
            'is_hard_block' => $isHardBlock,
            'is_outside_staff_schedule' => $isScheduleOverrideAllowed,
            'reason_code' => $reasonCode,
            'message' => $userMessage,
            'verify_mode' => $verifyMode,
            'staff_schedule' => $scheduleDiagnostics,
            'conflict_debug' => $conflictDiagnostics,
        ]);
    }

    /**
     * POS pooled availability: pick time first (no staff_id required).
     * This is a POS-only endpoint so we can iterate UI safely without impacting public booking flows.
     */
    public function availabilityPooled(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'extra_duration_min' => ['nullable', 'integer', 'min:0'],
            'ignore_booking_id' => ['nullable', 'integer', 'exists:bookings,id'],
            'store_location_id' => ['nullable', 'integer', 'exists:store_locations,id'],
        ]);

        if ($validator->fails()) {
            return $this->respondError(__('Invalid availability request.'), 422, [
                'date' => (string) $request->input('date', ''),
                'service_id' => (int) $request->input('service_id', 0),
                'duration_min' => null,
                'buffer_min' => null,
                'slot_step_min' => 15,
                'visible_slots' => [],
                'errors' => $validator->errors(),
            ]);
        }

        $validated = $validator->validated();
        $branchId = (int) ($validated['store_location_id'] ?? 0);
        if ($branchId <= 0 && ! empty($validated['ignore_booking_id'])) {
            $ignoreBookingForBranch = Booking::query()->find((int) $validated['ignore_booking_id']);
            $branchId = (int) ($ignoreBookingForBranch?->store_location_id ?? 0);
        }
        if ($branchId <= 0) {
            return $this->respondError(__('Select a Branch before checking availability.'), 422, [
                'date' => (string) $validated['date'],
                'service_id' => (int) $validated['service_id'],
                'duration_min' => null,
                'buffer_min' => null,
                'slot_step_min' => 15,
                'visible_slots' => [],
                'reason_code' => 'branch_required',
            ]);
        }
        app(StoreLocationAccessService::class)->authorizeStoreLocation($request->user(), $branchId, false);
        $storeLocationId = $branchId;

        $service = BookingService::query()->with(['allowedStaffs:id', 'primarySlots'])->findOrFail((int) $validated['service_id']);
        $extraDurationMin = (int) ($validated['extra_duration_min'] ?? 0);
        $ignoreBooking = null;
        if (! empty($validated['ignore_booking_id'])) {
            $ignoreBooking = Booking::query()->find((int) $validated['ignore_booking_id']);
        }

        $staffIds = $service->allowedStaffsAt($storeLocationId)->pluck('staffs.id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $configuredPrimarySlots = $service->primarySlots
            ->where('is_active', true)
            ->sortBy('sort_order')
            ->values()
            ->map(fn ($slot) => substr((string) $slot->start_time, 0, 5))
            ->filter()
            ->values()
            ->all();

        if ($staffIds === []) {
            return $this->respond([
                'date' => (string) $validated['date'],
                'service_id' => (int) $validated['service_id'],
                'staff_id' => null,
                'duration_min' => (int) $service->duration_min + $extraDurationMin,
                'buffer_min' => (int) $service->buffer_min,
                'slot_step_min' => 15,
                'has_primary_slot_policy' => ! empty($configuredPrimarySlots),
                'configured_primary_slots' => $configuredPrimarySlots,
                'visible_slots' => [],
                'slots' => [],
            ]);
        }

        $visible = $this->availabilityService->getPosPooledAvailabilitySlots(
            $service,
            $staffIds,
            (string) $validated['date'],
            $extraDurationMin,
            15,
            9 * 60,
            24 * 60,
            fn (array $conflictDiagnostics, array $scheduleDiagnostics) => $this->posAvailabilityReasonCode(array_merge($conflictDiagnostics, [
                'staff_schedule' => $scheduleDiagnostics,
            ])),
            $ignoreBooking?->id,
            $ignoreBooking,
            BookingAvailabilityService::SCOPE_CRM,
            [],
            [],
            $this->posAvailabilityVerifyHolidayOnly(),
            $storeLocationId,
        );

        return $this->respond([
            'date' => (string) $validated['date'],
            'service_id' => (int) $validated['service_id'],
            'staff_id' => null,
            'duration_min' => (int) $service->duration_min + $extraDurationMin,
            'buffer_min' => (int) $service->buffer_min,
            'slot_step_min' => 15,
            'has_primary_slot_policy' => ! empty($configuredPrimarySlots),
            'configured_primary_slots' => $configuredPrimarySlots,
            'verify_mode' => $this->posAvailabilityVerifyMode(),
            'visible_slots' => $visible,
            'slots' => $visible,
        ]);
    }

    public function addService(Request $request)
    {
        $validated = $request->validate(array_merge([
            'booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'guest_phone' => ['nullable', 'string', 'max:32'],
            'guest_email' => ['nullable', 'string', 'email', 'max:255'],
            'start_at' => ['required', 'date'],
            'assigned_staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer', 'exists:booking_service_question_options,id'],
            'selected_option_quantities' => ['nullable', 'array'],
            'selected_option_quantities.*' => ['integer', 'min:1', 'max:99'],
            'main_service_items' => ['nullable', 'array', 'min:1'],
            'main_service_items.*.booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'main_service_items.*.selected_option_ids' => ['nullable', 'array'],
            'main_service_items.*.selected_option_ids.*' => ['integer', 'exists:booking_service_question_options,id'],
            'main_service_items.*.selected_option_quantities' => ['nullable', 'array'],
            'main_service_items.*.selected_option_quantities.*' => ['integer', 'min:1', 'max:99'],
            'main_service_items.*.staff_splits' => ['nullable', 'array'],
            'main_service_items.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'main_service_items.*.addon_staff_splits' => ['nullable', 'array'],
            'main_service_items.*.addon_staff_splits.*' => ['array'],
            'main_service_items.*.addon_staff_splits.*.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.addon_staff_splits.*.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'main_service_items.*.addon_price_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_price_overrides.*' => ['numeric', 'min:0'],
            'main_service_items.*.addon_line_total_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_line_total_overrides.*' => ['numeric', 'min:0'],
            'qty' => ['nullable', 'integer', 'min:1'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'staff_splits' => ['nullable', 'array'],
            'staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'addon_staff_splits' => ['nullable', 'array'],
            'addon_staff_splits.*' => ['array'],
            'addon_staff_splits.*.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'addon_staff_splits.*.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'deposit_payments' => ['nullable', 'array'],
            'deposit_payments.*.method' => ['required_with:deposit_payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'deposit_payments.*.amount' => ['required_with:deposit_payments', 'numeric', 'gt:0'],
            'availability_override' => ['nullable', 'boolean'],
            'availability_override_reason' => ['nullable', 'string', 'max:1000'],
        ], $this->posStaffSplitAmountValidationRules()));

        // The cart is already bound to one authorized operational Branch. Resolve
        // it before validating service/staff eligibility and carry that same
        // Branch through checkout into Booking and Order parents.
        $cart = $this->resolveCart((int) $request->user()->id);
        $transactionBranch = StoreLocation::query()->findOrFail((int) $cart->store_location_id);

        $mainServicePayload = collect($validated['main_service_items'] ?? [])->map(fn (array $item) => [
            'booking_service_id' => (int) ($item['booking_service_id'] ?? 0),
            'selected_option_ids' => collect($item['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all(),
            'selected_option_quantities' => (array) ($item['selected_option_quantities'] ?? []),
            'staff_splits' => collect($item['staff_splits'] ?? [])->values()->all(),
            'addon_staff_splits' => collect($item['addon_staff_splits'] ?? [])->mapWithKeys(fn ($splits, $id) => [(int) $id => collect($splits)->values()->all()])->all(),
            'addon_price_overrides' => collect($item['addon_price_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
            'addon_line_total_overrides' => collect($item['addon_line_total_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
        ])->filter(fn (array $item) => $item['booking_service_id'] > 0)->values();
        if ($mainServicePayload->isEmpty()) {
            $mainServicePayload = collect([[
                'booking_service_id' => (int) $validated['booking_service_id'],
                'selected_option_ids' => collect($validated['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all(),
                'selected_option_quantities' => (array) ($validated['selected_option_quantities'] ?? []),
                'staff_splits' => collect($validated['staff_splits'] ?? [])->values()->all(),
                'addon_staff_splits' => collect($validated['addon_staff_splits'] ?? [])->mapWithKeys(fn ($splits, $id) => [(int) $id => collect($splits)->values()->all()])->all(),
                'addon_price_overrides' => [],
                'addon_line_total_overrides' => [],
            ]]);
        }
        if ($mainServicePayload->count() !== $mainServicePayload->pluck('booking_service_id')->unique()->count()) {
            return $this->respondError(__('Duplicate main services are not allowed in the same booking.'), 422);
        }

        $serviceIds = $mainServicePayload->pluck('booking_service_id')->unique()->values();
        $servicesById = BookingService::query()->with('allowedStaffs:id')->where('is_active', true)->whereIn('id', $serviceIds->all())->get()->keyBy('id');
        if ($servicesById->contains(fn (BookingService $candidate) => ! $candidate->isAvailableAt((int) $transactionBranch->id))) {
            throw ValidationException::withMessages(['booking_service_id' => __('One or more selected services are not available at this Branch.')]);
        }
        $service = $servicesById->get((int) $mainServicePayload[0]['booking_service_id']);
        if (! $service) {
            return $this->respondError(__('Main service is unavailable.'), 422);
        }

        $customer = null;
        $guestName = null;
        $guestPhone = null;
        $guestEmail = null;

        if (! empty($validated['customer_id'])) {
            $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
        } else {
            $guestName = trim((string) ($validated['guest_name'] ?? ''));
            $guestPhone = trim((string) ($validated['guest_phone'] ?? ''));
            $guestEmail = trim((string) ($validated['guest_email'] ?? ''));

            if ($guestName === '' && $guestPhone === '' && $guestEmail === '') {
                $guestName = 'UNKNOWN';
            }

            if ($guestPhone !== '' && ! preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                return $this->respondError(__('Please enter a valid guest phone number (8-15 digits, optional + prefix).'), 422);
            }

            $guestEmail = $guestEmail !== '' ? Str::lower($guestEmail) : null;
            $guestPhone = $guestPhone !== '' ? $guestPhone : null;
        }
        $staff = Staff::query()->findOrFail((int) $validated['assigned_staff_id']);

        if (! (bool) ($staff->is_active ?? true)) {
            return $this->respondError(__('Selected staff is inactive.'), 422, ['reason_code' => 'staff_inactive']);
        }
        if (! $staff->worksAt((int) $transactionBranch->id)) {
            throw ValidationException::withMessages(['assigned_staff_id' => __('Selected staff does not work at this Branch.')]);
        }

        if (! $service->isStaffAllowed((int) $staff->id, (int) $transactionBranch->id)) {
            return $this->respondError(__('Selected staff is not allowed for this service.'), 422);
        }
        $qty = max(1, (int) ($validated['qty'] ?? 1));

        $startAt = Carbon::parse((string) $validated['start_at']);

        $mainItems = $mainServicePayload->map(function (array $item) use ($servicesById) {
            $service = $servicesById->get((int) $item['booking_service_id']);
            if (! $service) {
                throw ValidationException::withMessages([
                    'main_service_items' => __('Main service is unavailable.'),
                ]);
            }

            $itemStaffSplits = collect($item['staff_splits'] ?? [])->values()->all();
            $addonStaffSplits = (array) ($item['addon_staff_splits'] ?? []);
            $selectedOptionIds = collect($item['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
            $addonBundle = $this->buildPosMainServiceAddonBundle(
                $service,
                $selectedOptionIds->all(),
                (array) ($item['selected_option_quantities'] ?? []),
                $addonStaffSplits,
                (array) ($item['addon_price_overrides'] ?? []),
                (array) ($item['addon_line_total_overrides'] ?? []),
            );

            return [
                'service' => $service,
                'selected_option_ids' => $selectedOptionIds->all(),
                'addon_duration_min' => $addonBundle['addon_duration_min'],
                'addon_price' => $addonBundle['addon_price'],
                'addon_items' => $addonBundle['addon_items'],
                'staff_splits' => $itemStaffSplits,
                'duration_min' => max(0, (int) ($service->duration_min ?? 0)) + $addonBundle['addon_duration_min'],
            ];
        })->values();

        $addonDurationMin = (int) $mainItems->sum('addon_duration_min');
        $addonPrice = round((float) $mainItems->sum('addon_price'), 2);
        $addonItems = $mainItems->flatMap(function (array $item, int $index) {
            $service = $item['service'];
            $main = [
                'item_kind' => 'main_service',
                'id' => 'main_service_' . ($index + 1),
                'name' => (string) ($service->name ?? 'Service'),
                'cn_name' => $service->cn_name ?? null,
                'extra_duration_min' => max(0, (int) ($service->duration_min ?? 0)),
                'extra_price' => round(max(0, (float) ($service->price ?? $service->service_price ?? 0)), 2),
                'linked_booking_service_id' => (int) $service->id,
                'is_original' => $index === 0,
                'addon_items' => $item['addon_items'],
                'staff_splits' => $item['staff_splits'] ?? [],
            ];
            return [$main, ...$item['addon_items']];
        })->values()->all();
        $selectedOptionIds = $mainItems->flatMap(fn (array $item) => $item['selected_option_ids'])->unique()->values();
        $totalDurationMin = (int) $mainItems->sum('duration_min');
        $endAt = $startAt->copy()->addMinutes($totalDurationMin);
        $bufferMin = (int) ($service->buffer_min ?? 0);

        if ($this->posAvailabilityVerifyHolidayOnly()) {
            $leaveBlock = $this->assertPosWriteLeaveOnlyAllowed($staff, $startAt, $endAt, $bufferMin, null, null, (int) $transactionBranch->id);
            if ($leaveBlock) {
                return $leaveBlock;
            }
        } else {
            $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics((int) $staff->id, $startAt, $endAt, (int) $transactionBranch->id);
            $scheduleFailureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
            if (! (bool) ($scheduleDiagnostics['is_available'] ?? false)
                && ! $this->posScheduleFailureAllowsOverride($scheduleFailureReason, (bool) $request->boolean('availability_override'))) {
                return $this->respondPosScheduleFailure($scheduleFailureReason ?: 'staff_unavailable', $staff, $startAt, $endAt, $scheduleDiagnostics);
            }

            $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                (int) $staff->id,
                $startAt,
                $endAt,
                $bufferMin,
                null,
                null,
                BookingAvailabilityService::SCOPE_CRM,
                [],
                [],
                (int) $transactionBranch->id,
            );
            if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                return $this->respondPosAvailabilityError($conflictDiagnostics);
            }
        }


        $splits = collect($validated['staff_splits'] ?? [
            ['staff_id' => (int) $staff->id, 'share_percent' => 100],
        ])->values();

        $serviceLineTotal = round(max(0, (float) ($service->price ?? $service->service_price ?? 0) + $addonPrice), 2);
        $normalizedResult = app(StaffSplitNormalizer::class)->normalize($splits->all(), $serviceLineTotal);
        if ($normalizedResult['error']) {
            return $this->respondError((string) $normalizedResult['error'], 422);
        }

        $staffIds = collect($normalizedResult['splits'])->pluck('staff_id')->map(fn ($id) => (int) $id)->unique()->values();

        foreach ($staffIds as $splitStaffId) {
            if (! Staff::query()->findOrFail((int) $splitStaffId)->worksAt((int) $transactionBranch->id)) {
                throw ValidationException::withMessages(['staff_splits' => __('Selected staff split contains staff outside this Branch.')]);
            }
            if (! $service->isStaffAllowed((int) $splitStaffId, (int) $transactionBranch->id)) {
                return $this->respondError(__('Selected staff split contains staff not allowed for this service.'), 422);
            }
        }
        $staffCommissionRates = DB::table('staffs')
            ->whereIn('id', $staffIds)
            ->pluck('service_commission_rate', 'id')
            ->map(fn ($rate) => (float) $rate)
            ->all();

        $normalizedSplits = collect($normalizedResult['splits'])->map(fn (array $split) => [
            'staff_id' => (int) $split['staff_id'],
            'share_percent' => (int) $split['share_percent'],
            'share_amount' => $split['share_amount'] ?? null,
            'service_commission_rate_snapshot' => (float) ($staffCommissionRates[(int) $split['staff_id']] ?? 0),
        ])->values()->all();
        $addonItems = collect($addonItems)
            ->map(function (array $item) use ($normalizedSplits): array {
                if (strtolower((string) ($item['item_kind'] ?? '')) === 'main_service') {
                    $item['staff_splits'] = collect($item['staff_splits'] ?? [])
                        ->filter(fn ($split) => is_array($split))
                        ->values()
                        ->all();
                    if (empty($item['staff_splits'])) {
                        $item['staff_splits'] = $normalizedSplits;
                    }
                }

                return $item;
            })
            ->values()
            ->all();

        $primaryStaffId = (int) ($normalizedSplits[0]['staff_id'] ?? $staff->id);
        $primaryCommissionRate = (float) ($staffCommissionRates[$primaryStaffId] ?? $staff->service_commission_rate ?? 0);

        $item = PosCartServiceItem::query()->create([
            'pos_cart_id' => $cart->id,
            'booking_service_id' => $service->id,
            'customer_id' => $customer?->id,
            'guest_name' => $guestName,
            'guest_phone' => $guestPhone,
            'guest_email' => $guestEmail,
            'service_name_snapshot' => $service->name,
            'price_snapshot' => (float) ($service->price ?? $service->service_price ?? 0),
            'qty' => $qty,
            'assigned_staff_id' => $primaryStaffId,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'addon_duration_min' => $addonDurationMin,
            'addon_price' => $addonPrice,
            'selected_option_ids' => $selectedOptionIds->all(),
            'addon_items_json' => $addonItems,
            'notes' => $validated['notes'] ?? null,
            'staff_splits' => $normalizedSplits,
            'commission_rate_used' => $primaryCommissionRate,
        ]);

        return $this->respond([
            'item' => $item->load(['bookingService:id,name,cn_name', 'assignedStaff:id,name']),
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ], __('Booking service added to POS cart.'));
    }

    /**
     * Validate checkout customer context without changing booking-line identity.
     *
     * The checkout member is persisted on the Order by checkout(). Booking
     * service rows retain the member/guest identity chosen when each line was
     * added; only an explicit booking customer edit may change that identity.
     */
    public function syncCustomerContext(Request $request)
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:member,guest'],
            'member_id' => ['nullable', 'integer', 'exists:customers,id'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'guest_phone' => ['nullable', 'string', 'max:32'],
            'guest_email' => ['nullable', 'string', 'email', 'max:255'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id)
            ->load(['serviceItems', 'packageItems']);

        if ($cart->serviceItems->isEmpty() && $cart->packageItems->isEmpty()) {
            return $this->respond([
                'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
            ]);
        }

        if (($validated['mode'] ?? '') === 'guest') {
            if ($cart->packageItems->isNotEmpty()) {
                return $this->respondError(__('Guest checkout cannot be used when a service package is in the cart. Assign a member first.'), 422);
            }

            $guestName = trim((string) ($validated['guest_name'] ?? ''));
            $guestPhone = trim((string) ($validated['guest_phone'] ?? ''));
            $guestEmail = trim((string) ($validated['guest_email'] ?? ''));

            if ($guestName === '' && $guestPhone === '' && $guestEmail === '') {
                $guestName = 'UNKNOWN';
            }

            $isUnknownGuest = str_starts_with(strtoupper($guestName), 'UNKNOWN');

            if (! $isUnknownGuest && $guestName === '') {
                return $this->respondError(__('Guest name is required.'), 422);
            }

            if ($guestPhone !== '' && ! preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                return $this->respondError(__('Please enter a valid guest phone number (8-15 digits, optional + prefix).'), 422);
            }

        } else {
            $memberId = (int) ($validated['member_id'] ?? 0);
            if ($memberId <= 0) {
                return $this->respondError(__('member_id is required for member mode.'), 422);
            }

            Customer::query()->findOrFail($memberId);

        }

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ], __('Checkout customer context validated.'));
    }

    public function bookService(Request $request, BookingAvailabilityService $availabilityService)
    {
        $validated = $request->validate([
            'store_location_id' => ['required', 'integer', 'exists:store_locations,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'assigned_staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'start_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $transactionBranch = app(StoreLocationAccessService::class)
            ->authorizeStoreLocation($request->user(), (int) $validated['store_location_id'], false);
        if (! $transactionBranch->is_booking_available || ! $transactionBranch->is_pos_available) {
            throw ValidationException::withMessages(['store_location_id' => __('The selected Branch is not available for booking and POS operations.')]);
        }

        $service = BookingService::query()->with('allowedStaffs:id')->where('is_active', true)->findOrFail((int) $validated['booking_service_id']);
        $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
        $staff = Staff::query()->findOrFail((int) $validated['assigned_staff_id']);

        if (! $service->isAvailableAt((int) $transactionBranch->id)) {
            throw ValidationException::withMessages(['booking_service_id' => __('Selected service is not available at this Branch.')]);
        }
        if (! $staff->worksAt((int) $transactionBranch->id)) {
            throw ValidationException::withMessages(['assigned_staff_id' => __('Selected staff does not work at this Branch.')]);
        }

        if (! $service->isStaffAllowed((int) $staff->id, (int) $transactionBranch->id)) {
            return $this->respondError(__('Selected staff is not allowed for this service.'), 422);
        }

        $startAt = Carbon::parse((string) $validated['start_at']);
        $endAt = $startAt->copy()->addMinutes((int) $service->duration_min);

        if (! $availabilityService->isWithinStaffAvailability((int) $staff->id, $startAt, $endAt, (int) $transactionBranch->id)
            || $availabilityService->hasConflict(
                (int) $staff->id,
                $startAt,
                $endAt,
                (int) $service->buffer_min,
                null,
                null,
                BookingAvailabilityService::SCOPE_CRM,
                [],
                [],
                (int) $transactionBranch->id,
            )) {
            return $this->respondError(__('Selected slot is no longer available.'), 409);
        }

        $booking = Booking::query()->create([
            'store_location_id' => (int) $transactionBranch->id,
            'booking_code' => 'BK-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
            'source' => 'STAFF',
            'customer_id' => $customer->id,
            'staff_id' => $staff->id,
            'service_id' => $service->id,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'buffer_min' => (int) $service->buffer_min,
            'status' => 'CONFIRMED',
            'deposit_amount' => (float) ($service->deposit_amount ?? 0),
            'payment_status' => 'UNPAID',
            'created_by_staff_id' => (int) ($request->user()?->staff_id ?? 0) ?: null,
            'notes' => $validated['notes'] ?? null,
        ]);

        return $this->respond([
            'booking' => $booking->load(['service', 'staff', 'customer', 'storeLocation']),
        ], __('Booking created successfully.'));
    }

    /**
     * Directly create POS appointment, optionally collecting a deposit receipt/order.
     * Used by POS Appointments "Create Appointment" modal.
     */
    public function createAppointment(Request $request, OrderPaymentService $orderPaymentService)
    {
        $this->mergeJsonPayload($request);

        $validated = $request->validate(array_merge([
            'booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'store_location_id' => ['required', 'integer', 'exists:store_locations,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'guest_phone' => ['nullable', 'string', 'max:32'],
            'guest_email' => ['nullable', 'string', 'email', 'max:255'],
            'start_at' => ['required', 'date'],
            'assigned_staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'selected_option_ids' => ['nullable', 'array'],
            'selected_option_ids.*' => ['integer', 'exists:booking_service_question_options,id'],
            'selected_option_quantities' => ['nullable', 'array'],
            'selected_option_quantities.*' => ['integer', 'min:1', 'max:99'],
            'main_service_items' => ['nullable', 'array', 'min:1'],
            'main_service_items.*.booking_service_id' => ['required', 'integer', 'exists:booking_services,id'],
            'main_service_items.*.selected_option_ids' => ['nullable', 'array'],
            'main_service_items.*.selected_option_ids.*' => ['integer', 'exists:booking_service_question_options,id'],
            'main_service_items.*.selected_option_quantities' => ['nullable', 'array'],
            'main_service_items.*.selected_option_quantities.*' => ['integer', 'min:1', 'max:99'],
            'main_service_items.*.staff_splits' => ['nullable', 'array'],
            'main_service_items.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'main_service_items.*.addon_staff_splits' => ['nullable', 'array'],
            'main_service_items.*.addon_staff_splits.*' => ['array'],
            'main_service_items.*.addon_staff_splits.*.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'main_service_items.*.addon_staff_splits.*.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'main_service_items.*.addon_price_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_price_overrides.*' => ['numeric', 'min:0'],
            'main_service_items.*.addon_line_total_overrides' => ['nullable', 'array'],
            'main_service_items.*.addon_line_total_overrides.*' => ['numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'staff_splits' => ['nullable', 'array'],
            'staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'deposit_payments' => ['nullable', 'array'],
            'deposit_payments.*.method' => ['required_with:deposit_payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'deposit_payments.*.amount' => ['required_with:deposit_payments', 'numeric', 'gt:0'],
            'deposit_qr_payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'availability_override' => ['nullable', 'boolean'],
            'availability_override_reason' => ['nullable', 'string', 'max:1000'],
        ], $this->posStaffSplitAmountValidationRules()));
        $transactionBranch = app(StoreLocationAccessService::class)
            ->authorizeStoreLocation($request->user(), (int) $validated['store_location_id'], false);
        if (! $transactionBranch->is_booking_available || ! $transactionBranch->is_pos_available) {
            throw ValidationException::withMessages(['store_location_id' => __('The selected Branch is not available for booking and POS operations.')]);
        }


        $mainServicePayload = collect($validated['main_service_items'] ?? [])->map(fn (array $item) => [
            'booking_service_id' => (int) ($item['booking_service_id'] ?? 0),
            'selected_option_ids' => collect($item['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all(),
            'selected_option_quantities' => (array) ($item['selected_option_quantities'] ?? []),
            'staff_splits' => collect($item['staff_splits'] ?? [])->values()->all(),
            'addon_staff_splits' => collect($item['addon_staff_splits'] ?? [])->mapWithKeys(fn ($splits, $id) => [(int) $id => collect($splits)->values()->all()])->all(),
            'addon_price_overrides' => collect($item['addon_price_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
            'addon_line_total_overrides' => collect($item['addon_line_total_overrides'] ?? [])->mapWithKeys(fn ($price, $id) => [(int) $id => round(max(0, (float) $price), 2)])->all(),
        ])->filter(fn (array $item) => $item['booking_service_id'] > 0)->values();
        if ($mainServicePayload->isEmpty()) {
            $mainServicePayload = collect([[
                'booking_service_id' => (int) $validated['booking_service_id'],
                'selected_option_ids' => collect($validated['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all(),
                'selected_option_quantities' => (array) ($validated['selected_option_quantities'] ?? []),
                'staff_splits' => collect($validated['staff_splits'] ?? [])->values()->all(),
                'addon_staff_splits' => collect($validated['addon_staff_splits'] ?? [])->mapWithKeys(fn ($splits, $id) => [(int) $id => collect($splits)->values()->all()])->all(),
                'addon_price_overrides' => [],
                'addon_line_total_overrides' => [],
            ]]);
        }
        if ($mainServicePayload->count() !== $mainServicePayload->pluck('booking_service_id')->unique()->count()) {
            return $this->respondError(__('Duplicate main services are not allowed in the same booking.'), 422);
        }

        $serviceIds = $mainServicePayload->pluck('booking_service_id')->unique()->values();
        $servicesById = BookingService::query()->with('allowedStaffs:id')->where('is_active', true)->whereIn('id', $serviceIds->all())->get()->keyBy('id');
        if ($servicesById->contains(fn (BookingService $candidate) => ! $candidate->isAvailableAt((int) $transactionBranch->id))) {
            throw ValidationException::withMessages(['booking_service_id' => __('One or more selected services are not available at this Branch.')]);
        }
        $service = $servicesById->get((int) $mainServicePayload[0]['booking_service_id']);
        if (! $service) {
            return $this->respondError(__('Main service is unavailable.'), 422);
        }

        $customer = null;
        $guestName = null;
        $guestPhone = null;
        $guestEmail = null;

        if (! empty($validated['customer_id'])) {
            $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
        } else {
            $guestName = trim((string) ($validated['guest_name'] ?? ''));
            $guestPhone = trim((string) ($validated['guest_phone'] ?? ''));
            $guestEmail = trim((string) ($validated['guest_email'] ?? ''));

            if ($guestName === '' && $guestPhone === '' && $guestEmail === '') {
                $guestName = 'UNKNOWN';
            }

            if ($guestPhone !== '' && ! preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                return $this->respondError(__('Please enter a valid guest phone number (8-15 digits, optional + prefix).'), 422);
            }

            $guestEmail = $guestEmail !== '' ? Str::lower($guestEmail) : null;
            $guestPhone = $guestPhone !== '' ? $guestPhone : null;
        }

        $staff = Staff::query()->findOrFail((int) $validated['assigned_staff_id']);
        if (! (bool) ($staff->is_active ?? true)) {
            return $this->respondError(__('Selected staff is inactive.'), 422, ['reason_code' => 'staff_inactive']);
        }
        if (! $staff->worksAt((int) $transactionBranch->id)) {
            throw ValidationException::withMessages(['assigned_staff_id' => __('Selected staff does not work at this Branch.')]);
        }

        if (! $service->isStaffAllowed((int) $staff->id, (int) $transactionBranch->id)) {
            return $this->respondError(__('Selected staff is not allowed for this service.'), 422);
        }

        $mainItems = $mainServicePayload->map(function (array $item) use ($servicesById) {
            $service = $servicesById->get((int) $item['booking_service_id']);
            if (! $service) {
                throw ValidationException::withMessages([
                    'main_service_items' => __('Main service is unavailable.'),
                ]);
            }

            $itemStaffSplits = collect($item['staff_splits'] ?? [])->values()->all();
            $addonStaffSplits = (array) ($item['addon_staff_splits'] ?? []);
            $selectedOptionIds = collect($item['selected_option_ids'] ?? [])->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values();
            $addonBundle = $this->buildPosMainServiceAddonBundle(
                $service,
                $selectedOptionIds->all(),
                (array) ($item['selected_option_quantities'] ?? []),
                $addonStaffSplits,
                (array) ($item['addon_price_overrides'] ?? []),
                (array) ($item['addon_line_total_overrides'] ?? []),
            );

            return [
                'service' => $service,
                'selected_option_ids' => $selectedOptionIds->all(),
                'addon_duration_min' => $addonBundle['addon_duration_min'],
                'addon_price' => $addonBundle['addon_price'],
                'addon_items' => $addonBundle['addon_items'],
                'staff_splits' => $itemStaffSplits,
                'duration_min' => max(0, (int) ($service->duration_min ?? 0)) + $addonBundle['addon_duration_min'],
            ];
        })->values();

        $addonDurationMin = (int) $mainItems->sum('addon_duration_min');
        $addonPrice = round((float) $mainItems->sum('addon_price'), 2);
        $addonItems = $mainItems->flatMap(function (array $item, int $index) {
            $service = $item['service'];
            $main = [
                'item_kind' => 'main_service',
                'id' => 'main_service_' . ($index + 1),
                'name' => (string) ($service->name ?? 'Service'),
                'cn_name' => $service->cn_name ?? null,
                'extra_duration_min' => max(0, (int) ($service->duration_min ?? 0)),
                'extra_price' => round(max(0, (float) ($service->price ?? $service->service_price ?? 0)), 2),
                'linked_booking_service_id' => (int) $service->id,
                'is_original' => $index === 0,
                'addon_items' => $item['addon_items'],
                'staff_splits' => $item['staff_splits'] ?? [],
            ];
            return [$main, ...$item['addon_items']];
        })->values()->all();
        $selectedOptionIds = $mainItems->flatMap(fn (array $item) => $item['selected_option_ids'])->unique()->values();

        $startAt = Carbon::parse((string) $validated['start_at']);
        $totalDurationMin = (int) $mainItems->sum('duration_min');
        $endAt = $startAt->copy()->addMinutes($totalDurationMin);

        $bufferMin = (int) ($service->buffer_min ?? 0);

        if ($this->posAvailabilityVerifyHolidayOnly()) {
            $leaveBlock = $this->assertPosWriteLeaveOnlyAllowed($staff, $startAt, $endAt, $bufferMin, null, null, (int) $transactionBranch->id);
            if ($leaveBlock) {
                return $leaveBlock;
            }
            $scheduleOverride = $this->resolvePosScheduleOverride((int) $staff->id, $startAt, $endAt, ['failure_reason' => null], $request->user()?->id);
        } else {
            $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics((int) $staff->id, $startAt, $endAt, (int) $transactionBranch->id);
            $scheduleFailureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
            if (! (bool) ($scheduleDiagnostics['is_available'] ?? false)
                && ! $this->posScheduleFailureAllowsOverride($scheduleFailureReason, (bool) $request->boolean('availability_override'))) {
                return $this->respondPosScheduleFailure($scheduleFailureReason ?: 'staff_unavailable', $staff, $startAt, $endAt, $scheduleDiagnostics);
            }

            $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                (int) $staff->id,
                $startAt,
                $endAt,
                $bufferMin,
                null,
                null,
                BookingAvailabilityService::SCOPE_CRM,
                [],
                [],
                (int) $transactionBranch->id,
            );
            if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                return $this->respondPosAvailabilityError($conflictDiagnostics);
            }

            $scheduleOverride = $this->resolvePosScheduleOverride((int) $staff->id, $startAt, $endAt, $scheduleDiagnostics, $request->user()?->id);
        }

        $splits = collect($validated['staff_splits'] ?? [
            ['staff_id' => (int) $staff->id, 'share_percent' => 100],
        ])->values();

        $bookingLineTotal = round(max(0, (float) ($service->service_price ?? $service->price ?? 0) + $addonPrice), 2);
        $normalizedResult = app(StaffSplitNormalizer::class)->normalize($splits->all(), $bookingLineTotal);
        if ($normalizedResult['error']) {
            return $this->respondError((string) $normalizedResult['error'], 422);
        }

        $staffIds = collect($normalizedResult['splits'])->pluck('staff_id')->map(fn ($id) => (int) $id)->unique()->values();
        foreach ($staffIds as $splitStaffId) {
            if (! Staff::query()->findOrFail((int) $splitStaffId)->worksAt((int) $transactionBranch->id)) {
                throw ValidationException::withMessages(['staff_splits' => __('Selected staff split contains staff outside this Branch.')]);
            }
            if (! $service->isStaffAllowed((int) $splitStaffId, (int) $transactionBranch->id)) {
                return $this->respondError(__('Selected staff split contains staff not allowed for this service.'), 422);
            }
        }

        $staffCommissionRates = DB::table('staffs')
            ->whereIn('id', $staffIds)
            ->pluck('service_commission_rate', 'id')
            ->map(fn ($rate) => (float) $rate)
            ->all();

        $normalizedSplits = collect($normalizedResult['splits'])->map(fn (array $split) => [
            'staff_id' => (int) $split['staff_id'],
            'share_percent' => (int) $split['share_percent'],
            'share_amount' => $split['share_amount'] ?? null,
            'service_commission_rate_snapshot' => (float) ($staffCommissionRates[(int) $split['staff_id']] ?? 0),
        ])->values()->all();
        $addonItems = collect($addonItems)
            ->map(function (array $item) use ($normalizedSplits): array {
                if (strtolower((string) ($item['item_kind'] ?? '')) === 'main_service') {
                    $item['staff_splits'] = collect($item['staff_splits'] ?? [])
                        ->filter(fn ($split) => is_array($split))
                        ->values()
                        ->all();
                    if (empty($item['staff_splits'])) {
                        $item['staff_splits'] = $normalizedSplits;
                    }
                }

                return $item;
            })
            ->values()
            ->all();

        $primaryStaffId = (int) ($normalizedSplits[0]['staff_id'] ?? $staff->id);
        $depositAmount = round(max(0, (float) ($validated['deposit_amount'] ?? 0)), 2);
        $depositPayments = $depositAmount > 0 ? $this->resolveDepositPaymentRows($validated, $depositAmount) : [];

        [$booking, $depositOrder, $depositReceiptUrl] = DB::transaction(function () use (
            $request,
            $orderPaymentService,
            $service,
            $customer,
            $guestName,
            $guestPhone,
            $guestEmail,
            $primaryStaffId,
            $startAt,
            $endAt,
            $bufferMin,
            $addonDurationMin,
            $addonPrice,
            $addonItems,
            $normalizedSplits,
            $validated,
            $depositAmount,
            $depositPayments,
            $scheduleOverride,
            $mainItems,
            $staffCommissionRates,
            $transactionBranch,
        ) {
            $booking = Booking::query()->create([
                'store_location_id' => $transactionBranch->id,
                'booking_code' => 'BK-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                'source' => 'STAFF',
                'customer_id' => $customer?->id,
                'guest_name' => $customer ? null : ($guestName !== '' ? $guestName : 'UNKNOWN'),
                'guest_phone' => $customer ? null : $guestPhone,
                'guest_email' => $customer ? null : $guestEmail,
                'staff_id' => $primaryStaffId,
                'service_id' => $service->id,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'buffer_min' => $bufferMin,
                'status' => 'CONFIRMED',
                'deposit_amount' => $depositAmount,
                'addon_duration_min' => $addonDurationMin,
                'addon_price' => $addonPrice,
                'addon_items_json' => $addonItems,
                'payment_status' => $depositAmount > 0 ? 'PARTIAL' : 'UNPAID',
                'created_by_staff_id' => (int) ($request->user()?->staff_id ?? 0) ?: null,
                'notes' => $validated['notes'] ?? null,
                ...$scheduleOverride,
            ]);
            $this->recordScheduleOverrideAudit($booking, $scheduleOverride, $request);

            $depositProofPath = $request->hasFile('deposit_qr_payment_proof')
                ? $request->file('deposit_qr_payment_proof')->store('booking-payment-proofs', 'public')
                : null;

            foreach ($depositPayments as $paymentRow) {
                BookingPayment::query()->create([
                    'booking_id' => (int) $booking->id,
                    'provider' => (string) $paymentRow['method'],
                    'ref' => null,
                    'amount' => round((float) $paymentRow['amount'], 2),
                    'status' => 'PAID',
                    'raw_response' => array_filter([
                        'source' => 'pos_create_appointment_deposit',
                        'payment_method' => (string) $paymentRow['method'],
                        'proof_path' => (string) $paymentRow['method'] === 'qrpay' ? $depositProofPath : null,
                    ]),
                ]);
            }

            $depositOrder = null;
            $depositReceiptUrl = null;
            if ($depositAmount > 0) {
                $depositOrder = Order::query()->create([
                    'store_location_id' => $booking->store_location_id,
                    'order_number' => $this->generateOrderNumber(),
                    'customer_id' => $customer?->id ? (int) $customer->id : null,
                    'created_by_user_id' => (int) $request->user()->id,
                    'status' => 'completed',
                    'payment_status' => 'paid',
                    'payment_method' => $this->orderPaymentMethodForRows($depositPayments),
                    'payment_provider' => 'manual',
                    'subtotal' => $depositAmount,
                    'discount_total' => 0,
                    'shipping_fee' => 0,
                    'grand_total' => $depositAmount,
                    'pickup_or_shipping' => 'in_store',
                    'pickup_store_id' => null,
                    'billing_name' => $customer ? null : ($guestName !== '' ? $guestName : 'UNKNOWN'),
                    'billing_phone' => $customer ? null : $guestPhone,
                    'payment_meta' => $customer ? null : array_filter(['pos_billing_email' => $guestEmail]),
                    'placed_at' => now(),
                    'paid_at' => now(),
                    'completed_at' => now(),
                    'notes' => 'POS create appointment deposit by staff #' . $request->user()->id . ' | booking_id=' . $booking->id . ' | booking_deposit=' . number_format($depositAmount, 2, '.', ''),
                ]);

                $serviceLineTotal = round(max(0, (float) ($service->service_price ?? $service->price ?? 0)), 2);
                $commissionRate = (float) ($normalizedSplits[0]['service_commission_rate_snapshot'] ?? 0);
                OrderServiceItem::query()->create([
                    'order_id' => (int) $depositOrder->id,
                    'booking_id' => (int) $booking->id,
                    'booking_service_id' => (int) $booking->service_id,
                    'customer_id' => $customer?->id ? (int) $customer->id : null,
                    'service_name_snapshot' => (string) ($service->name ?: 'Service'),
                    'price_snapshot' => $serviceLineTotal,
                    'qty' => 1,
                    'line_total' => $serviceLineTotal,
                    'assigned_staff_id' => $primaryStaffId,
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'notes' => $validated['notes'] ?? null,
                    'staff_splits' => $normalizedSplits,
                    'commission_rate_used' => $commissionRate,
                    'commission_amount' => round($serviceLineTotal * $commissionRate, 2),
                    'item_type' => 'service',
                ]);

                $persistDepositLineSplits = function (OrderItem $orderItem, array $splits, float $amountBasis, string $lineRefId) use ($staffCommissionRates): void {
                    $normalized = app(StaffSplitNormalizer::class)->normalizeIncoming($splits, $amountBasis);
                    if ($normalized['error']) {
                        abort(422, $normalized['error']);
                    }
                    $rows = collect($normalized['splits'] ?? [])
                        ->map(fn (array $split) => [
                            'order_item_id' => (int) $orderItem->id,
                            'line_type' => 'booking_deposit',
                            'line_ref_id' => $lineRefId,
                            'staff_id' => (int) ($split['staff_id'] ?? 0),
                            'share_percent' => (int) ($split['share_percent'] ?? 0),
                            'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                            'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                            'amount_basis' => round(max(0, $amountBasis), 2),
                            'commission_rate_snapshot' => (float) ($staffCommissionRates[(int) ($split['staff_id'] ?? 0)] ?? 0),
                            'snapshot' => json_encode([
                                'booking_id' => (int) $orderItem->booking_id,
                                'booking_service_id' => (int) $orderItem->booking_service_id,
                                'source' => 'pos_create_appointment_deposit',
                            ]),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ])
                        ->filter(fn (array $row) => $row['staff_id'] > 0 && ($row['share_percent'] > 0 || ($row['share_amount'] ?? 0) > 0))
                        ->values()
                        ->all();

                    if (! empty($rows)) {
                        DB::table('order_item_staff_splits')->insert($rows);
                    }
                };

                $primaryMainItem = $mainItems->first();
                if ($primaryMainItem) {
                    $lineService = $primaryMainItem['service'];
                    $lineSplits = collect($primaryMainItem['staff_splits'] ?? [])
                        ->filter(fn ($split) => is_array($split))
                        ->values()
                        ->all();
                    if (empty($lineSplits)) {
                        $lineSplits = $normalizedSplits;
                    }

                    $depositOrderItem = OrderItem::query()->create([
                        'order_id' => (int) $depositOrder->id,
                        'line_type' => 'booking_deposit',
                        'product_id' => null,
                        'product_name_snapshot' => 'Booking Deposit - ' . (string) ($lineService->name ?: 'Service'),
                        'display_name_snapshot' => 'Booking Deposit - ' . (string) ($lineService->name ?: 'Service'),
                        'quantity' => 1,
                        'price_snapshot' => $depositAmount,
                        'unit_price_snapshot' => $depositAmount,
                        'line_total' => $depositAmount,
                        'line_total_snapshot' => $depositAmount,
                        'effective_unit_price' => $depositAmount,
                        'effective_line_total' => $depositAmount,
                        'line_total_after_discount' => $depositAmount,
                        'locked' => true,
                        'booking_id' => (int) $booking->id,
                        'booking_service_id' => (int) $lineService->id,
                    ]);

                    $persistDepositLineSplits($depositOrderItem, $lineSplits, $depositAmount, (string) $lineService->id);
                }

                $this->replaceOrderPayments($depositOrder, $depositPayments, 'pos_create_appointment_deposit');
                $this->settleCustomerBalancePayment($depositOrder, $booking->customer_id ? (int) $booking->customer_id : null, $depositPayments, (int) $request->user()->id);

                if ($depositProofPath) {
                    OrderUpload::query()->create([
                        'order_id' => (int) $depositOrder->id,
                        'type' => 'payment_slip',
                        'file_path' => $depositProofPath,
                        'note' => 'POS create appointment deposit QRPay proof',
                        'status' => 'approved',
                    ]);
                }

                $orderPaymentService->handlePaid($depositOrder);
                $depositReceiptUrl = $this->buildReceiptUrl($depositOrder, $request);
            }

            DB::table('booking_service_staff_splits')->insert(
                collect($normalizedSplits)
                    ->map(fn (array $split) => [
                        'booking_id' => (int) $booking->id,
                        'staff_id' => (int) ($split['staff_id'] ?? 0),
                        'split_percent' => (int) ($split['share_percent'] ?? 0),
                        'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                        'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                        'service_commission_rate_snapshot' => (float) ($split['service_commission_rate_snapshot'] ?? 0),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ])
                    ->filter(fn (array $row) => $row['staff_id'] > 0)
                    ->values()
                    ->all()
            );

            return [$booking, $depositOrder, $depositReceiptUrl];
        });

        $response = [
            'id' => (int) $booking->id,
            'booking_id' => (int) $booking->id,
            'booking_code' => (string) ($booking->booking_code ?? ''),
            'status' => (string) $booking->status,
        ];

        if ($depositOrder) {
            $response['order_id'] = (int) $depositOrder->id;
            $response['order_number'] = (string) $depositOrder->order_number;
            $response['receipt_public_url'] = $depositReceiptUrl;
            $response['order'] = [
                'id' => (int) $depositOrder->id,
                'order_number' => (string) $depositOrder->order_number,
                'grand_total' => (float) $depositOrder->grand_total,
                'payment_method' => (string) $depositOrder->payment_method,
            ];
        }

        return $this->respond($response, __('Appointment created successfully.'));
    }

    public function addPackageToCart(Request $request)
    {
        $validated = $request->validate([
            'service_package_id' => ['required', 'integer', 'exists:service_packages,id'],
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'qty' => ['nullable', 'integer', 'min:1', 'max:10'],
        ]);

        $package = ServicePackage::query()->where('is_active', true)->findOrFail((int) $validated['service_package_id']);
        $customer = Customer::query()->findOrFail((int) $validated['customer_id']);
        $qty = (int) ($validated['qty'] ?? 1);
        $cart = $this->resolveCart((int) $request->user()->id)->load([
            'appointmentSettlementItems.booking:id,customer_id,guest_email',
            'packageItems:id,customer_id',
        ]);
        // If settlement exists in cart, all lines must belong to the same member.
        if ($cart->appointmentSettlementItems->isNotEmpty()) {
            $guestSettlementExists = $cart->appointmentSettlementItems->contains(function (PosCartAppointmentSettlementItem $row) {
                return empty($row->booking?->customer_id) && trim((string) ($row->booking?->guest_email ?? '')) !== '';
            });
            if ($guestSettlementExists) {
                return $this->respondError(__('Cannot add service package when cart has guest settlement. Remove settlement to continue.'), 422);
            }

            $settlementCustomerIds = $cart->appointmentSettlementItems
                ->map(fn (PosCartAppointmentSettlementItem $row) => (int) ($row->booking?->customer_id ?? 0))
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values();

            if ($settlementCustomerIds->count() !== 1) {
                return $this->respondError(__('All appointment settlement items in one cart must belong to the same member.'), 422);
            }

            $lockedCustomerId = (int) $settlementCustomerIds->first();
            if ($lockedCustomerId > 0 && (int) $customer->id !== $lockedCustomerId) {
                return $this->respondError(__('Settlement is already in cart. Remove settlement to change member before adding a package.'), 422);
            }
        }

        // If other package lines exist, enforce single-member as well.
        $existingPackageCustomerIds = $cart->packageItems
            ->map(fn (PosCartPackageItem $row) => (int) ($row->customer_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();
        if ($existingPackageCustomerIds->count() > 0) {
            if ($existingPackageCustomerIds->count() !== 1) {
                return $this->respondError(__('All service packages in one cart must belong to the same member.'), 422);
            }
            $lockedPackageCustomerId = (int) $existingPackageCustomerIds->first();
            if ($lockedPackageCustomerId > 0 && (int) $customer->id !== $lockedPackageCustomerId) {
                return $this->respondError(__('This cart already has a different member for service packages. Remove package items to change member.'), 422);
            }
        }

        $packagePrice = (float) ($package->selling_price ?? 0);

        $item = PosCartPackageItem::query()->firstOrNew([
            'pos_cart_id' => $cart->id,
            'service_package_id' => $package->id,
        ]);

        $item->qty = min(10, (int) ($item->exists ? $item->qty : 0) + $qty);
        $item->customer_id = (int) $customer->id;
        $item->price_snapshot = $packagePrice;
        $item->package_name_snapshot = (string) $package->name;
        $item->staff_splits = [];
        $item->save();

        return $this->respond([
            'item' => $item->load(['servicePackage:id,name,selling_price', 'customer:id,name']),
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.customer:id,name',
                'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
                'appointmentSettlementItems.booking.staff:id,name',
            ])),
        ], __('Package added to POS cart.'));
    }

    public function addAppointmentSettlementToCart(Request $request)
    {
        $validated = $request->validate([
            'booking_id' => ['required', 'integer', 'exists:bookings,id'],
        ]);

        $booking = Booking::query()->with([
            'customer:id,name',
            'service:id,name,cn_name,service_price,price,service_type',
            'staff:id,name',
        ])->findOrFail((int) $validated['booking_id']);
        if ((string) $booking->status !== 'COMPLETED') {
            return $this->respondError(__('Only COMPLETED appointments can be settled from POS cart.'), 422);
        }

        $settlementSummary = $this->resolveAppointmentFinancialSummary($booking);
        $balanceDue = (float) ($settlementSummary['balance_due'] ?? 0);
        $hasUnfinalizedRangePricing = $this->appointmentSummaryHasUnfinalizedRangePricing($settlementSummary);
        if ($balanceDue <= 0.0001 && ! $hasUnfinalizedRangePricing) {
            if ($this->appointmentVisitCheckoutFinalized((int) $booking->id)) {
                return $this->respondError(__('No balance due for this appointment settlement.'), 422);
            }
        }

        $hasMember = !empty($booking->customer_id);
        $guestName = trim((string) ($booking->guest_name ?? ''));
        $guestPhone = trim((string) ($booking->guest_phone ?? ''));
        $guestEmail = trim((string) ($booking->guest_email ?? ''));
        $isUnknownGuest = str_starts_with(strtoupper($guestName), 'UNKNOWN');
        if (! $hasMember && ! $isUnknownGuest && $guestName === '') {
            return $this->respondError(__('Settlement appointment must have a member or guest details.'), 422);
        }

        if ($isUnknownGuest) {
            $booking->customer_id = null;
            $booking->guest_name = 'UNKNOWN';
            $booking->guest_phone = null;
            $booking->guest_email = null;
            $booking->save();
            $guestPhone = '';
            $guestEmail = '';
        }

        $cart = $this->resolveCart((int) $request->user()->id)->load([
            'serviceItems',
            'packageItems:id,customer_id',
            'appointmentSettlementItems.booking:id,customer_id,guest_email',
        ]);
        if ($booking->store_location_id === null || (int) $booking->store_location_id !== (int) $cart->store_location_id) {
            throw ValidationException::withMessages([
                'store_location_id' => __('Appointment settlement must use the persisted Booking Branch.'),
            ]);
        }

        $existingMemberServiceCustomerIds = $cart->serviceItems
            ->map(fn (PosCartServiceItem $row) => (int) ($row->customer_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();
        $prospectiveMemberIds = $existingMemberServiceCustomerIds
            ->concat($cart->appointmentSettlementItems->map(fn (PosCartAppointmentSettlementItem $row) => $row->booking?->customer_id))
            ->push($booking->customer_id);
        if (PosSettlementCustomerIdentity::hasConflict($prospectiveMemberIds)) {
            return $this->respondError(__(PosSettlementCustomerIdentity::CONFLICT_MESSAGE), 422);
        }

        $existingPackageCustomerIds = $cart->packageItems
            ->map(fn (PosCartPackageItem $row) => (int) ($row->customer_id ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();
        if ($existingPackageCustomerIds->count() > 0) {
            if ($existingPackageCustomerIds->count() !== 1) {
                return $this->respondError(__('All service packages in one cart must belong to the same member.'), 422);
            }
            $lockedPackageCustomerId = (int) $existingPackageCustomerIds->first();
            if (! $hasMember) {
                return $this->respondError(__('Cannot add guest settlement while cart has service packages. Remove packages to continue.'), 422);
            }
            if ($lockedPackageCustomerId > 0 && $lockedPackageCustomerId !== (int) $booking->customer_id) {
                return $this->respondError(__('This settlement belongs to a different member. Remove current package item(s) to change member.'), 422);
            }
        }

        // Guest contact snapshots do not conflict. The authoritative rule is
        // solely that settlement bookings contain at most one non-null member.

        $item = PosCartAppointmentSettlementItem::query()->firstOrCreate([
            'pos_cart_id' => (int) $cart->id,
            'booking_id' => (int) $booking->id,
        ]);

        return $this->respond([
            'item' => $item,
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.customer:id,name',
                'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
                'appointmentSettlementItems.booking.staff:id,name',
            ])),
        ], __('Appointment settlement added to POS cart.'));
    }

    public function removeAppointmentSettlementCartItem(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->appointmentSettlementItems()->findOrFail($itemId);
        $item->delete();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.customer:id,name',
                'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
                'appointmentSettlementItems.booking.staff:id,name',
            ])),
        ], __('Appointment settlement removed from POS cart.'));
    }

    public function updatePackageCartItem(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'qty' => ['required', 'integer', 'min:1', 'max:10'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->packageItems()->findOrFail($itemId);
        $item->qty = (int) $validated['qty'];
        $item->save();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.customer:id,name',
                'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
                'appointmentSettlementItems.booking.staff:id,name',
            ])),
        ]);
    }

    public function removePackageCartItem(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->packageItems()->findOrFail($itemId);
        $item->delete();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load([
                'items.variant.product',
                'items.product',
                'serviceItems.bookingService',
                'serviceItems.assignedStaff',
                'serviceItems.customer:id,name',
                'packageItems.servicePackage',
                'packageItems.customer:id,name',
                'appointmentSettlementItems.booking.customer:id,name',
                'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
                'appointmentSettlementItems.booking.staff:id,name',
            ])),
        ]);
    }

    public function purchasePackage(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'service_package_id' => ['required', 'integer', 'exists:service_packages,id'],
            'source_ref_id' => ['nullable', 'integer'],
        ]);

        $package = ServicePackage::query()->with('items')->findOrFail((int) $validated['service_package_id']);

        $owned = $this->customerServicePackageService->purchase(
            (int) $validated['customer_id'],
            $package,
            'POS',
            isset($validated['source_ref_id']) ? (int) $validated['source_ref_id'] : null,
        );

        return $this->respond($owned, __('Package assigned successfully.'));
    }

    protected function addResolvedToCart(Request $request, ?ProductVariant $variant, ?Product $product, int $qty, string $flow)
    {
        $resolvedProduct = $variant?->product ?? $product;

        if (! $resolvedProduct || ! $resolvedProduct->is_active || $resolvedProduct->is_reward_only) {
            return $this->respondError(__('Product is not sellable.'), 404);
        }

        $cart = $this->resolveCart((int) $request->user()->id);
        if (! $resolvedProduct->isAvailableAt((int) $cart->store_location_id)) {
            return $this->respondError(__('Product is not available at this Branch.'), 422);
        }

        $pricing = ProductPricing::build($resolvedProduct, $variant);
        $unitPrice = (float) ($pricing['effective_price'] ?? $variant?->sale_price ?? $variant?->price ?? $resolvedProduct->sale_price ?? $resolvedProduct->price ?? 0);

        $itemLookup = [
            'pos_cart_id' => $cart->id,
            'variant_id' => $variant?->id,
            'product_id' => $variant ? null : $resolvedProduct->id,
        ];

        $item = PosCartItem::firstOrNew($itemLookup);
        $item->qty = (int) ($item->exists ? $item->qty : 0) + $qty;
        $item->price_snapshot = $unitPrice;
        $item->variant_id = $variant?->id;
        $item->product_id = $variant ? null : $resolvedProduct->id;

        // Whole-cart check: bundle component demand + regular SKUs share stock.
        $this->validateCartStockForProposedLine(
            $cart,
            $resolvedProduct,
            $variant,
            (int) $item->qty,
            $item->exists ? (int) $item->id : null,
        );

        Log::debug('POS addResolvedToCart branch', [
            'flow' => $flow,
            'branch' => $variant ? 'variant' : 'single_product',
            'chosen_variant_id' => $variant?->id,
            'chosen_product_id' => $variant ? null : $resolvedProduct->id,
            'qty' => $qty,
        ]);

        $item->save();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    protected function resolveVariantAvailableQty(ProductVariant $variant): ?int
    {
        if ($variant->is_bundle) {
            return $variant->derivedAvailableQty();
        }

        if (! $variant->track_stock) {
            return null;
        }

        return (int) ($variant->stock ?? 0);
    }

    public function productSearch(Request $request)
    {
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), $request->integer('store_location_id'), false
        );
        $barcodeQuery = trim((string) $request->query('barcode', ''));
        $query = $barcodeQuery !== '' ? $barcodeQuery : trim((string) $request->query('q', ''));
        $isBarcodeSearch = $barcodeQuery !== '' || $request->boolean('barcode_search');
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));
        $categoryId = $request->integer('category_id');

        if ($query === '') {
            return $this->respond([
                'data' => [],
                'current_page' => $page,
                'last_page' => 1,
                'per_page' => $perPage,
                'total' => 0,
            ]);
        }

        $exact = mb_strtolower($query);

        // Name search is product-centric so zero-variant items (e.g. gift cards) are findable.
        if (! $isBarcodeSearch) {
            return $this->respond($this->searchPosProductsByName($branch, $query, $exact, $page, $perPage, $categoryId));
        }

        $variants = ProductVariant::query()
            ->with(['product', 'product.images', 'bundleItems.componentVariant'])
            ->where('is_active', true)
            ->whereHas('product', fn ($builder) => $builder->where('is_active', true)->where('is_reward_only', false)
                ->whereHas('storeLocations', fn ($locations) => $locations->where('store_locations.id', $branch->id)
                    ->where('store_location_product.is_available', true)))
            ->when($categoryId > 0, function ($builder) use ($categoryId) {
                $builder->whereHas('product.categories', fn ($categoryQuery) => $categoryQuery->where('categories.id', $categoryId));
            })
            ->where(function ($builder) use ($query, $exact) {
                $builder
                    ->where('product_variants.barcode', $query)
                    ->orWhereRaw('LOWER(product_variants.barcode) = ?', [$exact])
                    ->orWhere('product_variants.barcode', 'like', "%{$query}%")
                    ->orWhere('product_variants.sku', $query)
                    ->orWhereRaw('LOWER(product_variants.sku) = ?', [$exact])
                    ->orWhere('product_variants.sku', 'like', "%{$query}%")
                    ->orWhereHas('product', function ($productQuery) use ($query, $exact) {
                        $productQuery
                            ->where('products.barcode', $query)
                            ->orWhereRaw('LOWER(products.barcode) = ?', [$exact])
                            ->orWhere('products.barcode', 'like', "%{$query}%")
                            ->orWhere('products.sku', $query)
                            ->orWhereRaw('LOWER(products.sku) = ?', [$exact])
                            ->orWhere('products.sku', 'like', "%{$query}%");
                    });
            })
            ->orderByRaw('CASE WHEN product_variants.barcode = ? THEN 0 ELSE 1 END', [$query])
            ->orderByRaw('CASE WHEN LOWER(product_variants.barcode) = ? THEN 0 ELSE 1 END', [$exact])
            ->orderByRaw('CASE WHEN product_variants.sku = ? THEN 0 ELSE 1 END', [$query])
            ->orderByRaw('CASE WHEN LOWER(product_variants.sku) = ? THEN 0 ELSE 1 END', [$exact])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM products p WHERE p.id = product_variants.product_id AND p.barcode = ?) THEN 0 ELSE 1 END', [$query])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM products p WHERE p.id = product_variants.product_id AND LOWER(p.barcode) = ?) THEN 0 ELSE 1 END', [$exact])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM products p WHERE p.id = product_variants.product_id AND p.sku = ?) THEN 0 ELSE 1 END', [$query])
            ->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM products p WHERE p.id = product_variants.product_id AND LOWER(p.sku) = ?) THEN 0 ELSE 1 END', [$exact])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->with(['product.branchInventories' => fn ($inventory) => $inventory->where('store_location_id', $branch->id)])
            ->paginate($perPage, ['*'], 'page', $page);

        $pageVariants = collect($variants->items());
        foreach ($pageVariants as $pageVariant) {
            if ($pageVariant instanceof ProductVariant && $pageVariant->is_bundle) {
                $pageVariant->loadMissing('bundleItems.componentVariant');
            }
        }
        $componentVariantIds = $pageVariants
            ->filter(fn (ProductVariant $variant) => (bool) $variant->is_bundle)
            ->flatMap(fn (ProductVariant $variant) => $variant->bundleItems->pluck('component_variant_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $componentQtyById = $componentVariantIds === []
            ? []
            : StoreLocationProductInventory::query()
                ->where('store_location_id', (int) $branch->id)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->get()
                ->mapWithKeys(fn ($row) => [(int) $row->product_variant_id => (int) $row->quantity])
                ->all();
        $pageVariants
            ->filter(fn (ProductVariant $variant) => (bool) $variant->is_bundle)
            ->each(fn (ProductVariant $variant) => $variant->applyBranchComponentStockQuantities($componentQtyById));

        return $this->respond([
            'data' => $pageVariants->map(function (ProductVariant $variant) use ($branch) {
                $product = $variant->product;
                $pricing = ProductPricing::build($product, $variant);
                $branchStock = $variant->is_bundle
                    ? $variant->derivedAvailableQty()
                    : (int) ($product?->branchInventories->firstWhere('product_variant_id', $variant->id)?->quantity ?? 0);

                return [
                    'id' => $variant->id,
                    'product_id' => $product?->id,
                    'name' => $product?->name,
                    'cn_name' => $product?->cn_name,
                    'sku' => $variant->sku,
                    'barcode' => $variant->barcode ?? $variant->sku,
                    'price' => (float) ($pricing['effective_price'] ?? $variant->sale_price ?? $variant->price ?? 0),
                    'thumbnail_url' => $product?->cover_image_url ?? $variant->image_url,
                    'cover_image_url' => $product?->cover_image_url,
                    'variants_count' => 1,
                    'default_variant_id' => $variant->id,
                    'variants' => [[
                        'id' => $variant->id,
                        'name' => $variant->title,
                        'cn_name' => $variant->cn_name,
                        'title' => $variant->title,
                        'sku' => $variant->sku,
                        'barcode' => $variant->barcode,
                        'price' => (float) ($pricing['effective_price'] ?? $variant->sale_price ?? $variant->price ?? 0),
                        'sale_price' => $variant->sale_price,
                        'image_url' => $variant->image_url,
                        'is_active' => (bool) $variant->is_active,
                        'is_bundle' => (bool) $variant->is_bundle,
                        'track_stock' => (bool) $variant->track_stock,
                        'stock' => $branchStock,
                        'derived_available_qty' => $variant->is_bundle ? $variant->derivedAvailableQty() : null,
                    ]],
                ];
            })->values(),
            'current_page' => $variants->currentPage(),
            'last_page' => $variants->lastPage(),
            'per_page' => $variants->perPage(),
            'total' => $variants->total(),
        ]);
    }

    /**
     * POS name search across product (+ variant) fields, including products with zero variants.
     *
     * @return array{data: \Illuminate\Support\Collection<int, array<string, mixed>>, current_page: int, last_page: int, per_page: int, total: int}
     */
    protected function searchPosProductsByName($branch, string $query, string $exact, int $page, int $perPage, int $categoryId): array
    {
        $products = Product::query()
            ->posEligibleAtBranch((int) $branch->id)
            ->when($categoryId > 0, fn ($builder) => $builder->whereHas('categories', fn ($categories) => $categories->whereKey($categoryId)))
            ->where(function ($search) use ($query, $exact) {
                $search
                    ->where('products.name', 'like', "%{$query}%")
                    ->orWhere('products.cn_name', 'like', "%{$query}%")
                    ->orWhere('products.sku', 'like', "%{$query}%")
                    ->orWhere('products.barcode', 'like', "%{$query}%")
                    ->orWhereRaw('LOWER(products.sku) = ?', [$exact])
                    ->orWhereRaw('LOWER(products.barcode) = ?', [$exact])
                    ->orWhereHas('variants', function ($variantQuery) use ($query, $exact) {
                        $variantQuery
                            ->where('product_variants.is_active', true)
                            ->where(function ($inner) use ($query, $exact) {
                                $inner
                                    ->where('product_variants.title', 'like', "%{$query}%")
                                    ->orWhere('product_variants.cn_name', 'like', "%{$query}%")
                                    ->orWhere('product_variants.sku', 'like', "%{$query}%")
                                    ->orWhere('product_variants.barcode', 'like', "%{$query}%")
                                    ->orWhereRaw('LOWER(product_variants.sku) = ?', [$exact])
                                    ->orWhereRaw('LOWER(product_variants.barcode) = ?', [$exact]);
                            });
                    });
            })
            ->with([
                'images',
                'variants' => fn ($variants) => $variants->where('is_active', true)->with('bundleItems.componentVariant')->orderBy('sort_order')->orderBy('id'),
                'branchInventories' => fn ($inventory) => $inventory->where('store_location_id', $branch->id),
            ])
            ->orderByRaw('CASE WHEN LOWER(products.name) = ? THEN 0 ELSE 1 END', [$exact])
            ->orderByRaw('CASE WHEN products.name LIKE ? THEN 0 ELSE 1 END', [$query.'%'])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $bundleVariants = collect($products->items())
            ->flatMap(fn (Product $product) => $product->variants->where('is_bundle', true))
            ->values();
        $componentVariantIds = $bundleVariants
            ->flatMap(fn (ProductVariant $variant) => $variant->bundleItems->pluck('component_variant_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $componentQtyById = $componentVariantIds === []
            ? []
            : StoreLocationProductInventory::query()
                ->where('store_location_id', (int) $branch->id)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->get()
                ->mapWithKeys(fn ($row) => [(int) $row->product_variant_id => (int) $row->quantity])
                ->all();

        $data = collect($products->items())->map(function (Product $product) use ($componentQtyById) {
            $inventory = $product->branchInventories->keyBy(
                fn ($row) => $row->product_variant_id === null ? 'product' : 'variant:'.$row->product_variant_id
            );
            $pricing = ProductPricing::build($product, null);
            $activeVariants = $product->variants->values();
            $defaultVariant = $activeVariants->first();

            $variants = $activeVariants->map(function (ProductVariant $variant) use ($product, $inventory, $componentQtyById) {
                if ($variant->is_bundle) {
                    $variant->applyBranchComponentStockQuantities($componentQtyById);
                }
                $variantPricing = ProductPricing::build($product, $variant);
                $stock = $variant->is_bundle
                    ? $variant->derivedAvailableQty()
                    : (int) ($inventory->get('variant:'.$variant->id)?->quantity ?? 0);

                return [
                    'id' => (int) $variant->id,
                    'name' => (string) $variant->title,
                    'title' => (string) $variant->title,
                    'cn_name' => $variant->cn_name,
                    'sku' => (string) ($variant->sku ?? ''),
                    'barcode' => $variant->barcode,
                    'price' => (float) ($variantPricing['effective_price'] ?? $variant->sale_price ?? $variant->price ?? 0),
                    'sale_price' => $variant->sale_price,
                    'image_url' => $variant->image_url ?? $product->cover_image_url,
                    'is_active' => (bool) $variant->is_active,
                    'is_bundle' => (bool) $variant->is_bundle,
                    'track_stock' => (bool) $variant->track_stock,
                    'stock' => $stock,
                    'derived_available_qty' => $variant->is_bundle ? $variant->derivedAvailableQty() : null,
                ];
            })->values();

            return [
                'id' => (int) $product->id,
                'product_id' => (int) $product->id,
                'name' => (string) $product->name,
                'cn_name' => $product->cn_name,
                'sku' => (string) ($product->sku ?? ''),
                'barcode' => $product->barcode,
                'price' => (float) ($pricing['effective_price'] ?? $product->sale_price ?? $product->price ?? 0),
                'thumbnail_url' => $product->cover_image_url,
                'cover_image_url' => $product->cover_image_url,
                'is_staff_free' => (bool) ($product->is_staff_free ?? false),
                'track_stock' => (bool) $product->track_stock,
                'stock' => (int) ($inventory->get('product')?->quantity ?? 0),
                'variants_count' => $variants->count(),
                'default_variant_id' => $defaultVariant?->id,
                'variants' => $variants,
            ];
        })->values();

        return [
            'data' => $data,
            'current_page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'per_page' => $products->perPage(),
            'total' => $products->total(),
        ];
    }

    public function productCatalog(Request $request)
    {
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), $request->integer('store_location_id'), false
        );
        $page = max(1, $request->integer('page', 1));
        $perPage = max(1, min(100, $request->integer('per_page', 100)));
        $categoryId = $request->integer('category_id');
        $products = Product::query()->posEligibleAtBranch((int) $branch->id)
            ->when($categoryId > 0, fn ($query) => $query->whereHas('categories', fn ($categories) => $categories->whereKey($categoryId)))
            ->with([
                'images',
                'variants' => fn ($variants) => $variants->where('is_active', true)->with('bundleItems.componentVariant'),
                'branchInventories' => fn ($inventory) => $inventory->where('store_location_id', $branch->id),
            ])->orderBy('name')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);

        $bundleVariants = $products->getCollection()
            ->flatMap(fn (Product $product) => $product->variants->where('is_bundle', true))
            ->values();
        $componentVariantIds = $bundleVariants
            ->flatMap(fn (ProductVariant $variant) => $variant->bundleItems->pluck('component_variant_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();
        $componentQtyById = $componentVariantIds === []
            ? []
            : StoreLocationProductInventory::query()
                ->where('store_location_id', (int) $branch->id)
                ->whereIn('product_variant_id', $componentVariantIds)
                ->get()
                ->mapWithKeys(fn ($row) => [(int) $row->product_variant_id => (int) $row->quantity])
                ->all();

        $products->getCollection()->transform(function (Product $product) use ($componentQtyById) {
            $inventory = $product->branchInventories->keyBy(fn ($row) => $row->product_variant_id === null ? 'product' : 'variant:'.$row->product_variant_id);
            $product->stock = (int) ($inventory->get('product')?->quantity ?? 0);
            $product->stock_quantity = $product->stock;
            $product->variants->each(function (ProductVariant $variant) use ($inventory, $componentQtyById) {
                if ($variant->is_bundle) {
                    $variant->applyBranchComponentStockQuantities($componentQtyById);

                    return;
                }
                $variant->stock = (int) ($inventory->get('variant:'.$variant->id)?->quantity ?? 0);
            });
            return $product;
        });

        return $this->respond($products);
    }

    public function staffConsumableProducts(Request $request)
    {
        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), $request->integer('store_location_id'), false
        );
        $query = trim((string) $request->query('q', ''));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(100, (int) $request->query('per_page', 60)));
        $categoryId = $request->integer('category_id');

        $products = Product::query()
            ->with(['images', 'categories:id,name', 'variants' => function ($builder) {
                $builder->where('is_active', true)->orderBy('sort_order')->orderBy('id');
            }, 'variants.bundleItems.componentVariant'])
            ->where('is_active', true)
            ->where('is_reward_only', false)
            ->where('is_staff_free', true)
            ->whereHas('storeLocations', fn ($locations) => $locations->whereKey($branch->id)
                ->where('store_location_product.is_available', true))
            ->with(['branchInventories' => fn ($inventory) => $inventory->where('store_location_id', $branch->id)])
            ->when($categoryId > 0, function ($builder) use ($categoryId) {
                $builder->whereHas('categories', fn ($categoryQuery) => $categoryQuery->where('categories.id', $categoryId));
            })
            ->when($query !== '', function ($builder) use ($query) {
                $exact = mb_strtolower($query);
                $builder->where(function ($search) use ($query, $exact) {
                    $search
                        ->where('products.name', 'like', "%{$query}%")
                        ->orWhere('products.cn_name', 'like', "%{$query}%")
                        ->orWhere('products.sku', 'like', "%{$query}%")
                        ->orWhere('products.barcode', 'like', "%{$query}%")
                        ->orWhereRaw('LOWER(products.sku) = ?', [$exact])
                        ->orWhereRaw('LOWER(products.barcode) = ?', [$exact])
                        ->orWhereHas('variants', function ($variantQuery) use ($query, $exact) {
                            $variantQuery
                                ->where('product_variants.title', 'like', "%{$query}%")
                                ->orWhere('product_variants.cn_name', 'like', "%{$query}%")
                                ->orWhere('product_variants.sku', 'like', "%{$query}%")
                                ->orWhere('product_variants.barcode', 'like', "%{$query}%")
                                ->orWhereRaw('LOWER(product_variants.sku) = ?', [$exact])
                                ->orWhereRaw('LOWER(product_variants.barcode) = ?', [$exact]);
                        });
                });
            })
            ->orderBy('name')
            ->paginate($perPage, ['*'], 'page', $page);

        return $this->respond([
            'data' => collect($products->items())->map(fn (Product $product) => $this->serializeStaffConsumableProduct($product))->values(),
            'current_page' => $products->currentPage(),
            'last_page' => $products->lastPage(),
            'per_page' => $products->perPage(),
            'total' => $products->total(),
        ]);
    }

    public function staffConsumableHistory(Request $request)
    {
        $limit = max(1, min(50, (int) $request->query('limit', 15)));

        $items = $this->staffConsumableClaimQuery()
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (OrderItem $item) => $this->serializeStaffConsumableClaim($item))
            ->values();

        return $this->respond(['data' => $items]);
    }

    public function myStaffConsumableClaims(Request $request)
    {
        $staffId = (int) ($request->user()?->staff_id ?? 0);
        if ($staffId <= 0) {
            return $this->respondError(__('Only staff accounts can view their consumable claim history.'), 403);
        }

        $limit = max(1, min(50, (int) $request->query('limit', 20)));

        $access = app(StoreLocationAccessService::class);
        $selectedBranchId = $request->integer('branch_store_location_id');
        $accessibleBranchIds = $access->accessibleStoreLocations($request->user(), false)->pluck('id');
        if ($selectedBranchId > 0) {
            $selectedBranchId = (int) $access->authorizeStoreLocation($request->user(), $selectedBranchId, false)->id;
        }

        // leave-history-myleave-consumable-logs-query-v1: fold branch into claim whereHas (single EXISTS)
        $items = $this->staffConsumableClaimQuery(null, null, function ($orders) use ($selectedBranchId, $accessibleBranchIds) {
            if ($selectedBranchId > 0) {
                $orders->where('store_location_id', $selectedBranchId);
            } else {
                $orders->where(fn ($scope) => $scope
                    ->whereIn('store_location_id', $accessibleBranchIds)
                    ->orWhereNull('store_location_id'));
            }
        })
            ->where(function ($query) use ($staffId) {
                $query
                    ->where('order_items.staff_id', $staffId)
                    ->orWhereHas('order.creator', fn ($creatorQuery) => $creatorQuery->where('staff_id', $staffId));
            })
            ->latest('order_items.id')
            ->limit($limit)
            ->get()
            ->map(fn (OrderItem $item) => $this->serializeStaffConsumableClaim($item))
            ->values();

        return $this->respond(['data' => $items]);
    }

    public function adminStaffConsumableLogs(Request $request)
    {
        $perPage = max(1, min(200, (int) $request->query('per_page', 50)));
        $page = max(1, (int) $request->query('page', 1));
        $dateFrom = trim((string) ($request->query('from_date', $request->query('date_from', ''))));
        $dateTo = trim((string) ($request->query('to_date', $request->query('date_to', ''))));
        $access = app(StoreLocationAccessService::class);
        $accessibleIds = $access->accessibleStoreLocations($request->user(), false)->pluck('id');
        $selectedBranchId = 0;
        if ($request->integer('store_location_id') > 0) {
            $selectedBranchId = (int) $access
                ->authorizeStoreLocation($request->user(), $request->integer('store_location_id'), false)
                ->id;
        }

        // leave-history-myleave-consumable-logs-query-v1: one claim+branch whereHas; one summary aggregate
        $query = $this->staffConsumableClaimQuery(
            $dateFrom !== '' ? $dateFrom : null,
            $dateTo !== '' ? $dateTo : null,
            function ($orders) use ($selectedBranchId, $accessibleIds) {
                if ($selectedBranchId > 0) {
                    $orders->where('store_location_id', $selectedBranchId);
                } else {
                    $orders->whereIn('store_location_id', $accessibleIds);
                }
            },
        );
        $this->applyStaffConsumableLogFilters($query, $request);

        $costExpr = 'COALESCE(order_items.cost_amount_snapshot, COALESCE(order_items.cost_price_snapshot, order_items.variant_cost_snapshot, 0) * order_items.quantity)';
        $summaryRow = (clone $query)
            ->toBase()
            ->reorder()
            ->selectRaw('COUNT(*) as total_logs, COALESCE(SUM(order_items.quantity), 0) as total_qty, COALESCE(SUM('.$costExpr.'), 0) as total_cost')
            ->first();

        $total = (int) ($summaryRow->total_logs ?? 0);
        $items = $query
            ->latest('order_items.id')
            ->forPage($page, $perPage)
            ->get();

        $logs = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return $this->respond([
            'data' => collect($logs->items())->map(fn (OrderItem $item) => $this->serializeStaffConsumableClaim($item))->values(),
            'current_page' => $logs->currentPage(),
            'last_page' => $logs->lastPage(),
            'per_page' => $logs->perPage(),
            'total' => $logs->total(),
            'summary' => [
                'total_logs' => $total,
                'total_qty' => (int) ($summaryRow->total_qty ?? 0),
                'total_cost' => (float) ($summaryRow->total_cost ?? 0),
            ],
        ]);
    }

    public function staffConsumableClaims(Request $request, Staff $staff)
    {
        $limit = max(1, min(50, (int) $request->query('limit', 10)));

        $items = $this->staffConsumableClaimQuery()
            ->where(function ($query) use ($staff) {
                $query
                    ->where('order_items.staff_id', (int) $staff->id)
                    ->orWhereHas('order.creator', fn ($creatorQuery) => $creatorQuery->where('staff_id', (int) $staff->id));
            })
            ->latest('order_items.id')
            ->limit($limit)
            ->get()
            ->map(fn (OrderItem $item) => $this->serializeStaffConsumableClaim($item))
            ->values();

        return $this->respond(['data' => $items]);
    }

    /**
     * @param  callable(\Illuminate\Database\Eloquent\Builder): void|null  $orderScope
     */
    protected function staffConsumableClaimQuery(?string $dateFrom = null, ?string $dateTo = null, ?callable $orderScope = null)
    {
        return OrderItem::query()
            ->with([
                'order.creator.staff:id,name',
                'order.storeLocation:id,name,code,display_code',
                'staff:id,name',
                'product:id,name,cn_name,sku',
                'productVariant:id,title,cn_name,sku',
            ])
            ->where('is_staff_free_applied', true)
            ->whereHas('order', function ($builder) use ($dateFrom, $dateTo, $orderScope) {
                $builder->where(function ($orderQuery) {
                    $orderQuery
                        ->where('notes', 'like', '%staff_free_consumable_claim%')
                        ->orWhere('payment_method', 'staff_free');
                });

                if ($dateFrom !== null && $dateFrom !== '') {
                    $builder->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
                }

                if ($dateTo !== null && $dateTo !== '') {
                    $builder->where('created_at', '<', Carbon::parse($dateTo)->addDay()->startOfDay());
                }

                if ($orderScope !== null) {
                    $orderScope($builder);
                }
            });
    }

    protected function applyStaffConsumableLogFilters($query, Request $request): void
    {
        $search = trim((string) ($request->query('search', $request->query('q', ''))));
        $staffId = (int) $request->query('staff_id', 0);

        if ($staffId > 0) {
            $query->where(function ($staffQuery) use ($staffId) {
                $staffQuery
                    ->where('order_items.staff_id', $staffId)
                    ->orWhereHas('order.creator', fn ($creatorQuery) => $creatorQuery->where('staff_id', $staffId));
            });
        }

        if ($search !== '') {
            // Snapshots + order_number first (cheap columns); relation ORs keep identical match semantics.
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery
                    ->where(function ($snapshotQuery) use ($search) {
                        $snapshotQuery
                            ->where('product_name_snapshot', 'like', "%{$search}%")
                            ->orWhere('display_name_snapshot', 'like', "%{$search}%")
                            ->orWhere('variant_name_snapshot', 'like', "%{$search}%")
                            ->orWhere('sku_snapshot', 'like', "%{$search}%")
                            ->orWhere('variant_sku_snapshot', 'like', "%{$search}%")
                            ->orWhereHas('order', fn ($orderQuery) => $orderQuery->where('order_number', 'like', "%{$search}%"));
                    })
                    ->orWhere(function ($relationQuery) use ($search) {
                        $relationQuery
                            ->whereHas('staff', fn ($staffQuery) => $staffQuery->where('name', 'like', "%{$search}%"))
                            ->orWhereHas('product', fn ($productQuery) => $productQuery
                                ->where('name', 'like', "%{$search}%")
                                ->orWhere('cn_name', 'like', "%{$search}%"))
                            ->orWhereHas('productVariant', fn ($variantQuery) => $variantQuery
                                ->where('title', 'like', "%{$search}%")
                                ->orWhere('cn_name', 'like', "%{$search}%"))
                            ->orWhereHas('order.creator', function ($creatorQuery) use ($search) {
                                $creatorQuery
                                    ->where('name', 'like', "%{$search}%")
                                    ->orWhere('email', 'like', "%{$search}%");
                            });
                    });
            });
        }
    }

    protected function staffConsumableClaimTotalCost(OrderItem $item): float
    {
        if ($item->cost_amount_snapshot !== null) {
            return round((float) $item->cost_amount_snapshot, 2);
        }

        $unitCost = $item->cost_price_snapshot ?? $item->variant_cost_snapshot;
        if ($unitCost === null) {
            return 0.0;
        }

        return round((float) $unitCost * (int) $item->quantity, 2);
    }

    protected function serializeStaffConsumableClaim(OrderItem $item): array
    {
        $order = $item->order;
        $creator = $order?->creator;
        $staff = $item->staff ?? $creator?->staff;

        return [
            'id' => (int) $item->id,
            'claimed_at' => optional($order?->created_at)->toDateTimeString(),
            'staff_id' => $staff?->id ? (int) $staff->id : null,
            'staff' => $staff?->name ?? $creator?->name ?? $creator?->email ?? 'Staff',
            'claimed_by' => $staff?->name ?? $creator?->name ?? $creator?->email ?? 'Staff',
            'created_by' => $creator?->name ?? $creator?->email ?? 'System',
            'created_by_user_id' => $creator?->id ? (int) $creator->id : null,
            'store_location_id' => $order?->store_location_id ? (int) $order->store_location_id : null,
            'store_location' => $order?->storeLocation ? [
                'name' => $order->storeLocation->name,
            ] : null,
            'order_number' => (string) ($order?->order_number ?? '-'),
            'reference_no' => (string) ($order?->order_number ?? '-'),
            'product' => (string) ($item->product_name_snapshot ?: $item->product?->name ?: 'Product'),
            'product_cn_name' => $item->displayCnName(),
            'variant' => (string) ($item->variant_name_snapshot ?: $item->productVariant?->title ?: ''),
            'variant_cn_name' => $item->displayVariantCnName(),
            'sku' => (string) ($item->variant_sku_snapshot ?: $item->sku_snapshot ?: $item->productVariant?->sku ?: $item->product?->sku ?: '-'),
            'qty' => (int) $item->quantity,
            'unit_cost' => $item->cost_price_snapshot !== null
                ? (float) $item->cost_price_snapshot
                : ($item->variant_cost_snapshot !== null ? (float) $item->variant_cost_snapshot : null),
            'total_cost' => $this->staffConsumableClaimTotalCost($item),
            'final_amount' => (float) ($item->effective_line_total ?? $item->line_total ?? 0),
        ];
    }

    public function staffConsumableCheckout(Request $request)
    {
        if ($request->integer('store_location_id') <= 0) {
            throw ValidationException::withMessages([
                'store_location_id' => __('Select a Branch before purchasing consumables.'),
            ]);
        }

        $validated = $request->validate([
            'store_location_id' => ['required', 'integer'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
            'items.*.qty' => ['required', 'integer', 'min:1'],
        ]);

        $branch = app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(), (int) $validated['store_location_id'], false
        );

        $order = DB::transaction(function () use ($validated, $request, $branch) {
            $payloadItems = collect($validated['items']);
            $order = Order::create([
                'order_number' => $this->generateOrderNumber(),
                'customer_id' => null,
                'created_by_user_id' => $request->user()->id,
                'store_location_id' => (int) $branch->id,
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_method' => 'staff_free',
                'payment_provider' => 'manual',
                'subtotal' => 0,
                'discount_total' => 0,
                'shipping_fee' => 0,
                'grand_total' => 0,
                'pickup_or_shipping' => 'in_store',
                'placed_at' => now(),
                'paid_at' => now(),
                'completed_at' => now(),
                'notes' => 'staff_free_consumable_claim by user #' . $request->user()->id,
                'payment_meta' => [
                    'source' => 'staff_free_consumable_claim',
                    'staff_id' => $request->user()->staff_id ? (int) $request->user()->staff_id : null,
                    'user_id' => (int) $request->user()->id,
                ],
            ]);

            foreach ($payloadItems as $payloadIndex => $payloadItem) {
                $qty = max(1, (int) $payloadItem['qty']);
                $variantId = !empty($payloadItem['variant_id']) ? (int) $payloadItem['variant_id'] : null;

                $product = Product::query()
                    ->with(['images', 'variants.bundleItems.componentVariant'])
                    ->where('id', (int) $payloadItem['product_id'])
                    ->where('is_active', true)
                    ->where('is_reward_only', false)
                    ->where('is_staff_free', true)
                    ->whereHas('storeLocations', fn ($locations) => $locations->whereKey($branch->id)
                        ->where('store_location_product.is_available', true))
                    ->lockForUpdate()
                    ->first();

                if (! $product) {
                    abort(422, __('Only staff-free products can be claimed here.'));
                }

                $variant = null;
                if ($variantId) {
                    $variant = ProductVariant::query()
                        ->with(['product', 'bundleItems.componentVariant.product'])
                        ->where('id', $variantId)
                        ->where('product_id', (int) $product->id)
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    if (! $variant) {
                        abort(422, __('Selected variant is not available.'));
                    }
                }

                $pricing = ProductPricing::build($product, $variant);
                $unitPriceSnapshot = (float) ($pricing['effective_price'] ?? $variant?->sale_price ?? $variant?->price ?? $product->sale_price ?? $product->price ?? 0);
                $resolvedUnitCost = (float) ($variant
                    ? ($variant->is_bundle ? $variant->derivedCostPrice() : $variant->cost_price)
                    : $product->cost_price
                );

                OrderItem::create([
                    'order_id' => $order->id,
                    'line_type' => 'product',
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'product_name_snapshot' => $product->name,
                    'display_name_snapshot' => $variant ? trim($product->name . ' - ' . $variant->title) : $product->name,
                    'sku_snapshot' => $product->sku,
                    'variant_name_snapshot' => $variant?->title,
                    'variant_sku_snapshot' => $variant?->sku,
                    'price_snapshot' => $unitPriceSnapshot,
                    'unit_price_snapshot' => $unitPriceSnapshot,
                    'variant_price_snapshot' => $variant?->price,
                    'variant_cost_snapshot' => $variant?->is_bundle ? $variant?->derivedCostPrice() : $variant?->cost_price,
                    'cost_price_snapshot' => $resolvedUnitCost,
                    'cost_amount_snapshot' => round($resolvedUnitCost * $qty, 2),
                    'quantity' => $qty,
                    'line_total' => 0,
                    'line_total_snapshot' => round($unitPriceSnapshot * $qty, 2),
                    'effective_unit_price' => 0,
                    'effective_line_total' => 0,
                    'is_staff_free_applied' => true,
                    'discount_amount' => round($unitPriceSnapshot * $qty, 2),
                    'line_total_after_discount' => 0,
                    'staff_id' => $request->user()->staff_id ? (int) $request->user()->staff_id : null,
                    'locked' => true,
                ]);

                $branchDeducted = app(\App\Services\Ecommerce\PosBranchInventoryService::class)->deductItems(
                    (int) $order->store_location_id,
                    [['product_id' => (int) $product->id, 'product_variant_id' => $variant?->id, 'quantity' => $qty]],
                    "staff-consumable-order:{$order->id}:line:{$payloadIndex}",
                    $order,
                    (int) $request->user()->id,
                    'Staff consumable claim',
                );
                if (! $branchDeducted) {
                    $this->deductStaffConsumableStock($product, $variant, $qty, (int) $request->user()->id, (int) $order->store_location_id);
                }
            }

            return $order->fresh(['items', 'creator']);
        });

        return $this->respond([
            'message' => __('Consumable claim recorded.'),
            'order_id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'grand_total' => 0,
        ]);
    }

    protected function serializeStaffConsumableProduct(Product $product): array
    {
        $pricing = ProductPricing::build($product, null);
        $inventory = $product->branchInventories->keyBy(fn ($row) => $row->product_variant_id === null ? 'product' : 'variant:'.$row->product_variant_id);

        return [
            'id' => (int) $product->id,
            'product_id' => (int) $product->id,
            'name' => (string) $product->name,
            'cn_name' => $product->cn_name,
            'sku' => (string) ($product->sku ?? ''),
            'barcode' => (string) ($product->barcode ?? ''),
            'price' => (float) ($pricing['effective_price'] ?? $product->sale_price ?? $product->price ?? 0),
            'is_staff_free' => true,
            'thumbnail_url' => $product->cover_image_url,
            'image_url' => $product->cover_image_url,
            'category' => $product->categories->first()?->name,
            'categories' => $product->categories->map(fn ($category) => ['id' => (int) $category->id, 'name' => (string) $category->name])->values(),
            'track_stock' => (bool) $product->track_stock,
            'stock' => $product->track_stock ? (int) ($inventory->get('product')?->quantity ?? 0) : null,
            'variants' => $product->variants->map(function (ProductVariant $variant) use ($product, $inventory) {
                $variantPricing = ProductPricing::build($product, $variant);
                return [
                    'id' => (int) $variant->id,
                    'name' => (string) $variant->title,
                    'title' => (string) $variant->title,
                    'cn_name' => $variant->cn_name,
                    'sku' => (string) ($variant->sku ?? ''),
                    'barcode' => (string) ($variant->barcode ?? ''),
                    'price' => (float) ($variantPricing['effective_price'] ?? $variant->sale_price ?? $variant->price ?? 0),
                    'image_url' => $variant->image_url ?? $product->cover_image_url,
                    'is_active' => (bool) $variant->is_active,
                    'is_bundle' => (bool) $variant->is_bundle,
                    'track_stock' => (bool) $variant->track_stock,
                    'stock' => $variant->track_stock ? (int) ($inventory->get('variant:'.$variant->id)?->quantity ?? 0) : null,
                ];
            })->values(),
        ];
    }

    protected function deductStaffConsumableStock(Product $product, ?ProductVariant $variant, int $qty, ?int $actorUserId = null, ?int $storeLocationId = null): void
    {
        if ($variant) {
            if ($variant->is_bundle) {
                $variant->loadMissing('bundleItems.componentVariant.product');
                foreach ($variant->bundleItems as $bundleItem) {
                    $component = $bundleItem->componentVariant;
                    if (! $component || ! $component->track_stock) {
                        continue;
                    }

                    $required = max(1, (int) ($bundleItem->quantity ?? 1)) * $qty;
                    $componentVariant = ProductVariant::query()->where('id', (int) $component->id)->lockForUpdate()->first();
                    if (! $componentVariant) {
                        continue;
                    }

                    $beforeQty = (int) ($componentVariant->stock ?? 0);
                    $afterQty = max(0, $beforeQty - $required);
                    if ($afterQty === $beforeQty) {
                        continue;
                    }

                    $unitCost = (float) ($componentVariant->cost_price ?? 0);
                    $componentVariant->stock = $afterQty;
                    $componentVariant->save();

                    ProductStockMovement::create([
                        'store_location_id' => $storeLocationId,
                        'product_id' => (int) ($component->product_id ?? $product->id),
                        'product_variant_id' => (int) $componentVariant->id,
                        'type' => 'stock_out',
                        'quantity_before' => $beforeQty,
                        'quantity_change' => $required,
                        'quantity_after' => $afterQty,
                        'cost_price_before' => $unitCost,
                        'cost_price_after' => $unitCost,
                        'inventory_value_before' => round($beforeQty * $unitCost, 2),
                        'inventory_value_after' => round($afterQty * $unitCost, 2),
                        'input_cost_price_per_unit' => null,
                        'remark' => 'Staff consumable claim (bundle)',
                        'created_by_user_id' => $actorUserId,
                    ]);
                }

                return;
            }

            if (! $variant->track_stock) {
                return;
            }

            $lockedVariant = ProductVariant::query()->where('id', (int) $variant->id)->lockForUpdate()->first();
            if (! $lockedVariant) {
                return;
            }

            $beforeQty = (int) ($lockedVariant->stock ?? 0);
            $afterQty = max(0, $beforeQty - $qty);
            if ($afterQty === $beforeQty) {
                return;
            }

            $unitCost = (float) ($lockedVariant->cost_price ?? 0);
            $lockedVariant->stock = $afterQty;
            $lockedVariant->save();

            ProductStockMovement::create([
                'store_location_id' => $storeLocationId,
                'product_id' => (int) $product->id,
                'product_variant_id' => (int) $lockedVariant->id,
                'type' => 'stock_out',
                'quantity_before' => $beforeQty,
                'quantity_change' => $qty,
                'quantity_after' => $afterQty,
                'cost_price_before' => $unitCost,
                'cost_price_after' => $unitCost,
                'inventory_value_before' => round($beforeQty * $unitCost, 2),
                'inventory_value_after' => round($afterQty * $unitCost, 2),
                'input_cost_price_per_unit' => null,
                'remark' => 'Staff consumable claim',
                'created_by_user_id' => $actorUserId,
            ]);

            return;
        }

        if (! $product->track_stock) {
            return;
        }

        $lockedProduct = Product::query()->where('id', (int) $product->id)->lockForUpdate()->first();
        if (! $lockedProduct) {
            return;
        }

        $beforeQty = (int) ($lockedProduct->stock ?? 0);
        $afterQty = max(0, $beforeQty - $qty);
        if ($afterQty === $beforeQty) {
            return;
        }

        $unitCost = (float) ($lockedProduct->cost_price ?? 0);
        $lockedProduct->stock = $afterQty;
        $lockedProduct->stock_quantity = $afterQty;
        $lockedProduct->inventory_value = round($afterQty * $unitCost, 2);
        $lockedProduct->save();

        ProductStockMovement::create([
            'store_location_id' => $storeLocationId,
            'product_id' => (int) $lockedProduct->id,
            'product_variant_id' => null,
            'type' => 'stock_out',
            'quantity_before' => $beforeQty,
            'quantity_change' => $qty,
            'quantity_after' => $afterQty,
            'cost_price_before' => $unitCost,
            'cost_price_after' => $unitCost,
            'inventory_value_before' => round($beforeQty * $unitCost, 2),
            'inventory_value_after' => round($afterQty * $unitCost, 2),
            'input_cost_price_per_unit' => null,
            'remark' => 'Staff consumable claim',
            'created_by_user_id' => $actorUserId,
        ]);
    }

    public function updateCartItem(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'qty' => ['required', 'integer', 'min:1'],
            'variant_id' => ['nullable', 'integer', 'exists:product_variants,id'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->with(['variant', 'product', 'bookingProduct'])->findOrFail($itemId);

        $qty = (int) $validated['qty'];
        $targetVariantId = isset($validated['variant_id']) ? (int) $validated['variant_id'] : null;

        if ($targetVariantId) {
            $targetVariant = ProductVariant::query()
                ->with(['product', 'bundleItems.componentVariant'])
                ->where('id', $targetVariantId)
                ->where('is_active', true)
                ->first();

            if (! $targetVariant || ! $targetVariant->product || ! $targetVariant->product->is_active || $targetVariant->product->is_reward_only) {
                return $this->respondError(__('Product is not sellable.'), 404);
            }

            $duplicateItem = $cart->items()
                ->where('variant_id', $targetVariant->id)
                ->where('id', '!=', $item->id)
                ->first();

            $finalQty = $qty + (int) ($duplicateItem?->qty ?? 0);

            // Exclude the line being edited (and any duplicate merge target) from the base cart,
            // then project the merged qty onto the target variant for whole-cart stock checks.
            $excludeIds = array_values(array_filter([(int) $item->id, $duplicateItem ? (int) $duplicateItem->id : null]));
            $this->validateCartStockForProposedLine(
                $cart,
                $targetVariant->product,
                $targetVariant,
                $finalQty,
                null,
                $excludeIds,
            );

            $pricing = ProductPricing::build($targetVariant->product, $targetVariant);
            $unitPrice = (float) ($pricing['effective_price'] ?? $targetVariant->sale_price ?? $targetVariant->price ?? $targetVariant->product->sale_price ?? $targetVariant->product->price ?? 0);

            $item->qty = $finalQty;
            $item->variant_id = $targetVariant->id;
            $item->product_id = null;
            $item->price_snapshot = $unitPrice;
            $item->save();

            if ($duplicateItem) {
                $duplicateItem->delete();
            }

            return $this->respond([
                'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
            ]);
        }

        if (($item->item_type ?? 'product') === 'booking_product') {
            $item->qty = $qty;
            $item->save();
            return $this->respond([
                'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
            ]);
        }

        $resolvedProduct = $item->variant?->product ?? $item->product;
        if ($resolvedProduct) {
            $this->validateCartStockForProposedLine($cart, $resolvedProduct, $item->variant, $qty, (int) $item->id);
        }

        $item->qty = $qty;
        $item->save();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    public function removeCartItem(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->findOrFail($itemId);
        $item->delete();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    public function removeServiceCartItem(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->findOrFail($itemId);
        $this->customerServicePackageService->releaseReservedClaimsBySource('POS', (int) $item->id);
        $item->delete();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    /**
     * Release a reserved package claim for a POS cart service line (before checkout / remove).
     * Does not delete the cart line.
     */
    public function releaseServiceItemPackageClaim(Request $request, int $itemId)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->findOrFail($itemId);
        $released = $this->customerServicePackageService->releaseReservedClaimsBySource('POS', (int) $item->id);
        if ($released === 0) {
            return $this->respondError(__('No reserved package claim found for this line. It may already be released or consumed.'), 422);
        }

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    public function cart(Request $request)
    {
        $cart = $this->resolveCart((int) $request->user()->id)->load([
            'items.variant.product',
            'items.product',
            'serviceItems.bookingService',
            'serviceItems.assignedStaff',
            'serviceItems.customer:id,name',
            'packageItems.servicePackage',
            'packageItems.customer:id,name',
            'appointmentSettlementItems.booking.customer:id,name',
            'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
            'appointmentSettlementItems.booking.staff:id,name',
        ]);

        return $this->respond([
            'cart' => $this->serializeCart($cart),
        ]);
    }

    public function memberVouchers(Request $request, int $memberId)
    {
        $customer = Customer::query()->findOrFail($memberId);
        $now = now();

        $vouchers = CustomerVoucher::query()
            ->with('voucher')
            ->where('customer_id', $customer->id)
            ->where('status', 'active')
            ->get()
            ->filter(function (CustomerVoucher $customerVoucher) use ($now) {
                $voucher = $customerVoucher->voucher;
                if (! $voucher || ! $voucher->is_active) {
                    return false;
                }

                $quantityTotal = (int) ($customerVoucher->quantity_total ?? 1);
                $quantityUsed = (int) ($customerVoucher->quantity_used ?? 0);
                if ($quantityUsed >= $quantityTotal) {
                    return false;
                }

                $startAt = $customerVoucher->start_at ?? $voucher->start_at;
                $endAt = $customerVoucher->end_at ?? $customerVoucher->expires_at ?? $voucher->end_at;

                if ($startAt && $startAt->gt($now)) {
                    return false;
                }

                if ($endAt && $endAt->lt($now)) {
                    return false;
                }

                return true;
            })
            ->values();

        return $this->respond([
            'data' => $vouchers->map(function (CustomerVoucher $customerVoucher) {
                $voucher = $customerVoucher->voucher;
                return [
                    'id' => $customerVoucher->id,
                    'customer_voucher_id' => $customerVoucher->id,
                    'status' => $customerVoucher->status,
                    'quantity_total' => (int) ($customerVoucher->quantity_total ?? 1),
                    'quantity_used' => (int) ($customerVoucher->quantity_used ?? 0),
                    'expires_at' => $customerVoucher->end_at ?? $customerVoucher->expires_at,
                    'voucher' => $voucher ? [
                        'id' => $voucher->id,
                        'code' => $voucher->code,
                        'type' => $voucher->type,
                        'value' => (float) ($voucher->value ?? 0),
                        'min_order_amount' => (float) ($voucher->min_order_amount ?? 0),
                        'max_discount_amount' => $voucher->max_discount_amount !== null ? (float) $voucher->max_discount_amount : null,
                        'scope_type' => $voucher->scope_type ?? 'all',
                    ] : null,
                ];
            })->values(),
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => max(1, $vouchers->count()),
            'total' => $vouchers->count(),
        ]);
    }

    public function applyVoucher(Request $request)
    {
        $validated = $request->validate([
            'voucher_code' => ['nullable', 'string', 'required_without:customer_voucher_id'],
            'customer_voucher_id' => ['nullable', 'integer', 'exists:customer_vouchers,id', 'required_without:voucher_code'],
            'member_id' => ['nullable', 'integer', 'exists:customers,id'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id)->load([
            'items.variant.product',
            'items.product',
            'serviceItems.bookingService',
            'serviceItems.assignedStaff',
            'serviceItems.customer:id,name',
            'packageItems.servicePackage',
            'packageItems.customer:id,name',
            'appointmentSettlementItems.booking.customer:id,name',
            'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
            'appointmentSettlementItems.booking.staff:id,name',
        ]);
        if ($cart->items->isEmpty() && $cart->serviceItems->isEmpty() && $cart->packageItems->isEmpty() && $cart->appointmentSettlementItems->isEmpty()) {
            return $this->respondError(__('POS cart is empty.'), 422);
        }

        $member = !empty($validated['member_id']) ? Customer::query()->find((int) $validated['member_id']) : null;
        $customerVoucher = null;
        $voucherCode = !empty($validated['voucher_code']) ? trim((string) $validated['voucher_code']) : null;

        if (!empty($validated['customer_voucher_id'])) {
            $customerVoucher = CustomerVoucher::query()->with('voucher')->find((int) $validated['customer_voucher_id']);
            if (!$customerVoucher) {
                return $this->respondError(__('Voucher not found.'), 404);
            }

            if (!$member || $customerVoucher->customer_id !== $member->id) {
                return $this->respondError(__('Voucher not available for this member.'), 422);
            }

            $voucherCode = $customerVoucher->voucher?->code;
        }

        if (!$voucherCode) {
            return $this->respondError(__('Voucher code is required.'), 422);
        }

        $cartItems = $this->serializeCartItemsForVoucher($cart);
        $subtotal = collect($cartItems)->sum('line_total');

        $result = $this->voucherEligibilityService->validateVoucherForCart(
            $voucherCode,
            $member,
            $cartItems,
            (float) $subtotal,
            $customerVoucher,
        );

        if (!$result['is_valid']) {
            return $this->respondError($result['message'] ?? __('Invalid voucher'), 422);
        }

        $cart->voucher_code = (string) ($result['voucher']['code'] ?? $voucherCode);
        $cart->voucher_id = (int) ($result['voucher']['id'] ?? 0) ?: null;
        $cart->customer_voucher_id = (int) ($result['customer_voucher_id'] ?? 0) ?: null;
        $cart->voucher_discount_amount = (float) ($result['discount_amount'] ?? 0);
        $cart->voucher_snapshot = [
            'scope_type' => $result['voucher']['scope_type'] ?? 'all',
            'eligible_subtotal' => (float) ($result['eligible_subtotal'] ?? 0),
            'affected_items' => $result['affected_items'] ?? [],
            'display_scope_text' => $result['display_scope_text'] ?? null,
        ];
        $cart->save();

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }

    public function removeVoucher(Request $request)
    {
        $cart = $this->resolveCart((int) $request->user()->id);
        $this->clearVoucherFromCart($cart);

        return $this->respond([
            'cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name'])),
        ]);
    }




    protected function posCartRefreshResponse(PosCart $cart)
    {
        return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name', 'appointmentSettlementItems.booking.service', 'appointmentSettlementItems.booking.customer', 'appointmentSettlementItems.booking.staff']))]);
    }

    public function updateCartItemPrice(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'unit_price' => ['required', 'numeric', 'min:0'],
            'line_total' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->with(['variant.product', 'product'])->findOrFail($itemId);
        $qty = max(1, (int) $item->qty);
        $newBaseUnit = round((float) $validated['unit_price'], 6);
        $snapshots = is_array($item->selected_booking_product_options) ? $item->selected_booking_product_options : [];
        $optionUnitTotal = collect($snapshots)->flatMap(fn ($q) => (array) ($q['options'] ?? []))->sum(fn ($o) => (float) ($o['extra_price'] ?? 0));
        $originalBaseUnit = max(0.0, (float) $item->price_snapshot - (float) $optionUnitTotal);
        $item->price_snapshot = round($newBaseUnit + (float) $optionUnitTotal, 2);
        $baseLineTotal = isset($validated['line_total']) ? round((float) $validated['line_total'], 2) : round($newBaseUnit * $qty, 2);
        $item->price_override_line_total = isset($validated['line_total']) ? $baseLineTotal : null;
        $item->price_override_snapshot = $this->buildOrderPriceOverrideSnapshot($originalBaseUnit, $newBaseUnit, $qty, trim((string) ($validated['reason'] ?? '')) ?: null, (int) $request->user()->id, isset($validated['line_total']) ? $baseLineTotal : null);
        if ($item->discount_type && (float) $item->discount_value > 0) {
            $discount = $this->resolveManualDiscountAmount((string) $item->discount_type, (float) $item->discount_value, $baseLineTotal);
            $this->applyCartLineDiscountSnapshots($item, $discount, max(0.0, $baseLineTotal - $discount));
        }
        $item->save();
        return $this->posCartRefreshResponse($cart);
    }

    public function updateBookingProductOptionPrice(Request $request, int $itemId, int $optionId)
    {
        $validated = $request->validate(['unit_price' => ['required', 'numeric', 'min:0'], 'line_total' => ['nullable', 'numeric', 'min:0'], 'reason' => ['nullable', 'string', 'max:255']]);
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->with(['bookingProduct.categories'])->findOrFail($itemId);
        $snapshots = is_array($item->selected_booking_product_options) ? $item->selected_booking_product_options : [];
        $oldOptionUnitTotal = collect($snapshots)->flatMap(fn ($q) => (array) ($q['options'] ?? []))->sum(fn ($o) => (float) ($o['extra_price'] ?? 0));
        $baseUnit = max(0.0, (float) $item->price_snapshot - (float) $oldOptionUnitTotal);
        $found = false;
        foreach ($snapshots as $questionIndex => $question) {
            foreach ((array) ($question['options'] ?? []) as $optionIndex => $option) {
                if ((int) ($option['id'] ?? 0) !== $optionId) continue;
                $old = (float) ($option['extra_price'] ?? 0);
                $new = round((float) $validated['unit_price'], 6);
                $option['original_unit_price_snapshot'] = (float) ($option['original_unit_price_snapshot'] ?? $old);
                $option['extra_price'] = round($new, 2);
                if (isset($validated['line_total'])) {
                    $option['line_total_override'] = round((float) $validated['line_total'], 2);
                } else {
                    unset($option['line_total_override']);
                }
                $option['price_override_amount'] = round($new - (float) $option['original_unit_price_snapshot'], 2);
                $option['price_override_reason'] = trim((string) ($validated['reason'] ?? '')) ?: null;
                $option['price_overridden_by'] = (int) $request->user()->id;
                $option['price_overridden_at'] = now()->toIso8601String();
                $lineTotal = isset($validated['line_total']) ? round((float) $validated['line_total'], 2) : round($new * max(1, (int) $item->qty), 2);
                if (($option['discount_type'] ?? null) && (float) ($option['discount_value'] ?? 0) > 0) {
                    $discount = $this->resolveManualDiscountAmount((string) $option['discount_type'], (float) $option['discount_value'], $lineTotal);
                    $option['discount_amount'] = $discount;
                    $option['line_total_after_discount'] = max(0.0, $lineTotal - $discount);
                } else { unset($option['discount_amount'], $option['line_total_after_discount']); }
                $snapshots[$questionIndex]['options'][$optionIndex] = $option;
                $found = true; break 2;
            }
        }
        if (! $found) return $this->respondError(__('Booking product option was not found in this cart item.'), 404);
        $item->selected_booking_product_options = $snapshots;
        $item->price_snapshot = round($baseUnit + collect($snapshots)->flatMap(fn ($q) => (array) ($q['options'] ?? []))->sum(fn ($o) => (float) ($o['extra_price'] ?? 0)), 2);
        $item->save();
        return $this->posCartRefreshResponse($cart);
    }

    public function updatePackageCartItemPrice(Request $request, int $itemId)
    {
        $validated = $request->validate(['unit_price' => ['required', 'numeric', 'min:0'], 'line_total' => ['nullable', 'numeric', 'min:0'], 'reason' => ['nullable', 'string', 'max:255']]);
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->packageItems()->findOrFail($itemId);
        $originalUnit = (float) $item->price_snapshot;
        $item->price_snapshot = round((float) $validated['unit_price'], 2);
        $lineTotal = isset($validated['line_total']) ? round((float) $validated['line_total'], 2) : round(((float) $item->price_snapshot) * max(1, (int) $item->qty), 2);
        $item->price_override_line_total = isset($validated['line_total']) ? $lineTotal : null;
        $item->price_override_snapshot = $this->buildOrderPriceOverrideSnapshot($originalUnit, (float) $item->price_snapshot, max(1, (int) $item->qty), trim((string) ($validated['reason'] ?? '')) ?: null, (int) $request->user()->id, isset($validated['line_total']) ? $lineTotal : null);
        if ($item->discount_type && (float) $item->discount_value > 0) {
            $discount = $this->resolveManualDiscountAmount((string) $item->discount_type, (float) $item->discount_value, $lineTotal);
            $this->applyCartLineDiscountSnapshots($item, $discount, max(0.0, $lineTotal - $discount));
        }
        $item->save();
        return $this->posCartRefreshResponse($cart);
    }


    protected function normalizePriceOverrideLines(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $lineKey => $override) {
            if (! is_string($lineKey) || ! is_array($override)) {
                continue;
            }
            $final = max(0.0, (float) ($override['final_unit_price'] ?? $override['unit_price_snapshot'] ?? 0));
            $original = max(0.0, (float) ($override['original_unit_price'] ?? $override['original_unit_price_snapshot'] ?? $final));
            $normalized[$lineKey] = [
                'original_unit_price' => round($original, 2),
                'final_unit_price' => round($final, 2),
                'original_line_total' => isset($override['original_line_total']) ? round(max(0.0, (float) $override['original_line_total']), 2) : null,
                'final_line_total' => isset($override['final_line_total']) ? round(max(0.0, (float) $override['final_line_total']), 2) : (isset($override['adjusted_line_total']) ? round(max(0.0, (float) $override['adjusted_line_total']), 2) : null),
                'price_override_mode' => $override['price_override_mode'] ?? null,
                'price_override_amount' => round($final - $original, 2),
                'price_override_reason' => $override['price_override_reason'] ?? null,
                'price_overridden_by' => isset($override['price_overridden_by']) ? (int) $override['price_overridden_by'] : null,
                'price_overridden_at' => $override['price_overridden_at'] ?? null,
            ];
        }

        return $normalized;
    }

    protected function applyPriceOverrideToAmount(mixed $owner, string $lineKey, float $currentAmount, int $quantity = 1): array
    {
        $overrides = $this->normalizePriceOverrideLines($owner->price_override_lines ?? []);
        $override = $overrides[$lineKey] ?? null;
        if (! $override) {
            return ['amount' => round(max(0.0, $currentAmount), 2), 'override' => null];
        }

        $finalLine = (float) ($override['final_line_total'] ?? 0);
        if ($finalLine > 0.0001) {
            return ['amount' => round($finalLine, 2), 'override' => $override];
        }

        $finalUnit = max(0.0, (float) ($override['final_unit_price'] ?? 0));
        $qty = max(1, $quantity);

        return ['amount' => round($qty > 1 ? $finalUnit * $qty : $finalUnit, 2), 'override' => $override];
    }

    protected function clearCartSettlementAddonPriceOverridesForBooking(int $bookingId): void
    {
        PosCartAppointmentSettlementItem::query()
            ->where('booking_id', $bookingId)
            ->get()
            ->each(function (PosCartAppointmentSettlementItem $cartItem) {
                $overrides = $this->normalizePriceOverrideLines($cartItem->price_override_lines ?? []);
                if ($overrides === []) {
                    return;
                }

                $filtered = collect($overrides)
                    ->reject(fn ($override, $lineKey) => is_string($lineKey) && str_starts_with($lineKey, 'addon:'))
                    ->all();

                if (count($filtered) !== count($overrides)) {
                    $cartItem->price_override_lines = $filtered;
                    $cartItem->save();
                }
            });
    }

    protected function savePriceOverrideLine(Model $item, string $lineKey, float $originalAmount, float $newAmount, ?string $reason, int $userId, int $quantity = 1, ?float $lineTotal = null, ?string $mode = null): void
    {
        $overrides = $this->normalizePriceOverrideLines($item->getAttribute('price_override_lines') ?? []);
        $existingOriginal = (float) ($overrides[$lineKey]['original_unit_price'] ?? $originalAmount);
        $snapshot = $this->buildOrderPriceOverrideSnapshot($existingOriginal, $newAmount, max(1, $quantity), $reason, $userId, $lineTotal, $mode);
        $overrides[$lineKey] = [
            'original_unit_price' => $snapshot['original_unit_price'],
            'final_unit_price' => $snapshot['final_unit_price'],
            'original_line_total' => $snapshot['original_line_total'],
            'final_line_total' => $snapshot['final_line_total'],
            'price_override_mode' => $snapshot['price_override_mode'],
            'price_override_amount' => $snapshot['price_override_amount'],
            'price_override_reason' => $snapshot['price_override_reason'],
            'price_overridden_by' => $snapshot['price_overridden_by'],
            'price_overridden_at' => $snapshot['price_overridden_at'],
        ];
        $item->setAttribute('price_override_lines', $overrides);
    }


    protected function buildOrderPriceOverrideSnapshot(float $originalUnit, float $finalUnit, int $quantity, ?string $reason, ?int $userId, ?float $lineTotal = null, ?string $mode = null): array
    {
        $qty = max(1, $quantity);
        $originalUnit = round(max(0.0, $originalUnit), 2);
        $finalUnit = round(max(0.0, $finalUnit), 2);
        $originalLineTotal = round($originalUnit * $qty, 2);
        $adjustedLineTotal = $lineTotal !== null ? round(max(0.0, $lineTotal), 2) : round($finalUnit * $qty, 2);

        return [
            'original_unit_price' => $originalUnit,
            'original_unit_price_snapshot' => $originalUnit,
            'adjusted_unit_price' => $finalUnit,
            'final_unit_price' => $finalUnit,
            'unit_price_snapshot' => $finalUnit,
            'original_line_total' => $originalLineTotal,
            'adjusted_line_total' => $adjustedLineTotal,
            'final_line_total' => $adjustedLineTotal,
            'price_override_amount' => round($finalUnit - $originalUnit, 2),
            'price_override_reason' => $reason,
            'price_override_mode' => $mode ?: ($lineTotal !== null ? 'line_total' : 'unit_price'),
            'price_overridden_by' => $userId,
            'price_overridden_at' => now()->toIso8601String(),
        ];
    }

    protected function normalizeOverrideSnapshotForOrder(mixed $override, int $quantity = 1, ?float $fallbackFinal = null): ?array
    {
        if (! is_array($override)) {
            return null;
        }
        $qty = max(1, $quantity);
        $final = (float) ($override['final_unit_price'] ?? $override['adjusted_unit_price'] ?? $override['unit_price_snapshot'] ?? $fallbackFinal ?? 0);
        $original = (float) ($override['original_unit_price'] ?? $override['original_unit_price_snapshot'] ?? $final);
        $adjustedLine = isset($override['adjusted_line_total']) || isset($override['final_line_total'])
            ? (float) ($override['adjusted_line_total'] ?? $override['final_line_total'])
            : round($final * $qty, 2);

        return [
            ...$override,
            'original_unit_price' => round(max(0.0, $original), 2),
            'original_unit_price_snapshot' => round(max(0.0, $original), 2),
            'adjusted_unit_price' => round(max(0.0, $final), 2),
            'final_unit_price' => round(max(0.0, $final), 2),
            'unit_price_snapshot' => round(max(0.0, $final), 2),
            'original_line_total' => round(max(0.0, (float) ($override['original_line_total'] ?? ($original * $qty))), 2),
            'adjusted_line_total' => round(max(0.0, $adjustedLine), 2),
            'final_line_total' => round(max(0.0, $adjustedLine), 2),
            'price_override_mode' => $override['price_override_mode'] ?? 'unit_price',
        ];
    }

    public function updateServiceCartItemPrice(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'line_key' => ['required', 'string', 'max:180'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->serviceItems()->with(['bookingService'])->findOrFail($itemId);
        $lineKey = trim((string) $validated['line_key']);
        $newAmount = round((float) $validated['unit_price'], 2);
        $original = 0.0;
        if ($lineKey === 'main') {
            $original = (float) ($item->bookingService?->deposit_amount ?? 0);
            if ($original <= 0.0001 && $newAmount <= 0.0001) {
                return $this->respondError(__('This service deposit line is not chargeable.'), 422);
            }
        } elseif (str_starts_with($lineKey, 'addon:')) {
            $addonId = (int) substr($lineKey, 6);
            foreach ((array) ($item->addon_items_json ?? []) as $addon) {
                if ((int) ($addon['id'] ?? 0) === $addonId) {
                    $original = (float) ($addon['linked_deposit_amount'] ?? 0);
                    break;
                }
            }
            if ($addonId <= 0 || ($original <= 0.0001 && $newAmount <= 0.0001)) {
                return $this->respondError(__('This add-on deposit line is not chargeable.'), 422);
            }
        } else {
            return $this->respondError(__('Unknown service deposit line.'), 422);
        }
        $this->savePriceOverrideLine($item, $lineKey, $original, $newAmount, trim((string) ($validated['reason'] ?? '')) ?: null, (int) $request->user()->id);
        $item->save();
        return $this->posCartRefreshResponse($cart);
    }

    public function updateAppointmentSettlementCartItemPrice(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'line_key' => ['required', 'string', 'max:180'],
            'unit_price' => ['required', 'numeric', 'min:0'],
            'line_total' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $cart = $this->resolveCart((int) $request->user()->id)->loadMissing('appointmentSettlementItems.booking.service');
        $item = $cart->appointmentSettlementItems->firstWhere('id', $itemId);
        if (! $item || ! $item->booking) {
            return $this->respondError(__('Settlement line was not found.'), 404);
        }
        $summary = $this->resolveAppointmentFinancialSummary($item->booking);
        $lineKey = trim((string) $validated['line_key']);
        $original = $this->resolveAppointmentSettlementLineGross($summary, $lineKey);
        if ($original === null) {
            return $this->respondError(__('Settlement line was not found or is no longer payable.'), 422);
        }
        $addonLine = collect((array) ($summary['addon_settlement_items'] ?? []))
            ->first(fn (array $row) => (string) ($row['line_key'] ?? '') === $lineKey);
        $quantity = max(1, (int) ($addonLine['quantity'] ?? 1));
        $lineTotal = array_key_exists('line_total', $validated) && $validated['line_total'] !== null
            ? round((float) $validated['line_total'], 2)
            : null;
        $mode = $lineTotal !== null ? 'line_total' : 'unit_price';
        $this->savePriceOverrideLine(
            $item,
            $lineKey,
            (float) $original,
            round((float) $validated['unit_price'], 2),
            trim((string) ($validated['reason'] ?? '')) ?: null,
            (int) $request->user()->id,
            $quantity,
            $lineTotal,
            $mode,
        );
        $item->save();
        return $this->posCartRefreshResponse($cart);
    }

    public function updateCartItemDiscount(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_remark' => ['nullable', 'string', 'max:255'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->with(['variant.product', 'product'])->findOrFail($itemId);

        $discountType = $validated['discount_type'] ?? null;
        $discountValue = (float) ($validated['discount_value'] ?? 0);

        if (!$discountType || $discountValue <= 0) {
            $item->discount_type = null;
            $item->discount_value = 0;
            $item->discount_remark = null;
            $this->applyCartLineDiscountSnapshots($item, 0.0, null);
            $item->save();

            return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name']))]);
        }

        $isStaffUser = !empty($request->user()?->staff_id);
        $basePricing = $this->resolvePosCartItemPricing($item, $isStaffUser);
        $baseLineTotal = (float) ($basePricing['booking_product_base_line_total'] ?? $basePricing['line_total_after_promotion'] ?? $basePricing['effective_line_total']);

        if ($discountType === 'percentage' && ($discountValue < 0 || $discountValue > 100)) {
            return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
        }

        if ($discountType === 'fixed' && $discountValue > $baseLineTotal) {
            return $this->respondError(__('Fixed discount must not exceed line total.'), 422);
        }

        $discountAmount = $this->resolveManualDiscountAmount((string) $discountType, $discountValue, $baseLineTotal);
        $item->discount_type = $discountType;
        $item->discount_value = $discountValue;
        $item->discount_remark = isset($validated['discount_remark']) ? trim((string) $validated['discount_remark']) : null;
        $this->applyCartLineDiscountSnapshots($item, $discountAmount, max(0.0, $baseLineTotal - $discountAmount));
        $item->save();

        return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name']))]);
    }

    public function updateBookingProductOptionDiscount(Request $request, int $itemId, int $optionId)
    {
        $validated = $request->validate([
            'discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_remark' => ['nullable', 'string', 'max:255'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->items()->with(['bookingProduct.categories'])->findOrFail($itemId);

        if (strtolower((string) ($item->item_type ?? 'product')) !== 'booking_product') {
            return $this->respondError(__('Only booking product option discounts can be updated here.'), 422);
        }

        $snapshots = is_array($item->selected_booking_product_options) ? $item->selected_booking_product_options : [];
        $found = false;
        $lineTotal = 0.0;
        foreach ($snapshots as $questionIndex => $question) {
            if (! is_array($question)) {
                continue;
            }
            $options = is_array($question['options'] ?? null) ? $question['options'] : [];
            foreach ($options as $optionIndex => $option) {
                if ((int) ($option['id'] ?? 0) !== $optionId) {
                    continue;
                }
                $found = true;
                $lineTotal = round(max(0.0, (float) ($option['extra_price'] ?? 0)) * max(1, (int) $item->qty), 2);
                $discountType = $validated['discount_type'] ?? null;
                $discountValue = (float) ($validated['discount_value'] ?? 0);

                if (! $discountType || $discountValue <= 0) {
                    unset(
                        $option['discount_type'],
                        $option['discount_value'],
                        $option['discount_amount'],
                        $option['line_total_after_discount'],
                        $option['discount_remark']
                    );
                } else {
                    if ($discountType === 'percentage' && $discountValue > 100) {
                        return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
                    }
                    if ($discountType === 'fixed' && $discountValue > $lineTotal) {
                        return $this->respondError(__('Fixed discount must not exceed option line total.'), 422);
                    }
                    $discountAmount = $this->resolveManualDiscountAmount((string) $discountType, $discountValue, $lineTotal);
                    $option['discount_type'] = $discountType;
                    $option['discount_value'] = $discountValue;
                    $option['discount_amount'] = $discountAmount;
                    $option['line_total_after_discount'] = max(0.0, $lineTotal - $discountAmount);
                    $option['discount_remark'] = isset($validated['discount_remark']) ? trim((string) $validated['discount_remark']) : null;
                }

                $snapshots[$questionIndex]['options'][$optionIndex] = $option;
                break 2;
            }
        }

        if (! $found) {
            return $this->respondError(__('Booking product option was not found in this cart item.'), 404);
        }

        $item->selected_booking_product_options = $snapshots;
        $item->save();

        return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name']))]);
    }

    protected function appointmentSettlementLineKey(string $kind, array $line, int $index): string
    {
        $identity = $kind === 'service'
            ? ($line['linked_booking_service_id'] ?? $line['id'] ?? $index)
            : (($line['service_ref'] ?? 'original') . ':' . ($line['id'] ?? $line['name'] ?? $index));

        return sprintf('%s:%s:%d', $kind, preg_replace('/[^A-Za-z0-9_.:-]+/', '-', (string) $identity), $index);
    }

    protected function normalizeAppointmentSettlementDiscountLines(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $lineKey => $discount) {
            if (! is_string($lineKey) || ! is_array($discount)) {
                continue;
            }
            $type = $discount['discount_type'] ?? null;
            $amount = (float) ($discount['discount_amount'] ?? 0);
            $discountValue = (float) ($discount['discount_value'] ?? 0);
            if (! in_array($type, ['fixed', 'percentage'], true) || $discountValue <= 0) {
                continue;
            }
            $normalized[$lineKey] = [
                'discount_type' => $type,
                'discount_value' => $discountValue,
                'discount_amount' => max(0.0, $amount),
                'discount_remark' => $discount['discount_remark'] ?? null,
            ];
        }

        return $normalized;
    }

    protected function resolveAppointmentSettlementLineGross(array $summary, string $lineKey): ?float
    {
        foreach ((array) ($summary['main_service_settlement_items'] ?? []) as $line) {
            if ((string) ($line['line_key'] ?? '') === $lineKey) {
                return $this->resolveAppointmentSettlementLineReferenceGross($line);
            }
        }

        foreach ((array) ($summary['addon_settlement_items'] ?? []) as $line) {
            if ((string) ($line['line_key'] ?? '') === $lineKey) {
                return $this->resolveAppointmentSettlementLineReferenceGross($line);
            }
        }

        return null;
    }

    protected function resolveAppointmentSettlementLineReferenceGross(array $line): float
    {
        $balanceDue = max(0.0, (float) ($line['balance_due'] ?? 0));
        if ($balanceDue > 0.0001) {
            return $balanceDue;
        }

        $gross = max(0.0, (float) ($line['gross_amount'] ?? $line['extra_price'] ?? 0));
        if ($gross > 0.0001) {
            return $gross;
        }

        // Unfinalized range / unset lines still exist — allow cart price override with zero reference.
        return 0.0;
    }

    protected function resolveAppointmentSettlementLineDiscount(PosCartAppointmentSettlementItem $item, string $lineKey, float $gross): array
    {
        $discountLines = $this->normalizeAppointmentSettlementDiscountLines($item->discount_lines ?? []);
        $discount = $discountLines[$lineKey] ?? null;
        if (! $discount) {
            return [
                'discount_type' => null,
                'discount_value' => 0.0,
                'discount_amount' => 0.0,
                'discount_remark' => null,
                'line_total_after_discount' => $gross,
            ];
        }

        $amount = $this->resolveManualDiscountAmount((string) $discount['discount_type'], (float) $discount['discount_value'], $gross);

        return [
            'discount_type' => $discount['discount_type'],
            'discount_value' => (float) $discount['discount_value'],
            'discount_amount' => min($gross, $amount),
            'discount_remark' => $discount['discount_remark'] ?? null,
            'line_total_after_discount' => max(0.0, $gross - min($gross, $amount)),
        ];
    }

    protected function resolvePackageCartItemGross(PosCartPackageItem $item): float
    {
        return round((float) ($item->price_override_line_total ?? (((float) $item->price_snapshot) * max(1, (int) $item->qty))), 2);
    }

    public function updatePackageCartItemDiscount(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_remark' => ['nullable', 'string', 'max:255'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id);
        $item = $cart->packageItems()->findOrFail($itemId);

        $lineTotal = $this->resolvePackageCartItemGross($item);
        return $this->saveNonProductLineDiscount($cart, $item, $validated, $lineTotal);
    }

    public function updateAppointmentSettlementCartItemDiscount(Request $request, int $itemId)
    {
        $validated = $request->validate([
            'line_key' => ['nullable', 'string', 'max:180'],
            'discount_type' => ['nullable', 'in:percentage,fixed'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'discount_remark' => ['nullable', 'string', 'max:255'],
        ]);

        $cart = $this->resolveCart((int) $request->user()->id)->loadMissing('appointmentSettlementItems.booking.service');
        $item = $cart->appointmentSettlementItems->firstWhere('id', $itemId);
        if (! $item) {
            abort(404);
        }

        $booking = $item->booking;
        if (! $booking) {
            return $this->respondError(__('Booking not found for settlement line.'), 422);
        }

        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $lineKey = trim((string) ($validated['line_key'] ?? ''));
        if ($lineKey !== '') {
            $lineTotal = $this->resolveAppointmentSettlementLineGross($summary, $lineKey);
            if ($lineTotal === null) {
                return $this->respondError(__('Settlement line was not found or is no longer payable.'), 422);
            }

            return $this->saveAppointmentSettlementLineDiscount($cart, $item, $validated, (float) $lineTotal, $lineKey);
        }

        return $this->respondError(__('Settlement discounts must be applied to an individual settlement line.'), 422);
    }

    protected function saveAppointmentSettlementLineDiscount(PosCart $cart, PosCartAppointmentSettlementItem $item, array $validated, float $lineTotal, string $lineKey)
    {
        $discountType = $validated['discount_type'] ?? null;
        $discountValue = (float) ($validated['discount_value'] ?? 0);
        $discountLines = $this->normalizeAppointmentSettlementDiscountLines($item->discount_lines ?? []);

        if (!$discountType || $discountValue <= 0) {
            unset($discountLines[$lineKey]);
        } else {
            if ($discountType === 'percentage' && $discountValue > 100) {
                return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
            }
            if ($discountType === 'fixed' && $discountValue > $lineTotal) {
                return $this->respondError(__('Fixed discount must not exceed line total.'), 422);
            }

            $discountAmount = $this->resolveManualDiscountAmount((string) $discountType, $discountValue, $lineTotal);
            $discountLines[$lineKey] = [
                'discount_type' => $discountType,
                'discount_value' => $discountValue,
                'discount_amount' => $discountAmount,
                'discount_remark' => isset($validated['discount_remark']) ? trim((string) $validated['discount_remark']) : null,
            ];
        }

        $item->discount_lines = empty($discountLines) ? null : $discountLines;
        $item->discount_type = null;
        $item->discount_value = 0;
        $item->discount_remark = null;
        $item->save();

        return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name', 'appointmentSettlementItems.booking.service', 'appointmentSettlementItems.booking.customer', 'appointmentSettlementItems.booking.staff']))]);
    }

    protected function saveNonProductLineDiscount(PosCart $cart, Model $item, array $validated, float $lineTotal)
    {
        $discountType = $validated['discount_type'] ?? null;
        $discountValue = (float) ($validated['discount_value'] ?? 0);

        if (!$discountType || $discountValue <= 0) {
            $item->discount_type = null;
            $item->discount_value = 0;
            $item->discount_remark = null;
            $this->applyCartLineDiscountSnapshots($item, 0.0, null);
            $item->save();

            return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name', 'appointmentSettlementItems.booking.service', 'appointmentSettlementItems.booking.customer', 'appointmentSettlementItems.booking.staff']))]);
        }

        if ($discountType === 'percentage' && $discountValue > 100) {
            return $this->respondError(__('Percentage discount must be between 0 and 100.'), 422);
        }
        if ($discountType === 'fixed' && $discountValue > $lineTotal) {
            return $this->respondError(__('Fixed discount must not exceed line total.'), 422);
        }

        $discountAmount = $this->resolveManualDiscountAmount((string) $discountType, $discountValue, $lineTotal);
        $item->discount_type = $discountType;
        $item->discount_value = $discountValue;
        $item->discount_remark = isset($validated['discount_remark']) ? trim((string) $validated['discount_remark']) : null;
        $this->applyCartLineDiscountSnapshots($item, $discountAmount, max(0.0, $lineTotal - $discountAmount));
        $item->save();

        return $this->respond(['cart' => $this->serializeCart($cart->fresh()->load(['items.variant.product', 'items.product', 'items.bookingProduct.categories', 'serviceItems.bookingService', 'serviceItems.assignedStaff', 'serviceItems.customer:id,name', 'packageItems.servicePackage', 'packageItems.customer:id,name', 'appointmentSettlementItems.booking.service', 'appointmentSettlementItems.booking.customer', 'appointmentSettlementItems.booking.staff']))]);
    }

    protected function applyCartLineDiscountSnapshots(Model $item, float $discountAmount, ?float $lineTotalAfterDiscount): void
    {
        $table = $item->getTable();
        if (Schema::hasColumn($table, 'discount_amount')) {
            $item->setAttribute('discount_amount', round(max(0.0, $discountAmount), 2));
        }
        if (Schema::hasColumn($table, 'line_total_after_discount')) {
            $item->setAttribute('line_total_after_discount', $lineTotalAfterDiscount === null ? null : round(max(0.0, $lineTotalAfterDiscount), 2));
        }
    }

    public function checkout(Request $request, OrderPaymentService $orderPaymentService)
    {
        $this->mergeJsonPayload($request);

        $hasPaymentsPayload = is_array($request->input('payments')) && count((array) $request->input('payments')) > 0;

        $validated = $request->validate(array_merge([
            'payment_method' => $hasPaymentsPayload
                ? ['nullable', 'string', 'max:50']
                : ['nullable', 'in:cash,qrpay,billplz_credit_card,credit_card,customer_balance'],
            'payments' => ['nullable', 'array'],
            'payments.*.method' => ['required_with:payments', 'string', 'in:cash,qrpay,credit_card,billplz_credit_card,customer_balance'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'gt:0'],
            'qr_payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'member_id' => ['nullable', 'integer', 'exists:customers,id'],
            'guest_name' => ['nullable', 'string', 'max:255'],
            'guest_phone' => ['nullable', 'string', 'max:32'],
            'guest_email' => ['nullable', 'string', 'email', 'max:255'],
            'items' => ['nullable', 'array'],
            'items.*.cart_item_id' => ['nullable', 'integer'],
            'items.*.staff_splits' => ['nullable', 'array'],
            'items.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'items.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'items.*.line_staff_splits' => ['nullable', 'array'],
            'items.*.line_staff_splits.*.line_key' => ['nullable', 'string', 'max:255'],
            'items.*.line_staff_splits.*.line_type' => ['required_with:items.*.line_staff_splits', 'string', 'max:80'],
            'items.*.line_staff_splits.*.line_ref_id' => ['nullable'],
            'items.*.line_staff_splits.*.staff_splits' => ['nullable', 'array'],
            'items.*.line_staff_splits.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'items.*.line_staff_splits.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'service_items' => ['nullable', 'array'],
            'service_items.*.type' => ['nullable', 'in:service'],
            'service_items.*.cart_service_item_id' => ['nullable', 'integer'],
            'service_items.*.booking_service_id' => ['nullable', 'integer', 'exists:booking_services,id'],
            'service_items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'service_items.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'service_items.*.assigned_staff_id' => ['nullable', 'integer', 'exists:staffs,id'],
            'service_items.*.start_at' => ['nullable', 'date'],
            'service_items.*.service_commission_rate_used' => ['nullable', 'numeric', 'min:0'],
            'service_items.*.line_staff_splits' => ['nullable', 'array'],
            'service_items.*.line_staff_splits.*.line_key' => ['nullable', 'string', 'max:255'],
            'service_items.*.line_staff_splits.*.line_type' => ['required_with:service_items.*.line_staff_splits', 'string', 'max:80'],
            'service_items.*.line_staff_splits.*.line_ref_id' => ['nullable'],
            'service_items.*.line_staff_splits.*.staff_splits' => ['nullable', 'array'],
            'service_items.*.line_staff_splits.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'service_items.*.line_staff_splits.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'settlement_line_staff_splits' => ['nullable', 'array'],
            'settlement_line_staff_splits.*.settlement_cart_item_id' => ['nullable', 'integer'],
            'settlement_line_staff_splits.*.line_key' => ['nullable', 'string', 'max:255'],
            'settlement_line_staff_splits.*.line_type' => ['required_with:settlement_line_staff_splits', 'string', 'max:80'],
            'settlement_line_staff_splits.*.line_ref_id' => ['nullable'],
            'settlement_line_staff_splits.*.staff_splits' => ['nullable', 'array'],
            'settlement_line_staff_splits.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'settlement_line_staff_splits.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:0', 'max:100'],
            'package_items' => ['nullable', 'array'],
            'package_items.*.type' => ['nullable', 'in:service_package'],
            'package_items.*.cart_package_item_id' => ['nullable', 'integer'],
            'package_items.*.service_package_id' => ['nullable', 'integer', 'exists:service_packages,id'],
            'package_items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'package_items.*.snapshot_name' => ['nullable', 'string', 'max:255'],
            'package_items.*.snapshot_price' => ['nullable', 'numeric', 'min:0'],
            'package_items.*.customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'package_items.*.staff_splits' => ['nullable', 'array'],
            'package_items.*.staff_splits.*.staff_id' => ['required', 'integer', 'exists:staffs,id'],
            'package_items.*.staff_splits.*.share_percent' => ['required', 'integer', 'min:1', 'max:100'],
        ], $this->posStaffSplitAmountValidationRules()));

        $cart = $this->resolveCart((int) $request->user()->id)->load([
            'items.variant.product',
            'items.product',
            'serviceItems.bookingService',
            'serviceItems.assignedStaff:id,name,is_active',
            'serviceItems.customer:id,name',
            'packageItems.servicePackage',
            'packageItems.customer:id,name',
            'appointmentSettlementItems.booking.customer:id,name',
            'appointmentSettlementItems.booking.service:id,name,cn_name,cn_name,cn_name,service_price,price,price_mode,price_range_min,price_range_max,service_type',
            'appointmentSettlementItems.booking.staff:id,name',
        ]);
        if ($cart->items->isEmpty() && $cart->serviceItems->isEmpty() && $cart->packageItems->isEmpty() && $cart->appointmentSettlementItems->isEmpty()) {
            return $this->respondError(__('POS cart is empty.'), 422);
        }

        $serviceItemsPayload = collect($validated['service_items'] ?? []);
        if ($serviceItemsPayload->isNotEmpty()) {
            $servicePayloadByCartId = $serviceItemsPayload
                ->filter(fn (array $item) => !empty($item['cart_service_item_id']))
                ->keyBy(fn (array $item) => (int) $item['cart_service_item_id']);

            foreach ($cart->serviceItems as $serviceItem) {
                $payloadItem = $servicePayloadByCartId->get((int) $serviceItem->id);
                if (!$payloadItem) {
                    continue;
                }

                if (!empty($payloadItem['booking_service_id']) && (int) $payloadItem['booking_service_id'] !== (int) $serviceItem->booking_service_id) {
                    return $this->respondError(__('Service item mismatch in checkout payload.'), 422);
                }

                if (!empty($payloadItem['assigned_staff_id']) && (int) $payloadItem['assigned_staff_id'] !== (int) ($serviceItem->assigned_staff_id ?? 0)) {
                    return $this->respondError(__('Assigned staff mismatch in checkout payload.'), 422);
                }

                if (!empty($payloadItem['customer_id']) && (int) $payloadItem['customer_id'] !== (int) ($serviceItem->customer_id ?? 0)) {
                    return $this->respondError(__('Customer mismatch in checkout payload.'), 422);
                }
            }
        }

        $packageItemsPayload = collect($validated['package_items'] ?? []);
        if ($packageItemsPayload->isNotEmpty()) {
            $packagePayloadByCartId = $packageItemsPayload
                ->filter(fn (array $item) => !empty($item['cart_package_item_id']))
                ->keyBy(fn (array $item) => (int) $item['cart_package_item_id']);


            $packagePayloadByCartId = collect($validated['package_items'] ?? [])
                ->filter(fn (array $item) => !empty($item['cart_package_item_id']))
                ->keyBy(fn (array $item) => (int) $item['cart_package_item_id']);

            foreach ($cart->packageItems as $packageItem) {
                $payloadItem = $packagePayloadByCartId->get((int) $packageItem->id);
                if (!$payloadItem) {
                    continue;
                }

                if (!empty($payloadItem['type']) && (string) $payloadItem['type'] !== 'service_package') {
                    return $this->respondError(__('Invalid package item type in checkout payload.'), 422);
                }

                if (!empty($payloadItem['service_package_id']) && (int) $payloadItem['service_package_id'] !== (int) $packageItem->service_package_id) {
                    return $this->respondError(__('Package item mismatch in checkout payload.'), 422);
                }

                if (!empty($payloadItem['customer_id']) && (int) $payloadItem['customer_id'] !== (int) ($packageItem->customer_id ?? 0)) {
                    return $this->respondError(__('Package member mismatch in checkout payload.'), 422);
                }

                $splitRows = collect($payloadItem['staff_splits'] ?? [])->values();
                if ($splitRows->isEmpty()) {
                    return $this->respondError(__('Staff split is required for service package checkout.'), 422);
                }

                $sum = (int) $splitRows->sum(fn (array $split) => (int) ($split['share_percent'] ?? 0));
                $uniqueCount = $splitRows->pluck('staff_id')->filter()->unique()->count();
                if ($sum !== 100 || $uniqueCount !== $splitRows->count()) {
                    return $this->respondError(__('Invalid service package staff split. Total must be 100% and staffs must be unique.'), 422);
                }
            }
        }

        [$order, $receiptUrl, $purchasedPackageLines, $confirmedBookingIds, $bookingRefunds, $checkedOutBookings] = DB::transaction(function () use ($validated, $cart, $request, $orderPaymentService) {
            $checkoutShift = PosCashShift::query()
                ->where('store_location_id', (int) $cart->store_location_id)
                ->where('event_type', PosCashShift::EVENT_OPEN)
                ->whereDoesntHave('closeEvent')
                ->lockForUpdate()->latest('opened_at')->first();
            if (! $checkoutShift) {
                throw ValidationException::withMessages(['store_location_id' => __('No open Cash Shift exists for the POS cart Branch.')]);
            }
            $confirmedBookingIds = [];
            $packageCustomerIds = $cart->packageItems
                ->pluck('customer_id')
                ->filter(fn ($id) => !empty($id))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            if ($packageCustomerIds->count() > 1) {
                abort(422, __('All package items in one checkout must belong to the same member.'));
            }

            $packageCustomerId = $packageCustomerIds->first();
            $customerId = !empty($validated['member_id']) ? (int) $validated['member_id'] : ($packageCustomerId ?: null);

            $checkoutGuestName = trim((string) ($validated['guest_name'] ?? ''));
            $checkoutGuestPhone = trim((string) ($validated['guest_phone'] ?? ''));
            $checkoutGuestEmail = trim((string) ($validated['guest_email'] ?? ''));
            $checkoutUnknownGuest = str_starts_with(strtoupper($checkoutGuestName), 'UNKNOWN');
            if ($checkoutUnknownGuest) {
                $customerId = null;
                $checkoutGuestPhone = '';
                $checkoutGuestEmail = '';
            }

            if ($cart->packageItems->isNotEmpty() && empty($customerId)) {
                if ($checkoutUnknownGuest) {
                    abort(422, __('Unknown guest checkout cannot be used when a service package is in the cart. Assign a member first.'));
                }
                abort(422, __('Please assign member before purchasing service package.'));
            }

            if (!empty($customerId) && !empty($packageCustomerId) && (int) $customerId !== (int) $packageCustomerId) {
                abort(422, __('Selected checkout member does not match package member.'));
            }

            if ($cart->appointmentSettlementItems->isNotEmpty()) {
                foreach ($cart->appointmentSettlementItems as $settlementItem) {
                    $stlBooking = $settlementItem->booking;
                    if (! $stlBooking) {
                        continue;
                    }
                    $summary = $this->resolveAppointmentFinancialSummary($stlBooking);
                    $hasUnfinalizedRangePrice = (bool) ($summary['requires_settled_amount'] ?? false)
                        || collect($summary['main_services'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false))
                        || collect($summary['add_ons'] ?? [])->contains(fn ($item) => ($item['price_mode'] ?? null) === 'range' && ! (bool) ($item['price_finalized'] ?? false));
                    if ($hasUnfinalizedRangePrice) {
                        abort(422, __('Range pricing — please set final price before checkout.'));
                    }
                }

                $settlementCustomerIds = $cart->appointmentSettlementItems
                    ->map(fn (PosCartAppointmentSettlementItem $row) => (int) ($row->booking?->customer_id ?? 0))
                    ->filter(fn (int $id) => $id > 0)
                    ->unique()
                    ->values();

                if ($settlementCustomerIds->count() > 1) {
                    abort(422, __(PosSettlementCustomerIdentity::CONFLICT_MESSAGE));
                }

                if ($settlementCustomerIds->count() === 1) {
                    $settlementCustomerId = (int) $settlementCustomerIds->first();
                    if (empty($customerId)) {
                        $customerId = $settlementCustomerId;
                    }
                    if ((int) $customerId !== $settlementCustomerId) {
                        abort(422, __('Selected checkout member does not match settlement member.'));
                    }
                } elseif ($settlementCustomerIds->count() === 0) {
                    // Guest settlement: allow checkout without member, but do not allow mixing with packages.
                    if ($cart->packageItems->isNotEmpty()) {
                        abort(422, __('Cannot checkout guest settlement together with service packages.'));
                    }
                    // An optional checkout member remains an Order/receipt/points
                    // recipient and does not become the owner of guest bookings.
                }
            }

            $isStaffUser = !empty($request->user()?->staff_id);

            $cartPricing = $this->buildCartPricing($cart, $isStaffUser);
            $packageSubtotal = (float) $cart->packageItems->sum(function (PosCartPackageItem $item) {
                $lineTotal = $this->resolvePackageCartItemGross($item);
                $discountAmount = $this->resolveManualDiscountAmount((string) ($item->discount_type ?? ''), (float) ($item->discount_value ?? 0), $lineTotal);
                return max(0.0, $lineTotal - $discountAmount);
            });
            $depositTotal = $this->resolvePosBookingDepositForCart($cart);
            $settlementTotal = (float) $cart->appointmentSettlementItems->sum(function (PosCartAppointmentSettlementItem $row) {
                $booking = $row->booking;
                if (! $booking) return 0.0;
                $summary = $this->resolveAppointmentFinancialSummary($booking);
                $lineTotal = max(0.0, (float) ($summary['balance_due'] ?? 0));
                $discountLines = $this->normalizeAppointmentSettlementDiscountLines($row->discount_lines ?? []);
                if (! empty($discountLines)) {
                    $lineDiscountTotal = 0.0;
                    foreach ((array) ($summary['main_service_settlement_items'] ?? []) as $line) {
                        $gross = max(0.0, (float) ($line['balance_due'] ?? 0));
                        $discount = $this->resolveAppointmentSettlementLineDiscount($row, (string) ($line['line_key'] ?? ''), $gross);
                        $lineDiscountTotal += (float) ($discount['discount_amount'] ?? 0);
                    }
                    foreach ((array) ($summary['addon_settlement_items'] ?? []) as $line) {
                        $gross = max(0.0, (float) ($line['balance_due'] ?? 0));
                        $discount = $this->resolveAppointmentSettlementLineDiscount($row, (string) ($line['line_key'] ?? ''), $gross);
                        $lineDiscountTotal += (float) ($discount['discount_amount'] ?? 0);
                    }

                    return max(0.0, $lineTotal - round($lineDiscountTotal, 2));
                }

                $discountAmount = $this->resolveManualDiscountAmount((string) ($row->discount_type ?? ''), (float) ($row->discount_value ?? 0), $lineTotal);
                return max(0.0, $lineTotal - $discountAmount);
            });
            $subtotal = (float) $cartPricing['subtotal'] + $packageSubtotal + $depositTotal + $settlementTotal;
            $discountTotal = 0.0;
            $voucherData = null;

            if (!empty($cart->voucher_code)) {
                $customer = !empty($customerId) ? Customer::query()->find((int) $customerId) : null;
                $customerVoucher = null;
                if (!empty($cart->customer_voucher_id) && $customer) {
                    $customerVoucher = CustomerVoucher::query()
                        ->with('voucher')
                        ->where('id', (int) $cart->customer_voucher_id)
                        ->where('customer_id', $customer->id)
                        ->first();
                }

                $voucherResult = $this->voucherEligibilityService->validateVoucherForCart(
                    (string) $cart->voucher_code,
                    $customer,
                    $this->serializeCartItemsForVoucher($cart),
                    (float) $subtotal,
                    $customerVoucher,
                );

                if ($voucherResult['is_valid']) {
                    $discountTotal = (float) ($voucherResult['discount_amount'] ?? 0);
                    $voucherData = [
                        'id' => $voucherResult['voucher']['id'] ?? null,
                        'customer_voucher_id' => $voucherResult['customer_voucher_id'] ?? null,
                        'code' => $voucherResult['voucher']['code'] ?? $cart->voucher_code,
                        'scope_snapshot' => [
                            'scope_type' => $voucherResult['voucher']['scope_type'] ?? 'all',
                            'eligible_subtotal' => $voucherResult['eligible_subtotal'] ?? 0,
                            'affected_items' => $voucherResult['affected_items'] ?? [],
                            'display_scope_text' => $voucherResult['display_scope_text'] ?? null,
                        ],
                    ];
                }
            }

            $grandTotal = max(0, $subtotal - $discountTotal);
            $paymentRows = $this->resolveOrderPaymentRows($validated, $grandTotal);
            app(\App\Services\PosPaymentMethodService::class)->assertAllowed((int) $cart->store_location_id, $paymentRows);

            $guestName = trim((string) ($validated['guest_name'] ?? ''));
            $guestPhone = trim((string) ($validated['guest_phone'] ?? ''));
            $guestEmail = trim((string) ($validated['guest_email'] ?? ''));
            $hasGuestPayload = $guestName !== '' || $guestPhone !== '' || $guestEmail !== '';
            if ($hasGuestPayload) {
                $isUnknownGuest = str_starts_with(strtoupper($guestName), 'UNKNOWN');
                if ($guestName === '' && $guestPhone === '' && $guestEmail === '') {
                    $guestName = 'UNKNOWN';
                    $isUnknownGuest = true;
                }
                if (! $isUnknownGuest && $guestName === '') {
                    abort(422, __('Guest name is required when providing guest details.'));
                }
                if ($guestPhone !== '' && ! $isUnknownGuest && ! preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                    abort(422, __('Invalid guest phone.'));
                }
                if ($isUnknownGuest) {
                    $guestPhone = '';
                    $guestEmail = '';
                }
            }

            if (empty($customerId) && ! $hasGuestPayload) {
                $guestLine = $cart->serviceItems->first(function (PosCartServiceItem $item) {
                    return empty($item->customer_id)
                        && trim((string) ($item->guest_name ?? '')) !== '';
                });
                if ($guestLine) {
                    $guestName = trim((string) ($guestLine->guest_name ?? ''));
                    $guestPhone = trim((string) ($guestLine->guest_phone ?? ''));
                    $guestEmail = trim((string) ($guestLine->guest_email ?? ''));
                    if (str_starts_with(strtoupper($guestName), 'UNKNOWN')) {
                        $guestPhone = '';
                        $guestEmail = '';
                        $hasGuestPayload = true;
                    } elseif ($guestName !== '') {
                        $hasGuestPayload = true;
                    }
                }
            }
            if (empty($customerId) && ! $hasGuestPayload && $cart->appointmentSettlementItems->isNotEmpty()) {
                $guestBooking = $cart->appointmentSettlementItems
                    ->map(fn (PosCartAppointmentSettlementItem $row) => $row->booking)
                    ->filter()
                    ->first(function (Booking $booking) {
                        return empty($booking->customer_id)
                            && $this->resolvePosGuestIdentityKey($booking) !== null;
                    });
                if ($guestBooking) {
                    $guestName = trim((string) ($guestBooking->guest_name ?? ''));
                    $guestPhone = trim((string) ($guestBooking->guest_phone ?? ''));
                    $guestEmail = trim((string) ($guestBooking->guest_email ?? ''));
                    if (str_starts_with(strtoupper($guestName), 'UNKNOWN')) {
                        $guestPhone = '';
                        $guestEmail = '';
                        $hasGuestPayload = true;
                    } elseif ($guestName !== '' && $guestPhone !== '' && $guestEmail !== '' && preg_match('/^\+?[0-9]{8,15}$/', $guestPhone)) {
                        $hasGuestPayload = true;
                    } elseif ($guestName !== '') {
                        $hasGuestPayload = true;
                    }
                }
            }

            $invoiceProfile = SettingService::get('ecommerce.invoice_profile', []);
            $walkInBillTo = data_get($invoiceProfile, 'pos_walk_in_bill_to', [
                'name' => 'Loyalty Tester',
                'phone' => '0123456789',
                'email' => 'loyalty.tester@example.com',
            ]);

            $posBillingName = null;
            $posBillingPhone = null;
            $posPaymentMeta = null;
            if (! empty($customerId)) {
                // Invoice "Bill To" uses customer relation when member is assigned.
            } elseif ($hasGuestPayload) {
                $posBillingName = $guestName;
                $posBillingPhone = $guestPhone;
                $posPaymentMeta = ['pos_billing_email' => $guestEmail];
            } else {
                $posBillingName = (string) (data_get($walkInBillTo, 'name') ?: 'Loyalty Tester');
                $posBillingPhone = (string) (data_get($walkInBillTo, 'phone') ?: '');
                $posPaymentMeta = ['pos_billing_email' => (string) (data_get($walkInBillTo, 'email') ?: '')];
            }

            $order = Order::create([
                'order_number' => $this->generateOrderNumber(),
                'customer_id' => $customerId,
                'created_by_user_id' => $request->user()->id,
                'store_location_id' => $cart->store_location_id,
                'status' => 'completed',
                'payment_status' => 'paid',
                'payment_method' => $this->orderPaymentMethodForRows($paymentRows),
                'payment_provider' => 'manual',
                'subtotal' => $subtotal,
                'discount_total' => $discountTotal,
                'shipping_fee' => 0,
                'grand_total' => $grandTotal,
                'pickup_or_shipping' => 'in_store',
                'pickup_store_id' => null,
                'billing_name' => $posBillingName,
                'billing_phone' => $posBillingPhone,
                'payment_meta' => $posPaymentMeta,
                'placed_at' => now(),
                'paid_at' => now(),
                'completed_at' => now(),
                'notes' => 'POS checkout by staff #' . $request->user()->id . ' | booking_deposit=' . number_format((float) $depositTotal, 2, '.', ''),
                'promotion_snapshot' => $cartPricing['promotions'] ?? [],
            ]);

            $purchasedPackageLines = [];

            $packagePayloadByCartId = collect($validated['package_items'] ?? [])
                ->filter(fn (array $item) => !empty($item['cart_package_item_id']))
                ->keyBy(fn (array $item) => (int) $item['cart_package_item_id']);

            $staffSplitsByCartItemId = collect($validated['items'] ?? [])->mapWithKeys(function (array $item) {
                $cartItemId = isset($item['cart_item_id']) ? (int) $item['cart_item_id'] : 0;
                return $cartItemId > 0 ? [$cartItemId => collect($item['staff_splits'] ?? [])->values()->all()] : [];
            });

            $lineStaffSplitsByCartItemId = collect($validated['items'] ?? [])->mapWithKeys(function (array $item) {
                $cartItemId = isset($item['cart_item_id']) ? (int) $item['cart_item_id'] : 0;
                return $cartItemId > 0 ? [$cartItemId => collect($item['line_staff_splits'] ?? [])->values()->all()] : [];
            });

            $lineStaffSplitsByServiceItemId = collect($validated['service_items'] ?? [])->mapWithKeys(function (array $item) {
                $cartServiceItemId = isset($item['cart_service_item_id']) ? (int) $item['cart_service_item_id'] : 0;
                return $cartServiceItemId > 0 ? [$cartServiceItemId => collect($item['line_staff_splits'] ?? [])->values()->all()] : [];
            });

            $bookingRefunds = [];

            $lineStaffSplitsBySettlementItemId = collect($validated['settlement_line_staff_splits'] ?? [])
                ->groupBy(fn (array $line) => (int) ($line['settlement_cart_item_id'] ?? 0));

            $staffIds = $staffSplitsByCartItemId
                ->flatMap(fn (array $splits) => collect($splits)->pluck('staff_id'))
                ->merge($lineStaffSplitsByCartItemId->flatMap(fn (array $lines) => collect($lines)->flatMap(fn (array $line) => collect($line['staff_splits'] ?? [])->pluck('staff_id'))))
                ->merge($lineStaffSplitsByServiceItemId->flatMap(fn (array $lines) => collect($lines)->flatMap(fn (array $line) => collect($line['staff_splits'] ?? [])->pluck('staff_id'))))
                ->merge($lineStaffSplitsBySettlementItemId->flatMap(fn ($lines) => collect($lines)->flatMap(fn (array $line) => collect($line['staff_splits'] ?? [])->pluck('staff_id'))))
                ->merge(collect($validated['package_items'] ?? [])->flatMap(fn (array $item) => collect($item['staff_splits'] ?? [])->pluck('staff_id')))
                ->filter()
                ->map(fn ($staffId) => (int) $staffId)
                ->unique()
                ->values();

            $staffCommissionRates = DB::table('staffs')
                ->whereIn('id', $staffIds)
                ->pluck('service_commission_rate', 'id')
                ->map(fn ($rate) => (float) $rate)
                ->all();

            $persistOrderItemLineSplits = function (OrderItem $orderItem, $splits, string $lineType, ?string $lineRefId, float $amountBasis, array $snapshot = []) use ($staffCommissionRates): void {
                $normalized = app(StaffSplitNormalizer::class)->normalizeIncoming(is_array($splits) ? $splits : [], $amountBasis);
                if ($normalized['error']) {
                    abort(422, $normalized['error']);
                }
                $splitRows = collect($normalized['splits'] ?? [])->values();

                if ($splitRows->isEmpty()) {
                    return;
                }

                foreach ($splitRows as $split) {
                    OrderItemStaffSplit::query()->create([
                        'order_item_id' => (int) $orderItem->id,
                        'line_type' => $lineType,
                        'line_ref_id' => $lineRefId,
                        'staff_id' => (int) $split['staff_id'],
                        'share_percent' => (int) $split['share_percent'],
                        'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                        'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                        'amount_basis' => round(max(0, $amountBasis), 2),
                        'commission_rate_snapshot' => (float) ($staffCommissionRates[(int) $split['staff_id']] ?? 0),
                        'snapshot' => $snapshot,
                    ]);
                }
            };

            $findLineSplitPayload = fn ($linePayloads, string $lineKey) => StaffSplitNormalizer::findLineStaffSplitPayload($linePayloads ?? [], $lineKey);

            $resolveLineSplits = function ($linePayloads, string $lineKey, $fallbackSplits = []) use ($findLineSplitPayload) {
                $payload = $findLineSplitPayload($linePayloads, $lineKey);

                return $payload ? collect($payload['staff_splits'] ?? [])->values()->all() : collect($fallbackSplits ?? [])->values()->all();
            };

            $lineSplitSource = function ($linePayloads, string $lineKey, string $fallbackSource = 'inherited') use ($findLineSplitPayload): string {
                return $findLineSplitPayload($linePayloads, $lineKey) ? 'explicit' : $fallbackSource;
            };

            $serviceClaimStatuses = $this->resolveServiceItemClaimStatuses($cart);
            $depositBreakdown = $this->resolvePosBookingDepositBreakdown($cart, $serviceClaimStatuses);
            $depositByServiceItemId = collect($depositBreakdown['deposit_by_service_item'] ?? [])
                ->mapWithKeys(fn ($amount, $id) => [(int) $id => (float) $amount])
                ->all();
            $depositAddonByServiceItemId = collect($depositBreakdown['deposit_by_service_item_addons'] ?? [])
                ->mapWithKeys(fn ($rows, $id) => [(int) $id => is_array($rows) ? $rows : []])
                ->all();

            foreach ($cart->items as $item) {
                $itemType = strtoupper((string) ($item->item_type ?? 'product'));
                if ($itemType === 'BOOKING_PRODUCT' || $itemType === 'booking_product') {
                    $bookingProduct = BookingProduct::query()
                        ->where('is_active', true)
                        ->find((int) ($item->booking_product_id ?? 0));
                    if (! $bookingProduct) {
                        abort(422, __('Booking product is not available for checkout.'));
                    }

                    $itemSplits = collect($staffSplitsByCartItemId->get((int) $item->id, []));
                    $pricing = $cartPricing['items'][(int) $item->id] ?? $this->resolvePosCartItemPricing($item, $isStaffUser);
                    $lineTotal = round((float) ($pricing['line_total_snapshot'] ?? (((float) $item->price_snapshot) * (int) $item->qty)), 2);
                    $lineNetTotal = round((float) ($pricing['line_total_after_discount'] ?? $pricing['effective_line_total'] ?? $lineTotal), 2);
                    $effectiveUnitPrice = (int) $item->qty > 0 ? round($lineNetTotal / (int) $item->qty, 2) : 0.0;
                    $orderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'line_type' => 'booking_product',
                        'product_id' => null,
                        'product_variant_id' => null,
                        'product_name_snapshot' => (string) $bookingProduct->name,
                        'display_name_snapshot' => (string) $bookingProduct->name,
                        'variant_name_snapshot' => $bookingProduct->cn_name,
                        'selected_booking_product_options' => $item->selected_booking_product_options,
                        'price_snapshot' => (float) $item->price_snapshot,
                        'unit_price_snapshot' => (float) $item->price_snapshot,
                        'quantity' => (int) $item->qty,
                        'line_total' => (float) $lineNetTotal,
                        'line_total_snapshot' => (float) $lineTotal,
                        'effective_unit_price' => (float) $effectiveUnitPrice,
                        'effective_line_total' => (float) $lineNetTotal,
                        'discount_type' => $item->discount_type,
                        'discount_value' => (float) ($item->discount_value ?? 0),
                        'discount_remark' => $item->discount_remark,
                        'discount_amount' => (float) ($pricing['total_manual_discount_amount'] ?? $pricing['manual_discount_amount'] ?? 0),
                        'line_total_after_discount' => (float) $lineNetTotal,
                        'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($item->price_override_snapshot ?? null, (int) $item->qty, $effectiveUnitPrice),
                        'staff_id' => $itemSplits->first()['staff_id'] ?? null,
                        'locked' => true,
                    ]);

                    $bookingProductOptionSnapshots = collect($item->selected_booking_product_options ?? [])
                        ->flatMap(fn ($question) => collect($question['options'] ?? []))
                        ->filter(fn ($option) => is_array($option))
                        ->values();

                    $bookingProductCommissionLines = $this->resolveBookingProductCommissionLines(
                        (int) $item->id,
                        (int) $item->qty,
                        $lineNetTotal,
                        $bookingProductOptionSnapshots,
                        $itemSplits->values()->all(),
                        $lineStaffSplitsByCartItemId->get((int) $item->id, []),
                    );

                    if ($itemSplits->isNotEmpty()) {
                        $baseCommissionLine = collect($bookingProductCommissionLines)
                            ->first(fn (array $line) => ($line['line_type'] ?? '') === 'booking_product_base');
                        $persistOrderItemLineSplits(
                            $orderItem,
                            $itemSplits->values()->all(),
                            'booking_product_base',
                            (string) $item->id,
                            (float) ($baseCommissionLine['amount_basis'] ?? 0),
                            [
                                'cart_item_id' => (int) $item->id,
                                'line_type' => 'booking_product_base',
                                'staff_split_source' => 'parent',
                            ],
                        );
                    }


                    foreach ($bookingProductCommissionLines as $commissionLine) {
                        if (($commissionLine['line_type'] ?? '') !== 'booking_product_option') {
                            continue;
                        }
                        $optionSnapshot = $commissionLine['option'] ?? [];
                        $optionId = (string) ($commissionLine['line_ref_id'] ?? ($optionSnapshot['id'] ?? ''));
                        if ($optionId === '') {
                            continue;
                        }
                        $splits = collect($commissionLine['staff_splits'] ?? [])->values();
                        if ($splits->isEmpty()) {
                            continue;
                        }
                        $persistOrderItemLineSplits(
                            $orderItem,
                            $splits->all(),
                            'booking_product_option',
                            $optionId,
                            (float) ($commissionLine['amount_basis'] ?? 0),
                            [
                                'cart_item_id' => (int) $item->id,
                                'line_key' => $commissionLine['line_key'] ?? sprintf('booking_product_option:%s', $optionId),
                                'staff_split_source' => $commissionLine['staff_split_source'] ?? 'inherited',
                                'option' => $optionSnapshot,
                            ],
                        );
                    }

                    continue;
                }
                $variant = $item->variant;
                $product = $variant?->product ?? $item->product;
                if (! $product) {
                    continue;
                }

                if ($variant) {
                    $availableQty = $this->resolveVariantAvailableQty($variant);
                    if ($availableQty !== null && $item->qty > $availableQty) {
                        abort(422, __('Insufficient stock for :sku', ['sku' => $variant->sku ?? $variant->id]));
                    }
                }

                if (! $variant && $product->track_stock && $item->qty > (int) $product->stock) {
                    abort(422, __('Insufficient stock for :sku', ['sku' => $product->sku ?? $product->id]));
                }

                $pricing = $cartPricing['items'][(int) $item->id] ?? $this->resolvePosCartItemPricing($item, $isStaffUser);
                $itemSplits = collect($staffSplitsByCartItemId->get((int) $item->id, []));
                $resolvedUnitCost = (float) ($variant
                    ? ($variant->is_bundle ? $variant->derivedCostPrice() : $variant->cost_price)
                    : $product->cost_price
                );
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'line_type' => 'product',
                    'product_id' => $product->id,
                    'product_variant_id' => $variant?->id,
                    'product_name_snapshot' => $product->name,
                    'display_name_snapshot' => $product->name,
                    'sku_snapshot' => $product->sku,
                    'variant_name_snapshot' => $variant?->title,
                    'variant_sku_snapshot' => $variant?->sku,
                    'price_snapshot' => $pricing['unit_price_snapshot'],
                    'unit_price_snapshot' => $pricing['unit_price_snapshot'],
                    'variant_price_snapshot' => $variant?->price,
                    'variant_cost_snapshot' => $variant?->is_bundle ? $variant?->derivedCostPrice() : $variant?->cost_price,
                    'cost_price_snapshot' => $resolvedUnitCost,
                    'cost_amount_snapshot' => round($resolvedUnitCost * (int) $item->qty, 2),
                    'quantity' => $item->qty,
                    'line_total' => $pricing['effective_line_total'],
                    'line_total_snapshot' => $pricing['line_total_snapshot'],
                    'effective_unit_price' => $pricing['effective_unit_price'],
                    'effective_line_total' => $pricing['effective_line_total'],
                    'is_staff_free_applied' => $pricing['is_staff_free_applied'],
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) ($item->discount_value ?? 0),
                    'discount_remark' => $item->discount_remark,
                    'discount_amount' => (float) ($pricing['manual_discount_amount'] ?? 0),
                    'line_total_after_discount' => (float) ($pricing['line_total_after_discount'] ?? $pricing['effective_line_total']),
                    'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($item->price_override_snapshot ?? null, (int) $item->qty, (float) ($pricing['effective_unit_price'] ?? 0)),
                    'promotion_id' => $pricing['promotion_id'] ?? null,
                    'promotion_name_snapshot' => $pricing['promotion_name'] ?? null,
                    'promotion_type_snapshot' => $pricing['promotion_type'] ?? null,
                    'promotion_discount_amount' => (float) ($pricing['promotion_discount_amount'] ?? 0),
                    'promotion_applied' => (bool) ($pricing['promotion_applied'] ?? false),
                    'promotion_snapshot' => $pricing['promotion_snapshot'] ?? null,
                    'staff_id' => $itemSplits->first()['staff_id'] ?? null,
                    'locked' => true,
                ]);

                if ($itemSplits->isNotEmpty()) {
                    $lineNetTotal = round((float) ($pricing['line_total_after_discount'] ?? $pricing['effective_line_total'] ?? 0), 2);
                    $persistOrderItemLineSplits($orderItem, $itemSplits->values()->all(), 'product', null, $lineNetTotal);
                }
            }

            foreach ($cart->serviceItems as $serviceItem) {
                if (! $serviceItem->bookingService || ! $serviceItem->bookingService->is_active) {
                    abort(422, __('Service is not available for checkout.'));
                }
                if (! $serviceItem->bookingService->isAvailableAt((int) $cart->store_location_id)) {
                    abort(422, __('Service is not available at the POS cart Branch.'));
                }

                $guestName = trim((string) ($serviceItem->guest_name ?? ''));
                $guestPhone = trim((string) ($serviceItem->guest_phone ?? ''));
                $guestEmail = trim((string) ($serviceItem->guest_email ?? ''));
                $hasGuestSnapshot = $guestName !== '';

                if (! $serviceItem->customer_id && ! $hasGuestSnapshot) {
                    abort(422, __('Each booking service line must have a member or guest details.'));
                }

                if (! $serviceItem->start_at) {
                    abort(422, __('Appointment time is required for booking service item.'));
                }

                if ($serviceItem->assigned_staff_id && ! $serviceItem->assignedStaff) {
                    abort(422, __('Assigned staff is invalid for service checkout.'));
                }

                $startAt = Carbon::parse((string) $serviceItem->start_at);
                $endAt = $serviceItem->end_at ? Carbon::parse((string) $serviceItem->end_at) : $startAt->copy()->addMinutes((int) ($serviceItem->bookingService->duration_min ?? 0));
                $bufferMin = (int) ($serviceItem->bookingService->buffer_min ?? 0);

                if ($serviceItem->assigned_staff_id && ! (bool) ($serviceItem->assignedStaff?->is_active ?? true)) {
                    abort(422, __('Assigned staff is inactive.'));
                }
                if ($serviceItem->assigned_staff_id && ! $serviceItem->assignedStaff->worksAt((int) $cart->store_location_id)) {
                    abort(422, __('Assigned staff does not work at the POS cart Branch.'));
                }

                if ($this->posAvailabilityVerifyHolidayOnly()) {
                    if ($serviceItem->assigned_staff_id) {
                        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                            (int) $serviceItem->assigned_staff_id,
                            $startAt,
                            $endAt,
                            $bufferMin,
                            null,
                            null,
                            BookingAvailabilityService::SCOPE_CRM,
                            [],
                            [(int) $serviceItem->id],
                            (int) $cart->store_location_id,
                        );
                        if ($this->posAvailabilityConflictIsLeaveOnly($conflictDiagnostics)) {
                            abort(409, $this->posAvailabilityMessage($this->posAvailabilityReasonCode($conflictDiagnostics)));
                        }
                    }
                    $scheduleOverride = $this->resolvePosScheduleOverride((int) $serviceItem->assigned_staff_id, $startAt, $endAt, ['failure_reason' => null], $request->user()?->id);
                } else {
                    $scheduleDiagnostics = $this->availabilityService->getStaffAvailabilityDiagnostics((int) $serviceItem->assigned_staff_id, $startAt, $endAt, (int) $cart->store_location_id);
                    $scheduleFailureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
                    if (! (bool) ($scheduleDiagnostics['is_available'] ?? false)
                        && ! in_array($scheduleFailureReason, ['outside_staff_schedule', 'hits_staff_break'], true)) {
                        abort(409, __('Selected staff is not available on this day.'));
                    }

                    if ($serviceItem->assigned_staff_id) {
                        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
                            (int) $serviceItem->assigned_staff_id,
                            $startAt,
                            $endAt,
                            $bufferMin,
                            null,
                            null,
                            BookingAvailabilityService::SCOPE_CRM,
                            [],
                            [(int) $serviceItem->id],
                            (int) $cart->store_location_id,
                        );
                        if ((bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
                            abort(409, $this->posAvailabilityMessage($this->posAvailabilityReasonCode($conflictDiagnostics)));
                        }
                    }

                    $scheduleOverride = $this->resolvePosScheduleOverride((int) $serviceItem->assigned_staff_id, $startAt, $endAt, $scheduleDiagnostics, $request->user()?->id);
                }

                $booking = Booking::query()->create([
                    'store_location_id' => (int) $cart->store_location_id,
                    'booking_code' => 'BK-' . now()->format('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6)),
                    'source' => 'STAFF',
                    'customer_id' => $serviceItem->customer_id ? (int) $serviceItem->customer_id : null,
                    'guest_name' => $serviceItem->customer_id ? null : ($guestName !== '' ? $guestName : 'UNKNOWN'),
                    'guest_phone' => $serviceItem->customer_id ? null : ($guestPhone !== '' ? $guestPhone : null),
                    'guest_email' => $serviceItem->customer_id ? null : ($guestEmail !== '' ? $guestEmail : null),
                    'staff_id' => $serviceItem->assigned_staff_id,
                    'service_id' => $serviceItem->booking_service_id,
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'buffer_min' => $bufferMin,
                    'status' => 'CONFIRMED',
                    'deposit_amount' => 0,
                    'addon_duration_min' => (int) ($serviceItem->addon_duration_min ?? 0),
                    'addon_price' => (float) ($serviceItem->addon_price ?? 0),
                    'addon_items_json' => $serviceItem->addon_items_json ?? [],
                    'payment_status' => 'PAID',
                    'created_by_staff_id' => (int) ($request->user()?->staff_id ?? 0) ?: null,
                    'notes' => $serviceItem->notes,
                    ...$scheduleOverride,
                ]);
                $this->recordScheduleOverrideAudit($booking, $scheduleOverride, $request);

                $confirmedBookingIds[] = (int) $booking->id;

                if ($serviceItem->customer_id) {
                    $this->customerServicePackageService->attachReservedClaimsToBooking(
                        (int) $serviceItem->customer_id,
                        (int) $serviceItem->booking_service_id,
                        'POS',
                        (int) $serviceItem->id,
                        (int) $booking->id,
                    );
                }

                $lineTotal = round(((float) $serviceItem->price_snapshot) * (int) $serviceItem->qty, 2);
                $serviceLinePayloads = $lineStaffSplitsByServiceItemId->get((int) $serviceItem->id, []);
                $mainPayloadSplits = $resolveLineSplits($serviceLinePayloads, 'main', collect($serviceItem->staff_splits ?? [])->values()->all());
                $bookingSplitBasis = round(max(0, (float) ($depositByServiceItemId[(int) $serviceItem->id] ?? 0)), 2);
                if ($bookingSplitBasis <= 0) {
                    $bookingSplitBasis = $lineTotal;
                }
                $normalizedBookingSplits = app(StaffSplitNormalizer::class)->normalizeIncoming($mainPayloadSplits, $bookingSplitBasis);
                if ($normalizedBookingSplits['error']) {
                    abort(422, $normalizedBookingSplits['error']);
                }
                $splits = collect($normalizedBookingSplits['splits'] ?? [])->map(function (array $split) use ($staffCommissionRates, $serviceItem) {
                    return [
                        'staff_id' => (int) ($split['staff_id'] ?? 0),
                        'share_percent' => (int) ($split['share_percent'] ?? 0),
                        'share_amount' => $split['share_amount'] ?? null,
                        'service_commission_rate_snapshot' => (float) ($staffCommissionRates[(int) ($split['staff_id'] ?? 0)] ?? $serviceItem->commission_rate_used ?? 0),
                    ];
                });
                if ($splits->isEmpty()) {
                    $splits = collect([[
                        'staff_id' => (int) ($serviceItem->assigned_staff_id ?? 0),
                        'share_percent' => 100,
                        'share_amount' => $bookingSplitBasis > 0 ? $bookingSplitBasis : null,
                        'service_commission_rate_snapshot' => (float) ($serviceItem->commission_rate_used ?? 0),
                    ]]);
                }

                DB::table('booking_service_staff_splits')->insert($splits->map(fn (array $split) => [
                    'booking_id' => (int) $booking->id,
                    'staff_id' => (int) ($split['staff_id'] ?? 0),
                    'split_percent' => (int) ($split['share_percent'] ?? 0),
                    'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                    'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                    'service_commission_rate_snapshot' => (float) ($split['service_commission_rate_snapshot'] ?? 0),
                    'created_at' => now(),
                    'updated_at' => now(),
                ])->filter(fn (array $row) => $row['staff_id'] > 0)->values()->all());

                $commissionRate = (float) ($serviceItem->commission_rate_used ?? 0);
                OrderServiceItem::create([
                    'order_id' => $order->id,
                    'booking_id' => $booking->id,
                    'booking_service_id' => $serviceItem->booking_service_id,
                    'customer_id' => $serviceItem->customer_id ? (int) $serviceItem->customer_id : null,
                    'service_name_snapshot' => $serviceItem->service_name_snapshot,
                    'price_snapshot' => (float) $serviceItem->price_snapshot,
                    'qty' => (int) $serviceItem->qty,
                    'line_total' => $lineTotal,
                    'assigned_staff_id' => $serviceItem->assigned_staff_id,
                    'start_at' => $startAt,
                    'end_at' => $endAt,
                    'notes' => $serviceItem->notes,
                    'staff_splits' => $splits->values()->all(),
                    'commission_rate_used' => $commissionRate,
                    'commission_amount' => round($lineTotal * $commissionRate, 2),
                    'item_type' => 'service',
                ]);

                $claimStatus = $serviceClaimStatuses[(int) $serviceItem->id]['status'] ?? null;
                $claimedByPackage = in_array($claimStatus, ['reserved', 'consumed'], true);
                $mainDepositBase = max(0, (float) ($serviceItem->bookingService?->deposit_amount ?? 0));
                $mainDepositOverrideResult = $this->applyPriceOverrideToAmount($serviceItem, 'main', $mainDepositBase);
                $depositGross = (float) $mainDepositOverrideResult['amount'];
                $depositContribution = ! $claimedByPackage
                    ? (float) ($depositByServiceItemId[(int) $serviceItem->id] ?? 0)
                    : 0.0;
                $depositPriceOverride = null;
                if (! $claimedByPackage) {
                    $depositPriceOverrideResult = $this->applyPriceOverrideToAmount($serviceItem, 'main', $depositContribution);
                    $depositContribution = (float) $depositPriceOverrideResult['amount'];
                    $depositPriceOverride = $depositPriceOverrideResult['override'] ?? ($depositByServiceItemOverrides[(int) $serviceItem->id] ?? null);
                    $depositGross = $depositContribution;
                } else {
                    $depositPriceOverride = $mainDepositOverrideResult['override'] ?? ($depositByServiceItemOverrides[(int) $serviceItem->id] ?? null);
                    $depositGross = $depositContribution;
                }

                $depositGrossSnapshot = $claimedByPackage
                    ? (float) $mainDepositOverrideResult['amount']
                    : $depositGross;

                $depositOrderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'line_type' => 'booking_deposit',
                    'product_id' => null,
                    'product_name_snapshot' => 'Booking Deposit - ' . (string) ($serviceItem->service_name_snapshot ?: 'Service'),
                    'display_name_snapshot' => 'Booking Deposit - ' . (string) ($serviceItem->service_name_snapshot ?: 'Service'),
                    'quantity' => 1,
                    'price_snapshot' => $depositGross,
                    'unit_price_snapshot' => $depositGross,
                    'line_total' => $depositGross,
                    'line_total_snapshot' => $depositGrossSnapshot,
                    'effective_unit_price' => $depositContribution,
                    'effective_line_total' => $depositContribution,
                    'locked' => true,
                    'booking_id' => $booking->id,
                    'booking_service_id' => $serviceItem->booking_service_id,
                    'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($depositPriceOverride, 1, $depositContribution),
                ]);

                $serviceLinePayloads = $lineStaffSplitsByServiceItemId->get((int) $serviceItem->id, []);
                $mainDepositSplits = $resolveLineSplits($serviceLinePayloads, 'main', $splits->values()->all());
                $persistOrderItemLineSplits($depositOrderItem, $mainDepositSplits, 'service_deposit', (string) $serviceItem->booking_service_id, (float) $depositContribution, [
                    'cart_service_item_id' => (int) $serviceItem->id,
                    'booking_id' => (int) $booking->id,
                    'line_type' => 'service_deposit',
                    'staff_split_source' => $lineSplitSource($serviceLinePayloads, 'main', 'parent'),
                ]);

                foreach (collect($serviceItem->addon_items_json ?? [])->filter(fn ($row) => strtolower((string) ($row['item_kind'] ?? '')) === 'main_service' && ! (bool) ($row['is_original'] ?? false))->values() as $extraMainRow) {
                    $extraMainName = (string) ($extraMainRow['name'] ?? $extraMainRow['label'] ?? 'Service');
                    $extraMainServiceId = (int) ($extraMainRow['linked_booking_service_id'] ?? 0);
                    $extraMainOrderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'line_type' => 'booking_deposit',
                        'product_id' => null,
                        'product_name_snapshot' => 'Booking Deposit - ' . $extraMainName,
                        'display_name_snapshot' => 'Booking Deposit - ' . $extraMainName,
                        'quantity' => 1,
                        'price_snapshot' => 0,
                        'unit_price_snapshot' => 0,
                        'line_total' => 0,
                        'line_total_snapshot' => 0,
                        'effective_unit_price' => 0,
                        'effective_line_total' => 0,
                        'locked' => true,
                        'booking_id' => $booking->id,
                        'booking_service_id' => $extraMainServiceId > 0 ? $extraMainServiceId : $serviceItem->booking_service_id,
                    ]);

                    $extraMainLineKey = 'main_service:' . (string) ($extraMainServiceId > 0 ? $extraMainServiceId : ($extraMainRow['id'] ?? $extraMainName));
                    $extraMainStoredSplits = collect($extraMainRow['staff_splits'] ?? [])
                        ->map(fn ($split) => StaffSplitNormalizer::mapIncomingRow(is_array($split) ? $split : []))
                        ->filter(fn (array $split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))
                        ->values();
                    $extraMainDepositSplits = $resolveLineSplits(
                        $serviceLinePayloads,
                        $extraMainLineKey,
                        $extraMainStoredSplits->isNotEmpty() ? $extraMainStoredSplits->all() : $splits->values()->all()
                    );
                    $persistOrderItemLineSplits($extraMainOrderItem, $extraMainDepositSplits, 'service_deposit', $extraMainLineKey, 0.0, [
                        'cart_service_item_id' => (int) $serviceItem->id,
                        'booking_id' => (int) $booking->id,
                        'line_type' => 'service_deposit',
                        'line_key' => $extraMainLineKey,
                        'staff_split_source' => $lineSplitSource(
                            $serviceLinePayloads,
                            $extraMainLineKey,
                            $extraMainStoredSplits->isNotEmpty() ? 'line' : 'parent'
                        ),
                    ]);
                }

                foreach (($depositAddonByServiceItemId[(int) $serviceItem->id] ?? []) as $addonRow) {
                    $addonDepositAmount = (float) ($addonRow['deposit_contribution'] ?? 0);
                    $addonId = (int) ($addonRow['id'] ?? 0);
                    if ($addonId <= 0 || strtolower((string) ($addonRow['item_kind'] ?? '')) === 'main_service') {
                        continue;
                    }
                    $addonName = (string) ($addonRow['name'] ?? $addonRow['label'] ?? 'Add-on');
                    $addonDepositQty = max(1, (int) ($addonRow['quantity'] ?? 1));
                    $addonDepositPriceOverrideResult = $this->applyPriceOverrideToAmount($serviceItem, 'addon:' . $addonId, $addonDepositAmount, $addonDepositQty);
                    $addonDepositAmount = (float) $addonDepositPriceOverrideResult['amount'];
                    $addonDepositPriceOverride = $addonDepositPriceOverrideResult['override'] ?? ($addonRow['price_override'] ?? null);
                    $addonDepositUnitGross = $addonDepositQty > 0 ? round($addonDepositAmount / $addonDepositQty, 2) : $addonDepositAmount;
                    $addonDepositOrderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'line_type' => 'booking_addon',
                        'product_id' => null,
                        'product_name_snapshot' => $addonName,
                        'display_name_snapshot' => $addonName,
                        'quantity' => $addonDepositQty,
                        'price_snapshot' => $addonDepositAmount,
                        'unit_price_snapshot' => $addonDepositUnitGross,
                        'line_total' => $addonDepositAmount,
                        'line_total_snapshot' => $addonDepositAmount,
                        'effective_unit_price' => $addonDepositUnitGross,
                        'effective_line_total' => $addonDepositAmount,
                        'variant_name_snapshot' => 'Booking Add-on Deposit',
                        'locked' => true,
                        'booking_id' => $booking->id,
                        'booking_service_id' => $serviceItem->booking_service_id,
                        'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($addonDepositPriceOverride, $addonDepositQty, $addonDepositAmount),
                    ]);

                    $addonLineKey = 'addon:' . $addonId;
                    $addonStoredSplits = collect($addonRow['staff_splits'] ?? [])
                        ->map(fn ($split) => StaffSplitNormalizer::mapIncomingRow(is_array($split) ? $split : []))
                        ->filter(fn (array $split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))
                        ->values();
                    $addonDepositSplits = $resolveLineSplits($serviceLinePayloads, $addonLineKey, $addonStoredSplits->isNotEmpty() ? $addonStoredSplits->all() : $splits->values()->all());
                    $persistOrderItemLineSplits($addonDepositOrderItem, $addonDepositSplits, 'service_addon_deposit', (string) $addonId, (float) $addonDepositAmount, [
                        'cart_service_item_id' => (int) $serviceItem->id,
                        'booking_id' => (int) $booking->id,
                        'line_type' => 'service_addon_deposit',
                        'staff_split_source' => $lineSplitSource($serviceLinePayloads, $addonLineKey, 'inherited'),
                        'inherited_from_line_id' => 'main',
                        'addon' => $addonRow,
                    ]);
                }

            }

            foreach ($cart->packageItems as $packageItem) {
                $servicePackage = ServicePackage::query()
                    ->with('items')
                    ->where('is_active', true)
                    ->findOrFail((int) $packageItem->service_package_id);
                $packageLineGross = $this->resolvePackageCartItemGross($packageItem);
                $packageDiscount = $this->resolveManualDiscountAmount((string) ($packageItem->discount_type ?? ''), (float) ($packageItem->discount_value ?? 0), $packageLineGross);
                $packageLineNet = max(0.0, $packageLineGross - $packageDiscount);
                $unitNetAmount = (int) $packageItem->qty > 0 ? round($packageLineNet / (int) $packageItem->qty, 2) : 0.0;
                $unitDiscountAmount = (int) $packageItem->qty > 0 ? round($packageDiscount / (int) $packageItem->qty, 2) : 0.0;

                $payloadItem = $packagePayloadByCartId->get((int) $packageItem->id) ?? [];
                $splitRows = collect($payloadItem['staff_splits'] ?? []);
                $normalizedPackageSplits = app(StaffSplitNormalizer::class)->normalizeIncoming(
                    $splitRows->values()->all(),
                    round($packageLineNet, 2),
                );
                if ($normalizedPackageSplits['error']) {
                    abort(422, $normalizedPackageSplits['error']);
                }
                $normalizedSplits = collect($normalizedPackageSplits['splits'] ?? [])->values();
                $packageQty = max(1, (int) $packageItem->qty);
                for ($i = 0; $i < $packageQty; $i++) {
                    $ownedPackage = $this->customerServicePackageService->purchase(
                        (int) $customerId,
                        $servicePackage,
                        'POS',
                        (int) $order->id,
                    );

                    foreach ($normalizedSplits as $split) {
                        $staffId = (int) ($split['staff_id'] ?? 0);
                        if ($staffId <= 0) {
                            continue;
                        }
                        $sharePercent = (int) ($split['share_percent'] ?? 0);
                        $splitSales = isset($split['share_amount']) && $split['share_amount'] !== null
                            ? round(((float) $split['share_amount']) / $packageQty, 2)
                            : round($unitNetAmount * ($sharePercent / 100), 2);
                        $rate = (float) ($staffCommissionRates[$staffId] ?? 0);

                        ServicePackageStaffSplit::query()->create([
                            'order_id' => (int) $order->id,
                            'customer_service_package_id' => (int) $ownedPackage->id,
                            'service_package_id' => (int) $packageItem->service_package_id,
                            'customer_id' => (int) $customerId,
                            'staff_id' => $staffId,
                            'share_percent' => $sharePercent,
                            'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                            'split_sales_amount' => $splitSales,
                            'service_commission_rate_snapshot' => $rate,
                            'commission_amount_snapshot' => round($splitSales * $rate, 2),
                        ]);
                    }

                    OrderItem::create([
                        'order_id' => $order->id,
                        'line_type' => 'service_package',
                        'product_id' => null,
                        'product_name_snapshot' => (string) ($packageItem->package_name_snapshot ?: $servicePackage->name),
                        'display_name_snapshot' => (string) ($packageItem->package_name_snapshot ?: $servicePackage->name),
                        'quantity' => 1,
                        'price_snapshot' => (float) $packageItem->price_snapshot,
                        'unit_price_snapshot' => (float) $unitNetAmount,
                        'line_total' => (float) $unitNetAmount,
                        'line_total_snapshot' => (float) $packageItem->price_snapshot,
                        'effective_unit_price' => (float) $unitNetAmount,
                        'effective_line_total' => (float) $unitNetAmount,
                        'discount_type' => $packageItem->discount_type,
                        'discount_value' => (float) ($packageItem->discount_value ?? 0),
                        'discount_remark' => $packageItem->discount_remark,
                        'discount_amount' => (float) $unitDiscountAmount,
                        'line_total_after_discount' => (float) $unitNetAmount,
                        'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($packageItem->price_override_snapshot ?? null, (int) $packageItem->qty, (float) $unitNetAmount),
                        'locked' => true,
                        'service_package_id' => (int) $packageItem->service_package_id,
                        'customer_service_package_id' => (int) $ownedPackage->id,
                    ]);
                }

                $purchasedPackageLines[] = [
                    'type' => 'service_package',
                    'service_package_id' => (int) $packageItem->service_package_id,
                    'name' => (string) ($packageItem->package_name_snapshot ?: $servicePackage->name),
                    'qty' => (int) $packageItem->qty,
                    'unit_price' => (float) $packageItem->price_snapshot,
                    'line_total' => (float) $packageLineNet,
                    'customer_id' => (int) ($packageItem->customer_id ?? $customerId),
                    'customer_name' => $packageItem->customer?->name,
                    'staff_splits' => $splitRows->values()->all(),
                ];
            }

            foreach ($cart->appointmentSettlementItems as $settlementItem) {
                $booking = $settlementItem->booking;
                if (! $booking) {
                    continue;
                }
                $booking->loadMissing(['service', 'customer']);
                if ((string) $booking->status !== 'COMPLETED') {
                    abort(422, __('Only COMPLETED appointments can be settled from POS cart.'));
                }

                $summary = $this->resolveAppointmentFinancialSummary($booking);
                $serviceBalanceDue = max(0.0, (float) ($summary['service_balance_due'] ?? 0));
                $mainSettlementItems = collect((array) ($summary['main_service_settlement_items'] ?? []));
                $addonSettlementItems = collect((array) ($summary['addon_settlement_items'] ?? []));
                $balanceDue = max(0.0, (float) ($summary['balance_due'] ?? 0));
                $overpaidAmount = round(max(0.0, (float) ($summary['overpaid_amount'] ?? 0)), 2);
                if ($overpaidAmount > 0.0001 && ! (bool) ($summary['refund_handled'] ?? false)) {
                    abort(422, __('This booking has overpaid deposit. Please handle refund/credit in Edit Settlement before checkout.'));
                }
                $discountLines = $this->normalizeAppointmentSettlementDiscountLines($settlementItem->discount_lines ?? []);
                $hasPerLineDiscounts = ! empty($discountLines);
                $settlementDiscount = $hasPerLineDiscounts
                    ? 0.0
                    : $this->resolveManualDiscountAmount((string) ($settlementItem->discount_type ?? ''), (float) ($settlementItem->discount_value ?? 0), $balanceDue);
                $discountLeft = $settlementDiscount;
                if ($balanceDue <= 0.0001) {
                    $this->recordPackageCoveredAppointmentOnOrder($order, $booking);

                    continue;
                }

                if ($serviceBalanceDue > 0.0001) {
                    $serviceLines = $mainSettlementItems->isNotEmpty()
                        ? $mainSettlementItems
                        : collect([[
                            'name' => (string) ($booking->service?->name ?? 'Service'),
                            'balance_due' => $serviceBalanceDue,
                            'linked_booking_service_id' => (int) ($booking->service_id ?? 0),
                            'is_original' => true,
                            'line_key' => $this->appointmentSettlementLineKey('service', ['linked_booking_service_id' => (int) ($booking->service_id ?? 0)], 0),
                        ]]);

                    foreach ($serviceLines as $mainLine) {
                        $lineKey = (string) ($mainLine['line_key'] ?? $this->appointmentSettlementLineKey('service', (array) $mainLine, 0));
                        $mainAmount = max(0.0, (float) ($mainLine['balance_due'] ?? 0));
                        $priceOverrideResult = $this->applyPriceOverrideToAmount($settlementItem, $lineKey, $mainAmount);
                        $mainAmount = (float) $priceOverrideResult['amount'];
                        if ($mainAmount <= 0.0001) {
                            continue;
                        }
                        $mainLinePriceOverride = $priceOverrideResult['override'] ?? ($mainLine['price_override'] ?? null);
                        if ($hasPerLineDiscounts) {
                            $lineDiscount = $this->resolveAppointmentSettlementLineDiscount($settlementItem, $lineKey, $mainAmount);
                            $serviceLineDiscount = (float) $lineDiscount['discount_amount'];
                            $serviceLineDiscountType = $lineDiscount['discount_type'];
                            $serviceLineDiscountValue = (float) $lineDiscount['discount_value'];
                            $serviceLineDiscountRemark = $lineDiscount['discount_remark'];
                        } else {
                            $serviceLineDiscount = min($discountLeft, $mainAmount);
                            $discountLeft -= $serviceLineDiscount;
                            $serviceLineDiscountType = $settlementItem->discount_type;
                            $serviceLineDiscountValue = (float) ($settlementItem->discount_value ?? 0);
                            $serviceLineDiscountRemark = $settlementItem->discount_remark;
                        }
                        $serviceLineNet = max(0.0, $mainAmount - $serviceLineDiscount);

                        $settlementOrderItem = OrderItem::query()->create([
                            'order_id' => (int) $order->id,
                            'line_type' => 'booking_settlement',
                            'product_id' => null,
                            'product_name_snapshot' => 'Final Settlement - ' . (string) ($mainLine['name'] ?? ($booking->service?->name ?: 'Service')),
                            'display_name_snapshot' => 'Final Settlement - ' . (string) ($mainLine['name'] ?? ($booking->service?->name ?: 'Service')),
                            'quantity' => 1,
                            'price_snapshot' => $serviceLineNet,
                            'unit_price_snapshot' => $serviceLineNet,
                            'line_total' => $serviceLineNet,
                            'line_total_snapshot' => $mainAmount,
                            'effective_unit_price' => $serviceLineNet,
                            'effective_line_total' => $serviceLineNet,
                            'discount_type' => $serviceLineDiscountType,
                            'discount_value' => $serviceLineDiscountValue,
                            'discount_remark' => $serviceLineDiscountRemark,
                            'discount_amount' => $serviceLineDiscount,
                            'line_total_after_discount' => $serviceLineNet,
                            'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($mainLinePriceOverride ?? null, 1, $serviceLineNet),
                            'locked' => true,
                            'booking_id' => (int) $booking->id,
                            'booking_service_id' => (int) ($mainLine['linked_booking_service_id'] ?? ($booking->service_id ?? 0)),
                        ]);

                        $lineSplits = collect($mainLine['staff_splits'] ?? [])
                            ->map(fn ($split) => StaffSplitNormalizer::mapIncomingRow(is_array($split) ? $split : []))
                            ->filter(fn (array $split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))
                            ->values();
                        if ($lineSplits->isEmpty() && (($mainLine['is_original'] ?? false) === true)) {
                            $lineSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))
                                ->map(fn ($split) => [
                                    'staff_id' => (int) ($split['staff_id'] ?? 0),
                                    'share_percent' => (int) ($split['share_percent'] ?? 0),
                                ])
                                ->filter(fn ($split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)
                                ->values();
                        }
                        if ($lineSplits->isNotEmpty()) {
                            $splitSum = (int) $lineSplits->sum('share_percent');
                            $uniqueCount = $lineSplits->pluck('staff_id')->unique()->count();
                            if ($splitSum === 100 && $uniqueCount === $lineSplits->count()) {
                                $submittedSettlementSplits = $resolveLineSplits($lineStaffSplitsBySettlementItemId->get((int) $settlementItem->id, []), $lineKey, $lineSplits->values()->all());
                                $persistOrderItemLineSplits($settlementOrderItem, $submittedSettlementSplits, 'settlement_service', $lineKey, (float) $serviceLineNet, [
                                    'settlement_cart_item_id' => (int) $settlementItem->id,
                                    'booking_id' => (int) $booking->id,
                                    'line_key' => $lineKey,
                                    'line_type' => 'settlement_service',
                                    'staff_split_source' => $lineSplitSource($lineStaffSplitsBySettlementItemId->get((int) $settlementItem->id, []), $lineKey, 'parent'),
                                    'service' => $mainLine,
                                ]);
                            }
                        }
                    }
                }

                foreach ($addonSettlementItems as $addon) {
                    $addonServiceRef = (string) ($addon['service_ref'] ?? 'original');
                    $addonName = (string) ($addon['name'] ?? 'Add-on');
                    $addonDisplayName = $addonServiceRef === 'original'
                        ? $addonName
                        : sprintf('%s::%s', $addonServiceRef, $addonName);
                    $lineKey = (string) ($addon['line_key'] ?? $this->appointmentSettlementLineKey('addon', (array) $addon, 0));
                    $addonQty = max(1, (int) ($addon['quantity'] ?? 1));
                    $addonAmount = max(0.0, (float) ($addon['balance_due'] ?? 0));
                    $priceOverrideResult = $this->applyPriceOverrideToAmount($settlementItem, $lineKey, $addonAmount, $addonQty);
                    $addonAmount = (float) $priceOverrideResult['amount'];
                    $addonPriceOverride = $priceOverrideResult['override'] ?? ($addon['price_override'] ?? null);
                    if ($addonAmount <= 0.0001) {
                        continue;
                    }
                    if ($hasPerLineDiscounts) {
                        $lineDiscount = $this->resolveAppointmentSettlementLineDiscount($settlementItem, $lineKey, $addonAmount);
                        $addonLineDiscount = (float) $lineDiscount['discount_amount'];
                        $addonLineDiscountType = $lineDiscount['discount_type'];
                        $addonLineDiscountValue = (float) $lineDiscount['discount_value'];
                        $addonLineDiscountRemark = $lineDiscount['discount_remark'];
                    } else {
                        $addonLineDiscount = min($discountLeft, $addonAmount);
                        $discountLeft -= $addonLineDiscount;
                        $addonLineDiscountType = $settlementItem->discount_type;
                        $addonLineDiscountValue = (float) ($settlementItem->discount_value ?? 0);
                        $addonLineDiscountRemark = $settlementItem->discount_remark;
                    }
                    $addonLineNet = max(0.0, $addonAmount - $addonLineDiscount);
                    $addonUnitGross = $addonQty > 0 ? round($addonAmount / $addonQty, 2) : $addonAmount;
                    $addonUnitNet = $addonQty > 0 ? round($addonLineNet / $addonQty, 2) : $addonLineNet;
                    $addonSettlementOrderItem = OrderItem::query()->create([
                        'order_id' => (int) $order->id,
                        'line_type' => 'booking_addon',
                        'product_id' => null,
                        'product_name_snapshot' => $addonDisplayName,
                        'display_name_snapshot' => $addonDisplayName,
                        'variant_name_snapshot' => 'Booking Add-on Settlement',
                        'quantity' => $addonQty,
                        'price_snapshot' => $addonAmount,
                        'unit_price_snapshot' => $addonUnitGross,
                        'line_total' => $addonAmount,
                        'line_total_snapshot' => $addonAmount,
                        'effective_unit_price' => $addonUnitNet,
                        'effective_line_total' => $addonLineNet,
                        'discount_type' => $addonLineDiscountType,
                        'discount_value' => $addonLineDiscountValue,
                        'discount_remark' => $addonLineDiscountRemark,
                        'discount_amount' => $addonLineDiscount,
                        'line_total_after_discount' => $addonLineNet,
                        'price_override_snapshot' => $this->normalizeOverrideSnapshotForOrder($addonPriceOverride ?? null, $addonQty, $addonLineNet),
                        'locked' => true,
                        'booking_id' => (int) $booking->id,
                        'booking_service_id' => (int) ($booking->service_id ?? 0),
                    ]);

                    $addonStoredSplits = collect($addon['staff_splits'] ?? [])
                        ->map(fn ($split) => [
                            'staff_id' => (int) ($split['staff_id'] ?? 0),
                            'share_percent' => (int) ($split['share_percent'] ?? 0),
                        ])
                        ->filter(fn ($split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)
                        ->values();
                    $addonSettlementSplits = $resolveLineSplits(
                        $lineStaffSplitsBySettlementItemId->get((int) $settlementItem->id, []),
                        $lineKey,
                        $addonStoredSplits->isNotEmpty()
                            ? $addonStoredSplits->all()
                            : $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->values()->all()
                    );
                    $persistOrderItemLineSplits($addonSettlementOrderItem, $addonSettlementSplits, 'settlement_addon', $lineKey, (float) $addonLineNet, [
                        'settlement_cart_item_id' => (int) $settlementItem->id,
                        'booking_id' => (int) $booking->id,
                        'line_key' => $lineKey,
                        'line_type' => 'settlement_addon',
                        'staff_split_source' => $lineSplitSource($lineStaffSplitsBySettlementItemId->get((int) $settlementItem->id, []), $lineKey, 'inherited'),
                        'inherited_from_line_id' => 'main',
                        'addon' => $addon,
                    ]);
                }

                $freshSummary = $this->resolveAppointmentFinancialSummary($booking->fresh(['service', 'customer']));
                $booking->payment_status = $this->calculateAppointmentPaymentStatus($freshSummary);
                $booking->save();

                $this->staffCommissionService->syncBookingCommissionState($booking->fresh(['service']));
            }

            $order->load(['items', 'customer']);

            if ($voucherData && $discountTotal > 0) {
                OrderVoucher::create([
                    'order_id' => $order->id,
                    'voucher_id' => $voucherData['id'] ?? null,
                    'customer_voucher_id' => $voucherData['customer_voucher_id'] ?? null,
                    'code_snapshot' => $voucherData['code'],
                    'discount_amount' => $discountTotal,
                    'scope_snapshot' => $voucherData['scope_snapshot'] ?? null,
                ]);

                if (!empty($voucherData['id'])) {
                    $this->voucherService->recordUsage(
                        (int) $voucherData['id'],
                        $customerId,
                        $order->id,
                        !empty($voucherData['customer_voucher_id']) ? (int) $voucherData['customer_voucher_id'] : null,
                        $discountTotal,
                    );
                }
            }

            $posBranchInventory = app(\App\Services\Ecommerce\PosBranchInventoryService::class);
            if (! $posBranchInventory->deduct($cart, $order, (int) $request->user()->id)) {
                // Legacy global stock: still aggregate bundle components + regulars before deducting.
                $posBranchInventory->validateCart($cart, false);
                $this->deductPosCheckoutStock($cart, (int) $request->user()->id);
            }
            $this->replaceOrderPayments($order, $paymentRows, 'pos_checkout');
            $this->settleCustomerBalancePayment($order, $customerId ? (int) $customerId : null, $paymentRows, (int) $request->user()->id);
            if ($request->hasFile('qr_payment_proof')) {
                OrderUpload::query()->create([
                    'order_id' => (int) $order->id,
                    'type' => 'payment_slip',
                    'file_path' => $request->file('qr_payment_proof')->store('payment-slips', 'public'),
                    'note' => 'POS QRPay proof',
                    'status' => 'approved',
                ]);
            }
            $orderPaymentService->handlePaid($order);

            $receiptUrl = $this->buildReceiptUrl($order, $request);
            $checkedOutBookings = $cart->appointmentSettlementItems->pluck('booking')->filter()->values();

            $cart->items()->delete();
            $cart->serviceItems()->delete();
            $cart->packageItems()->delete();
            $cart->appointmentSettlementItems()->delete();
            $this->clearVoucherFromCart($cart);

            return [$order, $receiptUrl, $purchasedPackageLines, $confirmedBookingIds, $bookingRefunds, $checkedOutBookings];
        });

        foreach ($checkedOutBookings as $checkedOutBooking) {
            $this->appointmentActivityLogService->log($checkedOutBooking, 'appointment.checked_out', $request->user(), [
                'order_id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
            ]);
        }

        $this->dispatchBookingConfirmationEmails($confirmedBookingIds);

        return $this->respond([
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'grand_total' => $order->grand_total,
                'payment_method' => $order->payment_method,
                'payments' => $order->payments()->get()->map(fn ($payment) => [
                    'method' => (string) $payment->payment_method,
                    'amount' => (float) $payment->amount,
                ])->values(),
            ],
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            'receipt_public_url' => $receiptUrl,
            'package_items' => $purchasedPackageLines,
            'refunds' => $bookingRefunds,
        ]);
    }

    private function mergeJsonPayload(Request $request): void
    {
        if (! $request->filled('payload')) {
            return;
        }

        $payload = json_decode((string) $request->input('payload'), true);
        if (is_array($payload)) {
            $request->merge($payload);
        }
    }

    private function normalizePosPaymentMethod(string $method): string
    {
        return match (strtolower(trim($method))) {
            'billplz_credit_card', 'credit-card', 'credit card', 'card' => 'credit_card',
            'cash' => 'cash',
            'qrpay', 'qr_pay', 'qr pay' => 'qrpay',
            default => strtolower(trim($method)),
        };
    }

    private function resolveOrderPaymentRows(array $validated, float $expectedTotal): array
    {
        $expectedCents = (int) round($expectedTotal * 100);
        if ($expectedCents <= 0) {
            $method = $this->normalizePosPaymentMethod((string) ($validated['payment_method'] ?? 'qrpay'));
            if (! in_array($method, ['cash', 'qrpay', 'credit_card'], true)) {
                $method = 'qrpay';
            }

            return [[
                'method' => $method,
                'amount' => 0.0,
            ]];
        }

        $rows = collect($validated['payments'] ?? [])
            ->map(function (array $row) {
                return [
                    'method' => $this->normalizePosPaymentMethod((string) ($row['method'] ?? '')),
                    'amount' => round((float) ($row['amount'] ?? 0), 2),
                ];
            })
            ->filter(fn (array $row) => $row['method'] !== '' && $row['amount'] > 0)
            ->groupBy('method')
            ->map(fn ($group, string $method) => [
                'method' => $method,
                'amount' => round((float) $group->sum('amount'), 2),
            ])
            ->values();

        if ($rows->isEmpty() && ! empty($validated['payment_method'])) {
            $rows = collect([[
                'method' => $this->normalizePosPaymentMethod((string) $validated['payment_method']),
                'amount' => round($expectedTotal, 2),
            ]]);
        }

        $allowed = ['cash', 'qrpay', 'credit_card', 'customer_balance'];
        foreach ($rows as $row) {
            if (! in_array((string) $row['method'], $allowed, true)) {
                throw ValidationException::withMessages(['payments' => __('Unsupported payment method.')]);
            }
            if ((int) round(((float) $row['amount']) * 100) <= 0 && $expectedCents > 0) {
                throw ValidationException::withMessages(['payments' => __('Payment amount must be greater than 0.')]);
            }
        }

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['payments' => __('Payment is required for checkout.')]);
        }

        $paidCents = (int) $rows->sum(fn (array $row) => (int) round(((float) $row['amount']) * 100));
        $cashCents = (int) $rows
            ->filter(fn (array $row) => (string) $row['method'] === 'cash')
            ->sum(fn (array $row) => (int) round(((float) $row['amount']) * 100));
        $nonCashCents = $paidCents - $cashCents;
        $cashOnlyOverpaid = $cashCents > $expectedCents && $nonCashCents === 0;

        if ($paidCents !== $expectedCents && ! $cashOnlyOverpaid) {
            throw ValidationException::withMessages([
                'payments' => $paidCents > $expectedCents
                    ? __('Payment total cannot exceed grand total for split/non-cash payment.')
                    : __('Payment total must equal the order total.'),
            ]);
        }

        return $rows->all();
    }

    private function resolveDepositPaymentRows(array $validated, float $depositAmount): array
    {
        return $this->resolveOrderPaymentRows([
            'payments' => $validated['deposit_payments'] ?? [],
            'payment_method' => null,
        ], $depositAmount);
    }

    /**
     * Adjust the deposit credit applied toward settlement (amount + optional remark), without collecting a new payment.
     * @deprecated Prefer editAppointmentDepositTransaction for per-transaction edits.
     */
    protected function adjustAppointmentDepositContribution(Booking $booking, float $newAmount, ?string $remark, int $userId): void
    {
        $booking->loadMissing(['service']);
        $newAmount = round(max(0, $newAmount), 2);
        $remark = $remark !== null && trim($remark) !== '' ? trim($remark) : null;

        $depositItems = OrderItem::query()
            ->where('booking_id', (int) $booking->id)
            ->where('line_type', 'booking_deposit')
            ->orderBy('id')
            ->get();

        if ($depositItems->isEmpty()) {
            $linkedOrderIds = OrderServiceItem::query()
                ->where('booking_id', (int) $booking->id)
                ->pluck('order_id')
                ->merge(
                    OrderItem::query()
                        ->where('booking_id', (int) $booking->id)
                        ->where('line_type', 'booking_deposit')
                        ->pluck('order_id')
                )
                ->filter()
                ->unique()
                ->values();

            if ($linkedOrderIds->isNotEmpty()) {
                $depositItems = OrderItem::query()
                    ->whereIn('order_id', $linkedOrderIds->all())
                    ->where('line_type', 'booking_deposit')
                    ->orderBy('id')
                    ->get();
            }
        }

        $previousAmount = $depositItems->isNotEmpty()
            ? round((float) $depositItems->sum('line_total'), 2)
            : round(max(0, (float) ($booking->deposit_amount ?? 0)), 2);

        if (abs($newAmount - $previousAmount) <= 0.0001 && $remark === null) {
            return;
        }

        $originalAmount = $previousAmount;
        if ($depositItems->isNotEmpty()) {
            $snapshotOriginal = data_get($depositItems->first()->price_override_snapshot, 'original_unit_price');
            if (is_numeric($snapshotOriginal) && (float) $snapshotOriginal > 0.0001) {
                $originalAmount = round((float) $snapshotOriginal, 2);
            } else {
                $originalAmount = round((float) ($depositItems->first()->line_total_snapshot ?? $depositItems->sum('line_total')), 2);
            }
        } elseif ((float) ($booking->deposit_amount ?? 0) > 0.0001) {
            $originalAmount = round((float) $booking->deposit_amount, 2);
        } elseif ($booking->service) {
            $originalAmount = round(max(0, (float) ($booking->service->deposit_amount ?? 0)), 2);
        }

        $overrideSnapshot = $this->buildOrderPriceOverrideSnapshot(
            $originalAmount,
            $newAmount,
            1,
            $remark,
            $userId,
        );

        DB::transaction(function () use ($booking, $newAmount, $depositItems, $overrideSnapshot, $remark) {
            if ($depositItems->isNotEmpty()) {
                /** @var OrderItem $primary */
                $primary = $depositItems->first();
                $primary->update([
                    'booking_id' => (int) $booking->id,
                    'price_snapshot' => $newAmount,
                    'unit_price_snapshot' => $newAmount,
                    'line_total' => $newAmount,
                    'line_total_snapshot' => max((float) ($primary->line_total_snapshot ?? $overrideSnapshot['original_unit_price']), $overrideSnapshot['original_unit_price']),
                    'effective_unit_price' => $newAmount,
                    'effective_line_total' => $newAmount,
                    'line_total_after_discount' => $newAmount,
                    'price_override_snapshot' => $overrideSnapshot,
                    'discount_remark' => $remark,
                ]);

                foreach ($depositItems->skip(1) as $extra) {
                    $extra->update([
                        'line_total' => 0,
                        'line_total_after_discount' => 0,
                        'effective_line_total' => 0,
                    ]);
                }

                $orderIds = $depositItems->pluck('order_id')->filter()->unique()->values();
                foreach ($orderIds as $orderId) {
                    $order = Order::query()->find((int) $orderId);
                    if (! $order) {
                        continue;
                    }
                    $notes = (string) ($order->notes ?? '');
                    if (preg_match('/booking_deposit=([0-9]+(?:\\.[0-9]+)?)/', $notes) === 1) {
                        $order->update([
                            'notes' => preg_replace(
                                '/booking_deposit=([0-9]+(?:\\.[0-9]+)?)/',
                                'booking_deposit=' . number_format($newAmount, 2, '.', ''),
                                $notes,
                                1,
                            ),
                        ]);
                    }
                }
            }

            $lockedBooking = Booking::query()->lockForUpdate()->findOrFail((int) $booking->id);
            $lockedBooking->deposit_amount = $newAmount;
            $freshSummary = $this->resolveAppointmentFinancialSummary($lockedBooking->fresh(['service']));
            $lockedBooking->payment_status = $this->calculateAppointmentPaymentStatus($freshSummary);
            $lockedBooking->save();
        });
    }

    protected function siblingDepositOrderItemsForItem(OrderItem $depositItem): \Illuminate\Support\Collection
    {
        return OrderItem::query()
            ->where('order_id', (int) $depositItem->order_id)
            ->where('booking_id', (int) $depositItem->booking_id)
            ->where(function ($query) {
                $query->where('line_type', 'booking_deposit')
                    ->orWhere(function ($addonQuery) {
                        $addonQuery->where('line_type', 'booking_addon')
                            ->where('variant_name_snapshot', 'Booking Add-on Deposit');
                    });
            })
            ->orderBy('id')
            ->get();
    }

    protected function primaryDepositOrderItemInGroup(\Illuminate\Support\Collection $items): OrderItem
    {
        return $items->first(fn (OrderItem $item) => (string) ($item->line_type ?? '') === 'booking_deposit')
            ?? $items->first();
    }

    protected function resolveAppointmentDepositTransactions(Booking $booking): array
    {
        $items = OrderItem::query()
            ->with(['order' => fn ($query) => $query->with(['payments', 'creator:id,name'])])
            ->where('booking_id', (int) $booking->id)
            ->whereHas('order', fn ($query) => $query->whereNotIn('status', ['voided', 'cancelled', 'draft']))
            ->where(function ($query) {
                $query->where('line_type', 'booking_deposit')
                    ->orWhere(function ($addonQuery) {
                        $addonQuery->where('line_type', 'booking_addon')
                            ->where('variant_name_snapshot', 'Booking Add-on Deposit');
                    });
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (OrderItem $item) => (float) ($item->line_total ?? 0) > 0.0001);

        if ($items->isEmpty()) {
            return [];
        }

        return $items
            ->groupBy(fn (OrderItem $item) => (int) ($item->order_id ?? 0))
            ->map(function ($group) {
                $sorted = $group->sortBy('id')->values();
                /** @var OrderItem $primaryItem */
                $primaryItem = $this->primaryDepositOrderItemInGroup($sorted);
                $order = $primaryItem->order;
                $totalAmount = round((float) $sorted->sum(fn (OrderItem $item) => (float) ($item->line_total ?? 0)), 2);
                $lineCount = $sorted->count();
                $payments = collect($order?->payments ?? [])
                    ->map(fn ($payment) => [
                        'method' => (string) ($payment->payment_method ?? ''),
                        'amount' => (float) ($payment->amount ?? 0),
                    ])
                    ->filter(fn (array $row) => $row['method'] !== '' && $row['amount'] > 0)
                    ->values()
                    ->all();
                $remarks = $sorted
                    ->map(fn (OrderItem $item) => trim((string) ($item->discount_remark ?? data_get($item->price_override_snapshot, 'reason') ?? '')))
                    ->filter()
                    ->unique()
                    ->values();

                return [
                    'id' => (int) $primaryItem->id,
                    'order_id' => (int) ($order?->id ?? 0),
                    'order_number' => (string) ($order?->order_number ?? ''),
                    'line_type' => 'booking_deposit',
                    'kind' => $lineCount > 1 ? 'grouped_deposit' : (
                        strcasecmp((string) ($primaryItem->variant_name_snapshot ?? ''), 'Booking Add-on Deposit') === 0
                            ? 'addon_deposit'
                            : 'service_deposit'
                    ),
                    'label' => $lineCount > 1
                        ? 'Booking Deposit'
                        : (string) ($primaryItem->display_name_snapshot ?: $primaryItem->product_name_snapshot ?: 'Deposit'),
                    'amount' => $totalAmount,
                    'is_grouped' => $lineCount > 1,
                    'line_item_count' => $lineCount,
                    'payment_method' => (string) ($order?->payment_method ?? ''),
                    'payments' => $payments,
                    'channel' => ($order && $order->created_by_user_id === null) ? 'online' : 'offline',
                    'paid_at' => optional($order?->paid_at ?? $order?->created_at)?->toIso8601String(),
                    'created_at' => optional($primaryItem->created_at)?->toIso8601String(),
                    'receipt_public_url' => $order ? $this->buildReceiptUrlForOrder((int) $order->id) : null,
                    'created_by' => $order?->creator ? [
                        'id' => (int) $order->creator->id,
                        'name' => (string) $order->creator->name,
                    ] : null,
                    'remark' => $remarks->isNotEmpty() ? $remarks->implode(' · ') : null,
                ];
            })
            ->sortBy('id')
            ->values()
            ->all();
    }

    protected function respondAppointmentDepositMutation(Booking $booking, string $message)
    {
        $summary = $this->resolveAppointmentFinancialSummary($booking);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking),
                'deposit_transactions' => $this->resolveAppointmentDepositTransactions($booking),
                'refund_transactions' => $this->resolveAppointmentRefundTransactions($booking),
            'deposit_total' => (float) ($summary['deposit_previously_collected_amount'] ?? $summary['deposit_contribution'] ?? 0),
            'balance_due' => (float) $summary['balance_due'],
            'amount_due_now' => (float) $summary['amount_due_now'],
            'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
            'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
            'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
            'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
        ], $message);
    }

    protected function respondAppointmentRefundMutation(Booking $booking, string $message)
    {
        $summary = $this->resolveAppointmentFinancialSummary($booking);

        return $this->respond([
            'appointment' => $this->resolveAppointmentSnapshot($booking),
            'refund_transactions' => $this->resolveAppointmentRefundTransactions($booking),
            'deposit_transactions' => $this->resolveAppointmentDepositTransactions($booking),
            'deposit_total' => (float) ($summary['deposit_previously_collected_amount'] ?? $summary['deposit_contribution'] ?? 0),
            'balance_due' => (float) $summary['balance_due'],
            'amount_due_now' => (float) $summary['amount_due_now'],
            'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
            'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
            'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
            'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
        ], $message);
    }

    protected function resolveAppointmentRefundTransactions(Booking $booking): array
    {
        $methodLabels = [
            'cash' => 'Cash Refund',
            'customer_credit' => 'Customer Credit',
        ];

        return BookingRefund::query()
            ->where('booking_id', (int) $booking->id)
            ->where('status', 'completed')
            ->with(['processor:id,name'])
            ->orderBy('id')
            ->get()
            ->map(function (BookingRefund $refund) use ($methodLabels) {
                $method = (string) $refund->method;
                $isVoidRefund = VoidRefundService::isVoidRefundReason($refund->reason);

                return [
                    'id' => (int) $refund->id,
                    'refund_no' => (string) $refund->refund_no,
                    'amount' => round((float) $refund->amount, 2),
                    'method' => $method,
                    'method_label' => $isVoidRefund
                        ? 'VOID REFUND'
                        : ($methodLabels[$method] ?? ucfirst(str_replace('_', ' ', $method))),
                    'reason' => (string) ($refund->reason ?? ''),
                    'is_void_refund' => $isVoidRefund,
                    'channel' => (string) ($refund->channel ?? 'offline'),
                    'processed_at' => optional($refund->processed_at)?->toIso8601String(),
                    'created_at' => optional($refund->created_at)?->toIso8601String(),
                    'receipt_public_url' => $this->buildReceiptUrlForRefund((int) $refund->id),
                    'created_by' => $refund->processor ? [
                        'id' => (int) $refund->processor->id,
                        'name' => (string) $refund->processor->name,
                    ] : null,
                    'remark' => $refund->remark,
                ];
            })
            ->values()
            ->all();
    }

    protected function buildReceiptUrlForRefund(int $refundId): ?string
    {
        $receiptToken = BookingRefundReceiptToken::query()
            ->where('booking_refund_id', $refundId)
            ->latest('id')
            ->first();

        if (! $receiptToken) {
            $receiptToken = BookingRefundReceiptToken::create([
                'booking_refund_id' => $refundId,
                'token' => Str::random(64),
                'expires_at' => null,
            ]);
        }

        $frontendUrl = rtrim((string) config('services.frontend_url', config('app.url')), '/');

        return $frontendUrl . '/api/proxy/public/refund-receipt/' . $receiptToken->token . '/invoice';
    }

    protected function syncBookingDepositAmountFromOrderItems(Booking $booking): void
    {
        $summary = $this->resolveAppointmentFinancialSummary($booking->fresh(['service']));
        $booking->deposit_amount = (float) ($summary['deposit_previously_collected_amount'] ?? $summary['deposit_contribution'] ?? 0);
        $booking->payment_status = $this->calculateAppointmentPaymentStatus($summary);
        $booking->save();
    }

    public function refreshBookingFinancialState(Booking $booking): void
    {
        $booking->loadMissing(['service']);
        $this->syncBookingDepositAmountFromOrderItems($booking->fresh(['service']));
        $this->staffCommissionService->syncBookingCommissionState($booking->fresh(['service']));
    }

    protected function activeBookingOrderItemQuery(?int $bookingId = null): \Illuminate\Database\Eloquent\Builder
    {
        $query = OrderItem::query()
            ->whereHas('order', fn ($orderQuery) => $orderQuery->whereNotIn('status', self::APPOINTMENT_SEARCH_INACTIVE_ORDER_STATUSES));

        if ($bookingId !== null) {
            $query->where('booking_id', $bookingId);
        }

        return $query;
    }

    /**
     * P1-B: one query for all candidate booking IDs used by appointmentSearch financial summary.
     *
     * Replaces these per-booking activeBookingOrderItemQuery calls inside resolveAppointmentFinancialSummary:
     * 1) line_type=booking_addon (addon paid + addon settlement filter on variant)
     * 2) line_type=booking_deposit (main deposit collected)
     * 3) line_type=booking_addon + variant_name_snapshot='Booking Add-on Deposit'
     * 4) line_type=booking_settlement (main settlement paid)
     *
     * Shared conditions preserved:
     * - order.status NOT IN (voided, cancelled, draft) via whereHas('order')
     * - booking_id in candidate set
     * - only the line_types listed above (exact set used by those four call sites)
     *
     * @param  list<int>  $bookingIds
     */
    protected function preloadAppointmentSearchActiveOrderItems(array $bookingIds): void
    {
        $bookingIds = collect($bookingIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($bookingIds === []) {
            $this->appointmentSearchActiveOrderItemsByBookingId = collect();

            return;
        }

        $items = OrderItem::query()
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('line_type', self::APPOINTMENT_SEARCH_ACTIVE_ORDER_LINE_TYPES)
            ->whereHas(
                'order',
                fn ($orderQuery) => $orderQuery->whereNotIn('status', self::APPOINTMENT_SEARCH_INACTIVE_ORDER_STATUSES)
            )
            ->get([
                'id',
                'order_id',
                'booking_id',
                'line_type',
                'display_name_snapshot',
                'product_name_snapshot',
                'variant_name_snapshot',
                'line_total',
                'line_total_snapshot',
                'line_total_after_discount',
                'effective_line_total',
            ]);

        $this->appointmentSearchActiveOrderItemsByBookingId = $items
            ->groupBy(fn (OrderItem $item) => (int) $item->booking_id)
            ->map(fn ($rows) => $rows->values());
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Booking>  $bookings
     */
    protected function preloadAppointmentSearchBookingServices($bookings): void
    {
        $serviceIds = collect();
        foreach ($bookings as $booking) {
            if (! $booking instanceof Booking) {
                continue;
            }
            $serviceIds = $serviceIds
                ->merge($this->resolveAppointmentPackageServiceIds($booking))
                ->push((int) ($booking->service_id ?? 0));
            foreach ((array) ($booking->addon_items_json ?? []) as $item) {
                $serviceIds->push((int) ($item['linked_booking_service_id'] ?? 0));
                foreach ((array) ($item['addon_items'] ?? []) as $addon) {
                    $serviceIds->push((int) (is_array($addon) ? ($addon['linked_booking_service_id'] ?? 0) : 0));
                }
            }
        }

        $ids = $serviceIds->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->values()->all();
        // Store as Support Collection (id-keyed). Eloquent Collection::only() reindexes to 0..n and breaks get($id).
        $this->appointmentSearchBookingServicesById = $ids === []
            ? collect()
            : collect(
                BookingService::query()
                    ->whereIn('id', $ids)
                    ->get(['id', 'price_mode', 'price_range_min', 'price_range_max', 'service_type', 'deposit_amount'])
                    ->all()
            )->keyBy(fn (BookingService $service) => (int) $service->id);
    }

    /**
     * Resolve booking_services rows for financial price_mode / range meta.
     * Prefer the request-local preload map; fetch any missing IDs in one query.
     *
     * @param  list<int|string>  $serviceIds
     * @return \Illuminate\Support\Collection<int, BookingService>
     */
    protected function resolveBookingServicesForPriceMeta(array $serviceIds): \Illuminate\Support\Collection
    {
        $wanted = collect($serviceIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        if ($wanted->isEmpty()) {
            return collect();
        }

        $result = collect();
        $missing = [];

        if ($this->appointmentSearchBookingServicesById !== null) {
            foreach ($wanted as $serviceId) {
                $service = $this->appointmentSearchBookingServicesById->get($serviceId)
                    ?? $this->appointmentSearchBookingServicesById->get((string) $serviceId)
                    ?? $this->appointmentSearchBookingServicesById->firstWhere('id', $serviceId);
                if ($service) {
                    $result->put($serviceId, $service);
                } else {
                    $missing[] = $serviceId;
                }
            }
        } else {
            $missing = $wanted->all();
        }

        if ($missing !== []) {
            $fetched = BookingService::query()
                ->whereIn('id', array_values(array_unique($missing)))
                ->get(['id', 'price_mode', 'price_range_min', 'price_range_max', 'service_type', 'deposit_amount']);
            foreach ($fetched as $service) {
                $serviceId = (int) $service->id;
                $result->put($serviceId, $service);
                if ($this->appointmentSearchBookingServicesById !== null) {
                    $this->appointmentSearchBookingServicesById->put($serviceId, $service);
                }
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $bookingIds
     */
    protected function preloadAppointmentSearchRefunds(array $bookingIds): void
    {
        $bookingIds = collect($bookingIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($bookingIds === []) {
            $this->appointmentSearchRefundsByBookingId = collect();

            return;
        }

        $this->appointmentSearchRefundsByBookingId = BookingRefund::query()
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('status', ['completed', 'pending'])
            ->whereRaw("COALESCE(reason, '') <> ?", [VoidRefundService::REASON])
            ->get()
            ->groupBy(fn (BookingRefund $refund) => (int) $refund->booking_id)
            ->map(fn ($rows) => $rows->values());
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Booking>  $bookings
     */
    protected function preloadAppointmentSearchPackageBalances($bookings): void
    {
        $pairs = [];
        $customerIds = [];
        $serviceIds = [];
        foreach ($bookings as $booking) {
            if (! $booking instanceof Booking) {
                continue;
            }
            $customerId = (int) ($booking->customer_id ?? 0);
            if ($customerId <= 0) {
                continue;
            }
            foreach ($this->resolveAppointmentPackageServiceIds($booking) as $serviceId) {
                $serviceId = (int) $serviceId;
                if ($serviceId <= 0) {
                    continue;
                }
                $pairs["{$customerId}:{$serviceId}"] = [$customerId, $serviceId];
                $customerIds[$customerId] = $customerId;
                $serviceIds[$serviceId] = $serviceId;
            }
        }

        $this->appointmentSearchPackageBalanceByCustomerService = array_fill_keys(array_keys($pairs), 0);
        if ($pairs === []) {
            return;
        }

        $balances = CustomerServicePackageBalance::query()
            ->select([
                'customer_service_package_balances.id',
                'customer_service_package_balances.customer_service_package_id',
                'customer_service_package_balances.booking_service_id',
                'customer_service_package_balances.remaining_qty',
                'customer_service_packages.customer_id',
            ])
            ->join('customer_service_packages', 'customer_service_packages.id', '=', 'customer_service_package_balances.customer_service_package_id')
            ->whereIn('customer_service_packages.customer_id', array_values($customerIds))
            ->whereIn('customer_service_package_balances.booking_service_id', array_values($serviceIds))
            ->where('customer_service_packages.status', 'active')
            ->where(function ($query) {
                $query->whereNull('customer_service_packages.expires_at')
                    ->orWhere('customer_service_packages.expires_at', '>=', now());
            })
            ->get();

        if ($balances->isEmpty()) {
            return;
        }

        $packageIds = $balances
            ->pluck('customer_service_package_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $reservedRows = $packageIds === []
            ? collect()
            : CustomerServicePackageUsage::query()
                ->selectRaw('customer_service_package_id, booking_service_id, COALESCE(SUM(used_qty), 0) as reserved_qty')
                ->whereIn('customer_service_package_id', $packageIds)
                ->whereIn('booking_service_id', array_values($serviceIds))
                ->where('status', 'reserved')
                ->groupBy('customer_service_package_id', 'booking_service_id')
                ->get();

        $reservedMap = [];
        foreach ($reservedRows as $row) {
            $key = ((int) $row->customer_service_package_id).':'.((int) $row->booking_service_id);
            $reservedMap[$key] = (int) $row->reserved_qty;
        }

        $available = [];
        foreach ($balances as $balance) {
            $customerId = (int) $balance->customer_id;
            $serviceId = (int) $balance->booking_service_id;
            $pairKey = "{$customerId}:{$serviceId}";
            if (! array_key_exists($pairKey, $pairs)) {
                continue;
            }
            $reservedQty = (int) ($reservedMap[((int) $balance->customer_service_package_id).':'.$serviceId] ?? 0);
            $available[$pairKey] = (int) ($available[$pairKey] ?? 0)
                + max(0, (int) $balance->remaining_qty - $reservedQty);
        }

        foreach ($pairs as $pairKey => $_pair) {
            $this->appointmentSearchPackageBalanceByCustomerService[$pairKey] = (int) ($available[$pairKey] ?? 0);
        }
    }

    /**
     * Seed staff_splits memo for the search page (one splits query + fallback staffs).
     *
     * @param  \Illuminate\Support\Collection<int, Booking>  $bookings
     */
    protected function preloadAppointmentSearchStaffSplits($bookings): void
    {
        if (! $this->appointmentSearchMemoEnabled) {
            return;
        }

        $bookingIds = [];
        $fallbackByBooking = [];
        $fallbackStaffIds = [];
        foreach ($bookings as $booking) {
            if (! $booking instanceof Booking) {
                continue;
            }
            $bookingId = (int) $booking->id;
            if ($bookingId <= 0) {
                continue;
            }
            $bookingIds[] = $bookingId;
            $fallback = (int) ($booking->staff_id ?? 0);
            $fallbackByBooking[$bookingId] = $fallback;
            if ($fallback > 0) {
                $fallbackStaffIds[$fallback] = $fallback;
            }
        }

        $bookingIds = array_values(array_unique($bookingIds));
        if ($bookingIds === []) {
            return;
        }

        $splitRows = DB::table('booking_service_staff_splits as splits')
            ->leftJoin('staffs', 'staffs.id', '=', 'splits.staff_id')
            ->whereIn('splits.booking_id', $bookingIds)
            ->orderBy('splits.id')
            ->get([
                'splits.booking_id',
                'splits.staff_id',
                'staffs.name as staff_name',
                'splits.split_percent',
                'splits.share_amount',
                'splits.split_mode',
                'splits.service_commission_rate_snapshot',
            ]);

        $grouped = [];
        foreach ($splitRows as $row) {
            $bookingId = (int) ($row->booking_id ?? 0);
            $staffId = (int) ($row->staff_id ?? 0);
            $sharePercent = (int) ($row->split_percent ?? 0);
            $shareAmount = $row->share_amount !== null ? round((float) $row->share_amount, 2) : null;
            if ($bookingId <= 0 || $staffId <= 0 || ($sharePercent <= 0 && ($shareAmount ?? 0) <= 0)) {
                continue;
            }
            $grouped[$bookingId][] = [
                'staff_id' => $staffId,
                'staff_name' => (string) ($row->staff_name ?? '-'),
                'share_percent' => $sharePercent,
                'share_amount' => $shareAmount,
                'split_mode' => $row->split_mode ? (string) $row->split_mode : null,
                'service_commission_rate_snapshot' => (float) ($row->service_commission_rate_snapshot ?? 0),
            ];
        }

        if ($fallbackStaffIds !== []) {
            $fallbackStaffs = Staff::query()
                ->whereIn('id', array_values($fallbackStaffIds))
                ->get(['id', 'name', 'service_commission_rate'])
                ->keyBy(fn (Staff $staff) => (int) $staff->id);

            foreach ($fallbackStaffs as $staffId => $staff) {
                $this->appointmentSearchMemo["staff_fallback:{$staffId}"] = [
                    'staff_id' => (int) $staff->id,
                    'staff_name' => (string) ($staff->name ?? '-'),
                    'share_percent' => 100,
                    'service_commission_rate_snapshot' => (float) ($staff->service_commission_rate ?? 0),
                ];
            }
        }

        foreach ($bookingIds as $bookingId) {
            $fallback = (int) ($fallbackByBooking[$bookingId] ?? 0);
            $memoKey = "staff_splits:{$bookingId}:fallback:{$fallback}";
            $rows = $grouped[$bookingId] ?? [];
            if ($rows === [] && $fallback > 0) {
                $fallbackRow = $this->resolveStaffSplitFallbackStaff($fallback);
                $rows = $fallbackRow !== null ? [$fallbackRow] : [];
            }
            $this->appointmentSearchMemo[$memoKey] = $rows;
        }
    }

    /**
     * Seed pos_cart_ids memo for the search page (one join instead of N whereHas).
     *
     * @param  list<int>  $bookingIds
     */
    protected function preloadAppointmentSearchPosCartIds(array $bookingIds): void
    {
        if (! $this->appointmentSearchMemoEnabled) {
            return;
        }

        $bookingIds = collect($bookingIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        foreach ($bookingIds as $bookingId) {
            $this->appointmentSearchMemo["pos_cart_ids:{$bookingId}"] = [];
        }

        if ($bookingIds === []) {
            return;
        }

        $rows = DB::table('order_item_staff_splits as splits')
            ->join('order_items as oi', 'oi.id', '=', 'splits.order_item_id')
            ->whereIn('oi.booking_id', $bookingIds)
            ->orderBy('splits.id')
            ->get(['oi.booking_id', 'splits.snapshot']);

        $byBooking = [];
        foreach ($rows as $row) {
            $bookingId = (int) ($row->booking_id ?? 0);
            if ($bookingId <= 0) {
                continue;
            }
            $snapshot = $row->snapshot;
            $data = is_array($snapshot) ? $snapshot : json_decode((string) $snapshot, true);
            $cartId = (int) (is_array($data) ? ($data['cart_service_item_id'] ?? 0) : 0);
            if ($cartId <= 0) {
                continue;
            }
            $byBooking[$bookingId][] = $cartId;
        }

        foreach ($bookingIds as $bookingId) {
            $this->appointmentSearchMemo["pos_cart_ids:{$bookingId}"] = array_values(array_unique($byBooking[$bookingId] ?? []));
        }
    }

    /**
     * Seed pkg_claims + pkg_usage_early memo for the search page (one usages query + optional fallback).
     *
     * @param  \Illuminate\Support\Collection<int, Booking>  $bookings
     */
    protected function preloadAppointmentSearchPackageUsages($bookings): void
    {
        if (! $this->appointmentSearchMemoEnabled) {
            return;
        }

        $bookingList = collect($bookings)->filter(fn ($booking) => $booking instanceof Booking)->values();
        if ($bookingList->isEmpty()) {
            return;
        }

        $bookingIds = $bookingList
            ->map(fn (Booking $booking) => (int) $booking->id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $cartByBooking = [];
        $allCartIds = [];
        foreach ($bookingIds as $bookingId) {
            /** @var list<int> $cartIds */
            $cartIds = $this->appointmentSearchMemo["pos_cart_ids:{$bookingId}"] ?? [];
            $cartByBooking[$bookingId] = $cartIds;
            foreach ($cartIds as $cartId) {
                $cartId = (int) $cartId;
                if ($cartId > 0) {
                    $allCartIds[$cartId] = $cartId;
                }
            }
        }
        $allCartIds = array_values($allCartIds);

        $claimUsages = CustomerServicePackageUsage::query()
            ->with(['customerServicePackage.servicePackage'])
            ->whereIn('status', ['reserved', 'consumed'])
            ->where(function ($q) use ($bookingIds, $allCartIds) {
                $q->whereIn('booking_id', $bookingIds)
                    ->orWhere(function ($q2) use ($bookingIds) {
                        $q2->where('used_from', 'POS')
                            ->whereIn('used_ref_id', $bookingIds)
                            ->whereNull('booking_id');
                    });

                if ($allCartIds !== []) {
                    $q->orWhere(function ($q3) use ($allCartIds) {
                        $q3->where('used_from', 'POS')
                            ->whereIn('used_ref_id', $allCartIds);
                    })->orWhereIn('booking_id', $allCartIds);
                }
            })
            ->get();

        $fallbackPairs = [];
        foreach ($bookingList as $booking) {
            $bookingId = (int) $booking->id;
            $cartIds = $cartByBooking[$bookingId] ?? [];
            $matching = $claimUsages->filter(function (CustomerServicePackageUsage $usage) use ($bookingId, $cartIds) {
                $usageBookingId = (int) ($usage->booking_id ?? 0);
                if ($usageBookingId === $bookingId) {
                    return true;
                }
                if (
                    $usageBookingId === 0
                    && strtoupper((string) ($usage->used_from ?? '')) === 'POS'
                    && (int) ($usage->used_ref_id ?? 0) === $bookingId
                ) {
                    return true;
                }
                if ($cartIds === []) {
                    return false;
                }
                if (
                    strtoupper((string) ($usage->used_from ?? '')) === 'POS'
                    && in_array((int) ($usage->used_ref_id ?? 0), $cartIds, true)
                ) {
                    return true;
                }

                return in_array($usageBookingId, $cartIds, true);
            });

            $activeServiceIds = $this->resolveAppointmentPackageServiceIds($booking);
            $claims = $matching
                ->filter(function (CustomerServicePackageUsage $usage) use ($activeServiceIds) {
                    $bookingServiceId = (int) ($usage->booking_service_id ?? 0);

                    return $bookingServiceId > 0 && $activeServiceIds->contains($bookingServiceId);
                })
                ->map(fn (CustomerServicePackageUsage $usage) => $this->mapPackageUsageClaimRow($usage))
                ->values()
                ->all();

            $serviceId = (int) ($booking->service_id ?? 0);
            $addonFingerprint = md5(json_encode($booking->addon_items_json ?? []));
            $claimsKey = "pkg_claims:{$bookingId}:svc:{$serviceId}:addons:{$addonFingerprint}";
            $this->appointmentSearchMemo[$claimsKey] = $claims;

            $early = $claimUsages
                ->filter(fn (CustomerServicePackageUsage $usage) => (int) ($usage->booking_id ?? 0) === $bookingId)
                ->sortByDesc(fn (CustomerServicePackageUsage $usage) => (int) $usage->id)
                ->first();

            if ($early === null && $booking->customer_id && $booking->service_id) {
                $fallbackPairs[$bookingId] = [
                    'customer_id' => (int) $booking->customer_id,
                    'service_id' => (int) $booking->service_id,
                    'cart_ids' => $cartIds,
                ];
            } else {
                $this->appointmentSearchMemo["pkg_usage_early:{$bookingId}"] = $early;
            }
        }

        if ($fallbackPairs === []) {
            return;
        }

        $fallbackCustomerIds = array_values(array_unique(array_column($fallbackPairs, 'customer_id')));
        $fallbackServiceIds = array_values(array_unique(array_column($fallbackPairs, 'service_id')));
        $fallbackUsages = CustomerServicePackageUsage::query()
            ->with(['customerServicePackage.servicePackage'])
            ->whereIn('customer_id', $fallbackCustomerIds)
            ->whereIn('booking_service_id', $fallbackServiceIds)
            ->whereIn('status', ['reserved', 'consumed'])
            ->orderByDesc('id')
            ->get();

        foreach ($fallbackPairs as $bookingId => $pair) {
            $customerId = (int) $pair['customer_id'];
            $serviceId = (int) $pair['service_id'];
            /** @var list<int> $cartIds */
            $cartIds = $pair['cart_ids'];
            $early = $fallbackUsages
                ->filter(function (CustomerServicePackageUsage $usage) use ($customerId, $serviceId, $cartIds) {
                    if ((int) ($usage->customer_id ?? 0) !== $customerId) {
                        return false;
                    }
                    if ((int) ($usage->booking_service_id ?? 0) !== $serviceId) {
                        return false;
                    }
                    // Match resolveAppointmentFinancialSummary early fallback: when cart ids exist,
                    // restrict to those booking_id values; when empty, any matching usage is eligible.
                    if ($cartIds !== []) {
                        return in_array((int) ($usage->booking_id ?? 0), $cartIds, true);
                    }

                    return true;
                })
                ->sortByDesc(fn (CustomerServicePackageUsage $usage) => (int) $usage->id)
                ->first();

            $this->appointmentSearchMemo["pkg_usage_early:{$bookingId}"] = $early;
        }
    }

    /**
     * Seed visit_finalized memo for a booking ID set (one OSI scan instead of N exists()).
     *
     * Mirrors appointmentVisitCheckoutFinalized:
     * - true if active order_items include booking_settlement
     * - else true if an OrderServiceItem exists on an order that has no booking_deposit line for that booking
     *
     * @param  list<int>  $bookingIds
     */
    protected function preloadAppointmentSearchVisitFinalized(array $bookingIds): void
    {
        if (! $this->appointmentSearchMemoEnabled) {
            return;
        }

        $bookingIds = collect($bookingIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        foreach ($bookingIds as $bookingId) {
            $this->appointmentSearchMemo["visit_finalized:{$bookingId}"] = false;
        }

        if ($bookingIds === []) {
            return;
        }

        $remaining = [];
        foreach ($bookingIds as $bookingId) {
            if ($this->appointmentSearchActiveOrderItemsByBookingId !== null) {
                $preloaded = $this->appointmentSearchActiveOrderItemsByBookingId->get($bookingId, collect());
                if ($preloaded->contains(fn (OrderItem $item) => (string) $item->line_type === 'booking_settlement')) {
                    $this->appointmentSearchMemo["visit_finalized:{$bookingId}"] = true;

                    continue;
                }
            }
            $remaining[] = $bookingId;
        }

        if ($remaining === []) {
            return;
        }

        $finalizedIds = DB::table('order_service_items as osi')
            ->whereIn('osi.booking_id', $remaining)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('order_items as oi')
                    ->whereColumn('oi.order_id', 'osi.order_id')
                    ->whereColumn('oi.booking_id', 'osi.booking_id')
                    ->where('oi.line_type', 'booking_deposit');
            })
            ->distinct()
            ->pluck('osi.booking_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($finalizedIds as $bookingId) {
            $this->appointmentSearchMemo["visit_finalized:{$bookingId}"] = true;
        }
    }

    /**
     * Active order items for a booking, optionally filtered by line_type / variant snapshot.
     * Uses P1-B preload during appointmentSearch; otherwise falls back to activeBookingOrderItemQuery.
     *
     * @return \Illuminate\Support\Collection<int, OrderItem>
     */
    protected function activeBookingOrderItemsFiltered(
        int $bookingId,
        string $lineType,
        ?string $variantNameSnapshot = null,
    ): \Illuminate\Support\Collection {
        $bookingId = (int) $bookingId;

        if ($this->appointmentSearchActiveOrderItemsByBookingId !== null) {
            return $this->appointmentSearchActiveOrderItemsByBookingId
                ->get($bookingId, collect())
                ->filter(function (OrderItem $item) use ($lineType, $variantNameSnapshot) {
                    if ((string) ($item->line_type ?? '') !== $lineType) {
                        return false;
                    }
                    if ($variantNameSnapshot !== null
                        && (string) ($item->variant_name_snapshot ?? '') !== $variantNameSnapshot) {
                        return false;
                    }

                    return true;
                })
                ->values();
        }

        $query = $this->activeBookingOrderItemQuery($bookingId)->where('line_type', $lineType);
        if ($variantNameSnapshot !== null) {
            $query->where('variant_name_snapshot', $variantNameSnapshot);
        }

        return $query->get();
    }

    protected function refreshOrderTotalsFromItems(Order $order): void
    {
        $order->loadMissing('items');
        $subtotal = round((float) $order->items->sum(fn (OrderItem $item) => (float) ($item->line_total_after_discount ?? $item->line_total ?? 0)), 2);
        $order->update([
            'subtotal' => $subtotal,
            'grand_total' => $subtotal,
        ]);
    }

    private function orderPaymentMethodForRows(array $paymentRows): ?string
    {
        if (count($paymentRows) === 0) {
            return null;
        }

        return count($paymentRows) === 1 ? (string) $paymentRows[0]['method'] : 'split';
    }

    private function settleCustomerBalancePayment(Order $order, ?int $customerId, array $paymentRows, ?int $userId): void
    {
        $walletAmount = round((float) collect($paymentRows)->where('method', 'customer_balance')->sum('amount'), 2);
        if ($walletAmount <= 0) return;
        if (! $customerId) throw ValidationException::withMessages(['payments' => 'Customer Balance requires a selected member.']);
        if ($walletAmount > (float) $order->grand_total + 0.0001) throw ValidationException::withMessages(['payments' => 'Customer Balance cannot exceed the amount payable.']);
        $customer = Customer::query()->findOrFail($customerId);
        app(CustomerWalletService::class)->payForCrmOrder($customer, (int) $order->id, (string) $order->order_number, (string) $walletAmount, $userId);
    }

    private function syncCustomerBalancePaymentDelta(Order $order, ?int $customerId, float $previousWalletAmount, float $newWalletAmount, ?int $userId): void
    {
        if (abs($previousWalletAmount - $newWalletAmount) < 0.0001) {
            return;
        }
        if ($newWalletAmount > 0.0001 && ! $customerId) {
            throw ValidationException::withMessages(['payments' => 'Customer Balance requires a selected member.']);
        }
        if (! $customerId) {
            throw ValidationException::withMessages(['payments' => 'Customer Balance requires a selected member.']);
        }
        if ($newWalletAmount > (float) $order->grand_total + 0.0001) {
            throw ValidationException::withMessages(['payments' => 'Customer Balance cannot exceed the amount payable.']);
        }
        $customer = Customer::query()->findOrFail($customerId);
        app(CustomerWalletService::class)->applyCrmOrderPaymentDelta(
            $customer,
            (int) $order->id,
            (string) $order->order_number,
            (string) $previousWalletAmount,
            (string) $newWalletAmount,
            $userId,
        );
    }

    private function syncRefundCustomerCredit(
        Booking $booking,
        BookingRefund $refund,
        string $previousMethod,
        float $previousAmount,
        string $newMethod,
        float $newAmount,
        ?int $userId,
    ): void {
        $previousCredit = strtolower(trim($previousMethod)) === 'customer_credit'
            ? round(max(0.0, $previousAmount), 2)
            : 0.0;
        $newCredit = strtolower(trim($newMethod)) === 'customer_credit'
            ? round(max(0.0, $newAmount), 2)
            : 0.0;

        if (abs($previousCredit - $newCredit) < 0.0001) {
            return;
        }

        $customerId = (int) ($booking->customer_id ?? 0);
        if ($newCredit > 0.0001 && $customerId <= 0) {
            throw ValidationException::withMessages(['method' => 'Customer Credit requires a selected member.']);
        }
        if ($customerId <= 0) {
            throw ValidationException::withMessages(['method' => 'Customer Credit requires a selected member.']);
        }

        $customer = Customer::query()->findOrFail($customerId);
        app(CustomerWalletService::class)->applyCrmRefundCreditDelta(
            $customer,
            (int) $refund->id,
            (string) $refund->refund_no,
            (string) $previousCredit,
            (string) $newCredit,
            $userId,
        );
    }

    private function replaceOrderPayments(Order $order, array $paymentRows, string $source): void
    {
        $order->payments()->delete();
        foreach ($paymentRows as $row) {
            $order->payments()->create([
                'payment_method' => (string) $row['method'],
                'amount' => round((float) $row['amount'], 2),
                'meta' => ['source' => $source],
            ]);
        }
    }

    protected function deductPosCheckoutStock(PosCart $cart, ?int $actorUserId = null): void
    {
        foreach ($cart->items as $item) {
            $qty = max(0, (int) $item->qty);
            if ($qty <= 0) {
                continue;
            }

            $variant = $item->variant;
            $product = $variant?->product ?? $item->product;
            if (! $product) {
                continue;
            }

            if ($variant) {
                $lockedVariant = ProductVariant::query()
                    ->with(['bundleItems.componentVariant.product'])
                    ->where('id', (int) $variant->id)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedVariant) {
                    continue;
                }

                // Bundle SKUs: inventory lives on component variants (same as OrderReserveService).
                if ($lockedVariant->is_bundle) {
                    $lockedVariant->loadMissing('bundleItems.componentVariant.product');
                    foreach ($lockedVariant->bundleItems as $bundleItem) {
                        $component = $bundleItem->componentVariant;
                        if (! $component || ! $component->track_stock) {
                            continue;
                        }

                        $required = (int) ($bundleItem->quantity ?? 1) * $qty;
                        if ($required <= 0) {
                            continue;
                        }

                        $componentVariant = ProductVariant::query()
                            ->where('id', (int) $component->id)
                            ->lockForUpdate()
                            ->first();
                        if (! $componentVariant) {
                            continue;
                        }

                        $beforeQty = (int) ($componentVariant->stock ?? 0);
                        $afterQty = max(0, $beforeQty - $required);
                        if ($afterQty === $beforeQty) {
                            continue;
                        }

                        $unitCost = (float) ($componentVariant->cost_price ?? 0);
                        $beforeInventory = round($beforeQty * $unitCost, 2);
                        $afterInventory = round($afterQty * $unitCost, 2);

                        $componentVariant->stock = $afterQty;
                        $componentVariant->save();

                        $componentProduct = $componentVariant->relationLoaded('product')
                            ? $componentVariant->product
                            : Product::query()->find($componentVariant->product_id);

                        ProductStockMovement::create([
                            'store_location_id' => (int) $cart->store_location_id,
                            'product_id' => (int) ($componentProduct?->id ?? $componentVariant->product_id),
                            'product_variant_id' => (int) $componentVariant->id,
                            'type' => 'stock_out',
                            'quantity_before' => $beforeQty,
                            'quantity_change' => $required,
                            'quantity_after' => $afterQty,
                            'cost_price_before' => $unitCost,
                            'cost_price_after' => $unitCost,
                            'inventory_value_before' => $beforeInventory,
                            'inventory_value_after' => $afterInventory,
                            'input_cost_price_per_unit' => null,
                            'remark' => 'POS checkout (bundle)',
                            'created_by_user_id' => $actorUserId,
                        ]);
                    }

                    continue;
                }

                if (! $lockedVariant->track_stock) {
                    continue;
                }

                $beforeQty = (int) ($lockedVariant->stock ?? 0);
                $afterQty = max(0, $beforeQty - $qty);
                if ($afterQty === $beforeQty) {
                    continue;
                }

                $unitCost = (float) ($lockedVariant->cost_price ?? 0);
                $beforeInventory = round($beforeQty * $unitCost, 2);
                $afterInventory = round($afterQty * $unitCost, 2);

                $lockedVariant->stock = $afterQty;
                $lockedVariant->save();

                ProductStockMovement::create([
                    'store_location_id' => (int) $cart->store_location_id,
                    'product_id' => (int) $product->id,
                    'product_variant_id' => (int) $lockedVariant->id,
                    'type' => 'stock_out',
                    'quantity_before' => $beforeQty,
                    'quantity_change' => $qty,
                    'quantity_after' => $afterQty,
                    'cost_price_before' => $unitCost,
                    'cost_price_after' => $unitCost,
                    'inventory_value_before' => $beforeInventory,
                    'inventory_value_after' => $afterInventory,
                    'input_cost_price_per_unit' => null,
                    'remark' => 'POS checkout',
                    'created_by_user_id' => $actorUserId,
                ]);

                continue;
            }

            if (! $product->track_stock) {
                continue;
            }

            $lockedProduct = Product::query()
                ->where('id', (int) $product->id)
                ->lockForUpdate()
                ->first();
            if (! $lockedProduct) {
                continue;
            }

            $beforeQty = (int) ($lockedProduct->stock ?? 0);
            $afterQty = max(0, $beforeQty - $qty);
            if ($afterQty === $beforeQty) {
                continue;
            }

            $unitCost = (float) ($lockedProduct->cost_price ?? 0);
            $beforeInventory = round($beforeQty * $unitCost, 2);
            $afterInventory = round($afterQty * $unitCost, 2);

            $lockedProduct->stock = $afterQty;
            $lockedProduct->stock_quantity = $afterQty;
            $lockedProduct->inventory_value = $afterInventory;
            $lockedProduct->save();

            ProductStockMovement::create([
                'store_location_id' => (int) $cart->store_location_id,
                'product_id' => (int) $lockedProduct->id,
                'product_variant_id' => null,
                'type' => 'stock_out',
                'quantity_before' => $beforeQty,
                'quantity_change' => $qty,
                'quantity_after' => $afterQty,
                'cost_price_before' => $unitCost,
                'cost_price_after' => $unitCost,
                'inventory_value_before' => $beforeInventory,
                'inventory_value_after' => $afterInventory,
                'input_cost_price_per_unit' => null,
                'remark' => 'POS checkout',
                'created_by_user_id' => $actorUserId,
            ]);
        }
    }

    /**
     * Validate stock for the cart after applying one product line change.
     * Aggregates bundle component demand with regular SKUs (shared physical stock).
     *
     * @param  list<int>  $excludeCartItemIds  extra cart lines to omit from the base projection
     */
    protected function validateCartStockForProposedLine(
        PosCart $cart,
        Product $product,
        ?ProductVariant $variant,
        int $quantity,
        ?int $replaceCartItemId = null,
        array $excludeCartItemIds = [],
    ): void {
        app(\App\Services\Ecommerce\PosBranchInventoryService::class)->validateCartWithProposedLine(
            $cart,
            [
                'product_id' => (int) $product->id,
                'product_variant_id' => $variant?->id,
                'quantity' => $quantity,
            ],
            $replaceCartItemId,
            $excludeCartItemIds,
        );
    }

    public function sendReceiptEmail(Request $request, int $orderId)
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        $order = Order::query()
            ->with(['items.booking', 'items.product', 'items.productVariant', 'items.bookingService', 'serviceItems', 'bankAccount'])
            ->findOrFail($orderId);
        $this->authorizeReceiptOrderBranch($request, $order);

        $receiptUrl = $this->buildReceiptUrl($order, $request);

        $pdf = $this->invoiceService->buildPdf($order);
        $invoiceIdentity = $this->invoiceService->resolveInvoiceProfile($order);

        $bookingForReceipt = $this->resolveBookingForReceiptEmail($order);
        $packageClaimsByBsId = [];
        if ($bookingForReceipt) {
            $usages = \App\Models\Booking\CustomerServicePackageUsage::query()
                ->where(function ($q) use ($bookingForReceipt) {
                    $q->where('booking_id', (int) $bookingForReceipt->id)
                        ->orWhere(function ($q2) use ($bookingForReceipt) {
                            $q2->where('used_from', 'POS')
                                ->where('used_ref_id', (int) $bookingForReceipt->id);
                        });
                })
                ->whereIn('status', ['reserved', 'consumed'])
                ->with('customerServicePackage.servicePackage')
                ->get();
            foreach ($usages as $usage) {
                $bsId = (int) $usage->booking_service_id;
                if ($bsId > 0) {
                    $pkgName = $usage->customerServicePackage?->servicePackage?->name ?? null;
                    $packageClaimsByBsId[$bsId] = $pkgName;
                }
            }
        }

        $itemsPayload = $order->items->flatMap(function (OrderItem $item) use ($packageClaimsByBsId) {
            $row = $this->invoiceService->mapOrderItemToInvoiceRow($item);
            $quantity = max(1, (int) ($row['quantity'] ?? 1));
            $bookingProductOptions = collect($row['selected_booking_product_options'] ?? [])
                ->flatMap(fn ($question) => is_array($question) ? ($question['options'] ?? []) : [])
                ->filter(fn ($option) => is_array($option))
                ->values();
            $optionLineTotal = (float) $bookingProductOptions->sum(fn (array $option) => (float) ($option['extra_price'] ?? 0) * $quantity);

            $bsId = (int) ($item->booking_service_id ?? 0);
            $pkgCovered = $bsId > 0 && isset($packageClaimsByBsId[$bsId]);

            $lines = [[
                ...$this->invoiceService->mapInvoiceRowToEmailItem($row),
                'qty' => $quantity,
                'line_total' => max(0, (float) $row['line_total'] - $optionLineTotal),
                'package_covered' => $pkgCovered,
                'package_name' => $pkgCovered ? ($packageClaimsByBsId[$bsId] ?? null) : null,
            ]];

            foreach ($bookingProductOptions as $option) {
                $label = trim((string) ($option['label'] ?? '')) ?: 'Booking Product Option';
                $cnLabel = trim((string) ($option['cn_label'] ?? ''));
                $lines[] = [
                    'name' => $label,
                    'cn_name' => $cnLabel !== '' ? $cnLabel : null,
                    'variant_name' => null,
                    'variant_cn_name' => null,
                    'qty' => $quantity,
                    'line_total' => (float) ($option['extra_price'] ?? 0) * $quantity,
                ];
            }

            return $lines;
        })->values()->all();

        $orderNumber = (string) ($order->order_number ?? $order->id);
        $placedAt = $order->placed_at?->toDateTimeString() ?? $order->created_at?->toDateTimeString() ?? now()->toDateTimeString();
        $pdfFilename = 'Invoice-' . $orderNumber . '.pdf';

        $booking = $bookingForReceipt;

        if ($booking) {
            Mail::to($validated['email'])->send(new BookingSettlementReceiptMail(
                bookingReference: (string) ($booking->booking_code ?? ''),
                appointmentAt: $booking->start_at?->format('Y-m-d H:i') ?? '—',
                orderNumber: $orderNumber,
                placedAt: $placedAt,
                totalAmount: (float) ($order->grand_total ?? 0),
                paymentMethodDisplay: OrderReceiptEmailLabels::paymentMethod($order),
                paymentStatusDisplay: OrderReceiptEmailLabels::paymentStatus($order),
                receiptUrl: $receiptUrl,
                pdfBytes: $pdf->output(),
                pdfFilename: $pdfFilename,
                items: $itemsPayload,
                venue: \App\Support\BranchEmailPresentation::from($booking->storeLocation),
                invoiceIdentity: $invoiceIdentity,
            ));
        } else {
            Mail::to($validated['email'])->send(new PosOrderReceiptMail(
                orderNumber: $orderNumber,
                placedAt: $placedAt,
                totalAmount: (float) ($order->grand_total ?? 0),
                paymentMethodDisplay: OrderReceiptEmailLabels::paymentMethod($order),
                paymentStatusDisplay: OrderReceiptEmailLabels::paymentStatus($order),
                receiptUrl: $receiptUrl,
                pdfBytes: $pdf->output(),
                pdfFilename: $pdfFilename,
                items: $itemsPayload,
                invoiceIdentity: $invoiceIdentity,
            ));
        }

        return $this->respond([
            'ok' => true,
        ]);
    }

    protected function resolveBookingForReceiptEmail(Order $order): ?Booking
    {
        $order->loadMissing(['items.booking', 'serviceItems']);
        $ids = $order->items->pluck('booking_id')->concat($order->serviceItems->pluck('booking_id'))
            ->filter()->map(fn ($id) => (int) $id)->unique()->values();
        return $ids->count() === 1 ? Booking::query()->with('storeLocation')->find($ids->first()) : null;
    }

    private function authorizeReceiptOrderBranch(Request $request, Order $order): void
    {
        $ids = $order->items()->whereNotNull('fulfillment_store_location_id')->pluck('fulfillment_store_location_id')
            ->push($order->store_location_id)->filter()->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) return;
        $accessible = app(\App\Services\StoreLocationAccessService::class)->accessibleStoreLocations($request->user())
            ->whereIn('id', $ids)->pluck('id');
        abort_if($accessible->count() !== $ids->count(), 403, __('You cannot email a receipt for an inaccessible Branch Order.'));
    }

    /**
     * @param int[] $bookingIds
     */
    protected function dispatchBookingConfirmationEmails(array $bookingIds): void
    {
        if (empty($bookingIds)) {
            return;
        }

        $bookings = Booking::query()
            ->with(['service', 'staff', 'customer', 'storeLocation'])
            ->whereIn('id', $bookingIds)
            ->where('status', 'CONFIRMED')
            ->get();

        foreach ($bookings as $booking) {
            $recipientEmail = $booking->billing_email
                ?: $booking->guest_email
                ?: $booking->customer?->email;

            if (! $recipientEmail || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                Log::info('Booking confirmation email skipped — no valid email.', ['booking_id' => $booking->id]);
                continue;
            }

            $bookingGuestName = trim((string) ($booking->guest_name ?? ''));
            if (str_starts_with(strtoupper($bookingGuestName), 'UNKNOWN')) {
                Log::info('Booking confirmation email skipped — unknown guest.', ['booking_id' => $booking->id]);
                continue;
            }

            $customerName = $booking->billing_name
                ?: $booking->guest_name
                ?: $booking->customer?->name
                ?: 'Customer';

            try {
                $contactPhone = $this->resolveContactPhoneForEmail();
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
                    source: (string) ($booking->source ?? 'STAFF'),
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
    }

    protected function sendBookingRescheduledEmail(Booking $booking, ?Carbon $oldStart, ?Carbon $oldEnd): void
    {
        $recipientEmail = $booking->billing_email
            ?: $booking->guest_email
            ?: $booking->customer?->email;

        if (! $recipientEmail || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $bookingGuestName = trim((string) ($booking->guest_name ?? ''));
        if (str_starts_with(strtoupper($bookingGuestName), 'UNKNOWN')) {
            return;
        }

        $customerName = $booking->billing_name
            ?: $booking->guest_name
            ?: $booking->customer?->name
            ?: 'Customer';

        $addonItems = collect(is_array($booking->addon_items_json) ? $booking->addon_items_json : [])
            ->map(fn ($item) => is_array($item) ? [
                'name' => (string) ($item['name'] ?? $item['label'] ?? 'Add-on'),
                'extra_price' => round((float) ($item['extra_price'] ?? 0), 2),
            ] : null)
            ->filter()
            ->values()
            ->all();

        $contactPhone = $this->resolveContactPhoneForEmail();

        try {
            Mail::to($recipientEmail)->queue(new BookingRescheduledMail(
                customerName: $customerName,
                bookingCode: (string) ($booking->booking_code ?? ''),
                serviceName: (string) ($booking->service?->name ?? 'Service'),
                addonItems: $addonItems,
                staffName: (string) ($booking->staff?->name ?? ''),
                oldDate: $oldStart?->format('l, d M Y') ?? '—',
                oldStartTime: $oldStart?->format('h:i A') ?? '—',
                oldEndTime: $oldEnd?->format('h:i A') ?? '—',
                newDate: $booking->start_at?->format('l, d M Y') ?? '—',
                newStartTime: $booking->start_at?->format('h:i A') ?? '—',
                newEndTime: $booking->end_at?->format('h:i A') ?? '—',
                durationMin: (int) ($booking->service?->duration_min ?? 0),
                contactPhone: $contactPhone,
                    venue: \App\Support\BranchEmailPresentation::from($booking->storeLocation),
            ));

            Log::info('Booking rescheduled email queued.', [
                'booking_id' => $booking->id,
                'email' => $recipientEmail,
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to queue booking rescheduled email.', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function resolveContactPhoneForEmail(): string
    {
        $widget = SettingService::get('shop_contact_widget', null, 'booking');
        $phone = data_get($widget, 'whatsapp.phone');

        if ($phone && is_string($phone) && trim($phone) !== '') {
            return trim($phone);
        }

        return '010-387 0881';
    }

    protected function resolveCart(int $staffUserId): PosCart
    {
        $request = request();
        $branchId = (int) $request->input('store_location_id', $request->query('store_location_id', 0));
        if ($branchId <= 0) {
            throw ValidationException::withMessages(['store_location_id' => __('A specific Branch is required for POS; All Branches is not operational.')]);
        }

        $branch = app(StoreLocationAccessService::class)
            ->authorizeStoreLocation($request->user(), $branchId, false);
        if (! $branch->is_pos_available) {
            throw ValidationException::withMessages(['store_location_id' => __('The selected Branch is not available for POS.')]);
        }

        // A cart is operational state owned by one operator *and* one Branch.
        // Deliberately exclude legacy NULL carts: their Branch must be reconciled
        // through pos-branch:backfill, never guessed from the current Header.
        return PosCart::firstOrCreate([
            'staff_user_id' => $staffUserId,
            'store_location_id' => (int) $branch->id,
        ]);
    }

    protected function serializeCart(PosCart $cart): array
    {
        $isStaffUser = !empty($cart->staffUser?->staff_id);

        $cart->loadMissing([
            'appointmentSettlementItems.booking',
            'serviceItems.bookingService',
        ]);

        $cartPricing = $this->buildCartPricing($cart, $isStaffUser);

        $items = $cart->items->map(function (PosCartItem $item) use ($isStaffUser, $cartPricing) {
            if (strtolower((string) ($item->item_type ?? 'product')) === 'booking_product') {
                $pricing = $cartPricing['items'][(int) $item->id] ?? $this->resolvePosCartItemPricing($item, $isStaffUser);

                return [
                    'id' => $item->id,
                    'item_type' => 'BOOKING_PRODUCT',
                    'booking_product_id' => (int) ($item->booking_product_id ?? 0),
                    'booking_product_category' => $item->bookingProduct?->categories?->first()?->name,
                    'qty' => (int) $item->qty,
                    'unit_price' => (float) $pricing['effective_unit_price'],
                    'line_total' => (float) $pricing['effective_line_total'],
                    'unit_price_snapshot' => (float) $pricing['unit_price_snapshot'],
                    'line_total_snapshot' => (float) $pricing['line_total_snapshot'],
                    'product_name' => (string) ($item->bookingProduct?->name ?? 'Booking Product'),
                    'product_cn_name' => $item->bookingProduct?->cn_name,
                    'selected_booking_product_options' => $item->selected_booking_product_options,
                    'discount_type' => $item->discount_type,
                    'discount_value' => (float) ($item->discount_value ?? 0),
                    'discount_remark' => $item->discount_remark,
                    'discount_amount' => (float) ($pricing['manual_discount_amount'] ?? 0),
                    'line_total_after_discount' => (float) ($pricing['line_total_after_discount'] ?? $pricing['effective_line_total']),
                    'promotion_applied' => false,
                    'manual_discount_allowed' => true,
                ];
            }
            $variant = $item->variant;
            $product = $variant?->product ?? $item->product;
            $pricing = $cartPricing['items'][(int) $item->id] ?? $this->resolvePosCartItemPricing($item, $isStaffUser);

            return [
                'id' => $item->id,
                'qty' => $item->qty,
                'unit_price' => (float) $pricing['effective_unit_price'],
                'line_total' => (float) $pricing['effective_line_total'],
                'unit_price_snapshot' => (float) $pricing['unit_price_snapshot'],
                'line_total_snapshot' => (float) $pricing['line_total_snapshot'],
                'is_staff_free_applied' => (bool) $pricing['is_staff_free_applied'],
                'product_id' => $product?->id,
                'variant_id' => $variant?->id,
                'variant_name' => $variant?->title,
                'variant_cn_name' => $variant?->cn_name,
                'variant_sku' => $variant?->sku,
                'product_name' => $product?->name,
                'product_cn_name' => $product?->cn_name,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) ($item->discount_value ?? 0),
                'discount_remark' => $item->discount_remark,
                'discount_amount' => (float) ($pricing['manual_discount_amount'] ?? 0),
                'line_total_after_discount' => (float) ($pricing['line_total_after_discount'] ?? $pricing['effective_line_total']),
                'promotion_applied' => (bool) ($pricing['promotion_applied'] ?? false),
                'promotion_name' => $pricing['promotion_name'] ?? null,
                'promotion_summary' => $pricing['promotion_summary'] ?? null,
                'promotion_snapshot' => $pricing['promotion_snapshot'] ?? null,
                'promotion_discount_amount' => (float) ($pricing['promotion_discount_amount'] ?? 0),
                'manual_discount_allowed' => !($pricing['promotion_applied'] ?? false),
            ];
        })->values();

        $serviceClaimStatuses = $this->resolveServiceItemClaimStatuses($cart);
        $depositBreakdown = $this->resolvePosBookingDepositBreakdown($cart, $serviceClaimStatuses);
        $depositByServiceItemId = collect($depositBreakdown['deposit_by_service_item'] ?? [])
            ->mapWithKeys(fn ($amount, $id) => [(int) $id => (float) $amount])
            ->all();
        $depositAddonByServiceItemId = (array) ($depositBreakdown['deposit_by_service_item_addons'] ?? []);
        $depositOverrideByServiceItemId = (array) ($depositBreakdown['deposit_by_service_item_overrides'] ?? []);

        $serviceItems = $cart->serviceItems->map(function (PosCartServiceItem $item) use ($depositByServiceItemId, $depositAddonByServiceItemId, $depositOverrideByServiceItemId, $serviceClaimStatuses) {
            $lineTotal = ((float) $item->price_snapshot) * (int) $item->qty;
            $serviceType = strtoupper((string) ($item->bookingService?->service_type ?? 'STANDARD'));
            $claimInfo = $serviceClaimStatuses[(int) $item->id] ?? null;
            $claimStatus = $claimInfo['status'] ?? null;
            $claimPackageName = $claimInfo['package_name'] ?? null;
            $claimUsageId = isset($claimInfo['usage_id']) ? (int) $claimInfo['usage_id'] : null;
            $claimPackageId = isset($claimInfo['customer_service_package_id']) ? (int) $claimInfo['customer_service_package_id'] : null;
            $claimedByPackage = in_array($claimStatus, ['reserved', 'consumed'], true);
            $serviceItemClaims = CustomerServicePackageUsage::query()
                ->with(['customerServicePackage.servicePackage'])
                ->where('used_from', 'POS')
                ->where('used_ref_id', (int) $item->id)
                ->whereIn('status', ['reserved', 'consumed'])
                ->get()
                ->map(fn (CustomerServicePackageUsage $usage) => $this->mapPackageUsageClaimRow($usage))
                ->values()
                ->all();
            $depositContribution = $claimedByPackage ? 0.0 : (float) ($depositByServiceItemId[(int) $item->id] ?? 0);

            $addonDepositLines = collect($depositAddonByServiceItemId[(int) $item->id] ?? [])
                ->filter(fn ($row) => strtolower((string) ($row['item_kind'] ?? '')) !== 'main_service')
                ->map(fn ($row) => [
                    'id' => isset($row['id']) ? (int) $row['id'] : null,
                    'name' => (string) ($row['name'] ?? 'Add-on'),
                    'cn_name' => $row['cn_name'] ?? $row['cn_label'] ?? $row['linked_cn_name'] ?? null,
                    'deposit' => round((float) ($row['deposit_contribution'] ?? 0), 2),
                    'price_override' => $row['price_override'] ?? null,
                ])
                ->filter(fn (array $row) => (int) ($row['id'] ?? 0) > 0)
                ->values()
                ->all();
            $depositAddonTotal = round(collect($addonDepositLines)->sum(fn (array $r) => (float) ($r['deposit'] ?? 0)), 2);
            $depositPayableTotal = round($depositContribution + $depositAddonTotal, 2);
            $rawAddonItems = collect($item->addon_items_json ?? []);
            $originalAddonItems = $rawAddonItems
                ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? 'addon')) !== 'main_service')
                ->filter(fn ($addon) => (int) ($addon['id'] ?? 0) > 0)
                ->map(fn ($addon) => $this->mapPosCartAddonSnapshotRow((array) $addon))
                ->values();
            $mainServices = $rawAddonItems
                ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? '')) === 'main_service')
                ->map(function ($service) use ($item) {
                    $isOriginal = (bool) ($service['is_original'] ?? false);
                    $serviceAddons = collect((array) ($service['addon_items'] ?? []))
                        ->filter(fn ($addon) => (int) ($addon['id'] ?? 0) > 0)
                        ->map(fn ($addon) => $this->mapPosCartAddonSnapshotRow((array) $addon))
                        ->values();

                    return [
                        'id' => $service['id'] ?? null,
                        'name' => (string) ($service['name'] ?? $service['label'] ?? $item->service_name_snapshot ?? 'Service'),
                        'cn_name' => $service['cn_name'] ?? $service['cn_label'] ?? $service['linked_cn_name'] ?? null,
                        'extra_duration_min' => (int) ($service['extra_duration_min'] ?? 0),
                        'extra_price' => (float) ($service['extra_price'] ?? 0),
                        'linked_booking_service_id' => isset($service['linked_booking_service_id']) ? (int) $service['linked_booking_service_id'] : null,
                        'is_original' => $isOriginal,
                        'add_ons' => $serviceAddons->all(),
                        'staff_splits' => collect($service['staff_splits'] ?? [])->map(fn ($split) => [
                            'staff_id' => (int) ($split['staff_id'] ?? 0),
                            'share_percent' => (int) ($split['share_percent'] ?? 0),
                        ])->filter(fn ($split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)->values()->all(),
                    ];
                })
                ->values();
            if ($mainServices->isEmpty()) {
                $mainServices = collect([[
                    'id' => (int) $item->booking_service_id,
                    'name' => (string) ($item->service_name_snapshot ?? 'Service'),
                    'cn_name' => $item->bookingService?->cn_name,
                    'extra_duration_min' => (int) ($item->bookingService?->duration_min ?? 0),
                    'extra_price' => (float) ($item->price_snapshot ?? 0),
                    'linked_booking_service_id' => (int) $item->booking_service_id,
                    'is_original' => true,
                    'add_ons' => $originalAddonItems->all(),
                    'staff_splits' => $item->staff_splits ?? [],
                ]]);
            }

            return [
                'id' => $item->id,
                'type' => 'service',
                'booking_service_id' => (int) $item->booking_service_id,
                'service_name' => $item->service_name_snapshot,
                'service_cn_name' => $item->bookingService?->cn_name,
                'service_type' => $serviceType,
                'qty' => (int) $item->qty,
                'unit_price' => (float) $item->price_snapshot,
                'line_total' => (float) $lineTotal,
                'addon_duration_min' => (int) ($item->addon_duration_min ?? 0),
                'addon_price' => (float) ($item->addon_price ?? 0),
                'addon_items' => $rawAddonItems
                    ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? '')) !== 'main_service')
                    ->filter(fn ($addon) => (int) ($addon['id'] ?? 0) > 0)
                    ->map(fn ($addon) => $this->mapPosCartAddonSnapshotRow((array) $addon))
                    ->values()->all(),
                'main_services' => $mainServices->all(),
                'deposit_contribution' => (float) $depositContribution,
                'deposit_price_override' => $depositOverrideByServiceItemId[(int) $item->id] ?? null,
                'deposit_main_reference' => $claimedByPackage
                    ? max(0.0, (float) ($item->bookingService?->deposit_amount ?? 0))
                    : null,
                'deposit_addon_lines' => $addonDepositLines,
                'deposit_addon_total' => (float) $depositAddonTotal,
                'deposit_payable_total' => (float) $depositPayableTotal,
                'package_claim_status' => $claimStatus,
                'package_claim_name' => $claimPackageName,
                'package_claim_names' => array_values(array_filter((array) ($claimInfo['package_names'] ?? []))),
                'package_claim_count' => (int) ($claimInfo['claim_count'] ?? 0),
                'package_claims' => $serviceItemClaims,
                'package_claim_usage_id' => $claimUsageId,
                'package_claim_package_id' => $claimPackageId,
                'claimed_by_package' => $claimedByPackage,
                'customer_id' => $item->customer_id ? (int) $item->customer_id : null,
                'customer_name' => $item->customer_id ? (string) ($item->customer?->name ?? '') : null,
                'guest_name' => $item->guest_name ? (string) $item->guest_name : null,
                'guest_phone' => $item->guest_phone ? (string) $item->guest_phone : null,
                'guest_email' => $item->guest_email ? (string) $item->guest_email : null,
                'assigned_staff_id' => $item->assigned_staff_id ? (int) $item->assigned_staff_id : null,
                'assigned_staff_name' => $item->assignedStaff?->name,
                'start_at' => $item->start_at?->toIso8601String(),
                'end_at' => $item->end_at?->toIso8601String(),
                'notes' => $item->notes,
                'staff_splits' => $item->staff_splits ?? [],
                'commission_rate_used' => (float) ($item->commission_rate_used ?? 0),
            ];
        })->values();

        $packageItems = $cart->packageItems->map(function (PosCartPackageItem $item) {
            $lineTotal = $this->resolvePackageCartItemGross($item);
            $discountAmount = $this->resolveManualDiscountAmount((string) ($item->discount_type ?? ''), (float) ($item->discount_value ?? 0), $lineTotal);
            $netLineTotal = max(0.0, $lineTotal - $discountAmount);

            return [
                'id' => $item->id,
                'type' => 'service_package',
                'service_package_id' => (int) $item->service_package_id,
                'package_name' => $item->package_name_snapshot,
                'qty' => (int) $item->qty,
                'unit_price' => (float) $item->price_snapshot,
                'line_total' => (float) $netLineTotal,
                'line_total_snapshot' => (float) $lineTotal,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) ($item->discount_value ?? 0),
                'discount_amount' => (float) $discountAmount,
                'line_total_after_discount' => (float) $netLineTotal,
                'discount_remark' => $item->discount_remark,
                'customer_id' => $item->customer_id ? (int) $item->customer_id : null,
                'customer_name' => $item->customer_id ? (string) ($item->customer?->name ?? '') : null,
            ];
        })->values();

        $settlementItems = $cart->appointmentSettlementItems->map(function (PosCartAppointmentSettlementItem $item) {
            $booking = $item->booking;
            if (! $booking) {
                return null;
            }
            $summary = $this->resolveAppointmentFinancialSummary($booking);
            $balanceDue = (float) ($summary['balance_due'] ?? 0);
            $guestName = trim((string) ($booking->guest_name ?? ''));
            $guestPhone = trim((string) ($booking->guest_phone ?? ''));
            $guestEmail = trim((string) ($booking->guest_email ?? ''));
            $staffSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0));

            $lineTotal = round($balanceDue, 2);
            $packageClaims = $this->resolvePerLinePackageClaims($booking, $summary);
            $claimedServiceIds = collect($packageClaims)
                ->pluck('booking_service_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values();
            $depositContribution = max(0.0, (float) ($summary['deposit_contribution'] ?? 0));
            $legacyPackageOffset = max(0.0, (float) ($summary['package_offset'] ?? 0));
            $rawMainSettlementItems = collect((array) ($summary['main_service_settlement_items'] ?? []));
            $originalMainLine = $rawMainSettlementItems->first(
                fn (array $line, int $idx) => (bool) ($line['is_original'] ?? ($idx === 0))
            );
            $originalMainServiceId = (int) (
                (is_array($originalMainLine) ? ($originalMainLine['linked_booking_service_id'] ?? null) : null)
                ?: ($booking->service_id ?? 0)
            );
            $mainSettlementItems = $rawMainSettlementItems->map(function (array $line) use (
                $item,
                $claimedServiceIds,
                $legacyPackageOffset,
                $depositContribution,
            ) {
                $lineFullAmount = max(0.0, (float) ($line['extra_price'] ?? 0));
                $lineKey = (string) ($line['line_key'] ?? '');
                $priceOverride = $this->applyPriceOverrideToAmount($item, $lineKey, $lineFullAmount);
                $gross = (float) $priceOverride['amount'];
                $isOriginal = (bool) ($line['is_original'] ?? false);
                $paidAmount = max(0.0, (float) ($line['paid_amount'] ?? 0));
                $serviceId = (int) ($line['linked_booking_service_id'] ?? $line['id'] ?? 0);
                $linePackageOffset = 0.0;
                if ($claimedServiceIds->isNotEmpty()) {
                    $linePackageOffset = $claimedServiceIds->contains($serviceId) ? $gross : 0.0;
                } elseif ($isOriginal) {
                    $linePackageOffset = $legacyPackageOffset;
                }
                $mainLineCovered = $gross > 0.0001 && $linePackageOffset >= $gross - 0.0001;
                $depositCredit = ($isOriginal && ! $mainLineCovered) ? $depositContribution : 0.0;
                $balanceDue = max(0.0, $gross - $paidAmount - $depositCredit - $linePackageOffset);
                $discount = $this->resolveAppointmentSettlementLineDiscount($item, $lineKey, $balanceDue);

                return [
                    ...$line,
                    'gross_amount' => round($gross, 2),
                    'balance_due' => round($balanceDue, 2),
                    'price_override' => $priceOverride['override'],
                    'discount_type' => $discount['discount_type'],
                    'discount_value' => $discount['discount_value'],
                    'discount_amount' => $discount['discount_amount'],
                    'discount_remark' => $discount['discount_remark'],
                    'line_total_after_discount' => $discount['line_total_after_discount'],
                ];
            })->values();
            $originalMainCovered = $claimedServiceIds->contains($originalMainServiceId)
                || ($claimedServiceIds->isEmpty() && $legacyPackageOffset > 0.0001);
            $addonDepositCreditRemaining = $originalMainCovered ? $depositContribution : 0.0;
            $addonSettlementItems = collect((array) ($summary['addon_settlement_items'] ?? []))->map(function (array $line) use ($item, &$addonDepositCreditRemaining, $claimedServiceIds) {
                $lineGrossFromSnapshot = max(0.0, (float) ($line['line_gross_amount'] ?? 0));
                $lineFullAmount = $lineGrossFromSnapshot > 0.0001
                    ? $lineGrossFromSnapshot
                    : max(0.0, (float) ($line['gross_amount'] ?? 0));
                if ($lineFullAmount <= 0.0001) {
                    $addonQty = max(1, (int) ($line['quantity'] ?? 1));
                    $lineFullAmount = max(0.0, (float) ($line['extra_price'] ?? 0)) * $addonQty;
                }
                if ($lineFullAmount <= 0.0001) {
                    $lineFullAmount = max(0.0, (float) ($line['balance_due'] ?? 0));
                }
                $lineKey = (string) ($line['line_key'] ?? '');
                $addonQty = max(1, (int) ($line['quantity'] ?? 1));
                $priceOverride = $this->applyPriceOverrideToAmount($item, $lineKey, $lineFullAmount, $addonQty);
                $gross = $lineGrossFromSnapshot > 0.0001
                    ? $lineGrossFromSnapshot
                    : (float) $priceOverride['amount'];
                $summaryGross = max(0.0, (float) ($line['gross_amount'] ?? 0));
                $summaryBalanceDue = max(0.0, (float) ($line['balance_due'] ?? 0));
                $paidAmount = max(0.0, (float) ($line['paid_amount'] ?? 0));
                $addonServiceId = (int) ($line['linked_booking_service_id'] ?? 0);
                $linePackageOffset = 0.0;
                if ($claimedServiceIds->isNotEmpty() && $addonServiceId > 0 && $claimedServiceIds->contains($addonServiceId)) {
                    $linePackageOffset = $gross;
                }
                $lineCoveredByPackage = $gross > 0.0001 && $linePackageOffset >= $gross - 0.0001;
                $depositCredit = 0.0;
                if (! $lineCoveredByPackage && $addonDepositCreditRemaining > 0.0001 && $paidAmount <= 0.0001) {
                    $depositCredit = min($addonDepositCreditRemaining, $gross);
                    $addonDepositCreditRemaining = max(0.0, round($addonDepositCreditRemaining - $depositCredit, 2));
                }
                $balanceDue = max(0.0, $gross - $paidAmount - $depositCredit - $linePackageOffset);
                if ($linePackageOffset <= 0.0001 && $depositCredit <= 0.0001 && abs($gross - $summaryGross) < 0.01) {
                    $balanceDue = $summaryBalanceDue;
                }
                $discount = $this->resolveAppointmentSettlementLineDiscount($item, $lineKey, $balanceDue);

                return [
                    ...$line,
                    'gross_amount' => round($gross, 2),
                    'balance_due' => round($balanceDue, 2),
                    'price_override' => $priceOverride['override'],
                    'discount_type' => $discount['discount_type'],
                    'discount_value' => $discount['discount_value'],
                    'discount_amount' => $discount['discount_amount'],
                    'discount_remark' => $discount['discount_remark'],
                    'line_total_after_discount' => $discount['line_total_after_discount'],
                ];
            })->values();
            if ($originalMainCovered && $addonDepositCreditRemaining > 0.0001) {
                $mainSettlementItems = $mainSettlementItems->map(function (array $line) use (
                    $item,
                    &$addonDepositCreditRemaining,
                    $claimedServiceIds,
                ) {
                    if (($line['is_original'] ?? false) === true || $addonDepositCreditRemaining <= 0.0001) {
                        return $line;
                    }

                    $serviceId = (int) ($line['linked_booking_service_id'] ?? $line['id'] ?? 0);
                    $gross = max(0.0, (float) ($line['gross_amount'] ?? $line['extra_price'] ?? 0));
                    if ($serviceId > 0 && $claimedServiceIds->contains($serviceId) && $gross > 0.0001) {
                        return $line;
                    }

                    $currentDue = max(0.0, (float) ($line['balance_due'] ?? 0));
                    if ($currentDue <= 0.0001) {
                        return $line;
                    }

                    $depositCredit = min($addonDepositCreditRemaining, $currentDue);
                    $addonDepositCreditRemaining = max(0.0, round($addonDepositCreditRemaining - $depositCredit, 2));
                    $newDue = max(0.0, round($currentDue - $depositCredit, 2));
                    $lineKey = (string) ($line['line_key'] ?? '');
                    $discount = $this->resolveAppointmentSettlementLineDiscount($item, $lineKey, $newDue);

                    return [
                        ...$line,
                        'balance_due' => round($newDue, 2),
                        'discount_type' => $discount['discount_type'],
                        'discount_value' => $discount['discount_value'],
                        'discount_amount' => $discount['discount_amount'],
                        'discount_remark' => $discount['discount_remark'],
                        'line_total_after_discount' => $discount['line_total_after_discount'],
                    ];
                })->values();
            }
            // Per-line discounts are already in each row's line_total_after_discount — do not subtract again.
            $grossPayable = round(
                (float) $mainSettlementItems->sum(fn (array $row) => (float) ($row['balance_due'] ?? 0))
                + (float) $addonSettlementItems->sum(fn (array $row) => (float) ($row['balance_due'] ?? 0)),
                2,
            );
            $netFromLines = round(
                (float) $mainSettlementItems->sum(fn (array $row) => (float) ($row['line_total_after_discount'] ?? $row['balance_due'] ?? 0))
                + (float) $addonSettlementItems->sum(fn (array $row) => (float) ($row['line_total_after_discount'] ?? $row['balance_due'] ?? 0)),
                2,
            );
            $hasPerLineDiscounts = ! empty($this->normalizeAppointmentSettlementDiscountLines($item->discount_lines ?? []));
            $discountAmount = $hasPerLineDiscounts
                ? round((float) $mainSettlementItems->sum('discount_amount') + (float) $addonSettlementItems->sum('discount_amount'), 2)
                : $this->resolveManualDiscountAmount((string) ($item->discount_type ?? ''), (float) ($item->discount_value ?? 0), $grossPayable);
            $netLineTotal = $hasPerLineDiscounts
                ? max(0.0, $netFromLines)
                : max(0.0, $grossPayable - $discountAmount);
            $lineTotal = $grossPayable;

            return [
                'id' => (int) $item->id,
                'booking_id' => (int) $booking->id,
                'booking_service_id' => (int) ($booking->service_id ?? 0),
                'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
                'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
                'customer_name' => (string) (str_starts_with(strtoupper($guestName), 'UNKNOWN')
                ? 'Walk-in / Unknown'
                : (($booking->customer?->name ?? '') !== '' ? $booking->customer?->name : ($guestName !== '' ? $guestName . ' (GUEST)' : '-'))),
                'guest_name' => $guestName !== '' ? $guestName : null,
                'guest_phone' => $guestPhone !== '' ? $guestPhone : null,
                'guest_email' => $guestEmail !== '' ? $guestEmail : null,
                'notes' => ($bookingNotes = BookingNotes::customerRemarksForDisplay($booking->notes)) !== null && $bookingNotes !== '' ? $bookingNotes : null,
                'void_remarks' => ($voidRemarks = BookingNotes::voidRemarksForDisplay($booking->notes)) !== null && $voidRemarks !== '' ? $voidRemarks : null,
                'settlement_notes' => ($settlementNotes = trim((string) ($booking->settlement_notes ?? ''))) !== '' ? $settlementNotes : null,
                'reschedule_reason' => ($rescheduleReason = trim((string) ($booking->reschedule_reason ?? ''))) !== '' ? $rescheduleReason : null,
                'rescheduled_at' => optional($booking->rescheduled_at)?->toIso8601String(),
                'service_name' => (string) ($booking->service?->name ?? '-'),
                'service_cn_name' => $booking->service?->cn_name,
                'service_price_mode' => (string) ($booking->service?->price_mode ?? 'fixed'),
                'service_price_range_min' => $booking->service?->price_range_min !== null ? (float) $booking->service->price_range_min : null,
                'service_price_range_max' => $booking->service?->price_range_max !== null ? (float) $booking->service->price_range_max : null,
                'staff_name' => (string) ($booking->staff?->name ?? '-'),
                'staff_splits' => $staffSplits->values()->all(),
                'appointment_start_at' => optional($booking->start_at)?->toIso8601String(),
                'appointment_end_at' => optional($booking->end_at)?->toIso8601String(),
                'balance_due' => (float) $netLineTotal,
                'balance_due_snapshot' => (float) $lineTotal,
                'discount_type' => $item->discount_type,
                'discount_value' => (float) ($item->discount_value ?? 0),
                'discount_amount' => (float) $discountAmount,
                'line_total_after_discount' => (float) $netLineTotal,
                'discount_remark' => $item->discount_remark,
                'service_total' => (float) ($summary['service_total'] ?? 0),
                'main_services' => $summary['main_services'] ?? [],
                'main_service_settlement_items' => $mainSettlementItems->all(),
                'settled_service_amount' => $summary['settled_service_amount'] ?? null,
                'is_range_priced' => (bool) ($summary['is_range_priced'] ?? false),
                'requires_settled_amount' => (bool) ($summary['requires_settled_amount'] ?? false),
                'addon_total_price' => (float) ($summary['addon_total_price'] ?? 0),
                'deposit_contribution' => (float) ($summary['deposit_contribution'] ?? 0),
                'deposit_previously_collected' => (bool) ($summary['deposit_previously_collected'] ?? false),
                'deposit_previously_collected_amount' => (float) ($summary['deposit_previously_collected_amount'] ?? 0),
                'deposit_transactions' => $this->resolveAppointmentDepositTransactions($booking),
                'refund_transactions' => $this->resolveAppointmentRefundTransactions($booking),
                'package_offset' => (float) ($summary['package_offset'] ?? 0),
                'total_covered' => (float) ($summary['total_covered'] ?? 0),
                'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
                'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
                'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
                'refund_pending_amount' => (float) ($summary['refund_pending_amount'] ?? 0),
                'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
                'refund_pending' => (bool) ($summary['refund_pending'] ?? false),
                'amount_due_now' => (float) $netLineTotal,
                'service_balance_due' => (float) ($hasPerLineDiscounts ? $mainSettlementItems->sum('line_total_after_discount') : ($summary['service_balance_due'] ?? 0)),
                'addon_settlement_items' => $addonSettlementItems->all(),
                'package_status' => $summary['package_status'] ?? null,
                'can_apply_package' => (bool) ($summary['can_apply_package'] ?? false),
                'package_disabled_reason' => $summary['package_disabled_reason'] ?? null,
                'eligible_package_count' => (int) ($summary['eligible_package_count'] ?? 0),
                'package_claims' => $packageClaims,
            ];
        })->filter()->values();

        $voucherDiscount = (float) ($cart->voucher_discount_amount ?? 0);
        $bookingDepositTotal = (float) ($depositBreakdown['deposit_total'] ?? 0);
        $serviceAddonTotal = 0.0;
        $settlementTotal = (float) $settlementItems->sum(fn (array $row) => (float) ($row['balance_due'] ?? 0));
        $subtotal = (float) (($cartPricing['subtotal'] ?? $items->sum('line_total')) + $packageItems->sum('line_total') + $bookingDepositTotal + $settlementTotal);
        $grandTotal = max(0, $subtotal - $voucherDiscount);

        return [
            'id' => $cart->id,
            'store_location_id' => (int) $cart->store_location_id,
            'items' => $items,
            'service_items' => $serviceItems,
            'package_items' => $packageItems,
            'appointment_settlement_items' => $settlementItems,
            'booking_deposit_total' => $bookingDepositTotal,
            'booking_addon_total' => $serviceAddonTotal,
            'booking_deposit_breakdown' => $depositBreakdown,
            'subtotal' => $subtotal,
            'grand_total' => $grandTotal,
            'voucher' => !empty($cart->voucher_code) ? [
                'id' => $cart->voucher_id,
                'customer_voucher_id' => $cart->customer_voucher_id,
                'code' => $cart->voucher_code,
                'discount_amount' => $voucherDiscount,
                'scope_snapshot' => $cart->voucher_snapshot,
            ] : null,
            'promotions' => $cartPricing['promotions'] ?? [],
        ];
    }


    protected function resolvePosBookingDepositForCart(PosCart $cart): float
    {
        return (float) ($this->resolvePosBookingDepositBreakdown($cart, $this->resolveServiceItemClaimStatuses($cart))['deposit_total'] ?? 0);
    }

    /**
     * Deposit tier rules aligned with Booking CartController + shop deposit preview.
     *
     * @param  array<int, array{type: string, deposit_amount: float, scope: string, addon_id?: int|null, label?: string|null}>  $candidates
     * @param  array<int, array{id?: int|null, label?: string, deposit_contribution: float}>  $addonDepositItems
     * @return array{main_deposit_applied: float, addon_deposit_applied: float, deposit_total: float, addon_deposit_items: array<int, array{id?: int|null, label?: string, deposit_contribution: float}>}
     */
    protected function applyBookingDepositTierRules(array $candidates, array $addonDepositItems = []): array
    {
        $candidates = array_values(array_filter($candidates, fn ($row) => is_array($row)));
        $mainDepositApplied = 0.0;
        $addonDepositApplied = 0.0;

        if (empty($candidates)) {
            return [
                'main_deposit_applied' => 0.0,
                'addon_deposit_applied' => 0.0,
                'deposit_total' => 0.0,
                'addon_deposit_items' => $addonDepositItems,
            ];
        }

        $premiumCandidates = array_values(array_filter(
            $candidates,
            fn (array $row) => strtoupper((string) ($row['type'] ?? '')) === 'PREMIUM',
        ));

        if (! empty($premiumCandidates)) {
            foreach ($premiumCandidates as $row) {
                $deposit = max(0, (float) ($row['deposit_amount'] ?? 0));
                if (($row['scope'] ?? 'main') === 'addon') {
                    $addonDepositApplied += $deposit;
                    foreach ($addonDepositItems as &$addonRow) {
                        if ((int) ($addonRow['id'] ?? 0) === (int) ($row['addon_id'] ?? 0)) {
                            $addonRow['deposit_contribution'] = round((float) ($addonRow['deposit_contribution'] ?? 0) + $deposit, 2);
                            break;
                        }
                    }
                    unset($addonRow);
                } else {
                    $mainDepositApplied += $deposit;
                }
            }
        } else {
            $applied = $candidates[0];
            $appliedAmount = max(0, (float) ($applied['deposit_amount'] ?? 0));
            if (($applied['scope'] ?? 'main') === 'addon') {
                $addonDepositApplied = $appliedAmount;
                foreach ($addonDepositItems as &$addonRow) {
                    if ((int) ($addonRow['id'] ?? 0) === (int) ($applied['addon_id'] ?? 0)) {
                        $addonRow['deposit_contribution'] = round($appliedAmount, 2);
                        break;
                    }
                }
                unset($addonRow);
            } else {
                $mainDepositApplied = $appliedAmount;
            }
        }

        return [
            'main_deposit_applied' => round($mainDepositApplied, 2),
            'addon_deposit_applied' => round($addonDepositApplied, 2),
            'deposit_total' => round($mainDepositApplied + $addonDepositApplied, 2),
            'addon_deposit_items' => $addonDepositItems,
        ];
    }

    protected function resolveLinkedBookingServicesForAddonRows(array $addonRows): \Illuminate\Support\Collection
    {
        $linkedIds = collect($addonRows)
            ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? '')) !== 'main_service')
            ->pluck('linked_booking_service_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($linkedIds->isEmpty()) {
            return collect();
        }

        if ($this->appointmentSearchBookingServicesById !== null) {
            $result = collect();
            $missing = [];
            foreach ($linkedIds as $id) {
                $id = (int) $id;
                $service = $this->appointmentSearchBookingServicesById->get($id)
                    ?? $this->appointmentSearchBookingServicesById->get((string) $id)
                    ?? $this->appointmentSearchBookingServicesById->firstWhere('id', $id);
                if ($service) {
                    $result->put($id, $service);
                } else {
                    $missing[] = $id;
                }
            }

            if ($missing !== []) {
                $fetched = BookingService::query()
                    ->whereIn('id', array_values(array_unique($missing)))
                    ->get(['id', 'service_type', 'deposit_amount', 'price_mode', 'price_range_min', 'price_range_max']);
                foreach ($fetched as $service) {
                    $serviceId = (int) $service->id;
                    $this->appointmentSearchBookingServicesById->put($serviceId, $service);
                    $result->put($serviceId, $service);
                }
            }

            return $result;
        }

        return BookingService::query()
            ->whereIn('id', $linkedIds->all())
            ->get(['id', 'service_type', 'deposit_amount'])
            ->keyBy('id');
    }

    protected function normalizeAddonDepositMeta(array $addon, \Illuminate\Support\Collection $linkedServicesById): array
    {
        if (strtolower((string) ($addon['item_kind'] ?? '')) === 'main_service') {
            return $addon;
        }

        $linkedId = (int) ($addon['linked_booking_service_id'] ?? 0);
        if ($linkedId > 0 && $linkedServicesById->has($linkedId)) {
            $linked = $linkedServicesById->get($linkedId);
            if (trim((string) ($addon['linked_service_type'] ?? '')) === '') {
                $addon['linked_service_type'] = (string) ($linked->service_type ?? '');
            }
            if (! array_key_exists('linked_deposit_amount', $addon) || $addon['linked_deposit_amount'] === null) {
                $addon['linked_deposit_amount'] = round(max(0, (float) ($linked->deposit_amount ?? 0)), 2);
            }
        }

        return $addon;
    }

    /**
     * Build a FIFO queue of per-claimed-unit redemption values keyed by booking service.
     * This keeps package redemption line-based: each covered settlement line consumes as
     * many redemption units as its quantity, so multiple claimed add-ons in one booking
     * are attributed separately to that line's staff split.
     *
     * @return array<int, list<float>>
     */
    protected function resolvePackageRedemptionUnitsForBooking(int $bookingId): array
    {
        if ($bookingId <= 0) {
            return [];
        }

        $posCartItemIds = $this->resolvePosCartServiceItemIdsForBookingCached($bookingId);

        $rows = DB::table('customer_service_package_usages as u')
            ->join('customer_service_packages as csp', 'csp.id', '=', 'u.customer_service_package_id')
            ->join('service_package_items as spi', function ($join) {
                $join->on('spi.service_package_id', '=', 'csp.service_package_id')
                    ->on('spi.booking_service_id', '=', 'u.booking_service_id');
            })
            ->where(function ($q) use ($bookingId, $posCartItemIds) {
                $q->where('u.booking_id', $bookingId)
                    ->orWhere(function ($q2) use ($bookingId) {
                        $q2->where('u.used_from', 'POS')
                            ->where('u.used_ref_id', $bookingId);
                    });

                if ($posCartItemIds !== []) {
                    $q->orWhere(function ($q3) use ($posCartItemIds) {
                        $q3->where('u.used_from', 'POS')
                            ->whereIn('u.used_ref_id', $posCartItemIds);
                    })->orWhereIn('u.booking_id', $posCartItemIds);
                }
            })
            ->whereIn('u.status', ['reserved', 'consumed'])
            ->orderBy('u.id')
            ->get([
                'u.booking_service_id',
                'u.used_qty',
                DB::raw('COALESCE(spi.redemption_value, 0) as redemption_value'),
            ]);

        $units = [];
        foreach ($rows as $row) {
            $serviceId = (int) $row->booking_service_id;
            $qty = max(1, (int) ($row->used_qty ?? 1));
            $unitValue = round((float) ($row->redemption_value ?? 0), 2);
            if ($serviceId <= 0 || $unitValue <= 0) {
                continue;
            }
            $units[$serviceId] ??= [];
            for ($i = 0; $i < $qty; $i++) {
                $units[$serviceId][] = $unitValue;
            }
        }

        return $units;
    }

    protected function resolveBookingDepositBreakdown(Booking $booking, bool $packageCoversMain = false): array
    {
        $rawAddonRows = collect($booking->addon_items_json ?? [])
            ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? 'addon')) !== 'main_service')
            ->values()
            ->all();
        $linkedServicesById = $this->resolveLinkedBookingServicesForAddonRows($rawAddonRows);
        $addonDepositItems = [];
        $candidates = [];

        if (! $packageCoversMain) {
            $mainType = strtoupper((string) ($booking->service?->service_type ?? 'STANDARD'));
            $mainDeposit = max(0, (float) ($booking->service?->deposit_amount ?? 0));
            $candidates[] = [
                'type' => $mainType,
                'deposit_amount' => $mainDeposit,
                'scope' => 'main',
            ];
        }

        foreach ($rawAddonRows as $rawAddon) {
            $addon = $this->normalizeAddonDepositMeta((array) $rawAddon, $linkedServicesById);
            $linkedType = strtoupper((string) ($addon['linked_service_type'] ?? ''));
            if ($linkedType === '') {
                continue;
            }

            $addonId = isset($addon['id']) ? (int) $addon['id'] : null;
            $addonQty = $this->addonQuantityService->resolveStoredQuantity($addon);
            $addonDepositItems[] = [
                'id' => $addonId,
                'label' => (string) ($addon['label'] ?? $addon['name'] ?? 'Add-on'),
                'deposit_contribution' => 0.0,
            ];
            $candidates[] = [
                'type' => $linkedType,
                'deposit_amount' => max(0, (float) ($addon['linked_deposit_amount'] ?? 0)) * $addonQty,
                'scope' => 'addon',
                'addon_id' => $addonId,
            ];
        }

        $applied = $this->applyBookingDepositTierRules($candidates, $addonDepositItems);

        return [
            'deposit_total' => (float) $applied['deposit_total'],
            'main_deposit_applied' => (float) $applied['main_deposit_applied'],
            'addon_deposit_applied' => (float) $applied['addon_deposit_applied'],
            'addon_deposit_items' => $applied['addon_deposit_items'],
        ];
    }

    protected function resolvePosBookingDepositBreakdown(PosCart $cart, array $serviceClaimStatuses = []): array
    {
        if ($cart->serviceItems->isEmpty()) {
            return [
                'premium_count' => 0,
                'standard_count' => 0,
                'per_premium_amount' => 0,
                'standard_base_amount' => 0,
                'standard_base_applied_item_id' => null,
                'deposit_total' => 0,
            ];
        }

        $premiumCount = 0;
        $standardCount = 0;
        $premiumDepositTotal = 0.0;
        $standardBaseAmount = 0.0;
        $standardBaseAppliedItemId = null;
        $depositByServiceItem = [];
        $depositByServiceItemAddons = [];
        $depositByServiceItemOverrides = [];

        foreach ($cart->serviceItems as $item) {
            $itemId = (int) $item->id;
            $depositByServiceItem[$itemId] = 0.0;
            $serviceItemClaimedServiceIds = CustomerServicePackageUsage::query()
                ->where('used_from', 'POS')
                ->where('used_ref_id', $itemId)
                ->whereIn('status', ['reserved', 'consumed'])
                ->pluck('booking_service_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values();
            $linkedServicesById = $this->resolveLinkedBookingServicesForAddonRows((array) ($item->addon_items_json ?? []));
            $depositByServiceItemAddons[$itemId] = collect((array) ($item->addon_items_json ?? []))
                ->filter(fn ($addon) => strtolower((string) ($addon['item_kind'] ?? '')) !== 'main_service')
                ->filter(fn ($addon) => (int) ($addon['id'] ?? 0) > 0)
                ->map(fn ($addon) => [
                    'item_kind' => $addon['item_kind'] ?? null,
                    'id' => isset($addon['id']) ? (int) $addon['id'] : null,
                    'name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
                    'cn_name' => $addon['cn_label'] ?? $addon['cn_name'] ?? $addon['linked_cn_name'] ?? null,
                    'deposit_contribution' => 0.0,
                ])
                ->values()
                ->all();
            $claimStatus = ($serviceClaimStatuses[(int) $item->id] ?? [])['status'] ?? null;
            $claimedByPackage = in_array($claimStatus, ['reserved', 'consumed'], true);
            $itemCandidates = [];

            if (! $serviceItemClaimedServiceIds->contains((int) $item->booking_service_id) && ! $claimedByPackage) {
                $type = strtoupper((string) ($item->bookingService?->service_type ?? 'STANDARD'));
                $mainDeposit = max(0, (float) ($item->bookingService?->deposit_amount ?? 0));
                $mainOverride = $this->applyPriceOverrideToAmount($item, 'main', $mainDeposit);
                $itemCandidates[] = [
                    'type' => $type,
                    'deposit_amount' => (float) $mainOverride['amount'],
                    'scope' => 'main',
                    'price_override' => $mainOverride['override'],
                ];
            }

            foreach ((array) ($item->addon_items_json ?? []) as $rawAddon) {
                $addon = $this->normalizeAddonDepositMeta((array) $rawAddon, $linkedServicesById);
                if (strtolower((string) ($addon['item_kind'] ?? '')) === 'main_service' || (int) ($addon['id'] ?? 0) <= 0) {
                    continue;
                }
                $addonType = strtoupper((string) ($addon['linked_service_type'] ?? ''));
                if ($addonType === '') {
                    continue;
                }
                $addonLinkedServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
                if ($addonLinkedServiceId > 0 && $serviceItemClaimedServiceIds->contains($addonLinkedServiceId)) {
                    continue;
                }
                $addonDeposit = max(0, (float) ($addon['linked_deposit_amount'] ?? 0));
                $addonQty = $this->addonQuantityService->resolveStoredQuantity($addon);
                $addonLineKey = 'addon:' . (int) ($addon['id'] ?? 0);
                $addonOverride = $this->applyPriceOverrideToAmount($item, $addonLineKey, $addonDeposit * $addonQty);
                $itemCandidates[] = [
                    'type' => $addonType,
                    'deposit_amount' => (float) $addonOverride['amount'],
                    'scope' => 'addon',
                    'addon_id' => isset($addon['id']) ? (int) $addon['id'] : null,
                    'price_override' => $addonOverride['override'],
                ];
            }

            $addonRowsForApply = collect($depositByServiceItemAddons[$itemId] ?? [])
                ->map(fn (array $row) => [
                    'id' => $row['id'] ?? null,
                    'label' => (string) ($row['name'] ?? 'Add-on'),
                    'deposit_contribution' => 0.0,
                ])
                ->values()
                ->all();
            $applied = $this->applyBookingDepositTierRules($itemCandidates, $addonRowsForApply);

            $depositByServiceItem[$itemId] = (float) $applied['main_deposit_applied'];
            foreach ($itemCandidates as $candidate) {
                if (($candidate['scope'] ?? 'main') !== 'main' || empty($candidate['price_override'])) {
                    continue;
                }
                $depositByServiceItemOverrides[$itemId] = $candidate['price_override'];
            }

            foreach ($applied['addon_deposit_items'] as $appliedAddonRow) {
                foreach ($depositByServiceItemAddons[$itemId] as &$addonRow) {
                    if ((int) ($addonRow['id'] ?? 0) !== (int) ($appliedAddonRow['id'] ?? 0)) {
                        continue;
                    }
                    $addonRow['deposit_contribution'] = (float) ($appliedAddonRow['deposit_contribution'] ?? 0);
                    foreach ($itemCandidates as $candidate) {
                        if (($candidate['scope'] ?? '') === 'addon'
                            && (int) ($candidate['addon_id'] ?? 0) === (int) ($addonRow['id'] ?? 0)
                            && ! empty($candidate['price_override'])) {
                            $addonRow['price_override'] = $candidate['price_override'];
                            break;
                        }
                    }
                    break;
                }
                unset($addonRow);
            }

            $itemPremiumCount = collect($itemCandidates)->where('type', 'PREMIUM')->count();
            if ($itemPremiumCount > 0) {
                $premiumCount += $itemPremiumCount;
                $premiumDepositTotal += (float) $applied['deposit_total'];
            } else {
                $standardCount += count($itemCandidates) > 0 ? 1 : 0;
                if ($standardBaseAppliedItemId === null && (float) $applied['deposit_total'] > 0) {
                    $standardBaseAmount = (float) $applied['deposit_total'];
                    $standardBaseAppliedItemId = $itemId;
                }
            }
        }

        $addonDepositSum = 0.0;
        foreach ($depositByServiceItemAddons as $rows) {
            foreach ((array) $rows as $ar) {
                $addonDepositSum += (float) ($ar['deposit_contribution'] ?? 0);
            }
        }
        $addonDepositSum = round($addonDepositSum, 2);

        $depositTotal = round((float) collect($depositByServiceItem)->sum() + $addonDepositSum, 2);

        return [
            'premium_count' => $premiumCount,
            'standard_count' => $standardCount,
            'per_premium_amount' => 0,
            'premium_deposit_total' => round($premiumDepositTotal, 2),
            'standard_base_amount' => round($standardBaseAmount, 2),
            'standard_base_applied_item_id' => $standardBaseAppliedItemId,
            'deposit_total' => (float) $depositTotal,
            'deposit_by_service_item' => $depositByServiceItem,
            'deposit_by_service_item_overrides' => $depositByServiceItemOverrides,
            'deposit_by_service_item_addons' => $depositByServiceItemAddons,
        ];
    }

    protected function resolveServiceItemClaimStatuses(PosCart $cart): array
    {
        if ($cart->serviceItems->isEmpty()) {
            return [];
        }

        $serviceItemIds = $cart->serviceItems->pluck('id')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->values();
        if ($serviceItemIds->isEmpty()) {
            return [];
        }

        // Settlement package claims use used_ref_id = booking_id. Those IDs can collide with
        // pos_cart_service_items.id, which would incorrectly attach a settlement claim to a deposit line.
        $settlementBookingIds = $cart->appointmentSettlementItems
            ?->pluck('booking_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all() ?? [];

        $claims = CustomerServicePackageUsage::query()
            ->with(['customerServicePackage.servicePackage'])
            ->where('used_from', 'POS')
            ->whereIn('used_ref_id', $serviceItemIds->all())
            ->whereIn('status', ['reserved', 'consumed', 'released'])
            ->get(['id', 'customer_service_package_id', 'used_ref_id', 'booking_service_id', 'status']);

        $priority = ['released' => 1, 'reserved' => 2, 'consumed' => 3];
        $map = [];

        foreach ($claims as $claim) {
            $itemId = (int) ($claim->used_ref_id ?? 0);
            if ($itemId <= 0) {
                continue;
            }

            if (in_array($itemId, $settlementBookingIds, true)) {
                continue;
            }

            $serviceItem = $cart->serviceItems->firstWhere('id', $itemId);
            if ($serviceItem && (int) ($claim->booking_service_id ?? 0) !== (int) $serviceItem->booking_service_id) {
                continue;
            }

            $packageName = (string) ($claim->customerServicePackage?->servicePackage?->name ?? 'Package');
            $existingRow = $map[$itemId] ?? [
                'usage_id' => null,
                'customer_service_package_id' => null,
                'booking_service_id' => (int) $claim->booking_service_id,
                'status' => null,
                'package_name' => null,
                'package_names' => [],
                'claim_count' => 0,
            ];

            $incoming = $priority[$claim->status] ?? 0;
            $existing = $priority[$existingRow['status'] ?? ''] ?? 0;
            if ($incoming >= $existing) {
                $existingRow['usage_id'] = (int) $claim->id;
                $existingRow['customer_service_package_id'] = (int) $claim->customer_service_package_id;
                $existingRow['booking_service_id'] = (int) $claim->booking_service_id;
                $existingRow['status'] = $claim->status;
                $existingRow['package_name'] = $packageName;
            }

            $existingRow['package_names'][] = $packageName;
            $existingRow['package_names'] = array_values(array_unique(array_filter($existingRow['package_names'])));
            $existingRow['claim_count'] = count($existingRow['package_names']);
            $map[$itemId] = $existingRow;
        }

        return $map;
    }

    protected function serializeCartItemsForVoucher(PosCart $cart): array
    {
        $isStaffUser = !empty($cart->staffUser?->staff_id);
        $cartPricing = $this->buildCartPricing($cart, $isStaffUser);

        return $cart->items->map(function (PosCartItem $item) use ($isStaffUser, $cartPricing) {
            $variant = $item->variant;
            $product = $variant?->product ?? $item->product;
            $pricing = $cartPricing['items'][(int) $item->id] ?? $this->resolvePosCartItemPricing($item, $isStaffUser);

            return [
                'product_id' => $product?->id,
                'line_total' => (float) $pricing['effective_line_total'],
            ];
        })->values()->all();
    }

    protected function resolvePosCartItemPricing(PosCartItem $item, bool $isStaffUser): array
    {
        $variant = $item->variant;
        $product = $variant?->product ?? $item->product;

        $unitPriceSnapshot = (float) $item->price_snapshot;
        $qty = max(1, (int) $item->qty);
        $lineTotalSnapshot = $item->price_override_line_total !== null ? round((float) $item->price_override_line_total, 2) : round($unitPriceSnapshot * $qty, 2);

        $isStaffFreeApplied = $isStaffUser && (bool) ($product?->is_staff_free ?? false);

        if (strtolower((string) ($item->item_type ?? 'product')) === 'booking_product') {
            $optionUnitTotal = (float) collect($item->selected_booking_product_options ?? [])
                ->flatMap(fn ($question) => is_array($question['options'] ?? null) ? $question['options'] : [])
                ->sum(fn ($option) => max(0.0, (float) ($option['extra_price'] ?? 0)));
            $baseUnitPrice = max(0.0, $unitPriceSnapshot - $optionUnitTotal);
            $baseLineTotal = $item->price_override_line_total !== null ? round((float) $item->price_override_line_total, 2) : round($baseUnitPrice * $qty, 2);
            $baseDiscountAmount = $this->resolveManualDiscountAmount((string) ($item->discount_type ?? ''), (float) ($item->discount_value ?? 0), $baseLineTotal);
            $optionDiscountAmount = 0.0;
            $optionNetTotal = 0.0;

            foreach (($item->selected_booking_product_options ?? []) as $question) {
                foreach ((array) ($question['options'] ?? []) as $option) {
                    $optionGross = isset($option['line_total_override']) ? round(max(0.0, (float) $option['line_total_override']), 2) : round(max(0.0, (float) ($option['extra_price'] ?? 0)) * $qty, 2);
                    $optionDiscount = $this->resolveManualDiscountAmount((string) ($option['discount_type'] ?? ''), (float) ($option['discount_value'] ?? 0), $optionGross);
                    $optionDiscountAmount += $optionDiscount;
                    $optionNetTotal += max(0.0, $optionGross - $optionDiscount);
                }
            }

            $effectiveLineTotal = max(0.0, $baseLineTotal - $baseDiscountAmount) + $optionNetTotal;

            return [
                'unit_price_snapshot' => $unitPriceSnapshot,
                'line_total_snapshot' => $lineTotalSnapshot,
                'booking_product_base_line_total' => $baseLineTotal,
                'booking_product_option_discount_amount' => round($optionDiscountAmount, 2),
                'manual_discount_amount' => round($baseDiscountAmount, 2),
                'total_manual_discount_amount' => round($baseDiscountAmount + $optionDiscountAmount, 2),
                'line_total_after_discount' => round($effectiveLineTotal, 2),
                'effective_unit_price' => $qty > 0 ? round($effectiveLineTotal / $qty, 2) : 0.0,
                'effective_line_total' => round($effectiveLineTotal, 2),
                'is_staff_free_applied' => false,
            ];
        }

        $effectiveUnitPrice = $isStaffFreeApplied ? 0.0 : ($qty > 0 ? round($lineTotalSnapshot / $qty, 6) : $unitPriceSnapshot);
        $effectiveLineTotal = $isStaffFreeApplied ? 0.0 : $lineTotalSnapshot;

        return [
            'unit_price_snapshot' => $unitPriceSnapshot,
            'line_total_snapshot' => $lineTotalSnapshot,
            'effective_unit_price' => $effectiveUnitPrice,
            'effective_line_total' => $effectiveLineTotal,
            'is_staff_free_applied' => $isStaffFreeApplied,
        ];
    }

    protected function resolveBookingProductCommissionLines(int $cartItemId, int $qty, float $lineNetTotal, $optionSnapshots, $parentSplits = [], $lineSplitPayloads = []): array
    {
        $qty = max(1, $qty);
        $normalizeSplits = fn ($splits) => collect($splits ?? [])
            ->map(fn ($split) => StaffSplitNormalizer::mapIncomingRow(is_array($split) ? $split : []))
            ->filter(fn (array $split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))
            ->values();
        $findLineSplitPayload = function (string $lineKey, string $fallbackKey = '') use ($lineSplitPayloads) {
            return StaffSplitNormalizer::findLineStaffSplitPayload($lineSplitPayloads ?? [], $lineKey)
                ?? ($fallbackKey !== '' ? StaffSplitNormalizer::findLineStaffSplitPayload($lineSplitPayloads ?? [], $fallbackKey) : null);
        };

        $parentSplitRows = $normalizeSplits($parentSplits);
        $options = collect($optionSnapshots ?? [])
            ->filter(fn ($option) => is_array($option))
            ->values();
        $optionLines = $options->map(function (array $option) use ($qty, $parentSplitRows, $findLineSplitPayload, $normalizeSplits) {
            $optionId = (string) ($option['id'] ?? '');
            $lineKey = sprintf('booking_product_option:%s', $optionId);
            $lineSplitPayload = $optionId !== ''
                ? ($findLineSplitPayload($lineKey, $optionId) ?: null)
                : null;
            $amountBasis = round(max(0, (float) ($option['line_total_after_discount'] ?? (((float) ($option['extra_price'] ?? 0)) * $qty))), 2);
            $splitRows = $lineSplitPayload
                ? $normalizeSplits($lineSplitPayload['staff_splits'] ?? [])
                : $parentSplitRows;

            return [
                'line_type' => 'booking_product_option',
                'line_ref_id' => $optionId,
                'line_key' => $lineKey,
                'amount_basis' => $amountBasis,
                'staff_splits' => $splitRows->values()->all(),
                'staff_split_source' => $lineSplitPayload ? 'explicit' : 'inherited',
                'option' => $option,
            ];
        })->values();

        $optionTotal = round((float) $optionLines->sum('amount_basis'), 2);
        $baseAmountBasis = round(max(0, $lineNetTotal - $optionTotal), 2);

        return collect([[
            'line_type' => 'booking_product_base',
            'line_ref_id' => (string) $cartItemId,
            'line_key' => sprintf('booking_product_base:%d', $cartItemId),
            'amount_basis' => $baseAmountBasis,
            'staff_splits' => $parentSplitRows->values()->all(),
            'staff_split_source' => 'parent',
        ]])->merge($optionLines)->values()->all();
    }


    protected function buildCartPricing(PosCart $cart, bool $isStaffUser): array
    {
        $base = [];
        foreach ($cart->items as $item) {
            $base[(int) $item->id] = $this->resolvePosCartItemPricing($item, $isStaffUser);
        }

        $appliedPromotions = [];

        $promotions = Promotion::query()
            ->where('is_active', true)
            ->offlineAt((int) $cart->store_location_id)
            ->where(function ($query) {
                $now = now();
                $query->where(fn ($dates) => $dates->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
                    ->where(fn ($dates) => $dates->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
            })
            ->whereIn('id', DB::table('promotion_products')->select('promotion_id')->distinct())
            ->with(['promotionProducts', 'promotionTiers'])
            ->get();

        foreach ($promotions as $promotion) {
            $productIds = $promotion->promotionProducts->pluck('product_id')->map(fn ($x) => (int) $x)->all();
            $eligible = [];
            foreach ($cart->items as $item) {
                $product = $item->variant?->product ?? $item->product;
                if (! $product || ! in_array((int) $product->id, $productIds, true)) {
                    continue;
                }
                // Staff checkout: consumable / staff-free lines are priced at RM 0 and must not count
                // toward bundle promos (e.g. "2 items => RM 23") or receive promo discount portions.
                if ($isStaffUser && ! empty($base[(int) $item->id]['is_staff_free_applied'])) {
                    continue;
                }
                $eligible[] = $item;
            }
            if (empty($eligible)) {
                continue;
            }

            $totalQty = array_sum(array_map(fn ($it) => (int) $it->qty, $eligible));
            $totalAmount = array_sum(array_map(fn ($it) => (float) $base[(int) $it->id]['effective_line_total'], $eligible));

            $applicable = null;
            foreach ($promotion->promotionTiers as $tier) {
                $ok = $promotion->trigger_type === 'amount'
                    ? $totalAmount >= (float) ($tier->min_amount ?? 0)
                    : $totalQty >= (int) ($tier->min_qty ?? 0);
                if (! $ok) {
                    continue;
                }

                $tierThreshold = $promotion->trigger_type === 'amount'
                    ? (float) ($tier->min_amount ?? 0)
                    : (int) ($tier->min_qty ?? 0);
                $currentThreshold = $applicable
                    ? ($promotion->trigger_type === 'amount'
                        ? (float) ($applicable->min_amount ?? 0)
                        : (int) ($applicable->min_qty ?? 0))
                    : null;

                if (! $applicable || $tierThreshold > $currentThreshold) {
                    $applicable = $tier;
                }
            }
            if (! $applicable) {
                continue;
            }

            $thresholdQty = max(1, (int) ($applicable->min_qty ?? 0));
            $remaining = $thresholdQty;
            usort($eligible, fn ($a, $b) => ((float) $base[(int) $b->id]['unit_price_snapshot'] <=> (float) $base[(int) $a->id]['unit_price_snapshot']));

            $selected = [];
            foreach ($eligible as $it) {
                if ($remaining <= 0) {
                    break;
                }
                $use = min($remaining, (int) $it->qty);
                $selected[] = ['item' => $it, 'qty' => $use];
                $remaining -= $use;
            }
            if ($remaining > 0 && $promotion->trigger_type === 'quantity') {
                continue;
            }

            $selectedSubtotal = array_sum(array_map(fn ($x) => (float) $base[(int) $x['item']->id]['unit_price_snapshot'] * $x['qty'], $selected));

            $discount = 0.0;
            if ($applicable->discount_type === 'bundle_fixed_price') {
                $discount = max(0, $selectedSubtotal - (float) $applicable->discount_value);
            } elseif ($applicable->discount_type === 'percentage_discount') {
                $discount = max(0, $selectedSubtotal * ((float) $applicable->discount_value / 100));
            } else {
                $discount = min($selectedSubtotal, (float) $applicable->discount_value);
            }
            if ($discount <= 0) {
                continue;
            }

            $promotionSnapshot = [
                'promotion_id' => (int) $promotion->id,
                'promotion_name' => $promotion->name ?: $promotion->title,
                'promotion_type' => $applicable->discount_type,
                'trigger_type' => $promotion->trigger_type,
                'selected_tier' => [
                    'tier_id' => (int) $applicable->id,
                    'min_qty' => (int) ($applicable->min_qty ?? 0),
                    'min_amount' => (float) ($applicable->min_amount ?? 0),
                    'discount_type' => $applicable->discount_type,
                    'discount_value' => (float) ($applicable->discount_value ?? 0),
                ],
                'selected_qty' => (int) array_sum(array_map(fn ($x) => (int) $x['qty'], $selected)),
                'selected_subtotal' => (float) $selectedSubtotal,
                'tier_total' => (float) max(0, $selectedSubtotal - $discount),
                'discount_amount' => (float) $discount,
                'remaining_qty_charged_normal' => max(0, $totalQty - (int) array_sum(array_map(fn ($x) => (int) $x['qty'], $selected))),
                'summary' => $this->formatPromotionSummary($promotion, $applicable),
            ];

            $appliedPromotions[] = $promotionSnapshot;

            foreach ($selected as $entry) {
                $id = (int) $entry['item']->id;
                $line = (float) $base[$id]['effective_line_total'];
                $portionBase = max(0.01, (float) $base[$id]['unit_price_snapshot'] * $entry['qty']);
                $portion = min($line, $discount * ($portionBase / max(0.01, $selectedSubtotal)));
                $base[$id]['promotion_applied'] = true;
                $base[$id]['promotion_id'] = $promotion->id;
                $base[$id]['promotion_name'] = $promotion->name ?: $promotion->title;
                $base[$id]['promotion_type'] = $applicable->discount_type;
                $base[$id]['promotion_summary'] = $promotionSnapshot['summary'];
                $base[$id]['promotion_snapshot'] = $promotionSnapshot;
                $base[$id]['promotion_discount_amount'] = ($base[$id]['promotion_discount_amount'] ?? 0) + $portion;
                $base[$id]['line_total_after_promotion'] = max(0, $line - ($base[$id]['promotion_discount_amount'] ?? 0));
            }
        }

        $subtotal = 0.0;
        foreach ($cart->items as $item) {
            $id = (int) $item->id;
            if (strtolower((string) ($item->item_type ?? 'product')) === 'booking_product') {
                $line = (float) ($base[$id]['effective_line_total'] ?? 0);
                $base[$id]['line_total_after_discount'] = $line;
                $base[$id]['effective_line_total'] = $line;
                $base[$id]['effective_unit_price'] = (int) $item->qty > 0 ? ($line / (int) $item->qty) : 0;
                $subtotal += $line;
                continue;
            }

            $line = (float) ($base[$id]['line_total_after_promotion'] ?? $base[$id]['effective_line_total']);
            $manual = 0.0;
            if (empty($base[$id]['promotion_applied']) && ! empty($item->discount_type) && (float) $item->discount_value > 0) {
                $manual = $this->resolveManualDiscountAmount((string) $item->discount_type, (float) $item->discount_value, $line);
            }
            $base[$id]['manual_discount_amount'] = $manual;
            $base[$id]['line_total_after_discount'] = max(0, $line - $manual);
            $base[$id]['effective_line_total'] = $base[$id]['line_total_after_discount'];
            $base[$id]['effective_unit_price'] = (int) $item->qty > 0 ? ($base[$id]['line_total_after_discount'] / (int) $item->qty) : 0;
            $subtotal += (float) $base[$id]['line_total_after_discount'];
        }

        return ['items' => $base, 'subtotal' => $subtotal, 'promotions' => $appliedPromotions];
    }

    protected function formatPromotionSummary($promotion, $tier): string
    {
        if ($promotion->trigger_type === 'quantity') {
            return (int) ($tier->min_qty ?? 0) . ' items => RM ' . number_format((float) ($tier->discount_value ?? 0), 2);
        }

        return 'Min spend RM ' . number_format((float) ($tier->min_amount ?? 0), 2)
            . ' => ' . $tier->discount_type
            . ' ' . number_format((float) ($tier->discount_value ?? 0), 2);
    }

    protected function resolveManualDiscountAmount(string $discountType, float $discountValue, float $lineTotal): float
    {
        if ($lineTotal <= 0 || $discountValue <= 0) {
            return 0.0;
        }

        if ($discountType === 'percentage') {
            $percent = min(100, max(0, $discountValue));
            return round($lineTotal * ($percent / 100), 2);
        }

        return round(min($lineTotal, max(0, $discountValue)), 2);
    }

    protected function clearVoucherFromCart(PosCart $cart): void
    {
        $cart->voucher_code = null;
        $cart->voucher_id = null;
        $cart->customer_voucher_id = null;
        $cart->voucher_discount_amount = 0;
        $cart->voucher_snapshot = null;
        $cart->save();
    }

    /**
     * Member-linked booking, walk-in (UNKNOWN) guest, or named guest; service required. Phone/email optional for guests.
     */
    protected function bookingEligibleForPosSettlement(Booking $booking): bool
    {
        if (! $booking->service_id) {
            return false;
        }
        if ((int) $booking->customer_id > 0) {
            return true;
        }

        $name = trim((string) ($booking->guest_name ?? ''));
        $isUnknownGuest = str_starts_with(strtoupper($name), 'UNKNOWN');

        return $isUnknownGuest || $name !== '';
    }



    protected function posScheduleSoftFailureReasons(): array
    {
        return ['outside_staff_schedule', 'hits_staff_break'];
    }

    protected function posAvailabilityVerifyHolidayOnly(): bool
    {
        $mode = strtolower(trim((string) SettingService::get('pos_availability_verify_mode', 'holiday_only', 'booking')));

        return $mode === 'holiday_only';
    }

    protected function posAvailabilityVerifyMode(): string
    {
        return $this->posAvailabilityVerifyHolidayOnly() ? 'holiday_only' : 'full';
    }

    protected function posLeaveHardReasonCodes(): array
    {
        return ['staff_off_day', 'staff_leave', 'staff_inactive'];
    }

    protected function isPosLeaveHardReason(?string $reasonCode): bool
    {
        return in_array((string) $reasonCode, $this->posLeaveHardReasonCodes(), true);
    }

    protected function posAvailabilityConflictIsLeaveOnly(array $conflictDiagnostics): bool
    {
        if (! (bool) ($conflictDiagnostics['has_conflict'] ?? false)) {
            return false;
        }

        return $this->isPosLeaveHardReason($this->posAvailabilityReasonCode($conflictDiagnostics));
    }

    protected function assertPosWriteLeaveOnlyAllowed(
        Staff $staff,
        Carbon $startAt,
        Carbon $endAt,
        int $bufferMin = 0,
        ?int $ignoreBookingId = null,
        ?Booking $ignoreBooking = null,
        ?int $storeLocationId = null,
    ) {
        if (! (bool) ($staff->is_active ?? true)) {
            return $this->respondError(__('Selected staff is inactive.'), 422, ['reason_code' => 'staff_inactive']);
        }

        if ($storeLocationId === null && $ignoreBooking?->store_location_id) {
            $storeLocationId = (int) $ignoreBooking->store_location_id;
        }

        $conflictDiagnostics = $this->availabilityService->getConflictDiagnostics(
            (int) $staff->id,
            $startAt,
            $endAt,
            $bufferMin,
            $ignoreBookingId,
            $ignoreBooking,
            BookingAvailabilityService::SCOPE_CRM,
            [],
            [],
            $storeLocationId,
        );
        $conflictDiagnostics['staff_id'] = (int) $staff->id;
        $conflictDiagnostics['requested_start'] = $startAt->toDateTimeString();
        $conflictDiagnostics['requested_end'] = $endAt->toDateTimeString();

        if ($this->posAvailabilityConflictIsLeaveOnly($conflictDiagnostics)) {
            return $this->respondPosAvailabilityError($conflictDiagnostics);
        }

        return null;
    }

    protected function isPosScheduleOverrideReason(?string $reasonCode): bool
    {
        return in_array((string) $reasonCode, $this->posScheduleSoftFailureReasons(), true);
    }

    protected function posScheduleFailureAllowsOverride(string $failureReason, bool $overrideRequested): bool
    {
        return $overrideRequested && $this->isPosScheduleOverrideReason($failureReason);
    }

    protected function respondPosScheduleFailure(string $failureReason, Staff $staff, Carbon $startAt, Carbon $endAt, array $scheduleDiagnostics, int $status = 409)
    {
        return $this->respondError(
            $this->formatPosUserFacingAvailabilityMessage([
                'staff_id' => (int) $staff->id,
                'staff_schedule' => $scheduleDiagnostics,
                'requested_start' => $startAt->toDateTimeString(),
                'requested_end' => $endAt->toDateTimeString(),
            ], $staff, $failureReason),
            $status,
            [
                'reason_code' => $failureReason,
                'validation_reason' => $failureReason,
                'staff_schedule' => $scheduleDiagnostics,
            ],
        );
    }

    protected function posAvailabilityReasonCode(array $diagnostics): string
    {
        $leaveTypes = collect($diagnostics['detected_leave_types'] ?? [])->map(fn ($type) => (string) $type)->all();
        if (in_array('off_day', $leaveTypes, true)) {
            return 'staff_off_day';
        }

        if (! empty($diagnostics['detected_leave_ids'] ?? [])) {
            return 'staff_leave';
        }

        if (! empty($diagnostics['conflicting_booking_ids'] ?? [])
            || ! empty($diagnostics['conflicting_cart_item_ids'] ?? [])
            || ! empty($diagnostics['conflicting_pos_cart_item_ids'] ?? [])
            || ! empty($diagnostics['detected_block_ids'] ?? [])) {
            return 'booking_conflict';
        }

        $scheduleFailure = (string) (($diagnostics['staff_schedule'] ?? [])['failure_reason'] ?? ($diagnostics['failure_reason'] ?? ''));
        if ($scheduleFailure !== '') {
            return $scheduleFailure;
        }

        return 'booking_conflict';
    }

    protected function posAvailabilityMessage(string $reasonCode): string
    {
        return match ($reasonCode) {
            'staff_inactive' => __('Selected staff is inactive.'),
            'staff_off_day' => __('Selected staff is on approved off day.'),
            'staff_leave' => __('Selected staff is on approved leave.'),
            'outside_staff_schedule' => __('Selected time is outside staff schedule.'),
            default => __('Selected slot conflicts with another booking or blocked time.'),
        };
    }

    protected function respondPosAvailabilityError(array $diagnostics, int $status = 409)
    {
        $reasonCode = $this->posAvailabilityReasonCode($diagnostics);
        $staff = null;
        $staffId = (int) ($diagnostics['staff_id'] ?? 0);
        if ($staffId > 0) {
            $staff = Staff::query()->find($staffId);
        }

        return $this->respondError($this->formatPosUserFacingAvailabilityMessage($diagnostics, $staff, $reasonCode), $status, [
            'reason_code' => $reasonCode,
            'validation_reason' => $reasonCode,
            'conflict_debug' => $diagnostics,
        ]);
    }

    protected function formatPosUserFacingAvailabilityMessage(array $diagnostics, ?Staff $staff = null, ?string $reasonCode = null): string
    {
        $reasonCode = $reasonCode ?? $this->posAvailabilityReasonCode($diagnostics);
        $staffLabel = trim((string) ($staff?->name ?? ''));
        $staffLabel = $staffLabel !== '' ? $staffLabel : __('Selected staff');

        $requestedStartRaw = (string) ($diagnostics['requested_start'] ?? $diagnostics['requested_start_original_timezone'] ?? '');
        $requestedEndRaw = (string) ($diagnostics['requested_end'] ?? $diagnostics['requested_end_original_timezone'] ?? '');
        $requestedStart = $requestedStartRaw !== '' ? Carbon::parse($requestedStartRaw) : null;
        $timeLabel = null;
        if ($requestedStart && $requestedStart->isValid()) {
            $requestedEnd = $requestedEndRaw !== '' ? Carbon::parse($requestedEndRaw) : null;
            $timeLabel = $requestedEnd && $requestedEnd->isValid()
                ? $requestedStart->format('d M Y, g:i A') . ' – ' . $requestedEnd->format('g:i A')
                : $requestedStart->format('d M Y, g:i A');
        }
        $slotLabel = $timeLabel ?? __('the selected time');
        $weekdayLabel = ($requestedStart && $requestedStart->isValid()) ? $requestedStart->format('l') : __('this day');

        if ($reasonCode === 'staff_inactive') {
            return __(':staff is inactive and cannot take appointments. Please assign another staff member.', ['staff' => $staffLabel]);
        }

        if ($reasonCode === 'staff_off_day') {
            return __(':staff is on approved off day for this date. Please pick another date or assign a different staff member.', ['staff' => $staffLabel]);
        }

        if ($reasonCode === 'staff_leave') {
            return __(':staff is on approved leave during :time. Please pick another time or assign a different staff member.', [
                'staff' => $staffLabel,
                'time' => $slotLabel,
            ]);
        }

        if ($reasonCode === 'no_staff_schedule') {
            return __(':staff is not rostered to work on :day (no staff schedule is set for this weekday). Add their schedule in Staff Schedules, pick another date, or assign another staff member.', [
                'staff' => $staffLabel,
                'day' => $weekdayLabel,
            ]);
        }

        if ($reasonCode === 'schedule_inactive') {
            return __(':staff has an inactive schedule on :day. Please update staff schedule settings or choose another date or staff member.', [
                'staff' => $staffLabel,
                'day' => $weekdayLabel,
            ]);
        }

        if ($reasonCode === 'hits_staff_break') {
            return __(':time overlaps with :staff break time. If this is a walk-in or overtime booking, you can continue with schedule override.', [
                'staff' => $staffLabel,
                'time' => $slotLabel,
            ]);
        }

        if ($reasonCode === 'outside_staff_schedule') {
            return __(':time is outside :staff regular working hours. If this is a walk-in or overtime booking, you can continue with schedule override.', [
                'staff' => $staffLabel,
                'time' => $slotLabel,
            ]);
        }

        $conflictParts = [];
        foreach ((array) ($diagnostics['conflicting_appointments'] ?? []) as $appointment) {
            if (! is_array($appointment)) {
                continue;
            }
            $code = trim((string) ($appointment['booking_code'] ?? ''));
            $label = $code !== '' ? $code : ('Booking #' . (int) ($appointment['id'] ?? 0));
            $startRaw = (string) ($appointment['start_at'] ?? '');
            $endRaw = (string) ($appointment['end_at'] ?? '');
            if ($startRaw !== '') {
                $start = Carbon::parse($startRaw);
                $end = $endRaw !== '' ? Carbon::parse($endRaw) : null;
                $range = $end && $end->isValid()
                    ? $start->format('d M, g:i A') . ' – ' . $end->format('g:i A')
                    : $start->format('d M, g:i A');
                $conflictParts[] = __('appointment :code (:time)', ['code' => $label, 'time' => $range]);
            } else {
                $conflictParts[] = __('appointment :code', ['code' => $label]);
            }
        }

        foreach ((array) ($diagnostics['conflicting_cart_items'] ?? []) as $cartItem) {
            if (! is_array($cartItem)) {
                continue;
            }
            $startRaw = (string) ($cartItem['start_at'] ?? '');
            $endRaw = (string) ($cartItem['end_at'] ?? '');
            $range = $startRaw !== ''
                ? Carbon::parse($startRaw)->format('d M, g:i A') . ($endRaw !== '' ? ' – ' . Carbon::parse($endRaw)->format('g:i A') : '')
                : __('unknown time');
            $conflictParts[] = __('active POS cart hold #:id (:time)', [
                'id' => (int) ($cartItem['id'] ?? 0),
                'time' => $range,
            ]);
        }

        foreach ((array) ($diagnostics['detected_blocks'] ?? []) as $block) {
            if (! is_array($block)) {
                continue;
            }
            $scope = strtoupper((string) ($block['scope'] ?? '')) === 'STORE'
                ? __('store blocked time')
                : __('staff blocked time');
            $startRaw = (string) ($block['start_at'] ?? '');
            $endRaw = (string) ($block['end_at'] ?? '');
            $range = $startRaw !== ''
                ? Carbon::parse($startRaw)->format('d M, g:i A') . ($endRaw !== '' ? ' – ' . Carbon::parse($endRaw)->format('g:i A') : '')
                : __('unknown time');
            $conflictParts[] = __(':scope #:id (:time)', [
                'scope' => $scope,
                'id' => (int) ($block['id'] ?? 0),
                'time' => $range,
            ]);
        }

        if ($conflictParts !== []) {
            return __('Cannot book :time for :staff because it overlaps with: :conflicts. Please choose a different time or staff member.', [
                'time' => $slotLabel,
                'staff' => $staffLabel,
                'conflicts' => implode('; ', $conflictParts),
            ]);
        }

        return __('Cannot book :time for :staff. This time overlaps with another appointment, an active cart hold, or blocked time. Please pick a different slot or staff member.', [
            'time' => $slotLabel,
            'staff' => $staffLabel,
        ]);
    }

    protected function formatSettlementConflictMessage(array $diagnostics): string
    {
        $reasonCode = (string) ($diagnostics['reason_code'] ?? '');
        $base = $reasonCode !== ''
            ? $this->posAvailabilityMessage($reasonCode)
            : __('This update extends the appointment time and conflicts with another booking or staff availability.');
        $parts = [];

        $bookingIds = collect($diagnostics['conflicting_booking_ids'] ?? [])->filter()->values()->all();
        if (! empty($bookingIds)) {
            $parts[] = 'Conflicting booking IDs: ' . implode(', ', $bookingIds);
        }

        $cartItemIds = collect($diagnostics['conflicting_cart_item_ids'] ?? [])->filter()->values()->all();
        if (! empty($cartItemIds)) {
            $parts[] = 'Conflicting cart hold IDs: ' . implode(', ', $cartItemIds);
        }

        $leaveIds = collect($diagnostics['detected_leave_ids'] ?? [])->filter()->values()->all();
        if (! empty($leaveIds)) {
            $parts[] = 'Staff leave/time-off IDs: ' . implode(', ', $leaveIds);
        }

        $blockIds = collect($diagnostics['detected_block_ids'] ?? [])->filter()->values()->all();
        if (! empty($blockIds)) {
            $parts[] = 'Booking block IDs: ' . implode(', ', $blockIds);
        }

        $schedule = (array) ($diagnostics['staff_schedule'] ?? []);
        if (($schedule['is_available'] ?? true) === false) {
            $parts[] = 'Staff schedule failure: ' . (string) ($schedule['failure_reason'] ?? 'unknown');
        }

        return empty($parts) ? $base : $base . ' ' . implode(' | ', $parts);
    }

    protected function recalculateAppointmentDurationMin(Booking $booking): int
    {
        $baseDurationMin = max(0, (int) ($booking->service?->duration_min ?? 0));

        $settlementItems = collect($booking->addon_items_json ?? []);
        $extraMainDurationMin = (int) $settlementItems
            ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
            ->filter(fn ($item) => ! (bool) ($item['is_original'] ?? false))
            ->filter(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0) !== (int) ($booking->service_id ?? 0))
            ->sum(fn ($item) => max(0, (int) ($item['extra_duration_min'] ?? 0)));

        $topLevelAddonDurationMin = (int) $settlementItems
            ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? 'addon')) !== 'main_service')
            ->sum(fn ($item) => max(0, (int) ($item['extra_duration_min'] ?? 0)));

        $nestedAddonDurationMin = (int) $settlementItems
            ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
            ->filter(fn ($item) => ! (bool) ($item['is_original'] ?? false))
            ->filter(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0) !== (int) ($booking->service_id ?? 0))
            ->sum(fn ($item) => collect($item['addon_items'] ?? [])->sum(fn ($addon) => max(0, (int) ($addon['extra_duration_min'] ?? 0))));

        return $baseDurationMin + $extraMainDurationMin + $topLevelAddonDurationMin + $nestedAddonDurationMin;
    }


    protected function resolvePosScheduleOverride(int $staffId, Carbon $startAt, Carbon $endAt, array $scheduleDiagnostics, ?int $actorUserId = null): array
    {
        $failureReason = (string) ($scheduleDiagnostics['failure_reason'] ?? '');
        $scheduleStartRaw = $scheduleDiagnostics['schedule_start'] ?? null;
        $scheduleEndRaw = $scheduleDiagnostics['schedule_end'] ?? null;
        $scheduleStart = $scheduleStartRaw ? Carbon::parse((string) $scheduleStartRaw) : null;
        $scheduleEnd = $scheduleEndRaw ? Carbon::parse((string) $scheduleEndRaw) : null;
        $overrideUsed = in_array($failureReason, $this->posScheduleSoftFailureReasons(), true);
        $overrideType = null;

        if ($overrideUsed) {
            if ($failureReason === 'no_staff_schedule') {
                $overrideType = 'no_roster_day';
            } elseif ($failureReason === 'hits_staff_break') {
                $overrideType = 'hits_staff_break';
            } elseif ($scheduleStart && $scheduleEnd && $startAt->lt($scheduleStart)) {
                $overrideType = 'before_staff_working_hours';
            } elseif ($scheduleStart && $scheduleEnd && $endAt->gt($scheduleEnd)) {
                $overrideType = 'after_staff_working_hours';
            } else {
                $overrideType = $failureReason !== '' ? $failureReason : 'outside_staff_schedule';
            }
        }

        return [
            'schedule_override_used' => $overrideUsed,
            'schedule_override_type' => $overrideUsed ? $overrideType : null,
            'scheduled_staff_start_at' => $overrideUsed && $scheduleStart ? $scheduleStart : null,
            'scheduled_staff_end_at' => $overrideUsed && $scheduleEnd ? $scheduleEnd : null,
            'actual_booking_start_at' => $startAt,
            'actual_booking_end_at' => $endAt,
            'schedule_override_by' => $overrideUsed ? $actorUserId : null,
            'schedule_override_at' => $overrideUsed ? now() : null,
        ];
    }

    protected function recordScheduleOverrideAudit(Booking $booking, array $overrideData, Request $request): void
    {
        if (! (bool) ($overrideData['schedule_override_used'] ?? false)) {
            return;
        }

        $scheduledStart = $overrideData['scheduled_staff_start_at'] ?? null;
        $scheduledEnd = $overrideData['scheduled_staff_end_at'] ?? null;
        $actualStart = $overrideData['actual_booking_start_at'] ?? null;
        $actualEnd = $overrideData['actual_booking_end_at'] ?? null;
        $oldValueJson = [
            'staff_schedule_start' => $scheduledStart instanceof Carbon ? $scheduledStart->format('H:i') : null,
            'staff_schedule_end' => $scheduledEnd instanceof Carbon ? $scheduledEnd->format('H:i') : null,
        ];
        $newValueJson = [
            'booking_start' => $actualStart instanceof Carbon ? $actualStart->format('H:i') : null,
            'booking_end' => $actualEnd instanceof Carbon ? $actualEnd->format('H:i') : null,
            'override_type' => $overrideData['schedule_override_type'] ?? null,
        ];
        $user = $request->user();

        BookingLog::query()->create([
            'booking_id' => (int) $booking->id,
            'actor_type' => 'ADMIN',
            'actor_id' => $user?->id,
            'action' => 'SCHEDULE_OVERRIDE',
            'meta' => [
                'old_value_json' => $oldValueJson,
                'new_value_json' => $newValueJson,
                'performed_by' => $user?->id,
            ],
            'created_at' => now(),
        ]);
    }

    protected function serializeScheduleOverride(Booking $booking): array
    {
        return [
            'used' => (bool) ($booking->schedule_override_used ?? false),
            'type' => $booking->schedule_override_type,
            'scheduled_staff_start_at' => optional($booking->scheduled_staff_start_at)?->toIso8601String(),
            'scheduled_staff_end_at' => optional($booking->scheduled_staff_end_at)?->toIso8601String(),
            'actual_booking_start_at' => optional($booking->actual_booking_start_at)?->toIso8601String(),
            'actual_booking_end_at' => optional($booking->actual_booking_end_at)?->toIso8601String(),
            'by' => $booking->schedule_override_by ? (int) $booking->schedule_override_by : null,
            'at' => optional($booking->schedule_override_at)?->toIso8601String(),
        ];
    }

    protected function resolveAppointmentSnapshot(Booking $booking): array
    {
        $summary = $this->resolveAppointmentFinancialSummary($booking);
        $receiptHistory = $this->resolveAppointmentPaymentHistory((int) $booking->id);
        $guestName = trim((string) ($booking->guest_name ?? ''));
        $staffSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0));

        $packageClaims = $this->resolvePerLinePackageClaims($booking, $summary);

        return [
            'id' => (int) $booking->id,
            'booking_code' => (string) ($booking->booking_code ?: ('BOOKING-' . $booking->id)),
            'status' => (string) $booking->status,
            'payment_status' => $this->calculateAppointmentPaymentStatus($summary),
            'appointment_start_at' => optional($booking->start_at)?->toIso8601String(),
            'appointment_end_at' => optional($booking->end_at)?->toIso8601String(),
            'schedule_override' => $this->serializeScheduleOverride($booking),
            'settlement_notes' => ($settlementNotes = trim((string) ($booking->settlement_notes ?? ''))) !== '' ? $settlementNotes : null,
            'customer_name' => (string) (str_starts_with(strtoupper($guestName), 'UNKNOWN')
                ? 'Walk-in / Unknown'
                : (($booking->customer?->name ?? '') !== ''
                    ? $booking->customer?->name
                    : ($guestName !== '' ? $guestName . ' (GUEST)' : '-'))),
            'service_name' => (string) ($booking->service?->name ?? '-'),
            'service_cn_name' => $booking->service?->cn_name,
            'service_price_mode' => (string) ($booking->service?->price_mode ?? 'fixed'),
            'service_price_range_min' => $booking->service?->price_range_min !== null ? (float) $booking->service->price_range_min : null,
            'service_price_range_max' => $booking->service?->price_range_max !== null ? (float) $booking->service->price_range_max : null,
            'staff_name' => (string) ($booking->staff?->name ?? '-'),
            'staff_splits' => $staffSplits->values()->all(),
            'service_total' => (float) $summary['service_total'],
            'settled_service_amount' => $summary['settled_service_amount'],
            'is_range_priced' => (bool) $summary['is_range_priced'],
            'requires_settled_amount' => (bool) $summary['requires_settled_amount'],
            'deposit_contribution' => (float) $summary['deposit_contribution'],
            'deposit_paid' => (float) $summary['deposit_contribution'],
            'linked_booking_deposit' => (float) $summary['linked_booking_deposit'],
            'linked_booking_deposit_total' => (float) $summary['linked_booking_deposit'],
            'deposit_previously_collected' => (bool) $summary['deposit_previously_collected'],
            'deposit_previously_collected_amount' => (float) $summary['deposit_previously_collected_amount'],
            'package_offset' => (float) $summary['package_offset'],
            'total_covered' => (float) ($summary['total_covered'] ?? 0),
            'overpaid_amount' => (float) ($summary['overpaid_amount'] ?? 0),
            'refund_needed' => (float) ($summary['refund_needed'] ?? 0),
            'refund_handled_amount' => (float) ($summary['refund_handled_amount'] ?? 0),
            'refund_pending_amount' => (float) ($summary['refund_pending_amount'] ?? 0),
            'refund_handled' => (bool) ($summary['refund_handled'] ?? false),
            'refund_pending' => (bool) ($summary['refund_pending'] ?? false),
            'settlement_paid' => (float) $summary['settlement_paid'],
            'balance_due' => (float) $summary['balance_due'],
            'amount_due_now' => (float) $summary['amount_due_now'],
            'add_ons' => $summary['add_ons'],
            'addon_total_duration_min' => (int) $summary['addon_total_duration_min'],
            'addon_total_price' => (float) $summary['addon_total_price'],
            'settlement_discount_total' => (float) ($summary['settlement_discount_total'] ?? 0),
            'addon_paid_online' => (float) $summary['addon_paid_online'],
            'addon_paid_settlement' => (float) $summary['addon_paid_settlement'],
            'addon_balance_due' => (float) $summary['addon_balance_due'],
            'package_status' => $summary['package_status'],
            'can_apply_package' => (bool) ($summary['can_apply_package'] ?? false),
            'package_disabled_reason' => $summary['package_disabled_reason'] ?? null,
            'eligible_package_count' => (int) ($summary['eligible_package_count'] ?? 0),
            'package_claims' => $packageClaims,
            'receipts' => $receiptHistory,
                'deposit_transactions' => $this->resolveAppointmentDepositTransactions($booking),
                'refund_transactions' => $this->resolveAppointmentRefundTransactions($booking),
            ...$this->resolveAppointmentVisitCheckoutMeta((int) $booking->id),
        ];
    }

    public function resolvePerLinePackageClaims(Booking $booking, array $summary): array
    {
        // $summary is unused by claim resolution today; key covers booking fields that affect filtering.
        $bookingId = (int) $booking->id;
        $serviceId = (int) ($booking->service_id ?? 0);
        $addonFingerprint = md5(json_encode($booking->addon_items_json ?? []));
        $memoKey = "pkg_claims:{$bookingId}:svc:{$serviceId}:addons:{$addonFingerprint}";

        /** @var list<array<string, mixed>> $claims */
        $claims = $this->rememberAppointmentSearch($memoKey, function () use ($booking) {
            return $this->computePerLinePackageClaims($booking);
        });

        return $claims;
    }

    protected function resolveAppointmentPackageUsageEarly(Booking $booking): ?CustomerServicePackageUsage
    {
        $bookingId = (int) $booking->id;
        if ($bookingId <= 0) {
            return null;
        }

        /** @var CustomerServicePackageUsage|null $usage */
        $usage = $this->rememberAppointmentSearch("pkg_usage_early:{$bookingId}", function () use ($booking, $bookingId) {
            $packageUsageEarly = CustomerServicePackageUsage::query()
                ->where('booking_id', $bookingId)
                ->whereIn('status', ['reserved', 'consumed'])
                ->latest('id')
                ->first();
            if (! $packageUsageEarly && $booking->customer_id && $booking->service_id) {
                $posCartItemIdsForBooking = $this->resolvePosCartServiceItemIdsForBookingCached($bookingId);
                $packageUsageEarly = CustomerServicePackageUsage::query()
                    ->where('customer_id', (int) $booking->customer_id)
                    ->where('booking_service_id', (int) $booking->service_id)
                    ->when($posCartItemIdsForBooking !== [], fn ($query) => $query->whereIn('booking_id', $posCartItemIdsForBooking))
                    ->whereIn('status', ['reserved', 'consumed'])
                    ->latest('id')
                    ->first();
            }

            return $packageUsageEarly;
        });

        return $usage;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function computePerLinePackageClaims(Booking $booking): array
    {
        $posCartItemIds = $this->resolvePosCartServiceItemIdsForBookingCached((int) $booking->id);

        $claims = CustomerServicePackageUsage::query()
            ->with(['customerServicePackage.servicePackage'])
            ->where(function ($q) use ($booking, $posCartItemIds) {
                $q->where('booking_id', (int) $booking->id)
                    ->orWhere(function ($q2) use ($booking) {
                        $q2->where('used_from', 'POS')
                            ->where('used_ref_id', (int) $booking->id)
                            ->whereNull('booking_id');
                    });

                if ($posCartItemIds !== []) {
                    $q->orWhere(function ($q3) use ($posCartItemIds) {
                        $q3->where('used_from', 'POS')
                            ->whereIn('used_ref_id', $posCartItemIds);
                    })->orWhereIn('booking_id', $posCartItemIds);
                }
            })
            ->whereIn('status', ['reserved', 'consumed'])
            ->get();

        if ($claims->isEmpty()) {
            return [];
        }

        $activeServiceIds = $this->resolveAppointmentPackageServiceIds($booking);
        $claims = $claims->filter(function (CustomerServicePackageUsage $usage) use ($activeServiceIds) {
            $bookingServiceId = (int) ($usage->booking_service_id ?? 0);

            return $bookingServiceId > 0 && $activeServiceIds->contains($bookingServiceId);
        });

        if ($claims->isEmpty()) {
            return [];
        }

        return $claims->map(fn (CustomerServicePackageUsage $usage) => $this->mapPackageUsageClaimRow($usage))->values()->all();
    }

    protected function mapPackageUsageClaimRow(CustomerServicePackageUsage $usage): array
    {
        return [
            'usage_id' => (int) $usage->id,
            'customer_service_package_id' => (int) $usage->customer_service_package_id,
            'package_name' => (string) ($usage->customerServicePackage?->servicePackage?->name ?? 'Package'),
            'booking_service_id' => (int) $usage->booking_service_id,
            'status' => (string) $usage->status,
            'used_qty' => (int) $usage->used_qty,
            'used_from' => (string) ($usage->used_from ?? 'ADMIN'),
        ];
    }


    protected function calculateAppointmentPaymentStatus(array $summary): string
    {
        if ($this->appointmentSummaryHasUnfinalizedRangePricing($summary)) {
            $paidTotal = round(
                max(0.0, (float) ($summary['deposit_paid'] ?? $summary['deposit_contribution'] ?? 0))
                + max(0.0, (float) ($summary['settlement_paid'] ?? 0)),
                2
            );

            return $paidTotal > 0.0001 ? 'PARTIAL' : 'UNPAID';
        }

        $paidTotal = round(
            max(0.0, (float) ($summary['deposit_paid'] ?? $summary['deposit_contribution'] ?? 0))
            + max(0.0, (float) ($summary['settlement_paid'] ?? 0))
            + max(0.0, (float) ($summary['package_offset'] ?? 0)),
            2
        );
        $payableTotal = round(
            max(0.0, (float) ($summary['service_total'] ?? 0))
            + max(0.0, (float) ($summary['addon_total_price'] ?? 0)),
            2
        );

        if ($paidTotal <= 0.0001) {
            return 'UNPAID';
        }

        if ($paidTotal + 0.0001 < $payableTotal) {
            return 'PARTIAL';
        }

        if ($payableTotal > 0.0001 && ! (bool) ($summary['visit_checkout_finalized'] ?? false)) {
            return 'PARTIAL';
        }

        return 'PAID';
    }

    protected function resolveAppointmentPaymentHistory(int $bookingId): array
    {
        return OrderItem::query()
            ->with(['order:id,order_number,payment_method,paid_at,created_at,status'])
            ->where('booking_id', $bookingId)
            ->whereHas('order', fn ($query) => $query->whereNotIn('status', ['voided', 'cancelled', 'draft']))
            ->whereIn('line_type', ['booking_deposit', 'booking_settlement', 'booking_addon'])
            ->orderBy('id')
            ->get()
            ->map(function (OrderItem $item) {
                $collectedAmount = (float) ($item->line_total_after_discount
                    ?? $item->effective_line_total
                    ?? $item->line_total
                    ?? 0);
                $serviceGross = (float) ($item->line_total_snapshot ?? 0);

                return [
                    'order_id' => (int) ($item->order?->id ?? 0),
                    'order_number' => (string) ($item->order?->order_number ?? '-'),
                    'line_type' => (string) ($item->line_type ?? ''),
                    'stage_label' => match ((string) ($item->line_type ?? '')) {
                        'booking_deposit' => 'Booking Deposit Receipt',
                        'booking_settlement' => 'Final Settlement Receipt',
                        'booking_addon' => strcasecmp((string) ($item->variant_name_snapshot ?? ''), 'Booking Add-on Settlement') === 0
                            ? 'Booking Add-on Settlement Receipt'
                            : 'Booking Add-on Deposit Receipt',
                        default => 'Receipt',
                    },
                    'amount' => round($collectedAmount, 2),
                    'service_gross' => $serviceGross > $collectedAmount + 0.0001 ? round($serviceGross, 2) : null,
                    'payment_method' => (string) ($item->order?->payment_method ?? ''),
                    'paid_at' => optional($item->order?->paid_at ?? $item->order?->created_at)?->toIso8601String(),
                    'receipt_public_url' => $item->order ? $this->buildReceiptUrlForOrder((int) $item->order->id) : null,
                ];
            })->values()->all();
    }

    /**
     * Pending deposit order + sibling bookings on the same checkout order (shop HOLD flow).
     *
     * @return array{
     *   order:?array{id:int,order_number:string,status:string,payment_status:string,payment_method:string,grand_total:float},
     *   order_model:?Order,
     *   linked_bookings:array<int,array{id:int,booking_code:string,service_name:string}>
     * }
     */
    protected function resolveHoldDepositOrderMeta(Booking $booking): array
    {
        $preloaded = $this->rememberAppointmentSearch('hold_meta_map', fn () => null);
        if (is_array($preloaded) && array_key_exists((int) $booking->id, $preloaded)) {
            return $preloaded[(int) $booking->id];
        }

        $holdOrder = $this->resolveHoldDepositOrderForReview($booking);
        if (! $holdOrder) {
            return [
                'order' => null,
                'order_model' => null,
                'linked_bookings' => [],
            ];
        }

        $linkedBookings = Booking::query()
            ->with('service:id,name')
            ->whereIn('id', OrderItem::query()
                ->where('order_id', (int) $holdOrder->id)
                ->whereNotNull('booking_id')
                ->pluck('booking_id')
                ->unique()
                ->filter()
                ->values()
                ->all())
            ->orderBy('id')
            ->get()
            ->map(fn (Booking $linked) => [
                'id' => (int) $linked->id,
                'booking_code' => (string) ($linked->booking_code ?: ('BOOKING-' . $linked->id)),
                'service_name' => (string) ($linked->service?->name ?? 'Service'),
            ])
            ->values()
            ->all();

        return [
            'order' => [
                'id' => (int) $holdOrder->id,
                'order_number' => (string) $holdOrder->order_number,
                'status' => (string) $holdOrder->status,
                'payment_status' => (string) $holdOrder->payment_status,
                'payment_method' => (string) ($holdOrder->payment_method ?? ''),
                'grand_total' => (float) ($holdOrder->grand_total ?? 0),
            ],
            'order_model' => $holdOrder,
            'linked_bookings' => $linkedBookings,
        ];
    }

    /**
     * Batch hold deposit order + linked bookings for a page of hold-like appointments.
     *
     * @param  list<int>  $bookingIds
     * @return array<int, array{order: ?array<string, mixed>, order_model: ?Order, linked_bookings: list<array{id:int,booking_code:string,service_name:string}>}>
     */
    protected function preloadHoldDepositOrderMetaForBookings(array $bookingIds): array
    {
        $bookingIds = collect($bookingIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $empty = [
            'order' => null,
            'order_model' => null,
            'linked_bookings' => [],
        ];
        if ($bookingIds === []) {
            return [];
        }

        $depositItems = OrderItem::query()
            ->whereIn('booking_id', $bookingIds)
            ->whereIn('line_type', ['booking_deposit', 'booking_addon'])
            ->get(['id', 'order_id', 'booking_id']);

        $orderIdsByBooking = [];
        foreach ($depositItems as $item) {
            $bookingId = (int) $item->booking_id;
            $orderId = (int) $item->order_id;
            if ($bookingId <= 0 || $orderId <= 0) {
                continue;
            }
            $orderIdsByBooking[$bookingId][] = $orderId;
        }

        $allOrderIds = collect($orderIdsByBooking)->flatten()->unique()->values()->all();
        $ordersById = $allOrderIds === []
            ? collect()
            : Order::query()
                ->whereIn('id', $allOrderIds)
                ->where('payment_status', '!=', 'paid')
                ->whereIn('status', ['pending', 'processing', 'reject_payment_proof'])
                ->get()
                ->keyBy(fn (Order $order) => (int) $order->id);

        $chosenOrderByBooking = [];
        foreach ($orderIdsByBooking as $bookingId => $orderIds) {
            $candidate = collect($orderIds)
                ->map(fn ($id) => $ordersById->get((int) $id))
                ->filter()
                ->sortByDesc(fn (Order $order) => (int) $order->id)
                ->first();
            if ($candidate) {
                $chosenOrderByBooking[$bookingId] = $candidate;
            }
        }

        $chosenOrderIds = collect($chosenOrderByBooking)->map(fn (Order $order) => (int) $order->id)->unique()->values()->all();
        $siblingItems = $chosenOrderIds === []
            ? collect()
            : OrderItem::query()
                ->whereIn('order_id', $chosenOrderIds)
                ->whereNotNull('booking_id')
                ->get(['order_id', 'booking_id']);

        $linkedBookingIds = $siblingItems->pluck('booking_id')->map(fn ($id) => (int) $id)->unique()->filter()->values()->all();
        $linkedBookingsById = $linkedBookingIds === []
            ? collect()
            : Booking::query()
                ->with('service:id,name')
                ->whereIn('id', $linkedBookingIds)
                ->orderBy('id')
                ->get()
                ->keyBy(fn (Booking $booking) => (int) $booking->id);

        $linkedByOrderId = [];
        foreach ($siblingItems as $item) {
            $orderId = (int) $item->order_id;
            $linked = $linkedBookingsById->get((int) $item->booking_id);
            if (! $linked) {
                continue;
            }
            $linkedByOrderId[$orderId][] = [
                'id' => (int) $linked->id,
                'booking_code' => (string) ($linked->booking_code ?: ('BOOKING-' . $linked->id)),
                'service_name' => (string) ($linked->service?->name ?? 'Service'),
            ];
        }

        $result = [];
        foreach ($bookingIds as $bookingId) {
            $order = $chosenOrderByBooking[$bookingId] ?? null;
            if (! $order) {
                $result[$bookingId] = $empty;
                continue;
            }
            $linked = collect($linkedByOrderId[(int) $order->id] ?? [])
                ->unique('id')
                ->sortBy('id')
                ->values()
                ->all();
            $result[$bookingId] = [
                'order' => [
                    'id' => (int) $order->id,
                    'order_number' => (string) $order->order_number,
                    'status' => (string) $order->status,
                    'payment_status' => (string) $order->payment_status,
                    'payment_method' => (string) ($order->payment_method ?? ''),
                    'grand_total' => (float) ($order->grand_total ?? 0),
                ],
                'order_model' => $order,
                'linked_bookings' => $linked,
            ];
        }

        if ($this->appointmentSearchMemoEnabled) {
            $this->appointmentSearchMemo['hold_meta_map'] = $result;
        }

        return $result;
    }

    protected function resolveHoldDepositOrder(Booking $booking): ?Order
    {
        $orderIds = OrderItem::query()
            ->where('booking_id', (int) $booking->id)
            ->whereIn('line_type', ['booking_deposit', 'booking_addon'])
            ->pluck('order_id')
            ->filter()
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return null;
        }

        return Order::query()
            ->whereIn('id', $orderIds)
            ->where('payment_status', '!=', 'paid')
            ->whereIn('status', ['pending', 'processing'])
            ->orderByDesc('id')
            ->first();
    }

    protected function resolveHoldDepositOrderForReview(Booking $booking): ?Order
    {
        $orderIds = OrderItem::query()
            ->where('booking_id', (int) $booking->id)
            ->whereIn('line_type', ['booking_deposit', 'booking_addon'])
            ->pluck('order_id')
            ->filter()
            ->unique()
            ->values();

        if ($orderIds->isEmpty()) {
            return null;
        }

        return Order::query()
            ->whereIn('id', $orderIds)
            ->where('payment_status', '!=', 'paid')
            ->whereIn('status', ['pending', 'processing', 'reject_payment_proof'])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return int[]
     */
    protected function confirmHoldOrderBookings(Order $order): array
    {
        return $this->bookingOrderConfirmationService->confirmLinkedBookingsForPaidOrder(
            $order,
            'pos_hold_approve',
        );
    }

    protected function cancelHoldLinkedBookings(Order $order, Request $request, string $reason): void
    {
        $bookingIds = $order->items()
            ->whereNotNull('booking_id')
            ->pluck('booking_id')
            ->unique()
            ->filter()
            ->values();

        if ($bookingIds->isEmpty()) {
            return;
        }

        $bookings = Booking::query()
            ->whereIn('id', $bookingIds)
            ->lockForUpdate()
            ->get();

        foreach ($bookings as $booking) {
            if ((string) $booking->status === 'CANCELLED') {
                continue;
            }

            if ((string) $booking->payment_status === 'PAID') {
                throw new \RuntimeException('Linked paid booking cannot be cancelled from this flow.');
            }

            $this->bookingCancellationService->cancel(
                $booking,
                optional($request->user())->id,
                $reason,
                'ADMIN',
                ['HOLD', 'CONFIRMED', 'PENDING'],
                [
                    'order_id' => $order->id,
                    'order_no' => $order->order_number,
                    'source' => 'pos_hold_cancel',
                ]
            );
        }
    }

    protected function mapAppointmentPaymentProofs(Booking $booking): array
    {
        $proofs = collect();

        $booking->payments->each(function (BookingPayment $payment) use ($proofs) {
            $raw = $payment->raw_response ?? [];
            $manualUrl = data_get($raw, 'manual_slip_url');
            $proofPath = data_get($raw, 'proof_path');
            $fileUrl = $manualUrl ?: ($proofPath ? Storage::disk('public')->url((string) $proofPath) : null);

            if (! $fileUrl) {
                return;
            }

            $proofs->push([
                'id' => 'booking-payment-' . $payment->id,
                'file_url' => (string) $fileUrl,
                'uploaded_at' => optional($payment->updated_at ?? $payment->created_at)?->toIso8601String(),
                'payment_method' => (string) data_get($raw, 'payment_method', $payment->provider),
                'note' => data_get($raw, 'manual_slip_note'),
                'status' => (string) ($payment->status ?? data_get($raw, 'payment_status', '')),
            ]);
        });

        $booking->orderItems
            ->pluck('order')
            ->filter()
            ->unique('id')
            ->each(function ($order) use ($proofs) {
                $order->uploads
                    ->where('type', 'payment_slip')
                    ->each(function ($upload) use ($proofs, $order) {
                        if (! $upload->file_url) {
                            return;
                        }

                        $proofs->push([
                            'id' => 'order-upload-' . $upload->id,
                            'file_url' => $upload->file_url,
                            'uploaded_at' => optional($upload->created_at)?->toIso8601String(),
                            'payment_method' => (string) ($order->payment_method ?? ''),
                            'note' => $upload->note,
                            'status' => $upload->status,
                        ]);
                    });
            });

        return $proofs
            ->unique(fn (array $proof) => $proof['file_url'])
            ->values()
            ->all();
    }

    protected function buildReceiptUrlForOrder(int $orderId): ?string
    {
        $receiptToken = OrderReceiptToken::query()
            ->where('order_id', $orderId)
            ->latest('id')
            ->first();

        if (! $receiptToken) {
            $receiptToken = OrderReceiptToken::create([
                'order_id' => $orderId,
                'token' => Str::random(64),
                'expires_at' => null,
            ]);
        }

        $frontendUrl = rtrim((string) config('services.frontend_url', config('app.url')), '/');
        return $frontendUrl . '/api/proxy/public/receipt/' . $receiptToken->token . '/invoice';
    }

    /**
     * POS cart settlement stores net amounts in line_total and pre-discount gross in line_total_snapshot.
     * Appointment collect-payment stores gross in line_total. Balance math must credit the gross value.
     */
    protected function resolveOrderItemSettlementGrossAmount(OrderItem|array $item): float
    {
        $lineTotal = (float) (is_array($item) ? ($item['line_total'] ?? 0) : ($item->line_total ?? 0));
        $snapshot = (float) (is_array($item) ? ($item['line_total_snapshot'] ?? 0) : ($item->line_total_snapshot ?? 0));
        if ($snapshot > $lineTotal + 0.0001) {
            return round($snapshot, 2);
        }

        return round($lineTotal, 2);
    }

    /**
     * Checkout line discounts live on order_items; appointment financial summary re-reads them for Settlement UI.
     *
     * @return array{discount_type:?string,discount_value:float,discount_amount:float,line_total_after_discount:float,discount_remark:?string}
     */
    protected function resolveOrderItemSettlementDiscountFields(OrderItem|array $item): array
    {
        $discountAmount = round(max(0.0, (float) (is_array($item) ? ($item['discount_amount'] ?? 0) : ($item->discount_amount ?? 0))), 2);
        $gross = $this->resolveOrderItemSettlementGrossAmount($item);
        $rawNet = is_array($item)
            ? ($item['line_total_after_discount'] ?? $item['effective_line_total'] ?? null)
            : ($item->line_total_after_discount ?? $item->effective_line_total ?? null);
        $net = $rawNet !== null ? round(max(0.0, (float) $rawNet), 2) : null;
        if ($discountAmount <= 0.0001 && $net !== null && $gross > $net + 0.0001) {
            $discountAmount = round($gross - $net, 2);
        }
        if ($net === null) {
            $net = round(max(0.0, $gross - $discountAmount), 2);
        }

        return [
            'discount_type' => $discountAmount > 0.0001
                ? (is_array($item) ? ($item['discount_type'] ?? null) : ($item->discount_type ?? null))
                : null,
            'discount_value' => $discountAmount > 0.0001
                ? (float) (is_array($item) ? ($item['discount_value'] ?? 0) : ($item->discount_value ?? 0))
                : 0.0,
            'discount_amount' => $discountAmount,
            'line_total_after_discount' => $net,
            'discount_remark' => $discountAmount > 0.0001
                ? (is_array($item) ? ($item['discount_remark'] ?? null) : ($item->discount_remark ?? null))
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{discount_type:?string,discount_value:float,discount_amount:float,line_total_after_discount:float,discount_remark:?string}  $discount
     * @return array<string, mixed>
     */
    protected function mergeSettlementDiscountFieldsIntoRow(array $row, array $discount): array
    {
        return [
            ...$row,
            'discount_type' => $discount['discount_type'],
            'discount_value' => $discount['discount_value'],
            'discount_amount' => $discount['discount_amount'],
            'line_total_after_discount' => $discount['line_total_after_discount'],
            'discount_remark' => $discount['discount_remark'],
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, OrderItem>  $rows
     * @return list<array{discount_type:?string,discount_value:float,discount_amount:float,line_total_after_discount:float,discount_remark:?string,booking_service_id:int,name_key:string}>
     */
    protected function collectSettlementOrderItemDiscountPools($rows): array
    {
        return $rows->map(function (OrderItem $row) {
            $fields = $this->resolveOrderItemSettlementDiscountFields($row);
            $label = (string) ($row->display_name_snapshot ?: $row->product_name_snapshot ?: '');
            $label = trim((string) preg_replace('/^Final Settlement\s*-\s*/i', '', $label));
            if (str_contains($label, '::')) {
                $label = trim((string) substr($label, (int) strrpos($label, '::') + 2));
            }

            return [
                ...$fields,
                'booking_service_id' => (int) ($row->booking_service_id ?? 0),
                'name_key' => mb_strtolower($label),
            ];
        })->values()->all();
    }

    /**
     * @param  list<array{discount_type:?string,discount_value:float,discount_amount:float,line_total_after_discount:float,discount_remark:?string,booking_service_id:int,name_key:string}>  $pool
     * @return array{discount_type:?string,discount_value:float,discount_amount:float,line_total_after_discount:float,discount_remark:?string}|null
     */
    protected function takeSettlementOrderItemDiscountFromPool(array &$pool, int $bookingServiceId, string $name): ?array
    {
        $nameKey = mb_strtolower(trim($name));
        $matchIndex = null;
        foreach ($pool as $index => $candidate) {
            if ($bookingServiceId > 0 && (int) ($candidate['booking_service_id'] ?? 0) === $bookingServiceId) {
                $matchIndex = $index;
                break;
            }
        }
        if ($matchIndex === null && $nameKey !== '') {
            foreach ($pool as $index => $candidate) {
                if ((string) ($candidate['name_key'] ?? '') === $nameKey) {
                    $matchIndex = $index;
                    break;
                }
            }
        }
        if ($matchIndex === null) {
            return null;
        }

        $matched = $pool[$matchIndex];
        array_splice($pool, $matchIndex, 1);

        return [
            'discount_type' => $matched['discount_type'],
            'discount_value' => (float) $matched['discount_value'],
            'discount_amount' => (float) $matched['discount_amount'],
            'line_total_after_discount' => (float) $matched['line_total_after_discount'],
            'discount_remark' => $matched['discount_remark'],
        ];
    }

    /**
     * @param  array<int>  $selectedOptionIds
     * @param  array<int|string, mixed>  $optionQuantities
     * @return array{addon_items: array<int, array<string, mixed>>, addon_duration_min: int, addon_price: float}
     */
    protected function buildPosMainServiceAddonBundle(
        BookingService $service,
        array $selectedOptionIds,
        array $optionQuantities,
        array $addonStaffSplits = [],
        array $addonPriceOverrides = [],
        array $addonLineTotalOverrides = [],
    ): array {
        $serviceQuestions = $service->questions()
            ->where('is_active', true)
            ->with(['options' => fn ($query) => $query->where('is_active', true)])
            ->get();

        $selectedIds = collect($selectedOptionIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        $availableOptions = BookingServiceQuestionOption::query()
            ->whereIn('id', $selectedIds->all())
            ->whereIn('booking_service_question_id', $serviceQuestions->pluck('id')->all())
            ->with('linkedBookingService:id,name,cn_name,duration_min,service_price,service_type,deposit_amount,price_mode')
            ->get()
            ->keyBy('id');

        foreach ($serviceQuestions as $question) {
            $selectedForQuestion = $availableOptions->filter(
                fn (BookingServiceQuestionOption $option) => (int) $option->booking_service_question_id === (int) $question->id
            )->values();
            if ((bool) $question->is_required && $selectedForQuestion->isEmpty()) {
                throw ValidationException::withMessages([
                    'main_service_items' => __('Please complete required booking questions.'),
                ]);
            }
            if ((string) $question->question_type === 'single_choice' && $selectedForQuestion->count() > 1) {
                throw ValidationException::withMessages([
                    'main_service_items' => __('Single choice question allows only one option.'),
                ]);
            }
        }

        $addonItems = $this->addonQuantityService->buildSnapshotRowsFromSelection(
            $selectedIds->all(),
            $optionQuantities,
            $availableOptions,
            $addonStaffSplits,
            $addonPriceOverrides,
            $addonLineTotalOverrides,
        );

        return [
            'addon_items' => $addonItems,
            'addon_duration_min' => $this->addonQuantityService->sumSnapshotDuration($addonItems),
            'addon_price' => $this->addonQuantityService->sumSnapshotPrice($addonItems),
        ];
    }

    protected function mapPosCartAddonSnapshotRow(array $addon): array
    {
        $quantity = $this->addonQuantityService->resolveStoredQuantity($addon);
        $unitPrice = (float) ($addon['extra_price'] ?? 0);
        $unitDuration = (int) ($addon['extra_duration_min'] ?? 0);

        return [
            'id' => isset($addon['id']) ? (int) $addon['id'] : null,
            'name' => (string) ($addon['name'] ?? $addon['label'] ?? 'Add-on'),
            'cn_name' => $addon['cn_label'] ?? $addon['cn_name'] ?? $addon['linked_cn_name'] ?? null,
            'extra_duration_min' => $unitDuration,
            'extra_price' => $unitPrice,
            'quantity' => $quantity,
            'line_gross_amount' => round($unitPrice * $quantity, 2),
            'linked_deposit_amount' => round((float) ($addon['linked_deposit_amount'] ?? 0), 2),
            'linked_booking_service_id' => isset($addon['linked_booking_service_id']) ? (int) $addon['linked_booking_service_id'] : null,
            'item_kind' => $addon['item_kind'] ?? null,
            'staff_splits' => collect($addon['staff_splits'] ?? [])->map(fn ($split) => [
                'staff_id' => (int) ($split['staff_id'] ?? 0),
                'share_percent' => (int) ($split['share_percent'] ?? 0),
            ])->filter(fn ($split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)->values()->all(),
        ];
    }

    protected function resolveAddonItemPriceMeta(array $item, callable $priceMetaForServiceId): array
    {
        $linked = $priceMetaForServiceId($item['linked_booking_service_id'] ?? null);
        if (! empty($linked['price_mode'])) {
            return $linked;
        }

        $mode = $item['linked_price_mode'] ?? $item['price_mode'] ?? null;
        if (! is_string($mode) || trim($mode) === '') {
            return $linked;
        }

        $rangeMin = array_key_exists('linked_price_range_min', $item)
            ? $item['linked_price_range_min']
            : ($item['price_range_min'] ?? null);
        $rangeMax = array_key_exists('linked_price_range_max', $item)
            ? $item['linked_price_range_max']
            : ($item['price_range_max'] ?? null);

        return [
            'price_mode' => (string) $mode,
            'price_range_min' => $rangeMin !== null && $rangeMin !== '' ? (float) $rangeMin : null,
            'price_range_max' => $rangeMax !== null && $rangeMax !== '' ? (float) $rangeMax : null,
            'linked_price_mode' => $item['linked_price_mode'] ?? (string) $mode,
            'linked_price_range_min' => $rangeMin !== null && $rangeMin !== '' ? (float) $rangeMin : null,
            'linked_price_range_max' => $rangeMax !== null && $rangeMax !== '' ? (float) $rangeMax : null,
        ];
    }

    protected function addonItemPriceIsFinalized(array $item, array $priceMeta): bool
    {
        if (($priceMeta['price_mode'] ?? null) !== 'range') {
            return true;
        }
        if ((bool) ($item['price_finalized'] ?? $item['final_price_set'] ?? false)) {
            return true;
        }

        foreach (['final_price', 'settled_price', 'adjusted_price', 'override_price', 'price_override'] as $field) {
            if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                return true;
            }
        }

        return false;
    }

    protected function resolveSettlementLineRangeBoundMin(array $item): float
    {
        $quantity = max(1, (int) ($item['quantity'] ?? 1));
        $mode = (string) ($item['price_mode'] ?? $item['linked_price_mode'] ?? 'fixed');
        $finalized = (bool) ($item['price_finalized'] ?? false);

        if ($mode === 'range' && ! $finalized) {
            $minRaw = $item['price_range_min'] ?? $item['linked_price_range_min'] ?? null;
            $maxRaw = $item['price_range_max'] ?? $item['linked_price_range_max'] ?? null;
            if ($minRaw !== null || $maxRaw !== null) {
                $min = round(max(0, (float) ($minRaw ?? $maxRaw ?? 0)), 2);
                $max = round(max(0, (float) ($maxRaw ?? $minRaw ?? 0)), 2);

                return round(min($min, $max) * $quantity, 2);
            }
        }

        if (array_key_exists('line_gross_amount', $item) && $item['line_gross_amount'] !== null) {
            return round(max(0, (float) $item['line_gross_amount']), 2);
        }

        return round(max(0, (float) ($item['extra_price'] ?? 0)) * $quantity, 2);
    }

    protected function mapFinancialSummaryAddonRow(array $item, callable $effectivePriceForItem, callable $priceIsFinalizedForItem, callable $priceMetaForServiceId): array
    {
        $quantity = $this->addonQuantityService->resolveStoredQuantity($item);
        $priceMeta = $this->resolveAddonItemPriceMeta($item, $priceMetaForServiceId);
        $priceFinalized = $this->addonItemPriceIsFinalized($item, $priceMeta);
        $unitPrice = $priceFinalized
            ? round(max(0, (float) ($item['final_price'] ?? $item['settled_price'] ?? $item['adjusted_price'] ?? $item['override_price'] ?? $item['extra_price'] ?? 0)), 2)
            : 0.0;
        $lineGrossAmount = null;
        if ($priceFinalized) {
            $lineGrossAmount = array_key_exists('line_gross_amount', $item) && $item['line_gross_amount'] !== null
                ? round(max(0, (float) $item['line_gross_amount']), 2)
                : round($unitPrice * $quantity, 2);
        }

        return [
            'id' => isset($item['id']) ? (int) $item['id'] : null,
            'name' => (string) ($item['name'] ?? $item['label'] ?? 'Add-on'),
            'cn_name' => $item['cn_label'] ?? $item['cn_name'] ?? $item['linked_cn_name'] ?? null,
            'extra_duration_min' => max(0, (int) ($item['extra_duration_min'] ?? 0)),
            'extra_price' => $unitPrice,
            'quantity' => $quantity,
            'line_gross_amount' => $lineGrossAmount,
            'linked_booking_service_id' => isset($item['linked_booking_service_id']) ? (int) $item['linked_booking_service_id'] : null,
            'price_finalized' => $priceFinalized,
            ...$priceMeta,
            'staff_splits' => collect($item['staff_splits'] ?? [])->map(fn ($split) => [
                'staff_id' => (int) ($split['staff_id'] ?? 0),
                'share_percent' => (int) ($split['share_percent'] ?? 0),
            ])->filter(fn ($split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)->values()->all(),
        ];
    }

    /**
     * Shared read-only financial summary for admin history and other booking views.
     */
    public function appointmentFinancialSummaryForBooking(Booking $booking): array
    {
        $booking->loadMissing(['service', 'customer']);
        $bookingId = (int) $booking->id;
        if ($bookingId > 0 && $this->appointmentSearchMemoEnabled) {
            /** @var array<string, mixed> $summary */
            $summary = $this->rememberAppointmentSearch("fin_summary:{$bookingId}", function () use ($booking) {
                return $this->resolveAppointmentFinancialSummary($booking);
            });

            return $summary;
        }

        return $this->resolveAppointmentFinancialSummary($booking);
    }

    protected function resolveAppointmentFinancialSummary(Booking $booking): array
    {
        $settledServiceAmount = $booking->settled_service_amount !== null ? (float) $booking->settled_service_amount : null;
        $settlementItems = collect($booking->addon_items_json ?? []);
        $originalMainServiceItem = $settlementItems
            ->first(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service' && (bool) ($item['is_original'] ?? false));
        $linkedServiceIdsForPriceMeta = $settlementItems
            ->flatMap(fn ($item) => collect([$item['linked_booking_service_id'] ?? null])
                ->concat(collect($item['addon_items'] ?? [])->pluck('linked_booking_service_id')))
            ->push($booking->service_id)
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        // IMPORTANT: do NOT use Eloquent Collection::only($ids) here.
        // Eloquent's only() looks up by model key then reindexes to 0..n via array_values,
        // so later get($serviceId) misses (or hits the wrong row) and range price meta collapses.
        $linkedServicesForPriceMeta = $linkedServiceIdsForPriceMeta->isNotEmpty()
            ? $this->resolveBookingServicesForPriceMeta($linkedServiceIdsForPriceMeta->all())
            : collect();
        $priceMetaForServiceId = function ($serviceId) use ($linkedServicesForPriceMeta): array {
            $serviceId = (int) $serviceId;
            $service = $linkedServicesForPriceMeta->get($serviceId)
                ?? $linkedServicesForPriceMeta->get((string) $serviceId);
            return [
                'price_mode' => $service ? (string) ($service->price_mode ?? 'fixed') : null,
                'price_range_min' => $service && $service->price_range_min !== null ? (float) $service->price_range_min : null,
                'price_range_max' => $service && $service->price_range_max !== null ? (float) $service->price_range_max : null,
            ];
        };
        $priceIsFinalizedForItem = function (array $item, $serviceId) use ($priceMetaForServiceId): bool {
            $meta = $priceMetaForServiceId($serviceId);
            if (($meta['price_mode'] ?? null) !== 'range') {
                return true;
            }
            if ((bool) ($item['price_finalized'] ?? $item['final_price_set'] ?? false)) {
                return true;
            }

            foreach (['final_price', 'settled_price', 'adjusted_price', 'override_price', 'price_override'] as $field) {
                if (array_key_exists($field, $item) && $item[$field] !== null && $item[$field] !== '') {
                    return true;
                }
            }

            return false;
        };
        $effectivePriceForItem = function (array $item, $serviceId) use ($priceIsFinalizedForItem): float {
            return $priceIsFinalizedForItem($item, $serviceId)
                ? round(max(0, (float) ($item['final_price'] ?? $item['settled_price'] ?? $item['adjusted_price'] ?? $item['override_price'] ?? $item['extra_price'] ?? 0)), 2)
                : 0.0;
        };
        $originalMainPriceServiceId = (int) (
            (is_array($originalMainServiceItem) ? ($originalMainServiceItem['linked_booking_service_id'] ?? null) : null)
            ?: ($booking->service_id ?? 0)
        );
        $mainPriceMeta = $priceMetaForServiceId($originalMainPriceServiceId);
        // If preload/meta miss, fall back to the already-loaded booking.service relation for the original main line.
        if (
            ($mainPriceMeta['price_mode'] ?? null) === null
            && (int) ($booking->service_id ?? 0) === $originalMainPriceServiceId
            && $booking->service
        ) {
            $mainPriceMeta = [
                'price_mode' => (string) ($booking->service->price_mode ?? 'fixed'),
                'price_range_min' => $booking->service->price_range_min !== null ? (float) $booking->service->price_range_min : null,
                'price_range_max' => $booking->service->price_range_max !== null ? (float) $booking->service->price_range_max : null,
            ];
        }
        $isMainRangePriced = ($mainPriceMeta['price_mode'] ?? 'fixed') === 'range';
        $isRangePriced = $isMainRangePriced || (($booking->service?->price_mode ?? 'fixed') === 'range');
        $originalServiceAmount = $settledServiceAmount !== null
            ? $settledServiceAmount
            : (is_array($originalMainServiceItem)
                ? $effectivePriceForItem($originalMainServiceItem, $originalMainPriceServiceId)
                : ($isMainRangePriced ? 0.0 : (float) ($booking->service?->service_price ?? $booking->service?->price ?? 0)));
        $originalServicePriceFinalized = ! $isMainRangePriced
            || ($settledServiceAmount !== null && $settledServiceAmount > 0.0001)
            || (
                $originalServiceAmount > 0.0001
                && (
                    ! is_array($originalMainServiceItem)
                    || $priceIsFinalizedForItem($originalMainServiceItem, $originalMainPriceServiceId)
                )
            );
        $extraMainServices = $settlementItems
            ->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? '')) === 'main_service')
            ->filter(fn ($item) => ! (bool) ($item['is_original'] ?? false))
            ->filter(fn ($item) => (int) ($item['linked_booking_service_id'] ?? 0) !== (int) ($booking->service_id ?? 0))
            ->map(fn ($item) => [
                'id' => isset($item['id']) ? (int) $item['id'] : null,
                'name' => (string) ($item['name'] ?? $item['label'] ?? 'Service'),
                'cn_name' => $item['cn_name'] ?? $item['linked_cn_name'] ?? null,
                'extra_duration_min' => max(0, (int) ($item['extra_duration_min'] ?? 0)),
                'extra_price' => $effectivePriceForItem((array) $item, $item['linked_booking_service_id'] ?? null),
                'linked_booking_service_id' => isset($item['linked_booking_service_id']) ? (int) $item['linked_booking_service_id'] : null,
                'price_finalized' => $priceIsFinalizedForItem((array) $item, $item['linked_booking_service_id'] ?? null),
                ...$priceMetaForServiceId($item['linked_booking_service_id'] ?? null),
                'is_original' => false,
                'add_ons' => collect($item['addon_items'] ?? [])->map(
                    fn ($addon) => $this->mapFinancialSummaryAddonRow((array) $addon, $effectivePriceForItem, $priceIsFinalizedForItem, $priceMetaForServiceId)
                )->values()->all(),
                'staff_splits' => collect($item['staff_splits'] ?? [])->map(fn ($split) => [
                    'staff_id' => (int) ($split['staff_id'] ?? 0),
                    'share_percent' => (int) ($split['share_percent'] ?? 0),
                    'share_amount' => array_key_exists('share_amount', $split) && $split['share_amount'] !== null
                        ? round((float) $split['share_amount'], 2)
                        : null,
                    'split_mode' => StaffSplitNormalizer::persistedSplitMode(is_array($split) ? $split : []),
                ])->filter(fn ($split) => $split['staff_id'] > 0 && ($split['share_percent'] > 0 || ($split['share_amount'] ?? 0) > 0))->values()->all(),
            ])
            ->values();
        $mainServices = collect([[
            'id' => (int) ($booking->service_id ?? 0),
            'name' => (string) ($booking->service?->name ?? 'Service'),
            'cn_name' => $booking->service?->cn_name,
            'extra_duration_min' => max(0, (int) ($booking->service?->duration_min ?? 0)),
            'extra_price' => round(max(0, $originalServiceAmount), 2),
            'linked_booking_service_id' => $originalMainPriceServiceId,
            ...$mainPriceMeta,
            'price_finalized' => $originalServicePriceFinalized,
            'is_original' => true,
            'add_ons' => [],
            'staff_splits' => $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->values()->all(),
        ]])->concat($extraMainServices)->values();

        $serviceTotal = round((float) $mainServices->sum('extra_price'), 2);
        $originalMainAddonItems = is_array($originalMainServiceItem) ? collect((array) ($originalMainServiceItem['addon_items'] ?? [])) : collect();
        $originalAddonSource = $originalMainAddonItems->isNotEmpty()
            ? $originalMainAddonItems
            : $settlementItems->filter(fn ($item) => strtolower((string) ($item['item_kind'] ?? 'addon')) !== 'main_service');
        $originalMainStaffSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->values()->all();
        $originalAddonItems = $originalAddonSource
            ->map(function ($item) use ($effectivePriceForItem, $priceIsFinalizedForItem, $priceMetaForServiceId, $originalMainStaffSplits) {
                $addon = $this->mapFinancialSummaryAddonRow((array) $item, $effectivePriceForItem, $priceIsFinalizedForItem, $priceMetaForServiceId);

                return [
                    ...$addon,
                    'staff_splits' => ! empty($addon['staff_splits'] ?? []) ? $addon['staff_splits'] : $originalMainStaffSplits,
                    'service_ref' => 'original',
                ];
            })
            ->values();
        $addedMainAddonItems = $extraMainServices
            ->flatMap(fn (array $service) => collect($service['add_ons'] ?? [])->map(fn (array $addon) => [
                ...$addon,
                'staff_splits' => ! empty($addon['staff_splits'] ?? []) ? $addon['staff_splits'] : ($service['staff_splits'] ?? []),
                'service_ref' => (string) ($service['name'] ?? 'Service'),
            ]))
            ->values();
        $addonItems = $originalAddonItems->concat($addedMainAddonItems)->values();
        $mainServices = $mainServices->map(function (array $service) use ($originalAddonItems) {
            if (($service['is_original'] ?? false) === true) {
                return [
                    ...$service,
                    'add_ons' => $originalAddonItems->map(fn (array $addon) => [
                        'id' => $addon['id'] ?? null,
                        'name' => $addon['name'] ?? 'Add-on',
                        'cn_name' => $addon['cn_name'] ?? null,
                        'extra_duration_min' => (int) ($addon['extra_duration_min'] ?? 0),
                        'extra_price' => (float) ($addon['extra_price'] ?? 0),
                        'quantity' => (int) ($addon['quantity'] ?? 1),
                        'line_gross_amount' => array_key_exists('line_gross_amount', $addon) && $addon['line_gross_amount'] !== null
                            ? (float) $addon['line_gross_amount']
                            : null,
                        'linked_booking_service_id' => $addon['linked_booking_service_id'] ?? null,
                        'price_finalized' => (bool) ($addon['price_finalized'] ?? false),
                        'price_mode' => $addon['price_mode'] ?? null,
                        'price_range_min' => $addon['price_range_min'] ?? null,
                        'price_range_max' => $addon['price_range_max'] ?? null,
                        'linked_price_mode' => $addon['linked_price_mode'] ?? null,
                        'linked_price_range_min' => $addon['linked_price_range_min'] ?? null,
                        'linked_price_range_max' => $addon['linked_price_range_max'] ?? null,
                        'staff_splits' => $addon['staff_splits'] ?? [],
                    ])->values()->all(),
                ];
            }

            return $service;
        })->values();
        $addonTotalDurationMin = (int) $addonItems->sum(fn (array $addon) => $this->addonQuantityService->lineDurationMinutes($addon));
        $addonTotalPrice = round((float) $addonItems->sum(fn (array $addon) => (float) ($addon['line_gross_amount'] ?? $this->addonQuantityService->lineGrossAmount($addon))), 2);
        $addonPaidRows = $this->activeBookingOrderItemsFiltered((int) $booking->id, 'booking_addon');
        $addonPaidByName = $addonPaidRows
            ->groupBy(fn (OrderItem $row) => (string) ($row->display_name_snapshot ?: $row->product_name_snapshot ?: 'Add-on'))
            ->map(fn ($rows) => (float) $rows->sum(fn (OrderItem $row) => $this->resolveOrderItemSettlementGrossAmount($row)));
        $usedPaidByName = [];
        $addonSettlementItems = $addonItems->map(function (array $addon, int $idx) use ($addonPaidByName, &$usedPaidByName) {
            $name = ((string) ($addon['service_ref'] ?? 'original')) . '::' . (string) ($addon['name'] ?? 'Add-on');
            $totalPaidForName = (float) ($addonPaidByName->get($name) ?? 0);
            $alreadyUsed = (float) ($usedPaidByName[$name] ?? 0);
            $availablePaid = max(0, $totalPaidForName - $alreadyUsed);
            $lineGross = max(0, (float) ($addon['line_gross_amount'] ?? $this->addonQuantityService->lineGrossAmount($addon)));
            $paidApplied = min($lineGross, $availablePaid);
            $usedPaidByName[$name] = $alreadyUsed + $paidApplied;
            $balanceDue = max(0, $lineGross - $paidApplied);

            return [
                ...$addon,
                'gross_amount' => round($lineGross, 2),
                'display_name' => $name,
                'line_key' => $this->appointmentSettlementLineKey('addon', $addon, $idx),
                'paid_amount' => round($paidApplied, 2),
                'balance_due' => round($balanceDue, 2),
            ];
        })->values();
        $packageUsageEarly = $this->resolveAppointmentPackageUsageEarly($booking);
        $packageCoversMain = $packageUsageEarly !== null;
        $depositBreakdown = $this->resolveBookingDepositBreakdown($booking, $packageCoversMain);
        $expectedDepositByAddonId = collect($depositBreakdown['addon_deposit_items'] ?? [])
            ->mapWithKeys(fn (array $row) => [(int) ($row['id'] ?? 0) => (float) ($row['deposit_contribution'] ?? 0)]);

        $mainDepositCollected = round((float) $this->activeBookingOrderItemsFiltered((int) $booking->id, 'booking_deposit')
            ->sum(fn (OrderItem $row) => $this->invoiceService->resolveOrderItemCollectedAmount($row)), 2);
        $addonDepositCollected = round((float) $this->activeBookingOrderItemsFiltered(
            (int) $booking->id,
            'booking_addon',
            'Booking Add-on Deposit',
        )->sum(fn (OrderItem $row) => $this->invoiceService->resolveOrderItemCollectedAmount($row)), 2);
        $actualAppointmentDepositCollected = round($mainDepositCollected + $addonDepositCollected, 2);

        $depositPaid = $actualAppointmentDepositCollected;
        $linkedBookingDeposit = $actualAppointmentDepositCollected;

        $applyAddonDepositDisplay = function (array $addon) use ($expectedDepositByAddonId): array {
            $addonId = (int) ($addon['id'] ?? 0);

            return [
                ...$addon,
                'linked_deposit_amount' => $addonId > 0
                    ? (float) ($expectedDepositByAddonId->get($addonId, (float) ($addon['linked_deposit_amount'] ?? 0)))
                    : (float) ($addon['linked_deposit_amount'] ?? 0),
            ];
        };
        $addonItems = $addonItems->map($applyAddonDepositDisplay)->values();
        $addonSettlementItems = $addonSettlementItems->map($applyAddonDepositDisplay)->values();
        $mainServices = $mainServices->map(function (array $service) use ($applyAddonDepositDisplay) {
            if (($service['is_original'] ?? false) !== true) {
                return $service;
            }

            return [
                ...$service,
                'add_ons' => collect($service['add_ons'] ?? [])->map(fn (array $addon) => $applyAddonDepositDisplay($addon))->values()->all(),
            ];
        })->values();

        $mainSettlementPaidRows = $this->activeBookingOrderItemsFiltered((int) $booking->id, 'booking_settlement');
        $serviceSettlementPaid = (float) $mainSettlementPaidRows
            ->sum(fn (OrderItem $row) => $this->resolveOrderItemSettlementGrossAmount($row));
        $mainPaidByName = $mainSettlementPaidRows
            ->groupBy(fn (OrderItem $row) => (string) ($row->display_name_snapshot ?: $row->product_name_snapshot ?: 'Service'))
            ->map(fn ($rows) => (float) $rows->sum(fn (OrderItem $row) => $this->resolveOrderItemSettlementGrossAmount($row)));
        $usedMainPaidByName = [];
        $mainSettlementItems = $mainServices->map(function (array $main) use ($mainPaidByName, &$usedMainPaidByName) {
            $displayName = 'Final Settlement - ' . (string) ($main['name'] ?? 'Service');
            $totalPaidForName = (float) ($mainPaidByName->get($displayName) ?? 0);
            $alreadyUsed = (float) ($usedMainPaidByName[$displayName] ?? 0);
            $availablePaid = max(0, $totalPaidForName - $alreadyUsed);
            $mainPrice = max(0, (float) ($main['extra_price'] ?? 0));
            $paidApplied = min($mainPrice, $availablePaid);
            $usedMainPaidByName[$displayName] = $alreadyUsed + $paidApplied;
            $balanceDue = max(0, $mainPrice - $paidApplied);

            return [
                ...$main,
                'paid_amount' => round($paidApplied, 2),
                'balance_due' => round($balanceDue, 2),
            ];
        })->values();
        $addonPaid = (float) $addonSettlementItems->sum('paid_amount');
        $addonPaidSettlement = (float) $addonPaidRows
            ->filter(fn (OrderItem $row) => strcasecmp((string) ($row->variant_name_snapshot ?? ''), 'Booking Add-on Settlement') === 0)
            ->sum(fn (OrderItem $row) => $this->resolveOrderItemSettlementGrossAmount($row));

        $packageClaims = $this->resolvePerLinePackageClaims($booking, []);
        $packageUsages = collect($packageClaims);
        // Prefer the early usage row already loaded above — avoids a redundant find by usage_id.
        // resolveAppointmentPackageUsageEarly already includes the POS-cart booking_id fallback when needed.
        $packageUsage = $packageUsageEarly;

        $coveredByPackage = $packageUsage !== null && in_array((string) $packageUsage->status, ['reserved', 'consumed'], true);
        $claimedServiceIds = $packageUsages
            ->pluck('booking_service_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        if ($claimedServiceIds->isNotEmpty()) {
            $mainServiceIds = $mainServices
                ->map(fn (array $service) => (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0))
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values();
            $mainPackageOffset = (float) $mainServices
                ->filter(fn (array $service) => $claimedServiceIds->contains((int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0)))
                ->sum(fn (array $service) => max(0.0, (float) ($service['extra_price'] ?? 0)));
            $addonPackageOffset = (float) $addonItems
                ->filter(function (array $addon) use ($claimedServiceIds, $mainServiceIds) {
                    $addonServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
                    if ($addonServiceId <= 0 || $mainServiceIds->contains($addonServiceId)) {
                        return false;
                    }

                    return $claimedServiceIds->contains($addonServiceId);
                })
                ->sum(fn (array $addon) => max(0.0, (float) ($addon['line_gross_amount'] ?? $this->addonQuantityService->lineGrossAmount($addon))));
            $packageOffset = round($mainPackageOffset + $addonPackageOffset, 2);
        } else {
            $packageOffset = $coveredByPackage ? max(0.0, $originalServiceAmount) : 0.0;
        }
        $packageEligibility = $this->appointmentFinancialSummarySkipEligibility
            ? [
                'can_apply_package' => false,
                'package_disabled_reason' => null,
                'eligible_package_count' => 0,
            ]
            : $this->resolveAppointmentPackageEligibility($booking, $packageUsage, $claimedServiceIds);

        $serviceOutstandingRows = $mainSettlementItems->map(function (array $item, int $idx) use ($depositPaid, $claimedServiceIds, $coveredByPackage, $originalServiceAmount) {
            $lineAmount = max(0, (float) ($item['extra_price'] ?? 0));
            $linePaid = max(0, (float) ($item['paid_amount'] ?? 0));
            $lineOutstanding = max(0, $lineAmount - $linePaid);
            $serviceId = (int) ($item['linked_booking_service_id'] ?? $item['id'] ?? 0);
            $isOriginal = ($item['is_original'] ?? false) === true;

            if ($claimedServiceIds->isNotEmpty()) {
                if ($claimedServiceIds->contains($serviceId)) {
                    $lineOutstanding = 0;
                }
                if ($isOriginal) {
                    $lineOutstanding = max(0, $lineOutstanding - $depositPaid);
                }
            } elseif ($isOriginal) {
                $legacyPackageOffset = $coveredByPackage ? max(0.0, $originalServiceAmount) : 0.0;
                $lineOutstanding = max(0, $lineOutstanding - $depositPaid - $legacyPackageOffset);
            }

            return [
                ...$item,
                'line_key' => $this->appointmentSettlementLineKey('service', $item, $idx),
                'balance_due' => round($lineOutstanding, 2),
            ];
        })->values();
        $addonSettlementItems = $addonSettlementItems->map(function (array $addon) use ($claimedServiceIds) {
            if ($claimedServiceIds->isEmpty()) {
                return $addon;
            }

            $addonServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
            if ($addonServiceId > 0 && $claimedServiceIds->contains($addonServiceId)) {
                return [
                    ...$addon,
                    'balance_due' => 0.0,
                ];
            }

            return $addon;
        })->values();
        $serviceBalanceDue = round((float) $serviceOutstandingRows->sum('balance_due'), 2);
        $addonBalanceDue = round((float) $addonSettlementItems->sum('balance_due'), 2);
        $settlementPaid = round($serviceSettlementPaid + $addonPaidSettlement, 2);
        $payableTotal = round($serviceTotal + $addonTotalPrice, 2);
        $paidTotal = round($depositPaid + $settlementPaid + $packageOffset, 2);
        $hasUnsettledRangePricing = ($isMainRangePriced && ! $originalServicePriceFinalized)
            || $addonItems->contains(function (array $addon): bool {
                $mode = (string) ($addon['price_mode'] ?? $addon['linked_price_mode'] ?? 'fixed');

                return $mode === 'range' && ! ($addon['price_finalized'] ?? false);
            });
        $totalOutstanding = round($serviceBalanceDue + $addonBalanceDue, 2);
        $rangeAwareGrossMin = round(
            (float) $mainServices->sum(fn (array $main) => $this->resolveSettlementLineRangeBoundMin($main))
            + (float) $addonItems->sum(fn (array $addon) => $this->resolveSettlementLineRangeBoundMin($addon)),
            2
        );
        $rangeAwarePackageCoveredMin = 0.0;
        if ($claimedServiceIds->isNotEmpty()) {
            $mainServiceIds = $mainServices
                ->map(fn (array $service) => (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0))
                ->filter(fn (int $id) => $id > 0)
                ->unique()
                ->values();
            $rangeAwarePackageCoveredMin = round(
                (float) $mainServices
                    ->filter(fn (array $service) => $claimedServiceIds->contains((int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0)))
                    ->sum(fn (array $service) => $this->resolveSettlementLineRangeBoundMin($service))
                + (float) $addonItems
                    ->filter(function (array $addon) use ($claimedServiceIds, $mainServiceIds) {
                        $addonServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
                        if ($addonServiceId <= 0 || $mainServiceIds->contains($addonServiceId)) {
                            return false;
                        }

                        return $claimedServiceIds->contains($addonServiceId);
                    })
                    ->sum(fn (array $addon) => $this->resolveSettlementLineRangeBoundMin($addon)),
                2
            );
        } elseif ($coveredByPackage) {
            $originalMain = $mainServices->first(fn (array $service) => ($service['is_original'] ?? false) === true);
            $rangeAwarePackageCoveredMin = $originalMain
                ? $this->resolveSettlementLineRangeBoundMin($originalMain)
                : 0.0;
        }
        $netOwedAtRangeMin = max(0.0, round($rangeAwareGrossMin - $rangeAwarePackageCoveredMin, 2));
        $netPaidTowardBalance = round($depositPaid + $settlementPaid, 2);
        if ($hasUnsettledRangePricing) {
            // Mirror settlement UI: compare collected cash against range-min obligation after package credits.
            $overpaidAmount = $netOwedAtRangeMin > $netPaidTowardBalance + 0.0001
                ? 0.0
                : max(0.0, round($netPaidTowardBalance - $netOwedAtRangeMin, 2));
        } elseif ($totalOutstanding > 0.0001) {
            $overpaidAmount = 0.0;
        } else {
            $overpaidAmount = max(0.0, round($paidTotal - $payableTotal, 2));
        }
        $balanceDue = max(0.0, round($payableTotal - $paidTotal, 2));
        $refundRows = $this->appointmentSearchRefundsByBookingId !== null
            ? $this->appointmentSearchRefundsByBookingId->get((int) $booking->id, collect())
            : BookingRefund::query()
                ->where('booking_id', (int) $booking->id)
                ->whereIn('status', ['completed', 'pending'])
                ->whereRaw("COALESCE(reason, '') <> ?", [VoidRefundService::REASON])
                ->get();
        $refundHandledAmount = round((float) $refundRows->where('status', 'completed')->sum('amount'), 2);
        $refundPendingAmount = round((float) $refundRows->where('status', 'pending')->sum('amount'), 2);

        // Re-attach checkout line discounts from settlement order items (receipt source of truth).
        $serviceDiscountPool = $this->collectSettlementOrderItemDiscountPools($mainSettlementPaidRows);
        $addonDiscountPool = $this->collectSettlementOrderItemDiscountPools(
            $addonPaidRows->filter(
                fn (OrderItem $row) => strcasecmp((string) ($row->variant_name_snapshot ?? ''), 'Booking Add-on Settlement') === 0
            )->values()
        );

        $mainServices = $mainServices->map(function (array $service) use (&$serviceDiscountPool, &$addonDiscountPool) {
            $serviceDiscount = $this->takeSettlementOrderItemDiscountFromPool(
                $serviceDiscountPool,
                (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0),
                (string) ($service['name'] ?? 'Service'),
            );
            $next = $serviceDiscount ? $this->mergeSettlementDiscountFieldsIntoRow($service, $serviceDiscount) : $service;
            $nextAddons = collect($next['add_ons'] ?? [])->map(function (array $addon) use (&$addonDiscountPool) {
                // Cart checkout stores booking_service_id as the main service for all add-ons — match by name.
                $addonDiscount = $this->takeSettlementOrderItemDiscountFromPool(
                    $addonDiscountPool,
                    0,
                    (string) ($addon['name'] ?? 'Add-on'),
                );

                return $addonDiscount ? $this->mergeSettlementDiscountFieldsIntoRow($addon, $addonDiscount) : $addon;
            })->values()->all();

            return [
                ...$next,
                'add_ons' => $nextAddons,
            ];
        })->values();

        // Rebuild flat addon list discounts from nested main_services (already consumed from pool above).
        // Remaining unmatched flat rows (edge cases) still try the leftover pool.
        $addonItems = $addonItems->map(function (array $addon) use ($mainServices, &$addonDiscountPool) {
            $nestedMatch = collect($mainServices)->flatMap(fn (array $service) => collect($service['add_ons'] ?? []))
                ->first(function (array $nested) use ($addon) {
                    return (string) ($nested['name'] ?? '') === (string) ($addon['name'] ?? '')
                        && (int) ($nested['id'] ?? 0) === (int) ($addon['id'] ?? 0)
                        && (float) ($nested['discount_amount'] ?? 0) > 0.0001;
                });
            if (is_array($nestedMatch)) {
                return $this->mergeSettlementDiscountFieldsIntoRow($addon, [
                    'discount_type' => $nestedMatch['discount_type'] ?? null,
                    'discount_value' => (float) ($nestedMatch['discount_value'] ?? 0),
                    'discount_amount' => (float) ($nestedMatch['discount_amount'] ?? 0),
                    'line_total_after_discount' => (float) ($nestedMatch['line_total_after_discount'] ?? 0),
                    'discount_remark' => $nestedMatch['discount_remark'] ?? null,
                ]);
            }
            $addonDiscount = $this->takeSettlementOrderItemDiscountFromPool(
                $addonDiscountPool,
                0,
                (string) ($addon['name'] ?? 'Add-on'),
            );

            return $addonDiscount ? $this->mergeSettlementDiscountFieldsIntoRow($addon, $addonDiscount) : $addon;
        })->values();

        $serviceOutstandingRows = $serviceOutstandingRows->map(function (array $item) use ($mainServices) {
            $matched = $mainServices->first(function (array $service) use ($item) {
                return (int) ($service['linked_booking_service_id'] ?? $service['id'] ?? 0)
                    === (int) ($item['linked_booking_service_id'] ?? $item['id'] ?? 0)
                    && (string) ($service['name'] ?? '') === (string) ($item['name'] ?? '');
            });
            if (! is_array($matched) || (float) ($matched['discount_amount'] ?? 0) <= 0.0001) {
                return $item;
            }

            return $this->mergeSettlementDiscountFieldsIntoRow($item, [
                'discount_type' => $matched['discount_type'] ?? null,
                'discount_value' => (float) ($matched['discount_value'] ?? 0),
                'discount_amount' => (float) ($matched['discount_amount'] ?? 0),
                'line_total_after_discount' => (float) ($matched['line_total_after_discount'] ?? 0),
                'discount_remark' => $matched['discount_remark'] ?? null,
            ]);
        })->values();

        $addonSettlementItems = $addonSettlementItems->map(function (array $addon) use ($addonItems) {
            $matched = $addonItems->first(function (array $row) use ($addon) {
                return (string) ($row['name'] ?? '') === (string) ($addon['name'] ?? '')
                    && (int) ($row['id'] ?? 0) === (int) ($addon['id'] ?? 0)
                    && (float) ($row['discount_amount'] ?? 0) > 0.0001;
            });
            if (! is_array($matched)) {
                return $addon;
            }

            return $this->mergeSettlementDiscountFieldsIntoRow($addon, [
                'discount_type' => $matched['discount_type'] ?? null,
                'discount_value' => (float) ($matched['discount_value'] ?? 0),
                'discount_amount' => (float) ($matched['discount_amount'] ?? 0),
                'line_total_after_discount' => (float) ($matched['line_total_after_discount'] ?? 0),
                'discount_remark' => $matched['discount_remark'] ?? null,
            ]);
        })->values();

        $settlementDiscountTotal = round(
            (float) $mainServices->sum(fn (array $row) => (float) ($row['discount_amount'] ?? 0))
            + (float) $addonItems->sum(fn (array $row) => (float) ($row['discount_amount'] ?? 0)),
            2,
        );

        return [
            'service_total' => round($serviceTotal, 2),
            'main_services' => $mainServices->all(),
            'main_service_settlement_items' => $serviceOutstandingRows->all(),
            'settled_service_amount' => $settledServiceAmount !== null ? round($settledServiceAmount, 2) : null,
            'is_range_priced' => $isRangePriced,
            'requires_settled_amount' => $isMainRangePriced && ! $originalServicePriceFinalized,
            'has_pending_range_pricing' => $hasUnsettledRangePricing,
            'add_ons' => $addonItems->all(),
            'addon_settlement_items' => $addonSettlementItems->all(),
            'settlement_discount_total' => $settlementDiscountTotal,
            'addon_total_duration_min' => $addonTotalDurationMin,
            'estimated_duration_min' => $this->recalculateAppointmentDurationMin($booking),
            'addon_total_price' => round($addonTotalPrice, 2),
            'deposit_contribution' => round($depositPaid, 2),
            'deposit_paid' => round($depositPaid, 2),
            'expected_deposit_total' => round((float) ($depositBreakdown['deposit_total'] ?? 0), 2),
            'main_deposit_expected' => round((float) ($depositBreakdown['main_deposit_applied'] ?? 0), 2),
            'addon_deposit_expected' => round((float) ($depositBreakdown['addon_deposit_applied'] ?? 0), 2),
            'linked_booking_deposit' => round($linkedBookingDeposit, 2),
            'linked_booking_deposit_total' => round($linkedBookingDeposit, 2),
            'deposit_previously_collected' => $actualAppointmentDepositCollected > 0.0001,
            'deposit_previously_collected_amount' => round($actualAppointmentDepositCollected, 2),
            'package_offset' => round($packageOffset, 2),
            'service_balance_due' => round($serviceBalanceDue, 2),
            'settlement_paid' => $settlementPaid,
            'addon_paid_online' => round($addonPaid, 2),
            'addon_paid_settlement' => round($addonPaidSettlement, 2),
            'addon_balance_due' => round($addonBalanceDue, 2),
            'total_covered' => round($paidTotal, 2),
            'overpaid_amount' => round($overpaidAmount, 2),
            'refund_needed' => round(max(0.0, $overpaidAmount - $refundHandledAmount), 2),
            'refund_handled_amount' => $refundHandledAmount,
            'refund_pending_amount' => $refundPendingAmount,
            'refund_handled' => ($refundHandledAmount + $refundPendingAmount) >= $overpaidAmount - 0.0001,
            'refund_pending' => $refundPendingAmount > 0.0001,
            'balance_due' => round($balanceDue, 2),
            'amount_due_now' => round($balanceDue, 2),
            'visit_checkout_finalized' => $this->appointmentVisitCheckoutFinalized((int) $booking->id),
            'package_status' => $packageUsage ? [
                'status' => (string) $packageUsage->status,
                'used_qty' => (int) ($packageUsage->used_qty ?? 1),
                'reserved_at' => optional($packageUsage->reserved_at)?->toIso8601String(),
                'consumed_at' => optional($packageUsage->consumed_at)?->toIso8601String(),
            ] : null,
            'can_apply_package' => (bool) $packageEligibility['can_apply_package'],
            'package_disabled_reason' => $packageEligibility['package_disabled_reason'],
            'eligible_package_count' => (int) $packageEligibility['eligible_package_count'],
        ];
    }

    protected function resolveAppointmentPackageEligibility(
        Booking $booking,
        ?CustomerServicePackageUsage $packageUsage = null,
        ?\Illuminate\Support\Collection $claimedServiceIds = null,
    ): array {
        if (! $booking->customer_id) {
            return [
                'can_apply_package' => false,
                'package_disabled_reason' => __('Package can only be applied for members.'),
                'eligible_package_count' => 0,
            ];
        }

        if (! $booking->service_id) {
            return [
                'can_apply_package' => false,
                'package_disabled_reason' => __('No eligible package available.'),
                'eligible_package_count' => 0,
            ];
        }

        $serviceIds = $this->resolveAppointmentPackageServiceIds($booking);

        $claimedServiceIds = $claimedServiceIds !== null
            ? $claimedServiceIds->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()
            : collect($this->resolvePerLinePackageClaims($booking, []))
                ->pluck('booking_service_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn (int $id) => $id > 0)
                ->unique();

        $eligibleCount = 0;
        foreach ($serviceIds as $serviceId) {
            if ($claimedServiceIds->contains($serviceId)) {
                continue;
            }
            $eligibleCount += $this->countAvailablePackageBalance((int) $booking->customer_id, $serviceId);
        }

        return [
            'can_apply_package' => $eligibleCount > 0,
            'package_disabled_reason' => $eligibleCount > 0 ? null : __('No eligible package available.'),
            'eligible_package_count' => $eligibleCount,
        ];
    }

    protected function resolveAppointmentMainServiceIds(Booking $booking): \Illuminate\Support\Collection
    {
        $ids = collect([(int) ($booking->service_id ?? 0)]);

        foreach ((array) ($booking->addon_items_json ?? []) as $item) {
            if (strtolower((string) ($item['item_kind'] ?? '')) !== 'main_service') {
                continue;
            }

            $linkedId = (int) ($item['linked_booking_service_id'] ?? 0);
            if ($linkedId > 0) {
                $ids->push($linkedId);
            }
        }

        return $ids->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    protected function resolveAppointmentPackageServiceIds(Booking $booking): \Illuminate\Support\Collection
    {
        $ids = $this->resolveAppointmentMainServiceIds($booking);

        foreach ((array) ($booking->addon_items_json ?? []) as $item) {
            $itemKind = strtolower((string) ($item['item_kind'] ?? 'addon'));
            if ($itemKind === 'main_service') {
                foreach ((array) ($item['addon_items'] ?? []) as $addon) {
                    $linkedId = (int) (is_array($addon) ? ($addon['linked_booking_service_id'] ?? 0) : 0);
                    if ($linkedId > 0) {
                        $ids->push($linkedId);
                    }
                }
                continue;
            }

            $linkedId = (int) ($item['linked_booking_service_id'] ?? 0);
            if ($linkedId > 0) {
                $ids->push($linkedId);
            }
        }

        return $ids->filter(fn (int $id) => $id > 0)->unique()->values();
    }

    protected function countAvailablePackageBalance(int $customerId, int $bookingServiceId): int
    {
        $customerId = (int) $customerId;
        $bookingServiceId = (int) $bookingServiceId;
        if ($customerId <= 0 || $bookingServiceId <= 0) {
            return 0;
        }

        if ($this->appointmentSearchPackageBalanceByCustomerService !== null) {
            return (int) ($this->appointmentSearchPackageBalanceByCustomerService["{$customerId}:{$bookingServiceId}"] ?? 0);
        }

        $balances = CustomerServicePackageBalance::query()
            ->select('customer_service_package_balances.*')
            ->join('customer_service_packages', 'customer_service_packages.id', '=', 'customer_service_package_balances.customer_service_package_id')
            ->where('customer_service_packages.customer_id', $customerId)
            ->where('customer_service_package_balances.booking_service_id', $bookingServiceId)
            ->where('customer_service_packages.status', 'active')
            ->where(function ($query) {
                $query->whereNull('customer_service_packages.expires_at')
                    ->orWhere('customer_service_packages.expires_at', '>=', now());
            })
            ->get();

        if ($balances->isEmpty()) {
            return 0;
        }

        $packageIds = $balances
            ->pluck('customer_service_package_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $reservedByPackageId = $packageIds === []
            ? collect()
            : CustomerServicePackageUsage::query()
                ->selectRaw('customer_service_package_id, COALESCE(SUM(used_qty), 0) as reserved_qty')
                ->whereIn('customer_service_package_id', $packageIds)
                ->where('booking_service_id', $bookingServiceId)
                ->where('status', 'reserved')
                ->groupBy('customer_service_package_id')
                ->pluck('reserved_qty', 'customer_service_package_id');

        return (int) $balances->sum(function (CustomerServicePackageBalance $balance) use ($reservedByPackageId) {
            $reservedQty = (int) ($reservedByPackageId[(int) $balance->customer_service_package_id] ?? 0);

            return max(0, (int) $balance->remaining_qty - $reservedQty);
        });
    }

    protected function resolveBookingStaffSplits(int $bookingId, int $fallbackStaffId = 0)
    {
        $bookingId = (int) $bookingId;
        $fallbackStaffId = (int) $fallbackStaffId;
        $memoKey = "staff_splits:{$bookingId}:fallback:{$fallbackStaffId}";

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->rememberAppointmentSearch($memoKey, function () use ($bookingId, $fallbackStaffId) {
            return $this->computeBookingStaffSplits($bookingId, $fallbackStaffId);
        });

        // Return a fresh collection so callers cannot mutate the memoized list.
        return collect($rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function computeBookingStaffSplits(int $bookingId, int $fallbackStaffId = 0): array
    {
        $rows = DB::table('booking_service_staff_splits as splits')
            ->leftJoin('staffs', 'staffs.id', '=', 'splits.staff_id')
            ->where('splits.booking_id', $bookingId)
            ->orderBy('splits.id')
            ->get([
                'splits.staff_id',
                'staffs.name as staff_name',
                'splits.split_percent',
                'splits.share_amount',
                'splits.split_mode',
                'splits.service_commission_rate_snapshot',
            ])
            ->map(fn ($row) => [
                'staff_id' => (int) ($row->staff_id ?? 0),
                'staff_name' => (string) ($row->staff_name ?? '-'),
                'share_percent' => (int) ($row->split_percent ?? 0),
                'share_amount' => $row->share_amount !== null ? round((float) $row->share_amount, 2) : null,
                'split_mode' => $row->split_mode ? (string) $row->split_mode : null,
                'service_commission_rate_snapshot' => (float) ($row->service_commission_rate_snapshot ?? 0),
            ])
            ->filter(fn (array $row) => $row['staff_id'] > 0 && ($row['share_percent'] > 0 || ($row['share_amount'] ?? 0) > 0))
            ->values();

        if ($rows->isNotEmpty()) {
            return $rows->all();
        }

        if ($fallbackStaffId <= 0) {
            return [];
        }

        $fallback = $this->resolveStaffSplitFallbackStaff($fallbackStaffId);
        if ($fallback === null) {
            return [];
        }

        return [$fallback];
    }

    protected function normalizeBookingStaffSplits($splits, int $fallbackStaffId, float $lineTotal = 0): array
    {
        $rows = collect($splits)->values();
        if ($rows->isEmpty() && $fallbackStaffId > 0) {
            $rows = collect([['staff_id' => $fallbackStaffId, 'share_percent' => 100]]);
        }
        if ($rows->isEmpty()) {
            return ['error' => __('At least one staff split is required.'), 'splits' => []];
        }

        $incoming = $rows->map(fn ($row) => StaffSplitNormalizer::mapIncomingRow(is_array($row) ? $row : []))->all();
        $explicitMode = collect($incoming)->pluck('split_mode')->filter()->first();
        $normalized = app(StaffSplitNormalizer::class)->normalize(
            $incoming,
            round(max(0, $lineTotal), 2),
            $explicitMode === StaffSplitNormalizer::MODE_AMOUNT || $explicitMode === StaffSplitNormalizer::MODE_PERCENT
                ? (string) $explicitMode
                : (collect($incoming)->contains(fn (array $row) => ($row['share_amount'] ?? 0) > 0)
                    ? StaffSplitNormalizer::MODE_AMOUNT
                    : null),
        );
        if ($normalized['error']) {
            return ['error' => $normalized['error'], 'splits' => []];
        }

        $uniqueStaff = collect($normalized['splits'])->pluck('staff_id')->unique();
        $staffRates = Staff::query()
            ->whereIn('id', $uniqueStaff->all())
            ->pluck('service_commission_rate', 'id');

        $withRate = collect($normalized['splits'])->map(fn ($row) => [
            'staff_id' => (int) $row['staff_id'],
            'share_percent' => (int) $row['share_percent'],
            'share_amount' => $row['share_amount'] ?? null,
            'split_mode' => (string) ($row['split_mode'] ?? StaffSplitNormalizer::MODE_PERCENT),
            'service_commission_rate_snapshot' => (float) ($staffRates[(int) $row['staff_id']] ?? 0),
        ])->values();

        return ['error' => null, 'splits' => $withRate->all()];
    }

    protected function persistBookingStaffSplits(Booking $booking, $normalizedSplits): void
    {
        DB::table('booking_service_staff_splits')
            ->where('booking_id', (int) $booking->id)
            ->delete();

        $rows = collect($normalizedSplits)->map(fn ($split) => [
            'booking_id' => (int) $booking->id,
            'staff_id' => (int) ($split['staff_id'] ?? 0),
            'split_percent' => (int) ($split['share_percent'] ?? 0),
            'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
            'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
            'service_commission_rate_snapshot' => (float) ($split['service_commission_rate_snapshot'] ?? 0),
            'created_at' => now(),
            'updated_at' => now(),
        ])->filter(fn ($row) => $row['staff_id'] > 0 && ($row['split_percent'] > 0 || ($row['share_amount'] ?? 0) > 0))->values()->all();

        if (! empty($rows)) {
            DB::table('booking_service_staff_splits')->insert($rows);
            $booking->staff_id = (int) ($rows[0]['staff_id'] ?? $booking->staff_id);
            $booking->save();
        }
    }

    /**
     * After POS reschedule, keep settlement + deposit attribution aligned with the new Assigned Staff:
     * booking_service_staff_splits, addon_items_json staff_splits, deposit order_item_staff_splits,
     * and order_service_items.assigned_staff_id.
     */
    protected function syncRescheduleDepositStaffAttribution(Booking $booking, int $targetStaffId): void
    {
        if ($targetStaffId <= 0) {
            return;
        }

        $commissionRate = (float) (Staff::query()->where('id', $targetStaffId)->value('service_commission_rate') ?? 0);
        $targetSplits = [[
            'staff_id' => $targetStaffId,
            'share_percent' => 100,
            'share_amount' => null,
            'split_mode' => StaffSplitNormalizer::MODE_PERCENT,
        ]];

        $splitsMatchTarget = static function ($splits) use ($targetStaffId): bool {
            $rows = collect($splits ?? [])
                ->filter(fn ($split) => is_array($split))
                ->map(fn (array $split) => [
                    'staff_id' => (int) ($split['staff_id'] ?? 0),
                    'share_percent' => (int) ($split['share_percent'] ?? 0),
                ])
                ->filter(fn (array $split) => $split['staff_id'] > 0 && $split['share_percent'] > 0)
                ->values();

            return $rows->count() === 1
                && (int) ($rows->first()['staff_id'] ?? 0) === $targetStaffId
                && (int) ($rows->first()['share_percent'] ?? 0) === 100;
        };

        $bookingSplits = DB::table('booking_service_staff_splits')
            ->where('booking_id', (int) $booking->id)
            ->orderBy('id')
            ->get(['staff_id', 'split_percent']);

        $bookingSplitsMatch = $bookingSplits->count() === 1
            && (int) ($bookingSplits->first()->staff_id ?? 0) === $targetStaffId
            && (int) ($bookingSplits->first()->split_percent ?? 0) === 100;

        if (! $bookingSplitsMatch) {
            $this->persistBookingStaffSplits($booking, [[
                'staff_id' => $targetStaffId,
                'share_percent' => 100,
                'share_amount' => null,
                'split_mode' => StaffSplitNormalizer::MODE_PERCENT,
                'service_commission_rate_snapshot' => $commissionRate,
            ]]);
        }

        // Keep Appointment Settlement line staff (addon_items_json) in sync with Assigned Staff.
        $settlementItems = collect($booking->addon_items_json ?? []);
        if ($settlementItems->isNotEmpty()) {
            $rewritten = $settlementItems
                ->map(function ($item) use ($targetSplits, $splitsMatchTarget) {
                    if (! is_array($item)) {
                        return $item;
                    }

                    if (array_key_exists('staff_splits', $item) || strtolower((string) ($item['item_kind'] ?? '')) === 'main_service') {
                        if (! $splitsMatchTarget($item['staff_splits'] ?? [])) {
                            $item['staff_splits'] = $targetSplits;
                        }
                    }

                    if (! empty($item['addon_items']) && is_array($item['addon_items'])) {
                        $item['addon_items'] = collect($item['addon_items'])
                            ->map(function ($addon) use ($targetSplits, $splitsMatchTarget) {
                                if (! is_array($addon)) {
                                    return $addon;
                                }
                                if (array_key_exists('staff_splits', $addon) && ! $splitsMatchTarget($addon['staff_splits'] ?? [])) {
                                    $addon['staff_splits'] = $targetSplits;
                                }

                                return $addon;
                            })
                            ->values()
                            ->all();
                    }

                    return $item;
                })
                ->values()
                ->all();

            if (json_encode($rewritten) !== json_encode($settlementItems->values()->all())) {
                $booking->addon_items_json = $rewritten;
                $booking->save();
            }
        }

        $depositItems = OrderItem::query()
            ->where('booking_id', (int) $booking->id)
            ->where(function ($query) {
                $query->where('line_type', 'booking_deposit')
                    ->orWhere(function ($addonQuery) {
                        $addonQuery->where('line_type', 'booking_addon')
                            ->where('variant_name_snapshot', 'Booking Add-on Deposit');
                    });
            })
            ->whereHas('order', fn ($query) => $query->whereNotIn('status', ['voided', 'cancelled', 'draft']))
            ->get();

        foreach ($depositItems as $depositItem) {
            $amountBasis = round(max(0, (float) (
                $depositItem->effective_line_total
                ?? $depositItem->line_total_after_discount
                ?? $depositItem->line_total
                ?? 0
            )), 2);
            if ($amountBasis <= 0.0001) {
                continue;
            }

            $existingSplits = DB::table('order_item_staff_splits')
                ->where('order_item_id', (int) $depositItem->id)
                ->orderBy('id')
                ->get(['staff_id', 'share_percent']);

            // No explicit splits: sales reports fall back to booking_service_staff_splits (already synced above).
            if ($existingSplits->isEmpty()) {
                continue;
            }

            $splitsMatch = $existingSplits->count() === 1
                && (int) ($existingSplits->first()->staff_id ?? 0) === $targetStaffId
                && (int) ($existingSplits->first()->share_percent ?? 0) === 100;

            if ($splitsMatch) {
                continue;
            }

            $lineType = (string) ($depositItem->line_type ?? '') === 'booking_addon'
                ? 'booking_addon'
                : 'booking_deposit';

            DB::table('order_item_staff_splits')
                ->where('order_item_id', (int) $depositItem->id)
                ->delete();

            OrderItemStaffSplit::query()->create([
                'order_item_id' => (int) $depositItem->id,
                'line_type' => $lineType,
                'line_ref_id' => (string) ($depositItem->booking_service_id ?: $booking->service_id ?: ''),
                'staff_id' => $targetStaffId,
                'share_percent' => 100,
                'share_amount' => null,
                'split_mode' => StaffSplitNormalizer::MODE_PERCENT,
                'amount_basis' => $amountBasis,
                'commission_rate_snapshot' => $commissionRate,
                'snapshot' => [
                    'booking_id' => (int) $booking->id,
                    'booking_service_id' => (int) ($depositItem->booking_service_id ?? $booking->service_id ?? 0),
                    'source' => 'pos_reschedule_deposit_staff_sync',
                ],
            ]);
        }

        OrderServiceItem::query()
            ->where('booking_id', (int) $booking->id)
            ->where(function ($query) use ($targetStaffId) {
                $query->whereNull('assigned_staff_id')
                    ->orWhere('assigned_staff_id', '!=', $targetStaffId);
            })
            ->update([
                'assigned_staff_id' => $targetStaffId,
                'updated_at' => now(),
            ]);
    }

    /**
     * When an appointment’s balance is fully covered (e.g. package), attach list-price OrderServiceItem lines,
     * mark booking paid, and consume reserved package claims — mirrors POS cart checkout behaviour.
     */
    protected function recordPackageCoveredAppointmentOnOrder(Order $order, Booking $booking): void
    {
        $booking->loadMissing(['service', 'customer']);
        $summary = $this->resolveAppointmentFinancialSummary($booking);

        $listTotal = max(0.0, (float) ($summary['service_total'] ?? 0));
        if ($listTotal <= 0.0001 && $booking->service) {
            $listTotal = (float) ($booking->service->service_price ?? $booking->service->price ?? 0);
        }

        $splitRows = DB::table('booking_service_staff_splits as splits')
            ->where('splits.booking_id', (int) $booking->id)
            ->orderBy('splits.id')
            ->get([
                'splits.staff_id',
                'splits.split_percent',
                'splits.service_commission_rate_snapshot',
            ]);

        $splitsPayload = $splitRows
            ->map(fn ($row) => [
                'staff_id' => (int) ($row->staff_id ?? 0),
                'share_percent' => (int) ($row->split_percent ?? 0),
                'service_commission_rate_snapshot' => (float) ($row->service_commission_rate_snapshot ?? 0),
            ])
            ->filter(fn (array $r) => $r['staff_id'] > 0)
            ->values()
            ->all();

        $primaryRate = (float) ($splitsPayload[0]['service_commission_rate_snapshot'] ?? 0);
        $commissionAmount = round($listTotal * $primaryRate, 2);

        $staffCommissionRates = DB::table('staffs')
            ->pluck('service_commission_rate', 'id')
            ->mapWithKeys(fn ($rate, $id) => [(int) $id => (float) $rate])
            ->all();
        $packageRedemptionUnitsByService = $this->resolvePackageRedemptionUnitsForBooking((int) $booking->id);
        $takePackageRedemptionValue = function (int $bookingServiceId, int $quantity = 1) use (&$packageRedemptionUnitsByService): float {
            $quantity = max(1, $quantity);
            if ($bookingServiceId <= 0 || empty($packageRedemptionUnitsByService[$bookingServiceId])) {
                return 0.0;
            }

            $amount = 0.0;
            for ($i = 0; $i < $quantity && ! empty($packageRedemptionUnitsByService[$bookingServiceId]); $i++) {
                $amount += (float) array_shift($packageRedemptionUnitsByService[$bookingServiceId]);
            }

            return round($amount, 2);
        };
        $bookingSplits = $this->resolveBookingStaffSplits((int) $booking->id, (int) ($booking->staff_id ?? 0))->values()->all();
        $splitNormalizer = app(StaffSplitNormalizer::class);
        $persistPackageRedemptionSplits = function (
            OrderItem $orderItem,
            array $splits,
            string $lineKey,
            float $redemptionValue,
            array $snapshot
        ) use ($staffCommissionRates, $splitNormalizer): void {
            if ($redemptionValue <= 0.0001 || $splits === []) {
                return;
            }

            $normalized = $splitNormalizer->normalizeIncoming($splits, $redemptionValue);
            if (! empty($normalized['error']) || empty($normalized['splits'])) {
                return;
            }

            foreach ($normalized['splits'] as $split) {
                OrderItemStaffSplit::query()->create([
                    'order_item_id' => (int) $orderItem->id,
                    'line_type' => 'settlement_package_redemption',
                    'line_ref_id' => $lineKey,
                    'staff_id' => (int) $split['staff_id'],
                    'share_percent' => (int) $split['share_percent'],
                    'share_amount' => StaffSplitNormalizer::persistedShareAmount($split),
                    'split_mode' => StaffSplitNormalizer::persistedSplitMode($split),
                    'amount_basis' => round(max(0, $redemptionValue), 2),
                    'commission_rate_snapshot' => (float) ($staffCommissionRates[(int) $split['staff_id']] ?? 0),
                    'snapshot' => $snapshot,
                ]);
            }
        };

        OrderServiceItem::create([
            'order_id' => (int) $order->id,
            'booking_id' => (int) $booking->id,
            'booking_service_id' => (int) ($booking->service_id ?? 0),
            'customer_id' => $booking->customer_id ? (int) $booking->customer_id : null,
            'service_name_snapshot' => (string) ($booking->service?->name ?? 'Service'),
            'price_snapshot' => $listTotal,
            'qty' => 1,
            'line_total' => $listTotal,
            'assigned_staff_id' => $booking->staff_id ? (int) $booking->staff_id : null,
            'start_at' => $booking->start_at,
            'end_at' => $booking->end_at,
            'notes' => null,
            'staff_splits' => $splitsPayload,
            'commission_rate_used' => $primaryRate,
            'commission_amount' => $commissionAmount,
            'item_type' => 'service',
        ]);

        $mainSettlementItems = collect((array) ($summary['main_service_settlement_items'] ?? []));
        $addonSettlementItems = collect((array) ($summary['addon_settlement_items'] ?? []));
        $serviceLines = $mainSettlementItems->isNotEmpty()
            ? $mainSettlementItems
            : collect([[
                'name' => (string) ($booking->service?->name ?? 'Service'),
                'extra_price' => $listTotal,
                'balance_due' => 0.0,
                'linked_booking_service_id' => (int) ($booking->service_id ?? 0),
            ]]);

        foreach ($serviceLines as $mainIdx => $mainLine) {
            $gross = max(0.0, (float) ($mainLine['extra_price'] ?? $mainLine['balance_due'] ?? 0));
            if ($gross <= 0.0001) {
                continue;
            }

            $serviceName = (string) ($mainLine['name'] ?? $booking->service?->name ?? 'Service');
            $bookingServiceId = (int) ($mainLine['linked_booking_service_id'] ?? $booking->service_id ?? 0);
            $serviceOrderItem = OrderItem::query()->create([
                'order_id' => (int) $order->id,
                'line_type' => 'booking_settlement',
                'product_name_snapshot' => 'Final Settlement - ' . $serviceName,
                'display_name_snapshot' => 'Final Settlement - ' . $serviceName,
                'quantity' => 1,
                'price_snapshot' => $gross,
                'unit_price_snapshot' => $gross,
                'line_total' => 0,
                'line_total_snapshot' => $gross,
                'effective_unit_price' => 0,
                'effective_line_total' => 0,
                'line_total_after_discount' => 0,
                'locked' => true,
                'booking_id' => (int) $booking->id,
                'booking_service_id' => $bookingServiceId,
            ]);

            $redemptionValue = $takePackageRedemptionValue($bookingServiceId, 1);
            if ($redemptionValue > 0.0001) {
                $lineKey = $this->appointmentSettlementLineKey('service', (array) $mainLine, (int) $mainIdx);
                $persistPackageRedemptionSplits($serviceOrderItem, $bookingSplits, $lineKey, $redemptionValue, [
                    'booking_id' => (int) $booking->id,
                    'line_key' => $lineKey,
                    'line_type' => 'settlement_package_redemption',
                    'service_id' => $bookingServiceId,
                    'redemption_value' => round($redemptionValue, 2),
                    'service' => $mainLine,
                    'staff_split_source' => 'inherited',
                ]);
            }
        }

        foreach ($addonSettlementItems as $addonIdx => $addon) {
            $gross = max(0.0, (float) ($addon['line_gross_amount'] ?? $addon['extra_price'] ?? $addon['balance_due'] ?? 0));
            if ($gross <= 0.0001) {
                continue;
            }
            $addonQty = max(1, (int) ($addon['quantity'] ?? 1));
            $addonUnitGross = $addonQty > 0 ? round($gross / $addonQty, 2) : $gross;

            $addonOrderItem = OrderItem::query()->create([
                'order_id' => (int) $order->id,
                'line_type' => 'booking_addon',
                'product_name_snapshot' => (string) ($addon['name'] ?? 'Add-on'),
                'display_name_snapshot' => (string) ($addon['name'] ?? 'Add-on'),
                'variant_name_snapshot' => 'Booking Add-on Settlement',
                'quantity' => $addonQty,
                'price_snapshot' => $gross,
                'unit_price_snapshot' => $addonUnitGross,
                'line_total' => 0,
                'line_total_snapshot' => $gross,
                'effective_unit_price' => 0,
                'effective_line_total' => 0,
                'line_total_after_discount' => 0,
                'locked' => true,
                'booking_id' => (int) $booking->id,
                'booking_service_id' => (int) ($addon['linked_booking_service_id'] ?? 0) ?: null,
            ]);

            $addonBookingServiceId = (int) ($addon['linked_booking_service_id'] ?? 0);
            $redemptionValue = $takePackageRedemptionValue($addonBookingServiceId, $addonQty);
            if ($redemptionValue > 0.0001) {
                $lineKey = $this->appointmentSettlementLineKey('addon', (array) $addon, (int) $addonIdx);
                $persistPackageRedemptionSplits($addonOrderItem, $bookingSplits, $lineKey, $redemptionValue, [
                    'booking_id' => (int) $booking->id,
                    'line_key' => $lineKey,
                    'line_type' => 'settlement_package_redemption',
                    'service_id' => $addonBookingServiceId,
                    'redemption_value' => round($redemptionValue, 2),
                    'addon' => $addon,
                    'staff_split_source' => 'inherited',
                ]);
            }
        }

        $booking->payment_status = 'PAID';
        $booking->save();

        $this->customerServicePackageService->consumeReservedClaimsForBooking((int) $booking->id);

        $this->staffCommissionService->syncBookingCommissionState($booking->fresh(['service']));
    }


    protected function buildReceiptUrl(Order $order, Request $request): string
    {
        $existingToken = OrderReceiptToken::query()
            ->where('order_id', $order->id)
            ->latest('id')
            ->first();

        if (! $existingToken) {
            $existingToken = OrderReceiptToken::create([
                'order_id' => $order->id,
                'token' => Str::random(64),
                'expires_at' => null,
            ]);
        }

        $frontendUrl = rtrim((string) config('services.frontend_url', config('app.url')), '/');

        return $frontendUrl . '/api/proxy/public/receipt/' . $existingToken->token . '/invoice';
    }

    protected function generateOrderNumber(): string
    {
        return 'POS-' . Carbon::now()->format('YmdHis') . '-' . str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }

    protected function resolvePosGuestIdentityKey(?Booking $booking): ?string
    {
        if (! $booking || ! empty($booking->customer_id)) {
            return null;
        }

        return $this->resolvePosGuestIdentityKeyFromContact(
            (string) ($booking->guest_name ?? ''),
            (string) ($booking->guest_email ?? ''),
            (string) ($booking->guest_phone ?? ''),
        );
    }

    protected function resolvePosGuestIdentityKeyFromCartServiceItem(PosCartServiceItem $item): ?string
    {
        if (! empty($item->customer_id)) {
            return null;
        }

        return $this->resolvePosGuestIdentityKeyFromContact(
            (string) ($item->guest_name ?? ''),
            (string) ($item->guest_email ?? ''),
            (string) ($item->guest_phone ?? ''),
        );
    }

    protected function resolvePosGuestIdentityKeyFromContact(string $guestNameRaw, string $guestEmailRaw, string $guestPhoneRaw): ?string
    {
        $guestName = strtoupper(trim($guestNameRaw));
        if (str_starts_with($guestName, 'UNKNOWN')) {
            return 'unknown';
        }

        $guestEmail = strtolower(trim($guestEmailRaw));
        if ($guestEmail !== '') {
            return 'email:' . $guestEmail;
        }

        $guestPhone = trim($guestPhoneRaw);
        if ($guestName !== '' && $guestPhone !== '') {
            return 'guest:' . $guestName . '|' . $guestPhone;
        }

        if ($guestName !== '') {
            return 'name:' . $guestName;
        }

        return null;
    }

    private function applyPosAppointmentBranchScope($query, Request $request): void
    {
        $access = app(StoreLocationAccessService::class);
        if ($request->filled('store_location_id')) {
            $branch = $access->authorizeStoreLocation($request->user(), $request->integer('store_location_id'), false);
            $query->where('store_location_id', $branch->id);
            return;
        }

        $ids = $access->accessibleStoreLocations($request->user(), false)->pluck('id');
        // NULL remains visible only in the accessible All Branches compatibility overview.
        $query->where(fn ($scope) => $scope->whereIn('store_location_id', $ids)->orWhereNull('store_location_id'));
    }

    private function authorizePosAppointmentBranch(Booking $booking, Request $request): void
    {
        $requestedBranchId = null;
        if ($request->filled('store_location_id')) {
            $requestedBranchId = (int) app(StoreLocationAccessService::class)
                ->authorizeStoreLocation($request->user(), $request->integer('store_location_id'), false)
                ->id;
        }
        if ($booking->store_location_id === null) {
            if ($requestedBranchId !== null) {
                abort(404);
            }
            return;
        }

        app(StoreLocationAccessService::class)->authorizeStoreLocation(
            $request->user(),
            (int) $booking->store_location_id,
        );
        if ($requestedBranchId !== null && $requestedBranchId !== (int) $booking->store_location_id) {
            abort(404);
        }
    }

    private function requireAppointmentBranchCashShift(Booking $booking): PosCashShift
    {
        if ($booking->store_location_id === null) {
            throw ValidationException::withMessages([
                'store_location_id' => [__('This legacy appointment has no resolved Branch, so a Cash Shift cannot be selected safely.')],
            ]);
        }

        $shift = PosCashShift::query()
            ->where('store_location_id', (int) $booking->store_location_id)
            ->where('event_type', PosCashShift::EVENT_OPEN)
            ->whereDoesntHave('closeEvent')
            ->latest('opened_at')
            ->first();
        if ($shift) {
            return $shift;
        }

        $branchLabel = (string) (StoreLocation::query()
            ->whereKey((int) $booking->store_location_id)
            ->value('code') ?: StoreLocation::query()->whereKey((int) $booking->store_location_id)->value('name') ?: __('this Branch'));
        throw ValidationException::withMessages([
            'store_location_id' => [__('No open cash shift for :branch. Open a :branch cash shift before checkout.', ['branch' => $branchLabel])],
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function staffSplitAmountFieldRules(string $wildcardPrefix): array
    {
        return [
            "{$wildcardPrefix}.*.share_amount" => ['nullable', 'numeric', 'min:0'],
            "{$wildcardPrefix}.*.split_mode" => ['nullable', 'string', 'in:percent,amount'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function posStaffSplitAmountValidationRules(): array
    {
        return array_merge(
            $this->staffSplitAmountFieldRules('settlement_line_staff_splits.*.staff_splits'),
            $this->staffSplitAmountFieldRules('main_service_items.*.staff_splits'),
            $this->staffSplitAmountFieldRules('main_service_items.*.addon_staff_splits.*.*'),
            $this->staffSplitAmountFieldRules('addon_staff_splits.*.*'),
            $this->staffSplitAmountFieldRules('staff_splits'),
            $this->staffSplitAmountFieldRules('items.*.staff_splits'),
            $this->staffSplitAmountFieldRules('items.*.line_staff_splits.*.staff_splits'),
            $this->staffSplitAmountFieldRules('service_items.*.line_staff_splits.*.staff_splits'),
            $this->staffSplitAmountFieldRules('package_items.*.staff_splits'),
        );
    }
}
