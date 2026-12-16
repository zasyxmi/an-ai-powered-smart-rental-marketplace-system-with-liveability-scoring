<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProfilePhotoService
{
    public function ownedPath(int $id, mixed $path): bool
    {
        return is_string($path) && preg_match('~\Aprofile-photos/'.$id.'/[a-f0-9-]{36}\.(jpg|png|webp)\z~D', $path) === 1;
    }

    public function replace(User $user, ?UploadedFile $photo): void
    {
        if (! Schema::hasColumn('users', 'profile_photo_path')) {
            throw ValidationException::withMessages(['photo' => 'Photo uploads are not available yet. Please try again later.']);
        }
        $disk = Storage::disk('local');
        $path = null;
        if ($photo) {
            $extension = match ($photo->getMimeType()) {
                'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => null
            };
            $bytes = file_get_contents($photo->getRealPath());
            $size = @getimagesizefromstring($bytes);
            $complete = match ($extension) {
                'jpg' => str_ends_with(rtrim($bytes), "\xff\xd9"),
                'png' => str_ends_with($bytes, "\x00\x00\x00\x00IEND\xaeB\x60\x82"),
                'webp' => strlen($bytes) >= 12 && unpack('V', substr($bytes, 4, 4))[1] + 8 === strlen($bytes),
                default => false,
            };
            if (! $size || ! $complete || $size[0] * $size[1] > 16000000) {
                throw ValidationException::withMessages(['photo' => 'Choose a complete JPEG, PNG or WebP image.']);
            }
            if (function_exists('imagecreatefromstring')) {
                $image = @imagecreatefromstring($bytes);
                if (! $image) {
                    throw ValidationException::withMessages(['photo' => 'This image could not be read.']);
                }
                ob_start();
                imagepng($image);
                $bytes = ob_get_clean();
                imagedestroy($image);
                $extension = 'png';
            }
            $path = 'profile-photos/'.$user->id.'/'.Str::uuid().'.'.$extension;
            try {
                $stored = $disk->put($path, $bytes);
            } catch (\Throwable) {
                $stored = false;
            }
            if (! $stored) {
                try {
                    $disk->delete($path);
                } catch (\Throwable) {
                    Log::warning('profile.photo_cleanup_failed');
                }
                throw ValidationException::withMessages(['photo' => 'Unable to save your photo. Please try again.']);
            }
        }
        try {
            DB::transaction(function () use ($user, $path, $disk): void {
                $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $old = $locked->getAttribute('profile_photo_path');
                $locked->forceFill(['profile_photo_path' => $path])->save();
                DB::afterCommit(function () use ($locked, $old, $disk): void {
                    if ($this->ownedPath($locked->id, $old)) {
                        try {
                            $disk->delete($old);
                        } catch (\Throwable) {
                            Log::warning('profile.photo_cleanup_failed');
                        }
                    }
                });
            });
        } catch (\Throwable) {
            if ($path) {
                try {
                    $disk->delete($path);
                } catch (\Throwable) {
                    Log::warning('profile.photo_cleanup_failed');
                }
            }
            throw ValidationException::withMessages(['photo' => 'Unable to update your photo. Please try again.']);
        }
    }
}
