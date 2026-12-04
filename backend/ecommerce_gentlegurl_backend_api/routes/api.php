<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminManagementMutationEnhancementController;
use App\Http\Controllers\AdminManagementQueryEnhancementController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\MeStoreLocationController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerTypeController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseQueryEnhancementController;
use App\Http\Controllers\CustomerDepositWaiverLogController;
use App\Http\Controllers\CustomerPointsAdjustmentLogController;
use App\Http\Controllers\Ecommerce\AnnouncementController;
use App\Http\Controllers\Ecommerce\BankAccountController;
use App\Http\Controllers\Ecommerce\CustomerController as EcommerceCustomerController;
use App\Http\Controllers\Ecommerce\OrderController;
use App\Http\Controllers\Ecommerce\OfflineOrderManagementController;
use App\Http\Controllers\Ecommerce\PaymentGatewayController;
use App\Http\Controllers\Ecommerce\PublicCustomerAddressController;
use App\Http\Controllers\Ecommerce\CartMergeController;
use App\Http\Controllers\Ecommerce\MarqueeController;
use App\Http\Controllers\Ecommerce\HomeSliderController;
use App\Http\Controllers\Ecommerce\PublicAnnouncementController;
use App\Http\Controllers\Ecommerce\DashboardController;
use App\Http\Controllers\Ecommerce\DashboardAnalyticsController;
use App\Http\Controllers\Ecommerce\DashboardAnalyticsOverviewController;
use App\Http\Controllers\Ecommerce\PackageDashboardAnalyticsController;
use App\Http\Controllers\Ecommerce\BrandingController;
use App\Http\Controllers\Ecommerce\BillplzPaymentGatewayOptionController;
use App\Http\Controllers\Ecommerce\PublicBankAccountController;
use App\Http\Controllers\Ecommerce\PublicCartController;
use App\Http\Controllers\Ecommerce\PublicCheckoutController;
use App\Http\Controllers\Ecommerce\PublicCustomerAuthController;
use App\Http\Controllers\Ecommerce\PublicLoyaltyController;
use App\Http\Controllers\Ecommerce\PublicMarqueeController;
use App\Http\Controllers\Ecommerce\PublicOrderTrackingController;
use App\Http\Controllers\Ecommerce\PublicPaymentMethodController;
use App\Http\Controllers\Ecommerce\PublicPromotionController;
use App\Http\Controllers\Ecommerce\PublicPageReviewController;
use App\Http\Controllers\Ecommerce\PublicHomeSliderController;
use App\Http\Controllers\Ecommerce\PublicOrderHistoryController;
use App\Http\Controllers\Ecommerce\PublicProductReviewController;
use App\Http\Controllers\Ecommerce\PublicReturnController;
use App\Http\Controllers\Ecommerce\PublicWishlistController;
use App\Http\Controllers\Ecommerce\PublicStoreLocationController;
use App\Http\Controllers\Ecommerce\PromotionController;
use App\Http\Controllers\Ecommerce\PosAppointmentPaymentLinkController;
use App\Http\Controllers\Ecommerce\PosController;
use App\Http\Controllers\Ecommerce\PosPaymentMethodController;
use App\Http\Controllers\Ecommerce\PosCashShiftController;
use App\Http\Controllers\Ecommerce\PublicReceiptController;
use App\Http\Controllers\Ecommerce\PublicRefundReceiptController;
use App\Http\Controllers\Ecommerce\PublicVoucherController;
use App\Http\Controllers\Ecommerce\ProductStockMovementController;
use App\Http\Controllers\Ecommerce\ProductVariantBundleItemController;
use App\Http\Controllers\Ecommerce\ReturnRequestController;
use App\Http\Controllers\Ecommerce\PublicAccountController;
use App\Http\Controllers\Ecommerce\PublicCustomerWalletController;
use App\Http\Controllers\Ecommerce\AdminCustomerWalletController;
use App\Http\Controllers\Ecommerce\VoucherController;
use App\Http\Controllers\Ecommerce\VoucherAssignLogController;
use App\Http\Controllers\Ecommerce\SalesReportController;
use App\Http\Controllers\Ecommerce\Reports\SalesReportExportController;
use App\Http\Controllers\Ecommerce\Reports\StaffCommissionReportController;
use App\Http\Controllers\Ecommerce\Reports\MyPosSummaryReportController;
use App\Http\Controllers\Ecommerce\Reports\MyStaffSalesReportController;
use App\Http\Controllers\Ecommerce\Reports\PosSummaryReportController;
use App\Http\Controllers\Ecommerce\Reports\SalesChannelReportController;
use App\Http\Controllers\Ecommerce\Reports\WishlistReportController;
use App\Http\Controllers\Ecommerce\Reports\MonthlyServicesReportController;
use App\Http\Controllers\Ecommerce\Reports\ProductProfitReportController;
use App\Http\Controllers\Ecommerce\Reports\ProfitLossReportController;
use App\Http\Controllers\Ecommerce\Reports\CustomerSalesDomainReportController;
use App\Http\Controllers\Ecommerce\LoyaltyAdminController;
use App\Http\Controllers\Ecommerce\LoyaltyRewardController;
use App\Http\Controllers\Ecommerce\LoyaltyRedemptionAdminController;
use App\Http\Controllers\Ecommerce\ShopSettingController;
use App\Http\Controllers\Ecommerce\BranchNotificationSettingController;
use App\Http\Controllers\Ecommerce\ShippingFulfillmentSettingController;
use App\Http\Controllers\Ecommerce\ThermalPrinterSettingController;
use App\Http\Controllers\Ecommerce\BranchLimitSettingController;
use App\Http\Controllers\LoyaltySettingController;
use App\Http\Controllers\MembershipTierRuleController;
use App\Http\Controllers\NotificationTemplateController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\PermissionGroupController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductMediaController;
use App\Http\Controllers\PublicShopController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SeoGlobalController;
use App\Http\Controllers\ShopMenuItemController;
use App\Http\Controllers\ServicesMenuItemController;
use App\Http\Controllers\ServicesPageController;
use App\Http\Controllers\StoreLocationController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\ServicePackageRedeemController;
use App\Http\Controllers\CustomerServicePackageController;
use App\Http\Controllers\ServicePackageController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Payments\BillplzCallbackController;
use App\Http\Controllers\PublicServicesController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Ecommerce\PublicHomepageController;
use App\Http\Controllers\PrintPlatform\PrintAgentController;
use App\Http\Controllers\PrintPlatform\PrintDeviceManagementController;


Route::prefix('/public/auth')->middleware('api.session')->group(function () {
    Route::post('/register', [PublicCustomerAuthController::class, 'register']);
    Route::post('/login', [PublicCustomerAuthController::class, 'login']);
    Route::post('/logout', [PublicCustomerAuthController::class, 'logout'])
        ->middleware('auth:customer');

    Route::get('/profile', [PublicCustomerAuthController::class, 'profile'])
        ->middleware('auth:customer,sanctum');

    Route::match(['put', 'post'], '/profile', [PublicCustomerAuthController::class, 'updateProfile'])
        ->middleware('auth:customer,sanctum');

    Route::put('/password', [PublicCustomerAuthController::class, 'changePassword'])
        ->middleware('auth:customer,sanctum');

    Route::middleware('auth:customer,sanctum')->group(function () {
        Route::get('/addresses', [PublicCustomerAddressController::class, 'index']);
        Route::post('/addresses', [PublicCustomerAddressController::class, 'store']);
        Route::put('/addresses/{id}', [PublicCustomerAddressController::class, 'update']);
        Route::delete('/addresses/{id}', [PublicCustomerAddressController::class, 'destroy']);
        Route::put('/addresses/{id}/default', [PublicCustomerAddressController::class, 'makeDefault']);
    });
});

Route::post('/public/auth/login/token', [PublicCustomerAuthController::class, 'loginWithToken']);

Route::prefix('/public/shop/auth')->group(function () {
    Route::post('/email/resend-verification', [PublicCustomerAuthController::class, 'resendVerificationEmail'])
        ->middleware('throttle:6,1');
    Route::get('/email/verify/{id}/{hash}', [PublicCustomerAuthController::class, 'verifyEmail'])
        ->name('verification.verify');
    Route::post('/password/forgot', [PublicCustomerAuthController::class, 'forgotPassword'])
        ->middleware('throttle:6,1');
    Route::post('/password/reset', [PublicCustomerAuthController::class, 'resetPassword']);
});

Route::post('/public/payments/billplz/callback', [BillplzCallbackController::class, 'callback']);
Route::get('/public/payments/billplz/redirect', [BillplzCallbackController::class, 'redirect']);
Route::get('/public/receipt/{token}', [PublicReceiptController::class, 'show']);
Route::get('/public/receipt/{token}/invoice', [PublicReceiptController::class, 'invoice']);
Route::get('/public/refund-receipt/{token}', [PublicRefundReceiptController::class, 'show']);
Route::get('/public/refund-receipt/{token}/invoice', [PublicRefundReceiptController::class, 'invoice']);
// Backwards compatibility for previous callback URLs
Route::post('/payment/billplz/callback', [BillplzCallbackController::class, 'callback']);
Route::get('/payment/billplz/redirect', [BillplzCallbackController::class, 'redirect']);
Route::get('/payment-gateway-options', [BillplzPaymentGatewayOptionController::class, 'publicIndex']);

// 🔗 Appointment deposit payment links (guest or member, token-based, no auth required)
Route::prefix('/public/payment-links')->middleware('api.session')->group(function () {
    Route::post('/callback', [\App\Http\Controllers\Booking\PaymentLinkController::class, 'callback']);
    Route::get('/{token}', [\App\Http\Controllers\Booking\PaymentLinkController::class, 'show']);
    Route::post('/{token}/pay', [\App\Http\Controllers\Booking\PaymentLinkController::class, 'pay']);
    Route::post('/{token}/upload-slip', [\App\Http\Controllers\Booking\PaymentLinkController::class, 'uploadSlip']);
    Route::post('/{token}/cancel-slip', [\App\Http\Controllers\Booking\PaymentLinkController::class, 'cancelSlip']);
});

// 🛍️ 公共商城接口
Route::prefix('/public/shop')->group(function () {
    // 完全公开，不需要顾客身份
    Route::get('/menu', [PublicShopController::class, 'menu']);
    Route::get('/menu/{slug}', [PublicShopController::class, 'menuDetail']);
    Route::get('/categories', [PublicShopController::class, 'categories']);
    Route::get('/products', [PublicShopController::class, 'products'])
        ->middleware('api.session'); // NEW ENHANCEMENT — ecommerce-shop-query-v1 (coverImage + index)
    Route::get('/products/{slug}', [PublicShopController::class, 'showProduct'])
        ->middleware('api.session');
    Route::get('/products/{slug}/reviews', [PublicProductReviewController::class, 'index']);
    Route::get('/products/{slug}/review-eligibility', [PublicProductReviewController::class, 'eligibility'])
        ->middleware('api.session');
    Route::post('/products/{slug}/reviews', [PublicProductReviewController::class, 'store'])
        ->middleware(['api.session', 'auth:customer,sanctum']);
    Route::get('/promotions', [PublicPromotionController::class, 'index']);
    Route::get('/announcements', [PublicAnnouncementController::class, 'index']);
    Route::get('/announcements/{key}', [PublicAnnouncementController::class, 'showByKey']);
    Route::get('/marquees', [PublicMarqueeController::class, 'index']);
    Route::get('/sliders', [PublicHomeSliderController::class, 'index']);
    Route::get('/homepage', [PublicHomepageController::class, 'show'])
        ->middleware('api.session'); // NEW ENHANCEMENT — ecommerce-shop-query-v1 (sold-count in cache + coverImage)
    Route::get('/payment-gateways', [PublicHomepageController::class, 'paymentGateways'])
        ->middleware('api.session'); // NEW ENHANCEMENT — ecommerce-shop-query-v1 (slim checkout gateways)
    Route::get('/landing-page', [\App\Http\Controllers\Ecommerce\LandingPageController::class, 'show']);
    Route::post('/homepage/flush-cache', [PublicHomepageController::class, 'flushCache']);
    Route::get('/loyalty/rewards', [PublicLoyaltyController::class, 'rewards'])
        ->middleware('api.session');
    Route::get('/membership/tiers', [PublicLoyaltyController::class, 'membershipTiers']); // NEW ENHANCEMENT — membership-loyalty-store-query-v1 (indexes)
    Route::get('/shipping', [PublicShopController::class, 'shipping']);
    Route::get('/store-locations', [PublicStoreLocationController::class, 'index']);
    Route::get('/store-locations/{storeLocation}', [PublicStoreLocationController::class, 'show']);
    Route::get('/reviews/settings', [PublicPageReviewController::class, 'settings']);
    Route::get('/reviews', [PublicPageReviewController::class, 'index']);
    Route::post('/reviews', [PublicPageReviewController::class, 'store']);
    Route::get('/bank-accounts',[PublicBankAccountController::class, 'index']);
    Route::get('/payment-methods', [PublicPaymentMethodController::class, 'index']);
    Route::post('/orders/track', [PublicOrderTrackingController::class, 'track']);

    Route::post('/checkout/preview', [PublicCheckoutController::class, 'preview'])
        ->middleware('api.session');
    Route::post('/checkout/pickup-locations', [PublicCheckoutController::class, 'pickupLocations'])
        ->middleware('api.session');
    Route::post('/orders', [PublicCheckoutController::class, 'createOrder'])
        ->middleware('api.session');
        
    Route::get('/orders/lookup', [PublicCheckoutController::class, 'lookup']);
    Route::post('/orders/{order}/upload-slip', [PublicCheckoutController::class, 'uploadSlip']);
    Route::get('/bookings/lookup', [\App\Http\Controllers\Booking\PaymentController::class, 'publicLookup']);
    Route::post('/bookings/{id}/upload-slip', [\App\Http\Controllers\Booking\PaymentController::class, 'publicUploadSlip']);

    // Cart routes - support both authenticated and guest users via session_token
    Route::middleware('api.session')->group(function () {
        Route::get('/cart', [PublicCartController::class, 'show']);
        Route::post('/cart/items', [PublicCartController::class, 'addOrUpdateItem']);
        Route::post('/cart/items/add', [PublicCartController::class, 'addItemIncrement']);
        Route::patch('/cart/items/{item}', [PublicCartController::class, 'updateItem']);
        Route::delete('/cart/items/{item}', [PublicCartController::class, 'removeItem']);
        Route::post('/cart/reset', [PublicCartController::class, 'reset']);
        Route::post('/cart/reward-items/{item}/cancel', [PublicCartController::class, 'cancelRewardItem']);

        Route::get('/wishlist', [PublicWishlistController::class, 'index']);
        Route::post('/wishlist/toggle', [PublicWishlistController::class, 'toggle']);
    });

    Route::post('/cart/merge', [PublicCartController::class, 'merge'])
        ->middleware(['api.session', 'auth:customer,sanctum']);
    Route::post('/wishlist/merge', [PublicWishlistController::class, 'merge'])
        ->middleware(['api.session', 'auth:customer,sanctum']);

    Route::middleware(['api.session', 'auth:customer,sanctum'])->group(function () {

        Route::get('/account/overview', [PublicAccountController::class, 'overview']);
        Route::get('/customer/wallet', [PublicCustomerWalletController::class, 'show']);
        Route::get('/customer/wallet/transactions', [PublicCustomerWalletController::class, 'transactions']);
        Route::get('/customer/wallet/payment-gateways', [PublicCustomerWalletController::class, 'gateways']);
        Route::post('/customer/wallet/topups', [PublicCustomerWalletController::class, 'topup']);
        Route::get('/customer/wallet/topups/{topup}', [PublicCustomerWalletController::class, 'topupShow']);
        Route::post('/customer/wallet/topups/{topup}/pay', [PublicCustomerWalletController::class, 'pay']);
        Route::post('/customer/wallet/topups/{topup}/cancel', [PublicCustomerWalletController::class, 'cancel']);
        Route::post('/customer/wallet/topups/{topup}/payment-proof', [PublicCustomerWalletController::class, 'uploadProof']);

        // Order History
        Route::get('/bookings', [\App\Http\Controllers\Booking\MyBookingController::class, 'index']);

        Route::get('/orders', [PublicOrderHistoryController::class, 'index']); // NEW ENHANCEMENT — ecommerce-shop-query-v1 (coverImage thumbs)
        Route::get('/orders/{id}', [PublicOrderHistoryController::class, 
        'showById']);
        Route::post('/orders/{order}/cancel', [PublicOrderHistoryController::class, 'cancel']);
        Route::post('/orders/{order}/pay', [PublicOrderHistoryController::class, 'pay']);
        Route::get('/orders/{order}/invoice', [PublicOrderHistoryController::class, 'invoice']);
        Route::post('/orders/{order}/complete', [PublicOrderHistoryController::class, 'complete']);

        Route::post('/returns', [PublicReturnController::class, 'store']);
        Route::post('/orders/{order}/returns', [PublicReturnController::class, 'store']);
        // NEW ENHANCEMENT — orders-shop-returns-query-v2 (snapshot-only list items; no live product/images join)
        Route::get('/returns', [PublicReturnController::class, 'index']);
        // END NEW ENHANCEMENT
        // END NEW ENHANCEMENT
        Route::get('/returns/{returnRequest}', [PublicReturnController::class, 'show']);
        Route::post('/returns/{returnRequest}/tracking', [PublicReturnController::class, 'submitTracking']);

        Route::get('/loyalty/summary', [PublicLoyaltyController::class, 'summary']);
        Route::get('/loyalty/history', [PublicLoyaltyController::class, 'history']);
        Route::post('/loyalty/redeem', [PublicLoyaltyController::class, 'redeem']);

        Route::get('/vouchers', [PublicVoucherController::class, 'index']); // NEW ENHANCEMENT — ecommerce-shop-query-v1 (bulk expire)
        Route::get('/vouchers/{voucher}', [PublicVoucherController::class, 'show']);
    });
});

