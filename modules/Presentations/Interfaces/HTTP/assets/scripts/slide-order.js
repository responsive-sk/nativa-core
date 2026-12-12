/**
 * slide-order.js — a deck's slides in one drag.
 *
 * The server renders the rows in stored order and names the route in
 * `[data-order-url]`. This script adds the handle, moves the row it was
 * dropped on and posts the ids the table now holds. A refused list or a
 * failed request puts the rows back where the page rendered them, because an
 * unposted reorder must not look saved.
 *
 * The handle and its `draggable` attribute are created here and not by PHP:
 * `draggable` on a `<tr>` is uneven across browsers, and a page whose script
 * did not run must not offer an affordance it cannot honour. The up and down
 * buttons stay in every row as the keyboard and no JavaScript path.
 */
(function () {
    'use strict';

    var table = document.querySelector('[data-slide-order]');

    if (!table || !table.tBodies.length) {
        return;
    }

    var body = table.tBodies[0];
    var status = document.querySelector('[data-slide-order-status]');
    var url = table.getAttribute('data-order-url') || '';
    var token = table.querySelector('input[name="_token"]');
    var rendered = rows();
    var order = ids(rendered);
    var dragged = null;

    function rows() {
        return Array.prototype.slice.call(body.querySelectorAll('[data-slide-id]'));
    }

    function ids(list) {
        return list.map(function (row) {
            return row.getAttribute('data-slide-id');
        });
    }

    function say(message) {
        if (status) {
            status.textContent = message;
        }
    }

    function highlight(row, on) {
        row.classList.toggle('pra-order-target', !!on);
    }

    function clear() {
        rows().forEach(function (row) {
            highlight(row, false);
        });
    }

    function restore() {
        rendered.forEach(function (row) {
            body.appendChild(row);
        });
    }

    function post(list) {
        var payload = '_token'
            + '=' + encodeURIComponent(token ? token.value : '')
            + '&order=' + encodeURIComponent(list.join(','));

        fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: payload
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('refused');
            }

            // fetch follows the 302, so the redirect is where the toast and
            // the renumbered rows come from. Only the server numbers a row.
            window.location.assign(response.url);
        }).catch(function () {
            restore();
            say('That order was not saved. The rows are back where they started.');
        });
    }

    function grip(row) {
        var handle = document.createElement('span');

        handle.className = 'pra-drag-handle';
        handle.setAttribute('draggable', 'true');
        handle.setAttribute('aria-hidden', 'true');
        handle.title = 'Drag to reorder';
        handle.style.cursor = 'grab';
        handle.style.marginRight = '8px';
        handle.style.verticalAlign = 'middle';
        handle.textContent = '\u283f';
        row.cells[0].insertBefore(handle, row.cells[0].firstChild);

        return handle;
    }

    function wire(row) {
        var handle = grip(row);

        handle.addEventListener('dragstart', function (event) {
            dragged = row;
            row.classList.add('pra-order-dragging');

            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', row.getAttribute('data-slide-id'));
            }
        });

        handle.addEventListener('dragend', function () {
            row.classList.remove('pra-order-dragging');
            dragged = null;
            clear();
        });

        row.addEventListener('dragover', function (event) {
            if (!dragged || dragged === row) {
                return;
            }

            event.preventDefault();
            clear();
            highlight(row, true);
        });

        row.addEventListener('drop', function (event) {
            if (!dragged || dragged === row) {
                return;
            }

            event.preventDefault();

            var box = row.getBoundingClientRect();
            var below = event.clientY - box.top > box.height / 2;

            body.insertBefore(dragged, below ? row.nextSibling : row);
            clear();
            say('');

            var next = ids(rows());

            if (next.join(',') === order.join(',')) {
                return;
            }

            post(next);
        });
    }

    rendered.forEach(wire);
}());
