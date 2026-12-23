/* Run in the synthetic qa_forms_admin_* editor after normal browser navigation.
 * Uses real visible controls; no backend call, credential access or JSON patch. */
(() => {
  const form=document.querySelector('[data-forms-editor]');
  const key=form?.querySelector('input[name="key"]')?.value;
  if(!key?.startsWith('qa_forms_admin_'))throw new Error('Use a synthetic QA editor only.');
  const findCard=()=>[...document.querySelectorAll('.formsAdmin-card')].find(node=>node.querySelector('summary')?.textContent.includes(' · choice_id · '));
  const card=findCard();if(!card)throw new Error('QA selection field is missing.');
  card.open=true;
  const locales=[...card.querySelectorAll('.formsAdmin-locale')];locales.forEach(panel=>{panel.open=true;});
  const type=[...card.querySelectorAll('label')].find(node=>node.querySelector('span')?.textContent==='Tipo de campo').querySelector('select');
  type.focus();type.dispatchEvent(new Event('change',{bubbles:true}));
  const after=findCard();
  return {
    cardStaysOpen:after.open,
    localesStayOpen:[...after.querySelectorAll('.formsAdmin-locale')].every(panel=>panel.open),
    focusPreserved:document.activeElement?.closest('label')?.querySelector('span')?.textContent==='Tipo de campo'&&after.contains(document.activeElement)
  };
})();
