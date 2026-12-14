<?php

declare(strict_types=1);

namespace Vherbaut\Deja\Tests\Fixtures\Auth;

use Illuminate\Foundation\Auth\User;

/** A user authenticated through an API token, shaped like a Sanctum HasApiTokens user. */
final class TokenUser extends User
{
    private ?object $token = null;

    /**
     * Set the token the user is authenticated with.
     *
     * @param object|null $token The token.
     * @return self The user.
     */
    public function withAccessToken(?object $token): self
    {
        $this->token = $token;

        return $this;
    }

    /**
     * Return the token the user is authenticated with.
     *
     * @return object|null The token.
     */
    public function currentAccessToken(): ?object
    {
        return $this->token;
    }
}
