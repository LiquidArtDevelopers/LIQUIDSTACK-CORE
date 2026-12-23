// import cookieClass from "./_cookies.js";
// const cookie = cookieClass.getInstance();


//IMPORTAMOS UN OBJETO CON LA RELACIÓN DE PATHNAME CON RUTA
import rutas from "../../../App/config/rutas.js";
import {
  createLatestLanguageRequestTracker,
  loadLanguageCatalogs,
  navigateToLanguageHref,
  persistLanguagePreference,
  resolveReactiveLanguagePage,
} from "./_languagePreference.mjs";
import { applyLanguageCatalog, updateLanguageMetadata } from './_languageCatalog.mjs';
import { reconcileLanguageStructure } from './_languageStructure.mjs';
const DEFAULT_LANG = import.meta.env.LANG_DEFAULT || "es";
const languageRequests = createLatestLanguageRequestTracker();
const setLocalizedNodeCopy = (node, text) => {
  if (node.tagName === 'A' && node.querySelector('[data-lang]')) return;
  if (node.dataset.langFormat === 'text') node.textContent = text;
  else node.innerHTML = text;
};

// A native redirect after session expiry is an expected SSR fallback.
class LanguageStructureRedirectError extends Error {
  constructor() {
    super('language_structure_redirect');
    this.name = 'LanguageStructureRedirectError';
  }
}

// In-memory only: each locale's native SSR shape is fetched once per document.
// This also avoids issuing redundant form challenges during repeated switches.
const languageDocuments = new Map();
async function loadLanguageDocument(href, language, revision, cacheEnabled = true) {
  const target = new URL(href, location.origin); target.hash = '';
  const load = () => {
    const pending = fetch(target.href, {headers:{Accept:'text/html'}, credentials:'same-origin', cache:'no-store'})
      .then(async response => {
        if (!response.ok || new URL(response.url).origin !== location.origin) throw new Error('language_structure_http_' + response.status);
        // An expired private session may redirect to its login page. Never
        // reconcile that page into the protected URL; use the native SSR link.
        if (response.redirected || new URL(response.url).pathname !== target.pathname) throw new LanguageStructureRedirectError();
        const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
        if (parsed.documentElement.lang !== language || !parsed.querySelector('main')) throw new Error('language_structure_invalid');
        return parsed;
      }).catch(error => {
        if (languageDocuments.get(target.href)?.pending === pending) languageDocuments.delete(target.href);
        throw error;
      });
    return pending;
  };
  if (!cacheEnabled) {
    // Accounts pages contain private documents and short-lived form state.
    // A no-cache read must not leave either in the public in-memory cache.
    languageDocuments.delete(target.href);
    return load();
  }
  if (languageDocuments.get(target.href)?.revision !== revision) {
    languageDocuments.set(target.href, {revision, pending: load()});
  }
  return languageDocuments.get(target.href).pending;
}
// console.log(rutas)


