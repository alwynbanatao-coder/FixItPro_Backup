/* Progressive navigation for server-rendered dashboard pages with an explicit lifecycle. */
(() => {
  const role = document.querySelector('meta[name="fixitpro-shell-role"]')?.content;
  const baseValue = document.querySelector('meta[name="base-url"]')?.content || '/';
  const base = new URL(baseValue.replace(/\/$/, '') + '/', location.href).pathname.replace(/\/$/, '');
  const sidebar = document.getElementById('sidebar');
  const wrapper = document.querySelector('.dashboard-wrapper');
  if (!role || !sidebar || !wrapper || !document.getElementById('main-content')) return;
  document.getElementById('main-content').dataset.shellUrl = location.href;

  // These pages have no page-specific executable scripts. Other pages must opt in with a module.
  const safePages = {
    customer: new Set(['/customer/dashboard.php', '/customer/discover.php', '/customer/profile.php', '/customer/history.php', '/customer/worker_profile.php']),
    worker: new Set(['/worker/calendar.php', '/worker/reports.php']),
    admin: new Set(['/admin/bookings.php', '/admin/account_deletion_requests.php',
      '/admin/users.php', '/admin/categories.php'])
  };
  const announce = document.createElement('div');
  announce.className = 'sr-only';
  announce.setAttribute('role', 'status');
  announce.setAttribute('aria-live', 'polite');
  wrapper.appendChild(announce);

  let pending = null;
  let requestId = 0;
  let currentUrl = location.href;
  let dirty = false;
  let cleanup = null;
  let committing = false;
  let queuedNavigation = null;
  let initialReady = Promise.resolve();
  const scripts = new Map();

  function revealSection(url) {
    if (!url.hash) return;
    let target;
    try { target = document.getElementById(decodeURIComponent(url.hash.slice(1))); } catch { return; }
    if (!target) return;
    if (target.tagName === 'DETAILS') target.open = true;
    for (let parent = target.parentElement; parent; parent = parent.parentElement) {
      if (parent.tagName === 'DETAILS') parent.open = true;
    }
    target.scrollIntoView({ block: 'start', behavior: 'auto' });
    const match = [...sidebar.querySelectorAll('a[href]')].find(link => link.href === url.href);
    if (match) {
      sidebar.querySelectorAll('a.active').forEach(link => { link.classList.remove('active'); link.removeAttribute('aria-current'); });
      match.classList.add('active'); match.setAttribute('aria-current', 'page');
    }
  }
  window.addEventListener('hashchange', () => revealSection(new URL(location.href)));
  window.addEventListener('load', () => revealSection(new URL(location.href)), { once: true });

  function pathInApp(url) {
    if (url.origin !== location.origin || !url.pathname.startsWith(base + '/')) return null;
    return url.pathname.slice(base.length);
  }
  function moduleUrl(doc) {
    const raw = doc.querySelector('meta[name="fixitpro-shell-module"]')?.content;
    if (!raw) return null;
    try {
      const url = new URL(raw, location.href);
      return url.origin === location.origin && url.pathname.startsWith(base + '/assets/js/') ? url : null;
    } catch { return null; }
  }
  function currentCanLeave() {
    const path = pathInApp(new URL(currentUrl));
    const scriptFree = safePages[role]?.has(path)
      && !document.getElementById('main-content')?.querySelector('script:not([type="application/json"])');
    return scriptFree || typeof cleanup === 'function'
      || typeof window.FixItShellPage?.unmount === 'function';
  }
  function allowedTarget(doc, url, tabSwap = false) {
    const path = pathInApp(url);
    const safe = safePages[role]?.has(path);
    const module = moduleUrl(doc);
    const main = doc.querySelector('main#main-content.dashboard-main');
    const pageScript = main?.querySelector('script[type="application/x-fixitpro-shell-page"]');
    const targetRole = doc.querySelector('meta[name="fixitpro-shell-role"]')?.content;
    const layoutClasses = body => Array.from(body.classList).filter(name => name !== 'sidebar-compact').sort().join(' ');
    const samePageTab = tabSwap && path === pathInApp(new URL(currentUrl));
    if (!path || (!safe && !module && !samePageTab) || !main || targetRole !== role
      || layoutClasses(doc.body) !== layoutClasses(document.body)) return null;
    if (main.querySelector('script:not([type="application/json"]):not([type="application/x-fixitpro-shell-dependency"]):not([type="application/x-fixitpro-shell-page"])')) return null;
    if (!sameNavigation(sidebar, doc.querySelector('#sidebar'))) return null;
    if (!sameNavigation(document.querySelector('.mobile-bottom-nav'), doc.querySelector('.mobile-bottom-nav'))) return null;
    const styles = Array.from(doc.querySelectorAll('link[rel="stylesheet"][href]'), link => new URL(link.getAttribute('href'), url))
      .filter(style => style.origin === location.origin && style.pathname.startsWith(base + '/assets/'));
    return { main, module, pageScript: !!pageScript, styles };
  }
  function sameNavigation(left, right) {
    if (!left || !right) return false;
    const links = node => Array.from(node.querySelectorAll('a[href]'), link => [
      link.getAttribute('href'), link.textContent.trim(), link.getAttribute('target')
    ]);
    return JSON.stringify(links(left)) === JSON.stringify(links(right));
  }
  function syncNavigation(doc) {
    for (const selector of ['#sidebar .sidebar-nav', '.mobile-bottom-nav']) {
      const current = document.querySelector(selector);
      const incoming = doc.querySelector(selector);
      if (!current || !incoming) continue;
      const oldLinks = current.querySelectorAll('a[href]');
      const newLinks = incoming.querySelectorAll('a[href]');
      oldLinks.forEach((link, index) => {
        link.classList.toggle('active', newLinks[index]?.classList.contains('active') || false);
        if (newLinks[index]?.getAttribute('aria-current') === 'page') link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
      });
    }
    sidebar.classList.remove('open');
    document.getElementById('sidebarOverlay')?.classList.remove('open');
    document.getElementById('sidebarToggle')?.setAttribute('aria-expanded', 'false');
  }
  function setLoading(value) {
    const main = document.getElementById('main-content');
    const bar = document.getElementById('shellNavProgress');
    main?.classList.toggle('is-shell-loading', value);
    if (bar) {
      bar.classList.toggle('is-loading', value);
      bar.classList.toggle('is-done', !value);
    }
    if (value) main?.setAttribute('aria-busy', 'true');
    else main?.removeAttribute('aria-busy');
    announce.textContent = value ? 'Loading page…' : '';
  }
  function showError(url) {
    const main = document.getElementById('main-content');
    if (!main) return;
    main.querySelector('#shellNavStatus')?.remove();
    const message = document.createElement('div');
    message.id = 'shellNavStatus';
    message.className = 'shell-nav-status';
    message.dataset.state = 'error';
    message.setAttribute('role', 'alert');
    message.append('The page could not be loaded. Your current page is still available. ');
    const retry = document.createElement('a');
    retry.href = url.href;
    retry.textContent = 'Retry';
    message.append(retry);
    main.prepend(message);
  }
  function hasUnsavedForm() { return dirty; }
  function confirmLeave() {
    return !hasUnsavedForm() || window.confirm('Leave this page? Unsaved changes will be lost.');
  }
  function rememberScroll() {
    history.replaceState({ ...(history.state || {}), fixitproShell: { scrollY: scrollY } }, '', currentUrl);
  }
  async function leaveCurrent() {
    if (typeof cleanup === 'function') await cleanup();
    else if (typeof window.FixItShellPage?.unmount === 'function') await window.FixItShellPage.unmount();
    cleanup = null;
    window.FixItShellPage = null;
  }
  async function mountInlinePage(main) {
    for (const dependency of main.querySelectorAll('script[type="application/x-fixitpro-shell-dependency"][src]')) {
      await window.FixItShell.ensureScript(dependency.src);
    }
    if (!main.isConnected) return;
    const source = main.querySelector('script[type="application/x-fixitpro-shell-page"]')?.textContent;
    if (!source) throw new Error('Page initializer is missing');
    const executable = document.createElement('script');
    executable.textContent = source;
    document.head.appendChild(executable);
    executable.remove();
    if (typeof window.FixItShellPage?.unmount !== 'function') throw new Error('Page cleanup is missing');
  }
  async function navigate(url, { pop = false, restoreY = 0, tabSwap = false } = {}) {
    if (committing) { queuedNavigation = { url, pop, restoreY, tabSwap }; return; }
    if (!currentCanLeave() && !tabSwap) { setLoading(true); location.assign(url.href); return; }
    const id = ++requestId;
    pending?.abort();
    pending = new AbortController();
    setLoading(true);
    let swapped = false;
    try {
      await initialReady;
      if (id !== requestId) return;
      const response = await fetch(url.href, { credentials: 'same-origin', signal: pending.signal,
        headers: { Accept: 'text/html', 'X-FixItPro-Shell': '1' } });
      if (id !== requestId) return;
      if (response.redirected || response.status === 401 || response.status === 403) {
        location.assign(response.url || url.href); return;
      }
      if (!response.ok || !(response.headers.get('Content-Type') || '').includes('text/html')) throw new Error('Page response unavailable');
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (id !== requestId) return;
      const target = allowedTarget(doc, url, tabSwap);
      if (!target) { location.assign(url.href); return; }
      await Promise.all(target.styles.map(style => {
        if (Array.from(document.head.querySelectorAll('link[rel="stylesheet"]')).some(link => link.href === style.href)) return;
        return new Promise((resolve, reject) => {
          const link = document.createElement('link'); link.rel = 'stylesheet'; link.href = style.href;
          const finish = error => {
            clearTimeout(timeout);
            link.onload = link.onerror = null;
            if (error) { link.remove(); reject(error); } else resolve();
          };
          const timeout = setTimeout(() => finish(new Error('Page styles timed out')), 12000);
          link.onload = () => finish();
          link.onerror = () => finish(new Error('Page styles failed to load'));
          document.head.append(link);
        });
      }));
      if (id !== requestId) return;
      if (!pop) rememberScroll();
      committing = true;
      await leaveCurrent();
      const next = document.importNode(target.main, true);
      document.getElementById('main-content').replaceWith(next);
      swapped = true;
      document.title = doc.title;
      const description = doc.querySelector('meta[name="description"]')?.content;
      if (description) document.querySelector('meta[name="description"]')?.setAttribute('content', description);
      syncNavigation(doc);
      if (target.module) {
        const module = await import(target.module.href);
        if (typeof module.mount !== 'function') throw new Error('Page module has no mount function');
        cleanup = await module.mount(next, url);
      } else if (target.pageScript) {
        await mountInlinePage(next);
      }
      window.FixItAppMountCommon?.(next);
      window.FixItAppMountForms?.();
      window.FixItInitComboboxes?.(next);
      window.FixItInitResponsiveTables?.(next);
      window.FixItInitPasswordToggles?.(next);
      if (!window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
        next.classList.add(tabSwap ? 'fx-tab-panel-entering' : 'fx-page-enter');
        const cards = next.querySelectorAll(':scope > .kpi-grid > .kpi-card, :scope > .card, :scope > section, .booking-card, .worker-request-card');
        cards.forEach((el, idx) => {
          if (idx < 8) {
            el.style.setProperty('--stagger-index', String(idx));
            el.classList.add('fx-stagger-enter');
          }
        });
      }
      document.dispatchEvent(new CustomEvent('fixitpro:page-mounted', { detail: { url: url.href, main: next } }));
      if (!pop) history.pushState({ fixitproShell: { scrollY: 0 } }, '', url.href);
      currentUrl = url.href;
      next.dataset.shellUrl = url.href;
      dirty = false;
      setLoading(false);
      scrollTo({ top: pop ? restoreY : 0, behavior: 'auto' });
      if (!pop) revealSection(url);
      next.focus({ preventScroll: true });
      announce.textContent = 'Opened ' + doc.title;
    } catch (error) {
      if (id !== requestId || error.name === 'AbortError') return;
      setLoading(false);
      // A module failed after replacement: reload the canonical server page to recover.
      if (swapped || committing) {
        document.dispatchEvent(new CustomEvent('fixitpro:shell-error', { detail: { path: url.pathname, message: error.message } }));
        location.assign(url.href); return;
      }
      showError(url);
    } finally {
      if (id === requestId) {
        pending = null;
        committing = false;
        if (queuedNavigation) {
          const queued = queuedNavigation;
          queuedNavigation = null;
          navigate(queued.url, queued);
        }
      }
    }
  }

  const markDirty = event => {
    const form = event.target.closest?.('#main-content form');
    if (form && form.method.toUpperCase() !== 'GET' && !form.hasAttribute('data-shell-ignore-dirty')) dirty = true;
  };
  document.addEventListener('input', markDirty);
  document.addEventListener('change', markDirty);
  document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const tabLink = event.target.closest?.('.filter-tabs a[href], .status-tabs a[href], .admin-section-nav a[href], .context-navigation a[href], .tab-bar a[href], [data-async-tabs] a[href]');
    const navLink = event.target.closest?.('.sidebar-nav a[href], .mobile-bottom-nav a[href], a[data-shell-nav][href]');
    const link = tabLink || navLink;
    if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
    let url;
    try { url = new URL(link.href, location.href); } catch { return; }
    if (!pathInApp(url)) return;
    const here = new URL(currentUrl);
    if (url.pathname === here.pathname && url.search === here.search && url.hash) return;
    if (url.href === currentUrl) { event.preventDefault(); return; }
    const isTabSwap = Boolean(tabLink && url.pathname === here.pathname);
    if (!committing && !currentCanLeave() && !isTabSwap) {
      setLoading(true);
      return;
    }
    if (!confirmLeave()) { event.preventDefault(); return; }
    event.preventDefault();
    navigate(url, { tabSwap: isTabSwap });
  }, true);
  let scrollFrame = 0;
  window.addEventListener('scroll', () => {
    if (scrollFrame) return;
    scrollFrame = requestAnimationFrame(() => {
      scrollFrame = 0;
      if (location.href === currentUrl) rememberScroll();
    });
  }, { passive: true });
  window.addEventListener('popstate', event => {
    const url = new URL(location.href);
    if (url.href === currentUrl) return;
    const here = new URL(currentUrl);
    if (url.pathname === here.pathname && url.search === here.search) { currentUrl = url.href; return; }
    if (!confirmLeave()) { history.pushState(history.state, '', currentUrl); return; }
    navigate(url, { pop: true, restoreY: event.state?.fixitproShell?.scrollY || 0 });
  });
  window.addEventListener('pageshow', () => {
    const bar = document.getElementById('shellNavProgress');
    if (bar) { bar.classList.remove('is-loading', 'is-done'); }
    document.getElementById('main-content')?.classList.remove('is-shell-loading');
  });
  window.addEventListener('hashchange', () => { currentUrl = location.href; });
  window.FixItShell = Object.freeze({
    navigate: href => navigate(new URL(href, location.href)),
    ensureScript(src) {
      const url = new URL(src, location.href);
      if (url.origin !== location.origin || !(url.pathname.startsWith(base + '/assets/js/')
          || url.pathname === base + '/assets/vendor/leaflet/leaflet.js'))
        return Promise.reject(new Error('Script outside application assets'));
      if (scripts.has(url.href)) return scripts.get(url.href);
      const existing = Array.from(document.scripts).find(script => script.src === url.href
        && script.type !== 'application/x-fixitpro-shell-dependency');
      if (existing) return Promise.resolve();
      const promise = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url.href;
        script.onload = resolve;
        script.onerror = () => { script.remove(); reject(new Error('Page script failed to load')); };
        document.head.appendChild(script);
      }).catch(error => { scripts.delete(url.href); throw error; });
      scripts.set(url.href, promise);
      return promise;
    }
  });
  const initialModule = moduleUrl(document);
  const initialInlinePage = document.querySelector('#main-content script[type="application/x-fixitpro-shell-page"]');
  if (initialModule || initialInlinePage) {
    const initialMain = document.getElementById('main-content');
    const initialUrl = new URL(location.href);
    const boot = async () => {
      try {
        if (initialModule) {
          const module = await import(initialModule.href);
          if (typeof module.mount !== 'function') throw new Error('Page module has no mount function');
          if (!initialMain.isConnected) return;
          const mountedCleanup = await module.mount(initialMain, initialUrl);
          if (!initialMain.isConnected) {
            if (typeof mountedCleanup === 'function') await mountedCleanup();
            return;
          }
          cleanup = mountedCleanup;
        } else {
          await mountInlinePage(initialMain);
        }
      } catch (error) {
        if (initialMain.isConnected) showError(initialUrl);
      }
    };
    initialReady = document.readyState === 'loading'
      ? new Promise(resolve => document.addEventListener('DOMContentLoaded', () => resolve(boot()), { once: true }))
      : boot();
  }
})();
