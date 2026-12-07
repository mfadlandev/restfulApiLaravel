
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id('transaction_id');

            $table->foreignId('outlet_id')
                ->constrained('outlets');

            $table->foreignId('user_id')
                ->constrained('users');

            $table->string('invoice_number')->unique();

            // Data pelanggan dan tipe pesanan
            $table->string('customer_name')->nullable();
            $table->string('order_type', 30)->default('Dine In');

            // Rincian harga transaksi
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->string('voucher_code')->nullable();
            $table->decimal('total', 12, 2);

            // Pembayaran
            $table->string('payment_method', 50);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('change_amount', 12, 2)->default(0);

            // Status pembayaran
            $table->string('transaction_status', 30)
                ->default('settlement');

            // Data Midtrans
            $table->string('midtrans_transaction_id')
                ->nullable();

            $table->text('qr_url')
                ->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
