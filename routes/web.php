<?php

use App\Http\Controllers\Admin\AccessController;
use App\Http\Controllers\Admin\AdminUserController as AdminAccountController;
use App\Http\Controllers\Admin\ApiCancelController as AdminApiCancelController;
use App\Http\Controllers\Admin\ApiOrderController as AdminApiOrderController;
use App\Http\Controllers\Admin\ApiProfileController as AdminApiProfileController;
use App\Http\Controllers\Admin\ApiProviderController as AdminApiProviderController;
use App\Http\Controllers\Admin\ApiRefillController as AdminApiRefillController;
use App\Http\Controllers\Admin\ApiRefillStatusController as AdminApiRefillStatusController;
use App\Http\Controllers\Admin\ApiServiceController as AdminApiServiceController;
use App\Http\Controllers\Admin\ApiStatusController as AdminApiStatusController;
use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Admin\AutoDescController as AdminAutoDescController;
use App\Http\Controllers\Admin\BankAccountController as AdminBankAccountController;
use App\Http\Controllers\Admin\BannerController as AdminBannerController;
use App\Http\Controllers\Admin\CustomPriceController as AdminCustomPriceController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DepositController as AdminDepositController;
use App\Http\Controllers\Admin\DepositMethodController as AdminDepositMethodController;
use App\Http\Controllers\Admin\DepositReportController as AdminDepositReportController;
use App\Http\Controllers\Admin\DirectDepositController as AdminDirectDepositController;
use App\Http\Controllers\Admin\HallOfFameController as AdminHallOfFameController;
use App\Http\Controllers\Admin\InfoController as AdminInfoController;
use App\Http\Controllers\Admin\LocationUserController as AdminLocationUserController;
use App\Http\Controllers\Admin\LogBalanceUsageController as AdminLogBalanceUsageController;
use App\Http\Controllers\Admin\LogBankMutationController as AdminLogBankMutationController;
use App\Http\Controllers\Admin\LogLoginAdminController as AdminLogLoginAdminController;
use App\Http\Controllers\Admin\LogLoginUserController as AdminLogLoginUserController;
use App\Http\Controllers\Admin\LogRegisterUserController as AdminLogRegisterUserController;
use App\Http\Controllers\Admin\LogSmsController as AdminLogSmsController;
use App\Http\Controllers\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Admin\OrderReportController as AdminOrderReportController;
use App\Http\Controllers\Admin\PageController as AdminPageController;
use App\Http\Controllers\Admin\ProfitLossController as AdminProfitLossController;
use App\Http\Controllers\Admin\ProviderResponseController;
use App\Http\Controllers\Admin\ReferralController as AdminReferralController;
use App\Http\Controllers\Admin\RefillController as AdminRefillController;
use App\Http\Controllers\Admin\ReplaceKeywordController as AdminReplaceKeywordController;
use App\Http\Controllers\Admin\RequestUserController as AdminRequestUserController;
use App\Http\Controllers\Admin\ServiceCategoryController as AdminServiceCategoryController;
use App\Http\Controllers\Admin\ServiceController as AdminServiceController;
use App\Http\Controllers\Admin\ServiceFetchController as AdminServiceFetchController;
use App\Http\Controllers\Admin\ServiceRecommendedController as AdminServiceRecommendedController;
use App\Http\Controllers\Admin\SmsGatewayController as AdminSmsGatewayController;
use App\Http\Controllers\Admin\TicketController as AdminTicketController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\WebsiteConfigController as AdminWebsiteConfigController;
use App\Http\Controllers\Ajax\LegacyAuthAjaxController;
use App\Http\Controllers\Ajax\LegacyDepositMethodAjaxController;
use App\Http\Controllers\Ajax\LegacyServiceAjaxController;
use App\Http\Controllers\Ajax\LegacyWriteAjaxController;
use App\Http\Controllers\Api\LegacyApiExtraController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\UserAuthController;
use App\Http\Controllers\Callback\FlazpayCreateController;
use App\Http\Controllers\Callback\GatewayCallbackController;
use App\Http\Controllers\Callback\ManiController;
use App\Http\Controllers\Callback\MutationNotifController;
use App\Http\Controllers\Guest\AnalyticsController;
use App\Http\Controllers\Guest\LandingController;
use App\Http\Controllers\Guest\PageController as GuestPageController;
use App\Http\Controllers\Guest\ServiceLogController;
use App\Http\Controllers\Guest\SitemapController;
use App\Http\Controllers\User\AccountLogController;
use App\Http\Controllers\User\DashboardController;
use App\Http\Controllers\User\DepositController;
use App\Http\Controllers\User\DepositHistoryController;
use App\Http\Controllers\User\GraphController;
use App\Http\Controllers\User\OrderController;
use App\Http\Controllers\User\OrderHistoryController;
use App\Http\Controllers\User\PreferenceController;
use App\Http\Controllers\User\ProfileController;
use App\Http\Controllers\User\RefillHistoryController;
use App\Http\Controllers\User\StaffController;
use App\Http\Controllers\User\TicketController;
use Illuminate\Support\Facades\Route;

// CI Auth::index: "/" adalah landing publik untuk tamu, Dashboard user bila sudah login.
Route::get('/', function () {
    if (auth('web')->check()) {
        return redirect('/dashboard');
    }

    return app(LandingController::class)();
})->name('guest.landing');
// Halaman publik turunan (CI Page::*). /price-list + alias /page/price-list agar nav lama tetap hidup.
Route::get('/price-list', [GuestPageController::class, 'priceList'])->name('guest.price-list');
Route::get('/page/price-list', [GuestPageController::class, 'priceList']);
Route::get('/page/{slug}', [GuestPageController::class, 'site'])
    ->where('slug', '[A-Za-z0-9\-_]+')
    ->name('guest.page');
// Monitor Layanan publik (porting endpoint CI /analytics-data).
Route::get('/analytics-data', [AnalyticsController::class, 'index'])->name('guest.analytics-data');
// Sitemap XML publik (hanya URL publik yang 200 tanpa login).
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

