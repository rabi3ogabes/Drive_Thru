<?php

declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Domain\Messaging\Data\Message;
use App\Domain\Messaging\Models\MessageDelivery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Meta often accepts a login code and only reports afterwards that it could
 * not be delivered (no WhatsApp on that number, for example). The same code
 * then goes out once through the next channel, while it is still valid.
 *
 * The text is kept encrypted, only for login codes and only for as long as
 * the code itself lives; it is removed as soon as it is used or delivered.
 */
final class LateFallback
{
    public const MINUTES = 5;

    public function __construct(private readonly Messenger $messenger) {}

    public static function remember(Message $message, MessageDelivery $delivery): void
    {
        if (! $message->isOtp()) {
            return;
        }

        Cache::put(self::key($delivery), Crypt::encryptString((string) json_encode([
            'phone' => $message->phone, 'text' => $message->text, 'parameters' => $message->parameters, 'locale' => $message->locale,
            'button' => $message->buttonParameter, 'until' => now()->addMinutes(self::MINUTES)->getTimestamp(),
        ])), now()->addMinutes(self::MINUTES));
    }

    /** Called after a provider report has been applied to the delivery. */
    public function reported(MessageDelivery $delivery): void
    {
        if ($delivery->purpose !== Message::OTP || ! in_array($delivery->status, [MessageDelivery::DELIVERED, MessageDelivery::READ, MessageDelivery::FAILED], true)) {
            return;
        }

        $kept = Cache::pull(self::key($delivery)); // gone after the first report: a repeated one never sends twice

        if (! is_string($kept) || $delivery->status !== MessageDelivery::FAILED) {
            return;
        }

        $order = $this->messenger->order();
        $at = array_search($delivery->channel, $order, true);
        $next = $at === false ? [] : array_slice($order, $at + 1);
        $data = json_decode(Crypt::decryptString($kept), true);

        if ($next === [] || ! is_array($data) || $data['until'] <= now()->getTimestamp()) {
            return;
        }

        $this->messenger->send(new Message(
            phone: $data['phone'],
            purpose: Message::OTP,
            text: $data['text'],
            parameters: $data['parameters'],
            locale: $data['locale'],
            restaurantId: $delivery->restaurant_id,
            buttonParameter: $data['button'],
            channels: $next,
        ));
    }

    private static function key(MessageDelivery $delivery): string
    {
        return 'messaging:late-fallback:'.$delivery->id;
    }
}
