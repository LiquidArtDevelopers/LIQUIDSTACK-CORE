import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { pathToFileURL } from 'node:url';
import webpush from 'web-push';

const providers = /^https:\/\/(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|web\.push\.apple\.com|(?:[a-z0-9-]+\.)?notify\.windows\.com)\/[a-zA-Z0-9._?=&:%/+-]+$/;

function validKey(value, length) {
    if (typeof value !== 'string' || value.length > 96) return false;
    const bytes = Buffer.from(value, 'base64url');
    return bytes.length === length && bytes.toString('base64url') === value && (length !== 65 || bytes[0] === 4);
}

export async function deliver(task, env, send = webpush.sendNotification.bind(webpush)) {
    const { subscription, unread, locale } = task;
    const { endpoint, keys } = subscription ?? {};
    if (typeof endpoint !== 'string' || endpoint.length > 2048 || !providers.test(endpoint)
        || !validKey(keys?.p256dh, 65) || !validKey(keys?.auth, 16)
        || !Number.isSafeInteger(unread) || unread < 1 || !['es', 'eu', 'en'].includes(locale)) return 'gone';
    if (env.SCHEDULED_PUSH_ENABLED !== '1' || !env.SCHEDULED_PUSH_SUBJECT?.startsWith('mailto:')
        || !validKey(env.SCHEDULED_PUSH_PUBLIC_KEY, 65) || !validKey(env.SCHEDULED_PUSH_PRIVATE_KEY, 32)) return 'retry';
    try {
        await send({ endpoint, keys: { p256dh: keys.p256dh, auth: keys.auth } },
            JSON.stringify({ type: 'scheduled.chat', unread, locale }), {
                TTL: 3600,
                timeout: 10000,
                urgency: 'normal',
                topic: 'scheduled-chat',
                vapidDetails: {
                    subject: env.SCHEDULED_PUSH_SUBJECT,
                    publicKey: env.SCHEDULED_PUSH_PUBLIC_KEY,
                    privateKey: env.SCHEDULED_PUSH_PRIVATE_KEY
                }
            });
        return 'sent';
    } catch (error) {
        return [404, 410].includes(error?.statusCode) ? 'gone' : 'retry';
    }
}

// One JSON line per delivery. No raw push payload, URL, keys or provider diagnostics on stderr.
async function consume(input, output) {
    for await (const line of createInterface({ input, crlfDelay: Infinity })) {
        if (Buffer.byteLength(line) > 4096) throw new Error('push.frame');
        const result = await deliver(JSON.parse(line), process.env);
        output.write(result + '\n');
    }
}

async function main() {
    if (process.argv[2] === '--stdio') {
        await consume(process.stdin, process.stdout);
        return;
    }
    // A worker host can run PHP over an externally provisioned SSH connection.
    // The remote command is a local service setting, never an HTTP parameter.
    const [mode, command, ...args] = process.argv.slice(2);
    if (mode !== '--bridge' || !command) throw new Error('push.cli');
    const env = { ...process.env };
    delete env.SCHEDULED_PUSH_PRIVATE_KEY;
    const php = spawn(command, args, { env, stdio: ['pipe', 'pipe', 'ignore'], shell: false });
    const close = new Promise((resolve, reject) => {
        php.once('error', reject);
        php.stdin.once('error', reject);
        php.once('close', code => code === 0 ? resolve() : reject(new Error('push.bridge')));
    });
    try {
        await Promise.all([consume(php.stdout, php.stdin), close]);
    } finally {
        if (php.exitCode === null) php.kill();
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    main().catch(() => { process.exitCode = 1; });
}
