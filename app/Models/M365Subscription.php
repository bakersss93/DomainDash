<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Snapshot of one subscribed SKU (licence package) in a client's Microsoft 365 tenant. */
class M365Subscription extends Model
{
    protected $table = 'm365_subscriptions';

    protected $fillable = [
        'client_id', 'tenant_id', 'sku_id', 'sku_part_number', 'friendly_name', 'applies_to', 'capability_status',
        'prepaid_enabled', 'prepaid_suspended', 'prepaid_warning', 'consumed_units', 'synced_at',
    ];

    protected $casts = [
        'prepaid_enabled' => 'integer', 'prepaid_suspended' => 'integer', 'prepaid_warning' => 'integer',
        'consumed_units' => 'integer', 'synced_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Purchased (enabled) licences. */
    public function total(): int
    {
        return (int) $this->prepaid_enabled;
    }

    /** Licences assigned to users or groups (Microsoft's consumedUnits). */
    public function assigned(): int
    {
        return (int) $this->consumed_units;
    }

    public function available(): int
    {
        return max(0, $this->total() - $this->assigned());
    }

    /** Trial / free / "unlimited" pools (e.g. 10,000 or 1,000,000 free seats) are listed but left out of totals and warnings. */
    public function isPool(): bool
    {
        return $this->prepaid_enabled >= 10000;
    }

    public function displayName(): string
    {
        return $this->friendly_name ?: $this->sku_part_number;
    }

    /** enabled | warning | suspended | other status text (lower case) */
    public function health(): string
    {
        $status = strtolower((string) $this->capability_status);
        if ($status === 'suspended' || ($this->prepaid_suspended > 0 && $this->prepaid_enabled === 0)) {
            return 'suspended';
        }
        if ($status === 'warning' || $this->prepaid_warning > 0 || $this->prepaid_suspended > 0) {
            return 'warning';
        }

        return $status === '' || $status === 'enabled' ? 'enabled' : $status;
    }
}
