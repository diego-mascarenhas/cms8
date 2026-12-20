(function () {
    var office = window.CMS8_DEMO_OFFICE;
    var map = document.getElementById('demo-office-map');
    var status = document.getElementById('demo-office-status');
    if (!office || !map) {
        return;
    }

    var people = Array.isArray(office.people) ? office.people : [];
    var meetings = Array.isArray(office.meetings) ? office.meetings : [];
    var avatars = {};

    document.querySelectorAll('.demo-office-avatar').forEach(function (avatar) {
        avatars[avatar.getAttribute('data-person-id')] = avatar;
    });

    function slotFor(roomId) {
        return map.querySelector('[data-room-slots="' + roomId + '"]');
    }

    function place(personId, roomId) {
        var avatar = avatars[String(personId)];
        var slot = slotFor(roomId);
        if (!avatar || !slot) {
            return;
        }
        slot.appendChild(avatar);
    }

    function setStatus(text) {
        if (status) {
            status.textContent = text;
        }
    }

    function sendHome() {
        people.forEach(function (person) {
            place(person.id, person.room_id);
        });
    }

    function walkGroup(memberIds, roomId, caption) {
        memberIds.forEach(function (personId) {
            var avatar = avatars[String(personId)];
            if (avatar) {
                avatar.classList.add('is-walking');
            }
            place(personId, roomId);
        });
        setStatus(caption);
        window.setTimeout(function () {
            memberIds.forEach(function (personId) {
                var avatar = avatars[String(personId)];
                if (avatar) {
                    avatar.classList.remove('is-walking');
                }
            });
        }, 1600);
    }

    sendHome();

    var activeMeeting = meetings.find(function (meeting) {
        return meeting.active && meeting.member_ids && meeting.member_ids.length;
    });

    var tourIndex = 0;
    var tours = people.map(function (person, index) {
        var destination = office.rooms[(index + 1) % Math.max(office.rooms.length, 1)];
        return {
            person: person,
            destination: destination,
        };
    }).filter(function (tour) {
        return tour.destination && tour.destination.id !== tour.person.room_id;
    });

    function runTourStep() {
        if (!tours.length) {
            setStatus('El equipo está en sus áreas');
            return;
        }

        sendHome();
        if (activeMeeting) {
            walkGroup(
                activeMeeting.member_ids,
                'meeting',
                activeMeeting.title + ': los avatares caminan a la sala de reuniones'
            );
        }

        var tour = tours[tourIndex % tours.length];
        tourIndex += 1;
        window.setTimeout(function () {
            walkGroup(
                [tour.person.id],
                tour.destination.id,
                tour.person.name + ' se mueve de ' + tour.person.room + ' a ' + tour.destination.name
            );
        }, activeMeeting ? 2200 : 400);

        window.setTimeout(function () {
            place(tour.person.id, tour.person.room_id);
            setStatus(tour.person.name + ' vuelve a ' + tour.person.room);
        }, 6200);
    }

    runTourStep();
    window.setInterval(runTourStep, 8000);
})();
