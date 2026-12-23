// Providers extend the native editor; they never introduce another editor UI.
const providers = new Map();

export function registerInlineEditProvider(name, provider) {
  if (!/^[a-z][a-z0-9_-]*$/.test(name) || typeof provider?.resolve !== 'function' || typeof provider?.save !== 'function') {
    throw new TypeError('Invalid inline editing provider.');
  }
  providers.set(name, provider);
  return () => { if (providers.get(name) === provider) providers.delete(name); };
}

export function inlineProviderName(element) {
  return element?.closest?.('[data-inline-provider]')?.dataset.inlineProvider || null;
}

export function getInlineEditProvider(element) {
  const provider = providers.get(inlineProviderName(element));
  return provider && provider.canEdit?.(element) === true ? provider : null;
}
