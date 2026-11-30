<?php

/**
 * User-facing deny labels for /api/calls/authorize (Decision 1B).
 * Backend supplies copy; the app must never invent deny wording.
 *
 * paused/offline are specific. Account/coverage/review denials stay generic
 * so the client does not learn why a provider was hidden.
 */
return [
    'paused' => 'This provider is not taking calls right now. Try again later.',
    'offline' => 'This provider is not taking calls right now. Try again later.',
    'suspended' => 'Provider unavailable',
    'reviewing' => 'Provider unavailable',
    'outside_declared_coverage' => 'Provider unavailable',
    'service_category_mismatch' => "This provider doesn't offer that service.",
    'account_suspended' => 'Provider unavailable',
    'account_closed' => 'Provider unavailable',
];
