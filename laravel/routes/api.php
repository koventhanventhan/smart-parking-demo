<?php
// Production Laravel API routes (sample — shows how the demo maps to Laravel)
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ParkingTripController;

Route::post('/anpr/entry', [ParkingTripController::class, 'entry']);
Route::post('/trips/{trip}/pay', [ParkingTripController::class, 'pay']);
Route::post('/trips/{trip}/exit', [ParkingTripController::class, 'exit']);
Route::get('/reports/revenue', [ParkingTripController::class, 'revenue']);
