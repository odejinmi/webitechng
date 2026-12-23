<?php

use Illuminate\Support\Facades\Route;

Route::get('security/public-key', 'Api\Mobile\SecurityController@publicKey')->name('api.user.security.public-key');

Route::namespace('Api\Auth')->name('api.user.')->group(function () {
    Route::post('login', 'LoginController@login')->middleware('throttle:login')->name('login');
    Route::post('google-login', 'LoginController@handleGoogleCallback')->name('google.login');
    Route::post('register', 'RegisterController@register')
        ->middleware(['registration.status', 'throttle:registration'])
        ->name('register');

    Route::prefix('password')->name('password.')->group(function () {
        Route::post('email', 'ForgotPasswordController@sendResetCodeEmail')->middleware('throttle:password-reset')->name('email');
        Route::post('verify-code', 'ForgotPasswordController@verifyCode')->middleware('throttle:password-reset')->name('verify.code');
        Route::post('reset', 'ResetPasswordController@reset')->middleware('throttle:password-reset')->name('update');
    });
});

Route::namespace('User\Auth')->name('api.user.')->group(function () {
    Route::post('check-mail', 'RegisterController@checkUser')->middleware('throttle:registration')->name('checkUser');
});

Route::middleware(['auth:sanctum', 'latest.api.token'])->name('api.user.')->group(function () {
    Route::post('logout', 'Api\Auth\LoginController@logout')->name('logout');
    Route::get('dashboard', 'Api\UserController@dashboard')->middleware('checkStatusApi')->name('dashboard');
    Route::get('transactions', 'Api\UserController@transactions')->middleware('checkStatusApi')->name('transactions');
    Route::get('transactions/{id}', 'Api\UserController@transactionDetails')->middleware('checkStatusApi')->name('transactions.details');

    Route::controller('Api\Mobile\ProfileController')->middleware('checkStatusApi')->group(function () {
        Route::get('profile', 'show')->name('profile.show');
        Route::post('profile', 'update')->name('profile.update');
        Route::post('security/password', 'updatePassword')->middleware('throttle:password-reset')->name('security.password.update');
        Route::post('security/2fa/setup', 'twoFactorSetup')->middleware('throttle:password-reset')->name('security.2fa.setup');
        Route::post('security/2fa/enable', 'enableTwoFactor')->middleware('throttle:password-reset')->name('security.2fa.enable');
        Route::post('security/2fa/disable', 'disableTwoFactor')->middleware('throttle:password-reset')->name('security.2fa.disable');
    });

    Route::controller('Api\Mobile\TransactionPinController')->prefix('security/transaction-pin')->name('security.transaction-pin.')->group(function () {
        Route::get('/', 'status')->name('status');
        Route::post('/', 'update')->middleware('throttle:password-reset')->name('update');
        Route::post('verify', 'verify')->middleware('throttle:password-reset')->name('verify');
    });

    Route::controller('Api\Mobile\VirtualCardController')->prefix('virtual-cards')->name('virtual-cards.')->middleware('checkStatusApi')->group(function () {
        Route::get('configuration', 'configuration')->name('configuration');

        Route::middleware('mobile.feature:virtualcard')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('kyc.status')->name('store');
            Route::get('funding-quote', 'fundingQuote')->name('funding-quote');
            Route::get('activity', 'activity')->name('activity');
            Route::get('{card}', 'show')->whereNumber('card')->name('show');
            Route::post('{card}/secure-details', 'secureDetails')->whereNumber('card')->name('secure-details');
            Route::post('{card}/fund', 'fund')->whereNumber('card')->name('fund');
            Route::patch('{card}/freeze', 'freeze')->whereNumber('card')->name('freeze');
            Route::delete('{card}', 'destroy')->whereNumber('card')->name('destroy');
        });
    });

    Route::controller('Api\AuthorizationController')->group(function () {
        Route::get('authorization', 'authorization')->name('authorization');
        Route::get('resend-verify', 'sendVerifyCode')->middleware('throttle:password-reset')->name('send.verify.code');
        Route::post('verify-email', 'emailVerification')->name('verify.email');
        Route::post('verify-mobile', 'smsVerification')->name('verify.sms');
        Route::post('verify-g2fa', 'g2faVerification')->name('go2fa.verify');
    });

    Route::controller('Api\Mobile\EventController')->prefix('events')->name('events.')
        ->middleware(['checkStatusApi', 'mobile.feature:event'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('categories', 'categories')->name('categories');
            Route::get('saved', 'saved')->name('saved');
            Route::get('bookings', 'bookings')->name('bookings');
            Route::get('bookings/{reference}/tickets', 'tickets')->name('tickets');
            Route::get('{event}', 'show')->whereNumber('event')->name('show');
            Route::post('{event}/save', 'save')->whereNumber('event')->name('save');
            Route::delete('{event}/save', 'unsave')->whereNumber('event')->name('unsave');
            Route::post('{event}/quote', 'quote')->whereNumber('event')->name('quote');
            Route::post('{event}/book', 'buy')->whereNumber('event')->middleware('kyc.status')->name('buy');
        });
});

Route::middleware(['auth:sanctum', 'latest.api.token', 'checkStatusApi'])
    ->name('api.user.')
    ->group(base_path('routes/api/bills.php'));
