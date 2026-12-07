# Botcake Sequence Builder (AdsPower + Playwright)

Automates creating Botcake Messenger sequences (`Within 24 hour window`, images, text, videos, buttons, delays, and step names) directly inside your **AdsPower** browser profile from a JSON config.

## Setup (Already Installed)
- Uses Node.js + `playwright-core`
- Connects to your running AdsPower Local API (`http://local.adspower.net:50325`)

## How to Run
1. Make sure your AdsPower app is open and the target profile (e.g., `Ange Kgb`) is logged into Botcake.
2. Create or edit a JSON file under `sequences/` (see [`sequences/test-10-steps.json`](./sequences/test-10-steps.json)).
3. Run from this folder:
   ```powershell
   node build-sequence.mjs sequences/test-10-steps.json
   ```
   Optional test flag to build only the first N missing steps:
   ```powershell
   node build-sequence.mjs sequences/test-10-steps.json --limit=1
   ```

## JSON Config Format
- `adspowerProfile`: Profile name in AdsPower (e.g., `"Ange Kgb"`)
- `adspowerUserId`: Optional AdsPower profile ID (e.g., `"k1cnm3ol"`)
- `pageName`: Exact Botcake page name check before making edits (e.g., `"Lunas Herbal Coffee"`)
- `pageId`: Botcake page ID from the URL (`https://botcake.io/<pageId>/sequence`)
- `sequenceName`: Sequence name (created if missing, reused if existing; already-named steps are skipped)
- `publishSteps`: Set `false` to verify every step toggle remains **OFF**
- `steps[]`:
  - `name`: Step label (e.g., `"Test Message 1"`)
  - `delayUnit`: `"immediate"`, `"minute"`, `"hour"`, or `"day"`
  - `delayValue`: Number (`0` for immediate)
  - `cards[]`: Ordered list of `"image"` (`file`), `"text"` (`text`), `"video"` (`file`, max 15 MB per Botcake's UI), with optional `buttons: [{ "type": "url", "title": "...", "url": "https://..." }]` (max 20 chars for title).
