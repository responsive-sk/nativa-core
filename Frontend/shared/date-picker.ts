/**
 * date-picker.ts: one locale-aware date control for every theme.
 *
 * A native `input type=date` formats by the BROWSER locale, so a Slovak page
 * on an English browser still offers mm/dd/yyyy. This module keeps the native
 * control when no bundle runs and, when it does, replaces it with a text field
 * in the page's language plus a calendar popover. The ISO value travels in the
 * hidden input the server named, so the form contract does not change.
 *
 * The markup is shared on purpose: every theme imports this file and
 * `date-picker.css`, and a theme changes the colours through the `--ndp-*`
 * variables rather than through a second copy of the behaviour. The classes
 * carry the `ndp-` prefix (Nativa date picker) because they are a contract
 * between this file and its stylesheet, not a theme's private vocabulary.
 *
 * Chrome 70 baseline: no optional chaining, no `??`, no module imports at
 * runtime. The bundle target is ES2015 and the deferred script is classic.
 */

const locale = (document.documentElement.lang || 'sk').toLowerCase()
const slovak = locale.indexOf('sk') === 0
const months: string[] = slovak
  ? ['január', 'február', 'marec', 'apríl', 'máj', 'jún', 'júl', 'august', 'september', 'október', 'november', 'december']
  : ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
const weekdays: string[] = slovak
  ? ['Po', 'Ut', 'St', 'Št', 'Pi', 'So', 'Ne']
  : ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su']
const words = {
  open: slovak ? 'Otvoriť kalendár' : 'Open calendar',
  calendar: slovak ? 'Kalendár' : 'Calendar',
  previous: slovak ? 'Predchádzajúci mesiac' : 'Previous month',
  next: slovak ? 'Nasledujúci mesiac' : 'Next month',
  today: slovak ? 'Dnes' : 'Today',
  clear: slovak ? 'Vymazať' : 'Clear',
  placeholder: slovak ? 'dd. mm. rrrr' : 'dd/mm/yyyy',
}

let nextIndex = 0
let started = false

function pad(value: number): string {
  return (value < 10 ? '0' : '') + value
}

function iso(date: Date): string {
  return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
}

function fromIso(value: string): Date | null {
  const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || '')

  if (parts === null) {
    return null
  }

  const year = Number(parts[1])
  const month = Number(parts[2]) - 1
  const day = Number(parts[3])
  const date = new Date(year, month, day, 12, 0, 0, 0)

  if (date.getFullYear() !== year || date.getMonth() !== month || date.getDate() !== day) {
    return null
  }

  return date
}

function fromText(value: string): Date | null {
  const text = (value || '').replace(/^\s+|\s+$/g, '').replace(/\s+/g, ' ')
  let parts = /^(\d{1,2})[./\s]+(\d{1,2})[./\s]+(\d{4})$/.exec(text)

  if (parts !== null) {
    return fromIso(parts[3] + '-' + pad(Number(parts[2])) + '-' + pad(Number(parts[1])))
  }

  parts = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(text)

  return parts === null
    ? null
    : fromIso(parts[1] + '-' + pad(Number(parts[2])) + '-' + pad(Number(parts[3])))
}

function displayed(date: Date): string {
  return slovak
    ? pad(date.getDate()) + '. ' + pad(date.getMonth() + 1) + '. ' + date.getFullYear()
    : pad(date.getDate()) + '/' + pad(date.getMonth() + 1) + '/' + date.getFullYear()
}

function spoken(date: Date): string {
  return slovak
    ? date.getDate() + '. ' + months[date.getMonth()] + ' ' + date.getFullYear()
    : months[date.getMonth()] + ' ' + date.getDate() + ', ' + date.getFullYear()
}

function node<K extends keyof HTMLElementTagNameMap>(tag: K, className: string, text?: string): HTMLElementTagNameMap[K] {
  const element = document.createElement(tag)

  element.className = className

  if (text !== undefined) {
    element.appendChild(document.createTextNode(text))
  }

  return element
}

