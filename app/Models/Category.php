<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $primaryKey = 'category_id';

    protected $fillable = [
        'outlet_id',
        'category',
    ];

    public function outlet()
    {
        return $this->belongsTo(
            Outlet::class,
            'outlet_id',
            'id'
        );
    }

    public function products()
    {
        return $this->hasMany(
            Product::class,
            'category_id',
            'category_id'
        );
    }
}
