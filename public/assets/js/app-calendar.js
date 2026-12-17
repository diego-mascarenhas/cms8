/**
 * App Calendar
 */

/**
 * ! If both start and end dates are same Full calendar will nullify the end date value.
 * ! Full calendar will end the event on a day before at 12:00:00AM thus, event won't extend to the end date.
 * ! We are getting events from a separate file named app-calendar-events.js. You can add or remove events from there.
 *
 **/

'use strict';

const calendarStrings = window.calendarStrings || {};
const calendarLocale = (function normalizeJsLocale(locale) {
  const raw = String(locale || 'es').trim();
  if (!raw) {
    return 'es';
  }
  return raw.replace('_', '-').split('-')[0].toLowerCase();
})(window.calendarLocale || 'es');

let direction = 'ltr';

if (isRtl) {
  direction = 'rtl';
}

if (typeof moment !== 'undefined' && moment.locale) {
  moment.locale(calendarLocale);
}

document.addEventListener('DOMContentLoaded', function () {
  (function () {
    const calendarEl = document.getElementById('calendar'),
      appCalendarSidebar = document.querySelector('.app-calendar-sidebar'),
      addEventSidebar = document.getElementById('addEventSidebar'),
      appOverlay = document.querySelector('.app-overlay'),
      calendarsColor = {
        Ads: 'primary',
        'Publicación': 'primary',
        Business: 'primary',
        Holiday: 'success',
        Personal: 'danger',
        Family: 'warning',
        ETC: 'info'
      },
      offcanvasTitle = document.querySelector('.offcanvas-title'),
      btnToggleSidebar = document.querySelector('.btn-toggle-sidebar'),
      btnSubmit = addEventSidebar.querySelector('button[type="submit"]'),
      btnDeleteEvent = document.querySelector('.btn-delete-event'),
      btnCancel = document.querySelector('.btn-cancel'),
      eventTitle = document.querySelector('#eventTitle'),
      eventStartDate = document.querySelector('#eventStartDate'),
      eventEndDate = document.querySelector('#eventEndDate'),
      eventUrl = document.querySelector('#eventURL'),
      eventLabel = $('#eventLabel'), // ! Using jquery vars due to select2 jQuery dependency
      eventGuests = $('#eventGuests'), // ! Using jquery vars due to select2 jQuery dependency
      eventLocation = document.querySelector('#eventLocation'),
      eventDescription = document.querySelector('#eventDescription'),
      notesWarning = document.getElementById('eventNotesWarning'),
      meetingTemplate = $('#eventMeetingTemplate'),
      templatePreview = document.getElementById('eventTemplatePreview'),
      agenda = document.getElementById('eventAgenda'),
      objectives = document.getElementById('eventMeetingObjectives'),
      generateObjectives = document.getElementById('eventGenerateObjectives'),
      agendaStatus = document.getElementById('eventAgendaStatus'),
      formError = document.getElementById('eventFormError'),
      allDaySwitch = document.querySelector('.allDay-switch'),
      selectAll = document.querySelector('.select-all'),
      filterInput = [].slice.call(document.querySelectorAll('.input-filter')),
      inlineCalendar = document.querySelector('.inline-calendar');

    let eventToUpdate,
      // Use API events when calendarEventsApiUrl is set (e.g. Google Calendar), otherwise use hardcoded events
      currentEvents = typeof window.calendarEventsApiUrl !== 'undefined' ? [] : events,
      isFormValid = false,
      submitRequested = false,
      inlineCalInstance;

    // Init event Offcanvas
    const bsAddEventSidebar = new bootstrap.Offcanvas(addEventSidebar);

    let generation = null;
    let formVersion = 0;
    const roomButton = document.getElementById('eventMeetRoom');
    let roomRequest = null;
    let draftUrl = '';

    function showError(message = '') {
      if (!formError) return;
      formError.textContent = message;
      formError.classList.toggle('d-none', !message);
    }

    function showNotesWarning(message = '') {
      if (!notesWarning) return;
      notesWarning.querySelector('#eventNotesWarningText').textContent = message;
      notesWarning.classList.toggle('d-none', !message);
      if (message) {
        eventDescription.setAttribute('aria-describedby', notesWarning.id);
        eventDescription.focus();
      } else {
        eventDescription.removeAttribute('aria-describedby');
      }
    }

    function hasManagedRoom() {
      if (draftUrl && draftUrl === eventUrl.value.trim()) return !allDaySwitch.checked;
      return !allDaySwitch.checked && (eventToUpdate
        ? eventToUpdate.extendedProps.managedMeeting && eventUrl.value.trim() === eventToUpdate.url
        : !eventUrl.value.trim());
    }

    function syncAgenda() {
      if (!agenda) return;
      const available = Boolean(hasManagedRoom());
      const open = document.getElementById('eventManagedMeetOpen');
      const hint = document.getElementById('eventMeetingHint');
      const pending = draftUrl && draftUrl === eventUrl.value.trim();
      const canOpen = available && !pending && eventToUpdate && /^https?:\/\//i.test(eventToUpdate.url);
      roomButton.disabled = allDaySwitch.checked || !!roomRequest;
      roomButton.querySelector('span').textContent = roomRequest ? 'Creando…' : canOpen || pending ? 'Nueva sala' : 'Crear sala';
      open.classList.toggle('d-none', !canOpen);
      if (canOpen) open.href = eventToUpdate.url;
      else open.removeAttribute('href');
      if (pending) hint.textContent = 'Enlace generado. Guardá el evento para activar la sala.';
      else if (!available && eventToUpdate?.extendedProps.managedMeeting) hint.textContent = 'Al guardar se revocará la sala y se borrarán sus objetivos.';
      else if (allDaySwitch.checked) hint.textContent = 'Desactivá «Todo el día» para crear una sala con horario.';
      else if (canOpen) hint.textContent = 'Si cambiás el enlace por uno externo, se borrarán los objetivos.';
      else if (available) hint.textContent = 'Si dejás la URL vacía, se creará una sala al guardar.';
      else hint.textContent = 'Usá «Crear sala» para agregar una reunión con objetivos.';
      agenda.classList.toggle('d-none', !available);
      if (!available) showNotesWarning();
    }

    function cancelGeneration() {
      generation?.abort();
      generation = null;
      if (generateObjectives) generateObjectives.disabled = false;
      if (agendaStatus) agendaStatus.textContent = '';
    }

    function loadAgenda() {
      formVersion++;
      roomRequest?.abort();
      roomRequest = null;
      draftUrl = '';
      cancelGeneration();
      showNotesWarning();
      meetingTemplate.val('general').trigger('change');
      showError();
      btnSubmit.disabled = false;
      if (objectives) objectives.value = (eventToUpdate?.extendedProps.meetingObjectives || []).join('\n');
      syncAgenda();
    }

    function readObjectives() {
      return objectives.value.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    }

    if (templatePreview) {
      const prompts = JSON.parse(templatePreview.dataset.prompts);
      meetingTemplate.on('change', function () {
        cancelGeneration();
        templatePreview.textContent = prompts[this.value] || '';
      });
      eventDescription.addEventListener('input', () => showNotesWarning());
    }

    if (agenda) {
      roomButton.addEventListener('click', async function () {
        if (roomRequest || allDaySwitch.checked || btnSubmit.disabled) return;
        if (eventUrl.value.trim() && !window.confirm('¿Reemplazar el enlace actual? El cambio se aplicará al guardar el evento.')) return;
        cancelGeneration();
        showError();
        const request = new AbortController();
        roomRequest = request;
        syncAgenda();
        try {
          const response = await calendarApiFetch('POST', roomButton.dataset.url, {}, request.signal);
          if (!response.ok) throw new Error();
          const body = await response.json();
          if (request.signal.aborted) return;
          if (!body.url) throw new Error();
          draftUrl = body.url;
          eventUrl.value = draftUrl;
        } catch {
          if (!request.signal.aborted) showError('No se pudo crear la sala. Volvé a intentarlo.');
        } finally {
          if (roomRequest === request) {
            roomRequest = null;
            syncAgenda();
          }
        }
      });
      function roomChanged() {
        roomRequest?.abort();
        roomRequest = null;
        if (allDaySwitch.checked && draftUrl && eventUrl.value.trim() === draftUrl) {
          eventUrl.value = eventToUpdate?.url || '';
          draftUrl = '';
        }
        syncAgenda();
      }
      eventUrl.addEventListener('input', roomChanged);
      allDaySwitch.addEventListener('change', roomChanged);
      [eventDescription, objectives, eventUrl, allDaySwitch].forEach(field => {
        field.addEventListener('input', cancelGeneration);
      });
      syncAgenda();
    }

    generateObjectives?.addEventListener('click', async function () {
      if (roomRequest || generation || !hasManagedRoom() || btnSubmit.disabled) return;
      const notes = eventDescription.value.trim();
      showError();
      showNotesWarning();
      if (!notes || Array.from(notes).length > 16000) {
        showNotesWarning(notes
          ? 'Para generar objetivos usá hasta 16.000 caracteres en las notas.'
          : 'Para generar los objetivos, escribí al menos una frase en Notas.');
        return;
      }
      if (readObjectives().length && !window.confirm('¿Reemplazar los objetivos actuales por una propuesta de IA?')) return;

      const request = new AbortController();
      generation = request;
      generateObjectives.disabled = true;
      agendaStatus.textContent = 'Generando objetivos…';
      try {
        const response = await calendarApiFetch('POST', generateObjectives.dataset.url, {
          team_id: Number(generateObjectives.dataset.team),
          user_id: Number(generateObjectives.dataset.user),
          event_id: eventToUpdate ? Number(eventToUpdate.id) : null,
          all_day: allDaySwitch.checked,
          url: eventUrl.value.trim(),
          template: meetingTemplate.val(),
          notes
        }, request.signal);
        const body = await response.json();
        if (request.signal.aborted || !hasManagedRoom()) return;
        agendaStatus.textContent = '';
        if (!response.ok) {
          if (body.errors?.notes?.[0]) {
            showNotesWarning(body.errors.notes[0]);
            return;
          }
          const messages = {
            402: 'El equipo no tiene saldo suficiente para generar objetivos.',
            403: 'No tenés permiso para usar la IA en este equipo.',
            409: 'Cambió el usuario o el equipo. Recargá el calendario.',
            429: 'Esperá un minuto antes de volver a generar objetivos.',
            503: 'No se pudo verificar el saldo de IA. Avisá al administrador o escribí los objetivos manualmente.'
          };
          showError(messages[response.status] || 'No se pudieron generar objetivos. Podés escribirlos manualmente.');
        } else if (body.objectives?.length) {
          objectives.value = body.objectives.join('\n');
          agendaStatus.textContent = 'Revisá y editá la propuesta antes de guardar.';
          objectives.focus();
        } else {
          agendaStatus.textContent = 'No se identificaron objetivos. Probá con más detalles o escribilos manualmente.';
        }
      } catch {
        if (!request.signal.aborted) {
          agendaStatus.textContent = '';
          showError('No se pudieron generar objetivos. Podés escribirlos manualmente.');
        }
      } finally {
        if (generation === request) {
          generation = null;
          generateObjectives.disabled = false;
        }
      }
    });

    //! TODO: Update Event label and guest code to JS once select removes jQuery dependency
    // Event Label (select2)
    if (eventLabel.length) {
      function renderBadges(option) {
        if (!option.id) {
          return option.text;
        }
        var $badge =
          "<span class='badge badge-dot bg-" + $(option.element).data('label') + " me-2'> " + '</span>' + option.text;

        return $badge;
      }
      eventLabel.wrap('<div class="position-relative"></div>').select2({
        placeholder: calendarStrings.selectValue || 'Select value',
        dropdownParent: eventLabel.parent(),
        templateResult: renderBadges,
        templateSelection: renderBadges,
        minimumResultsForSearch: -1,
        escapeMarkup: function (es) {
          return es;
        }
      });
    }

    // Event Guests (select2)
    if (eventGuests.length) {
      function renderGuestAvatar(option) {
        if (!option.id) {
          return option.text;
        }
        var avatarUrl = $(option.element).data('avatar-url');
        var avatarHtml;
        if (avatarUrl) {
          avatarHtml = "<div class='avatar avatar-xs me-2'><img src=\"" + avatarUrl.replace(/"/g, '&quot;') + "\" alt='avatar' class='rounded-circle' /></div>";
        } else {
          var fallback = $(option.element).data('avatar') || '1.png';
          avatarHtml = "<div class='avatar avatar-xs me-2'><img src='" + assetsPath + "img/avatars/" + fallback + "' alt='avatar' class='rounded-circle' /></div>";
        }
        return "<div class='d-flex flex-wrap align-items-center'>" + avatarHtml + option.text + '</div>';
      }
      eventGuests.wrap('<div class="position-relative"></div>').select2({
        placeholder: calendarStrings.selectValue || 'Select value',
        dropdownParent: eventGuests.parent(),
        closeOnSelect: false,
        templateResult: renderGuestAvatar,
        templateSelection: renderGuestAvatar,
        escapeMarkup: function (es) {
          return es;
        }
      });
    }

    var flatpickrLocale = calendarLocale === 'es' && typeof flatpickr !== 'undefined' && flatpickr.l10ns && flatpickr.l10ns.es ? 'es' : undefined;
    var flatpickrDateStorageFormat = 'Y-m-d';
    var flatpickrDateTimeStorageFormat = 'Y-m-d H:i';
    var flatpickrDateDisplayFormat = calendarLocale === 'es' ? 'd-m-Y' : 'm-d-Y';
    var flatpickrDateTimeDisplayFormat = calendarLocale === 'es' ? 'd-m-Y H:i' : 'm-d-Y h:i K';

    function setFlatpickrAltPlaceholder(flatpickrInstance, isAllDay) {
      if (!flatpickrInstance || !flatpickrInstance.altInput) {
        return;
      }
      flatpickrInstance.altInput.placeholder = isAllDay
        ? calendarStrings.datePlaceholder || 'Selecciona una fecha'
        : calendarStrings.dateTimePlaceholder || 'dd-mm-aaaa hh:mm';
      flatpickrInstance.altInput.removeAttribute('readonly');
    }

    function getEventFlatpickrOptions(isAllDay) {
      return {
        enableTime: !isAllDay,
        allowInput: true,
        altInput: true,
        altFormat: isAllDay ? flatpickrDateDisplayFormat : flatpickrDateTimeDisplayFormat,
        dateFormat: isAllDay ? flatpickrDateStorageFormat : flatpickrDateTimeStorageFormat,
        locale: flatpickrLocale,
        monthSelectorType: 'static',
        time_24hr: true,
        onReady: function (selectedDates, dateStr, instance) {
          setFlatpickrAltPlaceholder(instance, isAllDay);
          if (instance.isMobile) {
            instance.mobileInput.setAttribute('step', null);
          }
        }
      };
    }

    function bindFlatpickrOpenButton(buttonEl, flatpickrInstance) {
      if (!buttonEl || !flatpickrInstance || buttonEl.dataset.fpBound) {
        return;
      }
      buttonEl.addEventListener('click', function () {
        if (typeof flatpickrInstance.open === 'function') {
          flatpickrInstance.open();
        }
      });
      buttonEl.dataset.fpBound = '1';
    }

    function parseManualCalendarInput(raw, isAllDay) {
      if (!raw || !String(raw).trim()) {
        return null;
      }
      var value = String(raw).trim();
      if (isAllDay) {
        return moment(
          value,
          ['DD/MM/YYYY', 'D/M/YYYY', 'DD-MM-YYYY', 'D-M-YYYY', 'YYYY-MM-DD', 'Y-m-d'],
          true
        );
      }
      return moment(
        value,
        [
          'DD/MM/YYYY HH:mm',
          'D/M/YYYY H:mm',
          'DD-MM-YYYY HH:mm',
          'D-M-YYYY H:mm',
          'Y-m-d H:i',
          'YYYY-MM-DDTHH:mm:ss.SSSZ'
        ],
        true
      );
    }

    // Event start (flatpicker)
    if (eventStartDate) {
      var start = eventStartDate.flatpickr(getEventFlatpickrOptions(false));
      bindFlatpickrOpenButton(document.getElementById('event-start-date-settings'), start);
    }

    // Event end (flatpicker)
    if (eventEndDate) {
      var end = eventEndDate.flatpickr(getEventFlatpickrOptions(false));
      bindFlatpickrOpenButton(document.getElementById('event-end-date-settings'), end);
    }

    function serializeCalendarDate(flatpickrInstance, isAllDay) {
      if (!flatpickrInstance) {
        return '';
      }
      var selected = flatpickrInstance.selectedDates;
      if (selected && selected.length > 0) {
        if (isAllDay) {
          return moment(selected[0]).format('YYYY-MM-DD');
        }
        return selected[0].toISOString();
      }
      var raw = flatpickrInstance.altInput
        ? flatpickrInstance.altInput.value
        : flatpickrInstance.input
          ? flatpickrInstance.input.value
          : '';
      if (!raw) {
        return '';
      }
      var parsed = parseManualCalendarInput(raw, isAllDay);
      if (!parsed || !parsed.isValid()) {
        return '';
      }
      if (isAllDay) {
        return parsed.format('YYYY-MM-DD');
      }
      return parsed.toISOString();
    }

    function applyFlatpickrAllDayMode(isAllDay) {
      [start, end].forEach(function (flatpickrInstance) {
        if (!flatpickrInstance) {
          return;
        }
        flatpickrInstance.set('enableTime', !isAllDay);
        flatpickrInstance.set('dateFormat', isAllDay ? flatpickrDateStorageFormat : flatpickrDateTimeStorageFormat);
        flatpickrInstance.set('altFormat', isAllDay ? flatpickrDateDisplayFormat : flatpickrDateTimeDisplayFormat);
        setFlatpickrAltPlaceholder(flatpickrInstance, isAllDay);
      });
    }

    function readEventDateRangeFromForm() {
      var isAllDay = allDaySwitch && allDaySwitch.checked;
      var startValue = serializeCalendarDate(start, isAllDay);
      var endValue = serializeCalendarDate(end, isAllDay);

      if (isAllDay && startValue && endValue) {
        var startDay = moment(startValue, 'YYYY-MM-DD', true);
        var endDay = moment(endValue, 'YYYY-MM-DD', true);
        if (endDay.isValid() && startDay.isValid() && endDay.isBefore(startDay)) {
          endValue = startValue;
        }
      }

      if (!isAllDay && startValue && endValue) {
        var timedStart = moment(startValue);
        var timedEnd = moment(endValue);
        if (timedStart.isValid() && timedEnd.isValid() && !timedEnd.isAfter(timedStart)) {
          endValue = timedStart.clone().add(1, 'hour').toISOString();
        }
      }

      return {
        start: startValue,
        end: endValue
      };
    }

    function isTimedCalendarView(viewType) {
      return viewType === 'timeGridWeek' || viewType === 'timeGridDay';
    }

    function buildDateClickRange(clickedDate, viewType) {
      var clickedMoment = moment(clickedDate);

      if (isTimedCalendarView(viewType)) {
        return {
          start: clickedDate,
          end: clickedMoment.clone().add(1, 'hour').toDate()
        };
      }

      if (
        clickedMoment.hour() === 0 &&
        clickedMoment.minute() === 0 &&
        clickedMoment.second() === 0 &&
        clickedMoment.millisecond() === 0
      ) {
        return {
          start: clickedMoment.clone().hour(9).minute(0).second(0).millisecond(0).toDate(),
          end: clickedMoment.clone().hour(10).minute(0).second(0).millisecond(0).toDate()
        };
      }

      return {
        start: clickedDate,
        end: clickedMoment.clone().add(1, 'hour').toDate()
      };
    }

    function flatpickrDateFromCalendarEvent(calendarEventDate, isAllDay, isExclusiveEnd) {
      if (!calendarEventDate) {
        return null;
      }
      var date = calendarEventDate instanceof Date ? moment(calendarEventDate) : moment(calendarEventDate);
      if (isAllDay && isExclusiveEnd) {
        date = date.clone().subtract(1, 'day');
      }
      return date.toDate();
    }

    function applyAllDayToggleToFlatpickr(isAllDay) {
      applyFlatpickrAllDayMode(isAllDay);

      var startMoment = start && start.selectedDates[0] ? moment(start.selectedDates[0]) : moment();
      var endMoment = end && end.selectedDates[0] ? moment(end.selectedDates[0]) : startMoment.clone();

      if (isAllDay) {
        if (start) {
          start.setDate(startMoment.clone().startOf('day').toDate(), true);
        }
        if (end) {
          end.setDate(endMoment.clone().startOf('day').toDate(), true);
        }
        return;
      }

      var timedStart = startMoment.clone().hour(9).minute(0).second(0).millisecond(0);
      var timedEnd = endMoment.clone().hour(10).minute(0).second(0).millisecond(0);
      if (!timedEnd.isAfter(timedStart)) {
        timedEnd = timedStart.clone().add(1, 'hour');
      }
      if (start) {
        start.setDate(timedStart.toDate(), true);
      }
      if (end) {
        end.setDate(timedEnd.toDate(), true);
      }
    }

    if (allDaySwitch) {
      allDaySwitch.addEventListener('change', function () {
        applyAllDayToggleToFlatpickr(allDaySwitch.checked);
      });
    }

    // Inline sidebar calendar (flatpickr) - week starts Monday in Spanish
    if (inlineCalendar) {
      inlineCalInstance = inlineCalendar.flatpickr({
        monthSelectorType: 'static',
        inline: true,
        locale: flatpickrLocale,
        firstDayOfWeek: 1
      });
    }

    // Event click function
    function eventClick(info) {
      info.jsEvent.preventDefault();
      eventToUpdate = info.event;
      bsAddEventSidebar.show();
      // For update event set offcanvas title text
      if (offcanvasTitle) {
        offcanvasTitle.innerHTML = calendarStrings.updateEvent || 'Update Event';
      }
      btnSubmit.innerHTML = calendarStrings.update || 'Update';
      btnSubmit.classList.add('btn-update-event');
      btnSubmit.classList.remove('btn-add-event');
      btnDeleteEvent.classList.remove('d-none');

      eventTitle.value = eventToUpdate.title || '';
      eventUrl.value = eventToUpdate.url || '';
      var isAllDayEvent = eventToUpdate.allDay === true;
      allDaySwitch.checked = isAllDayEvent;
      applyFlatpickrAllDayMode(isAllDayEvent);
      start.setDate(flatpickrDateFromCalendarEvent(eventToUpdate.start, isAllDayEvent, false), true);
      if (eventToUpdate.end !== null) {
        end.setDate(flatpickrDateFromCalendarEvent(eventToUpdate.end, isAllDayEvent, isAllDayEvent), true);
      } else {
        end.setDate(flatpickrDateFromCalendarEvent(eventToUpdate.start, isAllDayEvent, false), true);
      }
      eventLabel.val(eventToUpdate.extendedProps && eventToUpdate.extendedProps.calendar ? eventToUpdate.extendedProps.calendar : 'Business').trigger('change');
      eventLocation.value = (eventToUpdate.extendedProps && eventToUpdate.extendedProps.location !== undefined) ? eventToUpdate.extendedProps.location : '';
      eventToUpdate.extendedProps && eventToUpdate.extendedProps.guests !== undefined
        ? eventGuests.val(eventToUpdate.extendedProps.guests).trigger('change')
        : eventGuests.val([]).trigger('change');
      eventDescription.value = (eventToUpdate.extendedProps && eventToUpdate.extendedProps.description !== undefined) ? eventToUpdate.extendedProps.description : '';
      loadAgenda();

      // // Call removeEvent function
      // btnDeleteEvent.addEventListener('click', e => {
      //   removeEvent(parseInt(eventToUpdate.id));
      //   // eventToUpdate.remove();
      //   bsAddEventSidebar.hide();
      // });
    }

    // Modify sidebar toggler
    function modifyToggler() {
      const fcSidebarToggleButton = document.querySelector('.fc-sidebarToggle-button');
      fcSidebarToggleButton.classList.remove('fc-button-primary');
      fcSidebarToggleButton.classList.add('d-lg-none', 'd-inline-block', 'ps-0');
      while (fcSidebarToggleButton.firstChild) {
        fcSidebarToggleButton.firstChild.remove();
      }
      fcSidebarToggleButton.setAttribute('data-bs-toggle', 'sidebar');
      fcSidebarToggleButton.setAttribute('data-overlay', '');
      fcSidebarToggleButton.setAttribute('data-target', '#app-calendar-sidebar');
      fcSidebarToggleButton.insertAdjacentHTML('beforeend', '<i class="ti ti-menu-2 ti-sm text-heading"></i>');
    }

    // Filter events by calender
    function selectedCalendars() {
      let selected = [],
        filterInputChecked = [].slice.call(document.querySelectorAll('.input-filter:checked'));

      filterInputChecked.forEach(item => {
        selected.push(item.getAttribute('data-value'));
      });

      return selected;
    }

    function filterEventsBySelectedCalendars(eventsList) {
      var calendars = selectedCalendars();
      if (calendars.length === 0) {
        return [];
      }
      return eventsList.filter(function (event) {
        var cal = event.extendedProps && event.extendedProps.calendar;
        return cal && calendars.includes(String(cal).toLowerCase());
      });
    }

    // --------------------------------------------------------------------------------------------------
    // fetchEvents
    // * When calendarEventsApiUrl is set (Google Calendar), fetch from API. Otherwise use local events.
    // --------------------------------------------------------------------------------------------------
    function fetchEvents(info, successCallback, failureCallback) {
      if (typeof window.calendarEventsApiUrl !== 'undefined' && window.calendarEventsApiUrl) {
        const url = `${window.calendarEventsApiUrl}?start=${encodeURIComponent(info.startStr)}&end=${encodeURIComponent(info.endStr)}`;
        fetch(url, {
          headers: { Accept: 'application/json' },
          credentials: 'same-origin'
        })
          .then((response) => {
            if (!response.ok) {
              console.warn('Calendar API error:', response.status, response.statusText);
              successCallback(filterEventsBySelectedCalendars([...currentEvents]));
              return null;
            }
            return response.json();
          })
          .then((apiEvents) => {
            if (apiEvents === null) return;
            if (!Array.isArray(apiEvents)) {
              if (apiEvents && apiEvents.error) {
                console.warn('Calendar API error:', apiEvents.error);
              }
              successCallback(filterEventsBySelectedCalendars([...currentEvents]));
              return;
            }
            const merged = [...currentEvents];
            apiEvents.forEach((ev) => {
              const fcEv = {
                id: ev.id,
                title: ev.title,
                start: ev.start,
                end: ev.end,
                allDay: ev.allDay || false,
                url: ev.url || '',
                extendedProps: {
                  calendar: ev.extendedProps?.calendar || 'Business',
                  location: ev.extendedProps?.location || '',
                  description: ev.extendedProps?.description || '',
                  managedMeeting: ev.extendedProps?.managedMeeting === true,
                  meetingObjectives: ev.extendedProps?.meetingObjectives || [],
                  guests: Array.isArray(ev.extendedProps?.guests) ? ev.extendedProps.guests : []
                }
              };
              const idx = merged.findIndex((e) => String(e.id) === String(ev.id));
              if (idx >= 0) {
                merged[idx] = fcEv;
              } else {
                merged.push(fcEv);
              }
            });
            successCallback(filterEventsBySelectedCalendars(merged));
          })
          .catch((err) => {
            console.error('Calendar API error:', err);
            if (typeof failureCallback === 'function') {
              failureCallback(err);
            }
            successCallback(filterEventsBySelectedCalendars([...currentEvents]));
          });
        return;
      }

      // Local events: filter by selected calendars
      successCallback(filterEventsBySelectedCalendars(currentEvents));
    }

    var titleUpdateTimeoutId = null;

    function scheduleTitleAndLabelsUpdate() {
      if (titleUpdateTimeoutId) clearTimeout(titleUpdateTimeoutId);
      titleUpdateTimeoutId = setTimeout(function () {
        titleUpdateTimeoutId = null;
        applyToolbarTitleCapitalization();
      }, 50);
    }

    function capitalizeFirstLetter(text) {
      if (!text) {
        return text;
      }
      var first = text.charAt(0);
      if (first === first.toUpperCase()) {
        return text;
      }
      return first.toUpperCase() + text.slice(1);
    }

    function formatDayHeaderContent(arg) {
      var text;
      if (arg.view.type === 'timeGridWeek') {
        text = moment(arg.date).format('ddd D/M');
      } else if (arg.view.type === 'timeGridDay') {
        text = moment(arg.date).format('dddd D/M');
      } else {
        text = arg.text;
      }
      return capitalizeFirstLetter(text);
    }

    function applyToolbarTitleCapitalization() {
      var titleEl = calendarEl.querySelector('.fc-toolbar-title');
      if (titleEl && typeof calendar !== 'undefined' && calendar.view && calendar.view.title) {
        var apiTitle = calendar.view.title;
        if (apiTitle) {
          titleEl.textContent = capitalizeFirstLetter(apiTitle);
        }
      }
    }

    function buildPayloadFromFcEvent(fcEvent) {
      var isAllDay = fcEvent.allDay === true;
      var startValue;
      var endValue;

      if (isAllDay) {
        startValue = moment(fcEvent.start).format('YYYY-MM-DD');
        if (fcEvent.end) {
          endValue = moment(fcEvent.end).subtract(1, 'day').format('YYYY-MM-DD');
        } else {
          endValue = startValue;
        }
      } else {
        startValue = fcEvent.start ? fcEvent.start.toISOString() : '';
        if (fcEvent.end) {
          endValue = fcEvent.end.toISOString();
        } else if (fcEvent.start) {
          endValue = moment(fcEvent.start).add(1, 'hour').toISOString();
        } else {
          endValue = '';
        }
      }

      return {
        id: fcEvent.id,
        title: fcEvent.title || '',
        start: startValue,
        end: endValue,
        allDay: isAllDay,
        url: fcEvent.url || '',
        extendedProps: {
          calendar: (fcEvent.extendedProps && fcEvent.extendedProps.calendar) || 'Business',
          location: (fcEvent.extendedProps && fcEvent.extendedProps.location) || '',
          description: (fcEvent.extendedProps && fcEvent.extendedProps.description) || '',
          guests: (fcEvent.extendedProps && Array.isArray(fcEvent.extendedProps.guests) ? fcEvent.extendedProps.guests : [])
        }
      };
    }

    function persistCalendarEventChange(info) {
      var fcEvent = info.event;
      var payload = buildPayloadFromFcEvent(fcEvent);
      var eventId = parseInt(fcEvent.id, 10);
      var base = calendarApiBaseUrl();

      if (fcEvent.allDay && fcEvent.extendedProps.managedMeeting &&
          !window.confirm('Pasar a todo el día revocará la sala y borrará sus objetivos. ¿Continuar?')) {
        info.revert();
        return;
      }

      if (base && eventId > 0 && !isNaN(eventId)) {
        calendarApiFetch('PUT', base + '/' + eventId, {
          title: payload.title,
          start: payload.start,
          end: payload.end,
          all_day: Boolean(payload.allDay),
          url: payload.url || '',
          label: payload.extendedProps.calendar || 'Business',
          location: payload.extendedProps.location || '',
          description: payload.extendedProps.description || '',
          guests: payload.extendedProps.guests || []
        })
          .then(function (res) {
            if (!res.ok) {
              info.revert();
              return;
            }
            calendar.refetchEvents();
          })
          .catch(function () {
            info.revert();
          });
        return;
      }

      var idx = currentEvents.findIndex(function (event) {
        return String(event.id) === String(fcEvent.id);
      });
      if (idx >= 0) {
        currentEvents[idx] = Object.assign({}, currentEvents[idx], {
          title: payload.title,
          start: payload.start,
          end: payload.end,
          allDay: payload.allDay,
          startStr: payload.start,
          endStr: payload.end
        });
      }
    }

    // Init FullCalendar
    // ------------------------------------------------
    const initialView = typeof window.calendarInitialView !== 'undefined' ? window.calendarInitialView : 'dayGridMonth';
    let calendar = new Calendar(calendarEl, {
      initialView: initialView,
      events: fetchEvents,
      plugins: [dayGridPlugin, interactionPlugin, listPlugin, timegridPlugin],
      editable: true,
      dragScroll: true,
      dayMaxEvents: 2,
      eventResizableFromStart: true,
      customButtons: {
        sidebarToggle: {
          text: calendarStrings.sidebar || 'Sidebar'
        }
      },
      headerToolbar: {
        start: 'sidebarToggle, prev,next, title',
        end: 'dayGridMonth,timeGridWeek,timeGridDay,listMonth'
      },
      buttonText: {
        today: calendarStrings.fcToday || 'Today',
        month: calendarStrings.fcMonth || 'Month',
        week: calendarStrings.fcWeek || 'Week',
        day: calendarStrings.fcDay || 'Day',
        list: calendarStrings.fcList || 'List'
      },
      allDayContent: function (arg) {
        return calendarStrings.fcAllDay || 'all-day';
      },
      dayHeaderContent: formatDayHeaderContent,
      firstDay: 1,
      direction: direction,
      locale: calendarLocale,
      timeZone: 'local',
      initialDate: new Date(),
      navLinks: true,
      eventClassNames: function ({ event: calendarEvent }) {
        const colorName = calendarsColor[calendarEvent._def.extendedProps.calendar];
        // Background Color
        return ['fc-event-' + colorName];
      },
      dateClick: function (info) {
        resetValues();
        bsAddEventSidebar.show();

        // For new event set offcanvas title text
        if (offcanvasTitle) {
          offcanvasTitle.innerHTML = calendarStrings.addEvent || 'Add Event';
        }
        btnSubmit.innerHTML = calendarStrings.add || 'Add';
        btnSubmit.classList.remove('btn-update-event');
        btnSubmit.classList.add('btn-add-event');
        btnDeleteEvent.classList.add('d-none');

        var clickedRange = buildDateClickRange(info.date, info.view.type);
        if (start) {
          start.setDate(clickedRange.start, true);
        }
        if (end) {
          end.setDate(clickedRange.end, true);
        }
      },
      eventClick: function (info) {
        eventClick(info);
      },
      eventDrop: function (info) {
        persistCalendarEventChange(info);
      },
      eventResize: function (info) {
        persistCalendarEventChange(info);
      },
      datesSet: function () {
        modifyToggler();
        translateFcButtonTitles();
        scheduleTitleAndLabelsUpdate();
      },
      viewDidMount: function () {
        modifyToggler();
        translateFcButtonTitles();
        scheduleTitleAndLabelsUpdate();
      }
    });

    function translateFcButtonTitles() {
      var btnTitles = {
        'fc-dayGridMonth-button': calendarStrings.fcMonthTitle || 'month view',
        'fc-timeGridWeek-button': calendarStrings.fcWeekTitle || 'week view',
        'fc-timeGridDay-button': calendarStrings.fcDayTitle || 'day view',
        'fc-listMonth-button': calendarStrings.fcListTitle || 'list view'
      };
      Object.keys(btnTitles).forEach(function (cls) {
        var btn = calendarEl.querySelector('.fc-toolbar-chunk:last-child .' + cls);
        if (btn) {
          btn.setAttribute('title', btnTitles[cls]);
        }
      });
    }

    // Render calendar
    calendar.render();
    // Expose calendar instance globally for Google sync and other integrations
    window.calendar = calendar;
    // Modify sidebar toggler
    modifyToggler();

    const eventForm = document.getElementById('eventForm');
    const fv = FormValidation.formValidation(eventForm, {
      fields: {
        eventTitle: {
          validators: {
            notEmpty: {
              message: calendarStrings.pleaseEnterEventTitle || 'Please enter event title '
            }
          }
        },
        eventStartDate: {
          validators: {
            notEmpty: {
              message: calendarStrings.pleaseEnterStartDate || 'Please enter start date '
            }
          }
        },
        eventEndDate: {
          validators: {
            notEmpty: {
              message: calendarStrings.pleaseEnterEndDate || 'Please enter end date '
            }
          }
        }
      },
      plugins: {
        trigger: new FormValidation.plugins.Trigger(),
        bootstrap5: new FormValidation.plugins.Bootstrap5({
          // Use this for enabling/changing valid/invalid class
          eleValidClass: '',
          rowSelector: function (field, ele) {
            // field is the field name & ele is the field element
            return '.mb-3';
          }
        }),
        submitButton: new FormValidation.plugins.SubmitButton(),
        // Submit the form when all fields are valid
        // defaultSubmit: new FormValidation.plugins.DefaultSubmit(),
        autoFocus: new FormValidation.plugins.AutoFocus()
      }
    })
      .on('core.form.valid', function () {
        isFormValid = true;
        if (!submitRequested) return;
        submitRequested = false;
        saveEvent();
      })
      .on('core.form.invalid', function () {
        isFormValid = false;
      });

    // Sidebar Toggle Btn
    if (btnToggleSidebar) {
      btnToggleSidebar.addEventListener('click', e => {
        btnCancel.classList.remove('d-none');
      });
    }

    function calendarApiBaseUrl() {
      if (typeof window.calendarEventsApiUrl === 'undefined' || !window.calendarEventsApiUrl) return null;
      return String(window.calendarEventsApiUrl).split('?')[0];
    }

    function calendarApiFetch(method, url, body, signal) {
      const opts = {
        method,
        signal,
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        credentials: 'same-origin'
      };
      const csrf = document.querySelector('meta[name="csrf-token"]');
      if (csrf && csrf.getAttribute('content')) {
        opts.headers['X-CSRF-TOKEN'] = csrf.getAttribute('content');
      }
      if (body && method !== 'GET') opts.body = JSON.stringify(body);
      return fetch(url, opts);
    }

    async function saveEvent() {
      if (btnSubmit.disabled) return;
      showError();
      if (roomRequest) {
        showError('Esperá a que se genere el enlace de la sala.');
        return;
      }
      if (generation) {
        showError('Esperá a que termine la generación para revisar los objetivos.');
        return;
      }
      const lines = objectives ? readObjectives() : [];
      const managed = hasManagedRoom();
      if (managed && (lines.length > 12 || lines.some(line => Array.from(line).length > 240))) {
        showError('Usá hasta 12 objetivos de 240 caracteres como máximo, uno por línea.');
        return;
      }
      if (!managed && (eventToUpdate?.extendedProps.managedMeeting || lines.length) &&
          !window.confirm('Se perderán los objetivos y se revocará la sala gestionada si existe. ¿Continuar?')) return;

      const dates = readEventDateRangeFromForm();
      const base = calendarApiBaseUrl();
      const payload = {
        title: eventTitle.value,
        ...dates,
        all_day: allDaySwitch.checked,
        url: eventUrl.value.trim(),
        label: eventLabel.val() || 'Business',
        location: eventLocation.value,
        description: eventDescription.value,
        guests: eventGuests.val() || []
      };
      if (!base) {
        const localEvent = {
          id: eventToUpdate?.id || calendar.getEvents().length + 1,
          title: payload.title, ...dates, startStr: dates.start, endStr: dates.end,
          allDay: payload.all_day, url: payload.url, display: 'block',
          extendedProps: {
            calendar: payload.label, location: payload.location, description: payload.description, guests: payload.guests
          }
        };
        if (eventToUpdate) currentEvents[currentEvents.findIndex(el => String(el.id) === String(localEvent.id))] = localEvent;
        else currentEvents.push(localEvent);
        calendar.refetchEvents();
        bsAddEventSidebar.hide();
        return;
      }

      if (eventToUpdate && !(Number(eventToUpdate.id) > 0)) return;
      const originalLines = eventToUpdate?.extendedProps.meetingObjectives || [];
      if (objectives && managed && lines.join('\n') !== originalLines.join('\n')) {
        payload.meeting_objectives = lines;
      }
      const version = formVersion;
      btnSubmit.disabled = true;
      try {
        const response = eventToUpdate
          ? await calendarApiFetch('PUT', base + '/' + eventToUpdate.id, payload)
          : await calendarApiFetch('POST', base, payload);
        if (response.ok) {
          calendar.refetchEvents();
          if (formVersion === version) bsAddEventSidebar.hide();
        } else {
          const body = await response.json();
          const message = Object.values(body.errors || {}).flat()[0];
          if (formVersion === version) showError(message || 'No se pudo guardar el evento.');
        }
      } catch {
        if (formVersion === version) showError('No se pudo guardar el evento.');
      } finally {
        if (formVersion === version) btnSubmit.disabled = false;
      }
    }

    // Remove Event
    // ------------------------------------------------
    function removeEvent(eventId) {
      const id = parseInt(eventId, 10);
      const base = calendarApiBaseUrl();
      if (base && id > 0 && !isNaN(id)) {
        calendarApiFetch('DELETE', base + '/' + id).then(function (res) {
          if (res.ok) calendar.refetchEvents();
        }).catch(function () { calendar.refetchEvents(); });
        return;
      }
      currentEvents = currentEvents.filter(function (event) {
        return event.id != eventId;
      });
      calendar.refetchEvents();
    }

    // (Update Event In Calendar (UI Only)
    // ------------------------------------------------
    const updateEventInCalendar = (updatedEventData, propsToUpdate, extendedPropsToUpdate) => {
      const existingEvent = calendar.getEventById(updatedEventData.id);

      // --- Set event properties except date related ----- //
      // ? Docs: https://fullcalendar.io/docs/Event-setProp
      // dateRelatedProps => ['start', 'end', 'allDay']
      // eslint-disable-next-line no-plusplus
      for (var index = 0; index < propsToUpdate.length; index++) {
        var propName = propsToUpdate[index];
        existingEvent.setProp(propName, updatedEventData[propName]);
      }

      // --- Set date related props ----- //
      // ? Docs: https://fullcalendar.io/docs/Event-setDates
      existingEvent.setDates(updatedEventData.start, updatedEventData.end, {
        allDay: updatedEventData.allDay
      });

      // --- Set event's extendedProps ----- //
      // ? Docs: https://fullcalendar.io/docs/Event-setExtendedProp
      // eslint-disable-next-line no-plusplus
      for (var index = 0; index < extendedPropsToUpdate.length; index++) {
        var propName = extendedPropsToUpdate[index];
        existingEvent.setExtendedProp(propName, updatedEventData.extendedProps[propName]);
      }
    };

    // Remove Event In Calendar (UI Only)
    // ------------------------------------------------
    function removeEventInCalendar(eventId) {
      calendar.getEventById(eventId).remove();
    }

    // Add / Update event: request validation on submit button click; add/update runs in core.form.valid
    // ------------------------------------------------
    btnSubmit.addEventListener('click', function (e) {
      e.preventDefault();
      submitRequested = true;
      fv.validate();
    });

    function confirmDeleteEvent() {
      if (!eventToUpdate || !eventToUpdate.id) {
        return;
      }
      removeEvent(parseInt(eventToUpdate.id, 10));
      bsAddEventSidebar.hide();
    }

    // Call removeEvent function
    if (btnDeleteEvent) {
      btnDeleteEvent.addEventListener('click', function (e) {
        e.preventDefault();
        if (!eventToUpdate || !eventToUpdate.id) {
          return;
        }

        if (typeof Swal === 'undefined') {
          if (window.confirm(calendarStrings.deleteConfirmText || 'Are you sure you want to delete this record?')) {
            confirmDeleteEvent();
          }
          return;
        }

        Swal.fire({
          title: calendarStrings.deleteConfirmTitle || 'Are you sure?',
          text: calendarStrings.deleteConfirmText || 'Are you sure you want to delete this record?',
          icon: 'warning',
          showCancelButton: true,
          confirmButtonText: calendarStrings.deleteConfirmYes || 'Yes, delete',
          cancelButtonText: calendarStrings.cancel || 'Cancel',
          customClass: {
            confirmButton: 'btn btn-primary me-3',
            cancelButton: 'btn btn-label-secondary'
          },
          buttonsStyling: false
        }).then(function (result) {
          if (result.isConfirmed) {
            confirmDeleteEvent();
          }
        });
      });
    }

    // Reset event form inputs values
    // ------------------------------------------------
    function resetValues() {
      if (start && typeof start.clear === 'function') {
        start.clear();
      }
      if (end && typeof end.clear === 'function') {
        end.clear();
      }
      eventUrl.value = '';
      eventTitle.value = '';
      eventLocation.value = '';
      allDaySwitch.checked = false;
      applyFlatpickrAllDayMode(false);
      eventGuests.val('').trigger('change');
      eventDescription.value = '';
      eventToUpdate = null;
      loadAgenda();
    }

    // When modal hides reset input values
    addEventSidebar.addEventListener('hidden.bs.offcanvas', function () {
      resetValues();
    });

    // Hide left sidebar if the right sidebar is open
    btnToggleSidebar.addEventListener('click', e => {
      if (offcanvasTitle) {
        offcanvasTitle.innerHTML = calendarStrings.addEvent || 'Add Event';
      }
      btnSubmit.innerHTML = calendarStrings.add || 'Add';
      btnSubmit.classList.remove('btn-update-event');
      btnSubmit.classList.add('btn-add-event');
      btnDeleteEvent.classList.add('d-none');
      appCalendarSidebar.classList.remove('show');
      appOverlay.classList.remove('show');
    });

    // Calender filter functionality
    // ------------------------------------------------
    if (selectAll) {
      selectAll.addEventListener('click', e => {
        if (e.currentTarget.checked) {
          document.querySelectorAll('.input-filter').forEach(c => (c.checked = 1));
        } else {
          document.querySelectorAll('.input-filter').forEach(c => (c.checked = 0));
        }
        calendar.refetchEvents();
      });
    }

    if (filterInput) {
      filterInput.forEach(item => {
        item.addEventListener('click', () => {
          document.querySelectorAll('.input-filter:checked').length < document.querySelectorAll('.input-filter').length
            ? (selectAll.checked = false)
            : (selectAll.checked = true);
          calendar.refetchEvents();
        });
      });
    }

    // Jump to date on sidebar(inline) calendar change
    inlineCalInstance.config.onChange.push(function (date) {
      calendar.changeView(calendar.view.type, moment(date[0]).format('YYYY-MM-DD'));
      modifyToggler();
      appCalendarSidebar.classList.remove('show');
      appOverlay.classList.remove('show');
    });
  })();
});
