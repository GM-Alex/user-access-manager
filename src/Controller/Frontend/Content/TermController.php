<?php

declare(strict_types=1);

namespace UserAccessManager\Controller\Frontend\Content;

use Exception;
use stdClass;
use UserAccessManager\Access\AccessHandler;
use UserAccessManager\Config\MainConfig;
use UserAccessManager\Config\WordpressConfig;
use UserAccessManager\Object\ObjectHandler;
use UserAccessManager\Object\ObjectMapHandler;
use UserAccessManager\User\UserHandler;
use UserAccessManager\UserGroup\UserGroupHandler;
use UserAccessManager\UserGroup\UserGroupTypeException;
use UserAccessManager\Util\Util;
use UserAccessManager\Wrapper\Php;
use UserAccessManager\Wrapper\Wordpress;
use WP_Term;

class TermController extends ContentController
{
    private array $visibleElementsCount = [];
    private ?array $postObjectHideConfig = null;

    public function __construct(
        Php $php,
        Wordpress $wordpress,
        WordpressConfig $wordpressConfig,
        MainConfig $mainConfig,
        Util $util,
        ObjectHandler $objectHandler,
        UserHandler $userHandler,
        UserGroupHandler $userGroupHandler,
        AccessHandler $accessHandler,
        private ObjectMapHandler $objectMapHandler
    ) {
        parent::__construct(
            $php,
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $util,
            $objectHandler,
            $userHandler,
            $userGroupHandler,
            $accessHandler
        );
    }

    private function getPostObjectHideConfig(): array
    {
        if ($this->postObjectHideConfig === null) {
            $this->postObjectHideConfig = [];

            foreach ($this->objectHandler->getPostTypes() as $postType) {
                $this->postObjectHideConfig[$postType] = $this->mainConfig->hidePostType($postType);
            }
        }

        return $this->postObjectHideConfig;
    }

    private function getAllPostsForTerm(string $termType, int|string|null $termId): array
    {
        $termTreeMap = $this->objectMapHandler->getTermTreeMap();
        $childTerms = $termTreeMap[ObjectMapHandler::TREE_MAP_CHILDREN][$termType][$termId] ?? [];
        $fullTerms = [$termId => $termType] + $childTerms;

        $posts = [];
        $termPostMap = $this->objectMapHandler->getTermPostMap();

        foreach (array_keys($fullTerms) as $fullTermId) {
            $posts += $termPostMap[$fullTermId] ?? [];
        }

        return $posts;
    }

    /**
     * @throws UserGroupTypeException
     */
    private function getVisibleElementsCount(string $termType, int|string|null $termId): int
    {
        $key = $termType . '|' . $termId;

        if (isset($this->visibleElementsCount[$key]) === true) {
            return $this->visibleElementsCount[$key];
        }

        $count = 0;
        $postTypeHiddenMap = $this->getPostObjectHideConfig();

        foreach ($this->getAllPostsForTerm($termType, $termId) as $postId => $postType) {
            $isPostTypeHidden = $postTypeHiddenMap[$postType] ?? true;

            if ($isPostTypeHidden === false
                || $this->accessHandler->checkObjectAccess(ObjectHandler::GENERAL_POST_OBJECT_TYPE, $postId) === true
            ) {
                $count++;
            }
        }

        $this->visibleElementsCount[$key] = $count;

        return $count;
    }

    private function isCategoryEmpty(WP_Term $term): bool
    {
        return $term->count <= 0
            && $this->wordpressConfig->atAdminPanel() === false
            && $this->mainConfig->hideEmptyTaxonomy($term->taxonomy) === true;
    }

    /**
     * @throws UserGroupTypeException
     */
    private function updateTermParent(WP_Term|stdClass $term): WP_Term|stdClass
    {
        $currentTerm = $term;

        while ($currentTerm->parent != 0) {
            $currentTerm = $this->objectHandler->getTerm($currentTerm->parent);

            if ($currentTerm === false) {
                break;
            }

            $access = $this->accessHandler->checkObjectAccess(
                $currentTerm->taxonomy,
                $currentTerm->term_id
            );

            if ($access === true) {
                $term->parent = $currentTerm->term_id;
                break;
            }
        }

        return $term;
    }

