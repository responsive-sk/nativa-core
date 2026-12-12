/**
 * mark-tabs.js — a panel form's sections as tabs.
 *
 * The server renders the bar and every panel; this script shows one panel at a
 * time. A page whose script did not run shows every panel stacked, so the POST
 * reads the same fields either way, and the buttons never navigate, because a
 * navigation would drop what the operator typed.
 *
 * `?stage=` names the panel to open, so a reload can come back to the tab it
 * came from without the URL deciding anything the server has to honour.
 */
(function () {
    'use strict';

    var groups = Array.prototype.slice.call(document.querySelectorAll('[data-mark-tabs]'));

    groups.forEach(function (tabs) {
        var buttons = Array.prototype.slice.call(tabs.querySelectorAll('.m-tabs__btn[data-tab]'));
        var panels = Array.prototype.slice.call(tabs.querySelectorAll('[data-tab-panel]'));

        if (!buttons.length || !panels.length) {
            return;
        }

        function panelFor(key) {
            for (var i = 0; i < panels.length; i++) {
                if (panels[i].getAttribute('data-tab-panel') === key) {
                    return panels[i];
                }
            }

            return null;
        }

        function show(key, focus) {
            var target = panelFor(key);

            if (!target) {
                return false;
            }

            buttons.forEach(function (button) {
                var on = button.getAttribute('data-tab') === key;

                button.classList.toggle('m-tabs__btn--active', on);
                button.setAttribute('aria-selected', on ? 'true' : 'false');
                button.setAttribute('tabindex', on ? '0' : '-1');

                if (on && focus) {
                    button.focus();
                }
            });

            panels.forEach(function (panel) {
                panel.style.display = panel === target ? '' : 'none';
            });

            return true;
        }

        function activate(key, focus) {
            if (!show(key, focus)) {
                return;
            }

            var url = new URL(window.location.href);
            url.searchParams.set('stage', key);
            window.history.replaceState(null, '', url.search);
        }

        var requested = new URLSearchParams(window.location.search).get('stage');
        var initial = requested && panelFor(requested) ? requested : null;

        if (!initial) {
            var activeButton = tabs.querySelector('.m-tabs__btn--active[data-tab]');
            initial = activeButton ? activeButton.getAttribute('data-tab') : buttons[0].getAttribute('data-tab');
        }

        buttons.forEach(function (button, index) {
            button.addEventListener('click', function () {
                activate(button.getAttribute('data-tab'), false);
            });

            button.addEventListener('keydown', function (event) {
                var next = null;

                if (event.key === 'ArrowRight') {
                    next = buttons[(index + 1) % buttons.length];
                } else if (event.key === 'ArrowLeft') {
                    next = buttons[(index - 1 + buttons.length) % buttons.length];
                } else if (event.key === 'Home') {
                    next = buttons[0];
                } else if (event.key === 'End') {
                    next = buttons[buttons.length - 1];
                }

                if (!next) {
                    return;
                }

                event.preventDefault();
                activate(next.getAttribute('data-tab'), true);
            });
        });

        show(initial, false);
    });
}());
