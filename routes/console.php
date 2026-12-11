<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('pdfs:archive-pending {--limit=50}', function (\App\Services\PdfArchive $archive) {
    $count = $archive->retryPending(max(1, min(500, (int) $this->option('limit'))));
    $this->info("Intentos de archivado: {$count}");
})->purpose('Reintentar archivados y archivar PDFs de entrada con todos sus CSV confirmados');

\Illuminate\Support\Facades\Schedule::command('pdfs:archive-pending')->everyMinute()->withoutOverlapping();
