<?php

namespace App\Modules\Notifications\Push;

use RuntimeException;

/** The push service says that the address is no more, or it is none that we send to. */
final class DeviceGone extends RuntimeException {}
