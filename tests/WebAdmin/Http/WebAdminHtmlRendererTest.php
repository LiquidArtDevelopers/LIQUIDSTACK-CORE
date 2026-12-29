<?php

declare(strict_types=1);

use App\Core\Modules\Blog\BlogWebAdminNavigationProvider;
use App\Core\Modules\Commerce\CommerceInquiryWebAdminNavigationProvider;
use App\Core\Modules\Commerce\CommerceTaxonomyWebAdminNavigationProvider;
use App\Core\Modules\Commerce\CommerceWebAdminNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminCalendarNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminFormsNavigationProvider;
use App\Core\Modules\WebAdmin\WebAdminMediaNavigationProvider;
use App\Core\WebAdmin\Http\WebAdminHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminPageDocumentRenderer;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use PHPUnit\Framework\TestCase;
use App\Core\WebAdmin\Profile\WebAdminPublicProfile;
use App\Core\WebAdmin\Profile\WebAdminTimeZone;

final class WebAdminHtmlRendererTest extends TestCase
{
    public function testProfileFormIsEscapedAndExposesExplicitIanaContract(): void
    {
        $html = (new WebAdminHtmlRenderer())->profile(
            '/admin',
            'csrf-token',
            new WebAdminPublicProfile(
                '11111111-1111-4111-8111-111111111111',
                '<Equipo & Proyecto>',
                'site_admin',
                'Administrador',
                WebAdminTimeZone::fromIana('Europe/Madrid'),
                true,
                3
            )
        );

        self::assertStringContainsString('action="/admin/profile"', $html);
        self::assertStringContainsString('class="webadminAccount webadminAccount--profile"', $html);
        self::assertStringContainsString('aria-describedby="webadmin-profile-zone-help"', $html);
        self::assertStringContainsString('data-webadmin-profile-time-zone-status', $html);
        self::assertStringContainsString('Deja el campo en blanco para usar UTC.', $html);
        self::assertStringContainsString('<div class="webadminActionGroup"><button', $html);
        self::assertStringContainsString('<a class="webadminAction webadminAction--secondary" href="/admin">', $html);
        self::assertStringContainsString('name="time_zone"', $html);
        self::assertStringContainsString('value="Europe/Madrid"', $html);
        self::assertStringContainsString('name="lock_version" value="3"', $html);
        self::assertStringContainsString('&lt;Equipo &amp; Proyecto&gt;', $html);
        self::assertStringNotContainsString('<Equipo & Proyecto>', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar perfil</button>',
            $html
        );
    }

