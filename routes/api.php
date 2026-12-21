<?php

use App\Http\Controllers\Api\SsoController;
use Illuminate\Support\Facades\Route;

Route::post('/sso-login', [SsoController::class, 'loginViaToken']);
