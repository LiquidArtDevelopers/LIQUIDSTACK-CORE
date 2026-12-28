import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(process.argv[2], 'utf8');
let documentListeners = [];
let windowListeners = [];
let currentResults;
const replacements = [];
let focusedResults = 0;
const historyCalls = [];
const assigned = [];
const pendingRequests = [];
const statusStates = [];
const timers = new Map();
let timerSequence = 0;

class ElementFixture {
    closest() {
        return null;
    }
}

class SearchInputFixture extends ElementFixture {
    constructor() {
        super();
        this.value = '';
    }

    closest(selector) {
        return selector === '[data-blog-admin-live-search]' ? this : null;
    }
}

class FormFixture extends ElementFixture {
    constructor(searchInput) {
        super();
        this.action = 'https://example.test/admin/blog';
        this.searchInput = searchInput;
        this.controls = {
            q: searchInput,
            status: { value: '' },
            sort: { value: 'updated' },
            dir: { value: 'desc' },
            locale: Object.assign(new ElementFixture(), {
                value: '',
                closest(selector) {
                    return selector.includes('[data-blog-locale-filter]') ? this : null;
                },
            }),
        };
        this.elements = {
            namedItem: (name) => this.controls[name] || null,
        };
    }

    contains(node) {
        return Object.values(this.controls).includes(node);
    }

    checkValidity() {
        return this.searchInput.value === ''
            || this.searchInput.value.length >= 2;
    }

    matches(selector) {
        return selector === '[data-blog-trash-form]' ? false : false;
    }
}

class AnchorFixture extends ElementFixture {
    constructor(href) {
        super();
        this.href = href;
        this.target = '';
    }

    closest(selector) {
        return selector.includes('[data-blog-admin-sort]') ? this : null;
    }

    hasAttribute() {
        return false;
    }
}

const searchInput = new SearchInputFixture();
const form = new FormFixture(searchInput);
const statusDataset = {};
Object.defineProperty(statusDataset, 'state', {
    get() {
        return statusStates.at(-1) || '';
    },
    set(state) {
        statusStates.push(state);
    },
});
const status = { hidden: true, textContent: '', dataset: statusDataset };

class InputFixture extends ElementFixture {
    checked = false;

    addEventListener(type, handler) {
        this[type] = handler;
    }
}

const bulkControls = () => {
    const bulkForm = new FormFixture(searchInput);
    bulkForm.dataset = {};
    const fields = {
        '[data-blog-bulk-action]': new InputFixture(),
        '[data-blog-bulk-locale]': new ElementFixture(),
        '[data-blog-bulk-robots]': new ElementFixture(),
        '[data-blog-bulk-submit]': new ElementFixture(),
    };
    bulkForm.querySelector = (selector) => fields[selector] || null;
    return {
        '[data-blog-bulk-form]': bulkForm,
        '[data-blog-bulk-select-all]': new InputFixture(),
        '[data-blog-bulk-count]': new ElementFixture(),
        items: [new InputFixture(), new InputFixture()],
    };
};

const results = (label) => ({
    bulk: bulkControls(),
    contains(node) {
        return node === this.bulk['[data-blog-bulk-form]'];
    },
    querySelectorAll(selector) {
        return selector === '[data-blog-bulk-item]' ? this.bulk.items : [];
    },
    dataset: { blogAdminResultCount: '1', label },
    setAttribute() {},
    removeAttribute() {},
    replaceWith(next) {
        currentResults = next;
        replacements.push(next.dataset.label);
    },
    querySelector(selector) {
        if (selector === '[role="region"]') {
            return { focus() { focusedResults++; } };
        }
        return this.bulk[selector] || null;
    },
});
currentResults = results('initial');

const addListener = (collection, type, handler, options = {}) => {
    const entry = { type, handler };
    collection.push(entry);
    options.signal?.addEventListener('abort', () => {
        const index = collection.indexOf(entry);
        if (index >= 0) {
            collection.splice(index, 1);
        }
    }, { once: true });
};

