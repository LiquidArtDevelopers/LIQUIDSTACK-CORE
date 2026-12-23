import './_global.js';
import '../scss/calendar.scss';
import initGrid, {cleanupModuleCalendarGrid01, calendarBlueprint, isCalendarCategoryCss} from './resources/_moduleCalendarGrid01.js';
import initSlider, {cleanupSectionCalendarSlider01} from './resources/_sectionCalendarSlider01.js';
import {updateLanguageMetadata} from './resources/_languageCatalog.mjs';
import initCalendarInlineEditing, {cleanupCalendarInlineEditing} from './resources/_calendarInlineEditing.js';

const cleanup = () => { cleanupModuleCalendarGrid01(); cleanupSectionCalendarSlider01(); cleanupCalendarInlineEditing(); };
const initialize = (scope = document) => { initGrid(scope); initSlider(scope); initCalendarInlineEditing(scope); };
const onLanguageChange = () => initialize();
const updated = event => {
  const source = event.detail?.sourceDocument;
  if (source) {
    const collection = event.detail?.root?.dataset.calendarCollection || '';
    const hero = document.querySelector('.heroCalendar01[data-language-ssr-region]');
    const nextHero = hero && source.getElementById(hero.id);
    if (!collection && nextHero?.matches('.heroCalendar01[data-language-ssr-region]')) hero.replaceWith(calendarBlueprint(nextHero));
    const canonical = source.querySelector('link[rel="canonical"]')?.href;
    if (!collection && canonical) updateLanguageMetadata(document, window.__APP_CONFIG__ || {}, canonical, document.documentElement.lang, source);
    for (const current of document.querySelectorAll('[data-calendar-slider]')) {
      if (collection && current.dataset.calendarCollection !== collection) continue;
      const next = source.getElementById(current.id); if (!next?.matches('[data-calendar-slider]')) continue;
      cleanupSectionCalendarSlider01(current); current.replaceWith(calendarBlueprint(next));
    }
    const owner = collection ? `[data-calendar-color-owner="${CSS.escape(collection)}"]` : ':not([data-calendar-color-owner])';
    const css = source.querySelector(`[data-calendar-category-colors]${owner}`)?.textContent || '';
    if (isCalendarCategoryCss(css)) {
      const style = document.querySelector(`[data-calendar-category-colors]${owner}`); if (style) style.textContent = css;
    }
  }
  initialize();
};
initialize();
window.addEventListener('app:beforelanguagechange', cleanup);
window.addEventListener('app:languagechange', onLanguageChange);
document.addEventListener('liquidstack:calendar-updated', updated);
if (import.meta.hot) import.meta.hot.dispose(() => {
  cleanup(); window.removeEventListener('app:beforelanguagechange', cleanup); window.removeEventListener('app:languagechange', onLanguageChange); document.removeEventListener('liquidstack:calendar-updated', updated);
});
