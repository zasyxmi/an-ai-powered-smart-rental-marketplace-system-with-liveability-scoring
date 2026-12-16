<?php

namespace App\Services;

use App\Models\AdminActionAudit;
use App\Models\PaymentReminderDelivery;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\TenancyTermination;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class AdminRecentActivityService
{
    private const LIMIT = 8;

    public function __construct(private AdminFinancialOverviewService $finance, private RentalBillSummaryService $money) {}

    /**
     * @param  array<string, Builder>|null  $scopes
     * @return Collection<int, array{id: string, category: string, label: string, reference: string, at: CarbonInterface, icon: string}>
     */
    public function latest(CarbonImmutable $now, ?array $scopes = null): Collection
    {
        $sources = [
            ['registration', User::whereIn('role', User::MARKETPLACE_ROLES), 'created_at', 'New marketplace user registered', 'users', ['role']],
            ['property', Property::query(), 'created_at', 'New property created', 'home', []],
            ['submission', RentalApplication::query(), 'submitted_at', 'Rental application submitted', 'document', []],
            ['approval', RentalApplication::where('status', 'approved'), 'reviewed_at', 'Rental application approved', 'document', []],
            ['rejection', RentalApplication::where('status', 'rejected'), 'reviewed_at', 'Rental application rejected', 'document', []],
            ['agreement', Rental::query(), 'agreement_created_at', 'Tenancy agreement prepared', 'document', []],
            ['acceptance', Rental::query(), 'customer_accepted_at', 'Tenancy agreement accepted', 'document', []],
            ['activation', Rental::query(), 'activated_at', 'Tenancy activated', 'key', []],
            ['payment', $scopes === null ? $this->finance->verifiedPayments()->where('paid_at', '<=', $now->timezone(config('app.timezone'))) : null, 'verified_at', 'Rental payment verified', 'dashboard', ['amount_minor']],
            ['in_app', PaymentReminderDelivery::where('channel', 'in_app')->where('status', 'in_app_committed'), 'accepted_at', 'In-app payment reminder created', 'document', []],
            ['gmail', PaymentReminderDelivery::where('channel', 'gmail')->where('status', 'gmail_accepted'), 'accepted_at', 'Payment reminder email accepted by Gmail', 'document', []],
        ];
        if ($scopes === null && Schema::hasTable('tenancy_terminations')) {
            $sources[] = ['termination', TenancyTermination::query(), 'finalized_at', 'Tenancy termination finalized', 'key', []];
        }
        if ($scopes === null && Schema::hasTable('admin_action_audits')) {
            $moderation = AdminActionAudit::query()->where('target_type', 'property')->where('outcome', 'succeeded');
            $sources[] = ['property_hidden', (clone $moderation)->where('action', 'property.listing.hidden'), 'occurred_at', 'Property listing hidden', 'home', ['target_id']];
            $sources[] = ['property_restored', (clone $moderation)->where('action', 'property.listing.restored'), 'occurred_at', 'Property listing restored', 'home', ['target_id']];
        }

        $events = collect();
        foreach ($sources as [$category, $query, $timestamp, $title, $icon, $fields]) {
            if ($scopes !== null) {
                if (! isset($scopes[$category])) {
                    continue;
                }
                $query = clone $scopes[$category];
            }
            $records = $query->whereNotNull($timestamp)->where($timestamp, '<=', $now->timezone(config('app.timezone')))
                ->latest($timestamp)->latest('id')->limit(self::LIMIT)->get(['id', $timestamp, ...$fields]);
            foreach ($records as $record) {
                $events->push([
                    'id' => $category.':'.$record->id,
                    'category' => $category,
                    'sort_id' => (int) $record->id,
                    'label' => $category === 'registration' ? 'New '.$record->role.' registered' : $title,
                    'reference' => match ($category) {
                        'payment' => 'RM '.$this->money->money($record->amount_minor).' · Sandbox demo payment',
                        'property_hidden', 'property_restored' => 'Property #'.$record->target_id,
                        default => 'Record #'.$record->id,
                    },
                    'at' => $record->{$timestamp},
                    'icon' => $icon,
                    'url' => $scopes === null ? match ($category) {
                        'submission', 'approval', 'rejection' => route('admin.applications.show', $record->id),
                        'agreement', 'acceptance', 'activation' => route('admin.tenancies.show', $record->id),
                        'payment' => route('admin.payments.transactions.show', $record->id),
                        'termination' => route('admin.terminations.show', $record->id),
                        default => null,
                    } : null,
                ]);
            }
        }

        return $events->unique('id')->sortBy([['at', 'desc'], ['category', 'asc'], ['sort_id', 'desc']])
            ->take(self::LIMIT)->values()->map(function (array $event): array {
                unset($event['sort_id']);

                return $event;
            });
    }
}
