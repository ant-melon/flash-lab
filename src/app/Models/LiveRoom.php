<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LiveRoom extends Model
{
    protected $fillable = [
        'course_id', 'title', 'online_count', 'starts_at', 'ends_at', 'status',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }
}