    /**
     * @throws UserGroupTypeException
     * @throws Exception
     */
    private function processTerm(mixed $term, ?bool &$isEmpty = null): mixed
    {
        $isEmpty = false;

        if (($term instanceof WP_Term) === false
            || $this->objectHandler->isValidObjectType($term->taxonomy) === false
        ) {
            return $term;
        }

        if ($this->accessHandler->checkObjectAccess($term->taxonomy, $term->term_id) === false) {
            return false;
        }

        // WordPress hands out the instance from its object cache, it must not be changed in place.
        $term = clone $term;
        $term->name .= $this->adminOutput((string) $term->taxonomy, $term->term_id, $term->name);
        $term->count = $this->getVisibleElementsCount($term->taxonomy, $term->term_id);
        $isEmpty = $this->isCategoryEmpty($term);

        if ($this->mainConfig->lockRecursive() === false) {
            $term = $this->updateTermParent($term);
        }

        return $term;
    }

    /**
     * @throws UserGroupTypeException
     */
    public function showTerm(mixed $term): mixed
    {
        return $this->processTerm($term);
    }

    private function getListedTerm(int|string $key, mixed $value, string $fields): mixed
    {
        if (in_array($fields, ['id=>parent', 'id=>name', 'id=>slug'], true) === true) {
            return $this->objectHandler->getTerm($key);
        }

        if (in_array($fields, ['names', 'slugs'], true) === true || is_numeric($value) === false) {
            return $value;
        }

        if ((int) $value === 0) {
            return false;
        }

        return ($fields === 'tt_ids')
            ? $this->objectHandler->getTermByTermTaxonomyId($value)
            : $this->objectHandler->getTerm($value);
    }

    /**
     * @param WP_Term[] $terms
     * @throws UserGroupTypeException
     */
    public function showTerms(array $terms = [], mixed $taxonomies = null, array $arguments = []): array
    {
        $fields = (string) ($arguments['fields'] ?? 'all');

        foreach ($terms as $key => $value) {
            $term = $this->processTerm($this->getListedTerm($key, $value, $fields), $isEmpty);

            if ($term === false || $isEmpty === true) {
                unset($terms[$key]);
                continue;
            }

            // The processed copy replaces the original, while lists of ids or names keep their values.
            if ($value instanceof WP_Term) {
                $terms[$key] = $term;
            }
        }

        return $terms;
    }

    /**
     * @throws UserGroupTypeException
     */
    private function processPostMenuItem(object $item): bool
    {
        if ($this->accessHandler->checkObjectAccess($item->object, $item->object_id) === false) {
            if ($this->removePostFromList($item->object) === true) {
                return false;
            }

            if ($this->mainConfig->hidePostTypeTitle($item->object) === true) {
                $item->title = $this->mainConfig->getPostTypeTitle($item->object);
            }
        }

        return true;
    }

    /**
     * @throws UserGroupTypeException
     */
    private function processTermMenuItem(object $item): bool
    {
        $term = $this->processTerm($this->objectHandler->getTerm($item->object_id), $isEmpty);

        return $term !== false && $isEmpty !== true;
    }

    /**
     * @throws UserGroupTypeException
     */
    public function showCustomMenu(array $items): array
    {
        $showItems = [];

        foreach ($items as $key => $item) {
            $item->title .= $this->adminOutput((string) $item->object, $item->object_id, $item->title);

            if ($this->objectHandler->isPostType($item->object) === true) {
                if ($this->processPostMenuItem($item) === false) {
                    continue;
                }
            } elseif ($this->objectHandler->isTaxonomy($item->object) === true
                && $this->processTermMenuItem($item) === false
            ) {
                continue;
            }

            $showItems[$key] = $item;
        }

        return $showItems;
    }

    /**
     * @throws UserGroupTypeException
     */
    public function getTermArguments(array $arguments): array
    {
        $exclude = (isset($arguments['exclude']) === true) ?
            $this->wordpress->parseIdList($arguments['exclude']) : [];
        $arguments['exclude'] = array_unique(array_merge($exclude, $this->accessHandler->getExcludedTerms()));

        return $arguments;
    }
}
