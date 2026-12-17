<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BarracudaBackupTotal extends Model
{
    protected $fillable = ['barracuda_account_id', 'range', 'sources', 'data_size', 'synced_at'];

    protected $casts = ['sources' => 'array', 'data_size' => 'integer', 'synced_at' => 'datetime'];
}
