import '../../scss/showroom/particles.scss';
import initAniBackground01 from '../resources/_aniBackground01.js';
import initSectionParticles01 from '../resources/_sectionParticles01.js';
import { initModuleBubbleCloud01 } from '../resources/_moduleBubbleCloud01.js';

export default function initShowroomParticles() {
  initAniBackground01();
  initSectionParticles01();
  return initModuleBubbleCloud01();
}
