<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CleanupDummyData extends Command
{
    protected $signature = 'smart-rental:cleanup-dummy-data {--dry-run : Read-only preview (always enabled)}';

    protected $description = 'Preview explicitly marked development data and dependencies; never deletes records or files';

    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('Dummy data inspection is restricted to local development.');

            return self::FAILURE;
        }
        try {
            $report = $this->preview();
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->warn('PREVIEW ONLY. No execution mode exists. Back up the database and review blocked dependencies before approving a separate exact-ID cleanup implementation.');

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Preview incomplete. No data changed. Check schema availability; no deletion plan is approved.');

            return self::FAILURE;
        }
    }

    /** @return array<string, mixed> */
    public function preview(): array
    {
        $protected = ['users', 'tenant_profiles', 'landlord_profiles', 'otp_verifications', 'password_reset_tokens', 'sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'job_batches', 'migrations'];
        $tables = array_column(Schema::getTables(), 'name');
        $foreignKeys = [];
        foreach ($tables as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $foreignKeys[] = ['child' => $table, 'columns' => $key['columns'], 'parent' => $key['foreign_table'], 'parent_columns' => $key['foreign_columns'], 'on_delete' => $key['on_delete']];
            }
        }
        $dummy = [];
        foreach (DB::table('properties')->select(['id', 'description'])->orderBy('id')->lazyById(100) as $property) {
            if (preg_match('/\A\[DEV [A-Z0-9_-]+\] Furnished rental room with shared kitchen, Wi-Fi and laundry access\. All listing details, coordinates, nearby facilities and liveability scores are illustrative mock development data, not verified through Google Maps\.\z/', $property->description ?? '')) {
                $dummy[] = $property->id;
            }
        }
        $scope = ['properties' => $dummy];
        do {
            $changed = false;
            foreach ($foreignKeys as $key) {
                if (in_array($key['child'], $protected, true) || empty($scope[$key['parent']]) || count($key['columns']) !== 1 || $key['parent_columns'] !== ['id'] || ! Schema::hasColumn($key['child'], 'id')) {
                    continue;
                }
                $ids = DB::table($key['child'])->whereIn($key['columns'][0], $scope[$key['parent']])->limit(10001)->pluck('id')->all();
                $merged = array_values(array_unique(array_merge($scope[$key['child']] ?? [], $ids)));
                if (count($merged) > 10000) {
                    throw new \RuntimeException('Preview limit exceeded.');
                }
                if ($merged !== ($scope[$key['child']] ?? [])) {
                    $scope[$key['child']] = $merged;
                    $changed = true;
                }
            }
        } while ($changed);
        $confirmed = ['properties' => $dummy];
        $review = [];
        foreach ($scope as $table => $ids) {
            if ($table === 'properties' || $ids === []) {
                continue;
            }
            $query = DB::table($table)->whereIn('id', $ids);
            $marked = match ($table) {
                'nearby_facilities' => (clone $query)->where('source', 'development_mock')->pluck('id')->all(),
                'liveability_scores' => (clone $query)->where('calculation_version', 'development-mock-v1')->where('calculation_details->mock', true)->pluck('id')->all(),
                'property_images' => Schema::hasColumn($table, 'caption') ? (clone $query)->where('caption', 'like', 'Development placeholder:%')->pluck('id')->all() : [],
                'property_views' => (clone $query)->where('user_agent', 'SmartRental Development Fixture')->pluck('id')->all(),
                'rental_applications' => Schema::hasColumn($table, 'preference_match_details') ? (clone $query)->where('message', 'like', '[DEV %')->whereRaw("CASE WHEN JSON_VALID(preference_match_details) THEN JSON_EXTRACT(preference_match_details, '$.mock') ELSE 0 END = 1")->pluck('id')->all() : [],
                'rentals' => Schema::hasColumn($table, 'notes') ? (clone $query)->where('notes', 'like', 'Development fixture:%')->pluck('id')->all() : [],
                'payments' => (clone $query)->where('gateway', 'development_mock')->where('gateway_response->mock', true)->where('payment_reference', 'like', 'DEV-%')->whereNull('verified_provider_payment_id')->pluck('id')->all(),
                default => [],
            };
            $confirmed[$table] = $marked;
            $review[$table] = array_values(array_diff($ids, $marked));
        }
        $review['properties'] = DB::table('properties')->whereNotIn('id', $dummy)->pluck('id')->all();
        $notificationIds = [];
        if (in_array('notifications', $tables, true)) {
            $query = DB::table('notifications')->where(function ($q) use ($scope): void {
                foreach (['property_id' => 'properties', 'application_id' => 'rental_applications', 'rental_application_id' => 'rental_applications', 'rental_id' => 'rentals', 'bill_id' => 'rental_payment_schedules', 'payment_id' => 'payments', 'chat_thread_id' => 'chat_threads', 'chat_message_id' => 'chat_messages'] as $field => $table) {
                    $q->orWhereIn('data->'.$field, $scope[$table] ?? []);
                }
            });
            $notificationIds = $query->pluck('id')->all();
            $review['notifications'] = $notificationIds;
        }
        $files = [];
        if (! empty($scope['property_images'])) {
            foreach (DB::table('property_images')->whereIn('id', $scope['property_images'])->select(['id', 'property_id', 'image_path'])->get() as $image) {
                if (preg_match('~\Aproperties/'.$image->property_id.'/[a-zA-Z0-9]{40}\.(jpg|jpeg|png|webp)\z~D', $image->image_path)) {
                    $shared = DB::table('property_images')->where('image_path', $image->image_path)->whereNotIn('property_id', $dummy)->exists();
                    $files[] = ['image_id' => $image->id, 'path' => $image->image_path, 'disk' => 'public', 'shared_with_retained_property' => $shared, 'delete' => false];
                }
            }
        }
        $order = [];
        $remaining = array_keys(array_filter($scope));
        while ($remaining !== []) {
            $leaves = array_values(array_filter($remaining, fn ($parent) => ! collect($foreignKeys)->contains(fn ($key) => $key['parent'] === $parent && in_array($key['child'], $remaining, true))));
            if ($leaves === []) {
                break;
            }
            $order = array_merge($order, $leaves);
            $remaining = array_values(array_diff($remaining, $leaves));
        }

        return ['mode' => 'read_only_preview', 'tables_inspected' => $tables, 'confirmed_marked_ids' => $confirmed,
            'confirmed_counts' => array_map('count', $confirmed), 'manual_review_preserve_ids' => array_filter($review),
            'protected_counts' => collect($protected)->filter(fn ($table) => in_array($table, $tables, true))->mapWithKeys(fn ($table) => [$table => DB::table($table)->count()])->all(),
            'foreign_keys' => $foreignKeys, 'conditional_child_to_parent_order' => array_merge(['notifications (only after exclusive ownership review)'], $order),
            'cycle_tables_preserve' => $remaining, 'files_preview_only' => $files,
            'protected_financial_ids' => collect(['payment_transactions', 'provider_payments'])->filter(fn ($table) => in_array($table, $tables, true))->mapWithKeys(fn ($table) => [$table => DB::table($table)->pluck('id')->all()])->all(),
            'blockers' => ['No records are approved for deletion by this preview.', 'Every unmarked dependent requires review; verified, unresolved and unknown financial records must be retained.',
                'All payment_transactions and provider_payments are protected regardless of sandbox mode.', 'User accounts, profiles, preferences, authentication data, sessions, caches and queued jobs are protected.',
                'Sessions and caches were not decoded. Property-scoped AI context must be reviewed without clearing unrelated user state.', 'File deletion requires separate approval after database cleanup.'],
            'financial_review_ids' => array_intersect_key($review, array_flip(['payment_transactions', 'provider_payments', 'payments', 'rental_payment_schedules', 'payment_reminder_deliveries']))];
    }
}
