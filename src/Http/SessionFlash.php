<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Psr\Log\LoggerInterface;
use Vherbaut\Deja\Support\JsonValue;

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
     * Tell whether the request flashed validation errors, as a failed form validation does before redirecting back.
     *
     * @param Request $request The request that just ran.
     * @return bool True when a non empty error bag was flashed.
     */
    public function hasValidationErrors(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }

        $session = $request->session();
        $keys = $session->get('_flash.new', []);
        $errors = $session->get('errors');

        return is_array($keys)
            && in_array('errors', $keys, true)
            && $errors instanceof ViewErrorBag
            && $errors->any();
    }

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

            if (JsonValue::isPlain($value)) {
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
}
