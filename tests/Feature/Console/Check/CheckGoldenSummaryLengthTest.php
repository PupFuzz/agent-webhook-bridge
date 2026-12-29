<?php

namespace Tests\Feature\Console\Check;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The first line of a finding says what is wrong and what it breaks, short enough to read as one
 * line. A longer one holds a fix or a caveat, which belong in `withRemedy()` and `withDetail()`.
 * `OK` lines are not bound: they carry no fix.
 */
final class CheckGoldenSummaryLengthTest extends TestCase
{
    private const MAX_BYTES = 240;

    #[Test]
    public function every_first_line_of_a_finding_that_is_not_ok_is_short(): void
    {
        $captures = glob(dirname(__DIR__, 3).'/Fixtures/check-golden/*.txt') ?: [];
        $read = 0;
        $long = [];
        foreach ($captures as $capture) {
            foreach (file($capture, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (preg_match('/^(FAIL|WARN|UNVALIDATED): /', $line) !== 1) {
                    continue;
                }
                $read++;
                if (strlen($line) > self::MAX_BYTES) {
                    $long[substr($line, 0, 90)] = strlen($line).' bytes: '.$line;
                }
            }
        }

        $this->assertGreaterThan(count($captures), $read, 'the captures were not read');
        $this->assertSame([], array_values($long));
    }
}
