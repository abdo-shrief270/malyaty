<?php

namespace App\Modules\Assistant\Tools;

use App\Modules\Assistant\Models\Photo;
use App\Modules\Assistant\Support\Card;
use App\Modules\Assistant\Support\InnerApi;
use App\Modules\Assistant\Support\PhotoFile;
use App\Modules\Assistant\Support\Refusal;
use App\Modules\Assistant\Support\ToolInput;

/**
 * Attaches the photo a card was made from to the transaction it makes. Claude only says that it belongs there
 * (`attach_photo`). Which photo that is, is written into the input by AnswerMessage, never by Claude.
 */
final class ReceiptPhoto
{
    /** The message with the photo, in the input of an action. */
    public const string MESSAGE = 'photo_message_id';

    /** @return array<string, mixed> the `attach_photo` field of a tool */
    public static function field(): array
    {
        return ['type' => 'boolean', 'description' => 'True when this comes from the photo the user sent: it is attached to what is saved. Only the last photo of the chat can be.'];
    }

    /**
     * What is saved matters more than its photo. So when the photo is gone, or there is no room for it, the card says so and
     * the rest is done all the same.
     *
     * @throws Refusal
     */
    public static function attach(Card $card, ToolInput $input, InnerApi $api, ?string $transactionId): Card
    {
        $messageId = $input->text(self::MESSAGE);
        if ($messageId === null || $transactionId === null) {
            return $card;
        }
        $photo = Photo::query()->find($messageId);

        return $card->row('photo', $photo === null ? 'gone' : self::upload($photo, $api, $transactionId), 'choice');
    }

    /** @return string how it went, a key of `choices.photo` in lang/<locale>/cards.php */
    private static function upload(Photo $photo, InnerApi $api, string $transactionId): string
    {
        try {
            // The file goes again when this is rolled back: see AddAttachment.
            $api->upload('attachments', ['attachable_type' => 'transaction', 'attachable_id' => $transactionId, 'kind' => 'receipt'], $photo->bytes, 'receipt.jpg', PhotoFile::MIME);

            return 'attached';
        } catch (Refusal $e) {
            return match ($e->error['code'] ?? null) {
                'quota_exceeded' => 'no_room',
                'forbidden' => 'not_allowed',
                default => throw $e,
            };
        }
    }
}
