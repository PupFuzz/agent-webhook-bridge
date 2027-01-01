<?php

namespace Tests\Support\CheckGolden;

use Closure;

/** One install shape of the golden corpus: how to build it, and what its output must show. */
final class GoldenFixture
{
    /**
     * @param  string  $name  also the name of its golden file
     * @param  Closure(GoldenInstall): mixed  $setup  see {@see BootsGoldenInstall::bootGoldenInstall()}
     *                                                for what it may return
     * @param  list<string>  $subjects  substrings the output must contain. A golden file is only ever
     *                                  compared with itself, so these are what shows that the fixture
     *                                  reached the shape it is named for. Never empty: `$absent` alone
     *                                  would pass on an empty capture.
     * @param  list<string>  $absent  substrings the output must not contain
     */
    public function __construct(
        public readonly string $name,
        public readonly Closure $setup,
        public readonly array $subjects,
        public readonly array $absent = [],
    ) {}
}