Route::middleware('guest')->group(function () {
    Route::get('/login', [UserAuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [UserAuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/register', [UserAuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [UserAuthController::class, 'register'])->middleware('throttle:register');
    // Link referral legacy /register/{username} (CI Auth::register($refferal)).
    Route::get('/register/{refferal}', [UserAuthController::class, 'showRegister'])->name('register.referral');
    Route::post('/register/{refferal}', [UserAuthController::class, 'register'])->middleware('throttle:register');
    // Login/daftar dengan Google (Laravel Socialite).
    Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])->name('auth.google.redirect');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');
    Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
        ->middleware('throttle:password-forgot')
        ->name('password.email');
    Route::get('/reset-password', [PasswordResetController::class, 'showReset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:password-reset')
        ->name('password.update');
});

Route::post('/logout', [UserAuthController::class, 'logout'])
    ->middleware('auth')
    ->name('logout');

Route::middleware(['auth', 'user.active'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('user.dashboard');

    Route::get('/order', [OrderController::class, 'create'])->name('user.order.create');
    Route::post('/order', [OrderController::class, 'store'])->name('user.order.store');

    Route::get('/order/history', [OrderHistoryController::class, 'index'])->name('user.order.history');
    Route::get('/order/history/{id}', [OrderHistoryController::class, 'show'])
        ->whereNumber('id')
        ->name('user.order.history.show');
    Route::post('/order/refill/{id}', [OrderHistoryController::class, 'refill'])
        ->whereNumber('id')
        ->name('user.order.refill');
    Route::post('/order/cancel/{id}', [OrderHistoryController::class, 'cancel'])
        ->whereNumber('id')
        ->name('user.order.cancel');

    Route::get('/deposit/new', [DepositController::class, 'create'])->name('user.deposit.create');
    Route::post('/deposit', [DepositController::class, 'store'])->name('user.deposit.store');
    Route::get('/deposit/{id}/invoice', [DepositController::class, 'invoice'])
        ->whereNumber('id')
        ->name('user.deposit.invoice');
    Route::post('/deposit/{id}/cancel', [DepositController::class, 'cancel'])
        ->whereNumber('id')
        ->name('user.deposit.cancel');

    Route::get('/deposit/history', [DepositHistoryController::class, 'index'])->name('user.deposit.history');
    Route::get('/deposit/history/{id}', [DepositHistoryController::class, 'show'])
        ->whereNumber('id')
        ->name('user.deposit.history.show');

    // Profil & preferensi akun (CI User::setting/mode/layout/read_popup/log_*).
    Route::get('/user/settings', [ProfileController::class, 'index'])->name('user.settings');
    Route::put('/user/settings', [ProfileController::class, 'update'])->name('user.settings.update');
    Route::put('/user/settings/password', [ProfileController::class, 'updatePassword'])->name('user.settings.password');
    Route::put('/user/preferences/mode', [PreferenceController::class, 'mode'])->name('user.preferences.mode');
    Route::put('/user/preferences/layout', [PreferenceController::class, 'layout'])->name('user.preferences.layout');
    Route::post('/user/read-popup', [PreferenceController::class, 'readPopup'])->name('user.read-popup');
    // Log milik user login (CI User::log_login/log_balance_usage) — halaman terpisah dari settings.
    Route::get('/user/log-login', [AccountLogController::class, 'loginLogs'])->name('user.log-login.index');
    Route::get('/user/log_login', [AccountLogController::class, 'loginLogs'])->name('user.log-login.legacy');
    Route::get('/user/log-balance-usage', [AccountLogController::class, 'balanceLogs'])->name('user.log-balance-usage.index');
    Route::get('/user/log_balance_usage', [AccountLogController::class, 'balanceLogs'])->name('user.log-balance-usage.legacy');

    // Staff / referral (CI Staff).
    Route::get('/staff/users/create', [StaffController::class, 'index'])->name('user.staff.index');
    Route::post('/staff/users', [StaffController::class, 'addUser'])->name('user.staff.add');
    Route::post('/staff/balance-transfer', [StaffController::class, 'balanceTransfer'])->name('user.staff.transfer');
    Route::get('/staff/referral', [StaffController::class, 'referral'])->name('user.staff.referral');

    // Halaman user yang butuh login (CI Page::info/hof/monitoring) + favorit layanan.
    Route::get('/info', [GuestPageController::class, 'info'])->name('guest.info');
    Route::get('/hall-of-fame', [GuestPageController::class, 'hallOfFame'])->name('guest.hall-of-fame');
    Route::get('/hall-of-fame/{period}', [GuestPageController::class, 'hallOfFame'])
        ->where('period', '[A-Za-z]+')
        ->name('guest.hall-of-fame.period');
    Route::get('/monitoring', [GuestPageController::class, 'monitoring'])->name('guest.monitoring');
    Route::post('/services/{id}/favorite', [GuestPageController::class, 'favorite'])
        ->whereNumber('id')
        ->name('guest.services.favorite');
    Route::delete('/services/{id}/favorite', [GuestPageController::class, 'unfavorite'])
        ->whereNumber('id')
        ->name('guest.services.unfavorite');

    // Riwayat refill, data grafik, dan log layanan (CI Order::refill_history/graph, Deposit::graph, Page::service_log).
    Route::get('/order/refill-history', [RefillHistoryController::class, 'index'])->name('user.order.refill-history');
    Route::get('/order/graph', [GraphController::class, 'orderGraph'])->name('user.order.graph');
    Route::get('/deposit/graph', [GraphController::class, 'depositGraph'])->name('user.deposit.graph');
    Route::get('/service-log', [ServiceLogController::class, 'index'])->name('user.service-log');

    Route::get('/ticket', [TicketController::class, 'index'])->name('user.ticket.index');
    Route::get('/ticket/create', [TicketController::class, 'create'])->name('user.ticket.create');
    Route::post('/ticket', [TicketController::class, 'store'])->name('user.ticket.store');
    Route::get('/ticket/{id}', [TicketController::class, 'show'])
        ->whereNumber('id')
        ->name('user.ticket.show');
    Route::post('/ticket/{id}/reply', [TicketController::class, 'reply'])
        ->whereNumber('id')
        ->name('user.ticket.reply');
});

Route::prefix('admin')->name('admin.')->group(function () {
    Route::get('/login', [AdminAuthController::class, 'showLogin'])
        ->middleware('guest:admin')
        ->name('login');
    Route::post('/login', [AdminAuthController::class, 'login'])
        ->middleware(['guest:admin', 'throttle:admin-login']);
    Route::post('/logout', [AdminAuthController::class, 'logout'])
        ->middleware('auth:admin')
        ->name('logout');

    Route::get('/', [AdminDashboardController::class, 'index'])
        ->middleware('auth:admin')
        ->name('dashboard');

    /*
    |--------------------------------------------------------------------------
    | Modul admin (porting admin/*.php CI)
    |--------------------------------------------------------------------------
    | Semua route di bawah wajib guard auth:admin. Path mengikuti sidebar
    | AdminLayout (/admin/user, /admin/service, dst) agar navigasi konsisten.
    */

    Route::middleware('auth:admin')->group(function () {
        // Users, Hall of Fame, dan akun admin — owner-only (legacy CI).
        Route::middleware('admin.owner')->group(function () {
            // Users (CI admin/User)
            Route::get('/user', [AdminUserController::class, 'index'])->name('user.index');
            Route::get('/user/create', [AdminUserController::class, 'create'])->name('user.create');
            Route::post('/user', [AdminUserController::class, 'store'])->name('user.store');
            Route::get('/user/{id}', [AdminUserController::class, 'show'])->whereNumber('id')->name('user.show');
            Route::get('/user/{id}/edit', [AdminUserController::class, 'edit'])->whereNumber('id')->name('user.edit');
            Route::match(['put', 'patch'], '/user/{id}', [AdminUserController::class, 'update'])->whereNumber('id')->name('user.update');
            Route::delete('/user/{id}', [AdminUserController::class, 'destroy'])->whereNumber('id')->name('user.destroy');
            Route::post('/user/{id}/status', [AdminUserController::class, 'toggleStatus'])->whereNumber('id')->name('user.status');
            Route::post('/user/{id}/verif', [AdminUserController::class, 'toggleVerif'])->whereNumber('id')->name('user.verif');
            Route::post('/user/{id}/generate-api-key', [AdminUserController::class, 'generateApiKey'])->whereNumber('id')->name('user.generate-api-key');

            // Hall of Fame admin (CI admin/User::hof).
            Route::get('/hall-of-fame', [AdminHallOfFameController::class, 'index'])->name('hall-of-fame.index');
            Route::get('/user/hof', [AdminHallOfFameController::class, 'index'])->name('user.hof');

            // Admin accounts (CI admin/Admin).
            Route::get('/admin', [AdminAccountController::class, 'index'])->name('admin.index');
            Route::get('/admin/create', [AdminAccountController::class, 'create'])->name('admin.create');
            Route::post('/admin', [AdminAccountController::class, 'store'])->name('admin.store');
            Route::get('/admin/{id}/edit', [AdminAccountController::class, 'edit'])->whereNumber('id')->name('admin.edit');
            Route::match(['put', 'patch'], '/admin/{id}', [AdminAccountController::class, 'update'])->whereNumber('id')->name('admin.update');
            Route::delete('/admin/{id}', [AdminAccountController::class, 'destroy'])->whereNumber('id')->name('admin.destroy');
        });

        // Services & kategori layanan — owner-only (legacy CI).
        Route::middleware('admin.owner')->group(function () {
            // Services (CI admin/Service)
            Route::get('/service', [AdminServiceController::class, 'index'])->name('service.index');
            Route::get('/service/create', [AdminServiceController::class, 'create'])->name('service.create');
            Route::post('/service', [AdminServiceController::class, 'store'])->name('service.store');
            Route::get('/service/{id}', [AdminServiceController::class, 'show'])->whereNumber('id')->name('service.show');
            Route::get('/service/{id}/edit', [AdminServiceController::class, 'edit'])->whereNumber('id')->name('service.edit');
            Route::match(['put', 'patch'], '/service/{id}', [AdminServiceController::class, 'update'])->whereNumber('id')->name('service.update');
            Route::delete('/service/{id}', [AdminServiceController::class, 'destroy'])->whereNumber('id')->name('service.destroy');
            Route::post('/service/{id}/status', [AdminServiceController::class, 'toggleStatus'])->whereNumber('id')->name('service.status');
            Route::post('/service/bulk', [AdminServiceController::class, 'bulkAction'])->name('service.bulk');

            // Log perubahan layanan (CI Page::service_log) — owner-only.
            Route::get('/service-log', [ServiceLogController::class, 'index'])->name('service-log.index');

            // Service categories (CI admin/Service_category)
            Route::get('/service-category', [AdminServiceCategoryController::class, 'index'])->name('service-category.index');
            Route::get('/service-category/get-data', [AdminServiceCategoryController::class, 'getData'])->name('service-category.get-data');
            Route::get('/service-category/create', [AdminServiceCategoryController::class, 'create'])->name('service-category.create');
            Route::post('/service-category', [AdminServiceCategoryController::class, 'store'])->name('service-category.store');
            Route::get('/service-category/{id}/edit', [AdminServiceCategoryController::class, 'edit'])->whereNumber('id')->name('service-category.edit');
            Route::match(['put', 'patch'], '/service-category/{id}', [AdminServiceCategoryController::class, 'update'])->whereNumber('id')->name('service-category.update');
            Route::delete('/service-category/{id}', [AdminServiceCategoryController::class, 'destroy'])->whereNumber('id')->name('service-category.destroy');
            Route::post('/service-category/bulk-delete', [AdminServiceCategoryController::class, 'bulkDestroy'])->name('service-category.bulk-delete');
            Route::post('/service-category/reorder', [AdminServiceCategoryController::class, 'reorder'])->name('service-category.reorder');
        });

        // Orders (CI admin/Order): index/detail boleh non-owner, aksi lain owner-only.
        Route::get('/order', [AdminOrderController::class, 'index'])->name('order.index');
        Route::get('/monitoring', [GuestPageController::class, 'monitoring'])->name('monitoring.index');
        Route::middleware('admin.owner')->group(function () {
            Route::get('/order/report', [AdminOrderReportController::class, 'index'])->name('order.report');
            Route::match(['get', 'post'], '/order/mass-edit', [AdminOrderController::class, 'massEdit'])->name('order.mass-edit');
            Route::match(['get', 'post'], '/order/mass_edit', [AdminOrderController::class, 'massEdit'])->name('order.mass-edit.legacy');
            Route::post('/order/bulk-update', [AdminOrderController::class, 'bulkUpdate'])->name('order.bulk-update');
        });
        Route::get('/order/{id}', [AdminOrderController::class, 'show'])->whereNumber('id')->name('order.show');
        Route::middleware('admin.owner')->group(function () {
            Route::post('/order/{id}/status', [AdminOrderController::class, 'updateStatus'])->whereNumber('id')->name('order.status');
            Route::post('/order/{id}/refund', [AdminOrderController::class, 'refund'])->whereNumber('id')->name('order.refund');
            Route::post('/order/{id}/force-refill', [AdminOrderController::class, 'forceRefill'])->whereNumber('id')->name('order.force-refill');
            Route::post('/order/{id}/force-cancel', [AdminOrderController::class, 'forceCancel'])->whereNumber('id')->name('order.force-cancel');
            Route::delete('/order/{id}', [AdminOrderController::class, 'destroy'])->whereNumber('id')->name('order.destroy');
        });

        // Laporan deposit tetap boleh non-owner (perilaku legacy yang dipertahankan test).
        Route::get('/deposit/report', [AdminDepositReportController::class, 'index'])->name('deposit.report');

        // Laporan gaya wuzzuser: owner-only.
        Route::middleware('admin.owner')->group(function () {
            Route::get('/profit-loss', [AdminProfitLossController::class, 'index'])->name('profit-loss.index');
            Route::get('/profit-loss/export', [AdminProfitLossController::class, 'export'])->name('profit-loss.export');
            Route::get('/orders/report', [AdminOrderReportController::class, 'report'])->name('orders.report');
            Route::get('/deposits/report', [AdminDepositReportController::class, 'report'])->name('deposits.report');
        });

        // Deposits & deposit methods — owner-only (legacy CI).
        Route::middleware('admin.owner')->group(function () {
            Route::get('/deposit', [AdminDepositController::class, 'index'])->name('deposit.index');
            Route::get('/deposit/direct', [AdminDirectDepositController::class, 'index'])->name('deposit.direct');
            Route::post('/deposit/direct', [AdminDirectDepositController::class, 'store'])->name('deposit.direct.store');
            Route::get('/deposit/{id}', [AdminDepositController::class, 'show'])->whereNumber('id')->name('deposit.show');
            Route::post('/deposit/{id}/confirm', [AdminDepositController::class, 'confirm'])->whereNumber('id')->name('deposit.confirm');
            Route::post('/deposit/{id}/status', [AdminDepositController::class, 'updateStatus'])->whereNumber('id')->name('deposit.status');
            Route::delete('/deposit/{id}', [AdminDepositController::class, 'destroy'])->whereNumber('id')->name('deposit.destroy');

            // Deposit methods (CI admin/Deposit_method)
            Route::get('/deposit-method', [AdminDepositMethodController::class, 'index'])->name('deposit-method.index');
            Route::get('/deposit-method/create', [AdminDepositMethodController::class, 'create'])->name('deposit-method.create');
            Route::post('/deposit-method', [AdminDepositMethodController::class, 'store'])->name('deposit-method.store');
            Route::get('/deposit-method/{id}/edit', [AdminDepositMethodController::class, 'edit'])->whereNumber('id')->name('deposit-method.edit');
            // Edit.jsx mengirim POST (bukan PUT) karena form membawa file; terima keduanya.
            Route::match(['post', 'put', 'patch'], '/deposit-method/{id}', [AdminDepositMethodController::class, 'update'])->whereNumber('id')->name('deposit-method.update');
            Route::delete('/deposit-method/{id}', [AdminDepositMethodController::class, 'destroy'])->whereNumber('id')->name('deposit-method.destroy');
            Route::post('/deposit-method/{id}/toggle-status', [AdminDepositMethodController::class, 'toggleStatus'])->whereNumber('id')->name('deposit-method.toggle-status');
        });

        // Tickets (CI admin/Ticket)
        Route::get('/ticket', [AdminTicketController::class, 'index'])->name('ticket.index');
        Route::post('/ticket/bulk-delete', [AdminTicketController::class, 'bulkDestroy'])->name('ticket.bulk-delete');
        Route::get('/ticket/{id}', [AdminTicketController::class, 'show'])->whereNumber('id')->name('ticket.show');
        Route::get('/ticket/{id}/reply', [AdminTicketController::class, 'showReply'])->whereNumber('id')->name('ticket.reply.show');
        Route::post('/ticket/{id}/reply', [AdminTicketController::class, 'reply'])->whereNumber('id')->name('ticket.reply');
        Route::post('/ticket/{id}/status', [AdminTicketController::class, 'updateStatus'])->whereNumber('id')->name('ticket.status');
        Route::delete('/ticket/{id}', [AdminTicketController::class, 'destroy'])->whereNumber('id')->name('ticket.destroy');

        // Log saldo, provider upstream, fetch layanan, website config, konten situs,
        // harga khusus, gateway SMS, rekening bank, lokasi user, access — owner-only (legacy CI).
        Route::middleware('admin.owner')->group(function () {
            // Log saldo (CI admin/Log_balance_usage)
            Route::get('/balance-log', [AdminLogBalanceUsageController::class, 'index'])->name('balance-log.index');

            // Provider upstream (CI admin/Api + admin/Apis)
            Route::get('/api-providers', [AdminApiProviderController::class, 'index'])->name('api-providers.index');
            Route::get('/api-providers/create', [AdminApiProviderController::class, 'create'])->name('api-providers.create');
            Route::post('/api-providers', [AdminApiProviderController::class, 'store'])->name('api-providers.store');
            Route::get('/api-providers/{id}', [AdminApiProviderController::class, 'show'])->whereNumber('id')->name('api-providers.show');
            Route::get('/api-providers/{id}/edit', [AdminApiProviderController::class, 'edit'])->whereNumber('id')->name('api-providers.edit');
            Route::match(['put', 'patch'], '/api-providers/{id}', [AdminApiProviderController::class, 'update'])->whereNumber('id')->name('api-providers.update');
            Route::delete('/api-providers/{id}', [AdminApiProviderController::class, 'destroy'])->whereNumber('id')->name('api-providers.destroy');
            Route::post('/api-providers/{id}/status', [AdminApiProviderController::class, 'toggleStatus'])->whereNumber('id')->name('api-providers.status');
            Route::post('/api-providers/{id}/profile', [AdminApiProviderController::class, 'profile'])->whereNumber('id')->name('api-providers.profile');

            // Log respon API provider upstream (CI admin/Service/Provider/Response) — owner-only.
            Route::get('/services/providers/response', [ProviderResponseController::class, 'index'])->name('provider-responses.index');

            // Fetch layanan provider (CI Fetch_service_* + Get_services) — owner-only ditegakkan controller.
            Route::get('/fetch-service/by-id', [AdminServiceFetchController::class, 'byId'])->name('fetch-service.by-id');
            Route::post('/fetch-service/by-id/fetch', [AdminServiceFetchController::class, 'fetchById'])->name('fetch-service.by-id.fetch');
            Route::get('/fetch-service/single', [AdminServiceFetchController::class, 'single'])->name('fetch-service.single');
            Route::post('/fetch-service/single/categories', [AdminServiceFetchController::class, 'singleCategories'])->name('fetch-service.single.categories');
            Route::post('/fetch-service/single/services', [AdminServiceFetchController::class, 'singleServices'])->name('fetch-service.single.services');
            Route::post('/fetch-service/single/import', [AdminServiceFetchController::class, 'singleImport'])->name('fetch-service.single.import');
            Route::get('/fetch-service/cat-on-cat', [AdminServiceFetchController::class, 'catOnCat'])->name('fetch-service.cat-on-cat');
            Route::post('/fetch-service/cat-on-cat/categories', [AdminServiceFetchController::class, 'catOnCatCategories'])->name('fetch-service.cat-on-cat.categories');
            Route::post('/fetch-service/cat-on-cat/import', [AdminServiceFetchController::class, 'catOnCatImport'])->name('fetch-service.cat-on-cat.import');
            Route::get('/fetch-service/massal-by-category', [AdminServiceFetchController::class, 'massalByCategory'])->name('fetch-service.massal-by-category');
            Route::post('/fetch-service/massal-by-category/categories', [AdminServiceFetchController::class, 'massalByCategoryCategories'])->name('fetch-service.massal-by-category.categories');
            Route::post('/fetch-service/massal-by-category/import', [AdminServiceFetchController::class, 'massalByCategoryImport'])->name('fetch-service.massal-by-category.import');
            Route::get('/fetch-service/massal', [AdminServiceFetchController::class, 'massal'])->name('fetch-service.massal');
            Route::post('/fetch-service/massal/import', [AdminServiceFetchController::class, 'massalImport'])->name('fetch-service.massal.import');
            Route::get('/fetch-service/get-services', [AdminServiceFetchController::class, 'getServices'])->name('fetch-service.get-services');
            Route::post('/fetch-service/get-services/fetch', [AdminServiceFetchController::class, 'getServicesFetch'])->name('fetch-service.get-services.fetch');
            Route::post('/fetch-service/get-services/import', [AdminServiceFetchController::class, 'getServicesImport'])->name('fetch-service.get-services.import');

            // Website config (CI admin/Website_config)
            Route::get('/website-config', [AdminWebsiteConfigController::class, 'index'])->name('website-config.index');
            Route::post('/website-config', [AdminWebsiteConfigController::class, 'update'])->name('website-config.update');
            Route::post('/website-config/smtp-test', [AdminWebsiteConfigController::class, 'smtpTest'])->name('website-config.smtp-test');
            Route::post('/website-config/cdn-test', [AdminWebsiteConfigController::class, 'cdnTest'])->name('website-config.cdn-test');

            // Konten situs (CI admin/Banner, Page, Info, Auto_desc, Replace_keyword, Service_recommended)
            Route::get('/banner', [AdminBannerController::class, 'index'])->name('banner.index');
            Route::get('/banner/create', [AdminBannerController::class, 'create'])->name('banner.create');
            Route::post('/banner', [AdminBannerController::class, 'store'])->name('banner.store');
            Route::get('/banner/{id}/edit', [AdminBannerController::class, 'edit'])->whereNumber('id')->name('banner.edit');
            Route::match(['put', 'patch'], '/banner/{id}', [AdminBannerController::class, 'update'])->whereNumber('id')->name('banner.update');
            Route::delete('/banner/{id}', [AdminBannerController::class, 'destroy'])->whereNumber('id')->name('banner.destroy');

            Route::get('/page', [AdminPageController::class, 'index'])->name('page.index');
            Route::get('/page/create', [AdminPageController::class, 'create'])->name('page.create');
            Route::post('/page', [AdminPageController::class, 'store'])->name('page.store');
            Route::get('/page/{id}/edit', [AdminPageController::class, 'edit'])->whereNumber('id')->name('page.edit');
            Route::match(['put', 'patch'], '/page/{id}', [AdminPageController::class, 'update'])->whereNumber('id')->name('page.update');
            Route::delete('/page/{id}', [AdminPageController::class, 'destroy'])->whereNumber('id')->name('page.destroy');

            Route::get('/info', [AdminInfoController::class, 'index'])->name('info.index');
            Route::get('/info/create', [AdminInfoController::class, 'create'])->name('info.create');
            Route::post('/info', [AdminInfoController::class, 'store'])->name('info.store');
            Route::get('/info/{id}/edit', [AdminInfoController::class, 'edit'])->whereNumber('id')->name('info.edit');
            Route::match(['put', 'patch'], '/info/{id}', [AdminInfoController::class, 'update'])->whereNumber('id')->name('info.update');
            Route::delete('/info/{id}', [AdminInfoController::class, 'destroy'])->whereNumber('id')->name('info.destroy');

            Route::get('/auto-desc', [AdminAutoDescController::class, 'index'])->name('auto-desc.index');
            Route::get('/auto-desc/create', [AdminAutoDescController::class, 'create'])->name('auto-desc.create');
            Route::post('/auto-desc', [AdminAutoDescController::class, 'store'])->name('auto-desc.store');
            Route::get('/auto-desc/{id}/edit', [AdminAutoDescController::class, 'edit'])->whereNumber('id')->name('auto-desc.edit');
            Route::match(['put', 'patch'], '/auto-desc/{id}', [AdminAutoDescController::class, 'update'])->whereNumber('id')->name('auto-desc.update');
            Route::delete('/auto-desc/{id}', [AdminAutoDescController::class, 'destroy'])->whereNumber('id')->name('auto-desc.destroy');
            Route::post('/auto-desc/bulk-delete', [AdminAutoDescController::class, 'bulkDestroy'])->name('auto-desc.bulk-delete');

            Route::get('/replace-keyword', [AdminReplaceKeywordController::class, 'index'])->name('replace-keyword.index');
            Route::get('/replace-keyword/create', [AdminReplaceKeywordController::class, 'create'])->name('replace-keyword.create');
            Route::post('/replace-keyword', [AdminReplaceKeywordController::class, 'store'])->name('replace-keyword.store');
            Route::get('/replace-keyword/{id}/edit', [AdminReplaceKeywordController::class, 'edit'])->whereNumber('id')->name('replace-keyword.edit');
            Route::match(['put', 'patch'], '/replace-keyword/{id}', [AdminReplaceKeywordController::class, 'update'])->whereNumber('id')->name('replace-keyword.update');
            Route::delete('/replace-keyword/{id}', [AdminReplaceKeywordController::class, 'destroy'])->whereNumber('id')->name('replace-keyword.destroy');
            Route::post('/replace-keyword/bulk-delete', [AdminReplaceKeywordController::class, 'bulkDestroy'])->name('replace-keyword.bulk-delete');

            Route::get('/service-recommended', [AdminServiceRecommendedController::class, 'index'])->name('service-recommended.index');
            Route::get('/service-recommended/service-list', [AdminServiceRecommendedController::class, 'serviceList'])->name('service-recommended.service-list');
            Route::get('/service-recommended/create', [AdminServiceRecommendedController::class, 'create'])->name('service-recommended.create');
            Route::post('/service-recommended', [AdminServiceRecommendedController::class, 'store'])->name('service-recommended.store');
            Route::get('/service-recommended/{id}/edit', [AdminServiceRecommendedController::class, 'edit'])->whereNumber('id')->name('service-recommended.edit');
            Route::match(['put', 'patch'], '/service-recommended/{id}', [AdminServiceRecommendedController::class, 'update'])->whereNumber('id')->name('service-recommended.update');
            Route::delete('/service-recommended/{id}', [AdminServiceRecommendedController::class, 'destroy'])->whereNumber('id')->name('service-recommended.destroy');
            Route::post('/service-recommended/bulk-delete', [AdminServiceRecommendedController::class, 'bulkDestroy'])->name('service-recommended.bulk-delete');

            // Harga khusus, gateway SMS, rekening bank, lokasi user, access
            Route::get('/custom-prices', [AdminCustomPriceController::class, 'index'])->name('custom-prices.index');
            Route::get('/custom-prices/create', [AdminCustomPriceController::class, 'create'])->name('custom-prices.create');
            Route::post('/custom-prices', [AdminCustomPriceController::class, 'store'])->name('custom-prices.store');
            Route::get('/custom-prices/{id}/edit', [AdminCustomPriceController::class, 'edit'])->whereNumber('id')->name('custom-prices.edit');
            Route::match(['put', 'patch'], '/custom-prices/{id}', [AdminCustomPriceController::class, 'update'])->whereNumber('id')->name('custom-prices.update');
            Route::delete('/custom-prices/{id}', [AdminCustomPriceController::class, 'destroy'])->whereNumber('id')->name('custom-prices.destroy');

            Route::get('/sms-gateways', [AdminSmsGatewayController::class, 'index'])->name('sms-gateways.index');
            Route::get('/sms-gateways/create', [AdminSmsGatewayController::class, 'create'])->name('sms-gateways.create');
            Route::post('/sms-gateways', [AdminSmsGatewayController::class, 'store'])->name('sms-gateways.store');
            Route::get('/sms-gateways/{id}/edit', [AdminSmsGatewayController::class, 'edit'])->whereNumber('id')->name('sms-gateways.edit');
            Route::match(['put', 'patch'], '/sms-gateways/{id}', [AdminSmsGatewayController::class, 'update'])->whereNumber('id')->name('sms-gateways.update');
            Route::delete('/sms-gateways/{id}', [AdminSmsGatewayController::class, 'destroy'])->whereNumber('id')->name('sms-gateways.destroy');

            Route::get('/bank-accounts', [AdminBankAccountController::class, 'index'])->name('bank-accounts.index');
            Route::get('/bank-accounts/create', [AdminBankAccountController::class, 'create'])->name('bank-accounts.create');
            Route::post('/bank-accounts', [AdminBankAccountController::class, 'store'])->name('bank-accounts.store');
            Route::get('/bank-accounts/{id}/edit', [AdminBankAccountController::class, 'edit'])->whereNumber('id')->name('bank-accounts.edit');
            Route::match(['put', 'patch'], '/bank-accounts/{id}', [AdminBankAccountController::class, 'update'])->whereNumber('id')->name('bank-accounts.update');
            Route::delete('/bank-accounts/{id}', [AdminBankAccountController::class, 'destroy'])->whereNumber('id')->name('bank-accounts.destroy');
            // Aksi provider: panggilan gateway aktif normal (tanpa gate env).
            Route::post('/bank-accounts/borneo-gateway', [AdminBankAccountController::class, 'borneoGateway'])->name('bank-accounts.borneo');
            Route::post('/bank-accounts/cek-mutasi', [AdminBankAccountController::class, 'cekMutasi'])->name('bank-accounts.cek-mutasi');
            Route::post('/bank-accounts/gopay', [AdminBankAccountController::class, 'gopay'])->name('bank-accounts.gopay');
            Route::post('/bank-accounts/ovo', [AdminBankAccountController::class, 'ovo'])->name('bank-accounts.ovo');
            Route::post('/bank-accounts/bca', [AdminBankAccountController::class, 'bca'])->name('bank-accounts.bca');

            Route::get('/location-users', [AdminLocationUserController::class, 'index'])->name('location-users.index');
            Route::get('/access', [AccessController::class, 'index'])->name('access.index');
        });

        // Pemetaan provider: seluruh modul mapping (order/profile/service/
        // status/cancel/refill/refill-status) owner-only.
        Route::middleware('admin.owner')->group(function () {
            $ownerApiMappings = [
                'api-order' => AdminApiOrderController::class,
                'api-profile' => AdminApiProfileController::class,
                'api-service' => AdminApiServiceController::class,
                'api-status' => AdminApiStatusController::class,
                'api-cancel' => AdminApiCancelController::class,
                'api-refill' => AdminApiRefillController::class,
                'api-refill-status' => AdminApiRefillStatusController::class,
            ];

            foreach ($ownerApiMappings as $path => $controller) {
                Route::get('/'.$path, [$controller, 'index'])->name($path.'.index');
                Route::get('/'.$path.'/create', [$controller, 'create'])->name($path.'.create');
                Route::post('/'.$path, [$controller, 'store'])->name($path.'.store');
                Route::get('/'.$path.'/{id}/edit', [$controller, 'edit'])->whereNumber('id')->name($path.'.edit');
                Route::match(['put', 'patch'], '/'.$path.'/{id}', [$controller, 'update'])->whereNumber('id')->name($path.'.update');
                Route::delete('/'.$path.'/{id}', [$controller, 'destroy'])->whereNumber('id')->name($path.'.destroy');
            }
        });

        // Log & refill (CI admin/Log_*, Refill, Refferal, Request) — owner-only.
        Route::middleware('admin.owner')->group(function () {
            Route::get('/bank-mutation', [AdminLogBankMutationController::class, 'index'])->name('bank-mutation.index');
            Route::get('/login-admin-log', [AdminLogLoginAdminController::class, 'index'])->name('login-admin-log.index');
            Route::get('/login-user-log', [AdminLogLoginUserController::class, 'index'])->name('login-user-log.index');
            Route::get('/register-log', [AdminLogRegisterUserController::class, 'index'])->name('register-log.index');
            Route::get('/sms-log', [AdminLogSmsController::class, 'index'])->name('sms-log.index');
            Route::get('/refill', [AdminRefillController::class, 'index'])->name('refill.index');
            Route::post('/refill/filter', [AdminRefillController::class, 'filter'])->name('refill.filter');
            Route::get('/refill/{id}', [AdminRefillController::class, 'show'])->whereNumber('id')->name('refill.show');
            Route::post('/refill/{id}/status', [AdminRefillController::class, 'updateStatus'])->whereNumber('id')->name('refill.status');
            Route::delete('/refill/{id}', [AdminRefillController::class, 'destroy'])->whereNumber('id')->name('refill.destroy');
            Route::get('/referral', [AdminReferralController::class, 'index'])->name('referral.index');
            Route::get('/request-user', [AdminRequestUserController::class, 'index'])->name('request-user.index');
        });
    });
});

// Dokumentasi API (CI Api::documentation/documentationv2) — Inertia, butuh sesi untuk menampilkan kredensial pemilik.
Route::get('/api/documentation', [LegacyApiExtraController::class, 'documentation'])->name('api.documentation');
Route::get('/api/documentationv2', [LegacyApiExtraController::class, 'documentationv2'])->name('api.documentationv2');
// Regenerate api key: hanya POST + sesi login web (tombol di halaman dokumentasi).
Route::post('/api/regenerate', [LegacyApiExtraController::class, 'regenerate'])
    ->middleware('auth')
    ->name('api.regenerate');

// FlazPay create (CI request/Deposit::new cabang FlazPay) — user membuat/melanjutkan transaksi.
Route::post('/flazpay/create', [FlazpayCreateController::class, 'create'])
    ->middleware(['auth', 'user.active'])
    ->name('flazpay.create');

// Polling status order (CI Mani::status) — dilindungi admin/token internal
// (fail-closed bila token kosong) dan dibatasi throttling.
Route::match(['get', 'post'], '/mani/status', [ManiController::class, 'status'])
    ->middleware(['mani.access', 'throttle:mani-status'])
    ->name('mani.status');

/*
|--------------------------------------------------------------------------
| Endpoint AJAX legacy /request/* (kontrak dibekukan untuk klien lama)
|--------------------------------------------------------------------------
| Controller menegakkan kebutuhan login sendiri dan selalu membalas JSON
| ala CI; route sengaja tanpa middleware auth (redirect HTML akan merusak
| kontrak JSON). CSRF tetap berlaku dari grup web (token ikut dikirim JS lama).
*/

// User nonaktif yang masih membawa sesi lama ditolak/di-logout middleware;
// guest tetap lolos ke controller auth masing-masing.
Route::middleware(['user.active', 'throttle:legacy-request'])->group(function () {
    // Auth AJAX (CI request/Auth)
    Route::post('/request/auth/login', [LegacyAuthAjaxController::class, 'login'])
        ->middleware('throttle:login')
        ->name('ajax.auth.login');
    Route::post('/request/auth/pin', [LegacyAuthAjaxController::class, 'pin'])
        ->middleware('throttle:pin')
        ->name('ajax.auth.pin');
    Route::post('/request/auth/register', [LegacyAuthAjaxController::class, 'register'])
        ->middleware('throttle:register')
        ->name('ajax.auth.register');
    Route::post('/request/auth/register/{refferal}', [LegacyAuthAjaxController::class, 'register'])
        ->middleware('throttle:register');
    Route::post('/request/auth/forgot_password', [LegacyAuthAjaxController::class, 'forgotPassword'])
        ->middleware('throttle:password-forgot')
        ->name('ajax.auth.forgot-password');
    Route::post('/request/auth/reset_password', [LegacyAuthAjaxController::class, 'resetPassword'])
        ->middleware('throttle:password-reset')
        ->name('ajax.auth.reset-password');
    Route::post('/request/auth/reset_password/{token}', [LegacyAuthAjaxController::class, 'resetPassword'])
        ->middleware('throttle:password-reset');

    // Kategori & layanan AJAX (CI request/Category, request/Service) — publik seperti CI.
    Route::match(['get', 'post'], '/request/category/list', [LegacyServiceAjaxController::class, 'categoryList'])->name('ajax.categories.list');
    Route::match(['get', 'post'], '/request/service/search', [LegacyServiceAjaxController::class, 'search'])->name('ajax.services.search');
    Route::match(['get', 'post'], '/request/service/price_list', [LegacyServiceAjaxController::class, 'priceList'])->name('ajax.services.price-list');
    Route::match(['get', 'post'], '/request/service/service_description', [LegacyServiceAjaxController::class, 'serviceDescription'])->name('ajax.services.description');
    Route::match(['get', 'post'], '/request/service/service_description/{id}', [LegacyServiceAjaxController::class, 'serviceDescription'])->whereNumber('id');
    Route::match(['get', 'post'], '/request/service/list', [LegacyServiceAjaxController::class, 'list'])->name('ajax.services.list');
    Route::match(['get', 'post'], '/request/service/detail', [LegacyServiceAjaxController::class, 'detail'])->name('ajax.services.detail');
    Route::match(['get', 'post'], '/request/service/price', [LegacyServiceAjaxController::class, 'price'])->name('ajax.services.price');

    // Metode deposit AJAX (CI request/Methode_deposit) — wajib login, ditegakkan controller.
    Route::match(['get', 'post'], '/request/methode_deposit/list', [LegacyDepositMethodAjaxController::class, 'list'])->name('ajax.deposit-methods.list');
    Route::match(['get', 'post'], '/request/methode_deposit/detail', [LegacyDepositMethodAjaxController::class, 'detail'])->name('ajax.deposit-methods.detail');
    Route::match(['get', 'post'], '/request/methode_deposit/get_balance', [LegacyDepositMethodAjaxController::class, 'getBalance'])->name('ajax.deposit-methods.balance');

    // Tulis AJAX (CI request/Deposit, request/Order, request/Staff, request/Ticket).
    Route::post('/request/deposit/new', [LegacyWriteAjaxController::class, 'depositNew'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.deposits.new');
    Route::post('/request/order/single', [LegacyWriteAjaxController::class, 'orderSingle'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.orders.single');
    Route::post('/request/order/massal', [LegacyWriteAjaxController::class, 'orderMassal'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.orders.massal');
    Route::post('/request/staff/add_user', [LegacyWriteAjaxController::class, 'staffAddUser'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.staff.add-user');
    Route::post('/request/staff/balance_transfer', [LegacyWriteAjaxController::class, 'staffBalanceTransfer'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.staff.balance-transfer');
    Route::post('/request/ticket/new', [LegacyWriteAjaxController::class, 'ticketNew'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.tickets.new');
    Route::post('/request/ticket/reply', [LegacyWriteAjaxController::class, 'ticketReply'])
        ->middleware('throttle:legacy-write')
        ->name('ajax.tickets.reply');
});

// Callback gateway pembayaran (URL dibekukan dari CI lama; CSRF exception di bootstrap/app.php).
Route::post('/callback/tripay', [GatewayCallbackController::class, 'tripay'])->name('callback.tripay');
// GoPay (server.js) nonaktif secara default: route tidak didaftarkan bila
// flag false, sehingga POST /callback/gopay menghasilkan 404. Aktifkan hanya
// bila server.js memang dipakai dan secret gopay_callback_secret sudah terisi
// di website_config (dikelola lewat admin Website Config).
if (config('flazpedia.gopay_callback_enabled', false)) {
    Route::post('/callback/gopay', [GatewayCallbackController::class, 'gopay'])->name('callback.gopay');
}
Route::post('/notif/flazpay', [GatewayCallbackController::class, 'notifFlazpay'])->name('notif.flazpay');

// Notif mutasi bank/e-money (URL dibekukan dari CI Notif; CSRF exception /notif/*).
Route::post('/notif/gomerchant', [MutationNotifController::class, 'gomerchant'])->name('notif.gomerchant');
Route::post('/notif/spay', [MutationNotifController::class, 'spay'])->name('notif.spay');
Route::post('/notif/dana', [MutationNotifController::class, 'dana'])->name('notif.dana');
Route::post('/notif/ovo', [MutationNotifController::class, 'ovo'])->name('notif.ovo');
Route::post('/notif/gopay', [MutationNotifController::class, 'gopay'])->name('notif.gopay');
Route::post('/notif/blubca', [MutationNotifController::class, 'blubca'])->name('notif.blubca');
Route::post('/notif/jago', [MutationNotifController::class, 'jago'])->name('notif.jago');
Route::post('/notif/neo', [MutationNotifController::class, 'neo'])->name('notif.neo');
Route::post('/notif/seabank', [MutationNotifController::class, 'seabank'])->name('notif.seabank');
Route::match(['get', 'post'], '/notif/listener', [MutationNotifController::class, 'listener'])->name('notif.listener');
