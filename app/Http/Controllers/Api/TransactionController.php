<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Transaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Midtrans\Config;
use Midtrans\CoreApi;

class TransactionController extends Controller
{
    // Memeriksa role user
    private function isAdminPusat($user): bool
    {
        $role = $user->role->name ?? $user->role ?? null;

        return $role === 'admin_pusat';
    }

    private function configureMidtrans(): void
    {
        Config::$serverKey = config('services.midtrans.server_key');
        Config::$isProduction = (bool) config('services.midtrans.is_production');
        Config::$isSanitized = true;
        Config::$is3ds = true;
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
            'payment_method' => 'required|in:cash,qris',
            'paid_amount' => 'required|numeric|min:0',
            'details' => 'required|array|min:1',
            'details.*.product_id' => 'required|exists:products,product_id',
            'details.*.quantity' => 'required|integer|min:1',
        ]);

        $outletId = $isAdminPusat
            ? ($validated['outlet_id'] ?? null)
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

            $isQris = $validated['payment_method'] === 'qris';

            // Cash wajib membayar sesuai total
            if (!$isQris && $validated['paid_amount'] < $total) {
                throw ValidationException::withMessages([
                    'paid_amount' => [
                        'Uang pembayaran kurang dari total transaksi.',
                    ],
                ]);
            }

            // QRIS belum dibayar, jadi paid_amount masih 0
            $paidAmount = $isQris
                ? 0
                : $validated['paid_amount'];

            $changeAmount = $isQris
                ? 0
                : $paidAmount - $total;

            $invoiceNumber = 'TRX-' . now()->format('YmdHis')
                . '-' . strtoupper(Str::random(5));

            // Buat transaksi lokal
            $transaction = Transaction::create([
                'outlet_id' => $outletId,
                'user_id' => $user->id,
                'invoice_number' => $invoiceNumber,
                'total' => $total,
                'payment_method' => $validated['payment_method'],
                'paid_amount' => $paidAmount,
                'change_amount' => $changeAmount,
            ]);

            // Simpan detail transaksi dan reservasi stok
            foreach ($detailsData as $item) {
                $transaction->details()->create([
                    'product_id' => $item['product']->product_id,
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'subtotal' => $item['subtotal'],
                ]);

                $item['product']->decrement('stock', $item['quantity']);
            }

            // CASH: langsung lunas
            if (!$isQris) {
                $transaction->forceFill([
                    'transaction_status' => 'settlement',
                ])->save();

                return response()->json([
                    'message' => 'Transaksi cash berhasil dibuat.',
                    'data' => $transaction->load([
                        'user:id,name',
                        'outlet:id,name',
                        'details.product:product_id,name,price,img',
                    ]),
                ], 201);
            }

            // QRIS: buat pembayaran ke Midtrans
            $this->configureMidtrans();

            try {
                $midtransResponse = CoreApi::charge([
                    'payment_type' => 'qris',

                    'transaction_details' => [
                        'order_id' => $invoiceNumber,
                        'gross_amount' => (int) round($total),
                    ],

                    'qris' => [
                        'acquirer' => 'gopay',
                    ],
                ]);

                $response = json_decode(
                    json_encode($midtransResponse),
                    true
                );

                $qrUrl = null;


                $qrUrl = null;

                // Prioritaskan generate-qr-code untuk QRIS Sandbox Simulator
                foreach ($response['actions'] ?? [] as $action) {
                    if ($action['name'] === 'generate-qr-code') {
                        $qrUrl = $action['url'];
                        break;
                    }
                }

                // Fallback jika generate-qr-code tidak tersedia
                if (!$qrUrl) {
                    foreach ($response['actions'] ?? [] as $action) {
                        if ($action['name'] === 'generate-qr-code-v2') {
                            $qrUrl = $action['url'];
                            break;
                        }
                    }
                }


                $transaction->forceFill([
                    'transaction_status' => 'pending',
                    'midtrans_transaction_id' => $response['transaction_id'],
                    'qr_url' => $qrUrl,
                ])->save();

                return response()->json([
                    'message' => 'QRIS berhasil dibuat. Menunggu pembayaran.',
                    'data' => $transaction->load([
                        'user:id,name',
                        'outlet:id,name',
                        'details.product:product_id,name,price,img',
                    ]),
                    'payment' => [
                        'transaction_status' => $response['transaction_status'],
                        'qr_url' => $qrUrl,
                        'order_id' => $invoiceNumber,
                    ],
                ], 201);
            } catch (\Throwable $e) {
                // Jika pembuatan QRIS gagal, kembalikan stok
                foreach ($detailsData as $item) {
                    $item['product']->increment(
                        'stock',
                        $item['quantity']
                    );
                }

                $transaction->delete();

                throw new \Exception(
                    'Gagal membuat pembayaran QRIS: ' . $e->getMessage()
                );
            }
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


    public function notification(Request $request)
    {
        $payload = $request->all();

        $orderId = (string) ($payload['order_id'] ?? '');
        $statusCode = (string) ($payload['status_code'] ?? '');
        $grossAmount = (string) ($payload['gross_amount'] ?? '');
        $signature = (string) ($payload['signature_key'] ?? '');

        $serverKey = config('services.midtrans.signature_key');

        if (!$serverKey) {
            Log::error('Midtrans Server Key tidak ditemukan di konfigurasi.');

            return response()->json([
                'message' => 'Server Key tidak ditemukan.',
            ], 500);
        }

        $expectedSignature = hash(
            'sha512',
            $orderId . $statusCode . $grossAmount . $serverKey
        );

        if (!hash_equals($expectedSignature, $signature)) {
            Log::warning('Midtrans signature tidak cocok', [
                'order_id' => $orderId,
                'status_code' => $statusCode,
                'gross_amount' => $grossAmount,
                'server_key_loaded' => true,
                'signature_received_length' => strlen($signature),
            ]);

            return response()->json([
                'message' => 'Signature tidak valid.',
            ], 403);
        }

        $transaction = Transaction::with('details.product')
            ->where('invoice_number', $orderId)
            ->first();

        if (!$transaction) {
            return response()->json([
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        }

        if (abs((float) $grossAmount - (float) $transaction->total) > 0.01) {
            return response()->json([
                'message' => 'Nominal pembayaran tidak sesuai.',
            ], 400);
        }

        $status = $payload['transaction_status'] ?? '';

        DB::transaction(function () use ($transaction, $status) {
            $lockedTransaction = Transaction::with('details.product')
                ->where('transaction_id', $transaction->transaction_id)
                ->lockForUpdate()
                ->first();

            if (!$lockedTransaction || $lockedTransaction->transaction_status !== 'pending') {
                return;
            }

            if ($status === 'settlement') {
                $lockedTransaction->forceFill([
                    'transaction_status' => 'settlement',
                    'paid_amount' => $lockedTransaction->total,
                    'change_amount' => 0,
                ])->save();
            } elseif (in_array($status, ['expire', 'deny', 'cancel'])) {
                $lockedTransaction->forceFill([
                    'transaction_status' => $status,
                ])->save();

                foreach ($lockedTransaction->details as $detail) {
                    if ($detail->product) {
                        $detail->product->increment('stock', $detail->quantity);
                    }
                }
            }
        });

        return response()->json([
            'message' => 'Notifikasi berhasil diproses.',
        ]);
    }
}
