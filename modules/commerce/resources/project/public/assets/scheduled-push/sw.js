/* Dedicated scope. Deliberately does not intercept requests or cache private pages. */
// Only accept routes from the installation. Push data never supplies a URL.
const configured = new URL(self.location.href).searchParams;
const routes = new Map();
for (const language of ['es','eu','en']) {
    const path = configured.get(language);
    if (path && /^\/(?!\/)[\p{L}\p{N}._/-]*$/u.test(path) && !/\/\.{1,2}(?:\/|$)/.test(path)) {
        routes.set(language, new URL(path, self.location.href).pathname);
    }
}
const chatPath = locale => routes.get(locale) || routes.get('es');
self.addEventListener('push', event => {
    const data = event.data?.json();
    if (data?.type !== 'scheduled.chat' || !Number.isSafeInteger(data.unread) || data.unread <= 0) return;
    const locale = routes.has(data.locale) ? data.locale : 'es';
    const [title, body] = ({
        es: ['Cursos', 'Tienes mensajes nuevos de administración.'],
        eu: ['Ikastaroak', 'Administrazioaren mezu berriak dituzu.'],
        en: ['Courses', 'You have new messages from the team.']
    })[locale];
    event.waitUntil(Promise.all([
        self.registration.showNotification(title, {
            body, tag: 'scheduled-chat', data: { locale }
        }),
        Promise.resolve(self.navigator.setAppBadge?.(data.unread)).catch(() => {})
    ]));
});

self.addEventListener('notificationclick', event => {
    event.notification.close();
    event.waitUntil((async () => {
        const path = chatPath(event.notification.data?.locale);
        if (!path) return;
        const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const current = windows.find(client => {
            const url = new URL(client.url);
            return url.pathname === path && url.hash === '#chat';
        });
        if (current) await current.focus();
        else await self.clients.openWindow(path + '#chat');
    })());
});
