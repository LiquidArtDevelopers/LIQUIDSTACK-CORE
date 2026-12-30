<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\Blog\BlogMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminDelegatedAdminMigrationProvider;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminHttpController;
use App\Core\WebAdmin\Http\WebAdminHttpRuntime;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\ClockInterface;
use App\Core\WebAdmin\Support\UuidGeneratorInterface;
use App\Core\WebAdmin\UserManagement\ActiveModuleSet;
use App\Core\WebAdmin\UserManagement\UserManagementRepository;
use App\Core\WebAdmin\UserManagement\UserManagementService;
use PHPUnit\Framework\TestCase;

final class WebAdminUserManagementHttpTest extends TestCase
{
    private const NOW = '2026-08-01 08:00:00.000000';
    private const PASSWORD = 'Correct horse battery staple 1!';
    private const VIEW = 'webadmin.users.view';
    private const INVITE = 'webadmin.users.invite';
    private const SUSPEND = 'webadmin.users.suspend';
    private const MANAGE = 'webadmin.users.capabilities.manage';
    private const AUDIT = 'webadmin.audit.view';
    private const FEATURE_VIEW = 'feature.dashboard.view';

    private static ?string $passwordHash = null;

    private PDO $pdo;
    private WebAdminHttpRuntime $runtime;
    private WebAdminHttpController $controller;
    private SecurityKey $securityKey;
    private SecureTokenGenerator $tokens;
    private string $previousExceptionTraceSetting;
    private int $userSequence = 1;
    private int $sessionSequence = 1;

    protected function setUp(): void
    {
        $this->previousExceptionTraceSetting = (string) ini_get(
            'zend.exception_ignore_args'
        );
        ini_set('zend.exception_ignore_args', '1');
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $migration = null;
        foreach (WebAdminMigrationProvider::migrations() as $candidate) {
            if ($candidate->id() === '0001_webadmin_identity_and_access') {
                $migration = $candidate;
                break;
            }
        }
        self::assertNotNull($migration);
        $scope = MigrationScope::forTablePrefix('webadmin', 'ls_webadmin_');
        foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
            self::assertNotFalse($this->pdo->exec($sql));
        }

