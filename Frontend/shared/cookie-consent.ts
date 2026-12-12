/**
 * cookie-consent.ts: one consent banner for every theme.
 *
 * The banner is created here, not in a theme template, so a theme gets it by
 * importing this module and its stylesheet. The classes carry the `ncc-`
 * prefix (Nativa cookie consent) because they are a contract between this
 * file and its stylesheet, not a theme's private vocabulary. A theme changes
 * the colours through the `--ncc-*` variables rather than through a second
 * copy of the behaviour.
 *
 * ## Why the banner waits for a scroll
 *
 * The banner is deliberately not shown on load. It appears on the first
 * TRUSTED scroll event, so a script-driven scroll (`window.scrollTo`, an
 * anchor jump, a headless check) does not open it, and a reader who never
 * moves past the first screen is not interrupted by it. `Event.isTrusted` is
 * the test: only the user agent can mark an event trusted, so a dispatched
 * `scroll` measures as false. The banner then stays until a choice is made.
 *
 * ## What a choice means
 *
 * The choice is stored in a first-party cookie named
 * `nativa-cookie-consent`, with `Path=/`, `SameSite=Lax`, `Secure` on an
 * https page and a 180 day lifetime, so the record outlives the browser
 * session and the server can read it while it renders the page. A session
 * store would lose the decision when the browser closes and ask again on
 * every visit, which is not what a consent record is for.
 *
 * The cookie carries the policy version the choice was made against, as
 * URL-encoded JSON. A newer version asks again, because a changed policy is
 * a new question. The choice is also written to
 * `<html data-cookie-consent="accepted|declined">` and announced as the
 * `nativa:cookie-consent` custom event, so a consumer does not have to read
 * the cookie to know what the reader allowed.
 *
 * The policy link defaults to this tree's seeded privacy page per locale; a
 * deployment that serves another path overrides it with
 * `<html data-cookie-consent-policy="/path">`.
 *
 * The TypeScript target is ES2015, so optional chaining and nullish
 * coalescing compile away and the emitted bundle keeps the Chrome 70
 * baseline.
 */

type Choice = 'accepted' | 'declined'

type StoredConsent = {
  version: number
  choice: Choice
  at: string
}

const COOKIE_NAME = 'nativa-cookie-consent'
// 180 days, the usual re-ask window for a consent record.
const COOKIE_MAX_AGE = 15552000
const POLICY_VERSION = 1
const EVENT_NAME = 'nativa:cookie-consent'
const OPEN_CLASS = 'ncc-banner--open'
const ATTRIBUTE = 'data-cookie-consent'

const locale = (document.documentElement.lang || 'sk').toLowerCase()
const slovak = 0 === locale.indexOf('sk')
const labels = {
  region: slovak ? 'Súhlas s cookies' : 'Cookie consent',
  text: slovak
    ? 'Používame nevyhnutné cookies, aby stránka fungovala. Analytické a marketingové cookies zapneme iba s vaším súhlasom.'
    : 'We use essential cookies to make this site work. Analytics and marketing cookies are only set with your consent.',
  policy: slovak ? 'Zásady ochrany osobných údajov' : 'Privacy policy',
  decline: slovak ? 'Iba nevyhnutné' : 'Essential only',
  accept: slovak ? 'Prijať všetky' : 'Accept all',
}

/**
 * The cookie's value, decoded, or null when the cookie is absent or cannot be
 * decoded. `document.cookie` holds one `name=value` pair per cookie, and an
 * encoded value keeps `=` out of it, so the first `=` is the separator.
 */
function readCookie(): string | null {
  const all = document.cookie

  if ('' === all) {
    return null
  }

  const pairs = all.split('; ')

  for (let index = 0; index < pairs.length; index++) {
    const pair = pairs[index]
    const split = pair.indexOf('=')

    if (0 >= split || COOKIE_NAME !== pair.slice(0, split)) {
      continue
    }

    try {
      return decodeURIComponent(pair.slice(split + 1))
    } catch {
      return null
    }
  }

  return null
}

/**
 * The stored choice, or null when there is none, it is unreadable, or it was
 * made against an older policy. A browser that blocks the cookie reads as no
 * record, so the banner simply asks again.
 */