// One delegated, disposable handler; full SSR links remain the network-error fallback.
const bindingKey = Symbol.for('liquidstack.translations.cleanup');
window[bindingKey]?.();
const changeLanguage = async (language, href, historyMode = 'push') => {
  const token = languageRequests.next();
  const picker = document.querySelector('.idiomas');
  picker?.setAttribute('aria-busy', 'true');
  persistLanguagePreference(window.CookieLAD, language);
  try {
    await traduccionClass.getInstance().traducirTodo(language, token, {historyMode, href});
  } catch (error) {
    if (languageRequests.isCurrent(token)) {
      if (!(error instanceof LanguageStructureRedirectError)) {
        console.error('Error al cambiar idioma:', error);
      }
      navigateToLanguageHref(window, href);
    }
  } finally {
    if (languageRequests.isCurrent(token)) picker?.removeAttribute('aria-busy');
  }
};
const onLanguageClick = event => {
  const link = event.target.closest?.('a.btn_idioma');
  if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
    || event.shiftKey || event.altKey || (link.target && link.target !== '_self') || link.hasAttribute('download')
    || window.__APP_CONFIG__?.reactiveLanguage === false) return;
  event.preventDefault();
  if (link.id === document.documentElement.lang && !document.querySelector('.idiomas')?.hasAttribute('aria-busy')) return;
  void changeLanguage(link.id, link.href);
};
const onLanguagePopState = () => {
  const config = window.__APP_CONFIG__;
  if (!config?.reactiveLanguage) return;
  const locale = Object.entries(config.languagePages ?? {}).find(([, page]) => {
    try { return new URL(page.url, location.origin).pathname === location.pathname; } catch { return false; }
  })?.[0];
  if (locale && (locale !== document.documentElement.lang || document.querySelector('.idiomas')?.hasAttribute('aria-busy'))) {
    void changeLanguage(locale, location.href, 'none');
  }
};
document.addEventListener('click', onLanguageClick);
window.addEventListener('popstate', onLanguagePopState);
window[bindingKey] = () => {
  languageRequests.next();
  document.removeEventListener('click', onLanguageClick);
  window.removeEventListener('popstate', onLanguagePopState);
};
if (import.meta.hot) import.meta.hot.dispose(() => window[bindingKey]?.());


export default class traduccionClass {
  constructor() {
    this.navIdioma = "";
    this.idioma = "";
    this.okCookie = false;
    this.jsonIdioma = "";
    this.listadoIdiomas;
  }

  static getInstance() {
    return new traduccionClass();
  }

  getHomeUrl(pathOrigin, idioma) {
    const lang = idioma || DEFAULT_LANG;
    return lang === DEFAULT_LANG ? pathOrigin : `${pathOrigin}/${lang}`;
  }

  resolveLocalizedHref(pathOrigin, idioma, rawHref) {
    const href = typeof rawHref === "string" ? rawHref.trim() : "";

    if (href === "") {
      return this.getHomeUrl(pathOrigin, idioma);
    }

    if (
      href.startsWith("/") ||
      href.startsWith("#") ||
      href.startsWith("?") ||
      href.startsWith("//") ||
      /^[a-z][a-z\d+.-]*:/i.test(href)
    ) {
      return href;
    }

    const lang = idioma || DEFAULT_LANG;
    return `${pathOrigin}/${lang}/${href}`;
  }

  resolveRouteContext(pathActual, currentLang, targetLang = currentLang) {
    const config = window.__APP_CONFIG__;
    if (config?.languagePages) {
      const page = resolveReactiveLanguagePage(config, targetLang, window.location.href);
      return {path: page?.path ?? null, route: page?.route ?? null};
    }
    const currentRoutes = rutas[currentLang] ?? {};
    const targetRoutes = rutas[targetLang] ?? {};
    const decodedPath = decodeURI(pathActual);
    const identity = currentRoutes[decodedPath];
    const matches = Object.entries(targetRoutes).filter(([, route]) => route === identity);
    const directTarget = identity && matches.length === 1 ? matches[0][0] : null;

    if (directTarget) {
      return {
        path: directTarget,
        route: targetRoutes[directTarget] ?? null,
      };
    }

    const category = document.body?.dataset.showroomCategory ?? "";
    if (
      category === ""
      || category === "index"
      || !decodedPath.endsWith(`/${category}`)
    ) {
      return { path: null, route: null };
    }

    const parentPath = decodedPath.slice(0, -(category.length + 1));
    const parentIdentity = currentRoutes[parentPath];
    const parents = Object.entries(targetRoutes).filter(([, route]) => route === parentIdentity);
    const targetParent = parentIdentity && parents.length === 1 ? parents[0][0] : null;

    if (!targetParent) {
      return { path: null, route: null };
    }

    return {
      path: `${targetParent.replace(/\/$/, "")}/${category}`,
      route: targetRoutes[targetParent] ?? null,
    };
  }

  //Función para quitar los estilos al selector de idiomas
  resetearIdioma() {
    this.listadoIdiomas = document.getElementsByClassName("btn_idioma");
    for (const item of this.listadoIdiomas) {
      //recorremos todos los elementos html con esa clase
      item.classList.remove("idioma_select");
      item.removeAttribute('aria-current');
    }
  }

