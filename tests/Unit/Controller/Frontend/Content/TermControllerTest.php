<?php

namespace UserAccessManager\Tests\Unit\Controller\Frontend\Content;

use PHPUnit\Framework\MockObject\MockObject;
use stdClass;
use UserAccessManager\Controller\Frontend\Content\TermController;
use UserAccessManager\Object\ObjectHandler;
use UserAccessManager\Object\ObjectMapHandler;
use UserAccessManager\Tests\Unit\UserAccessManagerTestCase;
use UserAccessManager\UserGroup\UserGroupTypeException;
use WP_Term;
use WP_User;

/**
 * @coversDefaultClass \UserAccessManager\Controller\Frontend\Content\TermController
 */
class TermControllerTest extends UserAccessManagerTestCase
{
    /**
     * @group  unit
     * @covers ::__construct()
     */
    public function testCanCreateInstance()
    {
        $frontendTermController = new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $this->getAccessHandler(),
            $this->getObjectMapHandler()
        );

        self::assertInstanceOf(TermController::class, $frontendTermController);
    }

    /**
     * @group  unit
     * @covers ::getTermArguments()
     * @throws UserGroupTypeException
     */
    public function testGetTermArguments()
    {
        $wordpress = $this->getWordpress();
        $wordpress->expects($this->once())
            ->method('parseIdList')
            ->with('3,4')
            ->will($this->returnValue([3, 4]));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(2))
            ->method('getExcludedTerms')
            ->will($this->returnValue([1, 3]));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $wordpress,
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $this->getObjectHandler(),
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getObjectMapHandler()
        );

        self::assertEquals(['exclude' => [1, 3]], $frontendTermController->getTermArguments([]));
        self::assertEquals(
            ['exclude' => [3, 4, 1], 'number' => 5],
            $frontendTermController->getTermArguments(['exclude' => '3,4', 'number' => 5])
        );
    }

    /**
     * @group  unit
     * @covers ::getVisibleElementsCount()
     * @covers ::getAllPostsForTerm()
     * @covers ::getPostObjectHideConfig()
     * @throws UserGroupTypeException
     * @throws \ReflectionException
     */
    public function testGetVisibleElementsCountCacheKey()
    {
        $objectMapHandler = $this->getObjectMapHandler();
        $objectMapHandler->method('getTermTreeMap')->will($this->returnValue([
            ObjectMapHandler::TREE_MAP_CHILDREN => ['cat' => [1 => [11 => 'cat']]]
        ]));
        $objectMapHandler->method('getTermPostMap')->will($this->returnValue([
            1 => [101 => 'post'],
            11 => [111 => 'post', 112 => 'post'],
            // 202 has a post type that is not registered, so it has no entry in the
            // hide config and must fall back to being treated as hidden.
            2 => [201 => 'post', 202 => 'unregisteredPostType'],
            12 => [1201 => 'post', 1202 => 'post']
        ]));

        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('getPostTypes')->will($this->returnValue(['post' => 'post']));

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('hidePostType')->with('post')->will($this->returnValue(false));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $this->getAccessHandler(),
            $objectMapHandler
        );

        // Distinct (taxonomy, termId) pairs must not collide in the cache: 'cat|1'
        // includes the child term 11, while 'cat|2' and 'tag|1' do not.
        self::assertSame(3, self::callMethod($frontendTermController, 'getVisibleElementsCount', ['cat', 1]));
        self::assertSame(1, self::callMethod($frontendTermController, 'getVisibleElementsCount', ['cat', 2]));
        self::assertSame(1, self::callMethod($frontendTermController, 'getVisibleElementsCount', ['tag', 1]));
        // The separator must stay between type and id: 'cat|12' must not collapse into 'cat1|2'.
        self::assertSame(2, self::callMethod($frontendTermController, 'getVisibleElementsCount', ['cat', 12]));
        self::assertSame(1, self::callMethod($frontendTermController, 'getVisibleElementsCount', ['cat1', 2]));
    }

    /**
     * @param int $termId
     * @param string $taxonomy
     * @param null $name
     * @param int $count
     * @param int $parent
     * @return MockObject|WP_Term
     */
    private function getTerm(
        int $termId,
        string $taxonomy = 'taxonomy',
        $name = null,
        int $count = 0,
        int $parent = 0
    ): WP_Term|MockObject {
        /**
         * @var MockObject|WP_Term $term
         */
        $term = $this->getMockBuilder('\WP_Term')->getMock();
        $term->term_id = $termId;
        $term->taxonomy = $taxonomy;
        $term->name = ($name === null) ? "name{$termId}" : $name;
        $term->count = $count;
        $term->parent = $parent;

        return $term;
    }

    /**
     * @group  unit
     * @covers ::showTerms()
     * @covers ::processTerm()
     * @throws UserGroupTypeException
     */
    public function testShowTermsRemovesInaccessibleTerm()
    {
        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('isValidObjectType')
            ->with('taxonomy')
            ->will($this->returnValue(true));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->method('checkObjectAccess')
            ->with('taxonomy', 1)
            ->will($this->returnValue(false));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $this->getMainConfig(),
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $this->getObjectMapHandler()
        );

        // The term is not accessible, so it is removed even when it is not empty.
        self::assertEquals([], $frontendTermController->showTerms([$this->getTerm(1)]));
    }

    /**
     * WordPress hands out the instance from its object cache, so the term must come
     * back as a changed copy while the original stays as it was.
     *
     * @group  unit
     * @covers ::showTerms()
     * @covers ::processTerm()
     * @throws UserGroupTypeException
     */
    public function testShowTermsDoesNotChangeThePassedTerm()
    {
        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('isValidObjectType')->will($this->returnValue(true));
        $objectHandler->method('getPostTypes')->will($this->returnValue([]));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->method('checkObjectAccess')->will($this->returnValue(true));

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('lockRecursive')->will($this->returnValue(true));
        $mainConfig->method('hideEmptyTaxonomy')->will($this->returnValue(false));

        $objectMapHandler = $this->getObjectMapHandler();
        $objectMapHandler->method('getTermTreeMap')->will($this->returnValue([]));
        $objectMapHandler->method('getTermPostMap')->will($this->returnValue([]));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $objectMapHandler
        );

        $term = $this->getTerm(1, 'taxonomy', 'name1', 7);
        $result = $frontendTermController->showTerms([$term]);

        self::assertCount(1, $result);
        // The original keeps its count, the returned copy carries the visible one.
        self::assertSame(7, $term->count);
        self::assertNotSame($term, $result[0]);
        self::assertSame(0, $result[0]->count);
    }

    /**
     * A list of ids has to stay a list of ids.
     *
     * @group  unit
     * @covers ::showTerms()
     * @throws UserGroupTypeException
     */
    public function testShowTermsKeepsIdsForAnIdList()
    {
        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('isValidObjectType')->will($this->returnValue(true));
        $objectHandler->method('getPostTypes')->will($this->returnValue([]));
        $objectHandler->method('getTerm')->with(1)->will($this->returnValue($this->getTerm(1)));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->method('checkObjectAccess')->will($this->returnValue(true));

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('lockRecursive')->will($this->returnValue(true));
        $mainConfig->method('hideEmptyTaxonomy')->will($this->returnValue(false));

        $objectMapHandler = $this->getObjectMapHandler();
        $objectMapHandler->method('getTermTreeMap')->will($this->returnValue([]));
        $objectMapHandler->method('getTermPostMap')->will($this->returnValue([]));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $objectMapHandler
        );

        self::assertSame([1], $frontendTermController->showTerms([1]));
    }

    private function getFieldsTermController(): TermController
    {
        $objectHandler = $this->getObjectHandler();
        $objectHandler->method('isValidObjectType')->will($this->returnValue(true));
        $objectHandler->method('getPostTypes')->will($this->returnValue([]));
        $objectHandler->method('getTerm')->will($this->returnCallback(function ($termId) {
            return (int) $termId === 2024 ? false : $this->getTerm((int) $termId);
        }));
        $objectHandler->method('getTermByTermTaxonomyId')->will($this->returnCallback(function ($termTaxonomyId) {
            return $this->getTerm($termTaxonomyId - 1000);
        }));

        $accessHandler = $this->getAccessHandler();
        $accessHandler->method('checkObjectAccess')->will($this->returnCallback(function ($type, $termId) {
            return $termId !== 3;
        }));

        $mainConfig = $this->getMainConfig();
        $mainConfig->method('lockRecursive')->will($this->returnValue(true));

        $objectMapHandler = $this->getObjectMapHandler();
        $objectMapHandler->method('getTermTreeMap')->will($this->returnValue([]));
        $objectMapHandler->method('getTermPostMap')->will($this->returnValue([]));

        return new TermController(
            $this->getPhp(),
            $this->getWordpress(),
            $this->getWordpressConfig(),
            $mainConfig,
            $this->getUtil(),
            $objectHandler,
            $this->getUserHandler(),
            $this->getUserGroupHandler(),
            $accessHandler,
            $objectMapHandler
        );
    }

    /**
     * wp_set_object_terms() only removes the terms it gets back from this query, so a
     * term taxonomy id read as term id kept removed terms assigned.
     *
     * @group  unit
     * @covers ::showTerms()
     * @covers ::getListedTerm()
     * @throws UserGroupTypeException
     */
    public function testShowTermsReadsTermTaxonomyIds()
    {
        self::assertSame(
            [0 => 1001, 2 => '1002'],
            $this->getFieldsTermController()->showTerms([1001, 1003, '1002', 0], null, ['fields' => 'tt_ids'])
        );
    }

    /**
     * @group  unit
     * @covers ::showTerms()
     * @covers ::getListedTerm()
     * @throws UserGroupTypeException
     */
    public function testShowTermsReadsTheTermIdFromTheKey()
    {
        $controller = $this->getFieldsTermController();

        self::assertSame([1 => 3], $controller->showTerms([1 => 3, 3 => 1], null, ['fields' => 'id=>parent']));
        self::assertSame([1 => 'a'], $controller->showTerms([1 => 'a', 3 => 'b'], null, ['fields' => 'id=>name']));
        self::assertSame([1 => 'c'], $controller->showTerms([1 => 'c', 3 => 'd'], null, ['fields' => 'id=>slug']));
    }

    /**
     * @group  unit
     * @covers ::showTerms()
     * @covers ::getListedTerm()
     * @throws UserGroupTypeException
     */
    public function testShowTermsKeepsNamesAndSlugs()
    {
        $controller = $this->getFieldsTermController();

        self::assertSame(['2024', 'name'], $controller->showTerms(['2024', 'name'], null, ['fields' => 'names']));
        self::assertSame(['3'], $controller->showTerms(['3'], null, ['fields' => 'slugs']));
        self::assertSame([1], $controller->showTerms([1, 3, 2024], null, ['fields' => 'ids']));
    }

    /**
     * @group  unit
     * @covers ::showTerm()
     * @covers ::showTerms()
     * @covers ::getVisibleElementsCount()
     * @covers ::isCategoryEmpty()
     * @covers ::getAllPostsForTerm()
     * @covers ::processTerm()
     * @covers ::updateTermParent()
     * @covers ::getPostObjectHideConfig()
     * @throws UserGroupTypeException
     */
    public function testShowTerm()
    {
        $wordpress = $this->getWordpress();

        /**
         * @var WP_User|stdClass $user
         */
        $user = $this->getMockBuilder('\WP_User')->getMock();
        $user->ID = 1;

        $wordpress->expects($this->exactly(1))
            ->method('getCurrentUser')
            ->will($this->returnValue($user));

        $wordpressConfig = $this->getWordpressConfig();

        $wordpressConfig->expects($this->exactly(14))
            ->method('atAdminPanel')
            ->will($this->onConsecutiveCalls(
                false,
                true,
                false,
                true,
                false,
                true,
                false,
                true,
                false,
                true,
                true,
                true,
                true,
                true
            ));

        $mainConfig = $this->getMainConfig();

        $mainConfig->expects($this->exactly(8))
            ->method('lockRecursive')
            ->will($this->onConsecutiveCalls(true, false, false, true, true, false, true, true));

        $mainConfig->expects($this->once())
            ->method('blogAdminHint')
            ->will($this->onConsecutiveCalls(true));

        $mainConfig->expects($this->once())
            ->method('getBlogAdminHintText')
            ->will($this->returnValue('BlogAdminHintText'));

        $mainConfig->expects($this->exactly(3))
            ->method('hidePostType')
            ->withConsecutive(['customPost'], ['post'], ['page'])
            ->will($this->returnCallback(function ($type) {
                return ($type === 'customPost') ? false : true;
            }));

        $mainConfig->expects($this->exactly(4))
            ->method('hideEmptyTaxonomy')
            ->withConsecutive(['taxonomy'], ['taxonomy'], ['taxonomy'], ['taxonomy'])
            ->will($this->onConsecutiveCalls(false, true, true, false));

        $util = $this->getUtil();

        $util->expects($this->once())
            ->method('endsWith')
            ->with('name1', 'BlogAdminHintText')
            ->will($this->returnValue(false));

        $objectHandler = $this->getObjectHandler();

        $objectHandler->expects($this->once())
            ->method('getPostTypes')
            ->will($this->returnValue(['customPost' => 'customPost', 'post' => 'post', 'page' => 'page']));

        $taxonomyTypes = ['someType', 'otherType'];

        $objectHandler->expects($this->exactly(5))
            ->method('getTerm')
            ->will($this->returnCallback(function ($termId) use (&$taxonomyTypes) {
                if ($termId === 104) {
                    return false;
                } elseif ($termId === 105) {
                    return $this->getTerm($termId, array_pop($taxonomyTypes), null, 0, ($termId - 1));
                } elseif ($termId >= 106) {
                    return $this->getTerm($termId, 'taxonomy', null, 0, ($termId - 1));
                }

                return $this->getTerm($termId);
            }));

        $objectHandler->expects($this->exactly(10))
            ->method('isValidObjectType')
            ->withConsecutive(
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['invalidTaxonomy']
            )
            ->will($this->returnCallback(function ($termType) {
                return ($termType !== 'invalidTaxonomy');
            }));

        $objectMapHandler = $this->getObjectMapHandler();

        $objectMapHandler->expects($this->exactly(8))
            ->method('getTermPostMap')
            ->will($this->returnValue(
                [
                    1 => [10 => 'customPost', 11 => 'post', 12 => 'page'],
                    2 => [13 => 'post']
                ]
            ));

        $objectMapHandler->expects($this->exactly(8))
            ->method('getTermTreeMap')
            ->will($this->returnValue(
                [
                    ObjectMapHandler::TREE_MAP_CHILDREN => [
                        'taxonomy' => [
                            1 => [2 => 'taxonomy', 3 => 'taxonomy']
                        ]
                    ]
                ]
            ));

        $userHandler = $this->getUserHandler();

        $userHandler->expects($this->once())
            ->method('userIsAdmin')
            ->with(1)
            ->will($this->returnValue(true));


        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(15))
            ->method('checkObjectAccess')
            ->withConsecutive(
                ['taxonomy', 1],
                ['taxonomy', 1],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 11],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 12],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 13],
                ['taxonomy', 107],
                ['taxonomy', 106],
                ['otherType', 105],
                ['taxonomy', 105],
                ['taxonomy', 10],
                ['taxonomy', 11],
                ['taxonomy', 12],
                ['taxonomy', 2],
                [ObjectHandler::GENERAL_POST_OBJECT_TYPE, 13],
                ['taxonomy', 50]
            )
            ->will($this->onConsecutiveCalls(
                false,
                true,
                false,
                true,
                true,
                true,
                false,
                true,
                true,
                true,
                true,
                true,
                true,
                true,
                true
            ));

        $userGroupHandler = $this->getUserGroupHandler();

        $userGroupHandler->expects($this->once())
            ->method('getUserGroupsForObject')
            ->with('taxonomy', 1)
            ->will($this->returnValue([1, 2]));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $util,
            $objectHandler,
            $userHandler,
            $userGroupHandler,
            $accessHandler,
            $objectMapHandler
        );

        /**
         * @var WP_Term $fakeTerm
         */
        $fakeTerm = new stdClass();
        self::assertEquals($fakeTerm, $frontendTermController->showTerm($fakeTerm));

        $term = $this->getTerm(1);
        self::assertEquals(null, $frontendTermController->showTerm($term));
        self::assertEquals(
            $this->getTerm(1, 'taxonomy', 'name1BlogAdminHintText', 3),
            $frontendTermController->showTerm($term)
        );

        $term = $this->getTerm(107, 'taxonomy', null, 0, 106);
        self::assertEquals($this->getTerm(107, 'taxonomy', null, 0, 105), $frontendTermController->showTerm($term));

        $term = $this->getTerm(105, 'taxonomy', null, 0, 104);
        self::assertEquals($this->getTerm(105, 'taxonomy', null, 0, 104), $frontendTermController->showTerm($term));

        $terms = [
            1 => new stdClass(),
            0 => 0,
            10 => 10,
            11 => $this->getTerm(11),
            12 => $this->getTerm(12),
            2 => $this->getTerm(2),
            50 => 50,
            100 => $this->getTerm(2, 'invalidTaxonomy')
        ];
        self::assertEquals(
            [
                1 => new stdClass(),
                12 => $this->getTerm(12),
                11 => $this->getTerm(11),
                2 => $this->getTerm(2, 'taxonomy', null, 1),
                50 => 50,
                100 => $this->getTerm(2, 'invalidTaxonomy')
            ],
            $frontendTermController->showTerms($terms)
        );
    }

    private function getItem(string $objectType, int|string|null $objectId, $title = null): stdClass
    {
        $item = new stdClass();
        $item->object = $objectType;
        $item->object_id = $objectId;
        $item->title = ($title === null) ? "title{$objectId}" : $title;

        return $item;
    }

    /**
     * @group  unit
     * @covers ::showCustomMenu()
     * @covers ::processPostMenuItem()
     * @covers ::processTermMenuItem()
     * @throws UserGroupTypeException
     */
    public function testShowCustomMenu()
    {
        $wordpress = $this->getWordpress();

        /**
         * @var WP_User|stdClass $user
         */
        $user = $this->getMockBuilder('\WP_User')->getMock();
        $user->ID = 1;

        $wordpress->expects($this->exactly(1))
            ->method('getCurrentUser')
            ->will($this->returnValue($user));

        $wordpressConfig = $this->getWordpressConfig();

        $wordpressConfig->expects($this->exactly(15))
            ->method('atAdminPanel')
            ->will($this->onConsecutiveCalls(
                false,
                true,
                true,
                false,
                true,
                true,
                true,
                true,
                true,
                true,
                false,
                true,
                true,
                true,
                true
            ));

        $mainConfig = $this->getMainConfig();

        $mainConfig->expects($this->once())
            ->method('blogAdminHint')
            ->will($this->onConsecutiveCalls(true));

        $mainConfig->expects($this->once())
            ->method('getBlogAdminHintText')
            ->will($this->returnValue('BlogAdminHintText'));

        $mainConfig->expects($this->exactly(6))
            ->method('hidePostType')
            ->withConsecutive(['post'], ['post'], ['customPost'], ['post'], ['page'], ['customPost'])
            ->will($this->returnCallback(function ($type) {
                return ($type !== 'post');
            }));

        $mainConfig->expects($this->once())
            ->method('hidePostTypeTitle')
            ->with('post')
            ->will($this->returnValue(true));

        $mainConfig->expects($this->once())
            ->method('getPostTypeTitle')
            ->with('post')
            ->will($this->returnValue('PostTypeTitle'));

        $mainConfig->expects($this->once())
            ->method('hideEmptyTaxonomy')
            ->with('taxonomy')
            ->will($this->returnValue(true));

        $mainConfig->expects($this->exactly(2))
            ->method('lockRecursive')
            ->will($this->returnValue(true));

        $util = $this->getUtil();

        $util->expects($this->once())
            ->method('endsWith')
            ->with('title1', 'BlogAdminHintText')
            ->will($this->returnValue(false));

        $objectHandler = $this->getObjectHandler();

        $objectHandler->expects($this->exactly(3))
            ->method('isValidObjectType')
            ->withConsecutive(
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy']
            )
            ->will($this->returnCallback(function ($termType) {
                return ($termType === 'taxonomy');
            }));

        $objectHandler->expects($this->exactly(9))
            ->method('isPostType')
            ->withConsecutive(
                ['other'],
                ['post'],
                ['post'],
                ['post'],
                ['customPost'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy'],
                ['taxonomy']
            )
            ->will($this->returnCallback(function ($type) {
                return ($type === 'post' || $type === 'customPost');
            }));

        $objectHandler->expects($this->exactly(5))
            ->method('isTaxonomy')
            ->withConsecutive(['other'], ['taxonomy'], ['taxonomy'], ['taxonomy'], ['taxonomy'])
            ->will($this->returnCallback(function ($type) {
                return ($type === 'taxonomy');
            }));

        $objectHandler->expects($this->once())
            ->method('getPostTypes')
            ->will($this->returnValue(['post' => 'post', 'page' => 'page', 'customPost' => 'customPost']));

        $objectHandler->expects($this->exactly(4))
            ->method('getTerm')
            ->will($this->returnCallback(function ($termId) {
                if ($termId === 4) {
                    return false;
                }

                return $this->getTerm($termId);
            }));

        $objectMapHandler = $this->getObjectMapHandler();

        $objectMapHandler->expects($this->exactly(2))
            ->method('getTermTreeMap')
            ->will($this->returnValue([]));

        $objectMapHandler->expects($this->exactly(2))
            ->method('getTermPostMap')
            ->will($this->returnValue([]));

        $userHandler = $this->getUserHandler();

        $userHandler->expects($this->once())
            ->method('userIsAdmin')
            ->with(1)
            ->will($this->returnValue(true));

        $accessHandler = $this->getAccessHandler();

        $accessHandler->expects($this->exactly(7))
            ->method('checkObjectAccess')
            ->withConsecutive(
                ['post', 1],
                ['post', 2],
                ['post', 3],
                ['customPost', 4],
                ['taxonomy', 1],
                ['taxonomy', 2],
                ['taxonomy', 3]
            )
            ->will($this->onConsecutiveCalls(
                true,
                false,
                false,
                false,
                false,
                true,
                true
            ));

        $userGroupHandler = $this->getUserGroupHandler();

        $userGroupHandler->expects($this->once())
            ->method('getUserGroupsForObject')
            ->with('other', 1)
            ->will($this->returnValue([1, 2]));

        $frontendTermController = new TermController(
            $this->getPhp(),
            $wordpress,
            $wordpressConfig,
            $mainConfig,
            $util,
            $objectHandler,
            $userHandler,
            $userGroupHandler,
            $accessHandler,
            $objectMapHandler
        );

        $items = [
            1 => $this->getItem('other', 1),
            2 => $this->getItem('post', 1),
            3 => $this->getItem('post', 2),
            4 => $this->getItem('post', 3),
            5 => $this->getItem('customPost', 4),
            6 => $this->getItem('taxonomy', 1),
            7 => $this->getItem('taxonomy', 2),
            8 => $this->getItem('taxonomy', 3),
            9 => $this->getItem('taxonomy', 4)
        ];

        self::assertEquals(
            [
                1 => $this->getItem('other', 1, 'title1BlogAdminHintText'),
                2 => $this->getItem('post', 1),
                3 => $this->getItem('post', 2, 'PostTypeTitle'),
                8 => $this->getItem('taxonomy', 3)
            ],
            $frontendTermController->showCustomMenu($items)
        );
    }
}
