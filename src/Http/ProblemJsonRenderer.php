<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Vherbaut\Deja\Contracts\ProblemRenderer;
use Vherbaut\Deja\Data\Problem;

/**
 * Renders errors as application/problem+json documents (RFC 9457) with translated title and detail.
 *
 * A browser navigation gets the HTTP error page of the app instead, such as resources/views/errors/409.blade.php.
 */
final readonly class ProblemJsonRenderer implements ProblemRenderer
{
    private const TYPE_BASE = 'https://github.com/vherbaut/laravel-deja#';

    /**
     * Create the renderer.
     *
     * @param Translator $translator The translator.
     * @param ExceptionHandler $handler The exception handler that renders the error pages of the app.
     */
    public function __construct(
        private Translator $translator,
        private ExceptionHandler $handler,
    ) {}

    /**
     * Render the problem as JSON, or as the HTTP error page of the app for a browser navigation.
     *
     * @param Problem $problem The error to render.
     * @param Request $request The request that caused it.
     * @return Response The problem response.
     */
    public function render(Problem $problem, Request $request): Response
    {
        $key = "deja::errors.{$problem->type->translationKey()}";

        if (BrowserRequest::matches($request)) {
            $detail = $this->translate("{$key}.{$problem->detail}", $problem->replacements);

            return $this->handler->render($request, new HttpException($problem->status, $detail, null, $problem->headers));
        }

        return new JsonResponse(
            data: [
                'type' => self::TYPE_BASE.$problem->type->value,
                'title' => $this->translate("{$key}.title", []),
                'status' => $problem->status,
                'detail' => $this->translate("{$key}.{$problem->detail}", $problem->replacements),
            ],
            status: $problem->status,
            headers: ['Content-Type' => 'application/problem+json', ...$problem->headers],
        );
    }

    /**
     * Translate a line, agreed with the number of seconds when it has one, and make sure the result is a string.
     *
     * @param string $key The translation key.
     * @param array<string, string|int> $replacements The placeholder values.
     * @return string The translated line.
     */
    private function translate(string $key, array $replacements): string
    {
        $line = isset($replacements['seconds'])
            ? $this->translator->choice($key, (int) $replacements['seconds'], $replacements)
            : $this->translator->get($key, $replacements);

        return is_string($line) ? $line : $key;
    }
}
