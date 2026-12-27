import '../../scss/showroom/media.scss';
import initArt19 from '../resources/_art19.js';
import initArtSlider01 from '../resources/_artSlider01.js';
import initArtSlider02 from '../resources/_artSlider02.js';
import initModuleVideo01 from '../resources/_moduleVideo01.js';
import initModuleInstagram01 from '../resources/_moduleInstagram01.js';

let disposeInstagram;
let disposeSliders;

export default function initShowroomMedia() {
  disposeInstagram?.();
  disposeInstagram = initModuleInstagram01();
  initModuleVideo01();
  initArt19();
  disposeSliders?.();
  disposeSliders = initArtSlider01();
  initArtSlider02();
}

if (import.meta.hot) import.meta.hot.dispose(() => {
  disposeInstagram?.();
  disposeSliders?.();
});
