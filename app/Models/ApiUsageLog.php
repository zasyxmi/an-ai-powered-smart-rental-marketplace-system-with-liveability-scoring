<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['requested_at' => 'immutable_datetime'];
    }
}
