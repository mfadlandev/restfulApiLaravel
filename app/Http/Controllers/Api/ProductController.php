<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{

    public function index(Request $request)
    {
        $user = $request->user();

        $query = Product::with(['category', 'outlet']);

        // Admin outlet hanya melihat produk outlet miliknya
        if ($user->role->name !== 'admin_pusat') {
            $query->where('outlet_id', $user->outlet_id);
        }

        // Admin pusat dapat memfilter berdasarkan outlet
        if (
            $user->role->name === 'admin_pusat' &&
            $request->filled('outlet_id')
        ) {
            $query->where('outlet_id', $request->outlet_id);
        }

        // Filter kategori berdasarkan nama
        if ($request->filled('category_name')) {
            $query->whereHas('category', function ($q) use ($request) {
                $q->where('category', $request->category_name);
            });
        } elseif ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Pencarian produk
        if ($request->filled('keyword')) {
            $query->where(
                'name',
                'like',
                '%' . $request->keyword . '%'
            );
        }

        $limit = $request->input('limit', 8);

        $products = $query->paginate($limit);

        return ProductResource::collection($products);
    }


    public function store(Request $request)
    {
        $user = auth()->user();

        // Validasi data produk
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'category_id' => 'required|exists:categories,category_id',
            'img' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        // Tentukan outlet produk
        if ($user->role->name === 'admin_pusat') {
            // Admin pusat wajib memilih outlet
            $request->validate([
                'outlet_id' => 'required|exists:outlets,id',
            ]);

            $outletId = $request->outlet_id;
        } else {
            // Admin outlet otomatis memakai outlet miliknya
            $outletId = $user->outlet_id;
        }

        // Pastikan kategori berasal dari outlet yang sesuai
        $category = Category::where('category_id', $validated['category_id'])
            ->where('outlet_id', $outletId)
            ->first();

        if (!$category) {
            return response()->json([
                'message' => 'Kategori tidak ditemukan pada outlet tersebut.',
            ], 422);
        }

        // Upload gambar jika ada
        if ($request->hasFile('img')) {
            $validated['img'] = $request->file('img')
                ->store('products', 'public');
        }

        // Tambahkan outlet dan slug
        $validated['outlet_id'] = $outletId;
        $validated['slug'] = $outletId . '-' . Str::slug($validated['name']);

        // Simpan produk
        $product = Product::create($validated);

        return response()->json([
            'message' => 'Produk berhasil ditambahkan.',
            'data' => new ProductResource($product),
        ], 201);
    }

    public function show(Request $request, string $id)
    {
        $user = $request->user();

        $query = Product::with('category');

        if ($user->role->name !== 'admin_pusat') {
            $query->where('outlet_id', $user->outlet_id);
        }

        $product = $query->findOrFail($id);

        return new ProductResource($product);
    }



    public function update(Request $request, string $id)
    {
        $user = $request->user();

        $query = Product::query();

        if ($user->role->name !== 'admin_pusat') {
            $query->where('outlet_id', $user->outlet_id);
        }

        $product = $query->findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string',
            'category_id' => 'required|exists:categories,category_id',
            'price' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'img' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ]);

        // Tentukan outlet tujuan produk
        if ($user->role->name === 'admin_pusat') {
            $request->validate([
                'outlet_id' => 'required|exists:outlets,id',
            ]);

            $outletId = $request->outlet_id;
        } else {
            $outletId = $user->outlet_id;
        }

        // Pastikan kategori berasal dari outlet tujuan
        $category = Category::where('category_id', $validated['category_id'])
            ->where('outlet_id', $outletId)
            ->first();

        if (!$category) {
            return response()->json([
                'message' => 'Kategori tidak ditemukan pada outlet tujuan.',
            ], 422);
        }

        $path = $product->img;

        if ($request->hasFile('img')) {

            // Hapus gambar lama jika memang ada
            if (
                $product->img &&
                Storage::disk('public')->exists($product->img)
            ) {
                Storage::disk('public')->delete($product->img);
            }

            // Simpan gambar baru
            $path = $request->file('img')->store('products', 'public');
        }

        $product->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'outlet_id' => $outletId,
            'category_id' => $validated['category_id'],
            'price' => $validated['price'],
            'stock' => $validated['stock'],
            'img' => $path,
            'slug' => $outletId . '-' . Str::slug($validated['name']),
        ]);

        return new ProductResource($product->load(['category', 'outlet']));
    }



    public function destroy(Request $request, string $id)
    {
        $user = $request->user();

        $query = Product::query();

        if ($user->role->name !== 'admin_pusat') {
            $query->where('outlet_id', $user->outlet_id);
        }

        $product = $query->findOrFail($id);

        // Jangan hapus produk yang sudah masuk riwayat transaksi
        if ($product->transactionDetails()->exists()) {
            return response()->json([
                'message' => 'Produk sudah digunakan dalam transaksi dan tidak bisa dihapus.'
            ], 422);
        }

        // Hapus gambar produk dari storage
        if (
            $product->img &&
            Storage::disk('public')->exists($product->img)
        ) {
            Storage::disk('public')->delete($product->img);
        }

        $product->delete();

        return response()->json([
            'message' => 'Product deleted successfully'
        ]);
    }
}
