<?php

namespace App\Modules\Notifications\Push;

/** What reaches a device. It shows on a locked screen, so no amount is ever in it. */
final readonly class PushMessage
{
    /**
     * @param  string  $id  the notification's; a second message with it takes the place of the first
     * @param  string|null  $workspaceId  null for the try from the settings, which is about none
     * @param  array{kind: string, id: string}|null  $target
     */
    public function __construct(
        public string $id,
        public ?string $workspaceId,
        public string $title,
        public ?string $body,
        public string $language,
        public ?array $target,
    ) {}
}
