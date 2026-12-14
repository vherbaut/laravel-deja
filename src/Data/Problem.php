<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Data;

use Vherbaut\Deja\Enums\ProblemType;

/** A laravel-deja error, ready to be rendered as an RFC 9457 problem. */
final readonly class Problem
{
    public int $status;

    /**
     * Create a problem.
     *
     * @param ProblemType $type The kind of error.
     * @param array<string, string> $headers Extra response headers, such as Retry-After.
     * @param array<string, string|int> $replacements Values for the translated detail.
     * @param string $detail The translation line of the detail, such as "detail_field" for a variant.
     */
    public function __construct(
        public ProblemType $type,
        public array $headers = [],
        public array $replacements = [],
        public string $detail = 'detail',
    ) {
        $this->status = $type->status();
    }
}
