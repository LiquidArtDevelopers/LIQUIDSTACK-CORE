import '../../scss/showroom/forms-interactive.scss';
import initModuleForm01 from '../resources/_moduleForm01.js';
import initModuleBirthCategory01 from '../resources/_moduleBirthCategory01.js';
import initArtAccordion01 from '../resources/_artAccordion01.js';
import initArtAccordion02 from '../resources/_artAccordion02.js';
import initGlobalForm from '../resources/_globalForm.js';
import initModuleFormContact from '../resources/_moduleFormContact.js';
import initModuleContactMessage01 from '../resources/_moduleContactMessage01.js';
import initModuleFormAuth from '../resources/_moduleFormAuth.js';
import initModuleFormAuth02 from '../resources/_moduleFormAuth02.js';
import initSectTabs01 from '../resources/_sectTabs01.js';
import initModuleReleaseNotice01 from '../resources/_moduleReleaseNotice01.js';

let moduleForm01Cleanup = null;
let contactMessageCleanup = null;
let releaseNoticeCleanup = null;
let moduleBirthCategory01Cleanup = null;

export default function initShowroomFormsInteractive() {
  moduleBirthCategory01Cleanup?.();
  moduleBirthCategory01Cleanup = initModuleBirthCategory01();
  moduleForm01Cleanup?.();
  moduleForm01Cleanup = initModuleForm01();
  initSectTabs01();
  initGlobalForm();
  releaseNoticeCleanup?.();
  releaseNoticeCleanup = initModuleReleaseNotice01();
  initModuleFormContact();
  contactMessageCleanup?.();
  contactMessageCleanup = initModuleContactMessage01();
  initModuleFormAuth();
  initModuleFormAuth02();
  initArtAccordion01();
  initArtAccordion02();
}

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    moduleBirthCategory01Cleanup?.();
    moduleBirthCategory01Cleanup = null;
    moduleForm01Cleanup?.();
    moduleForm01Cleanup = null;
    contactMessageCleanup?.();
    contactMessageCleanup = null;
    releaseNoticeCleanup?.();
    releaseNoticeCleanup = null;
  });
}
