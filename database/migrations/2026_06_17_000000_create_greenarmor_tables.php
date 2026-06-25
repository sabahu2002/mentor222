<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('email', 190)->unique();
            $table->string('password_hash')->default('');
            $table->string('name', 190)->default('');
            $table->enum('role', ['user', 'mentor', 'admin'])->default('user');
            $table->string('country', 100)->default('');
            $table->string('cybersecurity_track', 190)->default('');
            $table->text('learning_goal')->nullable();
            $table->text('linkedin_url')->nullable();
            $table->string('paypal_email', 190)->default('');
            $table->string('google_id', 191)->nullable()->unique();
            $table->enum('status', ['pending', 'active', 'suspended'])->default('pending');
            $table->dateTime('email_verified_at')->nullable();
            $table->enum('mentor_approval_status', ['not_applicable', 'pending_review', 'approved', 'rejected'])->default('not_applicable');
            $table->timestamps();
        });

        Schema::create('mentors', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('name_ar', 190)->default('');
            $table->string('name_en', 190)->default('');
            $table->string('specialty', 190)->default('');
            $table->enum('level', ['beginner', 'intermediate', 'advanced', 'all'])->default('all');
            $table->integer('experience_years')->default(0);
            $table->text('certifications')->nullable();
            $table->longText('bio_ar')->nullable();
            $table->text('languages')->nullable();
            $table->decimal('hourly_rate', 10, 2)->default(0);
            $table->decimal('rating', 3, 2)->default(5);
            $table->integer('review_count')->default(0);
            $table->longText('availability')->nullable();
            $table->longText('company_history')->nullable();
            $table->string('response_time_ar', 190)->default('');
            $table->text('image')->nullable();
            $table->longText('session_pricing')->nullable();
            $table->string('status', 30)->default('active')->index();
            $table->decimal('commission_percent', 5, 2)->default(70);
            $table->string('paypal_email', 190)->default('');
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->index();
            $table->string('mentor_id', 36)->index();
            $table->string('session_date', 30)->nullable();
            $table->string('session_time', 50)->default('');
            $table->string('timezone', 100)->default('Asia/Jerusalem');
            $table->text('notes')->nullable();
            $table->string('session_type_id', 100)->default('mentor-60');
            $table->string('session_title', 190)->default('');
            $table->integer('duration_minutes')->default(60);
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('currency', 10)->default('USD');
            $table->string('payment_status', 60)->default('pending_payment')->index();
            $table->string('status', 60)->default('pending_payment')->index();
            $table->string('meeting_platform', 100)->default('Zoom');
            $table->text('meeting_link')->nullable();
            $table->decimal('mentor_commission_percent', 5, 2)->default(0);
            $table->decimal('mentor_earning_amount', 10, 2)->default(0);
            $table->decimal('platform_fee_amount', 10, 2)->default(0);
            $table->string('payout_status', 60)->default('unpaid')->index();
            $table->dateTime('payout_paid_at')->nullable();
            $table->text('payout_note')->nullable();
            $table->timestamps();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('session_id', 36)->index();
            $table->string('user_id', 36)->index();
            $table->string('provider', 50)->default('paypal');
            $table->string('provider_order_id', 190)->nullable()->index();
            $table->string('provider_capture_id', 190)->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->string('currency', 10)->default('USD');
            $table->string('coupon_code', 100)->nullable();
            $table->string('status', 60)->default('created')->index();
            $table->longText('raw_response')->nullable();
            $table->timestamps();
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('code', 100)->unique();
            $table->enum('discount_type', ['percentage', 'fixed'])->default('percentage');
            $table->decimal('discount_value', 10, 2)->default(0);
            $table->integer('max_uses')->nullable();
            $table->integer('used_count')->default(0);
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('mentor_id', 36)->nullable()->index();
            $table->string('session_type_id', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('coupon_id', 36)->index();
            $table->string('session_id', 36)->index();
            $table->string('user_id', 36)->index();
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->index();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->string('ip_address', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('email_verification_tokens', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->index();
            $table->string('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->string('ip_address', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('mentor_payouts', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('mentor_id', 36)->index();
            $table->longText('session_ids')->nullable();
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('currency', 10)->default('USD');
            $table->string('method', 60)->default('manual');
            $table->text('note')->nullable();
            $table->string('paid_by', 36)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mentor_applications', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->index();
            $table->string('name', 190)->default('');
            $table->string('email', 190)->default('');
            $table->text('linkedin_url')->nullable();
            $table->string('specialty', 190)->default('');
            $table->string('cybersecurity_track', 190)->default('');
            $table->integer('experience_years')->default(0);
            $table->text('certifications')->nullable();
            $table->longText('bio')->nullable();
            $table->text('languages')->nullable();
            $table->decimal('proposed_hourly_rate', 10, 2)->default(0);
            $table->string('paypal_email', 190)->default('');
            $table->enum('status', ['pending_review', 'approved', 'rejected'])->default('pending_review')->index();
            $table->text('admin_note')->nullable();
            $table->string('reviewed_by', 36)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mentor_availability', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('mentor_id', 36)->index();
            $table->unsignedTinyInteger('day_of_week');
            $table->time('start_time');
            $table->time('end_time');
            $table->string('timezone', 100)->default('Asia/Jerusalem');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['mentor_id', 'day_of_week', 'start_time']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->nullable()->index();
            $table->string('actor_role', 60)->nullable();
            $table->string('action', 120)->index();
            $table->string('entity_type', 120)->nullable();
            $table->string('entity_id', 120)->nullable();
            $table->string('ip_address', 100)->nullable();
            $table->longText('details')->nullable();
            $table->timestamps();
        });

        Schema::create('security_events', function (Blueprint $table) {
            $table->string('id', 36)->primary();
            $table->string('user_id', 36)->nullable()->index();
            $table->string('event_type', 100)->index();
            $table->string('ip_address', 100)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->longText('details')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'security_events', 'activity_logs', 'mentor_availability', 'mentor_applications', 'mentor_payouts',
            'email_verification_tokens', 'password_reset_tokens', 'coupon_redemptions', 'coupons', 'payments',
            'sessions', 'mentors', 'users'
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
