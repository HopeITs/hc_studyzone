<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\ActivityLog;
use Illuminate\Database\Eloquent\Model;

class CenterRoom extends Model
{
    use ActivityLog;

    protected $fillable = ['name', 'seat_capacity', 'is_rest_area'];

    protected $casts = ['seat_capacity' => 'integer', 'is_rest_area' => 'boolean'];
}
