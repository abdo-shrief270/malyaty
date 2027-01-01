<?php

namespace App\Modules\Notifications\Push;

use RuntimeException;

/** A push service did not take a message and may take it later. It never repeats the address or the message: it ends in the log. */
final class PushFailed extends RuntimeException {}
