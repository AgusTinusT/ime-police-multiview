<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SupportDonation extends Model
{
    protected $fillable = [
        'goal_key',
        'period',
        'donor_key',
        'name',
        'amount',
        'is_verified',
        'is_anonymous',
        'source',
        'donated_at',
        'archived_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'is_verified' => 'boolean',
        'is_anonymous' => 'boolean',
        'donated_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function scopeActiveForGoal(Builder $query, string $goalKey): Builder
    {
        return $query->where('goal_key', $goalKey)->whereNull('archived_at');
    }
}
