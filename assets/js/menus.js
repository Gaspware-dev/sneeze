// Small dropdown menus for the studio header: [data-menu] holds a [data-menu-toggle] button and a
// .menu__panel. Closes on outside click, Escape, or choosing an item.

function close(menu, focusToggle = false) {
  const toggle = menu.querySelector('[data-menu-toggle]');
  const panel = menu.querySelector('.menu__panel');
  if (!panel || panel.hidden) return;
  panel.hidden = true;
  toggle?.setAttribute('aria-expanded', 'false');
  if (focusToggle) toggle?.focus();
}

function open(menu) {
  document.querySelectorAll('[data-menu]').forEach((m) => { if (m !== menu) close(m); });
  const panel = menu.querySelector('.menu__panel');
  panel.hidden = false;
  menu.classList.toggle('menu--right', panel.getBoundingClientRect().right > window.innerWidth - 8);
  menu.querySelector('[data-menu-toggle]')?.setAttribute('aria-expanded', 'true');
  panel.querySelector('.menu__item:not(:disabled):not(.hidden)')?.focus();
}

export function initMenus() {
  document.addEventListener('click', (e) => {
    const toggle = e.target.closest('[data-menu-toggle]');
    if (toggle) {
      const menu = toggle.closest('[data-menu]');
      if (menu.querySelector('.menu__panel').hidden) open(menu); else close(menu);
      return;
    }
    const item = e.target.closest('.menu__item');
    if (item?.dataset.click) document.querySelector(item.dataset.click)?.click();
    document.querySelectorAll('[data-menu]').forEach((m) => {
      if (item && m.contains(item)) close(m);
      else if (!m.contains(e.target)) close(m);
    });
  });
  document.addEventListener('keydown', (e) => {
    const menu = e.target.closest?.('[data-menu]');
    if (!menu) return;
    if (e.key === 'Escape') {
      close(menu, true);
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      const items = [...menu.querySelectorAll('.menu__item:not(:disabled):not(.hidden)')];
      if (!items.length || menu.querySelector('.menu__panel').hidden) return;
      e.preventDefault();
      const i = items.indexOf(document.activeElement);
      items[(i + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].focus();
    }
  });
}
