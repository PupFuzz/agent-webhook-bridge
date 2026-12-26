<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait CoordTagSearchFake
{
    /**
     * One callback, not a URL-pattern map: Laravel invokes every stub for every request, so an
     * `Http::sequence()` on `search.json*` also pops for the `archived=1` twin read, and the
     * post-create re-read gets the wrong element.
     *
     * @param  list<list<array<string, mixed>>>  $live  one payload per LIVE search, in call order
     * @param  list<array<string, mixed>>  $archived
     * @param  array<string, mixed>  $rest  pattern => response, for every other URL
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
