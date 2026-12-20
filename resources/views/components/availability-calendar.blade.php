@props(['collaborator', 'weeklyAvailability', 'absences' => [], 'months' => []])

<style>
    .calendar-grid {
        display: grid;
        grid-template-columns: repeat(7, 1fr);
        gap: 1px;
        text-align: center;
        max-width: 240px;
        margin: 0 auto;
    }

    .calendar-day {
        aspect-ratio: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        border-radius: 50%;
        margin: 1px;
        font-size: 0.7rem;
        transition: all 0.2s;
        min-height: 28px;
        width: 28px;
    }

    .calendar-day:hover:not(.day-disabled):not(.weekly-unavailable) {
        background-color: #f0f0f0;
    }

    .calendar-header {
        font-weight: bold;
        padding: 6px 0;
        background-color: #f9f9f9;
        border-radius: 5px;
        font-size: 0.7rem;
        min-height: 26px;
        display: flex;
        align-items: center;
        justify-content: center;
    }

    .day-disabled {
        opacity: 0.3;
        cursor: default;
    }

    .day-unavailable {
        background-color: #ffebeb;
        color: #e55353;
        font-weight: bold;
    }

    .weekly-unavailable {
        background-color: #f8d7da;
        color: #842029;
        cursor: not-allowed;
        opacity: 0.7;
    }

    .day-today {
        border: 2px solid #42bdac;
    }

    .weekday-toggle {
        border-radius: 0;
        flex: 1;
    }

    .weekday-toggle.active {
        background-color: #e55353;
        color: white;
    }

    .weekday-toggle:not(.active) {
        background-color: #f0f0f0;
    }

    .btn-danger {
        background-color: #e55353 !important;
        border-color: #e55353 !important;
    }
</style>

