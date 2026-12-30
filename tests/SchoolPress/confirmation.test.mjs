import assert from 'node:assert/strict';
import test from 'node:test';
import {confirmsChange} from '../../resources/schoolpress/ui/confirmation.js';

const target={issueId:2,layoutVersion:4};
const draft={id:2,version:5,status:'draft'};

test('Only a complete teacher response can confirm deletion after a lost reply',()=>{
  const post={action:'deleteStory',id:'a',version:2,confirmed:true,placements:[]};
  assert.ok(confirmsChange(post,{role:'teacher',stories:[{id:'b'}]}));
  assert.equal(confirmsChange(post,{role:'student',stories:[]}),false);
  assert.equal(confirmsChange(post,{role:'teacher'}),false);
  assert.equal(confirmsChange(post,{role:'teacher',stories:[{id:'a',version:3}]}),false);
});

test('A lost layout response requires the same issue, next version and exact pages',()=>{
  const pages=[['a','b'],['c']];
  const edit={...target,action:'layout',pages};
  assert.ok(confirmsChange(edit,{issue:draft,pages}));
  assert.equal(confirmsChange(edit,{issue:draft,pages:[['a'],['b','c']]}),false);
  for(const other of [{id:1},{version:6},{status:'review'}]){
    assert.equal(confirmsChange(edit,{issue:{...draft,...other},pages}),false);
  }
});

test('Confirm only a matching editorial decision, including feedback',()=>{
  const item={id:'a',status:'returned',version:3,note:'Berrikusi'};
  const review={action:'review',id:'a',approve:false,version:2,note:' Berrikusi '};
  const teacher={role:'teacher',stories:[item]};
  assert.ok(confirmsChange(review,teacher));
  assert.equal(confirmsChange({...review,note:'Beste bat'},teacher),false);
  assert.equal(confirmsChange({...review,approve:true},teacher),false);
  for(const [action,status] of [['submitIssue','review'],['publishIssue','published'],['withdrawIssue','draft']]){
    assert.ok(confirmsChange({...target,action},{issue:{...draft,status}}));
    assert.equal(confirmsChange({...target,action},{issue:{...draft,status,version:4}}),false);
  }
  const back={...target,action:'returnIssue',note:'Berrikusi'};
  assert.ok(confirmsChange(back,{issue:{...draft,note:back.note}}));
  assert.equal(confirmsChange(back,{issue:draft}),false);
});
