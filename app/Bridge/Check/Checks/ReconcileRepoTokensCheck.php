<?php

namespace App\Bridge\Check\Checks;

use App\Bridge\Check\Check;
use App\Bridge\Check\CheckContext;
use App\Bridge\Check\Silence;
use App\Bridge\Support\Finding;
use App\Bridge\Writeback\GitHubReadLeg;
use App\Bridge\Writeback\GitHubRepoProbe;
use App\Bridge\Writeback\GitHubRepoProbeKind;
use App\Bridge\Writeback\GitHubTokenResolver;

/**
 * The per-repo GitHub read-token reconcile probe (DL-185/186), migrated out of
 * `CheckCommand::handle()` (DL-242 stage 3a).
 *
 * `bridge:reconcile` resolves + probes a GitHub read token PER REPO. This runs the SAME
 * shared {@see GitHubRepoProbe} so `bridge:check` cannot drift from what reconcile
 * resolves OR from how it classifies a failure — one resolve+probe+hint table, two error
 * postures (reconcile errors + skips; this reports without ever failing the run).
 *
 * NEVER FAIL (DL-026): the event-driven writeback is unaffected by a reconcile token
 * problem. A resolved-but-invalid token (DL-186) resolves but 401s at reconcile time, so
 * probing here `warn`s at preflight, naming the resolved leg, rather than surfacing on the
 * first run. (Since DL-456 a placed single file no longer shadows the store map: a repo the
 * store maps reads its own key's file, so the leg named is the one to fix.)
 *
 * A NETWORK BLIP IS `unvalidated`, NOT SILENCE, AND THAT IS THE POINT OF THE SPLIT
 * (DL-251). It shared the `Ok` arm until then, so a token this run could not reach GitHub
 * to probe produced exactly the output of one it probed and found good. A blip is still
 * not a token-validity signal — the finding says so — but "we never found out" is a
 * result the operator is owed, and the rule (NAMED, not `{@see}`-linked — pint's docblock
 * fixer turns a fully-qualified `{@see}` into a real import) lives in
 * `App\Bridge\Support\Severity`: a leg that did not answer its own question says
 * `unvalidated` rather than nothing.
 *
 * IT DOES NOT CATCH, AND DOES NOT NEED TO. {@see GitHubRepoProbe::probe} is documented
 * and verified total — the resolver never throws and the probe's own exceptions are
 * mapped to result kinds — so there is no throw here for a catch to soften. That matters
 * beyond this class: a check that threw PART WAY through would lose the findings it had
 * already yielded, because `CheckRunner` (NAMED, not `{@see}`-linked — pint's docblock
 * fixer turns a fully-qualified `{@see}` into a real import) materializes a check's
 * findings before the caller renders any of them. Under the inline code those earlier
 * lines had already been printed. Every leg in this slot is total, so that difference is
 * unreachable here — but it is a live constraint for any future check whose callee can
 * throw.
 */
final class ReconcileRepoTokensCheck implements Check
{
    public function id(): string
    {
        return 'reconcile.repo_tokens';
    }

    /**
     * @return iterable<Finding|Silence>
     */
    public function run(CheckContext $ctx): iterable
    {
        if ($ctx->secretDir === null || $ctx->writeback === null || $ctx->writeback->mappings === []) {
            yield Silence::because('this install maps no repo to reconcile — no secret dir, no writeback config, or no mappings — so there is no per-repo token to probe');

            return;
        }

        $resolver = GitHubTokenResolver::forWriteback($ctx->writeback);
        $probe = new GitHubRepoProbe($resolver, $ctx->githubRepoReads);
        foreach (array_keys($ctx->writeback->mappings) as $repo) {
            $result = $probe->probe((string) $repo);
            switch ($result->kind) {
                case GitHubRepoProbeKind::Unresolvable:
                    $remedy = $resolver->writeTokenPathRemedyFor((string) $repo, ' holding a token that can read its pull requests') ?? "place a token that can read its pull requests (chmod 600), map it in the coordination store's [git-credential-map], or export GH_TOKEN";
                    yield Finding::warn("reconcile: {$repo}: {$result->problem}, so bridge:reconcile will FAIL for this repo")
                        ->withRemedy($remedy.', then re-run bridge:check')
                        ->withDetail('the event-driven writeback is unaffected. '.GitHubTokenResolver::givenTokenNote((string) $repo, GitHubReadLeg::Pulls->permission()));
                    break;
                case GitHubRepoProbeKind::Http:
                    yield Finding::warn("reconcile: {$repo}: token from {$result->source} → HTTP {$result->status}{$result->hint}, so bridge:reconcile will SKIP this repo")
                        ->withRemedy($result->hint === ''
                            ? 're-run bridge:check later: this answer of GitHub says nothing about the token'
                            : 'fix or replace the token at that source (a person, never an agent), then re-run bridge:check')
                        ->withDetail("it is the source this repo resolves: a write_token_path in writeback.json, then the coord credential store's key for the repo, then the single token file, then GH_TOKEN. ".GitHubTokenResolver::givenTokenNote((string) $repo, GitHubReadLeg::Pulls->permission()));
                    break;
                case GitHubRepoProbeKind::Network:
                    // DL-251: this arm shared `Ok`'s silence, so "the token is valid" and
                    // "we never found out" were byte-identical output — the leg did not
                    // answer its question (limb (a): the probe did not complete). It stays
                    // out of the token-problem vocabulary, because a blip is still not a
                    // token-validity signal; what it reports is the ABSENCE of a verdict.
                    yield Finding::unvalidated("reconcile: {$repo}: could NOT reach GitHub to probe the token from {$result->source}, so whether bridge:reconcile will work for this repo is unknown")
                        ->withRemedy('re-run bridge:check once this host reaches api.github.com')
                        ->withDetail("{$result->networkMessage}. The token was NOT validated, which is not evidence that it is bad");
                    break;
                case GitHubRepoProbeKind::Ok:
                    // Measured and clean — the one arm with nothing to report.
                    break;
            }
        }

        yield Silence::because('every mapped repo resolved a token that GitHub accepted — the Ok arm is the one that reports nothing, and this is what its silence means');
    }
}
