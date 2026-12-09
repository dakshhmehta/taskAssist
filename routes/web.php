<?php

use App\Http\Controllers\CalendarFeedController;
use App\Http\Controllers\InvoicesController;
use App\Http\Controllers\WeeklyPlanController;
use App\Http\Controllers\WordPressDataController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Laravel's auth middleware sends a signed-out visitor to route('login'), which
// did not exist here: the panel login does. Without this route the OAuth
// authorize URL (what an MCP client opens in the browser) died with a 500 and
// the client reported "authorization failed".
Route::redirect('/login', '/admin/login')->name('login');

Route::group(['middleware' => 'auth'], function(){
    Route::get('standup', [WeeklyPlanController::class, 'getStandupsheet']);
    Route::get('weekly-plan', [WeeklyPlanController::class, 'get']);
});

Route::get('invoices/{id}/print', [InvoicesController::class, 'getPrint'])->name('invoices.print');

Route::get('wp-plugin-info.json', [WordPressDataController::class, 'getPluginInfo']);

Route::get('/calendar/{token}.ics', [CalendarFeedController::class, 'show']);