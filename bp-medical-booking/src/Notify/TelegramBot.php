<?php
declare(strict_types=1);

namespace BPMedical\Booking\Notify;

use BPMedical\Booking\Booking\Logger;
use BPMedical\Booking\Calendar\HttpTransport;
use BPMedical\Booking\Core\BookingStatus;
use BPMedical\Booking\Core\Tz;

/**
 * Кнопки «Підтвердити» / «Скасувати» під повідомленням про заявку в Telegram.
 * Натискання приходить на webhook (callback_query), статус змінюється тим самим
 * BookingService::changeStatus, що й в адмінці: оновлюється подія в календарі,
 * а при підтвердженні пацієнту йде SMS (один раз на заявку).
 *
 * Доступ: лише з чатів telegram_chat_id і, якщо задано, лише користувачам telegram_admin_ids.
 */
final class TelegramBot
{
    private string $token;
    /** @var string[] */
    private array $chatIds;
    /** @var string[] */
    private array $adminIds;
    private HttpTransport $http;
    private Logger $log;
    /** @var callable(string): ?array */
    private $findByLead;
    /** @var callable(int, string): array */
    private $changeStatus;
    /** @var callable(array): array */
    private $payload;
    /** @var callable(): int */
    private $now;

    /**
     * @param string[] $chatIds
     * @param string[] $adminIds
     * @param callable(string): ?array $findByLead
     * @param callable(int, string): array $changeStatus
     * @param callable(array): array $payload BookingService::notifyPayload
     * @param callable(): int $now
     */
    public function __construct(
        string $token,
        array $chatIds,
        array $adminIds,
        HttpTransport $http,
        Logger $log,
        callable $findByLead,
        callable $changeStatus,
        callable $payload,
        callable $now
    ) {
        $this->token = $token;
        $this->chatIds = array_map('strval', $chatIds);
        $this->adminIds = array_map('strval', $adminIds);
        $this->http = $http;
        $this->log = $log;
        $this->findByLead = $findByLead;
        $this->changeStatus = $changeStatus;
        $this->payload = $payload;
        $this->now = $now;
    }

    /** Секрет для заголовка X-Telegram-Bot-Api-Secret-Token (1–256 символів A-Za-z0-9_-). */
    public static function webhookSecret(string $token, string $salt): string
    {
        return substr(hash_hmac('sha256', 'bpmb-telegram-webhook', $token . '|' . $salt), 0, 48);
    }

