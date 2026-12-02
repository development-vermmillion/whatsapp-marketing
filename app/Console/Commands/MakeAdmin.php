<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeAdmin extends Command
{
    protected $signature = 'wa:make-admin {email} {--name=Admin} {--password=}';

    protected $description = 'Create (or reset) a super admin user';

    public function handle(): int
    {
        $password = $this->option('password') ?: $this->secret('Password (min 8 chars)');
        if (strlen((string) $password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        $user = User::updateOrCreate(
            ['email' => $this->argument('email')],
            ['name' => $this->option('name'), 'password' => $password, 'role' => 'super_admin', 'client_id' => null]
        );

        $this->info("Super admin ready: {$user->email}");

        return self::SUCCESS;
    }
}
