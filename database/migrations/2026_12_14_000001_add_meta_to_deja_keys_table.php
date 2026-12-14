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
     * Add the metadata of stored results: body encoding, cookies and session flash data.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->longText('meta')->nullable()->after('body');
        });
    }

    /**
     * Remove the metadata column.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('meta');
        });
    }

    /**
     * Return the configured table name.
     *
     * @return string The table name.
     */
    private function table(): string
    {
        $table = Config::get('deja.table');

        return is_string($table) ? $table : 'deja_keys';
    }
};
