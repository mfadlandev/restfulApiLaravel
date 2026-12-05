<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    // Menampilkan daftar akun
    public function index(Request $request)
    {
        $user = $request->user();

        $query = User::with(['role', 'outlet']);

        // Admin outlet hanya melihat akun di outlet sendiri
        if ($user->role->name === 'admin_outlet') {
            $query->where('outlet_id', $user->outlet_id)
                ->whereHas('role', function ($q) {
                    $q->where('name', 'karyawan');
                });
        }

        // Pencarian nama atau email
        if ($request->filled('keyword')) {
            $keyword = $request->keyword;

            $query->where(function ($q) use ($keyword) {
                $q->where('name', 'like', "%{$keyword}%")
                    ->orWhere('email', 'like', "%{$keyword}%");
            });
        }

        // Filter role
        if ($request->filled('role_id')) {
            $query->where('role_id', $request->role_id);
        }

        // Filter outlet hanya untuk admin pusat
        if (
            $user->role->name === 'admin_pusat' &&
            $request->filled('outlet_id')
        ) {
            $query->where('outlet_id', $request->outlet_id);
        }

        return response()->json(
            $query->latest()->paginate($request->limit ?? 8)
        );
    }

    // Menambahkan akun
    public function store(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:6',
            'role_id' => 'required|exists:roles,id',
            'outlet_id' => 'nullable|exists:outlets,id',
        ]);

        $role = Role::findOrFail($validated['role_id']);

        // Admin outlet hanya boleh membuat akun karyawan
        if ($user->role->name === 'admin_outlet') {
            if ($role->name !== 'karyawan') {
                return response()->json([
                    'message' => 'Admin outlet hanya dapat membuat akun karyawan.',
                ], 403);
            }

            $validated['outlet_id'] = $user->outlet_id;
        }

        // Akun admin pusat tidak terikat outlet
        if ($role->name === 'admin_pusat') {
            $validated['outlet_id'] = null;
        } elseif (empty($validated['outlet_id'])) {
            return response()->json([
                'message' => 'Outlet wajib dipilih untuk akun ini.',
            ], 422);
        }

        $account = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'role_id' => $validated['role_id'],
            'outlet_id' => $validated['outlet_id'],
        ]);

        return response()->json([
            'message' => 'Akun berhasil ditambahkan.',
            'data' => $account->load(['role', 'outlet']),
        ], 201);
    }

    // Menampilkan detail akun
    public function show(Request $request, string $id)
    {
        $account = $this->findAccount($request, $id);

        return response()->json([
            'data' => $account->load(['role', 'outlet']),
        ]);
    }

    // Mengubah akun
    public function update(Request $request, string $id)
    {
        $user = $request->user();
        $account = $this->findAccount($request, $id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => [
                'required',
                'email',
                Rule::unique('users', 'email')->ignore($account->id),
            ],
            'password' => 'nullable|string|min:6',
            'role_id' => 'required|exists:roles,id',
            'outlet_id' => 'nullable|exists:outlets,id',
        ]);

        $role = Role::findOrFail($validated['role_id']);

        if ($user->role->name === 'admin_outlet') {
            if ($role->name !== 'karyawan') {
                return response()->json([
                    'message' => 'Admin outlet hanya dapat mengelola akun karyawan.',
                ], 403);
            }

            $validated['outlet_id'] = $user->outlet_id;
        }

        if ($role->name === 'admin_pusat') {
            $validated['outlet_id'] = null;
        } elseif (empty($validated['outlet_id'])) {
            return response()->json([
                'message' => 'Outlet wajib dipilih untuk akun ini.',
            ], 422);
        }

        $data = [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'role_id' => $validated['role_id'],
            'outlet_id' => $validated['outlet_id'],
        ];

        // Password hanya diubah jika diisi
        if (!empty($validated['password'])) {
            $data['password'] = Hash::make($validated['password']);
        }

        $account->update($data);

        return response()->json([
            'message' => 'Akun berhasil diperbarui.',
            'data' => $account->load(['role', 'outlet']),
        ]);
    }

    // Menghapus akun
    public function destroy(Request $request, string $id)
    {
        $account = $this->findAccount($request, $id);

        // Tidak boleh menghapus akun sendiri
        if ($account->id === $request->user()->id) {
            return response()->json([
                'message' => 'Anda tidak dapat menghapus akun sendiri.',
            ], 422);
        }

        $account->delete();

        return response()->json([
            'message' => 'Akun berhasil dihapus.',
        ]);
    }

    // Membatasi akun yang boleh diakses
    private function findAccount(Request $request, string $id)
    {
        $user = $request->user();

        $query = User::query();

        if ($user->role->name === 'admin_outlet') {
            $query->where('outlet_id', $user->outlet_id)
                ->whereHas('role', function ($q) {
                    $q->where('name', 'karyawan');
                });
        }

        return $query->findOrFail($id);
    }
}
