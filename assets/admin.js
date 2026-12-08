/* ChangeTrail: confirmation prompts for destructive settings and the "Name this device" popover. */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-kac-confirm]');
        if (button && button.tagName !== 'SELECT' && !window.confirm(button.getAttribute('data-kac-confirm'))) {
            event.preventDefault();
        }
    });

    var form = document.getElementById('kac-settings-form');
    var owner = document.getElementById('kac-owner');
    if (form && owner) {
        form.addEventListener('submit', function (event) {
            if (owner.value !== owner.getAttribute('data-kac-current') && !window.confirm(owner.getAttribute('data-kac-confirm'))) {
                event.preventDefault();
            }
        });
    }

    /* Session view: expand / collapse groups. */
    function setGroup(toggle, open) {
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        (toggle.getAttribute('aria-controls') || '').split(' ').forEach(function (id) {
            var row = id ? document.getElementById(id) : null;
            if (row) {
                row.hidden = !open;
            }
        });
        var header = toggle.closest('tr');
        if (header) {
            header.classList.toggle('is-open', open);
        }
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest('.kac-group-toggle');
        if (toggle) {
            setGroup(toggle, toggle.getAttribute('aria-expanded') !== 'true');
            return;
        }
        var all = event.target.closest('.kac-groups-all');
        if (all) {
            var toggles = document.querySelectorAll('.kac-group-toggle');
            var open = Array.prototype.some.call(toggles, function (t) { return t.getAttribute('aria-expanded') !== 'true'; });
            Array.prototype.forEach.call(toggles, function (t) { setGroup(t, open); });
            Array.prototype.forEach.call(document.querySelectorAll('.kac-groups-all'), function (b) {
                b.textContent = b.getAttribute(open ? 'data-kac-collapse' : 'data-kac-expand');
            });
        }
    });

    /* Mandatory "Who uses this device?" dialog: no way to close it, both fields required. */
    var gate = document.getElementById('kac-device-gate');
    if (gate) {
        document.body.classList.add('kac-gate-open');
        var gateForm = gate.querySelector('form');
        var gateError = gate.querySelector('.kac-popover-error');
        var gateFields = [gate.querySelector('[name="person"]'), gate.querySelector('[name="label"]')];
        var firstEmpty = gateFields.filter(function (f) { return !f.value.trim(); })[0];
        (firstEmpty || gateFields[0]).focus();
        gateForm.addEventListener('submit', function (event) {
            var empty = gateFields.filter(function (f) {
                f.value = f.value.trim();
                return !f.value;
            });
            if (empty.length) {
                event.preventDefault();
                gateError.textContent = gateError.getAttribute('data-kac-missing');
                gateError.hidden = false;
                empty[0].focus();
                return;
            }
            gateForm.querySelector('[type="submit"]').disabled = true;
        });
        // Keep keyboard focus inside the dialog.
        gate.addEventListener('keydown', function (event) {
            if (event.key !== 'Tab') {
                return;
            }
            var focusable = gate.querySelectorAll('input:not([type="hidden"]), button');
            var first = focusable[0];
            var last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        });
        return;
    }

    /* Naming popover. */
    var config = window.kovalenkoAdminChangeAudit;
    var popover = document.getElementById('kac-name-popover');
    if (!config || !popover || !window.fetch) {
        return;
    }

    // Positioned against the page, not the list table.
    document.body.appendChild(popover);

    var popForm = popover.querySelector('form');
    var person = popover.querySelector('[name="person"]');
    var label = popover.querySelector('[name="label"]');
    var error = popover.querySelector('.kac-popover-error');
    var spinner = popover.querySelector('.spinner');
    var opener = null;

    function close() {
        popover.hidden = true;
        if (opener) {
            opener.setAttribute('aria-expanded', 'false');
            opener.focus();
        }
        opener = null;
    }

    function open(button) {
        opener = button;
        button.setAttribute('aria-expanded', 'true');
        person.value = button.getAttribute('data-person') || '';
        label.value = button.getAttribute('data-label') || '';
        var color = button.getAttribute('data-color') || '';
        Array.prototype.forEach.call(popover.querySelectorAll('[name="color"]'), function (radio) {
            radio.checked = radio.value === color;
        });
        popover.querySelector('[data-kac-field="code"]').textContent = button.getAttribute('data-code') || '';
        error.hidden = true;

        popover.hidden = false;
        var rect = button.getBoundingClientRect();
        var width = popover.offsetWidth;
        var left = Math.max(8, Math.min(window.scrollX + rect.left, window.scrollX + document.documentElement.clientWidth - width - 8));
        popover.style.left = left + 'px';
        popover.style.top = (window.scrollY + rect.bottom + 6) + 'px';
        person.focus();
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('.kac-name-device');
        if (button) {
            event.preventDefault();
            if (opener === button && !popover.hidden) {
                close();
            } else {
                open(button);
            }
            return;
        }
        if (!popover.hidden && !popover.contains(event.target)) {
            close();
        }
    });

    popover.querySelector('.kac-popover-cancel').addEventListener('click', close);
    popover.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            close();
        }
    });

    popForm.addEventListener('submit', function (event) {
        event.preventDefault();
        if (!opener) {
            return;
        }
        var deviceId = opener.getAttribute('data-device');
        var checked = popover.querySelector('[name="color"]:checked');
        var body = new window.FormData();
        body.append('action', config.nameAction);
        body.append('nonce', config.nameNonce);
        body.append('device', deviceId);
        body.append('person', person.value);
        body.append('label', label.value);
        body.append('color', checked ? checked.value : '');

        spinner.classList.add('is-active');
        window.fetch(config.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                spinner.classList.remove('is-active');
                if (!json || !json.success) {
                    throw new Error('save failed');
                }
                // Refresh every badge of this device on the page.
                Array.prototype.forEach.call(document.querySelectorAll('.kac-who[data-kac-device="' + deviceId + '"]'), function (badge) {
                    var holder = document.createElement('span');
                    holder.innerHTML = json.data.html;
                    badge.parentNode.replaceChild(holder.firstChild, badge);
                });
                opener = null;
                popover.hidden = true;
            })
            .catch(function () {
                spinner.classList.remove('is-active');
                error.textContent = config.saveError;
                error.hidden = false;
            });
    });
})();
