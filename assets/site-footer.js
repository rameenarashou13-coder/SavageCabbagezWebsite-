(() => {
  const stylesheet = document.createElement('link');
  stylesheet.rel = 'stylesheet';
  stylesheet.href = 'assets/site-footer.css';
  document.head.appendChild(stylesheet);

  const footer = document.querySelector('footer');
  if (!footer) return;

  footer.className = 'site-footer';
  if (footer.parentElement !== document.body) document.body.appendChild(footer);
  footer.innerHTML = `
    <div class="custom-footer">
      <div class="footer-brand-column">
        <p class="footer-brand">SΛVΛGE CΛBBΛGEZ</p>
        <p class="footer-tagline">Play loud. Stay savage.</p>
      </div>
      <nav class="footer-links-column" aria-label="Sitemap">
        <p class="footer-heading">Sitemap</p>
        <div class="footer-links">
          <a href="index.html">Home</a>
          <a href="channels.html">Channels</a>
          <a href="wordle-tournament.html">Tournaments</a>
          <a href="last-tournament.html">Last Tournament</a>
        </div>
      </nav>
      <nav class="footer-links-column" aria-label="Legal">
        <p class="footer-heading">Legal &amp; Support</p>
        <div class="footer-links">
          <a href="terms.html">Terms &amp; Conditions</a>
          <a href="privacy-policy.html">Privacy Policy</a>
          <a href="complaints.html">Complaints</a>
        </div>
      </nav>
      <p class="footer-copyright">© ${new Date().getFullYear()} SΛVΛGE CΛBBΛGEZ</p>
    </div>
  `;
})();
