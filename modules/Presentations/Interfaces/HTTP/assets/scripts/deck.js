const deck = document.querySelector('[data-deck]');

if (deck) {
    const slides = Array.from(deck.querySelectorAll('[data-slide]'));
    const controls = document.querySelector('[data-deck-controls]');
    const notes = document.querySelector('[data-notes]');
    const help = document.querySelector('[data-deck-help]');
    const count = document.querySelector('[data-deck-count]');
    const progress = document.querySelector('[data-deck-progress]');
    const notesButton = document.querySelector('[data-deck-notes]');
    const fullscreenButton = document.querySelector('[data-deck-fullscreen]');
    const playButton = document.querySelector('[data-deck-play]');
    const pauseIcon = document.querySelector('[data-deck-pause-icon]');
    const playIcon = document.querySelector('[data-deck-play-icon]');
    // The panel, the schema and the attribute speak seconds (`0` or 4 to 30);
    // the timer speaks milliseconds. Without the multiply a deck set to 5
    // advanced every 5 ms, raced to its last slide and looked like a deck with
    // no clock at all.
    const interval = (parseInt(deck.getAttribute('data-deck-interval'), 10) || 0) * 1000;
    const reduced = window.matchMedia
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const pauseLabel = deck.getAttribute('data-label-pause') || 'Pause';
    const playLabel = deck.getAttribute('data-label-play') || 'Play';
    let index = 0;
    let timer = null;
    let stopped = !!reduced;

    const clamp = (value) => Math.max(0, Math.min(slides.length - 1, value));

    const show = (next) => {
        index = clamp(next);

        slides.forEach((slide, position) => {
            const active = position === index;
            slide.hidden = !active;
            slide.classList.toggle('pr-slide--active', active);
        });

        deck.setAttribute('data-deck-ready', '');
        document.documentElement.classList.add('pr-deck-ready');

        if (controls) {
            controls.hidden = false;
        }

        if (count) {
            count.textContent = (index + 1) + ' / ' + slides.length;
        }

        if (progress) {
            progress.max = slides.length;
            progress.value = index + 1;
            progress.textContent = (index + 1) + ' / ' + slides.length;
        }

        if (notes) {
            notes.querySelectorAll('[data-note]').forEach((note) => {
                note.hidden = note.getAttribute('data-note') !== 'p' + (index + 1);
            });
        }

        slides.forEach((slide) => {
            slide.querySelectorAll('[data-slide-media]').forEach((video) => {
                video.pause();
            });
        });

        const media = slides[index] ? slides[index].querySelector('[data-slide-media]') : null;

        if (media && !reduced) {
            media.play().catch(() => {});
        }

        restart();

        if (history.replaceState) {
            history.replaceState(null, '', '#p' + (index + 1));
        }
    };

    const clear = () => {
        if (null !== timer) {
            window.clearInterval(timer);
            timer = null;
        }
    };

    const paintButton = () => {
        if (!playButton) {
            return;
        }

        playButton.setAttribute('aria-pressed', stopped ? 'true' : 'false');
        playButton.setAttribute('aria-label', stopped ? playLabel : pauseLabel);

        if (pauseIcon) {
            pauseIcon.hidden = stopped;
        }

        if (playIcon) {
            playIcon.hidden = !stopped;
        }
    };

    const start = () => {
        if (stopped || reduced || interval <= 0) {
            return;
        }

        clear();
        paintButton();
        timer = window.setInterval(() => {
            show(index + 1);
        }, interval);
    };

    const restart = () => {
        if (stopped || reduced || interval <= 0) {
            return;
        }

        if (index >= slides.length - 1) {
            // The end of a deck is a place a talk stops, not one it loops.
            stopped = true;
            clear();
            paintButton();

            return;
        }

        start();
    };

    const toggleClock = () => {
        if (stopped) {
            stopped = false;

            if (index >= slides.length - 1) {
                show(0);

                return;
            }

            start();

            return;
        }

        stopped = true;
        clear();
        paintButton();
    };

    const toggleFullscreen = () => {
        const root = document.documentElement;

        if (document.fullscreenElement) {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            }

            return;
        }

        if (root.requestFullscreen) {
            root.requestFullscreen().catch(() => {});
        }
    };

    const toggleNotes = () => {
        if (!notes) {
            return;
        }

        notes.hidden = !notes.hidden;

        if (notesButton) {
            notesButton.setAttribute('aria-pressed', notes.hidden ? 'false' : 'true');
        }
    };

    const toggleHelp = () => {
        if (!help) {
            return;
        }

        help.hidden = !help.hidden;
    };

    const previous = () => show(index - 1);
    const next = () => show(index + 1);

    const button = (selector, handler) => {
        const element = document.querySelector(selector);

        if (element) {
            element.addEventListener('click', (event) => {
                event.preventDefault();
                handler();
            });
        }
    };

    button('[data-deck-prev]', previous);
    button('[data-deck-next]', next);
    button('[data-deck-fullscreen]', toggleFullscreen);
    button('[data-deck-notes]', toggleNotes);
    button('[data-deck-help-toggle]', toggleHelp);

    if (playButton) {
        playButton.hidden = !!reduced || interval <= 0;
        paintButton();
        playButton.addEventListener('click', (event) => {
            event.preventDefault();
            toggleClock();
        });
    }

    // One pause rule, shared with the landing band's script (hero.js) and the
    // theme sliders: a pointer or a focus pauses the clock only over the
    // controls, never over the stage. The stage is 100svh, so the pointer
    // rests inside it almost by definition, and pausing the whole surface
    // froze the clock on the first move after load. The notes panel is no
    // pause surface: the speaker reads ahead while the talk keeps its tempo.
    // The difference that stays, on purpose: the band loops, while the deck
    // stops on its last slide, because the end of a talk is a place it ends.
    const pauseSurfaces = [];

    if (controls) {
        pauseSurfaces.push(controls);
    }

    if (help) {
        pauseSurfaces.push(help);
    }

    const onControls = (node) => !!(node && node.closest
        && node.closest('[data-deck-controls], [data-deck-help]'));

    pauseSurfaces.forEach((surface) => {
        surface.addEventListener('pointerenter', () => {
            clear();
        });

        surface.addEventListener('pointerleave', () => {
            restart();
        });

        surface.addEventListener('focusin', () => {
            clear();
        });

        surface.addEventListener('focusout', (event) => {
            if (!onControls(event.relatedTarget)) {
                restart();
            }
        });
    });

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            clear();
        } else {
            restart();
        }
    });

    const helpClose = document.querySelector('[data-deck-help-close]');

    if (helpClose) {
        helpClose.addEventListener('click', toggleHelp);
    }

    document.addEventListener('fullscreenchange', () => {
        if (fullscreenButton) {
            fullscreenButton.setAttribute('aria-pressed', document.fullscreenElement ? 'true' : 'false');
        }
    });

    document.addEventListener('keydown', (event) => {
        const target = event.target;
        const typing = target instanceof HTMLElement
            && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));

        if (typing) {
            return;
        }

        const key = event.key;

        if (['ArrowRight', 'ArrowDown', 'PageDown', ' '].includes(key)) {
            event.preventDefault();
            next();

            return;
        }

        if (['ArrowLeft', 'ArrowUp', 'PageUp'].includes(key)) {
            event.preventDefault();
            previous();

            return;
        }

        if ('Home' === key) {
            event.preventDefault();
            show(0);
        }

        if ('End' === key) {
            event.preventDefault();
            show(slides.length - 1);
        }

        if ('f' === key || 'F' === key) {
            event.preventDefault();
            toggleFullscreen();
        }

        if ('p' === key || 'P' === key) {
            event.preventDefault();

            if (playButton) {
                toggleClock();
            }
        }

        if ('n' === key || 'N' === key) {
            event.preventDefault();
            toggleNotes();
        }

        if ('?' === key) {
            event.preventDefault();
            toggleHelp();
        }

        if ('Escape' === key) {
            if (help && !help.hidden) {
                toggleHelp();
            } else if (notes && !notes.hidden) {
                toggleNotes();
            }
        }
    });

    const match = (window.location.hash || '').match(/^#p(\d+)$/);

    if (match) {
        index = clamp(parseInt(match[1], 10) - 1);
    } else {
        index = 0;
    }

    let startX = 0;
    let startY = 0;

    deck.addEventListener('touchstart', (event) => {
        const touch = event.changedTouches[0];

        startX = touch.clientX;
        startY = touch.clientY;
    }, { passive: true });

    deck.addEventListener('touchend', (event) => {
        const touch = event.changedTouches[0];
        const endX = touch.clientX;
        const endY = touch.clientY;
        const deltaX = endX - startX;
        const deltaY = endY - startY;

        if (Math.abs(deltaX) < 40 || Math.abs(deltaX) < Math.abs(deltaY)) {
            return;
        }

        if (deltaX < 0) {
            next();
        } else {
            previous();
        }
    }, { passive: true });

    show(index);
}
