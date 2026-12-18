<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\APMBSReservation;
use App\Entity\Cabane;
use App\Service\GoogleCalendarManager;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Reservation events used to be written to Google Calendar with the time at the cabane labelled as
 * UTC, the server's timezone: they sit one hour late in winter, two in summer. This moves them back to
 * the reservation's times.
 *
 * Only events still at exactly that late time are changed, and only their start and end. Events already
 * at the right time are left alone, and so are events at any other time (moved by hand in Google
 * Calendar), which are listed instead. Safe to re-run.
 */
#[AsCommand(
    name: 'netbs:apmbs:realign-calendar-events',
    description: 'Move reservation events sitting one or two hours late in Google Calendar back to the reservation times.',
)]
final class RealignCalendarEventsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GoogleCalendarManager $calendar,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'List what would be moved, change nothing in Google Calendar.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $dryRun  = (bool) $input->getOption('dry-run');
        $rows    = [];
        $correct = $moved = $leftAsIs = $failed = 0;

        /** @var APMBSReservation[] $reservations */
        $reservations = $this->em->getRepository(APMBSReservation::class)->createQueryBuilder('r')
            ->where('r.gcEventId IS NOT NULL')
            ->orderBy('r.start')
            ->getQuery()
            ->getResult();

        foreach ($reservations as $reservation) {
            $event = null;

            try {
                $event = $this->calendar->getReservationEvent($reservation);

                if ($event === null) {
                    $leftAsIs++;
                    $result = 'left as is: no longer in Google Calendar';
                } elseif ($this->isAt($event, $reservation->getStartInstant(), $reservation->getEndInstant())) {
                    $correct++;
                    continue;
                } elseif ($this->isAt($event, self::labelledAsUtc($reservation->getStart()), self::labelledAsUtc($reservation->getEnd()))) {
                    if (!$dryRun) {
                        $this->calendar->updateReservationDates($reservation);
                    }
                    $moved++;
                    $result = $dryRun ? 'would be moved' : 'moved';
                } else {
                    $leftAsIs++;
                    $result = 'left as is: at another time in Google Calendar';
                }
            } catch (\Throwable $e) {
                $failed++;
                $result = 'failed: ' . mb_strimwidth(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 120, '...');
            }

            $rows[] = [
                $reservation->getId(),
                $reservation->getCabane()->getNom(),
                $reservation->getStart()->format('d.m.Y H:i') . ' - ' . $reservation->getEnd()->format('d.m.Y H:i'),
                $event ? $this->describe($event->getStart()) . ' - ' . $this->describe($event->getEnd()) : '',
                $result,
            ];
        }

        if ($rows !== []) {
            $io->table(['Reservation', 'Cabane', 'Reservation times', 'In Google Calendar', 'Result'], $rows);
        }

        $summary = sprintf(
            '%d event(s) %s, %d already at the right time, %d left as is.',
            $moved,
            $dryRun ? 'to move' : 'moved',
            $correct,
            $leftAsIs,
        );

        if ($failed > 0) {
            $io->error(sprintf('%s %d could not be checked or moved.', $summary, $failed));

            return Command::FAILURE;
        }

        $io->success($summary);

        return Command::SUCCESS;
    }

    private function isAt(Event $event, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        $eventStart = $event->getStart()?->getDateTime();
        $eventEnd   = $event->getEnd()?->getDateTime();

        // An all-day event has no time at all: it was changed by hand
        return $eventStart && $eventEnd
            && new \DateTimeImmutable($eventStart) == $start
            && new \DateTimeImmutable($eventEnd) == $end;
    }

    /**
     * Where the old code put an event: the time at the cabane, labelled as UTC.
     */
    private static function labelledAsUtc(\DateTime $clockTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($clockTime->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
    }

    private function describe(?EventDateTime $time): string
    {
        if ($time?->getDateTime()) {
            return (new \DateTimeImmutable($time->getDateTime()))
                ->setTimezone(new \DateTimeZone(Cabane::TIMEZONE))
                ->format('d.m.Y H:i');
        }

        return $time?->getDate() ? $time->getDate() . ' (all day)' : '?';
    }
}
