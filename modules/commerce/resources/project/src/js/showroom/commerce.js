import '../../scss/showroom/commerce.scss';
import {
  initCommerce,
} from '../resources/_commerce.js';
import {
  initSectionCommerceSlider01,
} from '../resources/_sectionCommerceSlider01.js';
import {
  initSectionCommerceStock01,
} from '../resources/_sectionCommerceStock01.js';

const cleanupCommerce = initCommerce(document);
const cleanupCommerceSlider01 = initSectionCommerceSlider01(document);
const cleanupCommerceStock01 = initSectionCommerceStock01(document);

// The optional course catalogue is only installed for projects using scheduled
// services. Keep the showroom independent of the portal, accounts and checkout.
const courseDemo = document.querySelector('[data-course-catalog-demo] [data-course-catalog01]');
let disposed = false;
if (courseDemo) {
  const optional = import.meta.glob([
    '../resources/_moduleCourseCatalog01*.js',
    '../../scss/resources/_moduleCourseCatalog01*.scss',
  ]);
  const loadCatalog = optional['../resources/_moduleCourseCatalog01.js'];
  const loadStyles = optional['../../scss/resources/_moduleCourseCatalog01.scss'];
  const locale = courseDemo.dataset.locale;
  const t = (es, eu) => locale === 'eu' ? eu : es;
  const root = courseDemo.querySelector('[data-panel]');
  const unavailable = () => {
    if (!disposed) root.textContent = t('Vista previa no disponible.', 'Aurrebista ez dago erabilgarri.');
  };
  if (loadCatalog && loadStyles) {
    Promise.all([loadCatalog(), loadStyles()]).then(([{ initCourseCatalog }]) => {
      if (disposed || !root.isConnected) return;
      const group = {
        channel: 'example', amount: 6900, member_price: 6900, capacity: 15, category: t('Arte', 'Artea'),
        venue: t('Centro', 'Zentroa'), room: t('Aula 1', '1. gela'), active: true,
        starts: '2027-01-04', ends: '2027-03-26',
      };
      initCourseCatalog({
        root, t, canReserve: () => false,
        config: { locale, timeZone: 'UTC', catalogView: 'week', catalogHeadingLevel: 3 },
      }).calendar({
        now: Date.parse('2027-01-04T12:00Z') / 1000, sales: false, bookings: [], cart: [],
        groups: [
          { ...group, id: 1, title: t('Dibujo', 'Marrazketa'), label: 'A', free: 8,
            slots: [{ day: 1, from: '10:00', to: '11:00' }] },
          { ...group, id: 2, title: t('Fotografía', 'Argazkilaritza'), label: 'B', free: 1,
            slots: [{ day: 3, from: '18:00', to: '19:30' }] },
        ],
      }, 'example');
    }).catch(unavailable);
  } else {
    unavailable();
  }
}

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    disposed = true;
    courseDemo?.querySelector('[data-panel]')?.replaceChildren();
    cleanupCommerceStock01();
    cleanupCommerceSlider01();
    cleanupCommerce();
  });
}

export default function initShowroomCommerce() {}
