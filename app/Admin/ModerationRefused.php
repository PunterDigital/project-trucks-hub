<?php

namespace App\Admin;

use RuntimeException;

/**
 * A staff action that doesn't apply any more, or never may (#7424). The message is written for
 * staff and shown to them; every other error goes to the exception handler instead.
 */
class ModerationRefused extends RuntimeException {}
