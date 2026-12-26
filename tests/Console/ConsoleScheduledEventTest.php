<?php

namespace Illuminate\Tests\Console;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Foundation\Application as ApplicationContract;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Tests\Console\Fixtures\FakeEventMutex;
use JMac\Testing\Double;
use JMac\Testing\Integrations\PHPUnit\VerifiesDoubles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsoleScheduledEventTest extends TestCase
{
    use VerifiesDoubles;

    /**
     * The default configuration timezone.
     *
     * @var string
     */
    private $defaultTimezone;

    protected function setUp(): void
    {
        $this->defaultTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
    }

    public function testBasicCronCompilation()
    {
        $appDouble = Double::for(ApplicationContract::class, override: true);
        $appDouble->expects('isDownForMaintenance')->times(3)->returns(false);
        $appDouble->expects('environment')->times(3)->returns('production');
        $appDouble->allows('call')->resolves(fn ($callback) => $callback());
        $app = $appDouble->instance();

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertTrue($event->isDue($app));
        $this->assertTrue($event->skip(function (): bool {
            return true;
        })->isDue($app));
        $this->assertFalse($event->skip(function (): bool {
            return true;
        })->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->environments('local')->isDue($app));

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->when(function (): bool {
            return false;
        })->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('* * * * *', $event->getExpression());
        $this->assertFalse($event->when(false)->filtersPass($app));

        // chained rules should be commutative
        $eventA = new Event(new FakeEventMutex, 'php foo');
        $eventB = new Event(new FakeEventMutex, 'php foo');
        $this->assertEquals(
            $eventA->daily()->hourly()->getExpression(),
            $eventB->hourly()->daily()->getExpression());

        $eventA = new Event(new FakeEventMutex, 'php foo');
        $eventB = new Event(new FakeEventMutex, 'php foo');
        $this->assertEquals(
            $eventA->weekdays()->hourly()->getExpression(),
            $eventB->hourly()->weekdays()->getExpression());
    }

    public function testEventIsDueCheck()
    {
        $appDouble = Double::for(ApplicationContract::class, override: true);
        $appDouble->expects('isDownForMaintenance')->times(2)->returns(false);
        $appDouble->expects('environment')->times(2)->returns('production');
        $app = $appDouble->instance();
        Carbon::setTestNow(Carbon::create(2015, 1, 1, 0, 0, 0));

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('* * * * 4', $event->thursdays()->getExpression());
        $this->assertTrue($event->isDue($app));

        $event = new Event(new FakeEventMutex, 'php foo');
        $this->assertSame('0 19 * * 3', $event->wednesdays()->at('19:00')->timezone('EST')->getExpression());
        $this->assertTrue($event->isDue($app));
    }

    #[DataProvider('applicationClockChangeProvider')]
    public function testEventInAnotherTimezoneIsNotAffectedByApplicationClockChanges($appTimezone, $eventTimezone, $date, $time)
    {
        date_default_timezone_set($appTimezone);

        $appDouble = Double::for(ApplicationContract::class, override: true);
        $appDouble->allows('isDownForMaintenance')->returns(false);
        $appDouble->allows('environment')->returns('production');
        $app = $appDouble->instance();

        $event = (new Event(new FakeEventMutex, 'php foo', $eventTimezone))->dailyAt($time);

        $dueAt = [];
        $now = Carbon::parse($date, $eventTimezone);

        for ($i = 0; $i < 48; $i++) {
            Date::use(fn () => Carbon::createFromTimestamp($now->getTimestamp(), $appTimezone));

            if ($event->isDue($app)) {
                $dueAt[] = $now->format('H:i');
            }

            $now = $now->copy()->addMinutes(30);
        }

        $this->assertSame([$time], $dueAt);
    }

    public static function applicationClockChangeProvider(): array
    {
        return [
            // Clocks go forward in the application's timezone...
            ['America/New_York', 'UTC', '2026-03-08', '02:30'],
            ['America/New_York', 'UTC', '2026-03-08', '03:30'],
            ['Europe/London', 'UTC', '2026-03-29', '01:30'],
            ['Europe/Berlin', 'Asia/Riyadh', '2026-03-29', '02:30'],

            // Clocks go back in the application's timezone...
            ['Europe/London', 'UTC', '2026-10-25', '02:30'],
            ['Europe/Berlin', 'UTC', '2026-10-25', '03:30'],

            // Ordinary days...
            ['America/New_York', 'UTC', '2026-06-15', '02:30'],
            ['UTC', 'America/New_York', '2026-06-15', '02:30'],
        ];
    }

    public function testTimeBetweenChecks()
    {
        $app = new Application;

        Carbon::setTestNow(Carbon::today()->addHours(9));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->between('8:00', '10:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->between('9:00', '9:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->between('23:00', '10:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->between('8:00', '6:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->between('10:00', '11:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->between('10:00', '8:00')->filtersPass($app));
    }

    public function testTimeBetweenChecksTimezoneCallOrder()
    {
        $app = new Application;

        Carbon::setTestNow(Carbon::parse('2024-07-01 09:00:00', 'UTC'));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->timezone('Europe/Rome')->between('10:00', '12:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->between('10:00', '12:00')->timezone('Europe/Rome')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->timezone('Europe/Rome')->unlessBetween('10:00', '12:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('10:00', '12:00')->timezone('Europe/Rome')->filtersPass($app));
    }

    public function testTimeUnlessBetweenChecks()
    {
        $app = new Application;

        Carbon::setTestNow(Carbon::today()->addHours(9));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('8:00', '10:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('9:00', '9:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('23:00', '10:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertFalse($event->unlessBetween('8:00', '6:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->unlessBetween('10:00', '11:00')->filtersPass($app));

        $event = new Event(new FakeEventMutex, 'php foo', 'UTC');
        $this->assertTrue($event->unlessBetween('10:00', '8:00')->filtersPass($app));
    }

    public function testEnvironmentsWithEnums()
    {
        $event = new Event(new FakeEventMutex, 'php foo');

        $event->environments(ScheduledEventTestEnvironment::Production);
        $this->assertSame(['production'], $event->environments);
        $this->assertTrue($event->runsInEnvironment('production'));
        $this->assertFalse($event->runsInEnvironment('local'));

        $event->environments([ScheduledEventTestEnvironment::Local, 'staging']);
        $this->assertSame(['local', 'staging'], $event->environments);

        $event->environments(ScheduledEventTestEnvironment::Local, ScheduledEventTestEnvironment::Production);
        $this->assertSame(['local', 'production'], $event->environments);
    }
}

enum ScheduledEventTestEnvironment: string
{
    case Local = 'local';
    case Production = 'production';
}
