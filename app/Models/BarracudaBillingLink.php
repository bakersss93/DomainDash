<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Staff-only: a client's Barracuda product linked to one HaloPSA recurring invoice line. */
class BarracudaBillingLink extends Model
{
    protected $fillable = [
        'client_id', 'product', 'halo_recurring_invoice_id', 'halo_recurring_invoice_name', 'halo_line_id', 'halo_line_label',
        'line_inactive', 'billed_quantity', 'billed_synced_at', 'billing_error', 'last_pushed_at',
    ];

    protected $casts = ['line_inactive' => 'boolean', 'billed_quantity' => 'integer', 'billed_synced_at' => 'datetime', 'last_pushed_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
