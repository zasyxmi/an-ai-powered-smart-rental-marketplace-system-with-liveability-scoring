<?php

namespace Database\Seeders;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

abstract class DevelopmentSeeder extends Seeder
{
    /** Development-only credentials. Every seed entry point refuses production. */
    public const PASSWORD = 'SmartRentalDev!2026';

    public const WEIGHTS = ['transport' => 30, 'hospital' => 20, 'education' => 20, 'shopping' => 15, 'safety' => 15];

    public const COUNTS = [
        'users' => 12, 'tenant_profiles' => 8, 'landlord_profiles' => 3,
        'otp_verifications' => 11, 'properties' => 10, 'property_rules' => 10,
        'property_images' => 30, 'liveability_scores' => 10, 'nearby_facilities' => 50,
        'property_views' => 20, 'rental_applications' => 12, 'rentals' => 5,
        'payments' => 6, 'chat_threads' => 5, 'chat_messages' => 15,
        'notifications' => 33, 'listing_reports' => 4,
    ];

    final public function run(): void
    {
        $this->assertSafeTarget();
        Model::withoutEvents(fn () => DB::transaction(fn () => $this->seed()));
    }

    abstract protected function seed(): void;

    private function assertSafeTarget(): void
    {
        $connection = DB::connection();
        if (app()->environment('testing') && $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:') {
            return;
        }
        if (! app()->environment('local') || $connection->getDriverName() !== 'mysql'
            || $connection->getDatabaseName() !== 'smart_rental'
            || ! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost'], true)
            || $connection->getConfig('prefix') !== ''
            || $connection->selectOne('SELECT DATABASE() AS name')->name !== 'smart_rental') {
            throw new RuntimeException('Development seeders only allow local MySQL smart_rental or an isolated testing SQLite :memory: database. Production is always refused.');
        }
    }

    /**
     * Only trusted, fixed development attributes enter this helper.
     *
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $attributes
     */
    protected function saveFixture(string $modelClass, array $key, array $attributes): Model
    {
        $model = $modelClass::query()->where($key)->first() ?? new $modelClass;
        $model->forceFill([...$key, ...$attributes])->save();

        return $model;
    }

    protected function user(string $email): User
    {
        return User::where('email', $email)->sole();
    }

    protected function property(string $code): Property
    {
        $listing = self::listings()[$code];

        return Property::where('title', $listing['title'])
            ->whereHas('landlordProfile.user', fn ($query) => $query->where('email', 'landlord'.$listing['landlord'].'@smart-rental.test'))->sole();
    }

    protected function application(string $code): RentalApplication
    {
        return RentalApplication::where('message', self::applicationMessage($code))->sole();
    }

    public static function applicationMessage(string $code): string
    {
        return '[DEV '.$code.'] I would like to rent this room for my studies or work. This is a development application.';
    }

    /** @return array<string, array{name: string, role: string, phone: string}> */
    public static function accounts(): array
    {
        return [
            'admin@smart-rental.test' => ['name' => 'Nurul Huda Ismail', 'role' => 'admin', 'phone' => '0100000001'],
            'landlord1@smart-rental.test' => ['name' => 'Ahmad Faizal Hassan', 'role' => 'landlord', 'phone' => '0100000002'],
            'landlord2@smart-rental.test' => ['name' => 'Lim Mei Ling', 'role' => 'landlord', 'phone' => '0100000003'],
            'landlord3@smart-rental.test' => ['name' => 'Rajesh Kumar Nair', 'role' => 'landlord', 'phone' => '0100000004'],
            'tenant1@smart-rental.test' => ['name' => 'Muhammad Amir Hakim', 'role' => 'tenant', 'phone' => '0100000011'],
            'tenant2@smart-rental.test' => ['name' => 'Nur Aisyah Rahman', 'role' => 'tenant', 'phone' => '0100000012'],
            'tenant3@smart-rental.test' => ['name' => 'Tan Wei Jian', 'role' => 'tenant', 'phone' => '0100000013'],
            'tenant4@smart-rental.test' => ['name' => 'Priya Devi Selvam', 'role' => 'tenant', 'phone' => '0100000014'],
            'tenant5@smart-rental.test' => ['name' => 'Siti Farhana Zainal', 'role' => 'tenant', 'phone' => '0100000015'],
            'tenant6@smart-rental.test' => ['name' => 'Mohamad Danish Azmi', 'role' => 'tenant', 'phone' => '0100000016'],
            'tenant7@smart-rental.test' => ['name' => 'Lee Xin Yi', 'role' => 'tenant', 'phone' => '0100000017'],
            'tenant8@smart-rental.test' => ['name' => 'Arvind Kumar Ravi', 'role' => 'tenant', 'phone' => '0100000018'],
        ];
    }

