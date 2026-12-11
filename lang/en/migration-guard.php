<?php

declare(strict_types=1);

// Mirrors GuardLines::FALLBACKS, which is used when this namespace was never loaded. A test
// asserts the two agree, so a line cannot be changed here and forgotten there.
return [
    'refused' => ':owner refuses to :action during a :operation in the ":environment" '
        . 'environment: :consequence, and the rows do not come back with the schema. '
        . 'Run it in :environments:override. Take a backup first.',

    'override'          => ', or set :key if it really is intended',
    'override_with_env' => ', or set :key (:env=true) if it really is intended',

    'default_consequence' => 'this destroys data',

    'shared_note' => '":environment" is deliberately not permitted by default: it is not '
        . 'production, but it is shared and often holds data nobody can rebuild. Add it to '
        . ':key to allow it there.',

    'operations' => [
        'rollback' => 'rollback',
        'migrate'  => 'migration',
    ],

    'actions' => [
        'rollback' => 'roll back :migration',
        'migrate'  => 'run :migration',
    ],
];
