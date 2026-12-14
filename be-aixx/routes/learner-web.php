<?php

use App\Http\Controllers\Api\Learner\PaymentHistoryController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Extra learner routes for the web
|--------------------------------------------------------------------------
|
| Learner endpoints the website needs that the mobile API list does not have.
| Same rules as routes/mobile.php: Sanctum bearer token (auth:student), no cookie
| session, no CSRF (registered with the "token-api" group in bootstrap/app.php).
| routes/mobile.php itself is not changed. Never reuse a URI from routes/mobile.php
| here: this file is registered after it and would replace that route.
|
*/

Route::middleware('auth:student')->group(function () {
    Route::get('me/payments', [PaymentHistoryController::class, 'index']);
});
