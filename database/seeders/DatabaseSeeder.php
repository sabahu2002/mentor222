<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Seed default mentors so public pages such as /mentors and /mentor/{id} are not empty after a fresh migration.
        if (function_exists('ensure_default_mentors_seeded')) {
            ensure_default_mentors_seeded();
        }

        $email = strtolower((string) env('ADMIN_EMAIL', ''));
        $password = (string) env('ADMIN_PASSWORD', '');

        if ($email === '' || $password === '') {
            return;
        }

        $existing = DB::table('users')->where('email', $email)->first();
        $data = [
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'name' => env('ADMIN_NAME', 'Green Armor Admin'),
            'role' => 'admin',
            'status' => 'active',
            'email_verified_at' => now(),
            'mentor_approval_status' => 'not_applicable',
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('users')->where('email', $email)->update($data);
            return;
        }

        DB::table('users')->insert(array_merge([
            'id' => (string) Str::uuid(),
            'email' => $email,
            'created_at' => now(),
        ], $data));
    }
}
