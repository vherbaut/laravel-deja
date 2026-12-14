<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use InvalidArgumentException;

/** Decides whether a status code may be stored, from route rules first, then global rules, then the safe default. */
final readonly class StatusRules
{
    /**
     * @param list<int|string> $globalStore
     * @param list<int|string> $globalDontStore
     * @param list<int|string> $routeStore
     * @param list<int|string> $routeDontStore
     */
    public function __construct(
        private array $globalStore,
        private array $globalDontStore,
        private array $routeStore = [],
        private array $routeDontStore = [],
    ) {
        foreach ([$globalStore, $globalDontStore, $routeStore, $routeDontStore] as $rules) {
            foreach ($rules as $rule) {
                self::assertValid($rule);
            }
        }
    }

    public function allows(int $status): bool
    {
        return match (true) {
            self::matches($this->routeDontStore, $status) => false,
            self::matches($this->routeStore, $status) => true,
            self::matches($this->globalDontStore, $status) => false,
            self::matches($this->globalStore, $status) => true,
            default => $status >= 200 && $status < 500,
        };
    }

    /**
     * @param list<int|string> $rules
     */
    private static function matches(array $rules, int $status): bool
    {
        foreach ($rules as $rule) {
            if (is_int($rule) && $rule === $status) {
                return true;
            }

            if (is_string($rule) && intdiv($status, 100) === (int) $rule[0]) {
                return true;
            }
        }

        return false;
    }

    private static function assertValid(int|string $rule): void
    {
        if (is_int($rule) && $rule >= 100 && $rule <= 599) {
            return;
        }

        if (is_string($rule) && preg_match('/^[1-5]xx$/', $rule) === 1) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Invalid status rule [%s]: use a status code between 100 and 599 or a range such as "5xx".',
            $rule,
        ));
    }
}
