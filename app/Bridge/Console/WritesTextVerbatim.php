<?php

namespace App\Bridge\Console;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `line()`, and so `info()`, `warn()`, `error()` and `comment()`, with the text escaped for Symfony's
 * tag formatter.
 *
 * The text of a bridge command carries card titles, comments and API answers. The formatter reads
 * angle brackets in it as style tags: it throws on a colour it does not know, removes a style tag it
 * does know, and drops the backslash before an escaped bracket, which breaks a JSON document.
 *
 * So a caller must not escape the text itself: the second set of backslashes would be printed.
 * `table()` is not covered, and a foreign cell there needs `OutputFormatter::escape()`.
 */
trait WritesTextVerbatim
{
    /**
     * @param  string  $string
     * @param  string|null  $style
     * @param  'v'|'vv'|'vvv'|'quiet'|'normal'|OutputInterface::VERBOSITY_*|null  $verbosity
     * @return void
     */
    public function line($string, $style = null, $verbosity = null)
    {
        $text = OutputFormatter::escape($string);
        /** @var OutputInterface::VERBOSITY_* $level */
        $level = $this->parseVerbosity($verbosity);

        $this->output->writeln($style ? "<{$style}>{$text}</{$style}>" : $text, $level);
    }
}
