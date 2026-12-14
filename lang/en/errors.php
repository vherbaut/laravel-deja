<?php

declare(strict_types=1);

return [
    'missing_key' => [
        'title' => 'Idempotency key required',
        'detail' => 'This request must carry an idempotency key in the :header header.',
        'detail_field' => 'This request must carry an idempotency key in the :field field.',
        'detail_form' => 'This form must carry an idempotency key: add the @deja directive inside it.',
    ],
    'invalid_key' => [
        'title' => 'Invalid idempotency key',
        'detail' => 'The idempotency key must be 1 to :max printable ASCII characters:format.',
        'uuid' => ' and a UUID',
    ],
    'fingerprint_mismatch' => [
        'title' => 'Idempotency key reused',
        'detail' => 'This idempotency key was already used with a different request. Send a new key for a new request.',
    ],
    'key_in_progress' => [
        'title' => 'Request in progress',
        'detail' => '{1} A request with this idempotency key is still being processed. Retry in :seconds second.|[2,*] A request with this idempotency key is still being processed. Retry in :seconds seconds.',
    ],
];