<div class="availability-calendar-component">
    <h6 class="mb-3">Disponibilidad por día de la semana</h6>
    <div class="d-flex flex-wrap mb-4">
        <div class="btn-group w-100 mb-3">
            <button type="button" class="btn {{ $weeklyAvailability->monday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="monday">Lunes</button>
            <button type="button" class="btn {{ $weeklyAvailability->tuesday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="tuesday">Martes</button>
            <button type="button" class="btn {{ $weeklyAvailability->wednesday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="wednesday">Miércoles</button>
            <button type="button" class="btn {{ $weeklyAvailability->thursday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="thursday">Jueves</button>
            <button type="button" class="btn {{ $weeklyAvailability->friday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="friday">Viernes</button>
            <button type="button" class="btn {{ $weeklyAvailability->saturday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="saturday">Sábado</button>
            <button type="button" class="btn {{ $weeklyAvailability->sunday ? 'btn-outline-secondary' : 'btn-danger text-white' }}" data-day="sunday">Domingo</button>
        </div>
        <p class="text-muted w-100 mt-2">Los días marcados en <strong class="text-danger">rojo</strong> indican que <strong class="text-danger">NO</strong> está disponible ese día de la semana.</p>
    </div>

    <h6 class="mb-3">Fechas específicas de no disponibilidad</h6>
    <p class="text-muted mb-4">Selecciona los días específicos en los que no estará disponible.</p>

    <div class="row">
        @foreach($months as $index => $month)
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card h-100">
                    <div class="card-body">
                        <h6 class="text-center mb-3">{{ $month['name'] }}</h6>
                        <div class="calendar-grid">
                            <div class="calendar-header">Lu</div>
                            <div class="calendar-header">Ma</div>
                            <div class="calendar-header">Mi</div>
                            <div class="calendar-header">Ju</div>
                            <div class="calendar-header">Vi</div>
                            <div class="calendar-header">Sa</div>
                            <div class="calendar-header">Do</div>

                            @for($i = 0; $i < $month['startPadding']; $i++)
                                <div class="calendar-day day-disabled"></div>
                            @endfor

                            @for($day = 1; $day <= $month['daysInMonth']; $day++)
                                @php
                                    $date = $month['year'] . '-' . str_pad($month['month'], 2, '0', STR_PAD_LEFT) . '-' . str_pad($day, 2, '0', STR_PAD_LEFT);
                                    $isUnavailable = in_array($date, $absences);
                                    $isToday = date('Y-m-d') === $date;

                                    // Determinar el día de la semana (0 = domingo, 1 = lunes, etc.)
                                    $dayOfWeek = date('w', strtotime($date));

                                    // Verificar si el día de la semana está marcado como no disponible
                                    $weeklyUnavailable = false;
                                    switch($dayOfWeek) {
                                        case 0: $weeklyUnavailable = !$weeklyAvailability->sunday; break;
                                        case 1: $weeklyUnavailable = !$weeklyAvailability->monday; break;
                                        case 2: $weeklyUnavailable = !$weeklyAvailability->tuesday; break;
                                        case 3: $weeklyUnavailable = !$weeklyAvailability->wednesday; break;
                                        case 4: $weeklyUnavailable = !$weeklyAvailability->thursday; break;
                                        case 5: $weeklyUnavailable = !$weeklyAvailability->friday; break;
                                        case 6: $weeklyUnavailable = !$weeklyAvailability->saturday; break;
                                    }

                                    $classes = [];
                                    if ($isUnavailable) $classes[] = 'day-unavailable';
                                    if ($weeklyUnavailable) $classes[] = 'weekly-unavailable';
                                    if ($isToday) $classes[] = 'day-today';
                                    $classString = implode(' ', $classes);
                                @endphp
                                <div class="calendar-day {{ $classString }}"
                                     data-date="{{ $date }}"
                                     data-weekly-unavailable="{{ $weeklyUnavailable ? 'true' : 'false' }}">
                                    {{ $day }}
                                </div>
                            @endfor
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    @php
        $clockOptions = array_combine(
            \App\Models\ContactWeeklyAvailability::clockTimes(),
            \App\Models\ContactWeeklyAvailability::clockTimes(),
        );
        $weeklyAvailability->loadMissing('slots');
    @endphp
    <h6 class="mb-3">Franjas horarias</h6>
    <p class="text-muted mb-3">Cada día disponible puede tener varias franjas. Por ejemplo 09:00–13:00 y 18:00–20:00.</p>
    <div class="availability-slots mb-4">
        <div class="row">
            @foreach (\App\Models\ContactWeeklyAvailability::WEEKDAYS as $weekday)
                @php
                    $daySlots = $weeklyAvailability->slotsFor($weekday);
                @endphp
                <div class="col-12 mb-3 availability-day-slots" data-day="{{ $weekday }}" @if (! $weeklyAvailability->{$weekday}) hidden @endif>
                    <div class="card">
                        <div class="card-header d-flex align-items-center justify-content-between">
                            <h6 class="mb-0">{{ \App\Models\ContactWeeklyAvailability::weekdayLabel($weekday) }}</h6>
                            <button type="button" class="btn btn-sm btn-outline-primary availability-add-slot"><i class="ti ti-plus me-1"></i>Agregar franja</button>
                        </div>
                        <div class="card-body availability-day-slot-list">
                            @foreach ($daySlots as $index => $slot)
                                <div class="row g-2 align-items-end availability-slot mb-2">
                                    <div class="col-md-5">
                                        <x-input-select
                                            id="availability-slot-{{ $weekday }}-{{ $index }}-start"
                                            label="Desde"
                                            :options="$clockOptions"
                                            :value="$slot->clockStart()"
                                            :allow-clear="false"
                                        />
                                    </div>
                                    <div class="col-md-5">
                                        <x-input-select
                                            id="availability-slot-{{ $weekday }}-{{ $index }}-end"
                                            label="Hasta"
                                            :options="$clockOptions"
                                            :value="$slot->clockEnd()"
                                            :allow-clear="false"
                                        />
                                    </div>
                                    <div class="col-md-2">
                                        <button type="button" class="btn btn-outline-danger w-100 availability-remove-slot"><i class="ti ti-trash me-1"></i>Quitar</button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // CSRF Token setup for AJAX
    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const collaboratorId = {{ $collaborator->id }};

    // Weekly availability toggle
    const weekdayToggles = document.querySelectorAll('.availability-calendar-component .btn-group button');
    const weeklyAvailability = {
        monday: {{ $weeklyAvailability->monday ? 'true' : 'false' }},
        tuesday: {{ $weeklyAvailability->tuesday ? 'true' : 'false' }},
        wednesday: {{ $weeklyAvailability->wednesday ? 'true' : 'false' }},
        thursday: {{ $weeklyAvailability->thursday ? 'true' : 'false' }},
        friday: {{ $weeklyAvailability->friday ? 'true' : 'false' }},
        saturday: {{ $weeklyAvailability->saturday ? 'true' : 'false' }},
        sunday: {{ $weeklyAvailability->sunday ? 'true' : 'false' }}
    };
    const clockTimes = @json(\App\Models\ContactWeeklyAvailability::clockTimes());
    let slotSerial = 0;

    function initHourSelects() {
        if (!window.jQuery || !jQuery.fn.select2) {
            return;
        }
        document.querySelectorAll('.availability-calendar-component .availability-slot select').forEach(function(select) {
            const $el = jQuery(select);
            if ($el.hasClass('select2-hidden-accessible')) {
                $el.select2('destroy');
            }
            $el.select2({
                allowClear: false,
                width: '100%',
                dropdownParent: jQuery(document.body)
            });
        });
    }

    function collectSlots() {
        const slots = [];
        document.querySelectorAll('.availability-calendar-component .availability-day-slots').forEach(function(dayBlock) {
            const weekday = dayBlock.getAttribute('data-day');
            if (!weeklyAvailability[weekday]) {
                return;
            }
            dayBlock.querySelectorAll('.availability-slot').forEach(function(slot) {
                const start = slot.querySelector('.availability-slot-start, select[id$="-start"]');
                const end = slot.querySelector('.availability-slot-end, select[id$="-end"]');
                if (start && end) {
                    slots.push({
                        weekday: weekday,
                        start_time: start.value,
                        end_time: end.value
                    });
                }
            });
        });
        return slots;
    }

    function slotIsValid(slot) {
        return slot.start_time && slot.end_time && slot.start_time < slot.end_time;
    }

    function saveWeeklyAvailability(showNotice, includeSlots) {
        const payload = Object.assign({}, weeklyAvailability);
        if (includeSlots) {
            payload.slots = collectSlots();
            if (payload.slots.some(function(slot) { return !slotIsValid(slot); })) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        title: 'Horario no válido',
                        text: 'Cada franja necesita una hora de fin posterior a la de inicio.',
                        icon: 'info',
                        customClass: {
                            confirmButton: 'btn btn-primary'
                        },
                        buttonsStyling: false
                    });
                }
                return Promise.resolve(null);
            }
        }

        return fetch(`/collaborator/${collaboratorId}/absences/update-weekly`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken
            },
            body: JSON.stringify(payload)
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'success' && showNotice && typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Actualizado',
                    text: 'La disponibilidad semanal ha sido actualizada',
                    icon: 'success',
                    customClass: {
                        confirmButton: 'btn btn-primary'
                    },
                    buttonsStyling: false
                });
            }
            return data;
        })
        .catch(error => console.error('Error:', error));
    }

    function clockOptionsHtml(selected) {
        return clockTimes.map(function(time) {
            return '<option value="' + time + '"' + (time === selected ? ' selected' : '') + '>' + time + '</option>';
        }).join('');
    }

    function addSlotRow(dayBlock, start, end) {
        const weekday = dayBlock.getAttribute('data-day');
        const index = weekday + '-' + (++slotSerial);
        const row = document.createElement('div');
        row.className = 'row g-2 align-items-end availability-slot mb-2';
        row.innerHTML = '<div class="col-md-5"><div class="form-group"><label class="form-label" for="availability-slot-' + index + '-start">Desde</label><select id="availability-slot-' + index + '-start" class="form-control select2 availability-slot-start">' + clockOptionsHtml(start) + '</select></div></div>'
            + '<div class="col-md-5"><div class="form-group"><label class="form-label" for="availability-slot-' + index + '-end">Hasta</label><select id="availability-slot-' + index + '-end" class="form-control select2 availability-slot-end">' + clockOptionsHtml(end) + '</select></div></div>'
            + '<div class="col-md-2"><button type="button" class="btn btn-outline-danger w-100 availability-remove-slot"><i class="ti ti-trash me-1"></i>Quitar</button></div>';
        dayBlock.querySelector('.availability-day-slot-list').appendChild(row);
        initHourSelects();
        bindSlotEvents(row);
    }

    function bindSlotEvents(scope) {
        const root = scope || document.querySelector('.availability-calendar-component');
        root.querySelectorAll('.availability-remove-slot').forEach(function(button) {
            if (button.dataset.bound === 'true') {
                return;
            }
            button.dataset.bound = 'true';
            button.addEventListener('click', function() {
                const list = button.closest('.availability-day-slot-list');
                if (list.querySelectorAll('.availability-slot').length < 2) {
                    return;
                }
                button.closest('.availability-slot').remove();
                saveWeeklyAvailability(false, true);
            });
        });
        if (window.jQuery) {
            jQuery(root).find('.availability-slot select').off('change.availabilitySlot').on('change.availabilitySlot', function() {
                saveWeeklyAvailability(false, true);
            });
        }
    }

    initHourSelects();
    bindSlotEvents();
    document.getElementById('availability-tab')?.addEventListener('shown.bs.tab', initHourSelects);

    document.querySelectorAll('.availability-calendar-component .availability-add-slot').forEach(function(button) {
        button.addEventListener('click', function() {
            addSlotRow(button.closest('.availability-day-slots'), '18:00', '20:00');
            saveWeeklyAvailability(false, true);
        });
    });

    weekdayToggles.forEach(toggle => {
        toggle.addEventListener('click', function() {
            const day = this.getAttribute('data-day');

            if (this.classList.contains('btn-danger')) {
                this.classList.remove('btn-danger');
                this.classList.remove('text-white');
                this.classList.add('btn-outline-secondary');
                weeklyAvailability[day] = true;
            } else {
                this.classList.remove('btn-outline-secondary');
                this.classList.add('btn-danger');
                this.classList.add('text-white');
                weeklyAvailability[day] = false;
            }

            const dayBlock = document.querySelector('.availability-day-slots[data-day="' + day + '"]');
            if (dayBlock) {
                dayBlock.hidden = !weeklyAvailability[day];
                if (weeklyAvailability[day] && dayBlock.querySelectorAll('.availability-slot').length === 0) {
                    addSlotRow(dayBlock, '09:00', '18:00');
                }
            }

            saveWeeklyAvailability(true, weeklyAvailability[day]).then(data => {
                if (data && data.status === 'success') {
                    updateCalendarForWeekday(day, !weeklyAvailability[day]);
                }
            });
        });
    });

    // Función para actualizar el calendario cuando cambia un día de la semana
    function updateCalendarForWeekday(day, isUnavailable) {
        // Mapear los nombres de los días a sus números correspondientes en JavaScript Date
        // Ajustados para usar lunes como primer día: 0=lunes, 1=martes, etc., 6=domingo
        const dayOfWeekMap = {
            'monday': 0,
            'tuesday': 1,
            'wednesday': 2,
            'thursday': 3,
            'friday': 4,
            'saturday': 5,
            'sunday': 6
        };

        const dayNumber = dayOfWeekMap[day];

        // Actualizar todos los días del calendario que correspondan al día de la semana modificado
        document.querySelectorAll('.availability-calendar-component .calendar-day:not(.day-disabled)').forEach(calendarDay => {
            const date = calendarDay.getAttribute('data-date');

            // Obtener el día de la semana de la fecha ajustado para empezar en lunes
            let dateDayOfWeek = new Date(date).getDay(); // 0=domingo, 1=lunes, ..., 6=sábado

            // Convertir al formato donde lunes=0, martes=1, ..., domingo=6
            dateDayOfWeek = dateDayOfWeek === 0 ? 6 : dateDayOfWeek - 1;

            // Si este día del calendario corresponde al día de la semana modificado
            if (dateDayOfWeek === dayNumber) {
                if (isUnavailable) {
                    // Marcar como no disponible por patrón semanal
                    calendarDay.classList.add('weekly-unavailable');
                    calendarDay.setAttribute('data-weekly-unavailable', 'true');

                    // Si estaba manualmente marcado como no disponible, quitamos esa marca
                    // ya que ahora está no disponible por el patrón semanal
                    calendarDay.classList.remove('day-unavailable');
                } else {
                    // Marcar como disponible
                    calendarDay.classList.remove('weekly-unavailable');
                    calendarDay.setAttribute('data-weekly-unavailable', 'false');
                }
            }
        });
    }

    // Date availability toggle
    const calendarDays = document.querySelectorAll('.availability-calendar-component .calendar-day:not(.day-disabled)');

    calendarDays.forEach(day => {
        day.addEventListener('click', function() {
            // No permitir seleccionar días que están marcados como no disponibles semanalmente
            if (this.getAttribute('data-weekly-unavailable') === 'true') {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        title: 'Día no seleccionable',
                        text: 'Este día no está disponible según el patrón semanal configurado.',
                        icon: 'info',
                        customClass: {
                            confirmButton: 'btn btn-primary'
                        },
                        buttonsStyling: false
                    });
                }
                return;
            }

            const date = this.getAttribute('data-date');

            // Send update to server
            fetch(`/collaborator/${collaboratorId}/absences/toggle-date`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ date: date })
            })
            .then(response => response.json())
            .then(data => {
                if (data.status === 'unavailable') {
                    this.classList.add('day-unavailable');
                } else {
                    this.classList.remove('day-unavailable');
                }
            })
            .catch(error => console.error('Error:', error));
        });
    });
});
</script>
