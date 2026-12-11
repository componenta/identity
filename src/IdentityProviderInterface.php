<?php

declare(strict_types=1);

namespace Componenta\Identity;

/**
 * Looks up an identity by its canonical UUID.
 */
interface IdentityProviderInterface
{
    /**
     * Returns the identity for this UUID, or null when none exists.
     */
    public function findByUuid(UuidInterface $uuid): ?IdentityInterface;
}
