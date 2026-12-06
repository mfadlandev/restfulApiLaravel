<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VoucherController extends Controller
{
    // Cek apakah user merupakan admin pusat
    private function isAdminPusat($user)
    {
        $roleName = $user->role->name ?? $user->role;

        return $roleName === 'admin_pusat';
    }

    // Daftar voucher
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Voucher::with(['outlet:id,name', 'creator:id,name']);

        // Admin outlet hanya melihat voucher outlet sendiri
        if (!$this->isAdminPusat($user)) {
            $query->where('outlet_id', $user->outlet_id);
        }

        $vouchers = $query
            ->latest()
            ->paginate($request->integer('limit', 10));

        return response()->json($vouchers);
    }

    // Simpan voucher baru
    public function store(Request $request)
    {
        $user = $request->user();
        $isAdminPusat = $this->isAdminPusat($user);

        $rules = [
            'code' => [
                'required',
                'string',
                'max:50',
                'alpha_dash',
                'unique:vouchers,code',
            ],
            'name' => ['nullable', 'string', 'max:255'],
            'discount_type' => [
                'required',
                Rule::in(['percentage', 'fixed']),
            ],
            'discount_value' => [
                'required',
                'numeric',
                'gt:0',
                'max:' . ($request->discount_type === 'percentage' ? 100 : 999999999999),
            ],
            'max_discount' => [
                'nullable',
                'numeric',
                'gt:0',
            ],
            'min_purchase' => [
                'nullable',
                'numeric',
                'min:0',
            ],
            'quota' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        if ($isAdminPusat) {
            $rules['outlet_id'] = [
                'nullable',
                'exists:outlets,id',
            ];
        }

        $data = $request->validate($rules);

        // Normalisasi kode voucher
        $data['code'] = strtoupper($data['code']);

        // Admin outlet otomatis menggunakan outlet miliknya
        $data['outlet_id'] = $isAdminPusat
            ? ($data['outlet_id'] ?? null)
            : $user->outlet_id;

        $data['created_by'] = $user->id;

        $voucher = Voucher::create($data);

        return response()->json([
            'message' => 'Voucher berhasil dibuat',
            'data' => $voucher,
        ], 201);
    }

    // Detail voucher
    public function show(Request $request, Voucher $voucher)
    {
        $user = $request->user();

        if (
            !$this->isAdminPusat($user) &&
            $voucher->outlet_id != $user->outlet_id
        ) {
            abort(403, 'Kamu tidak memiliki akses ke voucher ini');
        }

        return response()->json([
            'data' => $voucher->load(['outlet:id,name', 'creator:id,name']),
        ]);
    }

    // Update voucher
    public function update(Request $request, Voucher $voucher)
    {
        $user = $request->user();
        $isAdminPusat = $this->isAdminPusat($user);

        if (
            !$isAdminPusat &&
            $voucher->outlet_id != $user->outlet_id
        ) {
            abort(403, 'Kamu tidak memiliki akses ke voucher ini');
        }

        $rules = [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:50',
                'alpha_dash',
                Rule::unique('vouchers', 'code')
                    ->ignore($voucher->voucher_id, 'voucher_id'),
            ],
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'discount_type' => [
                'sometimes',
                'required',
                Rule::in(['percentage', 'fixed']),
            ],
            'discount_value' => [
                'sometimes',
                'required',
                'numeric',
                'gt:0',
                'max:999999999999',
            ],
            'max_discount' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'min_purchase' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'quota' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
        ];

        if ($isAdminPusat) {
            $rules['outlet_id'] = ['sometimes', 'nullable', 'exists:outlets,id'];
        }

        $data = $request->validate($rules);

        if (isset($data['code'])) {
            $data['code'] = strtoupper($data['code']);
        }

        $voucher->update($data);

        return response()->json([
            'message' => 'Voucher berhasil diperbarui',
            'data' => $voucher->fresh(),
        ]);
    }

    // Hapus voucher
    public function destroy(Request $request, Voucher $voucher)
    {
        $user = $request->user();

        if (
            !$this->isAdminPusat($user) &&
            $voucher->outlet_id != $user->outlet_id
        ) {
            abort(403, 'Kamu tidak memiliki akses ke voucher ini');
        }

        $voucher->delete();

        return response()->json([
            'message' => 'Voucher berhasil dihapus',
        ]);
    }
}
