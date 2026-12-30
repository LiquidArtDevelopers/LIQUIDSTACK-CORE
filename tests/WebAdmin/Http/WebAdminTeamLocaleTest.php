<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\WebAdmin\SchoolPressProvider;
use App\Core\WebAdmin\Http\WebAdminHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminUi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WebAdminTeamLocaleTest extends TestCase
{
    private function render(string $route, callable $page, string $locale = 'eu'): string
    {
        $dir = sys_get_temp_dir() . '/team-locale-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        try {
            $fs->dumpFile($dir . '/App/config/webadmin-brand.php', "<?php return ['panel_languages'=>['es','eu']];");
            $middleware = WebAdminUi::forProject($dir, '/panel', []);
            $request = Request::fromInput(
                ['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>'/panel' . $route],
                cookies: ['ls_wa_lang'=>$locale]
            );
            $response = $middleware($request, static fn () => new Response(200, $page(new WebAdminHtmlRenderer())));
            self::assertSame('es', WebAdminUi::language());
            self::assertStringContainsString('<html lang="' . $locale . '">', $response->body());
            return $response->body();
        } finally {
            $fs->remove($dir);
        }
    }

    public function testTeamInviteAndPermissionsRespectTheSelectedLanguageAndOriginalValues(): void
    {
        $user = ['public_id'=>'00000000-0000-4000-8000-000000000001', 'display_name'=>'Ana <Test>',
            'email'=>'editor@example.test', 'status'=>'invited', 'delegated'=>true];
        $list = $this->render('/users', static fn ($html) =>
            $html->editorList('/panel', [$user], null, true, canChooseProfile: true));
        foreach (['Paneleko taldea', 'Gonbidatu panelera', 'Gonbidapena onartu gabe', 'Administratzaile eskuordea',
            'Kudeatu sarbidea', 'Ana &lt;Test&gt;', 'editor@example.test', '/panel/users/edit?user=' . $user['public_id']] as $text) {
            self::assertStringContainsString($text, $list);
        }
        $invite = $this->render('/users/invite', static function ($html): string {
            $shell = new WebAdminShellContext('/panel', 'test', '/users', true, [
                (new SchoolPressProvider())->webAdminNavigationItem(),
            ]);
            return $html->editorInvite('/panel', 'test', [
                ['code'=>'webadmin.media.view','label'=>'Ikusi multimedia-liburutegia','selected'=>true],
                ['code'=>'webadmin.users.view','label'=>'Ikusi editoreak','selected'=>false],
            ], true, $shell, true, 'delegated_admin');
        });
        foreach (['Zer baimen aukeratu behar ditut?', 'eskolako egunkaria', 'Multimedia-liburutegia', 'Ikusi editoreak',
            'Baimen gehigarriak', 'Bidali gonbidapena', 'Ezin izan da eragiketa osatu.',
            'value="webadmin.media.view" checked', 'value="delegated_admin" selected', 'action="/panel/users/invite"'] as $text) {
            self::assertStringContainsString($text, $invite);
        }
        $user['status'] = 'active';
        $detail = $this->render('/users/edit', static fn ($html) =>
            $html->editorDetail('/panel', 'test', $user, [], false, true, false, canTransfer: true));
        foreach (['Aldatu titularra', 'Eten sarbidea', 'Bi kontuetako saio guztiak itxiko dira.',
            'name="confirm" value="transfer" required', 'action="/panel/users/transfer"'] as $text) {
            self::assertStringContainsString($text, $detail);
        }
        $user['status'] = 'suspended';
        $remove = $this->render('/users/edit', static fn ($html) =>
            $html->editorDetail('/panel', 'test', $user, [], true, true, true, deleteToken: str_repeat('D', 43)));
        foreach (['Ezabatu kontua behin betiko', 'name="confirm" value="delete" required', 'action="/panel/users/delete"',
            'Gaitu sarbidea berriro', 'Badakit ezingo dudala kontu hau berreskuratu.'] as $text) {
            self::assertStringContainsString($text, $remove);
        }
        $es = $this->render('/users', static fn ($html) =>
            $html->editorList('/panel', [$user], null, true, canChooseProfile: true), 'es');
        self::assertStringContainsString('Invitar al panel', $es);
        self::assertStringNotContainsString('Gonbidatu panelera', $es);
    }

    public function testPasswordRecoveryUsesThePanelLanguageAndKeepsBoundActionsSeparate(): void
    {
        $forgot = $this->render('/password/forgot', static fn ($html) => $html->forgotPassword('/panel', 'test'));
        self::assertStringContainsString('Berreskuratu pasahitza', $forgot);
        self::assertStringContainsString('Bidali jarraibideak', $forgot);
        self::assertStringContainsString('/panel/password/forgot?wa_lang=es', $forgot);
        $sent = $this->render('/password/forgot/sent', static fn ($html) => $html->forgotPasswordSent('/panel'));
        self::assertStringContainsString('Begiratu posta elektronikoa', $sent);
        foreach (['password_reset'=>'/password/reset', 'invite'=>'/activate'] as $purpose => $path) {
            $action = $this->render($path, static fn ($html) => $html->credentialAction('/panel', $purpose, 'token-test', false));
            self::assertStringContainsString('Pasahitzaren baldintzak', $action);
            self::assertStringContainsString('action="/panel' . $path . '"', $action);
            self::assertStringNotContainsString('wa_lang=', $action);
        }
    }
}
