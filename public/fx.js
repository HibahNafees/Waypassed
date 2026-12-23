// Playful effects for the Gen Z look (T-217). No libraries. Everything is decoration:
// without JS, or with reduced motion, the page shows the same content, just still.
(() => {
  const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const finePointer = window.matchMedia('(pointer: fine)').matches;
  document.documentElement.classList.add('fx');
  if (still) document.documentElement.classList.add('fx-still');

  // 1. Scroll reveal: [data-reveal] pops in, slightly tilted, when it enters the screen.
  const items = document.querySelectorAll('[data-reveal]');
  if (still || !('IntersectionObserver' in window)) {
    items.forEach(el => el.classList.add('in'));
  } else {
    const io = new IntersectionObserver(entries => entries.forEach(e => {
      if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); }
    }), { threshold: 0.15 });
    items.forEach((el, i) => { el.style.setProperty('--d', (i % 4) * 90 + 'ms'); io.observe(el); });
  }

  // 2. Kawaii letters: [data-bouncy] is split into letters that wave in turn and squish on hover.
  document.querySelectorAll('[data-bouncy]').forEach(el => {
    const text = el.textContent;
    el.setAttribute('aria-label', text);
    el.textContent = '';
    [...text].forEach((c, i) => {
      const s = document.createElement('span');
      s.className = 'bl';
      s.setAttribute('aria-hidden', 'true');
      s.style.setProperty('--i', i);
      s.textContent = c === ' ' ? ' ' : c;
      el.appendChild(s);
    });
  });

  // Jelly squish on any letter tile or bouncy letter when the pointer touches it.
  document.addEventListener('pointerover', e => {
    const t = e.target.closest('.bl, .heading .word span');
    if (!t || still) return;
    t.classList.remove('jelly'); void t.offsetWidth; t.classList.add('jelly');
  });
  document.addEventListener('animationend', e => e.target.classList?.remove('jelly'));

  if (still) return;

  // 3. Magnetic buttons: they lean toward the cursor.
  if (finePointer) {
    document.querySelectorAll('[data-magnetic]').forEach(b => {
      b.addEventListener('pointermove', e => {
        const r = b.getBoundingClientRect();
        const x = (e.clientX - r.left - r.width / 2) * 0.25, y = (e.clientY - r.top - r.height / 2) * 0.35;
        b.style.translate = `${x}px ${y}px`;
      });
      b.addEventListener('pointerleave', () => { b.style.translate = ''; });
    });

    // 4. 3D tilt: [data-tilt] follows the cursor.
    document.querySelectorAll('[data-tilt]').forEach(card => {
      const base = getComputedStyle(card).getPropertyValue('--rot') || '0deg';
      card.addEventListener('pointermove', e => {
        const r = card.getBoundingClientRect();
        const px = (e.clientX - r.left) / r.width - 0.5, py = (e.clientY - r.top) / r.height - 0.5;
        card.style.transform = `perspective(900px) rotate(${base}) rotateY(${px * 10}deg) rotateX(${-py * 10}deg)`;
      });
      card.addEventListener('pointerleave', () => { card.style.transform = ''; });
    });
  }

  // 5. Sparkle burst from an element (clip chips, the submit button).
  window.sparkle = (el) => {
    const r = el.getBoundingClientRect();
    const marks = ['✦', '★', '✿', '♥', '✧'], colors = ['#ff5ca8', '#c8f560', '#ffd84d', '#4d6bff'];
    for (let i = 0; i < 12; i++) {
      const s = document.createElement('span');
      s.className = 'spark';
      s.textContent = marks[i % marks.length];
      s.style.left = r.left + r.width / 2 + 'px';
      s.style.top = r.top + r.height / 2 + 'px';
      s.style.color = colors[i % colors.length];
      const a = (Math.PI * 2 * i) / 12 + Math.random() * 0.4, dist = 50 + Math.random() * 50;
      s.style.setProperty('--x', Math.cos(a) * dist + 'px');
      s.style.setProperty('--y', Math.sin(a) * dist + 'px');
      document.body.appendChild(s);
      s.addEventListener('animationend', () => s.remove());
    }
  };
  document.querySelectorAll('[data-sparkle]').forEach(el => el.addEventListener('click', () => window.sparkle(el)));

  // 6. Typewriter placeholder: [data-typewriter] cycles through example trips while empty and unfocused.
  document.querySelectorAll('[data-typewriter]').forEach(field => {
    let lines;
    try { lines = JSON.parse(field.dataset.typewriter); } catch { return; }
    const original = field.placeholder;
    let li = 0, ci = 0, deleting = false, timer;
    const tick = () => {
      if (document.activeElement === field || field.value) { field.placeholder = original; timer = setTimeout(tick, 1200); return; }
      const line = lines[li];
      ci += deleting ? -2 : 1;
      field.placeholder = line.slice(0, Math.max(0, ci)) + (deleting ? '' : '▍');
      let wait = deleting ? 18 : 38;
      if (!deleting && ci >= line.length) { deleting = true; wait = 2200; }
      if (deleting && ci <= 0) { deleting = false; li = (li + 1) % lines.length; wait = 400; }
      timer = setTimeout(tick, wait);
    };
    timer = setTimeout(tick, 800);
  });
})();
