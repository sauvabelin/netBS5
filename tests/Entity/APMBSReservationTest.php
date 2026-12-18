<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\APMBSReservation;
use App\Tests\Support\ServerTimezoneTrait;
use PHPUnit\Framework\TestCase;

/**
 * Reservation dates are stored without timezone, as the time on the clock at the cabane. Turning one
 * into a point in time must read it as Swiss time, not as the timezone the server happens to run in.
 */
final class APMBSReservationTest extends TestCase
{
    use ServerTimezoneTrait;

    /** @return iterable<string, array{string}> */
    public static function serverTimezones(): iterable
    {
        yield 'UTC, as in production' => ['UTC'];
        yield 'Swiss time' => ['Europe/Zurich'];
        yield 'anywhere else' => ['America/New_York'];
    }

    /** @dataProvider serverTimezones */
    public function test_start_and_end_are_points_in_swiss_time_whatever_the_server_timezone(string $serverTimezone): void
    {
        $this->setServerTimezone($serverTimezone);

        $summer = new APMBSReservation();
        $summer->setStart(new \DateTime('2027-05-22 08:00:00'));
        $summer->setEnd(new \DateTime('2027-05-22 18:00:00'));
        $this->assertSame('2027-05-22T08:00:00+02:00', $summer->getStartInstant()->format('c'));
        $this->assertSame('2027-05-22T18:00:00+02:00', $summer->getEndInstant()->format('c'));

        $winter = new APMBSReservation();
        $winter->setStart(new \DateTime('2027-01-16 08:00:00'));
        $winter->setEnd(new \DateTime('2027-01-17 18:00:00'));
        $this->assertSame('2027-01-16T08:00:00+01:00', $winter->getStartInstant()->format('c'));
        $this->assertSame('2027-01-17T18:00:00+01:00', $winter->getEndInstant()->format('c'));
    }
}