    private WebAdminHtmlRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new WebAdminHtmlRenderer();
    }

    public function testEveryScreenUsesTheModuleOwnedDocumentShell(): void
    {
        $html = $this->renderer->login('/admin', 'csrf', false);

        self::assertStringContainsString('<body class="webadmin">', $html);
        self::assertSame(1, substr_count($html, '<link rel="icon" href="/favicon.ico" type="image/x-icon">'));
        self::assertStringContainsString(
            '<link rel="stylesheet" href="'
                . WebAdminPageDocumentRenderer::STYLESHEET_PATH . '?v='
                . substr(hash_file('sha256', dirname(__DIR__, 3) . '/modules/webadmin/published/assets/webadmin.css'), 0, 12) . '">',
            $html
        );
        self::assertStringContainsString(
            '<script src="' . WebAdminPageDocumentRenderer::SCRIPT_PATH . '?v='
                . substr(hash_file('sha256', dirname(__DIR__, 3) . '/modules/webadmin/published/assets/webadmin.js'), 0, 12)
                . '" defer></script>',
            $html
        );
        self::assertStringContainsString(
            '<meta name="robots" content="noindex,nofollow,noarchive">',
            $html
        );
    }

    public function testCredentialScreensUseTheCanonicalAuthResources(): void
    {
        $login = $this->renderer->login('/admin', 'csrf', false);
        $recover = $this->renderer->forgotPassword('/admin', 'csrf');
        $password = $this->renderer->credentialAction(
            '/admin',
            'password_reset',
            'csrf',
            false
        );

        self::assertStringContainsString('class="artAuth02 ', $login);
        self::assertStringContainsString('moduleFormAuthLogin02', $login);
        self::assertStringContainsString('data-auth02-password-toggle', $login);
        self::assertStringContainsString('moduleFormAuthRecover02', $recover);
        self::assertStringContainsString('moduleFormAuthPassword02', $password);
        self::assertSame(2, substr_count(
            $password,
            'data-auth02-password-toggle data-auth-label-show='
        ));
        foreach ([$login, $recover, $password] as $html) {
            self::assertSame(1, substr_count($html, '<link rel="icon" href="/favicon.ico" type="image/x-icon">'));
            self::assertDoesNotMatchRegularExpression(
                '/\{[A-Za-z][A-Za-z0-9-]*\}/',
                $html
            );
            self::assertStringNotContainsString('data-lang=', $html);
        }
    }

    public function testPublishedAssetsSupportTheAuth02PasswordExperience(): void
    {
        $root = dirname(__DIR__, 3);
        $javascript = file_get_contents(
            $root . '/modules/webadmin/published/assets/webadmin.js'
        );
        $css = file_get_contents(
            $root . '/modules/webadmin/published/assets/webadmin.css'
        );

        self::assertIsString($javascript);
        self::assertIsString($css);

        foreach ([
            'auth02LengthOf(password) >= 8',
            '/\\p{Ll}/u',
            '/\\p{Lu}/u',
            '/\\p{N}/u',
            '/[\\p{P}\\p{S}]/u',
            'submit.disabled = !allMet',
            'resetAuth02PasswordToggles(root)',
            '[data-auth02-password-policy]',
        ] as $contract) {
            self::assertStringContainsString($contract, $javascript);
        }

        foreach ([
            '--ls-webadmin-background: #272727',
            '--ls-webadmin-background-soft: #1c3557',
            '--ls-webadmin-highlight: #caa96a',
            '.webadminAccess > .artAuth02.artAuth02--webadmin',
            'url("./lad-liquid-metal.webp")',
            'url("./imagotipo-l17s-white.svg")',
            '.webadmin .moduleFormAuth02-requirements',
            "li[data-state='met']",
            'overflow-wrap: anywhere',
        ] as $contract) {
            self::assertStringContainsString($contract, $css);
        }
    }

    public function testEveryViewIsACompleteSemanticPrivateDocument(): void
    {
        $documents = [
            'login' => $this->renderer->login('/admin', 'csrf', false),
            $this->renderer->dashboard('/admin', 'csrf'),
            $this->renderer->editorList(
                '/admin',
                [$this->editor()],
                null,
                true
            ),
            $this->renderer->editorInvite(
                '/admin',
                'csrf',
                $this->capabilities()
            ),
            $this->renderer->editorDetail(
                '/admin',
                'csrf',
                $this->editor(),
                $this->capabilities(),
                true,
                true,
                true
            ),
            $this->renderer->editorOperationCompleted('/admin'),
            $this->renderer->forgotPassword('/admin', 'csrf'),
            $this->renderer->forgotPasswordSent('/admin'),
            $this->renderer->forgotPasswordUnavailable('/admin'),
            $this->renderer->credentialAction(
                '/admin',
                'invite',
                'csrf',
                false
            ),
            $this->renderer->credentialAction(
                '/admin',
                'password_reset',
                'csrf',
                false
            ),
            $this->renderer->actionUnavailable('/admin'),
        ];

        $assets = dirname(__DIR__, 3) . '/modules/webadmin/published/assets/';
        foreach ($documents as $screen => $html) {
            self::assertStringStartsWith(
                '<!doctype html><html lang="es"><head>',
                $html
            );
            self::assertStringContainsString('<meta charset="utf-8">', $html);
            self::assertStringContainsString(
                '<meta name="viewport" content="width=device-width,initial-scale=1">',
                $html
            );
            self::assertStringContainsString(
                '<meta name="robots" content="noindex,nofollow,noarchive">',
                $html
            );
            self::assertStringContainsString('<title>', $html);
            self::assertSame(1, substr_count($html, '<main'));
            self::assertMatchesRegularExpression('/<(?:article|section)[\\s>]/', $html);
            self::assertStringContainsString('aria-labelledby="', $html);
            self::assertStringContainsString('<h1 id="', $html);
            $scripts = '<script src="' . WebAdminPageDocumentRenderer::SCRIPT_PATH . '?v='
                . substr(hash_file('sha256', $assets . 'webadmin.js'), 0, 12) . '" defer></script>';
            if ($screen === 'login') {
                $scripts .= '<script src="/assets/modules/webadmin/webadmin-access.js?v='
                    . substr(hash_file('sha256', $assets . 'webadmin-access.js'), 0, 12) . '" defer></script>';
                self::assertStringContainsString(
                    '<link rel="stylesheet" href="/assets/modules/webadmin/webadmin-access.css?v='
                        . substr(hash_file('sha256', $assets . 'webadmin-access.css'), 0, 12) . '">',
                    $html
                );
            } else {
                self::assertStringNotContainsString('/assets/modules/webadmin/webadmin-access.', $html);
            }
            self::assertStringEndsWith($scripts . '</body></html>', $html);
            self::assertStringNotContainsString('<style', $html);
            self::assertSame($screen === 'login' ? 2 : 1, substr_count($html, '<script '));
            self::assertStringNotContainsString('<script>', $html);
        }
    }

    public function testLoginEscapesEveryDynamicValueAndExposesAccessibleFeedback(): void
    {
        $basePath = '/admin"><script>alert("base")</script>/';
        $csrf = 'csrf"><img src=x onerror="csrf">&';
        $notice = '<svg onload="notice">Aviso & "seguro"</svg>';

        $html = $this->renderer->login(
            $basePath,
            $csrf,
            true,
            $notice
        );

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<svg', $html);
        self::assertStringContainsString(
            'action="/admin&quot;&gt;&lt;script&gt;alert(&quot;base&quot;)'
            . '&lt;/script&gt;/login"',
            $html
        );
        self::assertStringContainsString(
            'value="csrf&quot;&gt;&lt;img src=x onerror=&quot;csrf&quot;&gt;&amp;"',
            $html
        );
        self::assertStringContainsString(
            '&lt;svg onload=&quot;notice&quot;&gt;Aviso &amp; '
            . '&quot;seguro&quot;&lt;/svg&gt;',
            $html
        );
        self::assertStringContainsString(
            'id="webadmin-login-notice" role="status" aria-live="polite"',
            $html
        );
        self::assertStringContainsString(
            'id="webadmin-login-error" role="alert" aria-live="assertive"',
            $html
        );
        self::assertStringContainsString(
            'class="moduleFormAuth02-feedback" aria-live="polite"',
            $html
        );
    }

    public function testLoginUsesExactActionsAndCredentialAutocomplete(): void
    {
        $html = $this->renderer->login('/admin/', 'csrf-value', false);

        self::assertStringContainsString(
            '<a href="/">Ir a la web</a>',
            $html
        );

        self::assertMatchesRegularExpression(
            '/<form(?=[^>]*method="post")(?=[^>]*action="\/admin\/login")[^>]*>/',
            $html
        );
        self::assertStringContainsString(
            '<a href="/admin/password/forgot">',
            $html
        );
        self::assertMatchesRegularExpression(
            '/<input[^>]+name="email"[^>]+autocomplete="username"[^>]+required>/',
            $html
        );
        self::assertMatchesRegularExpression(
            '/<input[^>]+name="password"[^>]+autocomplete="current-password"'
            . '[^>]+required>/',
            $html
        );
        self::assertStringNotContainsString('minlength=', $html);
        self::assertStringNotContainsString('maxlength="1024"', $html);
        self::assertDoesNotMatchRegularExpression(
            '/<input[^>]+name="(?:email|password)"[^>]+value=/',
            $html
        );
        self::assertStringNotContainsString('webadmin-login-error', $html);
        self::assertStringNotContainsString('webadmin-login-notice', $html);
    }

    public function testDashboardPostsLogoutWithCsrf(): void
    {
        $html = $this->renderer->dashboard('/gestion', 'csrf-dashboard');

        self::assertStringContainsString(
            'method="post" action="/gestion/logout"',
            $html
        );
        self::assertStringContainsString(
            '<input type="hidden" name="csrf" value="csrf-dashboard">',
            $html
        );
        self::assertStringContainsString('Cerrar sesi&oacute;n', $html);
    }

    public function testDashboardOnlyExposesUserManagementWhenAuthorized(): void
    {
        $withoutUsers = $this->renderer->dashboard('/admin', 'csrf');
        $withUsers = $this->renderer->dashboard('/admin', 'csrf', true);

        self::assertStringNotContainsString('/admin/users', $withoutUsers);
        self::assertStringNotContainsString('Gestionar editores', $withoutUsers);
        self::assertStringContainsString(
            'aria-label="Administraci&oacute;n"',
            $withUsers
        );
        self::assertStringContainsString(
            'href="/admin/users"',
            $withUsers
        );
    }

    public function testDashboardRendersAccessibleEscapedModuleNavigation(): void
    {
        $html = $this->renderer->dashboard(
            '/admin',
            'csrf',
            true,
            [new WebAdminNavigationItem(
                'blog',
                'Noticias & "publicaciones"',
                '/blog',
                'blog.articles.view'
            )]
        );

        self::assertSame(1, substr_count(
            $html,
            'aria-label="Administraci&oacute;n"'
        ));
        self::assertStringContainsString(
            'href="/admin/users"',
            $html
        );
        self::assertStringContainsString(
            'Noticias &amp; &quot;publicaciones&quot;</span>',
            $html
        );
        self::assertStringNotContainsString(
            'Noticias & "publicaciones"',
            $html
        );

        $escapedPath = $this->renderer->dashboard(
            '/admin"><svg onload="base">',
            'csrf',
            false,
            [new WebAdminNavigationItem(
                'blog',
                'Noticias',
                '/blog',
                'blog.articles.view'
            )]
        );
        self::assertDoesNotMatchRegularExpression('/<svg\\b[^>]*\\bonload\\s*=/i', $escapedPath);
        self::assertStringContainsString(
            'href="/admin&quot;&gt;&lt;svg onload=&quot;base&quot;&gt;/blog"',
            $escapedPath
        );
    }

    public function testDashboardOnlyShowsTheSuppliedDestinationsAcrossModuleCombinations(): void
    {
        // The runtime has already filtered the navigation by installation and capability.
        // Even sibling destinations such as products and inquiries are independent.
        $items = array_map(static fn ($provider) => $provider->webAdminNavigationItem(), [
            new BlogWebAdminNavigationProvider(),
            new CommerceWebAdminNavigationProvider(),
            new CommerceInquiryWebAdminNavigationProvider(),
            new CommerceTaxonomyWebAdminNavigationProvider(),
            new WebAdminCalendarNavigationProvider(),
            new WebAdminFormsNavigationProvider(),
            new WebAdminMediaNavigationProvider(),
        ]);
        $userBit = 1 << count($items);
        $profileBit = $userBit << 1;
        foreach (['/admin', '/gestor'] as $base) {
            for ($mask = 0; $mask < ($profileBit << 1); ++$mask) {
                $navigation = [];
                $expected = ['/users' => (bool) ($mask & $userBit), '/profile' => (bool) ($mask & $profileBit)];
                foreach ($items as $index => $item) {
                    $expected[$item->suffix()] = (bool) ($mask & (1 << $index));
                    if ($expected[$item->suffix()]) {
                        $navigation[] = $item;
                    }
                }
                // Products contains its own taxonomy tab. A taxonomy-only viewer needs a direct entry.
                if ($expected['/commerce']) {
                    $expected['/commerce/taxonomies'] = false;
                }
                $html = $this->renderer->dashboard(
                    $base, 'csrf', $expected['/users'], $navigation, showProfileLink: $expected['/profile']
                );
                foreach ($expected as $suffix => $visible) {
                    self::assertSame(
                        (int) $visible,
                        substr_count($html, 'href="' . $base . $suffix . '"'),
                        $base . $suffix . ' mask=' . $mask
                    );
                }
                self::assertStringNotContainsString('data-webadmin-dialog-url', $html);
                if ($base !== '/admin') {
                    self::assertStringNotContainsString('href="/admin/', $html);
                }
            }
        }
    }

    public function testDashboardRejectsInvalidNavigationPresentationInput(): void
    {
        try {
            $this->renderer->dashboard(
                '/admin',
                'csrf',
                false,
                ['item' => new stdClass()]
            );
            self::fail('Associative navigation must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->renderer->dashboard('/admin', 'csrf', false, [new stdClass()]);
    }

    public function testEditorListEscapesRowsAndUsesOnlyPublicIdentifiers(): void
    {
        $internalId = 'internal-uuid-must-never-leave-the-server';
        $publicId = '018f47a8-7e75-7cc4-9a67-85d4b38e0021';
        $html = $this->renderer->editorList(
            '/admin"><svg onload="base">',
            [[
                'id' => $internalId,
                'public_id' => $publicId,
                'email' => 'editor+<script>@example.test',
                'display_name' => '<img src=x onerror="name"> & equipo',
                'status' => 'active',
            ]],
            'cursor"><script>alert(1)</script>',
            true
        );

        self::assertStringNotContainsString($internalId, $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertDoesNotMatchRegularExpression('/<svg\\b[^>]*\\bonload\\s*=/i', $html);
        self::assertStringContainsString(
            '&lt;img src=x onerror=&quot;name&quot;&gt; &amp; equipo',
            $html
        );
        self::assertStringContainsString(
            'editor+&lt;script&gt;@example.test',
            $html
        );
        self::assertStringContainsString(
            '/users/edit?user=' . $publicId,
            $html
        );
        self::assertStringContainsString(
            'rel="next"',
            $html
        );
        self::assertStringContainsString(
            'after=cursor%22%3E%3Cscript%3Ealert%281%29%3C%2Fscript%3E',
            $html
        );
        self::assertStringContainsString('>Activo</td>', $html);
        self::assertStringContainsString('Invitar editor', $html);
        self::assertStringContainsString('class="webadminAccount webadminAccount--list"', $html);
        self::assertStringContainsString('webadminAction--secondary" rel="next"', $html);
        self::assertStringContainsString(
            'webadminAction--compact" aria-label="Gestionar editor editor+&lt;script&gt;@example.test"',
            $html
        );
        self::assertStringContainsString(
            '<a data-webadmin-dialog-url class="webadminAction webadminAction--primary" ',
            $html
        );
        self::assertStringNotContainsString('name="role"', $html);
    }

    public function testEditorGuidesFollowTheActiveModulesAndInvitationPermission(): void
    {
        $base = '/panel';
        $plain = $this->renderer->editorInvite($base, 'csrf', []);
        $school = new \App\Core\WebAdmin\Http\WebAdminShellContext(
            $base, 'csrf', '/users', true,
            [new WebAdminNavigationItem('webadmin', 'Periódico escolar', '/schoolpress', 'webadmin.access')]
        );
        $invite = $this->renderer->editorInvite($base, 'csrf', [], false, $school);
        self::assertStringNotContainsString('publicar en el periódico escolar', $plain);
        self::assertStringContainsString('publicar en el periódico escolar', $invite);
        self::assertStringContainsString('¿Qué permisos elijo?', $invite);
        self::assertSame(1, substr_count($invite, 'class="webadminHelp"'));
        self::assertStringContainsString('¿Cómo doy acceso al panel?', $this->renderer->editorList($base, [], null, true));
        self::assertStringNotContainsString('¿Cómo doy acceso al panel?', $this->renderer->editorList($base, [], null, false));
    }

    public function testEditorListHidesInviteAndPaginationWithoutPermissionOrCursor(): void
    {
        $html = $this->renderer->editorList('/', [], null, false);

        self::assertStringContainsString('No hay editores para mostrar.', $html);
        self::assertStringNotContainsString('<table', $html);
        self::assertStringNotContainsString('Invitar editor', $html);
        self::assertStringNotContainsString('rel="next"', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringContainsString(
            '<a class="webadminAction webadminAction--secondary" href="/">'
                . '<span aria-hidden="true">&larr;</span>Volver al resumen</a>',
            $html
        );
    }

    public function testEditorInviteHasExactFieldsAndEscapedCapabilities(): void
    {
        $html = $this->renderer->editorInvite(
            '/admin/',
            'csrf"><script>csrf</script>',
            [
                [
                    'code' => 'blog.posts.manage"><img src=x>',
                    'label' => 'Gestionar <b>entradas</b> & publicar',
                    'selected' => true,
                ],
                [
                    'code' => 'blog.media.manage',
                    'label' => 'Gestionar medios',
                    'selected' => false,
                ],
            ],
            true
        );

        self::assertStringContainsString(
            '<form method="post" action="/admin/users/invite"',
            $html
        );
        self::assertSame(1, substr_count($html, 'name="csrf"'));
        self::assertSame(1, substr_count($html, 'name="email"'));
        self::assertSame(1, substr_count($html, 'name="display_name"'));
        self::assertStringContainsString('<div class="webadminAccount-fields">', $html);
        self::assertStringContainsString('<fieldset><legend>Permisos del editor</legend>', $html);
        self::assertStringContainsString('<details class="webadminPermissions"', $html);
        self::assertStringContainsString('data-webadmin-dialog-content', $html);
        self::assertStringContainsString('<a data-webadmin-dialog-close class="webadminAction webadminAction--secondary" href="/admin/users">', $html);
        self::assertStringContainsString('maxlength="120"', $html);
        self::assertStringNotContainsString('maxlength="160"', $html);
        self::assertSame(2, substr_count($html, 'name="capabilities[]"'));
        self::assertSame(1, substr_count($html, ' checked'));
        self::assertStringContainsString(
            'value="blog.posts.manage&quot;&gt;&lt;img src=x&gt;" checked',
            $html
        );
        self::assertStringContainsString(
            'Gestionar &lt;b&gt;entradas&lt;/b&gt; &amp; publicar',
            $html
        );
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('name="target"', $html);
        self::assertStringNotContainsString('name="role"', $html);
        self::assertStringContainsString(
            'id="webadmin-user-invite-error" role="alert"',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Enviar invitaci&oacute;n</button>',
            $html
        );
    }

    public function testActiveEditorDetailUsesSeparateAuthorizedForms(): void
    {
        $internalId = '7d967c4c-c04c-4de7-9d1f-internal-only';
        $editor = $this->editor('active') + ['id' => $internalId];
        $html = $this->renderer->editorDetail(
            '/admin',
            'csrf-edit',
            $editor,
            $this->capabilities(),
            true,
            true,
            true,
            true
        );

        self::assertStringNotContainsString($internalId, $html);
        self::assertSame(2, substr_count($html, '<form method="post"'));
        self::assertStringContainsString('class="webadminActionGroup webadminAccount-state"', $html);
        self::assertStringContainsString('<header class="webadminActionGroup">', $html);
        self::assertStringContainsString(
            'action="/admin/users/capabilities"',
            $html
        );
        self::assertStringContainsString(
            'action="/admin/users/suspend"',
            $html
        );
        self::assertStringNotContainsString(
            'action="/admin/users/resume"',
            $html
        );
        self::assertStringNotContainsString(
            'action="/admin/users/invite/resend"',
            $html
        );
        self::assertSame(2, substr_count($html, 'name="csrf"'));
        self::assertSame(2, substr_count($html, 'name="target"'));
        self::assertSame(
            2,
            substr_count(
                $html,
                'value="018f47a8-7e75-7cc4-9a67-85d4b38e0021"'
            )
        );
        self::assertStringContainsString('name="capabilities[]"', $html);
        self::assertStringNotContainsString('name="role"', $html);
        self::assertStringContainsString(
            'id="webadmin-user-edit-error" role="alert"',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Guardar capacidades</button>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">Suspender editor</button>',
            $html
        );
    }

    public function testSuspendedEditorOnlyExposesResumeWhenThatIsAuthorized(): void
    {
        $html = $this->renderer->editorDetail(
            '/admin',
            'csrf',
            $this->editor('suspended'),
            $this->capabilities(),
            false,
            true,
            true
        );

        self::assertSame(1, substr_count($html, '<form method="post"'));
        self::assertStringContainsString(
            'action="/admin/users/resume"',
            $html
        );
        self::assertStringNotContainsString('/users/suspend', $html);
        self::assertStringNotContainsString('/users/capabilities', $html);
        self::assertStringNotContainsString('/users/invite/resend', $html);
        self::assertStringContainsString('>Suspendido</dd>', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--primary" '
                . 'type="submit">Reactivar editor</button>',
            $html
        );
    }

    public function testInvitedEditorCanExposeSuspendAndResendAsSeparateForms(): void
    {
        $html = $this->renderer->editorDetail(
            '/admin',
            'csrf',
            $this->editor('invited'),
            $this->capabilities(),
            false,
            true,
            true
        );

        self::assertSame(2, substr_count($html, '<form method="post"'));
        self::assertStringContainsString('/admin/users/suspend', $html);
        self::assertStringContainsString('/admin/users/invite/resend', $html);
        self::assertStringContainsString('Invitaci&oacute;n pendiente', $html);
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--danger" '
                . 'type="submit">Suspender editor</button>',
            $html
        );
        self::assertStringContainsString(
            '<button class="webadminAction webadminAction--secondary" '
                . 'type="submit">Reenviar invitaci&oacute;n</button>',
            $html
        );
    }

    public function testEditorDetailRendersNoFormOrTargetWithoutAnyPermission(): void
    {
        $html = $this->renderer->editorDetail(
            '/admin',
            'csrf-secret',
            $this->editor('active'),
            $this->capabilities(),
            false,
            false,
            false
        );

        self::assertStringContainsString(
            'No tienes acciones disponibles para este editor.',
            $html
        );
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('name="target"', $html);
        self::assertStringNotContainsString('csrf-secret', $html);
        self::assertStringNotContainsString('name="capabilities[]"', $html);
    }

    public function testEditorOperationCompletedIsAReadOnlyPrgDestination(): void
    {
        $html = $this->renderer->editorOperationCompleted(
            '/admin"><script>alert(1)</script>'
        );

        self::assertStringContainsString(
            'La operaci&oacute;n se ha completado correctamente.',
            $html
        );
        self::assertStringContainsString('role="status" aria-live="polite"', $html);
        self::assertStringContainsString(
            '/admin&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;/users',
            $html
        );
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('name="csrf"', $html);
        self::assertStringNotContainsString('name="target"', $html);

        $dashboardReturn = $this->renderer->editorOperationCompleted(
            '/admin',
            false
        );
        self::assertStringContainsString('href="/admin"', $dashboardReturn);
        self::assertStringNotContainsString(
            'href="/admin/users"',
            $dashboardReturn
        );
    }

    public function testForgotPasswordIsGenericAndDoesNotReinjectEmail(): void
    {
        $html = $this->renderer->forgotPassword('/', 'csrf-forgot');

        self::assertMatchesRegularExpression(
            '/<form(?=[^>]*method="post")(?=[^>]*action="\/password\/forgot")[^>]*>/',
            $html
        );
        self::assertStringContainsString(
            'autocomplete="username"',
            $html
        );
        self::assertStringContainsString(
            'aria-describedby="webadmin-forgot-email-description '
                . 'webadmin-forgot-email-error"',
            $html
        );
        self::assertDoesNotMatchRegularExpression(
            '/<input[^>]+name="email"[^>]+value=/',
            $html
        );
        self::assertStringContainsString('Si existe una cuenta disponible', $html);
        self::assertStringContainsString('crear tu primera contrase&ntilde;a', $html);
        self::assertStringContainsString('Crear o recuperar contrase&ntilde;a', $this->renderer->login('/', 'csrf', false));
    }

    public function testForgotPasswordSentDoesNotDiscloseAccountExistence(): void
    {
        $html = $this->renderer->forgotPasswordSent('/admin');

        self::assertStringContainsString('role="status" aria-live="polite"', $html);
        self::assertStringContainsString('Si existe una cuenta disponible', $html);
        self::assertStringContainsString('<a href="/admin/login">', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('name="email"', $html);
    }

    public function testForgotPasswordUnavailableIsGenericAndOffersRetry(): void
    {
        $html = $this->renderer->forgotPasswordUnavailable('/admin');

        self::assertStringContainsString(
            'role="alert" aria-live="assertive"',
            $html
        );
        self::assertStringContainsString(
            '<a href="/admin/password/forgot">Volver a intentarlo</a>',
            $html
        );
        self::assertStringContainsString('<a href="/admin/login">', $html);
        foreach (['SMTP', 'PHPMailer', 'recipient', 'name="email"'] as $detail) {
            self::assertStringNotContainsString($detail, $html);
        }
    }

    /**
     * @dataProvider credentialActionProvider
     */
    public function testCredentialActionUsesPurposeSpecificExactAction(
        string $purpose,
        string $action,
        string $heading,
        string $button
    ): void {
        $html = $this->renderer->credentialAction(
            '/admin/',
            $purpose,
            'credential-csrf',
            true
        );

        self::assertMatchesRegularExpression(
            '/<form(?=[^>]*method="post")(?=[^>]*action="'
                . preg_quote($action, '/') . '")[^>]*>/',
            $html
        );
        self::assertStringContainsString($heading, $html);
        self::assertStringContainsString($button, $html);
        self::assertSame(2, substr_count($html, 'autocomplete="new-password"'));
        self::assertStringNotContainsString('1024 bytes', $html);
        self::assertStringNotContainsString('15 caracteres', $html);
        self::assertSame(2, substr_count($html, 'minlength="8"'));
        self::assertStringNotContainsString('maxlength="1024"', $html);
        self::assertSame(6, substr_count($html, 'data-auth02-rule='));
        self::assertStringContainsString(
            'data-auth02-rule="lowercase"',
            $html
        );
        self::assertStringContainsString(
            'data-auth02-rule="uppercase"',
            $html
        );
        self::assertStringContainsString('data-auth02-rule="number"', $html);
        self::assertStringContainsString('data-auth02-rule="symbol"', $html);
        self::assertStringContainsString('data-auth02-rule="match"', $html);
        self::assertDoesNotMatchRegularExpression(
            '/<button[^>]+type="submit"[^>]+disabled/',
            $html,
            'El submit debe seguir disponible sin JavaScript'
        );
        self::assertStringContainsString(
            'name="password_confirmation"',
            $html
        );
        self::assertStringContainsString(
            'role="alert" aria-live="assertive"',
            $html
        );
        self::assertDoesNotMatchRegularExpression(
            '/<input[^>]+name="(?:password|password_confirmation)"[^>]+value=/',
            $html
        );
        self::assertStringNotContainsString('name="token"', $html);
        self::assertStringNotContainsString('?token=', $html);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function credentialActionProvider(): array
    {
        return [
            'invite' => [
                'invite',
                '/admin/activate',
                'Activar acceso',
                'Activar acceso',
            ],
            'password reset' => [
                'password_reset',
                '/admin/password/reset',
                'Define tu contrase&ntilde;a',
                'Guardar contrase&ntilde;a',
            ],
        ];
    }

    public function testCredentialActionRejectsAnUnknownPurpose(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Unsupported credential action purpose.'
        );

        $this->renderer->credentialAction(
            '/admin',
            'credential_export',
            'csrf',
            false
        );
    }

    public function testActionUnavailableIsGenericAndContainsNoSecret(): void
    {
        $html = $this->renderer->actionUnavailable('/admin');

        self::assertStringContainsString(
            'role="alert" aria-live="assertive"',
            $html
        );
        self::assertStringContainsString(
            '<a href="/admin/password/forgot">',
            $html
        );
        self::assertStringContainsString(
            'Si recibiste una invitaci&oacute;n, pide que te la reenv&iacute;en.',
            $html
        );
        self::assertStringContainsString('<a href="/admin/login">', $html);
        self::assertStringNotContainsString('name="token"', $html);
        self::assertStringNotContainsString('?token=', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    /**
     * @return array{
     *     public_id: string,
     *     email: string,
     *     display_name: string,
     *     status: string
     * }
     */
    private function editor(string $status = 'active'): array
    {
        return [
            'public_id' => '018f47a8-7e75-7cc4-9a67-85d4b38e0021',
            'email' => 'editor@example.test',
            'display_name' => 'Editora de contenidos',
            'status' => $status,
        ];
    }

    /**
     * @return list<array{code: string, label: string, selected: bool}>
     */
    private function capabilities(): array
    {
        return [
            [
                'code' => 'blog.posts.manage',
                'label' => 'Gestionar entradas',
                'selected' => true,
            ],
            [
                'code' => 'blog.posts.publish',
                'label' => 'Publicar entradas',
                'selected' => false,
            ],
        ];
    }
}
