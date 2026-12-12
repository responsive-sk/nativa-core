/**
 * nativa.ts — nativa theme frontend entry.
 *
 * One self-contained bundle for the deferred `<script>`. The theme was built
 * build-free on purpose, so this entry carries two behaviours: the TOC
 * scrollspy that marks the section a reader is inside, and the shared date
 * picker every theme now bundles. Everything else the theme does is CSS or a
 * kernel-inlined handler: the sticky header, the phone menu and the
 * dark/light switch, so none of it belongs here.
 *
 * The stylesheets imported below ARE `modules/Themes/Nativa/assets/critical/`,
 * not copies: one design, one file each, and the build cannot fall behind the
 * fallback. `nativa-form.css` is the generated form block, whose classes the
 * Forms module builds from this theme's `na-` prefix; without it a contact
 * form lands as browser defaults inside a designed page. Keep the bundle
 * independent from the other theme stylesheets; the PHP layout selects it
 * through AssetManager('nativa').
 */

import '../../../../modules/Themes/Nativa/assets/critical/nativa.css'
import '../../../../modules/Themes/Nativa/assets/critical/nativa-form.css'
import '../../../../modules/Themes/Nativa/assets/critical/nativa-comments.css'
import '../../../../modules/Themes/Nativa/assets/critical/nativa-questions.css'
import { initNaTocScrollspy } from './na-toc-scrollspy'
import '../../../shared/date-picker.css'
import { initDatePickers } from '../../../shared/date-picker'
import '../../../shared/gallery-lightbox.css'
import { initGalleryLightbox } from '../../../shared/gallery-lightbox'
import '../../../shared/cookie-consent.css'
import { initCookieConsent } from '../../../shared/cookie-consent'

const onDomReady = (): void => {
  initNaTocScrollspy()
  initDatePickers()
  initGalleryLightbox()
  initCookieConsent()
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', onDomReady)
} else {
  onDomReady()
}
