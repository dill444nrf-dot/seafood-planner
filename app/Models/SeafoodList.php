<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SeafoodList extends Model
{
    use HasFactory;

    protected $fillable = [
    'user_id',
    'restaurant_id',
    'nama_menu',
    'foto',
    'bahan_utama',
    'cara_memasak',
    'catatan',
];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function restaurant()
    {
        return $this->belongsTo(Restaurant::class);
    }
}