<?php

use App\Http\Controllers\GreenArmorApiController;
use Illuminate\Support\Facades\Route;

Route::options('/{path?}', fn () => response()->noContent())->where('path', '.*');
Route::any('/{path?}', [GreenArmorApiController::class, 'handle'])->where('path', '.*');
