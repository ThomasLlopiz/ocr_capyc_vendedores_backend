<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentoOcr extends Model
{
    protected static function booted(): void
    {
        static::saved(function (self $document) {
            \App\Services\WorkflowEvents::record('document:'.$document->id, $document->wasRecentlyCreated ? 'uploaded' : 'document_saved');
        });
    }

    protected $table = 'documentos_ocr';

    protected $fillable = [
        'original_name',
        'storage_path',
        'sha256',
        'status',
        'extracted',
        'error',
        'assigned_seller_code',
        'seller_portfolio',
        'uploaded_by',
    ];

    protected $casts = [
        'extracted' => 'array',
        'seller_portfolio' => 'boolean',
    ];

    // Estados
    public const STATUS_PENDING = 'pending';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_REVIEW = 'review';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
        self::STATUS_REVIEW,
        self::STATUS_ACCEPTED,
        self::STATUS_FAILED,
    ];

    // Relaciones
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function ejecuciones(): HasMany
    {
        return $this->hasMany(EjecucionOcr::class, 'document_id')
            ->orderByDesc('created_at');
    }

    // Helpers
    public function pdfAbsolutePath(): string
    {
        $path = str_starts_with($this->storage_path, '/') || preg_match('/^[a-zA-Z]:[\\\\\/]/', $this->storage_path)
            ? $this->storage_path : base_path($this->storage_path);
        if (is_file($path)) {
            return $path;
        }
        // Recovery after an interruption between source removal and database commit.
        $archive = \Illuminate\Support\Facades\DB::connection('ocr_capyc_vendedores')->table('document_pdf_archives')->where('document_id', $this->id)->first();
        if ($archive?->target_path && is_file($archive->target_path) && hash_equals($this->sha256, (string) @hash_file('sha256', $archive->target_path))) {
            return $archive->target_path;
        }

        return $path;
    }

    public function pdfExists(): bool
    {
        return is_file($this->pdfAbsolutePath());
    }

    public function estaProcesando(): bool
    {
        return in_array($this->status, [
            self::STATUS_QUEUED,
            self::STATUS_PROCESSING,
        ], true);
    }

    // Scopes
    public function scopeConEstado($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopeVisiblesParaVendedor($query, array $codes)
    {
        if (empty($codes)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('seller_portfolio', true)
            ->whereIn('assigned_seller_code', $codes);
    }
}
