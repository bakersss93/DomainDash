<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarracudaProduct extends Model
{
    protected $fillable = ['barracuda_account_id', 'product', 'category', 'state', 'is_trial', 'serial', 'last_updated', 'synced_at'];

    protected $casts = ['is_trial' => 'boolean', 'last_updated' => 'datetime', 'synced_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(BarracudaAccount::class, 'barracuda_account_id');
    }

    public function name(): string
    {
        return (string) (config('barracuda.products.'.$this->product)[0] ?? $this->product);
    }

    public function categoryLabel(): ?string
    {
        return $this->category ? (config('barracuda.categories.'.$this->category) ?? $this->category) : null;
    }

    /** @return array{0:string,1:string} label, badge variant */
    public function stateLabel(): array
    {
        return config('barracuda.states.'.$this->state) ?? [$this->state, 'neutral'];
    }

    /** Counts as a product the client has (not a trial, not waiting to be activated). */
    public function isActive(): bool
    {
        return in_array($this->state, (array) config('barracuda.active_states'), true) && ! $this->is_trial;
    }
}
