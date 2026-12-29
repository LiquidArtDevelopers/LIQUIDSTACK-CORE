<?php

declare(strict_types=1);

namespace App\Core\Blog\Admin;

use App\Core\Blog\BlogException;
use App\Core\Blog\BlogPostVariant;
use App\Core\Blog\BlogService;
use App\Core\Blog\Categories\BlogCategoryException;
use App\Core\Blog\Categories\BlogCategoryService;
use App\Core\Blog\EditorialWorkflow\Persistence\BlogEditorialWorkspaceRepositoryInterface;
use App\Core\Blog\Persistence\BlogWriteBatch;
use App\Core\Blog\Seo\BlogRobotsPreferences;
use App\Core\Blog\StructuredContent\Categories\BlogCategoryEditorCatalogAdapter;
use App\Core\Blog\StructuredContent\Document\BlogLegacyDocumentFactory;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredDraft;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredEditorService;
use App\Core\Blog\StructuredContent\Editing\BlogStructuredEditorState;
use App\Core\Blog\Tags\Persistence\BlogTagRepositoryInterface;
use PDO;

/** List editing never accepts a document, SEO text, media or tag assignments from the client. */
final class BlogQuickEditService
{
    public function __construct(
        private readonly BlogWriteBatch $batch,
        private readonly BlogService $blog,
        private readonly BlogStructuredEditorService $editor,
        private readonly BlogEditorialWorkspaceRepositoryInterface $workflow,
        private readonly ?BlogCategoryService $categories,
        private readonly ?BlogTagRepositoryInterface $tags
    ) {}

    public function describe(string $post, string $locale, bool $canAssign): array
    {
        $state = $this->editor->loadEditor($post, $locale);
        $variant = $state->variant();
        $versions = $this->versions($state, false);
        $this->requireCleanPublication($state, $versions);
        $draft = $variant->draft();
        $locked = $this->categories?->reservedCategoryAssignedToVariant($post, $locale) ?? false;
        $canAssign = $canAssign && $this->categories !== null;
        $options = [];
        if ($canAssign) {
            try {
                $options = $this->options($post, $locale);
            } catch (BlogCategoryException $error) {
                // A missing locale or incomplete bounded catalogue must never clear unseen assignments.
                if ($error->issueCode() !== BlogCategoryException::STORAGE_UNAVAILABLE) throw $error;
                $canAssign = false;
            }
        }
        return $versions + [
            'post' => $post, 'locale' => $locale, 'status' => $variant->status(),
            'h1' => $draft->h1(), 'slug' => $draft->slug() ?? '',
            'robots_index' => !$locked && $draft->robotsPreferences()->index(),
            'robots_index_locked' => $locked,
            'can_assign_categories' => $canAssign,
            'categories' => $options,
        ];
    }

