import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { connectToAdsPower } from './adspower.mjs';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

function parseArgs() {
  const args = process.argv.slice(2);
  const configArg = args.find((a) => !a.startsWith('--'));
  if (!configArg) {
    console.error('Usage: node build-sequence.mjs <config.json> [--limit=N]');
    process.exit(1);
  }
  const limitFlag = args.find((a) => a.startsWith('--limit='));
  const limit = limitFlag ? parseInt(limitFlag.split('=')[1], 10) : Infinity;
  const configPath = path.isAbsolute(configArg) ? configArg : path.resolve(process.cwd(), configArg);
  return { config: JSON.parse(fs.readFileSync(configPath, 'utf8')), limit };
}

async function ensureActivePage(page, config) {
  let pageId = config.pageId;
  if (!pageId || pageId === 'auto') {
    const m = page.url().match(/botcake\.io\/(\d+)/);
    if (!m) {
      throw new Error('No logged-in Botcake page tab found. Please log in to Botcake in AdsPower and open the target Facebook page.');
    }
    pageId = m[1];
    config.pageId = pageId;
  }

  const targetUrl = `https://botcake.io/${pageId}/sequence`;
  if (!page.url().includes(`/${pageId}/`)) {
    await page.goto(targetUrl, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(2000);
  }
  const detectedName = await page.evaluate(() => document.querySelector('.ant-collapse-header')?.innerText?.trim() || '');
  if (config.pageName) {
    const headerText = await page.evaluate(() => (document.body?.innerText || '').slice(0, 600));
    if (!headerText.includes(config.pageName)) {
      throw new Error(`Safety check failed: active page "${detectedName}" does not match "${config.pageName}".`);
    }
  } else {
    console.log(`Using active Botcake page: "${detectedName || pageId}" (pageId=${pageId})`);
  }
}

async function openOrCreateSequence(page, config) {
  const listUrl = `https://botcake.io/${config.pageId}/sequence`;
  if (!page.url().endsWith('/sequence')) {
    await page.goto(listUrl, { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(2000);
  }

  let seqLink = page.getByText(config.sequenceName, { exact: true }).first();
  if (!(await seqLink.isVisible().catch(() => false))) {
    console.log(`Creating sequence "${config.sequenceName}"...`);
    await page.getByRole('button', { name: /Create new/i }).click();
    await page.waitForTimeout(600);
    const input = page.locator('.ant-modal input[type="text"], .ant-modal input:not([type])').last();
    await input.fill(config.sequenceName);
    await page.locator('.ant-modal button.ant-btn-primary').last().click();
    await page.waitForTimeout(2000);
    seqLink = page.getByText(config.sequenceName, { exact: true }).first();
  }

  await seqLink.click();
  await page.waitForTimeout(2000);
  await page.waitForURL(/\/sequence\/\d+/, { timeout: 15000 });
  return page.url();
}

async function getRowSummaries(page) {
  return await page.evaluate(() => {
    const switches = Array.from(document.querySelectorAll('button[role="switch"]'));
    return switches.map((sw, index) => {
      let row = sw.parentElement;
      while (row && row.parentElement) {
        if (row.querySelector('span.decoration-underline') && row.querySelectorAll('button[role="switch"]').length === 1) {
          break;
        }
        row = row.parentElement;
      }
      const rowText = (row?.innerText || '').replace(/\s+/g, ' ').trim();
      const delay = row?.querySelector('span.decoration-underline')?.textContent?.trim() || '';
      const hasCreateReply = Array.from(row?.querySelectorAll('button') || []).some(
        (b) => (b.innerText || '').trim() === 'Create new reply'
      );
      // Extract step name between "Send:" and the trailing "<sent> <phones> (...%)" stats
      const m = rowText.match(/Send:\s*(.+?)\s+\d+\s+\d+\s*\(/);
      const stepName = m ? m[1].trim() : null;
      return {
        index,
        delay,
        stepName,
        hasCreateReply,
        ariaChecked: sw.getAttribute('aria-checked') || null,
      };
    });
  });
}

async function setRowDelay(page, rowIndex, step) {
  const delaySpan = page.locator('span.decoration-underline').nth(rowIndex);
  await delaySpan.scrollIntoViewIfNeeded();
  await delaySpan.click();
  const pop = page.locator('.ant-popover:visible').last();
  await pop.waitFor({ state: 'visible', timeout: 10000 });

  const unit = (step.delayUnit || 'immediate').toLowerCase();
  if (unit === 'immediate' || step.delayValue === 0) {
    await pop.locator('input.ant-radio-input[value="immediately"]').check({ force: true });
  } else {
    await pop.locator('input.ant-radio-input[value="time"]').check({ force: true });
    await page.waitForTimeout(200);
    const numInput = pop.locator('input.ant-input-number-input').first();
    await numInput.click({ clickCount: 3 });
    await numInput.fill(String(step.delayValue));

    const unitLabel = unit.startsWith('min') ? 'Minute' : unit.startsWith('hour') ? 'Hour' : 'Day';
    await pop.locator('.ant-select').first().click();
    await page.waitForTimeout(300);
    await page.locator('.ant-select-dropdown:visible .ant-select-item-option').filter({ hasText: new RegExp(`^${unitLabel}$`, 'i') }).first().click();
  }

  await page.waitForTimeout(200);
  await pop.locator('button:has-text("Save and update")').click();
  await pop.waitFor({ state: 'hidden', timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(800);
}

async function waitForMediaUpload(page, type, prevCount) {
  const deadline = Date.now() + 90000;
  while (Date.now() < deadline) {
    const status = await page.evaluate(({ t, prev }) => {
      const spinners = Array.from(document.querySelectorAll('.ant-spin-spinning')).filter(el => {
        const r = el.getBoundingClientRect();
        return r.width > 0 && r.height > 0;
      }).length;
      if (t === 'image') {
        const uploadedImgs = Array.from(document.querySelectorAll('img')).filter(img => {
          const s = img.getAttribute('src') || '';
          return s.includes('content.pancake.vn') && !s.includes('/avatars/');
        }).length;
        return { spinners, count: uploadedImgs };
      } else {
        const videos = Array.from(document.querySelectorAll('video, source')).filter(v => {
          const s = v.getAttribute('src') || '';
          return s.includes('content.pancake.vn') || s.startsWith('http');
        }).length;
        return { spinners, count: videos };
      }
    }, { t: type, prev: prevCount });

    if (status.spinners === 0 && status.count > prevCount) {
      await page.waitForTimeout(500);
      return;
    }
    await page.waitForTimeout(500);
  }
  throw new Error(`Timed out waiting for ${type} upload to complete.`);
}

async function addButtonToLastCard(page, btn) {
  const addBtn = page.locator('button.card-add-button').last();
  await addBtn.scrollIntoViewIfNeeded();
  await addBtn.click();
  await page.waitForTimeout(400);

  const cardBtn = page.locator('button.card-button').last();
  await cardBtn.click();

  const pop = page.locator('.ant-popover:visible').last();
  await pop.waitFor({ state: 'visible', timeout: 10000 });

  const titleInput = pop.locator('input[placeholder="Enter title..."]').first();
  await titleInput.click({ clickCount: 3 });
  await titleInput.fill(btn.title.slice(0, 20));

  if (btn.type === 'url' && btn.url) {
    await pop.locator('button').filter({ hasText: /Open website/i }).first().click();
    await page.waitForTimeout(400);

    // URL field in Botcake's Open website popover is a contenteditable textbox or input inside the popover
    const urlField = pop.locator('[role="textbox"], [contenteditable="true"], input[placeholder*="URL" i], textarea').last();
    await urlField.click();
    await page.keyboard.press('Control+A');
    await page.keyboard.insertText(btn.url);
    await page.waitForTimeout(300);
  }

  await pop.locator('button.ant-btn-primary:has-text("Save")').last().click();
  await pop.waitFor({ state: 'hidden', timeout: 8000 }).catch(async () => {
    await page.screenshot({ path: path.join(__dirname, 'debug-button-error.png') });
    throw new Error(`Button "${btn.title}" popover did not close after clicking Save (see debug-button-error.png).`);
  });
  await page.waitForTimeout(400);
}

async function addQuickReply(page, qr) {
  const qrBtn = page.getByRole('button', { name: /^Quick reply$/i }).first();
  await qrBtn.scrollIntoViewIfNeeded();
  await qrBtn.click();
  await page.waitForTimeout(300);

  const input = page.locator('input[placeholder="Enter text"]').last();
  await input.scrollIntoViewIfNeeded();
  await input.fill(qr.title.slice(0, 20));
  await page.waitForTimeout(200);
}

async function deleteInitialEmptyCard(page) {
  const firstBox = page.locator('[role="textbox"]').first();
  if (await firstBox.count()) {
    await firstBox.scrollIntoViewIfNeeded();
    await firstBox.click().catch(() => {});
    await firstBox.hover().catch(() => {});
    await page.waitForTimeout(300);
  }
  const delBtn = page.locator('button.ant-btn-icon-only.ant-btn-sm.p-4:visible').first();
  await delBtn.scrollIntoViewIfNeeded();
  await delBtn.click({ force: true });
  await page.waitForTimeout(400);
}

async function buildFlowCards(page, cards, quickReplies = []) {
  // Verify Within 24 hour window is selected (radio value="false")
  const within24Radio = page.locator('input.ant-radio-input[value="false"]').first();
  if (!(await within24Radio.isChecked())) {
    await within24Radio.check({ force: true });
  }

  // Delete initial default empty Text card AFTER adding the first real card (or reuse it if cards[0] is text)
  let deletedInitialCard = false;

  for (let i = 0; i < cards.length; i++) {
    const card = cards[i];

    if (card.type === 'image') {
      const hasFile = Boolean(card.file);
      if (hasFile && !fs.existsSync(card.file)) throw new Error(`Missing image file: ${card.file}`);
      const prevCount = hasFile
        ? await page.evaluate(() =>
            Array.from(document.querySelectorAll('img')).filter(img => {
              const s = img.getAttribute('src') || '';
              return s.includes('content.pancake.vn') && !s.includes('/avatars/');
            }).length
          )
        : 0;
      await page.getByRole('button', { name: /^Image$/i }).first().click();
      await page.waitForTimeout(500);

      if (!deletedInitialCard) {
        await deleteInitialEmptyCard(page);
        deletedInitialCard = true;
      }

      if (hasFile) {
        const uploadArea = page.locator('text=/Upload Image/i').last();
        await uploadArea.scrollIntoViewIfNeeded();
        const [fc] = await Promise.all([
          page.waitForEvent('filechooser'),
          uploadArea.click(),
        ]);
        await fc.setFiles(card.file);
        await waitForMediaUpload(page, 'image', prevCount);
      }
    } else if (card.type === 'video') {
      const hasFile = Boolean(card.file);
      if (hasFile && !fs.existsSync(card.file)) throw new Error(`Missing video file: ${card.file}`);
      const prevCount = hasFile
        ? await page.evaluate(() =>
            Array.from(document.querySelectorAll('video, source')).filter(v => {
              const s = v.getAttribute('src') || '';
              return s.includes('content.pancake.vn') || s.startsWith('http');
            }).length
          )
        : 0;
      await page.getByRole('button', { name: /^Video$/i }).first().click();
      await page.waitForTimeout(500);

      if (!deletedInitialCard) {
        await deleteInitialEmptyCard(page);
        deletedInitialCard = true;
      }

      if (hasFile) {
        const vidInput = page.locator('input[type="file"][accept*="video"]').last();
        await vidInput.setInputFiles(card.file);
        await waitForMediaUpload(page, 'video', prevCount);
      }
    } else if (card.type === 'text') {
      if (i === 0 && !deletedInitialCard) {
        // Reuse the initial empty Text card that Botcake creates by default
        deletedInitialCard = true;
      } else {
        await page.getByRole('button', { name: /^Text$/i }).first().click();
        await page.waitForTimeout(500);

        if (!deletedInitialCard) {
          await deleteInitialEmptyCard(page);
          deletedInitialCard = true;
        }
      }

      const textbox = page.locator('[role="textbox"]').last();
      await textbox.scrollIntoViewIfNeeded();
      await textbox.click();
      await page.keyboard.insertText(card.text);
      await page.waitForTimeout(300);
    } else {
      throw new Error(`Unsupported card type: ${card.type}`);
    }

    if (Array.isArray(card.buttons)) {
      for (const btn of card.buttons) {
        await addButtonToLastCard(page, btn);
      }
    }
  }

  if (Array.isArray(quickReplies)) {
    for (const qr of quickReplies) {
      await addQuickReply(page, qr);
    }
  }

  // Click Save button at top-right of Flow Editor and verify Save succeeded (do not swallow errors)
  const saveBtn = page.locator('button.ant-btn-primary:has-text("Save")').first();
  await saveBtn.click();

  const successToast = page.locator('.ant-notification-notice:has-text("Success")').first();
  const errorToast = page.locator('.ant-notification-notice-error, .ant-message-error, .ant-notification-notice:has-text("Error"), .ant-notification-notice:has-text("fail")').first();

  const outcome = await Promise.race([
    successToast.waitFor({ state: 'visible', timeout: 15000 }).then(() => 'success'),
    errorToast.waitFor({ state: 'visible', timeout: 15000 }).then(async () => {
      const msg = (await errorToast.innerText().catch(() => '')).trim();
      return `error:${msg}`;
    }),
  ]).catch(() => 'timeout');

  if (outcome !== 'success') {
    await page.screenshot({ path: path.join(__dirname, 'debug-save-error.png') });
    throw new Error(`Flow Save did not succeed (${outcome}). See debug-save-error.png`);
  }
  await page.waitForTimeout(1000);
}

async function renameRow(page, rowIndex, newName) {
  const dotsBtn = page.locator('button.ant-dropdown-trigger.ant-btn-icon-only').nth(rowIndex);
  await dotsBtn.scrollIntoViewIfNeeded();
  await dotsBtn.click();
  await page.waitForTimeout(400);
  await page.locator('.ant-dropdown:visible').getByText('Rename', { exact: true }).first().click();
  const modal = page.locator('.ant-modal:visible').last();
  await modal.waitFor({ state: 'visible', timeout: 10000 });
  const input = modal.locator('input[type="text"]').first();
  await input.click({ clickCount: 3 });
  await input.fill(newName);
  await modal.locator('button.ant-btn-primary:has-text("OK")').click();
  await modal.waitFor({ state: 'hidden', timeout: 10000 }).catch(() => {});
  await page.waitForTimeout(800);
}

async function main() {
  const { config, limit } = parseArgs();
  const { browser, page } = await connectToAdsPower({
    userId: config.adspowerUserId,
    profileName: config.adspowerProfile,
    targetPageName: config.pageName,
  });

  try {
    await ensureActivePage(page, config);
    const seqUrl = await openOrCreateSequence(page, config);
    console.log(`Opened sequence "${config.sequenceName}" (${seqUrl})`);

    const initialSummaries = await getRowSummaries(page);
    const existingNames = new Set(initialSummaries.map((r) => r.stepName).filter(Boolean));
    console.log('Existing named steps:', [...existingNames]);

    let processed = 0;
    for (let i = 0; i < config.steps.length; i++) {
      if (processed >= limit) break;
      const step = config.steps[i];
      if (existingNames.has(step.name)) {
        console.log(`[${i + 1}/${config.steps.length}] Skipping existing "${step.name}".`);
        continue;
      }

      console.log(`[${i + 1}/${config.steps.length}] Creating "${step.name}" (${step.delayUnit === 'immediate' ? 'Immediate' : `After ${step.delayValue} ${step.delayUnit}`})...`);

      const beforeSummaries = await getRowSummaries(page);
      const beforeSendCounts = new Map();
      for (const r of beforeSummaries) {
        if (r.stepName) beforeSendCounts.set(r.stepName, (beforeSendCounts.get(r.stepName) || 0) + 1);
      }

      // Reuse an existing unpopulated "Create new reply" row if one exists; otherwise add a new Message step
      let summaries = beforeSummaries;
      let target = summaries.find((r) => r.hasCreateReply);
      if (!target) {
        const beforeRows = summaries.length;
        const addNewBtn = page.getByRole('button', { name: /Add new/i }).first();
        await addNewBtn.scrollIntoViewIfNeeded();
        await addNewBtn.click();
        await page.waitForTimeout(400);
        await page.locator('.ant-dropdown:visible .ant-dropdown-menu-item').filter({ hasText: /Message/i }).first().click();
        await page.waitForFunction(
          (n) => document.querySelectorAll('button[role="switch"]').length > n,
          beforeRows,
          { timeout: 15000 }
        );
        await page.waitForTimeout(1000);
        summaries = await getRowSummaries(page);
        target = summaries.find((r) => r.hasCreateReply);
        if (!target) throw new Error('Added a Message step but could not locate its row.');
      }

      // Set delay on this row
      await setRowDelay(page, target.index, step);

      // Re-scan in case Botcake re-sorted rows by delay, then click "Create new reply"
      const createReplyBtn = page.getByRole('button', { name: 'Create new reply', exact: true }).first();
      await createReplyBtn.scrollIntoViewIfNeeded();
      await createReplyBtn.click();
      await page.waitForURL(/\/message\/\d+\/create/, { timeout: 15000 });
      await page.waitForTimeout(1500);

      // Populate all cards & quick replies & save flow
      await buildFlowCards(page, step.cards, step.quickReplies || []);

      // Return to sequence settings and identify the newly populated row
      await page.goto(seqUrl, { waitUntil: 'domcontentloaded' });
      await page.locator('button[role="switch"]').first().waitFor({ state: 'visible', timeout: 15000 });
      await page.waitForTimeout(800);

      const afterSummaries = await getRowSummaries(page);
      let newRowIdx = -1;
      const seenCounts = new Map(beforeSendCounts);
      for (const r of afterSummaries) {
        if (!r.stepName) continue;
        const c = seenCounts.get(r.stepName) || 0;
        if (c > 0) {
          seenCounts.set(r.stepName, c - 1);
        } else {
          newRowIdx = r.index;
          break;
        }
      }
      if (newRowIdx === -1) {
        throw new Error(`Could not locate newly saved row for "${step.name}" after returning to sequence.`);
      }

      await renameRow(page, newRowIdx, step.name);

      // Verify toggle state is OFF when publishSteps === false
      if (config.publishSteps === false) {
        const checked = await page.locator('button[role="switch"]').nth(newRowIdx).getAttribute('aria-checked');
        if (checked !== 'false') {
          throw new Error(`Safety check: step "${step.name}" switch is "${checked}" instead of "false"!`);
        }
      }

      existingNames.add(step.name);
      processed++;
      console.log(`[${i + 1}/${config.steps.length}] Done: "${step.name}" (toggle OFF verified).`);
    }

    console.log(`Completed ${processed} step(s). Leaving AdsPower open on ${seqUrl}`);
  } finally {
    await browser.close();
  }
}

main().catch((err) => {
  console.error('BUILD_ERROR:', err);
  process.exit(1);
});
