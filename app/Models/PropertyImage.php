<?php

namespace App\Models;

use Database\Factories\PropertyImageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

#[Fillable(['image_path', 'caption', 'is_cover', 'sort_order'])]
class PropertyImage extends Model
{
    /** @use HasFactory<PropertyImageFactory> */
    use HasFactory;

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }

    protected function casts(): array
    {
        return [
            'property_id' => 'integer',
            'is_cover' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function hasManagedPath(): bool
    {
        return preg_match('~\Aproperties/'.$this->property_id.'/[a-zA-Z0-9]{40}\.(jpg|jpeg|png|webp)\z~D', $this->image_path) === 1;
    }

    public function displayUrl(): string
    {
        if ($this->hasManagedPath()) {
            return Storage::disk('public')->url($this->image_path);
        }
        if (in_array($this->image_path, ['images/development/room.svg', 'images/development/living.svg', 'images/development/exterior.svg'], true)) {
            return asset($this->image_path);
        }

        return asset('images/development/room.svg');
    }
}
