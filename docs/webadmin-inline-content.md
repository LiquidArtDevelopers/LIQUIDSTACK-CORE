# Project-owned inline content under WebAdmin

An optional project adapter can own editorial content that is neither a public
language catalogue nor an intrinsic managed resource. The native endpoint is
`POST <configured WebAdmin base>/inline/content`. It stays within the existing
HttpOnly Admin cookie path; do not widen the cookie to the public site.

Configure one trusted project adapter in `App/config/webadmin-inline.php`:

```php
return [
    'capability' => 'webadmin.users.capabilities.manage',
    'handler_file' => 'app/editorial/ProjectInlineContent.php',
    'handler_class' => Project\Editorial\ProjectInlineContent::class,
];
```

The file is project source, never a request parameter or an uploaded file.
The loader accepts only a contained regular PHP file under `App/app`, rejects
traversal and symlink paths, and validates the configured class against
`WebAdminInlineContentHandlerInterface`.

```php
public function handleInline(
    Request $request,
    string $projectRoot,
    array $environment,
    WebAdminHttpRuntime $runtime
): Response;
```

The dispatcher validates transport, exact Origin, path, POST form encoding,
absence of query/uploads and bounded body size. A missing or malformed native
Admin cookie is rejected before constructing the runtime. A live session must
pass `mayAccessWebAdmin`; only then is the project configuration evaluated.
The configured capability is revalidated before loading the adapter PHP.

The adapter receives the already authorized runtime. It must not create a
second PDO/runtime or translate Accounts membership roles into Admin roles.
Its own context/save protocol must still validate CSRF for mutations, field
allowlists, authoritative ownership, expected versions/hashes and atomic
persistence. It must exclude rendered user identity, visitor values, secrets,
computed URLs and unrelated content from editable source DTOs. Restrict a
code-owned adapter to the development runtime if its persistence model is not
intended for production; the generic authenticated port itself also supports
the normal native HTTPS production transport.

All dispatcher responses are JSON, private/no-store, vary by Cookie/Accept and
carry noindex/nofollow. Configuration/adapter include output is rejected
without exposing paths or exception messages. The response never broadens or
reissues the Admin cookie.

`WebAdminInlineContentDispatcherTest` exercises missing/malformed identity,
foreign Origin, invalid transport/request shape, capability revocation, invalid
file/class configuration, custom Admin prefixes, namespaced loopback cookies,
one-runtime dispatch and unexpected configuration output. Tests use temporary
source files and an isolated SQLite fixture, never a consumer production DB.
