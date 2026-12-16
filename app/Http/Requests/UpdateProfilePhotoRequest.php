<?php

namespace App\Http\Requests;

class UpdateProfilePhotoRequest extends UpdateProfileRequest
{
    public function rules(): array
    {
        return ['photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp',
            'max:2048', 'dimensions:min_width=32,min_height=32,max_width=4096,max_height=4096']];
    }
}
