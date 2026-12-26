<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait CoordTagSearchFake
{
    /**
     * A ONE-callback fake for the tests that need the coord tag search answered DIFFERENTLY
     * per call, because a URL-pattern map cannot express it: Laravel invokes every stub for
     * every request and keeps the first non-null answer, so a `search.json*` stub still runs
     * (and a `Http::sequence()` still POPS) for a request another stub answered. Two tag reads
     * share that path — the live pre-check and the `archived=1` twin read — so a sequence hands
     * the post-create re-read the archived read's element.
     *
     * `$live` is one `data` payload per LIVE tag search in call order (an extra call fails the
     * test rather than silently repeating the last answer); `$archived` answers every
     * `archived=1` tag search; `$rest` is an ordinary pattern => response map for every other
     * URL.
     *
     * @param  list<list<array<string, mixed>>>  $live
     * @param  list<array<string, mixed>>  $archived
     * @param  array<string, mixed>  $rest
     */
    private function coordSearchFake(array $live, array $archived, array $rest = []): Closure
    {
        return function (Request $request) use (&$live, $archived, $rest) {
            $url = $request->url();
            if (str_contains($url, '/tasks/search.json')) {
                if (str_contains($url, 'archived=1')) {
                    return Http::response(['data' => $archived]);
                }
                $this->assertNotSame([], $live, "unexpected extra LIVE tag search: {$url}");

                return Http::response(['data' => array_shift($live)]);
            }
            foreach ($rest as $pattern => $response) {
                if (Str::is(Str::start($pattern, '*'), $url)) {
                    return $response;
                }
            }
            $this->fail("unstubbed request: {$url}");
        };
    }
}
