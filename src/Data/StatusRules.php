<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use InvalidArgumentException;

/** Decides whether a status code may be stored, from route rules first, then global rules, then the safe default. */
final readonly class StatusRules
{
    /**
     * Create the rules; each rule is a status code or a range such as "5xx".
     *
     * @param list<int|string> $globalStore Statuses stored by the global configuration.
     * @param list<int|string> $globalDontStore Statuses never stored by the global configuration.
     * @param list<int|string> $routeStore Statuses stored for this route, overriding global rules.
     * @param list<int|string> $routeDontStore Statuses never stored for this route, overriding everything else.
     *
     * @throws InvalidArgumentException When a rule is malformed.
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

    /**
     * Tell whether a response with this status may be stored and replayed.
     *
     * @param int $status The HTTP status code.
     * @return bool True when the status may be stored.
     */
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
     * Tell whether a status matches one of the rules.
     *
     * @param list<int|string> $rules The rules to check.
     * @param int $status The HTTP status code.
     * @return bool True on the first matching rule.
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

    /**
     * Ensure a rule is a valid status code or range.
     *
     * @param int|string $rule The rule to check.
     *
     * @return void
     * @throws InvalidArgumentException When the rule is malformed.
     */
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
