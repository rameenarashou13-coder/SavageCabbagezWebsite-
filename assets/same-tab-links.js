document.querySelectorAll('a[target="_blank"]').forEach((link) => {
  const href = link.getAttribute('href');
  if (!href) return;

  if (!/^https?:\/\//i.test(href) || link.hostname === window.location.hostname) {
    link.removeAttribute('target');
  }
});
