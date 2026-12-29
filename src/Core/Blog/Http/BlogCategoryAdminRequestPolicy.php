<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\Admin\BlogAdminCatalogQuery;
use App\Core\Blog\BlogInput;
use App\Core\Blog\Categories\BlogCategoryDraft;
use App\Core\Http\Request;

final class BlogCategoryAdminRequestPolicy
{
    private const UUID =
        '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';
    private const LOCALE = '/\A[a-z]{2,3}(?:-[a-z0-9]{2,8})*\z/';

    public function acceptsIndex(Request $request): bool
    {
        if (!$this->safeGet($request)) {
            return false;
        }
        $query = $request->queryParams();

        return $query === [] || (
            array_keys($query) === ['locale']
            && $this->locale($query['locale'] ?? null)
        );
    }

    public function acceptsNew(Request $request): bool
    {
        if (!$this->safeGet($request)) {
            return false;
        }
        $query = $request->queryParams();

        return $query === [] || (
            array_keys($query) === ['category']
            && $this->uuid($query['category'] ?? null)
        );
    }

    public function acceptsEdit(Request $request): bool
    {
        return $this->categoryLocaleQuery($request);
    }

    public function acceptsAssign(Request $request): bool
    {
        if (!$this->safeGet($request)) {
            return false;
        }
        $query = $request->queryParams();
        if (($query['pick'] ?? null) === '1') {
            $page = $query['page'] ?? '1';
            $search = $query['q'] ?? '';
            return !array_diff(array_keys($query), ['pick', 'locale', 'page', 'q'])
                && $this->locale($query['locale'] ?? null)
                && is_string($page) && preg_match('/\A[1-9][0-9]{0,5}\z/', $page) === 1
                && (int) $page <= 1 + intdiv(BlogInput::MAX_LIST_OFFSET, BlogAdminCatalogQuery::DEFAULT_PAGE_SIZE)
                && is_string($search) && strlen($search) <= BlogAdminCatalogQuery::MAX_SEARCH_INPUT_BYTES;
        }
        $keys = array_keys($query);
        sort($keys, SORT_STRING);

        return $keys === ['locale', 'post']
            && $this->uuid($query['post'] ?? null)
            && $this->locale($query['locale'] ?? null);
    }

    public function acceptsUpdated(Request $request): bool
    {
        return $this->safeGet($request) && $request->queryParams() === [];
    }

    public function acceptsCreate(Request $request): bool
    {
        $withExplicitSlug = $this->scalarPost($request, [
            'csrf', 'category', 'locale', 'name', 'slug',
        ]);
        $quickCreate = $this->scalarPost($request, [
            'csrf', 'category', 'locale', 'name',
        ]);

        return ($withExplicitSlug || $quickCreate)
            && ($request->form('category') === ''
                || $this->uuid($request->form('category')))
            && $this->locale($request->form('locale'))
            && ($withExplicitSlug
                ? $this->draftFields($request)
                : $this->quickName($request));
    }

    public function acceptsSave(Request $request): bool
    {
        return $this->scalarPost($request, [
            'csrf', 'category', 'locale', 'lock_version', 'name', 'slug',
        ])
            && $this->uuid($request->form('category'))
            && $this->locale($request->form('locale'))
            && $this->lockVersion($request->form('lock_version'))
            && $this->draftFields($request);
    }

    public function acceptsDelete(Request $request): bool
    {
        return $this->scalarPost($request, [
            'csrf', 'category', 'locale', 'lock_version',
        ])
            && $this->uuid($request->form('category'))
            && $this->locale($request->form('locale'))
            && $this->lockVersion($request->form('lock_version'));
    }