  colorearIdioma() {

    //COGEMOS LA URL ACTUAL
    let pathActual = window.location.pathname;
    // console.log(pathActual)

    //COGEMOS EL IDIOMA DE LA URL ACTUAL
    let arrPathActual = pathActual.split("/");
    // console.log(arrPathActual)
    let pathLang = arrPathActual[1];
    if (pathLang == "" || pathLang.length > 2) {
      pathLang = DEFAULT_LANG;
    }
    const selectLang = document.getElementById(pathLang);
    selectLang?.classList.add("idioma_select");
    selectLang?.setAttribute('aria-current', 'page');
  }

  idiomaNavegador() {
    //cogemos el idioma del navegador por defecto
    this.navIdioma = navigator.language || navigator.userLanguage;
    //console.log(this.navIdioma)
    let idiomaNav;
    if (this.navIdioma == "eu") {
      //console.log("Euskera")
      idiomaNav = "eu";
    } else if (this.navIdioma == "es-ES" || this.navIdioma == "es") {
      //console.log("Castellano")
      idiomaNav = "es";
    } else if (this.navIdioma == "fr-FR" || this.navIdioma == "fr") {
      //console.log("Francés")
      idiomaNav = "fr";
    } else {
      //console.log("desconocido")
      idiomaNav = DEFAULT_LANG;
    }
    return idiomaNav;
  }

  // TODO añadir método para obtener value de un key, debería ser async

