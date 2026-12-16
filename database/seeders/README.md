# Development marketplace fixtures

Run from the project root with the local MySQL `smart_rental` connection:

```powershell
$env:DB_CONNECTION = 'mysql'
$env:DB_DATABASE = 'smart_rental'
php artisan db:seed --database=mysql
```

Every seeder checks the target before writing. Only the local environment,
MySQL on localhost/127.0.0.1, and database `smart_rental` are accepted.
Tests may use SQLite `:memory:`. Production, staging and other databases are
refused, including when Artisan is invoked with `--force`.

## Development logins

All 12 accounts are active and email-verified. The development-only password is
`SmartRentalDev!2026`. Passwords are hashed through Laravel; these credentials
must never be used for production.

- Admin: `admin@smart-rental.test`
- Landlords: `landlord1@smart-rental.test` through `landlord3@smart-rental.test`
- Tenants: `tenant1@smart-rental.test` through `tenant8@smart-rental.test`

Names are fictional sample identities. Phone numbers and emergency contacts are
dummy values and must not be called.

## Snapshot and conventions

The dataset depicts September/October 2026, with future move-ins in November.
It contains 10 illustrative Klang Valley listings and 12 applications:
5 approved, 3 pending, 2 rejected and 2 cancelled.

There are 5 rentals: 3 active and 2 pending_payment. Payments contain 3 paid,
2 failed and 1 pending attempt. One active rental has a failed attempt before
a successful retry. Approval alone does not imply a successful payment.

The mock service fee is 3% of monthly rent. The initial payment amount is the
first month's rent plus a one-month deposit; total_amount adds the service fee.
All amounts use MYR. This is a development assumption, not a payment-gateway
fee schedule. Paid records include local text receipts labelled as mock receipts.

Active rentals occupy their requested slots only after a full paid initial
payment. Pending-payment rentals have zero occupied_slots and reserve the
application's requested_slots. Pending/rejected/cancelled applications reserve
nothing. Property counters are recomputed from rental records; overbooking
throws an exception and rolls back the seed transaction.
Available slots are calculated as total_slots - occupied_slots - reserved_slots;
there is no new stored available_slots column.

Scores use a 0-100 scale with these proposal weights:
transport 30%, hospital 20%, education 20%, shopping 15%, safety 15%.
Hospital maps to the existing healthcare_score column. Other optional categories
remain null and are excluded from the five-category weighting. Both overall_score
and properties.liveability_score contain the rounded weighted total.

All coordinates, facilities, distances, scores and preference-match scores are
mock examples. Facilities use source=development_mock and names prefixed [MOCK].
No Google Maps, LLM or external payment API is called. Listing images reference
local SVG development illustrations under public/images/development. They are
not photographs of the listings.

Rerunning upserts the same fixture keys and preserves record IDs and unrelated
records. It restores the fixture users, profiles, workflow and moderation states
to this snapshot. Each individual seeder is also guarded and transactional;
run DatabaseSeeder for the complete dependency order.

## Verification

Run isolated write tests after clearing any MySQL variables set earlier:

```powershell
$env:DB_CONNECTION = 'sqlite'
$env:DB_DATABASE = ':memory:'
php artisan test --compact tests/Feature/DevelopmentSeederTest.php tests/Feature/SeededMarketplaceTest.php
```

Read-only verification of seeded MySQL:

```powershell
$env:DB_CONNECTION = 'mysql'
$env:DB_DATABASE = 'smart_rental'
php artisan test --compact tests/Feature/MySqlSchemaTest.php tests/Feature/SeededMarketplaceTest.php
```

The seeded-data test never refreshes or migrates the live database. It requires
the development fixtures to exist. The write test refuses non-memory databases.
