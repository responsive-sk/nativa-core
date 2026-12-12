<!--
  ExclusiveFaq.svelte — the island's one behaviour.

  PHP renders `<details>` items, so the page is complete without this file:
  each question opens on its own, with no script and no network. This
  component adds the rule a `<details>` list cannot express in HTML alone:
  one answer open at a time, and the open state moves to the panel the reader
  chose.

  It renders nothing. Mounting over a document the server wrote is the whole
  point: a component that rendered its own copy of the questions would be a
  second source of the markup, and the two would drift the first time a
  translator changed a label.
-->
<script lang="ts">
  let { root }: { root: HTMLElement } = $props();

  $effect(() => {
    const items = Array.prototype.slice.call(
      root.querySelectorAll('details.is-faq__item'),
    ) as HTMLDetailsElement[];

    // The hint under the list is hidden in the server markup so a reader
    // without scripts is never promised behaviour they will not get.
    const hint = root.parentElement?.querySelector('[data-iskra-hint]');
    hint?.removeAttribute('hidden');

    const onToggle = (event: Event): void => {
      const opened = event.currentTarget as HTMLDetailsElement;

      if (!opened.open) {
        return;
      }

      for (const item of items) {
        if (item !== opened && item.open) {
          item.open = false;
        }
      }
    };

    for (const item of items) {
      item.addEventListener('toggle', onToggle);
    }

    return () => {
      for (const item of items) {
        item.removeEventListener('toggle', onToggle);
      }
    };
  });
</script>
