<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EducationPinPurchase extends Model
{
    protected $guarded = [];
    protected $hidden = ['credentials'];
    protected $casts = ['credentials' => 'encrypted:array'];
}
