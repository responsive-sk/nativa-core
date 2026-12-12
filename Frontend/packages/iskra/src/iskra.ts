/**
 * iskra.ts — the theme's entry, and the whole of its client-side surface.
 *
 * One mount point, one component, no router and no styles: the document is
 * PHP's, and this file only adds the interaction the document asks for. A
 * page without `[data-iskra-faq]` (every surface except the homepage) still
 * gets the menu, and a page whose shell has no nav gets neither.
 *
 * The menu is plain DOM rather than a second component: it toggles one
 * attribute the stylesheet reads, with no state the page has to render. The
 * component is reserved for the FAQ, where the rule is about the list itself.
 *
 * ES2015-safe on the Chrome 70 baseline: no `?.`, no `??`, nothing the
 * factory's target would have to lower.
 */
import { mount } from 'svelte';
import ExclusiveFaq from './ExclusiveFaq.svelte';

/**
 * The narrow-screen menu: presence first, then the attribute.
 *
 * The button is rendered by PHP and hidden by CSS. Adding
 * `data-iskra-menu-ready` is what reveals it and collapses the inline nav, so
 * a reader who runs no script keeps the wrapped nav and no dead button. The
 * open state is one attribute on `<html>`, which is the only state the sheet
 * needs and the only state the button reports through `aria-expanded`.
 */
const menu = document.querySelector('[data-iskra-menu]');
const nav = document.getElementById('is-nav');

if (menu instanceof HTMLButtonElement && nav instanceof HTMLElement) {
  const root = document.documentElement;

  const setOpen = (open: boolean): void => {
    if (open) {
      root.setAttribute('data-iskra-menu-open', '');
    } else {
      root.removeAttribute('data-iskra-menu-open');
    }

    menu.setAttribute('aria-expanded', open ? 'true' : 'false');
  };

  const isOpen = (): boolean => menu.getAttribute('aria-expanded') === 'true';

  root.setAttribute('data-iskra-menu-ready', '');

  menu.addEventListener('click', () => setOpen(!isOpen()));

  // Following a link navigates, and a sheet left open over the new page would
  // be the browser restoring a state the reader already left.
  nav.addEventListener('click', (event: Event): void => {
    if (event.target instanceof HTMLAnchorElement) {
      setOpen(false);
    }
  });

  document.addEventListener('keydown', (event: KeyboardEvent): void => {
    if (event.key === 'Escape' && isOpen()) {
      setOpen(false);
      menu.focus();
    }
  });
}

const faq = document.querySelector('[data-iskra-faq]');

if (faq instanceof HTMLElement) {
  // Mounted on a detached target: the component owns behaviour and adds no
  // node to the document, so the markup stays exactly what PHP wrote.
  mount(ExclusiveFaq, { target: document.createElement('div'), props: { root: faq } });
}
