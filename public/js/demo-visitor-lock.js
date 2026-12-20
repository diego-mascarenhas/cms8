(function () {
    if (!window.CMS8_DEMO_VISITOR) {
        return;
    }

    var message = window.CMS8_DEMO_LOCK_MESSAGE || 'Estás en la demo pública. No se pueden cambiar datos sensibles.';

    function hideUnusedSwalButtons(popup) {
        if (!popup) {
            return;
        }

        popup.querySelectorAll('.swal2-deny, .swal2-cancel').forEach(function (button) {
            button.style.setProperty('display', 'none', 'important');
        });
    }

    function showLockAlert() {
        if (window.Swal && typeof window.Swal.isVisible === 'function' && window.Swal.isVisible()) {
            return;
        }

        if (window.Swal) {
            window.Swal.fire({
                icon: 'info',
                title: 'Demo de solo lectura',
                text: message,
                confirmButtonText: 'Entendido',
                showCancelButton: false,
                showDenyButton: false,
                didOpen: hideUnusedSwalButtons,
            });
            return;
        }

        window.alert(message);
    }

    function isDemoLockedPayload(content) {
        if (!content) {
            return false;
        }

        if (typeof content === 'object') {
            return content.demo_locked === true;
        }

        try {
            var payload = JSON.parse(content);
            return !!(payload && payload.demo_locked);
        } catch (error) {
            return String(content).indexOf('demo_locked') !== -1;
        }
    }

    function bindLivewireLock() {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function') {
            return;
        }

        window.Livewire.hook('request', function (payload) {
            if (!payload || typeof payload.fail !== 'function') {
                return;
            }

            payload.fail(function (failure) {
                if (!failure || failure.status !== 403 || !isDemoLockedPayload(failure.content)) {
                    return;
                }

                if (typeof failure.preventDefault === 'function') {
                    failure.preventDefault();
                }
            });
        });
    }

    function isLockedControl(element) {
        if (!element || element.closest('[data-demo-allow]')) {
            return false;
        }

        var href = (element.getAttribute('href') || '').toLowerCase();
        if (href.indexOf('logout') !== -1) {
            return false;
        }

        var type = (element.getAttribute('type') || '').toLowerCase();
        var text = ((element.innerText || '') + ' ' + (element.getAttribute('title') || '') + ' ' + (element.getAttribute('aria-label') || '') + ' ' + (element.className || '')).toLowerCase();

        if (href && (/\/(create|edit)(\/|$|\?)/.test(href) || /\/delete(\/|$|\?)/.test(href))) {
            return true;
        }

        if (type === 'submit' || type === 'reset') {
            var form = element.closest('form');
            var method = ((form && (form.getAttribute('method') || 'get')) || 'get').toLowerCase();
            return method !== 'get';
        }

        if (/(eliminar|borrar|delete|destroy|guardar|crear|editar|nuevo|nueva|actualizar|invitar|quitar)/.test(text)) {
            return true;
        }

        if (element.classList.contains('btn-danger') || element.querySelector('.ti-trash, .ti-edit, .ti-plus, .ti-pencil')) {
            return true;
        }

        var livewireAction = (element.getAttribute('wire:click') || element.getAttribute('wire:submit') || '').toLowerCase();
        if (/(delete|destroy|save|store|update|remove|reorder|invite)/.test(livewireAction)) {
            return true;
        }

        return false;
    }

    document.addEventListener('click', function (event) {
        var target = event.target.closest('a, button, [onclick], input[type="submit"]');
        if (!target || !isLockedControl(target)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        showLockAlert();
    }, true);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-demo-allow')) {
            return;
        }

        var method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method === 'get') {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        event.stopImmediatePropagation();
        showLockAlert();
    }, true);

    if (window.Livewire) {
        bindLivewireLock();
    } else {
        document.addEventListener('livewire:init', bindLivewireLock);
    }

    if (window.CMS8_DEMO_LOCK_FLASH) {
        showLockAlert();
    }
})();
