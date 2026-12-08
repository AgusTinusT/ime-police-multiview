<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TimestampNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'video_id',
        'video_title',
        'officer_name',
        'timestamp_seconds',
        'note',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'timestamp_seconds' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
