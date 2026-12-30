<?php

namespace App\Bridge\Exceptions;

/**
 * No setting says where the bridge keeps its state: `bridge.state_dir` and the `bridge.config_dir`
 * it defaults to are both unset. A type of its own so that `bridge:check` can report this one state
 * without catching any other config fault; every other caller treats it as the
 * {@see ConfigException} it is.
 */
final class StateDirNotConfiguredException extends ConfigException {}
