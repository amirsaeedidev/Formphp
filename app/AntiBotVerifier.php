<?php
declare(strict_types=1);

namespace App;

interface AntiBotVerifier
{
    /** Return true only when the provider-specific proof is valid. Never expose its secret to the browser. */
    public function verify(array $payload, string $ipAddress): bool;
}
