<?php

namespace App\Bridge\Support;

/**
 * What this process can establish about a secret file without reading its content
 * ({@see SecretFile::state()}). A blank file is `Usable`: only a read finds that.
 */
enum SecretFileState
{
    /** No regular file at the path, and this process could have seen one. */
    case Missing;

    /** A directory above the path denies this process traversal, so absence is not established. */
    case NotVisible;

    /** Group/world-accessible: every bridge reader refuses it. */
    case Insecure;

    /** Present with safe perms, and this process cannot open it. Another OS user may. */
    case Unreadable;

    case Usable;
}