  //función para traducir un elemento en concreto.
  traducirUno(datalang) {
    //COGEMOS EL PROTOCOLO Y EL HOSTNAME
    let pathOrigin = window.location.origin;

    //COGEMOS LA URL ACTUAL
    let pathActual = window.location.pathname;
    // console.log(pathActual)

    //COGEMOS EL IDIOMA DE LA URL ACTUAL
    let arrPathActual = pathActual.split("/");
    // console.log(arrPathActual)
    let pathLang = arrPathActual[1];
    if (pathLang == "" || pathLang.length > 2) {
      pathLang = DEFAULT_LANG;
    }
    const langForHref = this.idioma || pathLang;
    // console.log(pathLang)

    //OBTENEMOS LA RUTA FINAL SEGÚN EL IDIOMA DE LA PATHNAME NUEVA
    let ruta = this.resolveRouteContext(
      pathActual,
      pathLang,
      this.idioma || pathLang
    ).route;
    // console.log(ruta)

    // COGEMOS EL JSON DEL GLOBAL E IDIOMA CORRESPONDIENTE
    this.jsonIdioma = "global"

    // console.log(this.jsonIdioma);

    //RECOGEMOS TODOS LOS ELEMENTOS DEL JSON
    fetch("/languages",{
      body:new URLSearchParams({route:this.jsonIdioma,lang:this.idioma}),
      method:"POST",
      headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"}
    })
      .then((response) => {
        if (response.ok) return response.text();
        else throw new Error(response.status);
      })
      .then((data) => {
        // console.log(data)
        //PARSEAMOS EL JSON EN UN OBJETO
        const objGroupJson = JSON.parse(data);

        //COGENMOS EL VALOR DEL DATALANG DE ESE TAG
        let dataLangValue = datalang.getAttribute("data-lang");

        //SI EXISTE DENTRO DEL OBJETO EL TAG COMO PROPIEDAD, ENTONCES MODIFICAMOS ATRIBUTOS DEL TAG (SI EXISTEN)
        if (objGroupJson[dataLangValue]) {
          if (objGroupJson[dataLangValue]["alt"]) {
            datalang.alt = objGroupJson[dataLangValue]["alt"];
          }
          if (objGroupJson[dataLangValue]["title"]) {
            datalang.title = objGroupJson[dataLangValue]["title"];
          }
          if (objGroupJson[dataLangValue]["ariaLabel"]) {
            datalang.setAttribute(
              "aria-label",
              objGroupJson[dataLangValue]["ariaLabel"]
            );
          }
          if (objGroupJson[dataLangValue]["text"]) {
            setLocalizedNodeCopy(datalang, objGroupJson[dataLangValue]["text"]);
          }
          if (Object.keys(objGroupJson[dataLangValue]).includes("href")) {
            datalang.href = this.resolveLocalizedHref(
              pathOrigin,
              langForHref,
              objGroupJson[dataLangValue]["href"]
            );
          }
          if (objGroupJson[dataLangValue]["placeholder"]) {
            datalang.placeholder = objGroupJson[dataLangValue]["placeholder"];
          }
          if (objGroupJson[dataLangValue]["value"]) {
            datalang.value = objGroupJson[dataLangValue]["value"];
          }
          if (objGroupJson[dataLangValue]["content"]) {
            datalang.content = objGroupJson[dataLangValue]["content"];
          }
          if (Object.keys(objGroupJson[dataLangValue]).includes("src")) {
            if (objGroupJson[dataLangValue]["src"]) {
              datalang.src = `${pathOrigin}/${objGroupJson[dataLangValue]["src"]}`;
            }
          }
        }
      })
      .catch((err) => {
        console.error("ERROR", err.message);
      });

    // COGEMOS EL JSON DE LA RUTA E IDIOMA CORRESPONDIENTE
    this.jsonIdioma = ruta

    // console.log(this.jsonIdioma);

    //RECOGEMOS TODOS LOS ELEMENTOS DEL JSON
    fetch("/languages",{
      body:new URLSearchParams({route:this.jsonIdioma,lang:this.idioma}),
      method:"POST",
      headers:{"Content-Type":"application/x-www-form-urlencoded;charset=UTF-8"}
    })
      .then((response) => {
        if (response.ok) return response.text();
        else throw new Error(response.status);
      })
      .then((data) => {
        //PARSEAMOS EL JSON EN UN OBJETO
        const objGroupJson = JSON.parse(data);

        //COGENMOS EL VALOR DEL DATALANG DE ESE TAG
        let dataLangValue = datalang.getAttribute("data-lang");

        //SI EXISTE DENTRO DEL OBJETO EL TAG COMO PROPIEDAD, ENTONCES MODIFICAMOS ATRIBUTOS DEL TAG (SI EXISTEN)
        if (objGroupJson[dataLangValue]) {
          if (objGroupJson[dataLangValue]["alt"]) {
            datalang.alt = objGroupJson[dataLangValue]["alt"];
          }
          if (objGroupJson[dataLangValue]["title"]) {
            datalang.title = objGroupJson[dataLangValue]["title"];
          }
          if (objGroupJson[dataLangValue]["ariaLabel"]) {
            datalang.setAttribute(
              "aria-label",
              objGroupJson[dataLangValue]["ariaLabel"]
            );
          }
          if (objGroupJson[dataLangValue]["text"]) {
            setLocalizedNodeCopy(datalang, objGroupJson[dataLangValue]["text"]);
          }
          if (Object.keys(objGroupJson[dataLangValue]).includes("href")) {
            datalang.href = this.resolveLocalizedHref(
              pathOrigin,
              langForHref,
              objGroupJson[dataLangValue]["href"]
            );
          }
          if (objGroupJson[dataLangValue]["placeholder"]) {
            datalang.placeholder = objGroupJson[dataLangValue]["placeholder"];
          }
          if (objGroupJson[dataLangValue]["value"]) {
            datalang.value = objGroupJson[dataLangValue]["value"];
          }
          if (objGroupJson[dataLangValue]["content"]) {
            datalang.content = objGroupJson[dataLangValue]["content"];
          }
          if (Object.keys(objGroupJson[dataLangValue]).includes("src")) {
            if (objGroupJson[dataLangValue]["src"]) {
              datalang.src = `${pathOrigin}/${objGroupJson[dataLangValue]["src"]}`;
            }
          }
        }
      })
      .catch((err) => {
        console.error("ERROR", err.message);
      });
  }

