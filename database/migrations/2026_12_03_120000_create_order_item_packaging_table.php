<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'ocr_capyc_vendedores';

    public function up(): void
    {
        Schema::connection($this->connection)->create('order_item_packaging', function (Blueprint $table) {
            $table->string('filial', 9);
            $table->string('order_number', 9);
            $table->string('item', 9);
            $table->string('b1_um', 9);
            $table->string('b1_segum', 9)->nullable();
            $table->double('b1_conv')->nullable();
            $table->double('b1_xesp')->nullable();
            $table->double('b1_cxxpl')->nullable();
            $table->primary(['filial', 'order_number', 'item']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('order_item_packaging');
    }
};
