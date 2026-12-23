<?php
declare(strict_types=1);

use App\Core\Accounts\Http\AccountsPageState;
use App\Core\Accounts\Http\AccountsPageBootstrap;
use App\Core\Accounts\Http\AccountsHttpResponseFactory;
use App\Core\Accounts\Http\AccountsAuthHtmlRenderer;
use App\Core\Environment\ProjectEnvironmentLoader;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Support\Paths;

if (!isset($accountsPageKind) || !is_string($accountsPageKind)) throw new RuntimeException('accounts.page_kind_required');
$accountsEnvironment = (new ProjectEnvironmentLoader())->load(Paths::projectRoot());
$accountsRequest = Request::fromGlobals();
$accountsContext = new ModuleRuntimeContext(Paths::projectRoot(), $accountsEnvironment->values(), $accountsEnvironment->isUsable());
$accountsPage = (new AccountsPageBootstrap())->prepare($accountsContext, $accountsRequest, $accountsPageKind, isset($lang) && is_string($lang) ? $lang : null, isset($accountsPermission) && is_string($accountsPermission) ? $accountsPermission : 'portal');
if ($accountsPage instanceof Response) { $accountsPage->emit(); exit; }
foreach (AccountsHttpResponseFactory::privateHeaders() as $accountsHeaderName => $accountsHeaderValue) header($accountsHeaderName . ': ' . $accountsHeaderValue);
foreach ($accountsPage->cookieHeaders() as $accountsCookieHeader) header('Set-Cookie: ' . $accountsCookieHeader, false);
// Private identity and capabilities must not be retained in the public document cache.
$languageDocumentCache = false;
$languagePreserveQuery = false;
$languageReactive = true;
$robots = (object)['content' => 'noindex,nofollow,noarchive'];
if (!function_exists('accounts_render_auth_form')) {
    function accounts_render_auth_form(AccountsPageState $page): string { return $page->form(); }
}
if (!function_exists('accounts_render_logout_form')) {
    function accounts_render_logout_form(AccountsPageState $page): string
    {
        return (new AccountsAuthHtmlRenderer())->logoutForm($page);
    }
}
unset($accountsEnvironment, $accountsRequest, $accountsContext, $accountsHeaderName, $accountsHeaderValue, $accountsCookieHeader, $accountsPageKind);
