"use strict";

(() => {
  const header = document.querySelector('.site-header');
  if (!header) return;
  const login = header.querySelector('#headerLoginLink');
  const publicListUrl = new URL('./#projects', document.currentScript.src);
  const registration = header.querySelector('#headerRegistrationLink');
  const english = document.documentElement.lang === 'en';
  const session = document.createElement('details');
  session.id = 'headerSession';
  session.className = 'admin-account-menu';
  session.hidden = true;
  session.innerHTML = `
    <summary class="admin-account-toggle">
      <svg class="admin-account-avatar" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="8" r="3"/><path d="M5.5 19v-1a6.5 6.5 0 0 1 13 0v1"/></svg>
      <span id="currentAdmin" class="session-user"></span>
      <svg class="admin-account-chevron" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg>
    </summary>
    <div class="admin-account-options">
      <a id="headerMyPageLink">${english ? 'My Page' : 'マイページ'}</a>
      <button id="logoutButton" type="button">${english ? 'Sign out' : 'ログアウト'}</button>
    </div>`;
  header.querySelector('#headerSession').replaceWith(session);
  const allUsers = document.createElement('a');
  allUsers.id = 'headerAllUsersLink'; allUsers.hidden = true;
  allUsers.textContent = document.documentElement.lang === 'en' ? 'All Users' : '全ユーザー管理';
  allUsers.href = new URL(document.documentElement.lang === 'en' ? 'en/admin/?view=all-users' : 'admin/?view=all-users', document.currentScript.src).href;
  const myPage = session.querySelector('#headerMyPageLink');
  myPage.href = new URL('mypage.html', document.currentScript.src).href;
  if (location.pathname === new URL(myPage.href).pathname) myPage.setAttribute('aria-current', 'page');
  session.before(allUsers);
  const username = header.querySelector('#currentAdmin');
  const logout = header.querySelector('#logoutButton');
  const api = new URL('api/console-session.php', document.currentScript.src);
  const headers = { Accept: 'application/json', 'X-Console-Session': '1' };
  let currentUser = null;

  function render(user) {
    const signedIn = typeof user?.userid === 'string' && user.userid !== '';
    currentUser = signedIn ? user : null;
    login.hidden = signedIn;
    myPage.hidden = !signedIn;
    allUsers.hidden = !signedIn || user.role !== 'admin';
    document.querySelectorAll('[data-project-list-link]').forEach(link => {
      link.href = publicListUrl.href;
    });
    registration.hidden = signedIn;
    session.hidden = !signedIn;
    if (!signedIn) session.open = false;
    username.textContent = signedIn ? user.userid : '';
    username.title = signedIn ? user.userid : '';
    header.dataset.signedIn = String(signedIn);
    window.dispatchEvent(new CustomEvent("site-session-change", { detail: { signedIn } }));
  }

  window.addEventListener('click', event => {
    if (session.open && !session.contains(event.target)) session.open = false;
  });
  session.addEventListener('keydown', event => {
    if (event.key !== 'Escape' || !session.open) return;
    session.open = false;
    session.querySelector('summary').focus();
    event.preventDefault();
  });

  window.SiteSessionHeader = { render, get user() { return currentUser; } };
  // The console restores its own session and retains its unsaved-change guard.
  if (header.dataset.sessionManaged === 'admin') return;

  async function refresh() {
    try {
      const url = new URL(api); url.searchParams.set('summary', '1');
      const response = await fetch(url, { headers, credentials: 'same-origin', cache: 'no-store' });
      render(response.ok ? (await response.json()).user : null);
    } catch { render(null); }
  }

  logout.addEventListener('click', async () => {
    logout.disabled = true;
    try {
      const response = await fetch(api, { method: 'DELETE', headers, credentials: 'same-origin', cache: 'no-store' });
      if (!response.ok) throw new Error('logout_failed');
      render(null);
    } catch {
      alert(document.documentElement.lang === 'en'
        ? 'Could not sign out. Please try again.' : 'ログアウトできませんでした。もう一度お試しください。');
    } finally { logout.disabled = false; }
  });
  refresh();
  window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
})();
