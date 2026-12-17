<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One day of email totals for one direction of an Email Gateway Defense account (our own history beyond the API's 30 days). */
class BarracudaEgdDaily extends Model
{
    protected $table = 'barracuda_egd_daily';

    protected $fillable = ['barracuda_egd_account_id', 'day', 'direction', 'actions', 'threats'];

    protected $casts = ['actions' => 'array', 'threats' => 'array', 'day' => 'date:Y-m-d'];
}
