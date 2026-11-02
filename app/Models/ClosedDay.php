<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClosedDay extends Model
{
    protected $fillable = ['closed_date', 'reason'];

    protected function casts(): array
    {
        return ['closed_date' => 'date'];
    }
}