function readConsent(): Choice | null {
  const raw = readCookie()

  if (null === raw) {
    return null
  }

  let parsed: StoredConsent | null = null

  try {
    parsed = JSON.parse(raw) as StoredConsent
  } catch {
    return null
  }

  if (null === parsed || POLICY_VERSION !== parsed.version) {
    return null
  }

  return 'accepted' === parsed.choice || 'declined' === parsed.choice ? parsed.choice : null
}

function storeConsent(choice: Choice): void {
  const record: StoredConsent = {
    version: POLICY_VERSION,
    choice,
    at: new Date().toISOString(),
  }
  const secure = 'https:' === window.location.protocol ? '; Secure' : ''

  // A browser that refuses the cookie still gets the banner dismissed for
  // this page view; the next visit asks again, which is the harmless
  // direction.
  document.cookie =
    COOKIE_NAME +
    '=' +
    encodeURIComponent(JSON.stringify(record)) +
    '; Path=/; Max-Age=' +
    COOKIE_MAX_AGE +
    '; SameSite=Lax' +
    secure
}

/** Tell the page what was chosen, through both the attribute and the event. */
function publish(choice: Choice): void {
  document.documentElement.setAttribute(ATTRIBUTE, choice)
  document.dispatchEvent(
    new CustomEvent(EVENT_NAME, {
      detail: { choice },
      bubbles: true,
    }),
  )
}

function policyHref(): string {
  const override = document.documentElement.getAttribute('data-cookie-consent-policy')

  if (null !== override && '' !== override) {
    return override
  }

  return slovak ? '/ochrana-osobnych-udajov' : '/en/privacy'
}

function createButton(choice: Choice, label: string, modifier: string): HTMLButtonElement {
  const button = document.createElement('button')

  button.type = 'button'
  button.className = 'ncc-banner__button' + modifier
  button.textContent = label
  button.setAttribute('data-consent', choice)
  button.addEventListener('click', (): void => {
    choose(choice)
  })

  return button
}

let banner: HTMLElement | null = null

function createBanner(): HTMLElement {
  const root = document.createElement('section')
  const text = document.createElement('p')
  const actions = document.createElement('div')
  const policy = document.createElement('a')

  root.className = 'ncc-banner'
  root.hidden = true
  root.setAttribute('role', 'region')
  root.setAttribute('aria-label', labels.region)

  text.className = 'ncc-banner__text'
  text.textContent = labels.text

  actions.className = 'ncc-banner__actions'

  policy.className = 'ncc-banner__policy'
  policy.href = policyHref()
  policy.textContent = labels.policy

  actions.append(
    policy,
    createButton('declined', labels.decline, ' ncc-banner__button--quiet'),
    createButton('accepted', labels.accept, ''),
  )
  root.append(text, actions)

  return root
}

function choose(choice: Choice): void {
  storeConsent(choice)
  publish(choice)

  if (null === banner) {
    return
  }

  banner.classList.remove(OPEN_CLASS)

  const dismissed = banner
  window.setTimeout((): void => {
    dismissed.hidden = true
  }, 240)
}

function open(): void {
  if (null === banner || !banner.hidden) {
    return
  }

  banner.hidden = false
  // Read the laid-out box once so the opening transition starts from the
  // closed transform rather than being skipped as a same-frame change.
  void banner.offsetWidth
  banner.classList.add(OPEN_CLASS)
}

/**
 * Arm the banner for the current document. Safe to call on every page: a
 * reader with a stored choice gets the announcement and no banner, and the
 * module adds nothing else to the page.
 */
export function initCookieConsent(): void {
  if (null === document.body) {
    return
  }

  const stored = readConsent()

  if (null !== stored) {
    publish(stored)
    return
  }

  banner = createBanner()
  document.body.append(banner)

  const onScroll = (event: Event): void => {
    if (!event.isTrusted) {
      return
    }

    // A scroll restored to the top is not movement past the first screen.
    if (0 === window.scrollX && 0 === window.scrollY) {
      return
    }

    window.removeEventListener('scroll', onScroll)
    open()
  }

  window.addEventListener('scroll', onScroll, { passive: true })
}