const incomingForm = (search, locale, sort, dir) => ({
    elements: {
        namedItem(name) {
            if (name === 'sort' || name === 'dir') {
                return { value: name === 'sort' ? sort : dir };
            }
            if (name === 'q') {
                return { value: search };
            }
            if (name === 'status' || name === 'locale') {
                return { value: name === 'locale' ? locale : '' };
            }
            return null;
        },
    },
});

class DOMParserFixture {
    parseFromString(body) {
        const { search, locale, sort, dir } = JSON.parse(body);
        const parsedResults = results(search);
        return {
            title: `Blog ${search}`,
            querySelector(selector) {
                if (selector === '[data-blog-admin-results]') {
                    return parsedResults;
                }
                if (selector === '[data-blog-admin-filter-form]') {
                    return incomingForm(search, locale, sort, dir);
                }
                return null;
            },
        };
    }
}

class FormDataFixture {
    constructor(target) {
        this.target = target;
    }

    *[Symbol.iterator]() {
        yield ['q', this.target.controls.q.value];
        yield ['status', this.target.controls.status.value];
        yield ['locale', this.target.controls.locale.value];
        yield ['sort', this.target.controls.sort.value];
        yield ['dir', this.target.controls.dir.value];
    }
}

const location = {
    href: 'https://example.test/admin/blog',
    origin: 'https://example.test',
    assign(url) {
        assigned.push(url);
    },
};
const writeHistory = (type, url) => {
    historyCalls.push({ type, url });
    location.href = new URL(url, location.href).href;
};
const windowRef = {
    location,
    history: {
        pushState(_state, _title, url) {
            writeHistory('push', url);
        },
        replaceState(_state, _title, url) {
            writeHistory('replace', url);
        },
    },
    DOMParser: DOMParserFixture,
    fetch(url, options) {
        return new Promise((resolve) => {
            pendingRequests.push({ url, options, resolve });
        });
    },
    addEventListener(type, handler, options) {
        addListener(windowListeners, type, handler, options);
    },
    setTimeout(handler) {
        const id = ++timerSequence;
        timers.set(id, handler);
        return id;
    },
    clearTimeout(id) {
        timers.delete(id);
    },
    confirm() {
        return true;
    },
};
const documentRef = {
    title: 'Blog initial',
    querySelector(selector) {
        if (selector === '[data-blog-admin-filter-form]') {
            return form;
        }
        if (selector === '[data-blog-admin-results]') {
            return currentResults;
        }
        if (selector === '[data-blog-admin-filter-status]') {
            return status;
        }
        return currentResults.querySelector(selector);
    },
    querySelectorAll(selector) {
        return currentResults.querySelectorAll(selector);
    },
    addEventListener(type, handler, options) {
        addListener(documentListeners, type, handler, options);
    },
    importNode(node) {
        return node;
    },
};

const sandbox = {
    window: windowRef,
    document: documentRef,
    AbortController,
    Element: ElementFixture,
    HTMLFormElement: FormFixture,
    HTMLInputElement: InputFixture,
    HTMLSelectElement: InputFixture,
    HTMLButtonElement: ElementFixture,
    HTMLAnchorElement: AnchorFixture,
    FormData: FormDataFixture,
    URL,
    URLSearchParams,
    Symbol,
};
vm.runInNewContext(source, sandbox, { filename: process.argv[2] });

