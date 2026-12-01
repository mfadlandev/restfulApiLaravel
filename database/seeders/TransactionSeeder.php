<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class TransactionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Ambil semua outlet
        $outlets = Outlet::all();

        if ($outlets->isEmpty()) {
            $this->command->warn('Data outlet belum tersedia.');
            return;
        }

        DB::transaction(function () use ($outlets) {

            // Hapus data seeder sebelumnya agar tidak duplikat.
            // Hanya transaksi dengan invoice TRX-SEED yang dihapus.
            $oldTransactions = Transaction::where(
                'invoice_number',
                'like',
                'TRX-SEED-%'
            )->get();

            foreach ($oldTransactions as $oldTransaction) {
                $oldTransaction->details()->delete();
                $oldTransaction->delete();
            }

            foreach ($outlets as $outlet) {

                // Ambil user yang terdaftar pada outlet ini
                $cashiers = User::where(
                    'outlet_id',
                    $outlet->id
                )->get();

                // Ambil produk milik outlet ini
                $products = Product::where(
                    'outlet_id',
                    $outlet->id
                )->get();

                // Pastikan outlet memiliki user dan produk
                if ($cashiers->isEmpty()) {
                    $this->command->warn(
                        "Outlet {$outlet->name} belum memiliki user."
                    );
                    continue;
                }

                if ($products->isEmpty()) {
                    $this->command->warn(
                        "Outlet {$outlet->name} belum memiliki produk."
                    );
                    continue;
                }

                // Buat 10 transaksi setiap outlet
                for ($i = 1; $i <= 10; $i++) {

                    $cashier = $cashiers->random();

                    // Pilih 1-4 produk secara acak
                    $selectedProducts = $products->shuffle()->take(
                        min(rand(1, 4), $products->count())
                    );

                    $transactionDate = Carbon::now()
                        ->subDays(rand(0, 29))
                        ->subHours(rand(0, 23))
                        ->subMinutes(rand(0, 59));

                    // Buat transaksi terlebih dahulu
                    $transaction = Transaction::create([
                        'outlet_id' => $outlet->id,
                        'user_id' => $cashier->id,
                        'invoice_number' => sprintf(
                            'TRX-SEED-%s-%03d',
                            $outlet->id,
                            $i
                        ),
                        'total' => 0,
                        'payment_method' => collect([
                            'Cash',
                            'QRIS',
                            'Transfer',
                        ])->random(),
                        'paid_amount' => 0,
                        'change_amount' => 0,
                        'created_at' => $transactionDate,
                        'updated_at' => $transactionDate,
                    ]);

                    $total = 0;

                    // Buat detail transaksi
                    foreach ($selectedProducts as $product) {

                        $quantity = rand(1, 3);

                        $price = (float) $product->price;

                        $subtotal = $price * $quantity;

                        TransactionDetail::create([
                            'transaction_id' => $transaction->transaction_id,
                            'product_id' => $product->product_id,
                            'quantity' => $quantity,
                            'price' => $price,
                            'subtotal' => $subtotal,
                            'created_at' => $transactionDate,
                            'updated_at' => $transactionDate,
                        ]);

                        $total += $subtotal;
                    }

                    // Hitung pembayaran dan kembalian
                    $paidAmount = ceil($total / 10000) * 10000;

                    // Update total transaksi
                    $transaction->update([
                        'total' => $total,
                        'paid_amount' => $paidAmount,
                        'change_amount' => $paidAmount - $total,
                    ]);
                }
            }
        });

        $this->command->info(
            'Seeder transaksi dan detail transaksi berhasil dijalankan.'
        );
    }
}
