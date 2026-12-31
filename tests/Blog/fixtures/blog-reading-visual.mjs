// Opt in with an existing browser and Playwright installation:
// node tests/Blog/fixtures/blog-reading-visual.mjs [compiled-blog-article.css]
// PLAYWRIGHT_CORE may point to a local playwright-core package. Set
// PLAYWRIGHT_CHANNEL=chrome to use installed Chrome instead of bundled Chromium.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { resolve } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const standalone = fileURLToPath(new URL('../../../modules/blog/published/assets/blog-public.css', import.meta.url));
const styles = [standalone, ...process.argv.slice(2).map(file => resolve(file))];
const photo = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==';
const topics = ['The opening round', 'The fastest run', 'From the qualifiers to the final',
  'The decisive gate', 'Crossing the finish line', 'The next generation'];

function article(project, desktop) {
  const sections = topics.map((title, i) => `
    <section class="blogDocument__section" aria-labelledby="part-${i}">
      <h2 class="blogDocument__heading" id="part-${i}">${title}</h2>
      <p class="blogDocument__paragraph">The river rose overnight. By the time the boats
        reached the starting line, the current had shifted towards the far bank.
        The competitors had a few minutes to choose their route through the gates.</p>
    </section>`).join('');
  const links = topics.map((title, i) =>
    `<li><a href="#part-${i}" data-step="0${i + 1}">${title}</a></li>`).join('');
  return `<!doctype html><html lang="en"><body class="blog-article-page">
    <header class="hero07 blogArticleHero blogArticleHero--hero07">
      <img class="hero07-media" src="${photo}" alt="" width="1200" height="675">
      <div class="hero07-content"><div class="moduleH1Type04 blogArticleHero-heading">
        <h1 class="moduleH1Type04-title">A bronze medal in the men's kayak slalom final</h1>
      </div></div>
    </header>
    <main${project ? ' class="blogArticleMain blog-article artBlogArticle01 artBlogArticle01--cover"' : ''}>
      <div class="artBlogArticle01-reading">
        <aside class="artBlogArticle01-side">
          <details class="artBlogArticle01-contents"${desktop ? ' open' : ''}>
            <summary>In this article</summary><ol>${links}</ol>
          </details>
        </aside>
        <div class="blogDocument blogDocument--cover blogDocument--background-white">
          <figure class="blogDocument__image blogDocument__image--content">
            <picture class="blogDocument__picture">
              <img class="blogDocument__imageElement" src="${photo}" alt="" width="700" height="700">
            </picture>
          </figure>${sections}
          <p class="blogDocument__textParagraph">
            <span class="blogDocument__inline blogDocument__inline--background-basic-yellow">Check in</span>
          </p>
          ${['neutral', 'info', 'warning'].map(tone =>
            `<aside class="blogDocument__textCallout blogDocument__callout--${tone}">Note</aside>`).join('')}
          ${['default', 'accent', 'minimal'].map(preset =>
            `<blockquote class="blogDocument__textQuote blogDocument__quote--preset-${preset}">Text</blockquote>`).join('')}
        </div>
      </div>
    </main></body></html>`;
}

async function measure() {
  await document.fonts.ready;
  const h1 = document.querySelector('h1');
  // Resolve color-mix(), alpha and inherited colors in the same browser as the layout.
  const ctx = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
  const paint = color => { ctx.fillStyle = color; ctx.fillRect(0, 0, 1, 1); };
  const luminance = () => {
    const [r, g, b] = Array.from(ctx.getImageData(0, 0, 1, 1).data, n => n / 255)
      .map(c => c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
  };
  const layers = [];
  for (let node = h1; node; node = node.parentElement) layers.unshift(getComputedStyle(node).backgroundColor);
  paint('white');
  layers.forEach(paint);
  const background = luminance();
  paint(getComputedStyle(h1).color);
  const foreground = luminance();
  const contrast = (Math.max(background, foreground) + 0.05) / (Math.min(background, foreground) + 0.05);
  const heading = document.querySelectorAll('.blogDocument h2')[2];
  const prev = heading.parentElement.previousElementSibling.querySelector('p').getBoundingClientRect();
  const next = heading.nextElementSibling.getBoundingClientRect();
  const rect = heading.getBoundingClientRect();
  const overflow = [...document.querySelectorAll('html,body,header,h1,main,aside,summary,li,.blogDocument,h2,p,figure')]
    .filter(node => node.clientWidth && (node.scrollWidth > node.clientWidth + 1 ||
      node.getBoundingClientRect().left < -1 || node.getBoundingClientRect().right > innerWidth + 1))
    .map(node => node.className || node.tagName);
  return { background, contrast, overflow, before: rect.top - prev.bottom,
    after: next.top - rect.bottom, column: next.width, titleHeight: h1.offsetHeight };
}

const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL });
try {
  const page = await browser.newPage({ offline: true, serviceWorkers: 'block' });
  await page.route('**/*', route => route.abort());
  for (const file of styles) {
    for (const width of [320, 375, 768, 1024, 1440, 2560]) {
      await page.setViewportSize({ width, height: 900 });
      await page.setContent(article(file !== standalone, width >= 992));
      await page.addStyleTag({ path: file });
      // Reproduce consumer styles loaded after the resource, including the inherited white title.
      await page.addStyleTag({ content: `
        .hero07-content, .moduleH1Type04.blogArticleHero-heading { color: white; }
        .blogArticleHero .blogArticleHero-heading h1 { color: inherit; }
        section { display: flex; flex-direction: column; padding: 5rem 0; gap: 10rem; }
        .artBlogArticle01.blog-article:not(:has(.blogDocument--layout)) { width: min(100% - 3rem, 80%); }
      ` });
      const m = await page.evaluate(measure);
      const label = `${file} at ${width}px: ${JSON.stringify(m)}`;
      assert.ok(m.titleHeight > 0 && m.background > 0.6 && m.contrast >= 4.5, label);
      assert.ok(m.before >= 12 && m.before <= 48 && m.after >= 4 && m.after <= 24, label);
      assert.ok(m.column >= Math.min(width - 48, 640), label);
      assert.deepEqual(m.overflow, [], label);
      if (width < 992) {
        const summary = page.locator('.artBlogArticle01-contents summary');
        const rect = await summary.boundingBox();
        assert.ok(rect && rect.height >= 44, label);
        // Hit the bottom of the row, where the old padding did nothing.
        await summary.click({ position: { x: 8, y: rect.height - 3 } });
        assert.ok(await summary.evaluate(el => el.parentElement.open), label);
        await summary.press('Enter');
        assert.equal(await summary.evaluate(el => el.parentElement.open), false, label);
      }
      const formats = await page.evaluate(() => {
        const backgrounds = selector => Array.from(document.querySelectorAll(selector), el => {
          const css = getComputedStyle(el);
          return [css.backgroundColor, css.borderInlineStartWidth].join('/');
        });
        const mark = document.querySelector('.blogDocument__inline');
        return {
          swatch: getComputedStyle(mark).backgroundColor,
          size: getComputedStyle(mark).fontSize === getComputedStyle(mark.parentNode).fontSize,
          notes: backgrounds('.blogDocument__textCallout'),
          quotes: backgrounds('.blogDocument__textQuote'),
        };
      });
      assert.equal(formats.size, true, label);
      assert.notEqual(formats.swatch, 'rgba(0, 0, 0, 0)', label);
      assert.equal(new Set(formats.notes).size, 3, label);
      assert.equal(new Set(formats.quotes).size, 3, label);
      console.log(label);
    }
  }
} finally {
  await browser.close();
}
