<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Facades;

use Illuminate\Support\Facades\Facade;
use Vherbaut\Deja\DejaManager;

/**
 * Static access to the laravel-deja manager.
 *
 * @method static void scope(string $name, string|\Closure $resolver)
 * @method static void renderErrorsUsing(\Closure|null $renderer)
 * @method static \Symfony\Component\HttpFoundation\Response renderProblem(\Vherbaut\Deja\Data\Problem $problem, \Illuminate\Http\Request $request)
 * @method static \Illuminate\Support\HtmlString field()
 * @method static \Vherbaut\Deja\Contracts\IdempotencyStore store()
 *
 * @see DejaManager
 */
final class Deja extends Facade
{
    /**
     * Return the container binding behind the facade.
     *
     * @return string The manager class.
     */
    protected static function getFacadeAccessor(): string
    {
        return DejaManager::class;
    }
}
