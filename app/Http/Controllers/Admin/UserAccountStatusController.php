<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminAccountStatusService;
use App\Services\AdminAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class UserAccountStatusController extends Controller
{
    public function edit(User $user, string $action, AdminAccountStatusService $statuses, AdminAuditService $audit): View
    {
        Gate::authorize('manageAccountStatus', $user);
        abort_unless($user->account_status === ($action === 'suspend' ? 'active' : 'suspended'), 409);
        abort_unless(Schema::hasColumn('users', 'session_epoch') && $audit->available(), 503);

        return view('admin.users.account-status', [
            'target' => $user, 'action' => $action, 'version' => $statuses->version($user),
        ]);
    }

    public function update(Request $request, User $user, string $action, AdminAccountStatusService $statuses): RedirectResponse
    {
        Gate::authorize('manageAccountStatus', $user);
        $data = Validator::make($request->request->all(), [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'current_password' => ['required', 'string', 'max:72'],
            'version' => ['required', 'string', 'size:64'],
        ])->validate();

        $notified = $statuses->change($request->user(), $user, $action, $data['version'], $data['reason'], $data['current_password']);
        $message = $action === 'suspend' ? 'Account suspended.' : 'Account reactivated.';

        return redirect()->route('admin.users.show', $user)->with('status', $notified ? $message : $message.' The in-app notice could not be saved.');
    }
}
