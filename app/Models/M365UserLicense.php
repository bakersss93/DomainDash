<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A licensed user of a client's Microsoft 365 tenant and the SKU ids assigned to them (snapshot). */
class M365UserLicense extends Model
{
    protected $table = 'm365_user_licenses';

    protected $fillable = ['client_id', 'tenant_id', 'user_object_id', 'display_name', 'user_principal_name', 'account_enabled', 'sku_ids', 'synced_at'];

    protected $casts = ['account_enabled' => 'boolean', 'sku_ids' => 'array', 'synced_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
