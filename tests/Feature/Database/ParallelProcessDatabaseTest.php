<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Which database a test process, and an `artisan` it starts, really works in. Only a run under
 * ParaTest on a database server (the `phpunit-mariadb` CI jobs) reaches the per-process name.
 */
class ParallelProcessDatabaseTest extends TestCase
{
    public function test_a_parallel_process_and_its_children_work_in_the_database_of_that_process(): void
    {
        $onServer = DB::getDriverName() !== 'sqlite';
        $name = $onServer ? DB::scalar('select database()') : DB::getDatabaseName();
        $this->assertSame(getenv('DB_DATABASE'), $name);

        $token = getenv('TEST_TOKEN');
        if ($onServer && $token !== false) {
            $this->assertStringEndsWith("_test_{$token}", $name);
        }

        $child = new Process([PHP_BINARY, 'artisan', 'tinker', '--execute=echo DB::getDatabaseName();'], base_path());
        $this->assertSame($name, trim($child->mustRun()->getOutput()));
    }

    #[RunInSeparateProcess]
    public function test_a_test_with_a_process_of_its_own_keeps_the_database_it_inherited(): void
    {
        $this->assertLessThanOrEqual(1, substr_count((string) getenv('DB_DATABASE'), '_test_'));
    }
}
