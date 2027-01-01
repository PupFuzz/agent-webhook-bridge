<?php

namespace App\Bridge\CiAwait;

use App\Bridge\Exceptions\CiRunsReadException;
use App\Models\CiAwait;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The commit-started runs already known on a head: counted by an earlier read, reported by a delivery, or the run this
 * read was made for. GitHub's run list can omit runs that exist while its `total_count` matches its rows, and would then
 * settle a head with runs still queued. So a list without a known run is a failed read, unless GitHub says the run is
 * gone. ⚠ A run no read listed and no delivery reported cannot be missed.
 */
final class KnownRuns
{
    /** With more known runs missing than this, none is looked up: it bounds what one read of the head costs. */
    public const MISSING_RUNS_LOOKED_UP = 3;

    private function __construct(
        private readonly string $repoName,
        private readonly string $headSha,
        /** @var array<int, int|string> */
        private readonly array $awaitIds,
        /** @var list<int> */
        private readonly array $runIds,
    ) {}

    /**
     * @param  Collection<int, CiAwait>  $awaits
     * @param  ?array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}  $deliveredRun
     */
    public static function on(string $repoName, string $headSha, Collection $awaits, ?array $deliveredRun): self
    {
        $tracked = CiHeadRunTracker::runsOf($repoName, $headSha);
        if ($deliveredRun !== null) {
            $tracked[] = $deliveredRun + ['status' => 'completed'];
        }
        $ids = array_column(HeadRuns::ofCommit($tracked)->runs, 'id');
        foreach ($awaits as $await) {
            array_push($ids, ...array_map('intval', $await->known_run_ids ?? []));
        }

        return new self($repoName, $headSha, $awaits->modelKeys(), array_values(array_unique($ids)));
    }

    /**
     * Record the runs GitHub listed as known to every await, or throw when a known run is missing and not gone.
     *
     * @param  list<array{id: int, workflow: string, workflow_id: ?int, run_number: ?int, status: string, conclusion: ?string, html_url: string, event: string, run_attempt: ?int}>  $runs  the list as GitHub answered it
     */
    public function acceptList(array $runs): void
    {
        $listed = array_column(HeadRuns::ofCommit($runs)->runs, 'id');
        $gone = $this->goneRuns(array_values(array_diff($this->runIds, $listed)));
        // ⛔ Judged and merged under a lock: a read that answered meanwhile may have recorded more runs, and a
        // list checked only against what was known before would pass and erase them. The throw rolls back.
        DB::transaction(function () use ($gone, $listed): void {
            $current = $this->runIds;
            foreach (CiAwait::query()->whereKey($this->awaitIds)->lockForUpdate()->get(['id', 'known_run_ids']) as $await) {
                array_push($current, ...array_map('intval', $await->known_run_ids ?? []));
            }
            $current = array_values(array_diff(array_unique($current), $gone));
            $missing = array_values(array_diff($current, $listed));
            if ($missing !== []) {
                throw $this->partialList($missing, 'another read of the head recorded some of them while this one was reading');
            }
            $merged = array_values(array_unique([...$current, ...$listed]));
            sort($merged);
            CiAwait::query()->whereKey($this->awaitIds)->update(['known_run_ids' => json_encode($merged, JSON_THROW_ON_ERROR)]);
        });
    }

    /**
     * @param  list<int>  $missing
     * @return list<int> the missing runs GitHub answers 404 for
     */
    private function goneRuns(array $missing): array
    {
        if ($missing === []) {
            return [];
        }
        if (count($missing) > self::MISSING_RUNS_LOOKED_UP) {
            throw $this->partialList($missing, 'more than '.self::MISSING_RUNS_LOOKED_UP.' are missing, so none was looked up');
        }
        $gone = [];
        $present = [];
        foreach ($missing as $runId) {
            $sha = CiRunsReader::runHeadSha($this->repoName, $runId);
            if ($sha === null) {
                $gone[] = $runId;
            } else {
                $present[] = $runId;
            }
        }
        if ($present !== []) {
            throw $this->partialList($present, 'GitHub still has each of them');
        }

        return $gone;
    }

    /** @param  list<int>  $missing */
    private function partialList(array $missing, string $why): CiRunsReadException
    {
        sort($missing);
        $named = implode(', ', array_map(static fn (int $id): string => "run {$id}", array_slice($missing, 0, 5))).(count($missing) > 5 ? ', …' : '');

        return new CiRunsReadException("the workflow-run list for {$this->repoName}@{$this->headSha} omits ".count($missing)." run(s) already known on this head ({$named}) from an earlier read of it or a workflow_run delivery — {$why} — so it is a partial list and whether every run is terminal is unknown; read again");
    }
}
