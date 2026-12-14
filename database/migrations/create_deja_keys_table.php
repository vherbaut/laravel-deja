<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Use the connection configured for laravel-deja, or the default one.
     *
     * @return string|null The connection name, or null for the default connection.
     */
    public function getConnection(): ?string
    {
        $connection = Config::get('deja.connection');

        return is_string($connection) ? $connection : null;
    }

    /**
     * Create the table that holds idempotency keys, their state and their stored results.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->id();
            $table->char('key_hash', 64)->unique();
            $table->string('scope_type', 64);
            $table->string('scope_id')->nullable();
            $table->string('client_key');
            $table->string('method', 16);
            $table->string('host');
            $table->text('path');
            $table->string('fingerprint', 128);
            $table->string('state', 16);
            $table->string('owner', 40)->nullable();
            $table->unsignedSmallInteger('status')->nullable();
            $table->longText('headers')->nullable();
            $table->longText('body')->nullable();
            $table->unsignedBigInteger('locked_until')->nullable();
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('updated_at');

            $table->index(['scope_type', 'scope_id']);
            $table->index('client_key');
        });
    }

    /**
     * Drop the idempotency keys table.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    /**
     * Resolve the configured table name.
     *
     * @return string The table name.
     */
    private function table(): string
    {
        $table = Config::get('deja.table', 'deja_keys');

        return is_string($table) ? $table : 'deja_keys';
    }
};
