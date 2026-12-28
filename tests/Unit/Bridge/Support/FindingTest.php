<?php

namespace Tests\Unit\Bridge\Support;

use App\Bridge\Support\Finding;
use App\Bridge\Support\Severity;
use PHPUnit\Framework\TestCase;

class FindingTest extends TestCase
{
    public function test_a_finding_with_only_a_summary_reads_as_that_summary(): void
    {
        $finding = Finding::warn('token file is absent');

        $this->assertSame('token file is absent', $finding->message);
        $this->assertSame('token file is absent', $finding->summary);
        $this->assertNull($finding->remedy);
        $this->assertNull($finding->detail);
    }

    public function test_the_message_lays_out_each_part_on_its_own_line_summary_then_fix_then_detail(): void
    {
        $finding = Finding::fail('token file is absent')->withDetail('looked once')->withRemedy('place a token');

        $this->assertSame("token file is absent\n  fix: place a token\n  detail: looked once", $finding->message);
    }

    public function test_an_absent_part_leaves_no_line(): void
    {
        $this->assertSame("absent\n  fix: place it", Finding::fail('absent')->withRemedy('place it')->message);
        $this->assertSame("absent\n  detail: looked", Finding::fail('absent')->withDetail('looked')->message);
    }

    public function test_adding_a_part_keeps_the_severity_and_leaves_the_original_as_it_was(): void
    {
        $original = Finding::unvalidated('could not look');
        $extended = $original->withRemedy('run it as the owner')->withDetail('permission denied');

        $this->assertSame(Severity::Unvalidated, $extended->severity);
        $this->assertSame('could not look', $original->message);
    }

    public function test_a_scope_prefixes_the_summary_and_keeps_the_other_parts(): void
    {
        $scoped = Finding::fail('absent')->withRemedy('place it')->withDetail('looked')->scoped('github token');

        $this->assertSame(Severity::Fail, $scoped->severity);
        $this->assertSame('github token: absent', $scoped->summary);
        $this->assertSame('place it', $scoped->remedy);
        $this->assertSame('looked', $scoped->detail);
        $this->assertSame("github token: absent\n  fix: place it\n  detail: looked", $scoped->message);
    }
}
