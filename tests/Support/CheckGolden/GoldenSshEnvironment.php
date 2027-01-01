<?php

namespace Tests\Support\CheckGolden;

use App\Bridge\Tools\AuthorizedKeysRead;
use App\Bridge\Tools\SshProbeEnvironment;

/**
 * The pinned host facts the golden harness's ssh fixtures run against.
 *
 * The ssh checks read the real host: whether the run is root, FIPS, `sshd -T`, the run-user's home,
 * `authorized_keys`, and a live ssh round trip. A fixture that inherited those would capture the
 * machine rather than an install shape, which is what {@see PinnedHost} prevents for the
 * environment. The fixtures differ only in `authorized_keys` and the round trip, so only those are
 * parameters. Everything else is that of a run that is not root.
 */
final class GoldenSshEnvironment implements SshProbeEnvironment
{
    /**
     * @param  array{exit: int, stdout: string, stderr: string}  $roundTrip
     * @param  list<string>  $absentPaths  the paths with NO FILE at them. Distinct from the
     *                                     empty `$authorizedKeys` default, which models a
     *                                     file this run could not READ — see
     *                                     {@see self::readAuthorizedKeys()}.
     */
    public function __construct(
        private readonly string $authorizedKeys = '',
        private readonly array $roundTrip = ['exit' => 255, 'stdout' => '', 'stderr' => 'no fixture round trip configured'],
        private readonly array $absentPaths = [],
    ) {}

    public function isRoot(): bool
    {
        return false;
    }

    public function fipsEnabled(): bool
    {
        return false;
    }

    public function runUser(): string
    {
        return 'bridge';
    }

    public function runUserHome(): string
    {
        return '/home/bridge';
    }

    public function homeForUser(string $user): ?string
    {
        return "/home/{$user}";
    }

    /**
     * Pinned, like every other host fact here: the golden corpus never renders the setup
     * packet (that is `bridge:provision-tools`, not `bridge:check`), so these two answer
     * the interface without introducing a runner-dependent input.
     */
    public function uidForUser(string $user): ?int
    {
        return null;
    }

    public function euid(): ?int
    {
        return null;
    }

    public function sshdEffectiveConfig(?string $forUser = null): ?string
    {
        // Non-root cannot run `sshd -T` (it loads host private keys), and the probe
        // treats null as UNVERIFIED rather than "posture is fine".
        return null;
    }

    /**
     * The empty default models a file this run COULD NOT READ, not an absent one, and the
     * distinction is load-bearing: the fixtures that pass no keys
     * (`board-tools-ssh-default-transport-advisory`) exist to render the UNVERIFIABLE
     * setup, which is what an unreadable file produces. An absent file is a CONSULTED
     * file — over a root-resolved path it earns the authoritative FAIL — and no golden
     * fixture is root, so none of them can reach that arm to capture it.
     *
     * `$absentPaths` is the commonest real shape: a non-root install with no
     * `~/.ssh/authorized_keys` at all. It has the severity and exit code of the unreadable
     * default but a different sentence, so a fixture with only one of them cannot see the
     * other change.
     */
    public function readAuthorizedKeys(string $path): AuthorizedKeysRead
    {
        if (in_array($path, $this->absentPaths, true)) {
            return AuthorizedKeysRead::absent();
        }

        return $this->authorizedKeys === ''
            ? AuthorizedKeysRead::unreadable()
            : AuthorizedKeysRead::text($this->authorizedKeys);
    }

    /**
     * No fixture here is root, so every one resolves exactly ONE assumed default path and
     * no two paths can name one file. Stated rather than measured, like every other host
     * fact on this pin — `SystemSshProbeEnvironment` (NAMED, not `{@see}`-linked: pint
     * rewrites a docblock FQCN into a real `use`) is where the real symlink / hard-link /
     * re-spelling answer is measured.
     */
    public function fileIdentity(string $path): string
    {
        return $path;
    }

    /** @return array{exit: int, stdout: string, stderr: string} */
    public function sshRoundTrip(string $target, string $stdin): array
    {
        return $this->roundTrip;
    }
}
