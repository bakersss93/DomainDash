<?php

namespace App\Models;

use App\Services\Barracuda\BarracudaProductTypes;
use Illuminate\Database\Eloquent\Builder;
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
        return app(BarracudaProductTypes::class)->name((string) $this->product);
    }

    public function categoryLabel(): ?string
    {
        return app(BarracudaProductTypes::class)->categoryLabel((string) $this->product, $this->category);
    }

    /** Products an administrator has not switched off (Settings > BarracudaONE > Products). Disabled data stays stored. */
    public function scopeVisible(Builder $query): Builder
    {
        $off = app(BarracudaProductTypes::class)->disabledCodes();

        return $off === [] ? $query : $query->whereNotIn($query->qualifyColumn('product'), $off);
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
