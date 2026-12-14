<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Scopes;

use Closure;
use Illuminate\Http\Request;
use UnexpectedValueException;
use Vherbaut\Deja\Contracts\ScopeResolver;
use Vherbaut\Deja\Data\Scope;

/** A scope registered with Deja::scope(), whose closure returns the identifier or a full Scope. */
final readonly class ClosureScope implements ScopeResolver
{
    /**
     * Create the resolver.
     *
     * @param string $name The registered scope name, used as the scope type.
     * @param Closure(Request): mixed $callback The closure returning the identifier.
     */
    public function __construct(
        private string $name,
        private Closure $callback,
    ) {}

    /**
     * Resolve the scope by calling the closure.
     *
     * @param Request $request The incoming request.
     * @return Scope The scope.
     *
     * @throws UnexpectedValueException When the closure returns something else.
     */
    public function resolve(Request $request): Scope
    {
        $value = ($this->callback)($request);

        if ($value instanceof Scope) {
            return $value;
        }

        if (is_string($value) || is_int($value)) {
            return new Scope($this->name, (string) $value);
        }

        throw new UnexpectedValueException("The laravel-deja scope [{$this->name}] must return a string, an int or a Scope.");
    }
}