        $config = new WebAdminConfig(
            '/admin',
            'ls_webadmin_',
            'LS_WEBADMIN_SID',
            1800,
            7200,
            'test'
        );
        $tables = WebAdminTableNames::fromPdo($this->pdo, 'ls_webadmin_');
        $clock = new WebAdminUserManagementHttpClock(self::NOW);
        $uuid = new WebAdminUserManagementHttpUuidGenerator();
        $hasher = PasswordHasher::productive();
        self::$passwordHash ??= $hasher->hash(self::PASSWORD);
        $this->securityKey = SecurityKey::fromRawBytes(str_repeat('U', 32));
        $this->tokens = new SecureTokenGenerator();
        $authentication = new WebAdminAuthenticationService(
            new WebAdminAuthenticationRepository($this->pdo, $tables),
            $config,
            $this->securityKey,
            $clock,
            $uuid,
            $hasher,
            $this->tokens
        );
        $authorization = new WebAdminAuthorizationService(
            $this->pdo,
            $tables,
            $clock,
            $this->tokens,
            $hasher
        );
        $management = new UserManagementService(
            new UserManagementRepository($this->pdo, $tables),
            new ActiveModuleSet(['webadmin', 'blog']),
            $config,
            $this->securityKey,
            $clock,
            $uuid,
            $hasher,
            $this->tokens
        );
        $this->runtime = new WebAdminHttpRuntime(
            $config,
            $authentication,
            $authorization,
            null,
            $management,
            new WebAdminNavigationCatalog([
                new WebAdminNavigationItem(
                    'feature',
                    'Funcionalidad privada',
                    '/feature',
                    self::FEATURE_VIEW
                ),
            ])
        );
        $this->controller = new WebAdminHttpController($this->runtime);
    }

    protected function tearDown(): void
    {
        ini_set(
            'zend.exception_ignore_args',
            $this->previousExceptionTraceSetting
        );
    }

    public function testDashboardAndUserRoutesFollowLiveViewCapability(): void
    {
        $admin = $this->seedUser(
            'admin@example.test',
            'Administradora',
            'active',
            'site_admin'
        );
        $editor = $this->seedUser(
            'basic-editor@example.test',
            'Editora b&aacute;sica',
            'active',
            'editor'
        );
        [$adminToken] = $this->seedSession($admin['id']);
        [$editorToken] = $this->seedSession($editor['id']);

        $adminDashboard = $this->controller->root(
            $this->get('/admin', $adminToken)
        );
        self::assertSame(200, $adminDashboard->status());
        self::assertMatchesRegularExpression(
            '~href="/admin/users"><svg[^>]*>.*?</svg><span>Equipo del panel</span></a>~sU',
            $adminDashboard->body()
        );
        $this->assertHtmlResponse($adminDashboard);

        $editorDashboard = $this->controller->root(
            $this->get('/admin', $editorToken)
        );
        self::assertSame(200, $editorDashboard->status());
        self::assertStringNotContainsString(
            '/admin/users',
            $editorDashboard->body()
        );
        $this->assertHtmlResponse($editorDashboard);

        $allowed = $this->controller->users(
            $this->get('/admin/users', $adminToken)
        );
        self::assertSame(200, $allowed->status());
        self::assertStringContainsString('Listado de editores', $allowed->body());
        $this->assertHtmlResponse($allowed, allowEditorRequests: true);

        $denied = $this->controller->users(
            $this->get('/admin/users', $editorToken)
        );
        self::assertSame(403, $denied->status());
        self::assertSame('Forbidden', $denied->body());
        $this->assertPlainResponse($denied);
    }

    public function testDashboardFiltersModuleNavigationWithLiveCapability(): void
    {
        $this->pdo->exec(
            "INSERT INTO ls_webadmin_capabilities "
            . "(module_id, code, label_key, is_delegable) VALUES "
            . "('feature', 'feature.dashboard.view', "
            . "'feature.dashboard.view', 0)"
        );
        $this->pdo->exec(
            'INSERT INTO ls_webadmin_role_capabilities '
            . '(role_id, capability_id) '
            . 'SELECT r.id, c.id FROM ls_webadmin_roles r '
            . 'CROSS JOIN ls_webadmin_capabilities c '
            . "WHERE r.code = 'site_admin' "
            . "AND c.code = 'feature.dashboard.view'"
        );

        $admin = $this->seedUser(
            'navigation-admin@example.test',
            'Administradora',
            'active',
            'site_admin'
        );
        $editor = $this->seedUser(
            'navigation-editor@example.test',
            'Editora',
            'active',
            'editor'
        );
        [$adminToken] = $this->seedSession($admin['id']);
        [$editorToken] = $this->seedSession($editor['id']);

        $visible = $this->controller->root(
            $this->get('/admin', $adminToken)
        );
        self::assertMatchesRegularExpression(
            '~href="/admin/feature"><svg[^>]*>.*?</svg><span>Funcionalidad privada</span></a>~sU',
            $visible->body()
        );

        $hidden = $this->controller->root(
            $this->get('/admin', $editorToken)
        );
        self::assertStringNotContainsString(
            '/admin/feature',
            $hidden->body()
        );

        $this->pdo->exec(
            'DELETE FROM ls_webadmin_role_capabilities '
            . 'WHERE capability_id = (SELECT id '
            . 'FROM ls_webadmin_capabilities '
            . "WHERE code = 'feature.dashboard.view')"
        );
        $revokedLive = $this->controller->root(
            $this->get('/admin', $adminToken)
        );
        self::assertStringNotContainsString(
            '/admin/feature',
            $revokedLive->body()
        );
    }

    public function testManagementHeadRequestsAreEmptyAndDoNotTouchState(): void
    {
        $admin = $this->seedAdmin();
        $target = $this->seedEditor('head-target@example.test');
        [$token] = $this->seedSession($admin['id']);
        $before = $this->databaseFingerprint();

        $responses = [
            $this->controller->root($this->head('/admin')),
            $this->controller->users($this->head(
                '/admin/users',
                ['after' => 'opaque-cursor']
            )),
            $this->controller->inviteEditorForm(
                $this->head('/admin/users/invite')
            ),
            $this->controller->editEditor($this->head(
                '/admin/users/edit',
                ['user' => $target['public_id']]
            )),
            $this->controller->usersUpdated(
                $this->head('/admin/users/updated')
            ),
        ];

        foreach ($responses as $response) {
            self::assertSame(200, $response->status());
            self::assertSame('', $response->body());
            $this->assertHtmlResponse($response);
        }
        self::assertSame($before, $this->databaseFingerprint());
        self::assertNotSame('', $token);
    }

    public function testInvalidManagementSessionExpiresOnlyTheAuthCookie(): void
    {
        $staleToken = $this->tokens->generate();

        $response = $this->controller->users(
            $this->get('/admin/users', $staleToken)
        );

        self::assertSame(303, $response->status());
        self::assertSame('', $response->body());
        self::assertSame('/admin/login', $response->headers()['Location']);
        $cookies = $response->headerValues('Set-Cookie');
        self::assertCount(1, $cookies);
        self::assertStringStartsWith('LS_WEBADMIN_SID=;', $cookies[0]);
        self::assertStringContainsString('; Path=/admin', $cookies[0]);
        self::assertStringContainsString('; Max-Age=0', $cookies[0]);
        self::assertStringContainsString('; Secure', $cookies[0]);
        self::assertStringContainsString('; HttpOnly', $cookies[0]);
        self::assertStringContainsString('; SameSite=Strict', $cookies[0]);
        self::assertStringNotContainsString('; Domain=', $cookies[0]);
        self::assertStringNotContainsString('LS_WEBADMIN_PREAUTH', $cookies[0]);
        self::assertStringNotContainsString('LS_WEBADMIN_ACTION', $cookies[0]);
        $this->assertCommonSecurityHeaders($response);
        self::assertSame(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'",
            $response->headers()['Content-Security-Policy']
        );
    }

    public function testEditorListPaginatesAndDetailEscapesStoredValues(): void
    {
        $admin = $this->seedAdmin();
        [$token] = $this->seedSession($admin['id']);
        $malicious = $this->seedUser(
            'evil<script>@example.test',
            '<img src=x onerror="alert(1)"> & equipo',
            'active',
            'editor'
        );
        $last = $malicious;
        for ($index = 2; $index <= 51; $index++) {
            $last = $this->seedEditor(sprintf(
                'editor-%02d@example.test',
                $index
            ));
        }

        $first = $this->controller->users(
            $this->get('/admin/users', $token)
        );
        self::assertSame(200, $first->status());
        self::assertSame(
            50,
            substr_count($first->body(), '>Gestionar editor</a>')
        );
        self::assertStringNotContainsString('<script>', $first->body());
        self::assertStringNotContainsString('<img', $first->body());
        self::assertStringContainsString(
            'evil&lt;script&gt;@example.test',
            $first->body()
        );
        self::assertStringContainsString(
            '&lt;img src=x onerror=&quot;alert(1)&quot;&gt; &amp; equipo',
            $first->body()
        );
        self::assertSame(1, preg_match(
            '/href="\/admin\/users\?after=([^"&]+)"/',
            $first->body(),
            $cursorMatch
        ));
        $cursor = rawurldecode($cursorMatch[1]);
        self::assertNotSame('', $cursor);
        $this->assertHtmlResponse($first, allowEditorRequests: true);

        $second = $this->controller->users($this->get(
            '/admin/users',
            $token,
            ['after' => $cursor]
        ));
        self::assertSame(200, $second->status());
        self::assertStringContainsString($last['email'], $second->body());
        self::assertSame(
            1,
            substr_count($second->body(), '>Gestionar editor</a>')
        );
        self::assertStringNotContainsString('rel="next"', $second->body());

        $detail = $this->controller->editEditor($this->get(
            '/admin/users/edit',
            $token,
            ['user' => $malicious['public_id']]
        ));
        self::assertSame(200, $detail->status());
        self::assertStringNotContainsString('<script>', $detail->body());
        self::assertStringNotContainsString('<img', $detail->body());
        self::assertStringContainsString(
            'name="target" value="' . $malicious['public_id'] . '"',
            $detail->body()
        );
        self::assertStringNotContainsString(
            'name="role"',
            $detail->body()
        );
        self::assertStringNotContainsString(
            'value="' . $malicious['id'] . '"',
            $detail->body()
        );
        $this->assertHtmlResponse($detail);

        $invalidCursor = $this->controller->users($this->get(
            '/admin/users',
            $token,
            ['after' => 'not-a-valid-cursor']
        ));
        self::assertSame(400, $invalidCursor->status());
        self::assertSame('Bad request', $invalidCursor->body());
    }

    public function testCapabilityFormsRenderClearLabelsForFormsBlogAndMedia(): void
    {
        $capabilities = [
            [
                'webadmin',
                'webadmin.forms.view',
                'webadmin.capabilities.forms_view',
                'Consultar formularios',
            ],
            [
                'webadmin',
                'webadmin.forms.manage',
                'webadmin.capabilities.forms_manage',
                'Crear y editar borradores de formularios',
            ],
            [
                'webadmin',
                'webadmin.forms.publish',
                'webadmin.capabilities.forms_publish',
                'Publicar formularios y sus textos en línea',
            ],
            [
                'webadmin',
                'webadmin.media.view',
                'webadmin.capabilities.media_view',
                'Consultar la biblioteca de medios',
            ],
            [
                'webadmin',
                'webadmin.media.upload',
                'webadmin.capabilities.media_upload',
                'Subir imágenes a la biblioteca',
            ],
            [
                'blog',
                'blog.articles.view',
                'blog.capabilities.articles_view',
                'Consultar artículos del Blog',
            ],
            [
                'blog',
                'blog.articles.edit',
                'blog.capabilities.articles_edit',
                'Crear y editar artículos del Blog',
            ],
            [
                'blog',
                'blog.articles.publish',
                'blog.capabilities.articles_publish',
                'Publicar y retirar artículos del Blog',
            ],
            [
                'blog',
                'blog.articles.delete',
                'blog.capabilities.articles_delete',
                'Enviar artículos del Blog a la papelera y restaurarlos',
            ],
            [
                'blog',
                'blog.analytics.view',
                'blog.capabilities.analytics_view',
                'Consultar analítica del Blog',
            ],
            [
                'blog',
                'blog.categories.view',
                'blog.capabilities.categories_view',
                'Consultar categorías del Blog',
            ],
            [
                'blog',
                'blog.categories.edit',
                'blog.capabilities.categories_edit',
                'Crear y editar categorías del Blog',
            ],
            [
                'blog',
                'blog.tags.view',
                'blog.capabilities.tags_view',
                'Consultar etiquetas del Blog',
            ],
            [
                'blog',
                'blog.tags.edit',
                'blog.capabilities.tags_edit',
                'Crear y asignar etiquetas del Blog',
            ],
        ];
        $insert = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_capabilities '
            . '(module_id, code, label_key, is_delegable) '
            . 'VALUES (:module_id, :code, :label_key, 1)'
        );
        $grant = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_role_capabilities '
            . '(role_id, capability_id) SELECT r.id, c.id '
            . 'FROM ls_webadmin_roles r CROSS JOIN '
            . 'ls_webadmin_capabilities c WHERE r.code = :role '
            . 'AND c.code = :code'
        );
        foreach ($capabilities as [$module, $code, $labelKey]) {
            self::assertTrue($insert->execute([
                'module_id' => $module,
                'code' => $code,
                'label_key' => $labelKey,
            ]));
            self::assertTrue($grant->execute([
                'role' => 'site_admin',
                'code' => $code,
            ]));
            self::assertSame(1, $grant->rowCount());
        }

        $admin = $this->seedAdmin();
        $target = $this->seedEditor('labels-target@example.test');
        [$token] = $this->seedSession($admin['id']);
        $responses = [
            $this->controller->inviteEditorForm(
                $this->get('/admin/users/invite', $token)
            ),
            $this->controller->editEditor($this->get(
                '/admin/users/edit',
                $token,
                ['user' => $target['public_id']]
            )),
        ];

        foreach ($responses as $response) {
            self::assertSame(200, $response->status());
            foreach ($capabilities as [, $code, $labelKey, $label]) {
                self::assertStringContainsString(
                    'value="' . $code . '"',
                    $response->body()
                );
                self::assertStringContainsString($label, $response->body());
                self::assertStringNotContainsString(
                    $labelKey,
                    $response->body()
                );
            }
            $this->assertHtmlResponse($response);
        }
    }

    public function testRealTagCapabilityCatalogUsesHumanLabels(): void
    {
        $migration = null;
        foreach (BlogMigrationProvider::migrations() as $candidate) {
            if ($candidate->id() === '0025_blog_tag_capabilities') {
                $migration = $candidate;
                break;
            }
        }
        self::assertNotNull($migration);
        $scope = MigrationScope::forTablePrefix(
            'webadmin',
            'ls_webadmin_'
        );
        foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
            self::assertNotFalse($this->pdo->exec($sql));
        }

        $admin = $this->seedAdmin();
        [$token] = $this->seedSession($admin['id']);
        $response = $this->controller->inviteEditorForm(
            $this->get('/admin/users/invite', $token)
        );

        self::assertSame(200, $response->status());
        foreach ([
            'blog.tags.view' => 'Consultar etiquetas del Blog',
            'blog.tags.edit' => 'Crear y asignar etiquetas del Blog',
        ] as $code => $label) {
            self::assertStringContainsString(
                'value="' . $code . '"',
                $response->body()
            );
            self::assertStringContainsString($label, $response->body());
        }
        self::assertStringNotContainsString(
            'blog.capabilities.tags_',
            $response->body()
        );
        $this->assertHtmlResponse($response);
    }

    public function testInvitationUsesPrgAndCreatesACompletePendingIdentity(): void
    {
        $admin = $this->seedAdmin();
        [$token] = $this->seedSession($admin['id']);
        $form = $this->controller->inviteEditorForm(
            $this->get('/admin/users/invite', $token)
        );
        self::assertSame(200, $form->status());
        self::assertStringContainsString('name="email"', $form->body());
        self::assertStringContainsString('name="display_name"', $form->body());
        self::assertStringNotContainsString('name="profile"', $form->body());
        self::assertStringContainsString(
            'value="' . self::VIEW . '"',
            $form->body()
        );
        $csrf = $this->hiddenCsrf($form->body());
        $this->assertHtmlResponse($form);

        $response = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nueva editora',
                'email' => 'new-editor@example.test',
                'capabilities' => [self::VIEW],
            ]
        ));
        $this->assertRedirect($response, '/admin/users/updated');

        $user = $this->userByEmail('new-editor@example.test');
        self::assertSame('Nueva editora', $user['display_name']);
        self::assertSame('invited', $user['status']);
        self::assertNull($user['activated_at']);
        self::assertSame($admin['id'], (int) $user['created_by_user_id']);
        $credential = $this->row(
            'SELECT password_hash, password_set_at FROM '
            . 'ls_webadmin_credentials WHERE user_id = :user_id',
            ['user_id' => $user['id']]
        );
        self::assertNull($credential['password_hash']);
        self::assertNull($credential['password_set_at']);
        self::assertSame(['editor'], $this->rolesFor((int) $user['id']));
        self::assertSame([self::VIEW], $this->directCapabilitiesFor(
            (int) $user['id']
        ));
        $outbox = $this->row(
            'SELECT kind, locale, status, attempts FROM ls_webadmin_outbox '
            . 'WHERE user_id = :user_id',
            ['user_id' => $user['id']]
        );
        self::assertSame('invite', $outbox['kind']);
        self::assertSame('es', $outbox['locale']);
        self::assertSame('pending', $outbox['status']);
        self::assertSame(0, (int) $outbox['attempts']);
        self::assertSame(1, $this->auditCount('webadmin.editor.invited'));

        $updated = $this->controller->usersUpdated(
            $this->get('/admin/users/updated', $token)
        );
        self::assertSame(200, $updated->status());
        self::assertStringContainsString(
            'La operaci&oacute;n se ha completado correctamente.',
            $updated->body()
        );
        self::assertStringNotContainsString(
            'new-editor@example.test',
            $updated->body()
        );
        $this->assertHtmlResponse($updated);
    }

    public function testInvitationResendAndResumeUseTheProjectAccessLanguage(): void
    {
        $root = sys_get_temp_dir() . '/webadmin-invitation-' . bin2hex(random_bytes(6));
        $file = $root . '/App/config/webadmin-brand.php';
        self::assertTrue(mkdir(dirname($file), 0700, true));
        try {
            file_put_contents($file, "<?php return ['name' => 'Eskola', 'locale' => 'eu-ES'];");
            $controller = new WebAdminHttpController($this->runtime, project: new ModuleRuntimeContext($root));
        } finally {
            unlink($file);
            rmdir(dirname($file));
            rmdir($root . '/App');
            rmdir($root);
        }

        $admin = $this->seedAdmin();
        [$token, $csrf] = $this->seedSession($admin['id']);
        $pending = $this->seedUser('pending@example.test', 'Pendiente', 'invited', 'editor');
        $this->assertRedirect($controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            ['csrf' => $csrf, 'email' => 'new@example.test', 'display_name' => '']
        )), '/admin/users/updated');
        $target = ['csrf' => $csrf, 'target' => $pending['public_id']];
        $this->assertRedirect($controller->resendEditorInvitation($this->post(
            '/admin/users/invite/resend', $token, $target
        )), '/admin/users/updated');
        self::assertSame(['eu', 'eu'], $this->pdo->query(
            "SELECT locale FROM ls_webadmin_outbox WHERE status = 'pending' ORDER BY id"
        )->fetchAll(PDO::FETCH_COLUMN));

        $this->assertRedirect($controller->suspendEditor($this->post(
            '/admin/users/suspend', $token, $target
        )), '/admin/users/updated');
        $this->assertRedirect($controller->resumeEditor($this->post(
            '/admin/users/resume', $token, $target
        )), '/admin/users/updated');
        self::assertSame('eu', $this->row(
            "SELECT locale FROM ls_webadmin_outbox WHERE user_id = ? AND status = 'pending'",
            [$pending['id']]
        )['locale']);
    }

    public function testExistingAndInvalidInvitationResponsesDoNotEnumerate(): void
    {
        $admin = $this->seedAdmin();
        $this->seedEditor('taken@example.test');
        [$token, $csrf] = $this->seedSession($admin['id']);
        $beforeUsers = $this->tableCount('users');

        $existing = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nombre v&aacute;lido',
                'email' => 'taken@example.test',
                'capabilities' => [self::VIEW],
            ]
        ));
        $invalid = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nombre v&aacute;lido',
                'email' => 'not-an-email',
                'capabilities' => [self::VIEW],
            ]
        ));

        self::assertSame(422, $existing->status());
        self::assertSame(422, $invalid->status());
        self::assertSame($existing->body(), $invalid->body());
        self::assertSame($existing->headers(), $invalid->headers());
        self::assertStringContainsString('role="alert"', $existing->body());
        self::assertStringNotContainsString('taken@example.test', $existing->body());
        self::assertStringNotContainsString('not-an-email', $invalid->body());
        self::assertSame($beforeUsers, $this->tableCount('users'));
        self::assertSame(0, $this->tableCount('outbox'));
        $this->assertHtmlResponse($existing);
        $this->assertHtmlResponse($invalid);
    }

    public function testProfileChoiceRequiresMigrationAndDoesNotAcceptProtectedRoles(): void
    {
        $admin = $this->seedAdmin();
        [$token, $csrf] = $this->seedSession($admin['id']);
        $invite = fn (array $form) => $this->controller->inviteEditor($this->post(
            '/admin/users/invite', $token, $form + [
                'csrf' => $csrf,
                'display_name' => 'Delegada',
                'email' => 'delegate@example.test',
                'profile' => 'delegated_admin',
            ]
        ));
        self::assertSame(403, $invite([])->status());
        $this->enableDelegation();
        foreach (['site_admin', 'system_superadmin', '', 'other', ['editor']] as $invalid) {
            self::assertSame(400, $invite(['profile' => $invalid])->status());
        }
        self::assertSame(400, $invite(['role' => 'site_admin'])->status());
        self::assertSame(403, $invite(['csrf' => 'wrong'])->status());
        $failed = $invite(['email' => 'invalid']);
        self::assertSame(422, $failed->status());
        self::assertStringContainsString('value="delegated_admin" selected', $failed->body());
        self::assertSame(1, $this->tableCount('users'));
        self::assertSame(0, $this->tableCount('outbox'));
    }

    public function testAdministratorsCanInviteBothProfilesButOnlyOwnersCanAssignExtraPermissions(): void
    {
        $this->enableDelegation();
        foreach (['system_superadmin', 'site_admin', 'delegated_admin'] as $role) {
            $actor = $this->seedUser($role . '@example.test', 'Equipo', 'active', $role);
            [$token, $csrf] = $this->seedSession($actor['id']);
            $form = $this->controller->inviteEditorForm($this->get('/admin/users/invite', $token));
            self::assertSame(200, $form->status());
            self::assertStringContainsString('name="profile"', $form->body());
            self::assertStringContainsString('<option value="editor">Editor</option>', $form->body());
            self::assertStringContainsString('<option value="delegated_admin">Administrador delegado</option>', $form->body());
            self::assertStringNotContainsString('value="system_superadmin"', $form->body());
            self::assertStringNotContainsString('value="site_admin"', $form->body());
            $owner = $role !== 'delegated_admin';
            self::assertSame($owner, str_contains($form->body(), 'name="capabilities[]"'));
            foreach (['editor', 'delegated_admin'] as $profile) {
                $email = $role . '-' . $profile . '@example.test';
                $payload = ['csrf' => $csrf, 'display_name' => '', 'email' => $email, 'profile' => $profile];
                $payload['capabilities'] = [self::VIEW];
                if (!$owner) {
                    $denied = $this->controller->inviteEditor($this->post('/admin/users/invite', $token, $payload));
                    self::assertSame(403, $denied->status());
                    unset($payload['capabilities']);
                }
                $response = $this->controller->inviteEditor($this->post('/admin/users/invite', $token, $payload));
                $this->assertRedirect($response, '/admin/users/updated');
                $invited = $this->userByEmail($email);
                self::assertSame('invited', $invited['status']);
                self::assertSame([$profile], $this->rolesFor((int) $invited['id']));
                self::assertSame($owner ? [self::VIEW] : [], $this->directCapabilitiesFor((int) $invited['id']));
            }
        }
        self::assertSame(6, $this->tableCount('outbox'));
    }

    public function testOnlyOwnersSeeAndManageDelegatedAccounts(): void
    {
        $this->enableDelegation();
        $admin = $this->seedAdmin();
        $delegate = $this->seedUser('delegate@example.test', 'Delegada', 'active', 'delegated_admin');
        $other = $this->seedUser('other@example.test', 'Otra', 'active', 'delegated_admin');
        $editor = $this->seedEditor('editor@example.test');
        [$adminToken, $adminCsrf] = $this->seedSession($admin['id']);
        [$token, $csrf] = $this->seedSession($delegate['id']);
        $list = $this->controller->users($this->get('/admin/users', $adminToken));
        self::assertSame(200, $list->status());
        self::assertStringContainsString('<span>Equipo del panel</span>', $list->body());
        self::assertStringContainsString($other['email'], $list->body());
        self::assertStringContainsString('<td>Administrador delegado</td>', $list->body());
        self::assertStringContainsString('<td>Editor</td>', $list->body());
        $limited = $this->controller->users($this->get('/admin/users', $token));
        self::assertSame(200, $limited->status());
        self::assertStringNotContainsString($other['email'], $limited->body());
        self::assertStringContainsString($editor['email'], $limited->body());
        $query = ['user' => $other['public_id']];
        $hidden = $this->controller->editEditor($this->get('/admin/users/edit', $token, $query));
        self::assertSame(404, $hidden->status());
        $detail = $this->controller->editEditor($this->get('/admin/users/edit', $adminToken, $query));
        self::assertSame(200, $detail->status());
        self::assertStringContainsString('action="/admin/users/suspend"', $detail->body());
        self::assertStringContainsString('action="/admin/users/capabilities"', $detail->body());
        self::assertStringNotContainsString('action="/admin/users/transfer"', $detail->body());
        $target = ['target' => $other['public_id']];
        $denied = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend', $token, ['csrf' => $csrf] + $target
        ));
        self::assertSame(403, $denied->status());
        $suspended = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend', $adminToken, ['csrf' => $adminCsrf] + $target
        ));
        $this->assertRedirect($suspended, '/admin/users/updated');
        self::assertSame('suspended', $this->userById($other['id'])['status']);
    }

    public function testTransferRequiresSuperadminActiveDelegateAndExplicitCsrfBoundConfirmation(): void
    {
        $this->enableDelegation();
        $admin = $this->seedAdmin();
        $system = $this->seedUser('system@example.test', 'Soporte', 'active', 'system_superadmin');
        $delegate = $this->seedUser('delegate@example.test', 'Delegada', 'active', 'delegated_admin');
        $invited = $this->seedUser('invited@example.test', 'Invitada', 'invited', 'delegated_admin');
        $editor = $this->seedEditor('editor@example.test');
        [$ownerToken, $ownerCsrf] = $this->seedSession($admin['id']);
        [$delegateToken, $delegateCsrf] = $this->seedSession($delegate['id']);
        [$token, $csrf] = $this->seedSession($system['id']);
        foreach ([$delegate, $invited, $editor] as $entry) {
            $detail = $this->controller->editEditor($this->get(
                '/admin/users/edit', $token, ['user' => $entry['public_id']]
            ));
            self::assertSame(200, $detail->status());
            self::assertSame($entry === $delegate, str_contains($detail->body(), 'action="/admin/users/transfer"'));
            if ($entry === $delegate) {
                self::assertStringContainsString('name="confirm" value="transfer" required', $detail->body());
                self::assertStringContainsString('Se cerrarán las sesiones de ambas cuentas.', $detail->body());
            }
        }
        $transfer = fn (string $session, array $data) => $this->controller->transferSiteAdmin(
            $this->post('/admin/users/transfer', $session, $data)
        );
        $target = ['target' => $delegate['public_id']];
        self::assertSame(400, $transfer($token, $target + ['csrf' => $csrf])->status());
        $form = $target + ['csrf' => $csrf, 'confirm' => 'transfer'];
        self::assertSame(400, $transfer($token, ['confirm' => 'no'] + $form)->status());
        self::assertSame(403, $transfer($token, ['csrf' => $ownerCsrf] + $form)->status());
        self::assertSame(403, $transfer($ownerToken, ['csrf' => $ownerCsrf] + $form)->status());
        self::assertSame(403, $transfer($delegateToken, ['csrf' => $delegateCsrf] + $form)->status());
        self::assertSame(403, $transfer($token, ['target' => $editor['public_id']] + $form)->status());
        self::assertSame(409, $transfer($token, ['target' => $invited['public_id']] + $form)->status());
        self::assertNull($this->sessionByToken($ownerToken)['revoked_at']);
        self::assertNull($this->sessionByToken($delegateToken)['revoked_at']);
        $this->assertRedirect($transfer($token, $form), '/admin/users/updated');
        self::assertSame('suspended', $this->userById($admin['id'])['status']);
        self::assertSame([], $this->rolesFor($admin['id']));
        self::assertSame(['site_admin'], $this->rolesFor($delegate['id']));
        self::assertNotNull($this->sessionByToken($ownerToken)['revoked_at']);
        self::assertNotNull($this->sessionByToken($delegateToken)['revoked_at']);
        self::assertNull($this->sessionByToken($token)['revoked_at']);
    }

    public function testLegacyInviteGrantCannotTurnAnEditorIntoAnAdministrator(): void
    {
        $admin = $this->seedAdmin();
        $actor = $this->seedEditor('invite-only@example.test');
        $this->assignCapability($actor['id'], self::INVITE, $admin['id']);
        [$token, $csrf] = $this->seedSession($actor['id']);

        $response = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Editora invitada',
                'email' => 'invite-only-target@example.test',
            ]
        ));

        self::assertSame(403, $response->status());
        self::assertSame(403, $this->controller->inviteEditorForm($this->get('/admin/users/invite', $token))->status());
        self::assertSame(0, $this->tableCount('outbox'));
        $this->assertCompletionReturnsToDashboard($token);
    }

    public function testLegacySuspendGrantDoesNotLetAnEditorSuspendOthers(): void
    {
        $admin = $this->seedAdmin();
        $actor = $this->seedEditor('suspend-only@example.test');
        $target = $this->seedEditor('suspend-only-target@example.test');
        $this->assignCapability($actor['id'], self::SUSPEND, $admin['id']);
        [$token, $csrf] = $this->seedSession($actor['id']);

        $response = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $token,
            ['csrf' => $csrf, 'target' => $target['public_id']]
        ));

        self::assertSame(403, $response->status());
        self::assertSame(
            'active',
            $this->userById($target['id'])['status']
        );
        $this->assertCompletionReturnsToDashboard($token);
    }

    public function testLegacyManageGrantDoesNotLetAnEditorChangePermissions(): void
    {
        $admin = $this->seedAdmin();
        $actor = $this->seedEditor('capability-only@example.test');
        $target = $this->seedEditor('capability-only-target@example.test');
        $this->assignCapability($actor['id'], self::MANAGE, $admin['id']);
        $this->assignCapability($target['id'], self::VIEW, $admin['id']);
        [$token, $csrf] = $this->seedSession($actor['id']);

        $response = $this->controller->replaceEditorCapabilities($this->post(
            '/admin/users/capabilities',
            $token,
            ['csrf' => $csrf, 'target' => $target['public_id']]
        ));

        self::assertSame(403, $response->status());
        self::assertSame([self::VIEW], $this->directCapabilitiesFor($target['id']));
        $this->assertCompletionReturnsToDashboard($token);
    }

    public function testCapabilityReplacementPreservesOutOfScopeAssignments(): void
    {
        $admin = $this->seedAdmin();
        $target = $this->seedEditor('capabilities@example.test');
        $this->assignCapability($target['id'], self::VIEW, $admin['id']);
        $this->assignCapability($target['id'], self::AUDIT, $admin['id']);
        [$token, $csrf] = $this->seedSession($admin['id']);

        $remove = $this->controller->replaceEditorCapabilities($this->post(
            '/admin/users/capabilities',
            $token,
            ['csrf' => $csrf, 'target' => $target['public_id']]
        ));
        $this->assertRedirect($remove, '/admin/users/updated');
        self::assertSame(
            [self::AUDIT],
            $this->directCapabilitiesFor($target['id'])
        );

        $add = $this->controller->replaceEditorCapabilities($this->post(
            '/admin/users/capabilities',
            $token,
            [
                'csrf' => $csrf,
                'target' => $target['public_id'],
                'capabilities' => [self::VIEW],
            ]
        ));
        $this->assertRedirect($add, '/admin/users/updated');
        self::assertSame(
            [self::AUDIT, self::VIEW],
            $this->directCapabilitiesFor($target['id'])
        );

        $unchanged = $this->controller->replaceEditorCapabilities($this->post(
            '/admin/users/capabilities',
            $token,
            [
                'csrf' => $csrf,
                'target' => $target['public_id'],
                'capabilities' => [self::VIEW],
            ]
        ));
        $this->assertRedirect($unchanged, '/admin/users/updated');
        self::assertSame(3, $this->auditCount(
            'webadmin.editor.capabilities.replaced'
        ));
    }

    public function testSuspendResumeAndResendMaintainLifecycleInvariants(): void
    {
        $admin = $this->seedAdmin();
        $active = $this->seedEditor('active-target@example.test');
        $invited = $this->seedUser(
            'pending-target@example.test',
            'Pendiente',
            'invited',
            'editor'
        );
        [$token, $csrf] = $this->seedSession($admin['id']);
        [$targetToken] = $this->seedSession($active['id']);

        $suspend = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $token,
            ['csrf' => $csrf, 'target' => $active['public_id']]
        ));
        $this->assertRedirect($suspend, '/admin/users/updated');
        $suspended = $this->userById($active['id']);
        self::assertSame('suspended', $suspended['status']);
        self::assertSame(2, (int) $suspended['auth_version']);
        self::assertNotNull($suspended['suspended_at']);
        self::assertNotNull($this->sessionByToken($targetToken)['revoked_at']);

        $resume = $this->controller->resumeEditor($this->post(
            '/admin/users/resume',
            $token,
            ['csrf' => $csrf, 'target' => $active['public_id']]
        ));
        $this->assertRedirect($resume, '/admin/users/updated');
        $resumed = $this->userById($active['id']);
        self::assertSame('active', $resumed['status']);
        self::assertSame(3, (int) $resumed['auth_version']);
        self::assertNull($resumed['suspended_at']);
        self::assertSame(0, $this->outboxCountFor($active['id']));

        $resend = $this->controller->resendEditorInvitation($this->post(
            '/admin/users/invite/resend',
            $token,
            ['csrf' => $csrf, 'target' => $invited['public_id']]
        ));
        $this->assertRedirect($resend, '/admin/users/updated');
        self::assertSame(1, $this->outboxCountFor($invited['id']));

        $alreadyQueued = $this->controller->resendEditorInvitation($this->post(
            '/admin/users/invite/resend',
            $token,
            ['csrf' => $csrf, 'target' => $invited['public_id']]
        ));
        $this->assertRedirect($alreadyQueued, '/admin/users/updated');
        self::assertSame(1, $this->outboxCountFor($invited['id']));
        self::assertSame('invited', $this->userById($invited['id'])['status']);
    }

    public function testDeleteOnlyAfterSuspensionWithCsrfConfirmationAndSessionBoundFreshDetail(): void
    {
        $this->enableDelegation();
        $admin = $this->seedAdmin();
        $other = $this->seedUser('maintenance@example.test', 'Maintenance', 'active', 'system_superadmin');
        $delegate = $this->seedUser('delegate@example.test', 'Delegada', 'active', 'delegated_admin');
        $target = $this->seedUser('target@example.test', 'Target', 'active', 'delegated_admin');
        $pending = $this->seedUser('pending@example.test', 'Pending', 'invited', 'delegated_admin');
        [$session, $csrf] = $this->seedSession($admin['id']);
        [$limited, $limitedCsrf] = $this->seedSession($delegate['id']);
        [$maintenance, $maintenanceCsrf] = $this->seedSession($other['id']);
        $detail = fn (string $sid, array $account) => $this->controller->editEditor(
            $this->get('/admin/users/edit', $sid, ['user' => $account['public_id']])
        );
        foreach ([$pending, $target] as $entry) {
            self::assertStringNotContainsString('/users/delete', $detail($session, $entry)->body());
        }
        $data = ['csrf' => $csrf, 'target' => $target['public_id']];
        $suspend = fn () => $this->controller->suspendEditor($this->post('/admin/users/suspend', $session, $data));
        $this->assertRedirect($suspend(), '/admin/users/updated');
        $page = $detail($session, $target)->body();
        self::assertStringContainsString('Eliminar cuenta definitivamente', $page);
        self::assertStringContainsString('action="/admin/users/delete"', $page);
        self::assertStringContainsString('name="confirm" value="delete" required', $page);
        self::assertStringContainsString('action="/admin/users/resume"', $page);
        self::assertSame(1, preg_match('/name="delete_token" value="([A-Za-z0-9_-]{43})"/', $page, $match));
        $form = $data + ['confirm' => 'delete', 'delete_token' => $match[1]];
        $send = fn (string $sid, array $body) => $this->controller->deleteEditor($this->post('/admin/users/delete', $sid, $body));
        $this->assertRedirect($send('', $form), '/admin/login');
        self::assertSame(400, $send($session, $data)->status());
        self::assertSame(400, $send($session, ['confirm' => 'transfer'] + $form)->status());
        self::assertSame(400, $send($session, ['delete_token' => []] + $form)->status());
        self::assertSame(400, $send($session, ['extra' => 'x'] + $form)->status());
        self::assertSame(403, $send($session, ['csrf' => $limitedCsrf] + $form)->status());
        self::assertSame(403, $send($limited, ['csrf' => $limitedCsrf] + $form)->status());
        self::assertSame(409, $send($maintenance, ['csrf' => $maintenanceCsrf] + $form)->status());
        foreach ([$admin, $other] as $protected) {
            self::assertSame(403, $send($session, ['target' => $protected['public_id']] + $form)->status());
        }
        self::assertSame(409, $send($session, ['target' => $pending['public_id']] + $form)->status());
        $this->assertRedirect($this->controller->resumeEditor(
            $this->post('/admin/users/resume', $session, $data)
        ), '/admin/users/updated');
        self::assertSame(409, $send($session, $form)->status());
        $this->assertRedirect($suspend(), '/admin/users/updated');
        self::assertSame(409, $send($session, $form)->status());
        self::assertSame('suspended', $this->userById($target['id'])['status']);
        $page = $detail($maintenance, $target)->body();
        self::assertSame(1, preg_match('/name="delete_token" value="([A-Za-z0-9_-]{43})"/', $page, $match));
        $fresh = ['csrf' => $maintenanceCsrf, 'delete_token' => $match[1]] + $form;
        $this->assertRedirect($send($maintenance, $fresh), '/admin/users/updated');
        self::assertSame(404, $detail($session, $target)->status());
        self::assertSame(404, $send($maintenance, $fresh)->status());
        self::assertSame(1, $this->pdo->query("SELECT COUNT(*) FROM ls_webadmin_audit_log
            WHERE event_code = 'webadmin.delegated_admin.deleted' AND outcome = 'success'")->fetchColumn());
        self::assertSame('invited', $this->userById($pending['id'])['status']);
    }

    public function testProtectedAndSelfTargetsNeverExposeOrApplyActions(): void
    {
        $admin = $this->seedAdmin();
        $protected = $this->seedUser(
            'protected@example.test',
            'Protegida',
            'active',
            'site_admin'
        );
        $this->assignRole($protected['id'], 'editor', $admin['id']);
        [$adminToken, $adminCsrf] = $this->seedSession($admin['id']);

        $protectedDetail = $this->controller->editEditor($this->get(
            '/admin/users/edit',
            $adminToken,
            ['user' => $protected['public_id']]
        ));
        self::assertSame(404, $protectedDetail->status());
        $protectedSuspend = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $adminToken,
            [
                'csrf' => $adminCsrf,
                'target' => $protected['public_id'],
            ]
        ));
        self::assertSame(403, $protectedSuspend->status());
        self::assertSame(
            'active',
            $this->userById($protected['id'])['status']
        );
        self::assertSame(
            ['editor', 'site_admin'],
            $this->rolesFor($protected['id'])
        );

        $self = $this->seedUser(
            'self-editor@example.test',
            'Autogestora',
            'active',
            'editor'
        );
        foreach ([self::VIEW, self::INVITE, self::SUSPEND, self::MANAGE] as $code) {
            $this->assignCapability($self['id'], $code, $admin['id']);
        }
        [$selfToken, $selfCsrf] = $this->seedSession($self['id']);
        $selfDetail = $this->controller->editEditor($this->get(
            '/admin/users/edit',
            $selfToken,
            ['user' => $self['public_id']]
        ));
        self::assertSame(200, $selfDetail->status());
        self::assertStringContainsString(
            'No tienes acciones disponibles para este editor.',
            $selfDetail->body()
        );
        self::assertStringNotContainsString(
            'action="/admin/users/capabilities"',
            $selfDetail->body()
        );
        self::assertStringNotContainsString(
            'action="/admin/users/suspend"',
            $selfDetail->body()
        );
        self::assertStringNotContainsString('name="target"', $selfDetail->body());

        $selfReplace = $this->controller->replaceEditorCapabilities($this->post(
            '/admin/users/capabilities',
            $selfToken,
            [
                'csrf' => $selfCsrf,
                'target' => $self['public_id'],
                'capabilities' => [self::VIEW],
            ]
        ));
        self::assertSame(403, $selfReplace->status());
        $selfSuspend = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $selfToken,
            ['csrf' => $selfCsrf, 'target' => $self['public_id']]
        ));
        self::assertSame(403, $selfSuspend->status());
        self::assertSame('active', $this->userById($self['id'])['status']);
    }

    public function testMalformedCsrfCapabilitiesAndInputsFailClosed(): void
    {
        $admin = $this->seedAdmin();
        $target = $this->seedEditor('input-target@example.test');
        [$token, $csrf] = $this->seedSession($admin['id']);
        $beforeUsers = $this->tableCount('users');
        $beforeOutbox = $this->tableCount('outbox');

        $badCsrf = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $token,
            ['csrf' => 'wrong-csrf', 'target' => $target['public_id']]
        ));
        self::assertSame(403, $badCsrf->status());

        $associative = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nueva',
                'email' => 'assoc@example.test',
                'capabilities' => ['bad' => self::VIEW],
            ]
        ));
        self::assertSame(400, $associative->status());

        $duplicates = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nueva',
                'email' => 'duplicate@example.test',
                'capabilities' => [self::VIEW, self::VIEW],
            ]
        ));
        self::assertSame(400, $duplicates->status());

        $extraField = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nueva',
                'email' => 'extra@example.test',
                'role' => 'site_admin',
            ]
        ));
        self::assertSame(400, $extraField->status());

        $unknownCapability = $this->controller->inviteEditor($this->post(
            '/admin/users/invite',
            $token,
            [
                'csrf' => $csrf,
                'display_name' => 'Nueva',
                'email' => 'scope@example.test',
                'capabilities' => ['blog.posts.manage'],
            ]
        ));
        self::assertSame(403, $unknownCapability->status());

        $invalidTarget = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $token,
            ['csrf' => $csrf, 'target' => 'not-a-uuid']
        ));
        self::assertSame(400, $invalidTarget->status());

        $postWithQuery = $this->controller->suspendEditor($this->post(
            '/admin/users/suspend',
            $token,
            ['csrf' => $csrf, 'target' => $target['public_id']],
            ['next' => '/admin']
        ));
        self::assertSame(400, $postWithQuery->status());

        foreach ([
            $badCsrf,
            $associative,
            $duplicates,
            $extraField,
            $unknownCapability,
            $invalidTarget,
            $postWithQuery,
        ] as $response) {
            self::assertSame([], $response->headerValues('Set-Cookie'));
            $this->assertCommonSecurityHeaders($response);
        }
        self::assertSame($beforeUsers, $this->tableCount('users'));
        self::assertSame($beforeOutbox, $this->tableCount('outbox'));
        self::assertSame('active', $this->userById($target['id'])['status']);
    }

    private function enableDelegation(): void
    {
        $scope = MigrationScope::forTablePrefix('webadmin', 'ls_webadmin_');
        foreach (WebAdminDelegatedAdminMigrationProvider::migrations() as $migration) {
            foreach ($migration->statementsFor('sqlite', $scope) as $sql) {
                self::assertNotFalse($this->pdo->exec($sql));
            }
        }
    }

    /** @return array{id: int, public_id: string, email: string} */
    private function seedAdmin(): array
    {
        return $this->seedUser(
            'site-admin@example.test',
            'Administradora del sitio',
            'active',
            'site_admin'
        );
    }

    private function assertCompletionReturnsToDashboard(string $token): void
    {
        $response = $this->controller->usersUpdated(
            $this->get('/admin/users/updated', $token)
        );

        self::assertSame(200, $response->status());
        self::assertStringContainsString(
            'La operaci&oacute;n se ha completado correctamente.',
            $response->body()
        );
        self::assertStringContainsString('href="/admin"', $response->body());
        self::assertStringNotContainsString(
            'href="/admin/users"',
            $response->body()
        );
        self::assertStringNotContainsString('@example.test', $response->body());
        $this->assertHtmlResponse($response);
    }

    /** @return array{id: int, public_id: string, email: string} */
    private function seedEditor(string $email): array
    {
        return $this->seedUser(
            $email,
            'Editor ' . $this->userSequence,
            'active',
            'editor'
        );
    }

    /**
     * @return array{id: int, public_id: string, email: string}
     */
    private function seedUser(
        string $email,
        string $displayName,
        string $status,
        string $role,
        bool $activatedBeforeSuspension = true
    ): array {
        $publicId = sprintf(
            '81000000-0000-4000-8000-%012x',
            $this->userSequence++
        );
        $activatedAt = $status === 'active'
            || ($status === 'suspended' && $activatedBeforeSuspension)
                ? self::NOW
                : null;
        $suspendedAt = $status === 'suspended' ? self::NOW : null;
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_users '
            . '(public_id, email_canonical, display_name, status, '
            . 'auth_version, invited_at, activated_at, suspended_at, '
            . 'created_at, updated_at) VALUES (:public_id, :email, '
            . ':display_name, :status, 1, :invited_at, :activated_at, '
            . ':suspended_at, :created_at, :updated_at)'
        );
        $statement->execute([
            'public_id' => $publicId,
            'email' => strtolower($email),
            'display_name' => $displayName,
            'status' => $status,
            'invited_at' => self::NOW,
            'activated_at' => $activatedAt,
            'suspended_at' => $suspendedAt,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $credential = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_credentials '
            . '(user_id, password_hash, password_set_at, created_at, '
            . 'updated_at) VALUES (:user_id, :password_hash, '
            . ':password_set_at, :created_at, :updated_at)'
        );
        $passwordHash = $activatedAt === null ? null : self::$passwordHash;
        $credential->execute([
            'user_id' => $id,
            'password_hash' => $passwordHash,
            'password_set_at' => $passwordHash === null ? null : self::NOW,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ]);
        $this->assignRole($id, $role);

        return ['id' => $id, 'public_id' => $publicId, 'email' => $email];
    }

    private function assignRole(
        int $userId,
        string $role,
        ?int $assignedBy = null
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_user_roles '
            . '(user_id, role_id, assigned_by_user_id, source, created_at) '
            . 'SELECT :user_id, id, :assigned_by, :source, :created_at '
            . 'FROM ls_webadmin_roles WHERE code = :role'
        );
        $statement->execute([
            'user_id' => $userId,
            'assigned_by' => $assignedBy,
            'source' => $assignedBy === null && $role !== 'delegated_admin' ? 'bootstrap' : 'manual',
            'created_at' => self::NOW,
            'role' => $role,
        ]);
        self::assertSame(1, $statement->rowCount());
    }

    private function assignCapability(
        int $userId,
        string $capability,
        ?int $assignedBy = null
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_user_capabilities '
            . '(user_id, capability_id, assigned_by_user_id, created_at) '
            . 'SELECT :user_id, id, :assigned_by, :created_at '
            . 'FROM ls_webadmin_capabilities WHERE code = :capability'
        );
        $statement->execute([
            'user_id' => $userId,
            'assigned_by' => $assignedBy,
            'created_at' => self::NOW,
            'capability' => $capability,
        ]);
        self::assertSame(1, $statement->rowCount());
    }

    /** @return array{string, string} */
    private function seedSession(int $userId): array
    {
        $token = $this->tokens->generate();
        $csrf = $this->securityKey->deriveToken('csrf.session', $token);
        $authVersion = (int) $this->userById($userId)['auth_version'];
        $statement = $this->pdo->prepare(
            'INSERT INTO ls_webadmin_sessions '
            . '(public_id, user_id, session_type, token_hash, '
            . 'csrf_token_hash, auth_version, pending_action_token_id, '
            . 'created_at, last_seen_at, idle_expires_at, '
            . 'absolute_expires_at) VALUES (:public_id, :user_id, '
            . "'authenticated', :token_hash, :csrf_hash, :auth_version, "
            . 'NULL, :created_at, :last_seen_at, :idle_expires_at, '
            . ':absolute_expires_at)'
        );
        $statement->execute([
            'public_id' => sprintf(
                '83000000-0000-4000-8000-%012x',
                $this->sessionSequence++
            ),
            'user_id' => $userId,
            'token_hash' => $this->tokens->hashForStorage($token),
            'csrf_hash' => $this->tokens->hashForStorage($csrf),
            'auth_version' => $authVersion,
            'created_at' => '2026-08-01 07:59:00.000000',
            'last_seen_at' => '2026-08-01 07:59:00.000000',
            'idle_expires_at' => '2026-08-01 08:30:00.000000',
            'absolute_expires_at' => '2026-08-01 10:00:00.000000',
        ]);

        return [$token, $csrf];
    }

    /** @param array<string, string> $query */
    private function get(
        string $path,
        string $token,
        array $query = []
    ): Request {
        return $this->request('GET', $path, $token, $query);
    }

    /** @param array<string, string> $query */
    private function head(string $path, array $query = []): Request
    {
        return $this->request('HEAD', $path, '', $query);
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, string> $query
     */
    private function post(
        string $path,
        string $token,
        array $form,
        array $query = []
    ): Request {
        return $this->request('POST', $path, $token, $query, $form);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $form
     */
    private function request(
        string $method,
        string $path,
        string $token,
        array $query = [],
        array $form = []
    ): Request {
        $uri = $path . ($query === []
            ? ''
            : '?' . http_build_query($query));
        $cookies = $token === ''
            ? []
            : ['LS_WEBADMIN_SID' => $token];
        $headers = ['User-Agent' => 'WebAdmin management HTTP test'];
        if ($method === 'POST') {
            $headers['Content-Type'] =
                'application/x-www-form-urlencoded';
        }

        return Request::fromInput(
            [
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => $uri,
                'REMOTE_ADDR' => '192.0.2.90',
                'HTTPS' => 'on',
            ],
            $query,
            $form,
            $cookies,
            $headers
        );
    }

    private function hiddenCsrf(string $html): string
    {
        self::assertSame(1, preg_match(
            '/name="csrf" value="([A-Za-z0-9_-]{43})"/',
            $html,
            $matches
        ));

        return $matches[1];
    }

    private function assertHtmlResponse(Response $response, bool $allowEditorRequests = false): void
    {
        $this->assertCommonSecurityHeaders($response);
        self::assertSame(
            "default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; "
            . ($allowEditorRequests ? "connect-src 'self'; " : '')
            . "form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
            $response->headers()['Content-Security-Policy']
        );
        self::assertSame(
            'text/html; charset=utf-8',
            $response->headers()['Content-Type']
        );
        self::assertSame('es', $response->headers()['Content-Language']);
        self::assertSame([], $response->headerValues('Set-Cookie'));
    }

    private function assertPlainResponse(Response $response): void
    {
        $this->assertCommonSecurityHeaders($response);
        self::assertSame(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'",
            $response->headers()['Content-Security-Policy']
        );
        self::assertSame(
            'text/plain; charset=utf-8',
            $response->headers()['Content-Type']
        );
        self::assertSame([], $response->headerValues('Set-Cookie'));
    }

    private function assertRedirect(Response $response, string $location): void
    {
        self::assertSame(303, $response->status());
        self::assertSame('', $response->body());
        self::assertSame($location, $response->headers()['Location']);
        $this->assertCommonSecurityHeaders($response);
        self::assertSame(
            "default-src 'none'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'",
            $response->headers()['Content-Security-Policy']
        );
        self::assertSame([], $response->headerValues('Set-Cookie'));
    }

    private function assertCommonSecurityHeaders(Response $response): void
    {
        self::assertSame(
            'no-store, no-cache, must-revalidate, max-age=0',
            $response->headers()['Cache-Control']
        );
        self::assertSame('no-cache', $response->headers()['Pragma']);
        self::assertSame(
            'noindex, nofollow, noarchive',
            $response->headers()['X-Robots-Tag']
        );
        self::assertSame('no-referrer', $response->headers()['Referrer-Policy']);
        self::assertSame('nosniff', $response->headers()['X-Content-Type-Options']);
        self::assertSame('DENY', $response->headers()['X-Frame-Options']);
        self::assertSame(
            'same-origin',
            $response->headers()['Cross-Origin-Opener-Policy']
        );
        self::assertSame(
            'same-origin',
            $response->headers()['Cross-Origin-Resource-Policy']
        );
    }

    /** @return array<string, mixed> */
    private function userById(int $userId): array
    {
        return $this->row(
            'SELECT * FROM ls_webadmin_users WHERE id = :id',
            ['id' => $userId]
        );
    }

    /** @return array<string, mixed> */
    private function userByEmail(string $email): array
    {
        return $this->row(
            'SELECT * FROM ls_webadmin_users WHERE email_canonical = :email',
            ['email' => strtolower($email)]
        );
    }

    /** @return array<string, mixed> */
    private function sessionByToken(string $token): array
    {
        return $this->row(
            'SELECT * FROM ls_webadmin_sessions WHERE token_hash = :hash',
            ['hash' => $this->tokens->hashForStorage($token)]
        );
    }

    /** @param array<string, scalar|null> $params @return array<string, mixed> */
    private function row(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<string> */
    private function rolesFor(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT r.code FROM ls_webadmin_user_roles ur '
            . 'JOIN ls_webadmin_roles r ON r.id = ur.role_id '
            . 'WHERE ur.user_id = :user_id ORDER BY r.code'
        );
        $statement->execute(['user_id' => $userId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<string> */
    private function directCapabilitiesFor(int $userId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT c.code FROM ls_webadmin_user_capabilities uc '
            . 'JOIN ls_webadmin_capabilities c ON c.id = uc.capability_id '
            . 'WHERE uc.user_id = :user_id ORDER BY c.code'
        );
        $statement->execute(['user_id' => $userId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function auditCount(string $eventCode): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ls_webadmin_audit_log '
            . 'WHERE event_code = :event_code'
        );
        $statement->execute(['event_code' => $eventCode]);

        return (int) $statement->fetchColumn();
    }

    private function outboxCountFor(int $userId): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ls_webadmin_outbox WHERE user_id = :user_id'
        );
        $statement->execute(['user_id' => $userId]);

        return (int) $statement->fetchColumn();
    }

    private function tableCount(string $suffix): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM "ls_webadmin_' . $suffix . '"'
        )->fetchColumn();
    }

    private function databaseFingerprint(): string
    {
        $state = [];
        foreach ([
            'users',
            'credentials',
            'user_roles',
            'user_capabilities',
            'sessions',
            'action_tokens',
            'outbox',
            'audit_log',
        ] as $table) {
            $state[$table] = $this->pdo->query(
                'SELECT * FROM "ls_webadmin_' . $table . '" ORDER BY 1'
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        return json_encode($state, JSON_THROW_ON_ERROR);
    }
}

final class WebAdminUserManagementHttpClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(string $timestamp)
    {
        $parsed = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s.u',
            $timestamp,
            new DateTimeZone('UTC')
        );
        if (!$parsed instanceof DateTimeImmutable) {
            throw new RuntimeException('Invalid management test timestamp.');
        }
        $this->now = $parsed;
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}

final class WebAdminUserManagementHttpUuidGenerator implements
    UuidGeneratorInterface
{
    private int $sequence = 1;

    public function generateV4(): string
    {
        return sprintf(
            '82000000-0000-4000-8000-%012x',
            $this->sequence++
        );
    }
}
