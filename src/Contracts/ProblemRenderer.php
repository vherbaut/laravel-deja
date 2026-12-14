<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Contracts;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Data\Problem;

/** Turns a laravel-deja error into an HTTP response. */
interface ProblemRenderer
{
    /**
     * Render the problem.
     *
     * @param Problem $problem The error to render.
     * @param Request $request The request that caused it.
     * @return Response The error response.
     */
    public function render(Problem $problem, Request $request): Response;
}
