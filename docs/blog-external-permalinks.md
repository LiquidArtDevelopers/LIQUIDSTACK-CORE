# Explicit historical Blog permalinks

Laboratory opt-in. Existing projects retain their namespace-based article URLs
when these options are absent. This does not register a root catch-all and does
not put a path inside an article slug.

```php
return [
    'public_paths' => ['es' => '/blog', 'eu' => '/eu/blog'],
    'external_article_paths' => [
        'es' => ['migration-item-42' => '/historical-article-title/'],
        'eu' => ['migration-item-84' => '/eu/aurreko-albistea/'],
    ],
    'public_index' => [
        'pagination_paths' => ['es' => '/blog/page/{page}', 'eu' => '/eu/blog/page/{page}'],
        'category_archives' => [
            [
                'locale' => 'es', 'slug' => 'swimming',
                'path' => '/category/natacion/',
                'pagination_path' => '/category/natacion/page/{page}/',
                'page_size' => 6,
            ],
            [
                'locale' => 'eu', 'slug' => 'uncategorized-eu',
                'path' => '/eu/category/sin-categoria-eu/',
                'pagination_path' => '/eu/category/sin-categoria-eu/page/{page}/',
                'page_size' => 6, 'allow_empty' => true,
                'title' => 'Kategoriarik gabe',
            ],
        ],
    ],
];
```

The project must enable the matching public URL spelling policy; for paths
with a final slash use `URL_TRAILING_SLASH=1`. The locale/slug pair selects an
explicit public path. `BlogConfig::articlePath()` is the common projection for
cards, category feeds, canonical and language URLs, redirects, sitemap and
publication collision checks. An unmapped slug keeps the existing namespace
policy. `publicIndexPath()` gives the actual index, independently of where an
article is published; project article hooks must not derive it with dirname.

The public provider declares only known external prefixes and checks the
complete requested path. Unknown paths and descendants fall through; a known
but unpublished article still returns the normal 404. GET and HEAD share the
existing public module policy. Published namespace URLs redirect to their
explicit canonical path. Project static routes retain their normal priority.
External paths cannot overwrite the sitemap, index, category archive or
private WebAdmin namespace; publication still checks literal static routes
and public files. Module namespace ownership continues through the existing
module route collection rather than a parallel router.

Category archives remain project-owned static routes in `get.php`, pointing
to the existing Blog index view/hook. Register each exact archive path and its
pagination pattern in that configuration. The native index identifies its
registered archive from the request, fixes the published category, uses the
category name for its title, and projects canonical and pagination links from
the declared paths. Category selectors and monthly widgets belong to the main
index and are omitted in this fixed collection. `page_size` is optional and
does not change the ordinary index size. Unknown categories remain 404.

`allow_empty` is an explicit exception for a known historical empty archive.
It requires a localized `title`, preserves HTTP 200 with `noindex, follow` on
the first empty page, and does not make page two or unknown URLs valid.
`translation_key` is optional; only matching explicitly declared keys create
archive equivalents. Equal category slugs do not imply translations.

Article translations remain linked by the existing post aggregate and only
published variants appear in SEO alternates. When an editor changes a slug,
keep the historical registry entry: the existing Blog URL history resolves
the old slug and redirects to the replacement canonical URL. Add a new explicit
entry if the replacement must also live outside the default namespace; never
delete old entries merely because an editorial slug changed. Publication and
retired-URL ownership checks remain in place.

The Blog sitemap contains published articles as before. Archive roots can be
included by the project's native static sitemap from their literal routes.
The LKG sitemap cache identity includes external paths and invalidates older
contracts. This feature introduces no SQL schema or content import operation.

## Optional tag archives and consolidated aliases

`public_index.tag_archives` is an empty-by-default list, validated by
`BlogTagArchiveRoutes`. Entries declare `locale`, native tag `slug`, exact
`path`, `pagination_path`, and optional `title`, `page_size`, `allow_empty`,
`noindex` and explicit `translation_key`. They use the same native index
view/bootstrap and literal project routes as category archives. No root
catch-all or new router is introduced. Unknown paths and pagination beyond
the last published card remain 404; HEAD is observational.

The native catalog query accepts optional `tagSlugs` and `articleSlugs`.
PDO binds both filters, matches only published localizations in the requested
locale, and fails closed if tag storage is unavailable. An omitted
`articleSlugs` means all matching published articles; an explicit empty list
means no articles. Bounded nonempty lists can retain the original memberships
of separate legacy aliases that have been consolidated into one native tag.
The registry owns such migration memberships; it never places paths in slugs.

Tag archive aliases may share one native slug while retaining independent
canonical paths, titles and article filters. A matching name does not create
a translated equivalent. `noindex=true` preserves an archive's explicit SEO
policy while keeping its self canonical and bounded pagination. Archives
marked noindex should not be added to an indexable XML sitemap by a consumer.

The neutral promotion includes configuration/query DTOs, loader, public index,
PDO read model, publication URL guard, regression tests and this contract.
Source IDs, term consolidation decisions, legacy memberships and actual routes
remain project-owned. No schema migration or taxonomy write is required by
this optional public read capability.
