<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Contracts\Support\MessageBag as MessageBagContract;
use Illuminate\Http\Request;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Psr\Log\LoggerInterface;
use Vherbaut\Deja\Support\JsonValue;

/** Captures the session data flashed while a request ran, and flashes it again when the response is replayed. */
final readonly class SessionFlash
{
    /** The key marking a stored validation error bag, by bag name, field and messages. */
    private const ERROR_BAGS = '__deja_error_bags';

    /**
     * Create the helper.
     *
     * @param LoggerInterface $logger The logger used to report skipped values.
     */
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    /**
     * Read the data flashed during the request, keeping JSON values and validation error bags only.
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

            if ($value instanceof ViewErrorBag) {
                $flash[$key] = [self::ERROR_BAGS => array_map(fn (MessageBagContract $bag): array => $bag->toArray(), $value->getBags())];
            } elseif (JsonValue::isPlain($value)) {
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
            $request->session()->flash($key, $this->rebuildErrorBags($value));
        }
    }

    /**
     * Rebuild a stored validation error bag, so the replayed form shows its errors again.
     *
     * @param mixed $value The stored flash value.
     * @return mixed The error bag, or the value itself when it is not one.
     */
    private function rebuildErrorBags(mixed $value): mixed
    {
        if (! is_array($value) || ! isset($value[self::ERROR_BAGS]) || ! is_array($value[self::ERROR_BAGS])) {
            return $value;
        }

        $errors = new ViewErrorBag;

        foreach ($value[self::ERROR_BAGS] as $name => $fields) {
            $bag = new MessageBag;

            foreach (is_array($fields) ? $fields : [] as $field => $messages) {
                foreach (is_array($messages) ? $messages : [] as $message) {
                    if (is_string($message)) {
                        $bag->add((string) $field, $message);
                    }
                }
            }

            $errors->put((string) $name, $bag);
        }

        return $errors;
    }
}