Route::prefix('/public/services')->group(function () {
    Route::get('/menu', [PublicServicesController::class, 'menu']);
    Route::get('/pages/{slug}', [PublicServicesController::class, 'show']);
});


// 🔐 session 登录/登出（给 Next.js 用），需要 Session 但 login 不要 auth
Route::middleware('api.session')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);

    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth:web'); // 已登录才能 logout 会比较合理
});

// 🔑 token 登录（给 Postman / 其他服务用）
Route::post('/login/token', [AuthController::class, 'loginWithToken']);

Route::post('/print-agent/pair', [PrintAgentController::class, 'pair'])->middleware('throttle:10,1');
Route::prefix('/print-agent')->middleware(['auth:sanctum', 'print.device'])->group(function () {
    Route::get('/me', [PrintAgentController::class, 'me'])->middleware('print.device:print-device:connect');
    Route::post('/heartbeat', [PrintAgentController::class, 'heartbeat'])->middleware('print.device:print-device:heartbeat');
    Route::get('/jobs/pending', [PrintAgentController::class, 'pending'])->middleware('print.device:print-device:jobs');
    Route::post('/jobs/claim-next', [PrintAgentController::class, 'claim'])->middleware('print.device:print-device:jobs');
    Route::post('/jobs/{job}/processing', [PrintAgentController::class, 'processing'])->middleware('print.device:print-device:jobs');
    Route::post('/jobs/{job}/succeeded', [PrintAgentController::class, 'succeeded'])->middleware('print.device:print-device:jobs');
    Route::post('/jobs/{job}/failed', [PrintAgentController::class, 'failed'])->middleware('print.device:print-device:jobs');
    Route::post('/token/rotate', [PrintAgentController::class, 'rotate'])->middleware('print.device:print-device:connect');
});

