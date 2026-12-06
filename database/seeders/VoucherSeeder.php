<?php

namespace Database\Seeders;

use App\Models\Voucher;
use Illuminate\Database\Seeder;

class VoucherSeeder extends Seeder
{
    public function run(): void
    {
        $vouchers = [
            [
                'outlet_id' => null,
                'created_by' => null,
                'code' => 'MERDEKA11',
                'name' => 'Diskon Merdeka 5%',
                'discount_type' => 'percentage',
                'discount_value' => 5,
                'max_discount' => 50000,
                'min_purchase' => 50000,
                'quota' => 100,
                'used_count' => 0,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
                'is_active' => true,
            ],
            [
                'outlet_id' => null,
                'created_by' => null,
                'code' => 'HEMAT10',
                'name' => 'Diskon 10%',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                'max_discount' => 30000,
                'min_purchase' => 100000,
                'quota' => 50,
                'used_count' => 0,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
                'is_active' => true,
            ],
            [
                'outlet_id' => null,
                'created_by' => null,
                'code' => 'HEMAT10000',
                'name' => 'Potongan Rp10.000',
                'discount_type' => 'fixed',
                'discount_value' => 10000,
                'max_discount' => null,
                'min_purchase' => 50000,
                'quota' => 100,
                'used_count' => 0,
                'starts_at' => now()->subDay(),
                'ends_at' => now()->addMonth(),
                'is_active' => true,
            ],
        ];

        foreach ($vouchers as $voucher) {
            Voucher::updateOrCreate(
                ['code' => $voucher['code']],
                $voucher
            );
        }
    }
}
