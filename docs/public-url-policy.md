# Optional public URL policy

The legacy defaults are unchanged. A consumer can explicitly opt in through its private environment:

```dotenv
LANG_DEFAULT_PREFIX=0
URL_TRAILING_SLASH=1
```

With `MULTILANG=1`, the first flag assigns unprefixed public paths to `LANG_DEFAULT`, independently of optional language cookies or browser preference. Other supported locales keep their explicit prefix. A redundant default-language prefix redirects to the prefixless path. The second flag spells public page paths with a trailing slash. File-like paths keep their filename spelling. Queries are preserved, and normalization redirects apply only to GET/HEAD.

The normal `Application` and `UrlResolver` continue to own routing. Operational module routes keep their pre-legacy dispatch; legacy POST endpoints keep their existing exact routes. The project's Apache configuration must not install an opposing remove-slash redirect. The consumer owns its static route map and its homepage aliases.

`homePath` and `resolve_localized_href` use the same opt-in policy. An already final localized path should use `include_lang => false`. External links, anchors and queries retain their existing contract. A non-default homepage may have a project-owned alias route, for example `/eu/` leading to the actual content page, without changing the generic home helper.

Route definitions may additionally declare `translation_key` to identify explicit equivalents independently of array order. A missing or ambiguous target is omitted. Routes without that new attribute retain their existing positional behavior. The language-link helper, hreflang, schema and sitemap use that identity consistently; `content` remains the catalog identity and the fallback for existing sitemap grouping.

These optional capabilities require regression tests for legacy consumers, prefixed and unprefixed public paths, query preservation, files, operational modules, asymmetric locale maps and unknown paths. They are not permission to rewrite business routes or publish a fork of the application.

## Blog and Commerce public integration

Both module configuration loaders accept an optional explicit environment argument; native providers and factories pass the existing ModuleRuntimeContext environment. Without it, legacy behavior remains unchanged. The shared public policy projects the default-language namespace from configured bases, while internal namespace bases and persisted product paths remain without a trailing slash. Config declarations remain project-owned, literal and validated; neither Composer nor GET/HEAD rewrites them or persisted URLs.

Canonical page paths, article/card links, language navigation, clean Blog pagination, historical redirects and public sitemaps use the same policy. Public providers use a slash-free lookup form only when opted in. The Blog index remains a project-owned native route/view, including its configured dynamic pagination route; the public article provider still runs after project static/query/showroom routes. Operational/admin, media, sitemap filenames and POST endpoint contracts retain their normal dispatch.

Commerce resolves both the canonical lookup form and an original configured-prefix candidate, preserving existing product paths and history without a data migration. Its public presentation bridge receives a canonical product path separately from the stored product DTO. New inquiries keep their existing endpoints and validation; only their successful public return URL adopts the policy.

Blog sitemap cache identity includes the final canonical base spelling, preventing reuse of a snapshot from another prefix/slash policy. The Blog origin validator accepts trailing page paths only with URL_TRAILING_SLASH=1; legacy strict validation remains unchanged.

This capability does not import WordPress, implement arbitrary root-level article permalinks or migrate historical category/date/author archives. Those require a separate route ownership and migration contract before content is imported.
