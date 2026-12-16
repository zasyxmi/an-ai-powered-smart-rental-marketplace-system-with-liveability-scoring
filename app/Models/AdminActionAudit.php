<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

class AdminActionAudit extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected $hidden = ['reason', 'before_values', 'after_values'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit records are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit records are append-only.'));
    }

    protected function casts(): array
    {
        return ['reason' => 'encrypted', 'before_values' => 'encrypted:array', 'after_values' => 'encrypted:array',
            'occurred_at' => 'immutable_datetime'];
    }
}
