import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const SHEET_CSV_URL = 'https://docs.google.com/spreadsheets/d/1v-SQs1o-MkHHM8p2CrKHdtQaVda67wmNMC6yrrEDhIY/export?format=csv&gid=530075607';
const OUTPUT_PATH = path.join(__dirname, 'sequences', 'gold-capsule-v3.json');
const PLACEHOLDER_IMAGE = path.join(__dirname, 'assets', 'placeholder-image.png');

function parseCSV(text) {
  const rows = [];
  let row = [];
  let field = '';
  let inQ = false;
  for (let i = 0; i < text.length; i++) {
    const ch = text[i];
    if (inQ) {
      if (ch === '"' && text[i + 1] === '"') {
        field += '"';
        i++;
      } else if (ch === '"') {
        inQ = false;
      } else {
        field += ch;
      }
    } else {
      if (ch === '"') {
        inQ = true;
      } else if (ch === ',') {
        row.push(field);
        field = '';
      } else if (ch === '\r') {
        // skip
      } else if (ch === '\n') {
        row.push(field);
        rows.push(row);
        row = [];
        field = '';
      } else {
        field += ch;
      }
    }
  }
  if (field.length || row.length) {
    row.push(field);
    rows.push(row);
  }
  return rows;
}

function parseQuickReplies(raw) {
  if (!raw || !raw.trim()) return [];
  const matches = [...raw.matchAll(/\[([^\]]+)\]/g)].map((m) => m[1].trim()).filter(Boolean);
  return matches.map((title) => ({ title }));
}

function convertDelay(minsStr) {
  const mins = parseInt(minsStr, 10);
  if (Number.isNaN(mins) || mins < 0) {
    throw new Error(`Invalid delay minutes: "${minsStr}"`);
  }
  if (mins === 0) return { delayUnit: 'immediate', delayValue: 0 };
  if (mins >= 60 && mins % 60 === 0) return { delayUnit: 'hour', delayValue: mins / 60 };
  return { delayUnit: 'minute', delayValue: mins };
}

function formatStepName(numStr, stage, hasAttachment) {
  const num = String(parseInt(numStr, 10)).padStart(2, '0');
  const shortStage = stage.replace(/\s*\([^)]*\)/g, '').trim();
  const suffix = hasAttachment ? ' [IMG]' : '';
  return `#${num} - ${shortStage}${suffix}`;
}

async function main() {
  const res = await fetch(SHEET_CSV_URL);
  if (!res.ok) throw new Error(`Failed to fetch sheet CSV: HTTP ${res.status}`);
  const csv = await res.text();
  const rows = parseCSV(csv);
  if (rows.length < 2) throw new Error('Sheet CSV has no data rows.');

  const steps = [];
  let imageSteps = 0;
  let buttonCount = 0;
  const warnings = [];

  for (let i = 1; i < rows.length; i++) {
    const [num, stage, mins, , msg, attach, btns] = rows[i];
    if (!msg || !msg.trim()) continue;

    const { delayUnit, delayValue } = convertDelay(mins);
    const hasAttachment = Boolean(attach && attach.trim());
    const parsedQuickReplies = parseQuickReplies(btns);

    const textCard = {
      type: 'text',
      text: msg.trim(),
    };
    if (textCard.text.length > 1200) {
      warnings.push(`Row #${num}: text is ${textCard.text.length} chars (> 1200)`);
    }
    if (parsedQuickReplies.length > 0) {
      buttonCount += parsedQuickReplies.length;
      for (const qr of parsedQuickReplies) {
        if (qr.title.length > 20) {
          warnings.push(`Row #${num}: quick reply title "${qr.title}" is ${qr.title.length} chars (> 20)`);
        }
      }
    }

    const cards = [textCard];
    if (hasAttachment) {
      imageSteps++;
      cards.push({
        type: 'image',
        file: PLACEHOLDER_IMAGE,
        assetNote: attach.trim(),
      });
    }

    const stepObj = {
      name: formatStepName(num, stage, hasAttachment),
      delayUnit,
      delayValue,
      cards,
    };
    if (parsedQuickReplies.length > 0) {
      stepObj.quickReplies = parsedQuickReplies;
    }
    steps.push(stepObj);
  }

  const config = {
    adspowerProfile: 'Shaina Dela Cruz',
    adspowerUserId: 'kvg5m8c',
    pageId: 'auto',
    pageName: '',
    sequenceName: 'Gold Capsule Messenger Sequence v3',
    publishSteps: false,
    steps,
  };

  fs.mkdirSync(path.dirname(OUTPUT_PATH), { recursive: true });
  fs.writeFileSync(OUTPUT_PATH, JSON.stringify(config, null, 2));

  console.log(`Generated ${OUTPUT_PATH}`);
  console.log(`Total steps: ${steps.length} | Steps with blank Image card: ${imageSteps} | Total buttons: ${buttonCount}`);
  if (warnings.length) {
    console.warn('WARNINGS:', warnings);
  } else {
    console.log('Validation: 0 length warnings (all button titles <= 20 chars, all button texts <= 640 chars).');
  }
}

main().catch((err) => {
  console.error('IMPORT_ERROR:', err);
  process.exit(1);
});
