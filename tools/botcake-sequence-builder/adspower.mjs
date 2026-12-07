import { chromium } from 'playwright-core';

const ADSPOWER_API = 'http://local.adspower.net:50325';

async function apiGet(path) {
  const res = await fetch(`${ADSPOWER_API}${path}`);
  if (!res.ok) {
    throw new Error(`AdsPower API ${path} failed: HTTP ${res.status}`);
  }
  const json = await res.json();
  if (json.code !== 0) {
    throw new Error(`AdsPower API ${path} error: ${json.msg || JSON.stringify(json)}`);
  }
  return json.data;
}

export async function resolveUserId({ userId, profileName }) {
  if (userId) return userId;
  if (!profileName) {
    throw new Error('Either userId or profileName is required to connect to AdsPower.');
  }
  const data = await apiGet('/api/v1/user/list?page_size=100');
  const needle = profileName.trim().toLowerCase();
  const match = (data.list || []).find((p) => (p.name || '').trim().toLowerCase() === needle)
    || (data.list || []).find((p) => (p.name || '').toLowerCase().includes(needle));
  if (!match) {
    throw new Error(`AdsPower profile "${profileName}" not found.`);
  }
  return match.user_id;
}

/**
 * Connects Playwright over CDP to an AdsPower profile (starting it if inactive).
 * Note: Calling `await browser.close()` disconnects Playwright without closing AdsPower.
 */
export async function connectToAdsPower({ userId, profileName, targetPageName = '' } = {}) {
  const resolvedId = await resolveUserId({ userId, profileName });
  let active = await apiGet(`/api/v1/browser/active?user_id=${encodeURIComponent(resolvedId)}`);

  if (active?.status !== 'Active' || !active?.ws?.puppeteer) {
    active = await apiGet(`/api/v1/browser/start?user_id=${encodeURIComponent(resolvedId)}`);
  }
  const wsUrl = active?.ws?.puppeteer;
  if (!wsUrl) {
    throw new Error(`AdsPower did not return a CDP WebSocket URL for user_id=${resolvedId}.`);
  }

  const browser = await chromium.connectOverCDP(wsUrl);
  const context = browser.contexts()[0];
  const pages = context.pages();

  // Prefer a logged-in botcake.io dashboard tab (/botcake.io/<pageId>/...), especially one matching targetPageName
  const dashboardTabs = pages.filter((p) => /botcake\.io\/\d+/.test(p.url()));
  let page = null;
  if (targetPageName) {
    for (const p of dashboardTabs) {
      const text = await p.evaluate(() => (document.body?.innerText || '').slice(0, 400)).catch(() => '');
      if (text.includes(targetPageName)) {
        page = p;
        break;
      }
    }
  }
  if (!page) {
    page = dashboardTabs[0] || pages.find((p) => p.url().includes('botcake.io'));
  }
  if (!page) {
    page = await context.newPage();
    await page.goto('https://botcake.io', { waitUntil: 'domcontentloaded' });
  }

  page.setDefaultTimeout(20000);
  await page.bringToFront().catch(() => {});

  return { browser, context, page, userId: resolvedId };
}
