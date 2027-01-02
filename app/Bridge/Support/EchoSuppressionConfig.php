<?php

namespace App\Bridge\Support;

use App\Bridge\Exceptions\ConfigException;

/**
 * The echo_suppression section of a per-agent config. treat_as_echo /
 * treat_as_signal match friendly names (via the registry); treat_as_echo_ids
 * match raw provider ids directly (the load-bearing loop-safety net that
 * works even with no registry).
 *
 * A key of the wrong shape is refused, never read as empty: an empty treat_as_signal
 * lets the events of every sender through ({@see SignalAllowlist}).
 */
final class EchoSuppressionConfig
{
    /**
     * @param  list<string>  $treatAsEcho
     * @param  list<string>  $treatAsSignal
     * @param  list<string>  $treatAsEchoIds
     */
    public function __construct(
        public readonly array $treatAsEcho = [],
        public readonly array $treatAsSignal = [],
        public readonly array $treatAsEchoIds = [],
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            treatAsEcho: self::names($data, 'treat_as_echo'),
            treatAsSignal: self::names($data, 'treat_as_signal'),
            treatAsEchoIds: self::names($data, 'treat_as_echo_ids'),
        );
    }

    /**
     * A number is accepted beside a string: YAML reads an unquoted id as one.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private static function names(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (! is_array($value) || ! array_is_list($value)) {
            throw new ConfigException("echo_suppression.{$key} must be a list");
        }
        foreach ($value as $entry) {
            if (! is_string($entry) && ! is_int($entry)) {
                throw new ConfigException("echo_suppression.{$key} entries must be names or ids");
            }
        }

        return array_map(strval(...), $value);
    }
}
