<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/** Captures the session data flashed while a request ran, and flashes it again when the response is replayed. */
final readonly class SessionFlash
{
    /**
     * Create the helper.
     *
     * @param LoggerInterface $logger The logger used to report skipped values.
     */
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * Read the data flashed during the request, keeping JSON values only.
     *
     * @param Request $request The request that just ran.
     * @return array<string, mixed> The flash data, by key.
     */
    public function capture(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $session = $request->session();
        $keys = $session->get('_flash.new', []);
        $flash = [];
        $skipped = [];

        foreach (is_array($keys) ? $keys : [] as $key) {
            if (! is_string($key)) {
                continue;
            }

            $value = $session->get($key);

            if (self::isJson($value)) {
                $flash[$key] = $value;
            } else {
                $skipped[] = $key;
            }
        }

        if ($skipped !== []) {
            $this->logger->warning('laravel-deja will not flash these session values again on replay: only JSON values can be stored.', [
                'keys' => $skipped,
            ]);
        }

        return $flash;
    }

    /**
     * Flash stored data again for the replayed response.
     *
     * @param Request $request The replayed request.
     * @param array<string, mixed> $flash The stored flash data.
     *
     * @return void
     */
    public function restore(Request $request, array $flash): void
    {
        if ($flash === [] || ! $request->hasSession()) {
            return;
        }

        foreach ($flash as $key => $value) {
            $request->session()->flash($key, $value);
        }
    }

    /**
     * Tell whether a value survives a JSON round trip unchanged.
     *
     * @param mixed $value The value.
     * @return bool True for null, finite scalars and arrays of them.
     */
    private static function isJson(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isJson($item)) {
                    return false;
                }
            }

            return true;
        }

        if (is_float($value)) {
            return is_finite($value);
        }

        return $value === null || is_scalar($value);
    }
}
