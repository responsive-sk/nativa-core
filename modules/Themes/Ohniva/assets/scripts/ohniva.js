/*
 * ohniva.js > the pre-body shiv IE6 needs, and the backdrop rotation.
 *
 * The kernel writes an HTML5 document and a theme cannot wrap <html> in a
 * conditional comment, so the element names are created here, before the
 * parser reaches the body. IE6 is identified by the three capabilities it
 * lacks; the class lets the IE6 stylesheet apply its rules and lets a modern
 * browser match nothing from it.
 *
 * The rotation is classic DOM script on purpose: no bundle, no dependency and
 * no work at all when the reader asked for less motion. The first slide is
 * marked active in the markup, so a document without JavaScript still has a
 * backdrop.
 */
(function () {
    var d = document;
    var tags = ['main', 'header', 'footer', 'nav', 'section', 'article', 'aside'];
    var i;

    for (i = 0; i < tags.length; i++) {
        d.createElement(tags[i]);
    }

    if (d.all && !window.XMLHttpRequest && !d.querySelector) {
        d.documentElement.className += ' oh-ie6';
    }

    /*
     * The class the collapse rules hang on. A browser without
     * querySelector keeps the stacked list and never sees the button,
     * so the control cannot exist without the behaviour behind it.
     */
    if (d.querySelector) {
        d.documentElement.className += ' oh-js';
    }

    /*
     * Flip one group's class and its button state together, so the
     * stylesheet and a screen reader read the same open state.
     */
    function setOpen(item, toggle, open) {
        item.className = open
            ? item.className + ' oh-nav__item--open'
            : item.className.replace(' oh-nav__item--open', '');

        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function hasClass(node, name) {
        return !!node.className && (' ' + node.className + ' ').indexOf(' ' + name + ' ') !== -1;
    }

    function findToggle(item) {
        var node = item.firstChild;

        while (node) {
            if (hasClass(node, 'oh-nav__toggle')) {
                return node;
            }

            node = node.nextSibling;
        }

        return null;
    }

    function findNav() {
        return d.querySelector ? d.querySelector('.oh-nav') : null;
    }

    function findMenu() {
        return d.querySelector ? d.querySelector('.oh-nav__menu') : null;
    }

    function inside(node, target) {
        return !!node && (node === target || (node.contains && node.contains(target)));
    }

    function closeGroups() {
        var opens;
        var n;
        var toggle;

        if (!d.querySelectorAll) {
            return;
        }

        opens = d.querySelectorAll('.oh-nav__item--open');

        for (n = 0; n < opens.length; n++) {
            toggle = findToggle(opens[n]);

            if (toggle) {
                setOpen(opens[n], toggle, false);
            }
        }
    }

    /*
     * One button owns the whole list on a phone. Closing it also closes
     * the group inside, so reopening the nav starts from a known state.
     */
    function setNavOpen(open) {
        var nav = findNav();
        var menu = findMenu();

        if (!nav || !menu) {
            return;
        }

        if (open) {
            if (!hasClass(nav, 'oh-nav--open')) {
                nav.className += ' oh-nav--open';
            }
        } else if (hasClass(nav, 'oh-nav--open')) {
            nav.className = nav.className.replace(' oh-nav--open', '');
            closeGroups();
        }

        menu.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    /*
     * The one menu button. Delegated from the document like the group
     * toggles, so it works for the glyph inside the button too.
     */
    function navMenu(e) {
        var t = e.target || e.srcElement;
        var nav;

        while (t && t !== d) {
            if (hasClass(t, 'oh-nav__menu')) {
                nav = findNav();
                setNavOpen(!nav || !hasClass(nav, 'oh-nav--open'));

                if (e.preventDefault) {
                    e.preventDefault();
                }

                return;
            }

            t = t.parentNode;
        }
    }

    /*
     * The submenu toggle a phone reaches by tap. Delegated from the
     * document because the script sits in <head>, before the nav
     * exists, and the target is the button or the glyph inside it.
     */
    function navToggle(e) {
        var t = e.target || e.srcElement;
        var item;
        var open;

        while (t && t !== d) {
            if (hasClass(t, 'oh-nav__toggle')) {
                break;
            }

            t = t.parentNode;
        }

        if (!t || t === d) {
            return;
        }

        item = t.parentNode;
        open = !hasClass(item, 'oh-nav__item--open');
        setOpen(item, t, open);

        if (e.preventDefault) {
            e.preventDefault();
        }
    }

    /*
     * A tap outside an open group closes it, so the panel does not
     * stay on screen while the reader scrolls the page. A click inside
     * the group belongs to its link or its toggle and is left alone.
     */
    function navOutside(e) {
        var t = e.target || e.srcElement;
        var nav = findNav();
        var menu = findMenu();
        var opens;
        var n;
        var item;
        var toggle;

        if (!d.querySelectorAll) {
            return;
        }

        if (nav && !inside(nav, t) && !inside(menu, t)) {
            setNavOpen(false);
        }

        opens = d.querySelectorAll('.oh-nav__item--open');

        for (n = 0; n < opens.length; n++) {
            item = opens[n];

            if (item === t || (item.contains && item.contains(t))) {
                continue;
            }

            toggle = findToggle(item);

            if (toggle) {
                setOpen(item, toggle, false);
            }
        }
    }

    /*
     * Escape closes the group focus is inside and puts focus back on
     * its toggle, so a keyboard user does not walk back through the
     * list. Focus elsewhere is left alone: Escape in the page body
     * must not pull focus into the nav.
     */
    function navEscape(e) {
        var key = e.key;
        var code = e.keyCode || e.which;
        var item;
        var toggle;
        var node;
        var active;
        var nav;
        var menu;

        if (key !== 'Escape' && key !== 'Esc' && code !== 27) {
            return;
        }

        active = d.activeElement;
        node = active;

        while (node && node !== d) {
            if (hasClass(node, 'oh-nav__item--has-children')
                && hasClass(node, 'oh-nav__item--open')) {
                item = node;
                break;
            }

            node = node.parentNode;
        }

        if (!item) {
            nav = findNav();
            menu = findMenu();

            if (nav && hasClass(nav, 'oh-nav--open')
                && (inside(nav, active) || inside(menu, active))) {
                setNavOpen(false);

                if (menu && menu.focus) {
                    menu.focus();
                }

                if (e.preventDefault) {
                    e.preventDefault();
                }
            }

            return;
        }

        toggle = findToggle(item);

        if (!toggle) {
            return;
        }

        setOpen(item, toggle, false);

        if (toggle.focus) {
            toggle.focus();
        }

        if (e.preventDefault) {
            e.preventDefault();
        }
    }

    if (d.addEventListener) {
        d.addEventListener('click', navMenu, false);
        d.addEventListener('click', navToggle, false);
        d.addEventListener('click', navOutside, false);
        d.addEventListener('keydown', navEscape, false);
    } else if (d.attachEvent) {
        d.attachEvent('onclick', navMenu);
        d.attachEvent('onclick', navToggle);
        d.attachEvent('onclick', navOutside);
        d.attachEvent('onkeydown', navEscape);
    }

    function slides() {
        var found = [];
        var all;
        var n;

        if (d.querySelectorAll) {
            all = d.querySelectorAll('.oh-slide');

            for (n = 0; n < all.length; n++) {
                found.push(all[n]);
            }

            return found;
        }

        all = d.getElementsByTagName('img');

        for (n = 0; n < all.length; n++) {
            if ((' ' + all[n].className + ' ').indexOf(' oh-slide ') !== -1) {
                found.push(all[n]);
            }
        }

        return found;
    }

    function start() {
        var list = slides();
        var current = 0;
        var tick;

        if (list.length < 2) {
            return;
        }

        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        tick = function () {
            list[current].className = list[current].className.replace(' oh-slide--active', '');
            current = (current + 1) % list.length;
            list[current].className += ' oh-slide--active';
        };

        window.setInterval(tick, 6000);
    }

    if (window.addEventListener) {
        window.addEventListener('load', start, false);
    } else if (window.attachEvent) {
        window.attachEvent('onload', start);
    }
})();
