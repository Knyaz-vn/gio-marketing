<?php
declare(strict_types=1);

namespace BPMedical\Booking\Notify;

use BPMedical\Booking\Booking\Notifier;
use BPMedical\Booking\Calendar\HttpTransport;
use BPMedical\Booking\Core\BookingStatus;

final class TelegramNotifier implements Notifier
{
    private string $token;
    /** @var string[] */
    private array $chatIds;
    private HttpTransport $http;

    /** @param string[] $chatIds */
    public function __construct(string $token, array $chatIds, HttpTransport $http)
    {
        $this->token = $token;
        $this->chatIds = $chatIds;
        $this->http = $http;
    }

    public function send(array $message): void
    {
        $payload = [
            'text' => self::format($message),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ];
        if (($message['type'] ?? '') === 'booking' && !empty($message['lead_id'])) {
            $payload['reply_markup'] = self::keyboard((string) $message['lead_id'], (string) ($message['status'] ?? BookingStatus::PENDING));
        }
        foreach ($this->chatIds as $chat) {
            $res = $this->http->request('POST', 'https://api.telegram.org/bot' . $this->token . '/sendMessage', ['Content-Type' => 'application/json'], (string) json_encode(
                ['chat_id' => $chat] + $payload,
                JSON_UNESCAPED_UNICODE
            ), 10);
            if ($res['status'] !== 200) {
                throw new \RuntimeException('Telegram HTTP ' . $res['status']);
            }
        }
    }

    /** @param array<string, mixed> $message */
    public static function format(array $message): string
    {
        return '<b>' . self::esc((string) $message['title']) . "</b>\n" . implode("\n", array_map([self::class, 'esc'], (array) $message['lines']));
    }

    /**
     * Кнопки під повідомленням про заявку. callback_data: "<дія>:<lead_id>" (до 64 байт).
     * c = підтвердити, x = скасувати (просить підтвердження), xx = так, скасувати, k = назад.
     *
     * @return array{inline_keyboard: list<list<array{text:string, callback_data:string}>>}
     */
    public static function keyboard(string $leadId, string $status, bool $askCancel = false): array
    {
        if ($askCancel) {
            return ['inline_keyboard' => [[
                ['text' => '❌ Так, скасувати запис', 'callback_data' => 'xx:' . $leadId],
                ['text' => '↩ Ні', 'callback_data' => 'k:' . $leadId],
            ]]];
        }
        $row = [];
        if ($status === BookingStatus::PENDING) {
            $row[] = ['text' => '✅ Підтвердити', 'callback_data' => 'c:' . $leadId];
        }
        if (in_array($status, BookingStatus::ACTIVE, true)) {
            $row[] = ['text' => '❌ Скасувати', 'callback_data' => 'x:' . $leadId];
        }
        return ['inline_keyboard' => $row ? [$row] : []];
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_NOQUOTES, 'UTF-8');
    }
}
