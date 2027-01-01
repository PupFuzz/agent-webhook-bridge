<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\Finding;
use App\Bridge\Support\PathVisibility;
use App\Bridge\Support\SecretFile;
use App\Bridge\Support\SecretFileState;
use App\Bridge\Support\TokenPath;

/**
 * The dedicated kanban writeback token's presence + perms, migrated out of
 * `CheckCommand::handle()` (DL-242 stage 3a).
 *
 * The move runs in the FPM webhook runtime with no interactive credential path, so an
 * absent or group/world-readable token file is a move that fails at event time — after
 * the operator has already been told the install is healthy.
 *
 * ITS THREE GUARDS MOVED IN WITH IT (plan constraint (a)): no secret dir (nowhere to
 * form a path), no writeback config, and no mappings (nothing to move) each mean the
 * token is not yet a requirement, and each is the check's verdict to own rather than an
 * `if` at the call site. {@see SecretFile::state} is used rather than the throwing
 * `assertSecure` because this is a report, not a gate — the fail-closed 0600 enforcement
 * happens at point-of-use.
 */
final class WritebackTokenCheck implements Check
{
    public function id(): string
    {
        return 'writeback.token';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if ($ctx->secretDir === null || $ctx->writeback === null || $ctx->writeback->mappings === []) {
            yield Silence::because('this install writes back to nothing — no secret dir, no writeback config, or no repo mappings — so no writeback token is required to exist');

            return;
        }

        $tokenPath = TokenPath::forWriteback($ctx->secretDir, 'kanban');
        $finding = match (SecretFile::state($tokenPath)) {
            SecretFileState::Missing => Finding::warn("writeback: no kanban writeback token at {$tokenPath} — the move will fail")
                ->withRemedy("place a least-privilege token at {$tokenPath} (chmod 600, owned by the user the receiver runs as)"),
            SecretFileState::NotVisible => PathVisibility::notVisibleFinding("writeback: kanban writeback token at {$tokenPath}"),
            SecretFileState::Insecure => Finding::warn('writeback: '.SecretFile::permsFault($tokenPath).' — the move will fail until fixed')
                ->withRemedy(SecretFile::permsRemedy($tokenPath)),
            // The receiver may run as another user, who can read the file.
            SecretFileState::Unreadable => Finding::unvalidated('writeback: '.SecretFile::unreadableFault($tokenPath).' — a receiver that cannot read it moves no card')
                ->withRemedy(SecretFile::unreadableRemedy('the user the receiver runs as')),
            SecretFileState::Usable => null,
        };
        if ($finding !== null) {
            yield $finding;
        }

        yield Silence::because('the kanban writeback token is present, readable and securely permissioned — this leg speaks only on a problem, and there is none');
    }
}
