<?php

namespace App\Console\Commands;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ProvisionAdmin extends Command
{
    protected $signature = 'admin:provision';

    protected $description = 'Interactively provision a new local administrator without changing existing accounts';

    public function handle(): int
    {
        if (! app()->environment('local') || ! $this->input->isInteractive()) {
            $this->error('Interactive local execution is required.');

            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Full name'));
        $email = strtolower(trim((string) $this->ask('Email address')));
        $password = $this->secret('Password');
        $confirmation = $this->secret('Confirm password');
        $rules = (new RegisterRequest)->rules();
        $validator = Validator::make(['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            ['name' => $rules['name'], 'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')], 'password' => $rules['password']]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        if (! $this->confirm('Create this new administrator account?', false)) {
            return self::SUCCESS;
        }
        $user = new User(['name' => $name, 'email' => $email, 'password' => $password]);
        $user->role = User::ROLE_ADMIN;
        $user->account_status = 'active';
        $user->email_verified_at = null;
        try {
            $user->save();
        } catch (\Throwable) {
            $this->error('Administrator could not be created. Check account uniqueness and database availability.');

            return self::FAILURE;
        }
        $this->info('Administrator created. Email verification status has not been fabricated.');

        return self::SUCCESS;
    }
}
