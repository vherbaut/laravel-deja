<?php

declare(strict_types=1);

return [
    'missing_key' => [
        'title' => 'Clé d\'idempotence requise',
        'detail' => 'Cette requête doit porter une clé d\'idempotence dans l\'en-tête :header.',
        'detail_field' => 'Cette requête doit porter une clé d\'idempotence dans le champ :field.',
        'detail_form' => 'Ce formulaire doit porter une clé d\'idempotence : ajoutez la directive @deja à l\'intérieur.',
    ],
    'invalid_key' => [
        'title' => 'Clé d\'idempotence invalide',
        'detail' => 'La clé d\'idempotence doit comporter de 1 à :max caractères ASCII imprimables:format.',
        'uuid' => ' et être un UUID',
    ],
    'fingerprint_mismatch' => [
        'title' => 'Clé d\'idempotence déjà utilisée',
        'detail' => 'Cette clé d\'idempotence a déjà servi pour une autre requête. Envoyez une nouvelle clé pour une nouvelle requête.',
    ],
    'key_in_progress' => [
        'title' => 'Requête en cours',
        'detail' => '[0,1] Une requête avec cette clé d\'idempotence est encore en cours de traitement. Réessayez dans :seconds seconde.|[2,*] Une requête avec cette clé d\'idempotence est encore en cours de traitement. Réessayez dans :seconds secondes.',
    ],
];
