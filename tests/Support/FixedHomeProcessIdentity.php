<?php

namespace Tests\Support;

use App\Bridge\Support\ProcessIdentity;
use App\Bridge\Support\SystemProcessIdentity;

/**
 * The real {@see SystemProcessIdentity}, except that the account database gives every uid the
 * home `$home` (null: no home at all). A suite cannot add a passwd entry, so a test that needs
 * `~` to land in a fixture directory, or to have no home, binds this.
 */
final class FixedHomeProcessIdentity implements ProcessIdentity
{
    private readonly SystemProcessIdentity $system;

    public function __construct(private readonly ?string $home)
    {
        $this->system = new SystemProcessIdentity;
    }

    public function euid(): ?int
    {
        return $this->system->euid();
    }

    public function ownerOf(string $path): ?int
    {
        return $this->system->ownerOf($path);
    }

    public function accountName(int $uid): ?string
    {
        return $this->system->accountName($uid);
    }

    public function homeOf(int $uid): ?string
    {
        return $this->home;
    }
}
