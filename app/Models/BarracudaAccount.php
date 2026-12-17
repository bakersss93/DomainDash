<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A BarracudaONE (child) account. clients.id mapping lives in client_id (one account to one client). */
class BarracudaAccount extends Model
{
    protected $fillable = ['account_id', 'name', 'client_id', 'listed', 'last_attempt_at', 'last_success_at', 'last_error_reason', 'last_error'];

    protected $casts = ['listed' => 'boolean', 'last_attempt_at' => 'datetime', 'last_success_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(BarracudaProduct::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(BarracudaAlert::class);
    }

    public function backupTotals(): HasMany
    {
        return $this->hasMany(BarracudaBackupTotal::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(BarracudaReport::class);
    }

    public function displayName(): string
    {
        return $this->name ?: 'Account '.$this->account_id;
    }
}
