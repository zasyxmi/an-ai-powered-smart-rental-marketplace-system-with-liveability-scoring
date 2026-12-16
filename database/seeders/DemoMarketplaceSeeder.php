<?php

namespace Database\Seeders;

class DemoMarketplaceSeeder extends DevelopmentSeeder
{
    protected function seed(): void
    {
        $this->call([
            UserSeeder::class, TenantProfileSeeder::class, LandlordProfileSeeder::class,
            OtpVerificationSeeder::class, PropertySeeder::class, PropertyRuleSeeder::class,
            PropertyImageSeeder::class, NearbyFacilitySeeder::class, LiveabilityScoreSeeder::class,
            PropertyViewSeeder::class, RentalApplicationSeeder::class, RentalSeeder::class,
            PaymentSeeder::class, ChatThreadSeeder::class, ChatMessageSeeder::class,
            NotificationSeeder::class, ListingReportSeeder::class,
        ]);
    }
}
