<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventBooking extends Model
{
    protected $guarded = [];
    protected $casts = ['items' => 'array'];

    public function event()
    {
        return $this->belongsTo(Event::class);
    }
}
