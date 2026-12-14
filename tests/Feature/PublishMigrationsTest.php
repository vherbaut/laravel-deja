<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Date;

it('publishes the migrations under the current date, in order', function (): void {
    Date::setTestNow('2027-03-01 10:00:00');
    $published = fn (): array => glob(database_path('migrations/*_deja_keys_table.php')) ?: [];
    array_map(unlink(...), $published());

    try {
        $this->artisan('vendor:publish', ['--tag' => 'deja-migrations'])->assertSuccessful();

        expect(array_map(basename(...), $published()))->toBe([
            '2027_03_01_100001_create_deja_keys_table.php',
            '2027_03_01_100002_add_meta_to_deja_keys_table.php',
        ]);
    } finally {
        array_map(unlink(...), $published());
    }
});
