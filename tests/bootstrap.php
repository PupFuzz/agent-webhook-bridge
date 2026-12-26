<?php

require __DIR__.'/../vendor/autoload.php';

// A ParaTest process on a database server works in a database of its own, `<DB_DATABASE>_test_<n>`:
// `RefreshDatabase` drops every table of the one it is given. SQLite `:memory:` is already private to
// its process. Laravel's own per-process databases are not used: they reach only a class with a
// database trait, so every other class would share one database with the other processes, and so
// would every `artisan` that inherits a test's environment and reads DB_DATABASE from it.
(static function (): void {
    $token = getenv('TEST_TOKEN');
    if ($token === false || getenv('DB_CONNECTION') === 'sqlite') {
        return;
    }

    $database = (string) getenv('DB_DATABASE');
    $suffix = "_test_{$token}";
    if (str_ends_with($database, $suffix)) {
        return; // A test that PHPUnit runs in a process of its own: it inherited the name.
    }

    $database .= $suffix;
    (new PDO(
        sprintf('mysql:host=%s;port=%s', getenv('DB_HOST'), getenv('DB_PORT')),
        (string) getenv('DB_USERNAME'),
        (string) getenv('DB_PASSWORD'),
    ))->exec("CREATE DATABASE IF NOT EXISTS `{$database}`");

    // All three: `env()` reads $_SERVER first, a child process inherits only putenv().
    $_SERVER['DB_DATABASE'] = $_ENV['DB_DATABASE'] = $database;
    putenv("DB_DATABASE={$database}");
})();
