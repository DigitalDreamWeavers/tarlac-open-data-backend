<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ContributeController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\TagController;
use Illuminate\Support\Facades\Route;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

// Public routes
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/contributes/statistics', [ContributeController::class, 'getStatistics']);
Route::get('/contributes/leaderboard', [ContributeController::class, 'publicLeaderboard']);
Route::get('/contributes/request-types', [ContributeController::class, 'getRequestTypes']);
Route::get('/contributes/approved', [ContributeController::class, 'approved']);
Route::get('/contributes/approved/{id}', [ContributeController::class, 'showApproved'])->whereNumber('id');
Route::get('/contributes/approved/{id}/data', [ContributeController::class, 'getFileData'])->whereNumber('id');
// Get data from a specific file
Route::get('/contributes/approved/{id}/data/{fileId}', [ContributeController::class, 'getFileData'])->whereNumber('id');
Route::get('/map-layers/approved', [\App\Http\Controllers\Api\MapLayerController::class, 'approved']);
Route::post('/chatbot', [\App\Http\Controllers\Api\ChatbotController::class, 'chat']);

// Proxy download for map layer files (avoids CORS issues with DO Spaces)
Route::get('/map-layers/{id}/download/{fileId}', function ($id, $fileId) {
    $file = \App\Models\ContributeFile::where('id', $fileId)
        ->where('contribute_id', $id)
        ->first();

    if (!$file) {
        return response()->json(['error' => 'File not found'], 404);
    }

    $corsHeaders = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
    ];

    // Try DO Spaces first
    if ($file->file_path && Storage::disk('do_spaces')->exists($file->file_path)) {
        $content = Storage::disk('do_spaces')->get($file->file_path);
        $mime = Storage::disk('do_spaces')->mimeType($file->file_path) ?: 'application/octet-stream';

        return response($content, 200, array_merge($corsHeaders, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . ($file->original_name ?: basename($file->file_path)) . '"',
        ]));
    }

    // Fallback to local storage
    $localPath = storage_path('app/public/' . $file->file_path);
    if (file_exists($localPath)) {
        return response()->file($localPath, $corsHeaders);
    }

    return response()->json(['error' => 'File not found on storage'], 404);
})->whereNumber('id')->whereNumber('fileId');

// Serve storage files with CORS headers
Route::get('/storage/{path}', function ($path) {
    $filePath = storage_path('app/public/' . $path);
    
    if (!file_exists($filePath)) {
        abort(404);
    }
    
    return response()->file($filePath, [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
        'Access-Control-Allow-Private-Network' => 'true',
    ]);
})->where('path', '.*');

// Public: Fetch categories and tags
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{id}', [CategoryController::class, 'show']); // Keep this as is if slugs are used, but show() usually takes ID
Route::get('/tags', [TagController::class, 'index']);


// Protected routes
Route::middleware('auth:api')->group(function(){
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Contributions
    Route::get('/contributes/admin-stats', [ContributeController::class, 'getAdminStatistics']);
    Route::post('/contributes', [ContributeController::class, 'store']);
    Route::get('/contributes/my', [ContributeController::class, 'myContributions']);
    Route::get('/contributes', [ContributeController::class, 'index']);
    Route::get('/contributes/{id}', [ContributeController::class, 'show'])->whereNumber('id');
    Route::put('/contributes/{id}', [ContributeController::class, 'update'])->whereNumber('id');
    Route::delete('/contributes/{id}', [ContributeController::class, 'destroy'])->whereNumber('id');

    // Categories & Tags (Admin only - add middleware if needed)
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::post('/categories/find-or-create', [CategoryController::class, 'findOrCreate']);
    Route::delete('/categories/{id}', [CategoryController::class, 'destroy']);
    Route::post('/tags', [TagController::class, 'store']);
    Route::post('/tags/find-or-create', [TagController::class, 'findOrCreate']);

    // Map Layers
    Route::get('/map-layers', [\App\Http\Controllers\Api\MapLayerController::class, 'index']);
    Route::post('/map-layers', [\App\Http\Controllers\Api\MapLayerController::class, 'store']);
    Route::put('/map-layers/{id}', [\App\Http\Controllers\Api\MapLayerController::class, 'update'])->whereNumber('id');
    Route::delete('/map-layers/{id}', [\App\Http\Controllers\Api\MapLayerController::class, 'destroy'])->whereNumber('id');
});


// File download route with CORS support
Route::get('/download/{filename}', function ($filename) {
    // Construct the full path
    $filePath = 'uploads/' . $filename;

    // Check if file exists in storage
    if (!Storage::disk('public')->exists($filePath)) {
        return response()->json(['error' => 'File not found'], 404);
    }

    $fullPath = Storage::disk('public')->path($filePath);

    return response()->download($fullPath, null, [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Private-Network' => 'true',
    ]);
})->where('filename', '.*');