    /**
     * Обробляє update від Telegram. Повертає короткий результат (для логів і тестів).
     *
     * @param array<string, mixed> $update
     */
    public function handle(array $update): string
    {
        $q = $update['callback_query'] ?? null;
        if (!is_array($q)) {
            return 'ignored';
        }
        $queryId = (string) ($q['id'] ?? '');
        $chatId = (string) ($q['message']['chat']['id'] ?? '');
        $messageId = (int) ($q['message']['message_id'] ?? 0);
        $userId = (string) ($q['from']['id'] ?? '');
        $who = trim((string) ($q['from']['first_name'] ?? '') . ' ' . (string) ($q['from']['last_name'] ?? ''));
        if ($who === '') {
            $who = (string) ($q['from']['username'] ?? $userId);
        }

        if (!in_array($chatId, $this->chatIds, true) || ($this->adminIds && !in_array($userId, $this->adminIds, true))) {
            $this->answer($queryId, 'Немає доступу до керування заявками.', true);
            $this->log->info('telegram action denied', ['chat' => $chatId, 'user' => $userId]);
            return 'denied';
        }
        if (!preg_match('/^(c|x|xx|k):(BP-[0-9A-Z]{8})$/', (string) ($q['data'] ?? ''), $m)) {
            $this->answer($queryId, '');
            return 'bad-data';
        }
        [, $action, $lead] = $m;
        $b = ($this->findByLead)($lead);
        if ($b === null) {
            $this->answer($queryId, 'Заявку не знайдено', true);
            return 'not-found';
        }
        $status = (string) $b['status'];

        if ($action === 'x' || $action === 'k') {
            // Скасування в два кроки, щоб не скасувати випадковим дотиком.
            $askCancel = $action === 'x' && in_array($status, BookingStatus::ACTIVE, true);
            $this->editKeyboard($chatId, $messageId, TelegramNotifier::keyboard($lead, $status, $askCancel));
            $this->answer($queryId, $askCancel ? 'Підтвердіть скасування' : '');
            return $askCancel ? 'ask-cancel' : 'back';
        }

        $target = $action === 'c' ? BookingStatus::CONFIRMED : BookingStatus::CANCELLED;
        if ($status === $target || ($target === BookingStatus::CONFIRMED && $status !== BookingStatus::PENDING)
            || ($target === BookingStatus::CANCELLED && !in_array($status, BookingStatus::ACTIVE, true))) {
            // Уже змінено (наприклад, в адмінці або іншим адміністратором): лише оновлюємо повідомлення.
            $this->editMessage($chatId, $messageId, $b, null);
            $this->answer($queryId, 'Статус уже: ' . (BookingStatus::LABELS[$status] ?? $status), true);
            return 'unchanged';
        }

        try {
            $row = ($this->changeStatus)((int) $b['id'], $target);
        } catch (\Throwable $e) {
            $this->log->error('telegram status change failed', ['lead' => $lead, 'error' => $e->getMessage()]);
            $this->answer($queryId, 'Помилка: ' . mb_substr($e->getMessage(), 0, 150), true);
            return 'error';
        }
        $this->log->info('telegram status change', ['lead' => $lead, 'status' => $target, 'user' => $userId]);
        $this->editMessage($chatId, $messageId, $row, $who);

        $note = $target === BookingStatus::CONFIRMED ? 'Підтверджено' : 'Скасовано';
        if ($target === BookingStatus::CONFIRMED && !empty($row['sms_status'])) {
            $note .= '. SMS: ' . $row['sms_status'];
        }
        $this->answer($queryId, $note, strpos($note, 'помилка') !== false);
        return $target;
    }

    /** @param array<string, mixed> $b */
    private function editMessage(string $chatId, int $messageId, array $b, ?string $who): void
    {
        if ($messageId <= 0) {
            return;
        }
        $msg = ($this->payload)($b);
        if ($who !== null) {
            $msg['lines'][] = '👤 ' . $who . ', ' . Tz::local(($this->now)())->format('d.m H:i');
        }
        $this->call('editMessageText', [
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => TelegramNotifier::format($msg),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
            'reply_markup' => TelegramNotifier::keyboard((string) $b['lead_id'], (string) $b['status']),
        ]);
    }

    /** @param array<string, mixed> $keyboard */
    private function editKeyboard(string $chatId, int $messageId, array $keyboard): void
    {
        if ($messageId > 0) {
            $this->call('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $messageId, 'reply_markup' => $keyboard]);
        }
    }

    private function answer(string $queryId, string $text, bool $alert = false): void
    {
        if ($queryId !== '') {
            $this->call('answerCallbackQuery', ['callback_query_id' => $queryId, 'text' => $text, 'show_alert' => $alert]);
        }
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function call(string $method, array $params): array
    {
        try {
            $res = $this->http->request('POST', 'https://api.telegram.org/bot' . $this->token . '/' . $method, ['Content-Type' => 'application/json'], (string) json_encode($params, JSON_UNESCAPED_UNICODE), 10);
        } catch (\Throwable $e) {
            $this->log->error('telegram ' . $method . ' failed', ['error' => $e->getMessage()]);
            return ['ok' => false, 'description' => $e->getMessage()];
        }
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            $data = ['ok' => false, 'description' => 'HTTP ' . $res['status']];
        }
        if (empty($data['ok']) && $method !== 'answerCallbackQuery') {
            $this->log->error('telegram ' . $method . ' error', ['error' => (string) ($data['description'] ?? '')]);
        }
        return $data;
    }

    /** Реєструє webhook для кнопок (лише callback_query, щоб бот не отримував повідомлення чату). @return array<string, mixed> */
    public function setWebhook(string $url, string $secret): array
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['callback_query'],
            'drop_pending_updates' => true,
        ]);
    }
}
