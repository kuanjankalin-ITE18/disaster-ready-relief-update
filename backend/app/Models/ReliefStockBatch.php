<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReliefStockBatch extends Model
{
    protected $fillable = ['expires_on', 'quantity_remaining'];

    protected $casts = ['quantity_remaining' => 'integer'];
}
