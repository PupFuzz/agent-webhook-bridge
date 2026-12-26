<?php

namespace Tests\Feature\Config;

use Tests\TestCase;

/**
 * `php artisan optimize`, a step of every install and upgrade, runs `view:cache`, which throws
 * when a configured view path is missing. The app has no views of its own, so the directory is in
 * the repository only through its placeholder file.
 */
class ViewPathsExistTest extends TestCase
{
    public function test_every_configured_view_path_exists(): void
    {
        $paths = config('view.paths');

        $this->assertNotEmpty($paths);
        foreach ($paths as $path) {
            $this->assertDirectoryExists($path);
        }
    }
}