  aplicarCatalogo(objGroupJson, pathOrigin, targetLang, targetDocument = null) {
    applyLanguageCatalog(document, objGroupJson, pathOrigin, targetLang, targetDocument);
  }

  // Traducimos todo el documento solo tras cargar ambos catálogos. Un
  // fallo HTTP o JSON rechaza la promesa para que el selector navegue al href
  // localizado sin dejar una traducción parcial como estado definitivo.
  async traducirTodo(idioma, requestToken = null, {historyMode = 'push', href = null} = {}) {
    const activeRequestToken = requestToken
      ?? languageRequests.next();
    const targetLang = idioma;
    const appConfig =
      typeof window !== "undefined" &&
      window.__APP_CONFIG__ &&
      typeof window.__APP_CONFIG__ === "object"
        ? window.__APP_CONFIG__
        : null;

    const pathOrigin = window.location.origin;
    const pathActual = window.location.pathname;
    const arrPathActual = pathActual.split("/");
    let pathLang = arrPathActual[1];
    if (pathLang === "" || pathLang.length > 2) {
      pathLang = DEFAULT_LANG;
    }

    const routeContext = this.resolveRouteContext(
      pathActual,
      pathLang,
      targetLang
    );
    // Older route maps can assign the same identity to /templates and
    // /showroom. Keep the server-rendered link authoritative when a click
    // has no unique path. The navigation helper checks the origin.
    if (!appConfig?.languagePages && !routeContext.path && href && historyMode === 'push') {
      if (languageRequests.isCurrent(activeRequestToken)) navigateToLanguageHref(window, href);
      return false;
    }
    const pathNueva = routeContext.path ?? pathActual;
    const ruta = routeContext.route;
    const normalizedRoute = ruta ?? (appConfig?.route ?? null);
    if (appConfig?.languagePages && !ruta) throw new Error('language_equivalent_unavailable');

    const catalogRoutes = ["global"];
    if (normalizedRoute && normalizedRoute !== "global") {
      catalogRoutes.push(normalizedRoute);
    }
    const catalogs = await loadLanguageCatalogs(fetch, catalogRoutes, targetLang);
    if (!languageRequests.isCurrent(activeRequestToken)) return false;
    const targetDocument = appConfig?.reactiveLanguage
      ? await loadLanguageDocument(pathNueva, targetLang, JSON.stringify(catalogs), appConfig.cacheLanguageDocument !== false) : null;
    if (!languageRequests.isCurrent(activeRequestToken)) {
      return false;
    }

    window.dispatchEvent(new CustomEvent('app:beforelanguagechange', {
      detail: {lang: targetLang, route: normalizedRoute, path: pathNueva},
    }));

    this.idioma = targetLang;
    if (document?.documentElement) {
      document.documentElement.setAttribute("lang", targetLang);
    }
    if (appConfig) {
      appConfig.lang = targetLang;
      appConfig.route = normalizedRoute;
      if (!appConfig.defaultLang && DEFAULT_LANG) {
        appConfig.defaultLang = DEFAULT_LANG;
      }
    }

    const catalog = Object.assign({}, ...catalogs);
    const structure = targetDocument ? reconcileLanguageStructure(document, targetDocument) : {addedRoots:[]};
    this.aplicarCatalogo(catalog, pathOrigin, targetLang, targetDocument);
    if (historyMode === 'push' && location.pathname + location.search + location.hash !== pathNueva) {
      history.pushState(history.state, '', pathNueva);
    }
    this.resetearIdioma();
    this.colorearIdioma();
    if (appConfig) {
      const canonical = new URL(appConfig.languagePages?.[targetLang]?.url ?? pathNueva, pathOrigin).href;
      updateLanguageMetadata(document, appConfig, canonical, targetLang, targetDocument);
    }

    window.dispatchEvent(
      new CustomEvent("app:languagechange", {
        detail: {
          lang: targetLang,
          route: normalizedRoute,
          defaultLang: DEFAULT_LANG,
          path: pathNueva,
          catalog,
          addedRoots: structure.addedRoots,
        },
      })
    );

    return true;
  }
}