    public function acceptsAssignmentSave(Request $request): bool
    {
        if (!$this->formPost($request)) {
            return false;
        }
        $form = $request->formParams();
        $keys = array_keys($form);
        $expected = ['csrf', 'post'];
        $variantAware = array_key_exists('locale', $form)
            || array_key_exists('lock_version', $form)
            || array_key_exists('category_workspace_version', $form);
        if ($variantAware) {
            $expected[] = 'locale';
            $expected[] = 'lock_version';
            $expected[] = 'category_workspace_version';
        }
        if (array_key_exists('categories', $form)) {
            $expected[] = 'categories';
        }
        sort($keys, SORT_STRING);
        sort($expected, SORT_STRING);
        if (
            $keys !== $expected
            || !$this->uuid($form['post'] ?? null)
            || ($variantAware && !$this->locale($form['locale'] ?? null))
            || ($variantAware
                && !$this->lockVersion($form['lock_version'] ?? null))
            || ($variantAware && !$this->nonNegativeVersion(
                $form['category_workspace_version'] ?? null
            ))
        ) {
            return false;
        }
        if (!is_string($form['csrf'] ?? null)) {
            return false;
        }
        if (!isset($form['categories'])) {
            return true;
        }
        $categories = $form['categories'];
        if (
            !is_array($categories)
            || !array_is_list($categories)
            || count($categories) > 100
        ) {
            return false;
        }
        $seen = [];
        foreach ($categories as $category) {
            if (!$this->uuid($category) || isset($seen[$category])) {
                return false;
            }
            $seen[$category] = true;
        }

        return true;
    }

    private function categoryLocaleQuery(Request $request): bool
    {
        if (!$this->safeGet($request)) {
            return false;
        }
        $query = $request->queryParams();
        $keys = array_keys($query);
        sort($keys, SORT_STRING);

        return $keys === ['category', 'locale']
            && $this->uuid($query['category'] ?? null)
            && $this->locale($query['locale'] ?? null);
    }

    /** @param list<string> $expectedKeys */
    private function scalarPost(Request $request, array $expectedKeys): bool
    {
        if (!$this->formPost($request)) {
            return false;
        }
        $form = $request->formParams();
        $keys = array_keys($form);
        sort($keys, SORT_STRING);
        sort($expectedKeys, SORT_STRING);
        if ($keys !== $expectedKeys) {
            return false;
        }
        foreach ($form as $value) {
            if (!is_string($value)) {
                return false;
            }
        }

        return true;
    }

    private function draftFields(Request $request): bool
    {
        $name = $request->form('name');
        $slug = $request->form('slug');

        return is_string($name)
            && trim($name) !== ''
            && strlen($name) <= BlogCategoryDraft::MAX_NAME_BYTES
            && is_string($slug)
            && strlen($slug) <= BlogCategoryDraft::MAX_SLUG_BYTES
            && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
    }

    private function quickName(Request $request): bool
    {
        $name = $request->form('name');

        return is_string($name)
            && trim($name) !== ''
            && strlen($name) <= BlogCategoryDraft::MAX_NAME_BYTES
            && preg_match('//u', $name) === 1
            && preg_match('/[\x00-\x1F\x7F]/', $name) !== 1;
    }

    private function safeGet(Request $request): bool
    {
        return $request->isValid()
            && in_array($request->method(), ['GET', 'HEAD'], true)
            && $request->formParams() === []
            && $request->bodySize() === 0;
    }

    private function formPost(Request $request): bool
    {
        return $request->isValid()
            && $request->method() === 'POST'
            && $request->queryParams() === []
            && strtolower(trim((string) strtok(
                $request->header('content-type', ''),
                ';'
            ))) === 'application/x-www-form-urlencoded';
    }

    private function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    private function locale(mixed $value): bool
    {
        return is_string($value) && preg_match(self::LOCALE, $value) === 1;
    }

    private function lockVersion(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A[1-9][0-9]{0,18}\z/', $value) === 1
            && (string) (int) $value === $value;
    }

    private function nonNegativeVersion(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value) === 1
            && (string) (int) $value === $value;
    }
}
