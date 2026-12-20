<?php

namespace App\Services;

use App\Models\Contact;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class CollaboratorAvailabilityService
{
    /**
     * @return list<int>
     */
    public function availableIds(int $requiredDays, string $deliveryDate): array
    {
        $endDate = $this->resolveEndDate($deliveryDate);
        if ($endDate === null)
        {
            return [];
        }

        $startDate = now()->addDay()->format('Y-m-d');
        $availableIds = [];

        foreach ($this->collaboratorsWithCalendar($startDate, $endDate) as $collaborator)
        {
            if ($this->availableDays($collaborator, $startDate, $endDate) >= $requiredDays)
            {
                $availableIds[] = (int) $collaborator->id;
            }
        }

        return $availableIds;
    }

    public function availableDays(Contact $collaborator, string $startDate, string $endDate): int
    {
        $weeklyAvailability = $collaborator->weeklyAvailability;
        $weeklyPattern = $weeklyAvailability
            ? [
                'monday' => (bool) $weeklyAvailability->monday,
                'tuesday' => (bool) $weeklyAvailability->tuesday,
                'wednesday' => (bool) $weeklyAvailability->wednesday,
                'thursday' => (bool) $weeklyAvailability->thursday,
                'friday' => (bool) $weeklyAvailability->friday,
                'saturday' => (bool) $weeklyAvailability->saturday,
                'sunday' => (bool) $weeklyAvailability->sunday,
            ]
            : [
                'monday' => true,
                'tuesday' => true,
                'wednesday' => true,
                'thursday' => true,
                'friday' => true,
                'saturday' => true,
                'sunday' => true,
            ];

        $absenceDates = $collaborator->absences
            ->pluck('absence_date')
            ->map(fn ($date): string => Carbon::parse($date)->format('Y-m-d'))
            ->all();

        $availableDays = 0;
        $currentDate = Carbon::parse($startDate);
        $end = Carbon::parse($endDate);

        while ($currentDate->lte($end))
        {
            $dayOfWeek = strtolower($currentDate->format('l'));
            $dateString = $currentDate->format('Y-m-d');
            if (($weeklyPattern[$dayOfWeek] ?? false) && ! in_array($dateString, $absenceDates, true))
            {
                $availableDays++;
            }
            $currentDate->addDay();
        }

        return $availableDays;
    }

    public function resolveEndDate(string $deliveryDate): ?string
    {
        $endDate = match ($deliveryDate)
        {
            'today' => now()->format('Y-m-d'),
            '1_week' => now()->addWeek()->format('Y-m-d'),
            '15_days' => now()->addDays(15)->format('Y-m-d'),
            '1_month' => now()->addMonth()->format('Y-m-d'),
            '3_months' => now()->addMonths(3)->format('Y-m-d'),
            default => $this->parseCustomDate($deliveryDate),
        };

        if ($endDate === null || Carbon::parse($endDate)->isPast())
        {
            return null;
        }

        return $endDate;
    }

    /**
     * @return Collection<int, Contact>
     */
    private function collaboratorsWithCalendar(string $startDate, string $endDate): Collection
    {
        return Contact::query()
            ->with([
                'weeklyAvailability',
                'absences' => fn ($query) => $query->whereBetween('absence_date', [$startDate, $endDate]),
            ])
            ->get();
    }

    private function parseCustomDate(string $deliveryDate): ?string
    {
        try
        {
            if (preg_match('/^\d{1,2}\/\d{1,2}\/\d{4}$/', $deliveryDate))
            {
                return Carbon::createFromFormat('d/m/Y', $deliveryDate)->format('Y-m-d');
            }

            return Carbon::parse($deliveryDate)->format('Y-m-d');
        } catch (\Exception)
        {
            return null;
        }
    }
}
