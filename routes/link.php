<?php

use App\Http\Controllers\LinkController;
use Illuminate\Support\Facades\Route;

Route::post('/link/{system}/{action}', LinkController::class)->where('action', '[a-z._]+');
