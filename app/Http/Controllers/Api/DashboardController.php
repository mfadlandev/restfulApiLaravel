<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function summary(Request $request)
    {
        $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'outlet_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();
        $roleName = $user->role->name ?? null;

        $isAdminPusat = $roleName === 'admin_pusat';

        // Default periode: satu tahun berjalan.
        $startDate = $request->start_date
            ? Carbon::parse($request->start_date)->startOfDay()
            : now()->startOfYear();

        $endDate = $request->end_date
            ? Carbon::parse($request->end_date)->endOfDay()
            : now()->endOfYear();

        // Tentukan outlet berdasarkan role.
        $outletQuery = Outlet::query();

        if (!$isAdminPusat) {
            $outletQuery->where('id', $user->outlet_id);
        } elseif ($request->filled('outlet_id')) {
            $outletQuery->where('id', $request->outlet_id);
        }

        $outlets = $outletQuery
            ->select('id', 'name')
            ->get();

        $outletIds = $outlets->pluck('id');

        // Dasar query transaksi.
        $transactionQuery = Transaction::query()
            ->whereIn('outlet_id', $outletIds)
            ->whereBetween('created_at', [$startDate, $endDate]);

        // Ringkasan penjualan.
        $totalSales = (clone $transactionQuery)->sum('total');

        $totalTransactions = (clone $transactionQuery)->count();

        // Total produk sesuai outlet yang diizinkan.
        $totalProducts = Product::whereIn('outlet_id', $outletIds)
            ->count();

        // Ambil total penjualan per outlet per bulan.
        $monthlySales = (clone $transactionQuery)
            ->select(
                'outlet_id',
                DB::raw('YEAR(created_at) as sales_year'),
                DB::raw('MONTH(created_at) as sales_month'),
                DB::raw('SUM(total) as total_sales')
            )
            ->groupBy(
                'outlet_id',
                DB::raw('YEAR(created_at)'),
                DB::raw('MONTH(created_at)')
            )
            ->get();

        // Bentuk daftar bulan sesuai rentang tanggal.
        $months = [];
        $period = $startDate->copy()->startOfMonth();
        $lastMonth = $endDate->copy()->startOfMonth();

        while ($period->lte($lastMonth)) {
            $months[] = [
                'year' => $period->year,
                'month' => $period->month,
                'label' => $period->translatedFormat('M Y'),
            ];

            $period->addMonth();
        }

        // Bentuk series untuk grafik.
        $salesByOutlet = $outlets->map(function ($outlet) use (
            $monthlySales,
            $months
        ) {
            $sales = [];

            foreach ($months as $month) {
                $data = $monthlySales->first(function ($item) use (
                    $outlet,
                    $month
                ) {
                    return $item->outlet_id == $outlet->id
                        && $item->sales_year == $month['year']
                        && $item->sales_month == $month['month'];
                });

                $sales[] = (float) ($data->total_sales ?? 0);
            }

            return [
                'outlet_id' => $outlet->id,
                'outlet_name' => $outlet->name,
                'monthly_sales' => $sales,
            ];
        })->values();

        // Transaksi terbaru.
        $recentTransactions = DB::table('transactions')
            ->leftJoin('users', 'transactions.user_id', '=', 'users.id')
            ->leftJoin('outlets', 'transactions.outlet_id', '=', 'outlets.id')
            ->whereIn('transactions.outlet_id', $outletIds)
            ->whereBetween('transactions.created_at', [
                $startDate,
                $endDate,
            ])
            ->select(
                'transactions.transaction_id',
                'transactions.invoice_number',
                'transactions.total',
                'transactions.payment_method',
                'transactions.created_at',
                'users.name as cashier',
                'outlets.name as outlet_name'
            )
            ->orderByDesc('transactions.created_at')
            ->limit(5)
            ->get();

        return response()->json([
            'success' => true,
            'year' => $startDate->year,
            'summary' => [
                'total_sales' => (float) $totalSales,
                'total_transactions' => $totalTransactions,
                'total_products' => $totalProducts,
            ],
            'outlets' => $isAdminPusat
                ? Outlet::select('id', 'name')->get()
                : [],
            'months' => $months,
            'sales_by_outlet' => $salesByOutlet,
            'recent_transactions' => $recentTransactions,
        ]);
    }
}
