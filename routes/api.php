<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CarpetaEntradaController;
use App\Http\Controllers\Api\ConfiguracionOcrController;
use App\Http\Controllers\Api\EmpresaController;
use App\Http\Controllers\Api\EspacioTrabajoController;
use App\Http\Controllers\Api\JsonController;
use App\Http\Controllers\Api\PendingCodesController;
use App\Http\Controllers\Api\SC5010Controller;
use App\Http\Controllers\Api\SC6010Controller;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\WorkflowDashboardController;
use App\Http\Controllers\DA0DatateController;
use App\Http\Controllers\PrecioController;
use App\Http\Controllers\ProcessOrderController;
use App\Http\Controllers\SB1Controller;
use App\Http\Middleware\RequireRole;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// ============================================================
// PÚBLICAS
// ============================================================

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::get('/email/verify/{id}/{hash}', [VerificationController::class, 'verify'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');
Route::get('/email/verify', [VerificationController::class, 'show'])
    ->middleware(['auth:sanctum'])
    ->name('verification.notice');
Route::post('/email/verification-notification', [VerificationController::class, 'resend'])
    ->middleware(['auth:sanctum', 'throttle:6,1'])
    ->name('verification.send');

Route::get('/health', fn () => response()->json(['message' => 'Bienvenido a la API']));

// ============================================================
// PROTEGIDAS
// ============================================================

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/vendedores/buscar', [AuthController::class, 'buscarVendedores']);
    Route::post('/users', [AuthController::class, 'store']);
    // --- Auth ---
    Route::get('/me', fn (Request $request) => $request->user());
    Route::post('/logout', [AuthController::class, 'logout']);

    // --- Users ---
    Route::get('/users', [AuthController::class, 'index']);
    Route::put('/user', [AuthController::class, 'update']);
    Route::delete('/user', [AuthController::class, 'delete']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);

    // --- OCR: configuración ---
    Route::middleware(RequireRole::class.':admin')->group(function () {
        Route::get('/ocr-configurations', [ConfiguracionOcrController::class, 'index']);
        Route::get('/ocr-configurations/formatos', [ConfiguracionOcrController::class, 'formatos']);
        Route::get('/ocr-configurations/totvs-companies', [ConfiguracionOcrController::class, 'buscarEmpresas']);
        Route::post('/ocr-configurations', [ConfiguracionOcrController::class, 'store']);
        Route::put('/ocr-configurations/{configuration}', [ConfiguracionOcrController::class, 'update']);
        Route::delete('/ocr-configurations/{configuration}', [ConfiguracionOcrController::class, 'destroy']);
    });

    // --- OCR: carpeta de entrada ---
    Route::get('/input-pdfs', [CarpetaEntradaController::class, 'index']);
    Route::get('/input-pdfs/pdf', [CarpetaEntradaController::class, 'pdf']);
    Route::post('/input-pdfs/process', [CarpetaEntradaController::class, 'import']);

    // --- OCR: documentos ---
    Route::get('/documents', [EspacioTrabajoController::class, 'documents']);
    Route::get('/pending-codes', [PendingCodesController::class, 'index']);
    Route::get('/workflow-dashboard', [WorkflowDashboardController::class, 'index']);
    Route::post('/documents/accept-batch', [EspacioTrabajoController::class, 'acceptBatch']);
    Route::post('/documents/retry-batch', [EspacioTrabajoController::class, 'retryBatch']);
    Route::get('/documents/{document}', [EspacioTrabajoController::class, 'showDocument']);
    Route::put('/documents/{document}', [EspacioTrabajoController::class, 'saveDocument']);
    Route::put('/documents/{document}/seller-items', [EspacioTrabajoController::class, 'saveSellerItems']);
    Route::post('/documents/{document}/accept', [EspacioTrabajoController::class, 'accept'])->name('documents.accept');
    Route::post('/documents/{document}/advance', [EspacioTrabajoController::class, 'advance'])->name('documents.advance');
    Route::post('/documents/{document}/retry', [EspacioTrabajoController::class, 'retry']);
    Route::post('/documents/{document}/verify-products', [EspacioTrabajoController::class, 'verifyProducts']);
    Route::post('/documents/{document}/orders', [EspacioTrabajoController::class, 'createOrders']);
    Route::get('/documents/{document}/history', [EspacioTrabajoController::class, 'history']);
    Route::get('/documents/{document}/pdf', [EspacioTrabajoController::class, 'pdf']);
    Route::delete('/documents/{document}', [EspacioTrabajoController::class, 'deleteDocument']);
    Route::delete('/documents/{document}/extraction', [EspacioTrabajoController::class, 'deleteExtraction']);

    // --- TOTVS ---
    Route::get('/empresas/totvs', [ConfiguracionOcrController::class, 'buscarEmpresas'])->middleware(RequireRole::class.':admin,control,operador,verificador,vendedor');
    Route::get('/empresas', [EmpresaController::class, 'index']);
    Route::match(['get', 'post'], '/empresas/buscar', [EmpresaController::class, 'buscarCodigo']);
    Route::post('/empresas/buscar-nombre', [EmpresaController::class, 'buscarPorNombre']);
    Route::post('/buscar-codigo', [SB1Controller::class, 'buscarCodigo']);
    Route::post('/buscar-precio', [PrecioController::class, 'buscarPrecio'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::get('/da0_datate', [DA0DatateController::class, 'index']);

    Route::get('/reports/entered-orders', [\App\Http\Controllers\Api\EnteredOrdersReportController::class, 'index'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::get('/reports/entered-orders/export', [\App\Http\Controllers\Api\EnteredOrdersReportController::class, 'export'])->middleware(RequireRole::class.':admin,control,vendedor');

    Route::middleware(RequireRole::class.':admin,control,vendedor,verificador')->group(function () {
        Route::get('/generated-csv', [\App\Http\Controllers\Api\GeneratedCsvController::class, 'index']);
        Route::get('/generated-csv/{filial}/{number}/export', [\App\Http\Controllers\Api\GeneratedCsvController::class, 'export']);
        Route::get('/generated-csv/{filial}/{number}/pdf', [\App\Http\Controllers\Api\GeneratedCsvController::class, 'pdf']);
    });

    // --- SC5/SC6 (para Ordenes.jsx) ---
    Route::post('/orders/{filial}/{number}/archive-pdf', [SC5010Controller::class, 'archivePdf'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::get('/orders/{filial}/{number}/totvs', [SC5010Controller::class, 'totvsStatus'])->name('orders.totvs')->middleware(RequireRole::class.':admin,control,vendedor');
    Route::post('/create-order', [ProcessOrderController::class, 'createOrder'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::post('/split-order/{orderNumber}', [ProcessOrderController::class, 'splitOrder'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::get('/order-export/{orderNumber}', [ProcessOrderController::class, 'exportOrder'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::get('/orders/{filial}/{number}', [SC5010Controller::class, 'byNumber'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::put('/update-order/{orderNumber}', [ProcessOrderController::class, 'updateOrder'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::put('/update-order-item/{orderNumber}/{item}', [ProcessOrderController::class, 'updateOrderItem'])->middleware(RequireRole::class.':admin,control,vendedor');
    Route::apiResource('sc5010', SC5010Controller::class)->middleware(RequireRole::class.':admin,control,vendedor');
    Route::apiResource('sc6010', SC6010Controller::class)->middleware(RequireRole::class.':admin,control,vendedor');

    // --- JSON legacy ---
    Route::get('/json/{nombre}', [JsonController::class, 'show'])->middleware(RequireRole::class.':admin,control');
    Route::put('/json/{nombre}', [JsonController::class, 'update'])->middleware(RequireRole::class.':admin,control');
});
