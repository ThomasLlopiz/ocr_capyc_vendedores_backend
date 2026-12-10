<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ocr_capyc_vendedores';

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        $schema->create('document_order_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('document_id')->index();
            $table->string('filial', 9);
            $table->string('order_number', 9);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['filial', 'order_number']);
        });
        $schema->create('workflow_events', function (Blueprint $table) {
            $table->id();
            $table->string('subject_key', 120)->index();
            $table->string('action', 40);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('workflow_events');
        Schema::connection($this->connection)->dropIfExists('document_order_links');
    }
};
