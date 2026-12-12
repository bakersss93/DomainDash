<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An Email Gateway Defense API account (beta) with its domains and reduced statistics. */
class BarracudaEgdAccount extends Model
{
    protected $fillable = ['account_id', 'name', 'region', 'status', 'client_id', 'listed', 'domains', 'statistics', 'last_attempt_at', 'last_success_at', 'last_error'];

    protected $casts = ['listed' => 'boolean', 'domains' => 'array', 'statistics' => 'array', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
