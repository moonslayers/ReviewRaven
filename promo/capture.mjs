// Regenerates docs/assets/reviewraven-promo.gif from promo/readme-promo.html.
//
// Needs playwright-core in a SCRATCH dir (do NOT add it to the project deps)
// and a Playwright-cached Chromium, e.g.:
//   mkdir -p /tmp/opencode/promo-cap && npm init -y && npm i playwright-core
//   cp promo/capture.mjs /tmp/opencode/promo-cap/cap.mjs && node cap.mjs
//
// Recipe (7.2 s loop, 960x540 palette GIF ≈ 1.5 MB):
//   node cap.mjs            # records promo/*.webm via recordVideo
//   ffmpeg -y -ss 0.4 -t 7.2 -i promo/<file>.webm \
//     -vf "fps=12,scale=960:-1:flags=lanczos,palettegen=max_colors=256" palette.png
//   ffmpeg -y -ss 0.4 -t 7.2 -i promo/<file>.webm -i palette.png \
//     -lavfi "fps=12,scale=960:-1:flags=lanczos [x]; [x][1:v] paletteuse=dither=bayer:bayer_scale=5" \
//     docs/assets/reviewraven-promo.gif
//   rm promo/<file>.webm
import { chromium } from 'playwright-core';

const CHROME =
  process.env.CHROME_PATH ||
  `${process.env.HOME}/.cache/ms-playwright/chromium-1254/chrome-linux64/chrome`;
const TARGET = new URL('./readme-promo.html', import.meta.url).href;
const OUTDIR = new URL('./', import.meta.url).pathname;

const browser = await chromium.launch({
  executablePath: CHROME,
  args: ['--no-sandbox', '--force-device-scale-factor=1'],
});
const context = await browser.newContext({
  viewport: { width: 1280, height: 720 },
  deviceScaleFactor: 1,
  recordVideo: { dir: OUTDIR, size: { width: 1280, height: 720 } },
});
const page = await context.newPage();
await page.goto(TARGET);
await page.waitForTimeout(8000); // one full 7.2 s loop + margin
await context.close();
await browser.close();
console.log('video recorded in', OUTDIR);