    /** All addresses, coordinates, facilities and scores are illustrative development fixtures. @return array<string, array<string, mixed>> */
    public static function listings(): array
    {
        return [
            'SA-01' => ['title' => 'Furnished student room in Seksyen 7', 'landlord' => 1, 'address' => 'Unit B-12, Jalan Kristal 7/70, Seksyen 7', 'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40000', 'latitude' => 3.0724, 'longitude' => 101.4884, 'monthly_rent' => 550, 'total_slots' => 2, 'scores' => [78, 72, 92, 80, 76]],
            'SA-02' => ['title' => 'Quiet single room in Seksyen 13', 'landlord' => 1, 'address' => 'Unit A-08, Jalan Akuatik 13/43, Seksyen 13', 'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40100', 'latitude' => 3.0845, 'longitude' => 101.5483, 'monthly_rent' => 650, 'total_slots' => 1, 'scores' => [72, 86, 75, 82, 84]],
            'SA-03' => ['title' => 'Shared room in Setia Alam', 'landlord' => 1, 'address' => 'Unit C-15, Jalan Setia Prima U13/1, Setia Alam', 'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40170', 'latitude' => 3.1094, 'longitude' => 101.4602, 'monthly_rent' => 500, 'total_slots' => 2, 'scores' => [60, 74, 78, 88, 85]],
            'SJ-01' => ['title' => 'Bright master room in SS15', 'landlord' => 2, 'address' => 'Unit D-06, Jalan SS15/4, SS15', 'city' => 'Subang Jaya', 'state' => 'Selangor', 'postcode' => '47500', 'latitude' => 3.0747, 'longitude' => 101.5871, 'monthly_rent' => 850, 'total_slots' => 2, 'scores' => [92, 88, 94, 90, 78]],
            'SJ-02' => ['title' => 'Ensuite room in USJ 9', 'landlord' => 2, 'address' => 'Unit E-03, Jalan USJ 9/5, USJ 9', 'city' => 'Subang Jaya', 'state' => 'Selangor', 'postcode' => '47620', 'latitude' => 3.0484, 'longitude' => 101.5851, 'monthly_rent' => 750, 'total_slots' => 2, 'scores' => [82, 80, 86, 84, 82]],
            'PJ-01' => ['title' => 'Study-friendly room in SS2', 'landlord' => 2, 'address' => 'Unit F-09, Jalan SS2/24, SS2', 'city' => 'Petaling Jaya', 'state' => 'Selangor', 'postcode' => '47300', 'latitude' => 3.1186, 'longitude' => 101.6211, 'monthly_rent' => 700, 'total_slots' => 1, 'scores' => [76, 86, 80, 92, 80]],
            'PJ-02' => ['title' => 'Modern single room in Kota Damansara', 'landlord' => 3, 'address' => 'Unit G-11, Persiaran Surian, Kota Damansara', 'city' => 'Petaling Jaya', 'state' => 'Selangor', 'postcode' => '47810', 'latitude' => 3.1501, 'longitude' => 101.5910, 'monthly_rent' => 780, 'total_slots' => 1, 'scores' => [90, 82, 78, 94, 86]],
            'PJ-03' => ['title' => 'Spacious shared room in Kelana Jaya', 'landlord' => 3, 'address' => 'Unit H-05, Jalan SS7/26, Kelana Jaya', 'city' => 'Petaling Jaya', 'state' => 'Selangor', 'postcode' => '47301', 'latitude' => 3.0983, 'longitude' => 101.6014, 'monthly_rent' => 600, 'total_slots' => 3, 'scores' => [88, 84, 76, 86, 80]],
            'KL-01' => ['title' => 'City room in Wangsa Maju', 'landlord' => 3, 'address' => 'Unit J-07, Jalan Wangsa Delima 1, Wangsa Maju', 'city' => 'Kuala Lumpur', 'state' => 'Wilayah Persekutuan Kuala Lumpur', 'postcode' => '53300', 'latitude' => 3.2036, 'longitude' => 101.7376, 'monthly_rent' => 720, 'total_slots' => 2, 'scores' => [90, 78, 88, 84, 74]],
            'KL-02' => ['title' => 'Compact furnished room in Cheras', 'landlord' => 1, 'address' => 'Unit K-04, Jalan Cheras, Taman Midah', 'city' => 'Kuala Lumpur', 'state' => 'Wilayah Persekutuan Kuala Lumpur', 'postcode' => '56000', 'latitude' => 3.1024, 'longitude' => 101.7326, 'monthly_rent' => 680, 'total_slots' => 1, 'scores' => [86, 90, 82, 88, 76]],
        ];
    }

    /** @return array<string, array{property: string, tenant: int, status: string, rental: ?string, payment: ?string}> */
    public static function applications(): array
    {
        return [
            'APP-01' => ['property' => 'SA-01', 'tenant' => 1, 'status' => 'approved', 'rental' => 'active', 'payment' => 'paid'],
            'APP-02' => ['property' => 'SJ-01', 'tenant' => 2, 'status' => 'approved', 'rental' => 'active', 'payment' => 'paid'],
            'APP-03' => ['property' => 'PJ-02', 'tenant' => 3, 'status' => 'approved', 'rental' => 'active', 'payment' => 'paid'],
            'APP-04' => ['property' => 'SA-02', 'tenant' => 4, 'status' => 'approved', 'rental' => 'pending_payment', 'payment' => 'failed'],
            'APP-05' => ['property' => 'SJ-02', 'tenant' => 5, 'status' => 'approved', 'rental' => 'pending_payment', 'payment' => 'pending'],
            'APP-06' => ['property' => 'SA-03', 'tenant' => 6, 'status' => 'pending', 'rental' => null, 'payment' => null],
            'APP-07' => ['property' => 'PJ-01', 'tenant' => 7, 'status' => 'pending', 'rental' => null, 'payment' => null],
            'APP-08' => ['property' => 'KL-01', 'tenant' => 8, 'status' => 'pending', 'rental' => null, 'payment' => null],
            'APP-09' => ['property' => 'SA-01', 'tenant' => 6, 'status' => 'rejected', 'rental' => null, 'payment' => null],
            'APP-10' => ['property' => 'PJ-03', 'tenant' => 7, 'status' => 'rejected', 'rental' => null, 'payment' => null],
            'APP-11' => ['property' => 'KL-02', 'tenant' => 8, 'status' => 'cancelled', 'rental' => null, 'payment' => null],
            'APP-12' => ['property' => 'KL-01', 'tenant' => 4, 'status' => 'cancelled', 'rental' => null, 'payment' => null],
        ];
    }
}
