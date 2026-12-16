<?php

namespace Database\Seeders;

use App\Models\PropertyImage;
use RuntimeException;

class PropertyImageSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        foreach (self::listings() as $code => $listing) {
            $property = $this->property($code);
            foreach (['room', 'living', 'exterior'] as $order => $image) {
                $path = 'images/development/'.$image.'.svg';
                if (! is_file(public_path($path))) {
                    throw new RuntimeException('Missing local development placeholder: '.$path);
                }
                $this->saveFixture(PropertyImage::class, ['property_id' => $property->id, 'image_path' => $path], [
                    'caption' => 'Development placeholder: '.$image.' (not a photograph of this listing)',
                    'is_cover' => $order === 0, 'sort_order' => $order,
                ]);
            }
        }
    }
}
