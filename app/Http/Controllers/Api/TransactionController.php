<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\Voucher;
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

        // HITUNG STATISTIK DARI SELURUH DATA SESUAI FILTER
        $totalRevenue = (clone $query)
            ->where('transaction_status', 'settlement')
            ->sum('total');

        $todayTransactions = (clone $query)
            ->whereDate('created_at', today())
            ->count();

        // AMBIL DATA TRANSAKSI DENGAN PAGINATION
        $transactions = $query
            ->latest('created_at')
            ->paginate($request->integer('limit', 8));

        // Tambahkan statistik tanpa mengubah struktur pagination
        $response = $transactions->toArray();

        $response['total_revenue'] = (float) $totalRevenue;
        $response['today_transactions'] = $todayTransactions;

        return response()->json($response);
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
            'voucher' => 'nullable|array',
            'voucher.code' => 'nullable|string|max:100',
            'customer_name' => 'nullable|string|max:100',
            'order_type' => 'required|in:Dine In,Take Away',
        ]);

        $outletId = $isAdminPusat
            ? ($validated['outlet_id'] ?? null)
            : $user->outlet_id;

        if (!$outletId) {
            throw ValidationException::withMessages([
                'outlet_id' => ['Outlet user tidak ditemukan.'],
            ]);
        }

        $voucherCode = strtoupper(trim(
            data_get($validated, 'voucher.code', '')
        ));

        return DB::transaction(function () use (
            $validated,
            $user,
            $outletId,
            $voucherCode
        ) {
            $subtotal = 0;
            $detailsData = [];

            // 1. HITUNG SUBTOTAL DARI DATABASE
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

                $lineSubtotal = round(
                    (float) $product->price * $item['quantity'],
                    2
                );

                $subtotal += $lineSubtotal;

                $detailsData[] = [
                    'product' => $product,
                    'quantity' => $item['quantity'],
                    'price' => $product->price,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $subtotal = round($subtotal, 2);

            // 2. VALIDASI DAN HITUNG VOUCHER
            $voucher = null;
            $discountAmount = 0;

            if ($voucherCode !== '') {
                $voucher = Voucher::where('code', $voucherCode)
                    ->where(function ($query) use ($outletId) {
                        $query->whereNull('outlet_id')
                            ->orWhere('outlet_id', $outletId);
                    })
                    ->lockForUpdate()
                    ->first();

                if (!$voucher) {
                    throw ValidationException::withMessages([
                        'voucher' => [
                            'Voucher tidak ditemukan atau tidak berlaku untuk outlet ini.',
                        ],
                    ]);
                }

                if (!$voucher->is_active) {
                    throw ValidationException::withMessages([
                        'voucher' => ['Voucher sedang tidak aktif.'],
                    ]);
                }

                if (
                    $voucher->starts_at &&
                    now()->lt($voucher->starts_at)
                ) {
                    throw ValidationException::withMessages([
                        'voucher' => ['Voucher belum mulai berlaku.'],
                    ]);
                }

                if (
                    $voucher->ends_at &&
                    now()->gt($voucher->ends_at)
                ) {
                    throw ValidationException::withMessages([
                        'voucher' => ['Masa berlaku voucher sudah berakhir.'],
                    ]);
                }

                if (
                    $voucher->quota !== null &&
                    $voucher->used_count >= $voucher->quota
                ) {
                    throw ValidationException::withMessages([
                        'voucher' => ['Kuota voucher sudah habis.'],
                    ]);
                }

                if ($subtotal < $voucher->min_purchase) {
                    throw ValidationException::withMessages([
                        'voucher' => [
                            'Minimal pembelian untuk voucher ini adalah Rp' .
                                number_format($voucher->min_purchase, 0, ',', '.') . '.',
                        ],
                    ]);
                }

                // Hitung diskon persentase atau nominal tetap
                if ($voucher->discount_type === 'percentage') {
                    $discountAmount = $subtotal *
                        ((float) $voucher->discount_value / 100);

                    // Batasi diskon maksimal jika ditentukan
                    if ($voucher->max_discount !== null) {
                        $discountAmount = min(
                            $discountAmount,
                            (float) $voucher->max_discount
                        );
                    }
                } else {
                    $discountAmount = (float) $voucher->discount_value;
                }

                // Diskon tidak boleh melebihi subtotal
                $discountAmount = round(
                    min($discountAmount, $subtotal),
                    2
                );
            }

            // 3. HITUNG TOTAL SETELAH DISKON
            $total = round(max(0, $subtotal - $discountAmount), 2);

            $isQris = $validated['payment_method'] === 'qris';

            // 4. VALIDASI PEMBAYARAN CASH
            if (!$isQris && $validated['paid_amount'] < $total) {
                throw ValidationException::withMessages([
                    'paid_amount' => [
                        'Uang pembayaran kurang dari total transaksi.',
                    ],
                ]);
            }

            $paidAmount = $isQris
                ? 0
                : (float) $validated['paid_amount'];

            $changeAmount = $isQris
                ? 0
                : round($paidAmount - $total, 2);

            $invoiceNumber = 'TRX-' . now()->format('YmdHis')
                . '-' . strtoupper(Str::random(5));

            // 5. SIMPAN TRANSAKSI
            $transaction = Transaction::create([
                'outlet_id' => $outletId,
                'user_id' => $user->id,
                'invoice_number' => $invoiceNumber,

                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'voucher_code' => $voucher ? $voucher->code : null,
                'total' => $total,

                'customer_name' => $validated['customer_name'] ?? null,
                'order_type' => $validated['order_type'],

                'payment_method' => $validated['payment_method'],
                'paid_amount' => $paidAmount,
                'change_amount' => $changeAmount,

                'transaction_status' => $isQris
                    ? 'pending'
                    : 'settlement',
            ]);

            // 6. SIMPAN DETAIL DAN KURANGI STOK
            foreach ($detailsData as $item) {
                $transaction->details()->create([
                    'product_id' => $item['product']->product_id,
                    'quantity' => $item['quantity'],
                    'price' => $item['price'],
                    'subtotal' => $item['subtotal'],
                ]);

                $item['product']->decrement(
                    'stock',
                    $item['quantity']
                );
            }

            // 7. TAMBAH PEMAKAIAN VOUCHER
            if ($voucher) {
                $voucher->increment('used_count');
            }

            // 8. CASH: TRANSAKSI LANGSUNG LUNAS
            if (!$isQris) {
                return response()->json([
                    'message' => 'Transaksi cash berhasil dibuat.',
                    'data' => $transaction->load([
                        'user:id,name',
                        'outlet:id,name',
                        'details.product:product_id,name,price,img',
                    ]),
                ], 201);
            }

            // 9. QRIS: BUAT PEMBAYARAN MIDTRANS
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

                // Prioritaskan generate-qr-code
                foreach ($response['actions'] ?? [] as $action) {
                    if (($action['name'] ?? '') === 'generate-qr-code') {
                        $qrUrl = $action['url'];
                        break;
                    }
                }

                // Fallback generate-qr-code-v2
                if (!$qrUrl) {
                    foreach ($response['actions'] ?? [] as $action) {
                        if (($action['name'] ?? '') === 'generate-qr-code-v2') {
                            $qrUrl = $action['url'];
                            break;
                        }
                    }
                }

                if (!$qrUrl) {
                    throw new \Exception('URL QRIS tidak ditemukan dari Midtrans.');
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
                // Kembalikan stok jika pembuatan QRIS gagal
                foreach ($detailsData as $item) {
                    $item['product']->increment(
                        'stock',
                        $item['quantity']
                    );
                }

                // Exception akan membatalkan seluruh DB transaction,
                // termasuk transaksi dan penambahan used_count voucher.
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

                // Kembalikan stok
                foreach ($lockedTransaction->details as $detail) {
                    if ($detail->product) {
                        $detail->product->increment(
                            'stock',
                            $detail->quantity
                        );
                    }
                }

                // Kembalikan kuota voucher
                if ($lockedTransaction->voucher_code) {
                    Voucher::where('code', $lockedTransaction->voucher_code)
                        ->where(function ($query) use ($lockedTransaction) {
                            $query->whereNull('outlet_id')
                                ->orWhere('outlet_id', $lockedTransaction->outlet_id);
                        })
                        ->where('used_count', '>', 0)
                        ->decrement('used_count');
                }
            }
        });

        return response()->json([
            'message' => 'Notifikasi berhasil diproses.',
        ]);
    }
}
