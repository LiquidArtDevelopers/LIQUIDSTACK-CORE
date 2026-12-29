<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\CredentialAction;

/** Only for the authenticated self-service profile. Public reset errors remain generic. */
enum PasswordChangeResult: string
{
    case CHANGED = 'changed';
    case DENIED = 'denied';
    case CURRENT_INVALID = 'current_invalid';
    case INVALID_NEW = 'invalid_new';
    case UNCHANGED = 'unchanged';
    case RATE_LIMITED = 'rate_limited';
}
