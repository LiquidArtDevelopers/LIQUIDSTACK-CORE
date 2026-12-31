for (const opener of document.querySelectorAll('.accountPosts-card[aria-controls]')) {
  const panel = document.getElementById(opener.getAttribute('aria-controls'));
  if (!panel?.showModal || !panel.classList.contains('accountPosts-reader')) continue;
  opener.addEventListener('click', () => { panel.showModal(); panel.scrollTop = 0; });
  panel.addEventListener('close', () => opener.focus({preventScroll:true}));
  panel.addEventListener('click', event => {
    if (event.target !== panel) return;
    const rect = panel.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) panel.close();
  });
}
