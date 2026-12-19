<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ContactWeeklyAvailability extends Model
{
    use HasFactory;

    public const DEFAULT_START = '09:00';

    public const DEFAULT_END = '18:00';

    /** @var list<string> */
    public const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    protected $table = 'contact_weekly_availability';

    protected $fillable = [
        'contact_id',
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
        'team_id',
    ];

    protected $casts = [
        'monday' => 'boolean',
        'tuesday' => 'boolean',
        'wednesday' => 'boolean',
        'thursday' => 'boolean',
        'friday' => 'boolean',
        'saturday' => 'boolean',
        'sunday' => 'boolean',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(ContactWeeklyAvailabilitySlot::class)->orderBy('weekday')->orderBy('position')->orderBy('start_time');
    }

    /**
     * @return list<array{weekday: string, start_time: string, end_time: string}>
     */
    public function bandsFor(string $weekday): array
    {
        $slots = $this->slots
            ->where('weekday', $weekday)
            ->values();

        if ($slots->isEmpty() && $this->{$weekday})
        {
            return [[
                'weekday' => $weekday,
                'start_time' => self::DEFAULT_START,
                'end_time' => self::DEFAULT_END,
            ]];
        }

        return $slots
            ->map(fn (ContactWeeklyAvailabilitySlot $slot): array => [
                'weekday' => $weekday,
                'start_time' => $slot->clockStart(),
                'end_time' => $slot->clockEnd(),
            ])
            ->all();
    }

    /**
     * @return list<array{weekday: string, start_time: string, end_time: string}>
     */
    public function bands(): array
    {
        $bands = [];
        foreach (self::WEEKDAYS as $weekday)
        {
            if ($this->{$weekday})
            {
                array_push($bands, ...$this->bandsFor($weekday));
            }
        }

        return $bands;
    }

    public function covers(string $weekday, string $start, string $end): bool
    {
        foreach ($this->bandsFor($weekday) as $band)
        {
            if ($start >= $band['start_time'] && $end <= $band['end_time'])
            {
                return true;
            }
        }

        return false;
    }

    public function hoursLabel(): string
    {
        $parts = [];
        foreach (self::WEEKDAYS as $weekday)
        {
            if (! $this->{$weekday})
            {
                continue;
            }
            $ranges = collect($this->bandsFor($weekday))
                ->map(fn (array $band): string => $band['start_time'].'–'.$band['end_time'])
                ->implode(', ');
            $parts[] = self::weekdayLabel($weekday).' '.$ranges;
        }

        return $parts === [] ? 'Sin especificar' : implode(' · ', $parts);
    }

    /**
     * @param  array{monday: mixed, tuesday: mixed, wednesday: mixed, thursday: mixed, friday: mixed, saturday: mixed, sunday: mixed, slots?: list<array{weekday: string, start_time: string, end_time: string}>|null}  $data
     */
    public function applyWeekly(array $data): void
    {
        $this->monday = $data['monday'];
        $this->tuesday = $data['tuesday'];
        $this->wednesday = $data['wednesday'];
        $this->thursday = $data['thursday'];
        $this->friday = $data['friday'];
        $this->saturday = $data['saturday'];
        $this->sunday = $data['sunday'];
        $this->save();

        if (array_key_exists('slots', $data) && is_array($data['slots']))
        {
            $this->replaceSlots($data['slots']);
        } else
        {
            $this->ensureDefaultSlots();
        }
    }

    /**
     * @param  list<array{weekday: string, start_time: string, end_time: string}>  $slots
     */
    public function replaceSlots(array $slots): void
    {
        $this->slots()->withoutGlobalScope('team')->delete();
        $positions = [];
        foreach ($slots as $slot)
        {
            $weekday = $slot['weekday'];
            $positions[$weekday] = ($positions[$weekday] ?? -1) + 1;
            $this->slots()->create([
                'team_id' => $this->team_id,
                'weekday' => $weekday,
                'start_time' => $slot['start_time'],
                'end_time' => $slot['end_time'],
                'position' => $positions[$weekday],
            ]);
        }
        $this->unsetRelation('slots');
        $this->load('slots');
    }

    public function ensureDefaultSlots(): void
    {
        $this->loadMissing('slots');
        foreach (self::WEEKDAYS as $weekday)
        {
            if (! $this->{$weekday} || $this->slots->contains(fn (ContactWeeklyAvailabilitySlot $slot): bool => $slot->weekday === $weekday))
            {
                continue;
            }
            $this->slots()->create([
                'team_id' => $this->team_id,
                'weekday' => $weekday,
                'start_time' => self::DEFAULT_START,
                'end_time' => self::DEFAULT_END,
                'position' => 0,
            ]);
        }
        $this->unsetRelation('slots');
        $this->load('slots');
    }

    /**
     * @return list<string>
     */
    public static function clockTimes(): array
    {
        $times = [];
        for ($hour = 0; $hour < 24; $hour++)
        {
            foreach ([0, 15, 30, 45] as $minute)
            {
                $times[] = sprintf('%02d:%02d', $hour, $minute);
            }
        }

        return $times;
    }

    public static function clock(mixed $value, string $fallback): string
    {
        if (! is_string($value) || $value === '')
        {
            return $fallback;
        }

        return substr($value, 0, 5);
    }

    public static function weekdayLabel(string $weekday): string
    {
        return match ($weekday)
        {
            'monday' => 'Lunes',
            'tuesday' => 'Martes',
            'wednesday' => 'Miércoles',
            'thursday' => 'Jueves',
            'friday' => 'Viernes',
            'saturday' => 'Sábado',
            'sunday' => 'Domingo',
            default => $weekday,
        };
    }

    /**
     * @return Collection<int, ContactWeeklyAvailabilitySlot>
     */
    public function slotsFor(string $weekday): Collection
    {
        return $this->slots->where('weekday', $weekday)->values();
    }

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $builder)
        {
            if (auth()->check())
            {
                $builder->where('team_id', auth()->user()->currentTeam->id);
            }
        });

        static::created(function (ContactWeeklyAvailability $weekly): void
        {
            $weekly->ensureDefaultSlots();
        });
    }
}
