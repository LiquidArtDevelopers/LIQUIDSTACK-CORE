/* Load only after opening the real native Admin form editor with an authorized
 * browser session. This observer neither reads credentials/CSRF nor sends any
 * request. Interactions remain normal clicks/fills in the real UI. */
(() => {
  'use strict';
  if (window.formsAdminQA) return {ready:true,alreadyLoaded:true};
  const results = [];
  const requests = [];
  const originalFetch = window.fetch;
  window.fetch = async function(input, init) {
    const url = new URL(typeof input === 'string' ? input : input.url, location.href);
    const observe = url.origin === location.origin && /\/forms\/(save|publish|preview|adopt|inline)$/.test(url.pathname);
    const started = performance.now();
    try {
      const response = await originalFetch.apply(this, arguments);
      if (observe) requests.push({path:url.pathname,status:response.status,milliseconds:Math.round(performance.now()-started)});
      return response;
    } catch (error) {
      if (observe) requests.push({path:url.pathname,status:'network-error',milliseconds:Math.round(performance.now()-started)});
      throw error;
    }
  };
  function visible(node) { return Boolean(node.getClientRects().length); }
  function safeState() {
    const form = document.querySelector('[data-forms-editor]');
    const definition = form?.querySelector('input[name="definition"]');
    let configuration = null;
    try { configuration = definition ? JSON.parse(definition.value) : null; } catch { /* A corrupt definition is itself a failed observation. */ }
    return {
      path:location.pathname,
      heading:document.querySelector('.formsAdmin h1')?.textContent || '',
      readOnly:form?.dataset.readonly === '1',
      key:configuration?.key || '',
      fieldIds:configuration?.fields?.map(field=>field.id) || [],
      blockIds:configuration?.blocks?.map(block=>block.id) || [],
      sets:configuration?.rule_sets?.map(set=>({id:set.id,rules:set.rules.map(rule=>rule.id)})) || [],
      saveState:form?.querySelector('[data-forms-save-state]')?.textContent || '',
      status:form?.querySelector('[data-forms-status]')?.textContent || '',
      history:[...document.querySelectorAll('[data-forms-history] li')].map(node=>node.textContent),
      simulatorText:document.querySelector('.formsAdmin-simulationResult')?.textContent || '',
      horizontalOverflow:document.documentElement.scrollWidth > innerWidth+1,
      viewport:{width:innerWidth,height:innerHeight},
      focus:document.activeElement?.getAttribute('aria-label') || document.activeElement?.closest('label')?.querySelector('span')?.textContent || document.activeElement?.tagName || '',
      requests:[...requests]
    };
  }
  function check(name, expectation) {
    const state = safeState();
    let pass = false;
    let detail = '';
    try { pass = typeof expectation === 'function' ? Boolean(expectation(state)) : Boolean(expectation); }
    catch (error) { detail = error.message; }
    results.push({name,pass,detail});
    return {name,pass,detail};
  }
  window.formsAdminQA = {
    safeState,
    check,
    report:()=>({results:[...results],state:safeState()}),
    visibleControls:()=>[...document.querySelectorAll('.formsAdmin input:not([type="hidden"]),.formsAdmin select,.formsAdmin textarea,.formsAdmin button')].filter(visible).map(node=>({tag:node.tagName,type:node.type,label:node.getAttribute('aria-label') || node.closest('label')?.querySelector('span')?.textContent || node.textContent,disabled:node.disabled})),
    resetRequests:()=>{requests.length=0;},
    uninstall:()=>{window.fetch=originalFetch;delete window.formsAdminQA;}
  };
  return {ready:true,state:safeState()};
})();
