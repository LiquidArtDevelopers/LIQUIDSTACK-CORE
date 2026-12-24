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

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    cleanupCommerceStock01();
    cleanupCommerceSlider01();
    cleanupCommerce();
  });
}

export default function initShowroomCommerce() {}
