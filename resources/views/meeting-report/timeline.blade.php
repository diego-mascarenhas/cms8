(() => {
    const byId = id => document.getElementById(id);
    const range = byId('timeline');
    const duration = Number(range.max);
    const speaking = byId('speaking');
    const silence = speaking?.textContent;
    const turns = Array.from(document.querySelectorAll('[data-start]'));
    const captions = turns.filter(row => row.querySelector('p').textContent !== '[Sin transcribir]')
        .sort((a, b) => a.dataset.received - b.dataset.received);
    const chat = Array.from(document.querySelectorAll('[data-chat]'));
    const snapshots = Array.from(document.querySelectorAll('[data-snapshot][data-final="0"]'))
        .sort((a, b) => a.dataset.snapshot - b.dataset.snapshot);
    let player = byId('video') || byId('audio');
    let activeTurns = [];
    let snapshot;

    function renderRows(target, rows, empty) {
        target.replaceChildren();
        if (!rows.length) {
            target.textContent = empty;
            return;
        }
        for (const row of rows) {
            const entry = document.createElement('p');
            entry.append(row.querySelector('strong').cloneNode(true), ': ', row.querySelector('p').textContent);
            target.append(entry);
        }
    }

    function renderRecent(target, rows, field, time, empty) {
        const last = rows.findLastIndex(row => Number(row.dataset[field]) <= time);
        if (target.dataset.last === String(last)) return;
        target.dataset.last = last;
        renderRows(target, rows.slice(Math.max(0, last - 2), last + 1), empty);
    }

    function render(time) {
        range.value = time;
        const clock = [time / 60, time % 60].map(n => String(Math.floor(n)).padStart(2, '0')).join(':');
        byId('position').textContent = clock;
        range.setAttribute('aria-valuetext', clock);
        renderRecent(byId('chat'), chat, 'chat', time, 'Todavía no hay mensajes.');
        if (!speaking) return;

        const active = turns.filter(row => row.dataset.start <= time && row.dataset.end > time);
        if (active.length !== activeTurns.length || active.some((row, index) => row !== activeTurns[index])) {
            for (const row of activeTurns) row.classList.remove('bg-label-info');
            for (const row of active) row.classList.add('bg-label-info');
            activeTurns = active;
            speaking.textContent = active.map(row => row.querySelector('strong').textContent).join(' · ') || silence;
        }
        renderRecent(byId('captions'), captions, 'received', time, 'Todavía no hay subtítulos.');

        const current = snapshots.findLast(row => row.dataset.snapshot <= time) ?? null;
        if (snapshot !== current) {
            snapshot = current;
            byId('current-analysis').replaceChildren(current?.cloneNode(true) ?? 'Todavía no hay análisis parcial.');
        }
    }

    function seek(seconds) {
        const time = Math.max(0, Math.min(duration, seconds));
        render(time);
        if (player) player.currentTime = time;
    }

    range.addEventListener('input', () => seek(range.valueAsNumber));
    document.addEventListener('click', event => {
        const link = event.target.closest('[data-seek]');
        if (link) seek(Number(link.dataset.seek));
    });
    for (const button of document.querySelectorAll('[data-step]')) {
        button.addEventListener('click', () => seek(range.valueAsNumber + Number(button.dataset.step)));
    }
    for (const media of document.querySelectorAll('audio, video')) {
        media.addEventListener('timeupdate', () => {
            if (media === player) render(Math.min(duration, media.currentTime));
        });
    }
    const tracks = document.querySelectorAll('[data-track]');
    for (const button of tracks) {
        button.addEventListener('click', () => {
            const next = byId(button.dataset.track);
            if (player === next) return;
            const resume = !player.paused;
            player.pause();
            player.hidden = true;
            player = next;
            player.hidden = false;
            seek(range.valueAsNumber);
            if (resume) player.play().catch(() => {});
            for (const track of tracks) {
                track.setAttribute('aria-pressed', String(track === button));
                track.classList.toggle('btn-light', track === button);
                track.classList.toggle('btn-outline-light', track !== button);
            }
        });
    }
    render(0);

    const refresh = byId('refresh');
    const status = byId('refresh-status');
    async function updateMessages() {
        if (document.hidden || refresh.disabled) return;
        refresh.disabled = true;
        try {
            const response = await fetch(refresh.dataset.url, { cache: 'no-store', redirect: 'error' });
            if ([403, 404].includes(response.status)) {
                window.location.reload();
                return;
            }
            if (!response.ok) throw new Error();
            const html = await response.text();
            if (byId('messages').innerHTML !== html) byId('messages').innerHTML = html;
            status.textContent = `Actualizado a las ${new Date().toLocaleTimeString('es')}`;
        } catch {
            status.textContent = 'No se pudieron actualizar los mensajes. Inténtalo de nuevo.';
        } finally {
            refresh.disabled = false;
        }
    }
    refresh.addEventListener('click', updateMessages);
    window.setInterval(updateMessages, 30000);
})();
