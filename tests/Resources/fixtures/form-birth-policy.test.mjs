import {readFile} from 'node:fs/promises';
import {test} from 'node:test';
import assert from 'node:assert/strict';

const matcherSource = await readFile(new URL('../../../resources/js/_moduleBirthCategory01.js', import.meta.url), 'utf8');
const matcherUrl = `data:text/javascript;base64,${Buffer.from(matcherSource).toString('base64')}`;
const source = (await readFile(new URL('../../../resources/js/_formBirthPolicy.mjs', import.meta.url), 'utf8'))
  .replace("from './_moduleBirthCategory01.js'", `from '${matcherUrl}'`);
const {isFormBirthPolicy} = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const model = {asOf:'2026-11-11',rules:[{key:'a',min:'2019-01-01',max:'2020-12-31',empty:false}],targets:{fields:{'cat-a':['a']},options:[]},selections:[{key:'a',field:'cat-a',value:'Category A'}]};

test('The browser accepts native public models with empty PHP map arrays', () => {
  assert.equal(isFormBirthPolicy(model),true);
  assert.equal(isFormBirthPolicy({...model,targets:{fields:[],options:{hours:{'17:00':['a']}}},selections:[]}),true);
});
test('Malformed policies fail closed without throwing or creating a partial branch', () => {
  for (const value of [null,undefined,[],{}, {...model,selections:[null]}, {...model,targets:{fields:{a:'a'},options:[]}}, {...model,targets:{fields:[],options:{a:null}}}, {...model,rules:[...model.rules,model.rules[0]]}, {...model,asOf:'2026-02-30'}, {...model,rules:[{key:'a',min:'2026-01-01',max:'2025-12-31'}]}]) assert.equal(isFormBirthPolicy(value),false);
});
test('A binding or selection cannot reference an unknown rule', () => {
  assert.equal(isFormBirthPolicy({...model,targets:{fields:{'cat-a':['unknown']},options:[]}}),false);
  assert.equal(isFormBirthPolicy({...model,selections:[{key:'unknown',field:'cat-a',value:'Category A'}]}),false);
});
