<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Vherbaut\Deja\Enums\NotStorableReason;
use Vherbaut\Deja\Events\NotStorable;
use Vherbaut\Deja\Http\Middleware\Idempotent;

beforeEach(function (): void {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    $this->runs = 0;
    Route::post('/reports', function (): JsonResponse {
        $this->runs++;

        return new JsonResponse(['run' => $this->runs, 'rows' => str_repeat('row,', 500)], 201);
    })->middleware(Idempotent::using());
});

/**
 * Read the stored metadata of the only key.
 *
 * @return array<string, mixed> The decoded meta column.
 */
function storedMeta(): array
{
    return json_decode((string) DB::table('deja_keys')->value('meta'), true) ?? [];
}

it('releases a response larger than max_body_bytes', function (): void {
    config()->set('deja.max_body_bytes', 1000);
    Event::fake([NotStorable::class]);

    $this->postJson('/reports', [], ['Idempotency-Key' => 'r1'])->assertCreated();
    $this->postJson('/reports', [], ['Idempotency-Key' => 'r1'])->assertCreated()->assertHeaderMissing('Idempotency-Replayed');

    expect($this->runs)->toBe(2);
    Event::assertDispatched(NotStorable::class, fn (NotStorable $event): bool => $event->reason === NotStorableReason::TooLarge);
});

it('compresses large bodies and replays them byte for byte', function (): void {
    $first = $this->postJson('/reports', [], ['Idempotency-Key' => 'r1']);
    $replay = $this->postJson('/reports', [], ['Idempotency-Key' => 'r1']);

    expect(storedMeta()['encoding'])->toBe('gzip')
        ->and(strlen(base64_decode((string) DB::table('deja_keys')->value('body'))))->toBeLessThan(strlen((string) $first->getContent()))
        ->and($replay->getContent())->toBe($first->getContent())
        ->and($this->runs)->toBe(1);
});

it('stores bodies as they are when compression is disabled', function (): void {
    config()->set('deja.compress_over_bytes');

    $this->postJson('/reports', [], ['Idempotency-Key' => 'r1']);

    expect(storedMeta()['encoding'] ?? null)->toBeNull();
});

it('replays the cookies set on the response when asked', function (): void {
    config()->set('deja.replay_cookies', true);
    Route::post('/theme', fn (): JsonResponse => (new JsonResponse(['ok' => true]))->withCookie(cookie('theme', 'dark')))
        ->middleware(Idempotent::using());

    $this->postJson('/theme', [], ['Idempotency-Key' => 't1']);
    $replay = $this->postJson('/theme', [], ['Idempotency-Key' => 't1']);

    $replay->assertHeader('Idempotency-Replayed', 'true')->assertCookie('theme', 'dark', encrypted: false);
});

it('flashes the session data of the first request again on replay', function (): void {
    Route::middleware('web')->post('/profile', function (): RedirectResponse {
        $this->runs++;
        session()->flash('status', 'Profile saved');

        return redirect('/profile');
    })->middleware(Idempotent::using());

    $this->post('/profile', ['_deja_key' => 'p1'])->assertRedirect('/profile');
    $this->post('/profile', ['_deja_key' => 'p1'])->assertRedirect('/profile')->assertHeader('Idempotency-Replayed', 'true');

    expect($this->runs)->toBe(1);
    $this->assertSame('Profile saved', session('status'));
});

it('does not flash again when replay_flash is off', function (): void {
    config()->set('deja.replay_flash', false);
    Route::middleware('web')->post('/profile', function (): RedirectResponse {
        session()->flash('status', 'Profile saved');

        return redirect('/profile');
    })->middleware(Idempotent::using());

    $this->post('/profile', ['_deja_key' => 'p1']);
    $this->post('/profile', ['_deja_key' => 'p1'])->assertHeader('Idempotency-Replayed', 'true');

    expect(session('status'))->toBeNull();
});

it('skips flash values that would not survive JSON and warns about them', function (): void {
    Log::spy();
    Route::middleware('web')->post('/profile', function (): RedirectResponse {
        session()->flash('status', 'Profile saved');
        session()->flash('model', new ArrayObject(['a' => 1]));

        return redirect('/profile');
    })->middleware(Idempotent::using());

    $this->post('/profile', ['_deja_key' => 'p1']);

    expect(storedMeta()['flash'])->toBe(['status' => 'Profile saved']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'flash') && $context['keys'] === ['model'])->once();
});
