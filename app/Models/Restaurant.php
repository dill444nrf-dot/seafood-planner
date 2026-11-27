<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Restaurant extends Model
{
    use HasFactory;

    protected $fillable = [
        'nama_tempat',
        'kategori',
        'alamat',
    ];

    public function seafoodLists()
    {
        return $this->hasMany(SeafoodList::class);
    }
}