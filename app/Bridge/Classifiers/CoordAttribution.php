<?php

namespace App\Bridge\Classifiers;

use App\Bridge\Dispatch\Actor;
use App\Bridge\Support\ClassifierConfig;

/**
 * Who acted in a coordination event, and whose subject it is: two facts, never one (DL-252).
 * Agents can share one GitHub account, and then only the event's own content can name the actor.
 *
 * The dispatcher drops an event whose `$actor` is the serving agent. So it is null when nothing
 * shows who acted, and the thread author must never stand in for it (DL-253).
 */
final class CoordAttribution
{
    public const RESOLVED = 'resolved';

    /** The action could have named its actor, and nothing did. */
    public const UNRESOLVED = 'unresolved';

    /** Nothing in this kind of event can name its actor. */
    public const UNATTRIBUTABLE = 'unattributable';

    /** @param  ?Actor  $actor  null too when the account already names the actor */
    private function __construct(
        public readonly ?Actor $actor,
        public readonly ?string $threadAuthor,
        public readonly string $state,
    ) {}

    /**
     * A `from:` label or a body is evidence of the actor only on the action that made it.
     *
     * @param  list<string>  $labels  lowercased
     */
    public static function of(Actor $sender, string $scopeId, array $labels, string $body, bool $isComment, bool $actorWroteBody, ClassifierConfig $cfg): self
    {
        $fromLabel = self::fromLabel($labels);
        $fromBody = self::fromBodyLine($body);
        $evidence = $actorWroteBody ? (($isComment ? null : $fromLabel) ?? $fromBody) : null;
        $name = $sender->name === null ? self::scopeAuthor($cfg, $scopeId) ?? $evidence : null;

        return new self(
            actor: $name === null ? null : new Actor(id: $sender->id, name: $name, isKnownAgent: true),
            threadAuthor: $fromLabel ?? ($isComment ? null : $fromBody),
            state: match (true) {
                ($name ?? $sender->name) !== null => self::RESOLVED,
                $actorWroteBody => self::UNRESOLVED,
                default => self::UNATTRIBUTABLE,
            },
        );
    }

    public static function scopeAuthor(ClassifierConfig $cfg, string $scopeId): ?string
    {
        return $cfg->scopeAuthorMap[strtolower($scopeId)] ?? null;
    }

    /** @param  list<string>  $labels */
    private static function fromLabel(array $labels): ?string
    {
        foreach ($labels as $label) {
            if (str_starts_with($label, 'from:')) {
                $name = substr($label, 5);

                return $name === '' ? null : $name;
            }
        }

        return null;
    }

    private static function fromBodyLine(string $body): ?string
    {
        return preg_match('/^\s*FROM:\s*(\S+)/mi', $body, $m) === 1 ? strtolower($m[1]) : null;
    }
}
