<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Vherbaut\Deja\Contracts\Fingerprinter;
use Vherbaut\Deja\Data\RouteOptions;

/**
 * Fingerprint a request with the bound fingerprinter.
 *
 * @param Request $request The request.
 * @return string The fingerprint.
 */
function fingerprintOf(Request $request): string
{
    return app(Fingerprinter::class)->fingerprint($request, new RouteOptions);
}

/**
 * Build a JSON request.
 *
 * @param string $uri The URI, query included.
 * @param string $body The raw JSON body.
 * @param string $contentType The Content-Type header.
 * @return Request The request.
 */
function jsonRequest(string $uri, string $body, string $contentType = 'application/json'): Request
{
    return Request::create($uri, 'POST', server: ['CONTENT_TYPE' => $contentType], content: $body);
}

it('is a 32 character xxh128 hash', function (): void {
    expect(fingerprintOf(jsonRequest('/orders', '{"a":1}')))->toMatch('/^[0-9a-f]{32}$/');
});

it('ignores key order in JSON objects and in the query string', function (): void {
    expect(fingerprintOf(jsonRequest('/orders?b=2&a=1', '{"a":1,"b":{"d":4,"c":3}}')))
        ->toBe(fingerprintOf(jsonRequest('/orders?a=1&b=2', '{"b":{"c":3,"d":4},"a":1}')));
});

it('keeps the order of JSON lists', function (): void {
    expect(fingerprintOf(jsonRequest('/orders', '{"items":[1,2]}')))
        ->not->toBe(fingerprintOf(jsonRequest('/orders', '{"items":[2,1]}')));
});

it('leaves the key field out of the payload and the query', function (): void {
    expect(fingerprintOf(jsonRequest('/orders?_deja_key=one', '{"a":1,"_deja_key":"one"}')))
        ->toBe(fingerprintOf(jsonRequest('/orders?_deja_key=two', '{"a":1,"_deja_key":"two"}')));
});

it('ignores media type parameters but not the media type', function (): void {
    expect(fingerprintOf(jsonRequest('/orders', '{"a":1}', 'application/json; charset=utf-8')))
        ->toBe(fingerprintOf(jsonRequest('/orders', '{"a":1}')))
        ->and(fingerprintOf(jsonRequest('/orders', '{"a":1}', 'text/plain')))
        ->not->toBe(fingerprintOf(jsonRequest('/orders', '{"a":1}')));
});

it('includes the real path and the host', function (): void {
    $base = fingerprintOf(jsonRequest('http://api.test/orders/1', '{}'));

    expect(fingerprintOf(jsonRequest('http://api.test/orders/2', '{}')))->not->toBe($base)
        ->and(fingerprintOf(jsonRequest('http://other.test/orders/1', '{}')))->not->toBe($base)
        ->and(fingerprintOf(jsonRequest('http://API.test/orders/1', '{}')))->toBe($base);
});

it('hashes the content of uploaded files', function (): void {
    $make = fn (string $content): Request => Request::create(
        '/avatars',
        'POST',
        ['name' => 'me'],
        files: ['avatar' => UploadedFile::fake()->createWithContent('a.png', $content)],
        server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'],
    );

    expect(fingerprintOf($make('one')))->toBe(fingerprintOf($make('one')))
        ->and(fingerprintOf($make('one')))->not->toBe(fingerprintOf($make('two')));
});

it('hashes raw bodies that are neither JSON nor forms', function (): void {
    expect(fingerprintOf(jsonRequest('/xml', '<a>1</a>', 'application/xml')))
        ->not->toBe(fingerprintOf(jsonRequest('/xml', '<a>2</a>', 'application/xml')));
});
