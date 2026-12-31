<?php

namespace App\Jobs;

use RuntimeException;

/** No connection to Discord (#7439). It replaces the HTTP client's error, which names the full webhook URL. */
class DiscordUnreachable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Could not reach Discord');
    }
}
