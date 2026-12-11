<?php

declare(strict_types=1);

namespace Componenta\Identity;

/**
 * Looks up an identity by an application-supplied identifier.
 */
interface IdentityByIdentifierProviderInterface
{
    /**
     * Returns the matching identity, or null when none exists.
     */
    public function findByIdentity(string $identity): ?IdentityInterface;
}
