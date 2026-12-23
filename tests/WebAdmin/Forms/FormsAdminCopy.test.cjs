'use strict';
const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');
// Capture the actual private formatter in an isolated sandbox before the UI
// exits for lack of a document form. No browser/global export is added to ship.
const source=fs.readFileSync(path.resolve(__dirname,'../../../modules/webadmin/published/assets/forms-admin.js'),'utf8');
const sandbox={document:{querySelector:()=>null},Date:class{constructor(){throw new Error('A preview must use server facts, not the client clock.');}}};
vm.runInNewContext(source.replace('(() => {','(() => { globalThis.qaFormatPreviewCopy = formatPreviewCopy;'),sandbox);
const format=sandbox.qaFormatPreviewCopy;
test('Admin simulator interpolates authoritative year and named birth bounds',()=>{
  const facts={year:2027,date_ranges:{birth_date:{min:'2018-01-01',max:'2027-01-01'}}};
  assert.equal(format('Curso {year}: {birth_year_min:birth_date}–{birth_year_max:birth_date}',facts),'Curso 2027: 2018–2027');
  assert.equal(format('Nacidos entre {birth_year_min} & MENORES',facts),'Nacidos entre 2018 & MENORES');
});
test('Reference-year changes follow new facts without a browser age calculation',()=>{
  assert.equal(format('{birth_year_min:birth_date}',{year:2028,date_ranges:{birth_date:{min:'2019-01-01',max:'2028-01-01'}}}),'2019');
});
test('Named fields stay independent and ambiguous or missing facts are not invented',()=>{
  const facts={date_ranges:{child:{min:'2018-01-01',max:'2027-01-01'},adult:{min:'1950-01-01',max:'2000-12-31'}}};
  assert.equal(format('{birth_year_min:child}/{birth_year_max:adult}',facts),'2018/2000');
  assert.equal(format('{year} {birth_year_min} {birth_year_min:unknown}',facts),'{year} {birth_year_min} {birth_year_min:unknown}');
});
