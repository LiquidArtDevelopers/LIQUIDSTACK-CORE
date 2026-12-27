import '../../scss/showroom/particles.scss';
import initAniBackground01 from '../resources/_aniBackground01.js';
import initSectionParticles01 from '../resources/_sectionParticles01.js';
import initSectionParticles02 from '../resources/_sectionParticles02.js';
import { initModuleBubbleCloud01 } from '../resources/_moduleBubbleCloud01.js';
import { initModuleBubbleCloud02 } from '../resources/_moduleBubbleCloud02.js';

export default function initShowroomParticles() {
  initAniBackground01();
  initSectionParticles01();
  const disposeParticles = initSectionParticles02();
  const disposeCloud = initModuleBubbleCloud01();
  const disposeMagneticCloud = initModuleBubbleCloud02();
  return () => {
    disposeParticles();
    disposeMagneticCloud();
    disposeCloud();
  };
}
