<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SeafoodApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

// RUTE PUBLIK (Tanpa Login)
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/external-seafood', [SeafoodApiController::class, 'externalSeafood']);

// PROXY GAMBAR THE MEAL DB (Anti-CORS untuk Chrome / Flutter Web)
Route::get('/meal-image', function (Request $request) {
    $url = $request->query('url');
    if (!$url || !str_contains($url, 'themealdb.com')) {
        abort(404);
    }

    $response = Http::withoutVerifying()
        ->timeout(15)
        ->get($url);

    if (!$response->successful()) {
        abort(404);
    }

    return response($response->body(), 200)
        ->header('Content-Type', $response->header('Content-Type') ?? 'image/jpeg')
        ->header('Access-Control-Allow-Origin', '*')
        ->header('Cache-Control', 'public, max-age=86400');
});

// PROXY TRANSLATE (Inggris -> Indonesia via GET agar bebas preflight CORS)
Route::get('/translate', function (Request $request) {
    $text = $request->query('text', '');
    if (trim($text) === '') {
        return response()->json(['translated' => '']);
    }

    $response = Http::withoutVerifying()
        ->timeout(15)
        ->get('https://translate.googleapis.com/translate_a/single', [
            'client' => 'gtx',
            'sl'     => 'en',
            'tl'     => 'id',
            'dt'     => 't',
            'q'      => $text,
        ]);

    if ($response->successful()) {
        $decoded = $response->json();
        $result = '';
        if (isset($decoded[0]) && is_array($decoded[0])) {
            foreach ($decoded[0] as $part) {
                if (isset($part[0])) {
                    $result .= $part[0];
                }
            }
        }
        if (trim($result) !== '') {
            return response()->json(['translated' => $result])
                ->header('Access-Control-Allow-Origin', '*');
        }
    }

    return response()->json(['translated' => $text])
        ->header('Access-Control-Allow-Origin', '*');
});

// RUTE TERPROTEKSI (Wajib Login / Kirim Bearer Token)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user', fn(Request $request) => $request->user());
    Route::post('/logout', [AuthController::class, 'logout']);

    // CRUD PENUH TABEL 1 (Restaurants - Terisolasi per User)
    Route::get('/restaurants', [SeafoodApiController::class, 'indexRestaurants']);
    Route::post('/restaurants', [SeafoodApiController::class, 'storeRestaurant']);
    Route::put('/restaurants/{id}', [SeafoodApiController::class, 'updateRestaurant']);
    Route::delete('/restaurants/{id}', [SeafoodApiController::class, 'destroyRestaurant']);

    // CRUD PENUH TABEL 2 (Planners - Terisolasi per User)
    Route::get('/planners', [SeafoodApiController::class, 'indexPlanners']);
    Route::post('/planners', [SeafoodApiController::class, 'storePlanner']);
    Route::put('/planners/{id}', [SeafoodApiController::class, 'updatePlanner']);
    Route::delete('/planners/{id}', [SeafoodApiController::class, 'destroyPlanner']);
});