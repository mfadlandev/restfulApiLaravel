<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vouchers', function (Blueprint $table) {
            $table->id('voucher_id');

            $table->foreignId('outlet_id')
                ->nullable()
                ->constrained('outlets')
                ->nullOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('code')->unique();
            $table->string('name')->nullable();

            // percentage atau fixed
            $table->string('discount_type');

            // Contoh: 5 untuk 5%, atau 10000 untuk Rp10.000
            $table->decimal('discount_value', 12, 2);

            // Batas maksimal potongan untuk diskon persentase
            $table->decimal('max_discount', 12, 2)->nullable();

            // Minimal transaksi agar voucher dapat digunakan
            $table->decimal('min_purchase', 12, 2)->default(0);

            // Kuota penggunaan voucher
            $table->unsignedInteger('quota')->nullable();
            $table->unsignedInteger('used_count')->default(0);

            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();

            $table->boolean('is_active')->default(true);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vouchers');
    }
};
