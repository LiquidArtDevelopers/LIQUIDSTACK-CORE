// Local browser smoke test with real PHP markup, no login, database or outgoing requests.
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../../', import.meta.url));
const require = createRequire(import.meta.url);
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const html = execFileSync('php', ['-r', String.raw`
require 'vendor/autoload.php';
use App\Core\Blog\{BlogPostSummary, BlogPostVariant};
use App\Core\Blog\Http\BlogAdminHtmlRenderer;
$time = new DateTimeImmutable('2026-12-29T14:10:00Z');
$rows = [];
foreach (['es', 'eu'] as $i => $locale) {
    $rows[] = new BlogPostSummary(
        '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-22222222222'.$i,
        $locale, 'titulo-'.$locale, 'Prueba de edición', $i ? BlogPostVariant::DRAFT : BlogPostVariant::PUBLISHED,
        $i ? null : $time, 3, $time
    );
}
echo (new BlogAdminHtmlRenderer())->index(
    '/gestor/blog', $rows, true, canViewMedia: true, canPublish: true, canDelete: true,
    publicPaths: ['es'=>'/es/blog', 'eu'=>'/eu/blog'], csrf: 'fixture', canDuplicate: true, showAnalytics: true
);
`], { cwd: root });

const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL });
try {
    for (const width of [1550, 320]) {
        const page = await browser.newPage({
            viewport: { width, height: 900 }, offline: true, serviceWorkers: 'block',
            reducedMotion: width === 320 ? 'reduce' : 'no-preference'
        });
        page.setDefaultTimeout(5000);
        const errors = [];
        const posts = [];
        let conflict = false;
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => {
            const request = route.request();
            const { pathname, searchParams } = new URL(request.url());
            if (pathname === '/gestor/blog') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
            const asset = pathname.match(/^\/assets\/modules\/(blog|webadmin)\/([a-z0-9._-]+)$/);
            if (asset && !asset[2].startsWith('.')) {
                return route.fulfill({ path: join(root, 'modules', asset[1], 'published/assets', asset[2]) });
            }
            if (pathname !== '/gestor/blog/posts/quick-edit') return route.abort();
            if (request.method() === 'POST') {
                const body = new URLSearchParams(request.postData());
                posts.push(body);
                return conflict
                    ? route.fulfill({ status: 409, json: { ok: false, error: 'conflict' } })
                    : route.fulfill({ json: { ok: true, status: body.get('status'), lock_version: 4 } });
            }
            const published = searchParams.get('locale') === 'es';
            return route.fulfill({ json: {
                ok: true, csrf: 'fixture', post: searchParams.get('post'), locale: searchParams.get('locale'),
                h1: 'Prueba de edición', slug: 'titulo', status: published ? 'published' : 'draft',
                can_publish: published, can_assign_categories: published,
                lock_version: 3, tag_workspace_version: 0, category_workspace_version: 2, category_assignment_version: 4,
                robots_index: published, robots_index_locked: !published,
                categories: published ? [
                    { id: 'a', label: 'Escuela', selected: true },
                    { id: 'b', label: 'Actividades', selected: false }
                ] : []
            } });
        });

        await page.goto('https://fixture.invalid/gestor/blog');
        const rows = page.locator('.blogAdminPage__post');
        const panel = page.locator('.blogAdminPage__quickPanel:visible');
        const save = panel.locator('[type="submit"]');
        const summary = rows.first().locator('.blogAdminPage__postDetails summary');
        await summary.press('Enter');
        await rows.first().locator('.blogAdminPage__postDetails[open]').waitFor({ state: 'attached' });
        await summary.press('Space');
        await rows.first().locator('[data-blog-quick-edit]').press('Enter');
        await panel.locator('[name=h1]').fill('Título actualizado');
        await panel.locator('[name=robots_index]').uncheck();
        await panel.locator('[name="categories[]"]').last().check();
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), 0);
        await save.click();
        await page.locator('dialog[open]').waitFor();
        assert.equal(posts.length, 0);
        await page.keyboard.press('Escape');
        await save.click();
        await page.locator('dialog[open] .blogEditor__confirmDialogConfirm').click();
        await panel.waitFor({ state: 'hidden' });
        assert.equal(posts.length, 1);
        assert.deepEqual(posts[0].getAll('categories[]'), ['a', 'b']);
        assert.deepEqual([...posts[0].keys()].filter(key => key !== 'categories[]').sort(), [
            'assign_categories', 'category_assignment_version', 'category_workspace_version', 'csrf',
            'h1', 'locale', 'lock_version', 'post', 'robots_index', 'slug', 'status', 'tag_workspace_version'
        ]);
        assert.equal(posts[0].get('robots_index'), '0');
        assert.equal(posts[0].get('h1'), 'Título actualizado');
        assert.equal(posts[0].get('category_assignment_version'), '4');

        // A refresh replaces all rows. The new buttons must work and must not
        // submit categories when their assignment is unavailable.
        conflict = true;
        await rows.last().locator('[data-blog-quick-edit]').click();
        await panel.locator('[name=slug]').fill('otro');
        assert.ok(await panel.locator('[name=status]').isDisabled());
        assert.ok(await panel.locator('[name=robots_index]').isDisabled());
        assert.equal(await panel.locator('[name="categories[]"]').count(), 0);
        await save.click();
        await panel.locator('[data-state=error]').waitFor();
        assert.equal(posts.length, 2);
        assert.equal(posts[1].get('assign_categories'), null);
        assert.equal(await panel.locator('[name=slug]').inputValue(), 'otro');
        await panel.locator('button[type=button]').click();
        await panel.waitFor({ state: 'hidden' });
        assert.deepEqual(errors, []);
        await page.close();
    }
} finally {
    await browser.close();
}
