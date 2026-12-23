import '../../scss/showroom/modules-sections.scss';
import initModuleImageGrid01 from '../resources/_moduleImageGrid01.js';
import initModuleContacts01 from '../resources/_moduleContacts01.js';

// Vite exposes an empty module set in projects without WebAdmin.
const calendars = import.meta.glob('../resources/_*Calendar*01.js', { eager: true });
import.meta.glob('../../scss/resources/_*Calendar*01.scss', { eager: true });
const { default: initCalendarGrid, calendarBlueprint } = calendars['../resources/_moduleCalendarGrid01.js'] ?? {};
const initCalendarSlider = calendars['../resources/_sectionCalendarSlider01.js']?.default;

let dispose;

export default function initShowroomModulesSections() {
  dispose?.();
  const lifecycle = new AbortController();
  const { signal } = lifecycle;
  let releaseGrid, releaseSlider, releaseImages, releaseContacts;

  const mountCalendar = () => {
    releaseGrid = initCalendarGrid?.();
    releaseSlider = initCalendarSlider?.();
  };
  const unmountCalendar = () => {
    releaseGrid?.();
    releaseSlider?.();
  };
  const mount = () => {
    unmount();
    releaseImages = initModuleImageGrid01();
    releaseContacts = initModuleContacts01();
    mountCalendar();
  };
  const unmount = () => {
    unmountCalendar();
    releaseImages?.();
    releaseContacts?.();
    releaseContacts = undefined;
    releaseImages = releaseGrid = releaseSlider = undefined;
  };
  const onCalendarChange = ({ detail }) => {
    if (!calendarBlueprint || detail?.root?.dataset.calendarCollection !== 'showroom-calendar' || !detail.sourceDocument) return;
    // The native grid replaces its own region. Keep the two sibling demos in sync.
    unmountCalendar();
    for (const id of ['sectionCalendarSlider01-showroom-calendar-86', 'sectionCalendarEvent01-86']) {
      const next = detail.sourceDocument.getElementById(id);
      if (next?.matches('section[data-language-ssr-region]')) {
        document.getElementById(id)?.replaceWith(calendarBlueprint(next));
      }
    }
    mountCalendar();
  };

  document.addEventListener('liquidstack:calendar-updated', onCalendarChange, { signal });
  window.addEventListener('app:beforelanguagechange', unmount, { signal });
  window.addEventListener('app:languagechange', mount, { signal });
  mount();
  dispose = () => {
    lifecycle.abort();
    unmount();
  };
  return dispose;
}

if (import.meta.hot) import.meta.hot.dispose(() => dispose?.());
