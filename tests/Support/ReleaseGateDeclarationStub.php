<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

/**
 * GitHub's answers to the release-gate hold's read of `.release-pr.json` on `main`
 * (`App\Bridge\Writeback\ReleaseGateHold`), as `Http::fake()` stubs keyed by URL.
 */
final class ReleaseGateDeclarationStub
{
    public static function fileUrl(string $repo): string
    {
        return "https://api.github.com/repos/{$repo}/contents/.release-pr.json?ref=main";
    }

    /**
     * No file, on a repo this token can see: the repo declares no obligation.
     *
     * @return array<string, mixed>
     */
    public static function absent(string $repo = 'owner/repo'): array
    {
        return [
            self::fileUrl($repo) => Http::response(['message' => 'Not Found'], 404),
            "https://api.github.com/repos/{$repo}" => Http::response(['default_branch' => 'main', 'private' => true]),
        ];
    }

    /**
     * A file on `main` carrying the given members.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function file(array $config, string $repo = 'owner/repo'): array
    {
        return [self::fileUrl($repo) => Http::response((string) json_encode($config))];
    }

    /** @return array<string, mixed> */
    public static function declared(string $repo = 'owner/repo'): array
    {
        return self::file(['dev_branch' => 'dev', 'lines' => [['integration' => 'registry/dev', 'release' => 'registry/main']], 'line_obligation' => 'bin/line-obligation'], $repo);
    }
}
