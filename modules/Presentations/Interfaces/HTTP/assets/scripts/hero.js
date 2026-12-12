/**
 * The landing hero, when a deck has more than one slide.
 *
 * The band is server-rendered with its first slide, so a crawler and a no-JS
 * reader get a complete hero and this file adds nothing to the page besides
 * motion. It reads the remaining slides from the section's data attribute,
 * swaps the media and the three text nodes on an interval, and stops whenever
 * the visitor points at or focuses one of its controls, or leaves the tab.
 *
 * The pause button is the mechanism WCAG 2.2.2 asks for: motion that starts
 * by itself needs a way to stop it. Under `prefers-reduced-motion` there is no
 * timer at all and the button stays hidden, because a control that only turns
 * nothing on is noise. The `hidden` attribute is in the server markup too, so
 * a browser without this file never shows a dead button.
 */
(function () {
    'use strict';

    var hero = document.querySelector('[data-hero]');

    if (!hero) {
        return;
    }

    var slides;

    try {
        slides = JSON.parse(hero.getAttribute('data-hero-slides') || '[]');
    } catch (e) {
        return;
    }

    if (!slides || slides.length < 2) {
        return;
    }

    var media = hero.querySelector('[data-hero-media]');
    var eyebrow = hero.querySelector('[data-hero-eyebrow]');
    var title = hero.querySelector('[data-hero-title]');
    var text = hero.querySelector('[data-hero-text]');
    var toggle = hero.querySelector('[data-hero-pause]');
    var dotsBox = hero.querySelector('[data-hero-dots]');
    var dots = hero.querySelectorAll('[data-hero-dot]');
    var interval = parseInt(hero.getAttribute('data-hero-interval'), 10) || 7000;
    var reduced = window.matchMedia
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var pauseLabel = hero.getAttribute('data-label-pause') || 'Pause';
    var playLabel = hero.getAttribute('data-label-play') || 'Play';
    var index = 0;
    var timer = null;
    var stopped = !!reduced;

    function clear() {
        if (timer !== null) {
            window.clearInterval(timer);
            timer = null;
        }
    }

    function activeDot() {
        return hero.querySelector('[data-hero-dot][aria-current="true"]');
    }

    function stop() {
        clear();

        var active = activeDot();

        if (active) {
            active.classList.add('is-paused');
        }
    }

    function start() {
        if (stopped || reduced) {
            return;
        }

        clear();

        // The bar and the timer start together, so the fill is the time left
        // on this slide rather than a decoration that drifts from it.
        paint();
        timer = window.setInterval(function () {
            show(index + 1);
        }, interval);
    }

    function paint() {
        for (var i = 0; i < dots.length; i++) {
            var dot = dots[i];

            dot.classList.remove('is-running', 'is-paused');

            if (i === index) {
                dot.setAttribute('aria-current', 'true');
                dot.style.setProperty('--pr-hero-interval', interval + 'ms');
                // Removing and re-adding the class is what restarts a CSS
                // animation; the read of offsetWidth makes the reset stick.
                void dot.offsetWidth;
                dot.classList.add('is-running');

                if (stopped || reduced) {
                    dot.classList.add('is-paused');
                }
            } else {
                dot.removeAttribute('aria-current');
                dot.style.removeProperty('--pr-hero-interval');
            }
        }
    }

    function show(next) {
        index = (next + slides.length) % slides.length;
        paint();

        hero.classList.add('is-switching');

        window.setTimeout(function () {
            var slide = slides[index];

            if (media) {
                if (slide.media) {
                    media.src = slide.media;
                    media.alt = slide.alt;
                    media.hidden = false;
                } else {
                    media.hidden = true;
                }
            }

            if (eyebrow) {
                eyebrow.textContent = slide.eyebrow;
                eyebrow.hidden = !slide.eyebrow;
            }

            if (title) {
                title.textContent = slide.title;
            }

            if (text) {
                // The body is server-rendered Markdown, so it arrives as HTML;
                // a no-JS reader already has the first slide's body here.
                text.innerHTML = slide.body || '';
                text.hidden = !slide.body;
            }

            hero.classList.remove('is-switching');
        }, reduced ? 0 : 180);
    }

    function label(node, text) {
        node.textContent = text;
    }

    if (dots.length && dotsBox) {
        dotsBox.hidden = false;
        paint();

        for (var d = 0; d < dots.length; d++) {
            dots[d].addEventListener('click', function (event) {
                var target = parseInt(event.currentTarget.getAttribute('data-hero-dot'), 10);
                show(isNaN(target) ? 0 : target);
                start();
            });
        }
    }

    if (toggle) {
        toggle.hidden = !!reduced;
        label(toggle, pauseLabel);
        toggle.setAttribute('aria-pressed', 'false');
        toggle.addEventListener('click', function () {
            stopped = !stopped;
            toggle.setAttribute('aria-pressed', stopped ? 'true' : 'false');
            label(toggle, stopped ? playLabel : pauseLabel);

            if (stopped) {
                stop();
            } else {
                start();
            }
        });
    }

    // One pause rule, shared with the deck's script (deck.js) and the theme
    // sliders: a pointer or a focus pauses only over the controls, never over
    // the band or the stage. Both fill the viewport, so the pointer rests
    // inside them almost by definition, and pausing the whole surface froze
    // the timer on the first move after load. The difference that stays, on
    // purpose: the band loops, because a visitor arrives mid-deck, while the
    // deck stops on its last slide because a talk ends there.
    var surfaces = [];

    if (dotsBox) {
        surfaces.push(dotsBox);
    }

    if (toggle) {
        surfaces.push(toggle);
    }

    function onControls(node) {
        return !!(node && node.closest
            && node.closest('[data-hero-dots], [data-hero-pause]'));
    }

    for (var s = 0; s < surfaces.length; s++) {
        surfaces[s].addEventListener('pointerenter', stop);
        surfaces[s].addEventListener('pointerleave', start);
        surfaces[s].addEventListener('focusin', stop);
        surfaces[s].addEventListener('focusout', function (event) {
            if (!onControls(event.relatedTarget)) {
                start();
            }
        });
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stop();
        } else {
            start();
        }
    });

    paint();
    start();
})();
