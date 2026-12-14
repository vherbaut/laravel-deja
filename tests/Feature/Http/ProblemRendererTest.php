<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Vherbaut\Deja\Data\Problem;
use Vherbaut\Deja\Enums\ProblemType;
use Vherbaut\Deja\Http\ProblemJsonRenderer;

/**
 * Render the detail of a key in progress problem.
 *
 * @param int $seconds The seconds until the client may retry.
 * @return string The detail.
 */
function inProgressDetail(int $seconds): string
{
    $problem = new Problem(ProblemType::KeyInProgress, replacements: ['seconds' => $seconds]);

    return json_decode((string) app(ProblemJsonRenderer::class)->render($problem, Request::create('/', server: ['HTTP_ACCEPT' => 'application/json']))->getContent(), true)['detail'];
}

it('agrees the number of seconds in English', function (int $seconds, string $expected): void {
    expect(inProgressDetail($seconds))->toEndWith($expected);
})->with([
    'one' => [1, 'Retry in 1 second.'],
    'many' => [30, 'Retry in 30 seconds.'],
]);

it('agrees the number of seconds in French', function (int $seconds, string $expected): void {
    app()->setLocale('fr');

    expect(inProgressDetail($seconds))->toEndWith($expected);
})->with([
    'one' => [1, 'Réessayez dans 1 seconde.'],
    'many' => [30, 'Réessayez dans 30 secondes.'],
]);
