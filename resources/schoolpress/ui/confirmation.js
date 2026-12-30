// Si se perdió la respuesta, comprobar el resultado con una lectura. Nunca
// volver a publicar ni crear una segunda entrada en el historial docente.
export function confirmsChange(post,data) {
  if(post.action==='deleteStory') {
    return data.role==='teacher' && Array.isArray(data.stories) && !data.stories.some(s=>s.id===post.id);
  }
  if(post.action==='review') {
    const item=data.stories?.find(s=>s.id===post.id);
    return data.role==='teacher' && item?.version===post.version+1 &&
      item.status===(post.approve?'approved':'returned') && item.note===post.note.trim();
  }
  const issue=data.issue;
  if(!issue || issue.id!==post.issueId || issue.version!==post.layoutVersion+1)return false;
  switch(post.action) {
    case 'layout':return issue.status==='draft' && JSON.stringify(data.pages)===JSON.stringify(post.pages);
    case 'submitIssue':return issue.status==='review';
    case 'publishIssue':return issue.status==='published';
    case 'returnIssue':return issue.status==='draft' && (issue.note??'')===post.note;
    case 'withdrawIssue':return issue.status==='draft';
    default:return false;
  }
}
