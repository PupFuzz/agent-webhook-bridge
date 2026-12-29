<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\EnvRemedy;
use App\Bridge\Support\Finding;
use App\Bridge\Support\InstallGuard;

/**
 * The dev/prod crosstalk guard (DL-001), migrated out of `CheckCommand::handle()`
 * (DL-242 stage 4).
 *
 * A `-dev` install pointed at the prod database is the failure this reports, and it is
 * SILENT at every other layer: both installs are correct programs, the DSN parses, the
 * schema matches, and the first symptom is dev traffic mutating prod rows. The guard is
 * the only thing that distinguishes them, so its verdict belongs at preflight.
 *
 * IT SITS WITH {@see DatabaseConnectivityCheck} rather than with the config-dir legs
 * because both assert on the same subject one after the other — can we reach a database,
 * and is it the RIGHT one. Two ids rather than one grouped check: each emits a single
 * line and they are sequential, so output order does not force the grouping (contrast
 * {@see WritebackMappingConfigCheck}, where it does), and separate ids give stage 8's
 * inventory the finer granularity for free.
 *
 * THE FAULT IS `InstallGuard`'s TEXT, NOT THIS CLASS'S. It composes the mismatch from the
 * configured suffix and database name, and duplicating that here would be a second copy to
 * keep in step with the guard that decides. The fix is this class's: the guard's own also
 * offers to unset the suffix, which switches the guard off.
 *
 * NO GOLDEN FIXTURE REACHES THE MISMATCH BRANCH — every fixture prints the `ok` line, so a
 * green golden run is not evidence for the failing side. Mutating that branch reds
 * `InstallSuffixDsnCheckTest` and nothing else in the suite — measured by mutation, not
 * inferred from a grep (CLAUDE_TESTING.md) — so it is what stands behind the real
 * diagnosis, and a typo in the message would otherwise land silently.
 */
final class InstallSuffixDsnCheck implements Check
{
    public function id(): string
    {
        return 'database.install_suffix';
    }

    /**
     * @return iterable<Finding>
     */
    public function run(CheckContext $ctx): iterable
    {
        if (($crosstalk = InstallGuard::dsnCrosstalkFault()) !== null) {
            yield Finding::fail($crosstalk.', so every delivery is refused to prevent dev/prod crosstalk')
                ->withRemedy('correct DB_DATABASE in .env to the database of this install, '.EnvRemedy::RELOAD.'; change BRIDGE_INSTALL_SUFFIX only after you made sure that this database is the one this install must write to');

            return;
        }

        yield Finding::ok('install-suffix DSN check: ok');
    }
}
