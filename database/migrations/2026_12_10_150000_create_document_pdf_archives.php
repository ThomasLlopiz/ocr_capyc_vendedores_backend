<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ocr_capyc_vendedores';

    public function up(): void
    {
        Schema::connection($this->connection)->create('document_pdf_archives', function (Blueprint $table) {
            $table->foreignId('document_id')->primary()->constrained('documentos_ocr');
            $table->string('source_path', 500);
            $table->string('target_path', 500)->nullable();
            $table->string('status', 24)->default('waiting_csv');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('document_pdf_archives');
    }
};
