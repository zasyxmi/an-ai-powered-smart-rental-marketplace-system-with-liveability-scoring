<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminUserDetailsService;
use App\Services\ProfilePhotoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserManagementController extends Controller
{
    private const SORTS = [
        'newest' => ['Newest registered', 'created_at', 'desc'],
        'oldest' => ['Oldest registered', 'created_at', 'asc'],
        'name_asc' => ['Name A–Z', 'name', 'asc'],
        'name_desc' => ['Name Z–A', 'name', 'desc'],
    ];

    private const PAGE_SIZES = [10, 25, 50];

    public function __invoke(Request $request, ProfilePhotoService $photos): View
    {
        Gate::authorize('viewAny', User::class);

        $validated = $request->validate($this->listRules());
        $filters = [
            'q' => trim($validated['q'] ?? ''),
            'role' => $validated['role'] ?? '',
            'verification' => $validated['verification'] ?? '',
            'status' => $validated['status'] ?? '',
            'sort' => $validated['sort'] ?? 'newest',
            'per_page' => (int) ($validated['per_page'] ?? 10),
        ];
        $marketplace = User::marketplaceAccounts();
        $counts = (clone $marketplace)->toBase()
            ->selectRaw('COUNT(*) AS total, COUNT(email_verified_at) AS verified')
            ->selectRaw('COUNT(CASE WHEN role = ? THEN 1 END) AS tenants, COUNT(CASE WHEN role = ? THEN 1 END) AS landlords', [User::ROLE_TENANT, User::ROLE_LANDLORD])
            ->first();

        $users = clone $marketplace;
        if ($filters['q'] !== '') {
            $users->matchingAccountSearch($filters['q']);
        }
        if ($filters['role'] !== '') {
            $users->where('role', $filters['role']);
        }
        match ($filters['verification']) {
            'verified' => $users->whereNotNull('email_verified_at'),
            'unverified' => $users->whereNull('email_verified_at'),
            default => null,
        };
        if ($filters['status'] !== '') {
            $users->where('account_status', $filters['status']);
        }

        [, $column, $direction] = self::SORTS[$filters['sort']];
        $perPage = $filters['per_page'];
        $hasFilters = $filters['q'] !== '' || $filters['role'] !== '' || $filters['verification'] !== '' || $filters['status'] !== '';
        $total = $hasFilters ? $users->count() : (int) $counts->total;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);
        $back = array_filter($filters, fn (mixed $value): bool => $value !== '') + ['page' => $page];
        $results = $users->orderBy($column, $direction)->orderBy('id', $direction)
            ->paginate($perPage, ['id', 'name', 'email', 'phone', 'role', 'account_status', 'email_verified_at', 'created_at', 'profile_photo_path'], 'page', $page, $total)
            ->appends(array_filter($filters, fn (mixed $value): bool => $value !== ''))
            ->through(fn (User $user): array => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'role' => $user->role,
                'status' => $user->account_status,
                'verified' => $user->hasVerifiedEmail(),
                'registered_at' => $user->created_at?->timezone('Asia/Kuala_Lumpur'),
                'details_url' => route('admin.users.show', ['user' => $user->id, 'back' => $back]),
                'photo_url' => $photos->ownedPath($user->id, $user->profile_photo_path)
                    ? route('admin.users.avatar', ['user' => $user->id]) : null,
            ]);

        return view('admin.users.index', [
            'counts' => $counts,
            'results' => $results,
            'filters' => $filters,
            'roles' => User::MARKETPLACE_ROLES,
            'sorts' => array_map(fn (array $sort): string => $sort[0], self::SORTS),
            'pageSizes' => self::PAGE_SIZES,
        ]);
    }

    public function show(Request $request, string $user, ProfilePhotoService $photos, AdminUserDetailsService $details): View
    {
        Gate::authorize('viewAny', User::class);
        $id = filter_var($user, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $target = User::marketplaceAccounts()->select([
            'id', 'name', 'email', 'phone', 'role', 'account_status', 'email_verified_at', 'created_at', 'profile_photo_path',
        ])->findOrFail($id);
        Gate::authorize('view', $target);

        $sections = $details->sections($target);
        $rules = [
            'section' => ['nullable', 'string', Rule::in(array_keys($sections))],
            'record_page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
            'back' => ['nullable', 'array:'.implode(',', array_keys($this->listRules()))],
        ];
        foreach ($this->listRules() as $key => $rule) {
            $rules['back.'.$key] = $rule;
        }
        $validated = $request->validate($rules);
        $section = $validated['section'] ?? 'overview';
        $back = $validated['back'] ?? [];
        $data = $details->section($target, $section, (int) ($validated['record_page'] ?? 1));
        if (isset($data['records'])) {
            $data['records']->appends(['section' => $section, 'back' => $back]);
        }

        return view('admin.users.show', $data + [
            'profile' => [
                'name' => $target->name,
                'email' => $target->email,
                'phone' => $target->phone,
                'role' => $target->role,
                'status' => in_array($target->account_status, ['active', 'suspended'], true) ? ucfirst($target->account_status) : 'Unavailable',
                'verified' => $target->hasVerifiedEmail(),
                'registered' => $target->created_at?->timezone('Asia/Kuala_Lumpur')->format('d M Y, H:i'),
                'photo_url' => $photos->ownedPath($target->id, $target->profile_photo_path) ? route('admin.users.avatar', $target->id) : null,
            ],
            'sections' => $sections,
            'section' => $section,
            'targetId' => $target->id,
            'canEditProfile' => Gate::allows('update', $target),
            'canRecoverPassword' => Gate::allows('requestPasswordRecovery', $target),
            'statusAction' => Gate::allows('manageAccountStatus', $target) ? ($target->account_status === 'active' ? 'suspend' : 'reactivate') : null,
            'back' => $back,
        ]);
    }

    private function listRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', Rule::in(User::MARKETPLACE_ROLES)],
            'verification' => ['nullable', 'string', Rule::in(['verified', 'unverified'])],
            'status' => ['nullable', 'string', Rule::in(['active', 'suspended'])],
            'sort' => ['nullable', 'string', Rule::in(array_keys(self::SORTS))],
            'per_page' => ['nullable', 'integer', Rule::in(self::PAGE_SIZES)],
            'page' => ['nullable', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    public function avatar(string $user, ProfilePhotoService $photos): StreamedResponse
    {
        Gate::authorize('viewAny', User::class);
        $id = filter_var($user, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);
        $target = User::marketplaceAccounts()->select(['id', 'role', 'profile_photo_path'])->findOrFail($id);
        Gate::authorize('view', $target);

        $path = $target->profile_photo_path;
        $disk = Storage::disk('local');
        abort_unless($photos->ownedPath($target->id, $path) && $disk->exists($path), 404);

        return $disk->response($path, null, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
