import assert from 'node:assert/strict';
import {test} from 'node:test';
import {resolveReactiveLanguagePage, readLanguageCatalogValue, resolveLanguageCatalogHref} from '../../../resources/js/_languagePreference.mjs';

const config={languagePages:{es:{url:'https://club.test/',route:'wp-page-18'},eu:{url:'https://club.test/eu/hasiera/',route:'wp-page-18'}}};
test('SSR equivalents keep the homepage identity despite asymmetric route ordering',()=>{
  assert.deepEqual(resolveReactiveLanguagePage(config,'eu','https://club.test/'),{href:'https://club.test/eu/hasiera/',path:'/eu/hasiera/',route:'wp-page-18'});
});
test('query and anchor survive an explicit language switch',()=>{
  assert.equal(resolveReactiveLanguagePage(config,'eu','https://club.test/?source=club#tradicion').path,'/eu/hasiera/?source=club#tradicion');
});
test('a dynamic index may keep its native filter-reset policy while changing locale',()=>{
  assert.equal(resolveReactiveLanguagePage({...config,preserveLanguageQuery:false},'eu','https://club.test/?category=es-only#blog-results').path,'/eu/hasiera/#blog-results');
});
test('target parameters win without mixing queries',()=>{
  assert.equal(resolveReactiveLanguagePage({languagePages:{eu:{url:'https://club.test/eu/hasiera/?filter=one',route:'wp-page-18'}}},'eu','https://club.test/?old=yes').path,'/eu/hasiera/?filter=one');
});
test('absent equivalence never invents a translation',()=>{
  assert.equal(resolveReactiveLanguagePage(config,'fr','https://club.test/'),null);
});
test('foreign and javascript targets cannot replace a public localized URL',()=>{
  for(const target of ['https://another.test/eu/','javascript:alert(1)'])assert.equal(resolveReactiveLanguagePage({languagePages:{eu:{url:target,route:'wp-page-18'}}},'eu','https://club.test/'),null);
});
test('localized root paths and dedicated route catalogues retain their identity',()=>{
  assert.equal(resolveReactiveLanguagePage({languagePages:{eu:{url:'https://club.test/eu/lege-oharra/',route:'atss-legal-notice'}}},'eu','https://club.test/aviso-legal/').route,'atss-legal-notice');
});
test('nested native item bindings read data without flattening or duplicating catalogues',()=>{
  const c={news:{items:[{title:'Albistea',media:{src:'/one.avif'}}]}};
  assert.equal(readLanguageCatalogValue(c,'news.items.0.title'),'Albistea');
  assert.deepEqual(readLanguageCatalogValue(c,'news.items.0.media'),{src:'/one.avif'});
});
test('empty values, flat keys and prototype boundaries are respected',()=>{
  const c={empty:{text:''},'exact.key':{text:'flat'}};
  assert.equal(readLanguageCatalogValue(c,'empty.text'),'');
  assert.deepEqual(readLanguageCatalogValue(c,'exact.key'),{text:'flat'});
  for(const key of ['__proto__.toString','constructor.name','empty.constructor.name']) assert.equal(readLanguageCatalogValue(c,key),undefined);
});

test('relative public links match SSR locale prefixes and the configured default prefix policy',()=>{
  const config={defaultLang:'es',simplifiedDefault:true};
  assert.equal(resolveLanguageCatalogHref('egin-zaitez-bazkide/','https://club.test','eu',config),'https://club.test/eu/egin-zaitez-bazkide/');
  assert.equal(resolveLanguageCatalogHref('hazte-socia-hazte-socio/','https://club.test','es',config),'https://club.test/hazte-socia-hazte-socio/');
  assert.equal(resolveLanguageCatalogHref('inicio/','https://club.test','es',{...config,omitDefaultLanguagePrefix:false}),'https://club.test/es/inicio/');
  assert.equal(resolveLanguageCatalogHref('inicio/','https://club.test','es',{...config,simplifiedDefault:false,omitDefaultLanguagePrefix:true}),'https://club.test/inicio/');
  assert.equal(resolveLanguageCatalogHref('izen-ematea?source=club','https://club.test','eu',{...config,usesTrailingSlash:true}),'https://club.test/eu/izen-ematea/?source=club');
});

test('explicit URLs, anchors, queries and document links never gain a second locale prefix',()=>{
  const config={defaultLang:'es',simplifiedDefault:true};
  for(const [href,expected] of [
    ['/eu/hasiera/','https://club.test/eu/hasiera/'],
    ['https://external.test/news/','https://external.test/news/'],
    ['mailto:club@example.test','mailto:club@example.test'],
    ['tel:943215354','tel:943215354'],
    ['#tradicion','#tradicion'],['?filter=one','?filter=one'],
    ['assets/img/club.avif','https://club.test/assets/img/club.avif'],
    ['wp-content/uploads/club.pdf','https://club.test/wp-content/uploads/club.pdf'],
    ['documentos/tarifas.pdf?download=1','https://club.test/documentos/tarifas.pdf?download=1'],
  ]) assert.equal(resolveLanguageCatalogHref(href,'https://club.test','eu',config),expected);
  for(const href of ['javascript:alert(1)','https://user:pass@club.test/eu/']) assert.equal(resolveLanguageCatalogHref(href,'https://club.test','eu',config),null);
});
