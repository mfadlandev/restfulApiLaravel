<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $outlets = Outlet::all();

        foreach ($outlets as $outlet) {
            User::updateOrCreate(
                ['email' => 'admin' . $outlet->id . '@gmail.com'],
                [
                    'name' => 'Admin ' . $outlet->name,
                    'password' => Hash::make('password'),
                    'role_id' => 2, // Sesuaikan dengan ID role admin_outlet
                    'outlet_id' => $outlet->id,
                ]
            );
        }

        // Admin pusat tidak terikat pada outlet tertentu
        User::updateOrCreate(
            ['email' => 'pusat@gmail.com'],
            [
                'name' => 'Admin Pusat',
                'password' => Hash::make('password'),
                'role_id' => 1, // Sesuaikan dengan ID role admin_pusat
                'outlet_id' => null,
            ]
        );
    }
}
