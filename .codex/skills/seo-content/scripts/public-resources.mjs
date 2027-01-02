/**
 * Register before page.goto() on a fresh Playwright page. Never persists
 * request URLs, headers, IPs, cookies or API keys. The caller owns the page.
 */
export function watchPublicResources(page, origin, { cookieLad = false } = {}) {
    const site = new URL(origin).origin;
    const issues = new Set();
    const checks = [];
    let loads = 0;
    let validations = 0;
    let localValidations = 0;
    function response(res) {
        const url = new URL(res.url());
        if (url.origin === site && res.status() >= 400) {
            issues.add(`HTTP ${res.status()} ${res.request().resourceType()} en el sitio`);
        }
        if (!cookieLad) return;
        if (url.origin === 'https://webda.eus' && url.pathname === '/apis/cookielad/loader.js') loads++;
        if (!url.pathname.endsWith('/api/validate-key.php')) return;
        if (url.origin === site) localValidations++;
        if (url.origin === 'https://webda.eus' && url.pathname === '/apis/cookielad/api/validate-key.php') {
            validations++;
            checks.push((async () => {
                try {
                    const result = await res.json();
                    if (res.status() !== 200 || result.valid !== true || result.domain !== site) {
                        issues.add('CookieLAD no confirma el origen');
                    }
                } catch {
                    issues.add('Respuesta de CookieLAD ilegible');
                }
            })());
        }
    }
    function failure(req) {
        if (new URL(req.url()).origin === site) issues.add(`Fallo de red ${req.resourceType()} en el sitio`);
    }
    page.on('response', response);
    page.on('requestfailed', failure);
    return async function finish() {
        page.off('response', response);
        page.off('requestfailed', failure);
        await Promise.all(checks);
        if (cookieLad && (loads !== 1 || validations !== 1 || localValidations)) {
            issues.add(`CookieLAD · cargas ${loads}, validaciones en proveedor ${validations}, locales ${localValidations}`);
        }
        if (issues.size) throw new Error([...issues].join('\n'));
    };
}
