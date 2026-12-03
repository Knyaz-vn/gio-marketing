<?php
declare(strict_types=1);

namespace BPMedical\Booking\Tests\Unit;

use BPMedical\Booking\Booking\Logger;
use BPMedical\Booking\Calendar\HttpTransport;
use BPMedical\Booking\Core\BookingStatus;
use BPMedical\Booking\Notify\TelegramBot;
use BPMedical\Booking\Notify\TelegramNotifier;
use PHPUnit\Framework\TestCase;

final class TelegramBotTest extends TestCase
{
    /** @var list<array{method:string, params:array<string,mixed>}> */
    private array $calls = [];
    /** @var array<string, array<string, mixed>> */
    private array $bookings = [];
    /** @var list<array{0:int,1:string}> */
    private array $changes = [];

    protected function setUp(): void
    {
        $this->calls = [];
        $this->changes = [];
        $this->bookings = ['BP-ABCD1234' => ['id' => 7, 'lead_id' => 'BP-ABCD1234', 'status' => BookingStatus::PENDING]];
    }

    private function bot(array $admins = []): TelegramBot
    {
        $calls = &$this->calls;
        $http = new class ($calls) implements HttpTransport {
            private $calls;

            public function __construct(array &$calls)
            {
                $this->calls = &$calls;
            }

            public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 15): array
            {
                $this->calls[] = ['method' => substr($url, strrpos($url, '/') + 1), 'params' => json_decode((string) $body, true)];
                return ['status' => 200, 'body' => '{"ok":true}'];
            }
        };
        return new TelegramBot(
            'TOKEN',
            ['-100500'],
            $admins,
            $http,
            new Logger(static function (): void {}),
            fn(string $lead) => $this->bookings[$lead] ?? null,
            function (int $id, string $status): array {
                $this->changes[] = [$id, $status];
                $b = $this->bookings['BP-ABCD1234'];
                $b['status'] = $status;
                if ($status === BookingStatus::CONFIRMED) {
                    $b['sms_status'] = 'надіслано #1';
                }
                return $this->bookings['BP-ABCD1234'] = $b;
            },
            static fn(array $b) => ['title' => 'Заявка ' . $b['lead_id'], 'lines' => ['Статус: ' . $b['status']]],
            static fn() => 1764756000
        );
    }

    private static function update(string $data, string $chat = '-100500', int $user = 42): array
    {
        return ['callback_query' => [
            'id' => 'q1',
            'from' => ['id' => $user, 'first_name' => 'Оксана'],
            'message' => ['message_id' => 99, 'chat' => ['id' => (int) $chat]],
            'data' => $data,
        ]];
    }

    /** @return list<string> */
    private function methods(): array
    {
        return array_column($this->calls, 'method');
    }

    public function testNewBookingMessageHasConfirmAndCancelButtons(): void
    {
        $kb = TelegramNotifier::keyboard('BP-ABCD1234', BookingStatus::PENDING);
        self::assertSame(['c:BP-ABCD1234', 'x:BP-ABCD1234'], array_column($kb['inline_keyboard'][0], 'callback_data'));
        self::assertSame(['x:BP-ABCD1234'], array_column(TelegramNotifier::keyboard('BP-ABCD1234', BookingStatus::CONFIRMED)['inline_keyboard'][0], 'callback_data'));
        self::assertSame([], TelegramNotifier::keyboard('BP-ABCD1234', BookingStatus::CANCELLED)['inline_keyboard']);
    }

    public function testConfirmChangesStatusEditsMessageAndReportsSms(): void
    {
        self::assertSame(BookingStatus::CONFIRMED, $this->bot()->handle(self::update('c:BP-ABCD1234')));
        self::assertSame([[7, BookingStatus::CONFIRMED]], $this->changes);
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->methods());
        $edit = $this->calls[0]['params'];
        self::assertStringContainsString('Оксана', $edit['text']);
        self::assertSame(['x:BP-ABCD1234'], array_column($edit['reply_markup']['inline_keyboard'][0], 'callback_data'), 'лишається лише «Скасувати»');
        self::assertStringContainsString('SMS: надіслано', $this->calls[1]['params']['text']);
    }

    public function testCancelNeedsSecondTap(): void
    {
        $bot = $this->bot();
        self::assertSame('ask-cancel', $bot->handle(self::update('x:BP-ABCD1234')));
        self::assertSame([], $this->changes, 'перший дотик нічого не скасовує');
        self::assertSame('editMessageReplyMarkup', $this->calls[0]['method']);
        self::assertSame(['xx:BP-ABCD1234', 'k:BP-ABCD1234'], array_column($this->calls[0]['params']['reply_markup']['inline_keyboard'][0], 'callback_data'));

        self::assertSame('back', $bot->handle(self::update('k:BP-ABCD1234')));
        self::assertSame([], $this->changes);

        self::assertSame(BookingStatus::CANCELLED, $bot->handle(self::update('xx:BP-ABCD1234')));
        self::assertSame([[7, BookingStatus::CANCELLED]], $this->changes);
    }

    public function testRepeatedConfirmDoesNotChangeStatusAgain(): void
    {
        $this->bookings['BP-ABCD1234']['status'] = BookingStatus::CONFIRMED;
        self::assertSame('unchanged', $this->bot()->handle(self::update('c:BP-ABCD1234')));
        self::assertSame([], $this->changes, 'SMS не надсилається вдруге');
    }

    public function testForeignChatAndNonAdminAreDenied(): void
    {
        self::assertSame('denied', $this->bot()->handle(self::update('c:BP-ABCD1234', '-999')));
        self::assertSame('denied', $this->bot(['1', '2'])->handle(self::update('c:BP-ABCD1234', '-100500', 42)));
        self::assertSame(BookingStatus::CONFIRMED, $this->bot(['42'])->handle(self::update('c:BP-ABCD1234', '-100500', 42)));
        self::assertSame([[7, BookingStatus::CONFIRMED]], $this->changes);
    }

    public function testBadDataAndUnknownLead(): void
    {
        self::assertSame('bad-data', $this->bot()->handle(self::update('c:anything; DROP')));
        self::assertSame('not-found', $this->bot()->handle(self::update('c:BP-ZZZZ9999')));
        self::assertSame('ignored', $this->bot()->handle(['message' => ['text' => 'hi']]));
        self::assertSame([], $this->changes);
    }

    public function testWebhookSecretIsStableAndTelegramSafe(): void
    {
        $a = TelegramBot::webhookSecret('T', 'salt');
        self::assertSame($a, TelegramBot::webhookSecret('T', 'salt'));
        self::assertNotSame($a, TelegramBot::webhookSecret('T2', 'salt'));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,256}$/', $a);
    }
}
