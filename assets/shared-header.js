(() => {
  const header = document.querySelector('.site-header');
  const nav = header?.querySelector('.nav');
  if (!header || !nav) return;
  if (header.parentElement !== document.body) {
    const wrapper = header.closest('.wrap');
    if (wrapper) document.body.insertBefore(header, wrapper);
    else document.body.insertBefore(header, document.body.firstChild);
  }

  nav.querySelectorAll('a').forEach((link) => {
    const href = link.getAttribute('href') || '';
    if (/^(terms\.html|privacy-policy\.html|complaints\.html)$/i.test(href)) {
      link.remove();
    }
  });

  const ensureLink = (href, text) => {
    let link = [...nav.querySelectorAll('a')].find((item) => item.getAttribute('href') === href);
    if (!link) {
      link = document.createElement('a');
      link.href = href;
      nav.appendChild(link);
    }
    link.textContent = text;
    return link;
  };

  ensureLink('channels.html', 'ChΛnnels');
  ensureLink('wordle-tournament.html', 'TournΛments');
  const discord = ensureLink('https://discord.gg/savage-squad', 'Join Discord');
  discord.classList.add('nav-cta');
  discord.target = '_blank';
  discord.rel = 'noopener noreferrer';
  discord.insertAdjacentHTML('beforeend', ' <span aria-hidden="true">↗</span>');

  if (header.querySelector('.menu-toggle')) return;

  const toggle = document.createElement('button');
  toggle.className = 'menu-toggle';
  toggle.id = 'menu-toggle';
  toggle.type = 'button';
  toggle.setAttribute('aria-expanded', 'false');
  toggle.setAttribute('aria-controls', nav.id || 'main-nav');
  toggle.setAttribute('aria-label', 'Open navigation menu');
  toggle.innerHTML = '<span class="menu-toggle-box" aria-hidden="true"><span></span></span>';
  if (!nav.id) nav.id = 'main-nav';
  header.appendChild(toggle);

  const setMenu = (open) => {
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close navigation menu' : 'Open navigation menu');
    nav.classList.toggle('is-open', open);
  };

  toggle.addEventListener('click', () => setMenu(toggle.getAttribute('aria-expanded') !== 'true'));
  nav.addEventListener('click', (event) => {
    if (event.target.closest('a')) setMenu(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setMenu(false);
  });
})();
