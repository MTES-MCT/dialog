<?php

declare(strict_types=1);

namespace App\Domain\Condition\Period;

use App\Domain\Regulation\Measure;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

class Period
{
    private Collection $timeSlots;

    public function __construct(
        private string $uuid,
        private Measure $measure,
        private ?\DateTimeInterface $startDateTime,
        private ?\DateTimeInterface $endDateTime,
        private ?string $recurrenceType,
        private ?DailyRange $dailyRange = null,
        private bool $isPublicHolidaysExcluded = false,
    ) {
        $this->timeSlots = new ArrayCollection();
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getStartDateTime(): ?\DateTimeInterface
    {
        return $this->startDateTime;
    }

    public function getEndDateTime(): ?\DateTimeInterface
    {
        return $this->endDateTime;
    }

    public function getRecurrenceType(): ?string
    {
        return $this->recurrenceType;
    }

    public function isPublicHolidaysExcluded(): bool
    {
        return $this->isPublicHolidaysExcluded;
    }

    public function getMeasure(): Measure
    {
        return $this->measure;
    }

    public function getDailyRange(): ?DailyRange
    {
        return $this->dailyRange;
    }

    public function getTimeSlots(): iterable
    {
        return $this->timeSlots;
    }

    public function setDailyRange(?DailyRange $dailyRange): void
    {
        $this->dailyRange = $dailyRange;
    }

    public function addTimeSlot(TimeSlot $timeSlot): void
    {
        if ($this->timeSlots->contains($timeSlot)) {
            return;
        }

        $this->timeSlots[] = $timeSlot;
    }

    public function removeTimeSlot(TimeSlot $timeSlot): void
    {
        if (!$this->timeSlots->contains($timeSlot)) {
            return;
        }

        $this->timeSlots->removeElement($timeSlot);
    }

    public function removeEndDateTime(): void
    {
        $this->endDateTime = null;
    }

    public function update(
        \DateTimeInterface $startDateTime,
        string $recurrenceType,
        ?\DateTimeInterface $endDateTime,
        bool $isPublicHolidaysExcluded = false,
    ): void {
        $this->isPublicHolidaysExcluded = $isPublicHolidaysExcluded;
        $this->startDateTime = $startDateTime;
        $this->endDateTime = $endDateTime;
        $this->recurrenceType = $recurrenceType;
    }
}
