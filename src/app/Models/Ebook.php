<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ebook extends Model
{
    protected $fillable = [
        'title', 'author', 'description', 'file_key',
        'file_size', 'page_count', 'published_at',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];
}
