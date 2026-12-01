<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->product_id,
            'outlet_id' => $this->outlet_id,

            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'price' => $this->price,
            'stock' => $this->stock,
            'img' => $this->img,
            'img_url' => $this->img
                ? url('storage/' . $this->img)
                : null,

            'category' => [
                'id' => $this->category?->category_id,
                'name' => $this->category?->category,
            ],

            // Tambahkan relasi outlet
            'outlet' => [
                'id' => $this->outlet?->id,
                'name' => $this->outlet?->name,
            ],

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
