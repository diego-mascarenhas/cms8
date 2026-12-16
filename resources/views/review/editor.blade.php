<div id="review-editor" class="modal fade" tabindex="-1" aria-labelledby="review-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content"></div>
    </div>
</div>
<script>
(() => {
    const root = document.getElementById('review-editor');
    const modal = bootstrap.Modal.getOrCreateInstance(root);
    const content = root.querySelector('.modal-content');
    const onBoard = @json(request()->routeIs('reviews.index'));
    let trigger;
    let busy = false;
    let reminderPicker;

    function datePicker(input, options) {
        const picker = flatpickr(input, {
            disableMobile: true,
            monthSelectorType: 'static',
            ariaDateFormat: 'j F Y',
            locale: {
                firstDayOfWeek: 1,
                weekdays: {
                    shorthand: ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'],
                    longhand: ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']
                },
                months: {
                    shorthand: ['Ene', 'Feb', 'Mar', 'Abr', 'May', 'Jun', 'Jul', 'Ago', 'Sep', 'Oct', 'Nov', 'Dic'],
                    longhand: ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre']
                },
                yearAriaLabel: 'Año',
                hourAriaLabel: 'Hora',
                minuteAriaLabel: 'Minuto',
                scrollTitle: 'Desplazá para cambiar el valor',
                toggleTitle: 'Hacé clic para alternar'
            },
            ...options
        });
        input.parentElement.querySelector('[data-clear-date]').addEventListener('click', () => picker.clear());
        return picker;
    }

    const from = document.getElementById('review-from');
    if (from) {
        datePicker(from, { dateFormat: 'Y-m-d', altInput: true, altFormat: 'd/m/Y' });
    }

    async function send(url, method = 'GET', body) {
        const response = await fetch(url, {
            method, body,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            }
        });
        if (response.redirected || !response.ok) {
            const data = await response.json().catch(() => ({}));
            throw new Error(Object.values(data.errors || {}).flat()[0] || 'No se pudo abrir o guardar la revisión. Actualizá la página e intentá de nuevo.');
        }
        return response;
    }

    function showError(error) {
        let message = content.querySelector('[data-review-error]');
        if (!message) {
            content.innerHTML = '<div class="modal-header"><h5 id="review-title">Revisiones</h5><button class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button></div><div class="modal-body" role="alert"></div>';
            message = content.querySelector('[role="alert"]');
        }
        message.textContent = error.message;
        message.classList.remove('d-none');
        modal.show();
    }

    function saved(data) {
        if (onBoard) {
            window.location.reload();
            return;
        }
        const pinned = !data.resolved;
        document.querySelectorAll('[data-review-pin]').forEach(button => {
            if (button.dataset.reviewOpen !== trigger.dataset.reviewOpen) return;
            button.setAttribute('aria-pressed', String(pinned));
            button.classList.toggle('btn-label-primary', pinned);
            button.classList.toggle('btn-text-secondary', !pinned);
            button.title = pinned ? 'Ver revisión' : 'Marcar para revisión';
            button.setAttribute('aria-label', button.title);
        });
        const count = document.querySelector('[data-review-count]');
        if (count) {
            count.textContent = data.open;
            count.classList.toggle('d-none', !data.open);
        }
        modal.hide();
    }

    function prepareForm() {
        $(content).find('select').select2({
            width: '100%',
            dropdownParent: $(root),
            minimumResultsForSearch: 8,
            language: {
                noResults: () => 'No se encontraron resultados',
                searching: () => 'Buscando…'
            }
        });
        const member = content.querySelector('#review-responsible');
        if (!member) return;
        const shared = content.querySelector('#review-shared');
        function assign() {
            const other = member.value !== member.dataset.self;
            shared.disabled = other;
            if (other) $(shared).val('1').trigger('change.select2');
        }
        $(member).on('change.review', assign);
        assign();
        const reminder = content.querySelector('#review-reminder');
        reminderPicker = datePicker(reminder, {
            appendTo: root,
            enableTime: true,
            time_24hr: true,
            minuteIncrement: 1,
            dateFormat: 'd/m/Y H:i',
            defaultDate: reminder.dataset.time ? new Date(reminder.dataset.time) : null,
            onOpen: (_, __, picker) => {
                picker.calendarContainer.style.marginTop = `${-window.scrollY}px`;
            }
        });
        reminder.defaultValue = reminder.value;
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-review-open]');
        if (!button) return;
        event.preventDefault();
        event.stopPropagation();
        if (busy) return;
        trigger = button;
        busy = button.disabled = true;
        content.replaceChildren();
        try {
            if (event.shiftKey && button.hasAttribute('data-review-pin') && button.getAttribute('aria-pressed') === 'false') {
                saved(await (await send(button.dataset.reviewOpen, 'POST')).json());
            } else {
                const response = await send(button.dataset.reviewOpen);
                content.innerHTML = await response.text();
                prepareForm();
                modal.show();
            }
        } catch (error) {
            showError(error);
        } finally {
            busy = button.disabled = false;
        }
    }, true);

    root.addEventListener('hidden.bs.modal', () => {
        $(content).find('select.select2-hidden-accessible').off('.review').select2('destroy');
        reminderPicker?.destroy();
        reminderPicker = null;
        trigger?.focus();
    });
    root.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const form = event.target;
        const data = new FormData(form);
        if (form.elements.shared?.disabled) data.set('shared', '1');
        const reminder = form.elements.remind_at;
        if (reminder && reminder.value === reminder.defaultValue) data.delete('remind_at');
        else if (reminder?.value) data.set('remind_at', reminderPicker.selectedDates[0].toISOString());
        const submit = form.querySelector('[type="submit"]');
        busy = submit.disabled = true;
        try {
            const result = await (await send(form.action, 'POST', data)).json();
            if (result.created === false) {
                throw new Error('Ya tenés una revisión abierta. Volvé a abrir el pin para editarla.');
            }
            saved(result);
        } catch (error) {
            showError(error);
        } finally {
            busy = submit.disabled = false;
        }
    });
    root.addEventListener('click', async event => {
        const button = event.target.closest('[data-review-read]');
        if (!button || busy) return;
        busy = button.disabled = true;
        try {
            await send(button.dataset.reviewRead, 'PATCH');
            window.location.reload();
        } catch (error) {
            showError(error);
        } finally {
            busy = button.disabled = false;
        }
    });
})();
</script>
