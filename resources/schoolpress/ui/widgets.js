import {L} from './text.js';
import {pastimeHTML,bindPastimes} from './pastimes.js';
import {wordGame,bindWordGames} from './wordsearch.js';
import {forecastHTML,watchForecast} from './forecast.js';
import {challenge,bindChallenges} from './challenges.js';

export function widgets(lang) {
  return [
    {id:'widget-weather',kind:'widget',title:L('Eguraldia','El tiempo',lang)},
    {id:'widget-maze',kind:'widget',title:L('Labirintoa','Laberinto',lang)},
    {id:'widget-sudoku',kind:'widget',title:'Sudoku'},
    {id:'widget-wordsearch',kind:'widget',title:L('Hizki-zopa','Sopa de letras',lang)},
    {id:'widget-writing',kind:'widget',title:L('Hitzak idatzi','Escritura',lang)},
    {id:'widget-maths',kind:'widget',title:L('Buruzko kalkulua','Cálculo mental',lang)},
    {id:'widget-differences',kind:'widget',title:L('Zazpi aldeak','Las siete diferencias',lang)}
  ];
}

export function widgetHTML(key,lang) {
  const [id,value,size='6']=key.split(':');
  const seed=Number(value)>>>0;
  if(id==='widget-weather')return forecastHTML(lang);
  if(id==='widget-wordsearch')return wordGame(seed,lang);
  if(['widget-maths','widget-differences','widget-writing'].includes(id))return challenge(id,lang,seed);
  return pastimeHTML(id,lang,seed,Number(size));
}
export function bindWidgets(host) {
  const reset=bindPastimes(host);
  const stop=watchForecast(host);
  bindWordGames(host);
  bindChallenges(host);
  return ()=>{stop?.();reset();};
}
