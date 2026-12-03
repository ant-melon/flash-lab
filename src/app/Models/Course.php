<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Course extends Model
{
    protected $fillable = [
        'title', 'slug', 'description', 'teacher', 'price',
        'cover_url', 'status', 'published_at',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'published_at' => 'datetime',
    ];

    public function chapters()
    {
        return $this->hasMany(Chapter::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }
}