// ✅ 所有需要权限控制的受保护路由，抽成一个 closure
$protectedRoutes = function () {

    Route::get('/print/devices', [PrintDeviceManagementController::class, 'index'])->middleware('permission:print.devices.view');
    Route::post('/print/devices', [PrintDeviceManagementController::class, 'store'])->middleware('permission:print.devices.create');
    Route::post('/print/devices/{device}/pairing-code', [PrintDeviceManagementController::class, 'pairingCode'])->middleware('permission:print.devices.create');
    Route::post('/print/devices/{device}/revoke', [PrintDeviceManagementController::class, 'revoke'])->middleware('permission:print.devices.revoke');
    Route::post('/print/devices/{device}/test-jobs', [PrintDeviceManagementController::class, 'testJob'])->middleware('permission:print.jobs.create-test');
    Route::get('/print/devices/{device}/jobs', [PrintDeviceManagementController::class, 'deviceJobs'])->middleware('permission:print.jobs.view');
    Route::post('/print/jobs/{job}/retry', [PrintDeviceManagementController::class, 'retry'])->middleware('permission:print.jobs.retry');

    Route::get('/profile', [AuthController::class, 'profile']);

    Route::get('/me', [AuthController::class, 'me']);

    // NEW ENHANCEMENT
    // Page: CRM /dashboard (first paint — ecommerce + package analytics + categories)
    Route::get('/admin/dashboard/analytics/overview', DashboardAnalyticsOverviewController::class)
        ->middleware('permission:dashboard.ecommerce_analytics.view|dashboard.package_analytics.view|dashboard.analytics.view');
    // END NEW ENHANCEMENT

    // Page: CRM /dashboard — ecommerce inventory table pagination / search / category filter
    Route::get('/admin/dashboard/analytics/ecommerce', [DashboardAnalyticsController::class, 'ecommerce'])
        ->middleware('permission:dashboard.ecommerce_analytics.view|dashboard.analytics.view');
    // Page: CRM /dashboard — package summary refresh, liability filters, detail drawer
    Route::prefix('/admin/dashboard/analytics/packages')
        ->middleware('permission:dashboard.package_analytics.view|dashboard.analytics.view')
        ->group(function () {
            Route::get('/summary', [PackageDashboardAnalyticsController::class, 'summary']);
            Route::get('/filter-options', [PackageDashboardAnalyticsController::class, 'filterOptions']);
            Route::get('/customer-packages', [PackageDashboardAnalyticsController::class, 'customerPackages']);
            Route::get('/sales', [PackageDashboardAnalyticsController::class, 'sales']);
            Route::get('/redemptions', [PackageDashboardAnalyticsController::class, 'redemptions']);
            Route::get('/customer-packages/{id}', [PackageDashboardAnalyticsController::class, 'customerPackageDetail']);
        });

    // Activity Logs
    // NEW ENHANCEMENT — activity-logs-landing-page-query-v1 (sargable dates, slim select, page-1 facets, indexes)
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])
        ->middleware('permission:activity-logs.view');
    Route::get('/activity-logs/{id}', [ActivityLogController::class, 'show'])
        ->middleware('permission:activity-logs.view')
        ->whereNumber('id');
    // END NEW ENHANCEMENT
    // NEW ENHANCEMENT — appt-activity-logs-csp-query-v1 (model_type+created_at indexes, slim appointment list select)
    Route::get('/admin/appointment-activity-logs', [ActivityLogController::class, 'appointmentIndex'])
        ->middleware('permission:appointment_activity_logs.view');
    // END NEW ENHANCEMENT

    Route::get('/admin/daily-bookings', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'daily'])
        ->middleware('permission:booking.appointments.view|pos.checkout');

    Route::get('/admin/bookings/{booking}/service-photos', [\App\Http\Controllers\Admin\Booking\ServicePhotoController::class, 'index'])
        ->middleware('permission:booking.appointments.view|pos.checkout|pos.appointments.manage|ecommerce.daily-sales-reports.view');
    Route::post('/admin/bookings/{booking}/service-photos', [\App\Http\Controllers\Admin\Booking\ServicePhotoController::class, 'store'])
        ->middleware('permission:booking.appointments.update_status|pos.checkout|pos.appointments.manage|ecommerce.daily-sales-reports.view');
    Route::delete('/admin/bookings/{booking}/service-photos/{photo}', [\App\Http\Controllers\Admin\Booking\ServicePhotoController::class, 'destroy'])
        ->middleware('permission:booking.appointments.update_status|pos.checkout|pos.appointments.manage|ecommerce.daily-sales-reports.view');

    Route::get('/me/store-locations', MeStoreLocationController::class);

    // Admins (users)
    // NEW ENHANCEMENT
    // Page: CRM /admins (first paint — admins list + slim roles for filters/create)
    Route::get('/admins/overview', [AdminManagementQueryEnhancementController::class, 'adminsOverview'])
        ->middleware('permission:users.view');
    // Page: CRM /admins — pagination + server-side filters
    Route::get('/admins/query', [AdminManagementQueryEnhancementController::class, 'admins'])
        ->middleware('permission:users.view');
    // Page: CRM /roles (first paint — slim roles, permissions_count only)
    Route::get('/roles/overview', [AdminManagementQueryEnhancementController::class, 'rolesOverview'])
        ->middleware('permission:roles.view');
    // Page: CRM /roles — pagination / name / active (slim)
    Route::get('/roles/query', [AdminManagementQueryEnhancementController::class, 'roles'])
        ->middleware('permission:roles.view');
    // Page: CRM /permission (first paint — permissions + groups dropdown)
    Route::get('/permissions/overview', [AdminManagementQueryEnhancementController::class, 'permissionsOverview'])
        ->middleware('permission:permissions.view');
    // Page: CRM /permission — pagination / filters (honors group_id)
    Route::get('/permissions/query', [AdminManagementQueryEnhancementController::class, 'permissions'])
        ->middleware('permission:permissions.view');
    // Page: CRM /roles create/edit — slim delegatable catalog
    Route::get('/permissions/delegatable/query', [AdminManagementQueryEnhancementController::class, 'delegatable'])
        ->middleware('permission:roles.view');
    // Page: CRM /permission-groups — list without nested permissions by default
    Route::get('/permission-groups/query', [AdminManagementQueryEnhancementController::class, 'permissionGroups'])
        ->middleware('permission:permission-groups.view');

    // Mutation enhancement (create / edit / delete / move) — admin-management-mutation-v1
    Route::post('/admins/query', [AdminManagementMutationEnhancementController::class, 'adminStore'])
        ->middleware('permission:users.create');
    Route::get('/admins/{admin}/query', [AdminManagementMutationEnhancementController::class, 'adminShow'])
        ->middleware('permission:users.view');
    Route::put('/admins/{admin}/query', [AdminManagementMutationEnhancementController::class, 'adminUpdate'])
        ->middleware('permission:users.update');
    Route::delete('/admins/{admin}/query', [AdminManagementMutationEnhancementController::class, 'adminDestroy'])
        ->middleware('permission:users.delete');

    Route::post('/roles/query', [AdminManagementMutationEnhancementController::class, 'roleStore'])
        ->middleware('permission:roles.create');
    Route::get('/roles/{role}/edit/query', [AdminManagementMutationEnhancementController::class, 'roleEdit'])
        ->middleware('permission:roles.update');
    Route::put('/roles/{role}/query', [AdminManagementMutationEnhancementController::class, 'roleUpdate'])
        ->middleware('permission:roles.update');
    Route::delete('/roles/{role}/query', [AdminManagementMutationEnhancementController::class, 'roleDestroy'])
        ->middleware('permission:roles.delete');

    Route::post('/permission-groups/{group}/move-up/query', [AdminManagementMutationEnhancementController::class, 'permissionGroupMoveUp'])
        ->middleware('permission:permission-groups.update');
    Route::post('/permission-groups/{group}/move-down/query', [AdminManagementMutationEnhancementController::class, 'permissionGroupMoveDown'])
        ->middleware('permission:permission-groups.update');
    // END NEW ENHANCEMENT

    // OLD QUERY
    Route::get('/admins', [AdminController::class, 'index'])
        ->middleware('permission:users.view');

    // OLD QUERY
    Route::post('/admins', [AdminController::class, 'store'])
        ->middleware('permission:users.create');

    // OLD QUERY
    Route::get('/admins/{admin}', [AdminController::class, 'show'])
        ->middleware('permission:users.view');

    // OLD QUERY
    Route::put('/admins/{admin}', [AdminController::class, 'update'])
        ->middleware('permission:users.update');

    // OLD QUERY
    Route::delete('/admins/{admin}', [AdminController::class, 'destroy'])
        ->middleware('permission:users.delete');

    // Roles
    // Route::get('/roles/all', [RoleController::class, 'indexAll'])
    //     ->middleware('permission:roles.view-all');

    // OLD QUERY
    Route::get('/roles', [RoleController::class, 'index'])
        ->middleware('permission:roles.view');

    // OLD QUERY
    Route::post('/roles', [RoleController::class, 'store'])
        ->middleware('permission:roles.create');

    Route::get('/roles/{role}', [RoleController::class, 'show'])
        ->middleware('permission:roles.view');

    // OLD QUERY
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])
        ->middleware('permission:roles.update');

    // OLD QUERY
    Route::put('/roles/{role}', [RoleController::class, 'update'])
        ->middleware('permission:roles.update');

    // OLD QUERY
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])
        ->middleware('permission:roles.delete');

    // Permissions
    // OLD QUERY
    Route::get('/permissions/delegatable', [PermissionController::class, 'delegatable'])
        ->middleware('permission:roles.view');

    // OLD QUERY
    Route::get('/permissions', [PermissionController::class, 'index'])
        ->middleware('permission:permissions.view');

    Route::post('/permissions', [PermissionController::class, 'store'])
        ->middleware('permission:permissions.create');

    Route::get('/permissions/{permission}', [PermissionController::class, 'show'])
        ->middleware('permission:permissions.view');

    Route::put('/permissions/{permission}', [PermissionController::class, 'update'])
        ->middleware('permission:permissions.update');

    Route::delete('/permissions/{permission}', [PermissionController::class, 'destroy'])
        ->middleware('permission:permissions.delete');

    // Permission Groups
    // OLD QUERY
    Route::get('/permission-groups', [PermissionGroupController::class, 'index'])
        ->middleware('permission:permission-groups.view');

    Route::post('/permission-groups', [PermissionGroupController::class, 'store'])
        ->middleware('permission:permission-groups.create');

    Route::get('/permission-groups/{group}', [PermissionGroupController::class, 'show'])
        ->middleware('permission:permission-groups.view');

    Route::put('/permission-groups/{group}', [PermissionGroupController::class, 'update'])
        ->middleware('permission:permission-groups.update');

    Route::delete('/permission-groups/{group}', [PermissionGroupController::class, 'destroy'])
        ->middleware('permission:permission-groups.delete');

    // OLD QUERY
    Route::post('/permission-groups/{group}/move-up', [PermissionGroupController::class, 'moveUp'])
        ->middleware('permission:permission-groups.update');

    // OLD QUERY
    Route::post('/permission-groups/{group}/move-down', [PermissionGroupController::class, 'moveDown'])
        ->middleware('permission:permission-groups.update');

    // Expense management
    // NEW ENHANCEMENT
    // Page: CRM /expenses (first paint — list + active categories dropdown)
    Route::get('/expenses/overview', [ExpenseQueryEnhancementController::class, 'overview'])
        ->middleware('permission:expenses.view');
    // Page: CRM /expenses — pagination / month / category filter after first paint
    Route::get('/expenses/query', [ExpenseQueryEnhancementController::class, 'expenses'])
        ->middleware('permission:expenses.view');
    // Page: CRM /expense-categories — paginated list (with expenses_count)
    Route::get('/expense-categories/query', [ExpenseQueryEnhancementController::class, 'categories'])
        ->middleware('permission:expense_categories.view|expenses.create|expenses.update');
    // END NEW ENHANCEMENT

    // OLD QUERY — legacy list endpoints (kept for compatibility; CRM reads use /query + /overview)
    Route::get('/expense-categories', [ExpenseCategoryController::class, 'index'])->middleware('permission:expense_categories.view|expenses.create|expenses.update');
    Route::post('/expense-categories', [ExpenseCategoryController::class, 'store'])->middleware('permission:expense_categories.create');
    Route::put('/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'update'])->middleware('permission:expense_categories.update');
    Route::post('/expense-categories/{expenseCategory}/move-up', [ExpenseCategoryController::class, 'moveUp'])->middleware('permission:expense_categories.update');
    Route::post('/expense-categories/{expenseCategory}/move-down', [ExpenseCategoryController::class, 'moveDown'])->middleware('permission:expense_categories.update');
    Route::delete('/expense-categories/{expenseCategory}', [ExpenseCategoryController::class, 'destroy'])->middleware('permission:expense_categories.delete');
    Route::get('/expenses/export', [ExpenseController::class, 'export'])->middleware('permission:expenses.export');
    // OLD QUERY
    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('permission:expenses.view');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware('permission:expenses.create');
    Route::get('/expenses/{expense}', [ExpenseController::class, 'show'])->middleware('permission:expenses.view');
    Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.update');
    Route::post('/expenses/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.update');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->middleware('permission:expenses.delete');

    // NEW ENHANCEMENT — customers-query-v1 (batched list aggregates + indexes)
    Route::get('/customers', [CustomerController::class, 'index'])
        ->middleware('permission:customers.view|customers.create|pos.checkout|pos.appointments.manage');
    // END NEW ENHANCEMENT

    // NEW ENHANCEMENT — appt-activity-logs-csp-query-v1 (slim customer dropdown for CSP page)
    Route::get('/customers/options/query', [CustomerController::class, 'options'])
        ->middleware('permission:customers.view|customers.create|pos.checkout|pos.appointments.manage|customer-service-packages.view');
    // END NEW ENHANCEMENT

    Route::get('/customers/export', [CustomerController::class, 'exportCsv'])
        ->middleware('permission:customers.view');

    Route::post('/customers/import', [CustomerController::class, 'importCsv'])
        ->middleware('permission:customers.create');

    Route::post('/customers', [CustomerController::class, 'store'])
        ->middleware('permission:customers.create');

    Route::get('/customers/{customer}/history', [CustomerController::class, 'history'])
        ->middleware('permission:customers.view');
    Route::get('/admin/customer-wallet/topups/pending', [AdminCustomerWalletController::class, 'pendingTopups'])
        ->middleware('permission:customer_wallet.view_transactions|customer_wallet.verify_topup');
    Route::get('/admin/customer-wallet/topups/{topup}', [AdminCustomerWalletController::class, 'pendingTopupShow'])
        ->middleware('permission:customer_wallet.verify_topup');
    Route::post('/admin/customer-wallet/topups/{topup}/approve', [AdminCustomerWalletController::class, 'approvePendingTopup'])
        ->middleware('permission:customer_wallet.verify_topup');
    Route::post('/admin/customer-wallet/topups/{topup}/reject', [AdminCustomerWalletController::class, 'rejectPendingTopup'])
        ->middleware('permission:customer_wallet.verify_topup');
    Route::get('/admin/customers/{customer}/wallet', [AdminCustomerWalletController::class, 'show'])
        ->middleware('permission:customer_wallet.view');
    Route::get('/admin/customers/{customer}/wallet/transactions', [AdminCustomerWalletController::class, 'transactions'])
        ->middleware('permission:customer_wallet.view_transactions');
    Route::get('/admin/customers/{customer}/wallet/transactions/{transaction}', [AdminCustomerWalletController::class, 'transactionDetail'])
        ->middleware('permission:customer_wallet.view_transactions');
    Route::post('/admin/customers/{customer}/wallet/adjustments', [AdminCustomerWalletController::class, 'adjust'])
        ->middleware('permission:customer_wallet.adjust');
    Route::post('/admin/customers/{customer}/wallet/transactions/{transaction}/approve', [AdminCustomerWalletController::class, 'approveTopup'])
        ->middleware('permission:customer_wallet.adjust|customer_wallet.verify_topup');
    Route::post('/admin/customers/{customer}/wallet/transactions/{transaction}/reject', [AdminCustomerWalletController::class, 'rejectTopup'])
        ->middleware('permission:customer_wallet.adjust|customer_wallet.verify_topup');
    Route::post('/admin/customers/{customer}/wallet/transactions/{transaction}/reverse', [AdminCustomerWalletController::class, 'reverse'])
        ->middleware('permission:customer_wallet.reverse_transaction');

    Route::get('/customers/{customer}', [CustomerController::class, 'show'])
        ->middleware('permission:customers.view');

    Route::put('/customers/{customer}', [CustomerController::class, 'update'])
        ->middleware('permission:customers.update');
    Route::patch('/customers/{customer}/deposit-waiver', [CustomerController::class, 'toggleDepositWaiver'])
        ->middleware('permission:customers.update');
    Route::patch('/customers/{customer}/points-adjustment', [CustomerController::class, 'adjustPoints'])
        ->middleware('permission:customers.update');
    Route::get('/customer-deposit-waiver-logs', [CustomerDepositWaiverLogController::class, 'index'])
        ->middleware('permission:customers.deposit_waiver_logs.view');
    Route::get('/customer-points-adjustment-logs', [CustomerPointsAdjustmentLogController::class, 'index'])
        ->middleware('permission:customers.points_adjustment_logs.view');

    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])
        ->middleware('permission:customers.delete');

    Route::post('/customers/{customer}/verify-email', [CustomerController::class, 'verifyEmail'])
        ->middleware('permission:customers.verify');

    Route::get('/customer-types', [CustomerTypeController::class, 'index'])
        ->middleware('permission:customers.view|customers.create|customers.update|pos.checkout');

    Route::post('/customer-types', [CustomerTypeController::class, 'store'])
        ->middleware('permission:customers.create');

    Route::get('/customer-types/{customerType}', [CustomerTypeController::class, 'show'])
        ->middleware('permission:customers.view');

    Route::put('/customer-types/{customerType}', [CustomerTypeController::class, 'update'])
        ->middleware('permission:customers.update');

    Route::delete('/customer-types/{customerType}', [CustomerTypeController::class, 'destroy'])
        ->middleware('permission:customers.delete');


    Route::get('/service-packages', [ServicePackageController::class, 'index']) // NEW ENHANCEMENT — booking-packages-schedules-crm-query-v1 (list slim)
        ->middleware('permission:service-packages.view|pos.checkout');
    Route::get('/service-packages/export', [ServicePackageController::class, 'exportCsv'])
        ->middleware('permission:service-packages.view');
    Route::post('/service-packages/import', [ServicePackageController::class, 'importCsv'])
        ->middleware('permission:service-packages.create|service-packages.update');
    Route::post('/service-packages', [ServicePackageController::class, 'store'])
        ->middleware('permission:service-packages.create');
    Route::get('/service-packages/{id}', [ServicePackageController::class, 'show'])
        ->middleware('permission:service-packages.view');
    Route::put('/service-packages/{id}', [ServicePackageController::class, 'update'])
        ->middleware('permission:service-packages.update');
    Route::delete('/service-packages/{id}', [ServicePackageController::class, 'destroy'])
        ->middleware('permission:service-packages.delete');

    Route::get('/customers/{id}/service-packages', [CustomerServicePackageController::class, 'index'])
        ->middleware('permission:customer-service-packages.view');
    // NEW ENHANCEMENT — appt-activity-logs-csp-query-v1 (slim relations, balances join fold, paginated usages)
    Route::get('/customers/{id}/service-package-balances', [CustomerServicePackageController::class, 'balances'])
        ->middleware('permission:customer-service-packages.view');
    Route::get('/customers/{id}/service-package-usages', [CustomerServicePackageController::class, 'usages'])
        ->middleware('permission:customer-service-packages.view');
    // END NEW ENHANCEMENT
    Route::get('/customers/{id}/service-package-available-for/{serviceId}', [CustomerServicePackageController::class, 'availableFor'])
        ->middleware('permission:customer-service-packages.view|pos.checkout');
    Route::post('/service-packages/redeem', [ServicePackageRedeemController::class, 'redeem'])
        ->middleware('permission:customer-service-packages.update|pos.checkout');

    // Staffs
    // NEW ENHANCEMENT — staff-consumables + booking-ecommerce-commissions-query-v1 + leave-pages-query-v1
    //   + booking-packages-schedules-crm-query-v1 (staff-schedules Create/Edit/filter)
    // Pages: CRM /logs/staff-consumables, /booking/commissions, /ecommerce/commissions,
    //        /booking/leave-requests, /booking/leave-logs, /booking/staff-schedules — slim staff dropdown (id, name)
    // leave-pages-query-v1: also booking.schedules.view | booking.leave.logs.view;
    //   include_inactive + require_store_location flags match leave-balances staff set
    Route::get('/staffs/options/query', [StaffController::class, 'options'])
        ->middleware('permission:staff.view|pos.checkout|pos.appointments.manage|pos.staff_consumables.view_logs|booking.commissions.view|booking.commissions.override|ecommerce.reports.sales.view|booking.schedules.view|booking.schedules.create|booking.schedules.update|booking.leave.logs.view');
    // END NEW ENHANCEMENT

    // OLD QUERY
    Route::get('/staffs', [StaffController::class, 'index'])
        ->middleware('permission:staff.view|pos.checkout|pos.appointments.manage');
    Route::get('/staffs/export', [StaffController::class, 'exportCsv'])
        ->middleware('permission:staff.view');
    Route::post('/staffs/import', [StaffController::class, 'importCsv'])
        ->middleware('permission:staff.create|staff.update');

    Route::post('/staffs', [StaffController::class, 'store'])
        ->middleware('permission:staff.create');

    Route::get('/staffs/{staff}', [StaffController::class, 'show'])
        ->middleware('permission:staff.view');

    Route::put('/staffs/{staff}', [StaffController::class, 'update'])
        ->middleware('permission:staff.update');

    Route::delete('/staffs/{staff}', [StaffController::class, 'destroy'])
        ->middleware('permission:staff.delete');

    Route::get('/admin/staff-consumables/my-history', [PosController::class, 'myStaffConsumableClaims']);
    Route::get('/admin/staff-consumables/my-claims', [PosController::class, 'myStaffConsumableClaims'])
        ->middleware('permission:pos.staff_consumables.access');
    // NEW ENHANCEMENT — leave-history-myleave-consumable-logs-query-v1
    // Pages: CRM /staff-consumables/history, /logs/staff-consumables (+ my-leave routes below)
    // Fold branch into claim whereHas; one summary aggregate + LengthAwarePaginator; search groups unchanged semantically
    Route::get('/admin/staff-consumables/logs', [PosController::class, 'adminStaffConsumableLogs'])
        ->middleware('permission:pos.staff_consumables.view_logs');
    // END NEW ENHANCEMENT
    Route::get('/admin/staff-consumables/catalog', [PosController::class, 'staffConsumableProducts'])
        ->middleware('permission:pos.staff_consumables.access');
    Route::post('/admin/staff-consumables/checkout', [PosController::class, 'staffConsumableCheckout'])
        ->middleware('permission:pos.staff_consumables.checkout');
    Route::get('/admin/staffs/{staff}/consumable-claims', [PosController::class, 'staffConsumableClaims'])
        ->middleware('permission:pos.staff_consumables.view_logs');

    Route::prefix('pos/staff-consumables')->group(function () {
        Route::get('/products', [PosController::class, 'staffConsumableProducts'])
            ->middleware('permission:pos.staff_consumables.access');
        Route::get('/history', [PosController::class, 'staffConsumableHistory'])
            ->middleware('permission:pos.staff_consumables.view_logs');
        Route::post('/checkout', [PosController::class, 'staffConsumableCheckout'])
            ->middleware('permission:pos.staff_consumables.checkout');
    });

    Route::prefix('pos')->middleware('permission:pos.checkout|pos.appointments.manage')->group(function () {
        Route::get('/payment-methods', [PosPaymentMethodController::class, 'show']);
        Route::get('/cash-shifts/current', [PosCashShiftController::class, 'current'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::post('/cash-shifts/open', [PosCashShiftController::class, 'open'])
            ->middleware('permission:pos.checkout');
        Route::post('/cash-shifts/close', [PosCashShiftController::class, 'close'])
            ->middleware('permission:pos.checkout');
        Route::get('/members/search', [PosController::class, 'memberSearch']);
        Route::get('/members/{memberId}', [PosController::class, 'memberDetail']);
        Route::get('/members/{memberId}/vouchers', [PosController::class, 'memberVouchers']);
        Route::get('/products/search', [PosController::class, 'productSearch']);
        Route::get('/products/catalog', [PosController::class, 'productCatalog']);
        Route::get('/booking-products/search', [PosController::class, 'bookingProductSearch']);
        Route::get('/services/search', [PosController::class, 'serviceSearch']);
        Route::get('/service-packages/search', [PosController::class, 'packageSearch']);
        Route::get('/appointments', [PosController::class, 'appointmentSearch']);
        // NEW ENHANCEMENT — pos-appointments-query-v2 (calendar feed + Request Center summary counts)
        Route::get('/appointments/calendar', [PosController::class, 'appointmentCalendar']);
        Route::get('/requests/summary', [PosController::class, 'posRequestsSummary']);
        // END NEW ENHANCEMENT
        Route::post('/appointments', [PosController::class, 'createAppointment']);
        Route::get('/availability/pooled', [PosController::class, 'availabilityPooled']);
        Route::get('/availability/check', [PosController::class, 'availabilityCheck']);
        Route::get('/cancellation-requests', [PosController::class, 'posCancellationRequestsIndex']);
        Route::post('/cancellation-requests/{id}/approve', [PosController::class, 'posCancellationRequestApprove'])
            ->middleware('permission:booking.appointments.update_status|pos.appointments.manage');
        Route::post('/cancellation-requests/{id}/reject', [PosController::class, 'posCancellationRequestReject'])
            ->middleware('permission:booking.appointments.update_status|pos.appointments.manage');
        Route::get('/appointments/{id}', [PosController::class, 'appointmentDetail']);
        Route::post('/appointments/{id}/status', [PosController::class, 'updateAppointmentStatus']);
        Route::post('/appointments/{id}/approve-hold', [PosController::class, 'approveHoldAppointment']);
        Route::post('/appointments/{id}/cancel-hold', [PosController::class, 'cancelHoldAppointment']);
        Route::post('/appointments/{id}/reject-hold-payment-proof', [PosController::class, 'rejectHoldPaymentProof']);
        Route::post('/appointments/{id}/collect-payment', [PosController::class, 'collectAppointmentPayment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::post('/appointments/{id}/finalize-zero-settlement', [PosController::class, 'finalizeAppointmentZeroSettlement'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::post('/appointments/{id}/edit-settlement', [PosController::class, 'editAppointmentSettlement'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::post('/appointments/{id}/deposits', [PosController::class, 'addAppointmentDeposit'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::patch('/appointments/{id}/deposits/{orderItemId}', [PosController::class, 'editAppointmentDepositTransaction'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::post('/appointments/{id}/refunds', [PosController::class, 'addAppointmentRefund'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::patch('/appointments/{id}/refunds/{refundId}', [PosController::class, 'editAppointmentRefundTransaction'])
            ->middleware('permission:pos.checkout|pos.appointments.manage');
        Route::put('/refunds/{id}/void', [PosController::class, 'voidAppointmentRefund'])
            ->middleware('permission:pos.checkout|pos.appointments.manage|ecommerce.orders.update');
        Route::get('/refunds/{id}/receipt', [PosController::class, 'refundReceipt'])
            ->middleware('permission:pos.checkout|pos.appointments.manage|ecommerce.daily-sales-reports.view');
        Route::get('/payment-links/pending-review', [PosAppointmentPaymentLinkController::class, 'pendingReview']);
        Route::get('/appointments/{id}/payment-links', [PosAppointmentPaymentLinkController::class, 'index']);
        Route::post('/appointments/{id}/payment-links', [PosAppointmentPaymentLinkController::class, 'store']);
        Route::post('/appointments/{id}/payment-links/{linkId}/cancel', [PosAppointmentPaymentLinkController::class, 'cancel']);
        Route::post('/appointments/{id}/payment-links/{linkId}/approve', [PosAppointmentPaymentLinkController::class, 'approveManual']);
        Route::post('/appointments/{id}/payment-links/{linkId}/reject-proof', [PosAppointmentPaymentLinkController::class, 'rejectProof']);
        Route::get('/services/{serviceId}/addon-options', [PosController::class, 'getServiceAddonOptions']);
        Route::post('/appointments/{id}/apply-package', [PosController::class, 'applyPackageToAppointment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::post('/appointments/{id}/release-package', [PosController::class, 'releasePackageForAppointment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::get('/appointments/{id}/eligible-packages', [PosController::class, 'eligiblePackagesForAppointment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout|pos.appointments.manage');
        Route::post('/appointments/{id}/batch-apply-packages', [PosController::class, 'batchApplyPackagesToAppointment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::post('/appointments/{id}/batch-release-packages', [PosController::class, 'batchReleasePackagesForAppointment'])
            ->middleware('permission:pos.checkout|pos.appointments.checkout');
        Route::post('/appointments/{id}/mark-completed', [PosController::class, 'markAppointmentCompleted']);
        Route::post('/appointments/{id}/reschedule', [PosController::class, 'rescheduleAppointment']);
        Route::post('/appointments/{id}/send-confirmation-email', [PosController::class, 'sendBookingConfirmationEmail'])
            ->middleware('throttle:6,1');
        Route::middleware('permission:pos.checkout')->group(function () {
            Route::get('/cart', [PosController::class, 'cart']);
            Route::post('/book-service', [PosController::class, 'bookService']);
            Route::post('/cart/add-by-barcode', [PosController::class, 'addByBarcode']);
            Route::post('/cart/add-by-variant', [PosController::class, 'addByVariant']);
            Route::post('/cart/add-booking-product', [PosController::class, 'addBookingProduct']);
            Route::post('/cart/add-package', [PosController::class, 'addPackageToCart']);
            Route::post('/cart/add-appointment-settlement', [PosController::class, 'addAppointmentSettlementToCart']);
            Route::delete('/cart/appointment-settlements/{itemId}', [PosController::class, 'removeAppointmentSettlementCartItem']);
            Route::patch('/cart/package-items/{itemId}', [PosController::class, 'updatePackageCartItem']);
            Route::delete('/cart/package-items/{itemId}', [PosController::class, 'removePackageCartItem']);
            Route::post('/cart/add-service', [PosController::class, 'addService']);
            Route::post('/cart/sync-customer-context', [PosController::class, 'syncCustomerContext']);
            Route::post('/packages/purchase', [PosController::class, 'purchasePackage']);
            Route::post('/cart/voucher/apply', [PosController::class, 'applyVoucher']);
            Route::delete('/cart/voucher', [PosController::class, 'removeVoucher']);
            Route::patch('/cart/items/{itemId}', [PosController::class, 'updateCartItem']);
            Route::patch('/cart/items/{itemId}/discount', [PosController::class, 'updateCartItemDiscount']);
            Route::patch('/cart/items/{itemId}/price', [PosController::class, 'updateCartItemPrice']);
            Route::patch('/cart/items/{itemId}/booking-product-options/{optionId}/discount', [PosController::class, 'updateBookingProductOptionDiscount']);
            Route::patch('/cart/items/{itemId}/booking-product-options/{optionId}/price', [PosController::class, 'updateBookingProductOptionPrice']);
            Route::patch('/cart/package-items/{itemId}/discount', [PosController::class, 'updatePackageCartItemDiscount']);
            Route::patch('/cart/package-items/{itemId}/price', [PosController::class, 'updatePackageCartItemPrice']);
            Route::patch('/cart/appointment-settlements/{itemId}/discount', [PosController::class, 'updateAppointmentSettlementCartItemDiscount']);
            Route::patch('/cart/appointment-settlements/{itemId}/price', [PosController::class, 'updateAppointmentSettlementCartItemPrice']);
            Route::delete('/cart/items/{itemId}', [PosController::class, 'removeCartItem']);
            Route::delete('/cart/service-items/{itemId}', [PosController::class, 'removeServiceCartItem']);
            Route::patch('/cart/service-items/{itemId}/price', [PosController::class, 'updateServiceCartItemPrice']);
            Route::post('/cart/service-items/{itemId}/release-package-claim', [PosController::class, 'releaseServiceItemPackageClaim']);
            Route::get('/cart/service-items/{itemId}/eligible-packages', [PosController::class, 'eligiblePackagesForServiceCartItem']);
            Route::post('/cart/service-items/{itemId}/batch-apply-packages', [PosController::class, 'batchApplyPackagesToServiceCartItem']);
            Route::post('/cart/service-items/{itemId}/batch-release-packages', [PosController::class, 'batchReleasePackagesForServiceCartItem']);
            Route::post('/checkout', [PosController::class, 'checkout']);
        });
    });

    Route::prefix('pos/settings')->group(function () {
        Route::get('/payment-methods', [PosPaymentMethodController::class, 'show'])
            ->middleware('permission:pos.payment-method-settings.view');
        Route::put('/payment-methods', [PosPaymentMethodController::class, 'update'])
            ->middleware('permission:pos.payment-method-settings.update');
    });

    Route::post('/orders/{orderId}/send-receipt-email', [PosController::class, 'sendReceiptEmail'])
        ->middleware(['permission:pos.checkout|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.view', 'throttle:6,1']);

    Route::post('/admin/products/stock-movements/{id}/revoke', [ProductStockMovementController::class, 'revoke'])
        ->middleware('permission:ecommerce.products.update');

    // NEW ENHANCEMENT — wishlist-product-profit-query-v1 (orders-first join, drawer-only details, indexes)
    Route::get('/admin/reports/product-profit', [ProductProfitReportController::class, 'index'])
        ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');
    // END NEW ENHANCEMENT

    // NEW ENHANCEMENT — profit-loss-cash-shifts-query-v1
    // Page: CRM /reports/profit-loss — already year aggregates; no query rewrite required
    Route::get('/admin/reports/profit-loss', [ProfitLossReportController::class, 'index'])
        ->middleware('permission:ecommerce.reports.profit-loss.view');
    // END NEW ENHANCEMENT

    Route::get('/admin/reports/sales-summary', [SalesChannelReportController::class, 'salesSummary'])
        ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

    Route::get('/admin/reports/sales/{orderId}/details', [SalesChannelReportController::class, 'details'])
        ->whereNumber('orderId')
        ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');

    // Ecommerce Admin APIs
    Route::prefix('ecommerce')->group(function () {
        // Categories
        // OLD QUERY — kept for POS / legacy
        Route::get('/categories', [CategoryController::class, 'index'])
            ->middleware('permission:ecommerce.categories.view|pos.checkout');

        // NEW ENHANCEMENT — products-categories-query-v1
        Route::get('/categories/query', [CategoryController::class, 'queryIndex'])
            ->middleware('permission:ecommerce.categories.view');
        Route::get('/categories/options/query', [CategoryController::class, 'optionsQuery'])
            ->middleware('permission:ecommerce.categories.view|ecommerce.products.view|ecommerce.products.create|ecommerce.products.update|pos.checkout');
        // END NEW ENHANCEMENT

        Route::get('/categories/export', [CategoryController::class, 'exportCsv'])
            ->middleware('permission:ecommerce.categories.view');

        Route::post('/categories/import', [CategoryController::class, 'importCsv'])
            ->middleware('permission:ecommerce.categories.create');

        Route::post('/categories', [CategoryController::class, 'store'])
            ->middleware('permission:ecommerce.categories.create');

        Route::get('/categories/{category}', [CategoryController::class, 'show'])
            ->middleware('permission:ecommerce.categories.view');

        Route::put('/categories/bulk', [CategoryController::class, 'bulkUpdate'])
            ->middleware('permission:ecommerce.categories.update');

        Route::put('/categories/{category}', [CategoryController::class, 'update'])
            ->middleware('permission:ecommerce.categories.update');

        // POST for multipart updates: PHP only populates $_FILES on POST, not PUT.
        Route::post('/categories/{category}', [CategoryController::class, 'update'])
            ->middleware('permission:ecommerce.categories.update');

        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
            ->middleware('permission:ecommerce.categories.delete');

        // Products
        // OLD QUERY — full graph (POS / legacy)
        Route::get('/products', [ProductController::class, 'index'])
            ->middleware('permission:ecommerce.products.view|pos.checkout');

        // NEW ENHANCEMENT — products-categories-query-v1 (slim CRM list)
        Route::get('/products/query', [ProductController::class, 'queryIndex'])
            ->middleware('permission:ecommerce.products.view');
        // NEW ENHANCEMENT — vouchers-promotions-query-v1 (dropdown id/name/sku only)
        Route::get('/products/options/query', [ProductController::class, 'optionsQuery'])
            ->middleware('permission:ecommerce.products.view|ecommerce.vouchers.create|ecommerce.vouchers.update|ecommerce.promotions.view|pos.checkout');
        Route::get('/products/{product}/query', [ProductController::class, 'queryShow'])
            ->middleware('permission:ecommerce.products.view|ecommerce.stock-movements-logs.view');
        // END NEW ENHANCEMENT

        Route::get('/products/export', [ProductController::class, 'exportCsv'])
            ->middleware('permission:ecommerce.products.view');

        Route::post('/products/import', [ProductController::class, 'importCsv'])
            ->middleware('permission:ecommerce.products.create');

        Route::post('/products', [ProductController::class, 'store'])
            ->middleware('permission:ecommerce.products.create');

        Route::put('/products/bulk', [ProductController::class, 'bulkUpdate'])
            ->middleware('permission:ecommerce.products.update');

        Route::delete('/products/bulk', [ProductController::class, 'bulkDelete'])
            ->middleware('permission:ecommerce.products.delete');

        Route::get('/products/{product}', [ProductController::class, 'show'])
            ->middleware('permission:ecommerce.products.view|pos.checkout');

        Route::put('/products/{product}', [ProductController::class, 'update'])
            ->middleware('permission:ecommerce.products.update');

        Route::post('/products/{product}/stock-adjustment', [ProductController::class, 'adjustStock'])
            ->middleware('permission:ecommerce.products.update');

        // NEW ENHANCEMENT — products-categories-query-v1b (sargable dates + indexes; FE picker uses /products/query)
        Route::get('/product-stock-movements', [ProductStockMovementController::class, 'index'])
            ->middleware('permission:ecommerce.stock-movements-logs.view');
        // END NEW ENHANCEMENT

        Route::post('/product-stock-movements/{id}/revoke', [ProductStockMovementController::class, 'revoke'])
            ->middleware('permission:ecommerce.products.update');


        Route::delete('/products/{product}', [ProductController::class, 'destroy'])
            ->middleware('permission:ecommerce.products.delete');

        Route::post('/products/{product}/media', [ProductMediaController::class, 'store'])
            ->middleware('permission:ecommerce.products.update');

        Route::delete('/products/{product}/media/{media}', [ProductMediaController::class, 'destroy'])
            ->middleware('permission:ecommerce.products.update')
            ->scopeBindings();

        Route::put('/products/{product}/media/reorder', [ProductMediaController::class, 'reorder'])
            ->middleware('permission:ecommerce.products.update');

        Route::get('/product-variants/{variant}/bundle-items', [ProductVariantBundleItemController::class, 'index'])
            ->middleware('permission:ecommerce.products.update');

        Route::put('/product-variants/{variant}/bundle-items', [ProductVariantBundleItemController::class, 'update'])
            ->middleware('permission:ecommerce.products.update');

        // Shop Menu Items
        // OLD QUERY — full categories graph (kept for legacy / category tools that still need it)
        Route::get('/shop-menu-items', [ShopMenuItemController::class, 'index'])
            ->middleware('permission:ecommerce.shop-menu.view');

        // NEW ENHANCEMENT — catalog-menus-query-v1 (slim list/show, no categories)
        Route::get('/shop-menu-items/query', [ShopMenuItemController::class, 'queryIndex'])
            ->middleware('permission:ecommerce.shop-menu.view');
        Route::get('/shop-menu-items/{shopMenuItem}/query', [ShopMenuItemController::class, 'queryShow'])
            ->middleware('permission:ecommerce.shop-menu.view');
        // END NEW ENHANCEMENT

        Route::get('/shop-menu-items/export', [ShopMenuItemController::class, 'exportCsv'])
            ->middleware('permission:ecommerce.shop-menu.view');

        Route::post('/shop-menu-items/import', [ShopMenuItemController::class, 'importCsv'])
            ->middleware('permission:ecommerce.shop-menu.create');

        Route::post('/shop-menu-items', [ShopMenuItemController::class, 'store'])
            ->middleware('permission:ecommerce.shop-menu.create');

        Route::get('/shop-menu-items/{shopMenuItem}', [ShopMenuItemController::class, 'show'])
            ->middleware('permission:ecommerce.shop-menu.view');

        Route::put('/shop-menu-items/{shopMenuItem}', [ShopMenuItemController::class, 'update'])
            ->middleware('permission:ecommerce.shop-menu.update');

        Route::delete('/shop-menu-items/{shopMenuItem}', [ShopMenuItemController::class, 'destroy'])
            ->middleware('permission:ecommerce.shop-menu.delete');

        Route::post('/shop-menu-items/{shopMenuItem}/move-up', [ShopMenuItemController::class, 'moveUp'])
            ->middleware('permission:ecommerce.shop-menu.update');

        Route::post('/shop-menu-items/{shopMenuItem}/move-down', [ShopMenuItemController::class, 'moveDown'])
            ->middleware('permission:ecommerce.shop-menu.update');

        // Services Menu Items
        // OLD QUERY — full page relation
        Route::get('/services-menu-items', [ServicesMenuItemController::class, 'index'])
            ->middleware('permission:ecommerce.services-menu.view');

        // NEW ENHANCEMENT — catalog-menus-query-v1 (slim list; include_page=1 for services-pages)
        Route::get('/services-menu-items/query', [ServicesMenuItemController::class, 'queryIndex'])
            ->middleware('permission:ecommerce.services-menu.view');
        Route::get('/services-menu-items/{servicesMenuItem}/query', [ServicesMenuItemController::class, 'queryShow'])
            ->middleware('permission:ecommerce.services-menu.view');
        // END NEW ENHANCEMENT

        Route::post('/services-menu-items', [ServicesMenuItemController::class, 'store'])
            ->middleware('permission:ecommerce.services-menu.create');

        Route::get('/services-menu-items/{servicesMenuItem}', [ServicesMenuItemController::class, 'show'])
            ->middleware('permission:ecommerce.services-menu.view');

        Route::put('/services-menu-items/{servicesMenuItem}', [ServicesMenuItemController::class, 'update'])
            ->middleware('permission:ecommerce.services-menu.update');

        Route::delete('/services-menu-items/{servicesMenuItem}', [ServicesMenuItemController::class, 'destroy'])
            ->middleware('permission:ecommerce.services-menu.delete');

        Route::post('/services-menu-items/{servicesMenuItem}/move-up', [ServicesMenuItemController::class, 'moveUp'])
            ->middleware('permission:ecommerce.services-menu.update');

        Route::post('/services-menu-items/{servicesMenuItem}/move-down', [ServicesMenuItemController::class, 'moveDown'])
            ->middleware('permission:ecommerce.services-menu.update');

        // Services Pages
        Route::get('/services-pages', [ServicesPageController::class, 'index'])
            ->middleware('permission:ecommerce.services-pages.view');

        Route::get('/services-pages/preview-config', [ServicesPageController::class, 'previewConfig'])
            ->middleware('permission:ecommerce.services-pages.preview');

        Route::get('/services-pages/{servicesMenuItem}', [ServicesPageController::class, 'show'])
            ->middleware('permission:ecommerce.services-pages.view');

        Route::put('/services-pages/{servicesMenuItem}', [ServicesPageController::class, 'upsert'])
            ->middleware('permission:ecommerce.services-pages.update');

        Route::delete('/services-pages/{servicesMenuItem}', [ServicesPageController::class, 'destroy'])
            ->middleware('permission:ecommerce.services-pages.delete');

        // Store Locations
        // NEW ENHANCEMENT — membership-loyalty-store-query-v1 (cover-only list + shared COUNT + indexes)
        Route::get('/store-locations', [StoreLocationController::class, 'index'])
            ->middleware('permission:ecommerce.stores.view');

        Route::post('/store-locations', [StoreLocationController::class, 'store'])
            ->middleware('permission:ecommerce.stores.create');

        Route::get('/store-locations/{storeLocation}', [StoreLocationController::class, 'show'])
            ->middleware('permission:ecommerce.stores.view');

        Route::put('/store-locations/{storeLocation}', [StoreLocationController::class, 'update'])
            ->middleware('permission:ecommerce.stores.update');

        Route::delete('/store-locations/{storeLocation}', [StoreLocationController::class, 'destroy'])
            ->middleware('permission:ecommerce.stores.delete');

        Route::post('/store-locations/{storeLocation}/move-up', [StoreLocationController::class, 'moveUp'])
            ->middleware('permission:ecommerce.stores.update');

        Route::post('/store-locations/{storeLocation}/move-down', [StoreLocationController::class, 'moveDown'])
            ->middleware('permission:ecommerce.stores.update');
        // END NEW ENHANCEMENT

        // Bank Accounts Admin
        Route::get('/bank-accounts', [BankAccountController::class, 'index'])
            ->middleware('permission:ecommerce.bank-accounts.view');

        Route::post('/bank-accounts', [BankAccountController::class, 'store'])
            ->middleware('permission:ecommerce.bank-accounts.create');

        Route::get('/bank-accounts/{bankAccount}', [BankAccountController::class, 'show'])
            ->middleware('permission:ecommerce.bank-accounts.view');

        Route::put('/bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])
            ->middleware('permission:ecommerce.bank-accounts.update');

        Route::post('/bank-accounts/{bankAccount}', [BankAccountController::class, 'update'])
            ->middleware('permission:ecommerce.bank-accounts.update');

        Route::post('/bank-accounts/{bankAccount}/move-up', [BankAccountController::class, 'moveUp'])
            ->middleware('permission:ecommerce.bank-accounts.update');

        Route::post('/bank-accounts/{bankAccount}/move-down', [BankAccountController::class, 'moveDown'])
            ->middleware('permission:ecommerce.bank-accounts.update');

        Route::delete('/bank-accounts/{bankAccount}', [BankAccountController::class, 'destroy'])
            ->middleware('permission:ecommerce.bank-accounts.delete');

        // Payment Gateways Admin
        Route::get('/payment-gateways', [PaymentGatewayController::class, 'index'])
            ->middleware('permission:ecommerce.payment-gateways.view');

        Route::post('/payment-gateways', [PaymentGatewayController::class, 'store'])
            ->middleware('permission:ecommerce.payment-gateways.create');

        Route::get('/payment-gateways/{paymentGateway}', [PaymentGatewayController::class, 'show'])
            ->middleware('permission:ecommerce.payment-gateways.view');

        Route::put('/payment-gateways/{paymentGateway}', [PaymentGatewayController::class, 'update'])
            ->middleware('permission:ecommerce.payment-gateways.update');

        Route::post('/payment-gateways/{paymentGateway}', [PaymentGatewayController::class, 'update'])
            ->middleware('permission:ecommerce.payment-gateways.update');

        Route::post('/payment-gateways/{paymentGateway}/move-up', [PaymentGatewayController::class, 'moveUp'])
            ->middleware('permission:ecommerce.payment-gateways.update');

        Route::post('/payment-gateways/{paymentGateway}/move-down', [PaymentGatewayController::class, 'moveDown'])
            ->middleware('permission:ecommerce.payment-gateways.update');

        Route::delete('/payment-gateways/{paymentGateway}', [PaymentGatewayController::class, 'destroy'])
            ->middleware('permission:ecommerce.payment-gateways.delete');

        Route::get('/billplz-payment-gateway-options', [BillplzPaymentGatewayOptionController::class, 'index'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.view|booking.billplz-payment-gateways.view');
        Route::post('/billplz-payment-gateway-options', [BillplzPaymentGatewayOptionController::class, 'store'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.create|booking.billplz-payment-gateways.create');
        Route::get('/billplz-payment-gateway-options/{paymentGatewayOption}', [BillplzPaymentGatewayOptionController::class, 'show'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.view|booking.billplz-payment-gateways.view');
        Route::put('/billplz-payment-gateway-options/{paymentGatewayOption}', [BillplzPaymentGatewayOptionController::class, 'update'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.update|booking.billplz-payment-gateways.update');
        Route::post('/billplz-payment-gateway-options/{paymentGatewayOption}', [BillplzPaymentGatewayOptionController::class, 'update'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.update|booking.billplz-payment-gateways.update');
        Route::post('/billplz-payment-gateway-options/{paymentGatewayOption}/move-up', [BillplzPaymentGatewayOptionController::class, 'moveUp'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.update|booking.billplz-payment-gateways.update');
        Route::post('/billplz-payment-gateway-options/{paymentGatewayOption}/move-down', [BillplzPaymentGatewayOptionController::class, 'moveDown'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.update|booking.billplz-payment-gateways.update');
        Route::delete('/billplz-payment-gateway-options/{paymentGatewayOption}', [BillplzPaymentGatewayOptionController::class, 'destroy'])
            ->middleware('permission:ecommerce.billplz-payment-gateways.delete|booking.billplz-payment-gateways.delete');

        Route::post('/cart/merge', [CartMergeController::class, 'merge'])
            ->middleware('permission:ecommerce.carts.merge');

        // Customers Admin
        Route::get('/customers', [EcommerceCustomerController::class, 'index'])
            ->middleware('permission:ecommerce.customers.view');

        Route::post('/customers', [EcommerceCustomerController::class, 'store'])
            ->middleware('permission:ecommerce.customers.create');

        Route::get('/customers/{customer}', [EcommerceCustomerController::class, 'show'])
            ->middleware('permission:ecommerce.customers.view');

        Route::put('/customers/{customer}', [EcommerceCustomerController::class, 'update'])
            ->middleware('permission:ecommerce.customers.update');

        Route::delete('/customers/{customer}', [EcommerceCustomerController::class, 'destroy'])
            ->middleware('permission:ecommerce.customers.delete');

        // Orders Admin
        // OLD QUERY — full paginate + COUNT (kept for PosRequestCenter / legacy callers)
        Route::get('/orders', [OrderController::class, 'index'])
            ->middleware('permission:ecommerce.orders.view');

        // NEW ENHANCEMENT — orders-shop-returns-query-v2 (is_booking_checkout, simplePaginate, slim select)
        Route::get('/orders/query', [OrderController::class, 'queryIndex'])
            ->middleware('permission:ecommerce.orders.view');
        // END NEW ENHANCEMENT

        Route::get('/orders/{order}', [OrderController::class, 'show'])
            ->middleware('permission:ecommerce.orders.view');
        Route::get('/orders/{order}/invoice', [OrderController::class, 'invoice'])
            ->middleware('permission:ecommerce.orders.view');

        Route::put('/orders/{order}', [OrderController::class, 'update'])
            ->middleware('permission:ecommerce.orders.update');


        Route::put('/orders/{order}/confirm-payment', [OrderController::class, 'confirmPayment'])
            ->middleware('permission:ecommerce.orders.confirm-payment');

        Route::put('/orders/{order}/reject-payment-proof', [OrderController::class, 'RejectPaymentProof'])
            ->middleware('permission:ecommerce.orders.update');

        Route::put('/orders/{order}/cancel-order', [OrderController::class, 'cancelOrder'])
            ->middleware('permission:ecommerce.orders.update');

        Route::get('/orders/{order}/offline-actions/sales-person', [OfflineOrderManagementController::class, 'salesPersonDraft'])
            ->middleware('permission:ecommerce.orders.update');

        Route::put('/orders/{order}/offline-actions/sales-person', [OfflineOrderManagementController::class, 'updateSalesPerson'])
            ->middleware('permission:ecommerce.orders.update');
        Route::post('/orders/{order}/offline-actions/sales-person', [OfflineOrderManagementController::class, 'updateSalesPerson'])
            ->middleware('permission:ecommerce.orders.update');

        Route::get('/orders/{order}/offline-actions/booking-worker', [OfflineOrderManagementController::class, 'bookingWorkerDraft'])
            ->middleware('permission:ecommerce.orders.update');
        Route::put('/orders/{order}/offline-actions/booking-worker', [OfflineOrderManagementController::class, 'updateBookingWorker'])
            ->middleware('permission:ecommerce.orders.update');
        Route::post('/orders/{order}/offline-actions/booking-worker', [OfflineOrderManagementController::class, 'updateBookingWorker'])
            ->middleware('permission:ecommerce.orders.update');

        Route::put('/orders/{order}/offline-actions/payment-method', [OfflineOrderManagementController::class, 'updatePaymentMethod'])
            ->middleware('permission:ecommerce.orders.update');
        Route::post('/orders/{order}/offline-actions/payment-method', [OfflineOrderManagementController::class, 'updatePaymentMethod'])
            ->middleware('permission:ecommerce.orders.update');

        Route::put('/orders/{order}/offline-actions/bill-date', [OfflineOrderManagementController::class, 'updateBillDate'])
            ->middleware('permission:ecommerce.orders.update|ecommerce.daily-sales-reports.view');
        Route::post('/orders/{order}/offline-actions/bill-date', [OfflineOrderManagementController::class, 'updateBillDate'])
            ->middleware('permission:ecommerce.orders.update|ecommerce.daily-sales-reports.view');

        // Align with visual sales page + refund void: POS checkout / appointments manage / order update
        Route::get('/orders/{order}/offline-actions/void-preview', [OfflineOrderManagementController::class, 'voidOrderPreview'])
            ->middleware('permission:ecommerce.orders.update|pos.checkout|pos.appointments.manage');

        Route::put('/orders/{order}/offline-actions/void', [OfflineOrderManagementController::class, 'voidOrder'])
            ->middleware('permission:ecommerce.orders.update|pos.checkout|pos.appointments.manage');
        Route::post('/orders/{order}/offline-actions/void', [OfflineOrderManagementController::class, 'voidOrder'])
            ->middleware('permission:ecommerce.orders.update|pos.checkout|pos.appointments.manage');

        Route::put('/orders/{order}/refund', [OrderController::class, 'refund'])
            ->middleware('permission:ecommerce.orders.update');
        Route::post('/orders/{order}/refund', [OrderController::class, 'refund'])
            ->middleware('permission:ecommerce.orders.update');
        Route::post('/orders/{order}/complete', [OrderController::class, 'complete'])
            ->middleware('permission:ecommerce.orders.update');

        Route::get('/returns', [ReturnRequestController::class, 'index'])
            ->middleware('permission:ecommerce.returns.view');

        Route::get('/returns/{returnRequest}', [ReturnRequestController::class, 'show'])
            ->middleware('permission:ecommerce.returns.view');

        Route::put('/returns/{returnRequest}/status', [ReturnRequestController::class, 'updateStatus'])
            ->middleware('permission:ecommerce.returns.update');

        // Voucher Admin
        Route::get('/vouchers', [VoucherController::class, 'index'])
            ->middleware('permission:ecommerce.vouchers.view|pos.checkout');

        Route::get('/vouchers/assignable', [VoucherController::class, 'assignable'])
            ->middleware('permission:ecommerce.vouchers.assign');

        Route::get('/vouchers/assign-logs', [VoucherAssignLogController::class, 'index'])
            ->middleware('permission:ecommerce.vouchers.assign.logs.view');

        Route::post('/vouchers', [VoucherController::class, 'store'])
            ->middleware('permission:ecommerce.vouchers.create');

        Route::get('/vouchers/{voucher}', [VoucherController::class, 'show'])
            ->middleware('permission:ecommerce.vouchers.view');

        Route::put('/vouchers/{voucher}', [VoucherController::class, 'update'])
            ->middleware('permission:ecommerce.vouchers.update');

        Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy'])
            ->middleware('permission:ecommerce.vouchers.delete');

        Route::post('/customers/{customer}/vouchers/assign', [EcommerceCustomerController::class, 'assignVoucher'])
            ->middleware('permission:ecommerce.vouchers.assign');

        Route::get('/customers/{customer}/voucher-assign-logs', [VoucherAssignLogController::class, 'customerLogs'])
            ->middleware('permission:ecommerce.vouchers.assign.logs.view');

        // SEO Global
        Route::get('/seo-global', [SeoGlobalController::class, 'show']);

        Route::post('/seo-global/upload-image', [SeoGlobalController::class, 'uploadImage']);

        Route::put('/seo-global', [SeoGlobalController::class, 'update']);

        // Loyalty Settings
        // NEW ENHANCEMENT — membership-loyalty-store-query-v1 (derive current + indexes)
        Route::get('/loyalty-settings', [LoyaltySettingController::class, 'index'])
            ->middleware('permission:ecommerce.loyalty.settings.view');

        Route::post('/loyalty-settings', [LoyaltySettingController::class, 'store'])
            ->middleware('permission:ecommerce.loyalty.settings.create');

        Route::get('/loyalty-settings/{loyaltySetting}', [LoyaltySettingController::class, 'show'])
            ->middleware('permission:ecommerce.loyalty.settings.view');

        Route::put('/loyalty-settings/{loyaltySetting}', [LoyaltySettingController::class, 'update'])
            ->middleware('permission:ecommerce.loyalty.settings.update');

        Route::delete('/loyalty-settings/{loyaltySetting}', [LoyaltySettingController::class, 'destroy'])
            ->middleware('permission:ecommerce.loyalty.settings.delete');
        // END NEW ENHANCEMENT

        // Membership Tier Rules
        // NEW ENHANCEMENT — membership-loyalty-store-query-v1 (indexes for list / public tiers / move)
        Route::get('/membership-tiers', [MembershipTierRuleController::class, 'index'])
            ->middleware('permission:ecommerce.loyalty.tiers.view');

        Route::post('/membership-tiers', [MembershipTierRuleController::class, 'store'])
            ->middleware('permission:ecommerce.loyalty.tiers.edit');

        Route::get('/membership-tiers/{membershipTierRule}', [MembershipTierRuleController::class, 'show'])
            ->middleware('permission:ecommerce.loyalty.tiers.view');

        Route::put('/membership-tiers/{membershipTierRule}', [MembershipTierRuleController::class, 'update'])
            ->middleware('permission:ecommerce.loyalty.tiers.update');

        Route::delete('/membership-tiers/{membershipTierRule}', [MembershipTierRuleController::class, 'destroy'])
            ->middleware('permission:ecommerce.loyalty.tiers.delete');

        Route::post('/membership-tiers/{membershipTierRule}/move-up', [MembershipTierRuleController::class, 'moveUp'])
            ->middleware('permission:ecommerce.loyalty.tiers.update');

        Route::post('/membership-tiers/{membershipTierRule}/move-down', [MembershipTierRuleController::class, 'moveDown'])
            ->middleware('permission:ecommerce.loyalty.tiers.update');
        // END NEW ENHANCEMENT

        Route::get('/customers/{customer}/loyalty-summary', [LoyaltyAdminController::class, 'summary'])
            ->middleware('permission:ecommerce.customers.view');

        Route::get('/customers/{customer}/loyalty-history', [LoyaltyAdminController::class, 'history'])
            ->middleware('permission:ecommerce.customers.view');

        Route::get('/loyalty/rewards', [LoyaltyRewardController::class, 'index'])
            ->middleware('permission:ecommerce.loyalty.rewards.view');

        Route::post('/loyalty/rewards', [LoyaltyRewardController::class, 'store'])
            ->middleware('permission:ecommerce.loyalty.rewards.create');

        Route::get('/loyalty/rewards/{reward}', [LoyaltyRewardController::class, 'show'])
            ->middleware('permission:ecommerce.loyalty.rewards.view');

        Route::put('/loyalty/rewards/{reward}', [LoyaltyRewardController::class, 'update'])
            ->middleware('permission:ecommerce.loyalty.rewards.update');

        Route::delete('/loyalty/rewards/{reward}', [LoyaltyRewardController::class, 'destroy'])
            ->middleware('permission:ecommerce.loyalty.rewards.delete');

        Route::get('/loyalty/redemptions', [LoyaltyRedemptionAdminController::class, 'index'])
            ->middleware('permission:ecommerce.loyalty.redemptions.view');

        Route::get('/loyalty/redemptions/{redemption}', [LoyaltyRedemptionAdminController::class, 'show'])
            ->middleware('permission:ecommerce.loyalty.redemptions.view');

        Route::put('/loyalty/redemptions/{redemption}/status', [LoyaltyRedemptionAdminController::class, 'updateStatus'])
            ->middleware('permission:ecommerce.loyalty.redemptions.update');

        // Shop Settings
        Route::get('/shipping-fulfillment-priority', [ShippingFulfillmentSettingController::class, 'show'])
            ->middleware('permission:ecommerce.settings.view|ecommerce.settings.update');
        Route::put('/shipping-fulfillment-priority', [ShippingFulfillmentSettingController::class, 'update'])
            ->middleware('permission:ecommerce.settings.update');

        // NEW ENHANCEMENT — crm-logo-thermal-branch-limit-query-v1 (SettingService request memo; FE branding dedupe; bypass authorize shortcut)
        Route::get('/branch-limit', [BranchLimitSettingController::class, 'show'])
            ->middleware('permission:ecommerce.branch-limit.view|ecommerce.branch-limit.update');
        Route::put('/branch-limit', [BranchLimitSettingController::class, 'update'])
            ->middleware('permission:ecommerce.branch-limit.update');

        Route::get('/thermal-printer-settings', [ThermalPrinterSettingController::class, 'show'])
            ->middleware('permission:ecommerce.thermal-printer-settings.view|ecommerce.thermal-printer-settings.update|pos.checkout|pos.appointments.manage|pos.appointments.checkout');

        Route::put('/thermal-printer-settings', [ThermalPrinterSettingController::class, 'update'])
            ->middleware('permission:ecommerce.thermal-printer-settings.update');

        Route::patch('/thermal-printer-settings/auto-print', [ThermalPrinterSettingController::class, 'updateAutoPrint'])
            ->middleware('permission:ecommerce.thermal-printer-settings.update|pos.checkout|pos.appointments.manage|pos.appointments.checkout');

        Route::post('/thermal-printer-settings/test', [ThermalPrinterSettingController::class, 'test'])
            ->middleware('permission:ecommerce.thermal-printer-settings.update');
        // END NEW ENHANCEMENT

        Route::get('/shop-settings', [ShopSettingController::class, 'index']);

        Route::get('/shop-settings/{key}', [ShopSettingController::class, 'show']);

        Route::put('/shop-settings/{key}', [ShopSettingController::class, 'update']);

        Route::post('/shop-settings/{key}', [ShopSettingController::class, 'update']);

        Route::get('/branch-notification-settings', [BranchNotificationSettingController::class, 'show'])
            ->middleware('permission:ecommerce.settings.view|ecommerce.settings.update|booking.settings.view|booking.settings.update');
        Route::put('/branch-notification-settings', [BranchNotificationSettingController::class, 'update'])
            ->middleware('permission:ecommerce.settings.update|booking.settings.update');

        // Branding (logos)
        // NEW ENHANCEMENT — crm-logo-thermal-branch-limit-query-v1 (SettingService memo + FE brandingFetch dedupe)
        Route::get('/branding', [BrandingController::class, 'show']);
        // END NEW ENHANCEMENT

        Route::post('/branding/shop-logo', [BrandingController::class, 'uploadShopLogo']);

        Route::post('/branding/crm-logo', [BrandingController::class, 'uploadCrmLogo']);

        Route::post('/branding/shop-favicon', [BrandingController::class, 'uploadShopFavicon']);

        Route::post('/branding/crm-favicon', [BrandingController::class, 'uploadCrmFavicon']);

        // Promotions Admin
        // NEW ENHANCEMENT — vouchers-promotions-query-v1 (slim list select + cover N+1 fix + cover-only options)
        Route::get('/promotions', [PromotionController::class, 'index'])
            ->middleware('permission:ecommerce.promotions.view');

        Route::post('/promotions', [PromotionController::class, 'store'])
            ->middleware('permission:ecommerce.promotions.create');

        Route::get('/promotions/{promotion}', [PromotionController::class, 'show'])
            ->middleware('permission:ecommerce.promotions.view');

        Route::put('/promotions/{promotion}', [PromotionController::class, 'update'])
            ->middleware('permission:ecommerce.promotions.update');

        Route::delete('/promotions/{promotion}', [PromotionController::class, 'destroy'])
            ->middleware('permission:ecommerce.promotions.delete');

        Route::get('/promotions-product-options', [PromotionController::class, 'productOptions'])
            ->middleware('permission:ecommerce.promotions.view');
        // END NEW ENHANCEMENT

        // Announcements Admin
        // Announcements Admin
        // NEW ENHANCEMENT — announcements-marquees-query-v1 (slim list + indexes)
        Route::get('/announcements', [AnnouncementController::class, 'index'])
            ->middleware('permission:ecommerce.announcements.view');

        Route::post('/announcements', [AnnouncementController::class, 'store'])
            ->middleware('permission:ecommerce.announcements.create');

        Route::get('/announcements/{announcement}', [AnnouncementController::class, 'show'])
            ->middleware('permission:ecommerce.announcements.view');

        Route::put('/announcements/{announcement}', [AnnouncementController::class, 'update'])
            ->middleware('permission:ecommerce.announcements.update');

        Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])
            ->middleware('permission:ecommerce.announcements.delete');

        Route::post('/announcements/{announcement}/move-up', [AnnouncementController::class, 'moveUp'])
            ->middleware('permission:ecommerce.announcements.update');

        Route::post('/announcements/{announcement}/move-down', [AnnouncementController::class, 'moveDown'])
            ->middleware('permission:ecommerce.announcements.update');
        // END NEW ENHANCEMENT

        // Home Sliders Admin
        // NEW ENHANCEMENT — home-sliders-query-v1 (slim list + indexes; booking shares type=)
        Route::get('/home-sliders', [HomeSliderController::class, 'index'])
            ->middleware('permission:ecommerce.sliders.view');

        Route::post('/home-sliders', [HomeSliderController::class, 'store'])
            ->middleware('permission:ecommerce.sliders.create');

        Route::get('/home-sliders/{slider}', [HomeSliderController::class, 'show'])
            ->middleware('permission:ecommerce.sliders.view');

        Route::put('/home-sliders/{slider}', [HomeSliderController::class, 'update'])
            ->middleware('permission:ecommerce.sliders.update');

        Route::delete('/home-sliders/{slider}', [HomeSliderController::class, 'destroy'])
            ->middleware('permission:ecommerce.sliders.delete');

        Route::post('/home-sliders/{slider}/move-up', [HomeSliderController::class, 'moveUp'])
            ->middleware('permission:ecommerce.sliders.update');

        Route::post('/home-sliders/{slider}/move-down', [HomeSliderController::class, 'moveDown'])
            ->middleware('permission:ecommerce.sliders.update');
        // END NEW ENHANCEMENT

        // Marquees Admin
        // Marquees Admin
        // NEW ENHANCEMENT — announcements-marquees-query-v1 (text filter + indexes; booking shares type=)
        Route::get('/marquees', [MarqueeController::class, 'index'])
            ->middleware('permission:ecommerce.marquees.view');

        Route::post('/marquees', [MarqueeController::class, 'store'])
            ->middleware('permission:ecommerce.marquees.create');

        Route::get('/marquees/{marquee}', [MarqueeController::class, 'show'])
            ->middleware('permission:ecommerce.marquees.view');

        Route::put('/marquees/{marquee}', [MarqueeController::class, 'update'])
            ->middleware('permission:ecommerce.marquees.update');

        Route::delete('/marquees/{marquee}', [MarqueeController::class, 'destroy'])
            ->middleware('permission:ecommerce.marquees.delete');

        Route::post('/marquees/{marquee}/move-up', [MarqueeController::class, 'moveUp'])
            ->middleware('permission:ecommerce.marquees.update');

        Route::post('/marquees/{marquee}/move-down', [MarqueeController::class, 'moveDown'])
            ->middleware('permission:ecommerce.marquees.update');
        // END NEW ENHANCEMENT

        Route::get('/landing-page', [\App\Http\Controllers\Ecommerce\LandingPageController::class, 'adminShow'])
            ->middleware('permission:ecommerce.landing-page.view');
        Route::put('/landing-page', [\App\Http\Controllers\Ecommerce\LandingPageController::class, 'update'])
            ->middleware('permission:ecommerce.landing-page.update');

        // Notification Templates
        // Route::get('/notification-templates', [NotificationTemplateController::class, 'index'])
        //     ->middleware('permission:ecommerce.notifications.templates.view');

        // Route::post('/notification-templates', [NotificationTemplateController::class, 'store'])
        //     ->middleware('permission:ecommerce.notifications.templates.create');

        // Route::get('/notification-templates/{notificationTemplate}', [NotificationTemplateController::class, 'show'])
        //     ->middleware('permission:ecommerce.notifications.templates.view');

        // Route::put('/notification-templates/{notificationTemplate}', [NotificationTemplateController::class, 'update'])
        //     ->middleware('permission:ecommerce.notifications.templates.update');

        // Route::delete('/notification-templates/{notificationTemplate}', [NotificationTemplateController::class, 'destroy'])
        //     ->middleware('permission:ecommerce.notifications.templates.delete');

        Route::get('/dashboard/overview', [DashboardController::class, 'overview'])
            ->middleware('permission:ecommerce.dashboard.view');

        Route::prefix('reports')->group(function () {
            Route::get('/sales/overview', [SalesReportController::class, 'overview'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/daily', [SalesReportController::class, 'daily'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/by-category', [SalesReportController::class, 'byCategory'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/by-products', [SalesReportController::class, 'byProducts'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/by-customers', [SalesReportController::class, 'byCustomers'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            // NEW ENHANCEMENT — sales-pages-query-v1 / v1b (gateway batch, package-claim memo, item agg fold)
            Route::get('/sales/ecommerce', [SalesChannelReportController::class, 'ecommerce'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');

            Route::get('/sales/booking', [SalesChannelReportController::class, 'booking'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');
            // END NEW ENHANCEMENT

            Route::get('/sales/{orderId}/details', [SalesChannelReportController::class, 'details'])
                ->whereNumber('orderId')
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');

            // NEW ENHANCEMENT — sales-pages-query-v1 / v1b
            Route::get('/sales-summary', [SalesChannelReportController::class, 'salesSummary'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/visual-daily/ecommerce', [SalesChannelReportController::class, 'visualDailyEcommerce'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');

            Route::get('/sales/visual-daily/booking', [SalesChannelReportController::class, 'visualDailyBooking'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');

            Route::get('/sales/visual-daily/all', [SalesChannelReportController::class, 'visualDailyAll'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view|ecommerce.reports.sales.with-void.view');
            // END NEW ENHANCEMENT

            Route::get('/sales/visual-period/all', [SalesChannelReportController::class, 'visualPeriodAll'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/customers-ecommerce', [CustomerSalesDomainReportController::class, 'ecommerce'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/sales/customers-booking', [CustomerSalesDomainReportController::class, 'booking'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/staff-commission', [StaffCommissionReportController::class, 'summary'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/staff-commission/detail', [StaffCommissionReportController::class, 'detail'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            Route::get('/my-pos-summary', [MyPosSummaryReportController::class, 'index'])
                ->middleware('permission:reports.my-pos-summary.view');

            Route::get('/my-staff-sales', [MyStaffSalesReportController::class, 'index']);

            Route::get('/pos-summary', [PosSummaryReportController::class, 'index'])
                ->middleware('permission:reports.pos-summary.view');

            // NEW ENHANCEMENT — profit-loss-cash-shifts-query-v1
            // Pages: CRM /reports/cash-shifts (+ P&L unchanged / already aggregate-healthy)
            // Report: sargable dates, cash_sales_snapshot on CLOSE, request-memo live cash sales, slim period summary
            Route::get('/cash-shifts/summary', [PosCashShiftController::class, 'summary'])
                ->middleware('permission:ecommerce.reports.sales.view|reports.pos-summary.view|reports.my-pos-summary.view');

            Route::get('/cash-shifts', [PosCashShiftController::class, 'report'])
                ->middleware('permission:ecommerce.reports.sales.view|reports.pos-summary.view|reports.my-pos-summary.view');
            // END NEW ENHANCEMENT

            // NEW ENHANCEMENT — wishlist-product-profit-query-v1 (TEMP materialize, scoped subs, indexes)
            Route::get('/wishlist', [WishlistReportController::class, 'index'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');
            Route::get('/wishlist/products/{product}/inventory-detail', [WishlistReportController::class, 'inventoryDetail'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');
            // END NEW ENHANCEMENT

            Route::get('/monthly-services', [MonthlyServicesReportController::class, 'index'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');

            // NEW ENHANCEMENT — wishlist-product-profit-query-v1
            Route::get('/product-profit', [ProductProfitReportController::class, 'index'])
                ->middleware('permission:ecommerce.reports.sales.view|ecommerce.daily-sales-reports.view');
            // END NEW ENHANCEMENT

            Route::prefix('sales')->group(function () {
                Route::get('/export/overview', [SalesReportExportController::class, 'overview'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/daily', [SalesReportExportController::class, 'daily'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/by-category', [SalesReportExportController::class, 'byCategory'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/by-products', [SalesReportExportController::class, 'byProducts'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/by-customers', [SalesReportExportController::class, 'byCustomers'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/ecommerce', [SalesChannelReportController::class, 'exportEcommerce'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/booking', [SalesChannelReportController::class, 'exportBooking'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/customers-ecommerce', [CustomerSalesDomainReportController::class, 'exportEcommerce'])
                    ->middleware('permission:ecommerce.reports.sales.export');

                Route::get('/export/customers-booking', [CustomerSalesDomainReportController::class, 'exportBooking'])
                    ->middleware('permission:ecommerce.reports.sales.export');
            });
        });
    });
};

// 🟢 Session + Sanctum token 共用一套受保护路由（Cookie 或 Bearer token 都可）
Route::middleware(['api.session', 'auth:web,sanctum'])->group($protectedRoutes);

Route::prefix('/booking')->middleware('api.session')->group(function () {
    Route::get('/landing-page', [\App\Http\Controllers\Booking\LandingPageController::class, 'show']);
    Route::get('/service-categories', [\App\Http\Controllers\Booking\ServiceController::class, 'categories']);
    Route::get('/services', [\App\Http\Controllers\Booking\ServiceController::class, 'index']); // NEW ENHANCEMENT — booking-shop-query-v1 (list slim)
    Route::get('/services/{id}', [\App\Http\Controllers\Booking\ServiceController::class, 'show']);
    Route::get('/service-packages', [\App\Http\Controllers\ServicePackageController::class, 'index']);
    Route::get('/customers/{id}/service-package-available-for/{serviceId}', [CustomerServicePackageController::class, 'availableFor']);
    Route::get('/availability/pooled', [\App\Http\Controllers\Booking\AvailabilityController::class, 'pooled']); // NEW ENHANCEMENT — booking-shop-query-v1 (day prefetch)
    Route::get('/availability', [\App\Http\Controllers\Booking\AvailabilityController::class, 'index']);
    Route::get('/availability/bulk', [\App\Http\Controllers\Booking\AvailabilityController::class, 'bulk']);
    Route::post('/hold', [\App\Http\Controllers\Booking\HoldController::class, 'store']);
    Route::get('/cart', [\App\Http\Controllers\Booking\CartController::class, 'show']);
    Route::post('/cart/add', [\App\Http\Controllers\Booking\CartController::class, 'add']);
    Route::delete('/cart/item/{itemId}', [\App\Http\Controllers\Booking\CartController::class, 'removeItem']);
    Route::patch('/cart/item/{itemId}/remarks', [\App\Http\Controllers\Booking\CartController::class, 'updateItemRemarks']);
    Route::post('/cart/item/{itemId}/photos', [\App\Http\Controllers\Booking\CartController::class, 'uploadItemPhotos']);
    Route::delete('/cart/item/{itemId}/photos/{photoId}', [\App\Http\Controllers\Booking\CartController::class, 'removeItemPhoto']);
    Route::post('/cart/item/{itemId}/release-package-claim', [\App\Http\Controllers\Booking\CartController::class, 'releasePackageClaim']);
    Route::post('/cart/checkout', [\App\Http\Controllers\Booking\CartController::class, 'checkout']);
    Route::post('/{id}/pay', [\App\Http\Controllers\Booking\PaymentController::class, 'pay']);
    Route::post('/payment/callback', [\App\Http\Controllers\Booking\PaymentController::class, 'callback']);

    Route::middleware('auth:customer,sanctum')->group(function () {
        Route::post('/cart/checkout-member', [\App\Http\Controllers\Booking\CartController::class, 'checkout']);
        Route::post('/cart/item/{itemId}/release-package-claim-member', [\App\Http\Controllers\Booking\CartController::class, 'releasePackageClaim']);
        Route::post('/service-packages/redeem', [\App\Http\Controllers\Booking\ServicePackageCustomerController::class, 'redeem']);
        Route::post('/cart/add-package', [\App\Http\Controllers\Booking\CartController::class, 'addPackage']);
        Route::patch('/cart/package-item/{itemId}', [\App\Http\Controllers\Booking\CartController::class, 'updatePackageItem']);
        Route::delete('/cart/package-item/{itemId}', [\App\Http\Controllers\Booking\CartController::class, 'removePackageItem']);
        Route::get('/my', [\App\Http\Controllers\Booking\MyBookingController::class, 'index']);
        Route::post('/my/{id}/item-photos', [\App\Http\Controllers\Booking\MyBookingController::class, 'uploadItemPhotos']);
        Route::delete('/my/{id}/item-photos/{photoId}', [\App\Http\Controllers\Booking\MyBookingController::class, 'removeItemPhoto']);
        Route::get('/{id}/payment-detail', [\App\Http\Controllers\Booking\PaymentController::class, 'detail']);
        Route::post('/{id}/upload-slip', [\App\Http\Controllers\Booking\PaymentController::class, 'uploadSlip']);
        Route::post('/{id}/reschedule', [\App\Http\Controllers\Booking\RescheduleController::class, 'store']);
        Route::post('/{id}/cancellation-request', [\App\Http\Controllers\Booking\CancellationRequestController::class, 'store']);
        Route::get('/cancellation-requests/my', [\App\Http\Controllers\Booking\CancellationRequestController::class, 'my']);
        Route::get('/my/service-packages', [\App\Http\Controllers\Booking\ServicePackageCustomerController::class, 'index']);
        Route::post('/service-packages/purchase', [\App\Http\Controllers\Booking\ServicePackageCustomerController::class, 'purchase']);
    });
});

Route::middleware(['api.session', 'auth:web,sanctum'])->prefix('/booking/my-leave')->group(function () {
    // NEW ENHANCEMENT — leave-history-myleave-consumable-logs-query-v1
    // Page: CRM /booking/my-leave — sargable end_date + (staff_id, created_at DESC) index; FE pager uses existing paginate
    Route::get('/balances', [\App\Http\Controllers\Booking\MyLeaveController::class, 'indexBalances']);
    Route::get('/eligible-branches', [\App\Http\Controllers\Booking\MyLeaveController::class, 'eligibleBranches']);
    Route::get('/requests', [\App\Http\Controllers\Booking\MyLeaveController::class, 'indexRequests']);
    // END NEW ENHANCEMENT
    Route::post('/requests', [\App\Http\Controllers\Booking\MyLeaveController::class, 'store']);
    Route::post('/requests/{id}/date-change', [\App\Http\Controllers\Booking\MyLeaveController::class, 'requestDateChange']);
    Route::patch('/requests/{id}/cancel-date-change', [\App\Http\Controllers\Booking\MyLeaveController::class, 'cancelDateChange']);
    Route::patch('/requests/{id}/cancel', [\App\Http\Controllers\Booking\MyLeaveController::class, 'cancel']);
});

Route::middleware(['api.session', 'auth:web,sanctum'])->prefix('/admin/booking')->group(function () {
    Route::get('/landing-page', [\App\Http\Controllers\Booking\LandingPageController::class, 'adminShow'])
        ->middleware('permission:booking.landing-page.view');
    Route::put('/landing-page', [\App\Http\Controllers\Booking\LandingPageController::class, 'update'])
        ->middleware('permission:booking.landing-page.update');
    Route::post('/landing-page/upload-image', [\App\Http\Controllers\Booking\LandingPageController::class, 'uploadImage'])
        ->middleware('permission:booking.landing-page.update');

    Route::get('/appointments', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'index']);
    // NEW ENHANCEMENT — appointment-history-query-v1 / v1b (batch financial preload + indexes + sargable dates + status-only payment filter)
    Route::get('/appointment-history', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'history']);
    Route::get('/appointment-history/{id}', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'historyShow']);
    // END NEW ENHANCEMENT
    Route::get('/appointments/{id}', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'show']);
    Route::patch('/appointments/{id}/status', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'updateStatus']);
    Route::post('/appointments/{id}/photos', [\App\Http\Controllers\Admin\Booking\AppointmentController::class, 'uploadPhoto']);
    Route::post('/{id}/reschedule', [\App\Http\Controllers\Admin\Booking\RescheduleController::class, 'store']);

    Route::get('/reports/staff', [\App\Http\Controllers\Admin\Booking\ReportController::class, 'staff']);
    Route::get('/reports/staff/export.csv', [\App\Http\Controllers\Admin\Booking\ReportController::class, 'staffExport']);
    Route::get('/reports/summary', [\App\Http\Controllers\Admin\Booking\ReportController::class, 'summary']);
    Route::get('/reports/summary/export.csv', [\App\Http\Controllers\Admin\Booking\ReportController::class, 'summaryExport']);

    // NEW ENHANCEMENT — booking-logs-query-v1 (batched actor_name + indexes; export streams all filtered rows)
    Route::get('/logs', [\App\Http\Controllers\Admin\Booking\LogController::class, 'index']);
    Route::get('/logs/export.csv', [\App\Http\Controllers\Admin\Booking\LogController::class, 'export']);
    // END NEW ENHANCEMENT


    Route::get('/cancellation-requests', [\App\Http\Controllers\Admin\Booking\CancellationRequestController::class, 'index']);
    Route::get('/cancellation-requests/{id}', [\App\Http\Controllers\Admin\Booking\CancellationRequestController::class, 'show']);
    Route::post('/cancellation-requests/{id}/approve', [\App\Http\Controllers\Admin\Booking\CancellationRequestController::class, 'approve']);
    Route::post('/cancellation-requests/{id}/reject', [\App\Http\Controllers\Admin\Booking\CancellationRequestController::class, 'reject']);

    Route::get('/settings/notified-cancellation-voucher', [\App\Http\Controllers\Admin\Booking\SettingController::class, 'show']);
    Route::put('/settings/notified-cancellation-voucher', [\App\Http\Controllers\Admin\Booking\SettingController::class, 'update']);

    Route::get('/services/export', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'exportCsv'])
        ->middleware('permission:booking.services.view');
    Route::post('/services/import', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'importCsv'])
        ->middleware('permission:booking.services.create|booking.services.update');
    Route::put('/services/bulk', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'bulkUpdate'])
        ->middleware('permission:booking.services.update');
    Route::delete('/services/bulk', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'bulkDelete'])
        ->middleware('permission:booking.services.delete');
    // NEW ENHANCEMENT — booking-services-crm-query-v1 (slim list + options picker + category all=1)
    Route::get('/services/options', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'options'])
        ->middleware('permission:booking.services.view|booking.services.create|booking.services.update');
    Route::post('/services/{id}/move-up', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'moveUp'])
        ->middleware('permission:booking.services.update');
    Route::post('/services/{id}/move-down', [\App\Http\Controllers\Admin\Booking\ServiceController::class, 'moveDown'])
        ->middleware('permission:booking.services.update');
    Route::apiResource('/services', \App\Http\Controllers\Admin\Booking\ServiceController::class);

    Route::get('/question-presets', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'index'])
        ->middleware('permission:booking.question_presets.view|booking.services.view|booking.services.create|booking.services.update');
    Route::get('/question-presets/{id}', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'show'])
        ->middleware('permission:booking.question_presets.view|booking.services.view|booking.services.create|booking.services.update');
    Route::post('/question-presets', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'store'])
        ->middleware('permission:booking.question_presets.create|booking.services.create|booking.services.update');
    Route::put('/question-presets/{id}', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'update'])
        ->middleware('permission:booking.question_presets.update|booking.services.update');
    Route::post('/question-presets/{id}', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'update'])
        ->middleware('permission:booking.question_presets.update|booking.services.update');
    Route::delete('/question-presets/{id}', [\App\Http\Controllers\Admin\Booking\QuestionPresetController::class, 'destroy'])
        ->middleware('permission:booking.question_presets.delete|booking.services.delete');

    Route::get('/products/export', [\App\Http\Controllers\Admin\Booking\BookingProductController::class, 'exportCsv'])
        ->middleware('permission:booking.services.view');
    Route::post('/products/import', [\App\Http\Controllers\Admin\Booking\BookingProductController::class, 'importCsv'])
        ->middleware('permission:booking.services.create|booking.services.update');
    Route::put('/products/bulk', [\App\Http\Controllers\Admin\Booking\BookingProductController::class, 'bulkUpdate'])
        ->middleware('permission:booking.services.update');
    Route::delete('/products/bulk', [\App\Http\Controllers\Admin\Booking\BookingProductController::class, 'bulkDelete'])
        ->middleware('permission:booking.services.delete');
    // NEW ENHANCEMENT — booking-products-crm-query-v1 (list slim: no questions.options)
    Route::apiResource('/products', \App\Http\Controllers\Admin\Booking\BookingProductController::class);
    Route::get('/product-categories/export', [\App\Http\Controllers\Admin\Booking\BookingProductCategoryController::class, 'exportCsv'])
        ->middleware('permission:booking.services.view');
    Route::post('/product-categories/import', [\App\Http\Controllers\Admin\Booking\BookingProductCategoryController::class, 'importCsv'])
        ->middleware('permission:booking.services.create|booking.services.update');
    Route::put('/product-categories/bulk', [\App\Http\Controllers\Admin\Booking\BookingProductCategoryController::class, 'bulkUpdate'])
        ->middleware('permission:booking.services.update');
    // NEW ENHANCEMENT — booking-categories-crm-query-v1 (all=1 + list branch join); sort index via booking-products-crm-query-v1
    Route::apiResource('/product-categories', \App\Http\Controllers\Admin\Booking\BookingProductCategoryController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::get('/categories/export', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'exportCsv'])
        ->middleware('permission:booking.services.view');
    Route::post('/categories/import', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'importCsv'])
        ->middleware('permission:booking.services.create|booking.services.update');
    Route::put('/categories/bulk', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'bulkUpdate'])
        ->middleware('permission:booking.services.update');
    // NEW ENHANCEMENT — booking-categories-crm-query-v1 (list join branches; all=1 slim)
    // NEW ENHANCEMENT — booking-services-crm-query-v1 (categories?all=1 slim + batch linked product cats)
    Route::apiResource('/categories', \App\Http\Controllers\Admin\Booking\CategoryController::class);
    Route::post('/categories/{id}/move-up', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'moveUp']);
    Route::post('/categories/{id}/move-down', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'moveDown']);
    Route::get('/categories/{id}/services', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'services'])
        ->middleware('permission:booking.services.view');
    Route::post('/categories/{id}/services/{serviceId}/move-up', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'moveServiceUp'])
        ->middleware('permission:booking.services.update');
    Route::post('/categories/{id}/services/{serviceId}/move-down', [\App\Http\Controllers\Admin\Booking\CategoryController::class, 'moveServiceDown'])
        ->middleware('permission:booking.services.update');
    Route::put('/staff-schedules/bulk', [\App\Http\Controllers\Admin\Booking\StaffScheduleController::class, 'bulkUpdate']);
    Route::get('/staff-schedules/export', [\App\Http\Controllers\Admin\Booking\StaffScheduleController::class, 'exportCsv'])
        ->middleware('permission:booking.schedules.view');
    Route::post('/staff-schedules/import', [\App\Http\Controllers\Admin\Booking\StaffScheduleController::class, 'importCsv'])
        ->middleware('permission:booking.schedules.create|booking.schedules.update');


    Route::apiResource('/staff-schedules', \App\Http\Controllers\Admin\Booking\StaffScheduleController::class); // NEW ENHANCEMENT — booking-packages-schedules-crm-query-v1 (per_page + day_of_week)
    // NEW ENHANCEMENT — leave-pages-query-v1
    // Pages: CRM /booking/leave-requests, /booking/leave-balances, /booking/leave-logs, /booking/off-day-generations
    // Indexes: (store_location_id, status, created_at DESC), (staff_id, status, leave_type) INCLUDE days,
    //          leave_logs (staff_id, action_type, created_at DESC)
    // Staff filter on requests/logs: GET /staffs/options/query (see staffs block above)
    // No list response / decide / adjust behavior changes
    Route::get('/leave-requests', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'index'])
        ->middleware('permission:booking.schedules.view');
    Route::patch('/leave-requests/{id}/decision', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'decide'])
        ->middleware('permission:booking.schedules.update');
    Route::post('/off-days', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'storeOffDay'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::post('/off-days/generate-from-weekly-schedule', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'generateOffDaysFromWeeklySchedule'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::post('/off-days/generate-from-weekly-schedule-by-year', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'generateOffDaysFromWeeklyScheduleByYear'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::post('/off-days/cancel-generated', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'cancelGeneratedOffDays'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::put('/off-days/{id}', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'updateOffDay'])
        ->middleware('permission:booking.schedules.update');
    Route::post('/off-days/{id}/cancel', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'cancelOffDay'])
        ->middleware('permission:booking.schedules.update');

    // Leave Calendar Details Edit / Cancel / sync Off Day to another Branch (Admin + infra + superAdmin)
    Route::post('/leave-calendar/off-days', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'storeOffDay'])
        ->middleware('permission:booking.leave.calendar.manage');
    Route::put('/leave-calendar/off-days/{id}', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'updateOffDay'])
        ->middleware('permission:booking.leave.calendar.manage');
    Route::post('/leave-calendar/off-days/{id}/cancel', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'cancelOffDay'])
        ->middleware('permission:booking.leave.calendar.manage');
    Route::get('/leave-balances', [\App\Http\Controllers\Admin\Booking\LeaveBalanceController::class, 'index'])
        ->middleware('permission:booking.schedules.view');
    Route::put('/leave-balances/{staffId}', [\App\Http\Controllers\Admin\Booking\LeaveBalanceController::class, 'upsert'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::patch('/leave-balances/{staffId}/adjust', [\App\Http\Controllers\Admin\Booking\LeaveBalanceController::class, 'adjust'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::get('/leave-logs', [\App\Http\Controllers\Admin\Booking\LeaveLogController::class, 'index'])
        ->middleware('permission:booking.leave.logs.view');
    Route::get('/off-day-generations', [\App\Http\Controllers\Admin\Booking\LeaveLogController::class, 'indexGenerations'])
        ->middleware('permission:booking.off_day_generations.view');
    Route::post('/off-day-generations/{id}/revert', [\App\Http\Controllers\Admin\Booking\LeaveRequestController::class, 'revertGenerationLog'])
        ->middleware('permission:booking.schedules.update');
    // END NEW ENHANCEMENT

        
    Route::apiResource('/blocks', \App\Http\Controllers\Admin\Booking\BlockController::class);
    Route::apiResource('/commission-tiers', \App\Http\Controllers\Admin\Booking\CommissionTierController::class)
        ->only(['index', 'store', 'update', 'destroy']);
    // NEW ENHANCEMENT — booking-ecommerce-commissions-query-v1
    // Pages: CRM /booking/commissions + /ecommerce/commissions
    // List: per_page cap 200 + type/period/staff indexes; recalculate month batches tiers per branch
    // Staff filter: GET /staffs/options/query (permissions extended above)
    Route::get('/commissions', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'index']);
    Route::get('/commission-logs', [\App\Http\Controllers\Admin\Booking\CommissionLogController::class, 'index']);
    Route::patch('/commissions/freeze-month', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'freezeMonth']);
    Route::patch('/commissions/reopen-month', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'reopenMonth']);
    Route::patch('/commissions/{id}/override', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'override']);
    Route::patch('/commissions/{id}/freeze', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'freeze']);
    Route::patch('/commissions/{id}/reopen', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'reopen']);
    Route::post('/commissions/recalculate', [\App\Http\Controllers\Admin\Booking\CommissionController::class, 'recalculate']);
    // END NEW ENHANCEMENT
});
