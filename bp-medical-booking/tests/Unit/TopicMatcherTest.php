<?php
declare(strict_types=1);

namespace BPMedical\Booking\Tests\Unit;

use BPMedical\Booking\Core\TopicMatcher;
use PHPUnit\Framework\TestCase;

final class TopicMatcherTest extends TestCase
{
    private static function specs(): array
    {
        return array_map(static fn($s) => ['id' => $s['id']], json_decode((string) file_get_contents(__DIR__ . '/../../data/specialties.json'), true));
    }

    /** @dataProvider titles */
    public function testTitleToSpecialty(string $title, string $expected): void
    {
        self::assertSame($expected, TopicMatcher::specialtyFor($title, self::specs()));
    }

    public static function titles(): array
    {
        return [
            ['Гінекологічний чек-ап у Вінниці: турбота про жіноче здоров’я з BP Medical', 'ginekolog'],
            ['Збільшення грудей у Вінниці', 'plastichniy-hirurg'],
            ['Мамолог у Вінниці', 'mamolog'],
            ['Лікування циститу', 'urolog'],
            ['Зайва вага (ожиріння)', 'endokrinolog'],
            ['Видалення родимок: коли звертатися до онкодерматолога', 'onkodermatolog'],
            ['Псоріаз: причини та лікування', 'dermatovenerolog'],
            ['Хіміотерапія в BP Medical', 'himioterapevt'],
            ['Геморой: сучасні методи лікування', 'proktolog'],
            ['ГІНЕКОЛОГ', 'ginekolog'],
            ['Новини клініки', ''],
            ['Ціни на послуги', ''],
            ['Карантин', ''],
            ['Рак шийки матки: профілактика', 'onkolog'],
            ['Тиск і серце', 'kardiolog'],
            ['Турбота про жіноче здоров’я', 'ginekolog'],
            ['Біль у колінному суглобі', 'travmatolog-ortoped'], // «рак» лише як окреме слово
        ];
    }

    public function testUnknownSpecialtyInCatalogIsSkipped(): void
    {
        self::assertSame('', TopicMatcher::specialtyFor('Кардіолог у Вінниці', [['id' => 'ginekolog']]));
    }
}