    /**
     * @param callable(PDO):string $editGate Checks edit and, if requested, category permissions.
     * @param callable(PDO):string $publishGate Checks the same permissions plus publish.
     * @param callable(string,string):void $guard
     */
    public function apply(
        #[\SensitiveParameter] array $input,
        callable $editGate,
        callable $publishGate,
        callable $guard
    ): BlogPostVariant {
        return $this->batch->run(function (PDO $pdo) use ($input, $editGate, $publishGate, $guard): BlogPostVariant {
            $editGate($pdo);
            $post = $input['post'];
            $locale = $input['locale'];
            $locked = $this->workflow->variantState($post, $locale, true);
            if ($locked === null || $locked->lockVersion() !== (int) $input['lock_version']) {
                throw new BlogException(BlogException::LOCK_CONFLICT);
            }
            $wasPublic = $locked->status() === BlogPostVariant::PUBLISHED;
            $publish = $input['status'] === BlogPostVariant::PUBLISHED;
            if ($wasPublic || $publish) $publishGate($pdo);

            $state = $this->editor->loadEditor($post, $locale);
            $versions = $this->versions($state, true);
            foreach ($versions as $name => $value) {
                if ($value !== (int) $input[$name]) throw new BlogException(BlogException::LOCK_CONFLICT);
            }
            $this->requireCleanPublication($state, $versions);
            $variant = $state->variant();
            $source = $variant->draft();
            $index = $input['robots_index'] === '1';
            $reserved = $this->categories?->reservedCategoryAssignedToVariant($post, $locale) ?? false;
            if ($reserved && $index) throw new BlogException(BlogException::INVALID_INPUT);
            $preferences = $reserved ? BlogRobotsPreferences::noIndexNoFollow()
                : new BlogRobotsPreferences($index, $source->robotsPreferences()->follow());
            $slug = $input['slug'] === '' ? null : $input['slug'];
            if ($publish && $slug === null) throw new BlogException(BlogException::PUBLISH_INCOMPLETE);
            $changed = $input['h1'] !== $source->h1() || $slug !== $source->slug()
                || $preferences->directive() !== $source->robotsPreferences()->directive();
            $assignments = $this->changedAssignments($input);
            if (!$changed && $assignments === null && $publish === $wasPublic) return $variant;

            // Withdraw before changing a public slug. An invalid edit rolls the withdrawal back too.
            if ($wasPublic && !$publish) {
                $variant = $this->blog->unpublish($publishGate, $post, $locale, $variant->lockVersion());
            }
            if ($changed || (!$state->hasStructuredContent() && $publish)) {
                $document = $state->workingSnapshot()?->document()
                    ?? (new BlogLegacyDocumentFactory())->create($source->bodyText());
                $draft = new BlogStructuredDraft(
                    $input['h1'], $document, $slug, $source->seoTitle(),
                    $source->metaDescription(), $source->excerpt(), robotsPreferences: $preferences
                );
                if ($draft->compatibilityDraft()->bodyText() !== $source->bodyText()) {
                    throw new BlogQuickEditConflict(false);
                }
                $variant = $this->editor->save($editGate, $post, $locale, $variant->lockVersion(), $draft);
            }
            $categoryVersion = $versions['category_workspace_version'];
            if ($assignments !== null) {
                $categoryVersion = $this->categories->assignToVariant(
                    $editGate, $post, $locale, $variant->lockVersion(), $categoryVersion, $assignments
                );
            }
            return $publish ? $this->editor->publishSaved(
                $publishGate, $post, $locale, $variant->lockVersion(), $categoryVersion, $guard,
                $versions['tag_workspace_version']
            ) : $variant;
        });
    }

    private function versions(BlogStructuredEditorState $state, bool $lock): array
    {
        $variant = $state->variant();
        $post = $variant->postPublicId();
        return [
            'lock_version' => $variant->lockVersion(),
            'category_workspace_version' => $this->workflow->categoryWorkspaceVersion($post, $lock),
            'category_assignment_version' => $this->workflow->categoryAssignmentVersion($post, $lock),
            'tag_workspace_version' => $this->tags?->workspaceState($variant->localizationPublicId(), $lock)?->workspaceVersion() ?? 0,
        ];
    }

    private function requireCleanPublication(BlogStructuredEditorState $state, array $versions): void
    {
        if ($state->variant()->status() === BlogPostVariant::PUBLISHED && (
            $state->workspace() !== null || $state->hasPrivateDraft()
            || $versions['category_workspace_version'] > 0 || $versions['tag_workspace_version'] > 0
        )) throw new BlogQuickEditConflict(true);
    }

    private function options(string $post, string $locale): array
    {
        if ($this->categories === null) throw new BlogException(BlogException::ACTOR_GATE_FAILED);
        $options = (new BlogCategoryEditorCatalogAdapter($this->categories))->forPost($post, $locale);
        return array_map(static fn ($option): array => [
            'id' => $option->publicId(), 'label' => $option->name(), 'selected' => $option->assigned(),
        ], $options);
    }

    private function changedAssignments(array $input): ?array
    {
        if (!isset($input['assign_categories'])) return null;
        $requested = $input['categories'] ?? [];
        $available = $this->options($input['post'], $input['locale']);
        if (array_diff($requested, array_column($available, 'id'))) {
            throw new BlogException(BlogException::INVALID_INPUT);
        }
        $current = array_column(array_filter($available, static fn ($item) => $item['selected']), 'id');
        return array_diff($requested, $current) || array_diff($current, $requested) ? $requested : null;
    }
}
