<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Http;

use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Vherbaut\Deja\Contracts\ProblemRenderer;
use Vherbaut\Deja\Data\Problem;

/** Renders errors as application/problem+json documents (RFC 9457) with translated title and detail. */
final readonly class ProblemJsonRenderer implements ProblemRenderer
{
    private const TYPE_BASE = 'https://github.com/vherbaut/laravel-deja#';

    /**
     * Create the renderer.
     *
     * @param Translator $translator The translator.
     */
    public function __construct(
        private Translator $translator,
    ) {}

    /**
     * Render the problem as JSON.
     *
     * @param Problem $problem The error to render.
     * @param Request $request The request that caused it.
     * @return JsonResponse The problem response.
     */
    public function render(Problem $problem, Request $request): JsonResponse
    {
        $key = "deja::errors.{$problem->type->translationKey()}";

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
