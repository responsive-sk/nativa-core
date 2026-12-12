/**
 * ohniva.ts: the client theme's Vite entry.
 *
 * The critical stylesheets are the module's own files, imported rather than
 * copied: one design, one source, and the build cannot fall behind the
 * no-build fallback. The form block lives here because its markup carries the
 * theme prefix. The IE6 sheet is inlined for every browser and matches nothing
 * outside `.oh-ie6`, which is what the kernel's single document can do without
 * a conditional comment. The shiv and the slide rotation stay in the inline
 * script `themeInitScript()` serves, because both have to run before the body;
 * the date picker and the gallery lightbox are behaviour a parsed page needs,
 * so they ride this deferred bundle with every other theme's copy.
 */

import '../../../../modules/Themes/Ohniva/assets/critical/cascade-ohniva.css'
import '../../../../modules/Themes/Ohniva/assets/critical/ohniva.css'
import '../../../../modules/Themes/Ohniva/assets/critical/ohniva-ie6.css'
import './form.css'
import '../../../shared/date-picker.css'
import { initDatePickers } from '../../../shared/date-picker'
import '../../../shared/gallery-lightbox.css'
import { initGalleryLightbox } from '../../../shared/gallery-lightbox'
import '../../../shared/cookie-consent.css'
import { initCookieConsent } from '../../../shared/cookie-consent'

initDatePickers()
initGalleryLightbox()
initCookieConsent()