function enhanceDate(input: HTMLInputElement, index: number): void {
  const field = input.parentElement
  const name = input.getAttribute('name')

  if (field === null || name === null || name === '') {
    return
  }

  const initial = fromIso(input.value)
  let selected = initial
  let view = initial ? new Date(initial.getTime()) : new Date()
  let opened = false

  field.classList.add('ndp-field')
  input.setAttribute('type', 'text')
  input.removeAttribute('name')
  input.setAttribute('autocomplete', 'off')
  input.setAttribute('inputmode', 'numeric')
  input.placeholder = words.placeholder
  input.value = initial ? displayed(initial) : ''

  // The field wrapper also holds the label, so it cannot anchor a control that
  // must sit on the input. A block around the input alone keeps the toggle and
  // the popover on the control while the label stays where the form put it.
  const anchor = document.createElement('span')
  anchor.className = 'ndp-anchor'
  field.insertBefore(anchor, input)
  anchor.appendChild(input)

  const hidden = document.createElement('input')
  hidden.type = 'hidden'
  hidden.name = name
  hidden.value = initial ? iso(initial) : ''
  field.insertBefore(hidden, anchor)

  const toggle = node('button', 'ndp-toggle')
  toggle.type = 'button'
  toggle.setAttribute('aria-label', words.open)
  toggle.setAttribute('aria-expanded', 'false')
  toggle.setAttribute('aria-controls', 'ndp-date-' + index)
  toggle.innerHTML = '<svg width="18" height="18" viewBox="0 0 18 18" aria-hidden="true" focusable="false">'
    + '<rect x="1.5" y="3.5" width="15" height="13" rx="2" fill="none" stroke="currentColor" stroke-width="1.5"></rect>'
    + '<path d="M1.5 7.5h15M5.5 1.5v4M12.5 1.5v4" fill="none" stroke="currentColor" stroke-width="1.5"></path>'
    + '</svg>'

  const popover = node('div', 'ndp-popover')
  popover.id = 'ndp-date-' + index
  popover.hidden = true
  popover.setAttribute('role', 'dialog')
  popover.setAttribute('aria-label', words.calendar)

  const head = node('div', 'ndp-head')
  const previous = node('button', 'ndp-nav', '‹')
  previous.type = 'button'
  previous.setAttribute('aria-label', words.previous)
  const title = node('p', 'ndp-title')
  title.setAttribute('aria-live', 'polite')
  const next = node('button', 'ndp-nav', '›')
  next.type = 'button'
  next.setAttribute('aria-label', words.next)
  head.appendChild(previous)
  head.appendChild(title)
  head.appendChild(next)

  const week = node('div', 'ndp-week')

  for (let dayName = 0; dayName < weekdays.length; dayName++) {
    week.appendChild(node('span', 'ndp-weekday', weekdays[dayName]))
  }

  const grid = node('div', 'ndp-grid')
  const footer = node('div', 'ndp-foot')
  const todayButton = node('button', 'ndp-action', words.today)
  todayButton.type = 'button'
  const clearButton = node('button', 'ndp-action', words.clear)
  clearButton.type = 'button'
  footer.appendChild(todayButton)
  footer.appendChild(clearButton)

  popover.appendChild(head)
  popover.appendChild(week)
  popover.appendChild(grid)
  popover.appendChild(footer)
  anchor.appendChild(toggle)
  anchor.appendChild(popover)

  function render(): void {
    const year = view.getFullYear()
    const month = view.getMonth()
    const first = new Date(year, month, 1, 12, 0, 0, 0)
    const offset = (first.getDay() + 6) % 7
    const total = new Date(year, month + 1, 0, 12, 0, 0, 0).getDate()
    const today = iso(new Date())

    title.textContent = months[month].charAt(0).toUpperCase() + months[month].slice(1) + ' ' + year
    grid.innerHTML = ''

    for (let day = 0; day < offset; day++) {
      grid.appendChild(node('span', 'ndp-blank'))
    }

    for (let day = 1; day <= total; day++) {
      const button = node('button', 'ndp-day', String(day))
      button.type = 'button'
      button.setAttribute('data-date', year + '-' + pad(month + 1) + '-' + pad(day))
      button.setAttribute('aria-label', spoken(new Date(year, month, day, 12, 0, 0, 0)))

      if (button.getAttribute('data-date') === today) {
        button.classList.add('ndp-day--today')
      }

      if (selected !== null && button.getAttribute('data-date') === iso(selected)) {
        button.classList.add('ndp-day--selected')
      }

      grid.appendChild(button)
    }
  }

  function focusDay(date: Date): void {
    view = new Date(date.getTime())
    render()
    const button = grid.querySelector<HTMLButtonElement>('[data-date="' + iso(date) + '"]')

    if (button !== null) {
      button.focus()
    }
  }

  function close(): void {
    opened = false
    popover.hidden = true
    toggle.setAttribute('aria-expanded', 'false')
  }

  function choose(date: Date): void {
    selected = date
    hidden.value = iso(date)
    input.value = displayed(date)
    input.removeAttribute('aria-invalid')
    close()
    input.focus()
  }

  function open(): void {
    if (opened) {
      return
    }

    opened = true
    view = selected ? new Date(selected.getTime()) : new Date()
    render()
    popover.hidden = false
    toggle.setAttribute('aria-expanded', 'true')
    focusDay(selected || new Date())
  }

  toggle.addEventListener('click', () => {
    if (opened) {
      close()
      input.focus()
    } else {
      open()
    }
  })

  input.addEventListener('click', open)

  input.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'ArrowDown' || event.key === 'Enter') {
      event.preventDefault()
      open()
    } else if (event.key === 'Escape') {
      close()
    }
  })

  input.addEventListener('input', () => {
    const date = fromText(input.value)

    hidden.value = date ? iso(date) : ''

    if (date !== null) {
      selected = date
    }
  })

  input.addEventListener('blur', () => {
    const date = fromText(input.value)

    if (date !== null) {
      selected = date
      hidden.value = iso(date)
      input.value = displayed(date)
    } else if (input.value.replace(/\s+/g, '') === '') {
      selected = null
      hidden.value = ''
      input.value = ''
    }
  })

  grid.addEventListener('click', (event: Event) => {
    let target = event.target as HTMLElement | null

    while (target !== null && target !== grid && target.getAttribute('data-date') === null) {
      target = target.parentElement
    }

    if (target !== null && target !== grid) {
      const date = fromIso(target.getAttribute('data-date') || '')

      if (date !== null) {
        choose(date)
      }
    }
  })

  previous.addEventListener('click', () => {
    view = new Date(view.getFullYear(), view.getMonth() - 1, 1, 12, 0, 0, 0)
    render()
  })

  next.addEventListener('click', () => {
    view = new Date(view.getFullYear(), view.getMonth() + 1, 1, 12, 0, 0, 0)
    render()
  })

  todayButton.addEventListener('click', () => {
    choose(new Date())
  })

  clearButton.addEventListener('click', () => {
    selected = null
    hidden.value = ''
    input.value = ''
    close()
    input.focus()
  })

  popover.addEventListener('keydown', (event: KeyboardEvent) => {
    const moves: Record<string, number> = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }
    const move = moves[event.key]

    if (event.key === 'Escape') {
      close()
      input.focus()
      return
    }

    if (move === undefined) {
      return
    }

    event.preventDefault()
    const current = selected || fromIso(hidden.value) || new Date()
    focusDay(new Date(current.getFullYear(), current.getMonth(), current.getDate() + move, 12, 0, 0, 0))
  })

  document.addEventListener('click', (event: Event) => {
    if (opened && !field.contains(event.target as Node)) {
      close()
    }
  })
}

function enhanceAll(): void {
  const inputs = document.querySelectorAll<HTMLInputElement>('input[type="date"]')

  for (let index = 0; index < inputs.length; index++) {
    enhanceDate(inputs[index], nextIndex++)
  }
}

/**
 * Start the picker once. Safe to call from an entry before the body exists:
 * it waits for DOMContentLoaded, and a second call does nothing.
 */
export function initDatePickers(): void {
  if (started) {
    return
  }

  started = true

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', enhanceAll)
  } else {
    enhanceAll()
  }
}
