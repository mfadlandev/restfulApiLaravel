<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    // Memeriksa role user
    private function isAdminPusat($user): bool
    {
        $role = $user->role->name ?? $user->role ?? null;

        return $role === 'admin_pusat';
    }

    // INDEX: DAFTAR TRANSAKSI
    public function index(Request $request)
    {
        $user = $request->user();
        $isAdminPusat = $this->isAdminPusat($user);

        $query = Transaction::with([
            'user:id,name',
            'outlet:id,name',
            'details.product:product_id,name,price,img',
        ]);

        // Admin outlet hanya melihat transaksi outlet sendiri
        if (!$isAdminPusat) {
            $query->where('outlet_id', $user->outlet_id);
        }

        // Filter outlet khusus admin pusat
        if ($isAdminPusat && $request->filled('outlet_id')) {
            $query->where('outlet_id', $request->outlet_id);
        }

        // Search nomor invoice atau nama kasir
        if ($request->filled('keyword')) {
            $keyword = $request->keyword;

            $query->where(function ($q) use ($keyword) {
                $q->where('invoice_number', 'like', "%{$keyword}%")
                    ->orWhereHas('user', function ($userQuery) use ($keyword) {
                        $userQuery->where('name', 'like', "%{$keyword}%");
                    });
            });
        }

        // Filter tanggal mulai
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        // Filter tanggal akhir
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        $transactions = $query
            ->latest('created_at')
            ->paginate($request->integer('limit', 10));

        return response()->json($transactions);
    }

    // SHOW: DETAIL TRANSAKSI
    public function show(Request $request, $id)
    {
        $user = $request->user();

        $query = Transaction::with([
            'user:id,name,email',
            'outlet:id,name,address',
            'details.product:product_id,name,price,img',
        ]);

        // Batasi akses admin outlet
        if (!$this->isAdminPusat($user)) {
            $query->where('outlet_id', $user->outlet_id);
        }

        $transaction = $query
            ->where('transaction_id', $id)
            ->first();

        if (!$transaction) {
            return response()->json([
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'message' => 'Detail transaksi berhasil diambil.',
            'data' => $transaction,
        ]);
    }

    // STORE: MEMBUAT TRANSAKSI
    public function store(Request $request)
    {
        $user = $request->user();
        $isAdminPusat = $this->isAdminPusat($user);

        $validated = $request->validate([
            'outlet_id' => [
                $isAdminPusat ? 'required' : 'nullable',
                'exists:outlets,id',
            ],
            'payment_method' => 'required|string|max:50',
            'paid_amount' => 'required|numeric|min:0',
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|exists:products,product_id',
            'details.*.quantity' => 'required|integer|min:1',
        ]);

        // Outlet transaksi
        $outletId = $isAdminPusat
            ? $validated['outlet_id']
            : $user->outlet_id;

        if (!$outletId) {
            throw ValidationException::withMessages([
                'outlet_id' => ['Outlet user tidak ditemukan.'],
            ]);
        }

        return DB::transaction(function () use (
            $validated,
            $user,
            $outletId
        ) {
            $total = 0;
            $detailsData = [];

            // Periksa produk dan stok
            foreach ($validated['details'] as $item) {
                $product = Product::where('product_id', $item['product_id'])
                    ->where('outlet_id', $outletId)
                    ->lockForUpdate()
                    ->first();

                if (!$product) {
                    throw ValidationException::withMessages([
                        'details' => [
                            'Produk tidak ditemukan pada outlet yang dipilih.',
                        ],
                    ]);
                }

                if ($product->stock < $item['quantity']) {
                    throw ValidationException::withMessages([
                        'details' => [
                            "Stok {$product->name} tidak mencukupi. Stok tersedia: {$product->stock}.",
                        ],
                    ]);
                }

                $subtotal = $product->price * $item['quantity'];
                $total += $subtotal;

                $detailsData[] = [
                    'product' => $product,
                    'quantity' => $item['quantity'],
                    'price' => $product->price,
                    'subtotal' => $subtotal,
                ];
            }

            // Periksa jumlah pembayaran
            if ($validated['paid_amount'] < $total) {
                throw ValidationException::withMessages([
                    'paid_amount' => ['Uang pembayaran kurang dari total transaksi.'],
                ]);
            }

            // Buat invoice
            $invoiceNumber = 'TRX-' . now()->format('YmdHis')
                . '-' . strtoupper(Str::random(5));

            // Simpan transaksi utama
            $transaction = Transaction::create([
                'outlet_id' => $outletId,
                'user_id' => $user->id,
                'invoice_number' => $invoiceNumber,
                'total' => $total,
                'payment_method' => $validated['payment_method'],
                'paid_amount' => $validated['paid_amount'],
                'change_amount' => $validated['paid_amount'] - $total,
            ]);

            // Simpan detail dan kurangi stok
            foreach ($detailsData as $item) {
                $transaction->details()->create([
                    'product_id' => $item['product']->product_id,
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'subtotal' => $item['subtotal'],
                ]);

                $item['product']->decrement('stock', $item['quantity']);
            }

            return response()->json([
                'message' => 'Transaksi berhasil dibuat.',
                'data' => $transaction->load([
                    'user:id,name',
                    'outlet:id,name',
                    'details.product:product_id,name,price,img',
                ]),
            ], 201);
        });
    }

    // DESTROY: HAPUS TRANSAKSI
    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        // Penghapusan transaksi hanya untuk admin pusat
        if (!$this->isAdminPusat($user)) {
            return response()->json([
                'message' => 'Kamu tidak memiliki akses menghapus transaksi.',
            ], 403);
        }

        $transaction = Transaction::with('details.product')
            ->where('transaction_id', $id)
            ->first();

        if (!$transaction) {
            return response()->json([
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        }

        DB::transaction(function () use ($transaction) {
            // Kembalikan stok produk
            foreach ($transaction->details as $detail) {
                if ($detail->product) {
                    $detail->product->increment(
                        'stock',
                        $detail->quantity
                    );
                }
            }

            // Detail ikut terhapus karena cascadeOnDelete
            $transaction->delete();
        });

        return response()->json([
            'message' => 'Transaksi berhasil dihapus dan stok dikembalikan.',
        ]);
    }
}
