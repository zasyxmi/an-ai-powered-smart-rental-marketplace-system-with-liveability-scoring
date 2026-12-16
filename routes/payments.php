<?php

use App\Http\Controllers\ToyyibPayCallbackController;
use Illuminate\Support\Facades\Route;

Route::post('/payments/toyyibpay/callback', ToyyibPayCallbackController::class)->name('payments.toyyibpay.callback');
