<?php

namespace Tests\Support;

use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\SystemProcessIdentity;

/** Runs as $euid. A present file belongs to the uid $owners gives its path, else to $euid. */
final class OwnedFilesProcessIdentity implements ProcessIdentity
{
    /** @param  array<string, int>  $owners */
    public function __construct(private readonly int $euid, private readonly array $owners = []) {}

    public function euid(): ?int
    {
        return $this->euid;
    }

    public function ownerOf(string $path): ?int
    {
        return (new SystemProcessIdentity)->ownerOf($path) === null ? null : ($this->owners[$path] ?? $this->euid);
    }

    public function accountName(int $uid): ?string
    {
        return [0 => 'root', 33 => 'www-data', 1000 => 'bridge'][$uid] ?? null;
    }

    public function homeOf(int $uid): ?string
    {
        return null;
    }
}
