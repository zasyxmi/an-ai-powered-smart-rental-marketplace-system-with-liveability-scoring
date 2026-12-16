<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LandlordPropertyService
{
    /** @param array<string, mixed> $data */
    public function save(User $actor, array $data, ?Property $existing = null): Property
    {
        $uploadedPaths = [];
        try {
            return DB::transaction(function () use ($actor, $data, $existing, &$uploadedPaths): Property {
                $actor = $this->activeActor($actor);
                if ($existing) {
                    $property = $this->lockedProperty($actor, $existing);
                } else {
                    Gate::forUser($actor)->authorize('create', Property::class);
                    $property = new Property;
                    $property->landlordProfile()->associate($actor->landlordProfile);
                    $property->status = 'active';
                    $property->occupied_slots = 0;
                    $property->reserved_slots = 0;
                }
                if ($property->exists) {
                    app(SlotAvailabilityService::class)->sync($property);
                }
                if ($data['total_slots'] < $property->occupied_slots + $property->reserved_slots) {
                    throw ValidationException::withMessages(['total_slots' => 'Total slots cannot be less than occupied and reserved slots combined.']);
                }
                $property->fill(Arr::only($data, ['title', 'description', 'property_type', 'address', 'city', 'state', 'postcode', 'latitude', 'longitude', 'monthly_rent', 'pricing_type', 'total_slots']));
                $property->platform_fee = $data['platform_fee'];
                $property->save();
                app(SlotAvailabilityService::class)->sync($property);
                $property->rules()->updateOrCreate([], $data['rules']);
                $sortOrder = (int) $property->images()->max('sort_order');
                foreach ($data['images'] ?? [] as $file) {
                    /** @var UploadedFile $file */
                    $directory = 'properties/'.$property->id;
                    $filename = $file->hashName();
                    $path = $directory.'/'.$filename;
                    $uploadedPaths[] = $path;
                    if ($file->storeAs($directory, $filename, 'public') === false) {
                        throw new RuntimeException('Unable to store property image.');
                    }
                    $property->images()->create(['image_path' => $path, 'sort_order' => ++$sortOrder, 'is_cover' => false]);
                }
                $this->normalizeCover($property);

                return $property;
            });
        } catch (Throwable $exception) {
            foreach ($uploadedPaths as $path) {
                if (! Storage::disk('public')->delete($path)) {
                    throw new RuntimeException('Image rollback cleanup failed.', previous: $exception);
                }
            }
            throw $exception;
        }
    }

    public function setStatus(User $actor, Property $property, string $status): void
    {
        DB::transaction(function () use ($actor, $property, $status): void {
            $property = $this->lockedProperty($this->activeActor($actor), $property);
            if (! in_array($status, Property::OWNER_STATUSES, true)) {
                throw ValidationException::withMessages(['status' => 'Choose an allowed listing status.']);
            }
            $property->status = $status;
            $property->save();
            app(SlotAvailabilityService::class)->sync($property);
        });
    }

    public function setCover(User $actor, Property $property, int $imageId): void
    {
        DB::transaction(function () use ($actor, $property, $imageId): void {
            $property = $this->lockedProperty($this->activeActor($actor), $property);
            $image = $property->images()->findOrFail($imageId);
            $property->images()->update(['is_cover' => false]);
            $property->images()->whereKey($image->id)->update(['is_cover' => true]);
        });
    }

    /** @param list<int> $ids */
    public function reorder(User $actor, Property $property, array $ids): void
    {
        DB::transaction(function () use ($actor, $property, $ids): void {
            $property = $this->lockedProperty($this->activeActor($actor), $property);
            $existing = $property->images()->pluck('id')->all();
            if (count($ids) !== count($existing) || array_diff($existing, $ids) || count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['image_ids' => 'Include each image belonging to this property exactly once.']);
            }
            foreach ($ids as $order => $id) {
                $property->images()->whereKey($id)->update(['sort_order' => $order]);
            }
        });
    }

    public function removeImage(User $actor, Property $property, int $imageId): void
    {
        $backup = null;
        $path = null;
        try {
            DB::transaction(function () use ($actor, $property, $imageId, &$backup, &$path): void {
                $property = $this->lockedProperty($this->activeActor($actor), $property);
                $image = $property->images()->findOrFail($imageId);
                if ($image->hasManagedPath()) {
                    $path = $image->image_path;
                    if (Storage::disk('public')->exists($path)) {
                        $backup = Storage::disk('public')->get($path);
                        if ($backup === null || ! Storage::disk('public')->delete($path)) {
                            throw new RuntimeException('Unable to remove image file.');
                        }
                    }
                } elseif (! in_array($image->image_path, ['images/development/room.svg', 'images/development/living.svg', 'images/development/exterior.svg'], true)) {
                    throw ValidationException::withMessages(['images' => 'This image path cannot be safely managed.']);
                }
                $image->delete();
                $this->normalizeCover($property);
            });
        } catch (Throwable $exception) {
            if ($backup !== null && $path !== null && ! Storage::disk('public')->put($path, $backup)) {
                throw new RuntimeException('Unable to restore image after rollback.', previous: $exception);
            }
            throw $exception;
        }
    }

    private function activeActor(User $actor): User
    {
        $fresh = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($fresh)->authorize('create', Property::class);

        return $fresh;
    }

    private function lockedProperty(User $actor, Property $property): Property
    {
        $fresh = Property::whereKey($property->id)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('update', $fresh);

        return $fresh;
    }

    private function normalizeCover(Property $property): void
    {
        $images = $property->images()->orderBy('sort_order')->orderBy('id')->get();
        $cover = $images->firstWhere('is_cover', true) ?? $images->first();
        $property->images()->update(['is_cover' => false]);
        if ($cover) {
            $property->images()->whereKey($cover->id)->update(['is_cover' => true]);
        }
    }
}
