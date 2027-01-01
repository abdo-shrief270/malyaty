<?php

namespace App\Modules\Notifications\Console;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

/** Prints a new pair of keys for push to browsers. It stores nothing: they belong into the environment of the server. */
final class GenerateKeysCommand extends Command
{
    protected $signature = 'notifications:keys';

    protected $description = 'Print a new pair of keys for push to browsers';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line('WEB_PUSH_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('WEB_PUSH_PRIVATE_KEY='.$keys['privateKey']);
        $this->newLine();
        $this->components->warn('Set them once. With a new pair every browser has to ask for push again.');

        return self::SUCCESS;
    }
}