const dispatchDocument = (type, target) => {
    const event = {
        target,
        button: 0,
        ctrlKey: false,
        metaKey: false,
        shiftKey: false,
        altKey: false,
        preventDefault() {},
    };
    documentListeners
        .filter((entry) => entry.type === type)
        .forEach((entry) => entry.handler(event));
};
const runNextTimer = () => {
    const entry = timers.entries().next();
    if (entry.done) {
        throw new Error('Expected a pending live-search timer.');
    }
    const [id, handler] = entry.value;
    timers.delete(id);
    return handler();
};
const responseFor = (request) => ({
    ok: true,
    url: request.url,
    headers: { get: () => 'text/html; charset=utf-8' },
    text: () => JSON.stringify({
        search: new URL(request.url).searchParams.get('q') || 'empty',
        locale: new URL(request.url).searchParams.get('locale') || '',
        sort: new URL(request.url).searchParams.get('sort') || 'updated',
        dir: new URL(request.url).searchParams.get('dir') || 'desc',
    }),
});
const failedResponseFor = (request) => ({
    ok: false,
    url: request.url,
    headers: { get: () => 'text/html; charset=utf-8' },
    text: () => '',
});

const checkBulk = () => {
    const bulk = currentResults.bulk;
    const all = bulk['[data-blog-bulk-select-all]'];
    const count = bulk['[data-blog-bulk-count]'];
    const submit = bulk['[data-blog-bulk-form]'].querySelector('[data-blog-bulk-submit]');
    const initial = count.textContent === '0' && submit.disabled;
    all.checked = true;
    all.change();
    const complete = count.textContent === '2' && !submit.disabled;
    bulk.items[0].checked = false;
    bulk.items[0].change();
    return initial && complete && count.textContent === '1' && all.indeterminate;
};
const initialBulkForm = currentResults.bulk['[data-blog-bulk-form]'];
const initialBulk = checkBulk();

searchInput.value = 'first';
dispatchDocument('input', searchInput);
const firstTask = runNextTimer();

searchInput.value = 'second';
dispatchDocument('input', searchInput);
const firstAborted = pendingRequests[0].options.signal.aborted;
const secondTask = runNextTimer();
pendingRequests[1].resolve(responseFor(pendingRequests[1]));
await secondTask;
pendingRequests[0].resolve(responseFor(pendingRequests[0]));
await firstTask;

searchInput.value = 'third';
dispatchDocument('input', searchInput);
const thirdTask = runNextTimer();
pendingRequests[2].resolve(responseFor(pendingRequests[2]));
await thirdTask;

windowListeners
    .filter((entry) => entry.type === 'popstate')
    .forEach((entry) => entry.handler({}));
pendingRequests[3].resolve(responseFor(pendingRequests[3]));
for (let index = 0; index < 6; index += 1) {
    await Promise.resolve();
}

const filterLanguage = async (choice) => {
    const target = form.controls.locale;
    target.value = choice;
    dispatchDocument('change', target);
    const request = pendingRequests.at(-1);
    request.resolve(responseFor(request));
    for (let index = 0; index < 6; index += 1) {
        await Promise.resolve();
    }
    return form.controls.locale.value;
};
const languageChanges = [await filterLanguage('eu')];
const sortUrl = new URL(location.href);
sortUrl.searchParams.set('sort', 'title');
sortUrl.searchParams.set('dir', 'asc');
dispatchDocument('click', new AnchorFixture(sortUrl.href));
const sortRequest = pendingRequests.at(-1);
sortRequest.resolve(responseFor(sortRequest));
for (let index = 0; index < 6; index += 1) {
    await Promise.resolve();
}
languageChanges.push(await filterLanguage(''));
searchInput.value = 'failure';
dispatchDocument('input', searchInput);
const failureTask = runNextTimer();
pendingRequests.at(-1).resolve(failedResponseFor(pendingRequests.at(-1)));
await failureTask;

process.stdout.write(JSON.stringify({
    firstAborted,
    languageChanges,
    focusedResults,
    initialBulk,
    previousBulkReleased: !initialBulkForm.dataset.blogBulkEnhanced,
    reactiveBulk: checkBulk(),
    historyTypes: historyCalls.map((entry) => entry.type),
    historyUrls: historyCalls.map((entry) => entry.url),
    replacements,
    assigned,
    statusStates,
    statusState: status.dataset.state,
    statusText: status.textContent,
    statusHidden: status.hidden,
}));
