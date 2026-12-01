<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * atannex/terminal: who opened which session, its state, and the audit
 * trail. No terminal input or output is kept here.
 */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('terminal.sessions.connection');
    }

    public function up(): void
    {
        Schema::create(config('terminal.sessions.table', 'terminal_sessions'), function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('user_type')->nullable();
            $table->string('user_id', 191)->nullable();
            $table->string('owner', 191)->index();
            $table->string('target', 64);
            $table->string('driver', 32);
            $table->string('status', 16)->index();
            $table->unsignedInteger('process_id')->nullable();
            $table->integer('exit_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->timestamps();

            $table->index(['user_type', 'user_id']);
        });

        Schema::create(config('terminal.audit.table', 'terminal_audit_logs'), function (Blueprint $table) {
            $table->id();
            $table->string('terminal_session_id', 64)->nullable()->index();
            $table->string('user_type')->nullable();
            $table->string('user_id', 191)->nullable();
            $table->string('event', 64)->index();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['user_type', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('terminal.audit.table', 'terminal_audit_logs'));
        Schema::dropIfExists(config('terminal.sessions.table', 'terminal_sessions'));
    }
};
